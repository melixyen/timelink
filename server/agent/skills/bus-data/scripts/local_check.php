<?php
/**
 * 公車離線資料的本機回歸檢查：要改本機資料（資料庫結構、原始檔、清單檔）才能重現的情境。跑完一律還原（重建資料庫、放回檔案）。
 * 只能對本機開發伺服器跑（會動本機的 sqlite/ 與 download/），外部能測的在 query_check.mjs。
 *
 * 用法（在 server/ 底下；先用 php -S 開本機伺服器）：
 *   TDX_BASE=http://127.0.0.1:8098 TDX_PAT=<後臺 PAT> php agent/skills/bus-data/scripts/local_check.php
 *
 *   TDX_BASE  本機開發伺服器（只接受 127.0.0.1 或 localhost；伺服器要用同一個資料根目錄）
 *   TDX_PAT   後臺 PAT（要有 admin_download 寫入權限）
 *
 * 檢查：時刻範圍、票價驗證（非整數價、還原不符 → 不採用）、緩衝區重疊、環狀路線的上車點、上下車限制、過濾同步不判定完成（partial）、
 * 舊結構不拿來查詢（50320）與查詢自動重建、後臺手動重建、換回時的結構版本檢查（舊結構、未知結構回 409）。
 * 結束碼：全部通過 0，有失敗 1。
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

$base = rtrim((string) getenv('TDX_BASE'), '/');
$pat = (string) getenv('TDX_PAT');
if (!preg_match('#^https?://(127\.0\.0\.1|localhost)(:\d+)?$#', $base) || $pat === '') {
    fwrite(STDERR, "要設 TDX_BASE（本機開發伺服器，例如 http://127.0.0.1:8098）與 TDX_PAT\n");
    exit(1);
}

$passed = 0;
$failed = 0;
function ok($cond, $msg)
{
    global $passed, $failed;
    $cond ? $passed++ : $failed++;
    echo '  ' . ($cond ? '✔' : '✘') . ' ' . $msg . "\n";
}

/** 打本機伺服器：回 [HTTP 狀態, JSON] */
function http($method, $path, array $query = [])
{
    global $base, $pat;
    $ch = curl_init($base . '/txapi/' . $path . ($query ? '?' . http_build_query($query) : ''));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 300,
                            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $pat]]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode((string) $body, true)];
}

/** 把現用的 bus.sqlite 改成舊版結構（v1：沒有 stop.name_key）。先換成獨立的一份，不動到硬連結的備份 */
function makeOldSchema()
{
    $file = SQLITE_DIR . '/' . BUS_DB_NAME . '.sqlite';
    $copy = $file . '.local-check';
    copy($file, $copy);
    rename($copy, $file);
    $db = SqliteDao::open(BUS_DB_NAME);
    $db->exec('ALTER TABLE stop DROP COLUMN name_key');
    $db->meta('schema_version', 1);
    $db->close();
}

function schemaNow()
{
    $db = SqliteDao::open(BUS_DB_NAME, ['readonly' => true]);
    $v = $db->meta('schema_version');
    $db->close();
    return (int) $v;
}

$searchQ = ['q' => '台北'];

echo "1. 時刻範圍（分 00–59、時 00–47）\n";
foreach ([['05:10', 310], ['0510', 310], ['24:30', 1470], ['47:59', 2879], ['48:00', null], ['12:60', null], ['99:99', null], ['', null]] as [$in, $want]) {
    ok(busMinutes($in) === $want, '"' . $in . '" → ' . json_encode(busMinutes($in)) . '（應為 ' . json_encode($want) . '）');
}

echo "2. 票價驗證：價格不是整數、還原不符時不採用\n";
$fare = function ($price) {
    return ['RouteID' => 'X1', 'SubRouteID' => 'X10', 'OperatorID' => '100', 'FarePricingType' => 0,
            'SectionFares' => [['Fares' => [['TicketType' => 1, 'FareClass' => 1, 'Price' => $price]], 'BufferZones' => []]]];
};
$f = busFareFormatTdx('TPE', $fare('15.5'), []);
ok($f['route'][4] === 'unverified' && $f['quality'][0][0] === 'fare_price_invalid', '價格 "15.5"：模組 ' . $f['route'][4] . '，旗標 ' . ($f['quality'][0][0] ?? '—'));
$f = busFareFormatTdx('TPE', $fare('abc'), []);
ok($f['route'][4] === 'unverified', '價格 "abc"：模組 ' . $f['route'][4]);
$f = busFareFormatTdx('TPE', $fare('15'), []);
ok($f['route'][4] !== 'unverified', '價格 "15"：模組 ' . $f['route'][4] . '（照常）');
$f = busFareMarkUnverified($f, 'roundtrip_mismatch');
ok($f['route'][4] === 'unverified' && !$f['section'] && !$f['matrix'] && !$f['raw'], '還原不符：改成 unverified、清掉模組資料列');
$calc = appBusFareCalc(['module' => 'unverified', 'params' => $f['route'][5], 'operator_id' => '100'],
                       ['loc' => ['from' => [0, 1], 'to' => [0, 2]]]);
ok($calc['status'] === 'fare_unverified' && $calc['fares'] === [], '查詢：FareStatus ' . $calc['status'] . '、沒有價格');

echo "3. 緩衝區重疊、環狀路線的上車點、上下車限制\n";
ok(appBusFareZonesOverlap([[3, 5], [5, 7]]) === true, '[3–5] 與 [5–7] 重疊');
ok(appBusFareZonesOverlap([[3, 5], [6, 7]]) === false, '[3–5] 與 [6–7] 不重疊');
$loc = appBusFareLocate([0 => ['seq' => [[1, 'A'], [2, 'B'], [3, 'A'], [4, 'C']]]], 'A', 'C');
ok($loc['from'][1] === 3 && $loc['to'][1] === 4, 'A 出現在站序 1、3，往 C（4）：上車取 ' . $loc['from'][1] . '（應為 3）');
$loc = appBusFareLocate([0 => ['seq' => [[1, 'A'], [2, 'B'], [3, 'C'], [4, 'B']]]], 'A', 'B');
ok($loc['to'][1] === 2, 'B 出現在站序 2、4，從 A（1）：下車取 ' . $loc['to'][1] . '（應為 2）');
// 上下車限制：-1 只可下車、1 只可上車、0 或空可上下車。預期答案依規則寫死：[名稱, 各變體站序, 起, 迄, 預期 [起變體, 起站序, 迄變體, 迄站序] 或 null, 預期原因的參數]
$limits = [
    ['可上下車（0 與空值）', [[[1, 'A', 0], [2, 'B', null]]], 'A', 'B', [0, 1, 0, 2], null],
    ['只可下車的站上車', [[[1, 'A', -1], [2, 'B', 0]]], 'A', 'B', null, 'from'],
    ['只可上車的站下車', [[[1, 'A', 0], [2, 'B', 1]]], 'A', 'B', null, 'to'],
    ['只可上車的站上車、只可下車的站下車', [[[1, 'A', 1], [2, 'B', -1]]], 'A', 'B', [0, 1, 0, 2], null],
    ['環狀：較近的 A（3）只可下車，改用 1', [[[1, 'A', 0], [2, 'B', 0], [3, 'A', -1], [4, 'C', 0]]], 'A', 'C', [0, 1, 0, 4], null],
    ['環狀：較近的 B（2）只可上車，改用 4', [[[1, 'A', 0], [2, 'B', 1], [3, 'C', 0], [4, 'B', 0]]], 'A', 'B', [0, 1, 0, 4], null],
    ['環狀：可上車的 A 在 C 之後', [[[1, 'A', -1], [2, 'C', 0], [3, 'A', 0]]], 'A', 'C', null, 'from／to'],
    ['變體 0 不能上車、變體 1 可以', [[[1, 'A', -1], [2, 'B', 0]], [[1, 'A', 0], [2, 'B', 0]]], 'A', 'B', [1, 1, 1, 2], null],
    ['同變體不能上車時不跨變體湊', [[[1, 'A', -1], [2, 'B', 0]], [[1, 'A', 0], [2, 'D', 0]]], 'A', 'B', null, 'from／to'],
    ['起迄只在不同變體（共同經營）照舊', [[[1, 'A', 0], [2, 'D', 0]], [[1, 'E', 0], [2, 'B', 0]]], 'A', 'B', [0, 1, 1, 2], null],
    ['跨變體也看上下車限制', [[[1, 'A', -1], [2, 'D', 0]], [[1, 'E', 0], [2, 'B', 0]]], 'A', 'B', null, 'from'],
    ['下車站在上車站之前', [[[1, 'B', 0], [2, 'A', 0]]], 'A', 'B', null, 'from／to'],
];
foreach ($limits as [$name, $seqs, $a, $b, $want, $wantParam]) {
    $vs = array_map(function ($s) {
        return ['seq' => $s];
    }, $seqs);
    $loc = appBusFareLocate($vs, $a, $b);
    $got = $loc === null ? null : [$loc['from'][0], $loc['from'][1], $loc['to'][0], $loc['to'][1]];
    $param = $loc === null ? appBusFareLocateReason($vs, $a, $b, 0)[0] : null;
    ok($got === $want && $param === $wantParam, $name . '：' . json_encode($got) . ($param ? '，原因參數 ' . $param : ''));
}

$manifest = busManifestFile();
$manifestBak = $manifest . '.local-check';
$kinRoute = downloadFile('tdx', '/v2/Bus/Route/City/KinmenCounty');
$kinBak = $kinRoute . '.local-check';
$cleanup = function () use ($manifest, $manifestBak, $kinRoute, $kinBak) {
    if (is_file($kinBak)) {
        rename($kinBak, $kinRoute);
    }
    if (is_file($manifestBak)) {
        rename($manifestBak, $manifest);
    }
};

try {
    echo "4. 過濾同步：篩選的項目做完、其他項目還沒同步時不判定完成（partial，不建檔）\n";
    copy($manifest, $manifestBak);
    busManifestUpdate(function (array &$m) {   // 各範圍都算剛查過版本、沒有待抓的：這次不會向 TDX 呼叫
        foreach (array_keys(busScopes()) as $s) {
            $m['scopes'][$s]['checked_at'] = time();
            $m['scopes'][$s]['pending'] = [];
        }
    });
    rename($kinRoute, $kinBak);   // 金門的路線原始檔不見：不過濾的清單還有一項
    [$code, $j] = http('POST', 'admin_download/sync', ['service' => 'tdx', 'transport' => 'bus', 'category' => 'timetable']);
    ok($code === 200 && !empty($j['partial']) && !isset($j['sqlite']),
       'category=timetable：HTTP ' . $code . '，partial=' . json_encode($j['partial'] ?? null) . '，還剩 ' . json_encode($j['remaining_all'] ?? null) . '，' . (isset($j['sqlite']) ? '有建檔' : '沒有建檔'));
    $cleanup();

    echo "5. 舊版結構：有失敗紀錄時回 50320、不重試；原因改變後自動重建\n";
    makeOldSchema();
    busDbSetFailed('local_check: simulated failure', null);
    [$code, $j] = http('GET', 'public_bus_stop/search', $searchQ);
    ok($code === 503 && ($j['errorCode'] ?? null) === 50320, '站牌搜尋：HTTP ' . $code . '，' . ($j['errorCode'] ?? '—'));
    ok(schemaNow() === 1 && !transportUsable('bus')[0], '沒有重試（結構仍是 1），運具判定不可用（init 不列公車）');
    $fj = json_decode(file_get_contents(BUS_DB_FAILED_FILE), true);
    $fj['stale']['TPE'] .= '; source changed: local_check';
    file_put_contents(BUS_DB_FAILED_FILE, json_encode($fj, JSON_UNESCAPED_UNICODE));
    [$code] = http('GET', 'public_bus_stop/search', $searchQ);
    ok($code === 200 && schemaNow() === BUS_DB_SCHEMA_VERSION && !is_file(BUS_DB_FAILED_FILE), '原因改變後查一次：HTTP ' . $code . '，結構 ' . schemaNow() . '，失敗紀錄已刪');

    echo "6. 舊版結構、沒有失敗紀錄：第一次查詢自動重建\n";
    makeOldSchema();
    [$code] = http('GET', 'public_bus_stop/search', $searchQ);
    ok($code === 200 && schemaNow() === BUS_DB_SCHEMA_VERSION, '站牌搜尋：HTTP ' . $code . '，結構 ' . schemaNow());

    echo "7. 後臺手動重建；換回時檢查備份的結構版本\n";
    makeOldSchema();
    [$code, $j] = http('POST', 'admin_download_to_sqlite/build', ['transport' => 'bus']);
    ok($code === 200 && schemaNow() === BUS_DB_SCHEMA_VERSION, '手動重建：HTTP ' . $code . '，結構 ' . schemaNow());
    ok(!empty($j['rebuilt']['bus_net']['ok']), '公車路網檔接著建好：' . json_encode($j['rebuilt']['bus_net'] ?? null));
    [$code, $j] = http('POST', 'admin_download_to_sqlite/rollback', ['transport' => 'bus']);   // 上一版是剛才的 v1
    ok($code === 409 && strpos((string) ($j['error'] ?? ''), 'schema version 1') !== false && !SqliteDao::pinned(BUS_DB_NAME),
       '備份是舊結構：HTTP ' . $code . '，沒有換回');
    http('POST', 'admin_download_to_sqlite/build', ['transport' => 'bus']);   // 備份變成 v2
    $bk = SQLITE_DIR . '/' . BUS_DB_NAME . '_backup.sqlite';
    copy($bk, $bk . '.local-check');   // 換成獨立的一份再改（備份和現用的是硬連結）
    rename($bk . '.local-check', $bk);
    $b = SqliteDao::open(BUS_DB_NAME . '_backup');
    $b->run("DELETE FROM _meta WHERE key = 'schema_version'");
    $b->close();
    [$code, $j] = http('POST', 'admin_download_to_sqlite/rollback', ['transport' => 'bus']);
    ok($code === 409 && strpos((string) ($j['error'] ?? ''), 'unknown') !== false, '備份沒記結構版本：HTTP ' . $code . '，沒有換回');
    http('POST', 'admin_download_to_sqlite/build', ['transport' => 'bus']);
    [$code, $j] = http('POST', 'admin_download_to_sqlite/rollback', ['transport' => 'bus']);
    ok($code === 200 && SqliteDao::pinned(BUS_DB_NAME), '備份是同一結構：HTTP ' . $code . '，已換回並記錄');
    ok(!empty($j['bus_net']['ok']), '換回後公車路網檔也重建：' . json_encode($j['bus_net'] ?? null));
} finally {
    echo "還原\n";
    $cleanup();
    @unlink(BUS_DB_FAILED_FILE);
    $r = busDbBuild();   // 由中間檔重建，同時清掉換回紀錄
    echo '  資料庫已重建（' . $r['seconds'] . " 秒）\n";
}

echo "\n通過 {$passed}，失敗 {$failed}\n";
exit($failed ? 1 : 0);
