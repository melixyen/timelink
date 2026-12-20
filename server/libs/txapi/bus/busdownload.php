<?php
/**
 * 公車下載（DEV_SPEC_BUS_INITIAL 第 6 節）：下載清單、DataVersion 檢查、內容指紋、清單檔、更新紀錄，以及 mirror 的附加檔。
 * 打法、額度與存檔比照鐵路（download.php 的 downloadSync、downloadFetch）；這裡只放公車不同的部分。
 *
 * 更新判斷（不帶 force）：
 *   1. 各範圍的 DataVersion 超過 BUS_VERSION_CHECK_SECONDS 沒查就查一次（一次請求）；版本和清單檔記的不同、或原始檔缺少時，
 *      把該範圍要重抓的 API 記進清單檔的 pending（分批同步時接著抓）
 *   2. 抓回來的檔先串流解析一遍（壞檔不換上），再算內容指紋（去掉 UpdateTime、VersionID 的 sha1）：
 *      和既有檔相同就不換檔（sha1 不變，不重抽、不重建、mirror 不重下載），只記新的版本與檢查時間
 * force=1：每個範圍先查一次 DataVersion（記下版本），再把全部 API 列為 pending（仍用內容指紋決定要不要換檔）。
 * 票價（RouteFare）只在 category=fare 時處理：沒有檔的抓；force 時重抓。票價設定是 config 的範圍只在 category=fare&force=1 時試抓。
 *
 * 清單檔 download/tdx.bus.manifest.json：
 *   {version, scopes: {範圍: {data_version, checked_at, pending: [API…], pending_version}},
 *    files: {TDX 路徑: {sha1, fingerprint, size, data_version, fetched_at, changed_at}}}
 * 更新紀錄 download/tdx.bus.log.json：最近 BUS_LOG_KEEP 筆請求（網址、狀態、大小、耗時、額度標頭、結果）
 */

const BUS_MANIFEST_VERSION = 1;
const BUS_API_CATEGORIES = [   // API → 下載清單的分類、標題
    'Route'       => ['route',     '路線'],
    'StopOfRoute' => ['station',   '路線站序'],
    'Schedule'    => ['timetable', '班表'],
    'Operator'    => ['operator',  '業者'],
    'RouteFare'   => ['fare',      '票價'],
];

function busManifestFile()
{
    return DOWNLOAD_DIR . '/tdx.bus.manifest.json';
}

function busLogFile()
{
    return DOWNLOAD_DIR . '/tdx.bus.log.json';
}

function busManifest()
{
    $j = json_decode((string) @file_get_contents(busManifestFile()), true);
    return is_array($j) && (int) ($j['version'] ?? 0) === BUS_MANIFEST_VERSION ? $j + ['scopes' => [], 'files' => []]
        : ['version' => BUS_MANIFEST_VERSION, 'scopes' => [], 'files' => []];
}

/** 鎖住清單檔讀出、交給 $fn 修改、寫回（先寫暫存檔再改名） */
function busManifestUpdate(callable $fn)
{
    if (!is_dir(DOWNLOAD_DIR)) {
        @mkdir(DOWNLOAD_DIR, 0755, true);
    }
    $lock = @fopen(busManifestFile() . '.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    try {
        $m = busManifest();
        $ret = $fn($m);
        $m['extract_version'] = BUS_EXTRACT_VERSION;
        $m['updated_at'] = downloadFmtTime(time());
        $tmp = busManifestFile() . '.' . getmypid() . '.tmp';
        $json = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, busManifestFile())) {
            @unlink($tmp);
            throw new RuntimeException('cannot write ' . basename(busManifestFile()));
        }
        return $ret;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** 更新紀錄加一筆（保留最近 BUS_LOG_KEEP 筆） */
function busLog(array $entry)
{
    $f = busLogFile();
    $fp = @fopen($f, 'c+');
    if (!$fp) {
        return;
    }
    flock($fp, LOCK_EX);
    $log = json_decode((string) stream_get_contents($fp), true);
    $log = is_array($log) ? $log : [];
    $log[] = ['at' => downloadFmtTime(time())] + $entry;
    $log = array_slice($log, -max(1, (int) BUS_LOG_KEEP));
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    flock($fp, LOCK_UN);
    fclose($fp);
}

// ================================================================
// 下載清單

/** downloadCatalogBuild 用：每個範圍的 Route、StopOfRoute、Schedule、Operator 與 RouteFare */
function busDownloadCatalog(callable $add)
{
    foreach (busScopes() as $code => $sc) {
        foreach (BUS_API_CATEGORIES as $api => [$cat, $title]) {
            $extra = ['group_name' => $sc['name'], 'scope' => $code, 'api' => $api];
            $desc = 'TDX ' . $api . '（' . $sc['name'] . '）';
            if ($api === BUS_FARE_API) {
                // 票價只在 category=fare 時抓；設定是 config 的範圍平常不抓（只在 category=fare&force=1 時試抓）
                $extra['on_demand'] = true;
                $extra['optional'] = !busFareNeedsTdx($code);
                $desc .= $extra['optional'] ? '；票價由設定檔決定，只在 category=fare&force=1 時試抓' : '；只在 category=fare 時抓';
            }
            $add(busTdxPath($api, $code), $code, $cat, $title . '（' . $sc['name'] . '）', $desc, $extra);
        }
    }
}

/** 下載清單的「過期」：原始檔不存在，或清單檔記在 pending（版本變了、還沒重抓） */
function busDownloadNeedsFetch($path, $cfg)
{
    if (!is_file(downloadFile('tdx', $path))) {
        return empty($cfg['on_demand']);
    }
    $st = busManifest()['scopes'][$cfg['scope']] ?? [];
    return in_array($cfg['api'], $st['pending'] ?? [], true);
}

// ================================================================
// 同步

/**
 * 這次同步要做的事（依清單順序）：['kind' => 'check'|'fetch', 'path', 'cfg', 'transport' => 'bus', 'scope']。
 * $cfgs：已依 group、category 篩過的清單（path => cfg）；$since：force 時本次同步的開始時間
 */
function busDownloadTodo(array $cfgs, $force, $since, $category)
{
    $m = busManifest();
    $now = time();
    $byScope = [];
    foreach ($cfgs as $path => $cfg) {
        $byScope[$cfg['scope']][$cfg['api']] = [$path, $cfg];
    }
    $todo = [];
    foreach ($byScope as $scope => $apis) {
        $st = $m['scopes'][$scope] ?? [];
        if (strcasecmp($category, 'fare') === 0) {
            foreach ($apis as $api => [$path, $cfg]) {
                $f = $m['files'][$path] ?? [];
                $old = $force ? (int) ($f['fetched_at'] ?? 0) < $since : !is_file(downloadFile('tdx', $path));
                if ($old && (empty($cfg['optional']) || $force)) {
                    $todo[] = ['kind' => 'fetch', 'path' => $path, 'cfg' => $cfg, 'transport' => 'bus', 'scope' => $scope];
                }
            }
            continue;
        }
        $checked = (int) ($st['checked_at'] ?? 0);
        $due = $force ? $checked < $since : $now - $checked >= BUS_VERSION_CHECK_SECONDS;
        $pending = array_values(array_intersect($st['pending'] ?? [], array_keys($apis)));
        if ($due && !($pending && !$force)) {
            $todo[] = ['kind' => 'check', 'path' => '/v2/Bus/DataVersion/' . busScopes()[$scope]['path'], 'cfg' => ['level' => 'basic'],
                       'transport' => 'bus', 'scope' => $scope];
            continue;
        }
        foreach ($apis as $api => [$path, $cfg]) {
            // pending 的，以及不在 pending 但原始檔不見了的（不必等下一次查版本）
            if (in_array($api, $pending, true) || (empty($cfg['on_demand']) && !is_file(downloadFile('tdx', $path)))) {
                $todo[] = ['kind' => 'fetch', 'path' => $path, 'cfg' => $cfg, 'transport' => 'bus', 'scope' => $scope];
            }
        }
    }
    return $todo;
}

/**
 * 查一個範圍的 DataVersion（一次請求），決定要重抓哪些 API（記進清單檔的 pending）：
 * 版本變了或 force 時全部（Route、StopOfRoute、Schedule、Operator），否則只有缺少的原始檔
 */
function busDownloadCheck($scope, $force)
{
    $path = '/v2/Bus/DataVersion/' . busScopes()[$scope]['path'];
    $ver = null;
    $t0 = microtime(true);
    $r = downloadFetch('tdx', $path, ['level' => 'basic'], ['accept' => function ($tmp) use (&$ver) {
        $j = json_decode((string) @file_get_contents($tmp), true);
        if (!is_array($j) || !isset($j['VersionID'])) {
            return 'no VersionID';
        }
        $ver = (int) $j['VersionID'];
        return 'keep';
    }]);
    $out = ['kind' => 'check', 'scope' => $scope] + $r;
    if ($r['ok']) {
        $out += busManifestUpdate(function (array &$m) use ($scope, $ver, $force) {
            $st = $m['scopes'][$scope] ?? [];
            $old = $st['data_version'] ?? null;
            $pending = [];
            foreach (BUS_BASE_APIS as $api) {
                if ($force || $old !== $ver || !is_file(busRawFile($api, $scope))) {
                    $pending[] = $api;
                }
            }
            $st['checked_at'] = time();
            $st['pending'] = $pending;
            $st['pending_version'] = $ver;
            if (!$pending) {
                $st['data_version'] = $ver;
            }
            $m['scopes'][$scope] = $st;
            return ['data_version' => $ver, 'previous_version' => $old, 'pending' => $pending];
        });
    }
    busLog(['kind' => 'check', 'scope' => $scope, 'url' => $path, 'status' => $r['ok'] ? 200 : $r['status'], 'secs' => round(microtime(true) - $t0, 2),
            'ratelimit' => $r['ratelimit'] ?? null, 'result' => $r['ok'] ? ['version' => $ver, 'pending' => $out['pending']] : $r['error']]);
    return $out;
}

/**
 * 抓一個原始檔：串流解析一遍（壞檔不換上），內容指紋和既有的相同就不換檔。成功後更新清單檔（pending 拿掉；全部抓完記新版本）
 */
function busDownloadFetch($path, array $cfg)
{
    $scope = $cfg['scope'];
    $api = $cfg['api'];
    $file = downloadFile('tdx', $path);
    $m = busManifest();
    $prev = $m['files'][$path] ?? [];
    $fp = null;
    $count = null;
    $t0 = microtime(true);
    $r = downloadFetch('tdx', $path, $cfg, ['accept' => function ($tmp) use ($file, $prev, &$fp, &$count) {
        try {
            $count = busJsonEach($tmp, function () {});
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        $fp = busJsonFingerprint($tmp);
        $old = $prev['fingerprint'] ?? (is_file($file) ? busJsonFingerprint($file) : null);
        return $old === $fp && is_file($file) ? 'keep' : null;
    }]);
    if ($r['ok']) {
        $r += busManifestUpdate(function (array &$m) use ($path, $scope, $api, $file, $fp, $r) {
            $st = $m['scopes'][$scope] ?? [];
            $f = $m['files'][$path] ?? [];
            clearstatcache(true, $file);
            if ($r['replaced'] || empty($f['sha1'])) {
                $f['sha1'] = sha1_file($file);
                $f['size'] = filesize($file);
                $f['changed_at'] = time();
            }
            $f['fingerprint'] = $fp;
            $f['fetched_at'] = time();
            $f['data_version'] = $st['pending_version'] ?? $st['data_version'] ?? null;
            $m['files'][$path] = $f;
            if (isset($st['pending'])) {
                $st['pending'] = array_values(array_diff($st['pending'], [$api]));
                if (!$st['pending'] && isset($st['pending_version'])) {
                    $st['data_version'] = $st['pending_version'];
                }
                $m['scopes'][$scope] = $st;
            }
            return ['changed' => $r['replaced']];
        });
    }
    busLog(['kind' => 'fetch', 'scope' => $scope, 'api' => $api, 'url' => $path, 'status' => $r['ok'] ? 200 : $r['status'],
            'size' => $r['size'] ?? null, 'records' => $count, 'secs' => round(microtime(true) - $t0, 2), 'ratelimit' => $r['ratelimit'] ?? null,
            'result' => $r['ok'] ? ($r['replaced'] ? 'changed' : 'same content') : $r['error']]);
    return $r + ['records' => $count];
}

// ================================================================
// mirror

/**
 * mirror 附加的檔（不在下載清單、但本機同步時要一起帶）：各範圍的中間檔，最後是清單檔。
 * 回傳 mirror 路徑 => 檔案（相對資料根目錄的 file 由 download/ 開頭）
 */
/**
 * admin_download/status 的公車部分：各範圍的 DataVersion、上次檢查時間、待抓的 API（清單檔），與更新紀錄最後 log 筆
 * （參數 log，預設 BUS_STATUS_LOG_DEFAULT，上限 BUS_LOG_KEEP；新的在前）
 */
function busDownloadStatus()
{
    $m = busManifest();
    $scopes = [];
    foreach (busScopes() as $code => $sc) {
        $st = $m['scopes'][$code] ?? [];
        $scopes[] = ['scope' => $code, 'name' => $sc['name'], 'path' => $sc['path'], 'data_version' => $st['data_version'] ?? null,
                     'pending_version' => $st['pending_version'] ?? null, 'pending' => $st['pending'] ?? [],
                     'checked_at' => isset($st['checked_at']) ? downloadFmtTime((int) $st['checked_at']) : null,
                     'check_due' => time() - (int) ($st['checked_at'] ?? 0) >= BUS_VERSION_CHECK_SECONDS];
    }
    $n = max(0, min((int) BUS_LOG_KEEP, (int) ($_GET['log'] ?? BUS_STATUS_LOG_DEFAULT)));
    $log = json_decode((string) @file_get_contents(busLogFile()), true);
    $log = is_array($log) ? $log : [];
    return ['bus' => ['scopes' => $scopes, 'manifest_updated_at' => $m['updated_at'] ?? null,
                      'version_check_seconds' => BUS_VERSION_CHECK_SECONDS, 'log_total' => count($log),
                      'log' => $n ? array_reverse(array_slice($log, -$n)) : []]];
}

function busMirrorFiles()
{
    $out = [];
    foreach (array_keys(busScopes()) as $s) {
        $out['/extract/bus/' . $s] = busExtractFile($s);
    }
    $out['/manifest/bus'] = busManifestFile();
    return $out;
}
