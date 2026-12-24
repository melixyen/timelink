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
            'Legs' => array_fill(0, $transfers + 1, ['Type' => 'ride', 'RouteName' => ['Zh_tw' => 'R' . $min]])];
}
function stop($distance, $lat = 25.0134, $lon = 121.4628)
{
    return ['Scope' => 'NWT', 'StationID' => '1', 'StationName' => ['Zh_tw' => '板橋公車站'], 'Position' => ['Lat' => $lat, 'Lon' => $lon], 'Distance' => $distance];
}
function group($name, $lat, $lon, $stops = 1, $match = 'exact', $scope = 'KHH')
{
    return ['Scope' => $scope, 'City' => $scope, 'StationName' => ['Zh_tw' => $name], 'Position' => ['Lat' => $lat, 'Lon' => $lon], 'StopUIDs' => array_fill(0, $stops, 'x'), 'Match' => $match];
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
                 'stops' => function () { return []; }, 'nearest' => function () { return []; }, 'busPlan' => function () { return []; }, 'journeys' => function () { return []; }];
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
$thrown = false;
try {
    plan([], env(['journeys' => $down, 'nearest' => $down]));
} catch (RuntimeException $e) {
    $thrown = $e->getMessage() === 'down';
}
same('失敗：一個方案都沒有時當成失敗', $thrown, true);
$n = 0;
$slow = plan([], env(['until' => microtime(true) - 1, 'journeys' => function () use (&$n) { $n++; return [trip('09:04', '09:14', 22)]; }]));
same('逾時：先回已經查到的', [$n, count($slow['Cards']), $slow['Incomplete']], [1, 1, ['rail']]);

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
$feng = [group('逢甲橋', 24.17848, 120.73715, 2, 'prefix', 'TXG'), group('逢甲大學(福星路)', 24.17934, 120.64513, 3, 'prefix', 'TXG'), group('逢甲大學(逢甲路)', 24.17878, 120.64414, 1, 'prefix', 'TXG')];
$d = plan(['to' => at('TMRT-G7', '逢甲夜市')], env(['stations' => stations(array_merge([st('TMRT-G7', '文華高中', 24.172, 120.6595), st('TMRT-G3', '舊社', 24.182, 120.708)], $NEAR)),
    'stops' => function ($q) use ($feng) { return $q === '逢甲' ? $feng : []; }, 'journeys' => $give([trip('09:20', '11:28', 700)])]));
same('地標：名字相近的站牌散在各處時，挑站牌最多的那一帶', $goalOf($d), 'TMRT-G7');
$two = function () { return [group('中正公園', 25.13, 121.74, 9, 'exact', 'KEE'), group('中正公園', 22.63, 120.30, 1, 'exact', 'KHH')]; };
same('地標：同名時依縣市挑', round(plan(['to' => at(null, '中正公園', null, ['KHH'])], env(['stops' => $two]))['Destination']['Position']['Lat'], 2), 22.63);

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

echo $count - $fail, ' 項通過、', $fail, " 項失敗\n";
exit($fail ? 1 : 0);
