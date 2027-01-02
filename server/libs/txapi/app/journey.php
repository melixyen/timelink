<?php
/**
 * 組合：核心 A（路由）＋核心 B（點對點時刻表）＋串接。
 *
 *   /txapi/app_trip/routes        起訖站間轉乘路由（只用核心 A，不看時刻）
 *   /txapi/app_trip/route_trains  帶入路由，取時段內所有列車組合（每段核心 B → 串接）
 *   /txapi/app_trip/journeys      起訖站間各種轉乘列車組合（核心 A → 每段核心 B → 串接 → 分類排序）
 *
 * 串接（參考 railtime 的 bestStart／bestEnd）：每一班接下一段「到站＋轉乘分鐘」後最早到的那班；
 * 同一班車繼續坐（路線交會站直通、接力站沒換車）不算轉乘、不加分鐘；同一個銜接只留最晚出發的（互不支配）。
 * 列車層排除（extra、車種等級）在核心 B 取時刻時就做，串接才不會漏掉慢車的組合。
 */

// APP_JOURNEY_ROUTES（journeys 最多串接幾條路由）與各 limit 的預設、上限：設定項目（libs/config.json）
const APP_SERVICE_DAY_START = 240;      // 營運日 04:00～27:59（first、last 用）
const APP_SERVICE_DAY_END = 1679;

/** 算過的搭乘段（appLegTrains）：長途查詢會累積到幾十 MB，記憶體不夠時由 appMemoryTrim 放掉 */
function &appLegTrainsMemo()
{
    static $cache = [];
    return $cache;
}

/** 一個搭乘段在這一天的班次（核心 B），依發車排序，附「從第 i 班起最早到達」的索引與車輛索引 */
function appLegTrains(array &$d, array $leg, $extra)
{
    $cache = &appLegTrainsMemo();
    $k = $d['mask'] . '|' . $leg['From'] . '|' . $leg['To'] . '|' . $leg['LineUID'] . '|' . $leg['Class'] . '|' . $extra;
    if (isset($cache[$k])) {
        return $cache[$k];
    }
    $sys = $leg['System'] ?? substr($leg['LineUID'], 0, strpos($leg['LineUID'], '-'));
    $r = appCoreDirect($d, $leg['From'], $leg['To'], ['extra' => $extra, 'class' => $leg['Class'],
                       'line' => in_array($sys, FINDER_TRAIN_SYSTEMS, true) ? null : $leg['LineUID'], 'sort' => 'depart']);
    $list = $r['rows'];
    // 串接要依發車排序（核心 B 會把環狀線繞遠方向排在後面）
    usort($list, function ($a, $b) { return [$a[0], $a[1]] <=> [$b[0], $b[1]]; });
    $min = [];
    $best = null;
    for ($i = count($list) - 1; $i >= 0; $i--) {
        if ($best === null || $list[$i][1] <= $list[$best][1]) {
            $best = $i;
        }
        $min[$i] = $best;
    }
    $byVid = [];
    foreach ($list as $i => $x) {
        $byVid[$x[3]][] = $i;
    }
    // 反向搜尋用：依到達排序的索引、到達時刻，與「到達不晚於第 k 班者中最晚發車」的索引
    $byArr = array_keys($list);
    usort($byArr, function ($a, $b) use ($list) { return [$list[$a][1], $list[$a][0]] <=> [$list[$b][1], $list[$b][0]]; });
    $arrs = [];
    $late = [];
    $best = null;
    foreach ($byArr as $k2 => $i) {
        $arrs[$k2] = $list[$i][1];
        if ($best === null || $list[$i][0] >= $list[$best][0]) {
            $best = $i;
        }
        $late[$k2] = $best;
    }
    return $cache[$k] = ['list' => $list, 'min' => $min, 'vid' => $byVid, 'arrs' => $arrs, 'late' => $late];
}

/** 到達 ≤ t 的班次中最晚發車的那班；沒有回 null */
function appLatestBy(array $L, $t)
{
    $lo = 0;
    $hi = count($L['arrs']);
    while ($lo < $hi) {
        $mid = ($lo + $hi) >> 1;
        if ($L['arrs'][$mid] <= $t) {
            $lo = $mid + 1;
        } else {
            $hi = $mid;
        }
    }
    return $lo > 0 ? $L['list'][$L['late'][$lo - 1]] : null;
}

/** 第一個發車 ≥ t 的索引 */
function appFirstAt(array $list, $t)
{
    $lo = 0;
    $hi = count($list);
    while ($lo < $hi) {
        $mid = ($lo + $hi) >> 1;
        if ($list[$mid][0] < $t) {
            $lo = $mid + 1;
        } else {
            $hi = $mid;
        }
    }
    return $lo;
}

/** 同站換車的分鐘（轉乘群組的 TrainChange；沒有用系統預設） */
function appChangeMinutes(array $m, $station)
{
    if (isset($m['change'][$station])) {
        return (int) $m['change'][$station]['Minutes'];
    }
    // 沒有同站換車資料時用 transfer_seed.json 的 TrainChangeDefault（臺鐵、高鐵各自的，其他系統用 metro）；缺了報錯，不在程式寫預設值
    $sys = substr($station, 0, strpos($station, '-'));
    $def = appConfigRequire(transferSeedSettings()['TrainChangeDefault'] ?? [], ['TRA', 'THSR', 'metro'], 'transfer_seed.json 的 Settings.TrainChangeDefault');
    return (int) ($def[$sys] ?? $def['metro']);
}

/**
 * 串接一條路由：第一段在出發時段內的每一班都試一次，之後每段接「最早到」的那班（同一班車繼續坐優先）。
 * 回傳互不支配的旅程：['dep', 'arr', 'rides' => [[段落索引, 班次列], ...]]（秒）。$modes 見 appChainPareto
 */
function appChainRoute(array &$d, array $legs, $extra, $startMin, $endMin, array $modes = null)
{
    $m = $d['m'];
    $lists = [];
    foreach ($legs as $i => $leg) {
        if ($leg['Type'] === 'ride') {
            $lists[$i] = appLegTrains($d, $leg, $extra);
            if (!$lists[$i]['list']) {
                return [];
            }
        }
    }
    $firstRide = null;
    $pre = 0;
    foreach ($legs as $i => $leg) {
        if ($leg['Type'] === 'ride') {
            $firstRide = $i;
            break;
        }
        $pre += (int) round($leg['Minutes'] * 60);
    }
    if ($firstRide === null) {
        return [];
    }
    $chains = [];
    foreach ($lists[$firstRide]['list'] as $row) {
        $dep = $row[0] - $pre;
        if ($dep < $startMin * 60 || $dep > $endMin * 60 + 59) {
            continue;
        }
        $t = $row[1];
        $rides = [[$firstRide, $row]];
        $prevVid = $row[3];
        $prevRide = true;
        $ok = true;
        for ($i = $firstRide + 1, $n = count($legs); $i < $n; $i++) {
            $leg = $legs[$i];
            if ($leg['Type'] === 'walk') {
                $t += (int) round($leg['Minutes'] * 60);
                $prevVid = null;
                $prevRide = false;
                continue;
            }
            $L = $lists[$i];
            $ready = $t + ($prevRide ? appChangeMinutes($m, $leg['From']) * 60 : 0);
            $x = appFirstAt($L['list'], $ready);
            $cand = $x < count($L['list']) ? $L['list'][$L['min'][$x]] : null;
            // 同一班車繼續坐：發車不早於到站即可，不必加換車分鐘
            if ($prevVid !== null && isset($L['vid'][$prevVid])) {
                foreach ($L['vid'][$prevVid] as $vi) {
                    $same = $L['list'][$vi];
                    if ($same[0] >= $t && ($cand === null || $same[1] <= $cand[1])) {
                        $cand = $same;
                        break;
                    }
                }
            }
            if ($cand === null) {
                $ok = false;
                break;
            }
            $rides[] = [$i, $cand];
            $t = $cand[1];
            $prevVid = $cand[3];
            $prevRide = true;
        }
        if (!$ok) {
            continue;
        }
        $chains[] = appChainMergeTra($legs, $lists, ['dep' => $dep, 'arr' => $t, 'rides' => $rides], $pre, $startMin * 60, $endMin * 60 + 59);   // 終點步行已在迴圈裡加上
    }
    return appChainPareto($chains, $legs, $modes);
}

/**
 * 臺鐵換車回測（使用者規則 2026-11）：串接時每段接「最早到下一個接力站」的車，可能在接力站多換幾次車，最後還是接上同一班車
 * （中原→高鐵台南：板橋搭 1141 到新竹、換 2523 到彰化、再換 2173 到嘉義；其實 2173 也停板橋、而且比 1141 晚開）。
 * 每一段臺鐵（不論對號或區間車）往回看：這段的車也停在前面連續臺鐵段的上車站、而且在那一站的發車不早於原本那段的發車，
 * 就改成在那一站直接上這班車（前面那幾段都換成這班車的班次，同一班車連續的段在輸出時合成一段），到達不變、轉乘變少；
 * 能往回多遠就多遠。前面那段是旅程的第一段時，出發時刻跟著變（要在 $startSec～$endSec 內才改）。
 * $lists：appLegTrains 的結果（段落索引 => ...，vid＝車輛代碼 => 班次索引）；$pre：第一段之前的步行秒數
 */
function appChainMergeTra(array $legs, array $lists, array $chain, $pre, $startSec, $endSec)
{
    $rides = $chain['rides'];
    $n = count($rides);
    $isTra = function ($k) use ($legs, $rides) {
        $l = $legs[$rides[$k][0]];
        return ($l['System'] ?? strtok($l['LineUID'], '-')) === 'TRA';
    };
    for ($k = $n - 1; $k > 0; $k--) {
        if (!$isTra($k)) {
            continue;
        }
        $vid = $rides[$k][1][3];
        $best = null;   // 能往回到第幾段（rides 的索引）與換上的班次列
        $repl = [];
        for ($j = $k - 1; $j >= 0; $j--) {
            // 只看連續的臺鐵段（中間沒有步行、沒有換別的系統）
            if (!$isTra($j) || $rides[$j + 1][0] !== $rides[$j][0] + 1) {
                break;
            }
            $L = $lists[$rides[$j][0]];
            $row = null;
            foreach ($L['vid'][$vid] ?? [] as $vi) {
                $row = $L['list'][$vi];
            }
            if ($row === null) {
                break;   // 這班車沒有停這一段的起訖站
            }
            $repl[$j] = $row;
            if ($rides[$j][1][3] !== $vid && $row[0] >= $rides[$j][1][0]) {
                $best = $j;   // 在這一站等這班車就好（不早於原本的發車）
            }
        }
        if ($best === null) {
            continue;
        }
        if ($best === 0) {
            $dep = $repl[0][0] - $pre;
            if ($dep < $startSec || $dep > $endSec) {
                continue;
            }
            $chain['dep'] = $dep;
        }
        for ($j = $best; $j < $k; $j++) {
            $rides[$j][1] = $repl[$j];
        }
        $k = $best;   // 已經合併到這裡，再往前接著看
    }
    $chain['rides'] = $rides;
    return $chain;
}

/**
 * 反向串接（抵達時刻模式、末班）：最後一段在抵達時段內的每一班都試一次，往前每段接「趕得上下一段的最晚發車」那班
 * （同一班車繼續坐優先）。回傳格式與 appChainRoute 相同。$modes 見 appChainPareto
 */
function appChainRouteBack(array &$d, array $legs, $extra, $startMin, $endMin, array $modes = null)
{
    $m = $d['m'];
    $lists = [];
    foreach ($legs as $i => $leg) {
        if ($leg['Type'] === 'ride') {
            $lists[$i] = appLegTrains($d, $leg, $extra);
            if (!$lists[$i]['list']) {
                return [];
            }
        }
    }
    $lastRide = null;
    $post = 0;
    for ($i = count($legs) - 1; $i >= 0; $i--) {
        if ($legs[$i]['Type'] === 'ride') {
            $lastRide = $i;
            break;
        }
        $post += (int) round($legs[$i]['Minutes'] * 60);
    }
    if ($lastRide === null) {
        return [];
    }
    $chains = [];
    foreach ($lists[$lastRide]['list'] as $row) {
        $arr = $row[1] + $post;
        if ($arr < $startMin * 60 || $arr > $endMin * 60 + 59) {
            continue;
        }
        $t = $row[0];
        $rides = [[$lastRide, $row]];
        $nextVid = $row[3];
        $nextRide = true;
        $ok = true;
        for ($i = $lastRide - 1; $i >= 0; $i--) {
            $leg = $legs[$i];
            if ($leg['Type'] === 'walk') {
                $t -= (int) round($leg['Minutes'] * 60);
                $nextVid = null;
                $nextRide = false;
                continue;
            }
            $L = $lists[$i];
            $cand = appLatestBy($L, $t - ($nextRide ? appChangeMinutes($m, $legs[$i + 1]['From']) * 60 : 0));
            // 同一班車繼續坐：到站不晚於下一段發車即可，不必加換車分鐘
            if ($nextVid !== null && isset($L['vid'][$nextVid])) {
                foreach (array_reverse($L['vid'][$nextVid]) as $vi) {
                    $same = $L['list'][$vi];
                    if ($same[1] <= $t && ($cand === null || $same[0] >= $cand[0])) {
                        $cand = $same;
                        break;
                    }
                }
            }
            if ($cand === null) {
                $ok = false;
                break;
            }
            $rides[] = [$i, $cand];
            $t = $cand[0];
            $nextVid = $cand[3];
            $nextRide = true;
        }
        if (!$ok) {
            continue;
        }
        $chains[] = ['dep' => $t, 'arr' => $arr, 'rides' => array_reverse($rides)];   // 起站步行已在迴圈裡扣掉
    }
    return appChainPareto($chains, $legs, $modes);
}

/**
 * 互不支配：較晚出發、不晚到達的淘汰較早出發的；依出發排序。
 * $modes（排除位元的清單，使用者規則 2026-11）：依條件分開篩選——每個條件只在「這個條件下可以搭」的組合（appClassAllowed：臺鐵對號、高鐵）裡
 * 做互不支配，任一條件下沒被淘汰的都留下。旅客模式要一次回給各條件的最佳班次：全搭時被「區間車＋對號、同時到、晚出發」淘汰的
 * 全程區間車組合（九張犁 08:04 搭 3167 次到橋頭），在只搭區間車時就是最好的，不能在串接這一步丟掉。null＝只用一個條件（全部組合一起比）
 */
function appChainPareto(array $chains, array $legs = [], array $modes = null)
{
    if ($modes !== null && count($modes) > 1 && count($chains) > 1) {
        $allowed = [];
        foreach ($chains as $i => $c) {
            foreach ($modes as $mx) {
                $ok = true;
                foreach ($c['rides'] as list($li, $row)) {
                    $sys = $legs[$li]['System'] ?? strtok($legs[$li]['LineUID'], '-');
                    if (!appClassAllowed($mx, $sys, $row[4] ?? APP_CLASS_LOCAL)) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $allowed[$mx][$i] = $c;
                }
            }
        }
        $keep = [];
        foreach ($allowed as $sub) {
            foreach (appChainPareto($sub) as $c) {
                $keep[$c['dep'] . '|' . $c['arr'] . '|' . json_encode(array_column($c['rides'], 1))] = $c;
            }
        }
        $keep = array_values($keep);
        usort($keep, function ($a, $b) { return $a['dep'] <=> $b['dep']; });
        return $keep;
    }
    // 同出發、同抵達時，換車少（不同車輛少）的優先
    $veh = function ($c) { return count(array_unique(array_map(function ($r) { return $r[1][3]; }, $c['rides']))); };
    usort($chains, function ($a, $b) use ($veh) { return [$b['dep'], $a['arr'], $veh($a)] <=> [$a['dep'], $b['arr'], $veh($b)]; });
    $keep = [];
    $bestArr = PHP_INT_MAX;
    foreach ($chains as $c) {
        if ($c['arr'] < $bestArr) {
            $keep[] = $c;
            $bestArr = $c['arr'];
        }
    }
    usort($keep, function ($a, $b) { return $a['dep'] <=> $b['dep']; });
    return $keep;
}

/** 旅程的搭乘（同一班車連續的段合併）：[[par, arrSec, class, 第一段索引], ...] */
function appMergeRides(array $legs, array $rides)
{
    $out = [];
    foreach ($rides as list($li, $row)) {
        $k = count($out) - 1;
        if ($k >= 0 && $out[$k]['vid'] === $row[3] && $row[2][0] !== 'pattern' && $out[$k]['par'][1] === $row[2][1]) {
            // 同一班車：上車取前一段、下車取這一段
            $par = $out[$k]['par'];
            if ($par[0] === 'trip') {
                $par[3] = $row[2][3];
            } else {
                $par[3] = $row[2][3];
            }
            $out[$k]['par'] = $par;
            $out[$k]['arr'] = $row[1];
            $out[$k]['last'] = $li;
            continue;
        }
        $out[] = ['par' => $row[2], 'arr' => $row[1], 'class' => $row[4], 'vid' => $row[3], 'first' => $li, 'last' => $li];
    }
    return $out;
}

/** 旅程輸出 */
function appJourneyOut(array &$d, array $r, array $chain, $week)
{
    $m = $d['m'];
    $legs = $r['legs'];
    $merged = appMergeRides($legs, $chain['rides']);
    $out = [];
    $byFirst = [];
    foreach ($merged as $x) {
        $byFirst[$x['first']] = $x;
    }
    $skipUntil = -1;
    $pars = [];   // 搭乘段在 Legs 的索引 → [搭乘段參考, 下車站時刻]（appJourneyStops 補途中各站時刻用）
    foreach ($legs as $i => $leg) {
        if ($i <= $skipUntil) {
            continue;
        }
        if ($leg['Type'] === 'walk') {
            $out[] = ['Type' => 'walk', 'From' => ['StationUID' => $leg['From'], 'StationName' => $m['names'][$leg['From']] ?? null],
                      'To' => ['StationUID' => $leg['To'], 'StationName' => $m['names'][$leg['To']] ?? null],
                      'Minutes' => $leg['Minutes'], 'Videos' => transferVideos($leg['From'], $leg['To'])];
            continue;
        }
        if (isset($byFirst[$i])) {
            $x = $byFirst[$i];
            $pars[count($out)] = [$x['par'], $x['arr']];
            $out[] = ['Type' => 'ride'] + appRideOut($d, $x['par'], $x['arr'], $week, $x['class']);
            $skipUntil = $x['last'];
        }
    }
    $rides = count($merged);
    static $texts = [];   // 路由文字：同一條路由的每個串接結果都一樣，一次請求裡只算一次
    return [
        'route'           => $r['route'],
        'RouteText'       => $texts[$r['route']] = $texts[$r['route']] ?? appRouteText(['Legs' => $legs], $m),
        'DepartureTime'   => transferHM($chain['dep']),
        'ArrivalTime'     => transferHM($chain['arr']),
        'DepartureMinute' => intdiv($chain['dep'], 60),
        'ArrivalMinute'   => intdiv($chain['arr'], 60),
        'TravelMinutes'   => (int) round(($chain['arr'] - $chain['dep']) / 60),
        'TransferCount'   => max(0, $rides - 1),
        'Legs'            => $out,
        '_sig'            => implode('>', array_map(function ($x) { return $x['vid']; }, $merged)),
        '_pars'           => $pars,
    ];
}

/** 方案搭幹線的分鐘：臺鐵對號（Class＝express）與高鐵的搭乘段行駛分鐘加總（同分方案的取捨用） */
function appJourneyTrunkMinutes(array $j)
{
    $t = 0;
    foreach ($j['Legs'] as $l) {
        if ($l['Type'] === 'ride' && ($l['System'] === 'THSR' || ($l['System'] === 'TRA' && ($l['Class'] ?? null) === APP_CLASS_EXPRESS))) {
            $t += $l['ArrivalMinute'] - $l['DepartureMinute'];
        }
    }
    return $t;
}

/**
 * 要輸出的方案：搭乘段補上途中各站時刻 StopTimes（上車站到下車站，含通過站，見 appRideStopTimes），並移除內部欄位 _pars。
 * 串接時每個候選方案都會產生，所以只對最後要回傳的方案做；$withStops＝false 時只移除
 */
function appJourneyStops(array &$d, array $j, $withStops = true)
{
    if ($withStops) {
        foreach ($j['_pars'] ?? [] as $i => list($par, $arr)) {
            $j['Legs'][$i]['StopTimes'] = appRideStopTimes($d, $par, $arr);
        }
    }
    unset($j['_pars']);
    return $j;
}

/** 路由清單項目的輸出 */
function appRouteItemOut(array $m, array $r)
{
    $desc = appRouteDescribe(['Legs' => $r['legs']], $m);
    foreach ($r['legs'] as $i => $l) {
        if ($l['Type'] === 'ride') {
            $desc['Legs'][$i]['EstimatedMinutes'] = $l['EstimatedMinutes'] ?? null;
            $desc['Legs'][$i]['DistanceKm'] = $l['DistanceKm'] ?? null;
            $desc['Legs'][$i]['Through'] = !empty($l['Through']);
        }
    }
    $desc['TransferCount'] = $r['TransferCount'];
    $desc['EstimatedMinutes'] = $r['EstimatedMinutes'];
    $desc['DistanceKm'] = $r['DistanceKm'];
    $desc['DistanceSource'] = $r['DistanceSource'];
    $desc['DistanceRatio'] = $r['DistanceRatio'];
    $desc['Supplement'] = $r['Supplement'] ?? null;   // 補充資料（transfer_route_supplements.json）加的路由：補充項目名稱；自動找到的是 null
    $desc['BaseRoute'] = $r['BaseRoute'] ?? null;     // 補充路由是從哪條自動路由展開的
    return $desc;
}

// ================================================================
// API

/** 起訖站參數（不能同一站） */
function appFromTo()
{
    $from = appStationParam('from');
    $to = appStationParam('to');
    if ($from === $to) {
        appFail(40020, ['param' => 'to', 'detail' => '起訖是同一站']);
    }
    return [$from, $to];
}

/**
 * 時段參數（app_trip 的 direct、route_trains、journeys 與 app_line/timetable 共用）：start～end（HH:MM 標準時間，00:00～03:59 由呼叫端換算成前一天營運日的深夜，
 * 見 appServicePieces、appServiceSlices；也照收 24 時以後的寫法），end 早於 start 且都在 24:00 前＝跨午夜（22:00～01:00），
 * by＝dep（出發時刻在時段內，預設）或 arr（抵達時刻在時段內）。舊參數照收：depart＝start（by=dep）、arrive＝end（by=arr）。
 * 只給一端時另一端相差「系統最長可查詢時段」（appTimeWindowSpan：QUERY_MAX_RANGE_MINUTES，不限時到營運日頭尾）；
 * 都沒給時從現在（指定別天時 04:00）起算，$allDay＝true 時改為不限（回傳 null）。
 * 範圍上限沿用 QUERY_MAX_RANGE_MINUTES（後臺身分不限；$limitRange＝false 不檢查，direct 可以查整天）。回傳 [by, start, end]（分鐘）
 */
function appTimeWindow($date, $allDay = false, $limitRange = true)
{
    $byMap = ['dep' => 'dep', 'departure' => 'dep', 'arr' => 'arr', 'arrival' => 'arr'];
    $by = appParam('by');
    if ($by !== null && !isset($byMap[$by])) {
        appFail(40020, ['param' => 'by', 'detail' => 'dep（出發時刻在時段內）或 arr（抵達時刻在時段內）']);
    }
    $by = $by === null ? null : $byMap[$by];
    $depart = appParamTime('depart');
    $arrive = appParamTime('arrive');
    if (($arrive !== null && ($by === 'dep' || $depart !== null)) || ($depart !== null && $by === 'arr')) {
        appFail(40020, ['param' => 'by', 'detail' => 'depart 是出發時段、arrive 是抵達時段，不能混用；建議改用 start、end＋by']);
    }
    $by = $by ?? ($arrive !== null ? 'arr' : 'dep');
    $start = appParamTime('start') ?? ($by === 'dep' ? $depart : null);
    $end = appParamTime('end') ?? ($by === 'arr' ? $arrive : null);
    if ($start === null && $end === null) {
        if ($allDay) {
            return [$by, null, null];
        }
        list(, $nowDate, $nowMin) = appServiceNow();
        $start = ($date === null || $date === $nowDate) && appParam('week') === null ? $nowMin : APP_SERVICE_DAY_START;
    }
    $span = appTimeWindowSpan();
    $start = $start ?? ($span === null ? APP_SERVICE_DAY_START : $end - $span);   // 可以是負的：journeys 換算成前一天營運日的深夜
    $end = $end ?? ($span === null ? APP_SERVICE_DAY_END : $start + $span);
    if ($end < $start && $end < 1440 && $start < 1440) {
        $end += 1440;   // 標準時間跨午夜，例如 22:00～01:00
    }
    if ($end < $start) {
        appFail(40020, ['param' => 'end', 'detail' => '要晚於 start']);
    }
    $max = queryLimitSettings()['range'];
    if ($limitRange && $max > 0 && $end - $start > $max && appIdentity()['tier'] !== 'admin') {
        appError(40001, ['max' => $max, 'range' => $end - $start]);
    }
    return [$by, $start, $end];
}

/** 系統最長可查詢時段（分鐘）：QUERY_MAX_RANGE_MINUTES；不限（0）回 null（只給一端時延伸到營運日頭尾） */
function appTimeWindowSpan()
{
    $max = queryLimitSettings()['range'];
    return $max > 0 ? $max : null;
}

/**
 * 實際時段 → 各營運日的片段（使用者規則 2026-11：前端帶標準時間，由 API 換算成對應營運日的班次）。
 * $rs、$re：相對於 $week 那天 00:00 的實際分鐘（可以是負的或超過 1440）；營運日 $week+k 涵蓋實際時間 k×1440＋APP_SERVICE_DAY_START～k×1440＋APP_SERVICE_DAY_END，
 * 所以星期三 02:00＝星期二營運日的 26:00；24:00 以後的寫法（營運日時刻）照舊是 $week 這一天的深夜。
 * 回傳 [[營運日星期, 起, 迄（該營運日的分鐘）, k], ...]（依時間先後，沒有交集的營運日不列）
 */
function appServicePieces($week, $rs, $re)
{
    $out = [];
    $k1 = (int) floor(($re - APP_SERVICE_DAY_START) / 1440);
    for ($k = (int) ceil(($rs - APP_SERVICE_DAY_END) / 1440); $k <= $k1; $k++) {
        $s = max($rs, $k * 1440 + APP_SERVICE_DAY_START) - $k * 1440;
        $e = min($re, $k * 1440 + APP_SERVICE_DAY_END) - $k * 1440;
        if ($s <= $e) {
            $out[] = [(($week + $k) % 7 + 7) % 7, $s, $e, $k];
        }
    }
    return $out;
}

/**
 * appServicePieces 的片段 → appJourneysCompute 的 pieces（[星期, 起, 迄, 位移分鐘]）與時間軸所在的營運日 k：
 * 時間軸用最後一個營運日（前一天深夜的班次寫成 00:00～03:59）；時段起點在那一天 00:00 之前時改用第一個營運日（之後的寫 24 時以後）
 */
function appServiceAxis(array $pieces, $rs)
{
    $axis = end($pieces)[3];
    if ($rs - $axis * 1440 < 0) {
        $axis = $pieces[0][3];
    }
    return [array_map(function ($p) use ($axis) { return [$p[0], $p[1], $p[2], ($p[3] - $axis) * 1440]; }, $pieces), $axis];
}

/**
 * 只查單一營運日資料的 API（direct、route_trains、單站與路線時刻表、即將發車）共用的時段換算（使用者規則 2026-11：參數語意兼容）：
 * 時間參數是標準時間，也照收 24 時以後的寫法，星期三 24:20 與星期四 00:20 同義（都是星期三營運日的 24:20）。
 * $start、$end 是相對於 $week 那天 00:00 的分鐘（都 null＝全日，不換算）；只給一端時另一端 null（到營運日頭尾）。
 * 回傳 ['pieces' => [[營運日星期, 起, 迄, 位移分鐘], ...], 'week' => 時間軸的營運日, 'meta' => meta 的營運日與標準時間欄位]：
 * 時段跨過 04:00 時有兩個片段（各營運日各查一段，位移後合併）；起或迄是 null 的那一端維持 null
 */
function appServiceSlices($week, $date, $start, $end)
{
    if ($start === null && $end === null) {
        return ['pieces' => [[$week, null, null, 0]], 'week' => $week, 'meta' => appServiceMeta($week, $date, $week)];
    }
    $rs = $start ?? $end;
    $re = $end ?? $start;
    $p = appServicePieces($week, $rs, $re);
    list($pieces, $axis) = appServiceAxis($p, $rs);
    if ($start === null) {
        $pieces[0][1] = null;   // 只給迄：從營運日開始
    }
    if ($end === null) {
        $pieces[count($pieces) - 1][2] = null;   // 只給起：到營運日結束
    }
    $aw = (($week + $axis) % 7 + 7) % 7;
    $std = function ($t) { return appHM((($t % 1440) + 1440) % 1440); };
    return ['pieces' => $pieces, 'week' => $aw,
            'meta' => appServiceMeta($week, $date, $aw) + array_filter(['start' => $start === null ? null : $std($start), 'end' => $end === null ? null : $std($end)])];
}

/** meta 的營運日欄位：week、weekday＝使用者給的（標準時間的那一天），service_week、service_weekday、service_date（給了 date 時）＝方案時刻所在的營運日；
 * holiday、service_holiday＝這兩天是例假日時的日期與名稱（時刻照例假日的班次） */
function appServiceMeta($week, $date, $serviceWeek)
{
    $out = ['week' => $week, 'weekday' => FINDER_WEEKDAYS[$week], 'service_week' => $serviceWeek, 'service_weekday' => FINDER_WEEKDAYS[$serviceWeek]];
    if ($date !== null) {
        $days = (($serviceWeek - $week) % 7 + 10) % 7 - 3;   // 前後幾天（-3～3）
        $out['service_date'] = (new DateTime($date, new DateTimeZone('Asia/Taipei')))->modify(($days >= 0 ? '+' : '') . $days . ' day')->format('Y-m-d');
        $out += array_filter(['holiday' => holidayOn($date), 'service_holiday' => holidayOn($out['service_date'])]);
    }
    return $out;
}

/** 方案（或其中一部分，例如 StopTimes）的時刻整個位移 $off 分鐘：…Minute 加上 $off，DepartureTime、ArrivalTime 跟著改（回應的時刻維持 00～23 時） */
function appJourneyShift(array $x, $off)
{
    foreach ($x as $k => $v) {
        if (is_array($v) && $k !== '_pars') {
            $x[$k] = appJourneyShift($v, $off);
        } elseif (($k === 'DepartureMinute' || $k === 'ArrivalMinute') && is_int($v)) {
            $x[$k] = $v + $off;
        } elseif (($k === 'DepartureTime' || $k === 'ArrivalTime') && is_string($v) && preg_match('/^(\d+):(\d\d)(:\d\d)?$/', $v, $mm)) {
            $t = (int) $mm[1] * 60 + (int) $mm[2] + $off;
            $x[$k] = appHM((($t % 1440) + 1440) % 1440) . ($mm[3] ?? '');
        }
    }
    return $x;
}

/** 回應 meta 的時段欄位 */
function appTimeWindowMeta($by, $start, $end)
{
    return ['by' => $by] + ($start === null ? [] : ['start' => appHM($start), 'end' => appHM($end)]);
}

/**
 * journeys 的時刻模式：start～end＋by（dep 出發時段 → depart 模式；arr 抵達時段 → arrive 模式，反向串接；見 appTimeWindow），
 * 或 first=1（當天最早能到：整個營運日出發）、last=1（當天最晚還能到：整個營運日抵達）。回傳 [mode, 時段起, 時段迄]（分鐘）
 */
function appJourneyMode($date)
{
    $timed = array_values(array_filter(['start', 'end', 'by', 'depart', 'arrive'], function ($p) { return appParam($p) !== null; }));
    $day = array_values(array_filter(['first', 'last'], function ($p) { return appParam($p) !== null; }));
    if (count($day) > 1 || ($day && $timed)) {
        appFail(40020, ['param' => implode(',', array_merge($day, $timed)), 'detail' => 'first、last 是整天，不能再給時段（start、end、by）或另一個']);
    }
    if ($day) {
        $mode = $day[0];
        if (appParam($mode) !== '1') {
            appFail(40020, ['param' => $mode, 'detail' => '帶 1']);
        }
        return [$mode, APP_SERVICE_DAY_START, APP_SERVICE_DAY_END];
    }
    list($by, $start, $end) = appTimeWindow($date);
    return [$by === 'arr' ? 'arrive' : 'depart', $start, $end];
}

function appTripRoutes()
{
    appDb();
    list($from, $to) = appFromTo();
    $m = appModel();
    $opt = ['extra' => appParamExtra(), 'max_transfers' => appParam('max_transfers') !== null ? appParamInt('max_transfers', null, 0, APP_MAX_TRANSFERS_MAX) : null,
            'via' => appParam('via') !== null ? appStationParam('via') : null, 'limit' => appParamInt('limit', min(appRouteSearch()['DefaultLimit'], APP_ROUTES_LIMIT_MAX), 1, APP_ROUTES_LIMIT_MAX)];
    $t0 = microtime(true);
    $routes = appCoreRoutes($m, $from, $to, $opt);
    appSend([
        'From' => ['StationUID' => $from, 'StationName' => $m['names'][$from] ?? null],
        'To' => ['StationUID' => $to, 'StationName' => $m['names'][$to] ?? null],
        'count' => count($routes), 'routes' => array_map(function ($r) use ($m) { return appRouteItemOut($m, $r); }, $routes),
        'note' => $routes ? null : '找不到可走的路由',
    ], appExtraInfo($opt['extra']) + array_filter(['max_transfers' => $opt['max_transfers'], 'via' => $opt['via'], 'trunk' => appTrunkMeta() ?: null], function ($v) { return $v !== null; })
       + ['seconds' => round(microtime(true) - $t0, 3)]);
}

function appTripRouteTrains()
{
    $db = appDb();
    $m = appModel();
    $code = appParamRequired('route', '路由代碼，例如 TRA-0950.TRA-WL.local.TRA-1000.TRA-WL.express.TRA-3300');
    try {
        $r = appRouteValidate(appRouteParse($code), $db, $m);
    } catch (InvalidArgumentException $e) {
        appFail(40023, ['detail' => $e->getMessage()], ['route' => $code]);
    }
    $extra = appParamExtra();
    $conf = appRouteExtraConflicts($r, $extra);
    if ($conf) {
        appFail(40023, ['detail' => implode('；', $conf)], ['route' => $code]);
    }
    list($week, $date) = appParamWeek();
    list($by, $start, $end) = appTimeWindow($date);
    // 時段是標準時間（也照收 24 時以後的寫法），換算成營運日片段；跨過 04:00 時兩個營運日各串一段再合併（appServiceSlices）
    $sl = appServiceSlices($week, $date, $start, $end);
    $t0 = microtime(true);
    $item = ['route' => appRouteFormat($r), 'legs' => $r['Legs']];
    $out = [];
    $withStops = appParamInt('stops', 1, 0, 1) === 1;
    foreach ($sl['pieces'] as list($pw, $ps, $pe, $off)) {
        $d = &appRouterData($pw);
        // by=arr：抵達時刻在時段內（反向串接，每個抵達取最晚出發的組合）
        $chains = $by === 'arr' ? appChainRouteBack($d, $r['Legs'], $extra, $ps, $pe) : appChainRoute($d, $r['Legs'], $extra, $ps, $pe);
        foreach ($chains as $c) {
            $j = appJourneyStops($d, appFareAttach(appJourneyOut($d, $item, $c, $pw)), $withStops) + ['Week' => $pw];   // Week＝這班所屬的營運日
            unset($j['_sig']);
            $out[] = $off ? appJourneyShift($j, $off) : $j;
        }
        unset($d);
    }
    usort($out, function ($a, $b) { return [$a['DepartureMinute'], $a['ArrivalMinute']] <=> [$b['DepartureMinute'], $b['ArrivalMinute']]; });
    appSend(['route' => $item['route'], 'RouteText' => appRouteText($r, $m), 'count' => count($out), 'journeys' => $out,
             'note' => $out ? null : '這個時段沒有串得起來的班次'],
            $sl['meta'] + appTimeWindowMeta($by, $start, $end) + ['date' => $date]
            + appExtraInfo($extra) + ['seconds' => round(microtime(true) - $t0, 3)]);
}

const APP_JOURNEY_TAGS = [
    'Fastest'          => '最早到達',
    'ShortestTime'     => '最短行車時間',
    'FewestTransfers'  => '最少轉乘',
    'Cheapest'         => '最便宜（全票合計）',
    'Direct'           => '直達',
    'FastestNoHSR'     => '不搭高鐵最快',
    'FastestNoExpress' => '不搭臺鐵對號最快',
    'FastestLocal'     => '只搭區間車最快',
];

/** search_time 模式：各排除位元（使用者的再加上這些）最快的方案的標籤；使用者自己的模式標 Fastest */
const APP_JOURNEY_MODE_TAGS = [
    1 => 'FastestNoExpress',
    2 => 'FastestNoHSR',
    3 => 'FastestLocal',
];

/** full_search 模式（研究工具）：最多算幾秒，超過就停下來回傳已找到的（meta.complete＝false） */

/** full_search 的排除條件名稱（meta.modes） */
const APP_JOURNEY_FULL_MODES = [0 => '全搭', 1 => '不搭臺鐵對號', 2 => '不搭高鐵', 3 => '只搭區間車（不搭高鐵與臺鐵對號）'];


/**
 * 城際多樣性保底（使用者規則 2026-11）：路由會經過臺鐵或高鐵時，結果一定附上各模式最快（最早到達；抵達時刻模式為最晚出發）的方案。
 *   模式＝使用者的排除位元再加上這裡的位元（1＝不搭臺鐵對號、2＝不搭高鐵，與 APP_EXTRA_NO_EXPRESS、APP_EXTRA_NO_HSR 相同）。
 * 保底方案從原本的演算法已串出的方案裡挑（不另外找路由）。RAPTOR（appJourneyRaptor）只跑使用者目前的模式一次，
 * 原本的演算法沒找到同樣好的就補進方案；使用者勾選該模式時，RAPTOR 就會找該模式最快的一班。
 * 要多一種模式就加一行，並在前端語言檔加 journey.tag.<標籤> 的翻譯
 */
const APP_JOURNEY_DIVERSITY = [
    'FastestNoExpress' => 1,
    'FastestNoHSR'     => 2,
    'FastestLocal'     => 3,
];

/**
 * 路由清單快取的版本戳：離線資料建置時間＋找路程式（app/、transfer/）、轉乘規則與產生檔、設定檔的修改時間。
 * 任何一個改了，舊的快取就不再命中（不必手動清除）
 */
function appRouteCacheStamp()
{
    static $v = null;
    if ($v === null) {
        $files = array_merge(glob(__DIR__ . '/*.php') ?: [], glob(__DIR__ . '/../transfer/*.php') ?: [], glob(TRANSFER_DATA_DIR . '/*.json') ?: [],
                             glob(TRANSFER_GEN_DIR . '/*.json') ?: [], [__DIR__ . '/../../config.json', appEnvPath('custom/libs/config.json')]);
        $mt = [];
        foreach ($files as $f) {
            // 轉乘群組的重建紀錄檔每次重建（內容沒變也一樣）、失敗都會改寫，不是找路的輸入，不算：產生檔內容真的變了才讓快取失效
            if (basename($f) === 'transfer_groups_stamp.json') {
                continue;
            }
            $mt[] = basename($f) . ':' . (int) @filemtime($f);
        }
        $v = md5(json_encode([appDataUpdatedAt(), $mt]));
    }
    return $v;
}

/**
 * appCoreRoutes 加上檔案快取（journeys、search_time 用）：路由清單只跟起訖、找路參數與資料版本有關，跟時刻無關，
 * 同一組起訖再查時直接讀（找路通常佔一次查詢一半以上的時間）。中長途分解的 meta（appTrunkMeta）一起存、一起還原。
 * 存在 TDX_CACHE_DIR/app_routes/，最多 APP_ROUTE_CACHE_MAX 組（0＝不快取），超過時刪掉最久沒用的
 */
function appCoreRoutesCached(array $m, $from, $to, array $opt)
{
    $max = defined('APP_ROUTE_CACHE_MAX') ? (int) APP_ROUTE_CACHE_MAX : 0;
    if ($max <= 0) {
        return appCoreRoutes($m, $from, $to, $opt);
    }
    $dir = TDX_CACHE_DIR . '/app_routes';
    $extra = $opt['extra'] ?? 0;
    $file = $dir . '/' . md5(json_encode([$from, $to, $opt, appRouteCacheStamp()])) . '.ser';
    if (is_file($file)) {
        $c = @unserialize((string) @file_get_contents($file));
        if (is_array($c) && isset($c['routes'])) {
            if ($c['trunk'] !== null) {
                appTrunkMeta($c['trunk'], $extra);
            }
            @touch($file);   // 最近用過（容量滿時依修改時間刪最舊的）
            return $c['routes'];
        }
    }
    $routes = appCoreRoutes($m, $from, $to, $opt);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, serialize(['routes' => $routes, 'trunk' => appTrunkMeta()[$extra] ?? null])) !== false) {
        @rename($tmp, $file);
    }
    if (mt_rand(1, 50) === 1) {
        $list = glob($dir . '/*.ser') ?: [];
        if (count($list) > $max) {
            usort($list, function ($a, $b) { return @filemtime($a) <=> @filemtime($b); });
            foreach (array_slice($list, 0, count($list) - (int) ($max * 0.9)) as $f) {
                @unlink($f);
            }
        }
    }
    return $routes;
}

/** 方案清單裡是否已有和 $j 同樣好的（符合排除位元 $mask、轉乘不多、同時或較晚出發、同時或較早到達；同一組班次也算） */
function appJourneyCovered(array $list, array $j, $mask)
{
    foreach ($list as $a) {
        if ($a['_sig'] === $j['_sig'] || ($a['TransferCount'] <= $j['TransferCount'] && $a['DepartureMinute'] >= $j['DepartureMinute']
            && $a['ArrivalMinute'] <= $j['ArrivalMinute'] && appJourneyAllowed($a, $mask))) {
            return true;
        }
    }
    return false;
}

/** RAPTOR 補充依排除位元 $mask 要略過的臺鐵、高鐵班次（trips 的索引 => true；每種位元算一次）。搜尋時直接略過，不複製路網資料 */
function appRaptorBan(array &$d, $week, $mask)
{
    static $cache = [];
    $k = $d['mask'] . '|' . $mask;
    if (!isset($cache[$k])) {
        $ban = [];
        if ($mask) {
            static $type = null;
            if ($type === null) {
                $type = [];
                foreach ($d['db']->all('SELECT train_key, system, train_type_code FROM train') as $r) {
                    $type[$r['train_key']] = [$r['system'], $r['train_type_code']];
                }
            }
            foreach ($d['trips'] as $ti => $tr) {
                list($sys, $code) = $type[$tr['key']] ?? [null, ''];
                if (!appClassAllowed($mask, $sys, $sys === 'TRA' ? appTrainClassByType($code) : APP_CLASS_LOCAL)) {
                    $ban[$ti] = true;
                }
            }
        }
        $cache[$k] = $ban;
    }
    return $cache[$k];
}

/**
 * RAPTOR 補充（使用者規則 2026-11）：排除位元 $mask 下，出發時刻（$start）之後最早到達、或抵達時刻（$end）之前最晚出發的一班，轉成方案格式。
 * 出發時刻模式給 $bound（原本的演算法已有的最早到達秒數）時只找同時（同一分鐘）或更早到的；抵達時刻模式的 $bound 是已有的最晚出發，只找不早於它出發的；沒有就回 null。
 * 出發時刻模式往後算到的方案，再用固定路由倒回檢查（appRaptorFixedLater：同一條路由逐段改搭最晚趕得上的班次）。找不到回 null，$miss 設成 true（找到了但在時段結束之後才出發的不算）
 */
function appJourneyRaptor(array &$d, $from, $to, $week, $back, $start, $end, $mask, $bound = null, $horizon = null, &$miss = null)
{
    // 下界（到迄站、從起站）用完整路網算，對排除班次的模式仍然成立；排除的班次在搜尋時直接略過（tripBan），不複製路網資料
    transferLowerBounds($d, $to);
    transferLowerBounds($d, $from, true);
    $saved = $d['tripBan'] ?? null;
    $d['tripBan'] = appRaptorBan($d, $week, $mask) ?: null;
    try {
        $j = appJourneyRaptorSearch($d, $from, $to, $back, $start, $end, $bound, $horizon);
    } finally {
        $d['tripBan'] = $saved;
    }
    if ($j === null) {
        $miss = true;
        return null;
    }
    // 出發時刻模式往後算到的最快一班：固定它的路由，從最後一段往前逐段改搭最晚還趕得上的班次（同時到達、晚一點出發）
    // 出發時刻模式往後延時不超過時段結束（$end）；RAPTOR 的班次本身就在時段結束之後出發時不列（不在使用者查的時段裡）
    if (!$back && intdiv($j['_dep'], 60) > $end) {
        return null;
    }
    return (!$back ? appRaptorFixedLater($d, $j, $week, $mask, $end) : null) ?? appRaptorJourneyOut($d, $j, $week);
}

/**
 * RAPTOR 方案的倒回檢查（使用者規則 2026-11：固定路由回查法）：路由（各段起訖站、路線、步行）固定，以它的抵達分鐘當期限做反向串接
 * （appChainRouteBack：從最後一段往前取趕得上下一段的最晚班次），取最晚出發的一組轉成方案格式。不換路由（換路由才能更晚出發的，
 * 原本的演算法多半已有那個走法，最後一起排序篩選）；比反向 RAPTOR＋重算快約 30 倍。串不起來回 null
 */
function appRaptorFixedLater(array &$d, array $j, $week, $mask, $endMin = null)
{
    $legs = [];
    foreach ($j['Steps'] as $s) {
        if ($s['Type'] === 'walk') {
            $legs[] = ['Type' => 'walk', 'From' => $s['FromStationUID'], 'To' => $s['ToStationUID'], 'Minutes' => $s['Minutes'], 'MinutesGiven' => false];
        } elseif ($s['Type'] === 'ride') {
            $sys = $s['System'];
            $legs[] = ['Type' => 'ride', 'From' => $s['FromStationUID'], 'To' => $s['ToStationUID'],
                       'LineUID' => in_array($sys, FINDER_TRAIN_SYSTEMS, true) ? $sys : $s['LineUID'], 'System' => $sys, 'Class' => null, 'Through' => false];
        }
    }
    if (!$legs) {
        return null;
    }
    $am = intdiv($j['_arr'], 60);
    $pick = null;
    foreach (appChainRouteBack($d, $legs, $mask, $am, $am) as $c) {
        if ($endMin !== null && intdiv($c['dep'], 60) > $endMin) {
            continue;   // 往後延到時段結束之後的不取
        }
        if ($c['arr'] <= $j['_arr'] && ($pick === null || $c['dep'] > $pick['dep'] || ($c['dep'] === $pick['dep'] && count($c['rides']) < count($pick['rides'])))) {
            $pick = $c;
        }
    }
    if ($pick === null) {
        return null;
    }
    return appJourneyOut($d, ['route' => appRouteFormat(['Legs' => $legs]), 'legs' => $legs], $pick, $week) + ['_raptor' => true];
}

/** appJourneyRaptor 的搜尋本體（$dd 已設好排除的班次）：回傳 RAPTOR 的方案或 null */
function appJourneyRaptorSearch(array &$dd, $from, $to, $back, $start, $end, $bound, $horizon = null)
{
    $best = function ($res, $deadline = null) {
        $pick = null;
        foreach ($res as $j) {
            if ($deadline !== null && $j['_arr'] > $deadline) {
                continue;
            }
            if ($pick === null || [$j['_arr'], $j['RideCount'], -$j['_dep']] < [$pick['_arr'], $pick['RideCount'], -$pick['_dep']]) {
                $pick = $j;
            }
        }
        return $pick;
    };
    if (!$back) {
        $t0 = $start * 60;
        // $bound：原本的演算法在這個模式已找到的最早到達（秒，分鐘取整）。RAPTOR 只找同一分鐘或更早到的（剪枝）：
        // 同時到的也放行，轉乘較少、出發較晚的可以補進來（是否比原本的好由 appJourneyCovered 判斷）；找不到就表示原本的已是最佳
        $bounds = $bound === null ? [] : array_fill(1, TRANSFER_MAX_TRIPS, $bound + 60);
        $labels = null;
        $j = $best(transferRaptor($dd, $from, $to, $t0, TRANSFER_MAX_TRIPS, $bounds, $labels, $horizon));
        if ($j === null) {
            return null;
        }
        // 倒回檢查改在呼叫端用固定路由做（appRaptorFixedLater），不再反向 RAPTOR＋重算
    } else {
        // 抵達時刻模式：期限前到達、最晚出發的一班（各搭車班數取最晚出發，再從那個時刻往後算出班次）
        $deadline = $end * 60 + 59;
        // 下限：$bound（原本的演算法已有的最晚出發）時只找不早於它的；各搭車班數依序找，找到後下限提高到它（只找更晚的，同時刻留班數少的）
        $floor = max(0, $start * 60 - 6 * 3600, $bound ?? 0);
        $L = null;
        for ($k = 1; $k <= TRANSFER_MAX_TRIPS; $k++) {
            $x = transferLatestDeparture($dd, $from, $to, $deadline, $k, $L === null ? $floor : $L + 1);
            if ($x !== null && ($L === null || $x > $L)) {
                $L = $x;
            }
        }
        if ($L === null) {
            return null;
        }
        $j = $best(transferRaptor($dd, $from, $to, $L, TRANSFER_MAX_TRIPS, array_fill(1, TRANSFER_MAX_TRIPS, $deadline + 1)), $deadline);
    }
    return $j;
}

/** RAPTOR 的方案（transferRaptor）轉成 journeys 的方案格式（Legs 用 appRideOut；_sig 與原本的演算法同一種班次代碼，可以比對是不是同一組班次） */
function appRaptorJourneyOut(array &$d, array $j, $week)
{
    $m = $d['m'];
    $legs = [];
    $route = [];
    $pars = [];
    $vids = [];
    $pi = 0;
    $dep = null;
    $walk0 = 0;
    foreach ($j['Steps'] as $s) {
        if ($s['Type'] === 'walk') {
            if ($dep === null) {
                $walk0 += (int) round($s['Minutes'] * 60);
            }
            $legs[] = ['Type' => 'walk', 'From' => ['StationUID' => $s['FromStationUID'], 'StationName' => $m['names'][$s['FromStationUID']] ?? null],
                       'To' => ['StationUID' => $s['ToStationUID'], 'StationName' => $m['names'][$s['ToStationUID']] ?? null],
                       'Minutes' => $s['Minutes'], 'Videos' => transferVideos($s['FromStationUID'], $s['ToStationUID'])];
            $route[] = ['Type' => 'walk', 'From' => $s['FromStationUID'], 'To' => $s['ToStationUID'], 'Minutes' => $s['Minutes'], 'MinutesGiven' => false];
            continue;
        }
        if ($s['Type'] !== 'ride') {
            continue;   // 同站換車
        }
        list($par, $arr) = $j['_pars'][$pi++];
        $cls = appRideClass($d, $par);
        $ro = appRideOut($d, $par, $arr, $week, $cls);
        $dep = $dep ?? $ro['DepartureMinute'] * 60;
        $pars[count($legs)] = [$par, $arr];
        $legs[] = ['Type' => 'ride'] + $ro;
        $sys = $ro['System'];
        $route[] = ['Type' => 'ride', 'From' => $ro['From']['StationUID'], 'To' => $ro['To']['StationUID'],
                    'LineUID' => in_array($sys, FINDER_TRAIN_SYSTEMS, true) ? $sys : $ro['LineUID'], 'System' => $sys, 'Class' => null, 'Through' => false];
        $vids[] = $par[0] === 'trip' ? 'T:' . $d['trips'][$par[1]]['key'] : ($par[0] === 'pattern' ? 'M:' . $par[4][1] . '@' . $par[4][0] : 'R:' . $par[1] . '#' . ($par[4] ?? ''));
    }
    if (!$route || $dep === null) {
        return null;
    }
    $dep -= $walk0;
    $arr = $j['_arr'];
    $rides = count($vids);
    return [
        'route'           => appRouteFormat(['Legs' => $route]),
        'RouteText'       => appRouteText(['Legs' => $route], $m),
        'DepartureTime'   => transferHM($dep),
        'ArrivalTime'     => transferHM($arr),
        'DepartureMinute' => intdiv($dep, 60),
        'ArrivalMinute'   => intdiv($arr, 60),
        'TravelMinutes'   => (int) round(($arr - $dep) / 60),
        'TransferCount'   => max(0, $rides - 1),
        'Legs'            => $legs,
        '_sig'            => implode('>', $vids),
        '_pars'           => $pars,
        '_raptor'         => true,
    ];
}

/** 路由清單裡是否有經過臺鐵或高鐵的（城際幹線） */
function appRoutesIntercity(array $routes)
{
    foreach ($routes as $r) {
        foreach ($r['legs'] as $l) {
            if ($l['Type'] === 'ride' && in_array($l['System'] ?? strtok($l['LineUID'], '-'), FINDER_TRAIN_SYSTEMS, true)) {
                return true;
            }
        }
    }
    return false;
}

/** 方案的每一段搭乘都符合排除位元 $mask（臺鐵依實際列車的等級、高鐵整段） */
function appJourneyAllowed(array $j, $mask)
{
    foreach ($j['Legs'] as $l) {
        if ($l['Type'] === 'ride' && !appClassAllowed($mask, $l['System'], $l['Class'] ?? APP_CLASS_LOCAL)) {
            return false;
        }
    }
    return true;
}

function appTripJourneys()
{
    appDb();
    list($from, $to) = appFromTo();
    $m = appModel();
    $extra = appParamExtra();
    list($week, $date) = appParamWeek();
    if (appParam('search_time') !== null) {
        appTripJourneysAt($from, $to, $extra, $week, $date);
    }
    list($mode, $start, $end) = appJourneyMode($date);
    // 時段是標準時間（使用者規則 2026-11）：星期三 01:00～03:00＝星期二營運日的 25:00～27:00，跨過 04:00 時兩個營運日都查（appServicePieces）；
    // 24:00 以後的寫法照舊是 week 這一天營運日的深夜。first、last 是 week 這一天的整個營運日
    $userWeek = $week;
    $pieces = null;
    $axisMeta = [];
    if ($mode === 'depart' || $mode === 'arrive') {
        $p = appServicePieces($week, $start, $end);
        if (count($p) > 1 || $p[0][3] !== 0) {
            if (appParam('full_search') !== null && count($p) > 1) {
                appFail(40020, ['param' => 'start', 'detail' => 'full_search 的時段不能跨營運日（04:00）']);
            }
            list($pieces, $axis) = appServiceAxis($p, $start);
            $std = function ($t) { return appHM((($t % 1440) + 1440) % 1440); };
            $axisMeta = ['start' => $std($start), 'end' => $std($end)] + ($mode === 'arrive' ? ['arrive_from' => $std($start), 'arrive' => $std($end)] : ['depart' => $std($start)]);
            $week = (($week + $axis) % 7 + 7) % 7;
            list($start, $end) = [$start - $axis * 1440, $end - $axis * 1440];
            if (count($p) === 1) {
                $pieces = null;   // 整段在前一天營運日的深夜：就是查那一天
            }
        }
    }
    $axisMeta = appServiceMeta($userWeek, $date, $week) + $axisMeta;
    if (appParam('full_search') !== null) {
        appTripJourneysFull($from, $to, $extra, $week, $date, $mode, $start, $end, $axisMeta);
    }
    $back = $mode === 'arrive' || $mode === 'last';
    $sort = appParamChoice('sort', ['arrival', 'transfers', 'duration', 'fare'], $back ? 'late' : 'arrival');
    $limit = appParamInt('limit', APP_JOURNEYS_LIMIT_DEFAULT, 1, APP_JOURNEYS_LIMIT_MAX);
    $opt = ['extra' => $extra, 'max_transfers' => appParam('max_transfers') !== null ? appParamInt('max_transfers', null, 0, APP_MAX_TRANSFERS_MAX) : null,
            'via' => appParam('via') !== null ? appStationParam('via') : null, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true];
    $fixed = appParam('routes') !== null ? appJourneyFixedRoutes(appParam('routes'), $extra) : null;
    $stops = appParamInt('stops', 1, 0, 1) === 1;
    list($data, $meta) = appJourneysCompute(compact('from', 'to', 'extra', 'week', 'date', 'mode', 'start', 'end', 'sort', 'limit', 'opt', 'fixed', 'stops') + ($pieces ? ['pieces' => $pieces] : []));
    appSend($data, array_merge($meta, $axisMeta));
}

/**
 * journeys 的 routes 參數：逗號分隔的路由代碼（最多 APP_JOURNEY_ROUTES 條），只串接這幾條路由。
 * 每條都要從 from 到 to；回傳 appJourneysCompute 的 fixed：[['route', 'legs'], ...]
 */
function appJourneyFixedRoutes($param, $extra)
{
    $db = appDb();
    $m = appModel();
    list($from, $to) = appFromTo();
    $codes = array_values(array_unique(array_filter(array_map('trim', explode(',', $param)), 'strlen')));
    if (!$codes || count($codes) > APP_JOURNEY_ROUTES) {
        appFail(40023, ['detail' => 'routes 要給 1～' . APP_JOURNEY_ROUTES . ' 條路由代碼，以逗號分隔'], ['routes' => $param]);
    }
    // 起訖是別名站（臺北-環島）時，路由寫它代表的車站也算
    $alias = appNoTransferStations();
    $same = function ($a, $b) use ($alias) {
        return $a === $b || (is_string($alias[$a] ?? null) && $alias[$a] === $b) || (is_string($alias[$b] ?? null) && $alias[$b] === $a);
    };
    $out = [];
    foreach ($codes as $code) {
        try {
            $r = appRouteValidate(appRouteParse($code), $db, $m);
        } catch (InvalidArgumentException $e) {
            appFail(40023, ['detail' => $e->getMessage()], ['route' => $code]);
        }
        $conf = appRouteExtraConflicts($r, $extra);
        if ($conf) {
            appFail(40023, ['detail' => implode('；', $conf)], ['route' => $code]);
        }
        if (!$same($r['Stations'][0], $from) || !$same(end($r['Stations']), $to)) {
            appFail(40023, ['detail' => '路由的起訖要與 from、to 相同'], ['route' => $code]);
        }
        $out[] = ['route' => appRouteFormat($r), 'legs' => $r['Legs']];
    }
    return $out;
}

/**
 * journeys 的計算（API 與路由回歸測試共用）。$q：from、to、extra、week、date、mode（depart／arrive／first／last）、
 * start、end（營運日分鐘）、sort、limit、opt（appCoreRoutes 的選項）、fixed（選填，指定的路由：不找路，
 * 也不做跨路由的互不支配與繞遠排除，每條路由串得起來的班次都列）、stops（選填，true＝搭乘段帶途中各站時刻 StopTimes）。回傳 [data, meta]
 */
// ================================================================
// journeys 的計算管線（appJourneysCompute；full_search 的 appJourneysFullCompute 共用 1、3、4、7 的函式）
//
//   1. 基本演算法：路由（核心 A，appCoreRoutesCached）× 每段時刻表（核心 B）串接 → appJourneysFromRoutes
//   2. 補充演算法：RAPTOR → appJourneyRaptorSupplement。只在路由經過臺鐵或高鐵時跑：捷運只有車站時刻表、沒有整列車的時刻表，
//      RAPTOR 在臺鐵、高鐵（有每班車的時刻）才有價值
//   3. 合併去重複：同一組班次（_sig）只留一個 → appJourneyPoolAdd（1、2 加入時就做）
//   4. 篩選：互不支配 → appJourneyPareto；明顯繞遠 → appJourneySlowMark
//   5. 保底：各排除條件最快 → appJourneyDiverse；各走法類別最快 → appJourneyCategoryPicks；
//      生活圈內的最短距離、轉乘樞紐 → appLocalDivRoutes、appLocalDivPicks（localdiv.php，旅客模式也套用）
//   6. search_time：只留各組合條件最接近時刻的那班 → appJourneyPickAt
//   7. 排序、標籤、輸出 → appJourneySortCmp、appJourneyBest、appJourneyShown、appJourneyTag、appJourneyFinal、appJourneysData

/** 方案加進清單（_sig => 方案）：同一組班次只留轉乘最少的，一樣少時留先加入的 */
function appJourneyPoolAdd(array &$pool, array $j)
{
    $k = $j['_sig'];
    if (!isset($pool[$k]) || $pool[$k]['TransferCount'] > $j['TransferCount']) {
        $pool[$k] = $j;
    }
}

/**
 * 1. 基本演算法：每條路由在時段內串接所有班次（排除位元 $mask 選班次），同一組班次只留一個（appJourneyPoolAdd）。
 * $modes：串接時依條件分開做互不支配（appChainPareto），null＝只用 $mask 一個條件。回傳 _sig => 方案；$count 帶回去重複前的筆數
 */
function appJourneysFromRoutes(array &$d, array $routes, $mask, $back, $start, $end, $week, &$count = null, array $modes = null, $until = null)
{
    $out = [];
    $count = 0;
    foreach ($routes as $r) {
        appTick($until);
        $chains = $back ? appChainRouteBack($d, $r['legs'], $mask, $start, $end, $modes) : appChainRoute($d, $r['legs'], $mask, $start, $end, $modes);
        foreach ($chains as $c) {
            appJourneyPoolAdd($out, appJourneyOut($d, $r, $c, $week));
            $count++;
        }
    }
    return $out;
}

/**
 * 代表方案的比較：出發時刻模式＝最早到達（再比轉乘少、出發晚），抵達時刻模式＝最晚出發（再比轉乘少、到達早）；
 * $trunk＝true 時最後再比幹線（臺鐵對號、高鐵）坐得比較久的
 */
function appJourneyRepCmp($back, $trunk = true)
{
    if ($back) {
        return $trunk ? function ($a, $b) { return [-$a['DepartureMinute'], $a['TransferCount'], $a['ArrivalMinute'], -appJourneyTrunkMinutes($a)] <=> [-$b['DepartureMinute'], $b['TransferCount'], $b['ArrivalMinute'], -appJourneyTrunkMinutes($b)]; }
                      : function ($a, $b) { return [-$a['DepartureMinute'], $a['TransferCount'], $a['ArrivalMinute']] <=> [-$b['DepartureMinute'], $b['TransferCount'], $b['ArrivalMinute']]; };
    }
    return $trunk ? function ($a, $b) { return [$a['ArrivalMinute'], $a['TransferCount'], -$a['DepartureMinute'], -appJourneyTrunkMinutes($a)] <=> [$b['ArrivalMinute'], $b['TransferCount'], -$b['DepartureMinute'], -appJourneyTrunkMinutes($b)]; }
                  : function ($a, $b) { return [$a['ArrivalMinute'], $a['TransferCount'], -$a['DepartureMinute']] <=> [$b['ArrivalMinute'], $b['TransferCount'], -$b['DepartureMinute']]; };
}

/**
 * 2. 補充演算法（RAPTOR）：使用者條件（$extra）下最早到達（抵達時刻模式：最晚出發）的一班，基本演算法沒有同樣好的就加進 $all。
 * 保底的排除條件（APP_JOURNEY_DIVERSITY）：限制比較寬的條件下已證明最快的方案也符合這個條件時就是它，不必再跑；
 * 否則以基本演算法在這個條件的最快當上界跑一次。回傳 [$raptor（排除位元 => 方案或 null）, $diversity（保底標籤 => 排除位元）]
 * $unbounded：search_time 用（使用者規則 2026-11，deadline 校驗）。出發時刻模式：從查詢時刻起第一班車到達的時間就是 deadline，
 * 任何比它早到的組合都要找到，晚 2 小時出發但搭高鐵、對號更早到的不能因為超出時段結束被漏掉 → RAPTOR 的方案出發不受時段結束限制，
 * 到達也不受「出發後 Router.HorizonSeconds 內」限制（找到營運日結束：清晨出發、只搭區間車的長途要十幾個小時）；
 * 抵達時刻模式對稱：比已找到的更晚出發、仍在查詢時刻前抵達的都要找到 → RAPTOR 的搜尋下限不受「時段開始前 6 小時」限制（以已找到的最晚出發剪枝）
 */
function appJourneyRaptorSupplement(array &$d, array &$all, $from, $to, $week, $back, $start, $end, $extra, $unbounded = false, $maxTransfers = null, $until = null)
{
    $rStart = $unbounded && $back ? APP_SERVICE_DAY_START : $start;
    $rEnd = $unbounded && !$back ? APP_SERVICE_DAY_END : $end;
    $horizon = $unbounded && !$back ? max(TRANSFER_HORIZON, (APP_SERVICE_DAY_END - $start) * 60 + 59) : null;
    // 基本演算法在這個條件已找到的最早到達：RAPTOR 只找比它更早到的；抵達時刻模式：已找到的最晚出發，反向搜尋只找不早於它的
    $boundOf = function ($mx) use ($all, $back) {
        $b = null;
        foreach ($all as $j) {
            if (!appJourneyAllowed($j, $mx)) {
                continue;
            }
            $v = $back ? $j['DepartureMinute'] * 60 : $j['ArrivalMinute'] * 60;
            if ($b === null || ($back ? $v > $b : $v < $b)) {
                $b = $v;
            }
        }
        return $b;
    };
    // RAPTOR 只跑使用者目前的模式一次（沒排除＝全部最快、排除高鐵＝不含高鐵最快、排除對號＝不含對號最快、都排除＝都不含最快）
    // 最多轉乘次數（max_transfers）在找路時套用；RAPTOR 不經過路由，找到的班次轉乘超過上限時不用
    // 沒有上界、整個時刻表都找不到的條件：排除更多的一定也找不到，不必再跑
    $none = [];
    $raptorFit = function ($mx) use (&$d, $from, $to, $week, $back, $rStart, $rEnd, $horizon, $boundOf, $maxTransfers, $until, &$none) {
        appTick($until);
        foreach ($none as $nm) {
            if (($nm & $mx) === $nm) {
                return null;
            }
        }
        $bound = $boundOf($mx);
        $miss = false;
        $j = appJourneyRaptor($d, $from, $to, $week, $back, $rStart, $rEnd, $mx, $bound, $horizon, $miss);
        if ($miss && $bound === null) {
            $none[] = $mx;
        }
        return $j !== null && $maxTransfers !== null && $j['TransferCount'] > $maxTransfers ? null : $j;
    };
    $raptor = [$extra => $raptorFit($extra)];
    $diversity = [];
    foreach (APP_JOURNEY_DIVERSITY as $tag => $bits) {
        $mx = $extra | $bits;
        if ($mx !== $extra) {
            $diversity[$tag] = $mx;
        }
    }
    $rj = $raptor[$extra];
    if ($rj !== null && !appJourneyCovered($all, $rj, 0)) {
        $all[] = $rj;
    }
    // 各排除條件也用 RAPTOR 保底（使用者規則 2026-11：併入 search_time 的優點）
    $repCmp0 = appJourneyRepCmp($back, false);
    $bestAllowed = function ($mask) use (&$all, $repCmp0) {
        $b = null;
        foreach ($all as $j) {
            if (appJourneyAllowed($j, $mask) && ($b === null || $repCmp0($j, $b) < 0)) {
                $b = $j;
            }
        }
        return $b;
    };
    $proven = [$extra => $bestAllowed($extra)];
    foreach (array_unique(array_values($diversity)) as $mx) {
        foreach ($proven as $pm => $pj) {
            if ($pj !== null && ($pm & $mx) === $pm && appJourneyAllowed($pj, $mx)) {
                $proven[$mx] = $raptor[$mx] = $pj;   // 也當這個條件的候選（它可能是 RAPTOR 找到、不在 $all 的班次）
                continue 2;
            }
        }
        $raptor[$mx] = $raptorFit($mx);
        $b = $bestAllowed($mx);
        $proven[$mx] = $raptor[$mx] !== null && ($b === null || $repCmp0($raptor[$mx], $b) < 0) ? $raptor[$mx] : $b;
    }
    return [$raptor, $diversity];
}

/**
 * 4. 互不支配：較晚（或同時）出發、較早（或同時）到達、轉乘不多於，且至少一項較好的方案淘汰其他。
 * 三項都相同時：給了 $trunk（各方案的幹線分鐘，鍵同 $list）就留幹線坐得比較久的（對號在最靠近目的地的大站下車，
 * 愛河之心→汐止：對號坐到松山再換區間車，不在板橋下；最靠近起點的大站上車），再相同留前面的；沒給時留前面的。回傳留下的方案（原順序）
 */
function appJourneyPareto(array $list, array $trunk = null)
{
    $keep = [];
    foreach ($list as $i => $a) {
        foreach ($list as $k => $b) {
            if ($k === $i) {
                continue;
            }
            $ge = $b['DepartureMinute'] >= $a['DepartureMinute'] && $b['ArrivalMinute'] <= $a['ArrivalMinute'] && $b['TransferCount'] <= $a['TransferCount'];
            $gt = $b['DepartureMinute'] > $a['DepartureMinute'] || $b['ArrivalMinute'] < $a['ArrivalMinute'] || $b['TransferCount'] < $a['TransferCount'];
            $tie = $trunk === null ? $k < $i : ($trunk[$k] > $trunk[$i] || ($trunk[$k] === $trunk[$i] && $k < $i));
            if ($ge && ($gt || $tie)) {
                continue 2;
            }
        }
        $keep[] = $a;
    }
    return $keep;
}

/**
 * 4. 繞遠：行車時間超過最短那個的 1.5 倍再多 30 分算慢（_slow）。$filter＝true 時轉乘又不比最短那個少的不列（指定路由時照列）；
 * 轉乘比較少而留下的（例如高鐵為主時的臺鐵直達），依抵達、行車時間、出發排序時一律排在其他方案後面。
 * 回傳 [留下的方案, 行車時間最短的方案（沒有方案時 null）, 慢的門檻分鐘]
 */
function appJourneySlowMark(array $keep, $filter)
{
    $short = null;
    $slowOver = INF;
    if ($keep) {
        $short = $keep[0];
        foreach ($keep as $j) {
            if ([$j['TravelMinutes'], $j['TransferCount']] < [$short['TravelMinutes'], $short['TransferCount']]) {
                $short = $j;
            }
        }
        $slowOver = $short['TravelMinutes'] * 1.5 + 30;
        if ($filter) {
            $keep = array_values(array_filter($keep, function ($j) use ($short, $slowOver) {
                return $j['TravelMinutes'] <= $slowOver || $j['TransferCount'] < $short['TransferCount'];
            }));
        }
    }
    foreach ($keep as &$j) {
        $j['_slow'] = $j['TravelMinutes'] > $slowOver;
    }
    unset($j);
    return [$keep, $short, $slowOver];
}

/** 5. 城際多樣性保底：各排除條件下最快的方案（從全部方案與 RAPTOR 的方案挑，不受互不支配與繞遠篩選影響）。回傳 標籤 => 方案 */
function appJourneyDiverse(array $all, array $raptor, array $diversity, callable $repCmp)
{
    $diverse = [];
    foreach ($diversity as $tag => $mx) {
        $cands = array_values(array_filter($all, function ($j) use ($mx) { return appJourneyAllowed($j, $mx); }));
        if (($raptor[$mx] ?? null) !== null && !appJourneyCovered($cands, $raptor[$mx], $mx)) {
            $cands[] = $raptor[$mx];   // 基本演算法沒有同樣好的：用 RAPTOR 的班次
        }
        usort($cands, $repCmp);
        if ($cands) {
            $diverse[$tag] = $cands[0];
        }
    }
    return $diverse;
}

/** 轉乘不超過 $max 次的方案；null＝不限 */
function appJourneysWithin(array $list, $max)
{
    return $max === null ? $list : array_values(array_filter($list, function ($j) use ($max) { return $j['TransferCount'] <= $max; }));
}

/**
 * 5. 各走法類別（appJourneyCategory：主要運具）最快的一班（使用者規則 2026-11：併入 search_time 的優點）：$keep 裡沒有這一類時附上，
 * 呼叫端標 CategoryPick（例如臺北→中壢「機捷到老街溪走過去」被臺鐵淘汰掉，仍列一班當參考）。
 * 行車時間超過最短的 2 倍再加 60 分、轉乘又不比它少的不附。$kept＝已列入的 _sig。回傳要附上的方案（已標 _slow）
 */
function appJourneyCategoryPicks(array $keep, array $all, array $kept, $short, $slowOver, callable $repCmp)
{
    if ($short === null) {
        return [];
    }
    $have = [];
    foreach ($keep as $j) {
        $have[appJourneyCategory($j)[0]] = true;
    }
    $catBest = [];
    foreach ($all as $j) {
        $ck = appJourneyCategory($j)[0];
        if (!isset($have[$ck]) && (!isset($catBest[$ck]) || $repCmp($j, $catBest[$ck]) < 0)) {
            $catBest[$ck] = $j;
        }
    }
    $catOver = $short['TravelMinutes'] * 2 + 60;
    $out = [];
    foreach ($catBest as $j) {
        if (!isset($kept[$j['_sig']]) && ($j['TravelMinutes'] <= $catOver || $j['TransferCount'] < $short['TransferCount'])) {
            $j['_slow'] = $j['TravelMinutes'] > $slowOver;
            $out[] = $j;
        }
    }
    return $out;
}

/**
 * 6. search_time 的最少轉乘、最短行車時間：只在接近查詢時刻的班次（$cand）裡挑（使用者規則 2026-11）。
 * 出發時刻模式＝$first（這個條件最早到達的那班）出發之後 QUERY_NEAR_RANGE_MINUTES 分鐘內出發的，
 * 抵達時刻模式＝最晚出發那班（$first）的抵達時刻之前 QUERY_NEAR_RANGE_MINUTES 分鐘內抵達的；0＝不限。$first 本身一定算在內。回傳 [最少轉乘, 最短行車時間]
 */
function appJourneyNearPicks(array $cand, array $first, $back)
{
    $nearMin = max(0, (int) QUERY_NEAR_RANGE_MINUTES);
    $near = $cand;
    if ($nearMin > 0) {
        // 出發時刻模式以最早到達那班的出發時刻為起點（不用所有班次裡最早出發的：轉乘多、慢的走法常有比較早出發的一班，會把範圍拉早）；
        // 抵達時刻模式對稱，以最晚出發那班的抵達時刻為起點（使用者規則 2026-11：不用所有班次裡最晚抵達的，轉乘多、慢的走法晚到會把範圍拉晚）
        $edge = $back ? $first['ArrivalMinute'] : $first['DepartureMinute'];
        $near = array_filter($cand, function ($j) use ($back, $edge, $nearMin, $first) {
            return $j['_sig'] === $first['_sig'] || ($back ? $j['ArrivalMinute'] >= $edge - $nearMin : $j['DepartureMinute'] <= $edge + $nearMin);
        });
    }
    $fewest = null;
    $shortest = null;
    $cheapest = null;
    // 最便宜（分段票價合計；同價取到達早、抵達時刻模式取出發晚，再取轉乘少）；全部查不到票價時為 null
    $fareKey = function ($j) use ($back) { return [$j['Fare']['Total'], $back ? -$j['DepartureMinute'] : $j['ArrivalMinute'], $j['TransferCount']]; };
    foreach ($near as $j) {
        $j = appFareAttach($j);
        if ($j['Fare']['Total'] !== null && ($cheapest === null || $fareKey($j) < $fareKey($cheapest))) {
            $cheapest = $j;
        }
        if ($fewest === null || ($back ? [$j['TransferCount'], -$j['DepartureMinute'], $j['ArrivalMinute']] < [$fewest['TransferCount'], -$fewest['DepartureMinute'], $fewest['ArrivalMinute']]
                                       : [$j['TransferCount'], $j['ArrivalMinute'], -$j['DepartureMinute']] < [$fewest['TransferCount'], $fewest['ArrivalMinute'], -$fewest['DepartureMinute']])) {
            $fewest = $j;
        }
        if ($shortest === null || [$j['TravelMinutes'], $j['TransferCount'], $back ? -$j['DepartureMinute'] : $j['ArrivalMinute']]
                                  < [$shortest['TravelMinutes'], $shortest['TransferCount'], $back ? -$shortest['DepartureMinute'] : $shortest['ArrivalMinute']]) {
            $shortest = $j;
        }
    }
    return [$fewest, $shortest, $cheapest];
}

/**
 * 6. search_time：不列整個時段，只留各組合條件最接近時刻的那班——每個走法類別、每個排除條件最早到達（抵達時刻模式：最晚出發）的一班，
 * 加上每個排除條件（使用者的、再加上保底的 $diversity）接近時刻的最少轉乘、最短行車時間（前端只帶一個時間時的第一頁；
 * 使用者規則 2026-11：旅客一目了然搭或不搭高鐵、臺鐵對號在各種排序下的最佳選擇）。
 * 回傳 [留下的方案（每一班都是某個組合條件的代表，不另外往後排）, 三個排序的代表 標籤 => _sig, 一定要列出的 _sig => true]
 */
function appJourneyPickAt(array $all, array $diverse, array $diversity, $back, callable $repCmp)
{
    $pool = $all;
    foreach ($diverse as $j) {
        $pool[] = $j;
    }
    $sel = [];
    $first = null;
    $catBestAll = [];
    foreach ($pool as $j) {
        if ($first === null || $repCmp($j, $first) < 0) {
            $first = $j;
        }
        $ck = appJourneyCategory($j)[0];
        if (!isset($catBestAll[$ck]) || $repCmp($j, $catBestAll[$ck]) < 0) {
            $catBestAll[$ck] = $j;
        }
    }
    $sel[$first['_sig']] = $first;
    foreach ($diverse as $j) {
        $sel[$j['_sig']] = $j;
    }
    // 使用者條件的最少轉乘、最短行車時間的第一名也一定附上：前端在最早到達（抵達時刻模式：最晚出發）、最少轉乘、最短行車時間之間切換排序時不必重新查詢
    list($fewest, $shortest, $cheapest) = appJourneyNearPicks($pool, $first, $back);
    $sel[$fewest['_sig']] = $fewest;
    $sel[$shortest['_sig']] = $shortest;
    if ($cheapest !== null) {
        $sel[$cheapest['_sig']] = $cheapest;
    }
    $shortAt = null;
    foreach ($catBestAll + $sel as $j) {
        if ($shortAt === null || [$j['TravelMinutes'], $j['TransferCount']] < [$shortAt['TravelMinutes'], $shortAt['TransferCount']]) {
            $shortAt = $j;
        }
    }
    foreach ($catBestAll as $j) {
        if (!isset($sel[$j['_sig']]) && ($j['TravelMinutes'] <= $shortAt['TravelMinutes'] * 2 + 60 || $j['TransferCount'] < $shortAt['TransferCount'])) {
            $sel[$j['_sig']] = $j;
        }
    }
    // 保底的各排除條件（不搭對號、不搭高鐵、都不搭）也各附上接近時刻的最少轉乘、最短行車時間：接近範圍以該條件最早到達（最晚出發）的那班為起點。
    // 一定列出（不受 limit 截掉），不另外加標籤（從方案搭的運具就看得出條件）
    $must = [];
    foreach (array_unique(array_values($diversity)) as $mx) {
        $cand = array_values(array_filter($pool, function ($j) use ($mx) { return appJourneyAllowed($j, $mx); }));
        if (!$cand) {
            continue;
        }
        $mFirst = null;
        foreach ($cand as $j) {
            if ($mFirst === null || $repCmp($j, $mFirst) < 0) {
                $mFirst = $j;
            }
        }
        foreach (array_slice(appJourneyNearPicks($cand, $mFirst, $back), 0, 2) as $j) {   // 保底條件只附最少轉乘、最短行車時間
            if (!isset($sel[$j['_sig']])) {
                $sel[$j['_sig']] = $j;
                $must[$j['_sig']] = true;
            }
        }
    }
    $keep = [];
    foreach ($sel as $j) {
        $j['_slow'] = false;
        $keep[] = $j;
    }
    // 最便宜（Cheapest）不在這裡指定代表：由 appJourneyBest 從最後列出的班次裡挑票價最低的（Melix 2026-12：「省」是最便宜排序的第一名，
    // 同價的都標；接近時刻的最便宜那班仍附上當候選，但比它便宜、因其他保底列出的班次（例如只搭區間車最快）才是最便宜）
    return [$keep, ['Fastest' => $first['_sig'], 'FewestTransfers' => $fewest['_sig'], 'ShortestTime' => $shortest['_sig']], $must];
}

/** 7. 排序方式（sort 參數；late＝抵達時刻模式、末班沒給 sort 時）：最少轉乘以外，慢的方案（_slow）排在後面 */
function appJourneySortCmp()
{
    static $cmp = null;
    return $cmp ?? ($cmp = [
        'arrival'   => function ($a, $b) { return [$a['_slow'] ?? false, $a['ArrivalMinute'], $a['TransferCount'], -$a['DepartureMinute']] <=> [$b['_slow'] ?? false, $b['ArrivalMinute'], $b['TransferCount'], -$b['DepartureMinute']]; },
        'transfers' => function ($a, $b) { return [$a['TransferCount'], $a['ArrivalMinute']] <=> [$b['TransferCount'], $b['ArrivalMinute']]; },
        'duration'  => function ($a, $b) { return [$a['_slow'] ?? false, $a['TravelMinutes'], $a['TransferCount'], $a['DepartureMinute']] <=> [$b['_slow'] ?? false, $b['TravelMinutes'], $b['TransferCount'], $b['DepartureMinute']]; },
        // 出發由晚到早（轉乘少、到達早的優先）
        'late'      => function ($a, $b) { return [$a['_slow'] ?? false, -$a['DepartureMinute'], $a['TransferCount'], $a['ArrivalMinute']] <=> [$b['_slow'] ?? false, -$b['DepartureMinute'], $b['TransferCount'], $b['ArrivalMinute']]; },
        // 最便宜：分段票價加總由低到高（查不到票價的排最後），同價時到達早、轉乘少的優先；不看慢不慢（便宜的常常正是慢的）。
        // 方案要先有 Fare（appFareAttach）
        'fare'      => function ($a, $b) { return [$a['Fare']['Total'] === null, $a['Fare']['Total'], $a['ArrivalMinute'], $a['TransferCount'], -$a['DepartureMinute']] <=> [$b['Fare']['Total'] === null, $b['Fare']['Total'], $b['ArrivalMinute'], $b['TransferCount'], -$b['DepartureMinute']]; },
    ]);
}

/**
 * 7. 標籤的代表方案（標籤 => _sig）：最早到達、最短行車時間、最少轉乘（慢的方案不會拿到前兩個），以及各排除條件的保底。
 * 保底跟整體的代表方案是同一個方案時不另外標（例如使用者已勾不搭高鐵時，不搭高鐵最快的常常就是它）；
 * 整體的代表方案與保底用同一種挑法：出發時刻模式＝最早到達（Fastest）；抵達時刻模式＝最晚出發（全部方案依 $repCmp 排第一的）
 */
function appJourneyBest(array $keep, array $all, array $diverse, $back, callable $repCmp)
{
    $cmp = appJourneySortCmp();
    $best = [];
    foreach (['Fastest' => 'arrival', 'ShortestTime' => 'duration', 'FewestTransfers' => 'transfers', 'Cheapest' => 'fare'] as $tag => $s) {
        $tmp = $keep;
        usort($tmp, $cmp[$s]);
        // 最便宜：全部查不到票價時不標
        if ($tmp && ($s !== 'fare' || $tmp[0]['Fare']['Total'] !== null)) {
            $best[$tag] = $tmp[0]['_sig'];
        }
    }
    $refSig = $best['Fastest'] ?? null;
    if ($back && $all) {
        $tmp = $all;
        usort($tmp, $repCmp);
        $refSig = $tmp[0]['_sig'];
    }
    foreach ($diverse as $tag => $j) {
        if ($j['_sig'] !== $refSig) {
            $best[$tag] = $j['_sig'];
        }
    }
    return $best;
}

/** 7. 取前 limit 個（$keep 已排序）；之外各標籤的代表方案、走法類別保底、search_time 各排除條件的代表（$extraSigs：_sig => true）也一定附上，接在後面 */
function appJourneyShown(array $keep, array $best, array $extraSigs, $limit)
{
    $shown = array_slice($keep, 0, $limit);
    $sigs = array_flip(array_column($shown, '_sig'));
    foreach ($keep as $j) {
        if ((in_array($j['_sig'], $best, true) || isset($extraSigs[$j['_sig']])) && !isset($sigs[$j['_sig']])) {
            $shown[] = $j;
            $sigs[$j['_sig']] = true;
        }
    }
    return $shown;
}

/**
 * 7. 標籤：$best（標籤 => _sig）命中的方案帶該標籤，不轉乘的加 Direct（Tags）。回傳 picks（標籤 => 代表方案在清單裡的位置）。
 * 排序類的標籤（APP_JOURNEY_TIE_TAGS）並列最佳的也都標（同 JR 東日本 app，Melix 2026-12）：清單裡主要指標和代表方案相同的方案
 * 也帶這個標籤，例如三班都 15:48 到就三班都標 Fastest；picks 仍只指向代表方案。
 * $fastestKey：Fastest 的主要指標，最早到達＝ArrivalMinute；代表方案是最晚出發時（search_time、full_search 的抵達時刻模式）＝DepartureMinute
 */
function appJourneyTag(array &$keep, array $best, $fastestKey = 'ArrivalMinute')
{
    $picks = [];
    $tie = [];   // 標籤 => 代表方案的主要指標
    foreach ($keep as $j) {
        foreach ($best as $tag => $sig) {
            if ($sig === $j['_sig'] && isset(APP_JOURNEY_TIE_TAGS[$tag])) {
                $tie[$tag] = appJourneyTieValue($j, $tag, $fastestKey);
            }
        }
    }
    foreach ($keep as $i => &$j) {
        $tags = [];
        foreach ($best as $tag => $sig) {
            if ($sig === $j['_sig']) {
                $tags[] = $tag;
                $picks[$tag] = $i;
            } elseif (isset($tie[$tag]) && $tie[$tag] !== null && appJourneyTieValue($j, $tag, $fastestKey) === $tie[$tag]) {
                $tags[] = $tag;
            }
        }
        if ($j['TransferCount'] === 0) {
            $tags[] = 'Direct';
        }
        $j['Tags'] = $tags;
    }
    unset($j);
    return $picks;
}

/** 並列最佳也標的排序類標籤 => 主要指標（Fastest 的指標由 appJourneyTag 的 $fastestKey 決定） */
const APP_JOURNEY_TIE_TAGS = [
    'Fastest'         => null,
    'ShortestTime'    => 'TravelMinutes',
    'FewestTransfers' => 'TransferCount',
    'Cheapest'        => 'Fare',
];

/** 方案在某個排序類標籤的主要指標（票價：分段票價合計，查不到為 null） */
function appJourneyTieValue(array $j, $tag, $fastestKey)
{
    $key = APP_JOURNEY_TIE_TAGS[$tag] ?? $fastestKey;
    if ($key === 'Fare') {
        return $j['Fare']['Total'] ?? null;
    }
    return $j[$key] ?? null;
}

/** 7. 方案輸出前的最後一步：走法類別（Category、CategoryName）＋ $add，去掉內部欄位，依 $withStops 帶途中各站時刻 */
function appJourneyFinal(array &$d, array $j, $withStops, array $add = [])
{
    list($j['Category'], $j['CategoryName']) = appJourneyCategory($j);
    $j = appFareAttach($j);
    $j += $add;
    unset($j['_sig'], $j['_slow'], $j['_raptor']);
    return appJourneyStops($d, $j, $withStops);
}

/** 7. journeys 回應的 data */
function appJourneysData(array $m, $from, $to, array $keep, array $picks, $mode)
{
    return [
        'From' => ['StationUID' => $from, 'StationName' => $m['names'][$from] ?? null],
        'To' => ['StationUID' => $to, 'StationName' => $m['names'][$to] ?? null],
        'count' => count($keep), 'picks' => (object) $picks, 'tags' => APP_JOURNEY_TAGS, 'journeys' => $keep,
        'note' => $keep ? null : ($mode === 'first' || $mode === 'last' ? '這一天找不到可到達的方案' : '這個時段找不到可到達的方案'),
    ];
}

/** journeys 的計算（管線見上方說明）。$q：from、to、extra、week、date、mode、start、end（分鐘）、sort、limit、opt（找路參數）、fixed（指定路由）、stops、pickAt、until（選填，見 appTick）。回傳 [data, meta] */
function appJourneysCompute(array $q)
{
    extract($q);
    $fixed = $q['fixed'] ?? null;
    $until = $q['until'] ?? null;
    $withStops = !empty($q['stops']);
    $m = appModel();
    $back = $mode === 'arrive' || $mode === 'last';
    $t0 = microtime(true);
    appTick($until);
    // 1. 基本演算法：路由 × 每段時刻表串接（同一個路由代碼只串一次）
    $routes = [];
    foreach ($fixed ?? appCoreRoutesCached($m, $from, $to, $opt) as $r) {
        $routes[$r['route']] = $r;
    }
    // 生活圈內的多元性保底（appLocalDivRoutes：最短距離、轉乘樞紐）：要保底的路由，清單沒有的最短距離路線補進去一起串接。指定路由、經由時不套用
    $localDiv = $fixed === null && empty(($q['opt'] ?? [])['via']) ? appLocalDivRoutes($m, $from, $to, $routes, ($q['opt'] ?? [])['max_transfers'] ?? null) : [];
    // 串接時依條件分開做互不支配：使用者的條件再加上不搭對號、不搭高鐵、都不搭（保底與旅客模式各條件的候選）
    $modes = array_values(array_unique([$extra, $extra | 1, $extra | 2, $extra | 3]));
    // RAPTOR 直接在時刻上搜尋、不經過路由，套不上「經由某站」（via）：指定 via 時不跑（與路網主幹相同），只用符合條件的路由
    $ropt = $q['opt'] ?? [];
    $raptorOn = $fixed === null && empty($ropt['via']) && appRoutesIntercity($routes);
    // 時段跨營運日（appServicePieces，例如 03:00～06:00＝前一天營運日的 27:00～27:59＋當天 04:00～06:00）：每個營運日各查一段，
    // 換到同一條時間軸（$q['pieces'] 的位移分鐘）後合併，接著的篩選、排序、標籤一起做。沒給 pieces＝只查 $week 這一天
    $pieces = $q['pieces'] ?? [[$week, $start, $end, 0]];
    $all = [];
    $raptor = [];
    $diversity = [];
    $raptorSec = 0;
    $repCmp0 = appJourneyRepCmp($back, false);
    foreach ($pieces as list($pw, $ps, $pe, $off)) {
        $d = &appRouterData($pw);
        $pall = array_values(appJourneysFromRoutes($d, $routes, $extra, $back, $ps, $pe, $pw, $pn, $fixed === null ? $modes : null, $until));
        // 找路由時已經擋過最多轉乘次數；同一條線沒有直達車、排班次時中途多換一次的，這裡再擋（指定路由時照列）
        $pall = $fixed === null ? appJourneysWithin($pall, $ropt['max_transfers'] ?? null) : $pall;
        // 2. 補充演算法 RAPTOR（只在路由經過臺鐵或高鐵時；3. 去重複在加入時做）
        $tr0 = microtime(true);
        // search_time 的 RAPTOR 不受時段限制（deadline 校驗）：出發時刻模式比第一班車更早到的、抵達時刻模式比已找到的更晚出發的組合一律要找到
        list($praptor, $diversity) = $raptorOn ? appJourneyRaptorSupplement($d, $pall, $from, $to, $pw, $back, $ps, $pe, $extra, !empty($q['pickAt']), $ropt['max_transfers'] ?? null, $until) : [[], []];
        $raptorSec += microtime(true) - $tr0;
        appMemoryRoom($d);
        unset($d);
        if (count($pieces) > 1) {
            $mark = function ($j) use ($pw, $off) {
                $j = appJourneyShift($j, $off);
                $j['_sig'] .= '@' . $pw;
                return $j + ['_week' => $pw, '_off' => $off];
            };
            $pall = array_map($mark, $pall);
            $praptor = array_map(function ($j) use ($mark) { return $j === null ? null : $mark($j); }, $praptor);
        }
        $all = array_merge($all, $pall);
        foreach ($praptor as $mx => $rj) {
            if (!isset($raptor[$mx]) || ($rj !== null && $repCmp0($rj, $raptor[$mx]) < 0)) {
                $raptor[$mx] = $rj;
            }
        }
    }
    $raptorSec = round($raptorSec, 3);
    // 研究模式（不是 search_time）只列時段內的班次（使用者規則 2026-11）：出發時刻模式出發時刻在時段內、抵達時刻模式抵達時刻在時段內。
    // RAPTOR 補充的抵達時刻模式往前找最晚出發的一班，可能找到時段開始前就抵達的；旅客模式（search_time）才盡可能提供班次（首末班、時段外的最佳解）
    if (empty($q['pickAt']) && $fixed === null) {
        $inWin = function ($j) use ($back, $start, $end) {
            $t = $back ? $j['ArrivalMinute'] : $j['DepartureMinute'];
            return $t >= $start && $t <= $end;
        };
        $all = array_values(array_filter($all, $inWin));
        foreach ($raptor as $mx => $rj) {
            if ($rj !== null && !$inWin($rj)) {
                $raptor[$mx] = null;
            }
        }
    }
    // 4. 篩選：互不支配（指定路由時全部保留）、繞遠
    $keep = $fixed !== null ? $all : appJourneyPareto($all, array_map('appJourneyTrunkMinutes', $all));
    list($keep, $short, $slowOver) = appJourneySlowMark($keep, $fixed === null);
    // 5. 保底：各排除條件最快的一定列入；各走法類別最快的附上（CategoryPick）
    $repCmp = appJourneyRepCmp($back);
    $diverse = appJourneyDiverse($all, $raptor, $diversity, $repCmp);
    $kept = array_flip(array_column($keep, '_sig'));
    foreach ($diverse as $j) {
        if (!isset($kept[$j['_sig']])) {
            $j['_slow'] = $j['TravelMinutes'] > $slowOver;
            $keep[] = $j;
            $kept[$j['_sig']] = true;
        }
    }
    $catPick = [];
    if ($fixed === null && $keep) {
        foreach (appJourneyCategoryPicks($keep, $all, $kept, $short, $slowOver, $repCmp) as $j) {
            $keep[] = $j;
            $kept[$j['_sig']] = true;
            $catPick[$j['_sig']] = true;
        }
    }
    // 6. search_time：只留各組合條件最接近時刻的那班
    $at = !empty($q['pickAt']) && $all ? appJourneyPickAt($all, $diverse, $diversity, $back, $repCmp) : null;
    if ($at !== null) {
        $keep = $at[0];
        $catPick = [];
    }
    // 生活圈內的多元性保底：每條保底路由最好的一班（研究模式在時段內、旅客模式最接近時刻）一定列出，帶 LocalPick
    $localPick = [];
    $kept = array_flip(array_column($keep, '_sig'));
    foreach (appLocalDivPicks($all, $localDiv, $repCmp) as $sig => list($j, $kind)) {
        $localPick[$sig] = $kind;
        if (!isset($kept[$sig])) {
            $j['_slow'] = $at === null && $j['TravelMinutes'] > $slowOver;
            $keep[] = $j;
            $kept[$sig] = true;
        }
    }
    // 7. 排序、標籤、輸出（search_time：各排序的代表就是選進來的第一名）；最便宜的標籤與排序要先有分段票價
    $keep = array_map('appFareAttach', $keep);
    $best = appJourneyBest($keep, $all, $diverse, $back, $repCmp);
    foreach ($at[1] ?? [] as $tag => $sig) {
        $best[$tag] = $sig;
    }
    usort($keep, appJourneySortCmp()[$sort]);
    $keep = appJourneyShown($keep, $best, $catPick + ($at[2] ?? []) + $localPick, $limit);
    $raptorAdded = array_values(array_map(function ($j) { return $j['DepartureTime'] . '→' . $j['ArrivalTime']; },
        array_filter($keep, function ($j) { return !empty($j['_raptor']); })));
    // search_time 的抵達時刻模式：Fastest 是最晚出發的那班（appJourneyPickAt 用 $repCmp 挑），並列依出發時刻
    $picks = appJourneyTag($keep, $best, $at !== null && $back ? 'DepartureMinute' : 'ArrivalMinute');
    foreach ($keep as &$j) {
        appTick($until);
        // Week＝這班所屬的營運日（星期），查車次停靠站（app_train/stops）要帶這一天
        $jw = $j['_week'] ?? $week;
        $off = $j['_off'] ?? 0;
        unset($j['_week'], $j['_off']);
        $d = &appRouterData($jw);
        $j = appJourneyFinal($d, $j, $withStops, ['Week' => $jw] + (isset($catPick[$j['_sig']]) ? ['CategoryPick' => true] : [])
                                                        + (isset($localPick[$j['_sig']]) ? ['LocalPick' => $localPick[$j['_sig']]] : []));
        unset($d);
        if ($off && $withStops) {
            foreach ($j['Legs'] as &$l) {
                if (isset($l['StopTimes'])) {
                    $l['StopTimes'] = appJourneyShift($l['StopTimes'], $off);
                }
            }
            unset($l);
        }
    }
    unset($j);
    return [appJourneysData($m, $from, $to, $keep, $picks, $mode),
        ['week' => $week, 'weekday' => FINDER_WEEKDAYS[$week], 'date' => $date, 'mode' => $mode]
       + appTimeWindowMeta($back ? 'arr' : 'dep', $start, $end)
       + ($back ? ['arrive_from' => appHM($start), 'arrive' => appHM($end)] : ['depart' => appHM($start)])
       + ['sort' => $sort]
       + appExtraInfo($extra) + ['routes' => count($routes), 'routesUnique' => count(array_unique(array_map(function ($r) { return $r['route'] . '|' . ($r['Supplement'] ?? ''); }, $routes)))]
       + (appTrunkMeta() ? ['trunk' => appTrunkMeta()] : []) + ($fixed !== null ? ['fixed' => true] : [])
       + ($diversity ? ['diversity' => array_keys($diverse)] : [])
       + ($raptorOn ? ['raptor' => ['seconds' => $raptorSec, 'added' => $raptorAdded]] : [])
       + ['seconds' => round(microtime(true) - $t0, 3)]];
}

// ================================================================
// search_time：一個時刻、最快的各種走法（使用者規則 2026-11 需求二）

/**
 * journeys?search_time=HH:MM[&by=dep|arr]：只給一個時刻（使用者規則 2026-11：前端只帶一個時間時，第一頁像 ekitan、jorudan 一樣列出
 * A 到 B 各種走法裡最接近這個時刻的那幾班）。內部就是一般查詢（appJourneysCompute）：
 *   by=dep（預設）：時段＝這個時刻起系統最長查詢區間，挑各組合條件下最早到達的那班；
 *   by=arr：時段＝這個時刻往前系統最長查詢區間（抵達時刻在時段內），挑各組合條件下最晚出發的那班。
 * 組合條件＝每個走法類別（appJourneyCategory：主要運具，臺鐵再分對號、區間與路線）＋每個排除條件（extra 再加 0～3）。
 * 最少轉乘、最短行車時間的代表只在接近時刻的 QUERY_NEAR_RANGE_MINUTES 分鐘內挑。
 * week（或 date）＋search_time 是標準時間：星期三 02:00＝星期二營運日的 26:00（appServicePieces），時段跨過 04:00 時兩個營運日都查；
 * 這個時刻查不到班次時往後（by=dep）找到首班車、往前（by=arr）找到末班車，可以跨營運日，meta 帶 base、base_time（標準時間）、base_week。
 * 方案的 Week＝它所屬的營運日；meta 的 service_week＝方案時刻所在的營運日（前一天深夜的班次寫 00:00～03:59）
 * 不能和 start、end、depart、arrive、first、last、routes 一起用。回應格式與 journeys 相同（方案帶 Category、CategoryName）
 */
function appTripJourneysAt($from, $to, $extra, $week, $date)
{
    $conflict = array_values(array_filter(['start', 'end', 'depart', 'arrive', 'first', 'last', 'routes'], function ($p) { return appParam($p) !== null; }));
    if ($conflict) {
        appFail(40020, ['param' => implode(',', $conflict), 'detail' => 'search_time 只給一個時刻，不能再給時段（start、end）、first、last 或 routes']);
    }
    $by = appParamChoice('by', ['dep', 'arr', 'departure', 'arrival'], 'dep');
    $back = $by === 'arr' || $by === 'arrival';
    $time = appParamTime('search_time');
    $sort = appParamChoice('sort', ['arrival', 'transfers', 'duration', 'fare'], $back ? 'late' : 'arrival');
    $limit = appParamInt('limit', APP_JOURNEYS_LIMIT_DEFAULT, 1, APP_JOURNEYS_LIMIT_MAX);
    $opt = ['extra' => $extra, 'max_transfers' => appParam('max_transfers') !== null ? appParamInt('max_transfers', null, 0, APP_MAX_TRANSFERS_MAX) : null,
            'via' => appParam('via') !== null ? appStationParam('via') : null, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true];   // 與 journeys 相同（共用路由快取）
    $stops = appParamInt('stops', 1, 0, 1) === 1;
    list($data, $meta) = appJourneysAtCompute(compact('from', 'to', 'extra', 'week', 'date', 'back', 'time', 'sort', 'limit', 'opt', 'stops'));
    appSend($data, $meta);
}

/**
 * search_time 的計算（journeys 與 app_trip/plan 共用，規則見 appTripJourneysAt）。$q：from、to、extra、week、date、
 * back（true＝以抵達為準）、time（分鐘）、sort、limit、opt（appCoreRoutes 的選項）、stops，until（選填）：算到這個時刻還沒好就丟 AppTimeout。回傳 [data, meta]
 */
function appJourneysAtCompute(array $q)
{
    list('from' => $from, 'to' => $to, 'extra' => $extra, 'week' => $week, 'date' => $date, 'back' => $back, 'time' => $time,
         'sort' => $sort, 'limit' => $limit, 'opt' => $opt, 'stops' => $stops) = $q;
    $until = $q['until'] ?? null;
    $span = appTimeWindowSpan() ?? (APP_SERVICE_DAY_END - APP_SERVICE_DAY_START);
    $mode = $back ? 'arrive' : 'depart';
    $fixed = null;
    $pickAt = true;
    // search_time 是標準時間（使用者規則 2026-11）：星期三 02:00＝星期二營運日的 26:00，由 appServicePieces 換算到對應營運日的班次；
    // 時段跨過 04:00 時前一天深夜與當天清晨兩個營運日都查。24:00 以後的寫法照舊是 week 這一天營運日的深夜
    $run = function ($rs, $re) use ($from, $to, $extra, $week, $date, $mode, $sort, $limit, $opt, $fixed, $stops, $pickAt, $until) {
        $p = appServicePieces($week, $rs, $re);
        list($pieces, $axis) = appServiceAxis($p, $rs);
        $aw = (($week + $axis) % 7 + 7) % 7;
        // 時間軸那一天的時段（appJourneysCompute 的 start、end 只用於 meta，下面換成標準時間）
        list($start, $end) = [$rs - $axis * 1440, $re - $axis * 1440];
        list($data, $meta) = appJourneysCompute(['week' => $aw] + compact('from', 'to', 'extra', 'date', 'mode', 'start', 'end', 'sort', 'limit', 'opt', 'fixed', 'stops', 'pickAt', 'pieces', 'until'));
        return [$data, $meta, $aw, $axis];
    };
    $at = $time;
    $win = function ($t) use ($back, $span) { return $back ? [$t - $span, $t] : [$t, $t + $span]; };
    list($rs, $re) = $win($at);
    list($data, $meta, $aw, $axis) = $run($rs, $re);
    $base = [];
    // 時段內最早出發（抵達時刻模式：最晚抵達）那班的實際分鐘（相對於 week 00:00），時段內沒有班次回 null。
    // RAPTOR 不受時段限制，可能只找到時段外的班次：那不一定是首班（末班）車，不算
    $edgeIn = function (array $js, $axis, $rs, $re) use ($back) {
        if (!$js) {
            return null;
        }
        $e = $axis * 1440 + ($back ? max(array_column($js, 'ArrivalMinute')) : min(array_column($js, 'DepartureMinute')));
        return $e >= $rs && $e <= $re ? $e : null;
    };
    $edge = null;
    if ($edgeIn($data['journeys'], $axis, $rs, $re) === null) {
        // 這個時刻沒有可搭的班次（例如深夜沒車）：出發時刻模式往後一段一段找到首班車（出發站最早能出發、真的到得了的那班），
        // 抵達時刻模式往前一段一段找到末班車（抵達站最晚能抵達的那班），可以跨到下一個（前一個）營運日，例如星期三 02:00 出發＝星期三的首班車、
        // 02:00 抵達＝星期二深夜的末班車。用實際的路由查詢推算首末班，比只看車站時刻表準（車站末班車之後可能已經接不上轉乘）
        $sec = $meta['seconds'];
        for ($step = 1; $step * $span < 1440 + $span && $edge === null; $step++) {
            list($rs2, $re2) = $win($back ? $at - $step * $span : $at + $step * $span);
            list($data2, $meta2, $aw2, $axis2) = $run($rs2, $re2);
            $sec += $meta2['seconds'];
            $edge = $edgeIn($data2['journeys'], $axis2, $rs2, $re2);
        }
        if ($edge !== null) {
            // 再以首班車出發（末班車抵達）的時刻為查詢時刻查一次：上面那一段只涵蓋得到最早（最晚）的幾班
            list($rs3, $re3) = $win($edge);
            list($data3, $meta3, $aw3) = $run($rs3, $re3);
            $sec += $meta3['seconds'];
            list($data, $meta, $aw) = $data3['journeys'] ? [$data3, $meta3, $aw3] : [$data2, $meta2, $aw2];
            $meta['seconds'] = round($sec, 3);
            $ew = (($week + (int) floor($edge / 1440)) % 7 + 7) % 7;
            $base = ['base' => $back ? 'last' : 'first', 'base_time' => appHM((($edge % 1440) + 1440) % 1440), 'base_week' => $ew, 'base_weekday' => FINDER_WEEKDAYS[$ew]];
        }
    }
    // meta 的 week 是使用者給的星期（標準時間的那一天），service_week 是時間軸（方案的時刻）所在的營運日
    list($rs, $re) = $win($base ? $edge : $at);
    $std = function ($t) { return appHM((($t % 1440) + 1440) % 1440); };
    return [$data, array_merge($meta, appServiceMeta($week, $date, $aw) + ['start' => $std($rs), 'end' => $std($re)]
        + ($back ? ['arrive_from' => $std($rs), 'arrive' => $std($re)] : ['depart' => $std($rs)]))
        + ['search_time' => appHM($time % 1440), 'near_minutes' => max(0, (int) QUERY_NEAR_RANGE_MINUTES)] + $base];
}

/**
 * 走法類別（使用者規則 2026-11：路線、車種多元化）：依方案的主要運具（高鐵 > 臺鐵 > 行車時間最長的捷運）分類，
 * 臺鐵再分對號／區間與經過的路線。前後怎麼轉乘（捷運換哪條線到高鐵站）不另外分類。
 * 回傳 [代碼, 名稱]，例如 ['TRA:express:TRA-WL', '臺鐵對號（西部幹線）']、['THSR', '高鐵']、['TYMC', '桃園捷運']
 */
function appJourneyCategory(array $j)
{
    // 主要運具的優先順序：有搭高鐵＝高鐵；否則有搭臺鐵＝臺鐵（看臺鐵裡行車時間最長的一段）；都沒有＝行車時間最長的那段捷運。
    // 不能單看行車時間最長的一段：轉好幾次捷運到高鐵站時，捷運段可能比 20 分的高鐵段還長（台電大樓→興南）
    $main = null;
    $rank = function ($l) { return $l['System'] === 'THSR' ? 2 : ($l['System'] === 'TRA' ? 1 : 0); };
    foreach ($j['Legs'] as $l) {
        if ($l['Type'] === 'ride' && ($main === null || [$rank($l), $l['TravelMinutes'] ?? 0] > [$rank($main), $main['TravelMinutes'] ?? 0])) {
            $main = $l;
        }
    }
    if ($main === null) {
        return ['walk', '步行'];
    }
    $op = appSystemOperator($main['System']);
    if ($main['System'] !== 'TRA') {
        return [$op['Operator'], $op['OperatorName']];
    }
    $express = ($main['Class'] ?? APP_CLASS_LOCAL) === APP_CLASS_EXPRESS;
    $lines = [];
    $names = [];
    foreach ($main['Path'] ?? [] as $p) {
        $u = $p['LineUID'] ?? null;
        if ($u !== null && !isset($lines[$u])) {
            $lines[$u] = true;
            $names[] = $p['LineName']['Zh_tw'] ?? $u;
        }
    }
    return ['TRA:' . ($express ? 'express' : 'local') . ($lines ? ':' . implode('+', array_keys($lines)) : ''),
            $op['OperatorName'] . ($express ? '對號' : '區間') . ($names ? '（' . implode('、', $names) . '）' : '')];
}

// ================================================================
// full_search=1：時段內完全不漏（使用者規則 2026-11 需求一，研究工具）

/**
 * journeys?full_search=1（時段參數同 journeys：start、end、by，或 first、last）：把 extra 再加上 0～3 每個排除條件（全搭、不搭對號、
 * 不搭高鐵、只搭區間車）在時段內所有互不支配的方案都找出來，合成一份清單依 sort 排序。研究工具：公開，同一 IP
 * QUERY_FULL_SEARCH_IP_SECONDS 秒內最多 QUERY_FULL_SEARCH_IP_TIMES 次（執行標記 REQUEST_JOURNEYS__FULL_SEARCH_LIMIT_IP，queryLimitMark），最多算 APP_JOURNEY_FULL_SECONDS 秒。每個方案帶 Modes（在哪些排除條件下是互不支配的方案）與 Source（routes／raptor／both）
 */
function appTripJourneysFull($from, $to, $extra, $week, $date, $mode, $start, $end, array $axisMeta = [])
{
    if (appParam('full_search') !== '1') {
        appFail(40020, ['param' => 'full_search', 'detail' => '帶 1']);
    }
    if (appParam('routes') !== null || appParam('search_time') !== null) {
        appFail(40020, ['param' => 'full_search', 'detail' => 'full_search 不能和 routes、search_time 一起用']);
    }
    $back = $mode === 'arrive' || $mode === 'last';
    $sort = appParamChoice('sort', ['arrival', 'transfers', 'duration', 'fare'], $back ? 'late' : 'arrival');
    $limit = appParamInt('limit', 500, 1, 500);
    $opt = ['extra' => $extra, 'max_transfers' => appParam('max_transfers') !== null ? appParamInt('max_transfers', null, 0, APP_MAX_TRANSFERS_MAX) : null,
            'via' => appParam('via') !== null ? appStationParam('via') : null, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true];
    $stops = appParamInt('stops', 1, 0, 1) === 1;
    // 公開，用 IP 限制頻率（使用者規則 2026-11）：參數都檢查過才記執行標記（參數錯的不佔用次數），同一 IP QUERY_FULL_SEARCH_IP_SECONDS 秒內最多 QUERY_FULL_SEARCH_IP_TIMES 次（QUERY_LIMIT_MARKS）
    queryLimitMark('REQUEST_JOURNEYS__FULL_SEARCH_LIMIT_IP');
    list($data, $meta) = appJourneysFullCompute(compact('from', 'to', 'extra', 'week', 'date', 'mode', 'start', 'end', 'sort', 'limit', 'opt', 'stops'));
    appSend($data, array_merge($meta, $axisMeta));
}

/**
 * full_search 的計算。$q 同 appJourneysCompute（mode、start、end 是時段，分鐘）。回傳 [data, meta]
 *  1. 每個排除條件：原本的演算法（appCoreRoutes 依該條件找路由、串時段內所有班次）
 *  2. 每個排除條件：RAPTOR 掃整個時段——出發時刻模式從時段開始，每次從上一批最早出發的下一分鐘再找，直到時段結束；
 *     抵達時刻模式從「時段開始前就到得了的最晚出發」掃到時段結束（更早出發的一定被它淘汰）。每班再用固定路由倒回檢查，同時到達時取最晚出發
 *  3. 合在一起去重；每個排除條件各自在時段內做互不支配（出發不早、到達不晚、轉乘不多），留下的方案標上 Modes
 */
function appJourneysFullCompute(array $q)
{
    extract($q);
    @set_time_limit(APP_JOURNEY_FULL_SECONDS + 20);
    $m = appModel();
    $t0 = microtime(true);
    $deadline = $t0 + APP_JOURNEY_FULL_SECONDS;
    $back = $mode === 'arrive' || $mode === 'last';
    $d = &appRouterData($week);
    $masks = [];
    foreach ([0, 1, 2, 3] as $bits) {
        $masks[$extra | $bits] = true;
    }
    $masks = array_keys($masks);
    $pool = [];      // _sig => 方案
    $source = [];    // _sig => ['routes' => true, 'raptor' => true]
    $add = function (array $j, $src) use (&$pool, &$source) {
        appJourneyPoolAdd($pool, $j);
        $source[$j['_sig']][$src] = true;
    };
    $stopped = null;
    $stat = ['routes' => 0, 'routeJourneys' => 0, 'raptorRuns' => 0, 'raptorJourneys' => 0];
    // 1. 原本的演算法
    foreach ($masks as $mask) {
        $routes = appCoreRoutesCached($m, $from, $to, ['extra' => $mask] + $opt);
        $stat['routes'] += count($routes);
        foreach (appJourneysFromRoutes($d, $routes, $mask, $back, $start, $end, $week, $n) as $j) {
            $add($j, 'routes');
        }
        $stat['routeJourneys'] += $n;
    }
    $tRoutes = round(microtime(true) - $t0, 3);
    // 2. RAPTOR 掃整個時段
    transferLowerBounds($d, $to);
    transferLowerBounds($d, $from, true);
    $saved = $d['tripBan'] ?? null;
    try {
        foreach ($masks as $mask) {
            if ($stopped !== null) {
                break;
            }
            $d['tripBan'] = appRaptorBan($d, $week, $mask) ?: null;
            $scanEnd = $end * 60 + 59;
            if ($back) {
                // 時段開始前就到得了的最晚出發（各搭車班數取最早的那個）：比它早出發、班數不多的方案一定被它淘汰
                $floor = null;
                for ($k = 1; $k <= TRANSFER_MAX_TRIPS; $k++) {
                    $x = transferLatestDeparture($d, $from, $to, $start * 60 - 1, $k, max(0, $start * 60 - 8 * 3600));
                    if ($x !== null) {
                        $floor = $floor === null ? $x : min($floor, $x);
                    }
                }
                $t = $floor ?? max(0, $start * 60 - 8 * 3600);
            } else {
                $t = $start * 60;
            }
            $t = max($t, APP_SERVICE_DAY_START * 60);   // 營運日 04:00 以前出發搜尋不到任何方案（末班、抵達時刻模式往前推時）
            while ($t <= $scanEnd) {
                if (microtime(true) > $deadline) {
                    $stopped = 'time limit (' . APP_JOURNEY_FULL_SECONDS . ' s) at mode ' . $mask . ' ' . transferHM($t);
                    break;
                }
                $res = transferRaptor($d, $from, $to, $t);
                $stat['raptorRuns']++;
                $minDep = null;
                foreach ($res as $rj) {
                    if ($rj['_dep'] > $scanEnd) {
                        continue;
                    }
                    $minDep = $minDep === null ? $rj['_dep'] : min($minDep, $rj['_dep']);
                    $saveBan = $d['tripBan'];
                    $d['tripBan'] = null;   // 倒回檢查用串接（依 $mask 選班次），不用 RAPTOR 的排除
                    $j = appRaptorFixedLater($d, $rj, $week, $mask, $back ? null : $end);
                    $d['tripBan'] = $saveBan;
                    $j = $j ?? appRaptorJourneyOut($d, $rj, $week);
                    if (appJourneyAllowed($j, $mask)) {
                        $add($j, 'raptor');
                        $stat['raptorJourneys']++;
                    }
                }
                if ($minDep === null) {
                    break;   // 之後出發的都超過時段（或已經沒有車）
                }
                $t = max($t + 60, $minDep + 60);
            }
        }
    } finally {
        $d['tripBan'] = $saved;
    }
    $tRaptor = round(microtime(true) - $t0 - $tRoutes, 3);
    // 3. 每個排除條件各自在時段內做互不支配
    $inWindow = function ($j) use ($back, $start, $end) {
        $v = $back ? $j['ArrivalMinute'] : $j['DepartureMinute'];
        return $v >= $start && $v <= $end;
    };
    $all = array_values(array_filter($pool, $inWindow));
    $modesOf = [];
    foreach ($masks as $mask) {
        foreach (appJourneyPareto(array_values(array_filter($all, function ($j) use ($mask) { return appJourneyAllowed($j, $mask); }))) as $a) {
            $modesOf[$a['_sig']][] = $mask;
        }
    }
    $keep = array_values(array_filter($all, function ($j) use ($modesOf) { return isset($modesOf[$j['_sig']]); }));
    $cmp = appJourneySortCmp();   // 這裡的方案沒有 _slow（不分慢的方案）
    // 標籤：各排除條件最快（出發時刻模式＝最早到達，抵達時刻模式＝最晚出發）、最短行車時間、最少轉乘、直達
    $rep = appJourneyRepCmp($back, false);
    $best = [];
    foreach ($masks as $mask) {
        $c = array_values(array_filter($keep, function ($j) use ($mask, $modesOf) { return in_array($mask, $modesOf[$j['_sig']], true); }));
        usort($c, $rep);
        if (!$c) {
            continue;
        }
        $tag = $mask === $extra ? 'Fastest' : (APP_JOURNEY_MODE_TAGS[$mask & 3] ?? null);
        if ($tag !== null && ($tag === 'Fastest' || $c[0]['_sig'] !== ($best['Fastest'] ?? null))) {
            $best[$tag] = $c[0]['_sig'];
        }
    }
    $keep = array_map('appFareAttach', $keep);   // 最便宜的標籤與排序要先有分段票價
    foreach (['ShortestTime' => 'duration', 'FewestTransfers' => 'transfers', 'Cheapest' => 'fare'] as $tag => $s) {
        $tmp = array_values(array_filter($keep, function ($j) use ($extra, $modesOf) { return in_array($extra, $modesOf[$j['_sig']], true); }));
        usort($tmp, $cmp[$s]);
        if ($tmp && ($s !== 'fare' || $tmp[0]['Fare']['Total'] !== null)) {
            $best[$tag] = $tmp[0]['_sig'];
        }
    }
    usort($keep, $cmp[$sort]);
    $total = count($keep);
    $keep = array_slice($keep, 0, $limit);
    // 抵達時刻模式：Fastest 是最晚出發的那班（appJourneyRepCmp），並列依出發時刻
    $picks = appJourneyTag($keep, $best, $back ? 'DepartureMinute' : 'ArrivalMinute');
    foreach ($keep as &$j) {
        $j['Modes'] = $modesOf[$j['_sig']];
        $src = $source[$j['_sig']] ?? [];
        $j['Source'] = isset($src['routes'], $src['raptor']) ? 'both' : (isset($src['raptor']) ? 'raptor' : 'routes');
        $j = appJourneyFinal($d, $j, $stops);
    }
    unset($j);
    $bySource = array_count_values(array_column($keep, 'Source'));
    return [appJourneysData($m, $from, $to, $keep, $picks, $mode), ['week' => $week, 'weekday' => FINDER_WEEKDAYS[$week], 'date' => $date, 'mode' => $mode, 'full_search' => true]
       + appTimeWindowMeta($back ? 'arr' : 'dep', $start, $end)
       + ['sort' => $sort] + appExtraInfo($extra)
       + ['modes' => array_intersect_key(APP_JOURNEY_FULL_MODES, array_flip(array_map(function ($x) { return $x & 3; }, $masks))),
          'complete' => $stopped === null] + ($stopped !== null ? ['stopped' => $stopped] : [])
       + ['found' => $total, 'sources' => $bySource, 'stat' => $stat, 'timing' => ['routes' => $tRoutes, 'raptor' => $tRaptor]]
       + ['seconds' => round(microtime(true) - $t0, 3)]];
}

