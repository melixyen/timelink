<?php
/**
 * app_trip/trips 的純函式測試（libs/txapi/app/trips.php 與 route.php 的公車段）：起訖代碼、路由字串、接成一個方案、標籤與挑選。
 * 資料全用假的，不讀離線資料、不連網路。改了 trips.php 或 route.php 就跑一次。
 *
 *   php agent/skills/rail-transfer/scripts/trips_test.php        （在 server/ 執行；有失敗時結束代碼 1）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

$fail = 0;
$count = 0;
function same($what, $got, $want)
{
    global $fail, $count;
    $count++;
    if ($got !== $want) {
        $fail++;
        echo "✗ {$what}\n  得到 " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n  應是 " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

/* 起訖代碼 */
foreach (['TRA-1000' => 'rail', 'STOP-TPE12345' => 'stop', 'BUS-TPE-2219' => 'station', 'GEO-2504780-12151700' => 'geo', 'GEO-2504780-12151700-400' => 'geo',
          'STOP-1' => null, 'BUS-TPE-0' => null, 'BUS-TPE' => null, 'GEO-25.04-121.5' => null, 'GEO-2504780-12151700-0' => null, 'GEO-9904780-12151700' => null] as $code => $type) {
    same($code, appTripsEndCode($code)['type'] ?? null, $type);
}
same('座標來回', array_slice(appTripsEndCode(appTripsGeoCode([25.0478, 121.517])), 1, 2), ['lat' => 25.0478, 'lon' => 121.517]);

/* 路由字串：公車段 */
$code = 'TRA-1000.TRA.local.TRA-0980.walk-7.STOP-THB1.INTERCITY-THB1088.STOP-THB2.walk.STOP-NWT3.CITY-NWT16111.sub-NWT161110-0-1.STOP-NWT4';
$r = appRouteParse($code);
same('拆出的段', array_map(function ($l) { return ($l['Mode'] ?? $l['Type']); }, $r['Legs']), ['ride', 'walk', 'bus', 'walk', 'bus']);
same('客運', array_intersect_key($r['Legs'][2], array_flip(['RouteUID', 'SubRouteUID', 'From', 'To'])) == ['RouteUID' => 'THB1088', 'SubRouteUID' => null, 'From' => 'STOP-THB1', 'To' => 'STOP-THB2'], true);
same('子路線', [$r['Legs'][4]['RouteUID'], $r['Legs'][4]['SubRouteUID'], $r['Legs'][4]['Direction'], $r['Legs'][4]['Variant']], ['NWT16111', 'NWT161110', 0, 1]);
same('有公車', appRouteHasBus($r), true);
same('沒有公車', appRouteHasBus(appRouteParse('TRA-1000.TRA.TRA-3300')), false);
same('寫回去一樣', appRouteFormat($r), $code);
foreach (['TRA-1000.sub-A-0.TRA-1001', 'STOP-A.CITY-TPE1.local.STOP-B', 'STOP-A.CITY-TPE1.sub-X.STOP-B'] as $bad) {
    $e = null;
    try {
        appRouteParse($bad);
    } catch (InvalidArgumentException $x) {
        $e = true;
    }
    same('寫錯的 ' . $bad, $e, true);
}

/* 接成一個方案 */
$name = function ($n) { return ['Zh_tw' => $n]; };
$pt = function ($uid, $n) use ($name) { return ['StationUID' => $uid, 'StationName' => $name($n)]; };
$walk = function ($min, $m = null, array $o = []) { return ['Type' => 'walk', 'From' => null, 'To' => null, 'Minutes' => $min, 'Meters' => $m, 'Source' => 'estimate', 'Videos' => []] + $o; };
$bus = function ($no, $a, $b, $dep, $arr) use ($pt) {
    return ['Type' => 'ride', 'Mode' => 'bus', 'System' => 'CITY', 'LineUID' => 'CITY-' . $no, 'RouteKey' => 'CITY-' . $no, 'LineName' => ['Zh_tw' => $no], 'From' => $pt('STOP-' . $a, $a), 'To' => $pt('STOP-' . $b, $b),
            'DepartureMinute' => $dep, 'ArrivalMinute' => $arr, 'FareSegment' => 0];
};
$rail = ['Type' => 'ride', 'System' => 'TRA', 'LineUID' => 'TRA-WL', 'Class' => 'local', 'LineName' => ['Zh_tw' => '西部幹線'], 'From' => $pt('TRA-1', '甲'), 'To' => $pt('TRA-2', '乙'),
         'DepartureMinute' => 600, 'ArrivalMinute' => 630, 'FareSegment' => 0];
$from = ['code' => 'TRA-1', 'name' => $name('甲')];
$to = ['code' => 'GEO-2504780-12151700', 'name' => $name('地標')];
$fare = function ($n) { return ['Total' => $n, 'Segments' => [['Legs' => [0], 'Price' => $n]]]; };
$j = appTripsJoin([['Legs' => [$rail], 'Fare' => $fare(20)],
                   ['Legs' => [$walk(3, 200), $bus('9', 'p', 'q', 640, 660), $walk(2, 100)], 'Fare' => ['Total' => 15, 'Segments' => [['Legs' => [1], 'Price' => 15]]]]], $from, $to, 'mixed');
same('路由', $j['route'], 'TRA-1.TRA.local.TRA-2.walk-3.STOP-p.CITY-9.STOP-q.walk-2.GEO-2504780-12151700');
same('文字', $j['RouteText'], '甲 ─西部幹線→ 乙 ─步行 3 分→ p ─9→ q ─步行 2 分→ 地標');
same('時刻、轉乘、票價', [$j['DepartureMinute'], $j['ArrivalMinute'], $j['TravelMinutes'], $j['TransferCount'], $j['Fare']['Total']], [600, 662, 62, 1, 35]);
same('票價分段對到整趟的段', array_column($j['Fare']['Segments'], 'Legs'), [[0], [2]]);
same('段對到票價分段', [$j['Legs'][0]['FareSegment'], $j['Legs'][2]['FareSegment']], [0, 1]);
same('步行補上起訖', [$j['Legs'][1]['From']['StationUID'], $j['Legs'][1]['To']['StationUID'], $j['Legs'][3]['To']['StationUID']], ['TRA-2', 'STOP-p', 'GEO-2504780-12151700']);
$j2 = appTripsJoin([['Legs' => [$bus('9', 'p', 'q', 640, 660), $walk(2, 100)], 'Fare' => $fare(null)], ['Legs' => [$walk(3, 200), $bus('8', 'r', 's', 670, 680)], 'Fare' => ['Total' => 15, 'Segments' => [['Legs' => [1], 'Price' => 15]]]]],
                   ['code' => 'STOP-p', 'name' => null], ['code' => 'STOP-s', 'name' => null], 'bus');
same('連著的步行合成一段', [count($j2['Legs']), $j2['Legs'][1]['Minutes'], $j2['Legs'][1]['Meters']], [3, 5, 300]);
same('有一段沒有票價就沒有合計', [$j2['Fare']['Total'], $j2['Fare']['Complete']], [null, false]);
$j3 = appTripsJoin([['Legs' => [$bus('9', 'p', 'q', 640, 660), $bus('8', 'r', 's', 670, 680)], 'Fare' => null]], ['code' => 'STOP-p', 'name' => null], ['code' => 'STOP-s', 'name' => null], 'bus');
same('換到對面的站牌補 walk', $j3['route'], 'STOP-p.CITY-9.STOP-q.walk.STOP-r.CITY-8.STOP-s');

/* 標籤與挑選 */
$k = function ($route, $dep, $arr, $x = 0, $fare = null, array $o = []) {
    return $o + ['Kind' => 'bus', 'route' => $route, 'DepartureMinute' => $dep, 'ArrivalMinute' => $arr, 'TravelMinutes' => $arr - $dep, 'TransferCount' => $x, 'Fare' => ['Total' => $fare], 'Tags' => [], 'Legs' => []];
};
$q = ['by' => 'dep', 'sort' => 'arrival'];
$names = function ($list) { return array_column($list, 'route'); };
$r = appTripsRank([$k('b', 610, 700, 1, 30), $k('a', 600, 660, 0, 50, ['Kind' => 'rail', 'Tags' => ['Direct', 'Fastest', 'FastestNoHSR']]), $k('b', 610, 700, 1, 30)], $q, false);
same('同一班只列一次、依抵達排', $names($r), ['a', 'b']);
same('重新標籤，鐵路自己的照留', $r[0]['Tags'], ['Fastest', 'ShortestTime', 'FewestTransfers', 'FastestNoHSR', 'Direct']);
same('最便宜', $r[1]['Tags'], ['Cheapest']);
same('慢太多、轉乘沒有比較少的不列', $names(appTripsRank([$k('a', 600, 660, 1), $k('slow', 600, 800, 1), $k('less', 600, 800, 0)], $q, false)), ['a', 'less']);
same('等太久的不列，查一段時間時照列', [$names(appTripsRank([$k('a', 600, 660), $k('late', 900, 960)], $q, false)), $names(appTripsRank([$k('a', 600, 660), $k('late', 900, 960)], $q, true))], [['a'], ['a', 'late']]);
$ride = ['Kind' => 'mixed', 'Legs' => [['Far' => true]]];
same('有別的走法時不列要自己開車的', [$names(appTripsRank([$k('a', 600, 700), $k('far', 600, 640, 0, null, $ride)], $q, false)), $names(appTripsRank([$k('far', 600, 640, 0, null, $ride)], $q, false))], [['a'], ['far']]);
same('以抵達為準時最快是最晚出發', appTripsRank([$k('a', 600, 660), $k('b', 620, 690)], ['by' => 'arr', 'sort' => 'late'], true)[0]['route'], 'b');
$r = appTripsRank([$k('a', 600, 660, 0, null, ['Limited' => true]), $k('b', 610, 690)], $q, false);
same('限時段的排後面、不標最快', [$names($r), $r[0]['Tags'][0]], [['b', 'a'], 'Fastest']);

echo $count - $fail, " 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
