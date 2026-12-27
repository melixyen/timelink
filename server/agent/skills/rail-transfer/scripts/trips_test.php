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
          'BUS-TPE-1793-NWT-50041' => 'station', 'STOP-1' => null, 'BUS-TPE-0' => null, 'BUS-TPE' => null, 'BUS-TPE-1793-NWT' => null, 'BUS-TPE-1793-NWT-0' => null, 'BUS-TPE-1793-50041' => null, 'GEO-25.04-121.5' => null, 'GEO-2504780-12151700-0' => null, 'GEO-9904780-12151700' => null] as $code => $type) {
    same($code, appTripsEndCode($code)['type'] ?? null, $type);
}
same('好幾個站位：第一個是代表，全部都算', array_slice(appTripsEndCode('BUS-TPE-1793-NWT-50041'), 1), ['scope' => 'TPE', 'station' => '1793', 'keys' => ['TPE:1793', 'NWT:50041']]);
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

/* 指定路由：頭尾要是這次查詢的起訖；對向站牌的 walk 不算步行 */
$at = function ($code, $end) { return appTripsAtEnd($code, ['code' => $end, 'od' => null]); };
same('頭尾同一站、別名站、同一個座標', [$at('TRA-1000', 'TRA-1000'), $at('TRA-1000', 'TRA-1001'), $at('GEO-2504780-12151700-400', 'GEO-2504780-12151700')], [true, true, true]);
same('頭尾不是這次的起訖', [$at('TRTC-BL12', 'TRA-1000'), $at('GEO-2504780-12151700', 'GEO-2504781-12151700'), $at('STOP-TPE1', 'TRA-1000')], [false, false, false]);
$w = function ($a, $b, $min) { return appTripsFixedParts(['Legs' => [['Type' => 'walk', 'From' => $a, 'To' => $b, 'Minutes' => $min]]], ['stations' => []]); };
same('對向站牌沒寫分鐘的 walk 不算步行，其他照算', [$w('STOP-TPE1', 'STOP-TPE2', null), $w('STOP-TPE1', 'STOP-TPE2', 3)[0]['minutes'], $w('GEO-2504780-12151700', 'STOP-TPE2', null)[0]['minutes']], [[], 3, 1]);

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
$cheap = $k('cheap', 600, 760, 0, 10);
same('又晚又久又沒有比較好的不列；比較便宜的照列', $names(appTripsRank([$k('a', 600, 660, 0, 50), $k('worse', 600, 700, 1, 60), $cheap], $q, false)), ['a', 'cheap']);

/* 首末班的說明 */
$b = function ($m, $search, $by = 'dep') use ($k) { return appTripsBase([$k('a', $m, $m + 60)], ['search' => $search, 'by' => $by, 'week' => 1]); };
same('當天還有車就不寫', [$b(1410, 1400), $b(1450, 1400), $b(600, 600, 'arr')], [[], [], []]);
same('隔天首班', $b(1766, 1410), ['base' => 'first', 'base_time' => '05:26', 'base_week' => 2, 'base_weekday' => FINDER_WEEKDAYS[2]]);
same('前一晚末班', $b(-100, 300, 'arr'), ['base' => 'last', 'base_time' => '23:20', 'base_week' => 0, 'base_weekday' => FINDER_WEEKDAYS[0]]);

/* 地點附近的車站 */
$st = function ($uid, $system, $lat) { return ['uid' => $uid, 'system' => $system, 'pos' => [$lat, 121.5]]; };
$env = ['bus' => true, 'failed' => new ArrayObject(), 'until' => null, 'open' => [$st('TRA-A', 'TRA', 25.02), $st('TRA-B', 'TRA', 25.04), $st('TRA-C', 'TRA', 25.05), $st('TRTC-D', 'TRTC', 25.01), $st('TRA-E', 'TRA', 25.5)],
        'busReach' => function () { return [[25.04, 121.5], [25.05, 121.5], [25.5, 121.5]]; }, 'trains' => function () { return ['TRA-B' => 5, 'TRA-C' => 90]; }];
$uids = function ($list) { return array_column(array_column($list, 'station'), 'uid'); };
$best = function ($s, $m) { return ['station' => $s, 'meters' => $m]; };
same('走不到：有直達公車的才算，班次多的先，太遠的不要', $uids(appTripsNearby(['pos' => [25.0, 121.5]], $best($env['open'][0], 2200), false, ['week' => 1], $env)), ['TRA-C', 'TRA-B']);
same('走得到：加一個別的系統走得到的', $uids(appTripsNearby(['pos' => [25.015, 121.5]], $best($env['open'][0], 550), false, ['week' => 1], $env)), ['TRTC-D']);

/* 只有文字的起訖：同名的車站優先；說了縣市的是那裡的地點，先找地點 */
$stop = function ($scope, $lat) { return ['Scope' => $scope, 'City' => $scope, 'StationID' => '1', 'StationName' => ['Zh_tw' => '忠義'], 'Match' => 'exact', 'StopUIDs' => [$scope . '1'], 'Position' => ['Lat' => $lat, 'Lon' => 121.5]]; };
$env = ['until' => null, 'max' => 10000, 'failed' => new ArrayObject(), 'stations' => [['uid' => 'TRTC-R23', 'rank' => 3, 'out' => ['StationName' => ['Zh_tw' => '忠義', 'En' => 'Zhongyi']]]],
        'stops' => function ($name) use ($stop) { return $name === '忠義' ? [$stop('TPE', 25.13), $stop('TNN', 22.99)] : []; }];
$both = ['rail' => true, 'bus' => true];
$text = function ($scopes, $q = null, $e = []) use ($env, $both) { $r = appTripsText('忠義', $q ?? $both, null, $e + $env, $scopes); return $r['uid'] ?? $r['lat'] ?? null; };
same('文字：同名的車站優先', $text([]), 'TRTC-R23');
same('文字：說了縣市先找那裡的地點', $text(['TNN']), 22.99);
same('文字：說了縣市但沒有這個地點，還是找同名的車站', $text(['TNN'], null, ['stops' => function () { return []; }]), 'TRTC-R23');
same('文字：只搭鐵路時不找站牌', $text(['TNN'], ['rail' => true, 'bus' => false]), 'TRTC-R23');

/* 座標附近沒有站牌：改用最近的站牌 */
$end = function ($m, $r = 300) { return ['od' => ['kind' => 'geo', 'lat' => 25.0, 'lon' => 121.5, 'r' => $r], 'stop' => $m === null ? null : ['Distance' => $m, 'Position' => ['Lat' => 25.01, 'Lon' => 121.5]]]; };
same('範圍裡有站牌：照原來的查', appTripsStop($end(200)), [$end(200)['od'], null]);
same('十公里內都沒有站牌：照原來的查', appTripsStop($end(null)), [$end(null)['od'], null]);
$r = appTripsStop($end(700));
same('改從最近的站牌查，走過去算一段', [$r[0]['lat'], $r[0]['r'], $r[1]['Legs'][0]['Meters'], $r[1]['Legs'][0]['Minutes'], isset($r[1]['Legs'][0]['Far'])], [25.01, (int) APP_PLAN_BUS_STOP, 700, appPlanMinutes(700), false]);
same('走不到的標出來', !empty(appTripsStop($end(5000))[1]['Legs'][0]['Far']), true);
$ride = ['Kind' => 'bus', 'Legs' => [['Far' => true]]];
same('全程公車也一樣：有別的走法時不列要自己開車的', $names(appTripsRank([$k('a', 600, 700), $k('far', 600, 640, 0, null, $ride)], $q, false)), ['a']);
same('台灣大學也找台大', in_array('台大', appPlanPlaceNames('國立臺灣大學'), true), true);

echo $count - $fail, " 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
