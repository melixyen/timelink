<?php
/**
 * public_bus_fare：同一子路線兩站間的全票、各子路線的計費方式（DEV_SPEC_BUS_INITIAL 第 8.2、11 節）。
 * 資料表與模組見 bus/busfare.php；計費規則（Melix 定案，2026-12-19）：
 *
 *   section（段次）  段數 × 每段價格（tdx：臺北、新北、金門）或設定的 prices[段數]（config：臺南）。
 *                    緩衝區：在緩衝區上車比照下一段、在緩衝區下車比照前一段，同一個緩衝區內上下車只收一段。
 *                    上車段＝1＋起點在上車站以前（含）的緩衝區數；下車段＝1＋終點在下車站以前（不含）的緩衝區數；段數＝下車段−上車段＋1（至少 1）。
 *                    config 的分段點當成一個緩衝區，設定的緩衝區站名與分段點相連的部分併成同一個緩衝區。
 *                    TDX 沒有緩衝區時：官方說明是「一段票」才算一段，其他（兩段票等）回 null（不推算）
 *   od（起迄）       站序矩陣直接查；對不到再查原樣的起迄（StopID）
 *   stage（計費站）  起迄都是計費站時直接查；不是時上車往前（站序較小）找最近的計費站、下車往後（站序較大）找最近的計費站，找不到回 null
 *   od_raw           StopID 完全相同才有價格
 *   fixed、free、none  設定的價格、0、null
 *
 * 價格：一個價格回整數；同一組起迄有不同全票（例如 "30/35"）回陣列 [30, 35]；-1（不提供售票）與 0 照回；查不到回 null 並附 FareStatus。
 */

const APP_BUS_FARE_STATUS = [
    'ok'                     => '有票價',
    'no_data'                => '沒有票價資料',
    'pair_missing'           => '票價表沒有這組起迄',
    'not_fare_stop'          => '找不到前後的計費站',
    'zone_unmatched'         => '緩衝區的站對不到站序',
    'section_zones_missing'  => '多段票但沒有緩衝區資料',
    'section_points_missing' => '多段票但沒有分段點資料',
    'section_price_missing'  => '設定沒有這個段數的價格',
    'section_zones_overlap'  => '緩衝區互相重疊，無法判斷段數',
    'fare_unverified'        => '官方票價資料未通過驗證（價格格式不對或轉換後對不上原值），不採用',
];

function actionPublicBusFare()
{
    appBusGate();
    appDispatch('public_bus_fare', [
        'pair'  => ['appPublicBusFarePair', '同一子路線兩站間的全票：價格、計費模組、計算依據（段數、緩衝區、使用的計費站）、官方說明原文',
                    ['subroute' => '子路線代碼 SubRouteUID（必填）', 'direction' => '方向 0／1（子路線有兩個方向時必填）',
                     'from' => '上車站牌 StopUID（必填，不能是只可下車的站）', 'to' => '下車站牌 StopUID（必填，站序在上車站之後，不能是只可上車的站）'],
                    txapiUrl('public_bus_fare', 'pair', ['subroute' => 'TPE157462', 'direction' => 1, 'from' => 'TPE15300', 'to' => 'TPE15340'])],
        'from'  => ['appPublicBusFareFrom', '從上車站到同一子路線（同一變體）後面每一站的全票，一次回整條路線（路線頁標各站票價用）',
                    ['subroute' => '子路線代碼 SubRouteUID（必填）', 'direction' => '方向 0／1（子路線有兩個方向時必填）',
                     'from' => '上車站牌 StopUID（必填）', 'variant' => '變體（共同經營時的站序組，見 public_bus_route/detail 的 Variant；不帶時用第一個有上車站的變體）',
                     'seq' => '上車站的站序 StopSequence（環狀路線同一站出現多次時指定是哪一次；不帶時用第一次出現的）'],
                    txapiUrl('public_bus_fare', 'from', ['subroute' => 'TPE157462', 'direction' => 1, 'from' => 'TPE15300'])],
        'route' => ['appPublicBusFareRoute', '路線各子路線的計費方式：模組、參數、緩衝區或分段點、計費站、官方說明原文與依據',
                    ['route' => '路線代碼 RouteUID（必填）'], txapiUrl('public_bus_fare', 'route', ['route' => 'TPE16111'])],
        'zones' => ['appPublicBusFareZones', '路線各子路線（方向）的段次緩衝區站序區間（只回有資料的；路線頁標緩衝區用，不算票價）',
                    ['route' => '路線代碼 RouteUID（必填）'], txapiUrl('public_bus_fare', 'zones', ['route' => 'TPE10142'])],
    ]);
}

/** 同一個 request 內重複用到的查詢結果（public_bus_fare/from 逐站算時，緩衝區、站序矩陣只讀一次） */
function appBusFareMemo($key, callable $fn)
{
    static $memo = [];
    if (!array_key_exists($key, $memo)) {
        $memo[$key] = $fn();
    }
    return $memo[$key];
}

/** 存的價格 → 回傳值：整數、陣列（多個全票）或 null */
function appBusFarePrice($v)
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_int($v) || preg_match('/^-?\d+$/', (string) $v)) {
        return (int) $v;
    }
    $list = array_map('intval', explode('/', (string) $v));
    return count($list) === 1 ? $list[0] : $list;
}

/** 多筆價格合併：全部不同的價格排序；一個回整數，多個回陣列，沒有回 null */
function appBusFareMerge(array $prices)
{
    $all = [];
    foreach ($prices as $p) {
        foreach ($p === null ? [] : (array) $p as $x) {
            $all[] = (int) $x;
        }
    }
    $all = array_values(array_unique($all));
    sort($all);
    return $all ? (count($all) === 1 ? $all[0] : $all) : null;
}

/** 子路線某方向套用的 fare_route 列：tdx 依子路線；config 依路線的例外，沒有時用範圍預設 */
function appBusFareRoutes($scope, $routeUid, $sub)
{
    $db = appBusDb();
    $rows = $db->all('SELECT * FROM fare_route WHERE scope = ? AND subroute_uid = ? ORDER BY operator_id', [$scope, $sub]);
    if (!$rows) {
        $rows = $db->all('SELECT * FROM fare_route WHERE route_uid = ? AND subroute_uid IS NULL', [$routeUid]);
    }
    if (!$rows && !busFareNeedsTdx($scope)) {
        $rows = $db->all('SELECT * FROM fare_route WHERE scope = ? AND route_uid IS NULL', [$scope]);
    }
    return $rows;
}

/** 子路線某方向的變體：variant => ['ops' => [業者…], 'seq' => [[站序, StopUID, 上下車限制, 原值], …]] */
function appBusFareVariants($sub, $dir)
{
    $out = [];
    foreach (appBusDb()->all('SELECT variant, operators FROM subroute WHERE subroute_uid = ? AND direction = ? ORDER BY variant', [$sub, $dir]) as $v) {
        $out[(int) $v['variant']] = ['ops' => array_values(array_filter(explode(',', (string) $v['operators']), 'strlen')), 'seq' => []];
    }
    foreach (appBusSubRouteSeq($sub, $dir) as $k => $list) {
        $vi = (int) explode('|', $k)[1];
        if (isset($out[$vi])) {
            $out[$vi]['seq'] = $list;
        }
    }
    return $out;
}

/** 站序的上下車限制（appBusLimitSql：0 可上下車、1 只可上車、-1 只可下車）：$x 是 [站序, StopUID, 上下車限制, …] */
function appBusCanBoard(array $x)
{
    return (int) ($x[2] ?? 0) !== -1;
}

function appBusCanAlight(array $x)
{
    return (int) ($x[2] ?? 0) !== 1;
}

/**
 * 起迄在站序上的位置：先找同一個變體（同一站出現多次時取距離最短的一組：下車站之前最近的上車點），再找跨變體（共同經營，站序號一致）。
 * 上車點不取只可下車的站位、下車點不取只可上車的站位；同一個變體有這組起迄但都因上下車限制不能搭時回 null，不改用跨變體湊。
 * 回傳 ['from' => [變體, 站序], 'to' => [變體, 站序]] 或 null。$limit＝false 時不看上下車限制（用來分辨找不到的原因）
 */
function appBusFareLocate(array $variants, $from, $to, $limit = true)
{
    $board = [];
    $alight = [];
    foreach ($variants as $vi => $v) {
        $board[$vi] = [];
        $alight[$vi] = [];
        foreach ($v['seq'] as $x) {
            if ($x[1] === $from && (!$limit || appBusCanBoard($x))) {
                $board[$vi][] = $x[0];
            }
            if ($x[1] === $to && (!$limit || appBusCanAlight($x))) {
                $alight[$vi][] = $x[0];
            }
        }
    }
    // 同一站出現多次（環狀路線）時，取下車站之前最近的上車點（坐最短的一段）
    $best = null;
    foreach ($board as $vi => $list) {
        foreach ($list as $a) {
            foreach ($alight[$vi] as $b) {
                if ($b > $a && ($best === null || $b - $a < $best[2])) {
                    $best = [$vi, $a, $b - $a, $b];
                }
            }
        }
        if ($best !== null) {
            return ['from' => [$best[0], $best[1]], 'to' => [$best[0], $best[3]]];
        }
    }
    if ($limit) {
        $any = appBusFareLocate($variants, $from, $to, false);
        if ($any !== null && $any['from'][0] === $any['to'][0]) {
            return null;
        }
    }
    foreach ($board as $va => $la) {
        foreach ($alight as $vb => $lb) {
            foreach ($la as $a) {
                foreach ($lb as $b) {
                    if ($b > $a) {
                        return ['from' => [$va, $a], 'to' => [$vb, $b]];
                    }
                }
            }
        }
    }
    return null;
}

/** appBusFareLegCalc 回 null 時的原因：[參數, 說明] */
function appBusFareLocateReason(array $variants, $from, $to, $dir)
{
    if (appBusFareLocate($variants, $from, $to) !== null) {
        return ['subroute', '離線資料裡沒有這個子路線所屬的路線'];
    }
    if (appBusFareLocate($variants, $from, $to, false) === null) {
        return ['from／to', '兩站要都在這個子路線（方向 ' . $dir . '）上，且下車站在上車站之後'];
    }
    $canBoard = false;
    $canAlight = false;
    foreach ($variants as $v) {
        foreach ($v['seq'] as $x) {
            $canBoard = $canBoard || ($x[1] === $from && appBusCanBoard($x));
            $canAlight = $canAlight || ($x[1] === $to && appBusCanAlight($x));
        }
    }
    if (!$canBoard) {
        return ['from', '上車站在這個子路線只可下車'];
    }
    if (!$canAlight) {
        return ['to', '下車站在這個子路線只可上車'];
    }
    return ['from／to', '這兩站之間受上下車限制，沒有可以搭的一段'];
}

/** 段數：$zones 是 [[起站序, 迄站序], …]（依起站序）；回傳 [段數, 上車段, 下車段] */
/** 緩衝區（[起站序, 迄站序, …]）有互相重疊的：段數會重複算，不計算 */
function appBusFareZonesOverlap(array $zones)
{
    usort($zones, function ($a, $b) { return $a[0] <=> $b[0]; });
    for ($i = 1; $i < count($zones); $i++) {
        if ($zones[$i][0] <= $zones[$i - 1][1]) {
            return true;
        }
    }
    return false;
}

function appBusFareSections(array $zones, $fromSeq, $toSeq)
{
    $board = 1;
    $alight = 1;
    foreach ($zones as $z) {
        if ($z[0] <= $fromSeq) {
            $board++;
        }
        if ($z[1] < $toSeq) {
            $alight++;
        }
    }
    return [max(1, $alight - $board + 1), $board, $alight];
}

/** 站序 → 站名（第一個有這個站序的變體） */
function appBusFareSeqNames(array $variants)
{
    $uids = [];
    foreach ($variants as $v) {
        foreach ($v['seq'] as $x) {
            $uids[] = $x[1];
        }
    }
    $stops = appBusStops($uids);
    $out = [];
    foreach ($variants as $vi => $v) {
        foreach ($v['seq'] as $x) {
            $out[$vi][$x[0]] = $stops[$x[1]]['name_zh'] ?? null;
        }
    }
    return $out;
}

/** tdx 段次的緩衝區：[[起站序, 迄站序, 起站名, 迄站名], …]；有對不到站序的回 null */
function appBusFareTdxZones($sub, $dir, $op, array $names)
{
    return appBusFareMemo('zones|' . $sub . '|' . $dir . '|' . $op, function () use ($sub, $dir, $op, $names) {
        return appBusFareTdxZonesLoad($sub, $dir, $op, $names);
    });
}

function appBusFareTdxZonesLoad($sub, $dir, $op, array $names)
{
    $rows = appBusDb()->all("SELECT DISTINCT section_seq, origin_seq, dest_seq, origin_stop_id, dest_stop_id, stop_name FROM fare_section
                             WHERE subroute_uid = ? AND direction = ? AND kind = 'buffer' AND (operator_id = ? OR ? IS NULL) ORDER BY origin_seq, section_seq",
                            [$sub, $dir, $op, $op]);
    $zones = [];
    foreach ($rows as $z) {
        if ($z['origin_seq'] === null || $z['dest_seq'] === null) {
            return null;
        }
        $a = (int) $z['origin_seq'];
        $b = (int) $z['dest_seq'];
        $zones[$a . '|' . $b] = [$a, $b, appBusFareNameAt($names, $a), appBusFareNameAt($names, $b)];
    }
    return array_values($zones);
}

function appBusFareNameAt(array $names, $seq)
{
    foreach ($names as $byVar) {
        if (isset($byVar[$seq])) {
            return $byVar[$seq];
        }
    }
    return null;
}

/**
 * config 段次的緩衝區：分段點一站一個；設定的緩衝區站名與分段點相連的（依站序相鄰）併進同一個。
 * 回傳 [[起站序, 迄站序, 起站名, 迄站名], …]
 */
function appBusFareConfigZones(array $params, array $seqList, array $names)
{
    $points = (array) ($params['points'] ?? []);
    $buffers = array_flip(array_merge((array) ($params['buffers'] ?? []), $points));
    $n = count($seqList);
    $zones = [];
    for ($i = 0; $i < $n; $i++) {
        $name = $names[$seqList[$i][0]] ?? null;
        if (!in_array($name, $points, true)) {
            continue;
        }
        $lo = $i;
        $hi = $i;
        while ($lo > 0 && isset($buffers[$names[$seqList[$lo - 1][0]] ?? ''])) {
            $lo--;
        }
        while ($hi < $n - 1 && isset($buffers[$names[$seqList[$hi + 1][0]] ?? ''])) {
            $hi++;
        }
        $a = $seqList[$lo][0];
        $b = $seqList[$hi][0];
        $zones[$a . '|' . $b] = [$a, $b, $names[$a] ?? null, $names[$b] ?? null];
    }
    $zones = array_values($zones);
    usort($zones, function ($x, $y) {
        return $x[0] <=> $y[0];
    });
    return $zones;
}

function appBusFareZonesOut(array $zones)
{
    return array_map(function ($z) {
        return ['FromStopSequence' => $z[0], 'ToStopSequence' => $z[1], 'FromStopName' => $z[2], 'ToStopName' => $z[3]];
    }, $zones);
}

/** 業者站序號（matrix 的迄站業者）：有這個業者的變體，沒有時用 $fallback 變體 */
function appBusFareSeqNumbers(array $variants, $op, $fallback)
{
    foreach ($variants as $v) {
        if (in_array($op, $v['ops'], true)) {
            return array_values(array_unique(array_column($v['seq'], 0)));
        }
    }
    return array_values(array_unique(array_column($variants[$fallback]['seq'] ?? [], 0)));
}

/**
 * 一列 fare_route 的計算。$c：sub, dir, scope, text（fare_text 列）, variants, names, loc（appBusFareLocate）, fromStop, toStop（stop 列）
 * 回傳 ['status' => …, 'fares' => [[FareName, Price], …], 'basis' => […]]
 */
function appBusFareCalc(array $fr, array $c)
{
    $module = $fr['module'];
    $params = $fr['params'] === null ? [] : (json_decode($fr['params'], true) ?: []);
    [$fromVar, $fromSeq] = $c['loc']['from'];
    [$toVar, $toSeq] = $c['loc']['to'];
    $one = function ($price, $basis = []) {
        return ['status' => $price === null ? 'no_data' : 'ok', 'fares' => [['', $price]], 'basis' => $basis];
    };
    switch ($module) {
        case 'fixed':
            return $one(isset($params['price']) ? (int) $params['price'] : null);
        case 'free':
            return $one(0);
        case 'none':
            return ['status' => 'no_data', 'fares' => [], 'basis' => []];
        case 'unverified':
            return ['status' => 'fare_unverified', 'fares' => [], 'basis' => $params ?: []];
        case 'section':
            if (array_key_exists('per', $params)) {
                $per = $params['per'] === null ? null : (int) $params['per'];
                $zones = appBusFareTdxZones($c['sub'], $c['dir'], $fr['operator_id'], $c['names']);
                if ($zones === null) {
                    return ['status' => 'zone_unmatched', 'fares' => [], 'basis' => ['PerSection' => $per]];
                }
                if (!$zones && $per !== 0 && trim((string) ($c['text']['ticket_zh'] ?? '')) !== '一段票') {
                    return ['status' => 'section_zones_missing', 'fares' => [], 'basis' => ['PerSection' => $per]];
                }
                if (appBusFareZonesOverlap($zones)) {
                    return ['status' => 'section_zones_overlap', 'fares' => [], 'basis' => ['PerSection' => $per, 'BufferZones' => appBusFareZonesOut($zones)]];
                }
                [$n, $b, $a] = appBusFareSections($zones, $fromSeq, $toSeq);
                $price = $per === null ? null : ($per < 0 ? $per : $per * $n);
                return $one($price, ['Sections' => $n, 'BoardSection' => $b, 'AlightSection' => $a, 'PerSection' => $per,
                                     'BufferZones' => appBusFareZonesOut($zones)]);
            }
            if (!array_key_exists('points', $params) || $params['points'] === null) {
                return ['status' => 'section_points_missing', 'fares' => [], 'basis' => ['Prices' => $params['prices'] ?? null]];
            }
            $zones = appBusFareConfigZones($params, $c['variants'][$fromVar]['seq'], $c['names'][$fromVar] ?? []);
            if (appBusFareZonesOverlap($zones)) {
                return ['status' => 'section_zones_overlap', 'fares' => [], 'basis' => ['Prices' => $params['prices'] ?? null, 'BufferZones' => appBusFareZonesOut($zones)]];
            }
            [$n, $b, $a] = appBusFareSections($zones, $fromSeq, $toSeq);
            $price = $params['prices'][(string) $n] ?? null;
            $basis = ['Sections' => $n, 'BoardSection' => $b, 'AlightSection' => $a, 'Prices' => $params['prices'] ?? null,
                      'BufferZones' => appBusFareZonesOut($zones)];
            return $price === null ? ['status' => 'section_price_missing', 'fares' => [], 'basis' => $basis] : $one((int) $price, $basis);
        case 'od_raw':
            return appBusFareRaw($fr, $c, 'pair_missing');
        case 'od':
        case 'stage':
            return appBusFareMatrix($fr, $c, $module === 'stage');
    }
    return ['status' => 'no_data', 'fares' => [], 'basis' => []];
}

/** 原樣的起迄（StopID 完全相同） */
function appBusFareRaw(array $fr, array $c, $missing)
{
    $rows = appBusDb()->all('SELECT fare_name, price FROM fare_raw WHERE subroute_uid = ? AND direction = ? AND (operator_id = ? OR ? IS NULL)
                             AND origin_stop_id = ? AND dest_stop_id = ? ORDER BY fare_name',
                            [$c['sub'], $c['dir'], $fr['operator_id'], $fr['operator_id'], $c['fromStop']['stop_id'], $c['toStop']['stop_id']]);
    $fares = [];
    foreach ($rows as $r) {
        $fares[] = [$r['fare_name'], appBusFarePrice($r['price'])];
    }
    return ['status' => $fares ? 'ok' : $missing, 'fares' => $fares,
            'basis' => $fares ? ['Rule' => 'stop_id', 'FromStopID' => $c['fromStop']['stop_id'], 'ToStopID' => $c['toStop']['stop_id']] : []];
}

/** 站序矩陣（od、stage） */
function appBusFareMatrix(array $fr, array $c, $stage)
{
    [$fromVar, $fromSeq] = $c['loc']['from'];
    [$toVar, $toSeq] = $c['loc']['to'];
    $rows = appBusFareMemo('matrix|' . $c['sub'] . '|' . $c['dir'] . '|' . $fr['operator_id'], function () use ($c, $fr) {
        return appBusDb()->all('SELECT seq_ops, fare_name, origin_seq, cp FROM fare_matrix WHERE subroute_uid = ? AND direction = ? AND (operator_id = ? OR ? IS NULL)
                                ORDER BY seq_ops, fare_name, origin_seq',
                               [$c['sub'], $c['dir'], $fr['operator_id'], $fr['operator_id']]);
    });
    $multi = count($c['variants']) > 1;
    $groups = [];
    foreach ($rows as $r) {
        $parts = explode('>', $r['seq_ops']);
        $opA = $parts[0];
        $opB = end($parts);
        if ($multi && (!in_array($opA, $c['variants'][$fromVar]['ops'], true) || !in_array($opB, $c['variants'][$toVar]['ops'], true))) {
            continue;   // 共同經營：起站、迄站所屬業者的站序要和這組起迄的變體相符
        }
        $groups[$r['seq_ops'] . '|' . $r['fare_name']]['rows'][(int) $r['origin_seq']] = $r['cp'];
        $groups[$r['seq_ops'] . '|' . $r['fare_name']]['opB'] = $opB;
        $groups[$r['seq_ops'] . '|' . $r['fare_name']]['name'] = $r['fare_name'];
    }
    $fares = [];
    $basis = [];
    $nearest = false;
    foreach ($groups as $g) {
        $seqB = appBusFareSeqNumbers($c['variants'], $g['opB'], $toVar);
        $price = null;
        if (isset($g['rows'][$fromSeq])) {
            $dests = appBusFareExpand($g['rows'][$fromSeq], $seqB);
            $price = $dests[$toSeq] ?? null;
        }
        if ($price !== null) {
            $fares[$g['name']] = [$g['name'], appBusFarePrice($price)];
            continue;
        }
        if (!$stage) {
            continue;
        }
        // 計費站區間：上車往前找最近的計費站、下車往後找最近的計費站
        $origins = array_filter(array_keys($g['rows']), function ($s) use ($fromSeq) {
            return $s <= $fromSeq;
        });
        if (!$origins) {
            continue;
        }
        $o = max($origins);
        $dests = appBusFareExpand($g['rows'][$o], $seqB);
        $d = null;
        foreach ($dests as $seq => $v) {
            if ($seq >= $toSeq && $v !== null && ($d === null || $seq < $d)) {
                $d = $seq;
            }
        }
        if ($d === null) {
            continue;
        }
        $fares[$g['name']] = [$g['name'], appBusFarePrice($dests[$d])];
        $nearest = true;
        $basis[] = ['FareName' => $g['name'], 'FromFareStopSequence' => $o, 'ToFareStopSequence' => $d,
                    'FromFareStopName' => appBusFareNameAt($c['names'], $o), 'ToFareStopName' => appBusFareNameAt($c['names'], $d)];
    }
    if (!$fares) {
        $raw = appBusFareRaw($fr, $c, $stage ? 'not_fare_stop' : 'pair_missing');
        if ($raw['fares']) {
            return $raw;
        }
        return ['status' => $stage ? 'not_fare_stop' : 'pair_missing', 'fares' => [], 'basis' => []];
    }
    return ['status' => 'ok', 'fares' => array_values($fares),
            'basis' => $nearest ? ['Rule' => 'nearest_fare_stop', 'FareStops' => $basis] : ['Rule' => 'exact']];
}

/** 站序矩陣一列（cp）展開成 [迄站序 => 價格]；同一列在同一個 request 只展開一次 */
function appBusFareExpand($cp, array $seqB)
{
    return appBusFareMemo('cp|' . md5($cp . '|' . implode(',', $seqB)), function () use ($cp, $seqB) {
        return busFareExpandChangePoints(json_decode($cp, true), $seqB);
    });
}

function appPublicBusFarePair()
{
    [$sub, $dir, $routeUid] = appBusSubRouteParam();
    $from = strtoupper(appParamRequired('from', '上車站牌 StopUID'));
    $to = strtoupper(appParamRequired('to', '下車站牌 StopUID'));
    $r = appBusFareLegCalc($routeUid, $sub, $dir, $from, $to);
    if ($r === null) {
        [$param, $detail] = appBusFareLocateReason(appBusFareVariants($sub, $dir), $from, $to, $dir);
        appFail(40020, ['param' => $param, 'detail' => $detail]);
    }
    ['loc' => $loc, 'stops' => $stops, 'text' => $text, 'fares' => $fares, 'calcs' => $calcs, 'price' => $price, 'status' => $status] = $r;
    $end = function ($uid, $l) use ($stops) {
        $s = $stops[$uid] ?? null;
        return ['StopUID' => $uid, 'StopSequence' => $l[1], 'Variant' => $l[0], 'StopName' => $s ? appBusName($s['name_zh'], $s['name_en']) : null];
    };
    appSend([
        'RouteUID'      => $routeUid,
        'SubRouteUID'   => $sub,
        'Direction'     => $dir,
        'From'          => $end($from, $loc['from']),
        'To'            => $end($to, $loc['to']),
        'Price'         => $price,
        'FareStatus'    => $status,
        'FareStatusMsg' => APP_BUS_FARE_STATUS[$status] ?? null,
        'Fares'         => $fares,
        'Calculations'  => $calcs,
        'Fare'          => appBusFareText($text),
        'Note'          => '只有全票。Price 合併所有業者、票種的價格（一個回整數，多個回陣列），各票種見 Fares；-1＝不提供售票。'
                         . 'Basis.Rule＝nearest_fare_stop 表示起或迄不是計費站，依「上車往前、下車往後找最近的計費站」計算',
    ]);
}

/**
 * 同一子路線兩站間的全票（public_bus_fare/pair 與 public_bus_od/plan 共用）。
 * 兩站不在這個子路線（方向）上、下車站不在上車站之後、或受上下車限制不能搭時回 null（原因用 appBusFareLocateReason）；
 * 否則回 ['loc', 'stops', 'text', 'fares' => [[OperatorID, FareName, Price, Module]…], 'calcs', 'price' => 整數|陣列|null, 'status']
 */
function appBusFareLegCalc($routeUid, $sub, $dir, $from, $to)
{
    $db = appBusDb();
    $route = $db->row('SELECT * FROM route WHERE route_uid = ?', [$routeUid]);
    if (!$route) {
        return null;
    }
    $variants = appBusFareVariants($sub, $dir);
    $loc = appBusFareLocate($variants, $from, $to);
    if ($loc === null) {
        return null;
    }
    $stops = appBusStops([$from, $to]);
    $names = appBusFareSeqNames($variants);
    $text = $db->row('SELECT * FROM fare_text WHERE route_uid = ?', [$routeUid]);
    $c = ['sub' => $sub, 'dir' => $dir, 'scope' => $route['scope'], 'text' => $text, 'variants' => $variants, 'names' => $names,
          'loc' => $loc, 'fromStop' => $stops[$from], 'toStop' => $stops[$to]];
    $fares = [];
    $calcs = [];
    $statuses = [];
    foreach (appBusFareRoutes($route['scope'], $routeUid, $sub) as $fr) {
        $r = appBusFareCalc($fr, $c);
        $statuses[] = $r['status'];
        foreach ($r['fares'] as $f) {
            $fares[] = ['OperatorID' => $fr['operator_id'], 'FareName' => $f[0], 'Price' => $f[1], 'Module' => $fr['module']];
        }
        $calcs[] = ['OperatorID' => $fr['operator_id'], 'Module' => $fr['module'], 'ModuleTitle' => BUS_FARE_MODULES[$fr['module']]['title'] ?? null,
                    'FareStatus' => $r['status'], 'Basis' => $r['basis'] ?: null, 'Ref' => $fr['ref']];
    }
    $price = appBusFareMerge(array_column($fares, 'Price'));
    // 查不到價格時，取第一個不是 ok 的業者狀態（各業者的狀態另外在 Calc 裡）
    $notOk = array_values(array_diff($statuses, ['ok']));
    $status = $price !== null ? 'ok' : ($notOk[0] ?? 'no_data');
    return ['loc' => $loc, 'stops' => $stops, 'text' => $text, 'fares' => $fares, 'calcs' => $calcs, 'price' => $price, 'status' => $status];
}

function appPublicBusFareRoute()
{
    $r = appBusRouteParam();
    $db = appBusDb();
    $text = $db->row('SELECT * FROM fare_text WHERE route_uid = ?', [$r['route_uid']]);
    $out = [];
    foreach ($db->all('SELECT DISTINCT subroute_uid, direction FROM subroute WHERE route_uid = ? ORDER BY direction, subroute_uid', [$r['route_uid']]) as $s) {
        $sub = $s['subroute_uid'];
        $dir = (int) $s['direction'];
        $variants = appBusFareVariants($sub, $dir);
        $names = appBusFareSeqNames($variants);
        $list = [];
        foreach (appBusFareRoutes($r['scope'], $r['route_uid'], $sub) as $fr) {
            $params = $fr['params'] === null ? null : json_decode($fr['params'], true);
            $item = ['OperatorID' => $fr['operator_id'], 'Module' => $fr['module'], 'ModuleTitle' => BUS_FARE_MODULES[$fr['module']]['title'] ?? null,
                     'Params' => $params, 'Ref' => $fr['ref']];
            if ($fr['module'] === 'section') {
                $z = appBusFareSectionZones($fr, $params, $sub, $dir, $variants, $names);
                $item['BufferZones'] = $z === null ? null : appBusFareZonesOut($z);
            } elseif (in_array($fr['module'], ['od', 'stage'], true)) {
                $rows = $db->all('SELECT seq_ops, fare_name, origin_seq, cp FROM fare_matrix WHERE subroute_uid = ? AND direction = ?
                                  AND (operator_id = ? OR ? IS NULL) ORDER BY origin_seq', [$sub, $dir, $fr['operator_id'], $fr['operator_id']]);
                $origins = [];
                $stopSeqs = [];
                $fareNames = [];
                foreach ($rows as $x) {
                    $origins[(int) $x['origin_seq']] = true;
                    $stopSeqs[(int) $x['origin_seq']] = true;
                    $fareNames[$x['fare_name']] = true;
                    $parts = explode('>', $x['seq_ops']);
                    $seqB = appBusFareSeqNumbers($variants, end($parts), array_key_first($variants));
                    foreach (busFareExpandChangePoints(json_decode($x['cp'], true), $seqB) as $q => $v) {
                        $stopSeqs[$q] = true;   // 有價格的迄站
                    }
                }
                ksort($stopSeqs);
                ksort($fareNames);
                $item['FareNames'] = array_keys($fareNames);
                if ($fr['module'] === 'stage') {
                    $item['FareStops'] = array_map(function ($q) use ($names) {
                        return ['StopSequence' => $q, 'StopName' => appBusFareNameAt($names, $q)];
                    }, array_keys($stopSeqs));
                } else {
                    $item['OriginCount'] = count($origins);
                }
            } elseif ($fr['module'] === 'od_raw') {
                $item['PairCount'] = (int) $db->value('SELECT COUNT(*) FROM fare_raw WHERE subroute_uid = ? AND direction = ? AND (operator_id = ? OR ? IS NULL)',
                                                      [$sub, $dir, $fr['operator_id'], $fr['operator_id']]);
            }
            $list[] = $item;
        }
        $out[] = ['SubRouteUID' => $sub, 'Direction' => $dir, 'Modules' => $list, 'FareStatus' => $list ? null : 'no_data'];
    }
    appSend([
        'Route'     => appBusRouteBasic($r),
        'Fare'      => appBusFareText($text),
        'SubRoutes' => $out,
        'Note'      => '段次：在緩衝區上車比照下一段、在緩衝區下車比照前一段，同一個緩衝區內上下車只收一段。'
                     . '計費站區間：起或迄不是計費站時，上車往前、下車往後找最近的計費站。兩站間的價格用 ' . txapiUrl('public_bus_fare', 'pair'),
    ]);
}

/**
 * 段次模組的緩衝區（同 public_bus_fare/route）：tdx 段次讀 fare_section，config 段次由分段點、緩衝區站名推出；
 * 回傳 [[起站序, 迄站序, 起站名, 迄站名], …]，沒有資料（或對不到站序）回 null
 */
function appBusFareSectionZones(array $fr, $params, $sub, $dir, array $variants, array $names)
{
    if (array_key_exists('per', (array) $params)) {
        return appBusFareTdxZones($sub, $dir, $fr['operator_id'], $names);
    }
    if (($params['points'] ?? null) !== null && $variants) {
        $v0 = array_key_first($variants);
        return appBusFareConfigZones($params, $variants[$v0]['seq'], $names[$v0] ?? []);
    }
    return null;
}

/**
 * 路線各子路線（方向）的段次緩衝區（路線頁站牌清單標緩衝區用）：只回有緩衝區資料的子路線，
 * 多個業者的緩衝區合併去重。不算票價矩陣，比 public_bus_fare/route 輕
 */
function appPublicBusFareZones()
{
    $r = appBusRouteParam();
    $db = appBusDb();
    $out = [];
    foreach ($db->all('SELECT DISTINCT subroute_uid, direction FROM subroute WHERE route_uid = ? ORDER BY direction, subroute_uid', [$r['route_uid']]) as $s) {
        $sub = $s['subroute_uid'];
        $dir = (int) $s['direction'];
        $frs = array_values(array_filter(appBusFareRoutes($r['scope'], $r['route_uid'], $sub), function ($fr) {
            return $fr['module'] === 'section';
        }));
        if (!$frs) {
            continue;
        }
        $variants = appBusFareVariants($sub, $dir);
        $names = appBusFareSeqNames($variants);
        $zones = [];
        foreach ($frs as $fr) {
            $params = $fr['params'] === null ? null : json_decode($fr['params'], true);
            foreach (appBusFareSectionZones($fr, $params, $sub, $dir, $variants, $names) ?? [] as $z) {
                $zones[$z[0] . '|' . $z[1]] = $z;
            }
        }
        if (!$zones) {
            continue;
        }
        $zones = array_values($zones);
        usort($zones, function ($x, $y) {
            return [$x[0], $x[1]] <=> [$y[0], $y[1]];
        });
        $out[] = ['SubRouteUID' => $sub, 'Direction' => $dir, 'BufferZones' => appBusFareZonesOut($zones)];
    }
    appSend([
        'Route'     => appBusRouteBasic($r),
        'SubRoutes' => $out,
        'Note'      => '只列有段次緩衝區資料的子路線（方向）；站序同 public_bus_route/detail 的 StopSequence。'
                     . '在緩衝區上車比照下一段、在緩衝區下車比照前一段，計費方式見 ' . txapiUrl('public_bus_fare', 'route'),
    ]);
}

/**
 * 從上車站到後面每一站的全票（一次回整條路線）：路線頁站牌清單從上車站標出到後續各站的票價。
 * 逐站套用和 public_bus_fare/pair 相同的計算（appBusFareCalc）；後面的站限同一個變體（路線頁顯示的那一組站序）。
 */
function appPublicBusFareFrom()
{
    [$sub, $dir, $routeUid] = appBusSubRouteParam();
    $from = strtoupper(appParamRequired('from', '上車站牌 StopUID'));
    $db = appBusDb();
    $route = $db->row('SELECT * FROM route WHERE route_uid = ?', [$routeUid]);
    if (!$route) {
        appFail(40020, ['param' => 'subroute', 'detail' => '離線資料裡沒有這個子路線所屬的路線']);
    }
    $variants = appBusFareVariants($sub, $dir);
    $vParam = appParam('variant');
    $seqParam = appParam('seq');
    if ($vParam !== null && (!preg_match('/^\d+$/', $vParam) || !isset($variants[(int) $vParam]))) {
        appFail(40020, ['param' => 'variant', 'detail' => '這個子路線（方向 ' . $dir . '）的變體只有 ' . implode('、', array_keys($variants))]);
    }
    if ($seqParam !== null && !preg_match('/^\d+$/', $seqParam)) {
        appFail(40020, ['param' => 'seq', 'detail' => '站序要是正整數']);
    }
    // 上車點：指定變體（沒指定時第一個含有這個站、且可上車的變體），指定站序（沒指定時第一次出現）；只可下車（-1）的站位不能當上車點
    $board = null;
    $alightOnly = false;
    foreach ($variants as $vi => $v) {
        if ($vParam !== null && $vi !== (int) $vParam) {
            continue;
        }
        foreach ($v['seq'] as $i => $x) {
            if ($x[1] === $from && ($seqParam === null || (int) $x[0] === (int) $seqParam)) {
                if (!appBusCanBoard($x)) {
                    $alightOnly = true;
                    continue;
                }
                $board = [$vi, $i];
                break 2;
            }
        }
    }
    if ($board === null && $alightOnly) {
        appFail(40020, ['param' => 'from', 'detail' => '上車站在這個子路線只可下車']);
    }
    if ($board === null) {
        appFail(40020, ['param' => 'from', 'detail' => '上車站要在這個子路線（方向 ' . $dir . ($vParam !== null ? '、變體 ' . $vParam : '')
                                                        . '）上' . ($seqParam !== null ? '，且站序是 ' . $seqParam : '')]);
    }
    [$vi, $idx] = $board;
    $seqList = $variants[$vi]['seq'];
    $fromSeq = (int) $seqList[$idx][0];
    $later = array_slice($seqList, $idx + 1);
    $stops = appBusStops(array_merge([$from], array_column($later, 1)));
    $names = appBusFareSeqNames($variants);
    $text = $db->row('SELECT * FROM fare_text WHERE route_uid = ?', [$routeUid]);
    $frs = appBusFareRoutes($route['scope'], $routeUid, $sub);
    $out = [];
    $anyOk = false;
    $firstNotOk = null;
    foreach ($later as $x) {
        $toSeq = (int) $x[0];
        if ($toSeq <= $fromSeq || !appBusCanAlight($x)) {
            continue; // 只可上車的站不能在這裡下車，不列價格
        }
        $c = ['sub' => $sub, 'dir' => $dir, 'scope' => $route['scope'], 'text' => $text, 'variants' => $variants, 'names' => $names,
              'loc' => ['from' => [$vi, $fromSeq], 'to' => [$vi, $toSeq]], 'fromStop' => $stops[$from] ?? ['stop_id' => null],
              'toStop' => $stops[$x[1]] ?? ['stop_id' => null]];
        $prices = [];
        $statuses = [];
        foreach ($frs as $fr) {
            $r = appBusFareCalc($fr, $c);
            $statuses[] = $r['status'];
            foreach ($r['fares'] as $f) {
                $prices[] = $f[1];
            }
        }
        $price = appBusFareMerge($prices);
        $notOk = array_values(array_diff($statuses, ['ok']));
        $status = $price !== null ? 'ok' : ($notOk[0] ?? 'no_data');
        if ($status === 'ok') {
            $anyOk = true;
        } elseif ($firstNotOk === null) {
            $firstNotOk = $status;
        }
        $out[] = ['StopUID' => $x[1], 'StopSequence' => $toSeq, 'Price' => $price, 'FareStatus' => $status];
    }
    $status = $anyOk ? 'ok' : ($firstNotOk ?? 'no_data');
    $fs = $stops[$from] ?? null;
    appSend([
        'RouteUID'      => $routeUid,
        'SubRouteUID'   => $sub,
        'Direction'     => $dir,
        'Variant'       => $vi,
        'From'          => ['StopUID' => $from, 'StopSequence' => $fromSeq, 'StopName' => $fs ? appBusName($fs['name_zh'], $fs['name_en']) : null],
        'FareStatus'    => $status,
        'FareStatusMsg' => APP_BUS_FARE_STATUS[$status] ?? null,
        'Stops'         => $out,
        'Fare'          => appBusFareText($text),
        'Note'          => '只有全票。Stops 是上車站之後（同一變體）每一站的價格：Price 合併所有業者、票種（一個回整數，多個回陣列），'
                         . '-1＝不提供售票，null＝查不到（原因在各站的 FareStatus）。FareStatus＝ok 表示至少一站有價格。'
                         . '計算方式同 ' . txapiUrl('public_bus_fare', 'pair') . '（各站的計算依據用 pair 查）',
    ]);
}
