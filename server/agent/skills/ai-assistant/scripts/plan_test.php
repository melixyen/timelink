<?php
/**
 * app_trip/plan 挑選規則的測試（libs/txapi/app/plan.php）：資料全用假的，不讀離線資料、不連網路。改了 plan.php 就跑一次。
 *
 *   php agent/skills/ai-assistant/scripts/plan_test.php        （在 server/ 執行；有失敗時結束代碼 1）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

// 子程序：把 API 真的跑一次，印出「HTTP 狀態碼 回應」（回錯誤時程式會直接結束，不能在同一個程序裡測）
if (($argv[1] ?? '') === '--call') {
    list(, , $case, $query) = $argv;
    parse_str($query, $_GET);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . getmypid() % 250;
    // 排在別的收尾函式後面印（記憶體用完時，回應是在收尾時才補的）
    register_shutdown_function(function () {
        register_shutdown_function(function () {
            echo "\n", http_response_code() ?: 200;
        });
    });
    $env = ['stations' => [], 'max' => 10000, 'bus' => true, 'now' => new DateTime('now'), 'until' => $case === 'timeout' ? 1.0 : null,
            'stops' => function () { throw new RuntimeException('down'); }, 'nearest' => function () { throw new RuntimeException('down'); }];
    if ($case === 'busy') {
        $hold = queryRunSlot('plan', 1);
        for ($i = 1; $i < (int) QUERY_PLAN_IP_RUNNING; $i++) {
            $more[] = queryRunSlot('plan', $i + 1);
        }
        appTripPlan();
    } elseif ($case === 'memory' || $case === 'memoryLow') {
        ini_set('error_log', '/dev/null');
        ini_set('memory_limit', '40M');
        appPlanGuard(microtime(true));
        $env['until'] = INF;
        $env['nearest'] = function () use ($case) {
            $a = [];
            for ($i = 0; ; $i++) {
                $a[] = str_repeat('x', 1000);
                $case === 'memoryLow' && appTick(INF);
            }
        };
        appSend(appPlanAnswer(appPlanParams(), $env));
    } elseif ($case === 'params') {
        appPlanParams();
        echo '{}';
    } else {
        ini_set('error_log', '/dev/null');
        if ($case === 'rebuild') {
            // 公車那一部分碰到別人正在重建、等太久；鐵路那一部分是別的錯誤
            $env['nearest'] = function () { throw new RebuildBusy('bus_net'); };
        }
        try {
            echo json_encode(appPlanAnswer(appPlanParams(), $env));
        } catch (RebuildBusy $e) {
            appErrorRebuilding();   // 同入口 actionRun
        }
    }
    exit;
}

$fail = 0;
$count = 0;
function same($what, $got, $want)
{
    global $fail, $count;
    $count++;
    if ($got === $want) {
        return;
    }
    $fail++;
    echo '✗ ', $what, "\n    得到 ", json_encode($got, JSON_UNESCAPED_UNICODE), "\n    應為 ", json_encode($want, JSON_UNESCAPED_UNICODE), "\n";
}

// ---------------------------------------------------------------- 假資料

function st($uid, $zh, $lat, $lon)
{
    $sys = explode('-', $uid)[0];
    return ['uid' => $uid, 'system' => $sys, 'rank' => array_search($sys, ['TRA', 'THSR', 'TRTC', 'TMRT'], true), 'pos' => [$lat, $lon],
            'out' => ['StationUID' => $uid, 'System' => $sys, 'StationName' => ['Zh_tw' => $zh], 'Position' => ['Lat' => $lat, 'Lon' => $lon]]];
}
function stations(array $list)
{
    return array_column($list, null, 'uid');
}
function min_($hm)
{
    return (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3);
}
/** 班次：$way 是 [上車站, 路線, 下車站, 走幾分鐘才到上車站] 的清單 */
function trip($dep, $arr, $fare, array $way = [['TRA-1020', 'TRA-WL', 'TRA-1000']])
{
    $legs = [];
    foreach ($way as $w) {
        if (isset($w[3])) {
            $legs[] = ['Type' => 'walk', 'Minutes' => $w[3]];
        }
        $legs[] = ['Type' => 'ride', 'LineUID' => $w[1], 'System' => explode('-', $w[1])[0], 'From' => ['StationUID' => $w[0]], 'To' => ['StationUID' => $w[2]]];
    }
    return ['DepartureTime' => $dep, 'ArrivalTime' => $arr, 'DepartureMinute' => min_($dep), 'ArrivalMinute' => min_($arr), 'Fare' => ['Total' => $fare], 'Legs' => $legs];
}
function busTrip($min, $transfers, $limited = false, $fare = 15)
{
    return ['EstMinutes' => $min, 'Transfers' => $transfers, 'Limited' => $limited, 'Fare' => ['Total' => $fare],
            'Legs' => array_fill(0, $transfers + 1, ['Type' => 'ride', 'RouteName' => ['Zh_tw' => 'R' . $min], 'EstMinutes' => intdiv($min, $transfers + 1)])];
}
function stop($distance, $lat = 25.0134, $lon = 121.4628)
{
    return ['Scope' => 'NWT', 'StationID' => '1', 'StationName' => ['Zh_tw' => '板橋公車站'], 'Position' => ['Lat' => $lat, 'Lon' => $lon], 'Distance' => $distance];
}
function group($name, $lat, $lon, $stops = 1, $city = 'KHH')
{
    return ['City' => $city, 'StationName' => ['Zh_tw' => $name], 'Position' => ['Lat' => $lat, 'Lon' => $lon], 'Size' => $stops];
}
const HERE = [25.0136, 121.4628];
const TEMPLE = [22.7573, 120.4455];
$NEAR = [st('TRA-1000', '臺北', 25.0478, 121.517), st('TRTC-BL07', '板橋', 25.0136, 121.4628), st('TRA-1020', '板橋', 25.0143, 121.4638), st('TRTC-BL06', '府中', 25.0085, 121.4593), st('TRA-1030', '浮洲', 25.0042, 121.4447)];
$FAR = [st('TRA-7160', '羅東', 24.678, 121.774), st('TRA-4470', '六塊厝', 22.664, 120.4659), st('TRA-5000', '屏東', 22.6693, 120.4862)];
$ZUOYING = st('THSR-1070', '左營', 22.6874, 120.3074);

/** 2026-12-23 星期三 10:02 */
function env(array $o = [])
{
    global $NEAR;
    return $o + ['stations' => stations($NEAR), 'max' => 10000, 'bus' => true, 'now' => new DateTime('2026-12-23 10:02:00', new DateTimeZone('Asia/Taipei')), 'until' => null,
                 'stops' => function () { return []; }, 'nearest' => function () { return []; }, 'busPlan' => function () { return []; }, 'busRuns' => function () { return null; },
                 'busReach' => function () { return []; }, 'trains' => function () { return []; }, 'journeys' => function () { return []; }];
}
function at($station = null, $place = null, $pos = null, array $scopes = [])
{
    return ['station' => $station, 'place' => $place, 'scopes' => $scopes, 'pos' => $pos];
}
function plan(array $o, array $env)
{
    return appPlanCompute($o + ['from' => at(null, null, HERE), 'to' => at('TRA-1000'), 'week' => null, 'time' => null, 'by' => 'dep', 'only' => '', 'prefer' => '', 'extra' => 0, 'max_transfers' => null], $env);
}
/** 站牌資料裡只有這個地標 */
function placeAt($name, array $pos)
{
    return function ($q) use ($name, $pos) { return $q === $name ? [group($name, $pos[0], $pos[1])] : []; };
}
$give = function (array $list) { return function () use ($list) { return $list; }; };
$down = function () { throw new RuntimeException('down'); };
$never = function () { throw new LogicException('不該查'); };
$kinds = function ($d) { return array_column($d['Cards'], 'Kind'); };

// ---------------------------------------------------------------- 時刻

$time = function ($o, $now = '2026-12-23 10:02:30') { return array_values(appPlanTime($o + ['week' => null, 'time' => null, 'by' => 'dep'], new DateTime($now, new DateTimeZone('Asia/Taipei')))); };
same('時刻：沒說就是現在，進位到 5 分', $time([]), [3, 605, 'dep', true]);
same('時刻：23:58 進位到隔天', $time([], '2026-12-23 23:58:00'), [4, 0, 'dep', true]);
same('時刻：別的日子沒說時刻用早上八點', $time(['week' => 5]), [5, 480, 'dep', true]);
same('時刻：首班車已經開走＝明天的', $time(['time' => 'first', 'by' => 'arr']), [4, 240, 'dep', false]);
same('時刻：指定日子的首班車', $time(['time' => 'first', 'week' => 3]), [3, 240, 'dep', false]);
same('時刻：末班車＝隔天凌晨前抵達', $time(['time' => 'last']), [4, 235, 'arr', false]);
same('時刻：半夜問末班車還在前一天的營運日', $time(['time' => 'last'], '2026-12-23 01:00:00'), [3, 235, 'arr', false]);

// ---------------------------------------------------------------- 起站

$ids = function (array $list, $pos = HERE) use ($NEAR) { return array_map(function ($x) { return $x['station']['uid']; }, appPlanOrigins($pos, $NEAR[0], ['open' => stations($list), 'max' => 10000])); };
same('起站：同一個地方的車站只算一個', $ids($NEAR), ['TRA-1020', 'TRTC-BL06']);
same('起站：都不是台鐵高鐵時才多加一個', $ids(array_values(array_filter($NEAR, function ($s) { return $s['uid'] !== 'TRA-1020'; }))), ['TRTC-BL07', 'TRTC-BL06', 'TRA-1030']);
same('起站：國外沒有', $ids($NEAR, [35.68, 139.76]), []);

// ---------------------------------------------------------------- 方案

$asked = [];
$d = plan(['time' => 540], env([
    'journeys' => function ($v) use (&$asked) {
        $asked[] = [$v['from'], appHM($v['minute'])];
        return $v['from'] === 'TRA-1020' ? [trip('09:04', '09:14', 40, [['THSR-1010', 'THSR-HSRL', 'THSR-1000']]), trip('09:06', '09:18', 34), trip('09:10', '09:22', 22)]
                                         : [trip('09:20', '09:50', 40, [['TRTC-BL06', 'TRTC-BL', 'TRTC-BL12'], ['TRTC-BL12', 'TRTC-R', 'TRA-1000']])];
    },
    'nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(30, 1), busTrip(44, 0), busTrip(20, 0, true)])]));
same('方案：出發時刻加上走到車站的時間', $asked, [['TRA-1020', '09:03'], ['TRTC-BL06', '09:12']]);
same('方案：鐵路在前、公車在後；同一種搭法只留最快的，又晚又貴又要轉的不列',
     array_map(function ($c) { return [$c['Kind'], $c['Journey']['EstMinutes'] ?? $c['Journey']['DepartureTime']]; }, $d['Cards']), [['rail', '09:04'], ['rail', '09:06'], ['bus', 44], ['bus', 30]]);
same('方案：公車比較便宜時鐵路不標最便宜', [$d['Cards'][0]['Tags'], $d['Cards'][1]['Tags']], [['Fastest'], []]);
same('方案：查詢頁的條件', $d['Cards'][0]['Query'], ['from' => 'TRA-1020', 'to' => 'TRA-1000', 'week' => 3, 'by' => 'dep', 'extra' => 0, 'time' => '09:03']);
same('方案：公車起訖的條件', $d['Cards'][2]['Query'], ['from_lat' => 25.0136, 'from_lon' => 121.4628, 'from_r' => 500, 'to_lat' => 25.0478, 'to_lon' => 121.517, 'to_r' => 500]);
same('方案：最近的車站', [$d['Near']['Kind'], $d['Near']['Station']['StationUID']], ['rail', 'TRA-1020']);
same('方案：都查成功', [$d['Incomplete'], $d['Reason']], [[], '']);

$rail = ['journeys' => $give([trip('09:04', '09:14', 22)])];
$both = env($rail + ['nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(44, 0)])]);
same('公車：沒有直達或轉乘的不列', $kinds(plan([], env($rail + ['nearest' => $give([stop(26)])]))), ['rail']);
same('公車：只要公車', $kinds(plan(['only' => 'bus'], $both)), ['bus']);
same('公車：只要鐵路', $kinds(plan(['only' => 'rail'], $both)), ['rail']);
same('公車：沒開放就不查', $kinds(plan([], env($rail + ['bus' => false, 'nearest' => $never]))), ['rail']);
$d = plan([], env($rail + ['nearest' => $give([stop(3200, 25.03, 121.44)]), 'busPlan' => function ($a) use (&$asked) { $asked = $a; return [busTrip(50, 0)]; }]));
same('公車：站牌較遠時從那個站牌查', $asked, [25.03, 121.44, 300]);

same('沒有方案：國外＝離站太遠', plan(['from' => at(null, null, [35.6812, 139.7671])], env(['journeys' => $never]))['Reason'], 'tooFar');
same('沒有方案：離島有站牌但到不了', plan(['from' => at(null, null, [23.5655, 119.5661])], env(['nearest' => $give([stop(79, 23.5648, 119.566)])]))['Reason'], 'noPlan');
same('沒有方案：已經在目的地附近', plan(['from' => at(null, null, [25.048, 121.517])], env())['Reason'], 'nearDest');

// 查詢失敗和「沒有」是兩回事
$d = plan([], env(['journeys' => $down, 'nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(50, 0)])]));
same('失敗：鐵路查詢失敗但公車有就照列，並標出來', [$kinds($d), $d['Incomplete']], [['bus'], ['rail']]);
$thrown = function ($o, $env) {
    try {
        plan($o, $env);
    } catch (AppPlanFailed | AppTimeout $e) {
        return get_class($e);
    }
    return '';
};
same('失敗：一個方案都沒有時當成失敗', $thrown([], env(['journeys' => $down, 'nearest' => $down])), 'AppPlanFailed');
// 別人正在重建資料、等太久（RebuildBusy）：一個方案都沒有時回 50325，不是 50323；有方案時照樣列
$busy = function () { throw new RebuildBusy('bus_net'); };
$cls = function (array $failed) { return get_class(appPlanFailure(new ArrayObject($failed))); };
same('重建中：不在第一筆也認得出來；沒有時照舊是查詢失敗', [$cls([['rail', new RuntimeException('down')], ['bus', new RebuildBusy('x')]]), $cls([['rail', new RuntimeException('down')]])], ['RebuildBusy', 'AppPlanFailed']);
$to = new ArrayObject();
$d = plan([], env(['journeys' => $busy, 'nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(50, 0)]), 'failedTo' => $to]));
same('重建中：有方案時照樣列並標出來，借用的一方（旅程）拿得到原本的例外', [$kinds($d), $d['Incomplete'], array_values(array_unique(array_map(function ($f) { return get_class($f[1]); }, $to->getArrayCopy())))], [['bus'], ['rail'], ['RebuildBusy']]);
$got = '';
try {
    plan([], env(['journeys' => $down, 'nearest' => $busy]));
} catch (RebuildBusy | AppPlanFailed $e) {
    $got = get_class($e);
}
same('重建中：一個方案都沒有時丟 RebuildBusy', $got, 'RebuildBusy');
same('沒有方案：查詢都成功時照常回，不是失敗', [plan([], env())['Reason'], plan([], env())['Incomplete']], ['noPlan', []]);
$late = ['until' => microtime(true) - 1];
same('逾時：不回算到一半的，也不再查', $thrown([], env($late + ['journeys' => $never, 'nearest' => $never])), 'AppTimeout');
same('逾時：找地標也算在內', $thrown(['to' => at(null, '佛光山'), 'only' => 'rail'], env($late + ['stops' => $never])), 'AppTimeout');
$slow = ['until' => microtime(true) + 0.05, 'stops' => function () { usleep(60000); return []; }];
same('逾時：查到一半超過', $thrown(['to' => at('TRA-1000', '佛光山'), 'only' => 'rail'], env($slow + ['journeys' => $never])), 'AppTimeout');

$d = plan([], env(['journeys' => function ($v) { return $v['from'] === 'TRA-1020' ? [trip('10:20', '10:50', 22)] : [trip('10:10', '10:40', 40, [['TRTC-BL06', 'TRTC-BL', 'TRTC-BL12']])]; }]));
same('標籤：最早到的先列；標籤跨車站比，大家都一樣的不標', array_map(function ($c) { return [$c['Station']['StationUID'], $c['Tags']]; }, $d['Cards']), [['TRTC-BL06', ['Fastest']], ['TRA-1020', ['Cheapest']]]);
$d = plan(['time' => 540], env(['stations' => stations(array_merge($NEAR, [st('THSR-1010', '板橋', 25.0139, 121.4644)])),
    'journeys' => function ($v) { return $v['from'] === 'TRA-1020' ? [trip('09:20', '09:28', 40, [['THSR-1010', 'THSR-HSRL', 'THSR-1000', 5]])] : []; }]));
same('上車站：先走到旁邊的車站才上車時，寫真的上車的那一站，時間也算到那一站',
     [count($d['Cards']), $d['Cards'][0]['Station']['StationUID'], $d['Cards'][0]['Access'], $d['Cards'][0]['Query']['time']], [1, 'THSR-1010', 'walk', '09:08']);

// ---------------------------------------------------------------- 偏好與條件

$list = [trip('09:04', '09:14', 40), trip('09:06', '09:50', 15)];
$one = env(['journeys' => function ($v) use ($list) { return $v['from'] === 'TRA-1020' ? $list : []; }]);
$fare = function ($o) use ($one) { return plan($o + ['time' => 540], $one)['Cards'][0]['Journey']['Fare']['Total']; };
same('偏好：沒說就是最早到；說要便宜時建議班次換成便宜的', [$fare([]), $fare(['prefer' => 'cheapest'])], [40, 15]);
$asked = null;
plan(['extra' => 3, 'max_transfers' => 1], env(['journeys' => function ($v, $max) use (&$asked) { $asked = [$v['extra'], $max]; return []; }]) + ['x' => 1]);
same('條件：排除的車種、最多轉乘次數帶進班次查詢', $asked, [3, 1]);
$d = plan(['only' => 'bus', 'max_transfers' => 0], env(['nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(30, 1), busTrip(44, 0)])]));
same('條件：最多轉乘次數也管公車', array_column(array_column($d['Cards'], 'Journey'), 'EstMinutes'), [44]);

// ---------------------------------------------------------------- 地標：站牌資料的座標用來核對呼叫端說的車站

$land = ['stations' => stations(array_merge($NEAR, $FAR)), 'stops' => placeAt('佛光山', TEMPLE), 'journeys' => $give([trip('09:20', '13:28', 800)])];
$goalOf = function ($d) { return $d['Cards'][0]['Goal']['Station']['StationUID']; };
$d = plan(['to' => at('TRA-7160', '佛光山')], env($land));
same('地標：說的車站離太遠就換成最接近的，並說明距離', [$goalOf($d), $d['Cards'][0]['Goal']['Place'], $d['Cards'][0]['Goal']['Bus'], (int) round($d['Cards'][0]['Goal']['Meters'] / 1000)], ['TRA-4470', '佛光山', null, 11]);
same('地標：差不多近的就尊重說的', $goalOf(plan(['to' => at('TRA-5000', '佛光山')], env($land))), 'TRA-5000');
same('地標：沒說車站時找最接近的；老街這類字尾可以省略', $goalOf(plan(['to' => at(null, '佛光山老街')], env($land))), 'TRA-4470');
$none = env(['journeys' => $give([trip('09:20', '09:28', 40)])]);
same('地標：查不到位置時標明車站是推測的', plan(['to' => at('TRA-1000', '神秘洞穴')], $none)['Destination']['Guess'], true);
same('地標：就在站名裡的不算推測', plan(['to' => at('TRA-1000', '台北車站')], $none)['Destination']['Guess'], false);
$d = plan(['to' => at(null, '神秘洞穴')], $none);
same('地標：連車站都沒有就說找不到，並說是哪一端', [$d['Reason'], $d['Missing']], ['placeNotFound', 'to']);
$feng = [group('逢甲橋', 24.17848, 120.73715, 2, 'TXG'), group('逢甲大學(福星路)', 24.17934, 120.64513, 3, 'TXG'), group('逢甲大學(逢甲路)', 24.17878, 120.64414, 1, 'TXG')];
$d = plan(['to' => at('TMRT-G7', '逢甲夜市')], env(['stations' => stations(array_merge([st('TMRT-G7', '文華高中', 24.172, 120.6595), st('TMRT-G3', '舊社', 24.182, 120.708)], $NEAR)),
    'stops' => function ($q) use ($feng) { return $q === '逢甲' ? $feng : []; }, 'journeys' => $give([trip('09:20', '11:28', 700)])]));
same('地標：名字相近的站牌散在各處時，挑站牌最多的那一帶', $goalOf($d), 'TMRT-G7');
$two = function () { return [group('中正公園', 25.13, 121.74, 9, 'KEE'), group('中正公園', 22.63, 120.30, 1, 'KHH')]; };
same('地標：同名時依縣市挑', round(plan(['to' => at(null, '中正公園', null, ['KHH' => 1.0])], env(['stops' => $two]))['Destination']['Position']['Lat'], 2), 22.63);

// 最近的車站沒有公車、高鐵站有直達公車（佛光山）
$temple = ['stations' => stations(array_merge($NEAR, $FAR, [$ZUOYING])), 'busPlan' => function ($a, $b) { return $a[0] === 22.6874 ? [busTrip(110, 0)] : []; }] + $land;
$asked = [];
$d = plan(['to' => at('TRA-7160', '佛光山'), 'time' => 540], env(['journeys' => function ($v) use (&$asked) { $asked[$v['to']] = 1; return [trip('09:20', '10:55', 1460)]; }] + $temple));
same('地標：沒有公車可接的最近車站不用、也不查', [$goalOf($d), $d['Cards'][0]['Goal']['Bus']['Minutes'], array_keys($asked)], ['THSR-1070', 110, ['THSR-1070']]);
$race = function ($thsr, $tra) use ($temple, $goalOf) {
    return $goalOf(plan(['to' => at('TRA-5000', '佛光山'), 'time' => 540], env(['busPlan' => function ($a) { return [busTrip($a[0] === 22.6874 ? 110 : 60, 0)]; },
        'journeys' => function ($v) use ($thsr, $tra) { return $v['to'] === 'THSR-1070' ? [trip('09:20', $thsr, 1460)] : [trip('09:06', $tra, 800)]; }] + $temple)));
};
same('地標：比的是到目的地的時間，不是到站的時間', [$race('10:55', '13:28') === 'THSR-1070', $race('10:55', '11:00') === 'THSR-1070'], [true, false]);
$asked = null;
plan(['to' => at(null, '佛光山'), 'time' => 900, 'by' => 'arr'], env(['journeys' => function ($v) use (&$asked) { $asked = $asked ?? [$v['by'], appHM($v['minute'])]; return []; }] + $temple));
same('地標：幾點前要到，先扣掉下車後還要的時間', $asked, ['arr', '13:00']);
$hsr = ['busPlan' => $give([busTrip(60, 0)]), 'journeys' => function ($v) {
    return array_merge([trip('09:20', '13:28', 800)], $v['to'] === 'THSR-1070' ? [trip('09:20', '10:55', 1460, [['THSR-1010', 'THSR-HSRL', 'THSR-1070']])] : []);
}] + $temple;
$goals = function ($d) { return array_values(array_unique(array_map(function ($c) { return $c['Goal']['Station']['System']; }, array_filter($d['Cards'], function ($c) { return $c['Kind'] === 'rail'; })))); };
same('地標：不搭高鐵就不坐到高鐵站', $goals(plan(['to' => at('THSR-1070', '佛光山'), 'extra' => 2], env($hsr))), ['TRA']);
$twin = ['stations' => stations(array_merge($NEAR, $FAR, [$ZUOYING, st('TRA-4340', '新左營', 22.6878, 120.3071)])),
         'busPlan' => function ($a) { return abs($a[0] - 22.6878) < 0.001 ? [busTrip(110, 0)] : []; }] + $hsr;
same('地標：不搭高鐵、說的又是高鐵站時，換成同一處的車站', $goalOf(plan(['to' => at('THSR-1070', '佛光山'), 'extra' => 2], env($twin))), 'TRA-4340');
$d = plan(['to' => at('TRA-5000', '佛光山'), 'only' => 'hsr'], env($hsr));
same('地標：指名高鐵就只坐到高鐵站、只列高鐵', [$goals($d), array_column(array_column(array_column($d['Cards'], 'Journey'), 'Fare'), 'Total')], [['THSR'], [1460]]);
$asked = [];
plan(['to' => at(null, '佛光山'), 'max_transfers' => 1], env(['journeys' => function ($v, $max) use (&$asked) { $asked[] = $max; return []; }] + $temple));
same('地標：下車後的公車也算一次轉乘', array_unique($asked), [0]);
$d = plan(['to' => at(null, '佛光山')], env(['busPlan' => $down] + $temple));
same('地標：接駁公車沒查成功時標出來，不當成沒有公車', $d['Incomplete'], ['bus']);

// ---------------------------------------------------------------- 起點是地標

$back = ['from' => at(null, '佛光山'), 'to' => at('TRA-1000'), 'time' => 540];
$asked = [];
$d = plan($back, env(['busPlan' => function ($a, $b) { return $b[0] === 22.6874 ? [busTrip(110, 0)] : []; },
    'journeys' => function ($v) use (&$asked) { $asked[] = [$v['from'], appHM($v['minute'])]; return [trip('11:20', '12:55', 1460, [['THSR-1070', 'THSR-HSRL', 'THSR-1000']])]; }] + $temple));
$c = $d['Cards'][0];
same('起點是地標：先搭公車到接得到的車站，班次從到站以後查', [$asked, $c['Access'], $c['Start']['Place'], $c['Start']['Bus']['Minutes'], $c['Goal']['Place']], [[['THSR-1070', '11:00']], 'bus', '佛光山', 110, '']);
$start = ['station' => $ZUOYING, 'minutes' => 120, 'bus' => ['routes' => ['a'], 'minutes' => 110]];
same('起點是地標：以抵達為準時比誰最晚離開地標', appPlanDoneAt(trip('11:20', '12:55', 1), $start, ['minutes' => 0], 'arr'), 120 - 680);
$d = plan(['from' => at(null, '府中廟'), 'time' => 540], env(['stops' => placeAt('府中廟', [25.0090, 121.4600]), 'journeys' => $give([trip('09:20', '09:50', 25, [['TRTC-BL06', 'TRTC-BL', 'TRTC-BL12']])]), 'busPlan' => $never]));
same('起點是地標：走得到車站就用走的', [$d['Cards'][0]['Access'], $d['Cards'][0]['Start']['Bus']], ['walk', null]);
$d = plan(['from' => at(null, '神秘洞穴')], $none);
same('起點是地標：找不到', [$d['Reason'], $d['Missing']], ['placeNotFound', 'from']);
same('起點是車站：不附最近的車站', plan(['from' => at('TRA-1020')], env($rail))['Near'], null);

// ---------------------------------------------------------------- 沒開的公車（2026-12-23 是星期三）

/** 每條公車（用 EstMinutes 認）在哪一天的哪些時段有車：[分鐘 => ['2026-12-23' => [[起, 迄]], '*' => …]]；沒寫的沒有資料可以判斷 */
$runs = function (array $table) { return function ($ride, $date) use ($table) {
    $t = $table[$ride['EstMinutes']] ?? null;
    return $t === null ? null : ($t[$date->format('Y-m-d')] ?? $t['*'] ?? []);
}; };
$ride = function ($min, array $alt = []) { return ['Type' => 'ride', 'RouteName' => ['Zh_tw' => 'R' . $min], 'EstMinutes' => $min] + ($alt ? ['Alternatives' => array_map(function ($m) { return ['RouteName' => ['Zh_tw' => 'R' . $m], 'EstMinutes' => $m]; }, $alt)] : []); };
$leg = $ride;
$busOf = function ($min, array $legs) { return ['EstMinutes' => $min, 'Transfers' => count($legs) - 1, 'Limited' => false, 'Fare' => ['Total' => 15], 'Legs' => $legs]; };
$day = ['day' => new DateTimeImmutable('2026-12-23'), 'failed' => new ArrayObject(), 'until' => null];
$catch = function ($j, $t, $back, array $table) use ($runs, $day) { $x = appPlanCatch($j, $t, $back, false, $day + ['busRuns' => $runs($table)])[0] ?? null; return $x === null ? null : [array_column(appPlanRides($x), 'RouteName')[0]['Zh_tw'], $x['EstMinutes'], $x['Fare']['Total']]; };
$one = $busOf(40, [$ride(40)]);
same('公車：收班了就搭不到、還沒收班就搭得到', [$catch($one, 631, false, [40 => ['*' => [[480, 480], [630, 630]]]]), $catch($one, 600, false, [40 => ['*' => [[480, 480], [630, 630]]]])], [null, ['R40', 40, 15]]);
same('公車：那天沒開（停駛日）', $catch($one, 600, false, [40 => ['2026-12-23' => [], '*' => [[360, 1200]]]]), null);
same('公車：半夜到站、清晨才有車算沒有車；清晨等頭班車算有', [$catch($one, 10, false, [40 => ['*' => [[360, 1200]]]]), $catch($one, 300, false, [40 => ['*' => [[360, 1200]]]])], [null, ['R40', 40, 15]]);
same('公車：沒有資料可以判斷時照列', $catch($one, 60, false, []), ['R40', 40, 15]);
same('公車：前一天的深夜班次、過了午夜看隔天', [$catch($one, 5, false, [40 => ['2026-12-22' => [[1400, 1450]]]]), $catch($one, 1800, false, [40 => ['2026-12-24' => [[360, 400]]]])], [['R40', 40, 15], ['R40', 40, 15]]);
same('公車：要在幾點前到，看趕得上的那班', [$catch($one, 600, true, [40 => ['*' => [[560, 560]]]]), $catch($one, 600, true, [40 => ['*' => [[561, 700]]]])], [['R40', 40, 15], null]);
same('公車：主要的路線沒開時換成並列而有開的，票價就不知道', $catch($busOf(40, [$ride(40, [42, 45])]), 600, false, [40 => [], 42 => [], 45 => ['*' => [[600, 700]]]]), ['R45', 45, null]);
$two = $busOf(70, [$ride(30), ['Type' => 'walk', 'Minutes' => 5], $ride(40)]);
same('公車：轉乘的第二段也要趕得上', [$catch($two, 600, false, [40 => ['*' => [[645, 645]]]]), $catch($two, 600, false, [40 => ['*' => [[644, 644]]]])], [['R30', 70, 15], null]);

$cards = function ($d) { return array_map(function ($c) { return [$c['Goal']['Station']['StationUID'], $c['Goal']['Bus']['Minutes'] ?? null, $c['Journey']['ArrivalTime']]; }, $d['Cards']); };
$both = ['busPlan' => function ($a) { return $a[0] === 22.6874 ? [busTrip(50, 0)] : ($a[0] === 22.664 ? [busTrip(60, 0)] : []); }] + $temple;
$late = function ($v) { return [trip('09:20', $v['to'] === 'THSR-1070' ? '10:55' : '12:00', 800), trip('09:40', $v['to'] === 'THSR-1070' ? '12:55' : '14:00', 500, [['TRA-1020', 'TRA-X', 'TRA-1000']])]; };
$go = function (array $table, array $q = []) use ($both, $late, $runs) { return plan($q + ['to' => at(null, '佛光山'), 'time' => 540, 'only' => 'rail'], env(['journeys' => $late, 'busRuns' => $runs($table)] + $both)); };
same('接駁：那天沒開的車站不用，也不查班次', array_values(array_unique(array_column($cards($go([50 => []])), 0))), ['TRA-4470']);
same('接駁：到站時已經收班的那一班火車不列', array_column($cards($go([50 => ['*' => [[660, 700]]], 60 => []])), 2), ['10:55']);
same('接駁：都沒有車時當成沒有公車，只寫距離', array_values(array_unique(array_column($cards($go([50 => [], 60 => []])), 1))), [null]);
same('接駁：沒有資料可以判斷時照用', $cards($go([]))[0], ['THSR-1070', 50, '10:55']);
$d = plan(['only' => 'bus', 'time' => 1380], env(['nearest' => $give([stop(26)]), 'busPlan' => $give([$busOf(30, [$ride(30)]), $busOf(44, [$ride(44)])]), 'busRuns' => $runs([30 => ['*' => [[360, 1320]]], 44 => ['*' => [[360, 1420]]]])]));
same('公車方案：已經收班的不列', array_column(array_column($d['Cards'], 'Journey'), 'EstMinutes'), [44]);
$asked = [];
plan(['only' => 'bus', 'date' => new DateTimeImmutable('2027-01-06'), 'week' => 3], env(['nearest' => $give([stop(26)]), 'busPlan' => $give([$busOf(30, [$ride(30)])]), 'busRuns' => function ($r, $date) use (&$asked) { $asked[] = $date->format('Y-m-d'); return []; }]));
same('公車方案：指定日期時看那一天，不是下一個同星期的日子', $asked, ['2027-01-05', '2027-01-06', '2027-01-07']);

// ---------------------------------------------------------------- 接得上才列（起點是地標、要幾點前到）

$wait = function ($j, $t, $back, array $table) use ($runs, $day) { return appPlanCatch($j, $t, $back, false, $day + ['busRuns' => $runs($table)])[1] ?? null; };
same('等車：有發車時刻照時刻算，只知道一段時間或沒有資料時多算等車', [$wait($one, 600, false, [40 => ['*' => [[625, 625]]]]), $wait($one, 600, false, [40 => ['*' => [[360, 1200]]]]), $wait($one, 600, false, [])], [65, 50, 50]);
same('等車：要在幾點前到，往前找最晚的那班', [$wait($one, 600, true, [40 => ['*' => [[500, 500], [550, 550]]]]), $wait($one, 600, true, [40 => ['*' => [[360, 1200]]]])], [50, 50]);
same('等車：轉乘的每一段都照時刻', $wait($two, 600, false, [30 => ['*' => [[610, 610]]], 40 => ['*' => [[640, 640], [700, 700]]]]), 140);
$from = function (array $table, array $trips, array $q = []) use ($runs, $temple, &$asked) {
    $asked = [];
    return plan($q + ['from' => at(null, '佛光山'), 'to' => at('TRA-1000'), 'time' => 540, 'only' => 'rail'], env(['busPlan' => function ($a, $b) { return $b[0] === 22.6874 ? [busTrip(50, 0)] : []; }, 'busRuns' => $runs($table),
        'journeys' => function ($v) use (&$asked, $trips) { $asked[] = appHM($v['minute']); return $trips; }] + $temple));
};
$thsr = [['THSR-1070', 'THSR-HSRL', 'THSR-1000']];
$d = $from([50 => ['*' => [[600, 600]]]], [trip('10:55', '12:30', 1460, $thsr)]);
same('起點是地標：公車 10:00 才開，班次從 10:50 到站以後查', [$asked, $d['Cards'][0]['Start']['Minutes'], $d['Cards'][0]['Start']['Bus']['Minutes']], [['10:50'], 110, 50]);
$d = $from([50 => ['*' => [[600, 600]]]], [trip('10:55', '12:30', 1460, $thsr)], ['time' => 'first']);
same('首班車：從地標出發時，接得上頭一班公車的才算', [$asked, $d['Cards'][0]['Journey']['DepartureTime']], [['10:50'], '10:55']);
$d = $from([50 => ['*' => [[600, 600]]]], [trip('10:55', '12:30', 1460, $thsr)], ['by' => 'arr', 'time' => 780]);
same('要幾點前到：從火車往前找最晚的公車', [$asked, $d['Cards'][0]['Start']['Minutes']], [['13:00'], 55]);
$d = $from([50 => ['*' => [[700, 700]]]], [trip('10:55', '12:30', 1460, $thsr)], ['by' => 'arr', 'time' => 780]);
same('起點是地標：公車都趕不上、也沒有別的車站可試時，和終點一樣只寫距離', [count($d['Cards']), $d['Cards'][0]['Start']['Bus'], $d['Cards'][0]['Start']['Station']['StationUID'], $d['Cards'][0]['Uncertain']], [1, null, 'THSR-1070', ['train', 'distance']]);
$d = $from([50 => ['*' => [[600, 600]]]], [trip('10:40', '12:00', 1460, $thsr), trip('10:55', '12:30', 1460, $thsr)], ['by' => 'arr', 'time' => 780]);
same('起點是地標：火車 10:40 開、公車 10:50 才到，只列趕得上的那班', array_column(array_column($d['Cards'], 'Journey'), 'DepartureTime'), ['10:55']);
$to = function (array $table, array $trips, array $q) use ($runs, $temple, &$asked) {
    $asked = [];
    return plan($q + ['to' => at(null, '佛光山'), 'only' => 'hsr', 'by' => 'arr'], env(['busPlan' => function ($a) { return $a[0] === 22.6874 ? [busTrip(50, 0)] : []; }, 'busRuns' => $runs($table),
        'journeys' => function ($v) use (&$asked, $trips) { $asked[] = appHM($v['minute']); return $trips; }] + $temple));
};
$up = [['THSR-1000', 'THSR-HSRL', 'THSR-1070']];
$d = $to([50 => ['*' => [[660, 660], [840, 840]]]], [trip('09:20', '10:55', 1460, $up)], ['time' => 900]);
same('要幾點前到地標：扣掉的是趕得上的那班公車（14:00 開），那班火車接 11:00 的公車；卡片帶去查詢頁的條件同這次查的', [$asked[0], $d['Cards'][0]['Goal']['Minutes'], $d['Cards'][0]['Query']['time']], ['14:00', 55, '14:00']);
$d = $to([50 => ['*' => [[660, 660], [1320, 1320]]]], [trip('20:00', '21:35', 1460, $up)], ['time' => 'last']);
same('末班車：地標的末班車是趕得上最後一班接駁公車的那班', [$asked[0], $d['Cards'][0]['Goal']['Bus']['Minutes']], ['22:00', 50]);

// ---------------------------------------------------------------- 首末班車：比時刻，不比車程

$three = [30 => ['*' => [[600, 600], [1080, 1080]]], 44 => ['*' => [[700, 700], [1200, 1200]]], 60 => ['*' => [[400, 400], [1300, 1300]]]];
$byBus = function (array $q, array $table = [], array $list = [30, 44, 60]) use ($give, $busOf, $ride, $runs, $three) {
    return array_map(function ($c) { return [$c['Journey']['EstMinutes'], appHM(($c['DepartureMinute'] + 1440) % 1440)]; },
        plan($q + ['only' => 'bus'], env(['nearest' => $give([stop(26)]), 'busPlan' => $give(array_map(function ($m) use ($busOf, $ride) { return $busOf($m, [$ride($m)]); }, $list)), 'busRuns' => $runs($table + $three)]))['Cards']);
};
same('末班車：最晚開的先列，不是車程最短的', $byBus(['time' => 'last']), [[60, '21:40'], [44, '20:00']]);
same('首班車：最早到的先列', $byBus(['time' => 'first']), [[60, '06:40'], [30, '10:00']]);
same('末班車：說要車程短的照車程排，時刻排在後面', $byBus(['time' => 'last', 'prefer' => 'shortest'])[0], [30, '18:00']);
same('末班車：沒有班次資料的不能當末班，排在後面', array_column($byBus(['time' => 'last'], [], [25, 30, 44]), 0), [44, 30]);
same('有說時刻的照舊：車程短的先列', array_column($byBus(['time' => 540]), 0), [30, 44]);
$seen = [];
$nearDay = function (array $q) use (&$seen, $never) {
    $seen = [];
    plan($q + ['to' => at(null, '佛光山')], env(['nearest' => function () { return [stop(26)]; }, 'busPlan' => function ($a, $b, $day = false) use (&$seen) { $seen[$day ? 'day' : 'one'] = 1; return []; },
        'nearbyDay' => function () use (&$seen) { $seen['near'] = 1; return []; }] + $GLOBALS['temple']));
    ksort($seen);
    return array_keys($seen);
};
same('首末班車才多看公車方案與附近的車站，有說時刻的照舊', [$nearDay(['time' => 'last']), $nearDay(['time' => 'first']), $nearDay(['time' => 540])], [['day', 'near'], ['day', 'near'], ['one']]);
$link = function ($known) { return ['bus' => ['known' => $known]]; };
same('首末班車：接駁有班次資料的公車時，不用沒有資料的', [appPlanKnown([$link(false), $link(true)], ['timed' => false]), appPlanKnown([$link(false)], ['timed' => false]), appPlanKnown([$link(false), $link(true)], ['timed' => true])],
    [[$link(true)], [$link(false)], [$link(false), $link(true)]]);

// ---------------------------------------------------------------- 不確定的地方

$sure = function ($j) { foreach ($j['Legs'] as &$l) { $l += ['DepartureSource' => 'timetable', 'ArrivalSource' => 'timetable']; } return $j; };
$why = function (array $q, array $o) { return array_column(plan($q + ['from' => at('TRA-1020'), 'only' => 'rail'], env($o))['Cards'], 'Uncertain')[0] ?? null; };
same('不確定：都照時刻表的沒有', $why([], ['journeys' => $give([$sure(trip('10:20', '10:28', 15))])]), []);
same('不確定：有推估的班次時刻', $why([], $rail), ['train']);
$ride1 = ['to' => at(null, '佛光山'), 'only' => 'hsr'];
$ride2 = ['journeys' => $give([$sure(trip('09:20', '10:55', 1460, $up))])] + $temple;
same('不確定：要接的公車沒有任何班次資料', $why($ride1, $ride2), ['bus']);
same('不確定：要接的公車照班次資料推估（發車時刻、一段時間）', [$why($ride1 + ['time' => 540], ['busRuns' => function () { return [[660, 660]]; }] + $ride2), $why($ride1 + ['time' => 540], ['busRuns' => function () { return [[360, 1300]]; }] + $ride2)], [['busEstimate'], ['busEstimate']]);
same('不確定：轉乘有一段沒有班次資料就算沒有', [appPlanCatch($two, 600, false, false, $day + ['busRuns' => $runs([30 => ['*' => [[610, 610]]]])])[2], appPlanCatch($two, 600, false, false, $day + ['busRuns' => $runs([30 => ['*' => [[610, 610]]], 40 => ['*' => [[640, 700]]]])])[2]], [false, true]);
same('不確定：只知道距離', $why(['to' => at(null, '佛光山')], ['journeys' => $give([$sure(trip('09:20', '13:28', 800))])] + $land), ['distance']);
same('不確定：車站是推測的', $why(['to' => at('TRA-1000', '神秘洞穴')], ['journeys' => $give([$sure(trip('10:20', '10:28', 15))])]), ['place']);
$d = function (array $o) use ($give) { return plan(['only' => 'bus'], env(['nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(44, 0)])] + $o))['Cards'][0]; };
same('不確定：公車方案分有沒有班次資料', [$d([])['Uncertain'], $d(['busRuns' => function () { return [[360, 1300]]; }])['Uncertain'], isset($d([])['Journey']['_known'])], [['bus'], ['busEstimate'], false]);

// ---------------------------------------------------------------- 最近的車站都接不上：多試公車開得到的車站，起點、終點同一套規則

$TAICHUNG = st('TRA-3300', '臺中', 24.1369, 120.6847);
$FENGYUAN = st('TRA-3230', '豐原', 24.2545, 120.7232);
$CHANGHUA = st('TRA-3360', '彰化', 24.0817, 120.5386);   // 離臺北比日月潭還遠
$LAKE = [23.8665, 120.9113];
$lake = ['stations' => stations(array_merge($NEAR, [st('TRA-3436', '車埕', 23.8325, 120.8657), st('THSR-1040', '台中', 24.1116, 120.6157), $TAICHUNG, $FENGYUAN, $CHANGHUA])), 'stops' => placeAt('日月潭', $LAKE),
         'trains' => $give(['TRA-3300' => 150, 'TRA-3230' => 140, 'TRA-3360' => 200, 'TRA-1020' => 200, 'TRA-3436' => 10])];
/** $table：公車（依車站的緯度認，值是車程分）的班次；$reach：公車開得到的車站。回傳 [查過的車站, 上車站或下車站, 公車] */
$try = function ($out, array $table, array $reach, array $q = [], array $o = []) use ($lake, $runs) {
    $asked = [];
    $bus = ['23.8325' => 30, '24.1116' => 97, '24.1369' => 111, '24.2545' => 120, '24.0817' => 100];
    $end = $out ? ['from' => at(null, '日月潭'), 'to' => at('TRA-1000'), 'by' => 'arr', 'time' => 660] : ['from' => at('TRA-1000'), 'to' => at(null, '日月潭'), 'time' => 660];
    $d = plan($q + $end + ['only' => 'rail'], env($o + ['busPlan' => function ($a, $b) use ($out, $bus) { $m = $bus[(string) ($out ? $b : $a)[0]] ?? null; return $m === null ? [] : [busTrip($m, 0)]; },
        'busRuns' => $runs($table), 'busReach' => function ($at, $o) use ($reach, $out) { return $o === $out ? $reach : []; },
        'journeys' => function ($v) use (&$asked, $out) { $asked[] = $u = $out ? $v['from'] : $v['to']; return [$out ? trip('09:11', '10:33', 700, [[$u, 'TRA-WL', 'TRA-1000']]) : trip('12:00', '13:40', 700, [['TRA-1000', 'TRA-WL', $u]])]; }] + $lake));
    $k = $out ? 'Start' : 'Goal';
    return [$asked, array_map(function ($c) use ($k) { return [$c[$k]['Station']['StationUID'], $c[$k]['Bus']['Minutes'] ?? null]; }, $d['Cards'])];
};
$near2 = [$TAICHUNG['pos'], $FENGYUAN['pos'], $CHANGHUA['pos']];
$early = ['*' => [[380, 380]]];
$late1 = ['*' => [[1200, 1200]]];
$gone = ['*' => [[300, 300]]];
same('多試：從地標出發，最近的車站都趕不上時改從公車開得到的車站（火車多的先）', $try(true, [30 => $late1, 97 => $late1, 111 => $early, 120 => $late1], $near2), [['TRA-3436', 'THSR-1040', 'TRA-3300', 'TRA-3230'], [['TRA-3300', 111]]]);
same('多試：到地標一樣，過程顛倒', $try(false, [30 => $gone, 97 => $gone, 111 => ['*' => [[900, 900]]], 120 => $gone], $near2), [['TRA-3436', 'THSR-1040', 'TRA-3300', 'TRA-3230'], [['TRA-3300', 111]]]);
same('多試：第一輪接得上就不試', $try(true, [30 => $early, 97 => $late1, 111 => $early], $near2)[0], ['TRA-3436', 'THSR-1040']);
same('接不上：都試過還是沒有，起點、終點都只寫距離', [array_values(array_unique(array_column($try(true, [30 => $late1, 97 => $late1, 111 => $late1, 120 => $late1], $near2)[1], 1))), array_values(array_unique(array_column($try(false, [30 => $gone, 97 => $gone, 111 => $gone, 120 => $gone], $near2)[1], 1)))], [[null], [null]]);
same('接不上：有一站接得上時，另一站接不上的不列', [$try(true, [30 => $early, 97 => $late1], [])[1], $try(false, [30 => ['*' => [[900, 900]]], 97 => ['*' => [[700, 700]]]], [])[1]], [[['TRA-3436', 30]], [['TRA-3436', 30]]]);
$half = (int) APP_PLAN_SECONDS * (int) APP_PLAN_MORE_PERCENT / 100;
$none = [30 => $late1, 97 => $late1, 111 => $early, 120 => $early];
same('多試：剩下的時間不到一半就不試，夠才試', [count($try(true, $none, $near2, [], ['until' => microtime(true) + $half - 0.5])[0]), count($try(true, $none, $near2, [], ['until' => microtime(true) + $half + 5])[0])], [2, 4]);
same('多試：公車開不到的車站、離另一端比較近的車站不試', [count($try(true, $none, [])[0]), count($try(true, $none, [[25.0143, 121.4638]])[0])], [2, 2]);
same('多試：指名高鐵時只試高鐵站', $try(true, $none, $near2, ['only' => 'hsr'])[0], ['THSR-1040']);
$both2 = ['stops' => function ($n) use ($LAKE) { return $n === '日月潭' ? [group($n, $LAKE[0], $LAKE[1])] : ($n === '佛光山' ? [group($n, TEMPLE[0], TEMPLE[1])] : []); }];
$mid = [st('TRA-4080', '嘉義', 23.4791, 120.441), st('TRA-3470', '斗六', 23.7117, 120.541), st('TRA-4220', '臺南', 22.9971, 120.2127), st('TRA-4170', '善化', 23.1332, 120.3066)];
$linked = null;
plan(['from' => at(null, '日月潭'), 'to' => at(null, '佛光山'), 'only' => 'rail', 'time' => 540], env($both2 + ['stations' => stations(array_merge($lake['stations'], $FAR, $mid)),
    'busReach' => function ($at, $o) use (&$linked, $mid) { $linked = $linked ?? []; return array_column(array_slice($mid, $o ? 0 : 2, 2), 'pos'); }, 'busPlan' => function ($a, $b) use (&$linked) { if ($linked !== null) { $linked[] = 1; } return []; }, 'journeys' => $give([trip('12:00', '13:40', 700)])] + $lake));
same('多試：兩頭都是地標時合計最多兩站', count($linked), 2);

same('多試：離另一端比地標還遠的車站（往反方向走），有別的可試就不用，沒有才試', [$try(true, $none, [$CHANGHUA['pos'], $FENGYUAN['pos']])[0], $try(true, $none, [$CHANGHUA['pos']])[0]], [['TRA-3436', 'THSR-1040', 'TRA-3230'], ['TRA-3436', 'THSR-1040', 'TRA-3360']]);
// 第一輪沒有班次、只接得上一頭，或多試的時候算不完
$calls = 0;
$round = function (array $first, $second, array $o = [], array $q = []) use ($try, $late1, $near2, &$calls) {
    $calls = 0;
    return $try(true, [30 => $late1, 97 => $late1, 111 => ['*' => [[380, 380]]], 120 => $late1], $near2, $q, $o + ['journeys' => function ($v) use ($first, $second, &$calls) {
        $calls++;
        return in_array($v['from'], ['TRA-3436', 'THSR-1040'], true) ? $first : (is_array($second) ? $second : $second($v));
    }]);
};
$go2 = trip('09:11', '10:33', 700, [['TRA-3300', 'TRA-WL', 'TRA-1000']]);
$go1 = trip('05:11', '10:33', 700, [['TRA-3230', 'TRA-WL', 'TRA-1000']]);
same('多試：第一輪一個方案都沒有時，有結果就採用（接得上、只有距離的都算）', [array_column($round([], [$go2])[1], 1), count($round([], [$go1])[1]) > 0], [[111], true]);
$stopBy = function ($e) { return function () use ($e) { throw new $e('x'); }; };
$slowOut = [trip('09:11', '10:33', 700, [['TRA-3436', 'TRA-WL', 'TRA-1000']])];
foreach (['AppTimeout' => '時間到', 'AppMemoryLow' => '記憶體快用完'] as $e => $name) {
    same('多試的時候' . $name . '：保留第一輪已經算好的', array_column($round($slowOut, $stopBy($e))[1], 1), [null]);
    $got = '';
    try {
        $round([], $stopBy($e));
    } catch (AppTimeout | AppMemoryLow $x) {
        $got = get_class($x);
    }
    same('多試的時候' . $name . '、第一輪什麼都沒有：往外丟', $got, $e);
}

// ---------------------------------------------------------------- 跨日

$cross = function (array $q, array $o) { return array_column(plan($q, env($o))['Cards'], 'CrossDay'); };
$rail = ['from' => at('TRA-1020'), 'only' => 'rail'];
same('跨日：當天、隔天早上才有車、車程跨過半夜', [$cross($rail + ['time' => 540], ['journeys' => $give([trip('09:20', '10:55', 700)])]), $cross($rail + ['time' => 1200], ['journeys' => $give([trip('07:10', '11:18', 700)])]),
    $cross($rail + ['time' => 1380], ['journeys' => $give([trip('23:30', '24:20', 700)])])], [[false], [true], [true]]);
same('跨日：幾點前要到，前一天晚上出發才算', [$cross($rail + ['time' => 660, 'by' => 'arr'], ['journeys' => $give([trip('09:11', '10:33', 700)])]), $cross($rail + ['time' => 660, 'by' => 'arr'], ['journeys' => $give([trip('22:12', '23:59', 700)])])], [[false], [true]]);
same('跨日：末班車看車真的開的時間，不看查詢的整天範圍', [$cross($rail + ['time' => 'last'], ['journeys' => $give([trip('22:12', '23:40', 700)])]), $cross($rail + ['time' => 'last'], ['journeys' => $give([trip('23:30', '24:20', 700)])])], [[false], [true]]);
same('跨日：火車當天到，前一晚就要搭接駁公車', array_map(function ($dep, $run) use ($cross, $give, $temple) {
    return $cross(['from' => at(null, '佛光山'), 'to' => at('TRA-1000'), 'only' => 'hsr', 'time' => 660, 'by' => 'arr'],
        ['busPlan' => $give([busTrip(110, 0)]), 'busRuns' => function () use ($run) { return [[$run, $run]]; }, 'journeys' => $give([trip($dep, '10:40', 1490, [['THSR-1070', 'THSR-HSRL', 'THSR-1000']])])] + $temple)[0] ?? null;
}, ['09:20', '05:30'], [420, 1380]), [false, true]);
$ride = ['nearest' => $give([stop(26)]), 'busPlan' => $give([busTrip(44, 0)]), 'busRuns' => function () { return [[360, 1500]]; }];
same('跨日：公車方案', [$cross(['only' => 'bus', 'time' => 540], $ride), $cross(['only' => 'bus', 'time' => 1420], $ride), $cross(['only' => 'bus', 'time' => 'first'], $ride)], [[false], [true], [false]]);

// ---------------------------------------------------------------- 完整動線：公車段的原始資料與每一段的時刻

$times = function (array $list) { return array_map(function ($t) { return [$t['DepartureMinute'], $t['ArrivalMinute']]; }, $list); };
$legTimes = function ($j, $t, $back, array $table) use ($runs, $day) { return appPlanCatch($j, $t, $back, false, $day + ['busRuns' => $runs($table)])[3] ?? null; };
$walked = $busOf(70, [['Type' => 'walk', 'Minutes' => 4], $leg(30), ['Type' => 'walk', 'Minutes' => 5], $leg(40), ['Type' => 'walk', 'Minutes' => 3]]);
$at30 = [30 => ['*' => [[610, 610], [660, 660]]], 40 => ['*' => [[650, 650], [700, 700]]]];
same('每一段的時刻：照班次往後接，走路接在下車之後、一開始的走路排在上車之前', $legTimes($walked, 600, false, $at30), [[606, 610], [610, 640], [640, 645], [650, 690], [690, 693]]);
same('每一段的時刻：要在幾點前到，從後面往前接', $legTimes($walked, 760, true, $at30), [[656, 660], [660, 690], [690, 695], [700, 740], [740, 743]]);
$d = $from([50 => ['*' => [[600, 600]]]], [trip('10:55', '12:30', 1460, $thsr)]);
$c = $d['Cards'][0];
same('接駁公車帶出整個方案，和公車查詢給的一樣', $c['Start']['Bus']['Journey'], busTrip(50, 0));
same('整趟的時刻：公車 10:00 開、10:50 到，火車 10:55 開、12:30 到', [$times($c['Start']['Bus']['Times']), $c['DepartureMinute'], $c['RailMinute'], $c['ArrivalMinute']], [[[600, 650]], 600, 655, 750]);
$d = plan(['to' => at(null, '佛光山'), 'time' => 540, 'only' => 'rail'], env(['busRuns' => $runs([110 => ['*' => [[700, 700]]]]), 'journeys' => $give([trip('09:20', '10:55', 1460)])] + $temple));
$c = $d['Cards'][0];
same('整趟的時刻：下車後的公車 11:40 開，抵達算到公車到站', [$times($c['Goal']['Bus']['Times']), $c['ArrivalMinute'], $c['Goal']['Access']], [[[700, 810]], 810, 'bus']);
same('比較過的車站沒有對過時刻，不帶公車方案', isset($d['Goals'][0]['Bus']['Journey']), false);
$d = plan(['only' => 'bus', 'time' => 540], env(['nearest' => $give([stop(26)]), 'busPlan' => $give([$walked]), 'busRuns' => $runs($at30)]));
$c = $d['Cards'][0];
same('公車方案：內容和公車查詢給的一樣，另外帶每一段的時刻', [$c['Journey'], $times($c['Times']), $c['DepartureMinute'], $c['ArrivalMinute']], [$walked, [[606, 610], [610, 640], [640, 645], [650, 690], [690, 693]], 606, 693]);

$quiet = env(['journeys' => $give([trip('09:20', '09:28', 40)])]);
$when = function (array $q) use ($quiet) { return array_values(plan($q + ['to' => at('TRA-1000')], $quiet)['At']); };
same('實際查的時刻條件：沒說的換成真的值，末班車的日期是營運日那一天', [$when(['date' => new DateTimeImmutable('2026-12-25'), 'week' => 5]), $when(['date' => new DateTimeImmutable('2026-12-25'), 'week' => 5, 'time' => 'last']), $when(['time' => 990, 'by' => 'arr', 'date' => new DateTimeImmutable('2026-12-25'), 'week' => 5])],
    [['2026-12-25', '08:00', 'dep', '2026-12-25'], ['2026-12-25', 'last', 'dep', '2026-12-26'], ['2026-12-25', '16:30', 'arr', '2026-12-25']]);
$again = function (array $q) use ($when) { $a = $when($q); return $when(['date' => new DateTimeImmutable($a[0]), 'week' => (int) (new DateTimeImmutable($a[0]))->format('w'), 'time' => in_array($a[1], ['first', 'last'], true) ? $a[1] : (int) substr($a[1], 0, 2) * 60 + (int) substr($a[1], 3), 'by' => $a[2]]) === $a; };
same('照實際查的條件再查一次是同一個條件', array_map($again, [[], ['time' => 'first'], ['time' => 'last'], ['time' => 540, 'by' => 'arr']]), [true, true, true, true]);

// ---------------------------------------------------------------- 時間上限在查詢的迴圈裡也看

$stopped = function ($f) { try { $f(); } catch (AppTimeout $e) { return true; } return false; };
$none = [];
$limit = ini_get('memory_limit');
$low = function ($mb, $until) use ($limit) {
    gc_mem_caches();
    if (ini_set('memory_limit', $mb) === false) {
        return '上限設不下去';
    }
    try {
        appTick($until);
        return false;
    } catch (AppMemoryLow $e) {
        return true;
    } finally {
        ini_set('memory_limit', $limit);
    }
};
$fill = str_repeat('x', 60 * 1048576);
$near = (int) ceil(memory_get_usage() / 1048576 / ((int) APP_PLAN_MEMORY_PERCENT + 3) * 100) . 'M';
same('記憶體：快到上限就停；沒帶時間上限的查詢、主機不限制時不看', [$low($near, INF), $low($near, null), $low('-1', INF), $low('1G', INF)], [true, false, false, false]);
unset($fill);
// 放掉一半、留下很多小空格：向系統要的量還是很高，但空格可以再用，不必停
$fill = [];
for ($i = 0; $i < 60000; $i++) {
    $fill[] = str_repeat('x', 1000);
}
for ($i = 0; $i < 60000; $i += 2) {
    unset($fill[$i]);
}
$near = (int) ceil(memory_get_usage(true) / 1048576 / ((int) APP_PLAN_MEMORY_PERCENT + 10) * 100);
same('記憶體：只是空格多、實際用得不多時不停', [memory_get_usage(true) > $near * 1048576 * (int) APP_PLAN_MEMORY_PERCENT / 100, $low($near . 'M', INF)], [true, false]);
unset($fill);
// 停之前先放掉可以再算的暫存，夠了就繼續；放了還是不夠才停
$memo = &appNetworkPrefixMemo();
$memo = ['x' => str_repeat('x', 150 * 1048576)];
$near = (int) ceil(memory_get_usage() / 1048576 / ((int) APP_PLAN_MEMORY_PERCENT + 3) * 100) . 'M';
same('記憶體：先放掉可以再算的暫存，夠了就不停', [$low($near, INF), count($memo)], [false, 0]);
unset($memo);
// 向系統要的量超過 APP_MEMORY_SYSTEM_PERCENT、實際用得不多（空格多）：先回收、清暫存，不停；剛清過、沒再多用多少時不再清
$fill = [];
for ($i = 0; $i < 60000; $i++) {
    $fill[] = str_repeat('x', 1000);
}
for ($i = 0; $i < 60000; $i += 2) {
    unset($fill[$i]);
}
$memo = &appNetworkPrefixMemo();
$cleaned = &appMemoryCleaned();
$sysTick = function ($mb) use ($limit) {
    if (ini_set('memory_limit', $mb . 'M') === false) {
        return '上限設不下去';
    }
    try {
        appTick(INF);
        return false;
    } catch (AppMemoryLow $e) {
        return true;
    } finally {
        ini_set('memory_limit', $limit);
    }
};
$cleaned = 0;
$memo = ['x' => 1];
$mb = (int) ceil(memory_get_usage(true) / 1048576 / ((int) APP_MEMORY_SYSTEM_PERCENT + 4) * 100);
same('記憶體：向系統要的量快到上限、實際用得不多時，先回收、清暫存，不停', [memory_get_usage() < $mb * 1048576 * (int) APP_PLAN_MEMORY_PERCENT / 100, $sysTick($mb), count($memo)], [true, false, 0]);
$memo = ['x' => 1];
same('記憶體：剛清過、實際用量沒再多用上限的 5% 時不再清', [$sysTick($mb), count($memo)], [false, 1]);
unset($memo, $cleaned, $fill);
same('逾時：班次查詢的迴圈裡會停', [$stopped(function () use (&$none) { appJourneysFromRoutes($none, [['legs' => []]], 0, false, 0, 1, 3, $n, null, microtime(true) - 1); }), $stopped(function () { appTick(null); appTick(microtime(true) + 60); })], [true, false]);

// ---------------------------------------------------------------- 車站沒有座標

$bare = st('TRA-9990', '無座標', 0, 0);
$bare['pos'] = $bare['out']['Position'] = null;
$nopos = ['stations' => stations(array_merge($NEAR, $FAR, [$ZUOYING, $bare])), 'stops' => placeAt('佛光山', TEMPLE), 'nearest' => $never, 'busPlan' => $give([]), 'journeys' => $give([trip('10:20', '10:28', 15)])];
$ends = function ($d) { return [$d['Reason'], count($d['Cards']), $d['Cards'][0]['Goal']['Station']['StationUID'] ?? null]; };
same('沒有座標：起訖都是車站時照樣查班次', [$ends(plan(['from' => at('TRA-9990')], env($nopos))), $ends(plan(['from' => at('TRA-1000'), 'to' => at('TRA-9990')], env($nopos)))], [['', 1, 'TRA-1000'], ['', 1, 'TRA-9990']]);
same('沒有座標：從目前位置、地標到那一站', [$ends(plan(['to' => at('TRA-9990')], env($nopos)))[2], $ends(plan(['from' => at(null, '佛光山'), 'to' => at('TRA-9990')], env($nopos)))[2]], ['TRA-9990', 'TRA-9990']);
same('沒有座標：地標附帶的車站不能核對，換成最近的', $ends(plan(['to' => at('TRA-9990', '佛光山')], env($nopos))), ['', 1, 'TRA-4470']);
same('沒有座標：從那一站到地標', $ends(plan(['from' => at('TRA-9990'), 'to' => at(null, '佛光山')], env($nopos)))[2], 'TRA-4470');
same('沒有座標：沒有任何車站可用時不出錯', plan(['to' => at(null, '佛光山')], env(['stations' => stations([$bare])] + $nopos + ['bus' => false]))['Cards'], []);

// ---------------------------------------------------------------- 同一 IP 同時一個、設定項目

$_SERVER['REMOTE_ADDR'] = '192.0.2.' . getmypid() % 250;
$a = queryRunSlot('plan_test', 1);
$b = queryRunSlot('plan_test', 1);
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
$c = queryRunSlot('plan_test', 1);
same('同時：同一 IP 第二個要等，別的 IP 不受影響，0＝不限制', [is_resource($a), $b, is_resource($c), queryRunSlot('plan_test', 0)], [true, false, true, null]);
preg_match_all('/\b(?:APP|QUERY)_PLAN_[A-Z_]+/', file_get_contents($root . '/libs/txapi/app/plan.php'), $m);
same('設定：plan.php 用到的數值都在 config.json', array_values(array_diff(array_unique($m[0]), array_keys(configItems()), ['APP_PLAN_FIRST', 'APP_PLAN_LAST'])), []);

// ---------------------------------------------------------------- HTTP 層：參數檢查與錯誤代碼

/** 跑一次 API → [HTTP 狀態碼, errorCode, 出錯的參數]；沒有錯誤時是 [200, null, null] */
$http = function ($query, $case = 'params') {
    $out = explode("\n", trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --call ' . $case . ' ' . escapeshellarg($query))));
    $status = (int) array_pop($out);
    $d = json_decode(implode("\n", $out), true);
    return [$status, $d['errorCode'] ?? null, $d['errorVars']['param'] ?? null, $d['data'] ?? null];
};
/* 說了縣市（*_scope）：那裡找得到時，另一端生活圈裡只是有這幾個字的不搶（桃園的「八德」到景美） */
$eight = function (array $stops, array $chance) {
    $e = ['stations' => [], 'bus' => true, 'until' => null, 'failed' => new ArrayObject(), 'nearest' => function () { return []; }, 'stops' => function () use ($stops) {
        return array_map(function ($x) { return ['StationName' => ['Zh_tw' => $x[0], 'En' => ''], 'City' => $x[1], 'Position' => ['Lat' => $x[2], 'Lon' => $x[3]], 'Size' => $x[4]]; }, $stops);
    }];
    $to = ['pos' => [24.9929, 121.5410], 'name' => ['Zh_tw' => '景美'], 'city' => 'TPE', 'region' => 'taipei', 'size' => 0, 'station' => null, 'exact' => true];
    return appPlaceFind(['word' => '八德', 'chance' => $chance, 'rail' => true, 'bus' => true], ['at' => $to], $e)[0]['city'];
};
$songshan = [['松山車站(八德)', 'TPE', 25.050, 121.577, 6], ['八德路四段', 'TPE', 25.0489, 121.572, 8], ['八德松信路口', 'TPE', 25.0497, 121.5735, 6], ['八德饒河街口', 'TPE', 25.0502, 121.576, 6]];
$bade = [['八德區公所', 'TAO', 24.9287, 121.2846, 4], ['八德國中', 'TAO', 24.931, 121.287, 4]];
same('同名：說了縣市、那裡只有含這幾個字的', [$eight(array_merge($songshan, $bade), ['TAO' => 1.0]), $eight(array_merge($songshan, $bade), ['TAO' => 0.8, 'TPE' => 0.1])], ['TAO', 'TAO']);
same('同名：沒說縣市、或說的縣市沒有這個名稱時，還是另一端的生活圈優先', [$eight(array_merge($songshan, $bade), []), $eight(array_merge($songshan, $bade), ['TNN' => 1.0])], ['TPE', 'TPE']);
same('同名：名稱相同的不受影響', $eight([['八德', 'TPE', 25.0489, 121.572, 8], $bade[0]], ['TAO' => 1.0]), 'TPE');

$ends = 'from_lat=25&from_lon=121.5&to_place=' . urlencode('佛光山');
foreach ([
    '正確的' => ['', [200, null, null]], '時刻 now、first、last' => ['&time=last&date=2026-12-25&by=arr&only=hsr&prefer=cheapest&max_transfers=0', [200, null, null]],
    '時刻格式' => ['&time=25:00', [400, 40020, 'time']], '日期不存在' => ['&date=2026-02-30', [400, 40020, 'date']], 'by' => ['&by=x', [400, 40020, 'by']], 'only' => ['&only=ship', [400, 40020, 'only']],
    'prefer' => ['&prefer=x', [400, 40020, 'prefer']], '轉乘次數' => ['&max_transfers=99', [400, 40020, 'max_transfers']], '只搭高鐵又不搭高鐵' => ['&only=hsr&no_hsr=1', [400, 40020, 'no_hsr']],
    '縣市代碼' => ['&to_scope=ZZZ', [400, 40020, 'to_scope']], '縣市的可能性' => ['&to_scope=TPE:1.5', [400, 40020, 'to_scope']], '座標和地點只能給一種' => ['&from_place=x', [400, 40020, 'from_place']], '座標超出範圍' => ['&from_lat=95', [400, 40020, 'from_lat']],
    '座標少一半' => ['&from_lon=', [400, 40020, 'from_lon']], '地點名稱太長' => ['&to_place=' . str_repeat('a', (int) APP_PLAN_NAME_MAX + 1), [400, 40020, 'to_place']],
] as $what => $x) {
    same('參數：' . $what, array_slice($http($ends . $x[0]), 0, 3), $x[1]);
}
same('參數：沒給起點、沒給終點', [array_slice($http('to_place=x'), 0, 3), array_slice($http('from_place=x'), 0, 3)], [[400, 40021, 'from'], [400, 40021, 'to']]);
same('錯誤代碼：算太久', array_slice($http($ends, 'timeout'), 0, 2), [503, 50324]);
foreach (['memoryLow' => '快到上限就停', 'memory' => '來不及檢查就用完（PHP 直接結束程式）'] as $case => $name) {
    $r = $http('from_lat=25&from_lon=121.5&to_lat=24&to_lon=121', $case);
    same('記憶體：' . $name . '，回查不到', [$r[0], $r[1], $r[3]], [200, null, appPlanNone()]);
}
same('錯誤代碼：別人正在重建資料、一個方案都沒有', array_slice($http('from_lat=25&from_lon=121.5&to_lat=24&to_lon=121', 'rebuild'), 0, 2), [503, 50325]);
same('錯誤代碼：資料查不成、一個方案都沒有', array_slice($http('from_lat=25&from_lon=121.5&to_lat=24&to_lon=121', 'down'), 0, 2), [503, 50323]);
same('錯誤代碼：同一 IP 前一個還沒算完', array_slice($http($ends, 'busy'), 0, 2), (int) QUERY_PLAN_IP_RUNNING > 0 ? [429, 42905] : [200, null]);

// ---------------------------------------------------------------- deprecated 的標記（真的開一台本機伺服器，看標頭；不需要離線資料）

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$null = ['file', '/dev/null', 'w'];
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/index.php'], [['file', '/dev/null', 'r'], $null, $null], $pipes, $root);
$get = function ($path) use ($port) {
    $body = false;
    for ($i = 0; $i < 50 && $body === false; $i++) {
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/txapi/' . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]));
        $body === false && usleep(100000);
    }
    $head = $http_response_header ?? [];
    $mark = array_values(array_filter($head, function ($h) { return stripos($h, 'Deprecation:') === 0; }));
    return [(int) (explode(' ', $head[0] ?? '')[1] ?? 0), $mark ? trim(substr($mark[0], 12)) : null, json_decode((string) $body, true)];
};
$funcs = array_column($get('app_trip')[2]['data']['funcs'] ?? [], null, 'func');
same('deprecated：功能清單只標 plan，其他欄位都在', [array_keys(array_filter($funcs, function ($f) { return !empty($f['deprecated']); })), $funcs['plan']['replacement'] ?? null, isset($funcs['plan']['url'], $funcs['plan']['params'])], [['plan'], 'app_trip/trips', true]);
$r = $get('app_trip/plan');
same('deprecated：plan 參數有錯時狀態碼照舊，也帶標頭', [$r[0], $r[2]['errorCode'] ?? null, $r[1]], [400, 40021, '@' . strtotime('2026-12-30T00:00:00+08:00')]);
same('deprecated：trips、journeys 沒有標頭', [$get('app_trip/trips?by=x')[1], $get('app_trip/journeys')[1]], [null, null]);
proc_terminate($server);
proc_close($server);
$meta = function ($func) use ($root) {
    $code = 'chdir($argv[1]); foreach (["config.php", "http.php", "sqlite.php", "tdx.php", "proxy.php", "ratelimit.php", "railcache.php", "txapi/txapi.php"] as $l) { require $argv[1] . "/libs/" . $l; } appContext("app_trip", $argv[2]); appSend(["x" => 1], ["seconds" => 1]);';
    $d = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$_SERVER["REQUEST_URI"] = "/"; ' . $code) . ' -- ' . escapeshellarg($root) . ' ' . $func), true);
    return [$d['data'] ?? null, $d['meta']['seconds'] ?? null, $d['meta']['deprecated'] ?? null];
};
same('deprecated：成功時 meta 多一個欄位，資料不變', $meta('plan'), [['x' => 1], 1, ['since' => '2026-12-30', 'use' => 'app_trip/trips']]);
same('deprecated：trips、journeys 的 meta 沒有', [$meta('trips')[2], $meta('journeys')[2]], [null, null]);

echo $count - $fail, ' 項通過、', $fail, " 項失敗\n";
exit($fail ? 1 : 0);
