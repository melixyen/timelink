<?php
/**
 * app_trip/plan：一次帶齊條件、一次回結果的方案查詢。起點、終點可以是車站、地標（用站牌資料查座標）或座標，
 * 找附近的車站與站牌、比較坐到哪一站、查班次與公車，回傳排好序的方案。AI 助理的 trip_plan 指令用這支，別的程式也可以直接用。
 *
 * 分三層：
 *   appTripPlan        讀參數、限制次數、輸出
 *   appPlanCompute     整個挑選流程；資料一律由 $env 的函式提供（appPlanEnv），測試可以換成假資料
 *   其他 appPlan*      規則（挑起站、挑下車站、挑搭法、排序、標籤）
 *
 * 公車那天、那個時刻沒有車的不列（appPlanCatch）；公車的分鐘是估計值。
 * 鐵路排前面，公車（直達或轉乘一次）在後面；用戶說的條件優先，沒說就是最早到目的地的先列。
 */

/** 走路：公尺／分；直線距離換成實際走的路 */
const APP_PLAN_WALK_MPM = 75;
const APP_PLAN_WALK_DETOUR = 1.3;
/** 直線距離在這以內當成用走的，再遠就當成搭車或騎車過去（公尺／分，另加等車的分鐘） */
const APP_PLAN_WALK_MAX = 1500;
const APP_PLAN_RIDE_MPM = 330;
const APP_PLAN_RIDE_WAIT = 5;
/** 這個距離內的車站當成同一個地方（台北車站的台鐵、高鐵、捷運） */
const APP_PLAN_SAME_PLACE = 300;
/** 離得差不多（多這麼多公尺以內）的車站依系統順序挑，免得站在台北車站卻選到地下的捷運站 */
const APP_PLAN_TIE = 200;
/** 最近的幾個地方各查一次；都不是台鐵、高鐵時再加一個最近的台鐵或高鐵站 */
const APP_PLAN_RAIL_PLACES = 2;
const APP_PLAN_RAIL_CARDS = 4;
const APP_PLAN_BUS_CARDS = 2;
/** 站牌在這個距離內：直接用座標查公車；再遠就用最近的那個站牌附近 */
const APP_PLAN_BUS_HERE = 500;
const APP_PLAN_BUS_STOP = 300;
/** 起點或終點不是車站時：另外考慮幾個最近的高鐵站（長途搭高鐵再轉公車常常比最近的小站快）；每搭一次公車多算幾分鐘等車 */
const APP_PLAN_THSR = 2;
const APP_PLAN_BUS_WAIT = 10;
/** 挑車站時還不知道火車幾點到：用這個速度（公尺／分，比高鐵快）估最早幾點，之後還有公車的先留著，查了班次再對時刻 */
const APP_PLAN_TRAIN_MPM = 4500;
/** 地標：同名站位在這個距離內算同一個地點、站牌在這個距離內算同一區；離車站這麼近就不必另外說明怎麼接 */
const APP_PLAN_PLACE_MERGE = 300;
const APP_PLAN_PLACE_ZONE = 1000;
const APP_PLAN_SAME_SPOT = 600;
/** 地標搜尋：一次最多幾個站位；沒有完全相同的站名時只看前幾個 */
const APP_PLAN_STOPS = 100;
const APP_PLAN_STOPS_LOOSE = 20;
const APP_PLAN_NAME_MAX = 40;
/** 每一組起訖查幾個方案來挑 */
const APP_PLAN_JOURNEYS = 10;
/** 算了這麼多秒還沒算完就先回已經查到的（Incomplete 會列出 rail） */
const APP_PLAN_SECONDS = 12;
/** 首班車：營運日從 04:00 起；末班車：隔天 03:55 以前抵達的最後一班。公車也在這裡換日：半夜到站、清晨才有車算沒有車 */
const APP_PLAN_FIRST = 240;
const APP_PLAN_LAST = 235;
/** 沒說時刻：指定了別的日子用早上八點 */
const APP_PLAN_MORNING = 480;

// ================================================================
// API

function appTripPlan()
{
    $q = appPlanParams();
    queryLimitMark('REQUEST_APP_TRIP__PLAN_LIMIT_IP');
    $t0 = microtime(true);
    $env = appPlanEnv();
    if ($q['only'] === 'bus' && !$env['bus']) {
        appFail(50321, ['title' => TRANSPORTS['bus']['title']], ['transport' => 'bus']);
    }
    $data = appPlanCompute($q, $env);
    appSend($data, ['max_meters' => $env['max'], 'seconds' => round(microtime(true) - $t0, 3)]);
}

/** 讀參數：['from' => 端點, 'to' => 端點, date, week, time, by, only, prefer, extra, max_transfers] */
function appPlanParams()
{
    $flag = function ($name) {
        return appParamInt($name, 0, 0, 1) === 1;
    };
    $date = appParam('date');
    $week = $date !== null || appParam('week') !== null ? appParamWeek()[0] : null;
    $time = appParam('time');
    if ($time !== null && !in_array($time, ['now', 'first', 'last'], true)) {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m)) {
            appFail(40020, ['param' => 'time', 'detail' => 'HH:MM（00:00～23:59），或 now、first、last']);
        }
        $time = (int) $m[1] * 60 + (int) $m[2];
    }
    $q = [
        'from' => appPlanEndParam('from'),
        'to' => appPlanEndParam('to'),
        'date' => $date !== null ? new DateTimeImmutable($date) : null,
        'week' => $week,
        'time' => $time,
        'by' => appParamChoice('by', ['dep', 'arr'], 'dep'),
        'only' => appParamChoice('only', ['rail', 'bus', 'hsr'], ''),
        'prefer' => appParamChoice('prefer', ['fastest', 'cheapest', 'transfers', 'shortest'], ''),
        'extra' => ($flag('no_express') ? 1 : 0) | ($flag('no_hsr') ? 2 : 0),
        'max_transfers' => appParamInt('max_transfers', null, 0, APP_MAX_TRANSFERS_MAX),
    ];
    if ($q['only'] === 'hsr' && ($q['extra'] & 2)) {
        appFail(40020, ['param' => 'no_hsr', 'detail' => 'only=hsr 是只搭高鐵，不能同時不搭高鐵']);
    }
    return $q;
}

/** 起點或終點的參數：車站（StationUID）、地標（*_place，可加 *_scope 縣市）、座標（*_lat＋*_lon）。車站和地標一起給時，車站是「在那附近轉車的站」，會用地標的座標核對 */
function appPlanEndParam($p)
{
    $station = appParam($p) !== null ? appStationParam($p) : null;
    $place = appParam($p . '_place');
    $lat = appParam($p . '_lat');
    $lon = appParam($p . '_lon');
    if ($place !== null && (!mb_check_encoding($place, 'UTF-8') || mb_strlen($place) > APP_PLAN_NAME_MAX)) {
        appFail(40020, ['param' => $p . '_place', 'detail' => '地點名稱最多 ' . APP_PLAN_NAME_MAX . ' 個字']);
    }
    if ($station === null && $place === null && $lat === null && $lon === null) {
        appFail(40021, ['param' => $p, 'detail' => $p . '（車站代碼）、' . $p . '_place（地點名稱）、' . $p . '_lat＋' . $p . '_lon（座標）至少給一種']);
    }
    $pos = null;
    if ($lat !== null || $lon !== null) {
        if ($place !== null) {
            appFail(40020, ['param' => $p . '_place', 'detail' => '座標和地點名稱只能給一種']);
        }
        foreach ([$p . '_lat' => [$lat, 90], $p . '_lon' => [$lon, 180]] as $n => $v) {
            if ($v[0] === null || !is_numeric($v[0]) || abs((float) $v[0]) > $v[1]) {
                appFail(40020, ['param' => $n, 'detail' => '要是 -' . $v[1] . '～' . $v[1] . ' 的數字']);
            }
        }
        $pos = [(float) $lat, (float) $lon];
    }
    $scopes = appParamList($p . '_scope');
    foreach ($scopes as $s) {
        if (!isset(busScopes()[$s])) {
            appFail(40020, ['param' => $p . '_scope', 'detail' => '不認得的縣市代碼 ' . $s . '，可用：' . implode('、', array_keys(busScopes()))]);
        }
    }
    return ['station' => $station, 'place' => $place, 'scopes' => $scopes, 'pos' => $pos];
}

/** 公車查不查得到：已開放（後臺身分不必等開放）而且資料庫可以用 */
function appPlanHasBus()
{
    if (!transportOpen('bus')) {
        if (appIdentity()['tier'] !== 'admin') {
            return false;
        }
        appNoStore(true);
    }
    return transportUsable('bus')[0];
}

/** appPlanCompute 要的資料來源。站點一律是 ['uid', 'system', 'pos' => [緯度, 經度], 'out' => 輸出用的欄位] */
function appPlanEnv()
{
    $m = appModel();
    $pos = appStationPositions();
    $prio = array_flip(array_merge(FINDER_TRAIN_SYSTEMS, FINDERDB_METRO_SYSTEMS));
    $stations = [];
    foreach (appDb()->all('SELECT uid, system, station_id, name FROM station') as $r) {
        $stations[$r['uid']] = ['uid' => $r['uid'], 'system' => $r['system'], 'rank' => $prio[$r['system']] ?? 99,
                                'pos' => isset($pos[$r['uid']]) ? [$pos[$r['uid']]['Lat'], $pos[$r['uid']]['Lon']] : null,
                                'out' => ['StationUID' => $r['uid'], 'System' => $r['system'], 'StationName' => $m['names'][$r['uid']] ?? json_decode($r['name'], true),
                                          'Position' => $pos[$r['uid']] ?? null]];
    }
    ksort($stations, SORT_STRING);
    return [
        'stations' => $stations,
        'max' => max(1, (int) APP_NEAREST_MAX_METERS),
        'bus' => appPlanHasBus(),
        'now' => new DateTime('now', new DateTimeZone('Asia/Taipei')),
        'until' => microtime(true) + APP_PLAN_SECONDS,
        'stops' => function ($name) {
            $q = appBusNorm($name);
            return $q === '' ? [] : appBusStopSearch($q, [], APP_PLAN_STOPS)['Groups'];
        },
        'nearest' => function (array $pos) {
            return appBusStationsNearest($pos[0], $pos[1], 1)[0]['Stations'];
        },
        // 端點是 [緯度, 經度, 半徑]
        'busPlan' => function (array $from, array $to) {
            $end = function ($e) {
                return appBusOdEndpoint(['kind' => 'geo', 'lat' => $e[0], 'lon' => $e[1], 'r' => $e[2]]);
            };
            return appBusOdPlan($end($from), $end($to), APP_PLAN_JOURNEYS)['Journeys'];
        },
        // 公車的一段在某一天的發車時段（appBusOdRuns）；null＝沒有資料可以判斷
        'busRuns' => function (array $ride, DateTimeInterface $date) {
            return appBusOdRuns($ride['SubRouteUID'], $ride['Direction'], $ride['Variant'], $ride['From']['StopSequence'], $date);
        },
        'journeys' => function (array $v, $maxTransfers) {
            $back = $v['by'] === 'arr';
            list($data) = appJourneysAtCompute([
                'from' => $v['from'], 'to' => $v['to'], 'extra' => $v['extra'], 'week' => $v['week'], 'date' => null, 'back' => $back,
                'time' => $v['minute'], 'sort' => $back ? 'late' : 'arrival', 'limit' => APP_PLAN_JOURNEYS, 'stops' => false,
                'opt' => ['extra' => $v['extra'], 'max_transfers' => $maxTransfers, 'via' => null, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true]]);
            return $data['journeys'];
        },
    ];
}

// ================================================================
// 流程

/**
 * 回傳 ['Origin', 'Destination', 'Goals'（考慮坐到的車站）, 'Cards'（排好序的方案）, 'Near'（離起點最近的站）,
 *       'Reason'（沒有方案的原因：''｜placeNotFound｜nearDest｜tooFar｜noPlan）, 'Missing'（placeNotFound 是哪一端）,
 *       'Incomplete'（這次沒查成功的部分：place、rail、bus；有值時方案可能不完整）]。
 * 一個方案都沒有而且有查詢失敗時丟出那個例外：查詢失敗和「沒有方案」是兩回事
 */
function appPlanCompute(array $q, array $env)
{
    $failed = new ArrayObject();
    $env['failed'] = $failed;
    $out = ['Origin' => null, 'Destination' => null, 'Goals' => [], 'Cards' => [], 'Near' => null, 'Reason' => '', 'Missing' => '', 'Incomplete' => []];
    $stop = function ($reason, array $more = []) use (&$out, $failed) {
        if (count($failed)) {
            throw $failed[0][1];
        }
        return array_merge($out, ['Reason' => $reason], $more);
    };
    $from = appPlanEnd($q['from'], $env);
    $to = appPlanEnd($q['to'], $env);
    foreach (['from' => $from, 'to' => $to] as $k => $end) {
        if ($end === null) {
            return $stop('placeNotFound', ['Missing' => $k]);
        }
    }
    $out['Origin'] = $from['out'];
    $out['Destination'] = $to['out'];
    $far = appPlanDistance($from['pos'], $to['pos']);
    if ($far <= APP_PLAN_SAME_PLACE) {
        return $stop('nearDest');
    }

    $noHsr = (bool) ($q['extra'] & 2);
    $env['open'] = array_filter($env['stations'], function ($s) use ($noHsr) {
        return $s['pos'] !== null && !($noHsr && $s['system'] === 'THSR');
    });
    $at = appPlanTime($q, $env['now']);
    // 時刻條件那一天的日期：公車的停駛日要看日期，不能只看星期
    $base = DateTimeImmutable::createFromFormat('!Y-m-d', ($q['date'] ?? $env['now'])->format('Y-m-d'));
    $env['day'] = $base->modify('+' . (($at['week'] - (int) $base->format('w') + 7) % 7) . ' days');
    // 公車先算完：班次資料讀進來後會一直留在記憶體，公車的查詢再疊上去容易超過上限
    list($stopNear, $bus) = $env['bus'] && !in_array($q['only'], ['rail', 'hsr'], true) ? appPlanBus($from, $to, $at, $q, $env) : [null, []];
    $cards = [];
    $first = null;
    if ($q['only'] !== 'bus') {
        $goals = $to['kind'] === 'station' ? [appPlanAtStation($to['station'])] : appPlanAccess($to, $from['pos'], false, $at, $q, $env);
        $runs = [];
        $fromPlace = $from['kind'] === 'place' ? appPlanOriginAccess($from, $to['pos'], $at, $q, $env) : null;
        foreach ($goals as $goal) {
            $starts = $from['kind'] === 'station' ? [appPlanAtStation($from['station'])] : ($fromPlace ?? appPlanOrigins($from['pos'], $goal['station'], $env));
            foreach ($starts as $start) {
                if ($start['station']['uid'] !== $goal['station']['uid']) {
                    $runs[] = [$start, $goal];
                }
            }
        }
        usort($runs, function ($a, $b) {
            return $a[0]['meters'] <=> $b[0]['meters'];
        });
        $first = $runs[0][0] ?? null;
        $out['Goals'] = array_map('appPlanAccessOut', $goals);
        $cards = appPlanRail($runs, $from, $at, $q, $env);
    }
    // 公車比較便宜時，鐵路方案不能標「最便宜」
    $busFare = $bus ? min(array_map(function ($c) { return appPlanFare($c['Journey']); }, $bus)) : INF;
    foreach ($cards as &$c) {
        if ($busFare < appPlanFare($c['Journey'])) {
            $c['Tags'] = array_values(array_diff($c['Tags'], ['Cheapest']));
        }
    }
    unset($c);
    $out['Cards'] = array_merge($cards, $bus);
    $out['Incomplete'] = array_values(array_unique(array_column($failed->getArrayCopy(), 0)));
    if ($from['kind'] !== 'station' && $first !== null) {
        $out['Near'] = ['Kind' => 'rail', 'Station' => $first['station']['out'], 'Meters' => (int) round($first['meters'])];
    } elseif ($from['kind'] !== 'station' && $stopNear !== null) {
        $out['Near'] = ['Kind' => 'bus', 'Stop' => $stopNear, 'Meters' => (int) $stopNear['Distance']];
    }
    if ($out['Cards']) {
        return $out;
    }
    if ($first !== null || $stopNear !== null) {
        return $stop('noPlan');
    }
    // 十公里內只有目的地那一站：已經在目的地附近，不是「離車站很遠」
    return $stop($far <= $env['max'] ? 'nearDest' : 'tooFar');
}

/** 執行一個查詢；失敗時記下是哪一種，回 null（方案照樣列出查得到的） */
function appPlanTry($what, array $env, $fn)
{
    try {
        return $fn();
    } catch (Throwable $e) {
        $env['failed'][] = [$what, $e];
        return null;
    }
}

/**
 * 時刻條件 → ['week', 'minute', 'by', 'timed']。沒說時刻：今天用現在（進位到 5 分）、別的日子用早上八點。
 * timed＝false（首末班車）：查詢時刻是固定的整天範圍，不隨走到車站的時間挪
 */
function appPlanTime(array $q, DateTime $now)
{
    $today = (int) $now->format('w');
    $hour = (int) $now->format('G');
    $week = $q['week'] ?? $today;
    $time = $q['time'] ?? ($q['week'] !== null && $week !== $today ? APP_PLAN_MORNING : 'now');
    if ($time === 'now') {
        $m = $hour * 60 + (int) $now->format('i') + ((int) $now->format('s') > 0 ? 1 : 0);
        $m = (int) ceil($m / 5) * 5;
        return ['week' => ($today + intdiv($m, 1440)) % 7, 'minute' => $m % 1440, 'by' => $q['by'], 'timed' => true];
    }
    if ($time === 'first') {
        // 沒說哪一天、今天的首班車已經開走：指的是明天的
        return ['week' => $q['week'] === null && $hour >= 6 ? ($today + 1) % 7 : $week, 'minute' => APP_PLAN_FIRST, 'by' => 'dep', 'timed' => false];
    }
    if ($time === 'last') {
        // 那一天的末班車＝隔天 03:55 前抵達的最後一班；半夜問「今天的末班車」時還在前一天的營運日
        return ['week' => $q['week'] === null && $hour < 4 ? $week : ($week + 1) % 7, 'minute' => APP_PLAN_LAST, 'by' => 'arr', 'timed' => false];
    }
    return ['week' => $week, 'minute' => $time, 'by' => $q['by'], 'timed' => true];
}

/** 起站、下車站 → 查詢條件。出發時刻往後挪到到得了車站的時候；「幾點前要到」往前挪掉下車後還要的時間 */
function appPlanValues(array $at, $fromUid, array $goal, $minutes, $extra)
{
    $shift = !$at['timed'] ? 0 : ($at['by'] === 'arr' ? -$goal['minutes'] : $minutes);
    $m = $at['minute'] + $shift;
    return ['from' => $fromUid, 'to' => $goal['station']['uid'], 'week' => (($at['week'] + (int) floor($m / 1440)) % 7 + 7) % 7,
            'minute' => (($m % 1440) + 1440) % 1440, 'by' => $at['by'], 'extra' => $extra];
}

// ================================================================
// 起點、終點

/** 正規化：站名、地名比對用 */
function appPlanNorm($s)
{
    return preg_replace('/[\s()（）・\/／-]/u', '', str_replace('臺', '台', mb_strtolower((string) $s, 'UTF-8')));
}

function appPlanDistance(array $a, array $b)
{
    return appBusDistance($a[0], $a[1], $b[0], $b[1]);
}

/**
 * 端點參數 → ['kind' => station｜place｜point, 'pos', 'station'（車站，或地標附近說好的那一站）, 'place', 'out']；找不到回 null。
 * 地標在站牌資料裡查不到位置時，有給車站就用那一站，out 的 Guess＝true（車站是呼叫端推測的，沒有核對過）
 */
function appPlanEnd(array $p, array $env)
{
    $station = $p['station'] !== null ? ($env['stations'][$p['station']] ?? null) : null;
    $asStation = function ($guess) use ($station, $p) {
        if ($station === null || $station['pos'] === null) {
            return null;
        }
        return ['kind' => 'station', 'pos' => $station['pos'], 'station' => $station, 'place' => '',
                'out' => ['Kind' => 'station', 'Name' => $station['out']['StationName'], 'Place' => (string) $p['place'], 'Station' => $station['out'],
                          'Position' => $station['out']['Position'], 'Guess' => $guess]];
    };
    $asPoint = function ($kind, array $pos, $name) use ($station, $p) {
        return ['kind' => $kind, 'pos' => $pos, 'station' => $station, 'place' => (string) $p['place'],
                'out' => ['Kind' => $kind, 'Name' => $name, 'Place' => (string) $p['place'], 'Station' => null,
                          'Position' => ['Lat' => $pos[0], 'Lon' => $pos[1]], 'Guess' => false]];
    };
    if ($p['pos'] !== null) {
        return $asPoint('point', $p['pos'], null);
    }
    if ($p['place'] === null) {
        return $asStation(false);
    }
    $hit = $env['bus'] ? appPlanTry('place', $env, function () use ($p, $station, $env) {
        return appPlanFindPlace($p['place'], $p['scopes'], $station['pos'] ?? null, $env);
    }) : null;
    if ($hit !== null) {
        return $asPoint('place', $hit['pos'], $hit['name']);
    }
    // 地標就在站名裡（「台北車站」）：不算推測
    $a = appPlanNorm($p['place']);
    $b = $station === null ? '' : appPlanNorm($station['out']['StationName']['Zh_tw'] ?? '');
    return $asStation($a !== '' && $b !== '' && mb_strpos($a, $b) === false && mb_strpos($b, $a) === false);
}

/** 地標的寫法：站牌常用簡稱（「墾丁大街」→「墾丁」、「台中歌劇院」→「歌劇院」） */
function appPlanPlaceNames($name)
{
    $raw = trim($name);
    $tail = preg_replace('/(觀光夜市|夜市|老街|大街|商圈|風景區|遊樂區|森林遊樂區|國家公園)$/u', '', $raw);
    $head = preg_replace('/^(國立|市立|台北|新北|桃園|新竹|台中|台南|高雄|基隆|宜蘭|花蓮|台東|屏東|嘉義|南投|彰化|雲林|苗栗)市?/u', '', str_replace('臺', '台', $raw));
    return array_values(array_unique(array_filter([$raw, $tail, $head], function ($x) { return mb_strlen($x) >= 2; })));
}

/** 站牌名稱的寫法：去掉「站」「公車站」、加「捷運…站」 */
function appPlanStopNames($name)
{
    $b = preg_replace('/(公車站牌|公車站|站牌)$/u', '', $name);
    $c = preg_replace('/站$/u', '', $b);
    $metro = mb_strpos($b, '捷運') === 0 ? mb_substr($b, 2) : '捷運' . $c . '站';
    return array_values(array_unique(array_filter([$name, $b, $c, $metro], 'strlen')));
}

/**
 * 地標（站牌資料裡查得到的）→ ['pos', 'name']；查不到回 null。
 * 同名的在好幾個地方時先看離 $near 近的，再挑周圍站牌最多的那一帶：同名的字會落在不相干的地方（「逢甲」：逢甲橋、逢甲大學）
 */
function appPlanFindPlace($word, array $scopes, $near, array $env)
{
    foreach (appPlanPlaceNames($word) as $name) {
        $places = appPlanStopPlaces($name, $scopes, $env);
        if (!$places) {
            continue;
        }
        $close = $near === null ? [] : array_values(array_filter($places, function ($x) use ($near, $env) {
            return appPlanDistance($x['pos'], $near) <= $env['max'];
        }));
        $pool = $close ?: $places;
        $around = function ($a) use ($pool) {
            return array_values(array_filter($pool, function ($x) use ($a) {
                return appPlanDistance($x['pos'], $a['pos']) <= APP_PLAN_PLACE_ZONE;
            }));
        };
        $best = null;
        foreach ($pool as $a) {
            $size = array_sum(array_column($around($a), 'count'));
            if ($best === null || $size > $best[0]) {
                $best = [$size, $a];
            }
        }
        $pick = null;
        foreach ($around($best[1]) as $a) {
            if ($pick === null || $a['count'] > $pick['count']) {
                $pick = $a;
            }
        }
        return $pick;
    }
    return null;
}

/** 站名 → 候選地點 [['pos', 'name', 'count'（站牌數）], …]：有完全相同的站名就只用那些；相距 300 公尺內的同名站位算同一個地點 */
function appPlanStopPlaces($name, array $scopes, array $env)
{
    $pool = [];
    foreach (appPlanStopNames($name) as $q) {
        $list = $env['stops']($q);
        // 依縣市篩選；雙北的站牌互通（台北市的站牌在新北也有），該縣市沒有時放寬到全部
        $in = array_filter($list, function ($g) use ($scopes) {
            return in_array($g['Scope'], $scopes, true) || in_array($g['City'], $scopes, true);
        });
        $list = array_values($in ?: $list);
        $exact = array_values(array_filter($list, function ($g) use ($q) {
            return $g['Match'] === 'exact' || appPlanNorm($g['StationName']['Zh_tw']) === appPlanNorm($q);
        }));
        if ($exact) {
            $pool = $exact;
            break;
        }
        $pool = $pool ?: array_slice($list, 0, APP_PLAN_STOPS_LOOSE);
    }
    $places = [];
    foreach ($pool as $g) {
        if ($g['Position'] === null) {
            continue;
        }
        $pos = [$g['Position']['Lat'], $g['Position']['Lon']];
        $n = max(1, count($g['StopUIDs']));
        foreach ($places as $i => $x) {
            if (appPlanDistance($x['pos'], $pos) <= APP_PLAN_PLACE_MERGE) {
                $places[$i]['count'] += $n;
                continue 2;
            }
        }
        $places[] = ['pos' => $pos, 'name' => $g['StationName'], 'count' => $n];
    }
    return $places;
}

// ================================================================
// 車站：在哪裡上車、坐到哪一站

/** 直線距離 → 到得了要幾分鐘（估計） */
function appPlanMinutes($meters)
{
    return $meters <= APP_PLAN_WALK_MAX ? (int) ceil($meters * APP_PLAN_WALK_DETOUR / APP_PLAN_WALK_MPM)
                                        : APP_PLAN_RIDE_WAIT + (int) ceil($meters * APP_PLAN_WALK_DETOUR / APP_PLAN_RIDE_MPM);
}

/** 起點或終點就是這個車站 */
function appPlanAtStation(array $station)
{
    return ['station' => $station, 'meters' => 0, 'minutes' => 0, 'bus' => null, 'options' => [], 'place' => ''];
}

/** 離座標最近的車站 ['station', 'meters']；公尺差不多時依系統順序 */
function appPlanNearest(array $stations, array $pos)
{
    $list = [];
    foreach ($stations as $s) {
        $list[] = ['station' => $s, 'meters' => appPlanDistance($pos, $s['pos'])];
    }
    if (!$list) {
        return null;
    }
    $min = min(array_column($list, 'meters'));
    $near = array_filter($list, function ($x) use ($min) {
        return $x['meters'] <= $min + APP_PLAN_TIE;
    });
    usort($near, function ($a, $b) {
        return [$a['station']['rank'], $a['meters']] <=> [$b['station']['rank'], $b['meters']];
    });
    return $near[0];
}

/** 離座標最近、可以上車的幾個車站，由近到遠；離得比目的地還遠的、就在目的地旁邊的不列 */
function appPlanOrigins(array $pos, array $dest, array $env)
{
    $limit = min($env['max'], appPlanDistance($pos, $dest['pos']));
    $rest = array_filter($env['open'], function ($s) use ($pos, $dest, $limit) {
        return appPlanDistance($pos, $s['pos']) <= $limit && $s['uid'] !== $dest['uid'] && appPlanDistance($s['pos'], $dest['pos']) > APP_PLAN_SAME_PLACE;
    });
    $out = [];
    $take = function () use (&$rest, &$out, $pos) {
        $near = appPlanNearest($rest, $pos);
        if ($near === null) {
            return false;
        }
        $out[] = $near + ['minutes' => appPlanMinutes($near['meters']), 'bus' => null, 'options' => [], 'place' => ''];
        $rest = array_filter($rest, function ($s) use ($near) {
            return appPlanDistance($s['pos'], $near['station']['pos']) > APP_PLAN_SAME_PLACE;
        });
        return true;
    };
    while (count($out) < APP_PLAN_RAIL_PLACES && $take()) {
    }
    $main = function ($s) {
        return in_array($s['system'], FINDER_TRAIN_SYSTEMS, true);
    };
    if ($out && !array_filter(array_column($out, 'station'), $main)) {
        $rest = array_filter($rest, $main);
        $take();
    }
    return $out;
}

/** 起點是地標：走得到車站就和座標一樣，用附近的車站（回 null）；走不到時挑搭公車接得到的車站 */
function appPlanOriginAccess(array $from, array $toPos, array $at, array $q, array $env)
{
    $near = appPlanNearest($env['open'], $from['pos']);
    return $near !== null && $near['meters'] > APP_PLAN_WALK_MAX ? appPlanAccess($from, $toPos, true, $at, $q, $env) : null;
}

/**
 * 呼叫端說的車站離地標太遠時換成真正最近的：LLM 是憑印象挑的，會把同名的地方、別的縣市弄錯。
 * 附近沒有車站的地方（墾丁、阿里山）「最近」未必好搭，放寬到三倍才換
 */
function appPlanSaidOrNearest($said, array $pos, array $env)
{
    $best = appPlanNearest($env['open'], $pos);
    if ($said === null) {
        return $best;
    }
    $meters = appPlanDistance($pos, $said['pos']);
    $ok = $best['meters'] > $env['max'] ? $meters <= $best['meters'] * 3 : $meters <= $best['meters'] * 1.5 + 300;
    return $ok ? ['station' => $said, 'meters' => $meters] : $best;
}

/**
 * 車站與地標之間怎麼接：['station', 'meters', 'minutes'（含等車的估計）, 'bus' => ['routes', 'minutes']｜null, 'options' => 接得到的公車，快的在前]。
 * $out＝true 是從地標去車站。這裡還不知道火車的時刻，只去掉那天根本沒有車、或已經收班的；真正的時刻在 appPlanMeet 對
 */
function appPlanLink(array $x, array $pos, array $other, $out, array $at, array $env)
{
    $a = appPlanGeo($x['station']['pos'], APP_PLAN_BUS_HERE);
    $b = appPlanGeo($pos, APP_PLAN_BUS_HERE);
    $list = $env['bus'] ? appPlanTry('bus', $env, function () use ($env, $a, $b, $out) {
        return $out ? $env['busPlan']($b, $a) : $env['busPlan']($a, $b);
    }) : [];
    $back = $at['by'] === 'arr';
    // 時刻條件管的是整趟的起點（或終點）：公車在那一頭時就照那個時刻，在另一頭時中間隔著一段火車
    $near = $out !== $back;
    $train = $near ? 0 : (int) (appPlanDistance($other, $x['station']['pos']) / APP_PLAN_TRAIN_MPM);
    $options = [];
    foreach ($list ?? [] as $j) {
        $hit = appPlanCatch($j, $at['minute'] + ($back ? -$train : $train), $back, !$near, $env);
        if ($hit !== null) {
            $options[] = ['j' => $j] + appPlanBusLink($hit);
        }
    }
    usort($options, function ($a, $b) {
        return $a['minutes'] <=> $b['minutes'];
    });
    return ($options ? ['minutes' => $options[0]['minutes'], 'bus' => $options[0]['bus']] : ['minutes' => appPlanMinutes($x['meters']), 'bus' => null])
        + ['station' => $x['station'], 'meters' => $x['meters'], 'options' => $options];
}

function appPlanBusLink(array $j)
{
    return ['minutes' => $j['EstMinutes'] + APP_PLAN_BUS_WAIT * ($j['Transfers'] + 1), 'bus' => ['routes' => array_column(appPlanRides($j), 'RouteName'), 'minutes' => $j['EstMinutes']]];
}

/**
 * 這個公車方案在 $t（$env['day'] 那天 0 時起的分鐘）以後、同一個營運日裡搭不搭得到；$back＝true 是要在 $t 以前到。$rough＝true：$t 只是粗估，多看一天。
 * 搭得到就回方案（主要的路線沒開、並列的有開時換成那一條），搭不到回 null
 */
function appPlanCatch(array $j, $t, $back, $rough, array $env)
{
    $legs = $j['Legs'];
    foreach ($back ? array_reverse(array_keys($legs)) : array_keys($legs) as $i) {
        $l = $legs[$i];
        if ($l['Type'] !== 'ride') {
            $t += ($back ? -1 : 1) * ($l['Minutes'] ?? 0);
            continue;
        }
        $hit = null;
        foreach (array_merge([$l], $l['Alternatives'] ?? []) as $k => $x) {
            $min = $x['EstMinutes'] ?? 0;
            $dep = appPlanBusAt($x, $back ? $t - $min : $t, $back, $rough, $env);
            if ($dep !== null) {
                $hit = [$k, $x, $back ? $dep : $dep + $min];
                break;
            }
        }
        if ($hit === null) {
            return null;
        }
        if ($hit[0] > 0) {
            // 票價、里程是原本那條路線的，換了就不知道
            $legs[$i] = array_merge($l, ['Headsign' => null, 'Km' => null], $hit[1], ['Alternatives' => array_values(array_diff_key($l['Alternatives'], [$hit[0] - 1 => 0]))]);
            $j = array_merge($j, ['EstMinutes' => $j['EstMinutes'] + $hit[1]['EstMinutes'] - $l['EstMinutes'], 'Km' => null, 'Fare' => ['Total' => null, 'TotalVaries' => false, 'Segments' => []]]);
        }
        $t = $hit[2];
    }
    return ['Legs' => $legs] + $j;
}

/** 這條公車在 $t 以後最早（$back：以前最晚）幾分發車；那個營運日已經沒有車回 null。沒有資料可以判斷時當成隨時有車 */
function appPlanBusAt(array $ride, $t, $back, $rough, array $env)
{
    $best = null;
    $day = (int) floor(($t - APP_PLAN_FIRST) / 1440) * 1440 + APP_PLAN_FIRST;
    list($from, $to) = [$day - ($rough ? 1440 : 0), $day + 1440 + ($rough ? 1440 : 0)];
    // 前一天開到半夜的也要看
    for ($d = (int) floor($from / 1440) - 1, $end = (int) floor($to / 1440); $d <= $end; $d++) {
        $runs = appPlanTry('bus', $env, function () use ($env, $ride, $d) {
            return $env['busRuns']($ride, $env['day']->modify(($d < 0 ? '' : '+') . $d . ' days'));
        });
        if ($runs === null) {
            return $t;
        }
        foreach ($runs as $r) {
            $x = $back ? min($r[1] + $d * 1440, $t) : max($r[0] + $d * 1440, $t);
            if ($x >= $r[0] + $d * 1440 && $x <= $r[1] + $d * 1440 && ($best === null || ($back ? $x > $best : $x < $best))) {
                $best = $x;
            }
        }
    }
    return $best !== null && $best >= $from && $best < $to ? $best : null;
}

/**
 * 車站與地標之間，對上火車時刻以後真正搭得到的公車：[接法, 搭不搭得到]。$t、$back 同 appPlanCatch；$until：最晚幾分要到（null＝不管）。
 * 都搭不到時當成沒有公車，只寫距離
 */
function appPlanMeet(array $link, $t, $back, $until, array $env)
{
    foreach ($link['options'] as $o) {
        $hit = appPlanCatch($o['j'], $t, $back, false, $env);
        if ($hit !== null && ($until === null || $t + appPlanBusLink($hit)['minutes'] <= $until)) {
            return [array_merge($link, appPlanBusLink($hit)), true];
        }
    }
    return [$link['options'] ? array_merge($link, ['minutes' => appPlanMinutes($link['meters']), 'bus' => null]) : $link, !$link['options']];
}

/**
 * 不是車站的地方，在哪一站上車（$out＝true）或坐到哪一站：最多兩個（高鐵站、其他車站各一個，班次查了才知道哪個快）。
 * 走得到的車站直接用；否則比「有沒有公車接得到、要多久」。最近的車站不一定最好：佛光山最近的六塊厝沒有公車，左營有直達的
 */
function appPlanAccess(array $end, array $other, $out, array $at, array $q, array $env)
{
    $pos = $end['pos'];
    $said = $end['station'];
    if ($said !== null && !isset($env['open'][$said['uid']])) {
        // 不搭高鐵時不用高鐵站，換成同一處的車站（高鐵左營 → 新左營）
        $near = appPlanNearest($env['open'], $said['pos']);
        $said = $near !== null && $near['meters'] <= APP_PLAN_SAME_PLACE ? $near['station'] : null;
    }
    $best = appPlanSaidOrNearest($said, $pos, $env);
    $place = function (array $x) use ($end) {
        return $x + ['place' => $x['meters'] > APP_PLAN_SAME_SPOT ? $end['place'] : ''];
    };
    if ($best['meters'] <= APP_PLAN_WALK_MAX) {
        return [$place($best + ['minutes' => appPlanMinutes($best['meters']), 'bus' => null, 'options' => []])];
    }
    $thsr = [];
    foreach ($env['open'] as $s) {
        if ($s['system'] === 'THSR') {
            $thsr[] = ['station' => $s, 'meters' => appPlanDistance($pos, $s['pos'])];
        }
    }
    usort($thsr, function ($a, $b) {
        return $a['meters'] <=> $b['meters'];
    });
    $list = array_merge([$best, appPlanNearest($env['open'], $pos)],
                        $said !== null ? [['station' => $said, 'meters' => appPlanDistance($pos, $said['pos'])]] : [], array_slice($thsr, 0, APP_PLAN_THSR));
    // 那一站反而離另一端更遠的不要（要去的地方比車站近）
    $far = appPlanDistance($other, $pos);
    $links = [];
    foreach ($list as $x) {
        $uid = $x['station']['uid'];
        if (!isset($links[$uid]) && ($x['meters'] < $far || $uid === $best['station']['uid'])) {
            $links[$uid] = appPlanLink($x, $pos, $other, $out, $at, $env);
        }
    }
    $linked = array_filter($links, function ($x) {
        return $x['bus'] !== null;
    });
    // 都沒有公車：說的車站已經核對過才用（best），再加最近的高鐵站
    $pool = $linked ?: array_filter($links, function ($x) use ($best, $thsr) {
        return $x['station']['uid'] === $best['station']['uid'] || $x['station']['uid'] === ($thsr[0]['station']['uid'] ?? null);
    });
    $pick = [null, null];
    foreach ($pool as $x) {
        $k = $x['station']['system'] === 'THSR' ? 1 : 0;
        if ($pick[$k] === null || $x['minutes'] < $pick[$k]['minutes']) {
            $pick[$k] = $x;
        }
    }
    list($rail, $fast) = $pick;
    if ($q['only'] === 'hsr' && $fast !== null) {
        $rail = null;
    } elseif ($rail !== null && $fast !== null && appPlanDistance($rail['station']['pos'], $fast['station']['pos']) <= APP_PLAN_SAME_PLACE) {
        $fast = null;
    }
    return array_map($place, array_values(array_filter([$rail, $fast])));
}

/** 上車站、下車站的輸出 */
function appPlanAccessOut(array $x)
{
    return ['Station' => $x['station']['out'], 'Meters' => (int) round($x['meters']), 'Minutes' => $x['minutes'], 'Place' => $x['place'],
            'Bus' => $x['bus'] === null ? null : ['Routes' => $x['bus']['routes'], 'Minutes' => $x['bus']['minutes']]];
}

// ================================================================
// 鐵路方案

/** 一個方案的搭乘段 */
function appPlanRides(array $j)
{
    return array_values(array_filter($j['Legs'], function ($l) {
        return $l['Type'] === 'ride';
    }));
}

function appPlanFare(array $j)
{
    return is_numeric($j['Fare']['Total'] ?? null) ? $j['Fare']['Total'] : INF;
}

function appPlanChanges(array $j)
{
    return count(appPlanRides($j)) - 1;
}

/** 搭法：在哪裡上車、依序搭哪些線、在哪裡轉車（同一種搭法的不同班次算同一個） */
function appPlanWay(array $j)
{
    return implode('|', array_map(function ($l) {
        return ($l['From']['StationUID'] ?? '') . '>' . ($l['LineUID'] ?? '');
    }, appPlanRides($j)));
}

/** 去車站搭了幾分鐘、幾班公車（起點是地標、走不到車站時）；走路過去的已經算在查詢時刻裡 */
function appPlanLead(array $start)
{
    return $start['bus'] === null ? [0, 0] : [$start['minutes'], count($start['bus']['routes'])];
}

/** 到目的地的時間：抵達時刻加上從那一站到目的地還要的時間；以抵達為準時比誰最晚出發 */
function appPlanDoneAt(array $j, array $start, array $goal, $by)
{
    return $by === 'arr' ? appPlanLead($start)[0] - $j['DepartureMinute'] : $j['ArrivalMinute'] + $goal['minutes'];
}

/** 整趟要幾分鐘 */
function appPlanTotal(array $j, array $start, array $goal)
{
    return appPlanLead($start)[0] + $j['ArrivalMinute'] - $j['DepartureMinute'] + $goal['minutes'];
}

/** 用戶說的偏好 → 排序值，越小越前面；沒說就是最早到 */
function appPlanRank(array $j, array $start, array $goal, $by, $prefer)
{
    $at = appPlanDoneAt($j, $start, $goal, $by);
    if ($prefer === 'cheapest') {
        return [appPlanFare($j), $at];
    }
    if ($prefer === 'transfers') {
        return [appPlanChanges($j) + appPlanLead($start)[1] + count($goal['bus']['routes'] ?? []), $at];
    }
    if ($prefer === 'shortest') {
        return [appPlanTotal($j, $start, $goal), $at];
    }
    return [$at, 0];
}

/**
 * 一組起訖查到的班次 → 要列的搭法，每種搭法只留最符合偏好的一班當「建議班次」（沒說偏好就是最快的）。
 * 第一個是最符合偏好的，再加最快、最便宜、轉乘最少的那種搭法。$list 與回傳都是 [班次, 上車站, 下車站]（同一站每班接的公車可能不同）
 */
function appPlanPick(array $list, $by, $prefer)
{
    usort($list, function ($a, $b) use ($by, $prefer) {
        return appPlanRank($a[0], $a[1], $a[2], $by, $prefer) <=> appPlanRank($b[0], $b[1], $b[2], $by, $prefer);
    });
    $ways = [];
    foreach ($list as $x) {
        $ways += [appPlanWay($x[0]) => $x];
    }
    $ways = array_values($ways);
    if (!$ways) {
        return [];
    }
    $out = [0 => $ways[0]];
    foreach ([function ($x) use ($by) { return appPlanDoneAt($x[0], $x[1], $x[2], $by); }, function ($x) { return appPlanFare($x[0]); },
              function ($x) { return appPlanChanges($x[0]); }] as $f) {
        $best = 0;
        foreach ($ways as $i => $x) {
            if ($f($x) < $f($ways[$best])) {
                $best = $i;
            }
        }
        $out += [$best => $ways[$best]];
    }
    return array_values($out);
}

/** $runs：[[上車站, 下車站], …]，每一組查一次 → 排好序的方案 */
function appPlanRail(array $runs, array $from, array $at, array $q, array $env)
{
    $back = $at['by'] === 'arr';
    $found = [];
    $met = false;
    foreach ($runs as $i => $run) {
        list($start, $goal) = $run;
        if ($i > 0 && $env['until'] !== null && microtime(true) > $env['until']) {
            $env['failed'][] = ['rail', new RuntimeException('方案查詢超過 ' . APP_PLAN_SECONDS . ' 秒')];
            break;
        }
        // 最多轉乘次數：接駁公車也算
        $least = function ($link) { return $link['options'] ? min(array_map(function ($o) { return count($o['bus']['routes']); }, $link['options'])) : 0; };
        $max = $q['max_transfers'] === null ? null : $q['max_transfers'] - $least($start) - $least($goal);
        if ($max !== null && $max < 0) {
            continue;
        }
        $v = appPlanValues($at, $start['station']['uid'], $goal, $start['minutes'], $q['extra']);
        $list = appPlanTry('rail', $env, function () use ($env, $v, $max) {
            return $env['journeys']($v, $max);
        }) ?? [];
        // 指名搭高鐵：只列有搭高鐵的
        if ($q['only'] === 'hsr') {
            $list = array_values(array_filter($list, function ($j) {
                return in_array('THSR', array_column(appPlanRides($j), 'System'), true);
            }));
        }
        // 出發、抵達時刻換成從 $env['day'] 那天 0 時起算，和公車的時刻對得起來
        $asked = $at['minute'] + (!$at['timed'] ? 0 : ($back ? -$goal['minutes'] : $start['minutes']));
        foreach ($list as $j) {
            if (!appPlanRides($j)) {
                continue;
            }
            $wait = $back ? $v['minute'] - $j['ArrivalMinute'] : $j['DepartureMinute'] - $v['minute'];
            $wait = ($wait % 1440 + 1440) % 1440;
            $ride = $j['ArrivalMinute'] - $j['DepartureMinute'];
            $dep = $back ? $asked - $wait - $ride : $asked + $wait;
            // 從地標出發：說了幾點出發就看那時候有沒有車，否則要趕得上這班火車
            $go = $at['timed'] && !$back ? appPlanMeet($start, $at['minute'], false, null, $env) : appPlanMeet($start, $dep, true, null, $env);
            $end = appPlanMeet($goal, $dep + $ride, false, $at['timed'] && $back ? $at['minute'] : null, $env);
            $x = [$j, $go[0], $end[0]];
            if ($q['max_transfers'] !== null && appPlanChanges($j) + appPlanLead($x[1])[1] + count($x[2]['bus']['routes'] ?? []) > $q['max_transfers']) {
                continue;
            }
            $ok = $go[1] && $end[1];
            $met = $met || $ok;
            $found[$i][] = [$ok, $x];
        }
    }
    $cards = [];
    foreach ($found as $list) {
        // 有接得上公車的方案時，接不上的不列
        $list = array_column(array_filter($list, function ($x) use ($met) { return $x[0] || !$met; }), 1);
        foreach (appPlanPick($list, $at['by'], $q['prefer']) as $x) {
            $cards += [$x[2]['station']['uid'] . '|' . appPlanWay($x[0]) => appPlanRailCard($x[0], $x[1], $x[2], $from, $at, $q, $env)];
        }
    }
    $cards = array_values($cards);
    $score = function ($c) {
        return [appPlanDoneAt($c['Journey'], $c['_start'], $c['_goal'], $c['Query']['by']), appPlanTotal($c['Journey'], $c['_start'], $c['_goal']),
                appPlanFare($c['Journey']), appPlanChanges($c['Journey']), $c['_meters']];
    };
    // 別的方案時間、票價、轉乘都不輸它的不列
    $scores = array_map($score, $cards);
    $keep = [];
    foreach ($cards as $i => $c) {
        foreach ($scores as $k => $o) {
            if ($k !== $i && $o != $scores[$i] && !array_filter(array_keys($o), function ($x) use ($o, $scores, $i) { return $o[$x] > $scores[$i][$x]; })) {
                continue 2;
            }
        }
        $keep[] = $c;
    }
    // 沒說偏好：最早到目的地的先列（以抵達為準時是最晚出發的）；一樣時離得近的先
    usort($keep, function ($a, $b) use ($q) {
        $rank = function ($c) use ($q) {
            return array_merge(appPlanRank($c['Journey'], $c['_start'], $c['_goal'], $c['Query']['by'], $q['prefer']), [$c['_meters']]);
        };
        return $rank($a) <=> $rank($b);
    });
    return array_map(function ($c) {
        unset($c['_start'], $c['_goal'], $c['_meters']);
        return $c;
    }, appPlanTags(array_slice($keep, 0, APP_PLAN_RAIL_CARDS)));
}

function appPlanRailCard(array $j, array $start, array $goal, array $from, array $at, array $q, array $env)
{
    // 第一段可能是走到旁邊的另一個車站（捷運板橋 → 高鐵板橋）：寫真的上車的那一站，時間也算到那一站
    $uid = appPlanRides($j)[0]['From']['StationUID'] ?? null;
    $board = $uid !== $start['station']['uid'] && isset($env['stations'][$uid]) && $env['stations'][$uid]['pos'] !== null ? $env['stations'][$uid] : $start['station'];
    $lead = 0;
    if ($board !== $start['station']) {
        foreach ($j['Legs'] as $l) {
            if ($l['Type'] === 'ride') {
                break;
            }
            $lead += $l['Minutes'] ?? 0;
        }
    }
    $meters = $from['kind'] === 'station' ? 0 : appPlanDistance($from['pos'], $board['pos']);
    $access = !$start['meters'] ? '' : ($start['bus'] !== null ? 'bus' : ($start['meters'] <= APP_PLAN_WALK_MAX ? 'walk' : 'ride'));
    $v = appPlanValues($at, $board['uid'], $goal, $start['minutes'] + $lead, $q['extra']);
    $minute = $v['minute'];
    unset($v['minute']);
    return ['Kind' => 'rail', 'Station' => $board['out'], 'Meters' => (int) round($meters), 'Access' => $access, 'Start' => appPlanAccessOut($start), 'Goal' => appPlanAccessOut($goal),
            'Query' => $v + ['time' => appHM($minute)], 'Timed' => $at['timed'], 'Journey' => $j, 'Tags' => [],
            '_start' => $start, '_goal' => $goal, '_meters' => $meters];
}

/** journeys 的標籤是同一次查詢裡比的；這裡列的是好幾組起訖，重新在列出來的方案之間比。大家都一樣的不標，標了沒有意義 */
function appPlanTags(array $cards)
{
    $by = ['Fastest' => function ($c) { return $c['Journey']['ArrivalMinute'] + $c['_goal']['minutes']; },
           'Cheapest' => function ($c) { return appPlanFare($c['Journey']); },
           'FewestTransfers' => function ($c) { return appPlanChanges($c['Journey']); }];
    foreach ($by as $tag => $f) {
        $v = array_map($f, $cards);
        if (count($v) > 1 && min($v) < max($v)) {
            foreach (array_keys($v, min($v)) as $i) {
                $cards[$i]['Tags'][] = $tag;
            }
        }
    }
    return $cards;
}

// ================================================================
// 公車方案

/** 公車起訖的端點 [緯度, 經度, 半徑]；座標取 5 位小數，和網址、public_bus_od/plan 的參數一樣 */
function appPlanGeo(array $pos, $r)
{
    return [round($pos[0], 5), round($pos[1], 5), $r];
}

/** 起點附近到目的地附近的公車：[最近的站位｜null, 方案] */
function appPlanBus(array $from, array $to, array $at, array $q, array $env)
{
    $near = appPlanTry('bus', $env, function () use ($env, $from) {
        return $env['nearest']($from['pos']);
    });
    $near = $near[0] ?? null;
    if ($near === null || $near['Position'] === null) {
        return [null, []];
    }
    $here = $near['Distance'] <= APP_PLAN_BUS_HERE;
    $a = $here ? appPlanGeo($from['pos'], APP_PLAN_BUS_HERE) : appPlanGeo([$near['Position']['Lat'], $near['Position']['Lon']], APP_PLAN_BUS_STOP);
    $b = appPlanGeo($to['pos'], APP_PLAN_BUS_HERE);
    if ($a === $b) {
        return [$near, []];
    }
    $list = appPlanTry('bus', $env, function () use ($env, $a, $b) {
        return $env['busPlan']($a, $b);
    }) ?? [];
    $list = array_values(array_filter(array_map(function ($j) use ($at, $env) {
        return appPlanCatch($j, $at['minute'], $at['by'] === 'arr', false, $env);
    }, $list)));
    if ($q['max_transfers'] !== null) {
        $list = array_values(array_filter($list, function ($j) use ($q) {
            return $j['Transfers'] <= $q['max_transfers'];
        }));
    }
    // 直達優先，其次才是轉乘；不是整天都開的排後面。用戶說要最便宜、最快時先照那個排
    usort($list, function ($x, $y) use ($q) {
        $rank = function ($j) use ($q) {
            $want = $q['prefer'] === 'cheapest' ? appPlanFare($j) : (in_array($q['prefer'], ['fastest', 'shortest'], true) ? $j['EstMinutes'] : 0);
            return [$j['Limited'] ? 1 : 0, $want, $j['Transfers'], $j['EstMinutes']];
        };
        return $rank($x) <=> $rank($y);
    });
    $query = ['from_lat' => $a[0], 'from_lon' => $a[1], 'from_r' => $a[2], 'to_lat' => $b[0], 'to_lon' => $b[1], 'to_r' => $b[2]];
    return [$near, array_map(function ($j) use ($near, $here, $query) {
        return ['Kind' => 'bus', 'Stop' => $near, 'Meters' => (int) $near['Distance'], 'Here' => $here, 'Query' => $query, 'Journey' => $j, 'Tags' => []];
    }, array_slice($list, 0, APP_PLAN_BUS_CARDS))];
}
