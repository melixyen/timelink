<?php
/**
 * 公車到了這個方向的最後一站，接著開另一個方向（Melix 2026-12-29 定案）。
 * TDX 把一條路線拆成去程、回程兩份站序，但大多數公車只有一端有調度站，在另一端是載著客人接著開回程的。
 *
 * 做法：同一條子路線（同一個變體）的兩個方向接起來看，在去程上車、回程下車，中間不換車。
 *   - 中途有對面站牌就不用坐到底站再繞回來：上車站到下車站之間，去程的一站和回程的一站同名、或相距 APP_BUS_OD_SAME_NAME_M（100 m）內，
 *     代表可以走到對面搭另一個方向的車，再過去就不接（各方向自己的最後一站不算，那裡本來就是折返點）
 *   - 去程的最後一站離回程的第一站超過 APP_BUS_THRU_METERS 公尺的不接：通勤專車的去回程是不同的路線
 *   - 折返的時間同 busruns.php：APP_BUS_RUN_TURN_MINUTES 分鐘
 *   - 國道客運不接
 * 用在公車起訖（busod.php，直達）和旅程的公車路網（tripnet.php）。
 */

/**
 * $a、$b：兩個方向依站序的站牌列（name_zh、lat、lon）。
 * 回傳 [在 $a 的第幾站上車 => 最遠坐到 $b 的第幾站]（都從 0 起，從最後一站往前排）；不能接續是 []
 */
function appBusThruReach(array $a, array $b)
{
    $m = count($a) - 1;
    $n = count($b) - 1;
    if ($m < 1 || $n < 1 || !(appBusOdDist($a[$m], $b[0]) <= (int) APP_BUS_THRU_METERS)) {
        return [];
    }
    $out = [$m => $n];
    $max = $n;
    for ($i = $m - 1; $i >= 0; $i--) {
        for ($j = 0; $j <= min($max, $n - 1); $j++) {
            if ($a[$i]['name_zh'] === $b[$j]['name_zh'] || appBusOdDist($a[$i], $b[$j]) <= APP_BUS_OD_SAME_NAME_M) {
                $max = $j - 1;
                break;
            }
        }
        if ($max < 0) {
            break;
        }
        $out[$i] = $max;
    }
    return $out;
}

/** 起點、終點的站牌之間不換車、但要坐過底站的走法（格式同 busod.php 的直達）：'子路線|方向|變體' => 方案。$route：只看這條路線 */
function appBusThruDirect(array $O, array $D, $until = null, $route = null)
{
    $db = appBusDb();
    // 只看一條路線：+ 讓資料庫照樣從站牌找起
    $only = $route === null ? '' : ' AND +subroute_uid IN (SELECT subroute_uid FROM subroute WHERE route_uid = ?)';
    $of = function (array $E) use ($db, $only, $route) {
        $r = [];
        foreach (array_chunk(array_keys($E['stops']), 500) as $chunk) {
            foreach ($db->run('SELECT DISTINCT subroute_uid, direction, variant FROM seq WHERE direction IN (0, 1) AND stop_uid IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')' . $only,
                              $route === null ? $chunk : array_merge($chunk, [$route])) as $x) {
                $r[$x['subroute_uid'] . '|' . $x['direction'] . '|' . $x['variant']] = true;
            }
        }
        return $r;
    };
    $to = $of($D);
    $keys = array_filter($to ? array_keys($of($O)) : [], function ($k) use ($to) {
        list($sub, $dir, $var) = explode('|', $k);
        return isset($to[$sub . '|' . (1 - $dir) . '|' . $var]);
    });
    $out = [];
    $info = $keys ? appBusOdSubInfo($keys) : [];
    foreach ($keys as $k) {
        appTick($until);
        list($sub, $dir, $var) = explode('|', $k);
        $rt = $info[$k] ?? null;
        if ($rt === null || (int) $rt['route_type'] === APP_BUS_TYPE_FREEWAY) {
            continue;
        }
        $list = [[], []];
        foreach ($db->run('SELECT q.direction dir, q.seq, t.* FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid WHERE q.subroute_uid = ? AND q.direction IN (0, 1) AND q.variant = ? ORDER BY q.seq', [$sub, $var]) as $r) {
            $list[$r['dir'] == $dir ? 0 : 1][] = $r;
        }
        list($a, $b) = $list;
        $all = array_merge($a, $b);
        $m = count($a);
        // 每一站從起站算起的距離、長段與站數
        $cum = $long = [0];
        for ($i = 1; $i < count($all); $i++) {
            $d = appBusOdDist($all[$i - 1], $all[$i]);
            $d = is_finite($d) ? $d : 0;
            $cum[$i] = $cum[$i - 1] + $d;
            $long[$i] = $long[$i - 1] + appBusOdLong($d);
        }
        $turn = $a[$m - 1]['name_zh'] === $b[0]['name_zh'] ? 1 : 0;   // 底站和回程第一站是同一站，只算一站
        foreach (appBusThruReach($a, $b) as $i => $max) {
            $x = $O['stops'][$a[$i]['stop_uid']] ?? null;
            for ($j = 0; $x !== null && $j <= $max; $j++) {
                $y = $D['stops'][$b[$j]['stop_uid']] ?? null;
                if ($y === null) {
                    continue;
                }
                $z = $m + $j;
                $leg = ['L' => ['sub' => $sub, 'dir' => (int) $dir, 'var' => (int) $var], 'from' => $a[$i]['stop_uid'], 'fromSeq' => (int) $a[$i]['seq'], 'to' => $b[$j]['stop_uid'], 'toSeq' => (int) $b[$j]['seq'],
                        'cum' => $cum[$z] - $cum[$i], 'long' => $long[$z] - $long[$i], 'n' => max(1, $z - $i - $turn), 'route' => $rt, 'turn' => (int) APP_BUS_RUN_TURN_MINUTES];
                $far = appBusOdDist($a[$i], $b[$j]);
                // 繞一大圈回到附近的不列；路由已經指定搭這條時不看
                if ($route === null && $leg['cum'] > max(APP_BUS_OD_DETOUR_MIN_M, APP_BUS_OD_DETOUR * (is_finite($far) ? $far : INF))) {
                    continue;
                }
                $min = appBusOdMinutes($rt, $leg['cum'], $leg['long'], $leg['n'], $a[$i], $b[$j]) + $leg['turn'] + ($x['walk'] + $y['walk']) / APP_BUS_OD_WALK_MPM;
                if (!isset($out[$k]) || $min < $out[$k]['min']) {
                    $out[$k] = ['min' => $min, 'route' => $rt, 'legs' => [$leg], 'walkO' => $x['walk'], 'walkD' => $y['walk'], 'walkX' => 0];
                }
            }
        }
    }
    return $out;
}

/** 坐過底站的一段的票價：資料只有單一方向的，兩個方向整條都是同一個票價（不分段）才算得出來，其他當成沒有資料 */
function appBusThruFare($routeUid, $sub, $var)
{
    $none = ['price' => null, 'status' => 'no_data'];
    $price = [];
    foreach ([0, 1] as $x) {
        $ends = appBusDb()->all('SELECT stop_uid FROM seq WHERE subroute_uid = ? AND direction = ? AND variant = ? ORDER BY seq', [$sub, $x, $var]);
        $r = $ends ? appBusFareLegCalc($routeUid, $sub, $x, $ends[0]['stop_uid'], end($ends)['stop_uid']) : null;
        foreach ($r['calcs'] ?? [[]] as $c) {
            if (($c['FareStatus'] ?? '') !== 'ok' || !(in_array($c['Module'], ['fixed', 'free'], true) || ($c['Module'] === 'section' && ($c['Basis']['Sections'] ?? 0) === 1))) {
                return $none;
            }
        }
        $price[] = $r['price'] ?? null;
    }
    return $price[0] !== null && $price[0] === $price[1] ? ['price' => $price[0], 'status' => 'ok'] : $none;
}
