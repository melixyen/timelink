<?php
/**
 * 公車的 public_ API（DEV_SPEC_BUS_INITIAL 第 11 節）：只讀離線資料庫 sqlite/bus.sqlite，不轉打 TDX。
 *
 *   /txapi/public_bus_route/scopes|list|search|detail|timetable
 *   /txapi/public_bus_stop/search|detail|station|nearby（search、nearby 以站位＝範圍＋StationID 為單位）
 *   /txapi/public_bus_fare/pair|route（app/busfare.php）
 *
 * 規則同鐵路的 public_：公開、可快取（ETag）、共用同一 IP 的查詢次數限制。
 * 公車還沒開放時（transportOpen('bus') 為 false）回 503（50321）；後臺身分（登入或 PAT）照常可查，回應改成不快取，方便開放前測試。
 *
 * 欄位沿用 TDX 的大寫開頭寫法；名稱是 {Zh_tw, En} 物件。時間：HH:MM（24 小時制，過午夜的班次取除以 1440 的餘數），
 * 另附 *Minute＝分鐘數（發車在 0～1439；站間時刻由發車加上偏移，可能超過 1440）。星期 week：0＝星期日 … 6＝星期六（同鐵路）。
 */

require_once __DIR__ . '/busfare.php';
require_once __DIR__ . '/busod.php';
require_once __DIR__ . '/busruns.php';
require_once __DIR__ . '/busthru.php';

// ================================================================
// 共同

/** 公車的 action 入口共用：設定運具、檢查是否開放 */
function appBusGate()
{
    appTransport('bus');
    if (transportOpen('bus')) {
        return;
    }
    if (appIdentity()['tier'] === 'admin') {
        appNoStore(true);   // 開放前的測試：後臺身分照常可查，但不讓快取外流
        return;
    }
    appFail(50321, ['title' => TRANSPORTS['bus']['title']], ['transport' => 'bus']);
}

/** 公車離線資料庫（唯讀）；過期先重建，不可用回 503（50320）。$reopen：重新開檔（檔案可能被換過） */
function appBusDb($reopen = false)
{
    static $db = null;
    if ($db !== null && !$reopen) {
        return $db;
    }
    try {
        busDbEnsure();
        $db = SqliteDao::open(BUS_DB_NAME, ['readonly' => true]);
    } catch (RebuildBusy $e) {
        throw $e;   // 入口（actionRun）回 50325
    } catch (BusDbIncomplete $e) {
        appFail(50320, ['detail' => '公車的離線資料還沒下載完整'], ['missing' => $e->missing]);
    } catch (BusDbSchemaMismatch $e) {
        appFail(50320, ['detail' => '公車的離線資料庫是舊版結構，要重建後才能查詢（原始檔齊全時會自動重建）']);
    } catch (Throwable $e) {
        appFail(50320, ['detail' => '公車的離線資料庫無法開啟']);
    }
    return $db;
}

/** 名稱物件 */
function appBusName($zh, $en = null)
{
    return ['Zh_tw' => $zh, 'En' => $en];
}

/** 分鐘 → HH:MM（取除以 1440 的餘數） */
function appBusHm($m)
{
    if ($m === null) {
        return null;
    }
    $m = (((int) $m) % 1440 + 1440) % 1440;
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

/** 子路線的首末班（TDX 原樣是 HHMM）→ 分鐘（24 時以後的寫法換成 1440 以後）；空的或不合法回 null */
function appBusClockMin($v)
{
    return $v === null || $v === '' ? null : busMinutes((string) $v);
}

/** 搜尋用的正規化（同 busNameNorm，建檔時 stop.name_key 用的也是它） */
function appBusNorm($s)
{
    return busNameNorm($s);
}

/** 相符程度：0＝完全相同、1＝開頭相同、2＝包含；不符回 null */
function appBusMatchRank($name, $q)
{
    $n = appBusNorm($name);
    if ($n === '' || $q === '') {
        return null;
    }
    if ($n === $q) {
        return 0;
    }
    $p = strpos($n, $q);
    return $p === 0 ? 1 : ($p === false ? null : 2);
}

/** 範圍參數（scope=TPE,NWT）；不認得的回 40020。$required：沒給時回 40021 */
function appBusScopeParam($required = false, $param = 'scope')
{
    $list = appParamList($param);
    $all = busScopes();
    foreach ($list as $s) {
        if (!isset($all[$s])) {
            appFail(40020, ['param' => $param, 'detail' => '不認得的範圍代碼 ' . $s . '，可用：' . implode('、', array_keys($all))]);
        }
    }
    if ($required && !$list) {
        appFail(40021, ['param' => 'scope', 'detail' => '範圍代碼，可多個，例如 TPE,NWT（清單見 ' . txapiUrl('public_bus_route', 'scopes') . '）']);
    }
    return $list;
}

/** 範圍的排序位置（依 bus_rt_rules.json 的順序） */
function appBusScopeOrder($scope)
{
    static $pos = null;
    $pos = $pos ?? array_flip(array_keys(busScopes()));
    return $pos[$scope] ?? 999;
}

/** 搜尋關鍵字參數（正規化後） */
function appBusQueryParam()
{
    $raw = appParamRequired('q', '關鍵字');
    if (!mb_check_encoding($raw, 'UTF-8')) {
        appFail(40020, ['param' => 'q', 'detail' => '不是合法的 UTF-8']);
    }
    $q = appBusNorm($raw);
    if ($q === '') {
        appFail(40020, ['param' => 'q', 'detail' => '關鍵字不能只有空白']);
    }
    return $q;
}

function appBusLimitParam()
{
    return appParamInt('limit', APP_BUS_SEARCH_LIMIT_DEFAULT, 1, APP_BUS_SEARCH_LIMIT_MAX);
}

/** 路線參數 → route 的列（RouteUID 不分大小寫）；找不到回 40420 */
function appBusRouteParam($name = 'route')
{
    $v = strtoupper(appParamRequired($name, '路線代碼 RouteUID，例如 TPE16111'));
    $row = appBusDb()->row('SELECT * FROM route WHERE route_uid = ?', [$v]);
    if (!$row) {
        appFail(40420, ['what' => '公車路線', 'id' => $v]);
    }
    return $row;
}

/**
 * 子路線與方向參數 → [SubRouteUID, Direction, RouteUID]。同一個 SubRouteUID 有兩個方向時要帶 direction；找不到回 40420
 */
function appBusSubRouteParam($name = 'subroute')
{
    $sub = strtoupper(appParamRequired($name, '子路線代碼 SubRouteUID，例如 TPE157462（見 public_bus_route/detail）'));
    $rows = appBusDb()->all('SELECT DISTINCT direction, route_uid FROM subroute WHERE subroute_uid = ? ORDER BY direction', [$sub]);
    if (!$rows) {
        appFail(40420, ['what' => '公車子路線', 'id' => $sub]);
    }
    $dir = appParam('direction');
    if ($dir === null) {
        if (count($rows) > 1) {
            appFail(40021, ['param' => 'direction', 'detail' => '這個子路線有兩個方向，要帶 direction（0＝去程、1＝返程）']);
        }
        return [$sub, (int) $rows[0]['direction'], $rows[0]['route_uid']];
    }
    foreach ($rows as $r) {
        if ((string) $r['direction'] === $dir) {
            return [$sub, (int) $r['direction'], $r['route_uid']];
        }
    }
    appFail(40020, ['param' => 'direction', 'detail' => '這個子路線的方向只有 ' . implode('、', array_column($rows, 'direction'))]);
}

/** 星期參數：date（YYYY-MM-DD）或 week（0＝星期日 … 6）；都沒給回 [null, null] */
function appBusDateParam()
{
    $date = appParam('date');
    if ($date !== null) {
        $d = DateTime::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Taipei'));
        if (!$d || $d->format('Y-m-d') !== $date) {
            appFail(40020, ['param' => 'date', 'detail' => '格式是 YYYY-MM-DD']);
        }
        holidayBase($date);
        return [(int) $d->format('w'), $date];
    }
    $w = appParam('week');
    if ($w !== null) {
        if (!preg_match('/^[0-6]$/', $w)) {
            appFail(40020, ['param' => 'week', 'detail' => '要是 0～6（0＝星期日）']);
        }
        return [(int) $w, null];
    }
    return [null, null];
}

/** 業者：[scope|operator_id => 列] */
function appBusOperators(array $scopes)
{
    $db = appBusDb();
    $out = [];
    $ph = implode(',', array_fill(0, count($scopes), '?'));
    foreach ($scopes ? $db->all('SELECT * FROM operator WHERE scope IN (' . $ph . ')', array_values($scopes)) : [] as $o) {
        $out[$o['scope'] . '|' . $o['operator_id']] = $o;
    }
    return $out;
}

function appBusOperatorList($scope, $ids, array $ops)
{
    $out = [];
    foreach (array_filter(explode(',', (string) $ids), 'strlen') as $id) {
        $o = $ops[$scope . '|' . $id] ?? null;
        $out[] = ['OperatorID' => $id, 'OperatorName' => $o ? appBusName($o['name_zh'], $o['name_en']) : null,
                  'OperatorCode' => $o['code'] ?? null, 'OperatorPhone' => $o['phone'] ?? null, 'OperatorUrl' => $o['url'] ?? null];
    }
    return $out;
}

/** 路線的基本欄位 */
function appBusRouteBasic(array $r)
{
    return [
        'RouteUID'            => $r['route_uid'],
        'Scope'               => $r['scope'],
        'RouteName'           => appBusName($r['name_zh'], $r['name_en']),
        'DepartureStopName'   => appBusName($r['dep_zh'], $r['dep_en']),
        'DestinationStopName' => appBusName($r['dest_zh'], $r['dest_en']),
        'BusRouteType'        => $r['route_type'] === null ? null : (int) $r['route_type'],
        'OperatorIDs'         => array_values(array_filter(explode(',', (string) $r['operators']), 'strlen')),
    ];
}

/** 站牌的基本欄位 */
function appBusStopBasic(array $s)
{
    return [
        'StopUID'   => $s['stop_uid'],
        'StopID'    => $s['stop_id'],
        'StationID' => $s['station_id'],
        'Scope'     => $s['scope'],
        'StopName'  => appBusName($s['name_zh'], $s['name_en']),
        'Position'  => $s['lat'] === null ? null : ['Lat' => $s['lat'] / 1e5, 'Lon' => $s['lon'] / 1e5],
        'City'      => $s['city'],
    ];
}

/**
 * 上下車限制的 SQL 運算式：1 只能上車、-1 只能下車、0 沒有限制。$q 是 seq 的別名。
 * 只有國道客運才看 StopBoarding，市區公車與一般公路客運每一站都可以上下車（Melix 2026-12-27）：TDX 的標記在這些路線不可信，
 * 臺北、新北連起點站都有標「只可下車」的，同一站位不同路線也互相矛盾（307 的捷運西門站）。
 * 資料庫照存原值（seq.boarding），要判斷能不能上下車的地方一律用這個，不直接讀 boarding
 */
function appBusLimitSql($q)
{
    return "(CASE WHEN $q.boarding IN (1, -1) AND EXISTS (SELECT 1 FROM subroute ls JOIN route lr ON lr.route_uid = ls.route_uid
             WHERE ls.subroute_uid = $q.subroute_uid AND lr.route_type = " . APP_BUS_TYPE_FREEWAY . ") THEN $q.boarding ELSE 0 END)";
}

/** 子路線各變體的站序：'方向|變體' => [[seq, stop_uid, 上下車限制（appBusLimitSql）, StopBoarding 原值], …]（依站序） */
function appBusSubRouteSeq($sub, $dir = null)
{
    $sql = 'SELECT direction, variant, seq, stop_uid, boarding, ' . appBusLimitSql('q') . ' lim FROM seq q WHERE subroute_uid = ?' . ($dir === null ? '' : ' AND direction = ?')
         . ' ORDER BY direction, variant, seq';
    $out = [];
    foreach (appBusDb()->all($sql, $dir === null ? [$sub] : [$sub, $dir]) as $x) {
        $out[$x['direction'] . '|' . $x['variant']][] = [(int) $x['seq'], $x['stop_uid'], (int) $x['lim'], $x['boarding'] === null ? null : (int) $x['boarding']];
    }
    return $out;
}

/** 多個服務日：service_id => 列 */
function appBusServices($db, array $ids)
{
    return array_column($db->allIn('SELECT * FROM service WHERE service_id IN ({in})', $ids), null, 'service_id');
}

/** 多個 StopUID 的站牌列：stop_uid => 列 */
function appBusStops(array $uids)
{
    $out = [];
    foreach (appBusDb()->allIn('SELECT * FROM stop WHERE stop_uid IN ({in})', $uids) as $s) {
        $out[$s['stop_uid']] = $s;
    }
    return $out;
}

/**
 * 即時 API 的網址（經由本站 /api/ 轉發 TDX；規則在 bus_rt_rules.json）。
 * 預估到站：臺北、新北用 RouteUID，其他範圍用 SubRouteUID；車輛到離站一律用 SubRouteUID
 */
function appBusRealtimeUrls($scope, $routeUid, $subUid, $dir)
{
    $rules = busRtRules()['realtime'] ?? [];
    $url = function ($api, $key, $uid) use ($scope, $dir) {
        $filter = $key . " eq '" . $uid . "' and Direction eq " . (int) $dir;
        return '/api/basic' . busTdxPath($api, $scope) . '?$filter=' . rawurlencode($filter) . '&$format=JSON';
    };
    $etaByRoute = in_array($scope, $rules['eta']['by_route_uid'] ?? [], true);
    $nearByRoute = in_array($scope, $rules['near_stop']['by_route_uid'] ?? [], true);
    $out = [
        'EstimatedTimeOfArrival' => $etaByRoute ? $url('EstimatedTimeOfArrival', 'RouteUID', $routeUid) : $url('EstimatedTimeOfArrival', 'SubRouteUID', $subUid),
        'RealTimeNearStop'       => $nearByRoute ? $url('RealTimeNearStop', 'RouteUID', $routeUid) : $url('RealTimeNearStop', 'SubRouteUID', $subUid),
    ];
    if ($etaByRoute) {
        $out['Note'] = '預估到站用 RouteUID 查，會回同一路線其他子路線的站：用 StopUID 對回這個子路線的站序取交集';
    }
    if (in_array($scope, $rules['eta_unobserved'] ?? [], true)) {
        $out['EtaNote'] = $rules['eta_unobserved_note'] ?? null;
    }
    return $out;
}

// ================================================================
// public_bus_route

function actionPublicBusRoute()
{
    appBusGate();
    appDispatch('public_bus_route', [
        'scopes'    => ['appPublicBusRouteScopes', '範圍清單：範圍代碼（RouteUID 的前三碼）、中文名、TDX 路徑、路線數',
                        [], txapiUrl('public_bus_route', 'scopes')],
        'list'      => ['appPublicBusRouteList', '範圍內的路線清單：RouteUID、路線名、起訖站、業者、路線類型',
                        ['scope' => '範圍代碼，可多個（必填，例如 TPE,NWT）'], txapiUrl('public_bus_route', 'list', ['scope' => 'KEE'])],
        'search'    => ['appPublicBusRouteSearch', '路線名搜尋：全形與半形、台與臺視為相同；完全相符排最前，其次是開頭相符，再來是包含',
                        ['q' => '關鍵字（必填，例如 307、藍38）', 'scope' => '範圍代碼，可多個',
                         'limit' => '筆數 1～' . APP_BUS_SEARCH_LIMIT_MAX . '（預設 ' . APP_BUS_SEARCH_LIMIT_DEFAULT . '）'],
                        txapiUrl('public_bus_route', 'search', ['q' => '307', 'scope' => 'TPE'])],
        'detail'    => ['appPublicBusRouteDetail', '單一路線：子路線（方向、共同經營的變體）、首末班（時刻 00–23 時，另給 *Minute 分鐘數）、各站（站序、站名、座標、上下車限制）、官方票價說明、即時 API 網址',
                        ['route' => '路線代碼 RouteUID（必填）'], txapiUrl('public_bus_route', 'detail', ['route' => 'TPE16111'])],
        'timetable' => ['appPublicBusRouteTimetable', '班表與班距：每班的發車時間、服務日；帶 stop 時附該站的時刻（有站間時間的班次）。帶 date 時依星期與特殊日篩選',
                        ['route' => '路線代碼 RouteUID（與 subroute 擇一，兩個都帶回 400）', 'subroute' => '子路線代碼 SubRouteUID', 'direction' => '方向 0／1',
                         'date' => '日期 YYYY-MM-DD（依星期與 SpecialDays 篩選）', 'week' => '星期 0～6（0＝星期日；只依星期篩選）',
                         'stop' => '站牌 StopUID（附每班在這站的時刻；不在這條路線上回 404）'],
                        txapiUrl('public_bus_route', 'timetable', ['route' => 'TPE16111', 'direction' => 1, 'week' => 1])],
    ]);
}

function appPublicBusRouteScopes()
{
    $db = appBusDb();
    $counts = [];
    foreach ($db->all('SELECT scope, COUNT(*) n FROM route GROUP BY scope') as $r) {
        $counts[$r['scope']] = (int) $r['n'];
    }
    $built = [];
    foreach ($db->all('SELECT scope, extracted_at FROM scope') as $r) {
        $built[$r['scope']] = $r['extracted_at'];
    }
    $list = [];
    foreach (busScopes() as $code => $s) {
        $list[] = ['Scope' => $code, 'ScopeName' => $s['name'], 'TdxPath' => $s['path'], 'RouteCount' => $counts[$code] ?? 0,
                   'ExtractedAt' => $built[$code] ?? null];
    }
    appSend(['Scopes' => $list]);
}

function appPublicBusRouteList()
{
    $scopes = appBusScopeParam(true);
    $ph = implode(',', array_fill(0, count($scopes), '?'));
    $rows = appBusDb()->all('SELECT * FROM route WHERE scope IN (' . $ph . ')', $scopes);
    usort($rows, function ($a, $b) {
        return appBusScopeOrder($a['scope']) <=> appBusScopeOrder($b['scope']) ?: strnatcmp($a['name_zh'], $b['name_zh'])
            ?: strcmp($a['route_uid'], $b['route_uid']);
    });
    appSend(['Count' => count($rows), 'Routes' => array_map('appBusRouteBasic', $rows)], ['scope' => $scopes]);
}

function appPublicBusRouteSearch()
{
    $q = appBusQueryParam();
    $scopes = appBusScopeParam();
    $limit = appBusLimitParam();
    $sql = 'SELECT * FROM route' . ($scopes ? ' WHERE scope IN (' . implode(',', array_fill(0, count($scopes), '?')) . ')' : '');
    $hits = [];
    foreach (appBusDb()->all($sql, $scopes) as $r) {
        $rank = appBusMatchRank($r['name_zh'], $q);
        $en = appBusMatchRank($r['name_en'], $q);
        $rank = $rank === null ? $en : ($en === null ? $rank : min($rank, $en));
        if ($rank !== null) {
            $hits[] = [$rank, $r];
        }
    }
    usort($hits, function ($a, $b) {
        return $a[0] <=> $b[0] ?: appBusScopeOrder($a[1]['scope']) <=> appBusScopeOrder($b[1]['scope'])
            ?: strnatcmp($a[1]['name_zh'], $b[1]['name_zh']) ?: strcmp($a[1]['route_uid'], $b[1]['route_uid']);
    });
    $out = [];
    foreach (array_slice($hits, 0, $limit) as $h) {
        $out[] = appBusRouteBasic($h[1]) + ['Match' => ['exact', 'prefix', 'contains'][$h[0]]];
    }
    appSend(['Total' => count($hits), 'Routes' => $out], ['q' => $q, 'scope' => $scopes, 'limit' => $limit]);
}

function appPublicBusRouteDetail()
{
    $r = appBusRouteParam();
    $db = appBusDb();
    $ops = appBusOperators([$r['scope']]);
    $subs = $db->all('SELECT * FROM subroute WHERE route_uid = ? ORDER BY direction, subroute_uid, variant', [$r['route_uid']]);
    $seqs = [];
    $uids = [];
    foreach ($subs as $s) {
        $k = $s['subroute_uid'];
        $seqs[$k] = $seqs[$k] ?? appBusSubRouteSeq($k);
        foreach ($seqs[$k][$s['direction'] . '|' . $s['variant']] ?? [] as $x) {
            $uids[] = $x[1];
        }
    }
    $stops = appBusStops($uids);
    $out = [];
    foreach ($subs as $s) {
        $list = [];
        foreach ($seqs[$s['subroute_uid']][$s['direction'] . '|' . $s['variant']] ?? [] as $x) {
            $st = $stops[$x[1]] ?? null;
            $list[] = ['StopSequence' => $x[0], 'StopUID' => $x[1], 'StopBoarding' => $x[3], 'BoardLimit' => $x[2]]
                    + ($st ? array_diff_key(appBusStopBasic($st), ['StopUID' => 1, 'Scope' => 1]) : ['StopName' => null]);
        }
        $out[] = [
            'SubRouteUID'         => $s['subroute_uid'],
            'Direction'           => (int) $s['direction'],
            'Variant'             => (int) $s['variant'],
            'SubRouteName'        => appBusName($s['name_zh'], $s['name_en']),
            'Operators'           => appBusOperatorList($r['scope'], $s['operators'], $ops),
            // 時刻一律 00–23 時，另給分鐘數（跨午夜時大於等於 1440）
            'FirstBusTime'          => appBusHm(appBusClockMin($s['first_bus'])),
            'FirstBusMinute'        => appBusClockMin($s['first_bus']),
            'LastBusTime'           => appBusHm(appBusClockMin($s['last_bus'])),
            'LastBusMinute'         => appBusClockMin($s['last_bus']),
            'HolidayFirstBusTime'   => appBusHm(appBusClockMin($s['holiday_first_bus'])),
            'HolidayFirstBusMinute' => appBusClockMin($s['holiday_first_bus']),
            'HolidayLastBusTime'    => appBusHm(appBusClockMin($s['holiday_last_bus'])),
            'HolidayLastBusMinute'  => appBusClockMin($s['holiday_last_bus']),
            'Stops'               => $list,
            'RealTime'            => appBusRealtimeUrls($r['scope'], $r['route_uid'], $s['subroute_uid'], $s['direction']),
        ];
    }
    $text = $db->row('SELECT * FROM fare_text WHERE route_uid = ?', [$r['route_uid']]);
    appSend([
        'Route'     => appBusRouteBasic($r) + ['Operators' => appBusOperatorList($r['scope'], $r['operators'], $ops)],
        'Fare'      => appBusFareText($text) + ['Detail' => txapiUrl('public_bus_fare', 'route', ['route' => $r['route_uid']])],
        'SubRoutes' => $out,
        'Note'      => 'Variant：同一子路線同方向、共同經營但站序不同時分開列（依業者排序，0 起算）。StopBoarding：0＝可上下車、1＝只能上車、-1＝只能下車（TDX 原值）；能不能上下車看 BoardLimit（值的意思相同，只有國道客運會有限制，其他路線一律 0）。'
                     . 'RealTime 是即時 API 的網址（本站 /api/ 轉發 TDX），回應用 StopUID 對回 Stops',
    ]);
}

/** 官方票價說明原文 */
function appBusFareText($row)
{
    return [
        'TicketPriceDescription'    => appBusName($row['ticket_zh'] ?? null, $row['ticket_en'] ?? null),
        'FareBufferZoneDescription' => appBusName($row['buffer_zh'] ?? null, $row['buffer_en'] ?? null),
    ];
}

/** 服務日在這天（$date）或這種日子（$week：0～6，7＝例假日）是否營運。例假日看國定假日旗標（NationalHolidays），沒有這個旗標的用星期日；ServiceTag 不判斷 */
function appBusServiceOn(array $svc, $week, $date)
{
    if ($date !== null) {
        $on = null;
        foreach ((array) json_decode((string) $svc['special'], true) as $sp) {
            $hit = in_array($date, (array) ($sp['Dates'] ?? []), true);
            $p = $sp['DatePeriod'] ?? null;
            if (!$hit && $p && isset($p['StartDate'], $p['EndDate'])) {
                $hit = substr($p['StartDate'], 0, 10) <= $date && $date <= substr($p['EndDate'], 0, 10);
            }
            if ($hit) {
                $st = (int) ($sp['ServiceStatus'] ?? -1);
                if ($st === 0) {
                    return false;   // 停駛優先
                }
                if ($st === 1) {
                    $on = true;
                }
            }
        }
        if ($on) {
            return true;
        }
    }
    if ($week === HOLIDAY_WEEK) {
        if (isset($svc['holidays'])) {
            return (int) $svc['holidays'] === 1;
        }
        $week = 0;
    }
    return $svc['weekmask'] !== null && (((int) $svc['weekmask']) >> $week & 1) === 1;
}

/** 服務日的回傳格式 */
function appBusServiceOut(array $svc)
{
    $days = [];
    for ($w = 0; $w < 7; $w++) {
        if ($svc['weekmask'] !== null && (((int) $svc['weekmask']) >> $w & 1)) {
            $days[] = $w;
        }
    }
    return [
        'ServiceID'        => $svc['service_id'],
        'Weeks'            => $days,
        'NationalHolidays' => $svc['holidays'] === null ? null : (int) $svc['holidays'],
        'ServiceTag'       => $svc['tag'],
        'SpecialDays'      => json_decode((string) $svc['special'], true),
    ];
}

function appPublicBusRouteTimetable()
{
    $db = appBusDb();
    if (appParam('subroute') !== null && appParam('route') !== null) {
        appFail(40020, ['param' => 'route／subroute', 'detail' => '只能帶其中一個']);
    }
    if (appParam('subroute') !== null) {
        [$sub, $dir] = appBusSubRouteParam();
        $where = 'subroute_uid = ? AND direction = ?';
        $args = [$sub, $dir];
    } else {
        $r = appBusRouteParam();
        $where = 'subroute_uid IN (SELECT subroute_uid FROM subroute WHERE route_uid = ?)';
        $args = [$r['route_uid']];
        $dir = appParam('direction');
        if ($dir !== null) {
            if ($dir !== '0' && $dir !== '1') {
                appFail(40020, ['param' => 'direction', 'detail' => '要是 0 或 1']);
            }
            $where .= ' AND direction = ?';
            $args[] = (int) $dir;
        }
    }
    [$week, $date] = appBusDateParam();
    $stopUid = appParam('stop');
    $stopUid = $stopUid === null ? null : strtoupper($stopUid);

    $subs = $db->all('SELECT * FROM subroute WHERE ' . $where . ' ORDER BY direction, subroute_uid, variant', $args);
    $trips = $db->all('SELECT * FROM trip WHERE ' . $where . ' ORDER BY dep', $args);
    $freqs = $db->all('SELECT * FROM freq WHERE ' . $where . ' ORDER BY start_min', $args);
    $svcs = appBusServices($db, array_merge(array_column($trips, 'service_id'), array_column($freqs, 'service_id')));
    $on = function ($sid) use ($svcs, $week, $date) {
        return $week === null || (isset($svcs[$sid]) && appBusServiceOn($svcs[$sid], holidayDayType($week), $date));
    };
    // 站間偏移
    $offsets = [];
    foreach ($db->allIn('SELECT * FROM trip_offset WHERE offset_id IN ({in})', array_filter(array_column($trips, 'offset_id'), 'strlen')) as $o) {
        $offsets[$o['offset_id']] = json_decode($o['stops'], true);
    }
    // 這站在各變體的站序（同一站出現多次時取第一次）
    $stopSeq = [];
    if ($stopUid !== null) {
        foreach ($db->all('SELECT subroute_uid, direction, variant, MIN(seq) s FROM seq WHERE stop_uid = ? GROUP BY 1, 2, 3', [$stopUid]) as $x) {
            $stopSeq[$x['subroute_uid'] . '|' . $x['direction'] . '|' . $x['variant']] = (int) $x['s'];
        }
        if (!$stopSeq) {
            appFail(40420, ['what' => '站牌', 'id' => $stopUid]);
        }
    }

    if ($stopUid !== null) {
        $inRoute = array_filter($subs, function ($s) use ($stopSeq) {
            return isset($stopSeq[$s['subroute_uid'] . '|' . $s['direction'] . '|' . $s['variant']]);
        });
        if (!$inRoute) {
            appFail(40420, ['what' => '這條路線（方向）上的站牌', 'id' => $stopUid]);
        }
    }
    $out = [];
    $usedSvc = [];
    foreach ($subs as $s) {
        $k = $s['subroute_uid'] . '|' . $s['direction'] . '|' . $s['variant'];
        $out[$k] = ['SubRouteUID' => $s['subroute_uid'], 'Direction' => (int) $s['direction'], 'Variant' => (int) $s['variant'],
                    'SubRouteName' => appBusName($s['name_zh'], $s['name_en'])]
                 + ($stopUid !== null ? ['StopSequence' => $stopSeq[$k] ?? null] : [])
                 + ['HasStopTimes' => false, 'Trips' => [], 'Frequencies' => []];
    }
    $usedOff = [];
    $anyStopTimes = false;
    foreach ($trips as $t) {
        $k = $t['subroute_uid'] . '|' . $t['direction'] . '|' . $t['variant'];
        if (!isset($out[$k]) || !$on($t['service_id'])) {
            continue;
        }
        $usedSvc[$t['service_id']] = true;
        $dep = (int) $t['dep'];
        $row = ['DepartureTime' => appBusHm($dep), 'DepartureMinute' => $dep, 'ServiceID' => $t['service_id'], 'OperatorID' => $t['operator_id'],
                'TripID' => $t['trip_id'], 'IsLowFloor' => $t['low_floor'] === null ? null : (bool) $t['low_floor'],
                'FirstStopSequence' => $t['first_seq'] === null ? null : (int) $t['first_seq'], 'OffsetID' => $t['offset_id']];
        if ($t['offset_id'] !== null) {
            $usedOff[$t['offset_id']] = true;
            // 有站間時間（各站時刻推算得出來）：前端據此決定班表要不要給「本站」時刻切換
            if (!empty($offsets[$t['offset_id']])) {
                $out[$k]['HasStopTimes'] = true;
                $anyStopTimes = true;
            }
        }
        if ($stopUid !== null) {
            $row['StopTime'] = null;
            $seq = $stopSeq[$k] ?? null;
            foreach ($seq === null ? [] : ($offsets[$t['offset_id']] ?? []) as $p) {
                if ($p[0] === $seq) {
                    $a = $dep + $p[1];
                    $d = $dep + ($p[2] ?? $p[1]);
                    $row['StopTime'] = ['ArrivalTime' => appBusHm($a), 'ArrivalMinute' => $a, 'DepartureTime' => appBusHm($d), 'DepartureMinute' => $d];
                    break;
                }
            }
        }
        $out[$k]['Trips'][] = $row;
    }
    foreach ($freqs as $f) {
        $k = $f['subroute_uid'] . '|' . $f['direction'] . '|' . $f['variant'];
        if (!isset($out[$k]) || !$on($f['service_id'])) {
            continue;
        }
        $usedSvc[$f['service_id']] = true;
        $out[$k]['Frequencies'][] = ['StartTime' => appBusHm($f['start_min']), 'StartMinute' => (int) $f['start_min'],
                                     'EndTime' => appBusHm($f['end_min']), 'EndMinute' => (int) $f['end_min'],
                                     'MinHeadwayMins' => $f['min_headway'] === null ? null : (int) $f['min_headway'],
                                     'MaxHeadwayMins' => $f['max_headway'] === null ? null : (int) $f['max_headway'],
                                     'ServiceID' => $f['service_id'], 'OperatorID' => $f['operator_id']];
    }
    $services = [];
    $unjudged = false;
    foreach (array_keys($usedSvc) as $sid) {
        $services[] = appBusServiceOut($svcs[$sid]);
        $unjudged = $unjudged || (!empty($svcs[$sid]['holidays']) && $date === null) || $svcs[$sid]['tag'] !== null;
    }
    $pat = [];
    foreach (array_keys($usedOff) as $id) {
        $pat[$id] = $offsets[$id] ?? null;
    }
    $notes = ['Trips 依發車時間排序（DepartureMinute 是 0～1439）。OffsetPatterns：[[站序, 相對起站的分鐘], …] 或 [站序, 到站分鐘, 離站分鐘]；沒有 OffsetID 的班次只有起站時間，不推算',
              'HasStopTimes：這個子路線（變體）至少一班有站間時間，推算得出各站時刻（最上層的 HasStopTimes＝任一子路線有）；某一站有沒有時刻還要看 OffsetPatterns 有沒有那個站序'];
    if ($week !== null && $unjudged) {
        $notes[] = $date === null ? '有服務日帶國定假日旗標（NationalHolidays）或 ServiceTag：只給星期時只依星期篩選，要看例假日請帶 date' : '有服務日帶 ServiceTag：篩選時不看，只依星期、例假日與 SpecialDays';
    }
    appSend(['HasStopTimes' => $anyStopTimes, 'SubRoutes' => array_values($out), 'Services' => $services, 'OffsetPatterns' => (object) $pat, 'Notes' => $notes],
            ['week' => $week, 'date' => $date, 'stop' => $stopUid, 'holiday' => holidayOn($date)]);
}

// ================================================================
// public_bus_stop

function actionPublicBusStop()
{
    appBusGate();
    appDispatch('public_bus_stop', [
        'search' => ['appPublicBusStopSearch', '站名搜尋：以站位（同範圍、同 StationID）為單位，附旗下各 StopUID；全形與半形、台與臺視為相同',
                     ['q' => '關鍵字（必填，至少 ' . max(1, (int) APP_BUS_STOP_QUERY_MIN) . ' 個字）', 'scope' => '範圍代碼，可多個',
                      'limit' => '站位數 1～' . APP_BUS_SEARCH_LIMIT_MAX . '（預設 ' . APP_BUS_SEARCH_LIMIT_DEFAULT . '）'],
                     txapiUrl('public_bus_stop', 'search', ['q' => '市政府', 'scope' => 'TPE'])],
        'detail' => ['appPublicBusStopDetail', '站牌與經過的路線：子路線、方向、站序、往哪裡（該子路線的最後一站）',
                     ['stop' => '站牌 StopUID，可多個（必填，最多 ' . APP_BUS_SEARCH_LIMIT_MAX . ' 個）'],
                     txapiUrl('public_bus_stop', 'detail', ['stop' => 'TPE15325'])],
        'station' => ['appPublicBusStopStation', '站位合併：同一範圍、同一 StationID 的所有站牌與經過路線（無 StationID 時只回該站）',
                     ['stop' => '站牌 StopUID（與 station 二選一）',
                      'station' => 'StationID（要一起帶 scope，StationID 只在範圍內唯一）',
                      'scope' => '範圍代碼（帶 station 時必填，只一個）'],
                     txapiUrl('public_bus_stop', 'station', ['stop' => 'TPE15325'])],
        'nearby' => ['appPublicBusStopNearby', '附近站位：同範圍、同 StationID 的站牌歸成一個站位，依最近站牌的距離由近到遠，附旗下各 StopUID',
                     ['lat' => '緯度（必填）', 'lon' => '經度（必填）',
                      'radius' => '半徑公尺 1～' . APP_BUS_NEARBY_RADIUS_MAX . '（預設 ' . APP_BUS_NEARBY_RADIUS_DEFAULT . '）',
                      'limit' => '站位數 1～' . APP_BUS_SEARCH_LIMIT_MAX . '（預設 ' . APP_BUS_SEARCH_LIMIT_DEFAULT . '）'],
                     txapiUrl('public_bus_stop', 'nearby', ['lat' => '25.0478', 'lon' => '121.5170', 'radius' => 300])],
        'nearest' => ['appPublicBusStopNearest', '最近的站位：不必知道半徑，直線距離 ' . APP_NEAREST_MAX_METERS . ' 公尺內由近到遠；超過就沒有（Total 0）',
                      ['lat' => '緯度（必填）', 'lon' => '經度（必填）',
                       'limit' => '站位數 1～' . APP_BUS_SEARCH_LIMIT_MAX . '（預設 ' . APP_BUS_SEARCH_LIMIT_DEFAULT . '；只列最近一圈半徑內的）'],
                      txapiUrl('public_bus_stop', 'nearest', ['lat' => '25.0478', 'lon' => '121.5170', 'limit' => 3])],
    ]);
}

function appPublicBusStopSearch()
{
    $q = appBusQueryParam();
    // 一個字符合的站牌太多，找不到要的那一站（Melix 2027-01-02）；路線名不限（1、藍1）
    $min = max(1, (int) APP_BUS_STOP_QUERY_MIN);
    if (mb_strlen($q) < $min) {
        appFail(40020, ['param' => 'q', 'detail' => "站名至少要 {$min} 個字（空白不算）"], ['min' => $min]);
    }
    $scopes = appBusScopeParam();
    $limit = appBusLimitParam();
    $first = appBusScopeParam(false, 'first');
    appSend(appBusStopSearch($q, $scopes, $limit, $first), ['q' => $q, 'scope' => $scopes, 'first' => $first, 'limit' => $limit]);
}

/** 站名搜尋：$q 是 appBusNorm 正規化後的關鍵字，$scopes 空陣列＝全部，$first：所在地在這些縣市的依序排最前面（不排除其他的）。回 ['Total', 'Groups'] */
function appBusStopSearch($q, array $scopes, $limit, array $first = [])
{
    // name_key 已依 busNameNorm 正規化（q 也是），LIKE 的 % _ \ 要跳脫
    $args = ['%' . addcslashes($q, '%_\\') . '%'];
    $sql = "SELECT stop_uid, scope, station_id, name_zh, name_en, city FROM stop WHERE name_key LIKE ? ESCAPE '\\'";
    if ($scopes) {
        $sql .= ' AND scope IN (' . implode(',', array_fill(0, count($scopes), '?')) . ')';
        $args = array_merge($args, $scopes);
    }
    // 先依站位（範圍＋StationID，鍵同 appBusStationsOf）分組再取 limit；站位的相符程度取旗下站牌最好的，縣市看代碼最前面的站牌。
    // 關鍵字很短時（兩個英文字母）符合的有好幾萬支：一支一支讀，每個站位只記排序要用的這幾項
    $found = [];
    appBusDb()->each($sql, $args, function ($s) use ($q, &$found) {
        $r = appBusMatchRank($s['name_zh'], $q);
        $en = appBusMatchRank($s['name_en'], $q);
        $r = $r === null ? $en : ($en === null ? $r : min($r, $en));
        if ($r === null) {
            return;
        }
        $key = appBusStationsOf([$s])[0]['key'];
        $g = $found[$key] ?? null;
        $head = $g === null || strcmp($s['stop_uid'], $g[1]) < 0;
        $found[$key] = [$g === null ? $r : min($r, $g[0]), $head ? $s['stop_uid'] : $g[1], $head ? $s['city'] ?? $s['scope'] : $g[2], $s['scope']];
    });
    $total = count($found);
    // 站位的 StopUIDs、名稱、座標用旗下全部站牌（不只名稱符合的那幾個）
    // 加速：排序先看縣市、相符程度、範圍順序，這幾項不用補站牌就知道。依這幾項分桶、桶依序排，
    // 只把排得進前 limit 名的桶補成旗下全部站牌、算名稱再排（桶內順序要看補完的名稱與站牌數），結果和全部補完再排相同
    $buckets = [];
    foreach ($found as $key => list($rank, $uid, $city, $scope)) {
        $near = array_search($city, $first, true);
        $buckets[($near === false ? count($first) : $near) . '|' . $rank . '|' . appBusScopeOrder($scope)][$key] = $uid;
    }
    unset($found);
    uksort($buckets, function ($a, $b) {
        return array_map('intval', explode('|', $a)) <=> array_map('intval', explode('|', $b));
    });
    $order = function ($a, $b) {
        $na = $a['basic']['StationName']['Zh_tw'];
        $nb = $b['basic']['StationName']['Zh_tw'];
        return mb_strlen($na) <=> mb_strlen($nb) ?: strcmp($na, $nb) ?: $b['size'] <=> $a['size'] ?: strcmp($a['key'], $b['key']);
    };
    $groups = [];
    foreach ($buckets as $k => $list) {
        if (count($groups) >= $limit) {
            break;
        }
        // 同一桶可能有上萬個站位：分批補站牌，每一批只留排得進名額的
        $best = [];
        foreach (array_chunk($list, 500, true) as $chunk) {
            foreach (appBusExpandStations(appBusStationsOf(appBusDb()->allIn('SELECT * FROM stop WHERE stop_uid IN ({in})', array_values($chunk)))) as $g) {
                $best[] = ['key' => $g['key'], 'size' => count($g['stops']), 'rank' => (int) explode('|', $k)[1], 'basic' => appBusStationBasic($g)];
            }
            usort($best, $order);
            $best = array_slice($best, 0, $limit - count($groups));
        }
        array_push($groups, ...$best);
    }
    $out = [];
    foreach ($groups as $g) {
        $out[] = $g['basic'] + ['Match' => ['exact', 'prefix', 'contains'][$g['rank']]];
    }
    return ['Total' => $total, 'Groups' => $out];
}

/** 名稱裡有 $name 的站牌，同名、同縣市又靠在一起（同一格，約 300 公尺）的算一筆：['StationName', 'City', 'Position', 'Size'（站牌數）]。找地點用（place.php），不必組成站位 */
function appBusStopNamed($name)
{
    $q = appBusNorm($name);
    if ($q === '') {
        return [];
    }
    $rows = appBusDb()->all("SELECT name_zh, MIN(name_en) AS name_en, COALESCE(city, scope) AS city, AVG(lat) AS lat, AVG(lon) AS lon, COUNT(*) AS n FROM stop
                             WHERE name_key LIKE ? ESCAPE '\\' AND lat IS NOT NULL AND lon IS NOT NULL GROUP BY name_zh, COALESCE(city, scope), lat / 300, lon / 300 ORDER BY MIN(stop_uid)",
                            ['%' . addcslashes($q, '%_\\') . '%']);
    return array_map(function ($r) {
        return ['StationName' => appBusName($r['name_zh'], $r['name_en']), 'City' => $r['city'], 'Position' => ['Lat' => $r['lat'] / 1e5, 'Lon' => $r['lon'] / 1e5], 'Size' => (int) $r['n']];
    }, $rows);
}

/**
 * 站牌列依站位分組：站位鍵是範圍＋StationID（StationID 只在範圍內唯一）；
 * 沒有 StationID（null、空字串或 0，如連江、金門部分站）的站牌各自算一個站位。
 * 回 [['key' => …, 'scope' => …, 'station_id' => string|null, 'stops' => [列…]], …]（站牌依 stop_uid 排序）
 */
function appBusStationsOf(array $stopRows)
{
    $out = [];
    foreach ($stopRows as $s) {
        $sid = $s['station_id'];
        $has = $sid !== null && $sid !== '' && (string) $sid !== '0';
        $key = $has ? $s['scope'] . ':' . $sid : 'stop:' . $s['stop_uid'];
        if (!isset($out[$key])) {
            $out[$key] = ['key' => $key, 'scope' => $s['scope'], 'station_id' => $has ? (string) $sid : null, 'stops' => []];
        }
        $out[$key]['stops'][$s['stop_uid']] = $s;
    }
    foreach ($out as &$g) {
        ksort($g['stops'], SORT_STRING);
        $g['stops'] = array_values($g['stops']);
    }
    unset($g);
    return array_values($out);
}

/**
 * 把站位補成旗下全部站牌（搜尋、附近只找到站位的部分站牌時，例如同站位不同名、半徑外的站牌）：
 * 依範圍分批查 scope＋station_id；沒有 StationID 的站位不動
 */
function appBusExpandStations(array $groups)
{
    $want = [];
    foreach ($groups as $i => $g) {
        if ($g['station_id'] !== null) {
            $want[$g['scope']][$g['station_id']][] = $i;
        }
    }
    $db = appBusDb();
    foreach ($want as $scope => $ids) {
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $chunk = array_map('strval', $chunk);
            $rows = $db->all('SELECT * FROM stop WHERE scope = ? AND station_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                             array_merge([$scope], $chunk));
            $by = [];
            foreach ($rows as $r) {
                $by[(string) $r['station_id']][$r['stop_uid']] = $r;
            }
            foreach ($chunk as $sid) {
                if (empty($by[$sid])) {
                    continue;
                }
                ksort($by[$sid], SORT_STRING);
                foreach ($ids[$sid] as $i) {
                    $groups[$i]['stops'] = array_values($by[$sid]);
                }
            }
        }
    }
    return $groups;
}

/**
 * 站位的共同欄位：名稱取旗下站牌最常見的中文名（同數取最短、再取字典序），英文名取同一個站牌的；
 * 座標取有座標的站牌平均（都沒有時 null）；City 取旗下站牌最常見的縣市
 */
function appBusStationBasic(array $g)
{
    $count = [];
    $cities = [];
    foreach ($g['stops'] as $s) {
        $count[$s['name_zh']] = ($count[$s['name_zh']] ?? 0) + 1;
        if ($s['city'] !== null && $s['city'] !== '') {
            $cities[$s['city']] = ($cities[$s['city']] ?? 0) + 1;
        }
    }
    $names = array_keys($count);
    usort($names, function ($a, $b) use ($count) {
        return $count[$b] <=> $count[$a] ?: mb_strlen($a) <=> mb_strlen($b) ?: strcmp($a, $b);
    });
    $nameZh = $names[0];
    $nameEn = null;
    foreach ($g['stops'] as $s) {
        if ($s['name_zh'] === $nameZh && $s['name_en'] !== null && $s['name_en'] !== '') {
            $nameEn = $s['name_en'];
            break;
        }
    }
    $pos = array_filter($g['stops'], function ($s) {
        return $s['lat'] !== null && $s['lon'] !== null;
    });
    $city = null;
    if ($cities) {
        arsort($cities);
        $city = array_key_first($cities);
    }
    return [
        'Scope'       => $g['scope'],
        'StationID'   => $g['station_id'],
        'StationName' => appBusName($nameZh, $nameEn),
        'Position'    => $pos ? ['Lat' => round(array_sum(array_column($pos, 'lat')) / count($pos) / 1e5, 5),
                                 'Lon' => round(array_sum(array_column($pos, 'lon')) / count($pos) / 1e5, 5)] : null,
        'StopUIDs'    => array_column($g['stops'], 'stop_uid'),
        'City'        => $city,
    ];
}

function appPublicBusStopDetail()
{
    $uids = appParamList('stop');
    if (!$uids) {
        appFail(40021, ['param' => 'stop', 'detail' => '站牌 StopUID，可多個，例如 TPE15325,TPE15326']);
    }
    if (count($uids) > APP_BUS_SEARCH_LIMIT_MAX) {
        appFail(40020, ['param' => 'stop', 'detail' => '最多 ' . APP_BUS_SEARCH_LIMIT_MAX . ' 個']);
    }
    appSend(['Stops' => appBusStopDetailList($uids),
             'Note' => 'Headsign 是該子路線（變體）的最後一站；IsLastStop＝這站就是終點（只能下車）']);
}

/** 多個 StopUID 的明細（基本欄位＋經過路線）；找不到站牌回 40420 */
function appBusStopDetailList(array $uids)
{
    $db = appBusDb();
    $stops = appBusStops($uids);
    $out = [];
    $routes = [];
    foreach ($uids as $uid) {
        if (!isset($stops[$uid])) {
            appFail(40420, ['what' => '站牌', 'id' => $uid]);
        }
        $list = [];
        $rows = $db->all('SELECT q.subroute_uid, q.direction, q.variant, q.seq, q.boarding, ' . appBusLimitSql('q') . ' lim, s.route_uid, s.name_zh, s.name_en
                          FROM seq q JOIN subroute s ON s.subroute_uid = q.subroute_uid AND s.direction = q.direction AND s.variant = q.variant
                          WHERE q.stop_uid = ? ORDER BY s.route_uid, q.direction, q.subroute_uid, q.variant, q.seq', [$uid]);
        foreach ($rows as $x) {
            $routes[$x['route_uid']] = $routes[$x['route_uid']] ?? $db->row('SELECT * FROM route WHERE route_uid = ?', [$x['route_uid']]);
            $last = $db->row('SELECT t.name_zh, t.name_en, q.seq FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid
                              WHERE q.subroute_uid = ? AND q.direction = ? AND q.variant = ? ORDER BY q.seq DESC LIMIT 1',
                             [$x['subroute_uid'], $x['direction'], $x['variant']]);
            $r = $routes[$x['route_uid']];
            $list[] = ['RouteUID' => $x['route_uid'], 'RouteName' => $r ? appBusName($r['name_zh'], $r['name_en']) : null,
                       'SubRouteUID' => $x['subroute_uid'], 'Direction' => (int) $x['direction'], 'Variant' => (int) $x['variant'],
                       'SubRouteName' => appBusName($x['name_zh'], $x['name_en']), 'StopSequence' => (int) $x['seq'],
                       'StopBoarding' => $x['boarding'] === null ? null : (int) $x['boarding'], 'BoardLimit' => (int) $x['lim'],
                       'Headsign' => $last ? appBusName($last['name_zh'], $last['name_en']) : null,
                       'IsLastStop' => $last && (int) $last['seq'] === (int) $x['seq']];
        }
        usort($list, function ($a, $b) {
            return strnatcmp($a['RouteName']['Zh_tw'] ?? '', $b['RouteName']['Zh_tw'] ?? '') ?: strcmp($a['RouteUID'], $b['RouteUID'])
                ?: $a['Direction'] <=> $b['Direction'] ?: strcmp($a['SubRouteUID'], $b['SubRouteUID']) ?: $a['Variant'] <=> $b['Variant'];
        });
        $out[] = appBusStopBasic($stops[$uid]) + ['Routes' => $list];
    }
    return $out;
}

/**
 * 站位合併：同一範圍、同一 StationID 的所有站牌與經過路線。
 * StationID 只在範圍內唯一（部分範圍是小數字編號），合併鍵是 scope + station_id；
 * 站牌沒有 StationID（null 或 0，如 LIE、KIN 部分站）時只回該站，StationID 回 null。
 */
function appPublicBusStopStation()
{
    $db = appBusDb();
    $stop = appParam('stop');
    $station = appParam('station');
    if (($stop === null) === ($station === null)) {
        appFail(40021, ['param' => 'stop', 'detail' => 'stop（StopUID）與 station（StationID，要帶 scope）二選一']);
    }
    if ($stop !== null) {
        $row = $db->row('SELECT * FROM stop WHERE stop_uid = ?', [strtoupper($stop)]);
        if (!$row) {
            appFail(40420, ['what' => '站牌', 'id' => strtoupper($stop)]);
        }
        $scope = $row['scope'];
        $stationId = $row['station_id'];
    } else {
        $scopes = appBusScopeParam(true);
        if (count($scopes) > 1) {
            appFail(40020, ['param' => 'scope', 'detail' => 'StationID 只在範圍內唯一，scope 只能帶一個']);
        }
        $scope = $scopes[0];
        $stationId = $station;
        if ($stationId === '0') {
            appFail(40020, ['param' => 'station', 'detail' => 'StationID 0 表示沒有站位，請改用 stop（StopUID）查詢']);
        }
    }
    $hasStation = $stationId !== null && $stationId !== '' && $stationId !== '0' && $stationId !== 0;
    if ($hasStation) {
        $uids = array_column($db->all('SELECT stop_uid FROM stop WHERE scope = ? AND station_id = ? ORDER BY stop_uid',
                                      [$scope, (string) $stationId]), 'stop_uid');
        if (!$uids) {
            appFail(40420, ['what' => '站位', 'id' => $scope . ':' . $stationId]);
        }
    } else {
        $uids = [$row['stop_uid']];
    }
    appSend([
        'Scope' => $scope,
        'StationID' => $hasStation ? (string) $stationId : null,
        'Stops' => appBusStopDetailList($uids),
        'Note' => '同一範圍、同一 StationID 的站牌合併；StationID 為 null 表示該站沒有 StationID，只回單站。'
                . 'Headsign 是該子路線（變體）的最後一站；IsLastStop＝這站就是終點（只能下車）',
    ], ['stop' => $stop, 'station' => $station, 'scope' => $scope]);
}

function appPublicBusStopNearby()
{
    list($lat, $lon) = appBusLatLonParam();
    $radius = appParamInt('radius', APP_BUS_NEARBY_RADIUS_DEFAULT, 1, APP_BUS_NEARBY_RADIUS_MAX);
    $limit = appBusLimitParam();
    appSend(appBusStationsNear($lat, $lon, $radius, $limit), ['lat' => $lat, 'lon' => $lon, 'radius' => $radius, 'limit' => $limit]);
}

/** 半徑一圈一圈放大，有站就停：市區只查一小塊，偏遠地方才查到上限 */
function appPublicBusStopNearest()
{
    list($lat, $lon) = appBusLatLonParam();
    $limit = appBusLimitParam();
    list($r, $radius, $max) = appBusStationsNearest($lat, $lon, $limit);
    appSend($r, ['lat' => $lat, 'lon' => $lon, 'radius' => $radius, 'max' => $max, 'limit' => $limit]);
}

/** 最近的站位（stop/nearest 與 app_trip/plan 共用）。回 [appBusStationsNear 的結果, 用到的半徑, 半徑上限] */
function appBusStationsNearest($lat, $lon, $limit)
{
    $max = max(1, (int) APP_NEAREST_MAX_METERS);
    $radius = min($max, 500);
    $r = appBusStationsNear($lat, $lon, $radius, $limit);
    while (!$r['Total'] && $radius < $max) {
        $radius = min($max, $radius * 2);
        $r = appBusStationsNear($lat, $lon, $radius, $limit);
    }
    return [$r, $radius, $max];
}

/** lat、lon 參數 → [緯度, 經度] */
function appBusLatLonParam()
{
    $lat = appParamRequired('lat', '緯度，例如 25.0478');
    $lon = appParamRequired('lon', '經度，例如 121.5170');
    foreach (['lat' => [$lat, -90, 90], 'lon' => [$lon, -180, 180]] as $n => $v) {
        if (!is_numeric($v[0]) || (float) $v[0] < $v[1] || (float) $v[0] > $v[2]) {
            appFail(40020, ['param' => $n, 'detail' => '要是 ' . $v[1] . '～' . $v[2] . ' 的數字']);
        }
    }
    return [(float) $lat, (float) $lon];
}

/** 座標半徑內的站位，由近到遠：['Total' => 站位數, 'StopTotal' => 站牌數, 'Stations' => 前 limit 個] */
function appBusStationsNear($lat, $lon, $radius, $limit)
{
    $dLat = $radius / 111320;
    $dLon = $radius / (111320 * max(0.01, cos(deg2rad($lat))));
    $rows = appBusDb()->all('SELECT * FROM stop WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?',
                            [(int) floor(($lat - $dLat) * 1e5), (int) ceil(($lat + $dLat) * 1e5), (int) floor(($lon - $dLon) * 1e5), (int) ceil(($lon + $dLon) * 1e5)]);
    $hits = [];
    foreach ($rows as $s) {
        $d = appBusDistance($lat, $lon, $s['lat'] / 1e5, $s['lon'] / 1e5);
        if ($d <= $radius) {
            $hits[] = [$d, $s];
        }
    }
    // 先依站位分組再取 limit：站位的距離取旗下最近的站牌，由近到遠，超過 limit 的不回
    $dist = [];
    foreach ($hits as $h) {
        $dist[$h[1]['stop_uid']] = $h[0];
    }
    $groups = [];
    foreach (appBusStationsOf(array_column($hits, 1)) as $g) {
        $g['distance'] = min(array_map(function ($s) use ($dist) {
            return $dist[$s['stop_uid']];
        }, $g['stops']));
        $groups[] = $g;
    }
    usort($groups, function ($a, $b) {
        return $a['distance'] <=> $b['distance'] ?: strcmp($a['key'], $b['key']);
    });
    // 回傳的站位補成旗下全部站牌（半徑外的也列；Distance 仍是半徑內最近的那個）
    $out = [];
    foreach (appBusExpandStations(array_slice($groups, 0, $limit)) as $g) {
        $out[] = appBusStationBasic($g) + ['Distance' => (int) round($g['distance'])];
    }
    return ['Total' => count($groups), 'StopTotal' => count($hits), 'Stations' => $out];
}

/** 兩點距離（公尺） */
function appBusDistance($lat1, $lon1, $lat2, $lon2)
{
    $r = 6371000;
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $a = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}
