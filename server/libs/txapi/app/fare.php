<?php
/**
 * 軌道票價（離線資料）：讀 libs/txapi/data/rail_fare.json（受版控，格式見同目錄的 rail_fare.md；
 * 由 agent/skills/rail-fare/scripts/fare_build.mjs 經由本站 /api/ 向 TDX 下載、拆解、封裝）。
 *
 * 只有全票（單程、成人）。票價只用 TDX 給的值，不推算：查不到就回 null。
 *
 *   railFare($sys, $o, $d, $trainType, $cabin)  一段的全票價格（TDX 站碼）
 *   railFares($sys, $o, $d)                     一組起迄所有等級的價格
 *   appFareBetween($fromUid, $toUid, …)         StationUID 查詢（app_trip/fare 用）
 *   appFareLeg($leg)                            一個計費段（搭乘段，或合成的「第一段上車→最後一段下車」）→ 票價
 *   appFareJourney($legs)／appFareAttach($j)    時刻查詢（journeys、route_trains）每個方案的分段票價（Fare、FareSegment）
 *
 * API：app_trip/fare（一組起迄）、app_trip/fare_table（整包，前端自己查）
 */

const APP_FARE_FILE = __DIR__ . '/../data/rail_fare.json';

/** 票價資料（整份解析一次、同一個請求內共用）；沒有檔案或格式不對回 null */
function appFareData()
{
    static $data = false;
    if ($data === false) {
        $data = null;
        $raw = is_file(APP_FARE_FILE) ? @file_get_contents(APP_FARE_FILE) : false;
        $j = $raw === false ? null : json_decode($raw, true);
        if (is_array($j) && isset($j['meta']['format'])) {
            $data = $j;
        }
    }
    return $data;
}

/** 系統的站碼索引（站碼 → 矩陣列／欄）、票價鍵索引；沒有這個系統回 null */
function appFareSystem($sys)
{
    static $idx = [];
    $sys = strtoupper((string) $sys);
    if (!array_key_exists($sys, $idx)) {
        $d = appFareData();
        $s = $d[$sys] ?? null;
        $idx[$sys] = ($sys === 'META' || !is_array($s) || !isset($s['stations'], $s['keys'], $s['tuples'], $s['matrix'])) ? null
            : ['s' => $s, 'st' => array_flip($s['stations']), 'keys' => array_flip($s['keys'])];
    }
    return $idx[$sys];
}

/**
 * 一組起迄的價格組（票價鍵 → 價格，沒有的鍵不列）；沒有這組起迄回 null。
 * 正向（o→d）查不到時用反向（d→o）的票價（Melix 2026-12：查詢一律帶任意兩站，正向沒有就查反向）；$reversed 回傳是否用了反向
 */
function railFares($sys, $o, $d, &$reversed = null)
{
    $reversed = false;
    $x = appFareSystem($sys);
    if ($x === null || !isset($x['st'][(string) $o], $x['st'][(string) $d]) || (string) $o === (string) $d) {
        return null;
    }
    $i = $x['st'][(string) $o];
    $j = $x['st'][(string) $d];
    $t = $x['s']['matrix'][$i][$j] ?? -1;
    if ($t < 0) {
        $t = $x['s']['matrix'][$j][$i] ?? -1;
        $reversed = $t >= 0;
    }
    if ($t < 0) {
        return null;
    }
    $out = [];
    foreach ($x['s']['keys'] as $i => $k) {
        if ($x['s']['tuples'][$t][$i] !== null) {
            $out[$k] = (int) $x['s']['tuples'][$t][$i];
        }
    }
    return $out;
}

/**
 * 票價等級（票價鍵）：
 *   臺鐵  meta.tierOf.TRA[車種代碼]（E／C／L／O），商務座（$cabin＝2，EMU3000 騰雲座艙）加 2；沒有車種回 null
 *   高鐵  艙等 1 標準座、2 商務座、3 自由座
 *   阿里山林業鐵路  TDX 的車種代碼（1 中興號、5 阿里山號、7 祝山線；其他車種 TDX 沒有票價）
 *   捷運  TDX 的車種（機捷 1 普通、2 直達）；資料只有 0（不分車種）時用 0
 * 回傳候選鍵（依序取第一個資料裡有的）
 */
function appFareTierKeys($sys, $trainType = null, $cabin = 1)
{
    $sys = strtoupper((string) $sys);
    $cabin = (int) $cabin ?: 1;
    if ($sys === 'TRA') {
        $tier = $trainType === null ? null : (appFareData()['meta']['tierOf']['TRA'][(string) (int) $trainType] ?? null);
        return $tier === null ? [] : [$tier . ($cabin === 1 ? '' : (string) $cabin)];
    }
    if ($sys === 'THSR') {
        return [(string) $cabin];
    }
    if ($sys === 'AFR') {
        return $trainType === null || $trainType === '' ? [] : [(string) (int) $trainType];
    }
    $tt = $trainType === null || $trainType === '' ? '0' : (string) (int) $trainType;
    return array_values(array_unique([$tt, '0']));
}

/** 一段的全票價格；查不到（沒有資料、沒有這個等級）回 null */
function railFare($sys, $o, $d, $trainType = null, $cabin = 1)
{
    $fares = railFares($sys, $o, $d);
    if ($fares === null) {
        return null;
    }
    foreach (appFareTierKeys($sys, $trainType, $cabin) as $k) {
        if (isset($fares[$k])) {
            return $fares[$k];
        }
    }
    return null;
}

/**
 * StationUID → [系統, 站碼]：TimeLink 的系統照 finderParseUID（接受 TDX 寫法）；TimeLink 沒有、但票價資料有的系統
 * （阿里山林業鐵路 AFR、貓空纜車 TRTCMG）直接用「系統-站碼」拆開
 */
function appFareParseUID($uid)
{
    $p = finderParseUID($uid);
    if ($p !== null) {
        return $p;
    }
    $uid = trim((string) $uid);
    $i = strpos($uid, '-');
    if ($i === false || $i === strlen($uid) - 1) {
        return null;
    }
    $sys = strtoupper(substr($uid, 0, $i));
    return appFareSystem($sys) === null ? null : [$sys, substr($uid, $i + 1)];
}

/** 票價鍵的名稱（meta.tierNames） */
function appFareTierName($sys, $key)
{
    return appFareData()['meta']['tierNames'][strtoupper((string) $sys)][$key] ?? null;
}

/** 系統的資料來源資訊（TDX 的 UpdateTime、EffectiveDate…） */
function appFareSource($sys)
{
    return appFareData()['meta']['systems'][strtoupper((string) $sys)] ?? null;
}

/**
 * StationUID 查一組起迄的票價：起迄要在同一個系統（不同系統之間沒有票價，回 Note 說明）。
 * 回傳 ['System', 'Fares' => [['Tier', 'Name', 'Price']…], 'Source', 'Note']
 */
function appFareBetween($fromUid, $toUid)
{
    $a = appFareParseUID($fromUid);
    $b = appFareParseUID($toUid);
    if (!$a || !$b) {
        return ['System' => null, 'Fares' => [], 'Source' => null, 'Note' => '車站代碼有誤'];
    }
    if ($a[0] !== $b[0]) {
        return ['System' => null, 'Fares' => [], 'Source' => null, 'Note' => '起訖不在同一個系統：票價要分段查（每段在同一個系統內）'];
    }
    $sys = $a[0];
    $fares = railFares($sys, $a[1], $b[1], $reversed);
    $list = [];
    foreach ($fares ?? [] as $k => $p) {
        $list[] = ['Tier' => (string) $k, 'Name' => appFareTierName($sys, $k), 'Price' => $p];
    }
    return [
        'System' => $sys,
        'Fares'  => $list,
        'Source' => appFareSource($sys),
        'Reversed' => $reversed,
        'Note'   => $fares === null ? (appFareSystem($sys) === null ? '這個系統沒有票價資料' : 'TDX 沒有這組起迄的票價') : ($reversed ? 'TDX 沒有這個方向，用反方向的票價' : null),
    ];
}

/**
 * 一個計費段（journeys／route_trains 的 Legs[] 搭乘段，Type＝ride；合併計費時由 appFareJourney 換成第一段上車站、最後一段下車站）→ 全票。
 * 回傳 ['System', 'Tier', 'TierName', 'Price'（查不到為 null）, 'Note']；步行段回 null。
 * 臺鐵依列車的車種（TrainType.Code）取等級；騰雲座艙（商務座）要由呼叫端指定 $cabin＝2。分段規則見 appFareLegKind 與 rail_fare.md「整合到路由」
 */
function appFareLeg(array $leg, $cabin = 1)
{
    if (($leg['Type'] ?? 'ride') !== 'ride') {
        return null;
    }
    $from = $leg['From']['StationUID'] ?? ($leg['From'] ?? null);
    $to = $leg['To']['StationUID'] ?? ($leg['To'] ?? null);
    $a = is_string($from) ? appFareParseUID($from) : null;
    $b = is_string($to) ? appFareParseUID($to) : null;
    if (!$a || !$b || $a[0] !== $b[0]) {
        return ['System' => $a[0] ?? null, 'Tier' => null, 'TierName' => null, 'Price' => null, 'Note' => '起訖不在同一個系統'];
    }
    $sys = $a[0];
    $type = $leg['TrainType']['Code'] ?? null;
    $fares = railFares($sys, $a[1], $b[1]);
    $tier = null;
    $price = null;
    foreach (appFareTierKeys($sys, $type, $cabin) as $k) {
        $tier = $tier ?? $k;
        if (isset($fares[$k])) {
            $tier = $k;
            $price = $fares[$k];
            break;
        }
    }
    $note = null;
    if ($price === null) {
        $note = $fares === null ? 'TDX 沒有這組起迄的票價' : ($sys === 'TRA' && $type === null ? '沒有車種，無法判斷票價等級' : 'TDX 沒有這個等級的票價');
    }
    return ['System' => $sys, 'Tier' => $tier, 'TierName' => $tier === null ? null : appFareTierName($sys, $tier), 'Price' => $price, 'Note' => $note];
}

// ================================================================
// 路由（journeys、route_trains 的每個方案）的分段票價（規則：Melix 2026-12，見 rail_fare.md「整合到路由」）

/**
 * 同一系統換線不出站、連續的搭乘段只算一筆（第一個上車站→最後一個下車站）的系統：捷運，
 * 以及淡海輕軌（綠山線、藍海線在同一張票價表，跨線的起迄 TDX 有票價）。其他輕軌每段各一筆
 */
const APP_FARE_MERGE_SYSTEMS = ['TRTC', 'NTMC', 'KRTC', 'TYMC', 'TMRT', 'NTDLRT'];

/** 和臺北捷運併成一筆、用臺北捷運票價的路線：新北捷運環狀線（TDX 沒有跨公司票價，見 appFareMergeCircular） */
const APP_FARE_TRTC_JOIN_LINES = ['NTMC-Y'];

/**
 * 搭乘段的計費方式：
 *   'metro'  捷運、淡海輕軌：同一系統連續的搭乘段（中間只有站內轉乘的步行）合成一筆
 *   'local'  臺鐵票價等級 L（區間車、區間快車、復興號，三者同一個票價）：下一段還是 L 就接續計費，
 *            到換公司或換搭其他等級（自強、莒光、普快）那站為止
 *   'leg'    其他（臺鐵自強、莒光、普快，高鐵，淡海以外的輕軌…）：每段各一筆
 */
function appFareLegKind(array $leg)
{
    $sys = $leg['System'] ?? null;
    if (in_array($sys, APP_FARE_MERGE_SYSTEMS, true)) {
        return 'metro';
    }
    if ($sys === 'TRA' && appFareTierKeys('TRA', $leg['TrainType']['Code'] ?? null) === ['L']) {
        return 'local';
    }
    return 'leg';
}

/** 環狀線車站對應的臺北捷運車站（同一個轉乘群組、票價資料裡有的）StationUID；不是共構站回 null */
function appFareTrtcStation($uid)
{
    static $memo = [];
    if (!array_key_exists($uid, $memo)) {
        $memo[$uid] = null;
        $x = appFareSystem('TRTC');
        $m = appModel();
        foreach ($m['groupOf'][$uid] ?? [] as $g) {
            foreach ($m['groups'][$g]['Stations'] ?? [] as $s) {
                if (($s['System'] ?? null) === 'TRTC' && $x !== null && isset($x['st'][$s['StationID']])) {
                    $memo[$uid] = $s['StationUID'];
                    break 2;
                }
            }
        }
    }
    return $memo[$uid];
}

/**
 * 環狀線併入臺北捷運（Melix 2026-12）：TDX 沒有跨公司票價，原則上分開算；但環狀線那一筆前或後接著臺北捷運，
 * 而且整筆的起訖都是臺北捷運有的車站（環狀線的板橋、景安、大坪林、新埔民生、頭前庄等共構站換成臺北捷運的站碼）時，
 * 和相鄰的臺北捷運合成一筆、用臺北捷運的票價。例如頂溪→景安轉環狀線→大坪林＝臺北捷運頂溪→大坪林一筆；
 * 環狀線坐到中和（不是臺北捷運的站）就分開算
 */
function appFareMergeCircular(array $segs)
{
    $isJoin = function ($s) {
        return $s['System'] === 'NTMC' && $s['_lines'] && !array_diff($s['_lines'], APP_FARE_TRTC_JOIN_LINES);
    };
    for ($k = 0; $k < count($segs); $k++) {
        $s = $segs[$k];
        if (!$isJoin($s)) {
            continue;
        }
        $prev = $k > 0 && $segs[$k - 1]['System'] === 'TRTC';
        $next = $k + 1 < count($segs) && $segs[$k + 1]['System'] === 'TRTC';
        if (!$prev && !$next) {
            continue;
        }
        $from = $prev ? null : appFareTrtcStation($s['From']['StationUID']);
        $to = $next ? null : appFareTrtcStation($s['To']['StationUID']);
        if ((!$prev && $from === null) || (!$next && $to === null)) {
            continue;
        }
        $a = $prev ? $segs[$k - 1] : $s;
        $z = $next ? $segs[$k + 1] : $s;
        $merged = [
            'Legs'   => array_merge($prev ? $a['Legs'] : [], $s['Legs'], $next ? $z['Legs'] : []),
            'System' => 'TRTC',
            'From'   => $a['From'],
            'To'     => $z['To'],
            '_leg'   => $prev ? $a['_leg'] : $z['_leg'],
            '_lines' => ['TRTC'],
            '_look'  => [$prev ? ($a['_look'][0] ?? null) : $from, $next ? ($z['_look'][1] ?? null) : $to],
            '_note'  => '含新北捷運環狀線，用臺北捷運的票價',
        ];
        $start = $prev ? $k - 1 : $k;
        array_splice($segs, $start, 1 + ($prev ? 1 : 0) + ($next ? 1 : 0), [$merged]);
        $k = $start;
    }
    return $segs;
}

/**
 * 一個方案的分段票價：依 appFareLegKind 把搭乘段分成計費段（環狀線再依 appFareMergeCircular 併入臺北捷運），每段查一次全票。
 * 回傳 [Fare, 每個 Legs[] 位置 => 計費段序號]；Fare：
 *   Total     各計費段加總（有一段查不到就是 null）
 *   Complete  每一段都查得到
 *   Segments  [['Legs' => [Legs 的位置…], 'System'（查票價的系統）, 'From', 'To'（StationUID、StationName）, 'Tier', 'TierName', 'Price', 'Note']…]
 * 艙等一律用標準座位（高鐵標準座、臺鐵一般車廂）；沒有票價資料（rail_fare.json）時 Segments 照分、Price 都是 null
 */
function appFareJourney(array $legs)
{
    $segs = [];
    $cur = null;   // 目前計費段的 [kind, System]
    foreach ($legs as $i => $l) {
        if (($l['Type'] ?? 'ride') !== 'ride') {
            continue;
        }
        $kind = appFareLegKind($l);
        $sys = $l['System'] ?? null;
        $line = $l['LineUID'] ?? null;
        if ($cur !== null && $kind !== 'leg' && $cur === [$kind, $sys]) {
            $k = count($segs) - 1;
            $segs[$k]['Legs'][] = $i;
            $segs[$k]['To'] = $l['To'];
            $segs[$k]['_lines'][] = $line;
        } else {
            $segs[] = ['Legs' => [$i], 'System' => $sys, 'From' => $l['From'], 'To' => $l['To'], '_leg' => $l, '_lines' => [$line]];
            $cur = [$kind, $sys];
        }
    }
    $segs = appFareMergeCircular($segs);
    $total = 0;
    $of = [];
    foreach ($segs as $k => &$s) {
        // 合成一筆的計費段用第一段的車種取等級（區間車、區間快車、復興號同一個等級；捷運不分車種）；
        // 環狀線併入臺北捷運時，環狀線那一端用對應的臺北捷運站碼查
        $look = $s['_look'] ?? [null, null];
        $f = appFareLeg(['Type' => 'ride', 'System' => $s['System'],
                         'From' => ['StationUID' => $look[0] ?? $s['From']['StationUID']],
                         'To' => ['StationUID' => $look[1] ?? $s['To']['StationUID']]] + $s['_leg']);
        $note = $s['_note'] ?? null;
        unset($s['_leg'], $s['_lines'], $s['_look'], $s['_note']);
        $s += ['Tier' => $f['Tier'], 'TierName' => $f['TierName'], 'Price' => $f['Price'],
               'Note' => $f['Note'] !== null && $note !== null ? $note . '；' . $f['Note'] : ($f['Note'] ?? $note)];
        $total = $total === null || $f['Price'] === null ? null : $total + $f['Price'];
        foreach ($s['Legs'] as $i) {
            $of[$i] = $k;
        }
    }
    unset($s);
    return [['Total' => $segs ? $total : null, 'Complete' => $segs && $total !== null, 'Segments' => $segs], $of];
}

/** 方案加上分段票價（Fare）、每個搭乘段標出屬於哪個計費段（FareSegment）；已經有 Fare 就不重算 */
function appFareAttach(array $j)
{
    if (isset($j['Fare']) || !isset($j['Legs'])) {
        return $j;
    }
    list($j['Fare'], $of) = appFareJourney($j['Legs']);
    foreach ($of as $i => $k) {
        $j['Legs'][$i]['FareSegment'] = $k;
    }
    return $j;
}

// ================================================================
// API

/**
 * 票價查詢的車站參數：TimeLink 車站清單裡有的照 appStationParam；清單沒有、但票價資料有的系統（阿里山林業鐵路 AFR、貓空纜車 TRTCMG）
 * 只要站碼在票價資料裡也接受（站名回 null）
 */
function appFareStationParam($name)
{
    $v = appParamRequired($name, '車站代碼 StationUID，例如 TRA-1000、AFR-360');
    $p = appFareParseUID($v);
    if ($p && finderStation(appDb(), $p[0], $p[1])) {
        return appStationParam($name);
    }
    $x = $p ? appFareSystem($p[0]) : null;
    if ($x !== null && isset($x['st'][$p[1]])) {
        return $p[0] . '-' . $p[1];
    }
    appFail(40420, ['what' => '車站', 'id' => $v]);
}

/** app_trip/fare：一組起迄（同一系統）的全票 */
function appTripFare()
{
    if (appFareData() === null) {
        appFail(50320, ['detail' => '沒有票價資料（libs/txapi/data/rail_fare.json）']);
    }
    $from = appFareStationParam('from');
    $to = appFareStationParam('to');
    if ($from === $to) {
        appFail(40020, ['param' => 'to', 'detail' => '起訖是同一站']);
    }
    $r = appFareBetween($from, $to);
    $tt = appParam('train_type');
    $out = [
        'From' => ['StationUID' => $from, 'StationName' => appModel()['names'][$from] ?? null],
        'To'   => ['StationUID' => $to, 'StationName' => appModel()['names'][$to] ?? null],
    ] + $r;
    if ($tt !== null && $r['System'] !== null) {
        $a = appFareParseUID($from);
        $b = appFareParseUID($to);
        $out['Price'] = railFare($r['System'], $a[1], $b[1], $tt, (int) (appParam('cabin') ?? 1));
    }
    appSend($out, ['fare' => appFareData()['meta']['fare'] ?? null]);
}

/** app_trip/fare_table：整包票價資料（前端自己查）；system＝只回這個系統 */
function appTripFareTable()
{
    $d = appFareData();
    if ($d === null) {
        appFail(50320, ['detail' => '沒有票價資料（libs/txapi/data/rail_fare.json）']);
    }
    $sys = appParam('system');
    if ($sys !== null) {
        $sys = strtoupper($sys);
        if (appFareSystem($sys) === null) {
            appFail(40420, ['what' => '票價系統', 'id' => $sys]);
        }
        $d = ['meta' => $d['meta'], $sys => $d[$sys]];
    }
    appSend($d);
}
