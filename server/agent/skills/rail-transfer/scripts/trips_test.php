<?php
/**
 * app_trip/trips 的純函式測試（libs/txapi/app/trips.php 與 route.php 的公車段）：起訖代碼、路由字串、接成一個方案、標籤與挑選。
 * 方案、車站、站牌都用假的，不連網路；別名站（臺北-環島）照實際的轉乘規則，所以本機要先有鐵路的離線資料。改了 trips.php 或 route.php 就跑一次。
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

/* first、last 的參數規則和 journeys 一樣；另外開行程跑（參數有錯會直接回錯誤並結束），只讀參數、不讀資料 */
$param = function ($call, $query) use ($root) {
    $code = '$_SERVER["REQUEST_URI"] = "/"; chdir($argv[1]); foreach (["config.php", "http.php", "sqlite.php", "tdx.php", "proxy.php", "ratelimit.php", "railcache.php", "txapi/txapi.php"] as $l) { require $argv[1] . "/libs/" . $l; }'
          . ' parse_str($argv[2], $_GET); echo json_encode(["value" => ' . $call . ']);';
    $d = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' -- ' . escapeshellarg($root) . ' ' . escapeshellarg($query)), true);
    return $d['errorCode'] ?? $d['value'] ?? null;
};
foreach (['first=1&last=1', 'last=1&by=arr', 'first=1&start=05:00', 'last=yes'] as $x) {
    same("first、last 寫錯時 trips 和 journeys 都不收：{$x}", [$param('appTripsDayParam()', $x), $param('appJourneyMode(null)', $x)], [40020, 40020]);
}
same('trips 的 first、last 不能和 search_time 一起給', $param('appTripsDayParam()', 'last=1&search_time=09:00'), 40020);
same('extra：旅程收 4（不搭國道客運），鐵路的查詢不收', [$param("appTripsParams()['no_coach']", 'from=TRA-1000&to=TRA-3300&search_time=09:00&extra=6'), $param("appTripsParams()['extra']", 'from=TRA-1000&to=TRA-3300&search_time=09:00&extra=6'),
     $param('appParamExtra()', 'extra=4'), $param('appParamExtra(true)', 'extra=8')], [true, 2, 40020, 40020]);
same('extra 含 4 不能和 trunk=coach 一起給', $param('appTripsParams()', 'from=TRA-1000&to=TRA-3300&search_time=09:00&extra=4&trunk=coach'), 40020);
same('first、last 寫對時', [$param('appTripsDayParam()', 'first=1'), $param('appTripsDayParam()', 'last=1'), $param('appTripsDayParam()', 'search_time=09:00')], ['first', 'last', null]);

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

/* 站內轉乘的步行沒有距離：和要自行前往的那一段合併時留下那一段的距離，其他的步行照舊（不知道就是 null） */
$far = ['Far' => true] + $walk(57, 12980);
$join = function (array ...$walks) use ($rail, $fare, $from, $to) {
    $l = appTripsJoin([['Legs' => [$rail, $walks[0]], 'Fare' => $fare(20)], ['Legs' => [$walks[1]], 'Fare' => null]], $from, $to, 'mixed')['Legs'][1];
    return [$l['Minutes'], $l['Meters'], $l['Far'] ?? false];
};
same('自行前往：接在站內轉乘後面，距離還在', $join($walk(4, null), $far), [61, 12980, true]);
same('自行前往：兩段都有距離就相加', $join($walk(4, 300), $far), [61, 13280, true]);
same('自行前往：那一段自己沒有距離時不拿另一段的充數', $join($walk(4, 300), ['Meters' => null] + $far), [61, null, true]);
same('一般的步行：有一段不知道就是不知道', $join($walk(4, null), $walk(3, 200)), [7, null, false]);

/* 有沒有陸路相連：車站放在台北、左營、枋野附近，離車站多遠看 APP_TRIPS_LAND_KM */
$st = array_map(function ($p) { return ['rank' => 0, 'pos' => $p]; }, [[25.048, 121.517], [22.687, 120.308], [22.273, 120.715], null]);
$at = function ($lat, $lon) { return ['station' => null, 'pos' => [$lat, $lon]]; };
$land = function (array ...$points) use ($st) { return appTripsByLand($points, $st); };
$tp = ['station' => ['uid' => 'TRA-1000'], 'pos' => [25.048, 121.517]];
list($kenting, $magong, $kinmen, $kinmen2, $beigan, $tokyo, $liuqiu, $liuqiu2, $lanyu) = [$at(21.905, 120.851), $at(23.565, 119.566), $at(24.43, 118.32), $at(24.46, 118.43), $at(26.22, 119.99), $at(35.68, 139.76), $at(22.34, 120.37), $at(22.33, 120.36), $at(22.05, 121.53)];
same('陸路：本島再遠的地方都算（墾丁離車站 44 公里）', [$land($tp, $kenting), $land($kenting, $tp)], [true, true]);
same('陸路：離島、國外和本島之間沒有', [$land($tp, $magong), $land($magong, $tp), $land($tp, $beigan), $land($tokyo, $tp), $land($tp, $liuqiu), $land($lanyu, $kenting)], [false, false, false, false, false, false]);
same('陸路：不同的離島之間沒有，同一個島上有', [$land($kinmen, $magong), $land($liuqiu, $lanyu), $land($kinmen, $kinmen2), $land($liuqiu, $liuqiu2)], [false, false, true, true]);
same('陸路：經由站也算', [$land($tp, $kinmen, $kenting), $land($tp, $kenting, $tp)], [false, true]);
same('陸路：沒有車站資料時不擋', appTripsByLand([$tp, $magong], []), true);

/* 最多轉乘：排完班次再擋一次 */
$n = function ($max) { return array_column(appJourneysWithin([['TransferCount' => 4], ['TransferCount' => 3], ['TransferCount' => 0]], $max), 'TransferCount'); };
same('最多轉乘：超過的不列，沒給就不擋', [$n(3), $n(0), $n(null)], [[3, 0], [0], [4, 3, 0]]);
same('各類別最快的：沒有方案留下來時不讀空值', appJourneyCategoryPicks([], [], [], null, INF, function () { return 0; }), []);

/* 標籤與挑選 */
$k = function ($route, $dep, $arr, $x = 0, $fare = null, array $o = []) {
    $o += ['Kind' => 'bus'];
    $legs = array_map(function ($m) { return ['Type' => 'ride', 'Mode' => $m]; }, ['bus' => ['bus'], 'rail' => ['rail'], 'mixed' => ['bus', 'rail']][$o['Kind']]);
    return $o + ['route' => $route, 'DepartureMinute' => $dep, 'ArrivalMinute' => $arr, 'TravelMinutes' => $arr - $dep, 'TransferCount' => $x, 'Fare' => ['Total' => $fare], 'Tags' => [], 'Legs' => $legs];
};
$q = ['by' => 'dep', 'sort' => 'arrival', 'rail' => false, 'bus' => true];
$names = function ($list) { return array_column($list, 'route'); };
$r = appTripsRank([$k('b', 610, 700, 1, 30), $k('a', 600, 660, 0, 50, ['Kind' => 'rail', 'Tags' => ['Direct', 'Fastest', 'FastestNoHSR']]), $k('b', 610, 700, 1, 30)], $q, false);
same('同一班只列一次、依抵達排', $names($r), ['a', 'b']);
same('重新標籤，鐵路自己的照留', $r[0]['Tags'], ['Fastest', 'ShortestTime', 'FewestTransfers', 'FastestNoHSR', 'Direct']);
same('最便宜', $r[1]['Tags'], ['Cheapest']);
same('慢太多、轉乘沒有比較少的不列', $names(appTripsRank([$k('a', 600, 660, 1), $k('slow', 600, 800, 1), $k('less', 600, 800, 0)], $q, false)), ['a', 'less']);
same('等太久的不列，查一段時間時照列', [$names(appTripsRank([$k('a', 600, 660), $k('late', 900, 960)], $q, false)), $names(appTripsRank([$k('a', 600, 660), $k('late', 900, 960)], $q, true))], [['a'], ['a', 'late']]);
$ride = ['Kind' => 'mixed', 'Legs' => [['Type' => 'walk', 'Far' => true]]];
same('有別的走法時不列要自己開車的', [$names(appTripsRank([$k('a', 600, 700), $k('far', 600, 640, 0, null, $ride)], $q, false)), $names(appTripsRank([$k('far', 600, 640, 0, null, $ride)], $q, false))], [['a'], ['far']]);
same('以抵達為準時最快是最晚出發', appTripsRank([$k('a', 600, 660), $k('b', 620, 690)], ['by' => 'arr', 'sort' => 'late', 'rail' => false, 'bus' => true], true)[0]['route'], 'b');
$r = appTripsRank([$k('a', 600, 660, 0, null, ['Limited' => true]), $k('b', 610, 690)], $q, false);
same('限時段的排後面、不標最快', [$names($r), $r[0]['Tags'][0]], [['b', 'a'], 'Fastest']);
$cheap = $k('cheap', 600, 760, 0, 10);
same('又晚又久又沒有比較好的不列；比較便宜的照列', $names(appTripsRank([$k('a', 600, 660, 0, 50), $k('worse', 600, 700, 1, 60), $cheap], $q, false)), ['a', 'cheap']);

same('最快的離查詢時刻太遠、離得近的又太慢：留最接近時刻的一種，不能全部不列',
     [$names(appTripsRank([$k('early', 500, 560), $k('slow', 700, 1000, 1)], ['by' => 'arr', 'sort' => 'late'] + $q, false)), $names(appTripsRank([$k('far', 1000, 1060), $k('slow', 600, 860, 1)], $q, false))], [['slow'], ['slow']]);

/* 鐵路、公車都要找：兩邊各至少留一種 */
$two = ['rail' => true] + $q;
$train = $k('train', 600, 608, 0, 20, ['Kind' => 'rail']);
$list = [$train, $k('bus2', 600, 650, 1, 30), $k('bus1', 600, 660, 0, 30)];
same('公車慢很多也留最早到的一種；只找公車以外的照舊', [$names(appTripsRank($list, $two, false)), $names(appTripsRank($list, $q, false))], [['train', 'bus2'], ['train']]);
same('本來就有公車時不多留', $names(appTripsRank(array_merge($list, [$k('cheap', 600, 670, 0, 10)]), $two, false)), ['train', 'cheap']);
same('一天只有幾小時有車的，有別的就不選它', $names(appTripsRank([$train, $k('few', 600, 640, 1, 30, ['Limited' => true]), $k('bus', 600, 650, 1, 30)], $two, false)), ['train', 'bus']);
same('反過來也一樣：接駁的鐵路慢很多也留一種', $names(appTripsRank([$k('bus', 600, 620), $k('m1', 600, 900, 2, null, ['Kind' => 'mixed']), $k('m2', 600, 800, 1, null, ['Kind' => 'mixed'])], $two, false)), ['bus', 'm2']);
same('以抵達為準：留最晚出發的', $names(appTripsRank([$k('train', 592, 600, 0, 20, ['Kind' => 'rail']), $k('early', 500, 590, 1, 30), $k('late', 530, 600, 1, 30)], ['by' => 'arr', 'sort' => 'late'] + $two, false)), ['train', 'late']);
same('查一段時間：留最快的那種搭法的每一班', $names(appTripsRank([$train, $k('x', 600, 900, 1), $k('y', 620, 880, 1), $k('y', 680, 940, 1)], $two, true)), ['train', 'y', 'y']);
same('要自己開車的還是不列', $names(appTripsRank([$train, $k('far', 600, 700, 0, null, ['Legs' => [['Type' => 'walk', 'Far' => true]]])], $two, false)), ['train']);

/* 同一條路線直達的幾條子路線算一種搭法 */
$hit = function ($a, $b) { return ['DepartureMinute' => $a, 'ArrivalMinute' => $b]; };
$way = function ($i, $route, $limited, array $hits) { return ['i' => $i, 'route' => $route, 'limited' => $limited, 'hits' => $hits]; };
$ways = [$way(0, 'R1', true, [$hit(700, 900)]), $way(1, 'R1', false, [$hit(620, 840), $hit(650, 870)]), $way(2, null, false, [$hit(610, 850)]), $way(3, null, false, [$hit(615, 860)])];
$r = appTripsBusWays($ways, false, false);
same('查一個時刻：合成一種，留最早到的；要轉乘的各算各的', [count($r), $r[0]['hits'], $r[0]['limited'], $r[0]['first']], [3, [$hit(620, 840)], false, 840]);
same('以抵達為準：留最晚出發的', appTripsBusWays($ways, true, false)[0]['hits'], [$hit(700, 900)]);
same('查一段時間：每一班依時間排在一起', array_column(appTripsBusWays($ways, false, true)[0]['hits'], 'DepartureMinute'), [620, 650, 700]);
$sub = function ($route, $sub, $service, $x = 0) { return ['Transfers' => $x, 'Legs' => [['Type' => 'walk'], ['Type' => 'ride', 'RouteUID' => $route, 'SubRouteUID' => $sub, 'Service' => $service]]]; };
$known = function (array $runs = []) use ($sub) {
    $r = appTripsBusKnown([$sub('R1', 'a', null), $sub('R1', 'b', ['FirstTime' => '06:00']), $sub('R2', 'c', null), $sub('R1', 'd', null, 1)],
                          ['day' => new DateTimeImmutable('2026-12-29'), 'busRuns' => function ($l) use ($runs) { return $runs[$l['SubRouteUID']] ?? null; }]);
    return array_values(array_map(function ($j) { return $j['Legs'][1]['SubRouteUID']; }, $r));
};
same('同一條路線有班表的子路線時，不用沒有資料的', $known(), ['b', 'c', 'd']);
same('沒有營運時段、但從對向推算得出班次的照用', $known(['a' => [[600, 600]]]), ['a', 'b', 'c', 'd']);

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

/* 只有文字的起訖（app/place.php）：同名的車站、站牌一起比，兩端一起挑 */
$pole = function ($name, $city, $lat, $lon, $n = 1) { return ['StationName' => ['Zh_tw' => $name], 'City' => $city, 'Position' => ['Lat' => $lat, 'Lon' => $lon], 'Size' => $n]; };
$sta = function ($uid, $name, $rank, $lat, $lon) { return ['uid' => $uid, 'system' => explode('-', $uid)[0], 'rank' => $rank, 'pos' => $lat === null ? null : [$lat, $lon], 'out' => ['StationUID' => $uid, 'StationName' => ['Zh_tw' => $name, 'En' => $uid], 'Position' => null]]; };
$poles = [$pole('捷運龍山寺站', 'TPE', 25.0352, 121.4995, 20), $pole('龍山寺', 'TNN', 22.9900, 120.2100, 6), $pole('龍山寺', 'KHH', 22.6270, 120.3600, 4), $pole('三重', 'NWT', 25.0600, 121.4850, 8), $pole('赤崁樓', 'TNN', 22.9970, 120.2020, 5),
          $pole('市政府', 'KEE', 25.1310, 121.7400, 20), $pole('桃園市政府', 'TAO', 24.9930, 121.3010, 8), $pole('桃園火車站', 'TAO', 24.9890, 121.3130, 30), $pole('高雄榮總臺南分院', 'TNN', 22.9980, 120.2380, 90), $pole('台大(羅斯福路)', 'TPE', 25.0170, 121.5330, 9),
          $pole('逢甲橋', 'TXG', 24.17848, 120.73715, 4), $pole('逢甲大學(福星路)', 'TXG', 24.17934, 120.64513, 3), $pole('逢甲大學(逢甲路)', 'TXG', 24.17878, 120.64914, 2),
          $pole('中正公園', 'KEE', 25.1300, 121.7450, 9), $pole('中正公園', 'KIN', 24.4360, 118.4260, 3)];
$all = [$sta('TRTC-BL10', '龍山寺', 3, 25.0353, 121.4999), $sta('TRTC-BL18', '市政府', 3, 25.0411, 121.5665), $sta('TRA-4400', '高雄', 1, 22.6394, 120.3020), $sta('TRA-4190', '新市', 1, 23.0680, 120.2900),
        $sta('THSR-1040', '台中', 2, 24.1120, 120.6160), $sta('TRA-3300', '臺中', 1, 24.1370, 120.6869), $sta('TRA-1080', '桃園', 1, 24.9890, 121.3135), $sta('KRTC-R8', '三多商圈', 3, 22.6140, 120.3040), $sta('TRA-9990', '沒有座標', 1, null, null)];
$env = ['until' => null, 'max' => 10000, 'bus' => true, 'failed' => new ArrayObject(), 'stations' => array_column($all, null, 'uid'),
        'nearest' => function ($pos) { return [['City' => $pos[0] > 24.5 ? 'TPE' : 'KHH']]; },
        'stops' => function ($name) use ($poles) { return array_values(array_filter($poles, function ($p) use ($name) { return mb_strpos(appPlanNorm($p['StationName']['Zh_tw']), $name) !== false; })); }];
$ends = function ($from, $to, $a = [], $b = [], array $q = []) use ($env) {
    $end = function ($x, $chance) { return is_string($x) ? ['type' => 'text', 'text' => $x, 'chance' => $chance] : $x; };
    $r = appTripsEnds($q + ['rail' => true, 'bus' => true, 'r' => 300, 'from' => $end($from, $a), 'to' => $end($to, $b)], $env);
    return array_map(function ($x) { return $x === null ? null : ($x['station']['uid'] ?? $x['name']['Zh_tw'] . round($x['pos'][0], 2)); }, $r);
};
$at = function ($uid) { return ['type' => 'rail', 'uid' => $uid]; };
same('同名：另一端在同一個生活圈的優先，兩端一起挑', [$ends('龍山寺', '三重'), $ends('龍山寺', '赤崁樓'), $ends('赤崁樓', '龍山寺')], [['TRTC-BL10', '三重25.06'], ['龍山寺22.99', '赤崁樓23'], ['赤崁樓23', '龍山寺22.99']]);
same('同名：另一端已經選好車站', [$ends($at('KRTC-R8'), '龍山寺'), $ends('龍山寺', $at('TRTC-BL18'))], [['KRTC-R8', '龍山寺22.63'], ['TRTC-BL10', 'TRTC-BL18']]);
same('同名：縣市的可能性加分', [$ends('龍山寺', $at('TRA-4400')), $ends('龍山寺', $at('TRA-4400'), ['TPE' => 0.9, 'TNN' => 0.1])], [['龍山寺22.63', 'TRA-4400'], ['TRTC-BL10', 'TRA-4400']]);
same('名稱前面寫了縣市：只要那個縣市的（車站也算）；那裡沒有這個名稱就找不到', [$ends('台南龍山寺', $at('TRTC-BL18'))[0], $ends('臺北市龍山寺', $at('TRA-4400'))[0], $ends('屏東龍山寺', $at('TRA-4400'))[0]], ['龍山寺22.99', 'TRTC-BL10', null]);
same('「高雄市政府」去掉縣市是「市政府」', [appPlaceCity('高雄市政府'), appPlaceCity('臺中市歌劇院'), appPlaceCity('台中')], [['高雄', '市政府'], ['台中', '歌劇院'], null]);
same('同名：可能性只加分，沒有那個縣市的地點時照樣找', $ends('三重', '龍山寺', ['KHH' => 0.6]), ['三重25.06', 'TRTC-BL10']);
same('站牌寫「捷運○○站」、前面有縣市的也是同名；市政府在桃園', [$ends('桃園', '市政府'), $ends('捷運龍山寺站', '三重')], [['TRA-1080', '桃園市政府24.99'], ['TRTC-BL10', '三重25.06']]);
same('不遠就有同名的車站時，不選只是有這幾個字的站牌', $ends('高雄', '新市'), ['TRA-4400', 'TRA-4190']);
same('前面說了系統的就是那個系統的車站', [$ends('高鐵台中', '新市')[0], $ends('台中', '新市')[0]], ['THSR-1040', 'TRA-3300']);
same('只是有這幾個字的：挑站牌多的那一帶', $ends('台中', '逢甲夜市')[1], '逢甲大學(福星路)24.18');
/* 夜市、老街只能用簡稱去找：別的生活圈有名得多的，不輸給近的同名站牌 */
$spot = function ($name, $region, $km, $worth, $exact, $short = 'head') { return ['name' => $name, 'region' => $region, 'pos' => [25.0 - $km / 111, 121.5], 'worth' => $worth, 'exact' => $exact, 'short' => $short]; };
$goal = [['name' => '這裡', 'region' => 'near', 'pos' => [25.0, 121.5], 'worth' => 0, 'exact' => true]];
$pick = function (array $list) use ($goal) { return [appPlacePair($list, $goal)[0]['name'], appPlacePair($goal, $list)[1]['name']]; };
$far = $spot('有名的', 'far', 60, 50, true);
same('簡稱：別處有一個有名得多的，選它；差不多有名時選近的', [$pick([$far, $spot('近的', 'near', 20, 15, true)]), $pick([$far, $spot('近的', 'near', 20, 25, true)])], [['有名的', '有名的'], ['近的', '近的']]);
same('簡稱：近的只是以簡稱開頭，那一帶站牌夠多就算有名', $pick([$spot('有名的', 'far', 60, 15, true), $spot('近的別墅', 'near', 5, 45 - APP_PLACE_LOOSE, false)]), ['近的別墅', '近的別墅']);
$loose = function ($km, $short) use ($pick, $spot) { return $pick([$spot('有名的', 'far', 60, 15, true), $spot('近的', 'near', $km, 45 - APP_PLACE_LOOSE, false, $short)])[0]; };
same('簡稱：在站名中間的，附近的才優先；只在括號裡的不優先', [$loose(5, 'inside'), $loose(20, 'inside'), $loose(20, 'head'), $loose(5, 'aside')], ['近的', '有名的', '近的', '有名的']);
unset($far['short']);
$here = array_diff_key($spot('近的', 'near', 20, 15, true), ['short' => 1]);
same('不是簡稱的照舊：同一個生活圈的優先', $pick([$far, $here]), ['近的', '近的']);
same('簡稱在站名的哪裡：前面的捷運、縣市名不算', array_map(function ($n) { return appPlacePart($n, '逢甲'); }, ['逢甲大學(福星路)', '捷運逢甲站', '臺中逢甲', '瑞芳火車站(逢甲路)', '新逢甲路口']), ['head', 'head', 'head', 'aside', 'inside']);
same('換成公車停的站名：前面寫了縣市的也換，縣市留著（後面只要那個縣市的）；別的地方不換',
    array_map('appPlaceStop', ['阿里山', '嘉義阿里山', '嘉義縣阿里山森林遊樂區', '臺東富岡碼頭', '屏東東港碼頭', '東港碼頭', '嘉義阿里山鄉公所', '台南龍山寺', '富岡']),
    ['阿里山轉運站', '嘉義阿里山轉運站', '嘉義縣阿里山轉運站', '臺東富岡漁港', '屏東東琉線碼頭站', '東琉線碼頭站', '嘉義阿里山鄉公所', '台南龍山寺', '富岡']);
same('用簡稱找到的會記下來，完整名稱找到的不會', [array_column(appPlaces('逢甲夜市', true, true, $env), 'short') !== [], array_column(appPlaces('龍山寺', true, true, $env), 'short')], [true, []]);
same('說的縣市沒有、選到的又離另一端很遠：當成找不到', [$ends('中正公園', '三多商圈', ['KHH' => 0.9]), $ends('中正公園', '三多商圈', ['KEE' => 0.9])], [[null, 'KRTC-R8'], ['中正公園25.13', 'KRTC-R8']]);
same('只搭公車：車站也算地點；只搭鐵路：不找站牌', [$ends('龍山寺', '三重', [], [], ['rail' => false]), $ends('龍山寺', '三重', [], [], ['bus' => false])], [['TRTC-BL10', '三重25.06'], ['TRTC-BL10', null]]);
same('車站沒有座標也找得到', $ends('沒有座標', '新市'), ['TRA-9990', 'TRA-4190']);
same('沒有同名的地方：名字裡有這些字的車站', $ends('三多', '新市')[0], 'KRTC-R8');
$env['stops'] = function () { throw new RuntimeException('down'); };
$r = appTripsEnds(['rail' => true, 'bus' => true, 'r' => 300, 'from' => ['type' => 'text', 'text' => '高雄'], 'to' => $at('TRA-4190')], $env);
same('站牌資料查不成：還有車站可以用，並記下來', [$r[0]['station']['uid'], count($env['failed'])], ['TRA-4400', 1]);

/* 車會停走路更近的站：改在那一站上下車 */
$spot = function ($uid, $m) { return ['uid' => $uid, 'pos' => [25.0 + $m / 111195, 121.5], 'out' => ['StationUID' => $uid]]; };
$stop = function ($uid, $hm, $pass = false) { return ['StationUID' => $uid, 'ArrivalTime' => $hm, 'DepartureTime' => $hm, 'Pass' => $pass]; };
$card = ['Start' => ['Station' => ['StationUID' => 'M-1'], 'Meters' => 600, 'Minutes' => 11, 'Access' => 'walk'], 'Goal' => ['Station' => ['StationUID' => 'M-5'], 'Meters' => 0, 'Minutes' => 0, 'Access' => ''], 'RailMinute' => 1438, 'DepartureMinute' => 1427, 'ArrivalMinute' => 1450,
         'Journey' => ['route' => 'M-1.M.M-5', 'DepartureMinute' => 1438, 'ArrivalMinute' => 1450, 'Legs' => [['Type' => 'ride', 'From' => ['StationUID' => 'M-1'], 'To' => ['StationUID' => 'M-5'], 'DepartureMinute' => 1438, 'DepartureTime' => '23:58', 'StopTimes' => [$stop('M-1', '23:58'), $stop('M-2', '23:59', true), $stop('M-3', '00:01'), $stop('M-4', '00:03'), $stop('M-5', '00:10')]]]]];
$asked = [];
$env = ['until' => null, 'failed' => new ArrayObject(), 'stations' => array_column([$spot('M-2', 10), $spot('M-3', 100), $spot('M-4', 300)], null, 'uid'),
        'sameRoute' => function ($code, $t) use (&$asked) { $asked[] = [$code, $t]; return ['route' => $code, 'DepartureMinute' => $t, 'ArrivalMinute' => 1450, 'Legs' => []]; }];
$here = ['pos' => [25.0, 121.5]];
$dep = ['minute' => 1420, 'by' => 'dep', 'timed' => true];
$near = function (array $c, array $at = [], array $e = []) use ($here, $dep, $env) {
    $r = appTripsCloser($c, $here, $here, $at + $dep, [], $e + $env);
    return [$r['Journey']['route'], $r['Start']['Station']['StationUID'], $r['Start']['Meters'], $r['DepartureMinute'], $r['ArrivalMinute']];
};
same('改在車會停、最近的那一站上車（通過不停的不算），時刻照那一站的', [$near($card), $asked], [['M-3.M.M-5', 'M-3', 100, 1441 - appPlanMinutes(100), 1450], [['M-3.M.M-5', 1441]]]);
$same = ['M-1.M.M-5', 'M-1', 600, 1427, 1450];
same('重查不到、比原來晚到、超出查的時段：照原來的', [$near($card, [], ['sameRoute' => function () { return null; }]), $near($card, [], ['sameRoute' => function ($c, $t) { return ['route' => $c, 'DepartureMinute' => $t, 'ArrivalMinute' => 1460]; }]), $near($card, ['end' => 1430])], [$same, $same, $same]);
$odd = $card;
$odd['Journey']['route'] = 'X-1.M.X-5';
$asked = [];
$r = appTripsCloser(['Goal' => ['Station' => ['StationUID' => 'M-5'], 'Meters' => 600, 'Minutes' => 11, 'Access' => 'walk'], 'Start' => ['Access' => ''] + $card['Start']] + $odd, $here, $here, $dep, [], $env);
same('路由字串裡沒有那班車的上下車站：照原來的，不重查', [$near($odd)[0], $r['Journey']['route'], $asked], ['X-1.M.X-5', 'X-1.M.X-5', []]);
same('本來就最近、搭公車去的：不用改', [$near(['Start' => ['Meters' => 90] + $card['Start']] + $card)[1], $near(['Start' => ['Access' => 'bus'] + $card['Start']] + $card)[1]], ['M-1', 'M-1']);
$r = appTripsCloser(['Start' => ['Access' => ''] + $card['Start'], 'Goal' => ['Station' => ['StationUID' => 'M-5'], 'Meters' => 600, 'Minutes' => 11, 'Access' => 'walk'], 'ArrivalMinute' => 1461] + $card, $here, $here, $dep, [],
                    ['sameRoute' => function ($c, $t) { return ['route' => $c, 'DepartureMinute' => $t, 'ArrivalMinute' => 1441]; }] + $env);
$walk = $card;
$walk['RailMinute'] = $walk['Journey']['DepartureMinute'] = 1435;
$walk['Journey']['route'] = 'N-1.walk-3.M-1.M.M-5';
array_unshift($walk['Journey']['Legs'], ['Type' => 'walk']);
$asked = [];
same('先在站內走到另一個月台的：改了以後不用走那一段', [$near($walk)[0], $asked], ['M-3.M.M-5', [['M-3.M.M-5', 1441]]]);
same('下車也一樣：提早在近的那一站下', [$r['Journey']['route'], $r['Goal']['Station']['StationUID'], $r['ArrivalMinute']], ['M-1.M.M-3', 'M-3', 1441 + appPlanMinutes(100)]);

/* 查一段時間：走不到又沒有公車的車站不能把走得到的淘汰掉 */
$found = array_map(function ($x) {
    list($uid, $meters, $dep, $arr) = $x;
    $end = function ($uid, $m) { return ['station' => ['uid' => $uid, 'pos' => [25.0, 121.5], 'out' => ['StationUID' => $uid]], 'meters' => $m, 'minutes' => appPlanMinutes($m), 'bus' => null, 'options' => [], 'place' => '']; };
    $j = ['DepartureMinute' => $dep, 'ArrivalMinute' => $arr, 'TravelMinutes' => $arr - $dep, 'TransferCount' => 0, 'Tags' => [], 'Fare' => ['Total' => 30], 'route' => $uid, 'DataTier' => 'timetable',
          'Legs' => [['Type' => 'ride', 'System' => 'TRA', 'LineUID' => 'TRA-WL', 'Class' => 'local', 'From' => ['StationUID' => $uid], 'To' => ['StationUID' => 'T-9'], 'DepartureMinute' => $dep, 'ArrivalMinute' => $arr]]];
    return ['run' => $uid === 'T-1' ? 0 : 1, 'shift' => 0, 'miss' => [false, false], 'x' => [$j, $end($uid, $meters), $end('T-9', 0), 0, $dep]];
}, [['T-1', 300, 550, 600], ['T-2', 2500, 590, 600]]);
$r = appPlanRail($found, ['kind' => 'place', 'pos' => [25.0, 121.5]], ['week' => 1, 'minute' => 540, 'by' => 'dep', 'timed' => true, 'end' => 660], ['prefer' => '', 'extra' => 0, 'limit' => 9], false, ['stations' => []]);
same('走得到的還在', in_array('T-1', array_column(array_column($r, 'Station'), 'StationUID'), true), true);

/* 座標附近沒有站牌：改用最近的站牌 */
$end = function ($m, $r = 300) { return ['od' => ['kind' => 'geo', 'lat' => 25.0, 'lon' => 121.5, 'r' => $r], 'stop' => $m === null ? null : ['Distance' => $m, 'Position' => ['Lat' => 25.01, 'Lon' => 121.5]]]; };
same('範圍裡有站牌：照原來的查', appTripsStop($end(200)), [$end(200)['od'], null]);
same('十公里內都沒有站牌：照原來的查', appTripsStop($end(null)), [$end(null)['od'], null]);
$r = appTripsStop($end(700));
same('改從最近的站牌查，走過去算一段', [$r[0]['lat'], $r[0]['r'], $r[1]['Legs'][0]['Meters'], $r[1]['Legs'][0]['Minutes'], isset($r[1]['Legs'][0]['Far'])], [25.01, (int) APP_PLAN_BUS_STOP, 700, appPlanMinutes(700), false]);
same('走不到的標出來', !empty(appTripsStop($end(5000))[1]['Legs'][0]['Far']), true);
$ride = ['Kind' => 'bus', 'Legs' => [['Type' => 'walk', 'Far' => true]]];
same('全程公車也一樣：有別的走法時不列要自己開車的', $names(appTripsRank([$k('a', 600, 700), $k('far', 600, 640, 0, null, $ride)], $q, false)), ['a']);
same('台灣大學也找台大', in_array('台大', appPlaceNames('國立臺灣大學'), true), true);

/* 公車的估計車程：國道客運上下車站中間隔一個生活圈以上才乘以比例 */
$min = function ($type, $from, $to, $scope = 'THB') { return (int) round(appBusOdMinutes(['scope' => $scope, 'route_type' => $type], 60000, 0, 0, ['city' => $from], ['city' => $to])); };
$fast = (int) round(100 * (int) APP_BUS_OD_FREEWAY_PERCENT / 100);
same('台北到新竹以南、反方向都算', [$min(13, 'TPE', 'HSZ'), $min(13, 'NWT', 'KHH'), $min(13, 'KHH', 'NWT')], [$fast, $fast, $fast]);
same('同一個或相鄰的生活圈、一般公路客運、市區公車照原來的', [$min(13, 'TPE', 'NWT'), $min(13, 'TPE', 'TAO'), $min(12, 'TPE', 'KHH'), $min(null, 'TPE', 'KHH'), $min(13, 'TPE', null), $min(null, 'TPE', 'HSZ', 'TPE')], [100, 100, 100, 100, 100, 240]);

/* 國道客運照班表的站間時間（appBusRunTimed）：五站，每隔 6 公里一站 */
$stops = array_map(function ($i) { return ['seq' => $i + 1, 'lat' => 2500000 + (int) round($i * 6000 / 1.1132), 'lon' => 12150000, 'city' => 'TPE', 'scope' => 'THB']; }, range(0, 4));
$timed = function (array $offs, array $use = [], $s = null) use ($stops) { $t = appBusRunTimed($s ?? $stops, $offs, $use + array_fill_keys(array_keys($offs), 1)); return $t === null ? null : array_map(function ($x) { return round($x / 60, 1); }, $t); };
same('每一站都有寫的照寫的', $timed(['A' => [1 => 0, 2 => 5, 3 => 12, 4 => 20, 5 => 31]]), [1 => 0.0, 2 => 5.0, 3 => 12.0, 4 => 20.0, 5 => 31.0]);
same('只寫頭尾：中間照距離分配', $timed(['A' => [1 => 0, 5 => 40]]), [1 => 0.0, 2 => 10.0, 3 => 20.0, 4 => 30.0, 5 => 40.0]);
same('班次多的算得比較重', $timed(['A' => [1 => 0, 5 => 40], 'B' => [1 => 0, 5 => 80]], ['A' => 3])[5], 40.0);
same('從中途站才發車的班次照站間算，不和起站混在一起', $timed(['A' => [1 => 0, 2 => 8, 3 => 16], 'B' => [3 => 0, 4 => 9, 5 => 18]]), [1 => 0.0, 2 => 8.0, 3 => 16.0, 4 => 25.0, 5 => 34.0]);
same('沒有班次寫到的那一段照距離估', $timed(['A' => [1 => 0, 4 => 30]])[5], round(30 + appBusOdDrive('THB', 6000, 0, 1), 1));
same('時間倒退、只有一站、快得不合理的不用', [$timed(['A' => [1 => 0, 2 => 9, 5 => 3]]), $timed(['A' => [3 => 0]]), $timed(['A' => [1 => 0, 5 => 3]])], [null, null, null]);

/* 市區公車站間很長的那一段開得比較快：只有那一段乘以比例，公路客運不變 */
$drive = function ($scope, array $gaps) { return appBusOdDrive($scope, array_sum($gaps), array_sum(array_map('appBusOdLong', $gaps)), count($gaps)); };
$m = (int) APP_BUS_OD_LONG_METERS;
$p = (int) APP_BUS_OD_LONG_PERCENT / 100;
same('不到長段的照原來的', round($drive('TPE', [$m - 1, 500]), 3), round(($m + 499) / APP_BUS_OD_SPEED_CITY + 2 * APP_BUS_OD_DWELL_MIN, 3));
same('長段只有那一段乘以比例，停靠時間照算', round($drive('TPE', [500, $m, 500]), 3), round((1000 + $m * $p) / APP_BUS_OD_SPEED_CITY + 3 * APP_BUS_OD_DWELL_MIN, 3));
same('公路客運不變', round($drive('THB', [$m * 2]), 3), round($m * 2 / APP_BUS_OD_SPEED_INTERCITY + APP_BUS_OD_DWELL_MIN, 3));

/* 公車的班次推算：固定班表、班距、對向折返、都沒有資料 */
$x = ['lag' => ['0|0' => [1 => 0, 2 => 10, 3 => 30], '1|0' => [1 => 0, 2 => 12]], 'offs' => ['A' => [1 => 0, 2 => 8, 3 => 25]], 'svc' => ['平日' => ['weekmask' => 62, 'special' => null], '週日' => ['weekmask' => 1, 'special' => null]], 'rows' => []];
$fix = [0 => [0 => [['on' => '平日', 'dep' => [420, 360], 'offset' => null], ['on' => '平日', 'dep' => [480], 'offset' => 'A'], ['on' => '週日', 'dep' => [600], 'offset' => null]]]];
$gap = function (array $list) { return [0 => [0 => array_map(function ($e) { return ['on' => '平日', 'every' => $e]; }, $list)]]; };
$starts = function (array $rows, $dir = 0, $week = 2, $var = 0) use ($x) { $l = appBusRunStarts(['rows' => $rows] + $x, $dir, $var, $week, '2026-12-29'); return $l === null ? null : array_column($l, 0); };
$turn = function (array $rows, $dir = 1) use ($x) { return appBusRunTurn(['rows' => $rows] + $x, $dir, 0, 2, '2026-12-29'); };
same('固定班表：那天有開的，依時刻排', [$starts($fix), $starts($fix, 0, 0), $starts($fix, 0, 6)], [[360, 420, 480], [600], []]);
same('這個變體沒有自己的班表：用同一條子路線的', $starts($fix, 0, 2, 1), [360, 420, 480]);
same('班距：每隔平均班距一班，結尾是末班車', $starts($gap([[360, 420, 22.5]])), [360, 383, 405, 420]);
same('班距：時段相連接著排、中斷重新起算', $starts($gap([[360, 380, 15], [380, 400, 10], [600, 610, 5]])), [360, 375, 390, 400, 600, 605, 610]);
same('班距：時段重疊不重複排', $starts($gap([[360, 420, 20], [360, 440, 30]])), [360, 380, 400, 420, 440]);
same('固定班表和班距都有：合在一起，同一分鐘只算一班', $starts([0 => [0 => array_merge($fix[0][0], $gap([[420, 440, 10]])[0][0])]]), [360, 420, 430, 440, 480]);
same('只有對向有：開到底站（有站間時間的照它）再加折返的時間', array_column($turn($fix), 0), [360 + 30 + (int) APP_BUS_RUN_TURN_MINUTES, 420 + 30 + (int) APP_BUS_RUN_TURN_MINUTES, 480 + 25 + (int) APP_BUS_RUN_TURN_MINUTES]);
same('對向照班距排的，折返後也是照班距排的', array_column($turn($gap([[360, 380, 20]])), 2), [true, true]);
same('兩個方向都沒有、方向 2（沒有對向）：不推算', [$starts([]), $turn([]), $turn($fix, 2)], [null, null, null]);
$exact = function (array $runs) { return appTripsExact(['Legs' => [['Type' => 'ride']]], [[360, 380]], false, ['day' => new DateTimeImmutable('2026-12-29'), 'busRuns' => function () use ($runs) { return $runs; }]); };
same('查一段時間：班表的每一班都列，照班距排的、只有首末班的隔一段時間才列', [$exact([[360, 360]]), $exact([[360, 360, true]]), $exact([[300, 1300]])], [true, false, false]);

/* 指定路由的公車段沒寫子路線：每一條都對時刻，用最早到的（往回找是最晚開的），那天沒開的跳過 */
$sub = function ($name, array $deps, array $others = []) { return ['EstMinutes' => 10, 'Others' => $others, 'Legs' => [['Type' => 'ride', 'SubRouteUID' => $name, 'EstMinutes' => 10, 'deps' => $deps]]]; };
$env = ['until' => null, 'day' => new DateTimeImmutable('2026-12-29'), 'busRuns' => function ($ride) { return array_map(function ($d) { return [$d, $d]; }, $ride['deps']); }];
$at = function (array $bus, $t, $back) use ($env) { $x = appTripsCatchBus($bus, $t, $back, $env); return $x === null ? null : [$x[0]['Legs'][0]['SubRouteUID'], $x[3][0][0]]; };
$bus = $sub('A', [], [$sub('B', [500, 540]), $sub('C', [520])]);
same('沒寫子路線：用接得上的那一條', [$at($bus, 505, false), $at($bus, 545, true), $at($sub('A', []), 505, false)], [['C', 520], ['C', 520], null]);

echo $count - $fail, " 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
