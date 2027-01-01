<?php
/**
 * 旅程的鐵路＋公車路由搜尋：鐵路和公車放在同一張網裡找，分成兩段，互不相干。
 *
 *   1. 找路由（appTripNetFind）：不對時刻，轉乘當成剛好接得上，每次轉乘固定加 APP_NET_WAIT 分鐘；只跳過那個時間沒車的公車（appTripNetOpen）。
 *      從兩頭找公車：起點這一頭最多連搭兩班，終點這一頭只搭直達終點或轉一次就到的（appTripNetTail），中間走鐵路或國道客運。
 *      只看站序、站間車程與步行，一輪搭一班車（鐵路、公車都算），最多 APP_NET_RIDES 輪（兩端都是車站時 APP_TRIPS_BUS_RAIL_RIDES）；每個地方留幾種來法，再從終點往回收，
 *      剩下「從哪裡搭到哪裡」的路段
 *   2. 對時刻（appTripNetMatch）：拿找到的路段對時刻表與公車的班次推算（busruns.php），接得起來的才是方案
 *
 * 地點的代碼：車站是 StationUID（字串）；公車是「站牌地點」的編號（整數）：同一個站位、或同名而且 APP_BUS_OD_SAME_NAME_M 公尺內的站牌合成一個
 * （和 busod.php 認定同一處的規則相同）。
 *
 * 公車路網（站序、站間車程、站牌地點的位置）從 sqlite/bus.sqlite 整理成一個緊湊的檔案（appBusNetFile），建的時機（Melix 2026-12-29）：
 *   後臺更新資料（同步完成、手動重建、換回上一版、本機鏡像 --build）後接著建（appBusNetRefresh）；
 *   查詢時還沒有檔案、或和現在的資料庫對不上，當場建；檔案在、但要查的公車不在裡面（資料可能被手動換過），全部重算再查一次（AppBusNetStale）。
 * 整數都是 4 位元組，用到哪一條路線才拆哪一條：整份拆成 PHP 陣列要多用好幾倍的記憶體。
 * 裡面沒有班次，只有每條路線星期幾的哪幾個小時有車
 */

const APP_NET_VERSION = 7;          // 檔案格式或整理的規則改變時 +1
const APP_NET_DAYS = 8;             // hours 每個樣式記幾種日子：星期日到星期六、例假日
const APP_NET_CELL = [300, 330];    // 找附近站牌用的格子：緯度、經度各幾個 1e-5 度（約 330 公尺）
const APP_NET_CUT = 480;            // 離終點走路幾秒以內就不再轉車
const APP_NET_NIGHT = 360;          // 末班車最晚到隔天幾分（06:00）才從起站發車
const APP_NET_IDLE = 60;            // 等超過幾分鐘就當成那時候沒有車，換別的路線再找一次
const APP_NET_AHEAD = 120;          // 公車幾分鐘內會從起站發車（推算到上車那一站）才算那時候有車
const APP_NET_AGAIN = 60;           // 對完時刻比找路由時估的慢這麼多分鐘以上才再找
const APP_NET_PASSES = 6;           // 查首末班時最多找幾輪路由（appTripNetDay）
const APP_NET_LONG = 45;            // 鐵路搭超過幾分鐘才另外列其他選擇
const APP_NET_SPEED = 2167;         // 估「最快還要多久」用的車速：公尺／分（130 km/h）；遠的用高鐵的 5000（另加 6 分鐘）

/** 路網檔和資料庫對不上：要查的公車不在檔案裡，或檔案裡的公車資料庫沒有 */
class AppBusNetStale extends RuntimeException
{
}

// ================================================================
// 公車路網檔

function appBusNetFile()
{
    return TDX_CACHE_DIR . '/app_bus_net.bin';
}

/** 公車路網：['bin', 'at'（各段在 bin 的位置）, 'ps', 'qo', 'lat', 'lon', 'cell', 'co', 'hours', 'keys', 'city'，
 * 'id'（哪一次建的）, 'made'（這次才建的）, 'saved'（有存進檔案）, 'skip'（沒收的樣式：只有一站、站太多、找不到路線）]，存在物件裡，傳來傳去不會複製。
 * $rebuild：現在用的這一份對不上資料庫，全部重算（別人已經重建好就直接用） */
function appBusNet($rebuild = false)
{
    static $net = null;
    if ($net !== null && !$rebuild) {
        return $net;
    }
    $stale = $net->id ?? null;
    $file = appBusNetFile();
    $sig = function () {
        return sha1(implode('|', [APP_NET_VERSION, json_encode(appBusDb()->meta('built_at')), APP_BUS_OD_SPEED_CITY, APP_BUS_OD_SPEED_INTERCITY, APP_BUS_OD_LONG_METERS, APP_BUS_OD_LONG_PERCENT, APP_BUS_OD_DWELL_MIN, APP_BUS_OD_SAME_NAME_M, APP_BUS_RUN_TURN_MINUTES, APP_BUS_THRU_METERS,
                                  APP_BUS_OD_FREEWAY_PERCENT, json_encode([appRegions()['city'], appRegions()['adj']])]));
    };
    $made = false;
    $saved = true;
    $looks = 0;
    // 有人正在建時一律等它好（約 3 秒），不先用舊的：舊的路網和新的資料庫對不起來
    $x = rebuildOnce('bus_net', $file . '.lock', [
        'ready' => function () use ($file, $sig, $stale, $rebuild, &$looks) {
            if ($looks++ > 0 || $rebuild) {
                appBusDb(true);   // 等的時候資料庫可能也換過，重新開檔再比
            }
            $s = is_file($file) ? (string) @file_get_contents($file) : '';
            $n = strpos($s, "\n");
            $h = $n ? json_decode(substr($s, 0, $n), true) : null;
            return is_array($h) && ($h['sig'] ?? '') === $sig() && strlen($s) === $n + 1 + $h['size'] && !($rebuild && $h['id'] === $stale) ? [$h, substr($s, $n + 1)] : null;
        },
        'build' => function () use ($file, $sig, &$made, &$saved) {
            list($h, $bin) = appBusNetBuild();
            $h = ['sig' => $sig(), 'id' => bin2hex(random_bytes(8)), 'size' => strlen($bin)] + $h;
            $made = true;
            // 寫不進去就只用這一次算好的
            $saved = rebuildWrite($file, json_encode($h) . "\n" . $bin);
            return [$h, $bin];
        },
    ]);
    list($h, $bin) = $x;
    $ints = function ($k) use ($h, &$bin) { return array_values(unpack('l' . $h['at'][$k][1], $bin, $h['at'][$k][0])); };
    $net = (object) ['id' => $h['id'], 'thru' => $h['thru'], 'made' => $made, 'saved' => $saved, 'index' => null, 'first' => null, 'skip' => array_flip($h['skip']),
                     'at' => array_map(function ($a) { return $a[0]; }, $h['at']), 'city' => $h['city'], 'ps' => $ints('ps'), 'qo' => $ints('qo'), 'lat' => $ints('lat'), 'lon' => $ints('lon'),
                     'cell' => array_flip($ints('cell')), 'co' => $ints('co'), 'hours' => $ints('hours'), 'keys' => explode("\n", substr($bin, $h['at']['keys'][0], $h['at']['keys'][1])), 'bin' => $bin];
    return $net;
}

/** 後臺更新公車資料後先建好路網檔，第一個查詢的人就不用等；失敗不影響資料更新，查詢時會再建 */
function appBusNetRefresh()
{
    $t = microtime(true);
    try {
        $net = appBusNet();
        return ['ok' => $net->saved, 'rebuilt' => $net->made, 'seconds' => round(microtime(true) - $t, 1)] + ($net->saved ? [] : ['error' => 'cannot write ' . basename(appBusNetFile())]);
    } catch (Throwable $e) {
        error_log('[bus_net] ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** 一條子路線每個方向、變體的每一站離起站幾分：['方向|變體' => [站序 => 分]]；路網檔沒有完整記的回 null（appBusRunSubs 改讀資料庫） */
function appBusNetLags($net, $sub)
{
    if ($net->first === null) {
        $net->first = [];
        foreach ($net->keys as $pt => $k) {
            $net->first[strstr($k, '|', true)] = $net->first[strstr($k, '|', true)] ?? $pt;
        }
    }
    $out = [];
    for ($pt = $net->first[$sub] ?? PHP_INT_MAX; isset($net->keys[$pt]); $pt++) {
        list($s, $dir, $var) = explode('|', $net->keys[$pt]);
        if ($s !== $sub || $pt >= $net->thru) {
            break;
        }
        $l = unpack('s' . ($net->ps[$pt + 1] - $net->ps[$pt]), $net->bin, $net->at['lag'] + $net->ps[$pt] * 2);
        if ($l[1] < 0) {
            return null;
        }
        $out[$dir . '|' . $var] = $l;
    }
    return $out ?: null;
}

/** 每個樣式（$keys）星期日到星期六哪幾個小時有車：[樣式×7＋星期幾 => 位元]（appBusRunHours） */
function appBusNetHours(array $keys)
{
    $out = array_fill(0, count($keys) * APP_NET_DAYS, 0);
    $by = [];
    foreach ($keys as $pt => $k) {
        $by[strstr($k, '|', true)][] = $pt;
    }
    foreach (array_chunk($by, APP_BUS_RUN_BATCH, true) as $part) {
        $all = appBusRunSubs(array_map('strval', array_keys($part)), true);
        foreach ($part as $sub => $list) {
            foreach ($list as $pt) {
                list(, $dir, $var) = explode('|', $keys[$pt]);
                for ($w = 0; $w < APP_NET_DAYS; $w++) {
                    $out[$pt * APP_NET_DAYS + $w] = appBusRunHours($all[$sub], (int) $dir, (int) $var, $w);
                }
            }
        }
        unset($all);
    }
    appBusRunSubs([], true);
    return $out;
}

/**
 * 整理公車路網 → [檔頭, 內容]。各段：
 *   ps    第幾個樣式（子路線＋方向＋變體）從第幾站開始（最後多一個結尾）
 *   stop  每一站是哪一個地點＋1（沒有座標是 0），乘以 4，加上 1＝國道客運只能上車、2＝只能下車
 *   sec   每一站離起站幾秒（照 appBusOdMinutes 的速度，還沒乘國道客運的比例；有逐站時刻的國道客運照班表，appBusRunTimes）
 *   lag   每一站離起站幾分（兩個位元組一站，appBusRunSubs 的 lag，對時刻用）；站序不是從 1 連續的子路線整條記 -1，用的時候再讀資料庫
 *   qo、qx 每個地點有哪些樣式的第幾站：樣式×1024＋第幾站
 *   lat、lon、area 地點的位置（1e-5 度）與縣市（第幾個，一個位元組）
 *   cell、co、cp 每一格有哪些地點
 *   hours 每個樣式星期日到星期六、例假日（HOLIDAY_WEEK）各一個整數：哪幾個小時從起站發車（appBusRunHours）
 *   keys  每個樣式是「子路線|方向|變體|路線|1＝國道客運、2＝兩端縣市相隔很遠的國道客運、3＝sec 照班表的國道客運（不再乘比例）」
 * 檔頭的 thru：從第幾個樣式起，是到底站接著開回程的（busthru.php）：去程的後面幾站只能上車、接著回程的前面幾站只能下車，秒數和分鐘照樣從去程的起站算。
 *   方向寫成「方向+從去程的第幾站開始+去程有幾站」；上車的站不同、能坐到的地方不一樣時，分成好幾個樣式
 */
function appBusNetBuild()
{
    $db = appBusDb();
    // 站牌 → 地點：從每支站牌各自一處開始，同站位、同名又很近的併在一起
    $up = range(0, (int) $db->value('SELECT MAX(rowid) FROM stop'));
    $root = function ($x) use (&$up) {
        while ($up[$x] !== $x) {
            $x = $up[$x] = $up[$up[$x]];
        }
        return $x;
    };
    $last = null;
    foreach ($db->run('SELECT rowid AS id, scope, station_id FROM stop WHERE lat IS NOT NULL ORDER BY scope, station_id') as $r) {
        if ($last !== null && $last['scope'] === $r['scope'] && $last['station_id'] === $r['station_id'] && appBusOdHasSid($r)) {
            $up[$root((int) $r['id'])] = $root((int) $last['id']);
        }
        $last = $r;
    }
    $dLat = (int) ceil(APP_BUS_OD_SAME_NAME_M / 1.1132);
    $recent = [];
    foreach ($db->run('SELECT rowid AS id, name_zh, lat, lon FROM stop WHERE lat IS NOT NULL ORDER BY name_zh, lat') as $r) {
        $recent = array_filter($recent, function ($x) use ($r, $dLat) { return $x['name_zh'] === $r['name_zh'] && $r['lat'] - $x['lat'] <= $dLat; });
        foreach ($recent as $x) {
            if ($root((int) $x['id']) !== $root((int) $r['id']) && appBusOdDist($x, $r) <= APP_BUS_OD_SAME_NAME_M) {
                $up[$root((int) $r['id'])] = $root((int) $x['id']);
            }
        }
        $recent[] = $r;
    }
    $place = [];
    $lat = $lon = $n = $area = $city = [];
    foreach ($db->run('SELECT rowid AS id, lat, lon, city FROM stop WHERE lat IS NOT NULL ORDER BY rowid') as $r) {
        $k = $root((int) $r['id']);
        $p = $place[$k] ?? ($place[$k] = count($place));
        $lat[$p] = ($lat[$p] ?? 0) + (int) $r['lat'];
        $lon[$p] = ($lon[$p] ?? 0) + (int) $r['lon'];
        $n[$p] = ($n[$p] ?? 0) + 1;
        $area[$p] = $area[$p] ?? ($city[(string) $r['city']] ?? ($city[(string) $r['city']] = count($city)));
    }
    foreach ($n as $p => $x) {
        $lat[$p] = intdiv($lat[$p], $x);
        $lon[$p] = intdiv($lon[$p], $x);
    }
    unset($n);

    // 樣式的站序與站間車程
    $route = [];
    foreach ($db->run('SELECT s.subroute_uid, s.direction, s.variant, s.route_uid, r.scope, r.route_type FROM subroute s JOIN route r ON r.route_uid = s.route_uid') as $r) {
        $route[$r['subroute_uid'] . '|' . $r['direction'] . '|' . $r['variant']] = [$r['route_uid'], $r['scope'], (int) $r['route_type']];
    }
    $timed = appBusRunTimes(array_values(array_unique(array_map(function ($k) { return strstr($k, '|', true); }, array_keys(array_filter($route, function ($r) { return $r[2] === APP_BUS_TYPE_FREEWAY; }))))));
    $bin = ['stop' => '', 'sec' => '', 'lag' => ''];
    $odd = [];   // 有樣式沒收、或站序不連續的子路線
    $skip = [];  // 沒收的樣式
    $ps = [];
    $keys = [];
    $count = 0;
    $list = [];
    $pair = [];  // 同一條子路線的站序：'方向|變體' => 站牌列
    $thru = [];  // 到底站接著開回程的樣式
    $flush = function ($key) use (&$bin, &$ps, &$keys, &$count, &$list, &$odd, &$skip, &$pair, &$thru, $route, $timed) {
        // 找不到路線、或站太多的不收
        if (count($list) > 1 && count($list) < 1024 && isset($route[$key])) {
            list($uid, $scope, $type) = $route[$key];
            $free = $type === APP_BUS_TYPE_FREEWAY;
            $far = $free && appCitiesApart($list[0]['city'], end($list)['city']);
            $table = $timed[$key] ?? null;
            $stop = $sec = $lag = [];
            $min = $cum = $long = 0;
            $last = null;
            foreach ($list as $i => $r) {
                if ($last !== null) {
                    $d = appBusOdDist($last, $r);
                    $d = is_finite($d) ? $d : 0;
                    $min += appBusOdDrive($scope, $d, appBusOdLong($d), 1);
                    $cum += $d;
                    $long += appBusOdLong($d);
                }
                $last = $r;
                $stop[] = $r['place'] * 4 + ($free ? [1 => 1, -1 => 2][(int) $r['boarding']] ?? 0 : 0);
                $sec[] = $table !== null ? $table[(int) $r['seq']] : (int) round($min * 60);
                $lag[] = $table !== null ? (int) round($table[(int) $r['seq']] / 60) : ($i ? (int) round(appBusOdMinutes(['scope' => $scope, 'route_type' => $type], $cum, $long, $i, $list[0], $r)) : 0);
                if ((int) $r['seq'] !== $i + 1) {
                    $odd[strstr($key, '|', true)] = true;
                }
            }
            $ps[] = $count;
            $keys[] = $key . '|' . $uid . '|' . ($table !== null ? 3 : ($far ? 2 : (int) $free));
            $bin['stop'] .= pack('l*', ...$stop);
            $bin['sec'] .= pack('l*', ...$sec);
            $bin['lag'] .= pack('s*', ...$lag);
            $count += count($list);
            // 另一個方向剛才讀過了：兩邊互相接
            list($sub, $dir, $var) = explode('|', $key);
            $pair = ($pair['sub'] ?? '') === $sub ? $pair : ['sub' => $sub];
            $pair[$dir . '|' . $var] = $list;
            $other = $free || $dir > 1 ? null : $pair[(1 - $dir) . '|' . $var] ?? null;
            foreach ($other === null ? [] : [[$dir, $list, $other], [1 - $dir, $other, $list]] as list($x, $a, $b)) {
                $thru = array_merge($thru, appBusNetThru([$sub, $x, $var, $uid], ['scope' => $scope, 'route_type' => $type], $a, $b));
            }
        } else {
            $odd[strstr($key, '|', true)] = true;
            $skip[] = $key;
        }
        $list = [];
    };
    $key = null;
    foreach ($db->run('SELECT q.subroute_uid, q.direction, q.variant, q.seq, q.boarding, t.rowid AS id, t.name_zh, t.lat, t.lon, t.city FROM seq q JOIN stop t ON t.stop_uid = q.stop_uid
                       ORDER BY q.subroute_uid, q.direction, q.variant, q.seq') as $r) {
        $k = $r['subroute_uid'] . '|' . $r['direction'] . '|' . $r['variant'];
        if ($key !== null && $k !== $key) {
            $flush($key);
        }
        $key = $k;
        $r['place'] = $r['lat'] === null ? 0 : $place[$root((int) $r['id'])] + 1;
        $list[] = $r;
    }
    $flush($key);
    $first = count($keys);
    foreach ($thru as list($sub, $k, $stop, $sec, $lag)) {
        // 站序不連續的，路網檔裡沒有每一站的分鐘
        if (!isset($odd[$sub]) && count($stop) < 1024) {
            $ps[] = $count;
            $keys[] = $k;
            $bin['stop'] .= pack('l*', ...$stop);
            $bin['sec'] .= pack('l*', ...$sec);
            $bin['lag'] .= pack('s*', ...$lag);
            $count += count($stop);
        }
    }
    $ps[] = $count;
    unset($up, $place, $route, $timed, $pair, $thru);
    foreach ($keys as $pt => $k) {
        if (isset($odd[strstr($k, '|', true)])) {
            $x = ($ps[$pt + 1] - $ps[$pt]) * 2;
            $bin['lag'] = substr_replace($bin['lag'], str_repeat(pack('s', -1), $x / 2), $ps[$pt] * 2, $x);
        }
    }

    // 每個地點有哪些樣式的第幾站
    $qo = array_fill(0, count($lat) + 1, 0);
    $stops = array_values(unpack('l*', $bin['stop']));
    foreach ($stops as $x) {
        if ($x >= 4) {
            $qo[$x >> 2]++;
        }
    }
    for ($i = 1, $m = count($qo); $i < $m; $i++) {
        $qo[$i] += $qo[$i - 1];
    }
    $at = $qo;
    $qx = array_fill(0, end($qo), 0);
    foreach ($keys as $pt => $_) {
        for ($i = $s = $ps[$pt]; $i < $ps[$pt + 1]; $i++) {
            if ($stops[$i] >= 4) {
                $qx[$at[($stops[$i] >> 2) - 1]++] = $pt << 10 | ($i - $s);
            }
        }
    }
    unset($stops, $at);

    // 格子
    $of = [];
    foreach ($lat as $p => $x) {
        $of[$p] = appBusNetCell($x, $lon[$p]);
    }
    asort($of);
    $cell = array_values(array_unique($of));
    $co = [0];
    $prev = null;
    $i = 0;
    foreach ($of as $c) {
        if ($prev !== null && $c !== $prev) {
            $co[] = $i;
        }
        $prev = $c;
        $i++;
    }
    $co[] = $i;

    $int = function (array $a) {
        $s = '';
        foreach (array_chunk($a, 4096) as $x) {
            $s .= pack('l*', ...$x);
        }
        return $s;
    };
    ksort($area);
    $bin['hours'] = $int(appBusNetHours($keys));
    $bin += ['ps' => $int($ps), 'qo' => $int($qo), 'qx' => $int($qx), 'lat' => $int($lat), 'lon' => $int($lon), 'cell' => $int($cell), 'co' => $int($co), 'cp' => $int(array_keys($of)),
             'keys' => implode("\n", $keys), 'area' => implode('', array_map('chr', $area))];
    $pos = 0;
    $head = [];
    foreach ($bin as $k => $s) {
        $head[$k] = [$pos, in_array($k, ['keys', 'area'], true) ? strlen($s) : intdiv(strlen($s), 4)];
        $pos += strlen($s);
    }
    return [['at' => $head, 'thru' => $first, 'skip' => $skip, 'city' => array_map('strval', array_keys($city))], implode('', $bin)];
}

/**
 * 到底站接著開回程的樣式：$key [子路線, 方向, 變體, 路線]，$rt 路線列，$a、$b 兩個方向的站牌列（多一個 place）→ [[子路線, 樣式的 keys, stop, sec, lag], …]
 */
function appBusNetThru(array $key, array $rt, array $a, array $b)
{
    $m = count($a);
    $reach = appBusThruReach($a, $b);
    // 底站和回程的某一站是同一處時，從底站上車等於從那裡上車
    if ($reach) {
        for ($j = 0; $j <= $reach[$m - 1]; $j++) {
            if ($a[$m - 1]['place'] && $a[$m - 1]['place'] === $b[$j]['place']) {
                $reach[$m - 1] = $j - 1;
            }
        }
    }
    $group = [];
    foreach ($reach as $i => $max) {
        if ($max >= 0 && $a[$i]['place']) {
            $group[$max][] = $i;
        }
    }
    if (!$group) {
        return [];
    }
    // 整條接起來，每一站離起站幾秒、幾分
    $turn = (int) APP_BUS_RUN_TURN_MINUTES;
    $sec = $lag = [0];
    $min = $cum = $long = 0;
    $all = array_merge($a, $b);
    for ($i = 1; $i < count($all); $i++) {
        $d = appBusOdDist($all[$i - 1], $all[$i]);
        $d = is_finite($d) ? $d : 0;
        $one = $i === $m && $all[$i - 1]['name_zh'] === $all[$i]['name_zh'] ? 0 : 1;
        $min += appBusOdDrive($rt['scope'], $d, appBusOdLong($d), $one) + ($i === $m ? $turn : 0);
        $sec[$i] = (int) round($min * 60);
        $lag[$i] = (int) round($min);
    }
    $out = [];
    foreach ($group as $max => $on) {
        // 過了底站只坐到附近幾站的，在底站下車走過去就好，不另外收（少一半的樣式，找路由比較快）
        $far = array_filter(array_slice($b, 0, $max + 1), function ($r) use ($a, $m) { return $r['place'] && appBusOdDist($a[$m - 1], $r) > APP_BUS_OD_WALK_NEAR_M; });
        if (!$far) {
            continue;
        }
        $i0 = min($on);
        $stop = [];
        for ($i = $i0; $i < $m; $i++) {
            $stop[] = in_array($i, $on, true) ? $a[$i]['place'] * 4 + 1 : 0;
        }
        for ($j = 0; $j <= $max; $j++) {
            $stop[] = $b[$j]['place'] ? $b[$j]['place'] * 4 + 2 : 0;
        }
        $n = count($stop);
        $out[] = [$key[0], $key[0] . '|' . $key[1] . '+' . $i0 . '+' . $m . '|' . $key[2] . '|' . $key[3] . '|0', $stop, array_slice($sec, $i0, $n), array_slice($lag, $i0, $n)];
    }
    return $out;
}

function appBusNetCell($lat, $lon)
{
    return intdiv($lat, APP_NET_CELL[0]) * 100000 + intdiv($lon, APP_NET_CELL[1]);
}

/** $lat、$lon（1e-5 度）附近 $meters 公尺內的站牌地點：[地點 => 公尺] */
function appBusNetNear($net, $lat, $lon, $meters)
{
    $kx = 1.1132 * cos(deg2rad($lat / 1e5));
    $a = (int) ceil($meters / 1.1132 / APP_NET_CELL[0]);
    $b = (int) ceil($meters / $kx / APP_NET_CELL[1]);
    $c = appBusNetCell($lat, $lon);
    $out = [];
    for ($i = -$a; $i <= $a; $i++) {
        for ($j = -$b; $j <= $b; $j++) {
            $x = $net->cell[$c + $i * 100000 + $j] ?? null;
            if ($x === null) {
                continue;
            }
            foreach (unpack('l' . ($net->co[$x + 1] - $net->co[$x]), $net->bin, $net->at['cp'] + $net->co[$x] * 4) as $p) {
                $m = hypot(($net->lat[$p] - $lat) * 1.1132, ($net->lon[$p] - $lon) * $kx);
                if ($m <= $meters) {
                    $out[$p] = $m;
                }
            }
        }
    }
    return $out;
}

/** 站牌（StopUID）→ 站牌地點的編號；沒有路線停靠、沒有座標的不在裡面 */
function appBusNetPlaces($net, array $stops)
{
    $index = $net->index = $net->index ?? array_flip(array_map(function ($k) { return implode('|', array_slice(explode('|', $k), 0, 3)); }, $net->keys));
    foreach (appBusDb()->allIn('SELECT DISTINCT subroute_uid, direction, variant FROM seq WHERE stop_uid IN ({in})', $stops) as $r) {
        $k = $r['subroute_uid'] . '|' . $r['direction'] . '|' . $r['variant'];
        if (!isset($index[$k]) && !isset($net->skip[$k])) {
            throw new AppBusNetStale('公車路網檔沒有 ' . $k);
        }
    }
    $out = [];
    foreach (appBusDb()->allIn('SELECT q.stop_uid, q.subroute_uid, q.direction, q.variant,
                                       (SELECT COUNT(*) FROM seq b WHERE b.subroute_uid = q.subroute_uid AND b.direction = q.direction AND b.variant = q.variant AND b.seq < q.seq) AS n
                                FROM seq q WHERE q.rowid IN (SELECT MIN(rowid) FROM seq WHERE stop_uid IN ({in}) GROUP BY stop_uid)', $stops) as $r) {
        $pt = $index[$r['subroute_uid'] . '|' . $r['direction'] . '|' . $r['variant']] ?? null;
        $x = $pt === null ? 0 : unpack('l', $net->bin, $net->at['stop'] + ($net->ps[$pt] + $r['n']) * 4)[1];
        if ($x >= 4) {
            $out[$r['stop_uid']] = ($x >> 2) - 1;
        }
    }
    return $out;
}

/** 一個樣式的 [每一站（地點＋1）×4＋上下車限制, 每一站離起站幾秒, 站數] */
function appBusNetPattern($net, $pt)
{
    $s = $net->ps[$pt];
    $n = $net->ps[$pt + 1] - $s;
    return [array_values(unpack('l' . $n, $net->bin, $net->at['stop'] + $s * 4)), array_values(unpack('l' . $n, $net->bin, $net->at['sec'] + $s * 4)), $n];
}

/** 一個樣式的第 $i 站：1＝只能上車、2＝只能下車（國道客運、接著開回程的） */
function appBusNetLimit($net, $pt, $i)
{
    return ord($net->bin[$net->at['stop'] + ($net->ps[$pt] + $i) * 4]) & 3;
}

/** 停靠這個地點的樣式：[樣式×1024＋第幾站, …] */
function appBusNetStops($net, $p)
{
    $n = $net->qo[$p + 1] - $net->qo[$p];
    return $n ? unpack('l' . $n, $net->bin, $net->at['qx'] + $net->qo[$p] * 4) : [];
}

// ================================================================
// 第一段：找路由（不看時刻）

/** 走這麼遠要幾秒（appPlanMinutes） */
function appTripNetWalk($meters)
{
    return max(1, appPlanMinutes($meters)) * 60;
}

/** 附近的車站：[StationUID => 公尺]；$lat、$lon 是 1e-5 度 */
function appTripNetStations($lat, $lon, $meters)
{
    static $cell = null, $pos = [];
    if ($cell === null) {
        $cell = [];
        foreach (appStationPositions() as $u => $x) {
            $pos[$u] = [(int) round($x['Lat'] * 1e5), (int) round($x['Lon'] * 1e5)];
            $cell[appBusNetCell(...$pos[$u])][] = $u;
        }
    }
    $kx = 1.1132 * cos(deg2rad($lat / 1e5));
    $a = (int) ceil($meters / 1.1132 / APP_NET_CELL[0]);
    $b = (int) ceil($meters / $kx / APP_NET_CELL[1]);
    $c = appBusNetCell($lat, $lon);
    $out = [];
    for ($i = -$a; $i <= $a; $i++) {
        for ($j = -$b; $j <= $b; $j++) {
            foreach ($cell[$c + $i * 100000 + $j] ?? [] as $u) {
                $m = hypot(($pos[$u][0] - $lat) * 1.1132, ($pos[$u][1] - $lon) * $kx);
                if ($m <= $meters) {
                    $out[$u] = $m;
                }
            }
        }
    }
    return $out;
}

/** 這次查詢搭得到的鐵路（$d：transferRouterData）：['lines' => [['st', 'arr', 'dep'（秒）, 'od'｜null], …], 'at' => [車站 => [[第幾條, 第幾站], …]], 'ban' => 不搭的列車]。停靠站一樣的列車只留最快的一班 */
function appTripNetRail(array &$d, $extra)
{
    $ban = [];
    if ($extra) {
        $type = $extra & APP_EXTRA_NO_EXPRESS ? array_column(appDb()->all("SELECT train_key, train_type_code FROM train WHERE system = 'TRA'"), 'train_type_code', 'train_key') : [];
        foreach ($d['trips'] as $ti => $tr) {
            if (!appClassAllowed($extra, $tr['system'], isset($type[$tr['key']]) ? appTrainClassByType($type[$tr['key']]) : APP_CLASS_LOCAL)) {
                $ban[$ti] = true;
            }
        }
    }
    $lines = [];
    foreach ($d['trips'] as $ti => $tr) {
        if (isset($ban[$ti])) {
            continue;
        }
        $k = implode(',', $tr['st']);
        $min = end($tr['arr']) - $tr['dep'][0];
        if (!isset($lines[$k]) || $min < $lines[$k]['min']) {
            $lines[$k] = ['st' => $tr['st'], 'arr' => $tr['arr'], 'dep' => $tr['dep'], 'od' => null, 'min' => $min];
        }
    }
    $lines = array_values($lines);
    foreach ($d['patterns'] as $k => $p) {
        $lines[] = ['st' => $p['st'], 'arr' => $p['arr'], 'dep' => $p['dep'], 'od' => isset($p['od']) ? $k : null];
    }
    $at = [];
    foreach ($lines as $x => $l) {
        foreach ($l['st'] as $i => $u) {
            $at[$u][] = [$x, $i];
        }
    }
    return ['lines' => $lines, 'at' => $at, 'ban' => $ban];
}

/**
 * 兩端的生活圈不同而且不相鄰（中長途，和 trunk.php 同一套）：公車只在兩端的生活圈與相鄰的生活圈裡接車站，中間走鐵路，不沿路展開公車。
 * 回 [net->city 的第幾個縣市 => 1 起點這一頭、2 終點這一頭、3 兩頭都算、0 都不是]，上下車要在同一頭；同一個或相鄰的生活圈、判斷不出來時回 null（不限制）
 */
function appTripNetSides($net, array $from, array $to)
{
    $R = appRegions();
    $of = array_map(function ($c) use ($R) { return $R['city'][$c] ?? null; }, $net->city);
    $at = function (array $l) use ($net, $R, $of) {
        asort($l);
        foreach ($l as $u => $_) {
            $k = is_int($u) ? $of[ord($net->bin[$net->at['area'] + $u])] : ($R['of'][$u] ?? null);
            if ($k !== null) {
                return $k;
            }
        }
        return null;
    };
    $a = $at($from);
    $b = $at($to);
    if ($a === null || $b === null || $a === $b || isset($R['adj'][$a][$b])) {
        return null;
    }
    $in = function ($k, $x) use ($R) { return $k !== null && ($k === $x || isset($R['adj'][$x][$k])); };
    return array_map(function ($k) use ($a, $b, $in) { return ($in($k, $a) ? 1 : 0) | ($in($k, $b) ? 2 : 0); }, $of);
}

/**
 * 終點這一頭用得到的公車：[樣式 => 在第幾站以前上車才有用]。直達終點的，和轉一次就能搭上直達路線的（在直達路線的最後 APP_NET_TAIL_MINUTES 分鐘內轉）。
 * 中途下火車時只接這些公車：從終點往回查，不用在每個車站把附近的公車全部試一遍。$to [地點 => 走到終點幾秒]
 */
function appTripNetTail($net, array $to)
{
    $last = function (array $places) use ($net) {
        $r = [];
        foreach ($places as $u) {
            foreach (is_int($u) ? appBusNetStops($net, $u) : [] as $x) {
                if ($x >> 10 < $net->thru || appBusNetLimit($net, $x >> 10, $x & 1023) !== 1) {
                    $r[$x >> 10] = max($r[$x >> 10] ?? 0, $x & 1023);
                }
            }
        }
        return $r;
    };
    $tail = $last(array_keys($to));
    $near = [];
    foreach ($tail as $pt => $j) {
        list($stop, $sec) = appBusNetPattern($net, $pt);
        for ($i = $j - 1; $i >= 0 && $sec[$j] - $sec[$i] <= (int) APP_NET_TAIL_MINUTES * 60; $i--) {
            if ($stop[$i] >= 4 && ($pt < $net->thru || ($stop[$i] & 3) !== 2)) {
                $near[($stop[$i] >> 2) - 1] = true;
            }
        }
    }
    foreach (array_keys($near) as $u) {
        $near += appBusNetNear($net, $net->lat[$u], $net->lon[$u], (int) APP_NET_WALK_BUS);
    }
    foreach ($last(array_keys($near)) as $pt => $j) {
        $tail[$pt] = max($tail[$pt] ?? 0, $j);
    }
    return $tail;
}

/**
 * 找路由：從起點到終點可能用得到的路段。
 * $ends：[起點, 終點]，各是 ['pos' => [緯, 經]（1e-5 度）, 'at' => [地點 => 走過去幾秒]]；$rail：appTripNetRail｜null（不搭鐵路）；$net：appBusNet｜null（不搭公車）；
 * $o：rides（最多搭幾班）、keep（每個地點留幾種來法）、cap（全程最多幾秒；沒有就不限）、ban（不搭的公車樣式）、until（appTick）
 * → ['legs' => [上車地點 => [下車地點 => true]], 'walks' => [下車地點 => [下一個上車地點 => 秒]], 'from', 'to'（含起訖那一站所在的轉乘群組）, 'left' => [[地點 => 從起點到這裡最快幾秒], [地點 => 從這裡到終點最快幾秒]], 'best' => 最快幾秒｜null]
 */
function appTripNetFind(array &$d, $rail, $net, array $ends, array $o = [])
{
    $until = $o['until'] ?? null;
    $rides = $o['rides'] ?? max(1, (int) APP_NET_RIDES);
    $wait = max(0, (int) APP_NET_WAIT) * 60;
    $late = max(0, (int) APP_NET_LATE) * 60;
    $keep = $o['keep'] ?? max(1, (int) APP_NET_KEEP);
    $ban = $o['ban'] ?? [];
    $m = $d['m'];
    // 起訖是車站時，同一個轉乘群組裡走得到的車站也算
    $spread = function (array $at, $out) use ($m, $rail) {
        $all = $at;
        foreach ($rail === null ? [] : $at as $u => $w) {
            foreach (is_int($u) ? [] : ($m['groupOf'][$u] ?? []) as $g) {
                foreach ($m['groups'][$g]['Stations'] as $x) {
                    $v = $x['StationUID'];
                    $z = $v === $u ? null : ($out ? transferWalk($m, $u, $v, true) : transferWalk($m, $v, $u, true));
                    if ($z !== null) {
                        $all[$v] = min($all[$v] ?? INF, $w + (int) ($z['Minutes'] * 60));
                    }
                }
            }
        }
        return $all;
    };
    $from = $spread($ends[0]['at'], true);
    $to = $spread($ends[1]['at'], false);
    // 沒開的交通工具，那一種地點不用
    $use = function ($u) use ($rail, $net) { return is_int($u) ? $net !== null : $rail !== null; };
    $from = array_filter($from, $use, ARRAY_FILTER_USE_KEY);
    $to = array_filter($to, $use, ARRAY_FILTER_USE_KEY);

    $side = $rail === null || $net === null ? null : appTripNetSides($net, $from, $to);
    $area = $net === null ? 0 : $net->at['area'];

    // 轉車時走得到的地點：[地點 => 秒]。只記車站的；站牌有好幾萬個，算一次很快，記著太占記憶體
    $near = [];
    $pos = appStationPositions();
    $walks = function ($u) use (&$near, $m, $pos, $rail, $net) {
        if (isset($near[$u])) {
            return $near[$u];
        }
        $l = [];
        if (is_int($u)) {
            foreach (appBusNetNear($net, $net->lat[$u], $net->lon[$u], (int) APP_NET_WALK_BUS) as $p => $x) {
                $l[$p] = appTripNetWalk($x);
            }
            foreach ($rail === null ? [] : appTripNetStations($net->lat[$u], $net->lon[$u], (int) APP_NET_WALK_RAIL) as $v => $x) {
                $l[$v] = appTripNetWalk($x);
            }
            return $l;
        }
        if (isset($m['change'][$u])) {
            $l[$u] = (int) round($m['change'][$u]['Minutes'] * 60);
        }
        foreach ($m['groupOf'][$u] ?? [] as $g) {
            foreach ($m['groups'][$g]['Stations'] as $x) {
                $v = $x['StationUID'];
                $z = $v === $u ? null : transferWalk($m, $u, $v);
                if ($z !== null) {
                    $l[$v] = (int) round($z['Minutes'] * 60);
                }
            }
        }
        foreach ($net === null || !isset($pos[$u]) ? [] : appBusNetNear($net, (int) round($pos[$u]['Lat'] * 1e5), (int) round($pos[$u]['Lon'] * 1e5), (int) APP_NET_WALK_RAIL) as $p => $x) {
            $l[$p] = appTripNetWalk($x);
        }
        return $near[$u] = $l;
    };
    // 從這個地點到終點，再快也要幾秒
    list($lat, $lon) = $ends[1]['pos'];
    $least = [];
    $bound = function ($u) use (&$least, $lat, $lon, $net, $pos) {
        list($a, $b) = is_int($u) ? [$net->lat[$u], $net->lon[$u]] : (isset($pos[$u]) ? [$pos[$u]['Lat'] * 1e5, $pos[$u]['Lon'] * 1e5] : [$lat, $lon]);
        $x = hypot(($a - $lat) * 1.1132, $b - $lon);
        return $least[$u] = (int) (60 * min($x / APP_NET_SPEED, $x / 5000 + 6));
    };

    // 比最快的慢太多就不找：慢一半，至少 APP_NET_SLACK_MIN、最多 APP_NET_SLACK_MAX 分
    $hard = $o['cap'] ?? PHP_INT_MAX;
    $best = PHP_INT_MAX;
    $cap = $hard;
    $ready = $from;     // 最早幾秒可以在這裡上車
    $first = [];        // 最早幾秒到這裡
    $by = [];           // [下車地點 => [上車地點 => 幾秒到×2^20＋坐幾秒]]：有好幾萬筆，合成一個整數才省記憶體
    $new = [];          // 這一輪到得更早的地點
    $reach = function ($u, $t, $b, $ride) use (&$first, &$by, &$new, &$best, &$cap, &$least, $hard, $bound, $to, $late, $keep) {
        if (isset($to[$u]) && $t + $to[$u] < $best) {
            $best = $t + $to[$u];
            $cap = min($hard, $best + max((int) APP_NET_SLACK_MIN * 60, min((int) APP_NET_SLACK_MAX * 60, intdiv($best, 2))));
        }
        $v = $first[$u] ?? PHP_INT_MAX;
        if ($v !== PHP_INT_MAX && $t > $v + $late || $t + ($least[$u] ?? $bound($u)) >= $cap) {
            return;
        }
        if (!isset($by[$u][$b]) || $t < $by[$u][$b] >> 20) {
            $by[$u][$b] = $t << 20 | $ride;
            // 只會用到最早的幾種：太多時先丟掉後面的，省記憶體
            if (count($by[$u]) > $keep * 2) {
                asort($by[$u]);
                $by[$u] = array_slice($by[$u], 0, $keep, true);
            }
        }
        if ($t < $v) {
            $first[$u] = $t;
            $new[$u] = true;
        }
    };
    // 出發的時刻：[星期幾, 秒, 可以晚幾分鐘出發]；沒有（以抵達為準，不知道幾點出發）時不跳過
    list($week, $t0, $more) = $o['clock'] ?? [null, 0, 0];
    // 終點這一頭的公車；從起點只搭了一班公車、還沒搭鐵路就到得了的地點
    $tail = $net === null ? [] : appTripNetTail($net, $to);
    $head = [];
    $mark = $ready;
    for ($k = 1; $k <= $rides && $mark; $k++) {
        appTick($until);
        $new = [];
        $line = $bus = [];   // 這一輪要看的路線 → 從第幾站開始
        foreach ($mark as $u => $t) {
            if (is_int($u)) {
                foreach ($side !== null && !$side[ord($net->bin[$area + $u])] ? [] : appBusNetStops($net, $u) as $x) {
                    $pt = $x >> 10;
                    $i = $x & 1023;
                    // 接著開回程的：只能在去程那一段上車；轉車時從底站上車的，走到回程的第一站搭就好
                    if (isset($ban[$pt]) || $pt >= $net->thru && (appBusNetLimit($net, $pt, $i) === 2 || $k > 1 && $i === 0 && appBusNetLimit($net, $pt, 1) === 2) || $k > 1 && $i >= ($tail[$pt] ?? 0) && !isset($head[$u]) && substr($net->keys[$pt], -1) === '0') {
                        continue;
                    }
                    if (!isset($bus[$pt]) || $i < $bus[$pt]) {
                        $bus[$pt] = $i;
                    }
                }
            } else {
                foreach ($rail['at'][$u] ?? [] as list($x, $i)) {
                    if (!isset($line[$x]) || $i < $line[$x]) {
                        $line[$x] = $i;
                    }
                }
            }
        }
        foreach ($line as $x => $i) {
            $l = $rail['lines'][$x];
            $p = $l['od'] === null ? null : $d['patterns'][$l['od']];
            $base = $on = null;
            for ($n = count($l['st']); $i < $n; $i++) {
                $u = $l['st'][$i];
                if ($on !== null) {
                    $ride = $p === null ? $l['arr'][$i] - $l['dep'][$on] : transferPatternTravel($d, $p, $on, $i)[0];
                    $reach($u, $mark[$l['st'][$on]] + $ride, $l['st'][$on], $ride);
                }
                if (isset($mark[$u]) && ($on === null || $mark[$u] - $l['dep'][$i] < $base)) {
                    $base = $mark[$u] - $l['dep'][$i];
                    $on = $i;
                }
            }
        }
        appTick($until);
        $z = 0;
        foreach ($bus as $pt => $i) {
            if (++$z % 200 === 0) {
                appTick($until);
            }
            list($stop, $sec, $n) = appBusNetPattern($net, $pt);
            $scale = substr($net->keys[$pt], -1) === '2' ? (int) APP_BUS_OD_FREEWAY_PERCENT / 100 : 1;
            $base = $on = null;
            $at = 0;
            for (; $i < $n; $i++) {
                $u = ($stop[$i] >> 2) - 1;
                if ($u < 0) {
                    continue;
                }
                $s = $scale === 1 ? $sec[$i] : (int) ($sec[$i] * $scale);
                if ($on !== null && ($stop[$i] & 3) !== 1) {
                    $t = $base + $s;
                    // 大多數的站都已經到過、又慢很多：先擋掉，不必呼叫函式
                    if ((!isset($first[$u]) || $t <= $first[$u] + $late || isset($to[$u])) && ($side === null || $side[ord($net->bin[$area + $u])] & $here)) {
                        $reach($u, $t, $on, $s - $at);
                    }
                }
                if (isset($mark[$u]) && ($stop[$i] & 3) !== 2 && ($on === null || $mark[$u] - $s < $base) && ($side === null || $side[ord($net->bin[$area + $u])])
                    && ($week === null || appTripNetOpen($net, $pt, $week, $t0 + $mark[$u] - $s, false, APP_NET_AHEAD + $more))) {
                    $base = $mark[$u] - $s;
                    $on = $u;
                    $at = $s;
                    $here = $side === null ? 0 : $side[ord($net->bin[$area + $u])];
                }
            }
        }
        if ($k === $rides) {
            break;
        }
        $mark = $head = [];
        foreach ($new as $u => $_) {
            // 終點就在旁邊：不再轉車
            if (($to[$u] ?? PHP_INT_MAX) <= APP_NET_CUT) {
                continue;
            }
            foreach ($walks($u) as $v => $w) {
                $t = $first[$u] + $w + $wait;
                if ($t < ($ready[$v] ?? PHP_INT_MAX) && $t < $cap) {
                    $mark[$v] = $ready[$v] = $t;
                    if ($k === 1 && is_int($u)) {
                        $head[$v] = true;
                    } else {
                        unset($head[$v]);
                    }
                }
            }
        }
    }

    // 從終點往回收：每個地方留幾種來法，只收全程在上限內的
    $legs = $change = $rest = $done = $front = [];
    foreach ($to as $u => $w) {
        if (isset($by[$u])) {
            $rest[$u] = $w;
            $front[$u] = true;
        }
    }
    $pick = [];
    for ($k = 1; $k <= $rides && $front; $k++) {
        appTick($until);
        $next = [];
        foreach ($front as $s => $_) {
            if (!isset($pick[$s])) {
                asort($by[$s]);
                $max = (reset($by[$s]) >> 20) + $late;
                $pick[$s] = array_filter(array_slice($by[$s], 0, $keep, true), function ($x) use ($max) { return $x >> 20 <= $max; });
            }
            foreach ($pick[$s] as $b => $x) {
                $t = ($x & 0xFFFFF) + $rest[$s];
                if ($ready[$b] + $t > $cap) {
                    continue;
                }
                $legs[$b][$s] = true;
                if ($t >= ($done[$b] ?? PHP_INT_MAX)) {
                    continue;
                }
                $done[$b] = $t;
                foreach ($walks($b) as $q => $w) {
                    if (!isset($by[$q])) {
                        continue;
                    }
                    $change[$q][$b] = $w;
                    $x = $t + $w + $wait;
                    if ($x < ($rest[$q] ?? PHP_INT_MAX) && $first[$q] + $x <= $cap) {
                        $rest[$q] = $x;
                        $next[$q] = true;
                    }
                }
            }
        }
        $front = $next;
    }
    $last = [];
    foreach ($legs as $l) {
        foreach ($l as $s => $_) {
            $last[$s] = $first[$s];
        }
    }
    return ['legs' => $legs, 'walks' => $change, 'left' => [$last, $done], 'from' => $from, 'to' => $to, 'best' => $best === PHP_INT_MAX ? null : $best];
}

// ================================================================
// 第二段：對時刻

/** 完全沒有班次資料、不知道幾點有車的公車（appBusRunHours 每個小時都是 1）：[樣式 => true] */
function appTripNetUnknown($net, $week)
{
    $out = [];
    $week = holidayDayType($week);
    for ($pt = 0, $n = count($net->keys); $pt < $n; $pt++) {
        if ($net->hours[$pt * APP_NET_DAYS + $week] === (1 << 30) - 1) {
            $out[$pt] = true;
        }
    }
    return $out;
}

/** 國道客運的樣式（BusRouteType 13，不搭國道客運時用）：[樣式 => true]。市區公車、一般公路客運走高速公路的不算 */
function appTripNetCoaches($net)
{
    $out = [];
    foreach ($net->keys as $pt => $k) {
        if (substr($k, -1) !== '0') {
            $out[$pt] = true;
        }
    }
    return $out;
}

/** 找到的路段對時刻表用的資料，查一次查詢建一份：$axis＝$d 的營運日是查詢那天的後幾天。$ban：不搭的列車，$skip：不搭的公車樣式。$whole：查首末班，等再久都算，不用沒有班次資料的公車 */
function appTripNetClock(array $ban, $net, DateTimeInterface $day, $axis, $until = null, $whole = false, array $skip = [])
{
    return (object) ['whole' => $whole, 'ban' => $ban, 'skip' => $skip, 'net' => $net, 'day' => $day, 'axis' => $axis, 'until' => $until, 'rail' => [], 'bus' => [], 'pattern' => [], 'runs' => [], 'idle' => []];
}

/** 這個樣式照估計的車程，$t 秒（從起站算起的發車時刻，查詢那天 0 時起；$week 是那天星期幾）以後 $ahead 分鐘內（$back：以前）有沒有車發。前後各多看 15 分鐘，車程是估的 */
function appTripNetOpen($net, $pt, $week, $t, $back = false, $ahead = APP_NET_AHEAD)
{
    $a = (int) floor(($t / 60 - ($back ? $ahead : 0) - 15) / 60);
    $b = (int) floor(($t / 60 + ($back ? 0 : $ahead) + 15) / 60);
    // 前一天開到凌晨的、隔天的也看
    for ($n = (int) floor($a / 24) - 1, $end = (int) floor($b / 24); $n <= $end; $n++) {
        $lo = max(0, $a - $n * 24);
        $hi = min(29, $b - $n * 24);
        if ($lo <= $hi && $net->hours[$pt * APP_NET_DAYS + holidayDayType((($week + $n) % 7 + 7) % 7)] >> $lo & (1 << $hi - $lo + 1) - 1) {
            return true;
        }
    }
    return false;
}

/** 這個樣式的第 $i 站，$t 秒以後（$back：以前）不久有沒有車 */
function appTripNetServed($c, $pt, $i, $t, $back)
{
    $n = $c->net;
    return appTripNetOpen($n, $pt, (int) $c->day->format('w'), $t - unpack('l', $n->bin, $n->at['sec'] + ($n->ps[$pt] + $i) * 4)[1], $back, $c->whole ? 1440 : APP_NET_AHEAD);
}

/** 從 $a 直接開到 $b、可以在這兩站上下車的公車：[樣式×2^20＋第幾站上車×1024＋第幾站下車, …]（幾萬筆，合成一個整數才省記憶體） */
function appTripNetBuses($c, $a, $b)
{
    $k = $a . '-' . $b;
    if (isset($c->bus[$k])) {
        return $c->bus[$k];
    }
    $n = $c->net;
    $on = [];
    foreach (appBusNetStops($n, $a) as $x) {
        $on[$x >> 10][] = $x & 1023;
    }
    $out = [];
    foreach (appBusNetStops($n, $b) as $x) {
        $pt = $x >> 10;
        $j = $x & 1023;
        foreach (isset($c->skip[$pt]) ? [] : $on[$pt] ?? [] as $i) {
            if ($i < $j && appBusNetLimit($n, $pt, $i) !== 2 && appBusNetLimit($n, $pt, $j) !== 1) {
                $out[] = $pt << 20 | $i << 10 | $j;
            }
        }
    }
    return $c->bus[$k] = $out;
}

/**
 * 一個樣式：['sub', 'dir', 'var', 'route', 'free'（國道客運）, 'seq' => [第幾站 => 站序]｜null（從 1 起連續）, 'lag'（每一站離起站幾分，兩個位元組一站）, 'offs' => 站間時間代碼 => 同 lag, 'span' => 首末班]。
 * 用到的有上千個，只留對時刻要的：appBusRunSubs 的原始資料由 appTripNetLoad 分批讀、用完就放掉
 */
function appTripNetPattern($c, $pt)
{
    if (!isset($c->pattern[$pt])) {
        list($sub, $dir, $var, $route, $free) = explode('|', $c->net->keys[$pt]);
        $x = appBusRunSubs([$sub], false, $c->net)[$sub];
        $thru = $pt >= $c->net->thru ? array_map('intval', explode('+', $dir)) : null;
        $lag = $x['lag'][(int) $dir . '|' . $var] ?? null;
        if ($lag === null || count($lag) !== ($thru ? $thru[2] : $c->net->ps[$pt + 1] - $c->net->ps[$pt])) {
            throw new AppBusNetStale('公車資料庫和路網檔的站數不同：' . $sub);
        }
        // 站間時間：每一站幾分，沒寫的站用估的
        $offs = array_map(function ($o) use ($lag) {
            return pack('s*', ...array_values(array_replace($lag, array_intersect_key($o, $lag))));
        }, $x['offs']);
        if ($thru) {
            list($lag, $offs) = appTripNetThru($c->net, $pt, $thru, $x['offs']);
        }
        $c->pattern[$pt] = ['sub' => $sub, 'dir' => (int) $dir, 'var' => (int) $var, 'route' => $route, 'free' => $free !== '0',
                            'seq' => array_key_first($lag) === 1 && array_key_last($lag) === count($lag) ? null : array_keys($lag), 'lag' => pack('s*', ...$lag),
                            'offs' => $offs, 'span' => $x['span'][(int) $dir . '|' . $var] ?? [null, null], 'thru' => $thru];
    }
    return $c->pattern[$pt];
}

/** 到底站接著開回程的樣式：每一站離去程起站幾分 → [照估的 [第幾站（從 1 起） => 分], 站間時間代碼 => 同 lag 的 pack]。$thru：[方向, 從去程的第幾站開始, 去程有幾站]；$offs：去程的站間時間 */
function appTripNetThru($net, $pt, array $thru, array $offs)
{
    list(, $i0, $m) = $thru;
    $lag = unpack('s' . ($net->ps[$pt + 1] - $net->ps[$pt]), $net->bin, $net->at['lag'] + $net->ps[$pt] * 2);
    return [$lag, array_map(function ($o) use ($lag, $i0, $m) {
        // 回程從到底站的時刻接著算
        $late = ($o[$m] ?? $lag[$m - $i0]) - $lag[$m - $i0];
        $r = [];
        foreach ($lag as $n => $x) {
            $r[] = $n + $i0 > $m ? $x + $late : $o[$n + $i0] ?? $x;
        }
        return pack('s*', ...$r);
    }, $offs)];
}

/** 把這些樣式的班次一次讀好：$t 分（$back：以前）附近的那幾天；其他天要用時再讀 */
function appTripNetLoad($c, array $pts, $t, $back)
{
    $by = [];
    foreach ($pts as $pt => $_) {
        if (!isset($c->pattern[$pt])) {
            $by[strstr($c->net->keys[$pt], '|', true)][] = $pt;
        }
    }
    $day = (int) floor($t / 1440);
    $min = $t - $day * 1440;
    // 早上才可能搭到前一天開到半夜的，下午以後才可能等到隔天的
    $days = array_merge($min < ($back ? 900 : APP_NET_NIGHT + 60) ? [$day - 1] : [], [$day], !$back && $min > 900 ? [$day + 1] : []);
    foreach (array_chunk($by, APP_BUS_RUN_BATCH, true) as $part) {
        appTick($c->until);
        appBusRunSubs(array_map('strval', array_keys($part)), true, $c->net);
        foreach ($part as $list) {
            foreach ($list as $pt) {
                foreach ($days as $n) {
                    appTripNetRuns($c, $pt, $n);
                }
            }
        }
    }
    appBusRunSubs([], true);
}

/** 一個樣式在查詢日後第 $n 天的班次（null＝沒有資料可以判斷）：['at' => 起站發車的分鐘（依序）, 'off' => 站間時間代碼｜null（都沒有）, 'span' => 只有首末班的 [起, 迄]｜null] */
function appTripNetRuns($c, $pt, $n)
{
    $k = $pt . '|' . $n;
    if (array_key_exists($k, $c->runs)) {
        return $c->runs[$k];
    }
    $p = appTripNetPattern($c, $pt);
    $x = appBusRunSubs([$p['sub']], false, $c->net)[$p['sub']];
    $date = $c->day->modify(($n < 0 ? '' : '+') . $n . ' days');
    $week = holidayDayType($date->format('w'));
    $ymd = $date->format('Y-m-d');
    $starts = appBusRunStarts($x, $p['dir'], $p['var'], $week, $ymd) ?? appBusRunTurn($x, $p['dir'], $p['var'], $week, $ymd);
    if ($starts !== null) {
        $off = array_column($starts, 1);
        $r = ['at' => array_column($starts, 0), 'off' => array_filter($off) ? $off : null, 'span' => null];
        // 前後幾天多半一樣，共用同一份省記憶體
        $prev = $c->runs[$pt . '|' . ($n - 1)] ?? null;
        return $c->runs[$k] = $prev === $r ? $prev : $r;
    }
    list($plain, $holiday) = $p['span'];
    $span = (in_array($week, [0, 6, HOLIDAY_WEEK], true) ? $holiday : null) ?? $plain;
    return $c->runs[$k] = $span === null ? null : ['at' => [], 'off' => null, 'span' => $span];
}

/** 排好的時刻裡第一個 >= $t 的（$back：最後一個 <= $t 的）；沒有回 null */
function appTripNetNext(array $list, $t, $back)
{
    $lo = 0;
    $hi = count($list);
    while ($lo < $hi) {
        $mid = ($lo + $hi) >> 1;
        if ($back ? $list[$mid] <= $t : $list[$mid] < $t) {
            $lo = $mid + 1;
        } else {
            $hi = $mid;
        }
    }
    return $list[$back ? $lo - 1 : $lo] ?? null;
}

/** 一個樣式的第 $i 站，$t 分以後最早（$back：以前最晚）的一班：[幾分, 時刻是不是照班次資料推算的, 是不是另外加了等車的時間（不知道幾點有車）]；那個營運日沒有了回 null。規則同 appPlanBusAt */
function appTripNetBusAt($c, $pt, $i, $t, $back)
{
    $wait = max(0, (int) APP_PLAN_BUS_WAIT);
    $p = appTripNetPattern($c, $pt);
    $lag = unpack('s', $p['lag'], $i * 2)[1];
    $from = (int) floor(($t - APP_PLAN_FIRST) / 1440) * 1440 + APP_PLAN_FIRST;
    $best = null;
    // 前一天開到半夜的也要看
    for ($n = (int) floor($from / 1440) - 1, $end = (int) floor(($from + 1440) / 1440); $n <= $end; $n++) {
        // 這一天的末班車都過了，或前面找到的比這一天任何一班都早：不用看
        if ($n < $end && ($n + 1) * 1440 + APP_NET_NIGHT + $lag < ($back ? $from : $t) || !$back && $best !== null && $best < $n * 1440) {
            continue;
        }
        $r = appTripNetRuns($c, $pt, $n);
        if ($r === null) {
            return $c->whole ? null : [$back ? $t - $wait : $t + $wait, false, true];
        }
        $z = $n * 1440 + $lag;
        $x = null;
        if ($r['span'] !== null) {
            list($a, $b) = [$r['span'][0] + $z, $r['span'][1] + $z];
            $x = ($back ? $t < $a : $t > $b) ? null : ($back ? max($a, min($b, $t - $wait)) : min($b, max($a, $t + $wait)));
        } elseif ($r['off'] === null) {
            $x = appTripNetNext($r['at'], $t - $z, $back);
            $x = $x === null ? null : $x + $z;
        } else {
            foreach ($r['at'] as $j => $m) {
                $o = $p['offs'][$r['off'][$j] ?? ''] ?? null;
                $y = $m + $n * 1440 + ($o === null ? $lag : unpack('s', $o, $i * 2)[1]);
                if (($back ? $y <= $t : $y >= $t) && ($x === null || ($back ? $y > $x : $y < $x))) {
                    $x = $y;
                }
            }
        }
        if ($x !== null && $x >= $from && $x < $from + 1440 && ($best === null || ($back ? $x > $best : $x < $best))) {
            $best = $x;
            $held = $r['span'] !== null;
        }
    }
    return $best === null ? null : [$best, true, $held];
}

/** 一段公車坐幾分鐘：和 appBusOdMinutes 一樣，只是站間車程先算好了 */
function appTripNetBusMinutes($c, $pt, $i, $j)
{
    $p = appTripNetPattern($c, $pt);
    $n = $c->net;
    $int = function ($k, $x) use ($n, $pt) { return unpack('l', $n->bin, $n->at[$k] + ($n->ps[$pt] + $x) * 4)[1]; };
    $min = ($int('sec', $j) - $int('sec', $i)) / 60;
    if (substr($n->keys[$pt], -1) === '3') {
        return (int) round(max(1, $min));
    }
    $city = function ($x) use ($n, $int) { return $n->city[ord($n->bin[$n->at['area'] + ($int('stop', $x) >> 2) - 1])]; };
    return (int) round($p['free'] && appCitiesApart($city($i), $city($j)) ? $min * (int) APP_BUS_OD_FREEWAY_PERCENT / 100 : $min);
}

/** 從 $a 直接到 $b，$t 秒以後最早到（$back：$t 秒以前到、最晚出發）的一班：['dep', 'arr'（秒，從查詢那天 0 時起）, …]；沒有回 null */
function appTripNetRide(array &$d, $c, $a, $b, $t, $back)
{
    $best = null;
    $take = function ($dep, $arr, array $x) use (&$best, $back) {
        if ($best === null || ($back ? [$dep, -$arr] > [$best['dep'], -$best['arr']] : [$arr, -$dep] < [$best['arr'], -$best['dep']])) {
            $best = ['dep' => $dep, 'arr' => $arr] + $x;
        }
    };
    if (is_int($a)) {
        $min = $back ? (int) floor($t / 60) : (int) ceil($t / 60);
        $hits = $known = [];
        foreach (appTripNetBuses($c, $a, $b) as $x) {
            list($pt, $i, $j) = [$x >> 20, $x >> 10 & 1023, $x & 1023];
            // 那時候沒有車：不用讀班次
            if (!appTripNetServed($c, $pt, $back ? $j : $i, $t, $back)) {
                $known[explode('|', $c->net->keys[$pt])[3]] = true;
                continue;
            }
            $ride = appTripNetBusMinutes($c, $pt, $i, $j);
            $x = appTripNetBusAt($c, $pt, $i, $back ? $min - $ride : $min, $back);
            $route = appTripNetPattern($c, $pt)['route'];
            if ($x === null || $x[1]) {
                $known[$route] = true;
            }
            // 要等很久、或沒有車了
            if ($x === null || abs($x[0] - ($back ? $min - $ride : $min)) > APP_NET_IDLE) {
                $c->idle[$pt] = true;
            }
            if ($x !== null) {
                $hits[] = [$route, $x, $ride, $pt, $i, $j];
            }
        }
        foreach ($hits as list($route, $x, $ride, $pt, $i, $j)) {
            // 同一條路線有的子路線有班次資料時，不用沒有資料的（appTripsBusKnown）
            if ($x[1] || !isset($known[$route])) {
                $take($x[0] * 60, ($x[0] + $ride) * 60, ['bus' => [$pt, $i, $j], 'held' => $x[2]]);
            }
        }
        return $best;
    }
    $k = $a . '-' . $b;
    if (!isset($c->rail[$k])) {
        $dep = $arr = $sys = [];
        foreach ($d['stationTrips'][$a] ?? [] as list($ti, $i)) {
            $j = isset($c->ban[$ti]) ? false : array_search($b, array_slice($d['trips'][$ti]['st'], $i + 1), true);
            if ($j !== false) {
                $dep[] = $d['trips'][$ti]['dep'][$i];
                $arr[] = $d['trips'][$ti]['arr'][$i + 1 + $j];
                $sys[] = $d['trips'][$ti]['system'];
            }
        }
        $q = [];
        foreach ($d['stationPatterns'][$a] ?? [] as list($pk, $i)) {
            $p = $d['patterns'][$pk];
            $j = array_search($b, array_slice($p['st'], $i + 1), true);
            if ($j !== false) {
                $q[] = [array_column(transferPatternDeparturesReach($d, $pk, $i, $i + 1 + $j), 0), transferPatternTravel($d, $p, $i, $i + 1 + $j)[0], $p['system'] . '-' . $p['line']];
            }
        }
        $c->rail[$k] = [$dep, $arr, $sys, $q];
        // 捷運的時刻表暫存留著沒有用了，放掉
        if (count($d['depCache'] ?? []) > 200) {
            $d['depCache'] = $d['stationDep'] = [];
        }
    }
    $z = $c->axis * 86400;
    $t -= $z;
    list($dep, $arr, $sys, $q) = $c->rail[$k];
    foreach ($dep as $i => $x) {
        if ($back ? $arr[$i] <= $t : $x >= $t) {
            $take($x + $z, $arr[$i] + $z, ['line' => $sys[$i]]);
        }
    }
    foreach ($q as list($list, $ride, $line)) {
        $x = appTripNetNext($list, $back ? $t - $ride : $t, $back);
        if ($x !== null) {
            $take($x + $z, $x + $ride + $z, ['line' => $line]);
        }
    }
    return $best;
}

/**
 * 對時刻：$found（appTripNetFind 的路段）裡，$t 秒以後出發（$back：以前到）接得起來的方案。每一段都搭最早到（最晚出發）的那一班，一輪一班車。
 * → [['dep', 'arr'（整趟，秒）, 'walk'（一共走幾秒）, 'tail'（下車後走幾秒）, 'legs' => [['from', 'to', 'walk'（走到上車處幾秒）, 'dep', 'arr', 'bus' => [樣式, 上車第幾站, 下車第幾站]｜'line' => 路線], …]], …]，依到達（最晚出發）排
 */
function appTripNetMatch(array &$d, $c, array $found, $t, $back = false, $rides = null, $within = null)
{
    // $back 時從終點往回搭：起訖、路段、步行都反過來，做法一樣
    $start = $back ? $found['to'] : $found['from'];
    $goal = $back ? $found['from'] : $found['to'];
    $legs = $found['legs'];
    $walks = $found['walks'];
    if ($back) {
        $turn = function (array $a) {
            $r = [];
            foreach ($a as $x => $l) {
                foreach ($l as $y => $v) {
                    $r[$y][$x] = $v;
                }
            }
            return $r;
        };
        $legs = $turn($legs);
        $walks = $turn($walks);
    }
    $sign = $back ? -1 : 1;
    $rides = $rides ?? max(1, (int) APP_NET_RIDES);
    $wait = max(0, (int) APP_NET_WAIT) * 60;
    $left = $found['left'][$back ? 0 : 1];
    $ready = [];    // 最早（最晚）幾秒可以從這裡搭；以下的時刻都乘上 $sign，越小越好
    $best = [];
    $mark = [];
    $by = [0 => []];
    foreach ($start as $u => $w) {
        if (isset($legs[$u])) {
            $ready[$u] = $sign * $t + $w;
            $mark[$u] = true;
            $by[0][$u] = null;
        }
    }
    $hits = $at = [];
    $done = PHP_INT_MAX - 86400;
    for ($k = 1; $k <= $rides && $mark; $k++) {
        appTick($c->until);
        $new = $at[$k] = [];
        $n = 0;
        // 只補比鐵路快的：剩下的路再快也超過 $within 秒的，不用接下去（$left 含每次轉乘固定算的等車，實際可能不用等，先扣掉）
        foreach ($within === null ? [] : $mark as $a => $_) {
            if ($ready[$a] + max(0, ($left[$a] ?? 0) - ($rides - $k) * $wait) > $sign * $t + $within) {
                unset($mark[$a]);
            }
        }
        // 這一輪可能搭的公車，班次一次讀進來（走不到的、那時候沒車的不讀）
        $pts = [];
        foreach ($mark as $a => $_) {
            foreach (is_int($a) && $ready[$a] <= $done + APP_NET_IDLE * 60 ? $legs[$a] : [] as $b => $_) {
                foreach ($back ? appTripNetBuses($c, $b, $a) : appTripNetBuses($c, $a, $b) as $x) {
                    if (!isset($pts[$x >> 20]) && appTripNetServed($c, $x >> 20, $back ? $x & 1023 : $x >> 10 & 1023, $sign * $ready[$a], $back)) {
                        $pts[$x >> 20] = true;
                    }
                }
            }
        }
        appTripNetLoad($c, $pts, intdiv($t, 60), $back);
        foreach ($mark as $a => $_) {
            // 比已經到得了的晚很多：再接下去也不會列
            if ($ready[$a] > $done + APP_NET_IDLE * 60) {
                continue;
            }
            foreach ($legs[$a] as $b => $_) {
                if (++$n % 100 === 0) {
                    appTick($c->until);
                }
                $x = $back ? appTripNetRide($d, $c, $b, $a, -$ready[$a], true) : appTripNetRide($d, $c, $a, $b, $ready[$a], false);
                if ($x === null) {
                    continue;
                }
                $v = $sign * ($back ? $x['dep'] : $x['arr']);
                if (isset($goal[$b])) {
                    $hits[] = [$v + $goal[$b], $k, $a, $b, $x];
                    $done = min($done, $v + $goal[$b]);
                }
                if ($v < ($best[$b] ?? PHP_INT_MAX)) {
                    $best[$b] = $v;
                    $new[$b] = true;
                    $at[$k][$b] = [$a, $x];
                }
            }
        }
        $mark = $by[$k] = [];
        foreach ($k < $rides ? $new : [] as $b => $_) {
            foreach ($walks[$b] ?? [] as $a => $w) {
                if (isset($legs[$a]) && $best[$b] + $w < ($ready[$a] ?? PHP_INT_MAX)) {
                    $ready[$a] = $best[$b] + $w;
                    $by[$k][$a] = $b;
                    $mark[$a] = true;
                }
            }
        }
    }
    $out = [];
    foreach ($hits as list($v, $k, $a, $b, $x)) {
        // 從最後一段往回接。$w[$i]：第 $i 段與下一段（最後是終點）之間走幾秒
        $list = [];
        $w = [$goal[$b]];
        for (; $k >= 1; $k--) {
            $list[] = ['from' => $back ? $b : $a, 'to' => $back ? $a : $b] + $x;
            $q = $by[$k - 1][$a] ?? null;
            if ($q === null) {
                break;
            }
            $w[] = $walks[$q][$a];
            $b = $q;
            list($a, $x) = $at[$k - 1][$b];
        }
        $w[] = $start[$a];
        if (!$back) {
            $list = array_reverse($list);
            $w = array_reverse($w);
        }
        foreach ($list as $i => $_) {
            $list[$i]['walk'] = $w[$i];
        }
        $out[] = ['dep' => $list[0]['dep'] - $w[0], 'arr' => end($list)['arr'] + end($w), 'walk' => array_sum($w), 'tail' => end($w), 'legs' => $list];
    }
    usort($out, function ($x, $y) use ($back) {
        return ($back ? $y['dep'] <=> $x['dep'] : $x['arr'] <=> $y['arr']) ?: count($x['legs']) <=> count($y['legs']) ?: $x['walk'] <=> $y['walk'];
    });
    return $out;
}

/**
 * 找路由再對時刻 → 同 appTripNetMatch。找到的路線那時候剛好都沒車、要等很久時，把沒車的樣式排除，再找別的路由，最多再找 APP_NET_RETRY 次。
 * $ends、$rail、$o 同 appTripNetFind；$c：appTripNetClock；$ts：幾個查詢時刻（秒），第一個是主要的；$back 同 appTripNetMatch
 */
function appTripNetSearch(array &$d, $rail, $net, $c, array $ends, array $ts, $back, array $o = [])
{
    $out = $main = [];
    $ban = $c->skip;
    // 只補比鐵路快的只找一次：重找一次多半還是比鐵路慢
    for ($n = 0; $n <= (isset($o['within']) ? 0 : (int) APP_NET_RETRY); $n++) {
        $c->idle = [];
        $found = appTripNetFind($d, $rail, $net, $ends, $o + ['ban' => $ban]);
        if ($found['best'] === null) {
            break;
        }
        foreach ($ts as $i => $t) {
            $list = appTripNetMatch($d, $c, $found, $t, $back, $o['rides'] ?? null, $o['within'] ?? null);
            $out = array_merge($out, $list);
            $main = $i ? $main : array_merge($main, $list);
        }
        $t = $ts[0];
        $took = $main ? min(array_map(function ($j) use ($t, $back) { return $back ? $t - $j['dep'] : $j['arr'] - $t; }, $main)) : PHP_INT_MAX;
        if ($took <= $found['best'] + APP_NET_AGAIN * 60 || !array_diff_key($c->idle, $ban)) {
            break;
        }
        $ban += $c->idle;
    }
    return $out;
}

/**
 * 首末班：同 appTripNetSearch，$t 是營運日的頭（$back：尾），比時刻，不管等多久。
 * 找路由不看時刻，只留最快的那些；最快的路線不一定開得最早、最晚，所以一輪一輪找：第一輪不管幾點，對時刻找到最晚出發（首班：最早到）的一班以後，
 * 下一輪只用在它之後（之前）還有車的公車找路由，再對一次。沒有更晚（更早）的了，再照一般查詢的找法（只用那時候不久就有車的公車）查一次它的後面（首班：一開始的時刻，和它的前面），
 * 都沒有才算找完。時間或記憶體不夠時用已經找到的，$stop 記一筆
 */
function appTripNetDay(array &$d, $rail, $net, $c, array $ends, $t, $back, array $o, ArrayObject $stop)
{
    $week = (int) $c->day->format('w');
    $ban = $net === null ? [] : $c->skip + appTripNetUnknown($net, $week);
    $start = (int) floor(($t / 60 - APP_SERVICE_DAY_START) / 1440) * 1440 + APP_SERVICE_DAY_START;
    unset($o['clock']);
    $end = $start + 1439;
    $out = [];
    $edge = null;   // 目前最晚出發（最早到）幾秒
    // 用 $clock（appTripNetFind 的 clock｜null）找路由，再從 $t 秒往 $dir（true：以前到）對時刻；整趟要在營運日裡
    $try = function ($clock, $t, $dir) use (&$d, $rail, $net, $c, $ends, $o, $ban, $start, $end) {
        $found = appTripNetFind($d, $rail, $net, $ends, $o + ['ban' => $ban] + ($clock === null ? [] : ['clock' => $clock]));
        $list = $found['best'] === null ? [] : appTripNetMatch($d, $c, $found, $t, $dir, $o['rides'] ?? null, $o['within'] ?? null);
        return array_filter($list, function ($j) use ($start, $end) { return $j['dep'] >= $start * 60 && $j['arr'] <= $end * 60; });
    };
    try {
        for ($n = 0; $n < APP_NET_PASSES; $n++) {
            $at = $edge === null ? null : intdiv($edge, 60);
            // clock：[星期幾, 幾秒以後, 比 APP_NET_AHEAD 多看幾分鐘內從起站發車的]
            $ways = $at === null ? [[$back ? null : [$week, $t, 1440 - APP_NET_AHEAD], $t, $back]]
                  : ($back ? [[[$week, ($at + 1) * 60, $end + 1 - $at - APP_NET_AHEAD], $t, true], [[$week, ($at + 1) * 60, 0], ($at + 1) * 60, false]]
                           : [[[$week, $t, $at - $start - APP_NET_AHEAD], $t, false], [[$week, $t, 0], $t, false], [null, ($at - 1) * 60, true]]);
            $better = false;
            foreach ($ways as list($clock, $from, $dir)) {
                $list = $try($clock, $from, $dir);
                $new = $list ? ($back ? max(array_column($list, 'dep')) : min(array_column($list, 'arr'))) : null;
                $out = array_merge($out, $list);
                if ($new !== null && ($edge === null || ($back ? $new > $edge : $new < $edge))) {
                    $edge = $new;
                    $better = true;
                    break;
                }
            }
            if (!$better) {
                return $out;
            }
        }
        $stop[] = 'passes';
    } catch (AppTimeout | AppMemoryLow $e) {
        if (!$out) {
            throw $e;
        }
        $stop[] = 'net';
        error_log('[app_trip/trips] 首末班找到第 ' . ($n + 1) . ' 輪停下來：' . $e->getMessage());
    }
    return $out;
}

// ================================================================
// 接到旅程（trips.php）

/**
 * 起訖（appTripsEnds 的一端）→ appTripNetFind 的端點 ['pos', 'at']：
 *   車站        自己（同一個轉乘群組走得到的車站在找路由時補上），和它的站牌範圍裡的站牌
 *   站牌、站位  指定的站牌（同名的對向站牌一起），和走得到的車站（APP_PLAN_WALK_MAX）
 *   座標        範圍裡全部的站牌與車站；範圍裡沒有的，用走得到的最近一個
 * $wide：指定的站牌找不到時，放寬到 APP_BUS_OD_WIDEN_METERS 公尺內的全部站牌
 */
function appTripNetEnd($net, array $end, $wide = false)
{
    $lat = (int) round($end['pos'][0] * 1e5);
    $lon = (int) round($end['pos'][1] * 1e5);
    $at = [];
    $put = function (array $l) use (&$at) {
        foreach ($l as $u => $m) {
            $at[$u] = min($at[$u] ?? PHP_INT_MAX, appTripNetWalk($m));
        }
    };
    $walk = (int) APP_PLAN_WALK_MAX;
    $one = function (array $l) {
        asort($l);
        return array_slice($l, 0, 1, true);
    };
    if ($end['station']) {
        $at[$end['station']['uid']] = 0;
        $put($net === null ? [] : appBusNetNear($net, $lat, $lon, $end['od']['r']));
    } elseif ($end['od']['kind'] === 'geo') {
        $r = $end['od']['r'];
        $put($net === null ? [] : (appBusNetNear($net, $lat, $lon, $r) ?: $one(appBusNetNear($net, $lat, $lon, $walk))));
        $put(appTripNetStations($lat, $lon, $r) ?: $one(appTripNetStations($lat, $lon, $walk)));
    } else {
        $put($wide && $net !== null ? appBusNetNear($net, $lat, $lon, (int) APP_BUS_OD_WIDEN_METERS) : []);
        foreach ($net === null ? [] : appBusNetPlaces($net, array_keys(appBusOdEndpoint($end['od'])['stops'])) as $p) {
            $at[$p] = 0;
        }
        $put(appTripNetStations($lat, $lon, $walk));
    }
    return ['pos' => [$lat, $lon], 'at' => $at];
}

/** 方案的到達（$back：出發）不變，其他各段改搭最晚出發（最早到）的班次，少在路上等車 */
function appTripNetTighten(array &$d, $c, array $j, $back)
{
    $legs = $j['legs'];
    $n = count($legs);
    $head = $legs[0]['dep'] - $j['dep'];
    $tail = $j['arr'] - $legs[$n - 1]['arr'];
    for ($i = $back ? 1 : $n - 2; $back ? $i < $n : $i >= 0; $i += $back ? 1 : -1) {
        $l = $legs[$i];
        $x = $back ? appTripNetRide($d, $c, $l['from'], $l['to'], $legs[$i - 1]['arr'] + $l['walk'], false)
                   : appTripNetRide($d, $c, $l['from'], $l['to'], $legs[$i + 1]['dep'] - $legs[$i + 1]['walk'], true);
        // 沒有資料的公車往前、往後各要等一段，兜不回原來的時刻時照原來的
        if ($x !== null && ($back ? $x['arr'] <= $l['arr'] : $x['dep'] >= $l['dep'])) {
            $legs[$i] = $x + $l;
        }
    }
    // 最早（最晚）那一段原本就是最好的，不動
    return ['dep' => $legs[0]['dep'] - $head, 'arr' => $legs[$n - 1]['arr'] + $tail, 'legs' => $legs] + $j;
}

/** 方案搭了哪些車：['rail' => 有沒有, 'bus' => 有沒有, 'line' => 依序的路線] */
function appTripNetUses($net, array $j)
{
    $line = array_map(function ($l) use ($net) { return $l['line'] ?? explode('|', $net->keys[$l['bus'][0]])[3]; }, $j['legs']);
    $bus = count(array_filter($j['legs'], function ($l) { return isset($l['bus']); }));
    return ['rail' => $bus < count($line), 'bus' => $bus > 0, 'line' => implode('.', $line)];
}

/**
 * 搭車離開以後又回到搭過、下過車的地方（出站搭公車繞一圈，再回同一站搭車）：和鐵路找路的「重複經過車站」是同一個通則，不列。
 * 同一個轉乘群組的車站算同一處；前一段下車、走過去搭下一段的不算。$groupOf：appModel 的 groupOf
 */
function appTripNetReturns(array $j, array $groupOf)
{
    $same = function ($a, $b) use ($groupOf) { return $a === $b || (is_string($a) && is_string($b) && array_intersect($groupOf[$a] ?? [], $groupOf[$b] ?? [])); };
    $seen = [];     // 上一段下車以前待過的地方
    $prev = null;
    foreach ($j['legs'] as $l) {
        foreach ($seen as $u) {
            if ($same($u, $l['from'])) {
                return true;
            }
        }
        array_push($seen, ...($prev === null ? [] : [$prev]), ...[$l['from']]);
        foreach ($seen as $u) {
            if ($same($u, $l['to'])) {
                return true;
            }
        }
        $prev = $l['to'];
    }
    return false;
}

/** 挑要列的方案，先後就是優先順序：路線一樣的留最好的，再留沒有被比下去的（到得更早、轉乘更少、走得更少，至少一樣好）。$window：查一段時間，比全程的時間而不是到達的時刻。$spare：只剩一種時補一個備案（appTripNetSpare） */
function appTripNetPick($net, array $list, $back, $window, $spare = false)
{
    $cost = function ($j) use ($back, $window) { return $window ? $j['arr'] - $j['dep'] : ($back ? -$j['dep'] : $j['arr']); };
    foreach ($list as &$j) {
        $j['uses'] = appTripNetUses($net, $j);
        $j['cost'] = [$cost($j), count($j['legs']), $j['walk'], $j['arr'] - $j['dep']];
    }
    unset($j);
    usort($list, function ($a, $b) { return $a['cost'] <=> $b['cost']; });
    $out = [];
    foreach ($list as $j) {
        $k = $j['uses']['line'];
        if (isset($out[$k])) {
            continue;
        }
        foreach ($out as $x) {
            // 只和同一類的比：有沒有搭公車、有沒有搭火車或捷運
            if ([$x['uses']['rail'], $x['uses']['bus']] === [$j['uses']['rail'], $j['uses']['bus']] && $x['cost'][1] <= $j['cost'][1] && $x['cost'][2] <= $j['cost'][2]) {
                continue 2;
            }
        }
        $out[$k] = $j;
    }
    $out = array_values($out);
    $more = $spare && count($out) === 1 ? appTripNetSpare($out[0], $list) : null;
    return $more === null ? $out : [$out[0], $more];
}

/**
 * 只有一種搭法 $best 時的備案：和它同一類（有沒有搭公車、有沒有搭鐵路）、在別的地方換車、慢 APP_NET_SPARE 分鐘以內、最多多轉一次的最好一種；沒有回 null。
 * $list：appTripNetPick 排好序的
 */
function appTripNetSpare(array $best, array $list)
{
    $change = function ($j) { return array_column(array_slice($j['legs'], 0, -1), 'to'); };
    foreach ($list as $j) {
        if ($j['cost'][0] > $best['cost'][0] + (int) APP_NET_SPARE * 60) {
            return null;
        }
        if ([$j['uses']['rail'], $j['uses']['bus']] !== [$best['uses']['rail'], $best['uses']['bus']] || count($j['legs']) > count($best['legs']) + 1
            || array_intersect($change($j), $change($best)) || count($j['legs']) === 1) {
            continue;
        }
        return $j;
    }
    return null;
}

/** 方案 → 路由字串（route.php、appTripsRoute）。$ends：兩端的 appTripsEnds */
function appTripNetRoute($c, array $j, array $ends)
{
    $stop = function (array $bus, $i) use ($c) {
        $p = appTripNetPattern($c, $bus[0]);
        list($dir, $seq) = [$p['dir'], $p['seq'][$bus[$i]] ?? $bus[$i] + 1];
        if ($p['thru']) {
            $seq += $p['thru'][1];
            list($dir, $seq) = $seq > $p['thru'][2] ? [1 - $dir, $seq - $p['thru'][2]] : [$dir, $seq];
        }
        return 'STOP-' . appBusDb()->value('SELECT stop_uid FROM seq WHERE subroute_uid = ? AND direction = ? AND variant = ? AND seq = ?', [$p['sub'], $dir, $p['var'], $seq]);
    };
    $own = function ($code, array $end) { return $code === $end['code'] || (!$end['station'] && $end['od']['kind'] !== 'geo' && isset(appBusOdEndpoint($end['od'])['stops'][substr($code, 5)])); };
    $walk = function ($sec) { return 'walk-' . max(1, min((int) APP_ROUTE_WALK_MAX, (int) ceil($sec / 60))); };
    $out = [];
    $prev = null;
    foreach ($j['legs'] as $l) {
        list($a, $b) = isset($l['bus']) ? [$stop($l['bus'], 1), $stop($l['bus'], 2)] : [$l['from'], $l['to']];
        if ($prev === null) {
            // 從指定的站牌、車站直接上車的，頭就是那一站
            array_push($out, ...($own($a, $ends[0]) ? [$a] : [$ends[0]['code'], is_string($l['from']) && $ends[0]['station'] ? 'walk' : $walk($l['walk']), $a]));
        } elseif (end($out) !== $a) {
            // 車站之間的步行照轉乘資料，同一處的站牌之間不算步行
            array_push($out, $prev['to'] === $l['from'] || (is_string($prev['to']) && is_string($l['from'])) ? 'walk' : $walk($l['walk']), $a);
        }
        if (isset($l['bus'])) {
            $p = appTripNetPattern($c, $l['bus'][0]);
            $out[] = appTripsBusCode(['RouteUID' => $p['route'], 'Direction' => $p['dir'], 'SubRouteUID' => $p['sub'], 'Variant' => $p['var'], 'Scope' => strncmp($p['route'], 'THB', 3) === 0 ? 'THB' : '']);
        } else {
            $out[] = $l['line'];
        }
        $out[] = $b;
        $prev = $l;
    }
    if (!$own(end($out), $ends[1])) {
        array_push($out, is_string($prev['to']) && $ends[1]['station'] ? 'walk' : $walk($j['tail']), $ends[1]['code']);
    }
    return implode('.', $out);
}

/**
 * 找路由只留最快的，中間搭鐵路的那一段還有別的選擇：同樣兩站之間轉乘最少、最便宜、不搭高鐵最快的（journeys 的標籤），前後的接駁不變。鐵路搭不到 APP_NET_LONG 分鐘的不找，差別不大。→ 路由字串。$memo：查過的兩站不重查
 */
function appTripNetVariants(array $j, array $at, array $q, array $env, array &$memo)
{
    // 最長的一段鐵路（連著搭的算一段）
    $best = $run = null;
    foreach ($j['legs'] as $l) {
        if (!isset($l['line'])) {
            $run = null;
            continue;
        }
        $run = $run === null ? $l : ['to' => $l['to'], 'arr' => $l['arr']] + $run;
        if ($best === null || $run['arr'] - $run['dep'] > $best['arr'] - $best['dep']) {
            $best = $run;
        }
    }
    $toks = explode('.', $j['code']);
    $a = $best === null ? false : array_search($best['from'], $toks, true);
    $b = $best === null ? false : array_search($best['to'], array_reverse($toks, true), true);
    if ($a === false || $b === false || $a >= $b || $best['arr'] - $best['dep'] < APP_NET_LONG * 60) {
        return [];
    }
    $back = $at['by'] === 'arr';
    $t = $back ? (int) floor($best['arr'] / 60) : (int) ceil($best['dep'] / 60);
    $rides = $q['max_transfers'] === null ? [] : ['max_transfers' => max(0, $q['max_transfers'] - count(array_filter($j['legs'], function ($l) { return isset($l['bus']); })))];
    $k = $best['from'] . '|' . $best['to'] . '|' . $t . '|' . json_encode($rides);
    $list = $memo[$k] = $memo[$k] ?? appJourneysAtCompute(['from' => $best['from'], 'to' => $best['to'], 'extra' => $q['extra'], 'week' => ($q['week'] + intdiv($t, 1440)) % 7, 'date' => null, 'back' => $back,
                                        'time' => $t % 1440, 'sort' => $q['sort'], 'limit' => $q['limit'], 'opt' => appTripsOpt($rides + $q), 'stops' => true, 'until' => $env['until']])[0]['journeys'];
    $out = [];
    foreach (['FewestTransfers', 'Cheapest', 'FastestNoHSR'] as $tag) {
        foreach ($list as $x) {
            if (in_array($tag, $x['Tags'], true)) {
                $out[] = implode('.', array_merge(array_slice($toks, 0, $a), [$x['route']], array_slice($toks, $b + 1)));
                break;
            }
        }
    }
    return array_values(array_diff(array_unique($out), [$j['code']]));
}

/**
 * 旅程的鐵路＋公車一起找 → 方案（appTripsJoin 的格式），最多 $limit 種搭法。$from、$to、$at、$q、$env 同 appTripsBus。
 * 不指定 $fast：只搭鐵路、只搭公車、兩種都搭的一起找，搭得到公車的、搭得到鐵路的各至少留一種。
 * 指定 $fast（全程幾分鐘以內）：兩端都是車站時補鐵路的結果用，只要搭公車、而且比 $fast 快的
 * $more（appTripsCheaper）：另外再補一種比 $fast 慢、但在 $more['within'] 分鐘以內，轉乘比 $more['few'] 次少、票價比 $more['fare'] 元便宜的。比 $fast 快的找完才另外找它，那些不受影響；沒查成就不補
 */
function appTripsNet(array $from, array $to, array $at, array $q, array $env, $limit, $fast = null, $more = null)
{
    if ($from['pos'] === null || $to['pos'] === null || !$q['bus'] && !$q['rail']) {
        return [];
    }
    $back = $at['by'] === 'arr';
    $window = isset($at['end']);
    $until = $env['until'];
    $net = $q['bus'] ? appBusNet() : null;
    // 時刻表是哪一個營運日的（04:00 起）
    $axis = (int) floor(($at['minute'] - APP_SERVICE_DAY_START) / 1440);
    $d = &appRouterData((($q['week'] + $axis) % 7 + 7) % 7);
    // 前面查鐵路留下的暫存先放掉，要用時會再讀
    $d['depCache'] = $d['stationDep'] = [];
    gc_mem_caches();
    $rail = $q['rail'] ? appTripNetRail($d, $q['extra']) : null;
    $day = isset($at['day']);
    $c = appTripNetClock($rail['ban'] ?? [], $net, $env['day'], $axis, $until, $day, $net !== null && !empty($q['no_coach']) ? appTripNetCoaches($net) : []);
    // 只補比鐵路快的：留一半的來法就夠，比較快
    $o = ['until' => $until] + ($fast === null ? [] : ['cap' => $fast * 60, 'keep' => intdiv((int) APP_NET_KEEP + 1, 2)]);
    if ($fast !== null) {
        // 查一段時間時，第一班車可能要等，放寬
        $o['within'] = ($fast + ($window ? APP_NET_IDLE : 0)) * 60;
        $o['rides'] = max(1, min((int) APP_NET_RIDES, (int) APP_TRIPS_BUS_RAIL_RIDES));
    }
    if (!$back) {
        $o['clock'] = [(int) $env['day']->format('w'), $at['minute'] * 60, $window ? $at['end'] - $at['minute'] : 0];
    }
    if ($q['max_transfers'] !== null) {
        $o['rides'] = min($o['rides'] ?? (int) APP_NET_RIDES, $q['max_transfers'] + 1);
    }
    // 查一段時間：時段的頭和中間各對一次時刻
    $ts = $window ? [$at['minute'] * 60, intdiv($at['minute'] + $at['end'], 2) * 60] : [$at['minute'] * 60];
    $search = function ($wide) use (&$d, $rail, $net, $c, $from, $to, $ts, $back, $o, $window, $fast, $day, $env) {
        $ends = [appTripNetEnd($net, $from, $wide), appTripNetEnd($net, $to, $wide)];
        $list = $day ? appTripNetDay($d, $rail, $net, $c, $ends, $ts[0], $back, $o, $env['dayStop']) : appTripNetSearch($d, $rail, $net, $c, $ends, $ts, $back, $o);
        // 又回到同一站的不列；只有這種走法時照列，不要變成沒有方案
        $groupOf = $d['m']['groupOf'];
        $good = array_values(array_filter($list, function ($j) use ($groupOf) { return !appTripNetReturns($j, $groupOf); }));
        // 先照原來的時刻挑，再把路上等車的時間收短
        return array_map(function ($j) use (&$d, $c, $back) { return appTripNetTighten($d, $c, $j, $back); },
                         appTripNetPick($net, $good ?: $list, $back, $window, $good && $fast === null && (int) APP_NET_SPARE > 0));
    };
    $list = $search(false);
    $has = function ($k) use (&$list) { return (bool) array_filter($list, function ($j) use ($k) { return $j['uses'][$k]; }); };
    $stop = function ($e) { return !$e['station'] && $e['od']['kind'] !== 'geo'; };
    if ($net !== null && !$has('bus') && ($stop($from) || $stop($to))) {
        $list = array_merge($list, array_filter($search(true), function ($j) { return $j['uses']['bus']; }));
    }
    if ($fast !== null) {
        $list = array_filter($list, function ($j) { return $j['uses']['bus']; });
    }
    if ($more !== null) {
        try {
            // 轉乘要比較少，最多搭 $more['few'] 班就好，比較快。對時刻時每班車估的等車時間可能不用等，先多留，後面再照實際的時刻篩
            $rides = min($o['rides'], $more['few']);
            // 只用剩餘時間的一部分，留時間給後面列方案：首末班超時不會丟出來（appTripNetDay），所以不能等超時了才補時間
            if ($until !== null) {
                $c->until = microtime(true) + max(0, $until - microtime(true)) * (int) APP_TRIPS_BUS_CHEAPER_PERCENT / 100;
            }
            $o = ['until' => $c->until, 'cap' => $more['within'] * 60, 'within' => $o['within'] + ($more['within'] - $fast + $rides * (int) APP_NET_WAIT) * 60, 'rides' => $rides] + $o;
            $ends = [appTripNetEnd($net, $from), appTripNetEnd($net, $to)];
            $extra = $day ? appTripNetDay($d, $rail, $net, $c, $ends, $ts[0], $back, $o, new ArrayObject()) : appTripNetSearch($d, $rail, $net, $c, $ends, $ts, $back, $o);
            $groupOf = $d['m']['groupOf'];
            $extra = array_filter($extra, function ($j) use ($groupOf) { return !appTripNetReturns($j, $groupOf); });
            // 不用 appTripNetPick：它只比時間和走路，會把比較便宜的擋掉。每種路線組合留最快的一個，票價和轉乘後面再比
            $cost = function ($j) use ($back, $window) { return [$window ? $j['arr'] - $j['dep'] : ($back ? -$j['dep'] : $j['arr']), count($j['legs']), $j['walk']]; };
            usort($extra, function ($a, $b) use ($cost) { return $cost($a) <=> $cost($b); });
            $seen = [];
            foreach ($extra as $j) {
                $j['uses'] = appTripNetUses($net, $j);
                if (!$j['uses']['bus'] || isset($seen[$j['uses']['line']])) {
                    continue;
                }
                $seen[$j['uses']['line']] = true;
                $list[] = ['extra' => true] + appTripNetTighten($d, $c, $j, $back);
                if (count($seen) >= (int) APP_TRIPS_BUS_WAYS * 2) {
                    break;
                }
            }
        } catch (AppTimeout | AppMemoryLow $e) {
            error_log('[app_trip/trips] 找比較便宜、少轉乘的公車：' . $e->getMessage());
        }
        $c->until = $until;
        unset($extra, $ends);
    }
    foreach ($list as &$j) {
        $j['code'] = appTripNetRoute($c, $j, [$from, $to]);
    }
    unset($j);
    // 找路由用的資料放掉，下面查票價、時刻才有記憶體用
    unset($search, $rail, $c);
    appBusRunSubs([], true);
    $d['depCache'] = $d['stationDep'] = [];
    gc_mem_caches();
    // 路由字串 → 方案；寫不出來的搭法（例如路線資料和時刻表的停靠站不同）回 []
    $show = function ($code, $t, $span) use ($from, $to, $at, $q, $env, $back, $window) {
        try {
            $parts = appTripsFixedParts(appRouteParse($code), $env);
        } catch (InvalidArgumentException $e) {
            return [];
        }
        return $window ? appTripsFixedRuns($parts, $from, $to, $at, ['limit' => max(1, (int) APP_TRIPS_BUS_RUNS)] + $q, $env)
                       : array_values(array_filter([appTripsFixedAt($parts, $t, $back, $from, $to, $q, ['span' => $span] + $env)]));
    };
    // 和鐵路比的分鐘數，算法同 appTripsFind 的 $took
    $took = function ($x) use ($at, $back, $window) { return $window ? $x['TravelMinutes'] : ($back ? $at['minute'] - $x['DepartureMinute'] : $x['ArrivalMinute'] - $at['minute']); };
    $out = $memo = [];
    $ways = 0;
    $kept = ['rail' => 0, 'bus' => 0];
    // 時間或記憶體不夠時，已經組好的方案照列（APP_NET_SECONDS），不整個丟掉
    try {
        foreach ($list as $j) {
            appTick($until);
            $t = $back ? (int) floor($j['arr'] / 60) : (int) ceil($j['dep'] / 60);
            // 頭一班是不知道幾點有車的公車：等車的時間已經算過，不再等一次（appPlanBusAt 會再加）
            $edge = $back ? end($j['legs']) : $j['legs'][0];
            $t += empty($edge['held']) ? 0 : ($back ? 1 : -1) * max(0, (int) APP_PLAN_BUS_WAIT);
            if (!empty($j['extra'])) {
                // 比列出的（鐵路的，和上面比較快的）都便宜、轉乘也更少的才補，補一種就好。上面那些查不到票價的，只比轉乘
                $few = min(array_merge([$more['few']], array_column($out, 'TransferCount')));
                $fare = min(array_merge([$more['fare']], array_filter(array_map(function ($x) { return $x['Fare']['Total'] ?? null; }, $out), 'is_numeric')));
                $hits = array_filter($show($j['code'], $t, ($j['arr'] - $j['dep']) / 60 + 60), function ($x) use ($more, $few, $fare, $took) {
                    return $took($x) <= $more['within'] && $x['TransferCount'] < $few && isset($x['Fare']['Total']) && $x['Fare']['Total'] < $fare;
                });
                if ($hits) {
                    array_push($out, ...array_values($hits));
                    break;
                }
                continue;
            }
            // 名額滿了以後，只補還沒有的那一種
            if ($ways >= $limit && !array_filter(['rail', 'bus'], function ($k) use ($j, $kept) { return $j['uses'][$k] && !$kept[$k]; })) {
                continue;
            }
            $hits = $show($j['code'], $t, ($j['arr'] - $j['dep']) / 60 + 60);
            if ($fast !== null) {
                $hits = array_filter($hits, function ($x) use ($fast, $took) { return $took($x) <= $fast; });
            }
            if (!$hits) {
                continue;
            }
            $ways++;
            array_push($out, ...array_values($hits));
            // 有搭鐵路的前兩種（前後的接駁不同）：鐵路那一段的其他選擇也列
            if ($fast === null && $j['uses']['rail'] && $kept['rail'] < 2) {
                foreach (appTripNetVariants($j, $at, $q, $env, $memo) as $x) {
                    array_push($out, ...$show($x, $t, null));
                }
            }
            foreach (['rail', 'bus'] as $k) {
                $kept[$k] += (int) $j['uses'][$k];
            }
        }
    } catch (AppTimeout | AppMemoryLow $e) {
        error_log('[app_trip/trips] 鐵路＋公車一起找，列方案時停下來，先列已經組好的 ' . count($out) . ' 筆：' . $e->getMessage());
        $day && $env['dayStop'][] = 'show';
    }
    return $out;
}
