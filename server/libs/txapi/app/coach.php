<?php
/**
 * 國道客運當長途幹線（Melix 2026-12-29 設計：反推法）。trunk.php 的鐵路幹線是「先挑車站、再接兩頭」；國道客運各站只有部分路線，所以反過來從客運推：
 *
 *   1. appCoachLinks   起點生活圈上得了、終點生活圈下得了的國道客運，和它們在兩頭停的每一站（遵守只能上車、只能下車）
 *   2. appCoachReach   起點走到每一個上車站（公車、火車、捷運、輕軌，不出這個生活圈、不搭高鐵）；終點反過來操作。兩頭各只找一次
 *   3. appCoachRank    每條路線取「接過去＋客運＋下車後」最快的一組上下車站，路線由快到慢排
 *   4. appCoachFound   選定的路線當幹線，交給 tripnet.php 的 appTripNetMatch 對時刻，接成一條路由
 *
 * 只用在兩端生活圈不同又不相鄰的查詢；同一個或相鄰的生活圈，tripnet.php 一起找就包含國道客運。
 * 結果另外加進 trips.php 的清單（appTripsRank 的 $more），不參加原來方案的挑選，原來列得出來的都還在。
 * 車程和其他地方的公車一樣：有逐站時刻的照班表，沒有的照距離估（busruns.php、appBusOdMinutes）
 */

const APP_COACH_CLUSTER = 400;      // 幾公尺內的客運站牌算同一處
const APP_COACH_PAIRS = 6;          // 每條路線試幾組上下車站
const APP_COACH_TRIES = 3;          // 只多列一種時，看幾條路線有沒有好處（最早到的那條可能查不到票價）

/** 站牌地點在哪個生活圈；沒有回 null */
function appCoachRegion($net, $p)
{
    return appRegions()['city'][$net->city[ord($net->bin[$net->at['area'] + $p])]] ?? null;
}

/**
 * 第 1 步：$a 裡上得了、$b 裡下得了的國道客運（[生活圈 => true]）→ [樣式 => ['pt', 'sub', 'dir', 'var', 'route', 'place'（每一站的地點，沒有座標是 null）, 'rg'（生活圈）, 'sec'（離起站幾秒，還沒乘比例）, 'timed'（sec 照班表）, 'on'、'off'（第幾站可以上車、下車）]]
 */
function appCoachLinks($net, array $a, array $b)
{
    $out = [];
    foreach ($net->keys as $pt => $k) {
        if ($pt >= $net->thru || substr($k, -1) === '0') {
            continue;
        }
        list($stop, $sec) = appBusNetPattern($net, $pt);
        $place = $rg = $on = $off = [];
        foreach ($stop as $i => $x) {
            $place[$i] = $x >= 4 ? ($x >> 2) - 1 : null;
            $rg[$i] = $x >= 4 ? appCoachRegion($net, $place[$i]) : null;
            if ($rg[$i] !== null && isset($a[$rg[$i]]) && ($x & 3) !== 2) {
                $on[] = $i;
            }
            if ($rg[$i] !== null && isset($b[$rg[$i]]) && ($x & 3) !== 1) {
                $off[] = $i;
            }
        }
        $last = $off ? max($off) : -1;
        $on = array_values(array_filter($on, function ($i) use ($last) { return $i < $last; }));
        $first = $on ? min($on) : PHP_INT_MAX;
        $off = array_values(array_filter($off, function ($j) use ($first) { return $j > $first; }));
        if ($on && $off) {
            list($sub, $dir, $var, $route) = explode('|', $k);
            $out[$pt] = ['pt' => $pt, 'sub' => $sub, 'dir' => (int) $dir, 'var' => (int) $var, 'route' => $route, 'place' => $place, 'rg' => $rg, 'sec' => $sec, 'timed' => substr($k, -1) === '3', 'on' => $on, 'off' => $off];
        }
    }
    return $out;
}

/** $links（appCoachLinks）裡這個方向有班表的：接駁的公車沒有班表時可以當成等幾分鐘就有，一天沒幾班的長途客運不行（例如 1828 往彰化沒有班表，回程一天一班） */
function appCoachRunning($net, array $links)
{
    $runs = $links ? appBusRunSubs(array_column($links, 'sub'), false, $net) : [];
    return array_filter($links, function ($p) use ($runs) { return !empty($runs[$p['sub']]['rows'][$p['dir']]); });
}

/** 樣式從第幾站坐到第幾站估計幾分鐘（同 appTripNetBusMinutes，只是還沒對時刻）；$p：appCoachLinks 的一筆 */
function appCoachMinutes(array $p, $i, $j)
{
    $R = appRegions();
    $near = $p['rg'][$i] === $p['rg'][$j] || isset($R['adj'][$p['rg'][$i]][$p['rg'][$j]]);
    return ($p['sec'][$j] - $p['sec'][$i]) / 60 * ($p['timed'] || $near ? 1 : (int) APP_BUS_OD_FREEWAY_PERCENT / 100);
}

/**
 * 第 2 步：$at（地點 => 走過去幾秒）在 $regions 這些生活圈裡，接到客運站牌 $targets（[地點 => true]）的走法。
 * $out＝true 從起點出發；false 從終點往回找（從客運站牌到終點）。轉第二班以後的公車只看直接開到客運站牌附近的，不在每個車站把附近的公車全部試一遍。
 * 不對時刻，每次轉乘加 APP_NET_WAIT 分鐘。$o：rides（最多搭幾班）、clock（[星期幾, 秒]：從起點出發時跳過那時候沒車的公車）、skip（[樣式 => 任意]：幹線的客運，不拿來當接駁）、until（appTick）
 * → [客運站牌 => [搭幾班 => ['sec', 'legs' => [[上車地點, 下車地點, 上車前（$out＝false：下車後）走幾秒], …]（照搭車的順序）, 'walk' => 和客運站牌之間走幾秒]]]
 */
function appCoachReach(array &$d, $rail, $net, array $at, array $regions, $out, array $targets, array $o = [])
{
    $m = $d['m'];
    $R = appRegions();
    $wait = max(0, (int) APP_NET_WAIT) * 60;
    $clock = $out ? ($o['clock'] ?? null) : null;
    $until = $o['until'] ?? null;
    $in = function ($u) use ($net, $R, $regions) { return isset($regions[(is_int($u) ? appCoachRegion($net, $u) : ($R['of'][$u] ?? null)) ?? '']); };
    $pos = appStationPositions();
    $memo = [];
    // 換車時走得到的地點，和 appTripNetFind 同一套；從終點往回找時步行的方向相反
    $walks = function ($u) use (&$memo, $m, $pos, $rail, $net, $out) {
        if (isset($memo[$u])) {
            return $memo[$u];
        }
        $l = [];
        if (is_int($u)) {
            $l = array_map('appTripNetWalk', appBusNetNear($net, $net->lat[$u], $net->lon[$u], (int) APP_NET_WALK_BUS));
            return $l + ($rail === null ? [] : array_map('appTripNetWalk', appTripNetStations($net->lat[$u], $net->lon[$u], (int) APP_NET_WALK_RAIL)));
        }
        if (isset($m['change'][$u])) {
            $l[$u] = (int) round($m['change'][$u]['Minutes'] * 60);
        }
        foreach ($m['groupOf'][$u] ?? [] as $g) {
            foreach ($m['groups'][$g]['Stations'] as $x) {
                $v = $x['StationUID'];
                $z = $v === $u ? null : ($out ? transferWalk($m, $u, $v) : transferWalk($m, $v, $u));
                if ($z !== null) {
                    $l[$v] = (int) round($z['Minutes'] * 60);
                }
            }
        }
        if (isset($pos[$u])) {
            $l += array_map('appTripNetWalk', appBusNetNear($net, (int) round($pos[$u]['Lat'] * 1e5), (int) round($pos[$u]['Lon'] * 1e5), (int) APP_NET_WALK_RAIL));
        }
        return $memo[$u] = $l;
    };
    // 端點是車站：同一個轉乘群組的車站、車站走得到的客運站牌也算
    foreach ($at as $u => $w) {
        foreach (is_int($u) || $rail === null ? [] : ($m['groupOf'][$u] ?? []) as $g) {
            foreach ($m['groups'][$g]['Stations'] as $x) {
                $v = $x['StationUID'];
                $z = $v === $u ? null : ($out ? transferWalk($m, $u, $v, true) : transferWalk($m, $v, $u, true));
                if ($z !== null) {
                    $at[$v] = min($at[$v] ?? PHP_INT_MAX, $w + (int) round($z['Minutes'] * 60));
                }
            }
        }
    }
    foreach ($at as $u => $w) {
        foreach (is_int($u) ? [] : array_intersect_key($walks($u), $targets) as $v => $x) {
            $at[$v] = min($at[$v] ?? PHP_INT_MAX, $w + $x);
        }
    }
    // 直接開到客運站牌附近的公車：[樣式 => 第幾站以前上車（$out＝false：以後下車）才有用]
    $near = $tail = [];
    foreach ($targets as $p => $_) {
        $near += appBusNetNear($net, $net->lat[$p], $net->lon[$p], (int) APP_NET_WALK_BUS);
    }
    foreach ($near as $p => $_) {
        foreach (appBusNetStops($net, $p) as $x) {
            list($pt, $i) = [$x >> 10, $x & 1023];
            if (appBusNetLimit($net, $pt, $i) !== ($out ? 1 : 2)) {
                $tail[$pt] = $out ? max($tail[$pt] ?? 0, $i) : min($tail[$pt] ?? PHP_INT_MAX, $i);
            }
        }
    }

    // 往外找時 $far 是「到這裡最快幾秒」，從終點往回找時是「從這裡到終點最快幾秒」，做法一樣，只是站序倒著看
    $ready = [];                    // [第幾輪][地點] => [秒, 前一段的另一頭｜null, 走幾秒]：可以在這裡搭車
    $done = [];                     // [第幾輪][地點] => [秒, 這一段的另一頭]：搭車到了這裡
    $first = $far = $mark = [];
    foreach ($at as $u => $w) {
        if ($in($u) && (is_int($u) || $rail !== null)) {
            $ready[0][$u] = [$w, null, $w];
            $first[$u] = $mark[$u] = $w;
        }
    }
    $rides = $o['rides'] ?? max(0, (int) APP_COACH_ACCESS_RIDES);
    for ($k = 1; $k <= $rides && $mark; $k++) {
        appTick($until);
        $new = $line = $bus = [];
        $reach = function ($u, $t, $b) use (&$done, &$far, &$new, $k) {
            if ($t < ($far[$u] ?? PHP_INT_MAX)) {
                $far[$u] = $t;
                $done[$k][$u] = [$t, $b];
                $new[$u] = true;
            }
        };
        foreach ($mark as $u => $_) {
            foreach (is_int($u) ? [] : ($rail['at'][$u] ?? []) as list($x, $i)) {
                $line[$x] = $out ? min($line[$x] ?? PHP_INT_MAX, $i) : max($line[$x] ?? -1, $i);
            }
            foreach (is_int($u) ? appBusNetStops($net, $u) : [] as $x) {
                list($pt, $i) = [$x >> 10, $x & 1023];
                if (!isset($o['skip'][$pt]) && ($k === 1 || isset($tail[$pt]) && ($out ? $i < $tail[$pt] : $i > $tail[$pt]))) {
                    $bus[$pt] = $out ? min($bus[$pt] ?? PHP_INT_MAX, $i) : max($bus[$pt] ?? -1, $i);
                }
            }
        }
        foreach ($line as $x => $i) {
            $l = $rail['lines'][$x];
            if (strncmp($l['st'][0], 'THSR-', 5) === 0) {
                continue;
            }
            $p = $l['od'] === null ? null : $d['patterns'][$l['od']];
            $base = $on = null;
            for ($n = count($l['st']); $out ? $i < $n : $i >= 0; $i += $out ? 1 : -1) {
                $u = $l['st'][$i];
                if (!$in($u)) {
                    $on = null;     // 開出這幾個生活圈就不算，不從外面繞回來
                    continue;
                }
                if ($on !== null) {
                    list($a, $b) = $out ? [$on, $i] : [$i, $on];
                    $reach($u, $mark[$l['st'][$on]] + ($p === null ? $l['arr'][$b] - $l['dep'][$a] : transferPatternTravel($d, $p, $a, $b)[0]), $l['st'][$on]);
                }
                $z = !isset($mark[$u]) ? null : ($out ? $mark[$u] - $l['dep'][$i] : $mark[$u] + $l['arr'][$i]);
                if ($z !== null && ($on === null || $z < $base)) {
                    list($base, $on) = [$z, $i];
                }
            }
        }
        $z = 0;
        foreach ($bus as $pt => $i) {
            if (++$z % 200 === 0) {
                appTick($until);
            }
            list($stop, $sec, $n) = appBusNetPattern($net, $pt);
            $base = $on = null;
            for (; $out ? $i < $n : $i >= 0; $i += $out ? 1 : -1) {
                $u = ($stop[$i] >> 2) - 1;
                if ($u < 0 || !$in($u)) {
                    continue;
                }
                $lim = $stop[$i] & 3;
                if ($on !== null && $lim !== ($out ? 1 : 2)) {
                    $reach($u, $base + ($out ? $sec[$i] : -$sec[$i]), $on);
                }
                if (isset($mark[$u]) && $lim !== ($out ? 2 : 1)) {
                    $b = $out ? $mark[$u] - $sec[$i] : $mark[$u] + $sec[$i];
                    if (($on === null || $b < $base) && ($clock === null || appTripNetOpen($net, $pt, $clock[0], $clock[1] + $b))) {
                        list($base, $on) = [$b, $u];
                    }
                }
            }
        }
        $mark = [];
        foreach ($new as $u => $_) {
            foreach ($walks($u) as $v => $w) {
                $t = $done[$k][$u][0] + $w + $wait;
                if ($t < ($first[$v] ?? PHP_INT_MAX) && $in($v)) {
                    $first[$v] = $mark[$v] = $t;
                    $ready[$k][$v] = [$t, $u, $w];
                }
            }
        }
    }
    $res = [];
    foreach ($targets as $p => $_) {
        foreach ($ready as $k => $l) {
            if (!isset($l[$p])) {
                continue;
            }
            list($t, $u, $walk) = $l[$p];
            $legs = [];
            for ($n = $k; $n >= 1; $n--) {
                $on = $done[$n][$u][1];
                $x = $ready[$n - 1][$on];
                $legs[] = $out ? [$on, $u, $x[2]] : [$u, $on, $x[2]];
                $u = $x[1];
            }
            $res[$p][$k] = ['sec' => $t, 'legs' => $out ? array_reverse($legs) : $legs, 'walk' => $walk];
        }
    }
    return $res;
}

/** 客運站清單（transfer_regions.json 的 FreewayHubs：和 TraHubs 一樣由人決定）涵蓋的站牌地點：[地點 => true] */
function appCoachHubs($net)
{
    static $hubs = null;
    if ($hubs === null) {
        $j = json_decode((string) @file_get_contents(TRANSFER_DATA_DIR . '/transfer_regions.json'), true);
        $hubs = [];
        foreach ($j['FreewayHubs'] ?? [] as $h) {
            $hubs += appBusNetNear($net, (int) round($h['Lat'] * 1e5), (int) round($h['Lon'] * 1e5), (int) ($h['Meters'] ?? APP_COACH_CLUSTER));
        }
        $hubs = array_map(function () { return true; }, $hubs);
    }
    return $hubs;
}

/**
 * 第 3 步：每條路線（RouteUID）最好的幾組上下車站，路線由快到慢。比的是整趟估計（接過去＋客運＋下車後），每次轉乘多算 Trunk.TransferMinutes 分（和 trunk.php 相同），
 * 上車站、下車站在客運站清單上的各少算 APP_COACH_HUB_MINUTES 分（錯過一班還有別條）；'total' 是沒有加減的分鐘。
 * $o：max（全程最多轉乘幾次｜null）、open（函式（樣式, 第幾站, 從起點過去幾秒）→ 那時候有沒有車）、hubs（appCoachHubs）
 * → [路線 => ['route', 'score', 'total', 'ride', 'rides'（一共搭幾班）, 'pair' => [樣式, 上車第幾站, 下車第幾站], 'pairs' => [同上, …]]]
 */
function appCoachRank(array $links, array $acc, array $egr, array $o = [])
{
    $fee = appTrunkConfig()['TransferMinutes'];
    $hubs = $o['hubs'] ?? [];
    $max = $o['max'] ?? PHP_INT_MAX;
    $by = [];
    foreach ($links as $pt => $p) {
        foreach ($p['on'] as $i) {
            foreach ($acc[$p['place'][$i]] ?? [] as $ka => $x) {
                if (isset($o['open']) && !$o['open']($p, $i, $x['sec'])) {
                    continue;
                }
                foreach ($p['off'] as $j) {
                    foreach ($j > $i ? ($egr[$p['place'][$j]] ?? []) : [] as $kb => $y) {
                        if ($ka + $kb > $max) {
                            continue;
                        }
                        $min = appCoachMinutes($p, $i, $j);
                        $total = $x['sec'] / 60 + $min + $y['sec'] / 60;
                        $by[$p['route']][] = ['score' => $total + $fee * ($ka + $kb) - (int) APP_COACH_HUB_MINUTES * ((int) isset($hubs[$p['place'][$i]]) + (int) isset($hubs[$p['place'][$j]])),
                                              'total' => $total, 'ride' => $min, 'rides' => $ka + $kb + 1, 'pair' => [$pt, $i, $j]];
                    }
                }
            }
        }
    }
    $sort = function ($x, $y) { return $x['score'] <=> $y['score']; };
    $out = [];
    foreach ($by as $route => $l) {
        usort($l, $sort);
        $pairs = [];
        foreach ($l as $x) {
            $p = $links[$x['pair'][0]];
            $k = $p['place'][$x['pair'][1]] . '-' . $p['place'][$x['pair'][2]];
            if (!isset($pairs[$k]) && count($pairs) < APP_COACH_PAIRS) {
                $pairs[$k] = $x['pair'];
            }
        }
        $out[$route] = ['route' => $route, 'pairs' => array_values($pairs)] + $l[0];
    }
    uasort($out, $sort);
    return $out;
}

/** 第 4 步：選定的路線 $row（appCoachRank 的一筆）和兩頭的走法 → appTripNetMatch 要的路段。$c 的客運那一段只留這條路線 */
function appCoachFound($c, array $links, array $row, array $acc, array $egr)
{
    $f = ['legs' => [], 'walks' => [], 'from' => [], 'to' => [], 'left' => [[], []]];
    foreach ($row['pairs'] as list($pt, $i, $j)) {
        list($a, $b) = [$links[$pt]['place'][$i], $links[$pt]['place'][$j]];
        $c->bus[$a . '-' . $b] = array_values(array_filter(appTripNetBuses($c, $a, $b), function ($x) use ($c, $row) { return explode('|', $c->net->keys[$x >> 20])[3] === $row['route']; }));
        $f['legs'][$a][$b] = true;
        foreach ($acc[$a] as $x) {
            $prev = null;
            foreach (array_merge($x['legs'], [[$a, null, $x['walk']]]) as list($p, $q, $w)) {
                if ($prev === null) {
                    $f['from'][$p] = min($f['from'][$p] ?? PHP_INT_MAX, $w);
                } else {
                    $f['walks'][$prev][$p] = $w;
                }
                if ($q !== null) {
                    $f['legs'][$p][$q] = true;
                }
                $prev = $q;
            }
        }
        foreach ($egr[$b] as $y) {
            list($prev, $w) = [$b, $y['walk']];
            foreach ($y['legs'] as list($p, $q, $after)) {
                $f['walks'][$prev][$p] = $w;
                $f['legs'][$p][$q] = true;
                list($prev, $w) = [$q, $after];
            }
            $f['to'][$prev] = min($f['to'][$prev] ?? PHP_INT_MAX, $w);
        }
    }
    return $f;
}

/** 起點、終點（appTripNetEnd）在哪個生活圈：[起點的, 終點的]；不是「不同又不相鄰」時回 null */
function appCoachSides($net, array $ends)
{
    $R = appRegions();
    $rg = [];
    foreach ($ends as $i => $e) {
        asort($e['at']);
        $rg[$i] = null;
        foreach ($e['at'] as $u => $_) {
            $rg[$i] = $rg[$i] ?? (is_int($u) ? appCoachRegion($net, $u) : ($R['of'][$u] ?? null));
        }
    }
    return $rg[0] === null || $rg[1] === null || $rg[0] === $rg[1] || isset($R['adj'][$rg[0]][$rg[1]]) ? null : $rg;
}

/**
 * 旅程的國道客運幹線 → ['plans' => [方案（appTripsJoin 的格式，多 Trunk）, …]（依幹線的名次；查一段時間時一條幹線有好幾班）, 'trunks' => 可以選的幹線]。
 * $from、$to、$at、$q、$env 同 appTripsNet；$route：指定用哪一條當幹線（RouteUID）；$ways：最多幾條幹線；$later：查的時刻附近都沒有車時，也找晚一點才有車的
 */
function appCoachPlans(array $from, array $to, array $at, array $q, array $env, $ways, $route = null, $later = false)
{
    $none = ['plans' => [], 'trunks' => []];
    if ($from['pos'] === null || $to['pos'] === null) {
        return $none;
    }
    $net = appBusNet();
    $ends = [appTripNetEnd($net, $from), appTripNetEnd($net, $to)];
    $rg = appCoachSides($net, $ends);
    if ($rg === null) {
        return $none;
    }
    $R = appRegions();
    $back = $at['by'] === 'arr';
    $window = isset($at['end']);
    $day = isset($at['day']);
    $until = $env['until'];
    $axis = (int) floor(($at['minute'] - APP_SERVICE_DAY_START) / 1440);
    $week = (int) $env['day']->format('w');
    $rail = null;
    $rank = [];
    // 沒有直達的（或接不到）才連相鄰的生活圈一起找；以抵達為準時不知道幾點出發、查首末班時等再久都算，不看那時候有沒有車
    $clock = $back || $day ? null : [$week, $at['minute'] * 60];
    $tries = array_slice([[[], $clock], [$R['adj'], $clock]], 0, (int) APP_COACH_ADJACENT ? 2 : 1);
    if ($later && $clock !== null) {
        $tries = array_merge($tries, array_map(function ($x) { return [$x[0], null]; }, $tries));
    }
    foreach ($tries as list($adj, $clock)) {
        list($a, $b) = [[$rg[0] => true] + ($adj[$rg[0]] ?? []), [$rg[1] => true] + ($adj[$rg[1]] ?? [])];
        // 兩頭都相鄰的生活圈（台北、新竹之間的桃園）只算起點那一頭，不然會找到根本沒跨過去的
        $every = appCoachLinks($net, $a, array_diff_key($b, $a));
        $links = appCoachRunning($net, $every);
        if (!$links) {
            continue;
        }
        if ($rail === null) {
            $d = &appRouterData((($week + $axis) % 7 + 7) % 7);
            $rail = $q['rail'] ? appTripNetRail($d, $q['extra']) : false;
        }
        $place = ['on' => [], 'off' => []];
        foreach ($links as $p) {
            foreach ($place as $k => $_) {
                $place[$k] += array_fill_keys(array_map(function ($i) use ($p) { return $p['place'][$i]; }, $p[$k]), true);
            }
        }
        // 走得到的客運站牌直接走過去，不限起訖的站牌範圍
        $at2 = array_column($ends, 'at');
        foreach (['on', 'off'] as $i => $k) {
            foreach (array_intersect_key(appBusNetNear($net, $ends[$i]['pos'][0], $ends[$i]['pos'][1], (int) APP_PLAN_WALK_MAX), $place[$k]) as $p => $m) {
                $at2[$i][$p] = min($at2[$i][$p] ?? PHP_INT_MAX, appTripNetWalk($m));
            }
        }
        $o = ['until' => $until, 'skip' => $every + ($day ? appTripNetUnknown($net, $week) : []), 'clock' => $window ? null : $clock, 'rides' => min(max(0, (int) APP_COACH_ACCESS_RIDES), $q['max_transfers'] ?? PHP_INT_MAX)];
        $acc = appCoachReach($d, $rail ?: null, $net, $at2[0], $a, true, $place['on'], $o);
        $egr = $acc ? appCoachReach($d, $rail ?: null, $net, $at2[1], array_diff_key($b, $a), false, $place['off'], $o) : [];
        if (!$acc || !$egr) {
            continue;
        }
        $more = $window ? $at['end'] - $at['minute'] : 0;
        $rank = appCoachRank($links, $acc, $egr, ['hubs' => appCoachHubs($net), 'max' => $q['max_transfers'],
            'open' => $clock === null ? null : function ($p, $i, $sec) use ($net, $clock, $more) { return appTripNetOpen($net, $p['pt'], $clock[0], $clock[1] + $sec - $p['sec'][$i], false, APP_NET_AHEAD + $more); }]);
        if ($rank) {
            break;
        }
    }
    if (!$rank) {
        return $none;
    }
    // 比最快的慢很多的（要繞到別的縣市再接回來）不當選項；指定的那一條照查
    $slow = reset($rank)['total'] * (1 + max(0, (int) APP_COACH_SLOWER_PERCENT) / 100);
    $top = array_slice(array_filter($rank, function ($r) use ($slow) { return $r['total'] <= $slow; }), 0, max(1, (int) APP_COACH_ROUTES), true);
    // 查首末班：估計比較慢的可能開得比較晚，對時刻時每一條都看
    $pick = $route === null ? ($day ? array_filter($rank, function ($r) use ($slow) { return $r['total'] <= $slow; }) : $top) : array_intersect_key($rank, [$route => true]);
    appTick($until);
    $fee = appTrunkConfig()['TransferMinutes'] * 60;
    $list = [];
    foreach ($window ? [$at['minute'], intdiv($at['minute'] + $at['end'], 2)] : [$at['minute']] as $t) {
        foreach ($pick as $uid => $row) {
            $c = appTripNetClock($rail ? $rail['ban'] : [], $net, $env['day'], $axis, $until, $day);
            $hits = appTripNetMatch($d, $c, appCoachFound($c, $links, $row, $acc, $egr), $t * 60, $back, 2 * max(0, (int) APP_COACH_ACCESS_RIDES) + 1);
            $hits = array_filter($hits, function ($j) use ($q, $d) {
                return count($j['legs']) - 1 <= ($q['max_transfers'] ?? PHP_INT_MAX) && !appTripNetReturns($j, $d['m']['groupOf']);
            });
            // 早到（晚出發）又少轉的一種
            usort($hits, function ($x, $y) use ($back, $fee) {
                $cost = function ($j) use ($back, $fee) { return ($back ? -$j['dep'] : $j['arr']) + $fee * count($j['legs']); };
                return $cost($x) <=> $cost($y);
            });
            if ($hits && !isset($list[$uid])) {
                $j = appTripNetTighten($d, $c, $hits[0], $back);
                $list[$uid] = $j + ['code' => appTripNetRoute($c, $j, [$from, $to])];
            }
        }
    }
    unset($rail, $c, $acc, $egr);
    appBusRunSubs([], true);
    $d['depCache'] = $d['stationDep'] = [];
    gc_mem_caches();
    uasort($list, function ($x, $y) use ($back, $window) { return $window ? $x['arr'] - $x['dep'] <=> $y['arr'] - $y['dep'] : ($back ? $y['dep'] <=> $x['dep'] : $x['arr'] <=> $y['arr']); });
    $plans = [];
    $n = 0;
    foreach ($list as $uid => $j) {
        if ($n >= $ways) {
            break;
        }
        appTick($until);
        $t = $back ? (int) floor($j['arr'] / 60) : (int) ceil($j['dep'] / 60);
        $edge = $back ? end($j['legs']) : $j['legs'][0];
        $t += empty($edge['held']) ? 0 : ($back ? 1 : -1) * max(0, (int) APP_PLAN_BUS_WAIT);
        try {
            $parts = appTripsFixedParts(appRouteParse($j['code']), $env);
        } catch (InvalidArgumentException $e) {
            continue;
        }
        // 查一段時間：接駁的公車多時，同一班客運會有好幾種出發時刻，只留花的時間最少的
        $hits = $window ? appCoachRuns(appTripsFixedRuns($parts, $from, $to, $at, ['limit' => 4 * max(1, (int) APP_TRIPS_BUS_RUNS)] + $q, $env), (string) $uid)
                        : array_filter([appTripsFixedAt($parts, $t, $back, $from, $to, $q, ['span' => ($j['arr'] - $j['dep']) / 60 + 60] + $env)]);
        foreach ($hits as $x) {
            $plans[] = $x + ['Trunk' => ['Mode' => 'coach', 'RouteUID' => (string) $uid]];
        }
        $n += $hits ? 1 : 0;
    }
    return ['plans' => $plans, 'trunks' => appCoachTrunks($net, $links, $top + $pick)];
}

/** 一條幹線在一段時間裡的班次（$plans）：同一班客運留花的時間最少的，最多 APP_TRIPS_BUS_RUNS 班 */
function appCoachRuns(array $plans, $route)
{
    $out = [];
    foreach ($plans as $j) {
        $k = '';
        foreach ($j['Legs'] as $l) {
            $k .= ($l['RouteUID'] ?? '') === $route ? $l['DepartureMinute'] : '';
        }
        if (!isset($out[$k]) || $j['TravelMinutes'] < $out[$k]['TravelMinutes']) {
            $out[$k] = $j;
        }
    }
    return array_slice(array_values($out), 0, max(1, (int) APP_TRIPS_BUS_RUNS));
}

/** 可以選的幹線，照名次：['RouteUID', 'RouteName', 'From', 'To'（最好的一組上下車站）, 'RideMinutes', 'EstMinutes'（整趟，不含等車）, 'Transfers', 'Source'（車程照 timetable｜estimate）] */
function appCoachTrunks($net, array $links, array $rank)
{
    $db = appBusDb();
    $name = array_column($db->allIn('SELECT route_uid, name_zh, name_en FROM route WHERE route_uid IN ({in})', array_map('strval', array_keys($rank))), null, 'route_uid');
    $stop = function (array $p, $i) use ($db) {
        $r = $db->row('SELECT t.stop_uid, t.name_zh, t.name_en FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid WHERE q.subroute_uid = ? AND q.direction = ? AND q.variant = ? ORDER BY q.seq LIMIT 1 OFFSET ' . (int) $i, [$p['sub'], $p['dir'], $p['var']]);
        return ['StationUID' => 'STOP-' . $r['stop_uid'], 'StationName' => appBusName($r['name_zh'], $r['name_en'])];
    };
    $out = [];
    foreach ($rank as $uid => $r) {
        $p = $links[$r['pair'][0]];
        $out[] = ['RouteUID' => (string) $uid, 'RouteName' => appBusName($name[$uid]['name_zh'] ?? '', $name[$uid]['name_en'] ?? null), 'From' => $stop($p, $r['pair'][1]), 'To' => $stop($p, $r['pair'][2]),
                  'RideMinutes' => (int) round($r['ride']), 'EstMinutes' => (int) round($r['total']), 'Transfers' => $r['rides'] - 1, 'Source' => $p['timed'] ? 'timetable' : 'estimate'];
    }
    return $out;
}

/**
 * 接到旅程（appTripsCompute）：原來的方案 $list 已經查好，另外找國道客運幹線 → 同 appCoachPlans，找不到是空的。
 * 沒查成時（逾時、記憶體不夠、資料正在重建）：已經有方案就照列，記在 $env['failed']，回應的 Incomplete 會有 bus；一個方案都沒有時和整個查詢沒查成一樣處理，不當成沒有車。
 * 不搭國道客運（$q['no_coach']）時不找。$q['trunk']：'coach' 每一條幹線都列（切換用）、'none' 不找、''（沒給）照 APP_COACH_LIST 只列一種，而且要有好處（appCoachWorth）；$q['trunk_route'] 指定幹線
 */
function appCoachTrips(array $from, array $to, array $at, array $q, array $env, array $list)
{
    $all = ($q['trunk'] ?? '') === 'coach';
    if (!$q['bus'] || !empty($q['no_coach']) || !$all && (($q['trunk'] ?? '') === 'none' || !(int) APP_COACH_LIST)) {
        return ['plans' => [], 'trunks' => []];
    }
    $back = $at['by'] === 'arr';
    $window = isset($at['end']);
    $took = function ($j) use ($at, $back, $window) { return $window ? $j['TravelMinutes'] : ($back ? $at['minute'] - $j['DepartureMinute'] : $j['ArrivalMinute'] - $at['minute']); };
    $find = function () use ($from, $to, $at, $q, $env, $all, $list) {
        appBusNet();
        return appCoachPlans($from, $to, $at, $q, ['until' => min($env['until'], microtime(true) + (int) APP_NET_SECONDS)] + $env, $all ? max(1, (int) APP_COACH_ROUTES) : APP_COACH_TRIES, $q['trunk_route'] ?? null, $all || !$list);
    };
    try {
        try {
            $r = $find();
        } catch (AppBusNetStale $e) {
            appBusRunSubs([], true);
            appBusNet(true);
            $r = $find();
        }
    } catch (Throwable $e) {
        error_log('[app_trip/trips] 國道客運幹線：' . $e->getMessage());
        // 沒有指定國道客運的首末班（dayStop）後面還有別的找法，先不停
        if (($e instanceof AppTimeout || $e instanceof AppMemoryLow) && !$list && ($all || !isset($env['dayStop']))) {
            throw $e;
        }
        isset($env['dayStop']) && $env['dayStop'][] = 'coach';
        $env['failed'][] = ['bus', $e];
        return ['plans' => [], 'trunks' => []];
    }
    if (!$all && $r['plans']) {
        // 只和真的會列出來的比：$list 還沒挑過，裡面有最後不會列的（繞很遠但便宜的）
        $list = $list ? appTripsDrop($list, $back, $window, !($from['station'] && $to['station']) && $q['rail'] && $q['bus']) : [];
        $good = array_values(array_filter($r['plans'], function ($j) use ($list, $took) { return appCoachWorth($j, $list, $took); }));
        // 有好處的第一條路線（查一段時間時是它的每一班）
        $r['plans'] = array_values(array_filter($good, function ($j) use ($good) { return $j['Trunk']['RouteUID'] === $good[0]['Trunk']['RouteUID']; }));
    }
    return $r;
}

/** 國道客運幹線的方案 $j 要不要和原來的方案 $list 一起列（Melix 2026-12-29）：沒有別的方案、比全部都早到，或比全部都便宜（不能慢太多，和 appTripsDrop 同一條線）。原來的方案有一段查不到票價時，用查得到的那幾段比：光那幾段就比較貴，才算比它便宜。$took：方案 → 花幾分鐘 */
function appCoachWorth(array $j, array $list, callable $took)
{
    if (!$list || $took($j) < min(array_map($took, $list))) {
        return true;
    }
    $known = function ($x) {
        return !empty($x['Fare']['Complete']) ? $x['Fare']['Total'] : array_sum(array_map(function ($s) {
            return is_array($s['Price'] ?? null) ? min($s['Price']) : max(0, (int) ($s['Price'] ?? 0));
        }, $x['Fare']['Segments'] ?? []));
    };
    return !empty($j['Fare']['Complete']) && $j['Fare']['Total'] < min(array_map($known, $list)) && $j['TravelMinutes'] <= min(array_column($list, 'TravelMinutes')) * 2 + 60;
}
