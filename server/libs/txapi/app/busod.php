<?php
/**
 * public_bus_od：公車起訖查詢（直達與一次轉乘；規劃 /mnt/project-files/bus_od/plan-od-direct-transfer.md，Melix 2026-12-23 照建議定案）。
 *
 * 起點、終點各用一種寫法（三種選站法都轉成這些）：
 *   station  站位鍵 Scope:StationID（可多個）：站名搜尋、附近站位的結果
 *   stop     StopUID（可多個）：從路線站牌清單點的站
 *   lat/lon/r 座標＋半徑：地圖定位
 *
 * 站位（Melix：StationID 一樣就是同一套比對，要合併，這跟縣市無關）：
 *   - 同範圍同 StationID 一定合併；不同範圍同 StationID 且相距 APP_BUS_OD_SAME_ID_M（500 m）內才合併
 *     （離線資料：雙北、公路客運與各縣市等 17 組範圍對同號必同地，其他同號必相距 1 km 以上）
 *   - 起訖用站位或站牌指定時，同名且 APP_BUS_OD_SAME_NAME_M（100 m）內的其他站位（多半是對向）一起帶進來
 *   - 轉乘點：同站牌、同站位，或同名且 100 m 內（換到不同站牌時中間是步行段）
 *
 * 比對：
 *   到底站接著開回程的也算直達（busthru.php；乘車段多 Through，To 的站序是另一個方向的）
 *   直達＝起點之後的站序裡有終點（上車站不是只下車、下車站不是只上車；只有國道客運看這個限制，見 bus.php 的 appBusLimitSql）
 *   一次轉乘＝起點之後的站與終點之前的站有同一站位；同一路線、任一段本身就直達、轉乘站就是起訖站位的不列
 *   篩選：轉乘站離任一起訖站牌 300 m 內（走過去搭直達較快）、乘車距離超過起訖直線 2 倍（且超過 3 km）、
 *         估計時間比最佳慢 1.5 倍加 15 分以上，都不列
 *   卡片：同轉乘站名＋同第二段路線的第一段路線並列（估計時間在最佳 5 分內），再把第一段路線組相同的第二段路線並列
 *   估計時間（排序用）：站牌座標逐段距離 ÷ 速度（公路客運 36 km/h、其他 15 km/h）＋每站 0.5 分＋轉乘 8 分＋步行 75 m/分；
 *     市區公車相鄰兩站相距 APP_BUS_OD_LONG_METERS 公尺以上的那一段，車程乘以 APP_BUS_OD_LONG_PERCENT%（快速公車中間不停的長段，appBusOdDrive）；
 *     國道客運（BusRouteType 13）上下車站的生活圈不同而且不相鄰時（台北到新竹以南，中間至少跨過桃園），車程乘以 APP_BUS_OD_FREEWAY_PERCENT%（appBusOdMinutes）；
 *     國道客運班次有逐站時刻的，不用距離估，照班表（appBusRunTimes）
 *   不看時刻：每段附營運時段（臺北、新北用首末班，其他用班表與班距的最早、最晚），不到 4 小時標 Limited 並排在後面
 *   票價：每段代表路線的全票（appBusFareLegCalc，與 public_bus_fare/pair 相同），各段相加，不算轉乘優惠
 *   指定的站位、站牌之間一條都找不到時，放寬到附近的站牌再找一次（appBusOdWide）
 */

const APP_BUS_OD_SAME_ID_M = 500;     // 不同範圍同 StationID 視為同一站位的距離
const APP_BUS_OD_SAME_NAME_M = 100;   // 同名站位視為同一處（對向、各自編號）的距離
const APP_BUS_OD_WALK_NEAR_M = 300;   // 轉乘站離起訖這麼近就不列（走過去搭直達）
const APP_BUS_OD_DETOUR = 2;          // 乘車距離超過起訖直線距離的倍數就不列
const APP_BUS_OD_DETOUR_MIN_M = 3000; // 繞路判斷的最小距離
const APP_BUS_OD_SLOW_RATIO = 1.5;    // 比最佳慢這麼多倍＋APP_BUS_OD_SLOW_PLUS 分就不列
const APP_BUS_OD_SLOW_PLUS = 15;
const APP_BUS_OD_ALT_WITHIN = 5;      // 卡片並列的路線：估計時間在最佳幾分內
const APP_BUS_OD_XFER_MIN = 8;        // 轉乘懲罰（分）
const APP_BUS_OD_DWELL_MIN = 0.5;     // 每站停靠（分）
const APP_BUS_OD_WALK_MPM = 75;       // 步行（公尺／分）
const APP_BUS_OD_SPEED_INTERCITY = 600;   // 公路客運（公尺／分）
const APP_BUS_OD_SPEED_CITY = 250;        // 其他（公尺／分）
const APP_BUS_TYPE_FREEWAY = 13;          // BusRouteType：國道客運（12 是一般公路客運）
const APP_BUS_OD_LIMITED_MIN = 240;   // 營運時段短於這麼多分鐘標 Limited
const APP_BUS_OD_RAIL_HINT_MIN = 120; // 最快的估計時間達這麼多分鐘時建議改搭軌道（兩端 1.5 km 內要各有軌道車站）
const APP_BUS_OD_ALT_MAX = 8;         // 每段最多列幾條並列路線

function actionPublicBusOd()
{
    appBusGate();
    $r = '（預設 ' . APP_BUS_NEARBY_RADIUS_DEFAULT . '，1～' . APP_BUS_NEARBY_RADIUS_MAX . '）';
    appDispatch('public_bus_od', [
        'plan' => ['appPublicBusOdPlan', '起訖查詢：直達與一次轉乘（不看時刻，依站間距離估計時間排序），每段附全票與營運時段；回應格式比照軌道的方案（Legs、Fare.Segments、Tags）。指定的站位、站牌之間找不到時，放寬到兩端附近的站牌再找，Widened 是放寬的公尺數（沒有放寬是 null），走過去的那一段在 Legs 裡',
                   ['from_station' => '起點站位鍵 Scope:StationID，可多個（與 from_stop、from_lat 三選一）',
                    'from_stop' => '起點站牌 StopUID，可多個',
                    'from_lat' => '起點緯度（帶 from_lon）', 'from_lon' => '起點經度', 'from_r' => '起點半徑公尺' . $r,
                    'to_station' => '終點站位鍵（同上）', 'to_stop' => '終點站牌 StopUID', 'to_lat' => '終點緯度', 'to_lon' => '終點經度', 'to_r' => '終點半徑公尺' . $r,
                    'limit' => '轉乘方案數 1～' . APP_BUS_OD_LIMIT_MAX . '（預設 ' . APP_BUS_OD_LIMIT_DEFAULT . '；直達全列）'],
                   txapiUrl('public_bus_od', 'plan', ['from_station' => 'TPE:2219', 'to_station' => 'TPE:1000548'])],
    ]);
}

function appPublicBusOdPlan()
{
    $o = appBusOdEndpointParam('from');
    $d = appBusOdEndpointParam('to');
    $limit = appParamInt('limit', APP_BUS_OD_LIMIT_DEFAULT, 1, APP_BUS_OD_LIMIT_MAX);
    $O = appBusOdEndpoint($o);
    $D = appBusOdEndpoint($d);
    $plan = appBusOdPlan($O, $D, $limit);
    $wide = $plan['Journeys'] ? null : appBusOdWide($O, $D);
    if ($wide) {
        $plan = appBusOdPlan($wide[0], $wide[1], $limit);
    }
    appSend($plan + ['Widened' => $wide ? (int) APP_BUS_OD_WIDEN_METERS : null], ['from' => $o, 'to' => $d, 'limit' => $limit]);
}

/**
 * 指定的站位、站牌之間找不到公車時，放寬到兩端附近 APP_BUS_OD_WIDEN_METERS 公尺內的站牌再找一次（Melix 2026-12-29）：原來指定的照舊，其他的加上走過去的距離；
 * 座標的那一端照自己的範圍。沒有可以放寬的（兩端都是座標、已經走得到、不放寬）回 null
 */
function appBusOdWide(array $O, array $D)
{
    $r = (int) APP_BUS_OD_WIDEN_METERS;
    $ends = [];
    $pos = [];
    foreach ([$O, $D] as $i => $E) {
        $c = $E['point'] !== null ? ['lat' => $E['point'][0] * 1e5, 'lon' => $E['point'][1] * 1e5] : appBusOdCentroid(array_column($E['stops'], 'row'));
        if ($c === null) {
            return null;
        }
        $pos[$i] = $c;
        $near = $E['point'] === null && $r > 0 ? appBusOdEndpoint(['kind' => 'geo', 'lat' => $c['lat'] / 1e5, 'lon' => $c['lon'] / 1e5, 'r' => $r]) : $E;
        $ends[$i] = ['stops' => $E['stops'] + $near['stops']] + $near;
    }
    $more = count($ends[0]['stops']) > count($O['stops']) || count($ends[1]['stops']) > count($D['stops']);
    return $more && appBusOdDist($pos[0], $pos[1]) > $r ? $ends : null;
}

/** 讀 from_／to_ 參數：['kind' => station|stop|geo, …] */
function appBusOdEndpointParam($p)
{
    $station = appParamList($p . '_station');
    $stop = appParamList($p . '_stop');
    $lat = appParam($p . '_lat');
    $lon = appParam($p . '_lon');
    $kinds = ($station ? 1 : 0) + ($stop ? 1 : 0) + ($lat !== null || $lon !== null ? 1 : 0);
    if ($kinds !== 1) {
        appFail(40021, ['param' => $p . '_station', 'detail' => $p . '_station、' . $p . '_stop、' . $p . '_lat＋' . $p . '_lon 三選一']);
    }
    $max = APP_BUS_SEARCH_LIMIT_MAX;
    if (count($station) > $max || count($stop) > $max) {
        appFail(40020, ['param' => $p, 'detail' => '最多 ' . $max . ' 個']);
    }
    if ($station) {
        foreach ($station as $k) {
            if (!preg_match('/^[A-Z]{3}:[^:,]+$/', $k) || substr($k, -2) === ':0') {
                appFail(40020, ['param' => $p . '_station', 'detail' => '站位鍵是 Scope:StationID，例如 TPE:2219']);
            }
        }
        return ['kind' => 'station', 'keys' => $station];
    }
    if ($stop) {
        return ['kind' => 'stop', 'stops' => $stop];
    }
    foreach ([$p . '_lat' => [$lat, -90, 90], $p . '_lon' => [$lon, -180, 180]] as $n => $v) {
        if ($v[0] === null || !is_numeric($v[0]) || (float) $v[0] < $v[1] || (float) $v[0] > $v[2]) {
            appFail(40020, ['param' => $n, 'detail' => '要是 ' . $v[1] . '～' . $v[2] . ' 的數字']);
        }
    }
    return ['kind' => 'geo', 'lat' => (float) $lat, 'lon' => (float) $lon,
            'r' => appParamInt($p . '_r', APP_BUS_NEARBY_RADIUS_DEFAULT, 1, APP_BUS_NEARBY_RADIUS_MAX)];
}

function appBusOdHasSid(array $s)
{
    return $s['station_id'] !== null && $s['station_id'] !== '' && (string) $s['station_id'] !== '0';
}

/** 兩個站牌的距離（公尺）；沒座標回 INF */
function appBusOdDist(array $a, array $b)
{
    if ($a['lat'] === null || $b['lat'] === null) {
        return INF;
    }
    return appBusDistance($a['lat'] / 1e5, $a['lon'] / 1e5, $b['lat'] / 1e5, $b['lon'] / 1e5);
}

/** 站牌列的平均座標（1e5 整數）；都沒座標回 null */
function appBusOdCentroid(array $rows)
{
    $pos = array_filter($rows, function ($r) {
        return $r['lat'] !== null;
    });
    if (!$pos) {
        return null;
    }
    return ['lat' => array_sum(array_column($pos, 'lat')) / count($pos), 'lon' => array_sum(array_column($pos, 'lon')) / count($pos)];
}

/** 站位（合併後）的站牌：同範圍同 StationID 全部，加上別的範圍同 StationID 且 500 m 內的 */
function appBusOdStationRows($scope, $sid)
{
    $rows = appBusDb()->all('SELECT * FROM stop WHERE station_id = ?', [(string) $sid]);
    $home = array_values(array_filter($rows, function ($r) use ($scope) {
        return $r['scope'] === $scope;
    }));
    if (!$home) {
        return [];
    }
    $c = appBusOdCentroid($home);
    return array_values(array_filter($rows, function ($r) use ($scope, $c) {
        return $r['scope'] === $scope || ($c !== null && appBusOdDist($r, $c) <= APP_BUS_OD_SAME_ID_M);
    }));
}

/** 站牌列加上同名、100 m 內的其他站位（各自展開成旗下全部站牌） */
function appBusOdSiblings(array $rows)
{
    $c = appBusOdCentroid($rows);
    if ($c === null) {
        return $rows;
    }
    $have = array_flip(array_column($rows, 'stop_uid'));
    $names = array_values(array_unique(array_column($rows, 'name_zh')));
    $dLat = (int) ceil(APP_BUS_OD_SAME_NAME_M / 1.1132);
    $dLon = (int) ceil(APP_BUS_OD_SAME_NAME_M / (1.1132 * max(0.01, cos(deg2rad($c['lat'] / 1e5)))));
    $near = appBusDb()->all('SELECT * FROM stop WHERE name_zh IN (' . implode(',', array_fill(0, count($names), '?')) . ')'
                            . ' AND lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?',
                            array_merge($names, [(int) ($c['lat'] - $dLat), (int) ($c['lat'] + $dLat), (int) ($c['lon'] - $dLon), (int) ($c['lon'] + $dLon)]));
    $seen = [];
    foreach ($near as $s) {
        if (isset($have[$s['stop_uid']]) || appBusOdDist($s, $c) > APP_BUS_OD_SAME_NAME_M) {
            continue;
        }
        $more = [$s];
        if (appBusOdHasSid($s)) {
            $k = $s['scope'] . ':' . $s['station_id'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $more = appBusOdStationRows($s['scope'], $s['station_id']);
        }
        foreach ($more as $m) {
            if (!isset($have[$m['stop_uid']])) {
                $have[$m['stop_uid']] = true;
                $rows[] = $m;
            }
        }
    }
    return $rows;
}

/**
 * 端點 → ['stops' => [stop_uid => ['row' => 列, 'walk' => 公尺]], 'point' => [lat, lon]|null, 'radius' => 公尺|null]
 * 站位鍵、站牌找不到回 40420
 */
function appBusOdEndpoint(array $p)
{
    $rows = [];
    $point = null;
    $add = function (array $list) use (&$rows) {
        foreach ($list as $r) {
            $rows[$r['stop_uid']] = $r;
        }
    };
    if ($p['kind'] === 'station') {
        foreach ($p['keys'] as $k) {
            [$scope, $sid] = explode(':', $k, 2);
            $list = appBusOdStationRows($scope, $sid);
            if (!$list) {
                appFail(40420, ['what' => '站位', 'id' => $k]);
            }
            $add(appBusOdSiblings($list));
        }
    } elseif ($p['kind'] === 'stop') {
        $found = appBusStops($p['stops']);
        foreach ($p['stops'] as $uid) {
            if (!isset($found[$uid])) {
                appFail(40420, ['what' => '站牌', 'id' => $uid]);
            }
            $s = $found[$uid];
            $add(appBusOdSiblings(appBusOdHasSid($s) ? appBusOdStationRows($s['scope'], $s['station_id']) : [$s]));
        }
    } else {
        $point = [$p['lat'], $p['lon']];
        $dLat = $p['r'] / 111320;
        $dLon = $p['r'] / (111320 * max(0.01, cos(deg2rad($p['lat']))));
        $hits = appBusDb()->all('SELECT * FROM stop WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?',
                                [(int) floor(($p['lat'] - $dLat) * 1e5), (int) ceil(($p['lat'] + $dLat) * 1e5),
                                 (int) floor(($p['lon'] - $dLon) * 1e5), (int) ceil(($p['lon'] + $dLon) * 1e5)]);
        $seen = [];
        foreach ($hits as $s) {
            if (appBusDistance($p['lat'], $p['lon'], $s['lat'] / 1e5, $s['lon'] / 1e5) > $p['r']) {
                continue;
            }
            if (!appBusOdHasSid($s)) {
                $add([$s]);
                continue;
            }
            $k = $s['scope'] . ':' . $s['station_id'];
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $add(appBusOdStationRows($s['scope'], $s['station_id']));
            }
        }
    }
    $stops = [];
    foreach ($rows as $uid => $r) {
        $walk = $point === null || $r['lat'] === null ? 0 : appBusDistance($point[0], $point[1], $r['lat'] / 1e5, $r['lon'] / 1e5);
        $stops[$uid] = ['row' => $r, 'walk' => $walk];
    }
    return ['stops' => $stops, 'point' => $point, 'radius' => $p['kind'] === 'geo' ? $p['r'] : null];
}

/** 端點的站位清單（輸出用）：依站位（範圍＋StationID）分組，座標法附 Distance，依距離、名稱排序 */
function appBusOdStationsOut(array $E)
{
    $rows = array_column($E['stops'], 'row');
    $walk = array_map(function ($x) {
        return $x['walk'];
    }, $E['stops']);
    $out = [];
    foreach (appBusStationsOf($rows) as $g) {
        $b = appBusStationBasic($g);
        if ($E['point'] !== null) {
            $b['Distance'] = (int) round(min(array_map(function ($s) use ($walk) {
                return $walk[$s['stop_uid']];
            }, $g['stops'])));
        }
        $out[] = $b;
    }
    usort($out, function ($a, $b) {
        return ($a['Distance'] ?? 0) <=> ($b['Distance'] ?? 0) ?: strcmp($a['StationName']['Zh_tw'], $b['StationName']['Zh_tw'])
            ?: strcmp($a['Scope'] . $a['StationID'], $b['Scope'] . $b['StationID']);
    });
    return $out;
}

/** 兩個站牌是否可以在那裡換車：同站牌、同站位（§站位規則），或同名且 100 m 內 */
function appBusOdSamePlace(array $a, array $b)
{
    if ($a['stop_uid'] === $b['stop_uid']) {
        return true;
    }
    if (appBusOdHasSid($a) && appBusOdHasSid($b) && (string) $a['station_id'] === (string) $b['station_id']
        && ($a['scope'] === $b['scope'] || appBusOdDist($a, $b) <= APP_BUS_OD_SAME_ID_M)) {
        return true;
    }
    return $a['name_zh'] === $b['name_zh'] && appBusOdDist($a, $b) <= APP_BUS_OD_SAME_NAME_M;
}

/** 離座標最近、1.5 km 內的軌道車站：['StationUID', 'Distance']|null */
function appBusOdNearRail(array $pos, array $pt)
{
    $best = null;
    foreach ($pos as $uid => $p) {
        if (abs($p['Lat'] - $pt[0]) > 0.02 || abs($p['Lon'] - $pt[1]) > 0.02) {
            continue;
        }
        $d = appBusDistance($pt[0], $pt[1], $p['Lat'], $p['Lon']);
        if ($d <= 1500 && ($best === null || $d < $best['Distance'])) {
            $best = ['StationUID' => $uid, 'Distance' => (int) round($d)];
        }
    }
    return $best;
}

function appBusOdSpeed($scope)
{
    return $scope === 'THB' ? APP_BUS_OD_SPEED_INTERCITY : APP_BUS_OD_SPEED_CITY;
}

/** 相鄰兩站相距 $d 公尺：屬於長段的公尺數（APP_BUS_OD_LONG_METERS 以上是全部，不到是 0） */
function appBusOdLong($d)
{
    return $d >= (int) APP_BUS_OD_LONG_METERS ? $d : 0;
}

/** 依距離估計坐幾分鐘：$cum 公尺，其中 $long 公尺是長段（appBusOdLong），$n 坐幾站。市區公車的長段開得比較快，公路客運的車速本來就比較高，不再加快 */
function appBusOdDrive($scope, $cum, $long, $n)
{
    $cum -= $scope === 'THB' ? 0 : $long * (1 - (int) APP_BUS_OD_LONG_PERCENT / 100);
    return $cum / appBusOdSpeed($scope) + APP_BUS_OD_DWELL_MIN * $n;
}

/** 一段公車估計坐幾分鐘：$route 路線列（scope、route_type），$cum 公尺、其中 $long 公尺是長段，$n 坐幾站，$from、$to 上下車站牌列（city）。
 * $ride：[搭哪個樣式（['sub', 'dir', 'var']）, 上車站序, 下車站序]，有給時國道客運先照班表（appBusRunTimes） */
function appBusOdMinutes(array $route, $cum, $long, $n, array $from, array $to, $ride = null)
{
    if ($ride !== null && (int) ($route['route_type'] ?? 0) === APP_BUS_TYPE_FREEWAY) {
        list($L, $a, $b) = $ride;
        $t = appBusRunTimes([$L['sub']])[$L['sub'] . '|' . $L['dir'] . '|' . $L['var']] ?? null;
        if (isset($t[$a], $t[$b])) {
            return max(1, ($t[$b] - $t[$a]) / 60);
        }
    }
    $min = appBusOdDrive($route['scope'] ?? '', $cum, $long, $n);
    // 跨過整個生活圈的國道客運，大半在高速公路上
    $freeway = (int) ($route['route_type'] ?? 0) === APP_BUS_TYPE_FREEWAY && appCitiesApart($from['city'] ?? null, $to['city'] ?? null);
    return $freeway ? $min * (int) APP_BUS_OD_FREEWAY_PERCENT / 100 : $min;
}

/** 查站序（seq，別名 $a）時不搭國道客運的條件；$noCoach 是 false 時不加 */
function appBusNoCoachSql($a, $noCoach)
{
    return $noCoach ? " AND NOT EXISTS (SELECT 1 FROM subroute s JOIN route r ON r.route_uid = s.route_uid WHERE s.subroute_uid = $a.subroute_uid AND r.route_type = " . APP_BUS_TYPE_FREEWAY . ')' : '';
}

/** 起點出發（$from＝true）或到達終點（false）的所有站：依（樣式, 端點站牌, 站序）分組，帶累積距離與站數。$noCoach：不搭國道客運 */
function appBusOdLegs(array $E, $from, $until = null, $route = null, $noCoach = false)
{
    $db = appBusDb();
    $uids = array_keys($E['stops']);
    $legs = [];
    // 只看一條路線：+ 讓資料庫照樣從站牌找起
    $only = $route === null ? '' : ' AND +' . ($from ? 'a' : 'b') . '.subroute_uid IN (SELECT subroute_uid FROM subroute WHERE route_uid = ?)';
    $only .= appBusNoCoachSql($from ? 'a' : 'b', $noCoach);
    foreach (array_chunk($uids, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        if ($from) {
            $sql = 'SELECT a.subroute_uid sub, a.direction dir, a.variant var, a.seq eseq, a.stop_uid euid, b.seq seq, ' . appBusLimitSql('b') . ' bd, t.*
                    FROM seq a JOIN seq b ON b.subroute_uid = a.subroute_uid AND b.direction = a.direction AND b.variant = a.variant AND b.seq > a.seq
                    JOIN stop t ON t.stop_uid = b.stop_uid
                    WHERE a.stop_uid IN (' . $ph . ') AND ' . appBusLimitSql('a') . ' <> -1' . $only . '
                    ORDER BY a.subroute_uid, a.direction, a.variant, a.seq, b.seq';
        } else {
            $sql = 'SELECT b.subroute_uid sub, b.direction dir, b.variant var, b.seq eseq, b.stop_uid euid, a.seq seq, ' . appBusLimitSql('a') . ' bd, t.*
                    FROM seq b JOIN seq a ON a.subroute_uid = b.subroute_uid AND a.direction = b.direction AND a.variant = b.variant AND a.seq < b.seq
                    JOIN stop t ON t.stop_uid = a.stop_uid
                    WHERE b.stop_uid IN (' . $ph . ') AND ' . appBusLimitSql('b') . ' <> 1' . $only . '
                    ORDER BY b.subroute_uid, b.direction, b.variant, b.seq, a.seq';
        }
        // 站多的地方一次有好幾萬列：邊讀邊看時間和記憶體，不等全部讀進來
        $i = 0;
        foreach ($db->run($sql, $route === null ? $chunk : array_merge($chunk, [$route])) as $r) {
            if ($i++ % 200 === 0) {
                appTick($until);
            }
            $k = $r['sub'] . '|' . $r['dir'] . '|' . $r['var'] . '|' . $r['euid'] . '|' . $r['eseq'];
            if (!isset($legs[$k])) {
                $legs[$k] = ['sub' => $r['sub'], 'dir' => (int) $r['dir'], 'var' => (int) $r['var'], 'end' => $r['euid'], 'eseq' => (int) $r['eseq'], 'stops' => []];
            }
            $ok = $from ? (int) $r['bd'] !== 1 : (int) $r['bd'] !== -1;   // 起點側：可下車；終點側：可上車
            $legs[$k]['stops'][] = ['seq' => (int) $r['seq'], 'row' => $r, 'ok' => $ok];
        }
    }
    // 累積距離與站數：起點側由上車站往後，終點側由下車站往前
    foreach ($legs as &$L) {
        $last = $E['stops'][$L['end']]['row'];
        $cum = 0;
        $long = 0;
        $n = 0;
        $idx = $from ? range(0, count($L['stops']) - 1) : range(count($L['stops']) - 1, 0, -1);
        foreach ($idx as $i) {
            $row = $L['stops'][$i]['row'];
            $d = appBusOdDist($last, $row);
            $cum += is_finite($d) ? $d : 0;
            $long += is_finite($d) ? appBusOdLong($d) : 0;
            $n++;
            $last = $row;
            $L['stops'][$i]['cum'] = $cum;
            $L['stops'][$i]['long'] = $long;
            $L['stops'][$i]['n'] = $n;
        }
    }
    unset($L);
    return $legs;
}

/** 端點附近的公車不轉車開得到（$from＝true）或開得過來（false）的站牌座標：[[緯度, 經度], …]。$noCoach：不搭國道客運 */
function appBusOdReach(array $E, $from, $noCoach = false)
{
    list($a, $b, $no) = $from ? ['a', 'b', [-1, 1]] : ['b', 'a', [1, -1]];
    list($la, $lb) = [appBusLimitSql($a), appBusLimitSql($b)];
    $skip = appBusNoCoachSql($a, $noCoach);
    return array_map(function ($r) {
        return [$r['lat'] / 1e5, $r['lon'] / 1e5];
    }, appBusDb()->allIn("SELECT DISTINCT t.lat, t.lon
        FROM seq a JOIN seq b ON b.subroute_uid = a.subroute_uid AND b.direction = a.direction AND b.variant = a.variant AND b.seq > a.seq
        JOIN stop t ON t.stop_uid = $b.stop_uid
        WHERE $a.stop_uid IN ({in}) AND t.lat IS NOT NULL AND $la <> $no[0] AND $lb <> $no[1]$skip", array_keys($E['stops'])));
}

/** 子路線 → 路線列（含子路線名稱）：sub|dir|var => 列 */
function appBusOdSubInfo(array $keys)
{
    $out = [];
    $subs = array_values(array_unique(array_map(function ($k) {
        return explode('|', $k)[0];
    }, $keys)));
    foreach (array_chunk($subs, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach (appBusDb()->all('SELECT s.subroute_uid, s.direction, s.variant, s.name_zh sub_zh, s.name_en sub_en, r.*
                                  FROM subroute s JOIN route r ON r.route_uid = s.route_uid WHERE s.subroute_uid IN (' . $ph . ')', $chunk) as $r) {
            $out[$r['subroute_uid'] . '|' . $r['direction'] . '|' . $r['variant']] = $r;
        }
    }
    return $out;
}

/**
 * 營運時段：sub|dir => ['first' => 分, 'last' => 分, 'limited' => bool]|null
 * 臺北、新北等有首末班的用首末班（平日）；沒有的用班表（trip）與班距（freq）的最早、最晚
 */
function appBusOdService(array $subDirs)
{
    $db = appBusDb();
    $subs = array_values(array_unique(array_map(function ($k) {
        return explode('|', $k)[0];
    }, $subDirs)));
    $span = [];
    $put = function ($k, $a, $b) use (&$span) {
        if ($a === null || $b === null) {
            return;
        }
        $span[$k] = isset($span[$k]) ? [min($span[$k][0], $a), max($span[$k][1], $b)] : [$a, $b];
    };
    $first = [];
    foreach (array_chunk($subs, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach ($db->all('SELECT subroute_uid, direction, first_bus, last_bus FROM subroute WHERE subroute_uid IN (' . $ph . ')', $chunk) as $r) {
            $a = appBusClockMin($r['first_bus']);
            $b = appBusClockMin($r['last_bus']);
            if ($a !== null && $b !== null) {
                $k = $r['subroute_uid'] . '|' . $r['direction'];
                $first[$k] = true;
                $put($k, $a, $b < $a ? $b + 1440 : $b);
            }
        }
        foreach ($db->all('SELECT subroute_uid, direction, MIN(dep) a, MAX(dep) b FROM trip WHERE subroute_uid IN (' . $ph . ') GROUP BY subroute_uid, direction', $chunk) as $r) {
            $k = $r['subroute_uid'] . '|' . $r['direction'];
            if (!isset($first[$k])) {
                $put($k, (int) $r['a'], (int) $r['b']);
            }
        }
        foreach ($db->all('SELECT subroute_uid, direction, MIN(start_min) a, MAX(end_min) b FROM freq WHERE subroute_uid IN (' . $ph . ') GROUP BY subroute_uid, direction', $chunk) as $r) {
            $k = $r['subroute_uid'] . '|' . $r['direction'];
            if (!isset($first[$k])) {
                $put($k, (int) $r['a'], (int) $r['b']);
            }
        }
    }
    $out = [];
    foreach ($subDirs as $k) {
        $s = $span[$k] ?? null;
        $out[$k] = $s === null ? null : ['first' => $s[0], 'last' => $s[1], 'limited' => $s[1] - $s[0] < APP_BUS_OD_LIMITED_MIN];
    }
    return $out;
}

/**
 * 主計算（也給回歸測試用）：$O、$D 是 appBusOdEndpoint 的結果；$until：算到這個時刻還沒好就丟 AppTimeout（appTick）；
 * $subs：直達的每一條子路線各列一筆，不只列估計時間最短的（要對班次時用：最短的那條可能一天只有幾班）；
 * $route：只要這條路線（RouteUID）的直達，不找轉乘（已經知道搭哪一條時用，快很多）；$noCoach：不搭國道客運
 * 回 ['Origin', 'Destination', 'Journeys', 'Total', 'Straight', 'SuggestRail', 'Notes', 'Stats']
 */
function appBusOdPlan(array $O, array $D, $limit, $until = null, $subs = false, $route = null, $noCoach = false)
{
    $t0 = microtime(true);
    $legsF = $O['stops'] ? appBusOdLegs($O, true, $until, $route, $noCoach) : [];
    $legsT = $D['stops'] && $route === null ? appBusOdLegs($D, false, $until, null, $noCoach) : [];
    $info = appBusOdSubInfo(array_merge(array_map(function ($L) {
        return $L['sub'] . '|' . $L['dir'] . '|' . $L['var'];
    }, array_values($legsF)), array_map(function ($L) {
        return $L['sub'] . '|' . $L['dir'] . '|' . $L['var'];
    }, array_values($legsT))));
    $routeOf = function ($L) use ($info) {
        return $info[$L['sub'] . '|' . $L['dir'] . '|' . $L['var']] ?? null;
    };
    $walkMin = function ($m) {
        return $m / APP_BUS_OD_WALK_MPM;
    };

    // ---- 直達：每條路線（$subs 時每條子路線）取估計時間最短的一組（子路線、上下車站牌）
    $direct = [];
    $directRoutes = [];
    $plain = [];
    foreach ($legsF as $L) {
        appTick($until);
        $rt = $routeOf($L);
        if (!$rt) {
            continue;
        }
        foreach ($L['stops'] as $s) {
            $uid = $s['row']['stop_uid'];
            if (!$s['ok'] || !isset($D['stops'][$uid])) {
                continue;
            }
            $ow = $O['stops'][$L['end']]['walk'];
            $dw = $D['stops'][$uid]['walk'];
            $min = appBusOdMinutes($rt, $s['cum'], $s['long'], $s['n'], $O['stops'][$L['end']]['row'], $s['row'], [$L, $L['eseq'], $s['seq']]) + $walkMin($ow + $dw);
            $directRoutes[$rt['route_uid']] = true;
            $k = $subs ? $L['sub'] . '|' . $L['dir'] . '|' . $L['var'] : $rt['route_uid'];
            if (!isset($direct[$k]) || $direct[$k]['min'] > $min) {
                $direct[$k] = ['min' => $min, 'route' => $rt, 'legs' => [['L' => $L, 'from' => $L['end'], 'fromSeq' => $L['eseq'], 'to' => $uid, 'toSeq' => $s['seq'],
                                                                       'cum' => $s['cum'], 'long' => $s['long'], 'n' => $s['n'], 'route' => $rt]],
                               'walkO' => $ow, 'walkD' => $dw, 'walkX' => 0];
            }
            $plain[$L['sub']] = true;
            break;   // 同一組只取第一個到的終點站牌
        }
    }
    // 到底站接著開回程的：同一條子路線本來就有直達時不用
    foreach (appBusThruDirect($O, $D, $until, $route) as $k => $x) {
        $k = $subs ? $k : $x['route']['route_uid'];
        if (!isset($plain[$x['legs'][0]['L']['sub']]) && (!isset($direct[$k]) || $direct[$k]['min'] > $x['min'])) {
            $direct[$k] = $x;
            $directRoutes[$x['route']['route_uid']] = true;
        }
    }
    $tDirect = microtime(true);

    // ---- 一次轉乘
    $Okeys = [];
    foreach ([$O, $D] as $E) {
        foreach ($E['stops'] as $x) {
            $r = $x['row'];
            $Okeys[appBusOdHasSid($r) ? $r['scope'] . ':' . $r['station_id'] : 'stop:' . $r['stop_uid']] = true;
        }
    }
    // 離起訖站牌 300 m 內的轉乘站不列：先用起訖站牌的範圍框過濾
    $odRows = array_merge(array_column($O['stops'], 'row'), array_column($D['stops'], 'row'));
    $odRows = array_values(array_filter($odRows, function ($r) {
        return $r['lat'] !== null;
    }));
    $box = null;
    if ($odRows) {
        $pad = (int) ceil(APP_BUS_OD_WALK_NEAR_M / 1.1132) + 1;
        $padLon = (int) ceil($pad / max(0.01, cos(deg2rad($odRows[0]['lat'] / 1e5))));
        $box = [min(array_column($odRows, 'lat')) - $pad, max(array_column($odRows, 'lat')) + $pad,
                min(array_column($odRows, 'lon')) - $padLon, max(array_column($odRows, 'lon')) + $padLon];
    }
    $nearCache = [];
    $nearOD = function (array $s) use (&$nearCache, $box, $odRows) {
        $u = $s['stop_uid'];
        if (isset($nearCache[$u])) {
            return $nearCache[$u];
        }
        $v = false;
        if ($box !== null && $s['lat'] !== null && $s['lat'] >= $box[0] && $s['lat'] <= $box[1] && $s['lon'] >= $box[2] && $s['lon'] <= $box[3]) {
            foreach ($odRows as $r) {
                if (appBusOdDist($s, $r) <= APP_BUS_OD_WALK_NEAR_M) {
                    $v = true;
                    break;
                }
            }
        }
        return $nearCache[$u] = $v;
    };
    $bucket = [];
    $legsFv = array_values($legsF);
    foreach ($legsFv as $i => $L) {
        appTick($until);
        foreach ($L['stops'] as $j => $s) {
            if (!$s['ok']) {
                continue;
            }
            $r = $s['row'];
            $bucket[appBusOdHasSid($r) ? 'S' . $r['station_id'] : 'U' . $r['stop_uid']][] = [$i, $j];
            $bucket['N' . $r['name_zh']][] = [$i, $j];
        }
    }
    $pairs = [];
    $alt1 = [];   // 轉乘站名 => route_uid => 第一段
    $alt2 = [];   // 轉乘站名 => route_uid => 第二段
    $cands = 0;
    $drop = ['walk' => 0, 'detour' => 0, 'slow' => 0];
    foreach ($legsT as $L2) {
        $rt2 = $routeOf($L2);
        if (!$rt2 || isset($directRoutes[$rt2['route_uid']])) {
            continue;
        }
        foreach ($L2['stops'] as $s2) {
            appTick($until);
            if (!$s2['ok']) {
                continue;
            }
            $r2 = $s2['row'];
            $k2 = appBusOdHasSid($r2) ? $r2['scope'] . ':' . $r2['station_id'] : 'stop:' . $r2['stop_uid'];
            if (isset($Okeys[$k2])) {
                continue;
            }
            $hits = $bucket[appBusOdHasSid($r2) ? 'S' . $r2['station_id'] : 'U' . $r2['stop_uid']] ?? [];
            foreach ($bucket['N' . $r2['name_zh']] ?? [] as $h) {
                $hits[] = $h;
            }
            if (!$hits) {
                continue;
            }
            $done = [];
            foreach ($hits as [$i1, $j1]) {
                if (isset($done[$i1 . ',' . $j1])) {
                    continue;
                }
                $done[$i1 . ',' . $j1] = true;
                $L1 = $legsFv[$i1];
                $s1 = $L1['stops'][$j1];
                $r1 = $s1['row'];
                $rt1 = $routeOf($L1);
                if (!$rt1 || $rt1['route_uid'] === $rt2['route_uid'] || isset($directRoutes[$rt1['route_uid']]) || !appBusOdSamePlace($r1, $r2)) {
                    continue;
                }
                $k1 = appBusOdHasSid($r1) ? $r1['scope'] . ':' . $r1['station_id'] : 'stop:' . $r1['stop_uid'];
                if (isset($Okeys[$k1])) {
                    continue;
                }
                $cands++;
                if ($nearOD($r1) || $nearOD($r2)) {
                    $drop['walk']++;
                    continue;
                }
                $walkX = $r1['stop_uid'] === $r2['stop_uid'] ? 0 : appBusOdDist($r1, $r2);
                if (!is_finite($walkX)) {
                    continue; // 轉乘點缺座標，算不出步行距離
                }
                $ow = $O['stops'][$L1['end']]['walk'];
                $dw = $D['stops'][$L2['end']]['walk'];
                $m1 = appBusOdMinutes($rt1, $s1['cum'], $s1['long'], $s1['n'], $O['stops'][$L1['end']]['row'], $r1, [$L1, $L1['eseq'], $s1['seq']]);
                $m2 = appBusOdMinutes($rt2, $s2['cum'], $s2['long'], $s2['n'], $r2, $D['stops'][$L2['end']]['row'], [$L2, $s2['seq'], $L2['eseq']]);
                $min = $m1 + $m2 + APP_BUS_OD_XFER_MIN + $walkMin($walkX + $ow + $dw);
                $leg1 = ['L' => $L1, 'from' => $L1['end'], 'fromSeq' => $L1['eseq'], 'to' => $r1['stop_uid'], 'toSeq' => $s1['seq'], 'cum' => $s1['cum'], 'long' => $s1['long'], 'n' => $s1['n'], 'route' => $rt1, 'min' => $m1 + $walkMin($ow)];
                $leg2 = ['L' => $L2, 'from' => $r2['stop_uid'], 'fromSeq' => $s2['seq'], 'to' => $L2['end'], 'toSeq' => $L2['eseq'], 'cum' => $s2['cum'], 'long' => $s2['long'], 'n' => $s2['n'], 'route' => $rt2, 'min' => $m2 + $walkMin($dw)];
                $pk = $rt1['route_uid'] . '>' . $rt2['route_uid'];
                if (!isset($pairs[$pk]) || $pairs[$pk]['min'] > $min) {
                    $pairs[$pk] = ['min' => $min, 'legs' => [$leg1, $leg2], 'walkO' => $ow, 'walkD' => $dw, 'walkX' => $walkX, 'place' => $r1['name_zh'],
                                   'km' => ($s1['cum'] + $s2['cum']) / 1000];
                }
                $place = $r1['name_zh'];
                if (!isset($alt1[$place][$rt1['route_uid']]) || $alt1[$place][$rt1['route_uid']]['min'] > $leg1['min']) {
                    $alt1[$place][$rt1['route_uid']] = $leg1;
                }
                if (!isset($alt2[$place][$rt2['route_uid']]) || $alt2[$place][$rt2['route_uid']]['min'] > $leg2['min']) {
                    $alt2[$place][$rt2['route_uid']] = $leg2;
                }
            }
        }
    }
    $tX = microtime(true);

    // ---- 篩選：繞路、太慢
    $c0 = appBusOdCentroid(array_column($O['stops'], 'row'));
    $c1 = appBusOdCentroid(array_column($D['stops'], 'row'));
    $straight = $O['point'] && $D['point'] ? appBusDistance($O['point'][0], $O['point'][1], $D['point'][0], $D['point'][1])
              : ($c0 && $c1 ? appBusDistance($c0['lat'] / 1e5, $c0['lon'] / 1e5, $c1['lat'] / 1e5, $c1['lon'] / 1e5) : 0);
    foreach ($pairs as $k => $x) {
        if ($x['km'] * 1000 > max(APP_BUS_OD_DETOUR_MIN_M, APP_BUS_OD_DETOUR * $straight)) {
            $drop['detour']++;
            unset($pairs[$k]);
        }
    }
    $best = array_merge(array_column($direct, 'min'), array_column($pairs, 'min'));
    $bestMin = $best ? min($best) : null;
    foreach ($pairs as $k => $x) {
        if ($x['min'] > $bestMin * APP_BUS_OD_SLOW_RATIO + APP_BUS_OD_SLOW_PLUS) {
            $drop['slow']++;
            unset($pairs[$k]);
        }
    }

    // ---- 卡片：同轉乘站名＋同第二段路線 → 第一段路線並列；第一段路線組相同的再併第二段路線
    uasort($pairs, function ($a, $b) {
        return $a['min'] <=> $b['min'];
    });
    $g1 = [];
    foreach ($pairs as $pk => $x) {
        $u2 = $x['legs'][1]['route']['route_uid'];
        $k = $x['place'] . '|' . $u2;
        if (!isset($g1[$k])) {
            $g1[$k] = ['place' => $x['place'], 'r1' => [], 'r2' => [$u2], 'min' => $x['min'], 'pairs' => []];
        }
        if ($x['min'] <= $g1[$k]['min'] + APP_BUS_OD_ALT_WITHIN) {
            $g1[$k]['r1'][] = $x['legs'][0]['route']['route_uid'];
            $g1[$k]['pairs'][] = $pk;
        }
    }
    $cards = [];
    foreach ($g1 as $c) {
        $r1 = $c['r1'];
        sort($r1);
        $k = $c['place'] . '|' . implode(',', $r1);
        if (!isset($cards[$k])) {
            $cards[$k] = ['place' => $c['place'], 'r1' => $c['r1'], 'r2' => [], 'pairs' => []];
        }
        $cards[$k]['r2'] = array_merge($cards[$k]['r2'], $c['r2']);
        $cards[$k]['pairs'] = array_merge($cards[$k]['pairs'], $c['pairs']);
    }

    // ---- 營運時段（直達與卡片裡所有路線）
    $sd = [];
    $legKey = function ($leg) {
        return $leg['L']['sub'] . '|' . $leg['L']['dir'];
    };
    foreach ($direct as $x) {
        $sd[] = $legKey($x['legs'][0]);
    }
    foreach ($cards as $c) {
        foreach ($c['r1'] as $u) {
            $sd[] = $legKey($alt1[$c['place']][$u]);
        }
        foreach ($c['r2'] as $u) {
            $sd[] = $legKey($alt2[$c['place']][$u]);
        }
    }
    $svc = appBusOdService(array_values(array_unique($sd)));
    $limitedLeg = function ($leg) use ($svc, $legKey) {
        return !empty($svc[$legKey($leg)]['limited']);
    };

    // 卡片的代表組合：沒有限時段的優先，再取估計時間最短
    foreach ($cards as &$c) {
        $bestPk = null;
        $bestKey = null;
        foreach ($c['pairs'] as $pk) {
            $x = $pairs[$pk];
            $lim = $limitedLeg($x['legs'][0]) || $limitedLeg($x['legs'][1]);
            $key = [$lim ? 1 : 0, $x['min']];
            if ($bestKey === null || $key < $bestKey) {
                $bestPk = $pk;
                $bestKey = $key;
                $c['lim'] = $lim;
            }
        }
        $c['rep'] = $bestPk;
        $c['min'] = $pairs[$bestPk]['min'];
    }
    unset($c);
    $cards = array_values($cards);
    usort($cards, function ($a, $b) {
        return [$a['lim'] ? 1 : 0, $a['min']] <=> [$b['lim'] ? 1 : 0, $b['min']];
    });
    $totalX = count($cards);
    $cards = array_slice($cards, 0, $limit);
    foreach ($direct as &$x) {
        $x['lim'] = $limitedLeg($x['legs'][0]);
    }
    unset($x);
    uasort($direct, function ($a, $b) {
        return [$a['lim'] ? 1 : 0, $a['min']] <=> [$b['lim'] ? 1 : 0, $b['min']];
    });

    // ---- 組回應
    $stopRows = [];
    foreach ([$O, $D] as $E) {
        foreach ($E['stops'] as $uid => $x) {
            $stopRows[$uid] = $x['row'];
        }
    }
    foreach ($legsF as $L) {
        foreach ($L['stops'] as $s) {
            $stopRows[$s['row']['stop_uid']] = $s['row'];
        }
    }
    foreach ($legsT as $L) {
        foreach ($L['stops'] as $s) {
            $stopRows[$s['row']['stop_uid']] = $s['row'];
        }
    }
    $headCache = [];
    $headsign = function ($L, $dir) use (&$headCache) {
        $k = $L['sub'] . '|' . $dir . '|' . $L['var'];
        if (!array_key_exists($k, $headCache)) {
            $h = appBusDb()->row('SELECT t.name_zh, t.name_en FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid
                                  WHERE q.subroute_uid = ? AND q.direction = ? AND q.variant = ? ORDER BY q.seq DESC LIMIT 1', [$L['sub'], $dir, $L['var']]);
            $headCache[$k] = $h ? appBusName($h['name_zh'], $h['name_en']) : null;
        }
        return $headCache[$k];
    };
    $end = function ($uid, $seq) use ($stopRows) {
        $s = $stopRows[$uid];
        return ['StopUID' => $uid, 'StopName' => appBusName($s['name_zh'], $s['name_en']), 'StopSequence' => $seq, 'Scope' => $s['scope'],
                'StationID' => appBusOdHasSid($s) ? (string) $s['station_id'] : null,
                'Position' => $s['lat'] === null ? null : ['Lat' => $s['lat'] / 1e5, 'Lon' => $s['lon'] / 1e5]];
    };
    $service = function ($leg) use ($svc, $legKey) {
        $s = $svc[$legKey($leg)] ?? null;
        return $s === null ? null : ['FirstTime' => appBusHm($s['first'] % 1440), 'LastTime' => appBusHm($s['last'] % 1440),
                                     'FirstMinute' => $s['first'], 'LastMinute' => $s['last'], 'Limited' => $s['limited']];
    };
    $fareCache = [];
    $fare = function ($leg) use (&$fareCache) {
        $rt = $leg['route'];
        $k = $leg['L']['sub'] . '|' . $leg['L']['dir'] . '|' . $leg['from'] . '|' . $leg['to'];
        if (!isset($fareCache[$k])) {
            $r = isset($leg['turn']) ? appBusThruFare($rt['route_uid'], $leg['L']['sub'], $leg['L']['var']) : appBusFareLegCalc($rt['route_uid'], $leg['L']['sub'], $leg['L']['dir'], $leg['from'], $leg['to']);
            $fareCache[$k] = $r === null ? ['price' => null, 'status' => 'no_data'] : ['price' => $r['price'], 'status' => $r['status']];
        }
        return $fareCache[$k];
    };
    $rideOut = function ($leg, array $alts = []) use ($end, $headsign, $service, $stopRows) {
        $rt = $leg['route'];
        $L = $leg['L'];
        $min = appBusOdMinutes($rt, $leg['cum'], $leg['long'], $leg['n'], $stopRows[$leg['from']], $stopRows[$leg['to']], isset($leg['turn']) ? null : [$L, $leg['fromSeq'], $leg['toSeq']]) + ($leg['turn'] ?? 0);
        $out = ['Type' => 'ride', 'RouteUID' => $rt['route_uid'], 'RouteName' => appBusName($rt['name_zh'], $rt['name_en']), 'Scope' => $rt['scope'],
                'SubRouteUID' => $L['sub'], 'SubRouteName' => appBusName($rt['sub_zh'], $rt['sub_en']), 'Direction' => $L['dir'], 'Variant' => $L['var'],
                'From' => $end($leg['from'], $leg['fromSeq']), 'To' => $end($leg['to'], $leg['toSeq']), 'Headsign' => $headsign($L, isset($leg['turn']) ? 1 - $L['dir'] : $L['dir']),
                'Stops' => $leg['n'], 'Km' => round($leg['cum'] / 1000, 1), 'EstMinutes' => (int) round($min), 'DataTier' => 'estimate',
                'Service' => $service($leg)] + (isset($leg['turn']) ? ['Through' => ['Direction' => 1 - $L['dir'], 'Minutes' => $leg['turn']]] : []);
        $list = [];
        foreach ($alts as $a) {
            if ($a['route']['route_uid'] === $rt['route_uid']) {
                continue;
            }
            $am = appBusOdMinutes($a['route'], $a['cum'], $a['long'], $a['n'], $stopRows[$a['from']], $stopRows[$a['to']], [$a['L'], $a['fromSeq'], $a['toSeq']]);
            $list[] = ['RouteUID' => $a['route']['route_uid'], 'RouteName' => appBusName($a['route']['name_zh'], $a['route']['name_en']), 'Scope' => $a['route']['scope'],
                       'SubRouteUID' => $a['L']['sub'], 'Direction' => $a['L']['dir'], 'Variant' => $a['L']['var'],
                       'From' => $end($a['from'], $a['fromSeq']), 'To' => $end($a['to'], $a['toSeq']),
                       'Stops' => $a['n'], 'EstMinutes' => (int) round($am), 'Service' => $service($a)];
        }
        usort($list, function ($a, $b) {
            return ($a['Service']['Limited'] ?? false) <=> ($b['Service']['Limited'] ?? false) ?: $a['EstMinutes'] <=> $b['EstMinutes']
                ?: strnatcmp($a['RouteName']['Zh_tw'], $b['RouteName']['Zh_tw']);
        });
        if ($list) {
            $out['Alternatives'] = array_slice($list, 0, APP_BUS_OD_ALT_MAX);
            $out['AlternativesTotal'] = count($list);
        }
        return $out;
    };
    $walkOut = function ($m, $from = null, $to = null) {
        return ['Type' => 'walk', 'Meters' => (int) round($m), 'Minutes' => max(1, (int) ceil($m / APP_BUS_OD_WALK_MPM)), 'From' => $from, 'To' => $to];
    };
    $journey = function ($kind, $x, array $alts1 = [], array $alts2 = []) use ($rideOut, $walkOut, $fare, $stopRows, $until) {
        appTick($until);
        $legs = [];
        $segs = [];
        if ($x['walkO'] >= 1) {
            $legs[] = $walkOut($x['walkO'], null, appBusName($stopRows[$x['legs'][0]['from']]['name_zh'], $stopRows[$x['legs'][0]['from']]['name_en']));
        }
        foreach ($x['legs'] as $li => $leg) {
            if ($li === 1 && $x['walkX'] >= 1) {
                $a = $stopRows[$x['legs'][0]['to']];
                $b = $stopRows[$leg['from']];
                $legs[] = $walkOut($x['walkX'], appBusName($a['name_zh'], $a['name_en']), appBusName($b['name_zh'], $b['name_en']));
            }
            $ride = $rideOut($leg, $li === 0 ? $alts1 : $alts2);
            $f = $fare($leg);
            $ride['FareSegment'] = count($segs);
            $prices = $f['price'] === null ? [] : array_values(array_filter((array) $f['price'], function ($p) {
                return $p >= 0;
            }));
            $segs[] = ['Legs' => [count($legs)], 'Price' => $prices ? min($prices) : null, 'Prices' => count($prices) > 1 ? $prices : null,
                       'FareStatus' => $f['status'], 'NoSale' => $f['price'] !== null && !$prices, 'To' => ['StationName' => $ride['To']['StopName']]];
            $legs[] = $ride;
        }
        if ($x['walkD'] >= 1) {
            $last = end($x['legs']);
            $legs[] = $walkOut($x['walkD'], appBusName($stopRows[$last['to']]['name_zh'], $stopRows[$last['to']]['name_en']), null);
        }
        $total = 0;
        $varies = false;
        foreach ($segs as $s) {
            if ($s['Price'] === null) {
                $total = null;
                break;
            }
            $total += $s['Price'];
            $varies = $varies || $s['Prices'] !== null;
        }
        $stops = array_sum(array_column($x['legs'], 'n'));
        $km = round(array_sum(array_column($x['legs'], 'cum')) / 1000, 1);
        $lim = false;
        foreach ($legs as $l) {
            $lim = $lim || ($l['Type'] === 'ride' && !empty($l['Service']['Limited']));
        }
        return ['Kind' => $kind, 'Tags' => [], 'EstMinutes' => (int) round($x['min']), 'Stops' => $stops, 'Km' => $km, 'Transfers' => count($x['legs']) - 1,
                'Limited' => $lim, 'Legs' => $legs, 'Fare' => ['Total' => $total, 'TotalVaries' => $total !== null && $varies, 'Segments' => $segs]];
    };

    $journeys = [];
    foreach ($direct as $x) {
        $journeys[] = $journey('direct', $x);
    }
    foreach ($cards as $c) {
        $x = $pairs[$c['rep']];
        $a1 = array_map(function ($u) use ($alt1, $c) {
            return $alt1[$c['place']][$u];
        }, $c['r1']);
        $a2 = array_map(function ($u) use ($alt2, $c) {
            return $alt2[$c['place']][$u];
        }, array_values(array_unique($c['r2'])));
        $journeys[] = $journey('transfer', $x, $a1, $a2);
    }
    // 標籤（比照軌道）：最快（估）、最少站數、最便宜；並列最佳的都標
    if ($journeys) {
        $tag = function ($name, $val, $ok = null) use (&$journeys) {
            $vals = [];
            foreach ($journeys as $i => $j) {
                $v = $val($j);
                if ($v !== null) {
                    $vals[$i] = $v;
                }
            }
            if (!$vals) {
                return;
            }
            $m = min($vals);
            foreach ($vals as $i => $v) {
                if ($v === $m) {
                    $journeys[$i]['Tags'][] = $name;
                }
            }
        };
        $tag('Fastest', function ($j) {
            return $j['EstMinutes'];
        });
        $tag('FewestStops', function ($j) {
            return $j['Stops'];
        });
        $tag('Cheapest', function ($j) {
            return $j['Fare']['Total'];
        });
    }
    $bestOut = $journeys ? min(array_column($journeys, 'EstMinutes')) : null;
    $suggestRail = ($bestOut !== null && $bestOut >= APP_BUS_OD_RAIL_HINT_MIN) || (!$journeys && $straight >= 10000);
    // 建議改搭軌道：兩端 1.5 km 內各有軌道車站（且不是同一站）才建議並附車站；沒有軌道車站座標資料時只依時間判斷、不附車站
    $rail = null;
    if ($suggestRail) {
        $pos = [];
        try {
            $pos = appStationPositions();
        } catch (Throwable $e) {
            $pos = [];
        }
        if ($pos) {
            $ra = $c0 ? appBusOdNearRail($pos, $O['point'] ?: [$c0['lat'] / 1e5, $c0['lon'] / 1e5]) : null;
            $rb = $c1 ? appBusOdNearRail($pos, $D['point'] ?: [$c1['lat'] / 1e5, $c1['lon'] / 1e5]) : null;
            if ($ra && $rb && $ra['StationUID'] !== $rb['StationUID']) {
                $rail = ['From' => $ra, 'To' => $rb];
            } else {
                $suggestRail = false;
            }
        }
    }
    $notes = ['估計時間用站牌座標逐段距離推算（公路客運 36 km/h、其他 15 km/h，每站 0.5 分、轉乘 8 分、步行 75 m/分；國道客運班次有逐站時刻的照班表，沒有的跨過整個生活圈時車程乘以 ' . (int) APP_BUS_OD_FREEWAY_PERCENT . '%），不含等車；不看今天、現在有沒有開',
              'Service：營運時段（臺北、新北等用首末班，其他用班表與班距的最早、最晚發車）；短於 4 小時 Limited＝true，排在後面',
              '票價：每段代表路線的全票相加，不算轉乘優惠與段次緩衝區以外的優惠；Prices 有多個時 Price 取最低、Fare.TotalVaries＝true；並列路線（Alternatives）的票價用 public_bus_fare/pair 查',
              '站位：同 StationID 不分範圍合併（不同範圍要在 ' . APP_BUS_OD_SAME_ID_M . ' m 內）；起訖用站位、站牌指定時，同名 ' . APP_BUS_OD_SAME_NAME_M . ' m 內的對向站位一起比對；轉乘點也算同名 ' . APP_BUS_OD_SAME_NAME_M . ' m 內',
              'Through：坐到這個方向的底站後，同一班車接著開另一個方向（Through.Direction）；To.StopSequence 是另一個方向的站序，EstMinutes 含折返的時間'];
    return [
        'Origin'      => ['Stations' => appBusOdStationsOut($O), 'StopTotal' => count($O['stops']), 'Point' => $O['point'] ? ['Lat' => $O['point'][0], 'Lon' => $O['point'][1]] : null, 'Radius' => $O['radius']],
        'Destination' => ['Stations' => appBusOdStationsOut($D), 'StopTotal' => count($D['stops']), 'Point' => $D['point'] ? ['Lat' => $D['point'][0], 'Lon' => $D['point'][1]] : null, 'Radius' => $D['radius']],
        'Journeys'    => $journeys,
        'Total'       => ['Direct' => count($direct), 'Transfer' => $totalX],
        'Straight'    => (int) round($straight),
        'SuggestRail' => $suggestRail,
        'Rail'        => $rail,
        'Notes'       => $notes,
        'Stats'       => ['Candidates' => $cands, 'Pairs' => count($pairs), 'Dropped' => $drop,
                          'Ms' => ['Direct' => (int) round(($tDirect - $t0) * 1000), 'Transfer' => (int) round(($tX - $tDirect) * 1000), 'Total' => (int) round((microtime(true) - $t0) * 1000)]],
    ];
}
