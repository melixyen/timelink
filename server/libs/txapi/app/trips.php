<?php
/**
 * app_trip/trips：首頁的旅程查詢。鐵路與公車一起找，每個方案都是同一種格式（和 app_trip/journeys 的方案相同，公車段多一些欄位），
 * 前端用同一套畫面列出來。參數沿用 journeys（星期、時刻或時段、以出發或抵達為準、排序、不搭的列車），多了 use（選用的交通工具）與公車的站牌範圍。
 *
 * 起訖與路由字串是同一套寫法（route.php）：
 *   TRA-1000                 車站（StationUID）
 *   STOP-TPE12345            站牌（StopUID）
 *   BUS-TPE-2219             站位（縣市＋StationID，同一個地點的幾支站牌）；同一個地方登記成好幾個站位時接著寫：BUS-TPE-1793-NWT-50041
 *   GEO-2504780-12151700     座標（乘以十萬的整數），可再接 -<半徑公尺>
 *   *_text                   只有文字：同名的車站、站牌一起比，兩端一起挑（place.php）；可以用 *_scope 帶每個縣市的可能性
 *
 * 怎麼找看兩端是什麼、選了哪些交通工具（appTripsCompute），沒選的完全不跑。找到的合在一起重新標籤、排序：
 *   兩端都是車站   journeys 的結果一模一樣；鐵路明顯很慢時（appTripsRailSlow）另外補比最快的鐵路還快 APP_TRIPS_BUS_FASTER 分鐘以上、有搭公車的（appTripsSweep，另外計數），
 *                  和最多一種比列出的都便宜、轉乘也更少的（appTripsCheaper）；
 *                  鐵路到不了時公車照列
 *   一端是站牌或座標   鐵路和公車放在一起找（appTripsSweep → tripnet.php），加上公車直達或轉乘一次的（appTripsBus），兩種各至少留一種
 *   只選公車       appTripsBus：先找指定的站牌，沒有路線或沒有車才放寬到 APP_BUS_OD_WIDEN_METERS 公尺內的站牌
 *   國道客運幹線   兩端生活圈不同又不相鄰、有選公車時，另外從國道客運反推（coach.php）。原來的方案都照列，只多加一種有好處的；trunk=coach 只列這一類，一條路線一種
 *   不搭國道客運   extra 含 4（Melix 2026-12-30）：不找國道客運幹線，其他找法也不用標成國道客運的路線（BusRouteType 13）。市區公車、一般公路客運照列，走高速公路的也是
 *   只選鐵路       兩端都是車站是 journeys；其他是 appTripsMixed：找附近的車站，前後接步行（plan.php 的流程）
 *   經由站         via1～via3（寫法同 from、to）：起點 → 經由 → 終點每一段各自用上面的規則找，接成整趟再對時刻（via.php）
 * 沒有陸路相連的（離島和本島、國外，appTripsByLand）不找，Reason 是 noLand
 * 首班、末班（first=1、last=1，appTripsDay）：同一套找法，比的是時刻，各種走法各列一班
 * 公車的時刻都是照班表或班距推估的（busruns.php）。方案的 Kind：rail 只有鐵路、mixed 鐵路接公車或步行、bus 只有公車
 * 所有時刻都換算成「查詢那一天 0 時起的分鐘」，meta 的 service_week 因此等於 week
 */

// ================================================================
// API

/** 首末班只有沒有班次資料的公車可搭時，改用幾點查（分）：首班 06:00 出發、末班 22:00 前到。只是為了列出走法，不是真的首末班時刻 */
const APP_TRIPS_DAY_GUESS = ['first' => 360, 'last' => 1320];

function appTripTrips()
{
    appDb();
    $q = appTripsParams();
    $slot = queryRunSlot('trips', (int) QUERY_TRIPS_IP_RUNNING);
    if ($slot === false) {
        $retry = max(1, (int) QUERY_PLAN_RETRY_SECONDS);
        header('Retry-After: ' . $retry);
        appFail(42905, ['feature' => 'trips', 'retry' => $retry], ['retryAfter' => $retry]);
    }
    queryLimitMark('REQUEST_APP_TRIP__TRIPS_LIMIT_IP');
    $t0 = microtime(true);
    appPlanGuard($t0, 'appTripsNone');
    $env = appPlanEnv();
    if (!$env['bus']) {
        if (!$q['rail']) {
            appFail(50321, ['title' => TRANSPORTS['bus']['title']], ['transport' => 'bus']);
        }
        $q['bus'] = false;
        // 起訖是站牌、站位的要用公車資料才知道在哪裡：沒開放就不查（已開放、只是資料還沒好的，查的時候回 50320）
        foreach (transportOpen('bus') ? [] : array_merge([$q['from'], $q['to']], array_values($q['vias'])) as $p) {
            if (in_array($p['type'], ['stop', 'station'], true)) {
                appFail(50321, ['title' => TRANSPORTS['bus']['title']], ['transport' => 'bus']);
            }
        }
    }
    try {
        list($data, $meta) = appTripsCompute($q, $env);
    } catch (AppMemoryLow $e) {
        error_log('[app_trip/trips] ' . $e->getMessage());
        list($data, $meta) = [appTripsNone(), []];
    } catch (AppTimeout $e) {
        appFail(50324, ['seconds' => (int) APP_PLAN_SECONDS]);
    } catch (AppPlanFailed $e) {
        error_log('[app_trip/trips] ' . $e->getPrevious());
        appFail(50323);
    }
    appSend($data, $meta + ['seconds' => round(microtime(true) - $t0, 3)]);
}

/** 還沒有方案的結果 */
function appTripsNone($reason = 'noPlan')
{
    return ['From' => null, 'To' => null, 'count' => 0, 'tags' => APP_JOURNEY_TAGS, 'journeys' => [], 'Reason' => $reason, 'Missing' => '', 'Incomplete' => []];
}

/**
 * 讀參數：['from', 'to'（appTripsEndParam）, 'rail', 'bus', 'week', 'date', 'by', 'day'（first｜last｜null）, 'search'（一個時刻；首末班是營運日的頭尾）｜'start'＋'end', 'sort', 'extra'（不搭的列車）, 'no_coach'（不搭國道客運）, 'limit', 'max_transfers', 'r'（沒給是 null：照預設，主要車站各有自己的範圍）, 'routes', 'vias'（經由站，appTripsViaParams）]。
 * start、end 是相對於 week 那天 0 時的分鐘
 */
function appTripsParams()
{
    $use = array_map('strtolower', appParamList('use')) ?: ['rail', 'bus'];
    if (array_diff($use, ['rail', 'bus'])) {
        appFail(40020, ['param' => 'use', 'detail' => 'rail、bus，可用逗號一起給']);
    }
    list($week, $date) = appParamWeek();
    $day = appTripsDayParam();
    $search = appParam('search_time') !== null ? appParamTime('search_time') : null;
    if ($search !== null && (appParam('start') !== null || appParam('end') !== null)) {
        appFail(40020, ['param' => 'start,end', 'detail' => 'search_time 只給一個時刻，不能再給時段（start、end）']);
    }
    if ($day !== null) {
        list($by, $search, $start, $end) = [$day === 'last' ? 'arr' : 'dep', $day === 'last' ? APP_SERVICE_DAY_END : APP_SERVICE_DAY_START, null, null];
    } else {
        list($by, $start, $end) = $search === null ? appTimeWindow($date) : [appParamChoice('by', ['dep', 'arr'], 'dep'), null, null];
    }
    $routes = appParam('routes') !== null ? array_values(array_unique(array_filter(array_map('trim', explode(',', appParam('routes'))), 'strlen'))) : [];
    if ($routes && $search !== null) {
        if ($day === null) {
            appFail(40020, ['param' => 'routes', 'detail' => '指定路由要給時段（start、end），或 first、last']);
        }
        list($search, $start, $end) = [null, APP_SERVICE_DAY_START, APP_SERVICE_DAY_END];
    }
    if (count($routes) > APP_JOURNEY_ROUTES) {
        appFail(40023, ['detail' => 'routes 最多 ' . APP_JOURNEY_ROUTES . ' 條路由代碼'], ['routes' => appParam('routes')]);
    }
    $trunk = appParamChoice('trunk', ['coach', 'none'], '');
    $coach = appParam('trunk_route');
    if ($coach !== null && ($trunk !== 'coach' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $coach))) {
        appFail(40020, ['param' => 'trunk_route', 'detail' => '國道客運的 RouteUID，要和 trunk=coach 一起給']);
    }
    $extra = appParamExtra(true);
    if ($trunk === 'coach' && $extra & APP_EXTRA_NO_COACH) {
        appFail(40020, ['param' => 'trunk', 'detail' => 'extra 含 4（不搭國道客運）時不能給 trunk=coach']);
    }
    $vias = appTripsViaParams();
    if ($vias && $trunk === 'coach') {
        appFail(40020, ['param' => 'trunk', 'detail' => '有經由站（via1～via' . (int) APP_TRIPS_VIAS . '）時不能給 trunk=coach']);
    }
    return [
        'trunk' => $trunk, 'trunk_route' => $coach, 'vias' => $vias,
        'from' => appTripsEndParam('from'), 'to' => appTripsEndParam('to'),
        'rail' => in_array('rail', $use, true), 'bus' => in_array('bus', $use, true),
        'week' => $week, 'date' => $date, 'by' => $by, 'day' => $day, 'search' => $search, 'start' => $start, 'end' => $end,
        'sort' => appParamChoice('sort', ['arrival', 'transfers', 'duration', 'fare'], $by === 'arr' ? 'late' : 'arrival'),
        'extra' => $extra & APP_EXTRA_MAX, 'no_coach' => ($extra & APP_EXTRA_NO_COACH) !== 0,
        'limit' => appParamInt('limit', APP_JOURNEYS_LIMIT_DEFAULT, 1, APP_JOURNEYS_LIMIT_MAX),
        'max_transfers' => appParam('max_transfers') !== null ? appParamInt('max_transfers', null, 0, APP_MAX_TRANSFERS_MAX) : null,
        'r' => appParam('r') !== null ? appParamInt('r', null, 1, APP_BUS_NEARBY_RADIUS_MAX) : null,
        'routes' => $routes,
    ];
}

/** first=1（首班：那個營運日最早到得了的）、last=1（末班：最晚出發、當天還到得了的）；規則同 journeys（appJourneyMode）。都沒給回 null */
function appTripsDayParam()
{
    $timed = array_values(array_filter(['start', 'end', 'by', 'depart', 'arrive', 'search_time'], function ($p) { return appParam($p) !== null; }));
    $day = array_values(array_filter(['first', 'last'], function ($p) { return appParam($p) !== null; }));
    if (count($day) > 1 || ($day && $timed)) {
        appFail(40020, ['param' => implode(',', array_merge($day, $timed)), 'detail' => 'first、last 是整天，不能再給時刻（search_time、start、end、by）或另一個']);
    }
    if ($day && appParam($day[0]) !== '1') {
        appFail(40020, ['param' => $day[0], 'detail' => '帶 1']);
    }
    return $day[0] ?? null;
}

/** 起訖的參數 → ['type' => rail｜stop｜station｜geo｜text, …]；寫法見檔頭 */
function appTripsEndParam($p)
{
    $code = appParam($p);
    $text = appParam($p . '_text');
    if ($code === null) {
        $text = $text === null ? '' : trim($text);
        if ($text === '') {
            appFail(40021, ['param' => $p, 'detail' => $p . '（車站、站牌、站位或座標的代碼）、' . $p . '_text（文字）至少給一種']);
        }
        if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > (int) APP_PLAN_NAME_MAX) {
            appFail(40020, ['param' => $p . '_text', 'detail' => '最多 ' . APP_PLAN_NAME_MAX . ' 個字']);
        }
        return ['type' => 'text', 'text' => $text, 'chance' => appPlanScopeParam($p)];
    }
    $end = appTripsEndCode($code);
    if ($end === null) {
        appFail(40020, ['param' => $p, 'detail' => '公車的站牌寫 STOP-<StopUID>、站位寫 BUS-<縣市>-<StationID>（同一個地方的其他站位可以接著寫）、座標寫 GEO-<緯度>-<經度>（乘以十萬的整數，可再接 -<半徑公尺>）']);
    }
    return $end['type'] === 'rail' ? ['type' => 'rail', 'uid' => appStationParam($p)] : $end + ['label' => $text !== null && mb_check_encoding($text, 'UTF-8') ? mb_substr(trim($text), 0, (int) APP_PLAN_NAME_MAX) : ''];
}

/** 起訖代碼的語法（不查資料）；STOP、BUS、GEO 開頭但寫錯時回 null */
function appTripsEndCode($code)
{
    if (!preg_match('/^(STOP|BUS|GEO)-(.*)$/s', $code, $m)) {
        return ['type' => 'rail', 'uid' => $code];
    }
    if ($m[1] === 'STOP') {
        return preg_match('/^[A-Z]{3}[A-Za-z0-9-]+$/', $m[2]) ? ['type' => 'stop', 'stop' => $m[2]] : null;
    }
    if ($m[1] === 'BUS') {
        if (!preg_match('/^[A-Z]{3}-[A-Za-z0-9]+(?:-[A-Z]{3}-[A-Za-z0-9]+)*$/', $m[2])) {
            return null;
        }
        $keys = array_map(function ($x) { return implode(':', $x); }, array_chunk(explode('-', $m[2]), 2));
        if (count($keys) > APP_BUS_SEARCH_LIMIT_MAX || preg_grep('/:0$/', $keys)) {
            return null;
        }
        list($scope, $sid) = explode(':', $keys[0]);
        return ['type' => 'station', 'scope' => $scope, 'station' => $sid, 'keys' => $keys];
    }
    // 台灣（含離島）都是北緯、東經，不必寫正負號
    if (!preg_match('/^(\d{6,7})-(\d{7,8})(?:-(\d{1,4}))?$/', $m[2], $x) || $x[1] > 9000000 || $x[2] > 18000000) {
        return null;
    }
    $r = isset($x[3]) ? (int) $x[3] : null;
    return $r !== null && ($r < 1 || $r > APP_BUS_NEARBY_RADIUS_MAX) ? null : ['type' => 'geo', 'lat' => $x[1] / 1e5, 'lon' => $x[2] / 1e5, 'r' => $r];
}

function appTripsGeoCode(array $pos)
{
    return 'GEO-' . (int) round($pos[0] * 1e5) . '-' . (int) round($pos[1] * 1e5);
}

// ================================================================
// 起訖

/** 起點、終點的參數 → [起點, 終點]（appTripsEnd）；只打了字的兩端一起找，找不到的是 null。只搭公車時車站也算地點（在那附近上下車） */
function appTripsEnds(array $q, array $env)
{
    $ends = [];
    $find = [];
    foreach (['from', 'to'] as $i => $k) {
        $p = $q[$k];
        $ends[$i] = $p['type'] === 'text' ? null : appTripsEnd($p, $q, $env);
        $find[$i] = $p['type'] === 'text' ? ['word' => $p['text'], 'chance' => $p['chance'] ?? [], 'rail' => true, 'bus' => $q['bus']] : null;
    }
    foreach ([0, 1] as $i) {
        if ($ends[$i] !== null && $find[1 - $i] !== null) {
            $find[$i] = ['at' => appPlaceAt($ends[$i]['pos'], $ends[$i]['station'], $ends[$i]['city'] ?? null, $env)];
        }
    }
    foreach (array_filter([0, 1], function ($i) use ($ends) { return $ends[$i] === null; }) ? appPlaceFind($find[0], $find[1], $env) : [] as $i => $c) {
        if ($ends[$i] === null) {
            $p = appTripsFound($c, $find[$i]['word'], $q, $env);
            $ends[$i] = $p === null ? null : appTripsEnd($p, $q, $env);
        }
    }
    return $ends;
}

/** 比對到的地點（appPlaceFind 的一筆，沒有是 null）→ 起訖參數；都找不到回 null */
function appTripsFound($c, $word, array $q, array $env)
{
    if ($c === null) {
        return appTripsPart($word, $q, $env);
    }
    return $c['station'] !== null ? ['type' => 'rail', 'uid' => $c['station']['uid']]
                                  : ['type' => 'geo', 'lat' => round($c['pos'][0], 5), 'lon' => round($c['pos'][1], 5), 'r' => null, 'name' => $c['name']];
}

/** 沒有這個名稱的地點：名字裡有這些字的車站（字少的先）；沒有回 null */
function appTripsPart($text, array $q, array $env)
{
    $key = appPlaceBare($text);
    $part = [];
    foreach ($q['rail'] ? $env['stations'] : [] as $s) {
        foreach (array_filter([$s['out']['StationName']['Zh_tw'] ?? '', $s['out']['StationName']['En'] ?? '']) as $n) {
            if (mb_strpos(appPlanNorm($n), $key) !== false) {
                $part[] = [mb_strlen(appPlanNorm($n)), $s['rank'], $s['uid']];
            }
        }
    }
    return $part ? ['type' => 'rail', 'uid' => min($part)[2]] : null;
}

/**
 * 起訖參數（rail、stop、station、geo）→ ['kind' => station（車站）｜place, 'pos', 'station', 'code'（路由字串用的代碼）, 'name'（多語名稱，座標沒有名稱時 null）,
 *             'od'（公車查詢的端點，appBusOdEndpoint 的參數）, 'plan'（appPlanCompute 的端點）]
 */
function appTripsEnd(array $p, array $q, array $env)
{
    if ($p['type'] === 'rail') {
        $s = $env['stations'][$p['uid']];
        $pos = $s['pos'];
        return ['kind' => 'station', 'pos' => $pos, 'station' => $s, 'code' => $s['uid'], 'name' => $s['out']['StationName'],
                'od' => $pos === null ? null : ['kind' => 'geo', 'lat' => $pos[0], 'lon' => $pos[1], 'r' => $q['r'] ?? appStationBusMeters($s['uid'], APP_BUS_NEARBY_RADIUS_DEFAULT)],
                'plan' => ['kind' => 'station', 'pos' => $pos, 'station' => $s, 'place' => '', 'out' => ['Guess' => false]]];
    }
    $name = null;
    $city = null;
    if ($p['type'] === 'geo') {
        $pos = [$p['lat'], $p['lon']];
        $name = $p['name'] ?? (($p['label'] ?? '') !== '' ? ['Zh_tw' => $p['label'], 'En' => $p['label']] : null);
        $od = ['kind' => 'geo', 'lat' => $pos[0], 'lon' => $pos[1], 'r' => (int) ($p['r'] ?? $q['r'] ?? APP_BUS_NEARBY_RADIUS_DEFAULT)];
        $code = appTripsGeoCode($pos);
    } else {
        // 站位可以有好幾個：位置、名稱、路由字串用第一個；其他的已經不在資料裡就略過
        $od = $p['type'] === 'stop' ? ['kind' => 'stop', 'stops' => [$p['stop']]] : ['kind' => 'station', 'keys' => array_values(array_filter($p['keys'], function ($k) {
            return (bool) appBusOdStationRows(...explode(':', $k));
        }))];
        $code = $p['type'] === 'stop' ? 'STOP-' . $p['stop'] : 'BUS-' . $p['scope'] . '-' . $p['station'];
        $rows = $p['type'] === 'stop' ? array_values(appBusStops([$p['stop']])) : appBusOdStationRows($p['scope'], $p['station']);
        if (!$rows) {
            appFail(40420, ['what' => $p['type'] === 'stop' ? '站牌' : '站位', 'id' => $p['type'] === 'stop' ? $p['stop'] : $p['scope'] . ':' . $p['station']]);
        }
        $c = appBusOdCentroid($rows);
        $pos = $c === null ? null : [round($c['lat'] / 1e5, 5), round($c['lon'] / 1e5, 5)];
        $name = appBusName($rows[0]['name_zh'], $rows[0]['name_en']);
        $city = $rows[0]['city'];
    }
    return ['kind' => 'place', 'city' => $city, 'pos' => $pos, 'station' => null, 'code' => $code, 'name' => $name, 'od' => $od,
            'plan' => ['kind' => 'place', 'pos' => $pos, 'station' => null, 'place' => $name['Zh_tw'] ?? $code, 'out' => ['Guess' => false]]];
}

// ================================================================
// 流程

/** 沒有站牌、離本島又近，用距離分不出來的離島：[最南, 最西, 最北, 最東]。只有座標（目前位置、地圖）會落在這裡 */
const APP_TRIPS_ISLANDS = ['小琉球' => [22.31, 120.34, 22.37, 120.40], '綠島' => [22.62, 121.45, 22.69, 121.53]];

/**
 * 依序的幾個地方（appTripsViaPoints）之間都有陸路嗎。離最近的車站超過 APP_TRIPS_LAND_KM 公里的（澎湖、金門、馬祖、蘭嶼、國外）和 APP_TRIPS_ISLANDS，
 * 只能和同一個島上的互相搭車；不然「走不到、也沒有公車」的那一段（Far）會跨過海
 */
function appTripsByLand(array $points, array $stations)
{
    $stations = array_filter($stations, function ($s) { return $s['pos'] !== null; });
    if (!$stations) {
        return true;
    }
    $max = max(1, (int) APP_TRIPS_LAND_KM) * 1000;
    // 本島是 ''，認得的離島是島名，其他離車站很遠的是 null（再看兩個地方隔多遠）
    $of = array_map(function ($p) use ($stations, $max) {
        if ($p['station'] || $p['pos'] === null) {
            return '';
        }
        foreach (APP_TRIPS_ISLANDS as $name => list($s, $w, $n, $e)) {
            if ($p['pos'][0] >= $s && $p['pos'][0] <= $n && $p['pos'][1] >= $w && $p['pos'][1] <= $e) {
                return $name;
            }
        }
        return appPlanNearest($stations, $p['pos'])['meters'] > $max ? null : '';
    }, $points);
    for ($i = 1; $i < count($points); $i++) {
        if ($of[$i - 1] !== $of[$i] || ($of[$i] === null && appPlanDistance($points[$i - 1]['pos'], $points[$i]['pos']) > $max)) {
            return false;
        }
    }
    return true;
}

/** 查詢 → [data, meta]（格式見檔頭） */
function appTripsCompute(array $q, array $env)
{
    $env['failed'] = $failed = new ArrayObject();
    $back = $q['by'] === 'arr';
    $window = $q['search'] === null;
    list($from, $to) = appTripsEnds($q, $env);
    $vias = appTripsViaEnds($q, $env, $from);
    $out = appTripsNone('') + ($vias ? ['Vias' => []] : []);
    $meta = ['week' => $q['week'], 'weekday' => FINDER_WEEKDAYS[$q['week']], 'service_week' => $q['week'], 'date' => $q['date'], 'by' => $q['by']] + array_filter(['holiday' => holidayOn($q['date'])])
          + (($q['day'] ?? null) !== null ? [$q['day'] => true] : []) + (($q['day'] ?? null) !== null ? [] : ($window ? ['start' => appHM((($q['start'] % 1440) + 1440) % 1440), 'end' => appHM((($q['end'] % 1440) + 1440) % 1440)] : ['search_time' => appHM($q['search'] % 1440)]))
          + ['sort' => $q['sort'], 'use' => array_keys(array_filter(['rail' => $q['rail'], 'bus' => $q['bus']])), 'r' => $q['r'] ?? (int) APP_BUS_NEARBY_RADIUS_DEFAULT]
          + ['extra' => $q['extra'] | (empty($q['no_coach']) ? 0 : APP_EXTRA_NO_COACH)] + appExtraInfo($q['extra']) + ['NoCoach' => !empty($q['no_coach'])];
    $ends = ['from' => &$from, 'to' => &$to];
    foreach (array_keys($vias) as $k) {
        $ends[$k] = &$vias[$k];
    }
    foreach ($ends as $k => &$end) {
        if ($end === null) {
            if (count($failed)) {
                throw appPlanFailure($failed);
            }
            return [['Reason' => 'placeNotFound', 'Missing' => $k] + $out, $meta];
        }
        // 座標：最近的站牌（沒有回 null），附近沒有站牌時用（appTripsStop）
        if ($q['bus'] && $end['kind'] === 'place' && $end['od']['kind'] === 'geo') {
            $end['stop'] = appPlanTry('bus', $env, function () use ($env, $end) { return $env['nearest']($end['pos'])[0] ?? null; });
        }
        $x = ['StationUID' => $end['code'], 'StationName' => $end['name'], 'Kind' => $end['kind'] === 'station' ? 'rail' : 'bus',
                                               'Position' => $end['pos'] === null ? null : ['Lat' => $end['pos'][0], 'Lon' => $end['pos'][1]]]
            + (empty($end['city']) ? [] : ['City' => $end['city']]) + (array_key_exists('stop', $end) ? ['StopMeters' => $end['stop']['Distance'] ?? null] : []);
        if ($k === 'from' || $k === 'to') {
            $out[$k === 'from' ? 'From' : 'To'] = $x;
        } else {
            $out['Vias'][] = $x;
        }
    }
    unset($end, $ends);
    $points = appTripsViaPoints($from, $vias, $to);
    // 同一處的兩個車站（很近，或在同一個轉乘群組）：有火車、捷運可以搭才列，沒有就是走過去，不列公車（見下面查鐵路的地方）
    $same = appPlanDistance($from['pos'], $to['pos']) <= APP_PLAN_SAME_PLACE;
    if (count($points) < 3 && ($from['code'] === $to['code'] || ($same && !($from['station'] && $to['station'] && $q['rail'])))) {
        return [['Reason' => 'nearDest'] + $out, $meta];
    }
    if (!appTripsByLand($points, $env['stations'])) {
        return [['Reason' => 'noLand'] + $out, $meta];
    }
    // 時刻條件（plan.php 的格式）：分鐘從查詢那一天 0 時起算；end＝時段的另一頭
    $at = ['week' => $q['week'], 'minute' => $window ? ($back ? $q['end'] : $q['start']) : $q['search'], 'by' => $q['by'], 'timed' => true]
        + ($window ? ['end' => $back ? $q['start'] : $q['end']] : []);
    $base = $q['date'] !== null ? new DateTimeImmutable($q['date']) : DateTimeImmutable::createFromFormat('!Y-m-d', $env['now']->format('Y-m-d'));
    $env['day'] = $base->modify('+' . (($q['week'] - (int) $base->format('w') + 7) % 7) . ' days');
    $base = $env;
    $env = appTripsEnv($env, $from, $to, $q, $at);

    if (count($points) > 2) {
        $r = appTripsViaFind($points, $at, $q, $base);
    } elseif (($q['day'] ?? null) === null) {
        $r = appTripsFind($from, $to, $at, $q, $env, $same);
    } else {
        list($r, $more) = appTripsDay($from, $to, $at, $q, $env, $same);
        $meta += $more;
    }
    if ($r === null) {
        return [['Reason' => 'nearDest'] + $out, $meta];
    }
    list($list, $coach, $more) = $r;
    $meta += $more;
    if (!$list && !$coach['plans'] && count($failed)) {
        throw appPlanFailure($failed);
    }
    $list = appTripsRank($list, $q, $window, !($from['station'] && $to['station']), $coach['plans']);
    $meta = appTripsBase($list, $q) + array_diff_key($meta, array_flip(['base', 'base_time', 'base_week', 'base_weekday']));
    $out['count'] = count($list);
    $out['journeys'] = $list;
    if ($coach['trunks']) {
        $out['Trunks'] = $coach['trunks'];
    }
    $out['Reason'] = $list ? '' : 'noPlan';
    $out['Incomplete'] = array_values(array_unique(array_column($failed->getArrayCopy(), 0)));
    return [$out, $meta];
}

/** 照時刻條件 $at 找方案 → [方案, 國道客運幹線（appCoachTrips）, meta 要多帶的]；兩端是同一處、又沒有車可搭（走過去就好）時回 null。$same：兩端很近 */
function appTripsFind(array $from, array $to, array $at, array $q, array $env, $same)
{
    $back = $at['by'] === 'arr';
    $window = isset($at['end']);
    $meta = $list = [];
    $coach = ['plans' => [], 'trunks' => []];
    if ($q['routes']) {
        foreach ($q['routes'] as $code) {
            $list = array_merge($list, appTripsFixed($code, $from, $to, $at, $q, $env));
        }
        $meta['fixed'] = true;
    } elseif (($q['trunk'] ?? '') === 'coach') {
        $coach = appCoachTrips($from, $to, $at, $q, $env, []);
    } else {
        $both = $q['rail'] && $q['bus'];
        if ($q['rail'] && $from['station'] && $to['station']) {
            $r = appPlanTry('rail', $env, function () use ($from, $to, $q, $env) {
                return appTripsRail($from, $to, $q, $env);
            });
            if ($r !== null) {
                $m = appModel();
                if (!$r[0] && ($same || array_intersect(appStationGroups($m, $from['code']), appStationGroups($m, $to['code'])))) {
                    return null;
                }
                $list = $r[0];
                $meta += $r[1];
            }
            // 兩端都是車站：以鐵路的結果為主，鐵路明顯很慢時才找公車，只補快了幾分鐘以上的，和一種比較便宜、又少轉乘的（appTripsCheaper）；鐵路到不了時公車照列。
            // 查首末班時不看慢不慢，公車可能開得更早、更晚
            if ($both && $list) {
                $took = min(array_map(function ($j) use ($at, $window, $back) {
                    return $window ? $j['TravelMinutes'] : ($back ? $at['minute'] - $j['DepartureMinute'] : $j['ArrivalMinute'] - $at['minute']);
                }, $list));
                $fast = $took - max(0, (int) APP_TRIPS_BUS_FASTER);
                $slow = $fast > 0 && appTripsRailSlow($from, $to, isset($at['day']) ? INF : $took);
                $list = array_merge($list, $slow ? appTripsSweep($from, $to, $at, $q, $env, $fast, appTripsCheaper($list, $took, $q)) : []);
            } elseif ($both) {
                $list = array_merge(appTripsBus($from, $to, $at, $q, $env), appTripsSweep($from, $to, $at, $q, $env));
            }
        } elseif (!$q['rail']) {
            $list = appTripsBus($from, $to, $at, $q, $env);
        } else {
            // 有一端是站牌或座標：全部的交通工具一起找。公車直達（或轉乘一次）的幾種搭法另外列
            $list = $both ? array_merge(appTripsBus($from, $to, $at, $q, $env), appTripsSweep($from, $to, $at, $q, $env)) : [];
            // 只搭鐵路，或一起找也到不了（最近的車站、站牌都走不到，要搭計程車）。查首末班時鐵路、公車都選的，沒有國道客運的話由 appTripsDay 最後才找
            $wait = $both && isset($at['day']);
            $list = appJourneysWithin($list, $q['max_transfers']);
            $list = $list || $wait ? $list : appTripsMixed($from, $to, $at, $q, $env);
        }
        $coach = appCoachTrips($from, $to, $at, $q, $env, $list);
        if (!empty($wait) && !$list && $coach['plans']) {
            // 有國道客運時，要搭計程車的也一起比、一起列；沒查成就只列客運
            try {
                $list = appTripsMixed($from, $to, $at, $q, $env);
                $coach = $list ? appCoachTrips($from, $to, $at, $q, $env, $list) : $coach;
            } catch (AppTimeout | AppMemoryLow $e) {
                error_log('[app_trip/trips] 首末班找附近的車站：' . $e->getMessage());
                $env['dayStop'][] = 'mixed';
            }
        }
        // 排班次時同一條線中途多換一次、接駁公車另外算的，會比找路時多：列出來之前再擋一次
        $list = appJourneysWithin($list, $q['max_transfers']);
    }
    return [$list, $coach, $meta];
}

/** 整趟都在查詢那一天的營運日裡（04:00～27:59） */
function appTripsInDay(array $j)
{
    return $j['DepartureMinute'] >= APP_SERVICE_DAY_START && $j['ArrivalMinute'] <= APP_SERVICE_DAY_END;
}

/**
 * 首班、末班（first=1、last=1）：$at 是那個營運日的頭（04:00 以後出發）或尾（27:59 以前到），一樣用 appTripsFind 找，只是比的是時刻，不管要等多久：
 *   公車先只看有班次資料的。沒有資料的不知道開到幾點，不能當成半夜還有車；真的沒有別的走法才用，時刻改用 APP_TRIPS_DAY_GUESS 查，meta 帶 no_schedule
 *   鐵路＋公車找路由時一輪一輪找（appTripNetDay）；算不完時 meta 的 complete 是 false，列的是已經找到的
 * → [同 appTripsFind, meta 要多帶的]
 */
function appTripsDay(array $from, array $to, array $at, array $q, array $env, $same)
{
    $last = $q['day'] === 'last';
    $env['dayStop'] = $stop = new ArrayObject();
    $runs = $env['busRuns'];
    $known = ['best' => true, 'busRuns' => function (array $ride, DateTimeInterface $date) use ($runs) { return $runs($ride, $date) ?? []; }] + $env;
    $r = appTripsFind($from, $to, ['day' => $q['day']] + $at, $q, $known, $same);
    $more = [];
    if ($r !== null) {
        $r[0] = array_values(array_filter($r[0], 'appTripsInDay'));
        $r[1]['plans'] = array_values(array_filter($r[1]['plans'], 'appTripsInDay'));
        $r[2] = array_diff_key($r[2], ['near_minutes' => 0]);
        $more = ['complete' => !count($stop)];
        // 只有要搭計程車（Far）才到得了的，也算沒有別的走法
        $far = function ($j) { return in_array(true, array_column($j['Legs'], 'Far'), true); };
        if ($q['bus'] && $env['bus'] && !$r[1]['plans'] && !array_filter($r[0], function ($j) use ($far) { return !$far($j); })) {
            $t = APP_TRIPS_DAY_GUESS[$q['day']];
            $guess = appTripsFind($from, $to, ['minute' => $t] + (isset($at['end']) ? ['end' => $last ? $t - 60 : $t + 60] : []) + $at, ['search' => $q['search'] === null ? null : $t] + $q, $env, $same);
            $bus = function ($j) use ($far) { return !$far($j) && in_array('bus', $j['Uncertain'] ?? [], true); };
            if ($guess !== null && array_filter(array_merge($guess[0], $guess[1]['plans']), $bus)) {
                $r = [array_values(array_filter($guess[0], $bus)), ['plans' => array_values(array_filter($guess[1]['plans'], $bus))] + $guess[1], $guess[2]];
                $more['no_schedule'] = true;
            }
        }
        // 還是都沒有：最近的車站、站牌都走不到，要搭計程車的。整天的班次要展開很多，最後才找
        if (!$r[0] && !$r[1]['plans'] && $q['rail'] && $q['bus'] && !$q['routes'] && ($q['trunk'] ?? '') !== 'coach' && !($from['station'] && $to['station'])) {
            $r[0] = array_values(array_filter(appTripsMixed($from, $to, ['day' => $q['day']] + $at, $q, $known), 'appTripsInDay'));
        }
    }
    return [$r, $more];
}

/** 查的時刻那個營運日已經沒有方案（列的都是下一個營運日的；以抵達為準時是前一個）→ 首末班的說明，欄位同 journeys 的 meta；有的話回 [] */
function appTripsBase(array $list, array $q)
{
    if ($q['search'] === null || ($q['day'] ?? null) !== null || !$list) {
        return [];
    }
    $back = $q['by'] === 'arr';
    $day = function ($m) { return (int) floor(($m - APP_SERVICE_DAY_START) / 1440); };
    $edge = $back ? max(array_column($list, 'ArrivalMinute')) : min(array_column($list, 'DepartureMinute'));
    if ($back ? $day($edge) >= $day($q['search']) : $day($edge) <= $day($q['search'])) {
        return [];
    }
    $week = (($q['week'] + (int) floor($edge / 1440)) % 7 + 7) % 7;
    return ['base' => $back ? 'last' : 'first', 'base_time' => appTripsHM($edge), 'base_week' => $week, 'base_weekday' => FINDER_WEEKDAYS[$week]];
}

/** plan.php 的資料來源換成這次查詢用的：起訖那一頭照這次查詢的站牌（選定的站牌，或選的範圍內；不是固定附近 500 公尺）、同一條公車的班表只讀一次、時段查詢列出時段裡每一班火車 */
function appTripsEnv(array $env, array $from, array $to, array $q, array $at)
{
    $env['bus'] = $env['bus'] && $q['bus'];
    $until = $env['until'];
    $noCoach = !empty($q['no_coach']);
    $ends = [];
    $endpoint = function (array $e) use ($from, $to, &$ends) {
        $k = implode(',', $e);
        if (!isset($ends[$k])) {
            $p = ['kind' => 'geo', 'lat' => $e[0], 'lon' => $e[1], 'r' => $e[2]];
            foreach ([$from, $to] as $x) {
                if ($x['kind'] === 'place' && $x['pos'] !== null && appPlanGeo($x['pos'], $e[2]) == $e) {
                    $p = $x['od'];
                }
            }
            $ends[$k] = appBusOdEndpoint($p);
        }
        return $ends[$k];
    };
    $env['busPlan'] = function (array $a, array $b) use ($endpoint, $until, $noCoach) {
        return appBusOdPlan($endpoint($a), $endpoint($b), APP_PLAN_JOURNEYS, $until, false, null, $noCoach)['Journeys'];
    };
    $env['busReach'] = function (array $a, $out) use ($endpoint, $noCoach) {
        return appBusOdReach($endpoint($a), $out, $noCoach);
    };
    $runs = $env['busRuns'];
    $memo = [];
    $env['busRuns'] = function (array $ride, DateTimeInterface $date) use ($runs, &$memo) {
        $k = $ride['SubRouteUID'] . '|' . $ride['Direction'] . '|' . $ride['Variant'] . '|' . $ride['From']['StopSequence'] . '|' . $date->format('Ymd');
        return array_key_exists($k, $memo) ? $memo[$k] : ($memo[$k] = $runs($ride, $date));
    };
    // 一條鐵路路由在某一分鐘出發的班次（$t 從查詢那一天 0 時起算）；各站的時刻有些是推算的，從那一站自己的時刻表查時差一兩分
    $env['sameRoute'] = function ($code, $t) use ($q, $until) {
        $r = appRouteValidate(appRouteParse($code), appDb(), appModel());
        list($data, , $axis) = appTripsWindow($r['Legs'][0]['From'], end($r['Legs'])['To'], $q['week'], $t - 2, $t + 2, ['by' => 'dep', 'sort' => 'arrival'] + $q, $until, [['route' => appRouteFormat($r), 'legs' => $r['Legs']]]);
        return $data['journeys'] ? appJourneyShift($data['journeys'][0], $axis * 1440) : null;
    };
    $env['nearby'] = 'appTripsNearby';
    $env['nearbyKeep'] = max(1, (int) APP_TRIPS_STATIONS);
    if (isset($at['end'])) {
        $span = abs($at['end'] - $at['minute']);
        $env['journeys'] = function (array $v, $max) use ($span, $q, $until) {
            $back = $v['by'] === 'arr';
            return appTripsWindow($v['from'], $v['to'], $v['week'], $back ? $v['minute'] - $span : $v['minute'], $back ? $v['minute'] : $v['minute'] + $span,
                                  ['max_transfers' => $max] + $q, $until)[0]['journeys'];
        };
    }
    return $env;
}

// ================================================================
// 鐵路：兩端都是車站

/** 一段時間的 journeys（同 app_trip/journeys 的 start、end）→ [data, meta, 時刻軸比 $week 那天晚幾天]；$rs、$re 相對於 $week 那天 0 時 */
function appTripsWindow($from, $to, $week, $rs, $re, array $q, $until, $fixed = null)
{
    $p = appServicePieces($week, $rs, $re);
    list($pieces, $axis) = appServiceAxis($p, $rs);
    list($data, $meta) = appJourneysCompute([
        'from' => $from, 'to' => $to, 'extra' => $q['extra'], 'week' => (($week + $axis) % 7 + 7) % 7, 'date' => null, 'mode' => $q['by'] === 'arr' ? 'arrive' : 'depart',
        'start' => $rs - $axis * 1440, 'end' => $re - $axis * 1440, 'sort' => $q['sort'], 'limit' => $q['limit'], 'stops' => true, 'fixed' => $fixed, 'until' => $until,
        'pieces' => $pieces, 'opt' => appTripsOpt($q)]);
    return [$data, $meta, $axis];
}

function appTripsOpt(array $q)
{
    return ['extra' => $q['extra'], 'max_transfers' => $q['max_transfers'], 'via' => null, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true];
}

/** 兩個車站之間：和 app_trip/journeys 同樣的查詢 → [方案, meta 要多帶的欄位（沒有班次時改用首末班車的說明）] */
function appTripsRail(array $from, array $to, array $q, array $env)
{
    $a = $from['station']['uid'];
    $b = $to['station']['uid'];
    if ($q['search'] === null) {
        list($data, , $axis) = appTripsWindow($a, $b, $q['week'], $q['start'], $q['end'], $q, $env['until']);
        $meta = [];
    } else {
        list($data, $m) = appJourneysAtCompute(['from' => $a, 'to' => $b, 'extra' => $q['extra'], 'week' => $q['week'], 'date' => $q['date'], 'back' => $q['by'] === 'arr',
                                                'time' => $q['search'], 'sort' => $q['sort'], 'limit' => $q['limit'], 'opt' => appTripsOpt($q), 'stops' => true, 'until' => $env['until']]);
        $axis = (($m['service_week'] - $q['week']) % 7 + 10) % 7 - 3;
        $meta = array_intersect_key($m, array_flip(['base', 'base_time', 'base_week', 'base_weekday', 'near_minutes']));
    }
    $list = array_map(function ($j) use ($axis) {
        return ['Kind' => 'rail'] + ($axis ? appJourneyShift($j, $axis * 1440) : $j);
    }, $data['journeys']);
    // 查首末班的那個營運日沒有車時，找到的是前後一天的：不是這一天的首末班
    return [($q['day'] ?? null) === null ? $list : array_values(array_filter($list, 'appTripsInDay')), $meta];
}

// ================================================================
// 接駁：有一端不是車站

function appTripsMixed(array $from, array $to, array $at, array $q, array $env)
{
    if ($from['plan']['pos'] === null || $to['plan']['pos'] === null) {
        return [];
    }
    $d = appPlanCompute(['from' => ['end' => $from['plan']], 'to' => ['end' => $to['plan']], 'date' => $env['day'], 'week' => $q['week'], 'time' => $at['minute'], 'at' => $at,
                         'by' => $q['by'], 'only' => 'rail', 'prefer' => ['transfers' => 'transfers', 'duration' => 'shortest', 'fare' => 'cheapest'][$q['sort']] ?? '',
                         'extra' => $q['extra'], 'max_transfers' => $q['max_transfers'], 'limit' => $q['limit']], ['failedTo' => $env['failed']] + $env);
    return array_map(function ($c) use ($from, $to, $at, $q, $env) {
        return appTripsFromCard(appTripsCloser($c, $from, $to, $at, $q, $env), $from, $to);
    }, $d['Cards']);
}

/**
 * 走路去搭的那班車，中途會停走路更近的站時，改在那一站上車（台北101 走到象山，車子下一站就是台北101/世貿）；下車也一樣，提早在近的那一站下。
 * 同一條路由從那一站重查一次，時刻、票價都照查到的；不能比原來早出門或晚到，查一段時間時也不能超出時段。沒有這種站、或重查不到時照原來的
 */
function appTripsCloser(array $c, array $from, array $to, array $at, array $q, array $env)
{
    $j = $c['Journey'];
    $rides = appPlanRides($j);
    $ends = [];
    foreach (['Start' => [$from, $rides[0]], 'Goal' => [$to, end($rides)]] as $k => list($end, $ride)) {
        if ($c[$k]['Access'] !== 'walk') {
            continue;
        }
        $best = ['meters' => $c[$k]['Meters']];
        foreach (array_slice($ride['StopTimes'] ?? [], 1, -1) as $s) {
            $x = $env['stations'][$s['StationUID']] ?? null;
            $m = $s['Pass'] || $x === null || $x['pos'] === null ? INF : (int) round(appPlanDistance($end['pos'], $x['pos']));
            if ($m < $best['meters']) {
                $best = ['meters' => $m, 'station' => $x, 'time' => $s['DepartureTime'] ?? $s['ArrivalTime']];
            }
        }
        if (isset($best['station'])) {
            $ends[$k] = $best;
        }
    }
    if (!$ends) {
        return $c;
    }
    // 路由換掉頭尾的車站（車站和那班車的月台不同站時，站內走過去的那一段也不用了）
    $st = explode('.', $j['route']);
    // 那班車開到新的上車站是幾分（從查詢那一天 0 時起算）
    $t = $c['RailMinute'];
    if (isset($ends['Start'])) {
        $i = array_search($rides[0]['From']['StationUID'], $st, true);
        if ($i === false) {
            return $c;
        }
        array_splice($st, 0, $i + 1, [$ends['Start']['station']['uid']]);
        $min = function ($hm) { return (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3, 2); };
        $t += $rides[0]['DepartureMinute'] - $j['DepartureMinute'] + ($min($ends['Start']['time']) - $min($rides[0]['DepartureTime']) + 1440) % 1440;
    }
    if (isset($ends['Goal'])) {
        $i = array_keys($st, end($rides)['To']['StationUID'], true);
        if (!$i) {
            return $c;
        }
        array_splice($st, max($i), null, [$ends['Goal']['station']['uid']]);
    }
    // 重查不到就照原來的，不算這次查詢沒查完（failed 另外給）
    $new = appPlanTry('rail', ['failed' => new ArrayObject()] + $env, function () use ($env, $st, $t) {
        return $env['sameRoute'](implode('.', $st), $t);
    });
    if ($new === null) {
        return $c;
    }
    $x = $c;
    foreach ($ends as $k => $e) {
        $x[$k] = ['Station' => $e['station']['out'], 'Meters' => $e['meters'], 'Minutes' => appPlanMinutes($e['meters'])] + $c[$k];
    }
    $dep = $new['DepartureMinute'] - $x['Start']['Minutes'];
    $arr = $new['ArrivalMinute'] + $x['Goal']['Minutes'];
    $out = isset($at['end']) && ($at['by'] === 'arr' ? $arr < $at['end'] : $dep > $at['end']);
    return $dep < $c['DepartureMinute'] || $arr > $c['ArrivalMinute'] || $out ? $c
        : ['Journey' => $new, 'RailMinute' => $new['DepartureMinute'], 'DepartureMinute' => $dep, 'ArrivalMinute' => $arr] + $x;
}

/**
 * 地點附近另外考慮的車站（appPlanAccess 的 $env['nearby']）：直線最近的不一定最好，九份最近的是猴硐，班次多又有直達公車的是瑞芳。
 * 最近的走得到時：別的系統走得到的再加一站；走不到時：APP_TRIPS_STATIONS_KM 公里內、公車直接開得到的，火車班次多的先
 */
function appTripsNearby(array $end, array $best, $out, array $at, array $env)
{
    $walk = $best['meters'] <= APP_PLAN_WALK_MAX;
    $max = $walk ? (int) APP_PLAN_WALK_MAX : (int) APP_TRIPS_STATIONS_KM * 1000;
    $near = $walk ? null : appPlanReached($end['pos'], $out, $env);
    $list = [];
    foreach ($env['open'] as $s) {
        $m = appPlanDistance($end['pos'], $s['pos']);
        if ($m <= $max && $s['uid'] !== $best['station']['uid'] && $s['system'] !== 'THSR' && ($walk ? $s['system'] !== $best['station']['system'] : $near($s))) {
            $list[] = ['station' => $s, 'meters' => $m];
        }
    }
    if ($walk || !$list) {
        usort($list, function ($a, $b) { return $a['meters'] <=> $b['meters']; });
        return array_slice($list, 0, 1);
    }
    $trains = appPlanTry('rail', $env, function () use ($env, $at, $list) {
        return $env['trains']($at['week'], array_column(array_column($list, 'station'), 'uid'));
    }) ?? [];
    usort($list, function ($a, $b) use ($trains) {
        return [$trains[$b['station']['uid']] ?? 0, $a['meters']] <=> [$trains[$a['station']['uid']] ?? 0, $b['meters']];
    });
    return array_slice($list, 0, max(1, (int) APP_TRIPS_STATIONS));
}

/** plan.php 的一張鐵路卡片（前後的接駁＋火車）→ 一個方案 */
function appTripsFromCard(array $c, array $from, array $to)
{
    $parts = [];
    $a = appTripsAccess($c['Start'], $from, true, $c['DepartureMinute'], $c['RailMinute']);
    if ($a !== null) {
        $parts[] = $a;
    }
    $j = $c['Journey'];
    $shift = $c['RailMinute'] - $j['DepartureMinute'];
    $j = $shift ? appJourneyShift($j, $shift) : $j;
    $parts[] = $j;
    $b = appTripsAccess($c['Goal'], $to, false, $j['ArrivalMinute'], $c['ArrivalMinute']);
    if ($b !== null) {
        $parts[] = $b;
    }
    return appTripsJoin($parts, $from, $to, 'mixed', ['Week' => $j['Week'] ?? null, 'Uncertain' => $c['Uncertain']]);
}

/** 地點與車站之間的接駁 → ['Legs', 'Fare'｜null]；起訖就是那個車站時回 null */
function appTripsAccess(array $x, array $end, $out, $t0, $t1)
{
    if ($x['Access'] === '') {
        return null;
    }
    if ($x['Access'] === 'bus') {
        return appTripsBusPart($x['Bus']['Journey'], array_map(function ($t) { return [$t['DepartureMinute'], $t['ArrivalMinute']]; }, $x['Bus']['Times']));
    }
    $station = ['StationUID' => $x['Station']['StationUID'], 'StationName' => $x['Station']['StationName']];
    $place = ['StationUID' => $end['code'], 'StationName' => $end['name']];
    // Far：走不到、也沒有公車，只知道距離；分鐘數是開車或計程車的估計
    return ['Legs' => [['Type' => 'walk', 'From' => $out ? $place : $station, 'To' => $out ? $station : $place, 'Minutes' => $x['Minutes'], 'Meters' => $x['Meters'],
                        'Source' => 'estimate', 'Videos' => []] + ($x['Access'] === 'ride' ? ['Far' => true] : [])], 'Fare' => null];
}

// ================================================================
// 全程公車

/**
 * 一端的公車怎麼查 → [公車查詢的端點, 前（後）面要補的一段 ['Legs', 'Fare']｜null]。
 * 座標的站牌範圍裡沒有站牌時改用最近的站牌（APP_NEAREST_MAX_METERS 內），過去那一段算進整趟；走不到的標 Far（同 appTripsAccess）
 */
function appTripsStop(array $end)
{
    $s = $end['stop'] ?? null;
    if ($s === null || $s['Position'] === null || $s['Distance'] <= $end['od']['r']) {
        return [$end['od'], null];
    }
    $walk = ['Type' => 'walk', 'From' => null, 'To' => null, 'Minutes' => appPlanMinutes($s['Distance']), 'Meters' => (int) $s['Distance'], 'Source' => 'estimate', 'Videos' => []]
          + ($s['Distance'] > APP_PLAN_WALK_MAX ? ['Far' => true] : []);
    return [['kind' => 'geo', 'lat' => $s['Position']['Lat'], 'lon' => $s['Position']['Lon'], 'r' => (int) APP_PLAN_BUS_STOP], ['Legs' => [$walk], 'Fare' => null]];
}

/** 兩個車站之間，鐵路最快要 $took 分鐘：慢到值得另外找公車嗎。找公車比找鐵路費時得多，鐵路已經夠快、或距離很遠時很少會更快 */
function appTripsRailSlow(array $from, array $to, $took)
{
    if ($from['pos'] === null || $to['pos'] === null) {
        return false;
    }
    $km = appPlanDistance($from['pos'], $to['pos']) / 1000;
    return $km <= APP_TRIPS_BUS_RAIL_KM && $took > APP_TRIPS_BUS_RAIL_MIN + APP_TRIPS_BUS_RAIL_PER_KM * $km;
}

/**
 * 兩個車站之間，公車沒有比鐵路快、但是比列出的都便宜、轉乘也更少的，多列一種（Melix 2027-01-01）→ 要符合的條件（appTripsNet 的 $more）；不可能有的時候回 null，就不必多找。
 * $list：鐵路的方案；$took：最快的鐵路要幾分鐘。經由站查詢的每一段不用（via.php 另外找在經由站轉公車的）
 */
function appTripsCheaper(array $list, $took, array $q)
{
    $fares = array_map(function ($j) { return $j['Fare']['Total'] ?? null; }, $list);
    $few = min(array_column($list, 'TransferCount'));
    if (APP_TRIPS_BUS_CHEAPER_LATE <= 0 || !($q['cheaper'] ?? true) || $few < 1 || in_array(null, $fares, true)) {
        return null;
    }
    return ['within' => $took + (int) APP_TRIPS_BUS_CHEAPER_LATE, 'few' => $few, 'fare' => min($fares)];
}

/** 鐵路＋公車一起找（appTripsNet）。時間或記憶體不夠時當成沒找到，前面查到的方案照列 */
function appTripsSweep(array $from, array $to, array $at, array $q, array $env, $fast = null, $more = null)
{
    try {
        return appPlanTry('bus', $env, function () use ($from, $to, $at, $q, $env, $fast, $more) {
            $find = function () use ($from, $to, $at, $q, $env, $fast, $more) {
                appBusNet();   // 要建檔、等別人建時，不算在找路由的時間裡
                $until = min($env['until'], microtime(true) + (int) APP_NET_SECONDS);
                return appTripsNet($from, $to, $at, $q, ['until' => $until] + $env, max(1, (int) APP_TRIPS_BUS_WAYS), $fast, $more);
            };
            try {
                return $find();
            } catch (AppBusNetStale $e) {
                error_log('[bus_net] 全部重算：' . $e->getMessage());
                appBusRunSubs([], true);
                appBusNet(true);
                return $find();
            }
        }) ?? [];
    } catch (AppTimeout | AppMemoryLow $e) {
        error_log('[app_trip/trips] 鐵路＋公車一起找：' . $e->getMessage());
        isset($env['dayStop']) && $env['dayStop'][] = 'net';
        return [];
    }
}

/** 全程公車：直達或轉乘一次。指定的站牌之間沒有路線、或查的時間沒有車時，放寬到附近的站牌再找一次（appBusOdWide），還是沒有就停 */
function appTripsBus(array $from, array $to, array $at, array $q, array $env)
{
    if ($from['od'] === null || $to['od'] === null) {
        return [];
    }
    list($a, $lead) = appTripsStop($from);
    list($b, $tail) = appTripsStop($to);
    $ends = appPlanTry('bus', $env, function () use ($a, $b) { return [appBusOdEndpoint($a), appBusOdEndpoint($b)]; });
    if ($ends === null) {
        return [];
    }
    $back = $at['by'] === 'arr';
    // 時刻條件是整趟的：扣掉到站牌（或下車後）那一段
    $shift = $back ? -($tail['Legs'][0]['Minutes'] ?? 0) : ($lead['Legs'][0]['Minutes'] ?? 0);
    $at['minute'] += $shift;
    if (isset($at['end'])) {
        $at['end'] += $shift;
    }
    $ways = appTripsBusFind($ends, $at, $q, $env);
    if (!$ways) {
        $wide = appPlanTry('bus', $env, function () use ($ends) { return appBusOdWide($ends[0], $ends[1]); });
        $ways = $wide ? appTripsBusFind($wide, $at, $q, $env) : [];
    }
    $out = [];
    foreach (array_slice($ways, 0, max(1, (int) APP_TRIPS_BUS_WAYS)) as $w) {
        foreach ($w['hits'] as $h) {
            $out[] = appTripsJoin(array_values(array_filter([$lead, $h, $tail])), $from, $to, 'bus', ['Limited' => $w['limited'], 'Uncertain' => [$h['known'] ? 'busEstimate' : 'bus']]);
        }
    }
    return $out;
}

/** 兩端的站牌（appBusOdEndpoint）之間，符合時刻條件的公車搭法，依時間排（appTripsBusWays） */
function appTripsBusFind(array $ends, array $at, array $q, array $env)
{
    $list = appPlanTry('bus', $env, function () use ($ends, $at, $q, $env) {
        return appBusOdPlan($ends[0], $ends[1], isset($at['day']) ? APP_PLAN_DAY_JOURNEYS : APP_PLAN_JOURNEYS, $env['until'], true, null, !empty($q['no_coach']))['Journeys'];
    }) ?? [];
    $ways = [];
    foreach (appTripsBusKnown($list, $env) as $i => $j) {
        if ($q['max_transfers'] !== null && $j['Transfers'] > $q['max_transfers']) {
            continue;
        }
        $hits = appTripsBusRuns($j, $at, $env);
        if ($hits) {
            $ways[] = ['i' => $i, 'route' => appTripsBusDirect($j)['RouteUID'] ?? null, 'limited' => $j['Limited'], 'hits' => $hits];
        }
    }
    $ways = appTripsBusWays($ways, $at['by'] === 'arr', isset($at['end']));
    usort($ways, function ($a, $b) use ($at) {
        // 首末班比的是時刻：一天只有幾小時有車的不排後面
        return isset($at['day']) ? [$a['first'], $a['i']] <=> [$b['first'], $b['i']] : [$a['limited'], $a['first'], $a['i']] <=> [$b['limited'], $b['first'], $b['i']];
    });
    return $ways;
}

/** 直達的那一段；要轉乘時回 null */
function appTripsBusDirect(array $j)
{
    return $j['Transfers'] ? null : current(array_filter($j['Legs'], function ($l) { return $l['Type'] === 'ride'; }));
}

/** 同一條路線直達的幾條子路線，有的推算得出班次、有的完全沒有資料時，不用沒有資料的（不然會當成隨時有車） */
function appTripsBusKnown(array $list, array $env)
{
    $has = function ($l) use ($env) { return $l['Service'] !== null || $env['busRuns']($l, $env['day']) !== null; };
    $known = [];
    foreach ($list as $j) {
        $l = appTripsBusDirect($j);
        if ($l && empty($known[$l['RouteUID']]) && $has($l)) {
            $known[$l['RouteUID']] = true;
        }
    }
    return array_filter($list, function ($j) use ($known, $has) {
        $l = appTripsBusDirect($j);
        return !$l || !isset($known[$l['RouteUID']]) || $has($l);
    });
}

/** 同一條路線直達的幾條子路線（停靠方式不同）算一種搭法：查一個時刻時留最近的一班，查一段時間時依時間排在一起。每一種再記下 first（排序用） */
function appTripsBusWays(array $ways, $back, $window)
{
    $out = [];
    foreach ($ways as $w) {
        $k = $w['route'] ?? 'i' . $w['i'];
        $out[$k] = isset($out[$k]) ? array_merge($out[$k], ['limited' => $out[$k]['limited'] && $w['limited'], 'hits' => array_merge($out[$k]['hits'], $w['hits'])]) : $w;
    }
    // 時段是從時刻條件那一頭往另一頭列；查一個時刻是最早到（最晚出發）的那一班
    return array_map(function ($w) use ($back, $window) {
        $key = $window === $back ? 'ArrivalMinute' : 'DepartureMinute';
        usort($w['hits'], function ($a, $b) use ($key, $back) { return $back ? $b[$key] <=> $a[$key] : $a[$key] <=> $b[$key]; });
        $w['hits'] = array_slice($w['hits'], 0, $window ? max(1, (int) APP_TRIPS_BUS_RUNS) : 1);
        return $w + ['first' => $back ? -$w['hits'][0]['DepartureMinute'] : $w['hits'][0]['ArrivalMinute']];
    }, array_values($out));
}

/** 一種公車搭法的班次：查一個時刻時是最近的一班，查一段時間時是時段裡的每一班（最多 APP_TRIPS_BUS_RUNS 班）。每一筆是 appTripsBusPart 加整趟的起迄與 known */
function appTripsBusRuns(array $j, array $at, array $env)
{
    $back = $at['by'] === 'arr';
    $out = [];
    $t = $at['minute'];
    while (count($out) < (isset($at['end']) ? max(1, (int) APP_TRIPS_BUS_RUNS) : 1)) {
        $hit = appPlanCatch($j, $t, $back, false, $env);
        if ($hit === null) {
            break;
        }
        $a = $hit[3][0][0];
        $b = end($hit[3])[1];
        if (isset($at['end']) && ($back ? $b < $at['end'] : $a > $at['end'])) {
            break;
        }
        $out[] = appTripsBusPart($hit[0], $hit[3]) + ['DepartureMinute' => $a, 'ArrivalMinute' => $b, 'known' => $hit[2]];
        // 固定時刻的班次接著找下一班；只知道班距、首末班的隔一段時間才列下一筆
        $exact = $hit[2] && appTripsExact($hit[0], $hit[3], $back, $env);
        $step = $exact ? 1 : max(1, (int) APP_TRIPS_BUS_STEP);
        $t = $back ? min($t - 1, $b - $step) : max($t + 1, $a + $step);
    }
    return $out;
}

/** 時刻條件那一頭的第一段是不是照班表推算的時刻（不是照班距排的） */
function appTripsExact(array $j, array $times, $back, array $env)
{
    $ids = array_keys(array_filter($j['Legs'], function ($l) { return $l['Type'] === 'ride'; }));
    $i = $back ? end($ids) : $ids[0];
    foreach ([-1, 0, 1] as $d) {
        foreach ($env['busRuns']($j['Legs'][$i], $env['day']->modify(($d < 0 ? '' : '+') . $d . ' days')) ?? [] as $r) {
            if ($r[0] === $r[1] && empty($r[2]) && $r[0] + $d * 1440 === $times[$i][0]) {
                return true;
            }
        }
    }
    return false;
}

/** public_bus_od/plan 的方案＋每一段的 [起, 迄] → 和鐵路同樣格式的 ['Legs', 'Fare'] */
function appTripsBusPart(array $j, array $times)
{
    $legs = [];
    foreach ($j['Legs'] as $i => $l) {
        list($a, $b) = $times[$i];
        if ($l['Type'] !== 'ride') {
            // 步行的起訖名稱由 appTripsJoin 照前後兩段補上
            $legs[] = ['Type' => 'walk', 'From' => null, 'To' => null, 'Minutes' => $l['Minutes'], 'Meters' => $l['Meters'], 'Source' => 'estimate', 'Videos' => []];
            continue;
        }
        $city = $l['Scope'] !== 'THB';
        $stop = function ($s) { return ['StationUID' => 'STOP-' . $s['StopUID'], 'StationName' => $s['StopName']] + $s; };
        $legs[] = ['Mode' => 'bus', 'System' => $city ? 'CITY' : 'INTERCITY', 'LineUID' => ($city ? 'CITY-' : 'INTERCITY-') . $l['RouteUID'], 'LineName' => $l['RouteName'],
                   'From' => $stop($l['From']), 'To' => $stop($l['To']), 'DepartureMinute' => $a, 'ArrivalMinute' => $b, 'DepartureTime' => appTripsHM($a), 'ArrivalTime' => appTripsHM($b),
                   'DepartureSource' => 'estimate', 'ArrivalSource' => 'estimate', 'TravelMinutes' => $b - $a, 'Destination' => ['StationName' => $l['Headsign']], 'RouteKey' => appTripsBusCode($l)] + $l;
    }
    return ['Legs' => $legs, 'Fare' => $j['Fare']];
}

function appTripsHM($m)
{
    return appHM((($m % 1440) + 1440) % 1440);
}

/** 公車段在路由字串裡的寫法：這個方向只有一條子路線時寫 RouteUID 就夠，不只一條時指定 SubRouteUID */
function appTripsBusCode(array $l)
{
    static $n = [];
    $k = $l['RouteUID'] . '|' . $l['Direction'];
    if (!isset($n[$k])) {
        $n[$k] = (int) appBusDb()->row('SELECT COUNT(*) AS n FROM subroute WHERE route_uid = ? AND direction = ?', [$l['RouteUID'], $l['Direction']])['n'];
    }
    return ($l['Scope'] === 'THB' ? 'INTERCITY-' : 'CITY-') . $l['RouteUID']
         . ($n[$k] > 1 ? '.sub-' . $l['SubRouteUID'] . '-' . $l['Direction'] . ($l['Variant'] ? '-' . $l['Variant'] : '') : '');
}

// ================================================================
// 合成一個方案

/**
 * 把前後幾部分（['Legs', 'Fare']，依時間先後）接成一個方案：補上步行的起訖、合併連續的步行、票價分段重新編號，產生路由字串。
 * $kind：rail｜mixed｜bus；$more：另外要帶的欄位
 */
function appTripsJoin(array $parts, array $from, array $to, $kind, array $more = [])
{
    $legs = [];
    $segs = [];
    $total = 0;
    foreach ($parts as $p) {
        $at = [];   // 這一部分的第幾段 → 整趟的第幾段
        foreach ($p['Legs'] as $i => $l) {
            $last = count($legs) - 1;
            // 前一段走到的是經由站（Via，appTripsFixedAt）時不合併
            if ($l['Type'] === 'walk' && $last >= 0 && $legs[$last]['Type'] === 'walk' && empty($legs[$last]['Via'])) {
                // 站內轉乘的步行只有分鐘、沒有距離：和要自行前往的那一段（Far）合併時，留下那一段的距離
                $w = [$legs[$last], $l];
                $far = array_values(array_filter($w, function ($x) { return !empty($x['Far']); }));
                $meters = isset($l['Meters'], $legs[$last]['Meters']) ? $legs[$last]['Meters'] + $l['Meters'] : ($far[0]['Meters'] ?? null);
                $legs[$last] = array_merge($legs[$last], ['To' => $l['To'], 'Minutes' => $legs[$last]['Minutes'] + $l['Minutes'], 'Videos' => array_merge($legs[$last]['Videos'] ?? [], $l['Videos'] ?? [])],
                                           ['Meters' => $meters], $far ? ['Far' => true] : []);
                $at[$i] = $last;
                continue;
            }
            if (isset($l['FareSegment'])) {
                $l['FareSegment'] += count($segs);
            }
            $legs[] = $l;
            $at[$i] = $last + 1;
        }
        foreach ($p['Fare']['Segments'] ?? [] as $s) {
            $s['Legs'] = array_map(function ($i) use ($at) { return $at[$i]; }, $s['Legs']);
            $segs[] = $s;
        }
        if ($p['Fare'] !== null) {
            $total = $total === null || !is_numeric($p['Fare']['Total'] ?? null) ? null : $total + $p['Fare']['Total'];
        }
    }
    $n = count($legs);
    $edge = function (array $e) { return ['StationUID' => $e['code'], 'StationName' => $e['name']]; };
    $brief = function (array $s) { return ['StationUID' => $s['StationUID'], 'StationName' => $s['StationName']]; };
    foreach ($legs as $i => $l) {
        if ($l['Type'] === 'walk') {
            $legs[$i]['From'] = $i === 0 ? $edge($from) : ($l['From'] ?? $brief($legs[$i - 1]['To']));
            $legs[$i]['To'] = $i === $n - 1 ? $edge($to) : (empty($l['Via']) ? $brief($legs[$i + 1]['From']) : $l['To']);
        }
    }
    $rides = array_values(array_filter($legs, function ($l) { return $l['Type'] === 'ride'; }));
    // 頭尾的步行可能不只一段：經由站就在起點或終點旁邊時，到經由站、離開經由站各一段
    $walk = function (array $list) {
        $m = 0;
        foreach ($list as $l) {
            if ($l['Type'] !== 'walk') {
                break;
            }
            $m += $l['Minutes'];
        }
        return $m;
    };
    $lead = $walk($legs);
    $tail = $walk(array_reverse($legs));
    $dep = $rides[0]['DepartureMinute'] - $lead;
    $arr = end($rides)['ArrivalMinute'] + $tail;
    return ['Kind' => $kind, 'route' => appTripsRoute($legs), 'RouteText' => appTripsRouteText($legs), 'TransferCount' => count($rides) - 1,
            'DepartureMinute' => $dep, 'ArrivalMinute' => $arr, 'DepartureTime' => appTripsHM($dep), 'ArrivalTime' => appTripsHM($arr), 'TravelMinutes' => $arr - $dep, 'Tags' => [],
            'Legs' => $legs, 'Fare' => ['Total' => $segs ? $total : null, 'Complete' => $segs && $total !== null, 'Segments' => $segs]] + $more;
}

/** 方案 → 路由字串。兩段之間不是同一支站牌、中間又沒有步行段（同名的對向站牌）時補一個 walk */
function appTripsRoute(array $legs)
{
    $out = [$legs[0]['From']['StationUID']];
    foreach ($legs as $l) {
        if (end($out) !== $l['From']['StationUID']) {
            array_push($out, 'walk', $l['From']['StationUID']);
        }
        if ($l['Type'] === 'walk') {
            $out[] = 'walk-' . max(1, min((int) APP_ROUTE_WALK_MAX, (int) $l['Minutes']));
        } elseif (($l['Mode'] ?? '') === 'bus') {
            $out[] = $l['RouteKey'];
        } else {
            $out[] = $l['RouteLine'] ?? (in_array($l['System'], FINDER_TRAIN_SYSTEMS, true) ? $l['System'] : $l['LineUID']);
            if (($l['Class'] ?? null) !== null && appClassHasSplit($l['System'])) {
                $out[] = $l['Class'];
            }
        }
        $out[] = $l['To']['StationUID'];
    }
    return implode('.', $out);
}

/** 給畫面顯示的路由文字，寫法同 appRouteText */
function appTripsRouteText(array $legs)
{
    $name = function ($s) { return $s['StationName']['Zh_tw'] ?? $s['StationUID']; };
    $s = $name($legs[0]['From']);
    foreach ($legs as $l) {
        $mid = $l['Type'] === 'walk' ? '步行 ' . $l['Minutes'] . ' 分' : ($l['LineName']['Zh_tw'] ?? $l['LineUID']) . (empty($l['ClassLabel']) ? '' : '（' . $l['ClassLabel'] . '）');
        $s .= ' ─' . $mid . '→ ' . $name($l['To']);
    }
    return $s;
}

// ================================================================
// 標籤、排序

/** 幾種來源的方案合在一起：重新標最早到達（以抵達為準時最晚出發）、最短時間、最少轉乘、最便宜，再排序。鐵路自己的標籤（不搭高鐵最快…）照留。$more：另外要列的（國道客運幹線），不參加挑選，也不影響 $list 留下哪些 */
function appTripsRank(array $list, array $q, $window, $both = true, array $more = [])
{
    $seen = [];
    $once = function ($j) use (&$seen) {
        $k = $j['route'] . '|' . $j['DepartureMinute'] . '|' . $j['ArrivalMinute'];
        return isset($seen[$k]) ? false : ($seen[$k] = true);
    };
    $list = array_values(array_filter($list, $once));
    if ($list) {
        $list = appTripsDrop($list, $q['by'] === 'arr', $window, $both && $q['rail'] && $q['bus']);
    }
    // 挑完再算一次重複：和列出來的一樣才不加
    $seen = [];
    $list = array_values(array_filter(array_merge($list, $more), $once));
    if (!$list) {
        return [];
    }
    $short = min(array_column($list, 'TravelMinutes'));
    foreach ($list as &$j) {
        // 慢很多的（同 journeys 的 _slow）、一天只有幾小時有車的排後面；查一個時刻時每一筆都是一種走法的代表，不看慢不慢
        $j['_slow'] = ($q['day'] ?? null) === null && !empty($j['Limited']) || ($window && $j['TravelMinutes'] > $short * 1.5 + 30);
    }
    unset($j);
    $back = $q['by'] === 'arr';
    $by = ['Fastest' => function ($j) use ($back) { return $j['_slow'] ? null : ($back ? -$j['DepartureMinute'] : $j['ArrivalMinute']); },
           'ShortestTime' => function ($j) { return $j['_slow'] ? null : $j['TravelMinutes']; },
           'FewestTransfers' => function ($j) { return $j['TransferCount']; },
           'Cheapest' => function ($j) { return $j['Fare']['Total'] ?? null; }];
    foreach ($list as &$j) {
        $j['Tags'] = array_values(array_diff($j['Tags'], array_keys($by), ['Direct']));
    }
    unset($j);
    foreach (array_reverse($by) as $tag => $f) {
        $v = array_filter(array_map($f, $list), function ($x) { return $x !== null; });
        foreach ($v ? array_keys($v, min($v)) : [] as $i) {
            array_unshift($list[$i]['Tags'], $tag);
        }
    }
    usort($list, appJourneySortCmp()[$q['sort']]);
    return array_map(function ($j) {
        unset($j['_slow']);
        if ($j['TransferCount'] === 0) {
            $j['Tags'][] = 'Direct';
        }
        return $j;
    }, $list);
}

/** 在同一站下車換別班的前後兩段鐵路合起來算票價（捷運、區間車沒有出站，是同一張票） */
function appTripsChanged(array $parts)
{
    $out = [];
    foreach ($parts as $i => $p) {
        $last = count($out) - 1;
        if (!empty($p['Change'])) {
            continue;
        }
        $bus = function ($x) { return in_array('bus', array_column($x['Legs'], 'Mode'), true); };
        if ($i > 0 && !empty($parts[$i - 1]['Change']) && $last >= 0 && !$bus($out[$last]) && !$bus($p)) {
            $legs = array_merge($out[$last]['Legs'], $p['Legs']);
            list($fare, $of) = appFareJourney($legs);
            foreach ($of as $n => $k) {
                $legs[$n]['FareSegment'] = $k;
            }
            $out[$last] = ['Legs' => $legs, 'Fare' => $fare] + $out[$last];
            continue;
        }
        $out[] = $p;
    }
    return $out;
}

/**
 * 沒有參考價值的公車與接駁方案不列（鐵路的已經由 journeys 挑過）：
 * 比最快的慢太多、轉乘又沒有比較少的；查一個時刻時，到得比較晚、花的時間多四成以上，轉乘和票價也都沒有比較好的；查一個時刻時，離查詢時刻比別的方案遠太多的（例如前一晚的末班車）；有別的走法時，要自己開車接駁的。
 * $both：鐵路、公車都要找。兩邊（有搭鐵路的、全程公車的）各至少留一種搭法，再慢也列；只找一種時也至少留一種
 */
function appTripsDrop(array $list, $back, $window, $both = false)
{
    $far = function ($j) { return $j['Kind'] !== 'rail' && in_array(true, array_column($j['Legs'], 'Far'), true); };
    $near = array_values(array_filter($list, function ($j) use ($far) { return !$far($j); }));
    $list = $near ?: $list;
    $max = min(array_column($list, 'TravelMinutes')) * 2 + 60;
    $few = min(array_column(array_filter($list, function ($j) use ($max) { return $j['TravelMinutes'] <= $max; }), 'TransferCount'));
    $first = $back ? max(array_column($list, 'DepartureMinute')) : min(array_column($list, 'ArrivalMinute'));
    $worse = function ($j) use ($list, $back) {
        foreach ($list as $k) {
            if ($j['TravelMinutes'] > $k['TravelMinutes'] * 1.4 && $k['TransferCount'] <= $j['TransferCount'] && empty($k['Limited'])
                && ($back ? $k['DepartureMinute'] >= $j['DepartureMinute'] : $k['ArrivalMinute'] <= $j['ArrivalMinute'])
                && (($j['Fare']['Total'] ?? null) === null || ($k['Fare']['Total'] ?? INF) <= $j['Fare']['Total'])) {
                return true;
            }
        }
        return false;
    };
    $keep = array_filter($list, function ($j) use ($max, $few, $first, $back, $window, $worse) {
        $late = $back ? $first - $j['DepartureMinute'] : $j['ArrivalMinute'] - $first;
        return $j['Kind'] === 'rail' || (($j['TravelMinutes'] <= $max || $j['TransferCount'] < $few) && ($window || ($late <= $max && !$worse($j))));
    });
    // 只找一種時整份算一邊：最快的離查詢時刻太遠、離得近的又太慢，兩個都不列就變成沒有方案
    foreach ($both ? [true, false] : [null] as $bus) {
        $side = $bus === null ? $list : array_filter($list, function ($j) use ($bus) {
            return (bool) array_filter($j['Legs'], function ($l) use ($bus) { return $l['Type'] === 'ride' && (($l['Mode'] ?? '') === 'bus') === $bus; });
        });
        if ($side && !array_intersect_key($side, $keep)) {
            // 查一段時間時留最快的那種搭法的每一班
            $cmp = appJourneySortCmp()[$window ? 'duration' : ($back ? 'late' : 'arrival')];
            $best = array_values($side);
            usort($best, function ($a, $b) use ($cmp) { return !empty($a['Limited']) <=> !empty($b['Limited']) ?: $cmp($a, $b); });
            $keep += array_filter($side, function ($j) use ($best) { return $j['route'] === $best[0]['route']; });
        }
    }
    return array_values($keep);
}

// ================================================================
// 指定路由

/**
 * 只搭這條路由（可以有公車）在時段裡的每一班。從時刻條件那一頭開始，一部分一部分接過去：連續的鐵路段一起查（journeys 的 routes），公車段照班表。
 * 起訖是座標、或和路由寫的不是同一支站牌時，路由的頭尾一定要寫得出來（STOP、StationUID 或 GEO 開頭的步行段）
 */
function appTripsFixed($code, array $from, array $to, array $at, array $q, array $env)
{
    return appTripsFixedRuns(appTripsFixedCheck($code, $from, $to, $q, $env), $from, $to, $at, $q, $env);
}

/** 路由字串 → appTripsFixedParts；寫錯、起訖不同、用了沒選的交通工具時回 40023。有經由站（$env['vias']）時段數上限跟著加 */
function appTripsFixedCheck($code, array $from, array $to, array $q, array $env)
{
    try {
        $r = appRouteParse($code, APP_ROUTE_MAX_LEGS * (count($env['vias'] ?? []) + 1));
        foreach ([[$r['Legs'][0]['From'], $from], [end($r['Legs'])['To'], $to]] as $x) {
            if (!appTripsAtEnd($x[0], $x[1])) {
                throw new InvalidArgumentException('路由的起訖要與 from、to 相同');
            }
        }
        $parts = appTripsFixedParts($r, $env);
    } catch (InvalidArgumentException $e) {
        appFail(40023, ['detail' => $e->getMessage()], ['route' => $code]);
    }
    foreach ($parts as $p) {
        if ($p['kind'] === 'bus' ? !$q['bus'] : ($p['kind'] === 'rail' && !$q['rail'])) {
            appFail(40023, ['detail' => '路由裡有沒有選用的交通工具'], ['route' => $code]);
        }
        $conf = $p['kind'] === 'rail' ? appRouteExtraConflicts($p['route'], $q['extra']) : ($p['kind'] === 'bus' && !empty($q['no_coach']) && appTripsHasCoach($p['journey']) ? ['路由裡有國道客運，但 extra 含 4（不搭國道客運）'] : []);
        if ($conf) {
            appFail(40023, ['detail' => implode('；', $conf)], ['route' => $code]);
        }
    }
    return $parts;
}

/** 方案裡有沒有搭國道客運（資料標成 BusRouteType 13 的路線） */
function appTripsHasCoach(array $j)
{
    foreach ($j['Legs'] as $l) {
        if (isset($l['RouteUID']) && (int) (appBusDb()->row('SELECT route_type FROM route WHERE route_uid = ?', [$l['RouteUID']])['route_type'] ?? 0) === APP_BUS_TYPE_FREEWAY) {
            return true;
        }
    }
    return false;
}

/** 一條路由（appTripsFixedParts）在時段裡的每一班，最多 $q['limit'] 班 */
function appTripsFixedRuns(array $parts, array $from, array $to, array $at, array $q, array $env)
{
    $back = $at['by'] === 'arr';
    $out = [];
    $t = $at['minute'];
    while (count($out) < $q['limit'] && ($back ? $t >= $at['end'] : $t <= $at['end'])) {
        $j = appTripsFixedAt($parts, $t, $back, $from, $to, $q, $env);
        if ($j === null || ($back ? $j['ArrivalMinute'] < $at['end'] : $j['DepartureMinute'] > $at['end'])) {
            break;
        }
        $out[] = $j;
        $t = $back ? min($t - 1, $j['ArrivalMinute'] - 1) : max($t + 1, $j['DepartureMinute'] + 1);
    }
    return $out;
}

/** 路由的頭（尾）是不是這次查詢的起點（終點）：同一個代碼、別名站（臺北-環島），或這一端可以用的站牌（一出發就上車，沒有步行段） */
function appTripsAtEnd($code, array $end)
{
    $alias = appNoTransferStations();
    if ($code === $end['code'] || ($alias[$code] ?? null) === $end['code'] || ($alias[$end['code']] ?? null) === $code) {
        return true;
    }
    $e = appTripsEndCode($code);
    if ($e !== null && $e['type'] === 'geo') {
        return appTripsGeoCode([$e['lat'], $e['lon']]) === $end['code'];
    }
    return $e !== null && $e['type'] === 'stop' && $end['od'] !== null && isset(appBusOdEndpoint($end['od'])['stops'][$e['stop']]);
}

/** 解析好的路由 → 依序的部分：['kind' => walk, 'minutes', 'leg'（路由寫的那一段）]、['kind' => rail, 'route'（appRouteValidate 的結果）]、['kind' => bus, 'ride'（appPlanCatch 用的搭乘段）] */
function appTripsFixedParts(array $r, array $env)
{
    $parts = [];
    $rail = [];
    $isRail = function ($uid) use ($env) { return isset($env['stations'][$uid]); };
    $flush = function () use (&$rail, &$parts) {
        if ($rail) {
            $x = ['Stations' => array_merge([$rail[0]['From']], array_column($rail, 'To')), 'Legs' => $rail];
            $parts[] = ['kind' => 'rail', 'route' => appRouteValidate($x, appDb(), appModel())];
            $rail = [];
        }
    };
    $n = count($r['Legs']);
    foreach ($r['Legs'] as $i => $l) {
        // 走到同一站：在經由站下車換別班車（via.php）
        if (!empty($env['vias']) && $l['Type'] === 'walk' && $l['From'] === $l['To']) {
            $flush();
            $parts[] = ['kind' => 'change', 'minutes' => $l['Minutes'] ?? ($isRail($l['From']) ? appChangeMinutes(appModel(), $l['From']) : 1)];
            continue;
        }
        // 經由的車站前後都是步行、或兩站之間沒有步行轉乘資料：車站之間的步行不和火車一起驗證
        $apart = false;
        if (!empty($env['vias']) && $l['Type'] === 'walk' && $isRail($l['From']) && $isRail($l['To'])) {
            $w = transferWalk(appModel(), $l['From'], $l['To'], true, true);
            $apart = $w === null || $n === 1 || ($i > 0 && $r['Legs'][$i - 1]['Type'] === 'walk') || ($i < $n - 1 && $r['Legs'][$i + 1]['Type'] === 'walk');
            $l['Minutes'] = $l['Minutes'] ?? ($apart ? $w['Minutes'] ?? null : null);
        }
        if (($l['Mode'] ?? '') === 'bus') {
            $flush();
            $parts[] = ['kind' => 'bus', 'journey' => appTripsFixedBus($l, $env['until'] ?? null)];
        } elseif ($l['Type'] === 'walk' && ($apart || !($isRail($l['From']) && $isRail($l['To'])))) {
            $flush();
            // 兩支站牌之間沒寫分鐘的是同名的對向站牌：和一般查詢一樣不算步行，路由字串由 appTripsRoute 照樣補上
            if (isset($l['Minutes']) || strpos($l['From'], 'STOP-') !== 0 || strpos($l['To'], 'STOP-') !== 0) {
                $parts[] = ['kind' => 'walk', 'minutes' => $l['Minutes'] ?? 1, 'leg' => $l];
            }
        } else {
            $rail[] = $l;
        }
    }
    $flush();
    return $parts;
}

/**
 * 路由字串的公車段 → public_bus_od/plan 格式的方案（只有這一段），票價一起查好。沒指定子路線時每一條都算，其他幾條放 Others，由 appTripsFixedAt 挑接得上的。
 * $until：最晚算到什麼時候（appTick）
 */
function appTripsFixedBus(array $l, $until = null)
{
    $uid = function ($code) {
        $e = appTripsEndCode($code);
        if ($e === null || $e['type'] !== 'stop') {
            throw new InvalidArgumentException('「' . $code . '」：公車段的兩端要是站牌 STOP-<StopUID>');
        }
        return $e['stop'];
    };
    $a = $uid($l['From']);
    $b = $uid($l['To']);
    $plan = appBusOdPlan(appBusOdEndpoint(['kind' => 'stop', 'stops' => [$a]]), appBusOdEndpoint(['kind' => 'stop', 'stops' => [$b]]), 1, $until, true, $l['RouteUID']);
    $exact = $near = [];
    foreach ($plan['Journeys'] as $j) {
        if ($j['Kind'] !== 'direct') {
            continue;
        }
        foreach ($j['Legs'] as $i => $x) {
            if ($x['Type'] === 'ride' && $x['RouteUID'] === $l['RouteUID'] && ($l['SubRouteUID'] === null || ($x['SubRouteUID'] === $l['SubRouteUID'] && $x['Direction'] === $l['Direction'] && $x['Variant'] === $l['Variant']))) {
                $x['FareSegment'] = 0;
                $seg = $j['Fare']['Segments'][0];
                $seg['Legs'] = [0];
                $new = ['Kind' => 'direct', 'Tags' => [], 'EstMinutes' => $x['EstMinutes'], 'Transfers' => 0, 'Limited' => $j['Limited'], 'Legs' => [$x],
                        'Fare' => ['Total' => $seg['Price'], 'TotalVaries' => $seg['Prices'] !== null, 'Segments' => [$seg]]];
                if ($x['From']['StopUID'] === $a && $x['To']['StopUID'] === $b) {
                    $exact[] = $new;
                } else {
                    $near[] = $new;
                }
            }
        }
    }
    $all = $exact ?: $near;
    if (!$all) {
        throw new InvalidArgumentException('公車 ' . $l['RouteUID'] . ' 從 ' . $a . ' 到不了 ' . $b);
    }
    return array_shift($all) + ['Others' => $l['SubRouteUID'] === null ? $all : []];
}

/** 公車段（appTripsFixedBus）對時刻，回傳同 appPlanCatch。有好幾條子路線可以搭時，用最早到的那一條（$back：最晚開的），那天沒開的不算 */
function appTripsCatchBus(array $bus, $t, $back, array $env)
{
    $hit = null;
    foreach (array_merge([$bus], $bus['Others'] ?? []) as $j) {
        $x = appPlanCatch($j, $t, $back, false, $env);
        if ($x !== null && ($hit === null || ($back ? $x[3][0][0] > $hit[3][0][0] : end($x[3])[1] < end($hit[3])[1]))) {
            $hit = $x;
        }
    }
    return $hit;
}

/** 這條路由在 $t 以後（$back：以前到）最近的一班；接不起來回 null。$env['span']：鐵路段最多往後（前）看幾分鐘，沒有是一個營運日；有經由站時近的時段沒有車會再看一整天 */
function appTripsFixedAt(array $parts, $t, $back, array $from, array $to, array $q, array $env)
{
    $done = [];
    // 走到經由站再走出去：兩段步行分開列，中間寫得出經由站
    $edge = [];
    foreach ($env['vias'] ?? [] as $v) {
        $edge[$v['code']] = ['StationUID' => $v['code'], 'StationName' => $v['name']];
    }
    $limited = false;
    $week = null;
    $known = true;
    $hasBus = false;
    // 一班車的頭（$end 是 false）或尾是哪一班，換車時不可以又是它
    $runOf = function ($j, $end) {
        $rides = array_values(array_filter($j['Legs'] ?? [], function ($l) { return $l['Type'] === 'ride'; }));
        $l = $rides ? $rides[$end ? count($rides) - 1 : 0] : null;
        return $l === null ? null : [$l['System'] ?? null, $l['RunCode'] ?? $l['TrainNo'] ?? null];
    };
    $avoid = null;
    foreach ($back ? array_reverse($parts) : $parts as $p) {
        if ($p['kind'] === 'change') {
            $avoid = $done ? $runOf(end($done), !$back) : null;
            $t += ($back ? -1 : 1) * $p['minutes'];
            $done[] = ['Change' => true, 'Legs' => [], 'Fare' => null];
            continue;
        }
        if ($p['kind'] === 'walk') {
            $t += ($back ? -1 : 1) * $p['minutes'];
            $via = $edge[$p['leg']['To'] ?? ''] ?? null;
            $done[] = ['Legs' => [['Type' => 'walk', 'From' => null, 'To' => $via, 'Minutes' => $p['minutes'], 'Meters' => $p['leg']['Meters'] ?? null, 'Source' => 'route', 'Videos' => []]
                                  + (empty($p['leg']['Far']) ? [] : ['Far' => true]) + ($via === null ? [] : ['Via' => true])], 'Fare' => null];
        } elseif ($p['kind'] === 'bus') {
            $hit = appTripsCatchBus($p['journey'], $t, $back, $env);
            if ($hit === null) {
                return null;
            }
            $done[] = appTripsBusPart($hit[0], $hit[3]);
            $t = $back ? $hit[3][0][0] : end($hit[3])[1];
            $limited = $limited || $hit[0]['Limited'];
            $known = $known && $hit[2];
            $hasBus = true;
        } else {
            $st = $p['route']['Stations'];
            $full = APP_SERVICE_DAY_END - APP_SERVICE_DAY_START;
            $span = min((int) ($env['span'] ?? PHP_INT_MAX), appTimeWindowSpan() ?? $full);
            // 有經由站時，半夜、班次少的地方要等很久也要接得起來：近的時段沒有車才看一整天
            foreach (empty($env['vias']) ? [$span] : array_unique([$span, $full]) as $m) {
                list($data, , $axis) = appTripsWindow($st[0], end($st), $q['week'], $back ? $t - $m : $t, $back ? $t : $t + $m, ['limit' => APP_JOURNEYS_LIMIT_MAX, 'sort' => $back ? 'late' : 'arrival'] + $q,
                                                      $env['until'], [['route' => appRouteFormat($p['route']), 'legs' => $p['route']['Legs']]]);
                if ($avoid !== null && $avoid[1] !== null) {
                    $data['journeys'] = array_values(array_filter($data['journeys'], function ($j) use ($runOf, $avoid, $back) { return $runOf($j, $back) !== $avoid; }));
                }
                if ($data['journeys']) {
                    break;
                }
            }
            if (!$data['journeys']) {
                return null;
            }
            $j = $data['journeys'][0];
            $j = $axis ? appJourneyShift($j, $axis * 1440) : $j;
            $done[] = $j;
            $week = $j['Week'] ?? $week;
            $t = $back ? $j['DepartureMinute'] : $j['ArrivalMinute'];
        }
        $avoid = null;
    }
    $done = appTripsChanged($back ? array_reverse($done) : $done);
    if (!array_filter($done, function ($p) { return in_array('ride', array_column($p['Legs'], 'Type'), true); })) {
        return null;
    }
    return appTripsJoin($done, $from, $to, !$hasBus && $from['station'] && $to['station'] ? 'rail' : ($hasBus && $week === null ? 'bus' : 'mixed'),
                        ['Week' => $week, 'Limited' => $limited, 'Uncertain' => $hasBus ? [$known ? 'busEstimate' : 'bus'] : []]);
}
