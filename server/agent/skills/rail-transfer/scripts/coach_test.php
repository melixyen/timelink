<?php
/**
 * 國道客運幹線（libs/txapi/app/coach.php）的測試和核對報告。前半不讀資料；後半用本機的離線資料（鐵路和公車都要有），只檢查規則，不寫死路線和班次。不連網路、不改資料。
 * 改了 coach.php、trips.php、tripnet.php 就跑一次。在 server/ 執行：
 *
 *   php agent/skills/rail-transfer/scripts/coach_test.php [--n=12] [--seed=7]    檢查（有失敗時結束代碼 1）。--n：每種起訖抽幾組
 *   php …/coach_test.php --report=<起訖清單.json> [--time=09:00] [--date=YYYY-MM-DD]   每一組起訖：原來最快、國道客運最快、會不會列、多花多少時間算
 *                                                 清單：[["TPE:捷運公館站", "TXG:逢甲大學"], ["TRA-1000", "NAN:日月潭"], …]，縣市代碼:名稱，或車站代碼
 *   php …/coach_test.php --times                  國道客運的車程：班表和原來的估計（距離×比例）差多少，差最多的列在前面
 *   php …/coach_test.php --hubs                   各生活圈停最多班國道客運的地點，和可以貼進 transfer_regions.json FreewayHubs 的草稿（座標要人工核對）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}
$opt = getopt('', ['n:', 'seed:', 'report:', 'time:', 'date:', 'times', 'hubs']);
$tz = new DateTimeZone('Asia/Taipei');
$day = isset($opt['date']) ? new DateTimeImmutable($opt['date'], $tz) : new DateTimeImmutable('next tuesday', $tz);
$hm = function ($m) { return $m === null ? '—' : appTripsHM($m); };
$find = function ($a, $b, array $o = []) use ($day) {
    $q = $o + ['from' => $a, 'to' => $b, 'rail' => true, 'bus' => true, 'week' => (int) $day->format('w'), 'date' => $day->format('Y-m-d'), 'by' => 'dep', 'search' => 540,
               'start' => null, 'end' => null, 'sort' => ($o['by'] ?? '') === 'arr' ? 'late' : 'arrival', 'extra' => 0, 'limit' => 10, 'max_transfers' => null, 'r' => null, 'routes' => [], 'trunk' => '', 'trunk_route' => null];
    return appTripsCompute($q, appPlanEnv())[0];
};
$code = function ($j) { return $j['route'] . '@' . $j['DepartureMinute'] . '-' . $j['ArrivalMinute']; };

if (isset($opt['times'])) {
    $net = appBusNet();
    $rows = $all = [];
    $db = appBusDb();
    $name = array_column($db->all('SELECT route_uid, name_zh FROM route WHERE route_type = ' . APP_BUS_TYPE_FREEWAY), 'name_zh', 'route_uid');
    $n = 0;
    foreach ($net->keys as $pt => $k) {
        if ($pt >= $net->thru || substr($k, -1) === '0') {
            continue;
        }
        $n++;
        list($sub, $dir, $var, $route) = explode('|', $k);
        $t = appBusRunTimes([$sub])["$sub|$dir|$var"] ?? null;
        if ($t === null) {
            continue;
        }
        $s = $db->all('SELECT q.seq, t.name_zh, t.lat, t.lon, t.city, t.scope FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid WHERE q.subroute_uid = ? AND q.direction = ? AND q.variant = ? ORDER BY q.seq', [$sub, (int) $dir, (int) $var]);
        $cum = 0;
        for ($i = 1; $i < count($s); $i++) {
            $x = appBusOdDist($s[$i - 1], $s[$i]);
            $cum += is_finite($x) ? $x : 0;
        }
        $end = end($s);
        $old = appBusOdMinutes(['scope' => 'THB', 'route_type' => APP_BUS_TYPE_FREEWAY], $cum, 0, count($s) - 1, $s[0], $end);
        $new = end($t) / 60;
        $far = appCitiesApart($s[0]['city'], $end['city']);
        $all[$far ? '跨過整個生活圈' : '相鄰或同一個生活圈'][] = $new / max(1, $old);
        $rows[$route . '|' . $s[0]['name_zh'] . '|' . $end['name_zh']] = [abs($new - $old), sprintf('| %s | %s→%s | %d | %d | %+d |', $name[$route] ?? $route, $s[0]['name_zh'], $end['name_zh'], round($old), round($new), round($new - $old))];
    }
    echo "國道客運 {$n} 個樣式（子路線＋方向），有逐站時刻的 ", array_sum(array_map('count', $all)), " 個\n\n";
    foreach ($all as $k => $l) {
        sort($l);
        printf("- %s：%d 個，班表是原來估計的 %.2f 倍（中位數），%.2f～%.2f（一成到九成）\n", $k, count($l), $l[intdiv(count($l), 2)], $l[intdiv(count($l), 10)], $l[intdiv(count($l) * 9, 10)]);
    }
    rsort($rows);
    echo "\n| 路線 | 起迄 | 原來估幾分 | 照班表幾分 | 差 |\n| --- | --- | --- | --- | --- |\n", implode("\n", array_column(array_slice($rows, 0, 40), 1)), "\n";
    exit;
}

if (isset($opt['hubs'])) {
    $net = appBusNet();
    $R = appRegions();
    $week = (int) $day->format('w');
    $runs = [];
    // 只算跨過整個生活圈的路線；一班車在一處停一次
    foreach (array_chunk(array_filter(array_keys($net->keys), function ($pt) use ($net) { return $pt < $net->thru && substr($net->keys[$pt], -1) !== '0'; }), APP_BUS_RUN_BATCH) as $part) {
        $x = appBusRunSubs(array_map(function ($pt) use ($net) { return strstr($net->keys[$pt], '|', true); }, $part), true, $net);
        foreach ($part as $pt) {
            list($sub, $dir, $var) = explode('|', $net->keys[$pt]);
            $day0 = appBusRunStarts($x[$sub], (int) $dir, (int) $var, $week, $day->format('Y-m-d'));
            $place = array_values(array_unique(array_filter(array_map(function ($s) { return ($s >> 2) - 1; }, appBusNetPattern($net, $pt)[0]), function ($p) { return $p >= 0; })));
            $rg = array_map(function ($p) use ($net) { return appCoachRegion($net, $p); }, $place);
            foreach ($place as $i => $p) {
                $far = array_filter($rg, function ($g) use ($rg, $i, $R) { return $g !== null && $rg[$i] !== null && $g !== $rg[$i] && !isset($R['adj'][$g][$rg[$i]]); });
                if ($far && $day0) {
                    $runs[$rg[$i]][$p] = ($runs[$rg[$i]][$p] ?? 0) + count($day0);
                }
            }
        }
    }
    appBusRunSubs([], true);
    $stopName = function ($p) use ($net) {
        return appBusDb()->value('SELECT t.name_zh FROM stop t WHERE t.lat BETWEEN ? AND ? AND t.lon BETWEEN ? AND ? ORDER BY t.scope = \'THB\' DESC, ABS(t.lat - ?) + ABS(t.lon - ?) LIMIT 1',
                                  [$net->lat[$p] - 100, $net->lat[$p] + 100, $net->lon[$p] - 100, $net->lon[$p] + 100, $net->lat[$p], $net->lon[$p]]);
    };
    $meters = function ($a, $b) use ($net) { return hypot(($net->lat[$a] - $net->lat[$b]) * 1.1132, ($net->lon[$a] - $net->lon[$b]) * 1.1132 * cos(deg2rad($net->lat[$a] / 1e5))); };
    $out = [];
    foreach ($runs as $g => $l) {
        echo "\n## {$g}\n\n| 地點 | 一天幾班 | 座標 |\n| --- | --- | --- |\n";
        for ($n = 0; $l && $n < 8; $n++) {
            // 400 公尺內的站牌算同一處，以班次最多的那一支為中心
            $sum = $best = 0;
            foreach ($l as $p => $_) {
                $s = array_sum(array_filter($l, function ($q) use ($meters, $p) { return $meters($p, $q) <= APP_COACH_CLUSTER; }, ARRAY_FILTER_USE_KEY));
                if ($s > $sum) {
                    list($sum, $best) = [$s, $p];
                }
            }
            $l = array_filter($l, function ($q) use ($meters, $best) { return $meters($best, $q) > APP_COACH_CLUSTER; }, ARRAY_FILTER_USE_KEY);
            $h = ['Name' => $stopName($best), 'Region' => $g, 'Lat' => $net->lat[$best] / 1e5, 'Lon' => $net->lon[$best] / 1e5, 'Meters' => APP_COACH_CLUSTER];
            echo "| {$h['Name']} | {$sum} | {$h['Lat']}, {$h['Lon']} |\n";
            $out = array_merge($out, $n < 5 ? [$h] : []);
        }
    }
    echo "\nFreewayHubs 草稿（每個生活圈前 5 處，座標與名稱要人工核對）：\n\n[\n", implode(",\n", array_map(function ($h) { return '    ' . json_encode($h, JSON_UNESCAPED_UNICODE); }, $out)), "\n]\n";
    exit;
}

if (isset($opt['report'])) {
    $list = json_decode((string) file_get_contents($opt['report']), true);
    list($h, $m) = explode(':', $opt['time'] ?? '09:00');
    $end = function ($x) {
        if (preg_match('/^[A-Z]+-[\x21-\x7e]+$/', $x)) {
            return appTripsEndCode($x);
        }
        $p = explode(':', $x, 2);
        return count($p) > 1 && preg_match('/^[A-Z]{3}$/', $p[0]) ? ['type' => 'text', 'text' => $p[1], 'chance' => [$p[0] => 1]] : ['type' => 'text', 'text' => end($p), 'chance' => []];
    };
    echo '日期 ', $day->format('Y-m-d'), "，{$h}:{$m} 以後出發\n\n| 起訖 | 原來最快 | 國道客運最快 | 早（＋）晚（－）幾分 | 幹線 | 會列嗎 | 原來／加幹線（毫秒） |\n| --- | --- | --- | --- | --- | --- | --- |\n";
    $sum = ['算得出來' => 0, '客運較早到' => 0, '會列' => 0];
    foreach ($list as $x) {
        list($a, $b) = $x;
        $o = ['search' => $h * 60 + (int) $m];
        try {
            $t = microtime(true);
            $none = $find($end($a), $end($b), $o + ['trunk' => 'none']);
            $t1 = microtime(true);
            $auto = $find($end($a), $end($b), $o);
            $t2 = microtime(true);
            $coach = $find($end($a), $end($b), $o + ['trunk' => 'coach']);
        } catch (Throwable $e) {
            echo "| {$a}→{$b} | ", $e->getMessage(), " | | | | | |\n";
            continue;
        }
        $best = function ($r) { return $r['journeys'] ? min(array_column($r['journeys'], 'ArrivalMinute')) : null; };
        list($p, $c) = [$best($none), $best($coach)];
        $show = (bool) array_filter($auto['journeys'], function ($j) { return isset($j['Trunk']); });
        $sum['算得出來'] += $c !== null ? 1 : 0;
        $sum['客運較早到'] += $c !== null && ($p === null || $c < $p) ? 1 : 0;
        $sum['會列'] += $show ? 1 : 0;
        $way = $c === null ? $none['Reason'] . ($none['Missing'] ? '（' . $none['Missing'] . '）' : '') : current(array_filter($coach['journeys'], function ($j) use ($c) { return $j['ArrivalMinute'] === $c; }))['RouteText'];
        printf("| %s→%s | %s | %s | %s | %s | %s | %d／%d |\n", $a, $b, $hm($p), $hm($c), $p === null || $c === null ? '' : sprintf('%+d', $p - $c), $way, $show ? '會' : '', ($t1 - $t) * 1000, ($t2 - $t1) * 1000);
    }
    echo "\n共 ", count($list), ' 組：', implode('、', array_map(function ($k, $v) { return "{$k} {$v} 組"; }, array_keys($sum), $sum)), '。最高用了 ', memory_get_peak_usage(true) >> 20, " MB\n";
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

/* 什麼時候和原來的方案一起列（不讀資料） */
$k = function ($route, $dep, $arr, $fare = null, array $more = []) {
    return $more + ['Kind' => 'mixed', 'route' => $route, 'TransferCount' => 1, 'DepartureMinute' => $dep, 'ArrivalMinute' => $arr, 'TravelMinutes' => $arr - $dep, 'Tags' => [], 'Legs' => [['Type' => 'ride']],
                    'Fare' => ['Total' => $fare, 'Complete' => $fare !== null]];
};
$took = function ($j) { return $j['ArrivalMinute'] - 540; };
$old = [$k('rail', 550, 700, 500), $k('slow', 550, 760, 300)];
ok('沒有別的方案：列', appCoachWorth($k('c', 560, 900), [], $took));
ok('比全部都早到：列', appCoachWorth($k('c', 560, 699, 900), $old, $took));
ok('一樣到、不知道票價：不列', !appCoachWorth($k('c', 560, 700), $old, $took));
ok('比較晚但是比全部都便宜：列', appCoachWorth($k('c', 560, 800, 299), $old, $took));
ok('沒有比最便宜的便宜：不列', !appCoachWorth($k('c', 560, 800, 300), $old, $took));
ok('便宜但是慢太多：不列', !appCoachWorth($k('c', 560, 560 + 150 * 2 + 61, 10), $old, $took));

/* 加上國道客運幹線以後，原來列的都還在；一樣的不重複 */
$q = ['by' => 'dep', 'sort' => 'arrival', 'rail' => true, 'bus' => true];
$names = function ($l) { $r = array_column($l, 'route'); sort($r); return $r; };
$bus = $k('bus', 550, 760, 300, ['Legs' => [['Type' => 'ride', 'Mode' => 'bus']]]);
$base = appTripsRank([$k('rail', 550, 700, 500), $bus], $q, false);
$more = appTripsRank([$k('rail', 550, 700, 500), $bus], $q, false, true, [$k('c', 541, 600, 100), $k('rail', 550, 700, 500)]);
ok('原來的方案不會被客運比下去', $names($more) === array_merge(['bus', 'c', 'rail'], []) && $names($base) === ['bus', 'rail'], [$names($base), $names($more)]);
ok('沒有原來的方案時只列客運', $names(appTripsRank([], $q, false, true, [$k('c', 541, 600)])) === ['c']);

/* 一段時間：同一班客運只留花的時間最少的 */
$run = function ($dep, $at, $arr) use ($k) { return $k('x', $dep, $arr, null, ['Legs' => [['Type' => 'ride', 'RouteUID' => 'L', 'DepartureMinute' => $dep], ['Type' => 'ride', 'RouteUID' => 'C', 'DepartureMinute' => $at]]]); };
ok('同一班客運只留一種', array_column(appCoachRuns([$run(540, 570, 700), $run(550, 570, 700), $run(560, 600, 730)], 'C'), 'DepartureMinute') === [550, 560]);

/* 以下用離線資料 */
$net = appBusNet();
$R = appRegions();
$db = appBusDb();
mt_srand((int) ($opt['seed'] ?? 7));
$links = [];
foreach (array_keys($R['Regions'] ?? $R['adj']) as $g) {
    foreach (array_keys($R['adj']) as $h) {
        if ($g !== $h && !isset($R['adj'][$g][$h])) {
            $x = appCoachRunning($net, appCoachLinks($net, [$g => true], [$h => true]));
            if ($x) {
                $links[$g . '-' . $h] = $x;
            }
        }
    }
}
$bad = [];
foreach ($links as $gh => $l) {
    list($g, $h) = explode('-', $gh);
    foreach ($l as $pt => $p) {
        foreach ([['on', $g, 2], ['off', $h, 1]] as list($side, $want, $no)) {
            foreach ($p[$side] as $i) {
                if ($p['rg'][$i] !== $want || appBusNetLimit($net, $pt, $i) === $no) {
                    $bad[] = [$net->keys[$pt], $side, $i];
                }
            }
        }
        if (min($p['on']) >= max($p['off'])) {
            $bad[] = [$net->keys[$pt], '上車站都在下車站後面'];
        }
    }
}
ok('反推出來的客運：上得了、下得了、方向對', !$bad, array_slice($bad, 0, 5));
echo '有直達國道客運的生活圈組合：', count($links), " 組\n";

// 起訖：有直達的生活圈各挑一支附近的站牌（不一定在客運站）；車站對車站
$area = [];
foreach ($net->lat as $p => $_) {
    $area[appCoachRegion($net, $p) ?? ''][] = $p;
}
$rail = [];
foreach ($R['of'] as $u => $g) {
    if (strpos($u, 'TRA-') === 0 && isset(appStationPositions()[$u])) {
        $rail[$g][] = $u;
    }
}
$n = max(1, (int) ($opt['n'] ?? 12));
$pick = function (array $l) { return $l[mt_rand(0, count($l) - 1)]; };
$geo = function ($p) use ($net) { return ['type' => 'geo', 'lat' => $net->lat[$p] / 1e5, 'lon' => $net->lon[$p] / 1e5, 'r' => null]; };
$pairs = [];
for ($i = 0; $links && $i < $n; $i++) {
    list($g, $h) = explode('-', $pick(array_keys($links)));
    $pairs[] = [$geo($pick($area[$g])), $geo($pick($area[$h])), "{$g}→{$h}"];
    if (isset($rail[$g], $rail[$h])) {
        $pairs[] = [['type' => 'rail', 'uid' => $pick($rail[$g])], ['type' => 'rail', 'uid' => $pick($rail[$h])], "{$g}→{$h}（車站）"];
    }
}
$stat = ['有國道客運' => 0, '一起列出來' => 0];
$ms = [0, 0];
foreach ($pairs as list($a, $b, $what)) {
    $label = $what . ' ' . json_encode([$a, $b]);
    foreach ([['by' => 'dep', 'search' => 540], ['by' => 'arr', 'search' => 1080]] as $o) {
        $t = microtime(true);
        $none = $find($a, $b, $o + ['trunk' => 'none']);
        $t1 = microtime(true);
        $auto = $find($a, $b, $o);
        $ms = [$ms[0] + $t1 - $t, $ms[1] + microtime(true) - $t1];
        $gone = array_diff(array_map($code, $none['journeys']), array_map($code, $auto['journeys']));
        ok("{$label} 原來的方案都還在", !$gone, array_values($gone));
        $new = array_values(array_filter($auto['journeys'], function ($j) { return isset($j['Trunk']); }));
        ok("{$label} 沒指定時最多多列一種", count($new) <= 1 && count($auto['journeys']) === count($none['journeys']) + count($new), [count($none['journeys']), count($auto['journeys'])]);
        $coach = $find($a, $b, $o + ['trunk' => 'coach']);
        $stat['有國道客運'] += $coach['journeys'] ? 1 : 0;
        $stat['一起列出來'] += count($new);
        $wrong = [];
        foreach ($coach['journeys'] as $j) {
            $rides = array_values(array_filter($j['Legs'], function ($l) { return $l['Type'] === 'ride'; }));
            $trunk = array_filter($rides, function ($l) use ($j) { return ($l['RouteUID'] ?? '') === $j['Trunk']['RouteUID']; });
            $late = $o['by'] === 'dep' ? $j['DepartureMinute'] < $o['search'] : $j['ArrivalMinute'] > $o['search'];
            $order = false;
            foreach (array_slice($rides, 1) as $i => $l) {
                $order = $order || $l['DepartureMinute'] < $rides[$i]['ArrivalMinute'];
            }
            $hsr = array_filter($rides, function ($l) { return ($l['System'] ?? '') === 'THSR'; });
            if (count($trunk) !== 1 || $late || $order || $hsr) {
                $wrong[] = [$code($j), count($trunk), $late, $order, (bool) $hsr];
            }
        }
        ok("{$label} 每一種都剛好搭一段那條客運、不搭高鐵、時刻接得上", !$wrong, $wrong);
        $uids = array_map(function ($j) { return $j['Trunk']['RouteUID']; }, $coach['journeys']);
        ok("{$label} 一條幹線一種，都在可以選的清單裡", count($uids) === count(array_unique($uids)) && !array_diff($uids, array_column($coach['Trunks'] ?? [], 'RouteUID')), $uids);
        if ($uids) {
            // 換成最後一條：只剩那一條；路由文字拿去再查，查得到同一班
            $one = $find($a, $b, $o + ['trunk' => 'coach', 'trunk_route' => end($uids)])['journeys'];
            ok("{$label} 指定幹線", count($one) === 1 && $one[0]['Trunk']['RouteUID'] === end($uids), array_map($code, $one));
            $j = $coach['journeys'][0];
            // 頭尾是沒有班表的公車時，再查會多算一次等車，所以前後各放寬那幾分鐘，只比另一端的時刻
            $wait = max(0, (int) APP_PLAN_BUS_WAIT);
            $again = $find($a, $b, ['routes' => [$j['route']], 'search' => null, 'by' => $o['by']] + ($o['by'] === 'dep' ? ['start' => $j['DepartureMinute'] - $wait, 'end' => $j['DepartureMinute'] + 180] : ['start' => $j['ArrivalMinute'] - 180, 'end' => $j['ArrivalMinute'] + $wait]))['journeys'];
            $key = $o['by'] === 'dep' ? 'ArrivalMinute' : 'DepartureMinute';
            ok("{$label} 路由文字再查得到同一班", in_array($j[$key], array_column($again, $key), true), [$code($j), array_map($code, array_slice($again, 0, 3))]);
        }
    }
}
// 不搭國道客運：一段都沒有，也沒有幹線可以切；市區公車、一般公路客運不受影響
$kind = $db->all('SELECT s.subroute_uid AS sub, r.route_type AS type, r.scope FROM subroute s JOIN route r ON r.route_uid = s.route_uid');
$type = array_column($kind, 'type', 'sub');
$no = appTripNetCoaches($net);
$wrong = array_filter(array_keys($net->keys), function ($pt) use ($net, $no, $type) { return isset($no[$pt]) !== ((int) $type[strstr($net->keys[$pt], '|', true)] === APP_BUS_TYPE_FREEWAY); });
ok('不搭國道客運：只有標成國道客運的路線算', $no && !$wrong, array_slice($wrong, 0, 5));
ok('市區公車沒有標成國道客運的', !array_filter($kind, function ($r) { return $r['scope'] !== 'THB' && (int) $r['type'] === APP_BUS_TYPE_FREEWAY; }));
foreach (array_slice($pairs, 0, 8) as $i => list($a, $b, $name)) {
    $r = $find($a, $b, ['no_coach' => true] + ($i % 4 === 3 ? ['rail' => false] : []));
    ok("{$name} 不搭國道客運：一段都沒有", !array_filter($r['journeys'], 'appTripsHasCoach') && empty($r['Trunks']), array_column($r['journeys'], 'route'));
}
// 沒查成不能說成沒有車：一個方案都沒有時丟出來（回 503），已經有方案就照列、記下來（Incomplete 有 bus）
if ($pairs) {
    list($a, $b) = end($pairs);
    $q0 = ['from' => $a, 'to' => $b, 'rail' => true, 'bus' => true, 'week' => 2, 'date' => null, 'by' => 'dep', 'search' => 540, 'start' => null, 'end' => null,
           'sort' => 'arrival', 'extra' => 0, 'limit' => 5, 'max_transfers' => null, 'r' => null, 'routes' => [], 'trunk' => '', 'trunk_route' => null];
    // $e：查國道客運時丟的例外；null＝時間已經到了
    $try = function ($trunk, $list, $e, array $more = []) use ($q0) {
        $env = $more + ['until' => $e === null ? 0 : INF, 'failed' => new ArrayObject()] + appPlanEnv();
        list($from, $to) = appTripsEnds($q0, $env);
        $env['day'] = new class($e) extends DateTimeImmutable {
            public static $e;
            public function __construct($e) { parent::__construct('2026-12-29'); self::$e = $e; }
            public function format($f): string { if (self::$e) { throw self::$e; } return parent::format($f); }
        };
        try {
            $r = appCoachTrips($from, $to, ['minute' => 540, 'by' => 'dep'], ['trunk' => $trunk] + $q0, $env, $list);
        } catch (Throwable $x) {
            return get_class($x);
        }
        return [$r['plans'], array_column($env['failed']->getArrayCopy(), 0), count($env['dayStop'] ?? [])];
    };
    $old = [['DepartureMinute' => 540, 'ArrivalMinute' => 700, 'TravelMinutes' => 160, 'Legs' => []]];
    $same = function ($name, $got, $want) { ok($name, $got === $want, $got); };
    $same('只列國道客運時逾時：不當成沒有車', $try('coach', [], null), 'AppTimeout');
    $same('原來沒有方案時逾時：不當成沒有車', $try('', [], null), 'AppTimeout');
    $same('原來有方案時逾時：照列並記下來', $try('', $old, null), [[], ['bus'], 0]);
    $same('資料查不成：記下來，由 appTripsCompute 判斷', $try('coach', [], new RuntimeException('壞了')), [[], ['bus'], 0]);
    $same('首末班還有別的找法：記下來、先不停', $try('', [], null, ['dayStop' => new ArrayObject()]), [[], ['bus'], 1]);
}
// 同一個、相鄰的生活圈不用這一套
foreach (array_slice(array_keys($R['adj']), 0, 4) as $g) {
    $h = array_key_first($R['adj'][$g]);
    if (isset($area[$g], $area[$h])) {
        ok("{$g}→{$h} 相鄰的生活圈不另外找", empty($find($geo($pick($area[$g])), $geo($pick($area[$h])), ['trunk' => 'coach'])['Trunks']));
    }
}
$q = max(1, count($pairs) * 2);
echo count($pairs), ' 組起訖各查兩次：有國道客運 ', $stat['有國道客運'], ' 次、和原來的一起列 ', $stat['一起列出來'], ' 次；原來平均 ', round($ms[0] / $q * 1000), ' 毫秒、加上幹線 ', round($ms[1] / $q * 1000), ' 毫秒，最高用了 ', memory_get_peak_usage(true) >> 20, " MB\n";
echo $count - $fail, " 項通過、{$fail} 項失敗\n";
exit($fail ? 1 : 0);
