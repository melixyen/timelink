<?php
/**
 * 生活圈內的多元性保底（Melix 2026-12 設計，設定在 transfer/data/transfer_regions.json 的 LocalDiversity）。
 * 起訖站都在 Regions 列的同一個生活圈（目前臺北生活圈：北北基）、起訖站的公司不同、而且都不是 SkipOperators（臺北捷運）時，
 * journeys（研究模式、旅客模式 search_time）另外保證列出（同一間公司，例如汐止→樹林都是臺鐵，不套用）：
 *
 *   1. 最短距離：生活圈內路網（不搭高鐵）上移動距離最短的路線（站距加總；步行轉乘依步行分鐘 × transfer_seed.json
 *      WalkEstimate.MetersPerMinute 換算距離；同距離取轉乘少），找路的路由清單（依綜合指數排序取前幾條）沒有它時補進去，
 *      列它最早到（抵達時刻模式：最晚出發）的一班。
 *   2. 轉乘樞紐的多元性：從路由清單裡挑在 Hub（臺北車站轉乘群組）下車換車的路線一到 HubMaxRoutes 條：
 *        - 依估計分鐘（EstimatedMinutes）由快到慢；第一條比路由清單最快的估計慢 HubSlowerPercent% 以上就整個不加（都太慢）
 *        - 之後的只加估計分鐘在第一條的 HubSpreadPercent% 內、而且除了第一段（起點那一段）與最後一段（往終點那一段）以外
 *          經過的路線和已經選的完全不同的
 *        - 可以接著搭臺鐵，但整條路線不能離開這個生活圈；搭 HubExcludeSystems 列的系統的不算（高鐵：不在臺北轉高鐵）
 *   保底的班次帶 LocalPick（ShortestDistance／Hub），一定列出（不受 limit 截掉）。指定路由（routes）、經由（via）時不套用
 */

/** LocalDiversity 設定（缺鍵丟錯誤：數值放設定檔、程式不寫預設值） */
function appLocalDivConfig()
{
    static $c = null;
    if ($c === null) {
        $j = json_decode((string) @file_get_contents(TRANSFER_DATA_DIR . '/transfer_regions.json'), true);
        $c = appConfigRequire((array) ($j['LocalDiversity'] ?? []), ['Enabled', 'Regions', 'SkipOperators', 'Hub', 'HubExcludeSystems',
            'HubSlowerPercent', 'HubSpreadPercent', 'HubMaxRoutes'], 'transfer_regions.json 的 LocalDiversity');
    }
    return $c;
}

/** 要套用時回生活圈代碼：起訖站都在 LocalDiversity 的同一個生活圈、公司不同、都不是 SkipOperators；否則 null */
function appLocalDivRegion($from, $to)
{
    $c = appLocalDivConfig();
    $r = appRegionOf($from);
    if (empty($c['Enabled']) || $r === null || $r !== appRegionOf($to) || !in_array($r, $c['Regions'], true)) {
        return null;
    }
    $opOf = function ($u) { return appSystemOperator(strtok($u, '-'))['Operator']; };
    if ($opOf($from) === $opOf($to) || in_array($opOf($from), $c['SkipOperators'], true) || in_array($opOf($to), $c['SkipOperators'], true)) {
        return null;
    }
    return $r;
}

/**
 * 生活圈內路網（不含高鐵）：相鄰兩站（appModel 的 lineStations，站距 transferRideDistance）、步行轉乘（步行分鐘 × MetersPerMinute）。
 * 臺鐵各線共用站碼，合成 TRA 一條（路由代碼的系統直達段）；臺北-環島（TRA-1001）是資料上的別名站，不用。回傳 站 => [鄰站 => [km, 路線]]
 */
function appLocalDivGraph(array $m, $region)
{
    static $g = [];
    if (isset($g[$region])) {
        return $g[$region];
    }
    $in = function ($u) use ($region) { return $u !== 'TRA-1001' && appRegionOf($u) === $region; };
    $adj = [];
    foreach ($m['lineStations'] as $line => $seq) {
        $sys = strtok($line, '-');
        if ($sys === 'THSR') {
            continue;
        }
        $seq = array_values(array_filter($seq, function ($u) { return $u !== 'TRA-1001'; }));
        for ($i = 0; $i + 1 < count($seq); $i++) {
            list($a, $b) = [$seq[$i], $seq[$i + 1]];
            if (!$in($a) || !$in($b)) {
                continue;
            }
            $km = transferRideDistance($sys, [$a, $b])[0];
            if ($km === null) {
                continue;
            }
            $lab = $sys === 'TRA' ? 'TRA' : $line;
            foreach ([[$a, $b], [$b, $a]] as list($x, $y)) {
                if (!isset($adj[$x][$y]) || $adj[$x][$y][0] > $km) {
                    $adj[$x][$y] = [$km, $lab];
                }
            }
        }
    }
    $mpm = transferSeedSettings()['WalkEstimate']['MetersPerMinute'];
    foreach ($m['walk'] as $k => $w) {
        list($a, $b) = explode('>', $k);
        if ($in($a) && $in($b) && strpos($a, 'THSR-') !== 0 && strpos($b, 'THSR-') !== 0 && !isset($adj[$a][$b])) {
            $adj[$a][$b] = [$w['Minutes'] * $mpm / 1000, 'walk'];
        }
    }
    return $g[$region] = $adj;
}

/**
 * 生活圈內最短距離路線的路由代碼（Dijkstra：距離 → 轉乘次數；不連續步行）；到不了回 null。
 * 代碼格式同 appRouteFormat：臺鐵「站.TRA.站」、其他「站.路線.站」、步行「站.walk.站」
 */
function appLocalDivShortest(array $m, $from, $to, $region)
{
    $adj = appLocalDivGraph($m, $region);
    if (!isset($adj[$from]) || !isset($adj[$to])) {
        return null;
    }
    // 狀態：站|上一段是不是步行；成本 [km, 轉乘]（同一條路線連續搭不算轉乘）
    $key = function ($u, $w, $line) { return $u . '|' . ($w ? 1 : 0) . '|' . $line; };
    $s0 = $key($from, false, '');
    $dist = [$s0 => [0.0, 0]];
    $prev = [];
    $node = [$s0 => [$from, false, '']];
    $pq = new SplPriorityQueue();
    $pq->setExtractFlags(SplPriorityQueue::EXTR_DATA);
    $pq->insert($s0, [0, 0]);
    $done = [];
    $goal = null;
    while (!$pq->isEmpty()) {
        $s = $pq->extract();
        if (isset($done[$s])) {
            continue;
        }
        $done[$s] = true;
        list($u, $lastWalk, $line) = $node[$s];
        if ($u === $to) {
            $goal = $s;
            break;
        }
        foreach ($adj[$u] as $v => list($km, $lab)) {
            $isWalk = $lab === 'walk';
            if ($isWalk && $lastWalk) {
                continue;
            }
            $tr = $dist[$s][1] + (!$isWalk && $line !== '' && $line !== $lab ? 1 : 0);
            $t = $key($v, $isWalk, $isWalk ? '' : $lab);
            $c = [round($dist[$s][0] + $km, 3), $tr];
            if (!isset($dist[$t]) || $c < $dist[$t]) {
                $dist[$t] = $c;
                $prev[$t] = [$s, $lab];
                $node[$t] = [$v, $isWalk, $isWalk ? '' : $lab];
                $pq->insert($t, [-$c[0], -$c[1]]);
            }
        }
    }
    if ($goal === null) {
        return null;
    }
    // 倒回去組路由代碼：連續同一條路線合成一段
    $steps = [];
    for ($s = $goal; isset($prev[$s]); $s = $prev[$s][0]) {
        $steps[] = [$node[$prev[$s][0]][0], $node[$s][0], $prev[$s][1]];
    }
    $steps = array_reverse($steps);
    $segs = [];
    foreach ($steps as list($a, $b, $lab)) {
        $n = count($segs);
        if ($n && $lab !== 'walk' && $segs[$n - 1][2] === $lab) {
            $segs[$n - 1][1] = $b;
        } else {
            $segs[] = [$a, $b, $lab];
        }
    }
    $code = $segs[0][0];
    foreach ($segs as list($a, $b, $lab)) {
        $code .= '.' . $lab . '.' . $b;
    }
    return $code;
}

/** 路由經過的站（搭乘段與步行段的上下車站，系統直達段含沿途各站） */
function appLocalDivStations(array $m, array $legs)
{
    $st = [];
    foreach ($legs as $l) {
        $st[$l['From']] = true;
        $st[$l['To']] = true;
        if ($l['Type'] === 'ride') {
            foreach (appLegPath($l) as $pl) {
                foreach (appRideStations($m, $pl) ?? [] as $u) {
                    $st[$u] = true;
                }
            }
        }
    }
    return array_keys($st);
}

/**
 * 轉乘樞紐的多元性：$routes（找路的路由清單）裡挑在 Hub 下車換車的路線（規則見檔頭）。回傳路由代碼清單（依估計分鐘）
 */
function appLocalDivHub(array $m, $from, $to, $region, array $routes)
{
    $c = appLocalDivConfig();
    $hub = array_flip(array_column($m['groups'][$c['Hub']]['Stations'] ?? [], 'StationUID'));
    $base = null;
    $cands = [];
    foreach ($routes as $r) {
        $est = $r['EstimatedMinutes'] ?? null;
        if ($est === null) {
            continue;
        }
        $base = $base === null ? $est : min($base, $est);
        $legs = $r['legs'];
        $atHub = false;
        $excluded = false;
        $n = count($legs);
        foreach ($legs as $i => $l) {
            // 在樞紐換車：前後都是搭乘段的步行轉乘（起站、終站本身在樞紐時，頭尾的步行不算）
            if ($l['Type'] === 'walk' && $i > 0 && $i < $n - 1 && (isset($hub[$l['From']]) || isset($hub[$l['To']]))) {
                $atHub = true;
            }
            if ($l['Type'] === 'ride' && in_array($l['System'], $c['HubExcludeSystems'], true)) {
                $excluded = true;
            }
        }
        if (!$atHub || $excluded) {
            continue;
        }
        $inRegion = true;
        foreach (appLocalDivStations($m, $legs) as $u) {
            if (appRegionOf($u) !== $region) {
                $inRegion = false;
                break;
            }
        }
        if (!$inRegion) {
            continue;
        }
        // 比較用的路線：去掉第一段與最後一段搭乘段
        $rides = array_values(array_filter($legs, function ($l) { return $l['Type'] === 'ride'; }));
        $mid = array_unique(array_column(array_slice($rides, 1, -1), 'LineUID'));
        $cands[] = [$est, $r['route'], $mid];
    }
    if (!$cands || $base === null) {
        return [];
    }
    usort($cands, function ($a, $b) { return $a[0] <=> $b[0]; });
    $first = $cands[0];
    if ($first[0] > $base * (1 + $c['HubSlowerPercent'] / 100)) {
        return [];
    }
    $out = [$first[1]];
    $used = array_flip($first[2]);
    foreach (array_slice($cands, 1) as list($est, $code, $mid)) {
        if (count($out) >= $c['HubMaxRoutes'] || $est > $first[0] * (1 + $c['HubSpreadPercent'] / 100)) {
            break;
        }
        if (array_intersect_key(array_flip($mid), $used)) {
            continue;
        }
        $out[] = $code;
        $used += array_flip($mid);
    }
    return $out;
}

/**
 * journeys 用：要保底的路由。回傳 [路由代碼 => LocalPick 種類]；$routes（代碼 => 路由）沒有的最短距離路線補進去（解析失敗就不補；
 * 轉乘超過 $maxTransfers 的不補）。不套用時回空陣列
 */
function appLocalDivRoutes(array $m, $from, $to, array &$routes, $maxTransfers = null)
{
    $region = appLocalDivRegion($from, $to);
    if ($region === null) {
        return [];
    }
    $picks = [];
    foreach (appLocalDivHub($m, $from, $to, $region, $routes) as $code) {
        $picks[$code] = 'Hub';
    }
    $code = appLocalDivShortest($m, $from, $to, $region);
    if ($code !== null) {
        if (!isset($routes[$code])) {
            try {
                $r = appRouteValidate(appRouteParse($code), appDb(), $m);
                $code = appRouteFormat($r);
                $rides = count(array_filter($r['Legs'], function ($l) { return $l['Type'] === 'ride'; }));
                if ($maxTransfers !== null && $rides - 1 > $maxTransfers) {
                    $code = null;
                } else {
                    $routes[$code] = $routes[$code] ?? ['route' => $code, 'legs' => $r['Legs']];
                }
            } catch (InvalidArgumentException $e) {
                $code = null;
            }
        }
        if ($code !== null) {
            $picks[$code] = 'ShortestDistance';
        }
    }
    return $picks;
}

/** 每條保底路由在 $all 裡最好的一班（$repCmp：出發時刻模式最早到達、抵達時刻模式最晚出發）。回傳 _sig => [方案, LocalPick 種類] */
function appLocalDivPicks(array $all, array $codes, callable $repCmp)
{
    $best = [];
    foreach ($all as $j) {
        $code = $j['route'] ?? null;
        if ($code !== null && isset($codes[$code]) && (!isset($best[$code]) || $repCmp($j, $best[$code]) < 0)) {
            $best[$code] = $j;
        }
    }
    $out = [];
    foreach ($best as $code => $j) {
        $out[$j['_sig']] = [$j, $codes[$code]];
    }
    return $out;
}
