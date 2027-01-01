<?php
/**
 * 旅程的經由站（libs/txapi/app/via.php、trips.php）：用本機的離線資料實際查，看走法有沒有照順序經過、時刻接不接得上、同一班車有沒有合成一段。
 * 只看規則，不比對某一班車的時刻，資料更新後照樣能跑。改了 via.php、trips.php 或 route.php 就跑一次。
 *
 *   php agent/skills/rail-transfer/scripts/via_test.php        （在 server/ 執行；有失敗時結束代碼 1）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

// 子程序（見最後的記憶體檢查）：用主機的記憶體上限查一個，印出幾個方案；丟例外時是例外的名稱
if (($argv[1] ?? '') === '--one') {
    list(, , $codes, $search, $date) = $argv;
    $codes = explode(',', $codes);
    $vias = [];
    foreach (array_slice($codes, 1, -1) as $i => $c) {
        $vias['via' . ($i + 1)] = appTripsEndCode($c);
    }
    holidayBase($date);
    try {
        echo 'n=' . appTripsCompute(['trunk' => '', 'trunk_route' => null, 'vias' => $vias, 'from' => appTripsEndCode($codes[0]), 'to' => appTripsEndCode(end($codes)), 'rail' => true, 'bus' => true,
                                     'week' => (int) (new DateTime($date))->format('w'), 'date' => $date, 'by' => 'dep', 'day' => null, 'search' => (int) $search, 'start' => null, 'end' => null,
                                     'sort' => 'arrival', 'extra' => 0, 'no_coach' => false, 'limit' => 10, 'max_transfers' => null, 'r' => null, 'routes' => []], appPlanEnv())[0]['count'];
    } catch (Throwable $e) {
        echo get_class($e) . ' ' . $e->getMessage();
    }
    exit;
}

$fail = 0;
$count = 0;
function ok($what, $pass, $more = '')
{
    global $fail, $count;
    $count++;
    if (!$pass) {
        $fail++;
        echo "✗ {$what}" . ($more === '' ? '' : "：{$more}") . "\n";
    }
}

// 避開例假日：找下一個照平常班表開的星期三
$day = new DateTimeImmutable('next wednesday', new DateTimeZone('Asia/Taipei'));
while (holidayBase($day->format('Y-m-d')) !== null && holidayDayType(3) !== 3) {
    $day = $day->modify('+7 days');
}
$date = $day->format('Y-m-d');

/** 查一次：$codes 是起點、經由站、終點；$more 蓋掉參數（search、start、end、by、day、routes…） */
$find = function (array $codes, array $more = []) use ($date) {
    $vias = [];
    foreach (array_slice($codes, 1, -1) as $i => $c) {
        $vias['via' . ($i + 1)] = is_array($c) ? $c : appTripsEndCode($c);
    }
    $q = $more + ['trunk' => '', 'trunk_route' => null, 'vias' => $vias, 'from' => appTripsEndCode($codes[0]), 'to' => appTripsEndCode(end($codes)), 'rail' => true, 'bus' => false,
                  'week' => 3, 'date' => $date, 'by' => 'dep', 'day' => null, 'search' => 540, 'start' => null, 'end' => null, 'sort' => 'arrival', 'extra' => 0, 'no_coach' => false,
                  'limit' => 10, 'max_transfers' => null, 'r' => null, 'routes' => []];
    return appTripsCompute($q, appPlanEnv())[0];
};
$rides = function (array $j) { return array_values(array_filter($j['Legs'], function ($l) { return $l['Type'] === 'ride'; })); };

/** 每個方案都照順序經過、時刻往前走、頭尾對得上 */
$sound = function ($what, array $d, array $codes) {
    ok("{$what}：有方案", $d['count'] > 0, (string) $d['Reason']);
    $vias = array_slice($codes, 1, -1);
    ok("{$what}：Vias 照填的順序", array_column($d['Vias'], 'StationUID') === $vias, json_encode(array_column($d['Vias'], 'StationUID')));
    foreach ($d['journeys'] as $j) {
        $t = $j['DepartureMinute'];
        $good = array_column($j['Vias'], 'StationUID') === $vias;
        foreach ($j['Vias'] as $v) {
            $good = $good && $v['ArrivalMinute'] >= $t && $v['DepartureMinute'] >= $v['ArrivalMinute'];
            $t = $v['DepartureMinute'];
        }
        $good = $good && $t <= $j['ArrivalMinute'];
        $end = $j['DepartureMinute'];
        foreach ($j['Legs'] as $l) {
            $good = $good && ($l['Type'] === 'walk' || $l['DepartureMinute'] >= $end);
            $end = $l['Type'] === 'walk' ? $end + $l['Minutes'] : $l['ArrivalMinute'];
        }
        ok("{$what}：{$j['DepartureTime']}→{$j['ArrivalTime']} 照順序經過、接得上", $good && $end <= $j['ArrivalMinute'], $j['route']);
    }
    return $d['journeys'];
};

/* Melix 的例子：汐止 → 高鐵苗栗 → 大慶 → 南屯 */
$trip = ['TRA-0960', 'THSR-1035', 'TRA-3320', 'TMRT-G11'];
$list = $sound('汐止→南屯', $find($trip), $trip);
ok('汐止→南屯：都搭高鐵到苗栗', !array_filter($list, function ($j) { return !in_array('THSR', array_column($j['Legs'], 'System'), true); }));
ok('不早於查的時刻出發', !array_filter($list, function ($j) { return $j['DepartureMinute'] < 540; }));
$arr = $sound('以抵達為準', $find($trip, ['by' => 'arr', 'search' => 1080, 'sort' => 'late']), $trip);
ok('以抵達為準：不晚於查的時刻', !array_filter($arr, function ($j) { return $j['ArrivalMinute'] > 1080; }));
$back = array_reverse($trip);
$sound('對調', $find($back), $back);

/* 同一班車開過去也算經由，合成一段 */
foreach (['高鐵' => ['THSR-1000', 'THSR-1040', 'THSR-1070'], '捷運' => ['TRTC-BL07', 'TRTC-BL12', 'TRTC-BL18']] as $name => $codes) {
    $list = $sound("{$name}同車", $find($codes), $codes);
    $one = array_filter($list, function ($j) use ($rides) { return count($rides($j)) === 1 && $j['TransferCount'] === 0 && $j['Vias'][0]['Through'] === true; });
    ok("{$name}同車：有一班直接開過去的，合成一段", (bool) $one);
}

/* 說要在那裡轉車：直接開過去的之外，一定有一個在每個經由站都下車換車的 */
$off = function (array $j) { return !array_filter($j['Vias'], function ($v) { return $v['Through']; }); };
foreach (['台鐵' => ['TRA-1000', 'TRA-7190', 'TRA-7000'], '高鐵' => ['THSR-1040', 'THSR-1050', 'THSR-1070'], '捷運' => ['TRTC-R28', 'TRTC-R22', 'TRTC-R02'], '兩個經由站' => ['TRA-1000', 'TRA-1080', 'TRA-1210', 'TRA-3300']] as $name => $codes) {
    foreach (['出發' => [], '抵達' => ['by' => 'arr', 'search' => 1080, 'sort' => 'late'], '一段時間' => ['search' => null, 'start' => 540, 'end' => 660]] as $how => $more) {
        $list = $sound("{$name}換車（{$how}）", $find($codes, $more), $codes);
        ok("{$name}換車（{$how}）：有真的下車換車的", (bool) array_filter($list, $off));
        // 換的是別班車：前後兩段不可以是同一個班次
        $same = array_filter($list, function ($j) use ($rides) {
            $r = array_map(function ($l) { return $l['RunCode'] ?? $l['TrainNo'] ?? null; }, $rides($j));
            return array_filter(array_keys($r), function ($i) use ($r) { return $i > 0 && $r[$i] !== null && $r[$i] === $r[$i - 1]; });
        });
        ok("{$name}換車（{$how}）：換的是別班車", !$same, json_encode(array_column($same, 'route')));
    }
}
$codes = ['TRTC-R28', 'TRTC-R22', 'TRTC-R02'];
$list = $find($codes)['journeys'];
$one = array_values(array_filter($list, $off))[0] ?? null;
ok('捷運沒有出站的換車：票價和直達一樣', $one !== null && $one['Fare']['Total'] === ($find(['TRTC-R28', 'TRTC-R02'])['journeys'][0]['Fare']['Total'] ?? null), (string) ($one['Fare']['Total'] ?? 'null'));
$next = $one === null ? [] : $find($codes, ['search' => null, 'start' => $one['DepartureMinute'] + 1, 'end' => $one['DepartureMinute'] + 120, 'routes' => [$one['route']], 'limit' => 3])['journeys'];
ok('換車走法的前後班也是換車的', $next && !array_filter($next, function ($j) use ($off, $one) { return !$off($j) || $j['route'] !== $one['route']; }), $one['route'] ?? '');

/* 說要在那裡轉公車：鐵路、公車都找時，捷運比較快也要列一個在經由站改搭公車的；只搭鐵路時不會有 */
$codes = ['TRA-0960', 'TRA-0990', 'TRTC-BR02'];
foreach (['出發' => [], '抵達' => ['by' => 'arr', 'search' => 720, 'sort' => 'late'], '一段時間' => ['search' => null, 'start' => 540, 'end' => 660]] as $how => $more) {
    ok("在經由站轉公車（{$how}）", (bool) array_filter($sound("在經由站轉公車（{$how}）", $find($codes, $more + ['bus' => true]), $codes), 'appTripsViaToBus'));
}
ok('只搭鐵路：沒有在經由站轉公車的', !array_filter($find($codes)['journeys'], 'appTripsViaToBus'));

/* 經由站就在起點、終點旁邊（捷運台北車站和高鐵台北），那一頭又搭公車：兩段步行都要算進出發、抵達時刻（$sound 會檢查） */
foreach ([['TRA-1040', 'TRTC-BL12', 'THSR-1000'], ['THSR-1000', 'TRTC-BL12', 'TRA-1040']] as $codes) {
    foreach (['出發' => [], '抵達' => ['by' => 'arr', 'search' => 840, 'sort' => 'late']] as $how => $more) {
        $name = '經由站在' . ($codes[0] === 'THSR-1000' ? '起點' : '終點') . "旁邊（{$how}）";
        $list = $sound($name, $find($codes, $more + ['rail' => false, 'bus' => true]), $codes);
        ok("{$name}：連著兩段步行", (bool) array_filter($list, function ($j) {
            $legs = $j['Vias'][0]['StationUID'] === $j['Legs'][0]['To']['StationUID'] ? $j['Legs'] : array_reverse($j['Legs']);
            return $legs[0]['Type'] === 'walk' && $legs[1]['Type'] === 'walk';
        }));
        ok("{$name}：沒有超出查的時刻", !array_filter($list, function ($j) use ($more) { return $more ? $j['ArrivalMinute'] > 840 : $j['DepartureMinute'] < 540; }));
    }
}

/* 起點、終點同一站：去經由站再回來，票價是兩張票 */
$codes = ['TRTC-BL12', 'TRTC-BL18', 'TRTC-BL12'];
$list = $sound('回到起點', $find($codes), $codes);
$half = $find(['TRTC-BL12', 'TRTC-BL18'])['journeys'][0]['Fare']['Total'] ?? null;
ok('回到起點：票價是來回兩張', $list && $half !== null && $list[0]['Fare']['Total'] === $half * 2, ($list[0]['Fare']['Total'] ?? 'null') . ' / ' . $half);

/* 首末班、一段時間、指定路由的前後班 */
$codes = ['TRA-1000', 'TRA-2210', 'TRA-3300'];
$d1 = $sound('首班', $find($codes, ['day' => 'first', 'search' => APP_SERVICE_DAY_START]), $codes);
$d2 = $sound('末班', $find($codes, ['day' => 'last', 'by' => 'arr', 'search' => APP_SERVICE_DAY_END]), $codes);
ok('首班比末班早', $d1 && $d2 && $d1[0]['ArrivalMinute'] < $d2[0]['DepartureMinute']);
$win = $sound('一段時間', $find($codes, ['search' => null, 'start' => 540, 'end' => 660]), $codes);
ok('一段時間：都在時段裡出發', !array_filter($win, function ($j) { return $j['DepartureMinute'] < 540 || $j['DepartureMinute'] > 660; }));
$one = $find($codes)['journeys'][0] ?? null;
$next = $one === null ? [] : $sound('同一種走法的後一班', $find($codes, ['search' => null, 'start' => $one['DepartureMinute'] + 1, 'end' => $one['DepartureMinute'] + 180, 'routes' => [$one['route']], 'limit' => 1]), $codes);
ok('後一班：同一種走法、比較晚', $next && $next[0]['route'] === $one['route'] && $next[0]['DepartureMinute'] > $one['DepartureMinute']);

/* 找不到的經由站：說是哪一個 */
$d = $find(['TRA-1000', 'TRA-2210', ['type' => 'text', 'text' => '沒有這個地方ㄅㄆㄇ', 'chance' => []], 'TRA-3300']);
ok('找不到的經由站', [$d['Reason'], $d['Missing']] === ['placeNotFound', 'via2'], $d['Reason'] . ' ' . $d['Missing']);

/* 有公車的（公車資料在的時候） */
if (transportOpen('bus') && ($end = appTripsEndCode('GEO-2504780-12151700')) !== null) {
    $codes = ['TRA-1000', 'GEO-2503360-12156450', 'TRA-0980'];
    $list = $sound('經過地圖上的位置', $find($codes, ['bus' => true]), $codes);
    ok('走到經由站的步行段有標記', (bool) array_filter($list, function ($j) { return array_filter($j['Legs'], function ($l) { return !empty($l['Via']); }); }));
}

/* 主機的記憶體上限（128M，沒有 opcache）：多找「在經由站轉公車」時記憶體不夠，不可以讓整趟都查不到。一個查詢一個程序 */
foreach (['TRA-0960,TRA-0900,TRA-4080,TRTC-BL12 489', 'TRA-7190,TRA-3300,TRTC-R28 469', 'THSR-1070,TRA-7000,TRA-0900 508', 'TRA-1210,TRA-3300,TRA-4080 600',
          'TRTC-R28,TRA-1040,TRA-3300 860', 'TRA-0960,TRA-4080,TRA-7000 1048'] as $c) {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d opcache.enable_cli=0 -d memory_limit=128M -d log_errors=0 ' . escapeshellarg(__FILE__) . " --one {$c} {$date}");
    ok("記憶體 128M：{$c}", preg_match('/^n=[1-9]/', $out) === 1, $out);
}

echo $count - $fail, " 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
