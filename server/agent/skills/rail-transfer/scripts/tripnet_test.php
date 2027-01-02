<?php
/**
 * 旅程「鐵路＋公車一起找」的測試（libs/txapi/app/tripnet.php，接在 trips.php 的 appTripsCompute）。
 * 用本機的離線資料（鐵路和公車都要有），不連網路；只檢查規則，不寫死哪一班車，資料更新後照樣能跑。改了 tripnet.php、busruns.php 或 trips.php 就跑一次。
 *
 *   php agent/skills/rail-transfer/scripts/tripnet_test.php        （在 server/ 執行；有失敗時結束代碼 1）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
// --cheaper <設定=值>：另外開的程序，改一個設定再查一次，印出方案（下面的超時檢查用）
if (($argv[1] ?? '') === '--cheaper') {
    list($k, $v) = explode('=', $argv[2]);
    define($k, (int) $v);
}
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

if (($argv[1] ?? '') === '--cheaper') {
    list(, , , $a, $b, $by, $t, $day) = $argv;
    $q = ['from' => appTripsEndCode($a), 'to' => appTripsEndCode($b), 'rail' => true, 'bus' => true, 'week' => 3, 'date' => null, 'by' => $by, 'search' => (int) $t, 'start' => null, 'end' => null,
          'sort' => $by === 'arr' ? 'late' : 'arrival', 'extra' => 0, 'limit' => 10, 'max_transfers' => null, 'r' => null, 'routes' => [], 'day' => $day === '' ? null : $day];
    echo json_encode(array_map(function ($j) {
        return [$j['route'] . '@' . $j['DepartureTime'] . '-' . $j['ArrivalTime'], in_array('bus', array_column($j['Legs'], 'Mode'), true)];
    }, appTripsCompute($q, appPlanEnv())[0]['journeys']));
    exit;
}

$fail = 0;
$count = 0;
function ok($what, $yes, $detail = null)
{
    global $fail, $count;
    $count++;
    if (!$yes) {
        $fail++;
        echo "✗ {$what}" . ($detail === null ? '' : "\n  " . json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
    }
}

/* 服務日沒有 ServiceDay（weekmask 是 NULL）也沒有特殊日期：appBusRunStarts 當成每天都開，哪幾個小時有車也要一樣（不讀資料） */
$x = ['lag' => ['0|0' => [1 => 0, 2 => 5]], 'offs' => [], 'span' => [], 'rows' => [0 => [0 => [['on' => 'S1', 'dep' => [420, 480, 540], 'offset' => null]]]],
      'svc' => ['S1' => ['service_id' => 'S1', 'weekmask' => null, 'special' => null]]];
ok('沒有服務日資料的班次：哪幾個小時有車和發車時刻一致', count(appBusRunStarts($x, 0, 0, 1, '2026-12-28')) === 3 && appBusRunHours($x, 0, 0, 1) === (1 << 7 | 1 << 8 | 1 << 9), appBusRunHours($x, 0, 0, 1));
$x['svc']['S1']['weekmask'] = 2;   // 只有星期一
ok('有服務日資料的照星期幾', appBusRunHours($x, 0, 0, 1) === (1 << 7 | 1 << 8 | 1 << 9) && appBusRunHours($x, 0, 0, 2) === 0, [appBusRunHours($x, 0, 0, 1), appBusRunHours($x, 0, 0, 2)]);

/* 只有一種搭法時補一個備案（appTripNetSpare），不讀資料。每一段寫成 [上車, 下車, 路線]，數字是站牌、文字是車站；時刻是分鐘 */
$fake = (object) ['keys' => ['a|0|0|R1|0', 'b|0|0|R2|0', 'c|0|0|R3|0']];
$way = function ($arr, array $legs, $walk = 5) {
    return ['dep' => 480 * 60, 'arr' => $arr * 60, 'walk' => $walk * 60, 'tail' => 0,
            'legs' => array_map(function ($l) { return ['from' => $l[0], 'to' => $l[1]] + (is_int($l[2]) ? ['bus' => [$l[2], 0, 1]] : ['line' => $l[2]]); }, $legs)];
};
$pick = function (array $list, $spare = true, $back = false) use ($fake) { return array_map(function ($j) { return $j['uses']['line']; }, appTripNetPick($fake, $list, $back, false, $spare)); };
$best = $way(533, [['A', 'X', 'TRA'], [1, 9, 0]]);
$other = $way(550, [['A', 'Y', 'TRA'], [2, 9, 1]]);
ok('備案：在別的車站換車的補一種', $pick([$best, $other]) === ['TRA.R1', 'TRA.R2'], $pick([$best, $other]));
ok('備案：不補時和原來一樣', $pick([$best, $other], false) === ['TRA.R1']);
ok('備案：慢太多的、同一站換車的、多轉兩次的不補', $pick([$best, $way(564, [['A', 'Y', 'TRA'], [2, 9, 1]]), $way(540, [['A', 'X', 'TRA'], [1, 9, 1]]), $way(541, [['A', 'Y', 'TRA'], [2, 3, 1], [3, 4, 2], [4, 9, 1]])]) === ['TRA.R1']);
ok('備案：同站換車的照補', $pick([$best, $way(545, [['A', 'Y', 'TRA'], ['Y', 'Z', 'TRA'], [2, 9, 1]])]) === ['TRA.R1', 'TRA.TRA.R2']);
ok('備案：已經有兩種就不補', count($pick([$best, $way(560, [[5, 9, 2]]), $other])) === 2);
ok('備案：以抵達為準時比出發的時刻', $pick([['dep' => 500 * 60] + $best, ['dep' => 480 * 60] + $other], true, true) === ['TRA.R1', 'TRA.R2'] && $pick([['dep' => 520 * 60] + $best, $other], true, true) === ['TRA.R1']);

/* 又回到同一站的走法（appTripNetReturns）。車站甲、乙在同一個轉乘群組 */
$ret = function (array $legs) use ($way) { return appTripNetReturns($way(600, $legs), ['甲' => [1], '乙' => [1], '丙' => [2]]); };
ok('回頭：出站搭公車繞回同一站再搭車', $ret([['沙崙', '保安', 'TRA'], [1, 2, 0], ['保安', '大橋', 'TRA']]));
ok('回頭：回到同一個轉乘群組的別的車站', $ret([['起', '甲', 'TRA'], [1, 2, 0], ['乙', '迄', 'TRA']]));
ok('回頭：坐回起站、坐回下過車的站牌', $ret([['起', '甲', 'TRA'], ['乙', '起', 'TRA']]) && $ret([[1, 2, 0], [3, 2, 1]]));
ok('沒有回頭：同站換車、同群組走過去換車、只搭一段', !$ret([['起', '甲', 'TRA'], ['甲', '丙', 'TRA']]) && !$ret([['起', '甲', 'TRA'], ['乙', '丙', 'TRTC'], [5, 6, 0]]) && !$ret([[1, 2, 0]]));

$db = appBusDb();

/* 公車路網檔：站序、停靠站和資料庫一樣 */
$net = appBusNet();
mt_srand(7);
$bad = [];
for ($i = 0; $i < 100; $i++) {
    $pt = mt_rand(0, $net->thru - 1);
    list($sub, $dir, $var) = explode('|', $net->keys[$pt]);
    $uids = $db->run('SELECT stop_uid FROM seq WHERE subroute_uid = ? AND direction = ? AND variant = ? ORDER BY seq', [$sub, (int) $dir, (int) $var])->fetchAll(PDO::FETCH_COLUMN);
    $place = appBusNetPlaces($net, $uids);
    $want = array_map(function ($u) use ($place) { return $place[$u] ?? null; }, $uids);
    $got = array_map(function ($x) { return ($x >> 2) - 1; }, appBusNetPattern($net, $pt)[0]);
    // 每個地點也要查得到這個樣式的這一站
    $back = array_filter(array_keys($got), function ($k) use ($net, $got, $pt) { return !in_array($pt << 10 | $k, appBusNetStops($net, $got[$k]), true); });
    if ($got !== $want || $back) {
        $bad[] = [$net->keys[$pt], count($got), count($want)];
    }
}
ok('路網檔的停靠站和資料庫一樣', !$bad, array_slice($bad, 0, 3));

/* 到底站接著開回程（busthru.php）。一條線的站寫成 [站名, 往東幾公尺, 往北幾公尺] */
$line = function (array $l) { return array_map(function ($x) { return ['name_zh' => $x[0], 'lat' => (int) round(2500000 + $x[2] / 1.1132), 'lon' => (int) round(12150000 + $x[1] / 1.1132 / cos(deg2rad(25)))]; }, $l); };
$go = [['起', 0, 0], ['甲', 1000, 0], ['乙', 2000, 0], ['丙', 3000, 200], ['底', 4000, 200]];
ok('沒有對面站牌的可以接續，有對面站牌的到那裡為止', appBusThruReach($line($go), $line([['回一', 4000, -200], ['回二', 3000, -300], ['乙對面', 2000, 60], ['甲', 1000, 300], ['起', 0, 0]])) === [4 => 4, 3 => 4, 2 => 1, 1 => 1, 0 => 1],
   appBusThruReach($line($go), $line([['回一', 4000, -200], ['回二', 3000, -300], ['乙對面', 2000, 60], ['甲', 1000, 300], ['起', 0, 0]])));
ok('去回程走同一條路的：只有折返那一站可以接', appBusThruReach($line($go), $line(array_reverse($go))) === [4 => 4, 3 => 0, 2 => 0, 1 => 0, 0 => 0], appBusThruReach($line($go), $line(array_reverse($go))));
ok('去程終點離回程起點太遠的不接', appBusThruReach($line($go), $line([['遠', 4000, 300 + (int) APP_BUS_THRU_METERS], ['起', 0, 0]])) === []);

/* 路網檔裡接著開回程的樣式：上車的站都在去程、下車的站都在回程，站牌地點和資料庫一樣；分鐘照順序不會倒退，經過底站多了折返的時間 */
$bad = [];
for ($i = 0; $i < 100; $i++) {
    $pt = mt_rand($net->thru, count($net->keys) - 1);
    list($sub, $dir, $var) = explode('|', $net->keys[$pt]);
    list($x, $i0, $m) = array_map('intval', explode('+', $dir));
    $uids = [];
    foreach ([$x, 1 - $x] as $y) {
        $uids[] = $db->run('SELECT stop_uid FROM seq WHERE subroute_uid = ? AND direction = ? AND variant = ? ORDER BY seq', [$sub, $y, (int) $var])->fetchAll(PDO::FETCH_COLUMN);
    }
    $all = array_slice(array_merge(...$uids), $i0);
    $place = appBusNetPlaces($net, $all);
    list($got, $sec, $n) = appBusNetPattern($net, $pt);
    $wrong = count($uids[0]) !== $m || $sec[$m - $i0] - $sec[$m - $i0 - 1] < (int) APP_BUS_RUN_TURN_MINUTES * 60;
    foreach ($got as $k => $z) {
        $wrong = $wrong || ($z && (($z >> 2) - 1 !== ($place[$all[$k]] ?? null) || ($z & 3) !== ($k + $i0 < $m ? 1 : 2))) || ($k && $sec[$k] < $sec[$k - 1]);
    }
    if ($wrong) {
        $bad[] = $net->keys[$pt];
    }
}
ok('路網檔：接著開回程的樣式', $net->thru < count($net->keys) && !$bad, array_slice($bad, 0, 5));

/* 哪幾個小時有車：班次推算得到的每一班都要落在有車的小時裡（少算會漏掉方案），沒有資料的整天都算 */
$bad = [];
$day = new DateTimeImmutable('today', new DateTimeZone('Asia/Taipei'));
$c = appTripNetClock([], $net, $day, 0);
$week = (int) $day->format('w');
for ($i = 0; $i < 300; $i++) {
    $pt = mt_rand(0, count($net->keys) - 1);
    $n = mt_rand(0, 6);
    $r = appTripNetRuns($c, $pt, $n);
    $at = $r === null ? [0, 720, 1439] : ($r['span'] ?? $r['at']);
    foreach ($at as $m) {
        // 不等車、也要認得
        if (!appTripNetOpen($net, $pt, $week, ($n * 1440 + $m) * 60, false, 0) || !appTripNetOpen($net, $pt, $week, ($n * 1440 + $m) * 60, true, 0)) {
            $bad[] = [$net->keys[$pt], $n, $m];
        }
    }
}
ok('有班次的小時都算有車', !$bad, array_slice($bad, 0, 3));
$set = function ($h) { return (object) ['hours' => [0, 0, 1 << $h, 0, 0, 0, 0]]; };    // 只有星期二第 $h 時有車
ok('那個小時前後才算有車', appTripNetOpen($set(8), 0, 2, 7 * 3600) && !appTripNetOpen($set(8), 0, 2, 5 * 3600) && !appTripNetOpen($set(8), 0, 2, 10 * 3600)
    && appTripNetOpen($set(8), 0, 2, 10 * 3600, true) && !appTripNetOpen($set(8), 0, 3, 7 * 3600));
ok('前一天開到凌晨的、隔天的也算', appTripNetOpen($set(25), 0, 3, 3600) && appTripNetOpen($set(0), 0, 1, 23 * 3600) && !appTripNetOpen($set(25), 0, 2, 3600));

/* 兩端都是車站：鐵路明顯很慢、又不太遠時才找公車 */
$p = function ($km) { return ['pos' => [25 + $km / 111.195, 121.5]]; };
$min = function ($km) { return APP_TRIPS_BUS_RAIL_MIN + APP_TRIPS_BUS_RAIL_PER_KM * $km; };
$near = min(10, (float) APP_TRIPS_BUS_RAIL_KM / 2);
ok('鐵路夠快時不找公車', !appTripsRailSlow($p(0), $p($near), $min($near) - 1));
ok('鐵路很慢時找公車', appTripsRailSlow($p(0), $p($near), $min($near) + 1));
ok('距離太遠時不找公車', !appTripsRailSlow($p(0), $p(APP_TRIPS_BUS_RAIL_KM + 1), 100000));

/* 查詢：明天（避開已經過去的時刻） */
$date = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Taipei')));
$find = function ($a, $b, array $o = []) use ($date) {
    $q = $o + ['from' => appTripsEndCode($a), 'to' => appTripsEndCode($b), 'rail' => true, 'bus' => true, 'week' => (int) $date->format('w'), 'date' => $date->format('Y-m-d'), 'by' => 'dep', 'search' => 555,
               'start' => null, 'end' => null, 'sort' => 'arrival', 'extra' => 0, 'limit' => 10, 'max_transfers' => null, 'r' => null, 'routes' => []];
    return appTripsCompute($q, appPlanEnv())[0]['journeys'];
};
$uses = function (array $j, $bus) {
    return (bool) array_filter($j['Legs'], function ($l) use ($bus) { return $l['Type'] === 'ride' && (($l['Mode'] ?? '') === 'bus') === $bus; });
};
$any = function (array $list, $bus) use ($uses) { return (bool) array_filter($list, function ($j) use ($uses, $bus) { return $uses($j, $bus); }); };
$codes = function (array $list) { return array_map(function ($j) { return $j['route'] . '@' . $j['DepartureTime'] . '-' . $j['ArrivalTime']; }, $list); };
$stop = function ($name, $city) use ($db) {
    $u = $db->run('SELECT s.stop_uid FROM stop s JOIN seq r ON r.stop_uid = s.stop_uid WHERE s.name_zh = ? AND s.stop_uid LIKE ? GROUP BY s.stop_uid ORDER BY COUNT(*) DESC, s.stop_uid LIMIT 1', [$name, $city . '%'])->fetchColumn();
    if (!$u) {
        exit("找不到站牌 {$name}，換一支\n");
    }
    return 'STOP-' . $u;
};

/* 兩端都是車站：鐵路的結果不變，公車只補快 APP_TRIPS_BUS_FASTER 分以上的，和最多一種比列出的都便宜、轉乘也更少、晚 APP_TRIPS_BUS_CHEAPER_LATE 分以內的（國道客運幹線另外算，coach_test.php） */
$slower = function (array $list, $first) use ($uses) { return array_values(array_filter($list, function ($j) use ($uses, $first) { return $uses($j, true) && !isset($j['Trunk']) && $j['ArrivalMinute'] > $first - (int) APP_TRIPS_BUS_FASTER; })); };
$cheaper = function (array $list, $first) use ($slower) {
    $more = $slower($list, $first);
    $rest = array_filter($list, function ($j) use ($more) { return !in_array($j, $more, true) && !isset($j['Trunk']); });
    return count($more) < 2 && !array_filter($more, function ($j) use ($rest, $first) {
        return $j['ArrivalMinute'] > $first + (int) APP_TRIPS_BUS_CHEAPER_LATE || $j['TransferCount'] >= min(array_column($rest, 'TransferCount'))
            || $j['Fare']['Total'] === null || array_filter($rest, function ($x) use ($j) { return ($x['Fare']['Total'] ?? INF) <= $j['Fare']['Total']; });
    });
};
foreach ([['TRA-1000', 'TRA-3300'], ['TRTC-BL12', 'TRTC-R28'], ['TRA-1080', 'TRTC-G01'], ['THSR-1000', 'TYMC-A18']] as list($a, $b)) {
    $rail = $find($a, $b, ['bus' => false]);
    $both = $find($a, $b);
    $bus = array_values(array_filter($both, function ($j) use ($uses) { return $uses($j, true) && !isset($j['Trunk']); }));
    $first = min(array_column($rail, 'ArrivalMinute'));
    ok("{$a}→{$b} 只搭鐵路時沒有公車", !$any($rail, true));
    ok("{$a}→{$b} 鐵路的方案都還在", !array_diff($codes($rail), $codes($both)), array_diff($codes($rail), $codes($both)));
    ok("{$a}→{$b} 補的公車都快夠多，或比較便宜又少轉乘", $cheaper($both, $first), $codes($bus));
}

/* 比較便宜、又少轉乘的公車（固定查星期三）：汐止→木柵在松山轉 66 路（鐵路要轉 2 次以上）；以抵達為準的用南港展覽館→玫瑰中國城 */
foreach ([['TRA-0960', 'TRTC-BR02', 'dep', 1080], ['TRTC-BL23', 'NTALRT-K02', 'arr', 505]] as list($a, $b, $by, $t)) {
    $o = ['by' => $by, 'search' => $t, 'sort' => $by === 'arr' ? 'late' : 'arrival', 'week' => 3, 'date' => null];
    $rail = $find($a, $b, ['bus' => false] + $o);
    $both = $find($a, $b, $o);
    $few = min(array_column($rail, 'TransferCount'));
    $fare = min(array_map(function ($j) { return $j['Fare']['Total']; }, $rail));
    $hit = array_values(array_filter($both, function ($j) use ($uses, $few, $fare) { return $uses($j, true) && $j['TransferCount'] < $few && $j['Fare']['Total'] !== null && $j['Fare']['Total'] < $fare; }));
    ok("{$a}→{$b} {$by} 補一種比較便宜、少轉乘的", count($hit) === 1, $codes($both));
    ok("{$a}→{$b} {$by} 鐵路的方案都還在", !array_diff($codes($rail), $codes($both)));
    $late = !$hit ? INF : ($by === 'arr' ? max(array_column($rail, 'DepartureMinute')) - $hit[0]['DepartureMinute'] : $hit[0]['ArrivalMinute'] - min(array_column($rail, 'ArrivalMinute')));
    ok("{$a}→{$b} {$by} 沒有晚太多", $late <= (int) APP_TRIPS_BUS_CHEAPER_LATE, $late);
}
// 找它時馬上超時（PERCENT=0），結果要和完全不找（LATE=0）一樣，原來比鐵路快的公車也還在。首末班超時的處理不同，也要試
foreach ([['TRA-0960', 'TRTC-BR02', 'dep', 540, ''], ['TRTC-BR21', 'NTMC-Y09', 'arr', 860, ''], ['NTALRT-K05', 'TRTC-BL10', 'dep', 240, 'first'], ['TMRT-G0', 'TRA-3435', 'arr', 1679, 'last']] as $x) {
    list($none, $late) = array_map(function ($set) use ($x) {
        $cmd = array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'memory_limit=128M', '-d', 'log_errors=0', __FILE__, '--cheaper', $set], $x);
        return json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null'), true);
    }, ['APP_TRIPS_BUS_CHEAPER_LATE=0', 'APP_TRIPS_BUS_CHEAPER_PERCENT=0']);
    ok("{$x[0]}→{$x[1]} {$x[4]} 找比較便宜的公車超時，原來的都還在", $none && $late === $none && in_array(true, array_column($none, 1), true), [$none, $late]);
}
$j = function ($few, $fare) { return ['TransferCount' => $few, 'Fare' => ['Total' => $fare]]; };
ok('比較便宜、少轉乘的條件', appTripsCheaper([$j(2, 60), $j(1, 80)], 40, []) === ['within' => 40 + (int) APP_TRIPS_BUS_CHEAPER_LATE, 'few' => 1, 'fare' => 60]);
ok('鐵路直達、票價不全、經由站的分段都不另外找', appTripsCheaper([$j(0, 60), $j(2, 30)], 40, []) === null && appTripsCheaper([$j(1, null)], 40, []) === null && appTripsCheaper([$j(2, 60)], 40, ['cheaper' => false]) === null);

/* 有一端是站牌或座標：全部一起找，至少一種有公車；開關關掉的不出現 */
$xt = $stop('吳興街口', 'TPE');
$ends = [['TRA-0960', $xt], [$stop('捷運公館站', 'TPE'), $stop('捷運景安站', 'NWT')], ['GEO-2504780-12151700', $xt]];
foreach ($ends as list($a, $b)) {
    $list = $find($a, $b);
    ok("{$a}→{$b} 有搭公車的", $any($list, true), $codes($list));
    ok("{$a}→{$b} 只選鐵路時沒有公車", !$any($find($a, $b, ['bus' => false]), true));
    ok("{$a}→{$b} 只選公車時沒有鐵路", !$any($find($a, $b, ['rail' => false]), false));
    ok("{$a}→{$b} 都在查詢時刻以後出發", !array_filter($list, function ($j) { return $j['DepartureMinute'] < 555; }), $codes($list));

    // 每個方案的路由文字拿去「只搭這條路由」再查，要有同一時間到的
    $miss = [];
    foreach ($list as $j) {
        if (in_array(true, array_column($j['Legs'], 'Far'), true)) {
            continue;
        }
        $again = $find($a, $b, ['routes' => [$j['route']], 'search' => null, 'start' => 555, 'end' => 555 + 240]);
        if (!in_array($j['ArrivalMinute'], array_column($again, 'ArrivalMinute'), true)) {
            $miss[] = [$codes([$j]), array_slice($codes($again), 0, 3)];
        }
    }
    ok("{$a}→{$b} 路由文字再查得到同一班", !$miss, $miss);
}

/* 循環線 823：從去程的最後一站接著開回程，直達捷運南港展覽館站，也可以在那裡換捷運 */
$sub = $db->row("SELECT s.subroute_uid FROM subroute s JOIN route r ON r.route_uid = s.route_uid WHERE r.name_zh = '823' AND r.scope = 'NWT' LIMIT 1")['subroute_uid'] ?? '';
$on = function ($name, $dir) use ($db, $sub) { return 'STOP-' . $db->value('SELECT q.stop_uid FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid WHERE q.subroute_uid = ? AND q.direction = ? AND t.name_zh LIKE ? LIMIT 1', [$sub, $dir, $name . '%']); };
list($a, $b) = [$on('新昌市民活動中心', 0), $on('捷運南港展覽館站(南港路)', 1)];
$thru = function (array $list) { return array_values(array_filter($list, function ($j) { return ($j['Legs'][0]['RouteName']['Zh_tw'] ?? '') === '823' && isset($j['Legs'][0]['Through']); })); };
$list = $thru($find($a, $b, ['rail' => false]));
ok('823 新昌市民活動中心→捷運南港展覽館站：直達', $list && $list[0]['TransferCount'] === 0 && $list[0]['Legs'][0]['To']['StationUID'] === $b, $codes($list));
$list = $thru($find($a, 'TRTC-BR22'));
$ride = array_values(array_filter($list, function ($j) use ($uses) { return $uses($j, false); }));
ok('823 到南港展覽館換文湖線', (bool) $ride, $codes($list));
$again = $ride ? $find($a, 'TRTC-BR22', ['routes' => [$ride[0]['route']], 'search' => null, 'start' => 555, 'end' => 795]) : [];
ok('823 換文湖線：路由文字再查得到同一班', $ride && in_array($ride[0]['ArrivalMinute'], array_column($again, 'ArrivalMinute'), true), [$codes($ride), $codes($again)]);
ok('823 對面就有回程站牌的：不坐到底站再繞回來', !$thru($find($on('汐止區行政中心', 0), $b)));

/* 長途：公車只在兩端的生活圈與相鄰的生活圈裡接車站；短程不限制 */
$sides = function ($x, $y) use ($net) {
    $s = appTripNetSides($net, [$x => 0], [$y => 0]);
    return $s === null ? null : array_combine($net->city, $s);
};
ok('同一個生活圈不限制', $sides('TRA-1000', 'TRTC-R28') === null);
ok('相鄰的生活圈不限制', $sides('TRA-1000', 'TRA-1080') === null);
$s = $sides('TRA-1000', 'TRA-3300');
ok('臺北到臺中：兩端與相鄰的算，中間和更遠的不算', $s && [$s['TPE'], $s['TAO'], $s['TXG'], $s['MIA'], $s['HSZ'], $s['KHH']] === [1, 1, 2, 2, 0, 0], $s);
$s = $sides('TRA-1000', 'TRA-1210');
ok('臺北到新竹：桃園兩頭都算', $s && $s['TAO'] === 3, $s);

/* 路網檔記好的「離起站幾分」要和讀資料庫算的一樣 */
$subs = array_values(array_unique(array_map(function ($k) { return strstr($k, '|', true); }, array_filter($net->keys, function ($pt) { return $pt % 25 === 0; }, ARRAY_FILTER_USE_KEY))));
$bad = [];
$same = 0;
foreach (array_chunk($subs, APP_BUS_RUN_BATCH) as $part) {
    $all = appBusRunSubs($part, true);
    foreach ($part as $s) {
        $lags = appBusNetLags($net, $s);
        if ($lags !== null) {
            $lags == $all[$s]['lag'] ? $same++ : $bad[] = $s;
        }
    }
}
appBusRunSubs([], true);
ok('路網檔記好的站間分鐘和資料庫算的一樣', $same > count($subs) / 2 && !$bad, [$same, array_slice($bad, 0, 5)]);

/* 國道客運有逐站時刻的照班表：路網檔（找路由、對時刻）和起訖查詢（appBusOdMinutes）坐幾分鐘一樣 */
$timed = array_values(array_filter(range(0, $net->thru - 1), function ($pt) use ($net) { return substr($net->keys[$pt], -1) === '3'; }));
$bad = [];
$c = appTripNetClock([], $net, $day, 0);
foreach ($timed ? array_rand(array_flip($timed), min(60, count($timed))) : [] as $pt) {
    list($sub, $dir, $var) = explode('|', $net->keys[$pt]);
    $t = appBusRunTimes([$sub])[$sub . '|' . $dir . '|' . $var];
    $seq = array_keys($t);
    $j = count($seq) - 1;
    foreach ([[0, $j], [intdiv($j, 2), $j], [0, max(1, intdiv($j, 2))]] as list($a, $b)) {
        $od = (int) round(appBusOdMinutes(['scope' => 'THB', 'route_type' => APP_BUS_TYPE_FREEWAY], 0, 0, 0, [], [], [['sub' => $sub, 'dir' => $dir, 'var' => $var], $seq[$a], $seq[$b]]));
        if ($a < $b && appTripNetBusMinutes($c, $pt, $a, $b) !== $od) {
            $bad[] = [$net->keys[$pt], $a, $b, $od];
        }
    }
}
appBusRunSubs([], true);
echo '國道客運 ', count(array_filter($net->keys, function ($k) { return substr($k, -1) !== '0'; })), ' 個樣式，照班表的 ', count($timed), " 個\n";
ok('國道客運照班表的車程，兩邊算的一樣', !$bad, array_slice($bad, 0, 5));

/* 終點這一頭的公車：284 直達吳興街口，下車站以後才上車的沒有用 */
$at = appTripNetEnd($net, appTripsEnd(appTripsEndCode($xt), [], appPlanEnv()))['at'];
$tail = appTripNetTail($net, $at);
$direct = $late = [];
foreach (array_keys($at) as $u) {
    foreach (is_int($u) ? appBusNetStops($net, $u) : [] as $x) {
        // 接著開回程的樣式，去程那一段只能上車
        if ($x >> 10 < $net->thru || appBusNetLimit($net, $x >> 10, $x & 1023) !== 1) {
            $direct[$x >> 10] = max($direct[$x >> 10] ?? 0, $x & 1023);
        }
    }
}
foreach ($direct as $pt => $i) {
    if (($tail[$pt] ?? -1) < $i) {
        $late[] = $net->keys[$pt];
    }
}
ok('終點這一頭：直達終點的都在', $direct && !$late, $late);
ok('終點這一頭：也有轉一次才到的，但不是全部的公車', count($tail) > count($direct) && count($tail) < count($net->keys) / 2, [count($direct), count($tail), count($net->keys)]);

/* 路網檔裡少了要查的公車：全部重算再查一次，結果和原來一樣 */
$say = ini_set('error_log', '/dev/null');
$codeOf = function () use ($find, $codes, $xt) { return $codes($find('TRA-0960', $xt)); };
$was = $codeOf();
foreach (['樣式不在檔案裡', '檔案裡的樣式資料庫沒有'] as $case => $what) {
    $now = appBusNet();
    $old = $now->id;
    foreach (array_keys($tail) as $pt) {
        $now->keys[$pt] = 'X' . ($case ? strstr($now->keys[$pt], '|') : $now->keys[$pt]);
    }
    $now->index = $case ? $now->index : null;
    $again = $codeOf();
    ok("{$what}：重算後查得到一樣的", appBusNet()->id !== $old && $again === $was, [$old, appBusNet()->id, array_slice($again, 0, 2)]);
}
ini_set('error_log', (string) $say);
$again = appBusNetRefresh();
ok('路網檔已經是最新的就不重建', $again['ok'] && appBusNet()->saved, $again);

/* 以抵達為準、一段時間、轉乘上限 */
list($a, $b) = $ends[0];
$list = $find($a, $b, ['by' => 'arr', 'search' => 720, 'sort' => 'late']);
ok('以抵達為準：有方案，都在時刻以前到', $list && max(array_column($list, 'ArrivalMinute')) <= 720, $codes($list));
$list = $find($a, $b, ['search' => null, 'start' => 540, 'end' => 660]);
ok('一段時間：有方案，都在時段裡出發', $list && min(array_column($list, 'DepartureMinute')) >= 540 && max(array_column($list, 'DepartureMinute')) <= 660, $codes($list));
foreach ([0, 1] as $n) {
    ok("最多轉乘 {$n} 次", !array_filter($find($a, $b, ['max_transfers' => $n]), function ($j) use ($n) { return $j['TransferCount'] > $n; }));
}

/* 首班、末班：和一般查詢逐個時刻掃過的比，不能比較差；沒有班次資料的公車不算。公車的時刻是推估的，只知道班距的從前面、從後面算會差一次等車的時間 */
$day = function ($a, $b, $which, array $o = []) use ($date) {
    $last = $which === 'last';
    return appTripsCompute($o + ['day' => $which, 'from' => appTripsEndCode($a), 'to' => appTripsEndCode($b), 'rail' => true, 'bus' => true, 'week' => (int) $date->format('w'), 'date' => $date->format('Y-m-d'),
                                 'by' => $last ? 'arr' : 'dep', 'search' => $last ? APP_SERVICE_DAY_END : APP_SERVICE_DAY_START, 'start' => null, 'end' => null, 'sort' => $last ? 'late' : 'arrival', 'extra' => 0, 'limit' => 10,
                                 'max_transfers' => null, 'r' => null, 'routes' => []], appPlanEnv());
};
$known = function (array $list) {
    return array_values(array_filter($list, function ($j) {
        return !in_array('bus', $j['Uncertain'] ?? [], true) && !in_array(true, array_column($j['Legs'], 'Far'), true) && $j['DepartureMinute'] >= APP_SERVICE_DAY_START && $j['ArrivalMinute'] <= APP_SERVICE_DAY_END;
    }));
};
foreach (array_merge($ends, [['TRA-1000', 'TRA-3300'], ['TRA-1000', $stop('九份老街', 'NWT')]]) as list($a, $b)) {
    foreach (['last', 'first'] as $which) {
        $last = $which === 'last';
        list($data, $meta) = $day($a, $b, $which);
        $list = $data['journeys'];
        $at = array_column($list, $last ? 'DepartureMinute' : 'ArrivalMinute');
        $sorted = $at;
        $last ? rsort($sorted) : sort($sorted);
        ok("{$a}→{$b} {$which}：有方案、照時刻排、都在那個營運日、都有班次資料", $list && $at === $sorted && count($known($list)) === count($list) && !isset($meta['no_schedule']) && $meta['complete'] === true, [$meta, $codes($list)]);
        $scan = [];
        foreach ($last ? [1200, 1290, 1350, 1410, 1470, 1530] : [240, 270, 300, 330, 360, 420] as $t) {
            foreach (['dep', 'arr'] as $by) {
                $scan = array_merge($scan, $known($find($a, $b, ['by' => $by, 'search' => $t, 'sort' => $by === 'arr' ? 'late' : 'arrival'])));
            }
        }
        $best = $last ? max(array_column($scan, 'DepartureMinute')) : min(array_column($scan, 'ArrivalMinute'));
        ok("{$a}→{$b} {$which}：逐個時刻掃過，沒有更" . ($last ? '晚' : '早') . '的', $list && ($last ? $best - $at[0] : $at[0] - $best) <= (int) APP_PLAN_BUS_WAIT, [$at[0] ?? null, $best]);
    }
}
$rail = [];
foreach (['last', 'first'] as $which) {
    $back = $which === 'last';
    $x = appJourneysCompute(['from' => 'TRA-1000', 'to' => 'TRA-7000', 'extra' => 0, 'week' => (int) $date->format('w'), 'date' => null, 'mode' => $which, 'start' => APP_SERVICE_DAY_START, 'end' => APP_SERVICE_DAY_END,
                             'sort' => $back ? 'late' : 'arrival', 'limit' => 50, 'stops' => false, 'opt' => ['extra' => 0, 'max_transfers' => null, 'via' => null, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true]])[0]['journeys'];
    $y = $day('TRA-1000', 'TRA-7000', $which, ['bus' => false])[0]['journeys'];
    $rail[] = $back ? [max(array_column($x, 'DepartureMinute')), $y[0]['DepartureMinute'] ?? null] : [min(array_column($x, 'ArrivalMinute')), $y[0]['ArrivalMinute'] ?? null];
}
ok('只搭鐵路的首末班和 journeys 一樣', $rail[0][0] === $rail[0][1] && $rail[1][0] === $rail[1][1], $rail);
$no = array_key_first(array_filter(appTripNetUnknown(appBusNet(), (int) $date->format('w')), function ($pt) { return $pt < appBusNet()->thru; }, ARRAY_FILTER_USE_KEY));
$ask = function ($whole) use ($no, $date) { return appTripNetBusAt(appTripNetClock([], appBusNet(), $date, 0, null, $whole), $no, 0, 1500, true); };
ok('沒有班次資料的公車：一般查詢當成隨時有車，查首末班時不算', $no !== null && $ask(false) === [1500 - (int) APP_PLAN_BUS_WAIT, false, true] && $ask(true) === null, [$no, $ask(false), $ask(true)]);

/* 最多轉乘：同一條台鐵線中途要多換一次車、接駁公車另外算的，也不能超過 */
foreach ([['TRTC-BR06', 'TRA-2170', 'arr', 450, 2, 3], ['GEO-2357933-12030583', 'TRA-4330', 'dep', 338, 6, 3], ['TYMC-A17', 'TRA-5240', 'dep', 477, 1, 2]] as list($a, $b, $by, $t, $week, $max)) {
    $d = appTripsCompute(['from' => appTripsEndCode($a), 'to' => appTripsEndCode($b), 'rail' => true, 'bus' => true, 'week' => $week, 'date' => null, 'by' => $by, 'search' => $t, 'start' => null, 'end' => null,
                          'sort' => $by === 'arr' ? 'late' : 'arrival', 'extra' => 0, 'limit' => 10, 'max_transfers' => $max, 'r' => null, 'routes' => [], 'day' => null], appPlanEnv())[0];
    $over = array_column(array_filter($d['journeys'], function ($j) use ($max) { return $j['TransferCount'] > $max; }), 'route');
    ok("最多轉乘 {$max} 次：{$a} → {$b} 每個方案都沒有超過", !$over, $over);
}

/* 站牌搜尋：兩個英文字母符合的還有好幾萬支，記憶體 128 MB 也要查得完 */
$code = '$_SERVER["REQUEST_URI"] = "/"; chdir($argv[1]); foreach (["config.php", "http.php", "sqlite.php", "tdx.php", "proxy.php", "ratelimit.php", "railcache.php", "txapi/txapi.php"] as $l) { require $argv[1] . "/libs/" . $l; }'
      . ' $r = appBusStopSearch("ng", [], 100); echo json_encode([$r["Total"] > 10000, count($r["Groups"])]);';
$got = shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -r ' . escapeshellarg($code) . ' -- ' . escapeshellarg($root) . ' 2>/dev/null');
ok('站牌搜尋：兩個字母、128 MB', $got === '[true,100]', $got);

echo ($count - $fail) . " 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
