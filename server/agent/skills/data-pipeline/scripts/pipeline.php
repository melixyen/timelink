<?php
/**
 * 本站的資料更新流程（可分段、可串接）。透過網站的管理 API 執行，任何有 PHP（curl 擴充）的機器都能跑：
 * AI 代理的工作區、你的電腦、或主機的排程（cron）。
 *
 * 用法：
 *   TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php pipeline.php <階段…> [選項]
 *
 * 階段（照寫的順序一個做完再做下一個；前一個失敗就停止）：
 *   download   離線資料下載：重複呼叫 /txapi/admin_download/sync 直到 done（遵守每分鐘 3 次的 TDX 呼叫限制，依 next_in 等待）；
 *              全部同步完成時網站會自動判斷資料有沒有變，有變就重建 sqlite/finder.sqlite 與轉乘群組、連結、里程（摘要的 groupsRebuilt）
 *   mirror     本機同步線上的離線資料（新建的開發環境、要和主機用同一份資料做查詢測試時）：讀 /txapi/admin_download/mirror
 *              的清單（主機上已存檔的 TDX 下載檔），本機沒有或內容不同（大小、sha1）的才下載，下載後驗證 sha1、mtime 設成和主機一樣，
 *              存到本機資料根目錄的 download/tdx/（libs/env_path.php 的 appEnvPath()，或 --dir=）。只讀主機既有存檔，不會觸發主機向 TDX 下載。
 *              本機的 finder 資料庫、轉乘群組第一次查詢時會依來源檔自動重建；加 --build 立刻重建。
 *              同步期間建立 download/tdx.syncing（查詢不在新舊資料混雜時重建轉乘群組），完成才刪除。
 *              主機限制同一 IP 2 小時內最多呼叫 mirror 200 次（清單、每個檔案各算一次；全新環境同步一次約 60 次）
 *   groups     重建轉乘群組、連結紀錄與里程：/txapi/admin_transfer/build_groups（內容沒變不重寫）；
 *              摘要的 changedFiles 列出這次有變動的產生檔（custom/libs/txapi/transfer/data/，舊版在 history/）。
 *              舊名 learn 照收（原本另外重算的轉乘加速清單已在 2026-11 移除）
 *
 * 選項：
 *   --base=URL        網站（預設環境變數 TDX_BASE，再沒有用 http://localhost）
 *   --key=PAT         後臺 PAT（建議改用環境變數 TDX_PAT，避免留在命令列歷史）
 *   --max-minutes=N   整個流程最多跑幾分鐘（預設 180）
 *   --dir=PATH        mirror：本機資料根目錄（預設 libs/env_path.php 的 appEnvPath()，也就是 server/ 或 env_path.php 指定的位置）
 *   --prune           mirror：刪掉本機 download/tdx/ 裡主機清單沒有的檔案（主機已不再下載的舊檔）
 *   --build           mirror：同步完立刻重建本機 sqlite/finder.sqlite 與轉乘群組（不加時第一次查詢自動重建）
 *   --dry-run         mirror：只列出要下載、要刪除的檔案，不寫入
 *
 * 例：
 *   php pipeline.php download            只下載（必要時重建資料庫）
 *   php pipeline.php groups              只重建轉乘群組與里程
 *   php pipeline.php download groups     先下載，完成後再跑一次 build_groups（下載完成時網站已自動重建；groups 回報新偵測的轉乘連結）
 *   php pipeline.php mirror --build      本機新環境：同步線上的離線資料並重建本機資料庫（TDX_BASE 指向線上主機）
 *
 * 結束碼：0 成功、1 失敗、2 用法錯誤。最後一行 STDOUT 是整個流程的摘要（JSON）。
 */

require_once __DIR__ . '/client.php';

const PIPELINE_STAGES = ['download', 'groups', 'mirror'];

/** 階段 download：同步 TDX 下載檔直到完成；回傳摘要 */
function pipelineDownload(TdxSite $site, $deadline)
{
    $calls = 0;
    $fetched = 0;
    $failedStreak = 0;
    while (true) {
        if (time() > $deadline) {
            throw new RuntimeException('超過時間上限，下載尚未完成（下次執行會接著同步）');
        }
        $j = $site->get(['action' => 'admin_download', 'service' => 'tdx', 'func' => 'sync'], true, 600);
        $calls++;
        if (($j['_http'] ?? 200) >= 400 && !isset($j['processed'])) {
            throw new RuntimeException('/txapi/admin_download/sync 失敗：' . ($j['error'] ?? 'HTTP ' . $j['_http']));
        }
        $fetched += $j['processed'] ?? 0;
        $failedStreak = !empty($j['failed']) ? $failedStreak + 1 : 0;
        tdxLog(sprintf('download：本次 %d 個（失敗 %d），剩 %d 個%s', $j['processed'] ?? 0, $j['failed'] ?? 0, $j['remaining'] ?? -1,
                       !empty($j['stopped']) ? '；' . $j['stopped'] : ''));
        if ($failedStreak >= 3) {
            throw new RuntimeException('連續 3 次都有檔案下載失敗，停止：' . json_encode(array_values(array_filter($j['results'] ?? [], function ($r) {
                return empty($r['ok']);
            })), JSON_UNESCAPED_UNICODE));
        }
        if (!empty($j['done'])) {
            $sq = $j['sqlite'] ?? null;
            if ($sq && empty($sq['ok'])) {
                throw new RuntimeException('下載完成，但資料庫重建失敗：' . ($sq['error'] ?? '') . (isset($sq['missing']) ? ' 缺 ' . json_encode($sq['missing']) : ''));
            }
            $rebuilt = !empty($sq['rebuilt']);
            $gr = $j['groups'] ?? null;
            if ($gr && empty($gr['ok'])) {
                throw new RuntimeException('下載完成，但轉乘群組重建失敗：' . ($gr['error'] ?? ''));
            }
            tdxLog('download：完成；資料庫' . ($rebuilt ? '已重建' : '沒有變動，不必重建')
                   . ($gr ? '；轉乘群組' . (!empty($gr['rebuilt']) ? '已重建' : '不必重建（' . ($gr['reason'] ?? '') . '）') : ''));
            return ['calls' => $calls, 'fetched' => $fetched, 'dbRebuilt' => $rebuilt, 'groupsRebuilt' => !empty($gr['rebuilt'])];
        }
        sleep(max(1, (int) ($j['next_in'] ?? 5)));
    }
}

/** 階段 mirror：把主機上已存檔的 TDX 下載檔同步到本機資料根目錄；回傳摘要 */
function pipelineMirror(TdxSite $site, $key, array $opt, $deadline)
{
    if (!$key) {
        throw new RuntimeException('需要後臺 PAT：請設定環境變數 TDX_PAT 或使用 --key=');
    }
    require_once __DIR__ . '/../../../../libs/env_path.php';
    $root = rtrim(str_replace('\\', '/', is_string($opt['dir'] ?? null) ? $opt['dir'] : appEnvPath()), '/');
    $dry = !empty($opt['dry-run']);
    $list = $site->get(['action' => 'admin_download', 'func' => 'mirror', 'service' => 'tdx'], true, 300);
    if (empty($list['ok'])) {
        // 429（42904）：同一 IP 在主機設定的時間窗（QUERY_MIRROR_IP_SECONDS，預設 2 小時）內已經呼叫到上限（QUERY_MIRROR_IP_TIMES，預設 200 次）
        throw new RuntimeException('/txapi/admin_download/mirror 失敗：' . ($list['error'] ?? 'HTTP ' . ($list['_http'] ?? '?'))
                                   . (isset($list['retryAfter']) ? '（' . $list['retryAfter'] . ' 秒後才能再同步）' : ''));
    }
    tdxLog(sprintf('mirror：主機上 %d 個存檔（%.1f MB），清單內還沒存檔 %d 個；本機資料根目錄 %s', $list['summary']['stored'],
                   $list['summary']['bytes'] / 1048576, $list['summary']['missing'], $root));
    $want = [];
    $got = 0;
    $same = 0;
    $bytes = 0;
    // 同步進行中的標記（與網站 download.php 的 downloadSyncMarkFile 同一個檔）：標記存在時查詢不自動重建轉乘群組，
    // 避免用新舊混雜的資料重建；同步完成才刪除（中途失敗就留著，超過 DOWNLOAD_SYNC_MARK_EXPIRE 秒沒更新視為放棄）
    $mark = $root . '/download/tdx.syncing';
    if (!$dry) {
        @mkdir($root . '/download', 0755, true);
        @touch($mark);
    }
    foreach ($list['items'] as $it) {
        // 路徑只接受 download/tdx/ 底下、不含 ..（不信任回應內容寫到別處）
        $rel = (string) $it['file'];
        if (strncmp($rel, 'download/tdx/', 13) !== 0 || strpos($rel, '..') !== false || substr($rel, -5) !== '.json') {
            throw new RuntimeException('清單裡的路徑不合法：' . $rel);
        }
        $dest = $root . '/' . $rel;
        $want[$dest] = true;
        $local = is_file($dest) && filesize($dest) === (int) $it['size'] && sha1_file($dest) === $it['sha1'];
        if ($local) {
            if (filemtime($dest) !== (int) $it['mtime'] && !$dry) {
                touch($dest, (int) $it['mtime']);
            }
            $same++;
            continue;
        }
        if (time() > $deadline) {
            throw new RuntimeException('超過時間上限，同步尚未完成（再執行一次會接著同步）');
        }
        if ($dry) {
            tdxLog('mirror：（dry-run）要下載 ' . $it['path']);
            $got++;
            $bytes += $it['size'];
            continue;
        }
        $r = tdxDownloadFile($site, $key, ['action' => 'admin_download', 'func' => 'mirror', 'service' => 'tdx', 'path' => $it['path']], $dest);
        if ($r['http'] !== 200) {
            throw new RuntimeException('下載失敗 ' . $it['path'] . '：HTTP ' . $r['http'] . ' ' . ($r['body'] ?? ''));
        }
        if (sha1_file($dest) !== ($r['headers']['x-mirror-sha1'] ?? $it['sha1'])) {
            @unlink($dest);
            throw new RuntimeException('下載內容的 sha1 不符（傳輸中斷或主機剛好在更新）：' . $it['path']);
        }
        touch($dest, (int) ($r['headers']['x-mirror-mtime'] ?? $it['mtime']));
        @touch($mark);
        $got++;
        $bytes += filesize($dest);
        tdxLog(sprintf('mirror：已下載 %s（%.1f MB）', $it['path'], filesize($dest) / 1048576));
    }
    $pruned = [];
    if (!empty($opt['prune']) && is_dir($root . '/download/tdx')) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/download/tdx', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = str_replace('\\', '/', $f->getPathname());
            if ($f->isFile() && substr($p, -5) === '.json' && !isset($want[$p])) {
                $pruned[] = substr($p, strlen($root) + 1);
                if (!$dry) {
                    unlink($p);
                }
            }
        }
        tdxLog('mirror：' . ($dry ? '（dry-run）要刪除' : '刪除') . '主機清單沒有的本機檔案 ' . count($pruned) . ' 個');
    }
    if (!$dry) {
        @unlink($mark);
    }
    tdxLog(sprintf('mirror：%s %d 個（%.1f MB），本機已相同 %d 個', $dry ? '（dry-run）要下載' : '下載', $got, $bytes / 1048576, $same));
    $res = ['root' => $root, 'stored' => $list['summary']['stored'], 'downloaded' => $got, 'unchanged' => $same, 'bytes' => $bytes,
            'pruned' => $pruned, 'hostMissing' => $list['missing'], 'hostSqlite' => $list['sqlite'] ?? null, 'dryRun' => $dry];
    if (!empty($opt['build']) && !$dry) {
        // 在本機載入網站程式，依新的來源檔重建 finder 資料庫（和主機的 /txapi/admin_download_to_sqlite/build 相同）
        if (is_string($opt['dir'] ?? null) && rtrim($opt['dir'], '/') !== rtrim(appEnvPath(), '/')) {
            throw new RuntimeException('--build 只能用在本機網站的資料根目錄（--dir 指到別處時請在該環境另外重建）');
        }
        $libs = __DIR__ . '/../../../../libs';
        foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $lib) {
            require_once $libs . '/' . $lib;
        }
        $t = microtime(true);
        $e = finderDbEnsure();
        $res['localSqlite'] = ['rebuilt' => !empty($e['rebuilt']), 'seconds' => round(microtime(true) - $t, 1)];
        tdxLog('mirror：本機 finder 資料庫' . (!empty($e['rebuilt']) ? sprintf('已重建（%.1f 秒）', microtime(true) - $t) : '已是最新，不必重建'));
        // 轉乘群組、連結與里程（資料沒變就不做；沒有 --build 時第一次查詢自動重建）
        $t = microtime(true);
        $g = transferEnsureGroups(true);
        $res['localGroups'] = $g + ['seconds' => round(microtime(true) - $t, 1)];
        if (!empty($g['error'])) {
            throw new RuntimeException('本機轉乘群組重建失敗：' . $g['error']);
        }
        tdxLog('mirror：本機轉乘群組' . (!empty($g['rebuilt']) ? sprintf('已重建（%.1f 秒）', microtime(true) - $t) : '已是最新，不必重建'));
    }
    return $res;
}

/** 產生檔（custom/libs/txapi/transfer/data/）的 sha256：/txapi/admin_transfer/history；檔名 => sha256 */
function pipelineGeneratedSha(TdxSite $site)
{
    $j = $site->get(['action' => 'admin_transfer', 'func' => 'history'], true);
    if (empty($j['ok'])) {
        throw new RuntimeException('/txapi/admin_transfer/history 失敗：' . ($j['error'] ?? ''));
    }
    $out = [];
    foreach ($j['files'] ?? [] as $f) {
        $out[$f['file']] = $f['sha256'] ?? null;
    }
    return $out;
}

/** 階段 groups：重建轉乘群組、連結紀錄與里程（/txapi/admin_transfer/build_groups，內容沒變不重寫）；回傳摘要 */
function pipelineGroups(TdxSite $site)
{
    $before = pipelineGeneratedSha($site);
    $b = $site->get(['action' => 'admin_transfer', 'func' => 'build_groups'], true, 600);
    if (empty($b['ok'])) {
        throw new RuntimeException('/txapi/admin_transfer/build_groups 失敗：' . ($b['error'] ?? ''));
    }
    $diff = $b['diff'] ?? [];
    tdxLog(sprintf('groups：轉乘群組 %s（新增 %d、刪除 %d、改變 %d；無法對應的車站 %d）', !empty($b['unchanged']) ? '沒有變動' : '已更新',
                   count($diff['added'] ?? []), count($diff['removed'] ?? []), count($diff['changed'] ?? []), count($b['Unresolved'] ?? [])));
    $lk = $b['links'] ?? [];
    tdxLog(sprintf('groups：轉乘連結 %d 筆；新加入 %d、人工排除 %d、沒再偵測到 %d', $lk['total'] ?? 0, count($lk['added'] ?? []),
                   count($lk['excluded'] ?? []), count($lk['notDetected'] ?? [])));
    foreach ($lk['added'] ?? [] as $k) {
        tdxLog('groups：  新加入 ' . $k);
    }
    $res = ['groupsChanged' => empty($b['unchanged']), 'linksAdded' => $lk['added'] ?? [], 'linksNotDetected' => $lk['notDetected'] ?? []];
    // 產生檔在主機的 custom/libs/txapi/transfer/data/（不進版控）；有變動時舊版自動留在 history/，可用 /txapi/admin_transfer/restore 換回
    $res['changedFiles'] = [];
    foreach (pipelineGeneratedSha($site) as $file => $sha) {
        if (($before[$file] ?? null) !== $sha) {
            $res['changedFiles'][] = $file;
        }
    }
    tdxLog($res['changedFiles'] ? 'groups：產生檔已更新（舊版在 history/）：' . implode('、', $res['changedFiles']) : 'groups：產生檔沒有變動');
    return $res;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    list($stages, $opt) = tdxArgs($argv);
    $stages = array_map(function ($st) { return $st === 'learn' ? 'groups' : $st; }, $stages);   // 舊名
    $bad = array_diff($stages, PIPELINE_STAGES);
    if (!$stages || $bad) {
        fwrite(STDERR, ($bad ? '不認得的階段：' . implode(', ', $bad) . "\n" : '') . "用法：TDX_BASE=<站址> TDX_PAT=<後臺 PAT> php pipeline.php <download|groups|mirror …> [--build] [--prune] [--dry-run] [--dir=PATH] [--base=URL]\n");
        exit(2);
    }
    $site = new TdxSite(tdxBase($opt), tdxCredential($opt));
    $deadline = time() + 60 * (int) ($opt['max-minutes'] ?? 180);
    $summary = ['startedAt' => date('c'), 'base' => $site->base, 'stages' => []];
    $code = 0;
    foreach ($stages as $st) {
        $t0 = microtime(true);
        tdxLog("== 階段 $st 開始");
        try {
            $r = $st === 'download' ? pipelineDownload($site, $deadline)
               : ($st === 'mirror' ? pipelineMirror($site, tdxCredential($opt), $opt, $deadline) : pipelineGroups($site));
            $r['ok'] = true;
        } catch (Throwable $e) {
            $r = ['ok' => false, 'error' => $e->getMessage()];
            $code = 1;
        }
        $r['seconds'] = round(microtime(true) - $t0, 1);
        $summary['stages'][$st] = $r;
        tdxLog("== 階段 $st " . ($r['ok'] ? '完成' : '失敗：' . $r['error']));
        if (!$r['ok']) {
            break;   // 前一個階段失敗就不做下一個
        }
    }
    $summary['finishedAt'] = date('c');
    echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit($code);
}
