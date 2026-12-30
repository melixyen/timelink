<?php
/**
 * 名稱 → 地點：旅程只打了字的起訖（trips.php）、app_trip/plan 的地標（plan.php）、AI 助理說的起訖都用這一套。
 *
 * 同名的地方很多（「龍山寺」：台北、台南、高雄都有站牌），所以：
 *   1. 候選要齊：同名的車站、「捷運○○站」「○○(路名)」和同名的站牌都算名稱相同；名稱裡有這幾個字的另外列，分數低
 *   2. 兩端一起挑：在同一個生活圈的優先，再比兩端的距離、有沒有車站、站牌多不多
 *      （夜市、老街這類景點只能用簡稱去找時，別的生活圈有一個有名得多的，就不優先：「士林夜市」用「士林」找，新竹縣也有叫「士林」的站牌）
 *   3. 可以帶每個縣市的可能性（<p>_scope，AI 助理依整句話判斷的 0～1）：只加分，不排除別的縣市，因為會判斷錯。
 *      說的縣市找得到時，別的縣市只是有這幾個字的不加同一個生活圈的分（appPlaceOff：桃園的「八德」到景美，不是台北的「松山車站(八德)」）
 * 分數的大小在 config.json 的 APP_PLACE_*。
 *
 * 候選地點：['pos' => [緯度, 經度]｜null, 'name' => 多語名稱, 'city' => 縣市代碼｜null, 'region' => 生活圈, 'size' => 站牌數,
 *           'station' => 車站（$env['stations'] 的一筆）｜null, 'exact' => 名稱是不是相同,
 *           'short' => 用景點的簡稱找到的才有，簡稱在站名的哪裡：'head' 開頭（或名稱相同）、'inside' 中間（「新墾丁路口」）、'aside' 只在後面的括號裡（「瑞芳火車站(逢甲路)」）]
 */

/** 說站名時會加在前面的系統名稱；沒列的是捷運 */
const APP_PLACE_SYSTEMS = ['TRA' => ['台鐵', '火車'], 'THSR' => ['高鐵'], 'KLRT' => ['輕軌'], 'NTDLRT' => ['輕軌'], 'NTALRT' => ['輕軌']];

/** 寫在地點前面的縣市名（「台南龍山寺」）→ 縣市代碼 */
const APP_PLACE_CITIES = ['基隆' => ['KEE'], '台北' => ['TPE'], '新北' => ['NWT'], '桃園' => ['TAO'], '新竹' => ['HSZ', 'HSQ'], '苗栗' => ['MIA'], '台中' => ['TXG'], '彰化' => ['CHA'],
                          '南投' => ['NAN'], '雲林' => ['YUN'], '嘉義' => ['CYI', 'CYQ'], '台南' => ['TNN'], '高雄' => ['KHH'], '屏東' => ['PIF'], '宜蘭' => ['ILA'], '花蓮' => ['HUA'], '台東' => ['TTT'],
                          '澎湖' => ['PEN'], '金門' => ['KIN'], '連江' => ['LIE'], '馬祖' => ['LIE']];

/** 景點名稱後面常被省略的字（「士林夜市」的站牌叫「士林」） */
const APP_PLACE_SIGHTS = '/(觀光夜市|夜市|老街|大街|商圈|風景區|遊樂區|森林遊樂區|國家公園)$/u';

/** 縣市代碼 → 生活圈（transfer_regions.json 的 Cities）；離島和表裡沒有的各自一區 */
function appPlaceRegion($city)
{
    return appRegions()['city'][$city] ?? (string) $city;
}

/** 比對用的名稱：去掉「站」「車站」；整個名稱就是「車站」時照原字 */
function appPlaceBare($s)
{
    $n = appPlanNorm($s);
    $b = preg_replace('/(捷運站|火車站|車站|站)$/u', '', $n);
    return $b === '' ? $n : $b;
}

/** 名稱最前面的縣市 → [縣市名, 去掉縣市的名稱]；沒有寫縣市回 null。「高雄市政府」去掉的是「高雄」 */
function appPlaceCity($name)
{
    return preg_match('/^(' . implode('|', array_keys(APP_PLACE_CITIES)) . ')(?:[市縣](?!政府))?(.{2,})$/u', str_replace('臺', '台', trim($name)), $m) ? [$m[1], $m[2]] : null;
}

/** 說的是一整個風景區、站牌名稱比對會落在別處的地方 → 公車停在那裡的站名（只說「阿里山」會對到山下的鄉公所、衛生所） */
const APP_PLACE_STOPS = ['/^阿里山(國家)?(森林)?(遊樂區|風景區)?$/u' => '阿里山轉運站', '/^富岡(漁港)?碼頭$/u' => '富岡漁港', '/^(東港(渡輪|漁港)?|東琉線)碼頭$/u' => '東琉線碼頭站'];

/** 說的是 APP_PLACE_STOPS 那些地方時換成公車停的站名，前面的縣市留著（「嘉義阿里山」→「嘉義阿里山轉運站」）；其他照原樣 */
function appPlaceStop($name)
{
    $name = trim($name);
    $swap = function ($x) { return preg_replace(array_keys(APP_PLACE_STOPS), array_values(APP_PLACE_STOPS), $x); };
    $to = $swap($name);
    if ($to !== $name || ($in = appPlaceCity($name)) === null) {
        return $to;
    }
    return mb_substr($name, 0, mb_strlen($name) - mb_strlen($in[1])) . $swap($in[1]);
}

/** 地點的寫法，照順序試：站牌常用簡稱（「墾丁大街」→「墾丁」、「台中歌劇院」→「歌劇院」、「台灣大學」→「台大」） */
function appPlaceNames($name)
{
    $raw = appPlaceStop($name);
    $short = function ($x) { return preg_replace(APP_PLACE_SIGHTS, '', $x); };
    $head = appPlaceCity($raw)[1] ?? preg_replace('/^(國立|市立)/u', '', $raw);
    return array_values(array_unique(array_filter([$raw, $short($raw), $head, $short($head), preg_replace('/^(國立)?[台臺]灣大學/u', '台大', $raw)], function ($x) { return mb_strlen($x) >= 2; })));
}

/** 站牌的名稱是不是就是 $word（appPlaceBare 過的）：括號裡的註記、前面的「捷運」和縣市名不算 */
function appPlaceSame($stop, $word)
{
    foreach (array_unique([$stop, preg_replace('/[(（].*$/u', '', $stop)]) as $n) {
        $n = appPlaceBare($n);
        if ($n === $word || $n === '捷運' . $word || ($n !== $word && '捷運' . $n === $word)) {
            return true;
        }
        if ((appPlaceCity($n)[1] ?? null) === $word) {
            return true;
        }
    }
    return false;
}

/** $word（appPlaceBare 過的）在站牌名稱的哪裡：'head'、'inside'、'aside'（見檔頭的 short）；前面的「捷運」和縣市名不算 */
function appPlacePart($stop, $word)
{
    $n = preg_replace('/^捷運/u', '', appPlanNorm(preg_replace('/[(（].*$/u', '', $stop)));
    if (mb_strpos($n, $word) === 0 || mb_strpos(appPlaceCity($n)[1] ?? '', $word) === 0) {
        return 'head';
    }
    return mb_strpos($n, $word) === false ? 'aside' : 'inside';
}

/** 名稱是 $word 的車站；同一個生活圈裡同名的只留一個（依台鐵、高鐵、捷運的順序） */
function appPlaceStations($word, array $env)
{
    $key = appPlaceBare($word);
    $found = [];
    foreach ($env['stations'] as $s) {
        $n = appPlaceBare($s['out']['StationName']['Zh_tw'] ?? '');
        // 前面說了系統的就是那個系統的車站（「高鐵台中」「捷運市政府站」）
        if ($n === $key || appPlanNorm($s['out']['StationName']['En'] ?? '') === $key || in_array($key, array_map(function ($x) use ($n) { return $x . $n; }, APP_PLACE_SYSTEMS[$s['system'] ?? ''] ?? ['捷運']), true)) {
            $found[] = $s;
        }
    }
    usort($found, function ($a, $b) { return [$a['rank'], $a['uid']] <=> [$b['rank'], $b['uid']]; });
    $out = [];
    foreach ($found as $s) {
        $region = appRegionOf($s['uid']) ?? $s['uid'];
        $out[$region] = $out[$region] ?? ['pos' => $s['pos'], 'name' => $s['out']['StationName'], 'city' => null, 'region' => $region, 'size' => 0, 'station' => $s, 'exact' => true];
    }
    return array_values($out);
}

/**
 * 名稱 → 候選地點。$rail：車站要不要算、$bus：站牌要不要算。名稱照原樣找不到時依序試簡稱（appPlaceNames）；
 * 名稱前面寫了縣市的（「台南龍山寺」），去掉縣市再找時只要那個縣市的，沒有才放寬到同一個生活圈
 */
function appPlaces($word, $rail, $bus, array $env)
{
    foreach (appPlaceNames($word) as $name) {
        $same = appPlaceBare($name);
        $list = appPlaceMerge($rail ? appPlaceStations($name, $env) : [], array_map(function ($g) use ($same) {
            return ['pos' => [$g['Position']['Lat'], $g['Position']['Lon']], 'name' => $g['StationName'], 'city' => $g['City'], 'region' => appPlaceRegion($g['City']),
                    'size' => $g['Size'], 'station' => null, 'exact' => appPlaceSame($g['StationName']['Zh_tw'], $same)];
        }, $bus ? $env['stops']($same) : []), $env);
        $in = appPlaceCity(appPlaceStop($word));
        if ($in !== null && mb_strpos($in[1], $name) === 0) {
            $codes = APP_PLACE_CITIES[$in[0]];
            $city = array_filter($list, function ($c) use ($codes) { return in_array($c['city'], $codes, true); });
            $region = array_filter($list, function ($c) use ($codes) { return $c['region'] === appPlaceRegion($codes[0]); });
            $list = array_values($city && !array_filter($region, function ($c) { return $c['station'] !== null; }) ? $city : $region);
        }
        if ($list) {
            // 省略「夜市」「老街」才找到的：簡稱很多地方都有，記下來給 appPlacePair 用
            $short = preg_match(APP_PLACE_SIGHTS, trim($word)) && !preg_match(APP_PLACE_SIGHTS, $name);
            return !$short ? $list : array_map(function ($c) use ($same) { return $c + ['short' => $c['exact'] ? 'head' : appPlacePart($c['name']['Zh_tw'] ?? '', $same)]; }, $list);
        }
    }
    return [];
}

/** 車站、同名站牌 → 地點：相距 APP_PLAN_PLACE_MERGE 內的站牌算同一個，名稱用站牌最多的那個、座標取平均；車站周圍 APP_PLAN_PLACE_ZONE 內的同名站牌就是那個車站（大站的站牌散在好幾條街上） */
function appPlaceMerge(array $stations, array $stops, array $env)
{
    $out = $stations;
    $cells = [];
    $parts = [];
    foreach ($stops as $c) {
        appTick($env['until']);
        foreach ($c['exact'] ? $stations : [] as $i => $s) {
            if (appPlanDistance($s['pos'], $c['pos']) <= APP_PLAN_PLACE_ZONE) {
                $out[$i]['size'] += $c['size'];
                continue 2;
            }
        }
        // 分格子找附近的，不必每個都比（0.003 度約 300 公尺）
        $x = (int) floor($c['pos'][0] / 0.003);
        $y = (int) floor($c['pos'][1] / 0.003);
        foreach ([0, -1, 1] as $dx) {
            foreach ([0, -1, 1] as $dy) {
                foreach ($cells[($x + $dx) . ',' . ($y + $dy)] ?? [] as $i) {
                    if ($out[$i]['exact'] === $c['exact'] && appPlanDistance($out[$i]['pos'], $c['pos']) <= APP_PLAN_PLACE_MERGE) {
                        $parts[$i][] = $c;
                        continue 4;
                    }
                }
            }
        }
        $cells[$x . ',' . $y][] = count($out);
        $parts[count($out)] = [$c];
        $out[] = $c;
    }
    foreach ($parts as $i => $list) {
        $n = array_sum(array_column($list, 'size'));
        $top = $list[0];
        foreach ($list as $c) {
            $top = $c['size'] > $top['size'] ? $c : $top;
        }
        $mean = function ($k) use ($list, $n) { return array_sum(array_map(function ($c) use ($k) { return $c['pos'][$k] * $c['size']; }, $list)) / $n; };
        $out[$i] = ['pos' => [$mean(0), $mean(1)], 'name' => $top['name'], 'city' => $top['city'], 'region' => $top['region'], 'size' => $n] + $list[0];
    }
    return $out;
}

/** 已經定好的一端（車站、站牌、座標）當成候選，讓另一端參考。$city：知道在哪個縣市時給 */
function appPlaceAt($pos, $station, $city, array $env)
{
    if ($station === null && $city === null && $pos !== null && $env['bus']) {
        $near = appPlanTry('place', $env, function () use ($pos, $env) { return $env['nearest']($pos)[0] ?? null; });
        $city = $near['City'] ?? ($near['Scope'] ?? null);
    }
    $region = $station !== null ? (appRegionOf($station['uid']) ?? $station['uid']) : appPlaceRegion($city);
    return ['pos' => $pos, 'name' => null, 'city' => $city, 'region' => $region, 'size' => 0, 'station' => $station, 'exact' => true];
}

/** 縣市的可能性加總到生活圈（雙北、新竹縣市這類常分不清楚的一起算），最多 1 */
function appPlaceChance($region, array $chance)
{
    $n = 0;
    foreach ($chance as $city => $v) {
        $n += appPlaceRegion($city) === $region ? $v : 0;
    }
    return min(1, $n);
}

/** 一個候選自己的分數：有沒有車站、站牌多不多、在不在可能的縣市、名稱是不是相同 */
function appPlaceWorth(array $c, array $chance)
{
    $size = min(($c['station'] ? (int) APP_PLACE_STATION : 0) + $c['size'], (int) APP_PLACE_SIZE_MAX);
    return APP_PLACE_SIZE * log(1 + $size, 2) + APP_PLACE_CHANCE * appPlaceChance($c['region'], $chance)
         + ($c['city'] !== null ? APP_PLACE_CHANCE_CITY * ($chance[$c['city']] ?? 0) : 0) - ($c['exact'] ? 0 : APP_PLACE_LOOSE);
}

/**
 * 算好每個候選的分數，留下值得和另一端比的：名稱相同的取分數高的，只是有這幾個字的每個生活圈留幾個。
 * 只是有這幾個字的看周圍一帶的站牌數，並用那一帶站牌最多的當代表（「逢甲」：逢甲大學一帶，不是逢甲橋）
 */
function appPlaceTop(array $list, array $chance)
{
    $out = array_filter($list, function ($c) { return $c['exact']; });
    $loose = array_diff_key($list, $out);
    if (count($loose) > (int) APP_PLACE_ZONE_MAX) {
        $out = $list;
        $loose = [];
    }
    foreach ($loose as $c) {
        $zone = 0;
        $top = null;
        foreach ($loose as $i => $x) {
            if (appPlanDistance($c['pos'], $x['pos']) <= APP_PLAN_PLACE_ZONE) {
                $zone += $x['size'];
                $top = $top === null || $x['size'] > $loose[$top]['size'] ? $i : $top;
            }
        }
        $out[$top] = ['size' => max($zone, $out[$top]['size'] ?? 0)] + $loose[$top];
    }
    foreach ($out as &$c) {
        $c['worth'] = appPlaceWorth($c, $chance);
    }
    unset($c);
    $out = appPlaceOff($out, $chance);
    uasort($out, function ($a, $b) { return [$b['worth'], $b['size']] <=> [$a['worth'], $a['size']]; });
    $n = [];
    return array_values(array_filter($out, function ($c) use (&$n) {
        $k = $c['exact'] ? '' : $c['region'];
        $n[$k] = ($n[$k] ?? 0) + 1;
        return $n[$k] <= (int) ($c['exact'] ? APP_PLACE_EXACT_MAX : APP_PLACE_LOOSE_MAX);
    }));
}

/** 呼叫端說的縣市（可能性 APP_PLACE_CHANCE_SURE 以上）找得到時，別的縣市只是有這幾個字的候選標 off：appPlacePair 不加同一個生活圈的分。那裡找不到時不標，可能是縣市判斷錯了 */
function appPlaceOff(array $list, array $chance)
{
    $sure = array_filter($list, function ($c) use ($chance) { return appPlaceChance($c['region'], $chance) * 100 >= max(1, (int) APP_PLACE_CHANCE_SURE); });
    return !$sure ? $list : array_map(function ($c) use ($chance) {
        return $c['exact'] || appPlaceChance($c['region'], $chance) * 100 >= APP_PLACE_ELSEWHERE_PERCENT ? $c : ['off' => true] + $c;
    }, $list);
}

/**
 * 用景點的簡稱找到的候選（appPlaceTop 過的）→ 哪些生活圈的夠有名 [生活圈 => 分數]：那裡最有名的一個，沒有比全部最有名的差 APP_PLACE_KNOWN 分以上。
 * 名稱是不是完全相同不管（「東海夜市」在「東海別墅」），簡稱只在括號裡的不算
 */
function appPlaceKnown(array $list)
{
    $out = [];
    foreach ($list as $c) {
        if (($c['short'] ?? null) !== 'aside') {
            $out[$c['region']] = max($out[$c['region']] ?? -INF, $c['worth'] + ($c['exact'] ? 0 : APP_PLACE_LOOSE));
        }
    }
    $top = $out ? max($out) : 0;
    return array_filter($out, function ($n) use ($top) { return $n > $top - APP_PLACE_KNOWN; });
}

/**
 * 兩端的候選（appPlaceTop 過的）→ 分數最高的一組 [起點, 終點]；有一邊是空的時另一邊挑自己分數最高的。
 * 不遠（APP_PLACE_ELSEWHERE_KM 內）就有同名的地方時，只是有這幾個字的不加同一個生活圈的分（「高雄到新市」不是從「高雄榮總臺南分院」出發）；
 * 用景點的簡稱找到的，這幾種也不加：別的生活圈有一個有名得多的（appPlaceKnown：「士林夜市到新竹」不是從新竹縣的「士林」出發）、簡稱只在括號裡的、
 * 簡稱在站名中間而且離另一端超過 APP_PLACE_NEAR_KM 的（「墾丁大街到台北」不是「新墾丁路口」；「永康商圈到台北」是「信義永康街口」）
 */
function appPlacePair(array $from, array $to)
{
    if (!$from || !$to) {
        return [$from[0] ?? null, $to[0] ?? null];
    }
    $km = [];
    $near = [[], []];
    foreach ($from as $i => $a) {
        foreach ($to as $j => $b) {
            $km[$i][$j] = $a['pos'] === null || $b['pos'] === null ? 0 : appPlanDistance($a['pos'], $b['pos']) / 1000;
            if ($km[$i][$j] < APP_PLACE_ELSEWHERE_KM) {
                $near[0][$i] = !empty($near[0][$i]) || $b['exact'];
                $near[1][$j] = !empty($near[1][$j]) || $a['exact'];
            }
        }
    }
    $known = [appPlaceKnown($from), appPlaceKnown($to)];
    $local = function ($c, $k, $km) use ($known) {
        return !isset($c['short']) || (isset($known[$k][$c['region']]) && ($c['short'] === 'head' || ($c['short'] === 'inside' && $km <= APP_PLACE_NEAR_KM)));
    };
    $best = null;
    foreach ($from as $i => $a) {
        foreach ($to as $j => $b) {
            $same = $a['region'] === $b['region'] && empty($a['off']) && empty($b['off']) && $local($a, 0, $km[$i][$j]) && $local($b, 1, $km[$i][$j]) && ($a['exact'] || empty($near[1][$j])) && ($b['exact'] || empty($near[0][$i]));
            $n = $a['worth'] + $b['worth'] + ($same ? APP_PLACE_REGION : 0) - min($km[$i][$j], APP_PLACE_KM_MAX);
            if ($best === null || $n > $best[0]) {
                $best = [$n, $a, $b];
            }
        }
    }
    return [$best[1], $best[2]];
}

/**
 * 挑出來的不是用戶說的那一個：這個名稱好幾個地方都有，說的縣市卻沒有，選到的又離另一端很遠（「中正公園到三多商圈」說的是高雄，站牌資料裡只有別的縣市的）。
 * 當成找不到，不拿外縣市的來查；車站不算（跨縣市本來就會搭車去）
 */
function appPlaceElsewhere(array $c, array $list, $other, array $chance)
{
    if ($c['station'] !== null || !$chance || $other === null || $c['region'] === $other['region']
        || appPlaceChance($c['region'], $chance) * 100 >= APP_PLACE_ELSEWHERE_PERCENT || appPlanDistance($c['pos'], $other['pos']) < APP_PLACE_ELSEWHERE_KM * 1000) {
        return false;
    }
    $same = array_filter($list, function ($x) { return $x['exact']; }) ?: $list;
    return count(array_unique(array_column($same, 'region'))) > 1;
}

/**
 * 起點、終點一起找。每一端是 ['word' => 名稱, 'chance' => [縣市代碼 => 可能性], 'rail', 'bus'（車站、站牌要不要算）]，
 * 或 ['at' => appPlaceAt 的結果]（已經定好的）、null（不知道）。回傳 [起點, 終點]，找不到的是 null
 */
function appPlaceFind($from, $to, array $env)
{
    $list = [];
    foreach ([$from, $to] as $i => $x) {
        if ($x === null || isset($x['at'])) {
            $list[$i] = $x === null ? [] : [$x['at'] + ['worth' => 0]];
            continue;
        }
        $found = appPlanTry('place', $env, function () use ($x, $env) { return appPlaces($x['word'], $x['rail'], $x['bus'], $env); });
        // 站牌資料查不到（失敗）時還有車站可以用
        $found = $found ?? appPlaces($x['word'], $x['rail'], false, $env);
        foreach ($found as &$c) {
            if ($x['chance'] && $c['city'] === null && count($found) > 1) {
                $c['city'] = appPlaceAt($c['pos'], null, null, $env)['city'];
            }
        }
        unset($c);
        $list[$i] = appPlaceTop($found, $x['chance']);
    }
    $pair = appPlacePair($list[0], $list[1]);
    $out = [];
    foreach ([$from, $to] as $i => $x) {
        $c = $pair[$i];
        $out[$i] = $c === null || (!isset($x['at']) && appPlaceElsewhere($c, $list[$i], $pair[1 - $i], $x['chance'])) ? null : $c;
    }
    return $out;
}
