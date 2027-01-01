<?php
/**
 * 例假日的測試（libs/txapi/holiday.php）：指定日期是例假日時用例假日的班次，只給星期時照舊。
 * 用本機的離線資料（鐵路和公車都要有），不連網路；例假日用測試自己的，不讀也不寫 custom/ 的設定。改了 holiday.php、finderdb.php 的 weekmask 或各查詢篩班次的地方就跑一次。
 *
 *   php agent/skills/rail-transfer/scripts/holiday_test.php        （在 server/ 執行；有失敗時結束代碼 1）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

// 子程序：照班次代碼查各站時刻，印出 API 的回應（appSend 送出後會結束程式）
if (($argv[1] ?? '') === '--stops') {
    preg_match('/^([A-Z]+)-([A-Za-z0-9]+)-([RP])([0-9a-f]{' . APP_RUN_HASH_LEN . '})-([0-9-]+)-w([0-7])$/', $argv[2], $mm);
    appTrainStopsMetro($argv[2], $mm);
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

// 下一個星期三當成例假日（星期三平常是平日班表，換了一定看得出來）
$wed = (new DateTimeImmutable('today', new DateTimeZone('Asia/Taipei')))->modify('next wednesday');
$ymd = function ($n) use ($wed) { return $wed->modify(($n < 0 ? '' : '+') . $n . ' days')->format('Y-m-d'); };
$holidays = [$ymd(0) => ['zh' => '測試節', 'en' => 'Test Day']];
holidayAll($holidays);

/* 星期 → 日子的種類 */
$types = function ($date) { holidayBase($date); return array_map('holidayDayType', range(0, 6)); };
ok('查例假日當天：那個星期幾換成例假日', $types($ymd(0)) === [0, 1, 2, 7, 4, 5, 6], $types($ymd(0)));
ok('查前一天、隔天、三天後：鄰近的那一天一樣認得', $types($ymd(-1)) === [0, 1, 2, 7, 4, 5, 6] && $types($ymd(1)) === [0, 1, 2, 7, 4, 5, 6] && $types($ymd(3)) === [0, 1, 2, 7, 4, 5, 6]);
ok('一週後的同一個星期幾不是例假日', $types($ymd(7)) === range(0, 6) && $types($ymd(-7)) === range(0, 6));
ok('只給星期：不看例假日', $types(null) === range(0, 6));
ok('名稱', holidayOn($ymd(0)) === ['date' => $ymd(0), 'name' => ['Zh_tw' => '測試節', 'En' => 'Test Day']] && holidayOn($ymd(1)) === null && holidayOn(null) === null);

// 算過的會記著：換了設定、換了查詢日都要重算
holidayBase($ymd(0));
$before = holidayDayType(3);
holidayAll([]);
$none = holidayDayType(3);
holidayAll($holidays);
ok('設定改了就重算', [$before, $none, holidayDayType('3')] === [7, 3, 7], [$before, $none, holidayDayType('3')]);

/* finder 沒帶日期也沒帶星期：今天是例假日就照例假日；帶星期的不看 */
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Taipei'));
$w = (int) $today->format('w');
holidayAll([$today->format('Y-m-d') => ['zh' => '測試節', 'en' => 'Test Day']]);
holidayBase(null);
$_GET = ['week' => (string) $w];
ok('finder 帶星期：不看例假日', finderWeek(true) === [$w, null] && holidayDayType($w) === $w);
$_GET = [];
ok('finder 不篩星期的查詢照舊', finderWeek(false) === [null, null] && holidayBase() === null);
ok('finder 沒帶日期：今天是例假日就照例假日', finderWeek(true) === [$w, null] && holidayDayType($w) === 7);
holidayAll($holidays);

/* 資料庫：例假日的班次。時刻表有寫國定假日的照它，沒寫的和星期日一樣 */
$db = appDb();
foreach (FINDER_TRAIN_SYSTEMS as $sys) {
    $data = $sys === 'TRA' ? finderDbLoad('/v3/Rail/TRA/GeneralTrainTimetable')['TrainTimetables']
          : array_map(function ($r) { return $r['GeneralTimetable'] ?? $r; }, finderDbLoad('/v2/Rail/THSR/GeneralTimetable'));
    $field = finderDbHolidayField($data);
    $want = count(array_filter($data, function ($t) use ($field) { return !empty($t['ServiceDay'][$field]); }));
    unset($data);
    ok("{$sys}：例假日的班數", (int) $db->value('SELECT COUNT(*) FROM train WHERE system = ? AND weekmask & 128', [$sys]) === $want && $want > 0, $want);
}
foreach (FINDERDB_METRO_SYSTEMS as $sys) {
    if (!finderDbHasStationTimetable($sys)) {
        continue;
    }
    // 每一站每條路線：原始時刻表的例假日班數＝資料庫 bit 7 的班數
    $raw = [];
    foreach (finderDbLoad('/v2/Rail/Metro/StationTimeTable/' . $sys) as $x) {
        $k = finderDbUID($sys, $x['StationID']) . '|' . ($x['LineID'] ?? '');
        foreach (['NationalHolidays', 'Sunday'] as $f) {
            $raw[$k][$f] = ($raw[$k][$f] ?? 0) + (empty($x['ServiceDay'][$f]) ? 0 : count($x['Timetables']));
        }
    }
    $got = [];
    foreach ($db->all("SELECT g.station_uid u, json_extract(g.info, '$.LineIDs[0]') l, COUNT(d.group_id) n FROM metro_group g JOIN metro_dep d USING (group_id)
                       WHERE g.system = ? AND g.source = 'timetable' AND g.weekmask & 128 GROUP BY 1, 2", [$sys]) as $r) {
        $got[$r['u'] . '|' . $r['l']] = (int) $r['n'];
    }
    $want = array_filter(array_map(function ($r) { return $r['NationalHolidays'] ?: $r['Sunday']; }, $raw));
    ksort($got);
    ksort($want);
    ok("{$sys}：各站例假日的班數和原始時刻表一樣", $got === $want && $want, [array_diff_assoc($want, $got), count($got), count($want)]);
}
ok('星期日有車的站，例假日也有車', !$db->all('SELECT station_uid FROM metro_group GROUP BY station_uid HAVING MAX(weekmask & 1) > 0 AND MAX(weekmask & 128) = 0'));

/* 公車的服務日 */
$svc = function ($mask, $holidays = null, $special = null) { return ['weekmask' => $mask, 'holidays' => $holidays, 'special' => $special === null ? null : json_encode($special)]; };
ok('公車：沒有國定假日旗標的用星期日', appBusServiceOn($svc(65), 7, $ymd(0)) && !appBusServiceOn($svc(62), 7, $ymd(0)) && !appBusServiceOn($svc(null), 7, null));
ok('公車：有旗標的照旗標，不看星期', appBusServiceOn($svc(62, 1), 7, $ymd(0)) && !appBusServiceOn($svc(127, 0), 7, $ymd(0)) && appBusServiceOn($svc(127, 0), 3, $ymd(0)));
ok('公車：指定日期的停駛、加開優先', !appBusServiceOn($svc(65, 1, [['Dates' => [$ymd(0)], 'ServiceStatus' => 0]]), 7, $ymd(0)) && appBusServiceOn($svc(62, 0, [['Dates' => [$ymd(0)], 'ServiceStatus' => 1]]), 7, $ymd(0)));
$net = appBusNet();
ok('公車路網檔：每個樣式記 ' . APP_NET_DAYS . ' 種日子', count($net->hours) === count($net->keys) * APP_NET_DAYS, [count($net->hours), count($net->keys)]);

/* 整個查詢：例假日的結果＝時刻表相同的那一天，前後的營運日也對 */
$ask = function ($from, $to, $date, $time, array $more = [], $week = null) {
    holidayBase($date);   // API 由 appParamWeek 設定
    $cache = &appRouterCache();
    $memo = &appLegTrainsMemo();
    $cache = $memo = [];   // 一次請求只查一天：前一次查的班次先放掉（兩份是配套的，要一起清）
    $q = $more + ['trunk' => '', 'trunk_route' => null, 'from' => appTripsEndCode($from), 'to' => appTripsEndCode($to), 'rail' => true, 'bus' => false,
        'week' => $week ?? (int) (new DateTime($date))->format('w'), 'date' => $date, 'by' => 'dep', 'day' => null, 'search' => $time, 'start' => null, 'end' => null, 'sort' => 'arrival', 'extra' => 0,
        'no_coach' => false, 'limit' => 6, 'max_transfers' => null, 'r' => null, 'routes' => []];
    return appTripsCompute($q, appPlanEnv());
};
$brief = function ($r) {
    return array_map(function ($j) { return [$j['route'], $j['DepartureTime'], $j['ArrivalTime'], array_map(function ($l) { return preg_replace('/-w\d$/', '', (string) ($l['RunCode'] ?? $l['TrainNo'] ?? '')); }, $j['Legs'])]; }, $r[0]['journeys']);
};
$sun = $wed->modify('+7 days')->modify('next sunday')->format('Y-m-d');   // 前後三天都沒有例假日的星期日
$differ = 0;
foreach ([['TRA-1000', 'TRA-3300', 480], ['THSR-1000', 'THSR-1040', 1020], ['TRTC-R10', 'TYMC-A13', 420], ['TRA-0960', 'TMRT-G11', 540]] as list($a, $b, $t)) {
    $h = $ask($a, $b, $ymd(0), $t);
    ok("{$a}→{$b}：例假日和星期日一樣", $brief($h) === $brief($ask($a, $b, $sun, $t)) && count($brief($h)) > 0, [$brief($h), $brief($ask($a, $b, $sun, $t))]);
    ok("{$a}→{$b}：回應寫明是哪個節日", ($h[1]['holiday']['name']['Zh_tw'] ?? '') === '測試節' && $h[1]['week'] === 3, $h[1]);
    holidayAll([]);
    $plain = $brief($ask($a, $b, $ymd(0), $t));
    holidayAll($holidays);
    ok("{$a}→{$b}：只給星期時和沒有例假日一樣", $brief($ask($a, $b, null, $t, [], 3)) === $plain && $plain !== []);
    $differ += $plain !== $brief($h) ? 1 : 0;
}
ok('例假日的班次和平日不同（至少兩個起訖）', $differ >= 2, $differ);
// 高雄捷運的時刻表把國定假日寫在週六那一張
$sat = $wed->modify('+7 days')->modify('next saturday')->format('Y-m-d');
$h = $brief($ask('KRTC-R3', 'KRTC-R24', $ymd(0), 600));
ok('高雄捷運：例假日用時刻表自己註明的那一張', $h === $brief($ask('KRTC-R3', 'KRTC-R24', $sat, 600)) && $h !== [], [$h, $brief($ask('KRTC-R3', 'KRTC-R24', $sat, 600))]);
// 例假日隔天的凌晨還是例假日的營運日；例假日當天的凌晨是前一天的
$night = $brief($ask('TRTC-R10', 'TRTC-R28', $ymd(1), 10));
ok('隔天凌晨：還是例假日的深夜班次', $night === $brief($ask('TRTC-R10', 'TRTC-R28', $wed->modify('+7 days')->modify('next monday')->format('Y-m-d'), 10)) && $night !== [], $night);

/* 捷運班次代碼：例假日的寫 -w7，照代碼查得到同一班 */
$code = '';
foreach ($ask('TRTC-R10', 'TRTC-R28', $ymd(0), 600)[0]['journeys'][0]['Legs'] as $l) {
    $code = $l['RunCode'] ?? $code;
}
ok('捷運班次代碼帶 -w7', substr($code, -3) === '-w7' && preg_match('/^([A-Z]+)-([A-Za-z0-9]+)-([RP])([0-9a-f]{' . APP_RUN_HASH_LEN . '})-([0-9-]+)-w([0-7])$/', $code) === 1, $code);

$out = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d log_errors=0 ' . escapeshellarg(__FILE__) . ' --stops ' . escapeshellarg($code)), true);
ok('照 -w7 的代碼查各站時刻：星期寫例假日，沒有警告', ($out['meta']['week'] ?? null) === 7 && $out['meta']['weekday'] === 'Holiday' && count($out['data']['Stops']) > 1, $out['meta'] ?? null);

/* 每條捷運路線、每一站的第一班、中間一班、最後一班：代碼都找得回來，而且只列到這班車的終點站。平日與例假日 */
$bad = [];
$short = 0;
foreach ([3, 7] as $type) {
    $from = transferRouterData(appDb(), $type);
    $fresh = transferRouterData(appDb(), $type);   // 沒有查過方案的資料，和直接呼叫 API 一樣
    foreach ($from['patterns'] as $pk => $p) {
        for ($j = 0, $end = count($p['st']) - 1; $j < $end; $j++) {
            $list = transferPatternDepartures($from, $pk, $j);
            foreach ($list ? array_unique([0, intdiv(count($list), 2), count($list) - 1]) : [] as $i) {
                list($sec, $gid) = $list[$i];
                $par = appTrainMetroPar($fresh, $p['system'], $p['line'], 'P', substr(sha1($pk), 0, APP_RUN_HASH_LEN), "{$j}-{$gid}-{$sec}");
                $ending = array_search($from['groupInfo'][$gid]['ending'], array_slice($p['st'], $j + 1, null, true), true);
                $want = $ending === false || $p['st'][0] === $p['st'][$end] ? $end : $ending;
                $short += $want < $end ? 1 : 0;
                if ($par === null || array_slice($par, 1, 3) !== [$pk, $j, $want] || count(transferRideStops($fresh, $par)) !== $want - $j + 1) {
                    $bad[] = "{$pk} {$j} {$gid} {$sec}";
                }
            }
        }
    }
}
ok('捷運班次代碼：每一班都找得回來，提早結束的只列到終點站', !$bad && $short > 0, [count($bad), array_slice($bad, 0, 3), $short]);
preg_match('/^([A-Z]+)-([A-Za-z0-9]+)-P([0-9a-f]+)-(\d+)-(\d+)-(\d+)-w7$/', $code, $c);
list(, $sys, $line, $hash, $j, $gid, $sec) = $c;
$lost = ['沒有這個時刻' => ['P', $hash, "{$j}-{$gid}-" . ($sec + 1)], '沒有這個時刻群組' => ['P', $hash, "{$j}-0-{$sec}"], '沒有這一站' => ['P', $hash, "999-{$gid}-{$sec}"], '沒有這條營運路線' => ['P', str_repeat('0', strlen($hash)), "{$j}-{$gid}-{$sec}"],
         '缺一段' => ['P', $hash, "{$j}-{$gid}"], '空的' => ['P', $hash, '--'], '沒有整列車資料' => ['R', $hash, '0']];
ok('捷運班次代碼不對：找不到，不硬算', !array_filter($lost, function ($x) use (&$fresh, $sys, $line) { return appTrainMetroPar($fresh, $sys, $line, ...$x) !== null; }));

/* 公車：例假日和星期日同樣的班次（沒有指定日期停駛、加開的班表） */
$bad = [];
$subs = array_column(appBusDb()->all('SELECT DISTINCT t.subroute_uid s FROM trip t JOIN service v USING (service_id) WHERE v.special IS NULL AND v.holidays IS NULL AND v.tag IS NULL
                                      AND t.subroute_uid NOT IN (SELECT subroute_uid FROM trip JOIN service USING (service_id) WHERE special IS NOT NULL OR holidays IS NOT NULL OR tag IS NOT NULL)
                                      ORDER BY 1 LIMIT 3000'), 's');
foreach (array_slice($subs, 0, 3000) as $i => $s) {
    if ($i % 60) {
        continue;
    }
    holidayBase($ymd(0));
    $h = appBusOdRuns($s, 0, 0, 1, $wed);
    holidayBase($sun);
    if ($h !== appBusOdRuns($s, 0, 0, 1, new DateTimeImmutable($sun))) {
        $bad[] = $s;
    }
}
ok('公車：例假日和星期日的班次一樣', $subs && !$bad, $bad);

/* 後臺的快選名稱 */
$names = json_decode((string) file_get_contents($root . '/libs/txapi/data/holiday_names.json'), true)['Names'];
ok('快選名稱：中英文都有、不重複', count($names) > 10 && count(array_unique(array_column($names, 'zh'))) === count($names) && !array_filter($names, function ($n) { return trim($n['zh']) === '' || trim($n['en']) === '' || (isset($n['day']) && !preg_match('/^\d\d-\d\d$/', $n['day'])); }));

echo $fail ? "失敗 {$fail}／{$count}\n" : "全部通過（{$count} 項）\n";
exit($fail ? 1 : 0);
