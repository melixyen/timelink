<?php
/**
 * 查詢途中建檔的共同流程（libs/rebuild.php）：同時有好幾個人要用時只建一次、舊的能用就先用、等太久會放棄、
 * 建到一半當掉不會卡住；最後檢查程式裡沒有別的地方自己寫鎖或直接寫檔。只用系統暫存目錄，不動網站的資料。
 *
 *   php server/agent/skills/data-pipeline/scripts/rebuild_test.php
 */
$libs = __DIR__ . '/../../../../libs';
$_SERVER['REQUEST_URI'] = '/';
foreach (['config.php', 'http.php', 'sqlite.php'] as $lib) {
    require_once $libs . '/' . $lib;
}

$pass = $fail = 0;
$ok = function ($name, $yes, $got = null) use (&$pass, &$fail) {
    if ($yes) {
        $pass++;
    } else {
        $fail++;
        echo "✗ {$name}\n  " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n";
    }
};
$dir = sys_get_temp_dir() . '/rebuild_test_' . getmypid();
mkdir($dir);
$file = $dir . '/data.json';
$log = $dir . '/built.log';
$sleep = 0.8;
/** 建檔要 0.8 秒；每建一次在記錄檔多一行。$o 蓋過 old、wait */
$do = function ($ver, array $o = []) use ($file, $log, $sleep) {
    return rebuildOnce('test', $file . '.lock', $o + [
        'ready' => function () use ($file, $ver) {
            $j = json_decode((string) @file_get_contents($file), true);
            return ($j['ver'] ?? null) === $ver ? $j : null;
        },
        'build' => function () use ($file, $log, $ver, $sleep) {
            file_put_contents($log, "x\n", FILE_APPEND);
            usleep((int) ($sleep * 1e6));
            $j = ['ver' => $ver, 'pid' => getmypid(), 'pad' => str_repeat('x', 300000)];
            rebuildWrite($file, json_encode($j));
            return $j;
        },
        'wait' => 10,
    ]);
};
$built = function () use ($log) { return is_file($log) ? count(file($log)) : 0; };
/** 同時開好幾個行程各跑 $fn($i)，回傳各自的 [結果, 秒] */
$together = function ($n, callable $fn) use ($dir) {
    $kids = [];
    for ($i = 0; $i < $n; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $t = microtime(true);
            try {
                $r = $fn($i);
            } catch (Throwable $e) {
                $r = get_class($e);
            }
            file_put_contents("{$dir}/r{$i}", json_encode([$r, microtime(true) - $t]));
            posix_kill(getmypid(), SIGKILL);   // 不跑到主行程的收尾
        }
        $kids[] = $pid;
    }
    foreach ($kids as $pid) {
        pcntl_waitpid($pid, $st);
    }
    return array_map(function ($i) use ($dir) { return json_decode(file_get_contents("{$dir}/r{$i}"), true); }, range(0, $n - 1));
};

$r = $together(6, function () use ($do) { $j = $do(1); return [$j['ver'], $j['pid'], strlen($j['pad'])]; });
$ok('六個人同時第一次用：只建一次，大家拿到同一份', $built() === 1 && count(array_unique(array_column(array_column($r, 0), 1))) === 1, $r);
$do(1);
$ok('已經有了就不再建', $built() === 1);

$old = function () use ($file) { return ['old' => true] + json_decode(file_get_contents($file), true); };
$r = $together(4, function ($i) use ($do, $old) { usleep($i * 100000); $j = $do(2, ['old' => $old]); return [$j['ver'], !empty($j['old'])]; });
$ok('重建時舊的能用：只有一個人重建，其他人馬上用舊的', $built() === 2 && $r[0][0] === [2, false] && $r[1][0] === [1, true] && max($r[1][1], $r[3][1]) < 0.4, $r);

$no = 0;
$r = $together(3, function ($i) use ($do) { usleep($i * 100000); return $do(3, ['old' => function () { return null; }])['ver']; });
$ok('重建時舊的不能用：等新的，不再建一次', $built() === 3 && array_column($r, 0) === [3, 3, 3], $r);

$r = $together(2, function ($i) use ($do) { usleep($i * 200000); return $do(4, $i ? ['wait' => 0.3] : [])['ver']; });
$ok('等太久就放棄，不再建一次', $built() === 4 && $r[0][0] === 4 && $r[1][0] === 'RebuildBusy' && $r[1][1] < 0.8, $r);

// 正在建的人當掉：鎖自動放開，等的人接手
$pid = pcntl_fork();
if ($pid === 0) {
    $do(5);
    exit;
}
usleep(200000);
posix_kill($pid, SIGKILL);
pcntl_waitpid($pid, $st);
$t = microtime(true);
$ok('建到一半當掉：下一個人接手，舊檔還是完整的', $old()['ver'] === 4 && $do(5)['ver'] === 5 && microtime(true) - $t < $sleep + 0.5);

try {
    rebuildLock($dir . '/a.lock', INF, function () use ($dir) { rebuildLock($dir . '/a.lock', INF, 'time'); });
    $e = null;
} catch (LogicException $e) {
}
$ok('同一個行程再拿同一把鎖會報錯，不會卡死', $e !== null && rebuildHeld() === []);

// 鎖本身出錯（flock 失敗）：一直等的那一方要報錯，不能當成拿到了或做完了（用一個不支援 flock 的檔案系統試）
class RebuildTestNoLock
{
    public $context;
    public function stream_open($path, $mode, $options, &$opened) { return true; }
    public function stream_lock($op) { return false; }
    public function stream_close() {}
    public function url_stat($path, $flags) { return ['mode' => 040755]; }
}
stream_wrapper_register('nolock', 'RebuildTestNoLock');
$ran = false;
try {
    rebuildLock('nolock://d/a.lock', INF, function () use (&$ran) { $ran = true; });
    $e = null;
} catch (RuntimeException $e) {
}
$ok('一直等的拿不到鎖（flock 失敗）會報錯，不會不做事又當成成功', $e !== null && !$ran && rebuildLock('nolock://d/a.lock', 0, 'time') === [false, null] && rebuildHeld() === []);

$n = 0;
$f = function () use (&$n) { $n++; return ['a' => 1.5]; };
$a = [rebuildCache($dir . '/c.json', 's1', $f), rebuildCache($dir . '/c.json', 's1', $f), rebuildCache($dir . '/c.ser', 's1', $f), rebuildCache($dir . '/c.ser', 's2', $f)];
$ok('小檔：來源沒變直接讀，變了才重算', $n === 3 && count(array_unique(array_map('json_encode', $a))) === 1, [$n, $a]);
$say = ini_set('error_log', '/dev/null');
$ok('小檔寫不進去時用這一次算好的', rebuildCache('/proc/no/c.json', 's1', $f) === ['a' => 1.5]);
ini_set('error_log', (string) $say);
$ok('沒有留下暫存檔', glob($dir . '/*.tmp') === [], glob($dir . '/*.tmp'));

// 慣例：會用鎖、會寫檔的地方。新的建檔要用 rebuildOnce／rebuildCache；真的不是「查詢途中建檔」的才加進來，並寫原因
$allow = [
    'rebuild.php' => '共同流程本身', 'config.php' => '站台設定', 'ratelimit.php' => 'TDX 次數紀錄', 'railcache.php' => '轉打 TDX 的快取',
    'tdx.php' => 'TDX token', 'sqlite.php' => '資料庫元件：備份、換回', 'txapi/querylimit.php' => '同時執行數', 'txapi/transport.php' => '後臺：運具開放狀態',
    'txapi/download.php' => '後臺：下載', 'txapi/bus/busdownload.php' => '後臺：下載清單', 'txapi/bus/busextract.php' => '中間檔（在資料庫的鎖裡面做）',
    'txapi/bus/busdb.php' => '建檔失敗的紀錄（在資料庫的鎖裡面寫）', 'txapi/admin/traffic.php' => '流量紀錄', 'txapi/admin/admin.php' => '後臺帳號',
    'txapi/ai/ai.php' => '連線檢查的結果', 'txapi/transfer/settings.php' => '產生檔（在群組的鎖裡面寫）', 'txapi/transfer/transfer.php' => '產生檔（在群組的鎖裡面寫）',
    'txapi/app/journey.php' => '每個起訖各自的結果快取',
];
$bad = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($libs, FilesystemIterator::SKIP_DOTS)) as $x) {
    $p = str_replace('\\', '/', substr($x->getPathname(), strlen($libs) + 1));
    if ($x->getExtension() === 'php' && !isset($allow[$p]) && preg_match('/\b(flock|file_put_contents)\s*\(/', file_get_contents($x->getPathname()))) {
        $bad[] = $p;
    }
}
$ok('沒有別的地方自己寫鎖或直接寫檔（查詢途中建檔一律用 rebuildOnce／rebuildCache）', $bad === [], $bad);

array_map('unlink', glob($dir . '/*'));
rmdir($dir);
echo "{$pass} 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
