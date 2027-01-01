<?php
/**
 * 旅程的經由站（app_trip/trips 的 via1、via2、via3，寫法同 from、to）：起點 → 經由 1 → … → 終點，照順序都要到。
 *
 *   1. 找走法   兩個地點之間各查一次（appTripsFind，和一般的旅程同一套），下一段從這一段最早到的時刻查；以抵達為準時從終點往回查
 *   2. 接起來   每一段的走法排列組合，估時刻留下 APP_TRIPS_VIA_COMBOS 種，接成整條路由
 *   3. 對時刻   整條路由重算一次（appTripsFixedAt）：換車時間、票價都照整趟算，不是一段一段加起來。再從另一頭往回對一次，等車的時間才不會排在半路
 *
 * 同一班車開過經由站不必下車，也算經由（Melix 2026-12-31），前後兩段合成一段；經由站不指定停留多久，只留換車的時間。
 * 說「在那裡轉車」的人要看得到真的下車換車的走法，所以有得換時一定列一個在每個經由站都下車的（appTripsViaOff）；
 * 本來會是同一班車時，路由在那一站寫成「車站.walk.同一站」，對時刻時一定換別班，前後班次與分享也照樣是換車的。
 * 鐵路、公車都選時，兩個車站之間另外找直接搭公車的，有的話也一定列一個在經由站改搭公車的（appTripsViaToBus）：說的是「在那裡轉公車」。
 * 每個方案帶 Vias：各個經由站的到、離時刻，Through 是同一班車直接開過去的。route 保留經由的站，查前後班次（routes）時才會還是經由那裡
 */

/** 參數 via1、via2、via3 → [appTripsEndParam, …]；中間空著的略過 */
function appTripsViaParams()
{
    $out = [];
    for ($i = 1; $i <= (int) APP_TRIPS_VIAS; $i++) {
        if (appParam('via' . $i) !== null || appParam('via' . $i . '_text') !== null) {
            $out['via' . $i] = appTripsEndParam('via' . $i);
        }
    }
    return $out;
}

/** 經由站的參數 → ['via1' => appTripsEnd｜null（找不到）, …]。只打了字的，同名的地方選離前一站近的 */
function appTripsViaEnds(array $q, array $env, $prev)
{
    $out = [];
    foreach ($q['vias'] ?? [] as $k => $p) {
        if ($p['type'] === 'text') {
            $at = $prev === null ? null : ['at' => appPlaceAt($prev['pos'], $prev['station'], $prev['city'] ?? null, $env)];
            $c = appPlaceFind($at, ['word' => $p['text'], 'chance' => $p['chance'], 'rail' => true, 'bus' => $q['bus']], $env)[1] ?? null;
            $p = appTripsFound($c, $p['text'], $q, $env);
        }
        $out[$k] = $p === null ? null : appTripsEnd($p, $q, $env);
        $prev = $out[$k] ?? $prev;
    }
    return $out;
}

/** 起點、各個經由站、終點依序排好；連續兩個是同一個地方時只留一個 */
function appTripsViaPoints(array $from, array $vias, array $to)
{
    $out = [];
    foreach (array_merge([$from], array_values($vias), [$to]) as $p) {
        if (!$out || end($out)['code'] !== $p['code']) {
            $out[] = $p;
        }
    }
    return $out;
}

/** 有經由站的查詢 → 同 appTripsFind。$points：appTripsViaPoints；$env：還沒有換成這次查詢用的（appTripsEnv）；首末班時 meta 另外帶 no_schedule */
function appTripsViaFind(array $points, array $at, array $q, array $env)
{
    $none = ['plans' => [], 'trunks' => []];
    // 一定要列的放 plans，挑選時不會被拿掉（appTripsRank）
    $out = function (array $r, array $more = []) use ($none) { return [$r['list'], ['plans' => $r['off']] + $none, $more]; };
    $inDay = function (array $r) { return array_map(function ($l) { return array_values(array_filter($l, 'appTripsInDay')); }, $r); };
    if ($q['routes']) {
        $list = [];
        foreach ($q['routes'] as $code) {
            $list = array_merge($list, appTripsViaFixed($code, $points, $at, $q, $env));
        }
        return [$list, $none, ['fixed' => true]];
    }
    if (($q['day'] ?? null) === null) {
        return $out(appTripsViaPlans($points, $at, $q, $env));
    }
    // 首末班：先只看有班次資料的公車，沒有走法才用沒資料的（規則同 appTripsDay）
    $last = $q['day'] === 'last';
    $runs = $env['busRuns'];
    $known = ['best' => true, 'busRuns' => function (array $ride, DateTimeInterface $date) use ($runs) { return $runs($ride, $date) ?? []; }] + $env;
    $r = $inDay(appTripsViaPlans($points, $at, $q, $known));
    if ($r['list'] || !$q['bus'] || !$env['bus']) {
        return $out($r);
    }
    $t = APP_TRIPS_DAY_GUESS[$q['day']];
    $r = $inDay(appTripsViaPlans($points, ['minute' => $t] + (isset($at['end']) ? ['end' => $last ? $t - 60 : $t + 60] : []) + $at, $q, $env));
    return $out($r, $r['list'] ? ['no_schedule' => true] : []);
}

/** 照時刻條件找經由方案 → ['list' => 查一個時刻時每種走法一個，查一段時間時是時段裡的每一班, 'off' => 在每個經由站都下車換車的、在經由站改搭公車的，各一個，一定要列] */
function appTripsViaPlans(array $points, array $at, array $q, array $env)
{
    $back = $at['by'] === 'arr';
    $vias = array_slice($points, 1, -1);
    $all = appTripsEnv($env, $points[0], end($points), $q, $at) + ['vias' => $vias];
    $combos = appTripsViaCombos($points, $at, $q, $env);
    $found = [];
    // 找走法用掉太多時間時，已經對好時刻的先列
    $late = function () use (&$found, $env) { return $found && microtime(true) > $env['until'] - 1; };
    $fit = function (array $legs) use ($points, $at, $back, $q, $all) {
        return appPlanTry('via', ['failed' => new ArrayObject()] + $all, function () use ($legs, $points, $at, $back, $q, $all) {
            $parts = appTripsFixedParts(['Legs' => $legs], $all);
            $j = appTripsViaAt($parts, $at['minute'], $back, $points, $q, $all);
            return $j === null ? null : ['parts' => $parts, 'route' => appRouteFormat(['Legs' => $legs])] + $j;
        });
    };
    foreach ($combos as $c) {
        if ($c['bus']) {
            continue;   // 只給「在經由站改搭公車」用的，不參加一般的挑選
        }
        if ($late()) {
            break;
        }
        foreach ($c['ways'] as $legs) {
            $j = $fit($legs);
            if ($j !== null) {
                $found[] = $j + ['_detour' => $c['detour']];
                break;
            }
        }
    }
    // 走到經由站又走回同一站的，有別的走法時不列
    $found = array_values(array_filter($found, function ($j) { return !$j['_detour']; })) ?: $found;
    $best = appTripsViaBest(appTripsViaOnce($found), $q, $back);
    // 一定要有的兩種，挑出來的裡面沒有才另外對時刻：下車換車的、在經由站改搭公車的
    $try = function ($bus) use ($combos, $late, $fit) {
        $out = [];
        foreach ($combos as $c) {
            $legs = $bus ? end($c['ways']) : $c['off'];
            $j = $c['bus'] !== $bus || $c['detour'] || $legs === null || $late() ? null : $fit($legs);
            if ($j !== null) {
                $out[] = $j;
            }
        }
        return $out;
    };
    $isBus = function ($j) { return $j['TransferCount'] > 0 && in_array('bus', array_column($j['Legs'], 'Mode'), true); };
    $rail = function ($j) use ($isBus) { return !$isBus($j); };
    $off = appTripsViaOff(array_filter($best, $rail), $q, $back);
    if ($best && !$off) {
        $change = array_merge($found, $try(false));
        $off = appTripsViaOff(array_filter($change, $rail), $q, $back) ?: appTripsViaOff($change, $q, $back);
    }
    // 慢太多的（和 appTripsRank 的 _slow 同一個標準）不列
    $slow = $best ? min(array_column($best, 'TravelMinutes')) * 1.5 + 30 : 0;
    $bus = $best && $q['rail'] && $q['bus'] && !array_filter($best, 'appTripsViaToBus')
        ? appTripsViaOff(array_filter(array_merge($found, $try(true)), function ($j) use ($slow) { return $j['TravelMinutes'] <= $slow && appTripsViaToBus($j); }), $q, $back) : [];
    if (isset($at['end'])) {
        $runs = function (array $list) use ($points, $at, $q, $all) {
            $out = [];
            foreach ($list as $j) {
                $out = array_merge($out, appTripsViaRuns($j['parts'], $j['route'], $points, $at, $q, $all));
            }
            return appTripsViaPareto(appTripsViaOnce($out));
        };
        $best = array_slice($runs($best), 0, max((int) $q['limit'], 1));
        $left = max((int) $q['limit'] - count($best), 1);
        $off = appTripsViaOff($best, $q, $back) ? [] : array_slice($runs($off), 0, $left);
        $bus = array_filter($best, 'appTripsViaToBus') ? [] : array_slice($runs($bus), 0, $left);
    }
    $off = array_merge($off, $bus);
    $clean = function (array $list) { return array_map(function ($j) { return array_diff_key($j, ['parts' => 0, '_detour' => 0]); }, $list); };
    return ['list' => $clean($best), 'off' => $clean($off)];
}

/** 有沒有在哪一個經由站下車、改搭公車（中間可以走一段路） */
function appTripsViaToBus(array $j)
{
    foreach ($j['Vias'] as $v) {
        foreach ($v['Through'] ? [] : $j['Legs'] as $l) {
            // 到了經由站以後的第一段車
            if ($l['Type'] === 'ride' && $l['DepartureMinute'] >= $v['ArrivalMinute']) {
                if (($l['Mode'] ?? '') === 'bus') {
                    return true;
                }
                break;
            }
        }
    }
    return false;
}

/** 在每個經由站都下車換車的方案裡最好的一個（放在陣列裡；沒有回 []）：最早到（$back：最晚出發），多轉一次要早 APP_TRIPS_VIA_NEAR_MINUTES 分以上才划算 */
function appTripsViaOff(array $list, array $q, $back)
{
    $list = array_values(array_filter($list, function ($j) use ($q) {
        return !array_filter($j['Vias'], function ($v) { return $v['Through']; }) && ($q['max_transfers'] === null || $j['TransferCount'] <= $q['max_transfers']);
    }));
    $cost = function ($j) use ($back) { return [($back ? -$j['DepartureMinute'] : $j['ArrivalMinute']) + $j['TransferCount'] * (int) APP_TRIPS_VIA_NEAR_MINUTES, $j['TravelMinutes'], $j['Fare']['Total'] ?? INF]; };
    usort($list, function ($a, $b) use ($cost) { return $cost($a) <=> $cost($b); });
    return array_slice($list, 0, 1);
}

/** 指定的路由（routes）在時段裡的每一班，要照順序經過每個經由站 */
function appTripsViaFixed($code, array $points, array $at, array $q, array $env)
{
    $env = appTripsEnv($env, $points[0], end($points), $q, $at) + ['vias' => array_slice($points, 1, -1)];
    return appTripsViaRuns(appTripsFixedCheck($code, $points[0], end($points), $q, $env), $code, $points, $at, $q, $env);
}

/** 一條路由（appTripsFixedParts）在時段裡的每一班，最多 $q['limit'] 班 */
function appTripsViaRuns(array $parts, $route, array $points, array $at, array $q, array $env)
{
    $back = $at['by'] === 'arr';
    $out = [];
    $t = $at['minute'];
    while (count($out) < $q['limit'] && ($back ? $t >= $at['end'] : $t <= $at['end'])) {
        $j = appTripsViaAt($parts, $t, $back, $points, $q, $env);
        if ($j === null || ($back ? $j['ArrivalMinute'] < $at['end'] : $j['DepartureMinute'] > $at['end'])) {
            break;
        }
        $out[] = ['route' => $route] + $j;
        $t = $back ? min($t, $j['ArrivalMinute']) - 1 : max($t, $j['DepartureMinute']) + 1;
    }
    return $out;
}

/** 這條路由在 $t 以後（$back：以前到）最近的一班，另一頭再收緊：同樣的時刻到，最晚的那班出發（$back：同樣的時刻出發，最早到）。沒有照順序經過經由站的不算 */
function appTripsViaAt(array $parts, $t, $back, array $points, array $q, array $env)
{
    $vias = array_slice($points, 1, -1);
    $run = function ($t, $back) use ($parts, $points, $vias, $q, $env) {
        $j = appTripsFixedAt($parts, $t, $back, $points[0], end($points), ['by' => $back ? 'arr' : 'dep'] + $q, $env);
        $pass = $j === null ? null : appTripsViaPass($j, $vias);
        return $pass === null ? null : appTripsViaFare($j, $pass) + ['Vias' => array_map(function ($v) { return array_diff_key($v, ['_leg' => 0]); }, $pass)];
    };
    $j = $run($t, $back);
    if ($j === null) {
        return null;
    }
    $x = $run($back ? $j['DepartureMinute'] : $j['ArrivalMinute'], !$back);
    return $x !== null && $x['DepartureMinute'] >= $j['DepartureMinute'] && $x['ArrivalMinute'] <= $j['ArrivalMinute'] ? $x : $j;
}

// ================================================================
// 找走法、接起來

/** 每一段的走法接成整條路由 → [['ways' => [路由的各段, …]（前面的先試）, 'off', 'detour'（appTripsViaChain）, 'bus' => 只給「在經由站改搭公車」用的], …]，估計比較好的在前面 */
function appTripsViaCombos(array $points, array $at, array $q, array $env)
{
    $back = $at['by'] === 'arr';
    $last = count($points) - 2;
    $t = $at['minute'];
    $sum = [];
    foreach ($back ? range($last, 0) : range(0, $last) as $n => $i) {
        $ways = appTripsViaWays($points[$i], $points[$i + 1], $t, $back, $q, $env, $i > 0);
        if (!$ways) {
            return [];
        }
        // 下一段從這一段最早到（以抵達為準：最晚出發）的時刻查
        $main = array_filter($ways, function ($w) { return !$w['bus']; });
        $t = $back ? max(array_column($main, 'dep')) : min(array_column($main, 'arr'));
        $next = [];
        foreach ($sum ?: [null] as $s) {
            foreach ($ways as $w) {
                if ($s === null) {
                    $next[] = ['dep' => $w['dep'], 'arr' => $w['arr'], 'fare' => $w['fare'], 'rides' => $w['rides'], 'kind' => $w['kind'], 'bus' => $w['bus'], 'list' => [$w]];
                    continue;
                }
                // 趕不上查到的那一班時不知道下一班幾點，先當成同樣的車程再等一會；真正的時刻最後才對
                $took = $w['arr'] - $w['dep'];
                $dep = $back ? ($w['arr'] <= $s['dep'] ? $w['dep'] : $s['dep'] - $took - (int) APP_TRIPS_VIA_WAIT) : $s['dep'];
                $arr = $back ? $s['arr'] : ($w['dep'] >= $s['arr'] ? $w['arr'] : $s['arr'] + $took + (int) APP_TRIPS_VIA_WAIT);
                $next[] = ['dep' => $dep, 'arr' => $arr, 'fare' => $s['fare'] === null || $w['fare'] === null ? null : $s['fare'] + $w['fare'], 'rides' => $s['rides'] + $w['rides'],
                           'kind' => $back ? $w['kind'] . '>' . $s['kind'] : $s['kind'] . '>' . $w['kind'], 'bus' => $s['bus'] || $w['bus'], 'list' => $back ? array_merge([$w], $s['list']) : array_merge($s['list'], [$w])];
            }
        }
        // 改搭公車的另外留幾個，不和其他的搶名額
        $sum = [];
        foreach ([false, true] as $bus) {
            $sum = array_merge($sum, appTripsViaKeep(array_values(array_filter($next, function ($c) use ($bus) { return $c['bus'] === $bus; })), $back, (int) ($bus ? ceil(APP_TRIPS_VIA_COMBOS / 6) : APP_TRIPS_VIA_COMBOS)));
        }
    }
    return array_map(function ($s) use ($points) {
        return appTripsViaChain(array_column($s['list'], 'legs'), array_slice($points, 1, -1)) + ['bus' => $s['bus']];
    }, $sum);
}

/** 估計的組合留 $max 個：互不支配的先，再來是每種交通工具的搭法最快的，再來照時間 */
function appTripsViaKeep(array $list, $back, $max)
{
    $time = function ($c) use ($back) { return $back ? -$c['dep'] : $c['arr']; };
    usort($list, function ($a, $b) use ($time) { return [$time($a), $a['rides'], $a['fare'] ?? INF] <=> [$time($b), $b['rides'], $b['fare'] ?? INF]; });
    $kinds = [];
    $rank = [];
    foreach ($list as $i => $c) {
        $new = !isset($kinds[$c['kind']]);
        $kinds[$c['kind']] = true;
        $worse = false;
        for ($k = 0; $k < $i && !$worse; $k++) {
            $worse = $list[$k]['rides'] <= $c['rides'] && ($list[$k]['fare'] ?? INF) <= ($c['fare'] ?? INF);
        }
        $rank[$i] = [$worse ? ($new ? 1 : 2) : 0, $i];
    }
    asort($rank);
    return array_values(array_map(function ($i) use ($list) { return $list[$i]; }, array_slice(array_keys($rank), 0, max(1, $max))));
}

/** 兩個地點之間從 $t 分起（$back：到 $t 分為止）的走法 → [['legs'（appRouteParse 的寫法，頭尾另外帶 Ride＝那一段的資料）, 'dep', 'arr', 'fare', 'rides', 'kind', 'bus'], …]。$bus：從經由站出發的，另外找直接搭公車的（bus 是 true） */
function appTripsViaWays(array $a, array $b, $t, $back, array $q, array $env, $bus = false)
{
    $m = appPlanDistance($a['pos'], $b['pos']);
    $group = $a['station'] && $b['station'] && array_intersect(appStationGroups(appModel(), $a['code']), appStationGroups(appModel(), $b['code']));
    $walk = function () use ($a, $b, $m, $t, $back) {
        $w = $a['station'] && $b['station'] ? transferWalk(appModel(), $a['code'], $b['code'], true, true) : null;
        $min = max(1, min((int) APP_ROUTE_WALK_MAX, (int) ($w['Minutes'] ?? (is_finite($m) ? appPlanMinutes($m) : 1))));
        $leg = ['Type' => 'walk', 'From' => $a['code'], 'To' => $b['code'], 'Minutes' => $min, 'MinutesGiven' => true, 'Meters' => is_finite($m) ? (int) round($m) : null];
        return [['legs' => [$leg], 'dep' => $back ? $t - $min : $t, 'arr' => $back ? $t : $t + $min, 'fare' => 0, 'rides' => 0, 'kind' => 'walk', 'bus' => false]];
    };
    if ($group || $m <= APP_PLAN_SAME_PLACE) {
        return $walk();
    }
    // 時刻超出查詢那個營運日（04:00～27:59）時，換成那一天的星期與日期再查
    $k = (int) floor(($t - APP_SERVICE_DAY_START) / 1440);
    $day = $env['day']->modify(($k < 0 ? '' : '+') . $k . ' days');
    $sub = ['week' => (($q['week'] + $k) % 7 + 7) % 7, 'date' => $q['date'] === null ? null : $day->format('Y-m-d'), 'search' => $t - $k * 1440, 'start' => null, 'end' => null, 'day' => null,
            'sort' => $back ? 'late' : 'arrival', 'limit' => (int) APP_JOURNEYS_LIMIT_DEFAULT, 'routes' => [], 'trunk' => '', 'trunk_route' => null, 'cheaper' => false] + $q;
    $at = ['week' => $sub['week'], 'minute' => $sub['search'], 'by' => $q['by'], 'timed' => true];
    $r = appTripsFind($a, $b, $at, $sub, appTripsEnv(['day' => $day] + $env, $a, $b, $sub, $at), false);
    if ($r === null) {
        return $walk();
    }
    $list = appTripsRank($r[0], $sub, false, !($a['station'] && $b['station']), $r[1]['plans']);
    $far = function ($j) { return in_array(true, array_column($j['Legs'], 'Far'), true); };
    $list = array_filter($list, function ($j) use ($far) { return !$far($j); }) ?: $list;
    // 一般查詢每種走法只留一個代表；接成整趟時別的走法可能剛好接得上，鐵路的路由清單每一條都算
    if ($q['rail'] && $a['station'] && $b['station']) {
        $list = array_merge($list, appPlanTry('rail', $env, function () use ($a, $b, $sub, $back, $env) { return appTripsViaRail($a['code'], $b['code'], $sub, $back, $env); }) ?? []);
    }
    // 兩個車站之間一般只列比鐵路快的公車（appTripsFind）；接成整趟時慢一點的也要，才有「在這裡轉公車」的走法
    $more = [];
    if ($bus && $q['rail'] && $q['bus'] && $a['station'] && $b['station'] && !in_array('bus', array_column($list, 'Kind'), true)) {
        try {
            $more = array_filter(appTripsBus($a, $b, $at, $sub, appTripsEnv(['day' => $day] + $env, $a, $b, $sub, $at)), function ($j) use ($far) { return !$far($j); });
        } catch (AppTimeout | AppMemoryLow $e) {
            // 只是多找的：沒查成就不列，不可以讓整趟都查不到
            error_log('[app_trip/trips] 在經由站轉公車：' . $e->getMessage());
            appMemoryTrim();
        }
    }
    $out = [];
    $n = count($list);
    foreach (array_merge(array_values($list), array_values($more)) as $i => $j) {
        $rides = appPlanRides($j);
        $out[] = ['legs' => appTripsViaLegs($j), 'dep' => $j['DepartureMinute'] + $k * 1440, 'arr' => $j['ArrivalMinute'] + $k * 1440, 'fare' => $j['Fare']['Total'] ?? null,
                  'rides' => count($rides), 'kind' => implode('+', appTripsViaKinds($j)), 'bus' => $i >= $n];
    }
    return $out;
}

/** 兩個車站之間鐵路路由清單的每一條，各自最早到（$back：最晚出發）的那班 */
function appTripsViaRail($from, $to, array $q, $back, array $env)
{
    $routes = appCoreRoutesCached(appModel(), $from, $to, appTripsOpt($q));
    $span = appTimeWindowSpan() ?? (APP_SERVICE_DAY_END - APP_SERVICE_DAY_START);
    list($data, , $axis) = appTripsWindow($from, $to, $q['week'], $back ? $q['search'] - $span : $q['search'], $back ? $q['search'] : $q['search'] + $span,
                                          ['limit' => APP_JOURNEYS_LIMIT_MAX] + $q, $env['until'], $routes);
    $out = [];
    foreach ($data['journeys'] as $j) {
        $out[$j['route']] = $out[$j['route']] ?? ($axis ? appJourneyShift($j, $axis * 1440) : $j);
    }
    return array_values($out);
}

/** 一段走法 → 路由的各段；頭尾的搭乘段帶 Ride（接的時候判斷是不是同一班車開過去），步行段帶距離 */
function appTripsViaLegs(array $j)
{
    $legs = appRouteParse($j['route'], PHP_INT_MAX)['Legs'];
    $n = count($legs) - 1;
    $same = $n === count($j['Legs']) - 1;
    foreach ($legs as $i => &$l) {
        $x = $same ? $j['Legs'][$i] : ($i === 0 ? $j['Legs'][0] : ($i === $n ? end($j['Legs']) : null));
        if ($l['Type'] === 'walk' && $x !== null && $x['Type'] === 'walk') {
            $l = array_merge($l, ['Minutes' => (int) $x['Minutes'], 'MinutesGiven' => true, 'Meters' => $x['Meters'] ?? null], empty($x['Far']) ? [] : ['Far' => true]);
        }
    }
    unset($l);
    $rides = appPlanRides($j);
    $at = array_keys(array_column($legs, 'Type'), 'ride', true);
    if ($at && $rides) {
        $legs[$at[0]]['First'] = $rides[0];
        $legs[end($at)]['Last'] = end($rides);
    }
    return $legs;
}

/** 幾段走法接成一條 → ['ways' => [同一班車開過去的, 一律在經由站下車的], 'off' => 對時刻時可能又坐到同一班車、改成一定換別班的（不會這樣時是 null）, 'detour' => 走到經由站又走回同一站] */
function appTripsViaChain(array $list, array $vias)
{
    $ways = [];
    $off = null;
    $detour = false;
    foreach (['through', 'joint', 'off'] as $how) {
        $legs = $list[0];
        $used = false;
        foreach (array_slice($list, 1) as $i => $more) {
            if ($how === 'off' && appTripsViaSameRun(end($legs), $more[0])) {
                $at = $more[0]['From'];
                $legs[] = ['Type' => 'walk', 'From' => $at, 'To' => $at, 'Minutes' => null, 'MinutesGiven' => false];
                $used = true;
            }
            list($legs, $hit, $turn) = appTripsViaJoint($legs, $more, $vias[$i], $how === 'through');
            $used = $used || $hit;
            $detour = $detour || $turn;
        }
        if ($how === 'off') {
            $off = $used ? $legs : null;
        } elseif ($used || $how === 'joint') {
            $ways[] = $legs;
        }
    }
    return ['ways' => $ways, 'off' => $off, 'detour' => $detour];
}

/** 在同一站接著搭的兩段，會不會是同一班車：同一條路線（台鐵、高鐵看系統），車種等級沒有不同 */
function appTripsViaSameRun(array $a, array $b)
{
    if ($a['Type'] !== 'ride' || $b['Type'] !== 'ride' || $a['To'] !== $b['From']) {
        return false;
    }
    $line = function ($l) { $sys = explode('-', $l['LineUID'])[0]; return in_array($sys, FINDER_TRAIN_SYSTEMS, true) ? $sys : $l['LineUID']; };
    return $line($a) === $line($b) && (($a['Class'] ?? null) === null || ($b['Class'] ?? null) === null || $a['Class'] === $b['Class']);
}

/** 兩段走法在經由站接起來 → [各段, 有沒有合成同一班車, 是不是走過來又走回同一站]。台鐵、高鐵不必在這裡合：對時刻時同一班車會自己接起來 */
function appTripsViaJoint(array $a, array $b, array $via, $through)
{
    $x = array_keys(array_column($a, 'Type'), 'ride', true);
    $y = array_keys(array_column($b, 'Type'), 'ride', true);
    if ($through && $x && $y) {
        $i = end($x);
        $k = $y[0];
        $p = $a[$i]['Last'];
        $n = $b[$k]['First'];
        $key = function ($l) { return [$l['LineUID'], $l['Direction'] ?? null, $l['SubRouteUID'] ?? null, $l['Variant'] ?? null]; };
        $bus = ($p['Mode'] ?? '') === 'bus';
        // 公車：下車與上車的站牌在同一條子路線上，往前開。捷運：在經由站月台上，同一條線、同一個方向
        // 坐到底站接著開另一個方向的（Through），站序是另一個方向的，不能這樣比
        if ($key($p) === $key($n) && !isset($p['Through']) && !isset($n['Through']) && ($bus ? $p['From']['StopSequence'] < $p['To']['StopSequence'] && $p['To']['StopSequence'] <= $n['To']['StopSequence'] && $n['From']['StopSequence'] < $n['To']['StopSequence']
                                           : $i === count($a) - 1 && $k === 0 && !in_array($p['System'], FINDER_TRAIN_SYSTEMS, true))) {
            $ride = array_merge($a[$i], ['To' => $b[$k]['To']], $bus && $a[$i]['SubRouteUID'] === null ? array_intersect_key($p, ['SubRouteUID' => 0, 'Direction' => 0, 'Variant' => 0]) : []);
            $ride = array_diff_key($ride, ['Last' => 0]) + (isset($b[$k]['Last']) ? ['Last' => $b[$k]['Last']] : []);
            return [array_merge(array_slice($a, 0, $i), [$ride], array_slice($b, $k + 1)), true, false];
        }
    }
    $end = count($a) - 1;
    if ($a[$end]['Type'] === 'walk' && $b[0]['Type'] === 'walk') {
        $w = $via['station'] ? transferWalk(appModel(), $a[$end]['From'], $b[0]['To'], false, true) : null;
        if ($w !== null && $w['Type'] === 'walk') {
            // 三個站在同一個轉乘群組：直接走到下一個月台，不必先繞進經由站
            $a[$end] = ['To' => $b[0]['To'], 'Minutes' => (int) $w['Minutes'], 'Meters' => null] + $a[$end];
            return [array_merge($a, array_slice($b, 1)), false, false];
        }
        return [array_merge($a, $b), false, $via['station'] !== null && $a[$end]['From'] === $b[0]['To']];
    }
    if ($a[$end]['To'] !== $b[0]['From']) {
        // 站位、座標的一頭寫的是站牌：步行的那一邊跟著改；兩邊都是搭車時補一段步行（同名的對向站牌）
        if ($b[0]['Type'] === 'walk') {
            $b[0]['From'] = $a[$end]['To'];
        } elseif ($a[$end]['Type'] === 'walk') {
            $a[$end]['To'] = $b[0]['From'];
        } else {
            $a[] = ['Type' => 'walk', 'From' => $a[$end]['To'], 'To' => $b[0]['From'], 'Minutes' => null, 'MinutesGiven' => false];
        }
    }
    return [array_merge($a, $b), false, false];
}

// ================================================================
// 挑選

/** 對完時刻以後變成同樣幾班車的只留一個 */
function appTripsViaOnce(array $list)
{
    $out = [];
    foreach ($list as $j) {
        $k = $j['DepartureMinute'] . '|' . $j['ArrivalMinute'] . '|' . implode('|', array_map(function ($l) {
            return $l['Type'] === 'walk' ? 'w' : $l['LineUID'] . '@' . $l['From']['StationUID'] . '@' . $l['To']['StationUID'] . '@' . $l['DepartureMinute'];
        }, $j['Legs']));
        $out[$k] = $out[$k] ?? $j;
    }
    return array_values($out);
}

/** 不輸給任何一個的：沒有別的方案出發不早、到得不晚、轉乘不多、票價不貴 */
function appTripsViaPareto(array $list)
{
    return array_values(array_filter($list, function ($j) use ($list) {
        foreach ($list as $k) {
            if (appTripsViaWorse($j, $k)) {
                return false;
            }
        }
        return true;
    }));
}

/** $j 樣樣不比 $k 好，而且不完全一樣 */
function appTripsViaWorse(array $j, array $k)
{
    $v = function ($x) { return [-$x['DepartureMinute'], $x['ArrivalMinute'], $x['TransferCount'], $x['Fare']['Total'] ?? INF]; };
    list($a, $b) = [$v($j), $v($k)];
    return $a !== $b && !array_filter(array_keys($a), function ($i) use ($a, $b) { return $b[$i] > $a[$i]; });
}

/** 方案搭了哪幾種交通工具；台鐵再分對號、區間 */
function appTripsViaKinds(array $j)
{
    return array_values(array_unique(array_map(function ($l) { return $l['System'] . ($l['System'] === 'TRA' ? $l['Class'] ?? '' : ''); }, appPlanRides($j))));
}

/**
 * 查一個時刻要列的，最多 $q['limit'] 個：最早到（$back：最晚出發）、最少轉乘、最短時間、最便宜的先放，
 * 再照時間補上每一項都不輸已經放進去的（差 APP_TRIPS_VIA_NEAR_MINUTES 分、APP_TRIPS_VIA_NEAR_FARE 元以內算一樣），最後是還沒出現的交通工具搭法各一個
 */
function appTripsViaBest(array $list, array $q, $back)
{
    if ($q['max_transfers'] !== null) {
        $list = array_values(array_filter($list, function ($j) use ($q) { return $j['TransferCount'] <= $q['max_transfers']; }));
    }
    if (!$list) {
        return [];
    }
    $cmps = appJourneySortCmp();
    $first = $cmps[$back ? 'late' : 'arrival'];
    usort($list, $first);
    $v = function ($j) use ($back) { return [$back ? -$j['DepartureMinute'] : $j['ArrivalMinute'], $j['TransferCount'], $j['TravelMinutes'], $j['Fare']['Total'] ?? INF]; };
    $near = [0, 0, (int) APP_TRIPS_VIA_NEAR_MINUTES, (int) APP_TRIPS_VIA_NEAR_FARE];
    $keep = [];
    foreach ([null, 1, 2, 3] as $by) {
        $best = 0;
        foreach ($by === null ? [] : $list as $i => $j) {
            $best = $v($j)[$by] < $v($list[$best])[$by] ? $i : $best;
        }
        $keep[$best] = $list[$best];
    }
    $short = min(array_column($list, 'TravelMinutes'));
    foreach ($list as $i => $j) {
        $a = $v($j);
        foreach ($keep as $k) {
            $b = $v($k);
            if (!array_filter(array_keys($a), function ($n) use ($a, $b, $near) { return $b[$n] > $a[$n] + $near[$n]; })) {
                continue 2;
            }
        }
        $keep[$i] = $j;
    }
    foreach ($list as $i => $j) {
        // 只用到其中幾種交通工具就到得了的已經列出時不必列；太久的（兩倍時間再加一小時以上）也不列
        if ($j['TravelMinutes'] <= $short * 2 + 60 && !array_filter($keep, function ($k) use ($j) { return !array_diff(appTripsViaKinds($k), appTripsViaKinds($j)); })) {
            $keep[$i] = $j;
        }
    }
    return array_values(array_slice($keep, 0, max(1, (int) $q['limit'])));
}

// ================================================================
// 票價

/**
 * 捷運、區間車連著搭時票價只看頭尾兩站（appFareJourney）；去經由站再折回來的，頭尾比中間近、甚至是同一站，那樣算會太便宜或查不到。
 * 頭尾一筆的票價比到經由站的任何一邊便宜（或查不到）時，在經由站分成兩張票
 */
function appTripsViaFare(array $j, array $pass)
{
    $cut = array_flip(array_filter(array_column($pass, '_leg'), 'is_int'));
    $segs = [];
    $split = false;
    foreach ($j['Fare']['Segments'] ?? [] as $s) {
        $parts = [[]];
        foreach ($s['Legs'] as $n => $i) {
            $prev = $s['Legs'][$n - 1] ?? null;
            if ($prev !== null && array_filter(range($prev, $i - 1), function ($k) use ($cut) { return isset($cut[$k]); })) {
                $parts[] = [];
            }
            $parts[count($parts) - 1][] = $i;
        }
        $one = [];
        foreach (count($parts) > 1 ? $parts : [] as $p) {
            foreach (appFareJourney(array_intersect_key($j['Legs'], array_flip($p)))[0]['Segments'] as $x) {
                $one[] = $x;
            }
        }
        if ($one && ($s['Price'] === null || $s['Price'] < max(array_map(function ($x) { return $x['Price'] ?? 0; }, $one)))) {
            $segs = array_merge($segs, $one);
            $split = true;
        } else {
            $segs[] = $s;
        }
    }
    if (!$split) {
        return $j;
    }
    $prices = array_column($segs, 'Price');
    $total = in_array(null, $prices, true) ? null : array_sum($prices);
    $j['Fare'] = ['Total' => $total, 'Complete' => $total !== null, 'Segments' => $segs] + $j['Fare'];
    foreach ($segs as $k => $s) {
        foreach ($s['Legs'] as $i) {
            $j['Legs'][$i]['FareSegment'] = $k;
        }
    }
    return $j;
}

// ================================================================
// 有沒有經過

/**
 * 方案照順序經過每個經由站 → [['StationUID', 'StationName', 'ArrivalMinute', 'DepartureMinute', 'ArrivalTime', 'DepartureTime', 'Through', '_leg'（在經由站之前搭的最後一段；坐在車上經過是 null）], …]；有一個沒經過回 null。
 * 上下車、步行到的站，或搭的車停靠（不是通過）；公車看那條子路線中途的站牌
 */
function appTripsViaPass(array $j, array $vias)
{
    // 整趟攤成依序的停靠點：[代碼, 到, 離, 是不是坐在車上經過, 步行的另一頭, 在這裡之前的最後一段]
    $stops = [];
    $t = $j['DepartureMinute'];
    foreach ($j['Legs'] as $n => $l) {
        if ($l['Type'] === 'walk') {
            $stops[] = [$l['From']['StationUID'], $t, $t, false, null, $n - 1];
            $stops[] = [$l['To']['StationUID'], $t + $l['Minutes'], $t + $l['Minutes'], false, $l['From']['StationUID'], $n];
            $t += $l['Minutes'];
            continue;
        }
        $stops[] = [$l['From']['StationUID'], $l['DepartureMinute'], $l['DepartureMinute'], false, null, $n - 1];
        foreach (appTripsViaRide($l) as $s) {
            $stops[] = [$s[0], $s[1], $s[2], true, null, null];
        }
        $stops[] = [$l['To']['StationUID'], $l['ArrivalMinute'], $l['ArrivalMinute'], false, null, $n];
        $t = $l['ArrivalMinute'];
    }
    $out = [];
    $i = 0;
    $n = count($stops);
    $alias = appNoTransferStations();
    foreach ($vias as $v) {
        $codes = [$v['code'] => true];
        foreach ($v['od'] !== null && ($v['kind'] === 'place' || array_filter($j['Legs'], function ($l) { return ($l['Mode'] ?? '') === 'bus'; })) ? array_keys(appBusOdEndpoint($v['od'])['stops']) : [] as $s) {
            $codes['STOP-' . $s] = true;
        }
        $hit = function ($s) use ($codes, $alias) { return isset($codes[$s[0]]) || isset($codes[$alias[$s[0]] ?? '']); };
        $group = $v['station'] ? appStationGroups(appModel(), $v['code']) : [];
        $at = null;
        for ($k = $i; $k < $n && $at === null; $k++) {
            $at = $hit($stops[$k]) ? $k : null;
        }
        // 同一個轉乘群組裡直接走過去（appTripsViaJoint）
        for ($k = $i; $k < $n && $at === null && $group; $k++) {
            $at = $stops[$k][4] !== null && array_intersect($group, appStationGroups(appModel(), $stops[$k][4])) && array_intersect($group, appStationGroups(appModel(), $stops[$k][0])) ? $k : null;
        }
        if ($at === null) {
            return null;
        }
        $end = $at;
        while ($end + 1 < $n && $stops[$end + 1][0] === $stops[$at][0]) {
            $end++;
        }
        $out[] = ['StationUID' => $v['code'], 'StationName' => $v['name'], 'ArrivalMinute' => $stops[$at][1], 'DepartureMinute' => $stops[$end][2],
                  'ArrivalTime' => appTripsHM($stops[$at][1]), 'DepartureTime' => appTripsHM($stops[$end][2]), 'Through' => $stops[$at][3], '_leg' => $stops[$at][5]];
        $i = $at;
    }
    return $out;
}

/** 搭乘段中途停靠的站 → [[代碼, 到（分）, 離（分）], …]，不含上下車的站 */
function appTripsViaRide(array $l)
{
    if (($l['Mode'] ?? '') === 'bus') {
        $a = $l['From']['StopSequence'];
        $lag = appBusRunSubs([$l['SubRouteUID']])[$l['SubRouteUID']]['lag'][$l['Direction'] . '|' . $l['Variant']] ?? [];
        return array_map(function ($r) use ($l, $a, $lag) {
            $t = min($l['ArrivalMinute'], $l['DepartureMinute'] + max(0, ($lag[(int) $r['seq']] ?? 0) - ($lag[$a] ?? 0)));
            return ['STOP-' . $r['stop_uid'], $t, $t];
        }, appBusDb()->all('SELECT seq, stop_uid FROM seq WHERE subroute_uid = ? AND direction = ? AND variant = ? AND seq > ? AND seq < ? ORDER BY seq',
                           [$l['SubRouteUID'], $l['Direction'], $l['Variant'], $a, isset($l['Through']) ? PHP_INT_MAX : $l['To']['StopSequence']]));
    }
    $min = function ($hm) { return (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3, 2); };
    $at = function ($hm) use ($l, $min) { return $l['DepartureMinute'] + (($min($hm) - $min($l['DepartureTime'])) % 1440 + 1440) % 1440; };
    $out = [];
    foreach (array_slice($l['StopTimes'] ?? [], 1, -1) as $s) {
        $hm = $s['ArrivalTime'] ?? $s['DepartureTime'];
        if (empty($s['Pass']) && $hm !== null) {
            $out[] = [$s['StationUID'], $at($hm), $at($s['DepartureTime'] ?? $hm)];
        }
    }
    return $out;
}
