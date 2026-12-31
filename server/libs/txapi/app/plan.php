<?php
/**
 * app_trip/plan：一次帶齊條件、一次回結果的方案查詢。起點、終點可以是車站、地標（用站牌資料查座標）或座標，
 * 找附近的車站與站牌、比較坐到哪一站、查班次與公車，回傳排好序的方案。
 * 對外的入口（appTripPlan）已標記 deprecated、慢慢退場：網頁和 AI 助理都用 app_trip/trips，這裡只留給已經在用的外部程式，不再加新功能。其他函式 trips.php、tripnet.php、place.php 還在用，不能一起拿掉。
 *
 * 分三層：
 *   appTripPlan        讀參數、限制次數、輸出
 *   appPlanCompute     整個挑選流程；資料一律由 $env 的函式提供（appPlanEnv），測試可以換成假資料
 *   其他 appPlan*      規則（挑起站、挑下車站、挑搭法、排序、標籤）
 *
 * 起點和終點是同一套規則，只是過程顛倒：公車那天、那個時刻要有車（appPlanCatch），而且和火車接得上（appPlanMeet）。
 * 有接得上的方案時，接不上的不列；最近的車站都接不上時，多試公車開得到的車站（appPlanMore）；還是沒有，才列只寫距離的方案（可以搭計程車）。
 * 距離、速度、張數、時間上限等數值都在 libs/config.json 的「方案查詢」群組，各站可以在 custom/libs/config.json 覆蓋。
 * 鐵路排前面，公車（直達或轉乘一次）在後面；用戶說的條件優先，沒說就是最早到目的地的先列。
 */

/** 首班車：營運日的第一分鐘起；末班車：下一個營運日開始前 5 分以前抵達的最後一班。公車也在這裡換日：半夜到站、清晨才有車算沒有車 */
const APP_PLAN_FIRST = APP_SERVICE_DAY_START;
const APP_PLAN_LAST = APP_SERVICE_DAY_START - 5;

/** 一個方案都沒有，而且有資料沒查成功：不能說「沒有方案」 */
class AppPlanFailed extends RuntimeException
{
}

/**
 * 一個方案都沒有、有資料沒查成功時要丟的例外。$failed：[[哪一部分, 例外], …]（appPlanTry 記下的）。
 * 任何一筆是別人正在重建資料、等太久（RebuildBusy）就丟它，由入口回 503（50325）與 Retry-After，過一下再查就好；其他回 AppPlanFailed（50323）
 */
function appPlanFailure($failed)
{
    foreach ($failed as $f) {
        if ($f[1] instanceof RebuildBusy) {
            return $f[1];
        }
    }
    return new AppPlanFailed($failed[0][1]->getMessage(), 0, $failed[0][1]);
}

// ================================================================
// API

/** @deprecated 2026-12-30 起，改用 app_trip/trips（appTripTrips）；標記在 APP_DEPRECATED。只有這個對外的入口，其他 appPlan* 函式照用 */
function appTripPlan()
{
    $q = appPlanParams();
    $slot = queryRunSlot('plan', (int) QUERY_PLAN_IP_RUNNING);
    if ($slot === false) {
        $retry = max(1, (int) QUERY_PLAN_RETRY_SECONDS);
        header('Retry-After: ' . $retry);
        appFail(42905, ['feature' => 'plan', 'retry' => $retry], ['retryAfter' => $retry]);
    }
    queryLimitMark('REQUEST_APP_TRIP__PLAN_LIMIT_IP');
    $t0 = microtime(true);
    appPlanGuard($t0);
    $env = appPlanEnv();
    if ($q['only'] === 'bus' && !$env['bus']) {
        appFail(50321, ['title' => TRANSPORTS['bus']['title']], ['transport' => 'bus']);
    }
    $data = appPlanAnswer($q, $env);
    appSend($data, ['max_meters' => $env['max'], 'seconds' => round(microtime(true) - $t0, 3)]);
}

/**
 * 記憶體不夠時當成查不到，不調高主機的上限。兩層：查詢的迴圈裡快到上限就停（appTick 丟 AppMemoryLow，appPlanAnswer 接住）；
 * 一口氣讀進大量資料、來不及檢查就用完時，PHP 會直接結束程式（try/catch 接不到），在結束時補上一樣的回應（$none：沒有方案時的內容）
 */
function appPlanGuard($t0, $none = 'appPlanNone')
{
    // 錯誤訊息印出來會混進回應，這裡不印（照樣寫進記錄）
    ini_set('display_errors', '0');
    // 先佔一塊，記憶體用完時放掉，才有地方組回應
    $spare = str_repeat("\0", 2 * 1024 * 1024);
    register_shutdown_function(function () use (&$spare, $t0, $none) {
        $spare = null;
        $e = error_get_last();
        if ($e !== null && $e['type'] === E_ERROR && strpos($e['message'], 'Allowed memory size') === 0 && !headers_sent()) {
            header('HTTP/1.1 200 OK');   // PHP 已經把狀態列寫成 500，http_response_code() 改不掉
            appWrite($none(), ['max_meters' => max(1, (int) APP_NEAREST_MAX_METERS), 'seconds' => round(microtime(true) - $t0, 3)]);
        }
    });
}

/** 還沒有方案的結果（欄位見 appPlanCompute） */
function appPlanNone($reason = 'noPlan')
{
    return ['Origin' => null, 'Destination' => null, 'Goals' => [], 'Cards' => [], 'Near' => null, 'Reason' => $reason, 'Missing' => '', 'Incomplete' => [], 'At' => null];
}

/** 算方案；記憶體不夠當成沒有方案，算太久、資料查不成時回各自的錯誤代碼 */
function appPlanAnswer(array $q, array $env)
{
    try {
        return appPlanCompute($q, $env);
    } catch (AppMemoryLow $e) {
        error_log('[app_trip/plan] ' . $e->getMessage());
        return appPlanNone();
    } catch (AppTimeout $e) {
        appFail(50324, ['seconds' => (int) APP_PLAN_SECONDS]);
    } catch (AppPlanFailed $e) {
        error_log('[app_trip/plan] ' . $e->getPrevious());
        appFail(50323);
    }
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
    if ($place !== null && (!mb_check_encoding($place, 'UTF-8') || mb_strlen($place) > (int) APP_PLAN_NAME_MAX)) {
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
    return ['station' => $station, 'place' => $place, 'scopes' => appPlanScopeParam($p), 'pos' => $pos];
}

/**
 * 地點在哪個縣市（<p>_scope）→ [縣市代碼 => 可能性]：可以好幾個，後面可以接可能性（KHH:0.8,TNN:0.2；沒寫是 1）。
 * 同名的地點先看可能性高的縣市，不會因此排除別的縣市（place.php）
 */
function appPlanScopeParam($p)
{
    $out = [];
    foreach (appParamList($p . '_scope') as $x) {
        if (!preg_match('/^([A-Z]{3})(?::(0(?:\.\d+)?|1(?:\.0+)?))?$/', $x, $m) || !isset(busScopes()[$m[1]])) {
            appFail(40020, ['param' => $p . '_scope', 'detail' => '不認得 ' . $x . '；寫縣市代碼，可以加 0～1 的可能性（KHH:0.8），可用的代碼：' . implode('、', array_keys(busScopes()))]);
        }
        $out[$m[1]] = isset($m[2]) ? (float) $m[2] : 1.0;
    }
    return $out;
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
    $until = (int) APP_PLAN_SECONDS > 0 ? microtime(true) + (int) APP_PLAN_SECONDS : INF;   // INF：不限時間，還是要看記憶體（appTick）
    $prio = array_flip(array_merge(FINDER_TRAIN_SYSTEMS, FINDERDB_METRO_SYSTEMS));
    $stations = [];
    foreach (appDb()->all('SELECT uid, system, station_id, name FROM station') as $r) {
        $stations[$r['uid']] = ['uid' => $r['uid'], 'system' => $r['system'], 'rank' => $prio[$r['system']] ?? 99,
                                'pos' => isset($pos[$r['uid']]) ? [$pos[$r['uid']]['Lat'], $pos[$r['uid']]['Lon']] : null,
                                'out' => ['StationUID' => $r['uid'], 'System' => $r['system'], 'StationName' => $m['names'][$r['uid']] ?? json_decode($r['name'], true),
                                          'Position' => $pos[$r['uid']] ?? null]];
    }
    ksort($stations, SORT_STRING);
    $geo = function ($e) {
        return appBusOdEndpoint(['kind' => 'geo', 'lat' => $e[0], 'lon' => $e[1], 'r' => $e[2]]);
    };
    return [
        'stations' => $stations,
        'max' => max(1, (int) APP_NEAREST_MAX_METERS),
        'bus' => appPlanHasBus(),
        'now' => new DateTime('now', new DateTimeZone('Asia/Taipei')),
        'until' => $until,
        'stops' => function ($name) {
            return appBusStopNamed($name);
        },
        'nearest' => function (array $pos) {
            return appBusStationsNearest($pos[0], $pos[1], 1)[0]['Stations'];
        },
        // 端點是 [緯度, 經度, 半徑]。$day：查首末班車。最快的不一定開得最早、最晚，多看幾個（APP_PLAN_DAY_JOURNEYS），同一條路線的子路線也分開看
        'busPlan' => function (array $from, array $to, $day = false) use ($geo, $until) {
            return appBusOdPlan($geo($from), $geo($to), $day ? max(APP_PLAN_JOURNEYS, APP_PLAN_DAY_JOURNEYS) : APP_PLAN_JOURNEYS, $until, $day)['Journeys'];
        },
        // 端點附近的公車直接開得到（$out＝false：開得過來）的站牌座標
        'busReach' => function (array $at, $out) use ($geo) {
            return appBusOdReach($geo($at), $out);
        },
        // 那個星期幾這些車站各停幾班火車（只有台鐵、高鐵有）。直接用 SQL 數，不載入整週的班次
        'trains' => function ($week, array $uids) {
            $n = [];
            foreach (array_chunk($uids, 400) as $chunk) {
                $n += array_column(appDb()->all('SELECT s.station_uid AS uid, COUNT(*) AS n FROM train_stop s JOIN train t ON t.train_key = s.train_key
                                                 WHERE s.station_uid IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND (t.weekmask & ?) != 0
                                                 GROUP BY s.station_uid', array_merge($chunk, [1 << holidayDayType($week)])), 'n', 'uid');
            }
            return $n;
        },
        // 查首末班車時另外考慮的車站，和旅程（trips.php）一樣：最近的車站最早、最晚的公車不一定最早、最晚（九份最近的是猴硐，瑞芳的公車開到比較晚）
        'nearbyDay' => 'appTripsNearby',
        // 公車的一段在某一天的發車時段（appBusOdRuns）；null＝沒有資料可以判斷
        'busRuns' => function (array $ride, DateTimeInterface $date) {
            return appBusOdRuns($ride['SubRouteUID'], $ride['Direction'], $ride['Variant'], $ride['From']['StopSequence'], $date);
        },
        'journeys' => function (array $v, $maxTransfers) use ($until) {
            $back = $v['by'] === 'arr';
            list($data) = appJourneysAtCompute([
                'from' => $v['from'], 'to' => $v['to'], 'extra' => $v['extra'], 'week' => $v['week'], 'date' => null, 'back' => $back,
                'time' => $v['minute'], 'sort' => $back ? 'late' : 'arrival', 'limit' => APP_PLAN_JOURNEYS, 'stops' => true, 'until' => $until,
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
 *       'Incomplete'（這次沒查成功的部分：place、rail、bus；有值時方案可能不完整）, 'At'（實際查的日期、時刻、以出發或抵達為準）]。
 * 查詢都成功、只是沒有方案時照常回（Reason）；一個方案都沒有而且有查詢失敗時丟 AppPlanFailed，超過時間上限丟 AppTimeout，記憶體快用完丟 AppMemoryLow；
 * 多試車站時才超過的，照列第一輪算好的。
 * app_trip/trips（trips.php）也用這個流程找車站與地點之間的接駁，$q 可以多帶：at（已經換算好的時刻條件，格式同 appPlanTime；
 * 有 end 是查一段時間，見 appPlanSearch）、limit（最多幾張鐵路卡片）；端點可以是已經找好的（['end' => appPlanEnd 的結果]）
 */
function appPlanCompute(array $q, array $env)
{
    $failed = new ArrayObject();
    $env['failed'] = $failed;
    $out = appPlanNone('');
    $stop = function ($reason, array $more = []) use (&$out, $failed) {
        if (count($failed)) {
            throw appPlanFailure($failed);
        }
        return array_merge($out, ['Reason' => $reason], $more);
    };
    list($from, $to) = appPlanEnds($q, $env);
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
    $at = $q['at'] ?? appPlanTime($q, $env['now']);
    if (!$at['timed'] && isset($env['nearbyDay'])) {
        $env += ['nearby' => $env['nearbyDay'], 'nearbyKeep' => max(1, (int) APP_TRIPS_STATIONS)];
    }
    // 時刻條件那一天的日期：公車的停駛日要看日期，不能只看星期
    $base = DateTimeImmutable::createFromFormat('!Y-m-d', ($q['date'] ?? $env['now'])->format('Y-m-d'));
    $env['day'] = $base->modify('+' . (($at['week'] - (int) $base->format('w') + 7) % 7) . ' days');
    if (!isset($q['at'])) {
        holidayBase($env['day']->format('Y-m-d'));   // 旅程（帶 at）自己說過查哪一天：只給星期時不看例假日
    }
    // 這次查的時刻條件：沒說日期、時刻的已經換成真的值，照 Date、Time、By 再查一次結果一樣；Day 是方案的分鐘數從哪一天 0 時起算（末班車查的是隔天凌晨抵達）
    $last = $q['time'] === 'last';
    $out['At'] = ['Date' => $env['day']->modify($last ? '-1 day' : '+0 day')->format('Y-m-d'), 'Time' => $at['timed'] ? appHM($at['minute']) : $q['time'], 'By' => $last ? $q['by'] : $at['by'], 'Day' => $env['day']->format('Y-m-d')];
    // 公車先算完：班次資料讀進來後會一直留在記憶體，公車的查詢再疊上去容易超過上限
    // 車站沒有座標時（車站資料缺這一欄）找不到附近的站牌，只查鐵路
    list($stopNear, $bus) = $env['bus'] && is_finite($far) && !in_array($q['only'], ['rail', 'hsr'], true) ? appPlanBus($from, $to, $at, $q, $env) : [null, []];
    $cards = [];
    $first = null;
    if ($q['only'] !== 'bus') {
        $goals = $to['kind'] === 'station' ? [appPlanAtStation($to['station'])] : appPlanAccess($to, $from['pos'], false, $at, $q, $env);
        $starts = $from['kind'] === 'station' ? [appPlanAtStation($from['station'])] : ($from['kind'] === 'place' ? appPlanOriginAccess($from, $to['pos'], $at, $q, $env) : null);
        $pairs = function ($starts, array $goals) use ($from, $env) {
            $runs = [];
            foreach ($goals as $goal) {
                foreach ($starts ?? appPlanOrigins($from['pos'], $goal['station'], $env) as $start) {
                    if ($start['station']['uid'] !== $goal['station']['uid']) {
                        $runs[] = [$start, $goal];
                    }
                }
            }
            usort($runs, function ($a, $b) {
                return $a[0]['meters'] <=> $b[0]['meters'];
            });
            return $runs;
        };
        $runs = $pairs($starts, $goals);
        $first = $runs[0][0] ?? null;
        $found = appPlanSearch($runs, $at, $q, $env);
        // 沒有一個方案兩頭都接得上：再試公車開得到的別的車站，接得上比較多頭才換；原來一個方案都沒有時有就用
        $miss = appPlanMiss($found);
        try {
            $more = $runs && $miss !== 0 ? appPlanMore([$from, $to], [$starts ?? [], $goals], $found, $at, $q, $env) : null;
            $again = $more !== null ? appPlanSearch($pairs($more[0], $more[1]), $at, $q, $env) : [];
            if ($again && ($miss === null || appPlanMiss($again) < $miss)) {
                list($found, $goals) = [$again, $more[1]];
            }
        } catch (AppTimeout | AppMemoryLow $e) {
            // 多試的算不完：照列已經算好的，什麼都還沒有才往外丟
            if (!$found && !$bus) {
                throw $e;
            }
        }
        $out['Goals'] = array_map('appPlanAccessOut', $goals);
        $cards = appPlanRail($found, $from, $at, $q, $from['out']['Guess'] || $to['out']['Guess'], $env);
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
    // 旅程（appTripsMixed）借用這裡時，沒查成的部分連同原本的例外交回去，RebuildBusy 才認得出來
    foreach (isset($env['failedTo']) ? $failed : [] as $f) {
        $env['failedTo'][] = $f;
    }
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

/** 執行一個查詢；先看有沒有超過時間上限（找地標、接駁公車、班次都算，班次與公車查詢的迴圈裡也會看），失敗時記下是哪一種，回 null（方案照樣列出查得到的） */
function appPlanTry($what, array $env, $fn)
{
    appTick($env['until']);
    try {
        return $fn();
    } catch (AppTimeout | AppMemoryLow $e) {
        throw $e;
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

/**
 * 查班次的時刻要挪幾分鐘：出發往後挪到到得了車站的時候，「幾點前要到」往前挪掉下車後還要的時間。
 * 首末班車是固定的整天範圍，只有接駁公車會讓它變短（地標的末班車＝趕得上最後一班接駁公車的那班火車）
 */
function appPlanShift(array $at, array $start, array $goal)
{
    $x = $at['by'] === 'arr' ? $goal : $start;
    return $at['timed'] || $x['bus'] !== null ? ($at['by'] === 'arr' ? -1 : 1) * $x['minutes'] : 0;
}

/** 從 $a 到 $b（分鐘，從 $env['day'] 那天 0 時起算）有沒有跨過半夜 12 點；說了時刻的從那個時刻算起，隔天才搭得到、前一天就要出發的都算跨日 */
function appPlanCrossDay(array $at, $a, $b)
{
    $t = array_merge([$a, $b], $at['timed'] ? [$at['minute']] : []);
    return floor(min($t) / 1440) !== floor(max($t) / 1440);
}

/** 起站、下車站 → 查詢條件；$shift 見 appPlanShift */
function appPlanValues(array $at, $fromUid, array $goal, $shift, $extra)
{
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

/** 兩個座標的直線距離（公尺）；有一邊沒有座標時不知道，回 INF */
function appPlanDistance($a, $b)
{
    return $a === null || $b === null ? INF : appBusDistance($a[0], $a[1], $b[0], $b[1]);
}

/** 起點、終點（appPlanEnd）：都是地標時兩端一起找（place.php）；有附帶車站的先用那一站找，另一端再參考它 */
function appPlanEnds(array $q, array $env)
{
    $ends = [];
    $find = [];
    foreach (['from', 'to'] as $i => $k) {
        $p = $q[$k];
        $word = !isset($p['end']) && $p['pos'] === null && $p['place'] !== null && $env['bus'];
        $near = $word && $p['station'] !== null ? ($env['stations'][$p['station']] ?? null) : null;
        $find[$i] = $word ? ['word' => $p['place'], 'chance' => $p['scopes'], 'rail' => false, 'bus' => true] : null;
        if ($near !== null) {
            $ends[$i] = appPlanEnd($p, $env, appPlaceFind($find[$i], ['at' => appPlaceAt($near['pos'], $near, null, $env)], $env)[0]);
        } elseif (!$word) {
            $ends[$i] = appPlanEnd($p, $env);
        }
    }
    if (count($ends) < 2) {
        foreach ($ends as $i => $end) {
            $find[$i] = $end === null ? null : ['at' => appPlaceAt($end['pos'], $end['kind'] === 'station' ? $end['station'] : null, null, $env)];
        }
        foreach (appPlaceFind($find[0], $find[1], $env) as $i => $hit) {
            $ends[$i] = array_key_exists($i, $ends) ? $ends[$i] : appPlanEnd($q[$i ? 'to' : 'from'], $env, $hit);
        }
    }
    return [$ends[0], $ends[1]];
}

/**
 * 端點參數 → ['kind' => station｜place｜point, 'pos'（車站資料沒有座標時是 null）, 'station'（車站，或地標附近說好的那一站）, 'place', 'out']；找不到回 null。
 * $hit：地標找到的地點（appPlaceFind）；沒找到時有給車站就用那一站，out 的 Guess＝true（車站是呼叫端推測的，沒有核對過）
 */
function appPlanEnd(array $p, array $env, $hit = null)
{
    if (isset($p['end'])) {
        return $p['end'];
    }
    $station = $p['station'] !== null ? ($env['stations'][$p['station']] ?? null) : null;
    $asStation = function ($guess) use ($station, $p) {
        if ($station === null) {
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
    if ($hit !== null) {
        return $asPoint('place', $hit['pos'], $hit['name']);
    }
    // 地標就在站名裡（「台北車站」）：不算推測
    $a = appPlanNorm($p['place']);
    $b = $station === null ? '' : appPlanNorm($station['out']['StationName']['Zh_tw'] ?? '');
    return $asStation($a !== '' && $b !== '' && mb_strpos($a, $b) === false && mb_strpos($b, $a) === false);
}

// ================================================================
// 車站：在哪裡上車、坐到哪一站

/** 直線距離 → 到得了要幾分鐘（估計） */
function appPlanMinutes($meters)
{
    $road = $meters * max(100, (int) APP_PLAN_ROAD_PERCENT) / 100;
    return $meters <= APP_PLAN_WALK_MAX ? (int) ceil($road / max(1, (int) APP_PLAN_WALK_MPM))
                                        : (int) APP_PLAN_RIDE_WAIT + (int) ceil($road / max(1, (int) APP_PLAN_RIDE_MPM));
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
function appPlanOriginAccess(array $from, $toPos, array $at, array $q, array $env)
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
    if ($said === null || $best === null) {
        return $best;
    }
    $meters = appPlanDistance($pos, $said['pos']);
    $ok = $best['meters'] > $env['max'] ? $meters <= $best['meters'] * 3 : $meters <= $best['meters'] * 1.5 + 300;
    return $ok ? ['station' => $said, 'meters' => $meters] : $best;
}

/**
 * 車站與地標之間怎麼接：['station', 'meters', 'minutes'（含等車）, 'bus' => ['routes', 'minutes'（車程）, 'known'（有沒有班次資料）]｜null, 'options' => 接得到的公車，快的在前,
 *  'need'＝true（走不到，要有公車才算接得上）]。
 * $out＝true 是從地標去車站。時刻條件就在這一頭時，等車的時間照班表算；在另一頭時還不知道火車幾點到，
 * 先用估計的等車時間，只去掉那天根本沒有車、或已經收班的，真正的時刻在 appPlanMeet 對
 */
function appPlanLink(array $x, array $pos, $other, $out, array $at, array $env)
{
    $a = appPlanGeo($x['station']['pos'], appStationBusMeters($x['station']['uid'], APP_PLAN_BUS_HERE));
    $b = appPlanGeo($pos, (int) APP_PLAN_BUS_HERE);
    $list = $env['bus'] ? appPlanTry('bus', $env, function () use ($env, $a, $b, $out, $at) {
        return $out ? $env['busPlan']($b, $a, !$at['timed']) : $env['busPlan']($a, $b, !$at['timed']);
    }) : [];
    $back = $at['by'] === 'arr';
    $near = $out !== $back;
    $far = appPlanDistance($other, $x['station']['pos']);
    $train = $near || !is_finite($far) ? 0 : (int) ($far / max(1, (int) APP_PLAN_TRAIN_MPM));
    $options = [];
    foreach ($list ?? [] as $j) {
        $hit = appPlanCatch($j, $at['minute'] + ($back ? -$train : $train), $back, !$near, $env);
        if ($hit !== null) {
            $options[] = ['j' => $j] + appPlanBusLink($hit[0], $near ? $hit[1] : $hit[0]['EstMinutes'] + (int) APP_PLAN_BUS_WAIT * ($hit[0]['Transfers'] + 1), $hit[2]);
        }
    }
    $options = appPlanKnown($options, $at);
    usort($options, function ($a, $b) {
        return $a['minutes'] <=> $b['minutes'];
    });
    return ($options ? ['minutes' => $options[0]['minutes'], 'bus' => $options[0]['bus']] : ['minutes' => appPlanMinutes($x['meters']), 'bus' => null])
        + ['station' => $x['station'], 'meters' => $x['meters'], 'options' => $options, 'need' => true];
}

/** 首末班車：沒有班次資料的公車不知道開到幾點，有別的公車接得到就不用它（$list 是接法，或有接法的車站） */
function appPlanKnown(array $list, array $at)
{
    $known = $at['timed'] ? [] : array_filter($list, function ($x) { return !empty($x['bus']['known']); });
    return $known ? array_values($known) : $list;
}

/** 公車方案 → 接法；$minutes：含等車共幾分鐘；$known：每一段都有班次資料；$times：對上火車時刻以後每一段的時刻（還沒對的是 null） */
function appPlanBusLink(array $j, $minutes, $known, $times = null)
{
    return ['minutes' => $minutes, 'bus' => ['routes' => array_column(appPlanRides($j), 'RouteName'), 'minutes' => $j['EstMinutes'], 'known' => $known, 'j' => $j, 'times' => $times]];
}

/**
 * 這個公車方案在 $t（$env['day'] 那天 0 時起的分鐘）以後、同一個營運日裡搭不搭得到；$back＝true 是要在 $t 以前到。$rough＝true：$t 只是粗估，多看一天。
 * 每一段都對時刻：上一段到了以後才能搭下一段。搭得到就回 [方案（主要的路線沒開、並列的有開時換成那一條）, 從 $t 起含等車共幾分鐘, 每一段都有班次資料, 每一段的時刻（appPlanLegTimes）]，搭不到回 null
 */
function appPlanCatch(array $j, $t, $back, $rough, array $env)
{
    $legs = $j['Legs'];
    $t0 = $t;
    $known = true;
    $rides = [];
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
                $new = [$k, $x, $back ? $dep[0] : $dep[0] + $min, $dep[1]];
                $hit = $hit === null || ($back ? $new[2] > $hit[2] : $new[2] < $hit[2]) ? $new : $hit;
                // 旅程查首末班（$env['best']）：並列的路線裡開得最早、最晚的那一條；其他時候用第一條搭得到的
                if (empty($env['best'])) {
                    break;
                }
            }
        }
        if ($hit === null) {
            return null;
        }
        $known = $known && $hit[3];
        if ($hit[0] > 0) {
            // 票價、里程是原本那條路線的，換了就不知道
            $legs[$i] = array_merge($l, ['Headsign' => null, 'Km' => null], $hit[1], ['Alternatives' => array_values(array_diff_key($l['Alternatives'], [$hit[0] - 1 => 0]))]);
            $j = array_merge($j, ['EstMinutes' => $j['EstMinutes'] + $hit[1]['EstMinutes'] - $l['EstMinutes'], 'Km' => null, 'Fare' => ['Total' => null, 'TotalVaries' => false, 'Segments' => []]]);
        }
        $t = $hit[2];
        $dep = $back ? $t : $t - ($hit[1]['EstMinutes'] ?? 0);
        $rides[$i] = [$dep, $dep + ($hit[1]['EstMinutes'] ?? 0)];
    }
    return [array_merge($j, ['Legs' => $legs]), abs($t - $t0), $known, appPlanLegTimes($legs, $rides)];
}

/** 每一段的 [起, 迄]（分，算法同 appPlanCatch 的 $t），順序同 $legs；$rides：搭乘段的時刻。走路接在上一班下車之後，一開始的走路排在上車之前 */
function appPlanLegTimes(array $legs, array $rides)
{
    $out = [];
    foreach ($legs as $i => $l) {
        if (isset($rides[$i])) {
            $out[$i] = $rides[$i];
            continue;
        }
        $min = $l['Minutes'] ?? 0;
        $out[$i] = $i > 0 ? [$out[$i - 1][1], $out[$i - 1][1] + $min] : (isset($rides[$i + 1]) ? [$rides[$i + 1][0] - $min, $rides[$i + 1][0]] : [0, $min]);
    }
    return $out;
}

/**
 * $t 以後最早幾分搭上這條公車（$back：要搭到 $t 以前開的車，最晚幾分要到站牌）：[分, 有沒有班次資料]。那個營運日已經沒有車回 null。
 * 推算得出發車時刻的照時刻（busruns.php：班表、班距、對向折返）；只知道首末班或沒有資料可以判斷的，多算 APP_PLAN_BUS_WAIT 分鐘等車
 */
function appPlanBusAt(array $ride, $t, $back, $rough, array $env)
{
    $wait = max(0, (int) APP_PLAN_BUS_WAIT);
    $best = null;
    $day = (int) floor(($t - APP_PLAN_FIRST) / 1440) * 1440 + APP_PLAN_FIRST;
    list($from, $to) = [$day - ($rough ? 1440 : 0), $day + 1440 + ($rough ? 1440 : 0)];
    // 前一天開到半夜的也要看
    for ($d = (int) floor($from / 1440) - 1, $end = (int) floor($to / 1440); $d <= $end; $d++) {
        $runs = appPlanTry('bus', $env, function () use ($env, $ride, $d) {
            return $env['busRuns']($ride, $env['day']->modify(($d < 0 ? '' : '+') . $d . ' days'));
        });
        if ($runs === null) {
            return [$back ? $t - $wait : $t + $wait, false];
        }
        foreach ($runs as $r) {
            list($a, $b) = [$r[0] + $d * 1440, $r[1] + $d * 1440];
            if ($back ? $t < $a : $t > $b) {
                continue;
            }
            // 固定時刻的班次 $a＝$b，不必另外等
            $x = $back ? max($a, min($b, $t - $wait)) : min($b, max($a, $t + $wait));
            if ($x >= $from && $x < $to && ($best === null || ($back ? $x > $best : $x < $best))) {
                $best = $x;
            }
        }
    }
    return $best === null ? null : [$best, true];
}

/**
 * 車站與地標之間，對上火車時刻以後真正搭得到的公車：[接法, 接不接得上]；最早到（$back：最晚出發）的那一種。
 * $t、$back 同 appPlanCatch；$until：最晚幾分要到（null＝不管）。都搭不到時當成沒有公車，只寫距離，時間用推估的（可以搭計程車）
 */
function appPlanMeet(array $link, $t, $back, $until, array $env)
{
    $best = null;
    foreach ($link['options'] as $o) {
        $hit = appPlanCatch($o['j'], $t, $back, false, $env);
        if ($hit !== null && ($until === null || $t + $hit[1] <= $until) && ($best === null || $hit[1] < $best[1])) {
            $best = $hit;
        }
    }
    if ($best !== null) {
        return [array_merge($link, appPlanBusLink($best[0], $best[1], $best[2], $best[3])), true];
    }
    return [$link['options'] ? array_merge($link, ['minutes' => appPlanMinutes($link['meters']), 'bus' => null]) : $link, empty($link['need'])];
}

/**
 * 不是車站的地方，在哪一站上車（$out＝true）或坐到哪一站：最多兩個（高鐵站、其他車站各一個，班次查了才知道哪個快）。
 * $env['nearby']（app_trip/trips 才有）：另外考慮哪些車站，這時鐵路車站最多留 $env['nearbyKeep'] 個。
 * 走得到的車站直接用；否則比「有沒有公車接得到、要多久」。最近的車站不一定最好：佛光山最近的六塊厝沒有公車，左營有直達的
 */
function appPlanAccess(array $end, $other, $out, array $at, array $q, array $env)
{
    $pos = $end['pos'];
    $said = $end['station'];
    if ($said !== null && !isset($env['open'][$said['uid']])) {
        // 不搭高鐵時不用高鐵站，換成同一處的車站（高鐵左營 → 新左營）
        $near = $said['pos'] === null ? null : appPlanNearest($env['open'], $said['pos']);
        $said = $near !== null && $near['meters'] <= APP_PLAN_SAME_PLACE ? $near['station'] : null;
    }
    $best = appPlanSaidOrNearest($said, $pos, $env);
    if ($best === null) {
        return [];
    }
    $place = function (array $x) use ($end) {
        return $x + ['place' => $x['meters'] > APP_PLAN_SAME_SPOT ? $end['place'] : ''];
    };
    if ($best['meters'] <= APP_PLAN_WALK_MAX) {
        return array_map(function ($x) use ($place) {
            return $place($x + ['minutes' => appPlanMinutes($x['meters']), 'bus' => null, 'options' => []]);
        }, array_merge([$best], isset($env['nearby']) ? $env['nearby']($end, $best, $out, $at, $env) : []));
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
                        $said !== null ? [['station' => $said, 'meters' => appPlanDistance($pos, $said['pos'])]] : [], array_slice($thsr, 0, APP_PLAN_THSR),
                        isset($env['nearby']) ? $env['nearby']($end, $best, $out, $at, $env) : []);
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
    $pick = [[], []];
    foreach (appPlanKnown($pool, $at) as $x) {
        $pick[$x['station']['system'] === 'THSR' ? 1 : 0][] = $x;
    }
    foreach ($pick as &$list) {
        usort($list, function ($a, $b) { return $a['minutes'] <=> $b['minutes']; });
    }
    unset($list);
    list($rail, $fast) = [$pick[0][0] ?? null, $pick[1][0] ?? null];
    $more = array_slice($pick[0], 1, max(0, ($env['nearbyKeep'] ?? 1) - 1));
    if ($q['only'] === 'hsr' && $fast !== null) {
        list($rail, $more) = [null, []];
    } elseif ($rail !== null && $fast !== null && appPlanDistance($rail['station']['pos'], $fast['station']['pos']) <= APP_PLAN_SAME_PLACE) {
        $fast = null;
    }
    return array_map($place, array_values(array_filter(array_merge([$rail, $fast], $more))));
}

/** 上車站、下車站的輸出。接駁公車對過火車時刻的，帶出整個方案（Journey，內容和 public_bus_od/plan 的方案一樣）與每一段的時刻（Times，見 appPlanTimesOut） */
function appPlanAccessOut(array $x)
{
    $bus = $x['bus'];
    return ['Station' => $x['station']['out'], 'Meters' => (int) round($x['meters']), 'Minutes' => $x['minutes'], 'Place' => $x['place'], 'Access' => appPlanAccessKind($x),
            'Bus' => $bus === null ? null : ['Routes' => $bus['routes'], 'Minutes' => $bus['minutes']] + ($bus['times'] === null ? [] : ['Journey' => $bus['j'], 'Times' => appPlanTimesOut($bus['times'])])];
}

/** 起點到車站、車站到終點怎麼走：''（就是那個車站）、bus、walk、ride（走不到又沒有公車，只知道距離） */
function appPlanAccessKind(array $x)
{
    return !$x['meters'] ? '' : ($x['bus'] !== null ? 'bus' : ($x['meters'] <= APP_PLAN_WALK_MAX ? 'walk' : 'ride'));
}

/** 公車方案每一段（順序同 Journey.Legs）的時刻：從 At.Day 那天 0 時起算的分鐘，都是推估的 */
function appPlanTimesOut(array $times)
{
    return array_map(function ($t) {
        return ['DepartureMinute' => $t[0], 'ArrivalMinute' => $t[1]];
    }, $times);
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

/** 去車站要幾分鐘、搭幾班公車（起點是地標、走不到車站時）；走路過去的已經算在查詢時刻裡 */
function appPlanLead(array $start)
{
    return [$start['bus'] !== null || !empty($start['need']) ? $start['minutes'] : 0, count($start['bus']['routes'] ?? [])];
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

/**
 * $runs：[[上車站, 下車站], …]，每一組查一次 → [['run' => 第幾組, 'shift' => 查詢時刻挪了幾分, 'miss' => [起點接不上, 終點接不上], 'x' => [班次, 上車站, 下車站, 跨不跨日, 開車時刻]], …]。
 * $at 有 end 時是查一段時間（$at['minute']～$at['end']，以出發為準看整趟出發、以抵達為準看整趟抵達）：時段裡的每一班都列，接駁一律找最靠近火車的那一班
 */
function appPlanSearch(array $runs, array $at, array $q, array $env)
{
    $back = $at['by'] === 'arr';
    $window = isset($at['end']);
    $found = [];
    foreach ($runs as $i => $run) {
        list($start, $goal) = $run;
        // 最多轉乘次數：接駁公車也算
        $least = function ($link) { return $link['options'] ? min(array_map(function ($o) { return count($o['bus']['routes']); }, $link['options'])) : 0; };
        $max = $q['max_transfers'] === null ? null : $q['max_transfers'] - $least($start) - $least($goal);
        if ($max !== null && $max < 0) {
            continue;
        }
        $shift = appPlanShift($at, $start, $goal);
        $v = appPlanValues($at, $start['station']['uid'], $goal, $shift, $q['extra']);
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
        $asked = $at['minute'] + $shift;
        foreach ($list as $j) {
            if (!appPlanRides($j)) {
                continue;
            }
            $wait = $back ? $v['minute'] - $j['ArrivalMinute'] : $j['DepartureMinute'] - $v['minute'];
            $wait = ($wait % 1440 + 1440) % 1440;
            $ride = $j['ArrivalMinute'] - $j['DepartureMinute'];
            $dep = $back ? $asked - $wait - $ride : $asked + $wait;
            // 從地標出發：說了幾點出發，就搭那時候以後最早的公車，而且要在火車開車前到；否則從火車時刻往前找最晚的一班
            $go = $at['timed'] && !$back && !$window ? appPlanMeet($start, $at['minute'], false, $dep, $env) : appPlanMeet($start, $dep, true, null, $env);
            $end = appPlanMeet($goal, $dep + $ride, false, $at['timed'] && $back ? $at['minute'] : null, $env);
            $x = [$j, $go[0], $end[0]];
            // 前後接不起來的不列：到車站時火車已經開了，或下車後趕不上說好的時刻
            if ($at['timed'] && ($back ? $dep + $ride + $x[2]['minutes'] > $at['minute'] : $at['minute'] + $x[1]['minutes'] > $dep)) {
                continue;
            }
            if ($window && ($back ? $dep + $ride + $x[2]['minutes'] < $at['end'] : $dep - $x[1]['minutes'] > $at['end'])) {
                continue;
            }
            if ($q['max_transfers'] !== null && appPlanChanges($j) + appPlanLead($x[1])[1] + count($x[2]['bus']['routes'] ?? []) > $q['max_transfers']) {
                continue;
            }
            $x[] = appPlanCrossDay($at, $dep - $x[1]['minutes'], $dep + $ride + $x[2]['minutes']);
            $x[] = $dep;
            $found[] = ['run' => $i, 'shift' => $shift, 'miss' => [!$go[1], !$end[1]], 'x' => $x];
        }
    }
    return $found;
}

/** 最好的方案有幾頭接不上（0＝兩頭都接得上）；一個方案都沒有回 null */
function appPlanMiss(array $found)
{
    return $found ? min(array_map(function ($x) { return array_sum($x['miss']); }, $found)) : null;
}

/**
 * 地標最近的車站都接不上時，另外試的車站：[上車站, 下車站]（沒有另外試的那一頭照原來的），兩頭都沒有可試的回 null。
 * 從地標附近的公車直接開得到（終點是開得過來）的車站裡挑，火車班次多的先；離另一端比地標還遠的，沒有別的可試才用。兩頭合計最多 APP_PLAN_MORE_STATIONS 個。
 * 剩下的時間不到上限的 APP_PLAN_MORE_PERCENT% 就不試。$ends、$links：[起點, 終點] 兩頭的端點、已經試過的車站
 */
function appPlanMore(array $ends, array $links, array $found, array $at, array $q, array $env)
{
    $left = $env['until'] === null ? INF : $env['until'] - microtime(true);
    if (!$env['bus'] || (int) APP_PLAN_MORE_STATIONS < 1 || $left < (int) APP_PLAN_SECONDS * (int) APP_PLAN_MORE_PERCENT / 100) {
        return null;
    }
    $need = array_keys(array_filter($links, function ($l) { return !empty($l[0]['need']); }));
    // 有一頭本來就接得上時，只換接不上的那一頭
    $bad = array_values(array_filter($need, function ($i) use ($found) {
        return !$found || min(array_map(function ($x) use ($i) { return (int) $x['miss'][$i]; }, $found)) > 0;
    })) ?: $need;
    $out = [];
    foreach ($bad as $i) {
        $max = intdiv((int) APP_PLAN_MORE_STATIONS, count($bad)) + ($i === $bad[0] ? (int) APP_PLAN_MORE_STATIONS % count($bad) : 0);
        $out[$i] = appPlanMoreStations($ends[$i], $links[$i], $ends[1 - $i], $i === 0, $max, $at, $q, $env);
    }
    $out = array_filter($out);
    if (!$out) {
        return null;
    }
    $out += $links;
    return [$out[0] ?: null, $out[1]];
}

/** 地標附近的公車直接開得到（$out＝false：開得過來）的範圍 → 一個車站附近有沒有這樣的站牌 */
function appPlanReached(array $pos, $out, array $env)
{
    $reach = appPlanTry('bus', $env, function () use ($env, $pos, $out) {
        return $env['busReach'](appPlanGeo($pos, (int) APP_PLAN_BUS_HERE), $out);
    }) ?? [];
    $cells = [];
    foreach ($reach as $p) {
        $cells[floor($p[0] * 100) . ',' . floor($p[1] * 100)][] = $p;
    }
    return function (array $station) use ($cells) {
        $pos = $station['pos'];
        $max = appStationBusMeters($station['uid'], APP_PLAN_BUS_HERE);
        for ($y = -1; $y <= 1; $y++) {
            for ($x = -1; $x <= 1; $x++) {
                foreach ($cells[(floor($pos[0] * 100) + $y) . ',' . (floor($pos[1] * 100) + $x)] ?? [] as $p) {
                    if (appPlanDistance($pos, $p) <= $max) {
                        return true;
                    }
                }
            }
        }
        return false;
    };
}

/** 一頭要多試的車站（appPlanMore），都是有公車接得到的 */
function appPlanMoreStations(array $end, array $links, array $other, $out, $max, array $at, array $q, array $env)
{
    $near = appPlanReached($end['pos'], $out, $env);
    $had = array_column(array_column($links, 'station'), 'pos');
    $all = appPlanDistance($end['pos'], $other['pos']);
    $list = [];
    foreach ($env['open'] as $s) {
        $m = appPlanDistance($end['pos'], $s['pos']);
        $rest = appPlanDistance($other['pos'], $s['pos']);
        // 離另一端比離地標近的不用：那不是去搭火車，是搭公車過去
        if (($q['only'] === 'hsr' && $s['system'] !== 'THSR') || $s['uid'] === ($other['station']['uid'] ?? null) || $m >= $rest
            || min(array_map(function ($p) use ($s) { return appPlanDistance($p, $s['pos']); }, $had)) <= APP_PLAN_SAME_PLACE || !$near($s)) {
            continue;
        }
        $list[] = ['station' => $s, 'meters' => $m, 'back' => $rest >= $all];
    }
    // 離另一端比地標還遠的是往反方向走，有別的可試就不用；沒有才試（阿里山去臺北要先到嘉義）
    $list = array_values(array_filter($list, function ($x) { return !$x['back']; })) ?: $list;
    if (!$list) {
        return [];
    }
    $trains = appPlanTry('rail', $env, function () use ($env, $at, $list) {
        return $env['trains']($at['week'], array_column(array_column($list, 'station'), 'uid'));
    }) ?? [];
    usort($list, function ($a, $b) use ($trains) {
        return [$trains[$b['station']['uid']] ?? 0, $a['meters']] <=> [$trains[$a['station']['uid']] ?? 0, $b['meters']];
    });
    $new = [];
    foreach ($list as $x) {
        if (count($new) >= $max) {
            break;
        }
        // 同一處的車站（高鐵台中、新烏日）只試一個
        if ($new && min(array_map(function ($n) use ($x) { return appPlanDistance($n['station']['pos'], $x['station']['pos']); }, $new)) <= APP_PLAN_SAME_PLACE) {
            continue;
        }
        $new[] = $x;
    }
    $new = array_map(function ($x) use ($end, $other, $out, $at, $env) {
        return appPlanLink($x, $end['pos'], $other['pos'], $out, $at, $env) + ['place' => $end['place']];
    }, $new);
    return array_values(array_filter($new, function ($x) {
        return $x['bus'] !== null;
    }));
}

/** 查到的班次（appPlanSearch）→ 排好序的卡片；$guess：有一端的車站是呼叫端推測的 */
function appPlanRail(array $found, array $from, array $at, array $q, $guess, array $env)
{
    // 有接得上的方案時，接不上的不列；都接不上才列只寫距離的。起點、終點一樣算
    $miss = appPlanMiss($found);
    $lists = [];
    $shifts = [];
    foreach ($found as $x) {
        if (array_sum($x['miss']) === $miss) {
            $lists[$x['run']][] = $x['x'];
            $shifts[$x['run']] = $x['shift'];
        }
    }
    $cards = [];
    foreach ($lists as $i => $list) {
        // 查一段時間時每一班都要，不是每種搭法挑一班
        $window = isset($at['end']);
        foreach ($window ? $list : appPlanPick($list, $at['by'], $q['prefer']) as $x) {
            $cards += [$x[2]['station']['uid'] . '|' . appPlanWay($x[0]) . ($window ? '|' . $x[4] : '') => appPlanRailCard($x[0], $x[1], $x[2], $from, $at, $q, $shifts[$i], $guess, $env) + ['CrossDay' => $x[3]] + appPlanSpan($x)];
        }
    }
    $cards = array_values($cards);
    $score = function ($c) use ($at) {
        // 查一段時間：晚一點出發的不算輸，比的是同時出發、同時到。走不到又沒有公車的車站（只知道距離）贏不了走得到的
        if (isset($at['end'])) {
            return [-$c['DepartureMinute'], $c['ArrivalMinute'], appPlanFare($c['Journey']), appPlanChanges($c['Journey']),
                    count(array_keys([$c['Start']['Access'], $c['Goal']['Access']], 'ride', true))];
        }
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
    }, appPlanTags(array_slice($keep, 0, $q['limit'] ?? APP_PLAN_RAIL_CARDS)));
}

/**
 * 這個方案有哪些地方不確定（空陣列＝都照時刻表）：train 有推估的班次時刻、bus 有公車而且沒有班次資料（沒有班表、班距、首末班）、
 * busEstimate 公車照班次資料推估、distance 車站離要去的地方走不到又沒有公車（只知道距離）、place 車站是呼叫端推測的
 */
function appPlanUncertain(array $j, array $links, $guess)
{
    $why = [];
    foreach (appPlanRides($j) as $l) {
        if (($l['DepartureSource'] ?? '') !== 'timetable' || ($l['ArrivalSource'] ?? '') !== 'timetable') {
            $why['train'] = 1;
        }
    }
    foreach ($links as $x) {
        if ($x['bus'] !== null) {
            $why[$x['bus']['known'] ? 'busEstimate' : 'bus'] = 1;
        } elseif ($x['meters'] > APP_PLAN_WALK_MAX) {
            $why['distance'] = 1;
        }
    }
    return array_keys($why + ($guess ? ['place' => 1] : []));
}

/** 整趟（含前後的接駁）從幾分到幾分、火車幾分開（RailMinute）：從 At.Day 那天 0 時起算的分鐘 */
function appPlanSpan(array $x)
{
    list($j, $start, $goal, , $dep) = $x;
    $arr = $dep + $j['ArrivalMinute'] - $j['DepartureMinute'];
    $a = $start['bus'] !== null ? $start['bus']['times'][0][0] : $dep - $start['minutes'];
    return ['DepartureMinute' => $a, 'ArrivalMinute' => $arr + $goal['minutes'], 'RailMinute' => $dep];
}

/** 一張鐵路卡片；$shift：查這組起訖時挪了幾分鐘（卡片帶去查詢頁的條件要和這次查的一樣，不能用這班火車自己接的公車算） */
function appPlanRailCard(array $j, array $start, array $goal, array $from, array $at, array $q, $shift, $guess, array $env)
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
    $v = appPlanValues($at, $board['uid'], $goal, $shift + ($at['timed'] && $at['by'] !== 'arr' ? $lead : 0), $q['extra']);
    $minute = $v['minute'];
    unset($v['minute']);
    return ['Kind' => 'rail', 'Station' => $board['out'], 'Meters' => (int) round($meters), 'Access' => appPlanAccessKind($start), 'Start' => appPlanAccessOut($start), 'Goal' => appPlanAccessOut($goal),
            'Query' => $v + ['time' => appHM($minute)], 'Timed' => $at['timed'], 'Journey' => $j, 'Tags' => [], 'Uncertain' => appPlanUncertain($j, [$start, $goal], $guess),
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

/** 車站附近多少公尺內的站牌都算：transfer_settings.json 的 BusStops 有這一站就照它（主要車站找得遠一點），沒有就用 $default */
function appStationBusMeters($uid, $default)
{
    static $of = null;
    if ($of === null) {
        $groups = array_column(transferLoadGroups()['TransferGroups'] ?? [], 'Stations', 'TransferGroupID');
        $of = [];
        foreach (transferSettings('BusStops.Stations') as $x) {
            $uids = isset($x['TransferGroupID']) ? array_column($groups[$x['TransferGroupID']] ?? [], 'StationUID') : $x['StationUIDs'];
            foreach ($uids as $u) {
                $of[$u] = max($of[$u] ?? 0, (int) $x['Meters']);
            }
        }
    }
    return $of[$uid] ?? (int) $default;
}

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
    $range = function (array $end) {
        return ($end['station'] ?? null) ? appStationBusMeters($end['station']['uid'], APP_PLAN_BUS_HERE) : (int) APP_PLAN_BUS_HERE;
    };
    $here = $near['Distance'] <= $range($from);
    $a = $here ? appPlanGeo($from['pos'], $range($from)) : appPlanGeo([$near['Position']['Lat'], $near['Position']['Lon']], APP_PLAN_BUS_STOP);
    $b = appPlanGeo($to['pos'], $range($to));
    if ($a === $b) {
        return [$near, []];
    }
    $list = appPlanTry('bus', $env, function () use ($env, $a, $b, $at) {
        return $env['busPlan']($a, $b, !$at['timed']);
    }) ?? [];
    $list = array_values(array_filter(array_map(function ($j) use ($at, $env) {
        $hit = appPlanCatch($j, $at['minute'], $at['by'] === 'arr', false, $env);
        if ($hit === null) {
            return null;
        }
        // 首末班的時刻是整天的範圍，不是出發時刻：只看車程那一段
        $far = $at['minute'] + ($at['by'] === 'arr' ? -1 : 1) * $hit[1];
        $near = $at['timed'] ? $at['minute'] : $far + ($at['by'] === 'arr' ? 1 : -1) * $hit[0]['EstMinutes'];
        return ['_known' => $hit[2], '_cross' => appPlanCrossDay($at, $near, $far), '_times' => $hit[3]] + $hit[0];
    }, $list)));
    if ($q['max_transfers'] !== null) {
        $list = array_values(array_filter($list, function ($j) use ($q) {
            return $j['Transfers'] <= $q['max_transfers'];
        }));
    }
    // 直達優先，其次才是轉乘；不是整天都開的排後面。用戶說要最便宜、最快時先照那個排
    usort($list, function ($x, $y) use ($q, $at) {
        $rank = function ($j) use ($q, $at) {
            if (!$at['timed']) {
                // 首末班車比的是時刻（首班誰先到、末班誰最晚出發），說了別的偏好才先照偏好；沒有班次資料的時刻是假設的，排後面
                $time = $at['by'] === 'arr' ? -$j['_times'][0][0] : end($j['_times'])[1];
                $want = ['cheapest' => appPlanFare($j), 'transfers' => $j['Transfers'], 'shortest' => $j['EstMinutes']][$q['prefer']] ?? 0;
                return [$j['_known'] ? 0 : 1, $want, $time, $j['Transfers'], $j['EstMinutes']];
            }
            $want = $q['prefer'] === 'cheapest' ? appPlanFare($j) : (in_array($q['prefer'], ['fastest', 'shortest'], true) ? $j['EstMinutes'] : 0);
            return [$j['Limited'] ? 1 : 0, $want, $j['Transfers'], $j['EstMinutes']];
        };
        return $rank($x) <=> $rank($y);
    });
    $query = ['from_lat' => $a[0], 'from_lon' => $a[1], 'from_r' => $a[2], 'to_lat' => $b[0], 'to_lon' => $b[1], 'to_r' => $b[2]];
    return [$near, array_map(function ($j) use ($near, $here, $query) {
        $why = $j['_known'] ? 'busEstimate' : 'bus';
        $cross = $j['_cross'];
        $times = $j['_times'];
        unset($j['_known'], $j['_cross'], $j['_times']);
        return ['Kind' => 'bus', 'Stop' => $near, 'Meters' => (int) $near['Distance'], 'Here' => $here, 'Query' => $query, 'Journey' => $j, 'Tags' => [], 'Uncertain' => [$why], 'CrossDay' => $cross,
                'Times' => appPlanTimesOut($times), 'DepartureMinute' => $times[0][0], 'ArrivalMinute' => end($times)[1]];
    }, array_slice($list, 0, APP_PLAN_BUS_CARDS))];
}
