<?php
/**
 * 公車班次推算：某條子路線在某一天，車子幾點開到某一站。離線資料多半只有起站的發車時刻或班距，其他都是推估的（Melix 2026-12-29 定案）：
 *   固定班表        起站的發車時刻＋開到這一站的車程（班次有站間時間的照它，沒有的照站牌距離估，appBusOdMinutes）
 *   班距            從第一班起，每隔平均班距（最短與最長的平均）一班；前後時段相連時接著排，不重新起算；時段的結尾是末班車
 *   只有對向有資料  對向開到底站的時刻＋APP_BUS_RUN_TURN_MINUTES 分鐘，就是這個方向從起站發車的時刻
 *   國道客運        班次有站間時間的，沒寫站間時間的班次、坐幾分鐘也照它（appBusRunTimes），不用距離估（Melix 2026-12-29）
 *   兩個方向都沒有  只有首末班的是一整段時間；連首末班都沒有的不知道幾點有車（null）。這兩種由 plan.php 的 appPlanBusAt 多算幾分鐘等車
 * 找路由（tripnet.php）不看時刻，找到以後才用這裡的時刻對班次。
 */

const APP_BUS_RUN_JOIN = 5;   // 前後兩段班距相隔幾分鐘內算相連
const APP_BUS_RUN_BATCH = 200; // 一次最多讀幾條子路線

/**
 * 幾條子路線（兩個方向、所有變體）的班次資料，讀過的不重讀（$forget：先放掉讀過的；$net：有路網檔時，每一站離起站幾分用它記好的，比較快）：sub => [
 *   'lag'  => '方向|變體' => [站序 => 從起站開過來估計幾分鐘],
 *   'rows' => 方向 => 變體 => [['on' => 服務日代碼, 'dep' => [起站發車的分鐘, …], 'offset' => 站間時間代碼|null] 或 ['on', 'every' => [起, 迄, 平均班距]], …],
 *   'offs' => 站間時間代碼 => [站序 => 分鐘], 'span' => '方向|變體' => [平日 [首, 末]|null, 假日 [首, 末]|null], 'svc' => 服務日代碼 => 列]
 */
function appBusRunSubs(array $subs, $forget = false, $net = null)
{
    static $all = [];
    if ($forget) {
        $all = [];
    }
    $new = array_values(array_filter(array_unique($subs), function ($s) use (&$all) { return !isset($all[$s]); }));
    if (!$new) {
        return $all;
    }
    // 一次讀很多條時分批，查詢的結果不會全部同時放在記憶體裡
    if (count($new) > APP_BUS_RUN_BATCH) {
        foreach (array_chunk($new, APP_BUS_RUN_BATCH) as $x) {
            appBusRunSubs($x, false, $net);
        }
        return $all;
    }
    $db = appBusDb();
    $info = [];
    foreach ($db->allIn('SELECT s.subroute_uid, s.direction, s.variant, s.first_bus, s.last_bus, s.holiday_first_bus, s.holiday_last_bus, r.scope, r.route_type
                         FROM subroute s JOIN route r ON r.route_uid = s.route_uid WHERE s.subroute_uid IN ({in})', $new) as $r) {
        $info[$r['subroute_uid']][$r['direction'] . '|' . $r['variant']] = $r;
    }
    foreach ($new as $s) {
        $all[$s] = ['lag' => [], 'rows' => [], 'offs' => [], 'span' => [], 'svc' => []];
        foreach ($info[$s] ?? [] as $k => $r) {
            $all[$s]['span'][$k] = array_map(function ($p) use ($r) {
                $a = appBusClockMin($r[$p . 'first_bus']);
                $b = appBusClockMin($r[$p . 'last_bus']);
                return $a === null || $b === null ? null : [$a, $b < $a ? $b + 1440 : $b];
            }, ['', 'holiday_']);
        }
    }
    $read = [];
    foreach ($new as $s) {
        $lags = $net === null ? null : appBusNetLags($net, $s);
        if ($net !== null && (empty($info[$s]) || array_diff_key($lags ?? [], $info[$s]))) {
            throw new AppBusNetStale('公車資料庫沒有路網檔裡的 ' . $s);
        }
        if ($lags === null) {
            $read[] = $s;
        } else {
            $all[$s]['lag'] = $lags;
        }
    }
    $at = null;
    $timed = appBusRunTimes(array_values(array_filter($read, function ($s) use ($info) { return in_array(APP_BUS_TYPE_FREEWAY, array_map('intval', array_column($info[$s] ?? [], 'route_type')), true); })));
    foreach ($db->allIn('SELECT q.subroute_uid, q.direction, q.variant, q.seq, t.lat, t.lon, t.city FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid
                         WHERE q.subroute_uid IN ({in}) ORDER BY q.subroute_uid, q.direction, q.variant, q.seq', $read) as $s) {
        $k = $s['direction'] . '|' . $s['variant'];
        if ($at !== $s['subroute_uid'] . '|' . $k) {
            $at = $s['subroute_uid'] . '|' . $k;
            list($first, $last, $cum, $long, $n) = [$s, $s, 0, 0, 0];
        } else {
            $d = appBusOdDist($last, $s);
            $cum += is_finite($d) ? $d : 0;
            $long += is_finite($d) ? appBusOdLong($d) : 0;
            $n++;
            $last = $s;
        }
        $sec = $timed[$at][(int) $s['seq']] ?? null;
        $all[$s['subroute_uid']]['lag'][$k][(int) $s['seq']] = $sec !== null ? (int) round($sec / 60) : ($n ? (int) round(appBusOdMinutes($info[$s['subroute_uid']][$k] ?? [], $cum, $long, $n, $first, $s)) : 0);
    }
    $on = [];
    $offs = [];
    $trips = [];
    foreach ($db->allIn('SELECT subroute_uid, direction, variant, service_id, dep, offset_id FROM trip WHERE subroute_uid IN ({in}) ORDER BY dep', $new) as $r) {
        $trips[$r['subroute_uid']][$r['direction']][$r['variant']][$r['service_id'] . '|' . $r['offset_id']][] = (int) $r['dep'];
        $on[$r['service_id']][$r['subroute_uid']] = true;
        if ($r['offset_id'] !== null) {
            $offs[$r['offset_id']][$r['subroute_uid']] = true;
        }
    }
    foreach ($trips as $s => $dirs) {
        foreach ($dirs as $dir => $vars) {
            foreach ($vars as $var => $list) {
                foreach ($list as $k => $dep) {
                    list($svc, $off) = explode('|', $k, 2);
                    $all[$s]['rows'][$dir][$var][] = ['on' => $svc, 'dep' => $dep, 'offset' => $off === '' ? null : $off];
                }
            }
        }
    }
    unset($trips);
    foreach ($db->allIn('SELECT subroute_uid, direction, variant, service_id, start_min, end_min, min_headway, max_headway FROM freq WHERE subroute_uid IN ({in}) ORDER BY start_min, end_min', $new) as $r) {
        $every = ((int) ($r['min_headway'] ?: $r['max_headway']) + (int) ($r['max_headway'] ?: $r['min_headway'])) / 2;
        $all[$r['subroute_uid']]['rows'][$r['direction']][$r['variant']][] = ['on' => $r['service_id'], 'every' => [(int) $r['start_min'], (int) $r['end_min'], $every]];
        $on[$r['service_id']][$r['subroute_uid']] = true;
    }
    foreach (appBusServices($db, array_keys($on)) as $id => $svc) {
        foreach ($on[$id] as $s => $_) {
            $all[$s]['svc'][$id] = $svc;
        }
    }
    foreach ($db->allIn('SELECT offset_id, stops FROM trip_offset WHERE offset_id IN ({in})', array_keys($offs)) as $o) {
        $min = [];
        foreach ((array) json_decode($o['stops'], true) as $p) {
            $min[$p[0]] = $p[2] ?? $p[1];
        }
        foreach ($offs[$o['offset_id']] as $s => $_) {
            $all[$s]['offs'][$o['offset_id']] = $min;
        }
    }
    return $all;
}

/**
 * 國道客運照班表的站間時間，每一站離起站幾秒：['子路線|方向|變體' => [站序 => 秒]]；不是國道客運、沒有逐站時刻的不在裡面。讀過的不重讀。
 * 相鄰兩站的時間取各班次的中位數（從中途站才發車的班次也用得到）；班表只寫幾個大站時，中間的站照距離分配；完全沒有班次寫到的那一段照距離估
 */
function appBusRunTimes(array $subs)
{
    static $all = [];
    if (count($subs) === 1 && isset($all[$subs[0]])) {
        return $all[$subs[0]];
    }
    $new = array_values(array_filter(array_unique($subs), function ($s) use (&$all) { return !isset($all[$s]); }));
    foreach (array_chunk($new, APP_BUS_RUN_BATCH) as $part) {
        $all += array_fill_keys($part, []);
        $db = appBusDb();
        $trips = $stops = $ids = $offs = [];
        foreach ($db->allIn('SELECT p.subroute_uid, p.direction, p.variant, p.offset_id, COUNT(*) AS n
                             FROM trip p JOIN subroute s ON s.subroute_uid = p.subroute_uid AND s.direction = p.direction AND s.variant = p.variant JOIN route r ON r.route_uid = s.route_uid
                             WHERE p.subroute_uid IN ({in}) AND p.offset_id IS NOT NULL AND r.route_type = ' . APP_BUS_TYPE_FREEWAY . '
                             GROUP BY p.subroute_uid, p.direction, p.variant, p.offset_id', $part) as $r) {
            $trips[$r['subroute_uid']][$r['direction'] . '|' . $r['variant']][$r['offset_id']] = (int) $r['n'];
            $ids[$r['offset_id']] = true;
        }
        if (!$trips) {
            continue;
        }
        foreach ($db->allIn('SELECT offset_id, stops FROM trip_offset WHERE offset_id IN ({in})', array_map('strval', array_keys($ids))) as $o) {
            foreach ((array) json_decode($o['stops'], true) as $p) {
                $offs[$o['offset_id']][$p[0]] = $p[2] ?? $p[1];
            }
        }
        foreach ($db->allIn('SELECT q.subroute_uid, q.direction, q.variant, q.seq, t.lat, t.lon, t.city, t.scope FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid
                             WHERE q.subroute_uid IN ({in}) ORDER BY q.subroute_uid, q.direction, q.variant, q.seq', array_map('strval', array_keys($trips))) as $s) {
            $stops[$s['subroute_uid']][$s['direction'] . '|' . $s['variant']][] = $s;
        }
        foreach ($trips as $sub => $list) {
            foreach ($list as $k => $use) {
                $t = appBusRunTimed($stops[$sub][$k] ?? [], array_intersect_key($offs, $use), $use);
                if ($t !== null) {
                    $all[$sub][$sub . '|' . $k] = $t;
                }
            }
        }
    }
    return array_merge([], ...array_values(array_intersect_key($all, array_flip($subs))));
}

/** 一個樣式的 appBusRunTimes：$stops 依序的站牌列；$offs：站間時間代碼 => [站序 => 分]；$use：代碼 => 幾班。班表用不得（沒有兩站以上、時間倒退、快得不合理）回 null */
function appBusRunTimed(array $stops, array $offs, array $use)
{
    $n = count($stops);
    $est = $meters = [];
    for ($i = 1; $i < $n; $i++) {
        $d = appBusOdDist($stops[$i - 1], $stops[$i]);
        $meters[$i] = is_finite($d) ? $d : 0;
        $est[$i] = appBusOdDrive('THB', $meters[$i], 0, 1);
    }
    $gap = [];   // 第幾站 => [[從前一站開過來幾分, 幾班], …]
    foreach ($offs as $id => $off) {
        $last = null;
        $new = [];
        foreach ($stops as $i => $s) {
            $m = $off[(int) $s['seq']] ?? null;
            if ($m === null) {
                continue;
            }
            if ($last !== null) {
                if ($m < $last[1]) {
                    continue 2;
                }
                $all = array_sum(array_slice($est, $last[0], $i - $last[0]));
                for ($j = $last[0] + 1; $j <= $i; $j++) {
                    $new[$j] = ($m - $last[1]) * $est[$j] / $all;
                }
            }
            $last = [$i, $m];
        }
        foreach ($new as $j => $m) {
            $gap[$j][] = [$m, $use[$id]];
        }
    }
    if (!$gap) {
        return null;
    }
    // 沒有班次寫到的那幾段：和 appBusOdMinutes 同樣的比例
    $rate = appCitiesApart($stops[0]['city'], $stops[$n - 1]['city']) ? (int) APP_BUS_OD_FREEWAY_PERCENT / 100 : 1;
    $sum = 0;
    $out = [(int) $stops[0]['seq'] => 0];
    for ($i = 1; $i < $n; $i++) {
        $sum += isset($gap[$i]) ? appBusRunMedian($gap[$i]) : $est[$i] * $rate;
        $out[(int) $stops[$i]['seq']] = (int) round($sum * 60);
    }
    return $sum > 0 && array_sum($meters) / $sum <= APP_NET_SPEED ? $out : null;
}

/** [[值, 幾筆], …] 的中位數 */
function appBusRunMedian(array $list)
{
    sort($list);
    $half = array_sum(array_column($list, 1)) / 2;
    $n = 0;
    foreach ($list as $i => list($v, $w)) {
        $n += $w;
        if ($n >= $half) {
            return $n == $half && isset($list[$i + 1]) ? ($v + $list[$i + 1][0]) / 2 : $v;
        }
    }
}

/** 一個方向在某一天從起站發車的班次：[[分, 站間時間代碼|null, 是不是照班距排的], …]（依時刻，那天沒開是 []）；沒有班表也沒有班距回 null。$x：appBusRunSubs 的一條子路線 */
function appBusRunStarts(array $x, $dir, $var, $week, $ymd)
{
    // 這個變體沒有自己的班表時，用同一條子路線的
    $rows = $x['rows'][$dir][$var] ?? array_merge([], ...array_values($x['rows'][$dir] ?? []));
    if (!$rows) {
        return null;
    }
    $out = [];
    $every = [];
    foreach ($rows as $r) {
        $s = $x['svc'][$r['on']] ?? null;
        if ($s && ($s['weekmask'] !== null || $s['special'] !== null) && !appBusServiceOn($s, $week, $ymd)) {
            continue;
        }
        if (isset($r['every'])) {
            $every[] = $r['every'];
            continue;
        }
        foreach ($r['dep'] as $m) {
            $out[$m . '|' . $r['offset']] = [$m, $r['offset'], false];
        }
    }
    // 同一分鐘已經有班表寫好的就不另外排
    $add = function ($m) use (&$out) {
        $m = (int) round($m);
        if (!isset($out[$m . '|'])) {
            $out[$m . '|'] = [$m, null, true];
        }
    };
    sort($every);
    $t = $end = null;
    foreach ($every as list($a, $b, $gap)) {
        if ($end === null || $a > $end + APP_BUS_RUN_JOIN) {
            if ($end !== null) {
                $add($end);
            }
            list($t, $end) = [$a, $a];
        }
        for (; $t < $b; $t += max(1, $gap)) {
            $add($t);
        }
        $end = max($end, $b);
    }
    if ($end !== null) {
        $add($end);
    }
    $out = array_values($out);
    usort($out, function ($a, $b) { return $a[0] <=> $b[0]; });
    return $out;
}

/**
 * 某一天，這條子路線在第 $seq 站的發車時刻：[[起, 迄（, true：照班距排的）], …]（那天 0 時起的分鐘；一班車起迄相同，只有首末班的是一段時間），[]＝那天沒開，null＝沒有資料可以判斷。
 * 有班表或班距的只看那個，依服務日（含停駛日）判斷：首末班常常是整條路線的，多出來的那一頭是別的方向的班次。
 * 例假日同 appBusServiceOn
 */
function appBusOdRuns($sub, $dir, $var, $seq, DateTimeInterface $date)
{
    static $days = [];
    $ymd = $date->format('Y-m-d');
    $week = holidayDayType($date->format('w'));
    $key = $sub . '|' . $dir . '|' . $var . '|' . $seq . '|' . $ymd . '|' . $week;
    if (array_key_exists($key, $days)) {
        return $days[$key];
    }
    $x = appBusRunSubs([$sub])[$sub];
    $k = $dir . '|' . $var;
    $lag = $x['lag'][$k][$seq] ?? 0;
    $starts = appBusRunStarts($x, $dir, $var, $week, $ymd) ?? appBusRunTurn($x, $dir, $var, $week, $ymd);
    if ($starts === null) {
        // 沒寫假日的首末班：不知道假日開不開，當成和平日一樣
        list($plain, $holiday) = $x['span'][$k] ?? [null, null];
        $span = (in_array($week, [0, 6, HOLIDAY_WEEK], true) ? $holiday : null) ?? $plain;
        return $days[$key] = $span === null ? null : [[$span[0] + $lag, $span[1] + $lag]];
    }
    return $days[$key] = array_map(function ($r) use ($x, $seq, $lag) {
        $m = $r[0] + ($x['offs'][$r[1] ?? ''][$seq] ?? $lag);
        return $r[2] ? [$m, $m, true] : [$m, $m];
    }, $starts);
}

/** 一個樣式星期 $week（7＝例假日）哪幾個小時從起站發車：第 0～29 位元＝那天的第幾時（24 以後是隔天凌晨）。找路由時跳過沒車的路線用，寧可多算：不看特殊日期的停駛，特殊日期加開的每天都算；不知道幾點有車的全部是 1 */
function appBusRunHours(array $x, $dir, $var, $week)
{
    foreach ($x['svc'] as $id => $svc) {
        $add = in_array(1, array_map('intval', array_column((array) json_decode((string) $svc['special'], true), 'ServiceStatus')), true);
        // 沒有 ServiceDay（weekmask 是 NULL）又沒有特殊日期的，appBusRunStarts 當成每天都開：保留 NULL，不能轉成 0（一天都不開）
        $x['svc'][$id] = ['weekmask' => $add ? 127 : $svc['weekmask'], 'holidays' => $add ? null : $svc['holidays'] ?? null, 'special' => null] + $svc;
    }
    $starts = appBusRunStarts($x, $dir, $var, $week, null) ?? appBusRunTurn($x, $dir, $var, $week, null);
    $bits = 0;
    $set = function ($a, $b) use (&$bits) {
        for ($h = max(0, intdiv($a, 60)); $h <= min(29, intdiv($b, 60)); $h++) {
            $bits |= 1 << $h;
        }
    };
    if ($starts !== null) {
        foreach ($starts as $r) {
            $set($r[0], $r[0]);
        }
        return $bits;
    }
    list($plain, $holiday) = $x['span'][$dir . '|' . $var] ?? [null, null];
    $span = (in_array($week, [0, 6, HOLIDAY_WEEK], true) ? $holiday : null) ?? $plain;
    if ($span === null) {
        return (1 << 30) - 1;
    }
    $set($span[0], $span[1]);
    return $bits;
}

/** 這個方向沒有班次資料、對向有：對向每一班開到底站再加上折返的時間，當成從這個方向的起站發車；格式同 appBusRunStarts，對向也沒有回 null */
function appBusRunTurn(array $x, $dir, $var, $week, $ymd)
{
    $back = 1 - (int) $dir;
    $lag = $x['lag'][$back . '|' . $var] ?? $x['lag'][$back . '|0'] ?? null;
    $starts = $lag === null ? null : appBusRunStarts($x, $back, $var, $week, $ymd);
    if ($starts === null) {
        return null;
    }
    $last = array_key_last($lag);
    return array_map(function ($r) use ($x, $lag, $last) {
        return [$r[0] + ($x['offs'][$r[1] ?? ''][$last] ?? $lag[$last]) + (int) APP_BUS_RUN_TURN_MINUTES, null, $r[2]];
    }, $starts);
}
