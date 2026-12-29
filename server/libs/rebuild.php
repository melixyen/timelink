<?php
/**
 * 查詢途中建檔的共同流程（Melix 2026-12-29）。
 *
 * 離線資料庫、轉乘群組、公車路網檔與整理好的小檔，都是「第一次用到、或來源變了」時當場建。凡是查詢途中可能要建檔的地方，
 * 一律用 rebuildOnce()（只有一個整理結果的小檔用 rebuildCache()），不要自己寫鎖或直接寫檔。流程：
 *
 *   1. 現在的能用（ready）就用，不碰鎖
 *   2. 不能用就搶鎖（不等）。搶到的人再確認一次 ready（別人可能剛建好），還是不行才建（build）
 *   3. 沒搶到＝有人正在建，不會再建一次：
 *      - 舊的那一份完整滿足這次要查的（old）→ 先用舊的，不等
 *      - 不行 → 每 0.25 秒看一次好了沒，最多等 REBUILD_WAIT_SECONDS 秒，超過丟 RebuildBusy（回 503、50325 與 Retry-After）
 *
 * 鎖用 flock：建到一半當掉、逾時被中斷，系統會自動放開，下一個人接手，不會卡住。鎖檔留著不刪。
 * 建檔的人一律先寫暫存檔、寫完整了再換名（rebuildWrite），正在讀的人不會讀到一半的。
 * 後臺、命令列主動更新資料的（同步完成、手動重建、mirror --build）要的是新的：不用舊的，排隊等到輪到自己（wait＝INF）。
 *
 * 不用這個流程的：每一種查詢各自一份的結果快取（app_routes、轉打 TDX 的快取），重算只影響那一個查詢，暫存檔各用各的名稱。
 */

/** 有人正在建、等太久了；$what：在建什麼 */
class RebuildBusy extends RuntimeException
{
}

/** 這個行程拿著哪些鎖：鎖檔 => true */
function &rebuildHeld()
{
    static $held = [];
    return $held;
}

/**
 * 拿到鎖才執行 $fn。$wait：最多等幾秒（0＝不等，INF＝一直等）。回傳 [有沒有拿到鎖, $fn 的回傳值]；例外照常丟出，鎖一定會放。
 * 鎖檔開不了、或 INF 時 flock 失敗丟 RuntimeException；同一個行程已經拿著同一把鎖時丟 LogicException（等下去會卡住自己）
 */
function rebuildLock($file, $wait, callable $fn)
{
    $held = &rebuildHeld();
    if (isset($held[$file])) {
        throw new LogicException('rebuildLock 不能重入：' . basename($file));
    }
    if (!is_dir(dirname($file))) {
        @mkdir(dirname($file), 0755, true);
    }
    $fp = @fopen($file, 'c');
    if (!$fp) {
        throw new RuntimeException('無法開啟鎖檔 ' . basename($file) . '（目錄要可寫）');
    }
    try {
        $end = microtime(true) + $wait;
        while (!flock($fp, $wait === INF ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            // 一直等的拿不到鎖不是別人在建，是鎖本身出錯：丟出來，不能當成做完了（後臺會回報成功）
            if ($wait === INF) {
                throw new RuntimeException('無法取得鎖 ' . basename($file));
            }
            if (microtime(true) >= $end) {
                return [false, null];
            }
            usleep(250000);
        }
        $held[$file] = true;
        try {
            clearstatcache();
            return [true, $fn()];
        } finally {
            unset($held[$file]);
            flock($fp, LOCK_UN);
        }
    } finally {
        fclose($fp);
    }
}

/**
 * 需要時建檔，同時只有一個人建。$do：
 *   ready  現在這一份能用就回它，不能用回 null（會呼叫好幾次，要重新看檔案）
 *   build  建好並回傳
 *   old    （可省略）有人正在建時：舊的那一份完整滿足這次要查的就回它，不行回 null
 *   wait   （可省略）最多等幾秒，預設 REBUILD_WAIT_SECONDS
 */
function rebuildOnce($what, $lockFile, array $do)
{
    $r = $do['ready']();
    if ($r !== null) {
        return $r;
    }
    $make = function () use ($do) {
        return $do['ready']() ?? $do['build']();
    };
    if (isset($do['old'])) {
        list($got, $r) = rebuildLock($lockFile, 0, $make);
        if ($got) {
            return $r;
        }
        $r = $do['old']();
        if ($r !== null) {
            return $r;
        }
    }
    list($got, $r) = rebuildLock($lockFile, $do['wait'] ?? max(0, (int) REBUILD_WAIT_SECONDS), $make);
    if (!$got) {
        throw new RebuildBusy($what);
    }
    return $r;
}

/** 離線資料庫（$status：finderDbStatus、busDbStatus 的回傳）舊的那一份能不能先用：在，而且過期只是因為來源檔有變（結構、資料表都還對） */
function rebuildOldOk(array $status)
{
    if (!$status['exists']) {
        return false;
    }
    foreach ($status['stale'] as $reason) {
        if (strncmp($reason, 'source changed', 14) !== 0) {
            return false;
        }
    }
    return true;
}

/** 先寫暫存檔、寫完整了再換名；回傳是否成功 */
function rebuildWrite($file, $content)
{
    if (!is_dir(dirname($file))) {
        @mkdir(dirname($file), 0755, true);
    }
    $tmp = $file . '.' . getmypid() . '.' . mt_rand() . '.tmp';
    if (@file_put_contents($tmp, $content) === strlen($content) && @rename($tmp, $file)) {
        return true;
    }
    @unlink($tmp);
    return false;
}

/**
 * 從離線資料整理好的小檔（TDX_CACHE_DIR）：$sig 相同就讀檔，不同就用 $fn 重算並存起來（.json 存 JSON，其他用 serialize）。
 * 寫不進去、等太久時就用這一次算好的，不影響查詢
 */
function rebuildCache($file, $sig, callable $fn)
{
    $json = substr($file, -5) === '.json';
    $compute = function () use ($fn) { return ['data' => $fn()]; };
    try {
        return rebuildOnce(basename($file), $file . '.lock', [
            'ready' => function () use ($file, $sig, $json) {
                $s = is_file($file) ? (string) @file_get_contents($file) : '';
                $c = $s === '' ? null : ($json ? json_decode($s, true) : @unserialize($s, ['allowed_classes' => false]));
                return is_array($c) && ($c['sig'] ?? '') === $sig && isset($c['data']) ? $c : null;
            },
            'build' => function () use ($file, $sig, $json, $compute) {
                $c = ['sig' => $sig] + $compute();
                rebuildWrite($file, $json ? json_encode($c) : serialize($c));
                return $c;
            },
        ])['data'];
    } catch (RuntimeException $e) {
        error_log('[rebuild] ' . basename($file) . '：' . $e->getMessage());
        return $compute()['data'];
    }
}
