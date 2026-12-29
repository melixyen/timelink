<?php
/**
 * 核心 A：路由演算法（不看時刻）。起訖站 → 所有可能的路由，每段標上車種等級（local／express／不限）。
 *
 *   1. 路網層：路線連結圖上找路線串與跨線轉乘站（參考 railtime getTRA_linkMap）；extra 含 2 時高鐵路線不進圖
 *   1b. 鐵路（臺鐵、高鐵）連續搭乘合成系統直達段（LineUID＝業者代碼，經過的路線串在 Path／Paths）
 *   2. 補充資料（transfer_route_supplements.json，supplement.php）：每條符合的多一條路由。原本寫死在這裡的快慢車展開：
 *        臺鐵  不限車種的原路由；全程區間車在接力站分切（不能直達才切，參考 railtime getTRA_linkRouteV1 第一步）；
 *              沒排除對號時，區間車到第一個大站、大站之間搭對號、最後一個大站換區間車（railtime 第三步），另加在主要站換車的變化
 *        高鐵、機捷  起訖一端是快車很少停的車站時，加「在換車站（台中、A8）換快車／慢車」的走法
 *   3. 路由層排除：extra 含 1 時不產生臺鐵 express 段
 *   4. 去重、估計分鐘（依車種等級）、里程，依轉乘次數 → 里程 → 估計分鐘排序（繞遠的排後面，不排除）
 *
 * 路由的段落：['Type' => 'ride', 'From', 'To', 'LineUID', 'Class', 'System', 'Through'（與前一段在路線交會站銜接、同一班車可能直通，不算轉乘）]
 *             ['Type' => 'walk', 'From', 'To', 'Minutes' => null, 'MinutesGiven' => false]
 */

// 搜尋範圍的參數（上限）放在 transfer_route_rules.json 的 Search，見 appRouteSearch()（使用者規則 2026-11：程式不寫預設值，缺了直接報錯）
const APP_ROUTE_SEARCH_KEYS = ['MaxLines', 'MaxLineUses', 'NetworkLimit', 'DefaultLimit', 'MaxQueue', 'MaxRoutes',
    'IndexK', 'IndexStopMinutes', 'IndexDefaultHeadway', 'IndexMaxPops', 'IndexPerEnd', 'IndexOneTransfer', 'IndexMinTransfer',
    'IndexCutoffRatio', 'IndexCutoffPlus', 'IndexExpressKm', 'IndexHsrLocalBoard',
    'KeepFewest', 'NetworkTransferMinutes', 'SupplementMaxCombos', 'CoverCounts', 'LocalRelayBestExtra', 'LocalRelaySpeedKmh'];

/** 設定檔一定要有的鍵（使用者規則 2026-11：數值放設定檔、程式不寫預設值）：缺了丟出錯誤，寫明在哪個設定、缺哪些鍵 */
function appConfigRequire(array $cfg, array $keys, $where)
{
    $miss = array_values(array_diff($keys, array_keys($cfg)));
    if ($miss) {
        throw new RuntimeException($where . ' 缺少設定：' . implode('、', $miss));
    }
    return $cfg;
}

/** 兩站間（同一系統）某等級的最短行駛分鐘；沒有這種車回 null。臺鐵、高鐵依列車時刻，捷運用 transfer 的估算 */
function appLegMinutes($line, $a, $b, $class = null)
{
    static $cache = [];
    $k = $line . '|' . $a . '|' . $b . '|' . $class;
    if (array_key_exists($k, $cache)) {
        return $cache[$k];
    }
    $db = appDb();
    $sys = strpos($line, '-') === false ? $line : substr($line, 0, strpos($line, '-'));   // 系統直達段的 LineUID 就是業者代碼（TRA）
    $v = null;
    if ($sys === 'TRA' || $sys === 'THSR') {
        $tab = appRailMinutesTable();
        $x = $tab[$a . '|' . $b] ?? null;
        $v = $x === null ? null : ($class === null ? $x[0] : ($class === APP_CLASS_LOCAL ? $x[1] : $x[2]));
    } else {
        $t = transferLegMinutes($db, appModel(), $line, $a, $b);
        $v = $t['Minutes'] === null ? null : (float) $t['Minutes'];
        if ($class === APP_CLASS_EXPRESS && appClassHasSplit($sys) && !(in_array($a, appExpressStations($sys), true) && in_array($b, appExpressStations($sys), true))) {
            $v = null;
        }
    }
    return $cache[$k] = $v;
}

/**
 * 臺鐵、高鐵兩站間的最短行駛分鐘表（'上車站|下車站' => [不限, 慢車, 快車]，沒有該等級的車為 null）。
 * 從列車時刻一次算好，快取在 TDX_CACHE_DIR/app_rail_minutes.ser（離線資料重建後自動重算），取代每次查詢資料庫。
 * $drop：放掉記憶體裡的這一份（appMemoryTrim），下次用到再讀檔
 */
function appRailMinutesTable($drop = false)
{
    static $tab = null;
    if ($drop) {
        return $tab = null;
    }
    if ($tab !== null) {
        return $tab;
    }
    $built = appDataUpdatedAt();
    $file = TDX_CACHE_DIR . '/app_rail_minutes.ser';
    $sig = $built . '|' . md5(json_encode(appClassConfig()));
    return $tab = rebuildCache($file, $sig, function () {
        $tab = [];
        $trains = [];
        foreach (appDb()->all("SELECT t.train_key, t.system, t.train_type_code, s.station_uid, s.sort_min
                               FROM train t JOIN train_stop s ON s.train_key = t.train_key ORDER BY t.train_key, s.seq") as $r) {
            $trains[$r['train_key']]['sys'] = $r['system'];
            $trains[$r['train_key']]['code'] = $r['train_type_code'];
            $trains[$r['train_key']]['st'][] = [$r['station_uid'], (int) $r['sort_min']];
        }
        $thsrLine = appLineStationsOf('THSR', '');
        foreach ($trains as $t) {
            $st = $t['st'];
            $cls = $t['sys'] === 'TRA' ? appTrainClassByType($t['code']) : appTrainClassByStops($thsrLine, array_column($st, 0));
            $ci = $cls === APP_CLASS_LOCAL ? 1 : 2;
            for ($i = 0, $n = count($st); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $k = $st[$i][0] . '|' . $st[$j][0];
                    $mins = $st[$j][1] - $st[$i][1];
                    if (!isset($tab[$k])) {
                        $tab[$k] = [$mins, null, null];
                    } elseif ($mins < $tab[$k][0]) {
                        $tab[$k][0] = $mins;
                    }
                    if ($tab[$k][$ci] === null || $mins < $tab[$k][$ci]) {
                        $tab[$k][$ci] = $mins;
                    }
                }
            }
        }
        return $tab;
    });
}

/** 高鐵某等級的車次（依停靠站分類） */
function appThsrTrainsOfClass($class)
{
    static $by = null;
    if ($by === null) {
        $by = [APP_CLASS_LOCAL => [], APP_CLASS_EXPRESS => []];
        $stops = [];
        foreach (appDb()->all("SELECT s.train_key, s.station_uid FROM train_stop s JOIN train t ON t.train_key = s.train_key WHERE t.system = 'THSR' ORDER BY s.train_key, s.seq") as $r) {
            $stops[$r['train_key']][] = $r['station_uid'];
        }
        $line = appLineStationsOf('THSR', '');
        foreach ($stops as $k => $st) {
            $by[appTrainClassByStops($line, $st)][] = $k;
        }
    }
    return $by[$class] ?? [];
}

/**
 * 快車停靠的車站（每日快車停靠次數夠多的）：臺鐵依車種代碼統計、高鐵依跳站車次統計（不到最多那站的 1/4 視為快車很少停）、機捷是直達車的停靠站
 */
function appExpressStations($sys)
{
    static $cache = [];
    if (isset($cache[$sys])) {
        return $cache[$sys];
    }
    $db = appDb();
    $out = [];
    if ($sys === 'TRA') {
        $codes = appClassConfig()['TRA']['LocalTypeCodes'] ?? ['6', '7', '10'];
        $in = implode(',', array_fill(0, count($codes), '?'));
        foreach ($db->all("SELECT s.station_uid, COUNT(*) AS n FROM train_stop s JOIN train t ON t.train_key = s.train_key
                           WHERE t.system = 'TRA' AND t.train_type_code NOT IN ($in) GROUP BY s.station_uid", $codes) as $r) {
            $out[$r['station_uid']] = (int) $r['n'];
        }
        $out = array_filter($out, function ($n) { return $n >= 10; });
    } elseif ($sys === 'THSR') {
        $keys = appThsrTrainsOfClass(APP_CLASS_EXPRESS);
        $cnt = [];
        foreach (array_chunk($keys, 400) as $chunk) {
            foreach ($db->all('SELECT station_uid, COUNT(*) AS n FROM train_stop WHERE train_key IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') GROUP BY station_uid', $chunk) as $r) {
                $cnt[$r['station_uid']] = ($cnt[$r['station_uid']] ?? 0) + (int) $r['n'];
            }
        }
        $max = $cnt ? max($cnt) : 0;
        $out = array_filter($cnt, function ($n) use ($max) { return $n >= $max / 4; });
    } elseif ($sys === 'TYMC') {
        foreach ($db->all("SELECT DISTINCT from_uid FROM metro_travel_od WHERE system = 'TYMC' AND train_type = 2") as $r) {
            $out[$r['from_uid']] = 1;
        }
    }
    return $cache[$sys] = array_keys($out);
}

/** 臺鐵每站每日快車停靠次數（選主要站用） */
function appTraExpressCounts()
{
    static $cnt = null;
    if ($cnt === null) {
        $cnt = [];
        $codes = appClassConfig()['TRA']['LocalTypeCodes'] ?? ['6', '7', '10'];
        $in = implode(',', array_fill(0, count($codes), '?'));
        foreach (appDb()->all("SELECT s.station_uid, COUNT(*) AS n FROM train_stop s JOIN train t ON t.train_key = s.train_key
                               WHERE t.system = 'TRA' AND t.train_type_code NOT IN ($in) GROUP BY s.station_uid", $codes) as $r) {
            $cnt[$r['station_uid']] = (int) $r['n'];
        }
    }
    return $cnt;
}

// ================================================================
// 1. 路網層

/**
 * 路線連結圖搜尋（可只用部分系統）。回傳基本路由（段落陣列）的清單
 *
 * 用途：中長途分解的幹線段（只搭臺鐵、高鐵）、TRA.Via 補充、綜合指數找路的最少轉乘保底（deeper＝0）、規則產生器。
 * 短程與生活圈端不用這裡（改用綜合指數找路，app/indexroute.php，2026-11）：成本＝搭乘段數、只列到「最少＋deeper」，
 * 轉乘次數多但實際比較快的走法會被截斷（例如十四張→松山 大坪林→古亭→松江南京 轉 3 次比直達快）
 */
function appNetworkRoutes(array $m, $from, $to, $extra, $deeper = 1, array $systems = null)
{
    // $systems：只用這些系統的路線（中長途分解的幹線段只搭臺鐵、高鐵）；null＝不限
    $lineOk = function ($l) use ($extra, $systems) {
        $sys = substr($l, 0, strpos($l, '-'));
        return appSystemAllowed($extra, $sys) && ($systems === null || in_array($sys, $systems, true));
    };
    // 起訖：車站本身的路線，以及同群組車站的路線（先步行）
    $noTransfer = appNoTransferStations();
    $ends = function ($u, $toEnd) use ($m, $noTransfer) {
        $out = [[$u, 0, null]];
        foreach ($m['groupOf'][$u] ?? [] as $gid) {
            foreach ($m['groups'][$gid]['Stations'] as $x) {
                if (isset($noTransfer[$x['StationUID']]) || ($noTransfer[$u] ?? null) === $x['StationUID']) {
                    continue;   // 不當轉乘站的車站（臺北-環島）：起訖本身是它才用；從它也不步行到它代表的車站（同一個車站）
                }
                $w = $toEnd ? transferWalk($m, $x['StationUID'], $u, true) : transferWalk($m, $u, $x['StationUID'], true);
                if ($x['StationUID'] !== $u && $w) {
                    $out[] = [$x['StationUID'], $w['Minutes'], $gid];
                }
            }
        }
        return $out;
    };
    $starts = [];
    foreach ($ends($from, false) as $e) {
        foreach (array_keys($m['stationLines'][$e[0]] ?? []) as $l) {
            if ($lineOk($l)) {
                $starts[$l][] = $e;
            }
        }
    }
    $goals = [];
    foreach ($ends($to, true) as $e) {
        foreach (array_keys($m['stationLines'][$e[0]] ?? []) as $l) {
            if ($lineOk($l)) {
                $goals[$l][] = $e;
            }
        }
    }
    // BFS：成本＝搭乘的系統段數（同一鐵路系統在交會站換線不加成本，例如臺鐵西部幹線接六家線、內灣線），
    // 最少成本再多 $deeper；同一條路線最多搭 Search.MaxLineUses 次（文湖線→板南線→文湖線、山線→海線→山線這類捷徑要能找到），
    // 最多 Search.MaxLines 條路線。不合理的走法交給組合時的通則（重複經過車站）與排除名單
    $cfg = appRouteSearch();
    $sysOf = function ($l) { return substr($l, 0, strpos($l, '-')); };
    $isTrain = function ($l) use ($sysOf) { return in_array($sysOf($l), FINDER_TRAIN_SYSTEMS, true); };
    // 剪枝下界：每條路線到終點路線至少還要多少成本（反向 0-1 BFS，成本算法與下面相同）。
    // 只剪掉「怎麼走都會超過 最少成本＋deeper」的展開，找到的路線串不變
    $h = [];
    $dq = [];
    foreach (array_keys($goals) as $l) {
        $h[$l] = 0;
        $dq[] = $l;
    }
    while ($dq) {
        $n = array_shift($dq);
        foreach (array_keys($m['links'][$n] ?? []) as $l) {
            if (!$lineOk($l)) {
                continue;
            }
            $c = $h[$n] + (($isTrain($n) && $sysOf($n) === $sysOf($l)) ? 0 : 1);   // 從 $l 換到 $n 的成本
            if (!isset($h[$l]) || $c < $h[$l]) {
                $h[$l] = $c;
                if ($c === $h[$n]) {
                    array_unshift($dq, $l);
                } else {
                    $dq[] = $l;
                }
            }
        }
    }
    $regionRule = appRegionRule($from, $to);   // 生活圈幹線規則：不套用時 null
    $ctx = md5(json_encode([$regionRule, appRegionOf($from), appRegionOf($to), $extra, $systems]));   // 前段展開共用的條件
    $paths = [];
    $queue = [];
    foreach (array_keys($starts) as $l) {
        if (isset($h[$l])) {
            $queue[] = [[$l], 1];
        }
    }
    $best = null;
    $qi = 0;
    while ($qi < count($queue)) {
        list($p, $cost) = $queue[$qi++];
        $last = $p[count($p) - 1];
        if ($best !== null && $cost > $best + $deeper) {
            continue;
        }
        if (isset($goals[$last])) {
            $paths[] = $p;
            $best = $best === null ? $cost : min($best, $cost);
        }
        if (count($p) >= $cfg['MaxLines']) {
            continue;
        }
        $next = array_keys($m['links'][$last] ?? []);
        if (appLineJunctions($m, $last)) {
            $next[] = $last;   // 有支線的路線：在分岔站同站換車接另一條支線
        }
        foreach ($next as $n) {
            if (!$lineOk($n)) {
                continue;
            }
            if (count(array_keys($p, $n, true)) >= $cfg['MaxLineUses']) {
                continue;
            }
            $c = $cost + (($isTrain($n) && $sysOf($n) === $sysOf($last)) ? 0 : 1);
            if (!isset($h[$n]) || ($best !== null && $c + $h[$n] > $best + $deeper)) {
                continue;
            }
            $queue[] = [array_merge($p, [$n]), $c];
        }
        if (count($queue) > $cfg['MaxQueue']) {
            break;
        }
    }
    // 展開轉乘站組合：逐段往下選轉乘站（深度優先），每加一段就用排除規則檢查已走的部分（重複經過車站、排除名單等），
    // 違反的前綴整串不再往下展開，省下組合數；加速清單（LineTransfers）限制可用的轉乘群組
    $routes = [];
    $patterns = appRoutePatternsFor($m, $from, $to);
    $transfers = [];   // 第 i 條路線接第 i+1 條路線的轉乘站對 [x（第 i 條線上）, y（第 i+1 條線上）]
    foreach ($paths as $p) {
        for ($i = 0; $i + 1 < count($p); $i++) {
            $k = $p[$i] . '>' . $p[$i + 1];
            if (isset($transfers[$k])) {
                continue;
            }
            $transfers[$k] = [];
            if ($p[$i] === $p[$i + 1]) {
                foreach (appLineJunctions($m, $p[$i]) as $u) {
                    $transfers[$k][] = [$u, $u];   // 支線分岔站同站換車
                }
                continue;
            }
            $allow = appLineTransferGroups($p[$i], $p[$i + 1]);   // 加速清單：只用列出的轉乘群組
            foreach ($m['links'][$p[$i]][$p[$i + 1]] as $gid) {
                if ($allow !== null && !isset($allow[$gid])) {
                    continue;
                }
                foreach ($m['groups'][$gid]['Stations'] as $x) {
                    if (!in_array($p[$i], $x['Lines'], true) || isset($noTransfer[$x['StationUID']])) {
                        continue;
                    }
                    foreach ($m['groups'][$gid]['Stations'] as $y) {
                        if (!in_array($p[$i + 1], $y['Lines'], true) || isset($noTransfer[$y['StationUID']])) {
                            continue;
                        }
                        if (transferWalk($m, $x['StationUID'], $y['StationUID']) !== null) {
                            $transfers[$k][] = [$x['StationUID'], $y['StationUID']];
                        }
                    }
                }
            }
        }
        $last = count($p) - 1;
        foreach ($starts[$p[0]] as $s) {
            // 已走部分的段落（起站步行＋搭乘＋轉乘步行），用來檢查排除規則；生活圈幹線規則（appRegionRule）也逐段檢查
            $st0 = ['rg' => $regionRule, 'rgPrev' => null, 'rgWalk' => false, 'rgFrom' => appRegionOf($from), 'rgTo' => appRegionOf($to)] + appPrefixState();
            if ($s[0] !== $from) {
                $st0 = appPrefixExtend($m, $st0, ['Type' => 'walk', 'From' => $from, 'To' => $s[0]]);
            }
            // 前段（最後一條路線以前）的轉乘站組合：同一個起站、同樣的前段路線只展開一次（appNetworkPrefixNodes 跨呼叫共用，
            // 中長途分解時起站往各幹線站的短程找路前段多半相同）；順序與逐條深度優先展開相同，產生的路由與順序不變
            foreach (appNetworkPrefixNodes($m, $from, $s[0], $st0, $p, $last, $transfers, $ctx) as list($cur, $combo, $state)) {
                foreach ($goals[$p[$last]] as $g) {
                    // 最後一段（搭到下車站＋步行到終點）也要過排除規則，回傳的基本路由就都已檢查過
                    if ($g[0] === $cur || !isset($m['stationLines'][$cur][$p[$last]], $m['stationLines'][$g[0]][$p[$last]])) {
                        continue;
                    }
                    $ns = appPrefixExtend($m, $state, ['Type' => 'ride', 'From' => $cur, 'To' => $g[0], 'LineUID' => $p[$last], 'System' => substr($p[$last], 0, strpos($p[$last], '-'))]);
                    if ($ns !== null && $g[0] !== $to) {
                        $ns = appPrefixExtend($m, $ns, ['Type' => 'walk', 'From' => $g[0], 'To' => $to]);
                    }
                    if ($ns === null) {
                        continue;
                    }
                    $r = appNetworkRoute($m, $from, $to, $p, $s, $g, $combo);
                    if ($r !== null && appRoutePatternHit($m, $r, $patterns)) {
                        continue;   // 轉乘走法排除（起訖符合、轉乘站串相同）
                    }
                    if ($r !== null) {
                        $routes[] = $r;
                    }
                }
                if (count($routes) > $cfg['MaxRoutes']) {
                    break 3;
                }
            }
        }
    }
    return $routes;
}

/** appNetworkPrefixNodes 的快取（記憶體不夠時 appMemoryTrim 會清掉，要用時再算） */
function &appNetworkPrefixMemo()
{
    static $memo = [];
    return $memo;
}

/**
 * 路線串 $p 前 $i+1 條路線（第 0～$i 條）的轉乘站組合展開結果：[[目前車站, 轉乘站對, 排除規則狀態], ...]，
 * 順序與原本的深度優先展開（堆疊）彈出順序相同：上一層每個節點依序展開，子節點依轉乘站反向。
 * 依「起站、起站步行到的車站、條件、前段路線」快取（同一次請求內跨呼叫共用）；回傳第 $last 層（最後一條路線上車前）
 */
function appNetworkPrefixNodes(array $m, $from, $s0, array $st0, array $p, $last, array $transfers, $ctx)
{
    $memo = &appNetworkPrefixMemo();
    $base = $from . '|' . $s0 . '|' . $ctx . '|';
    $level = function ($i) use (&$level, &$memo, $base, $m, $s0, $st0, $p, $transfers) {
        $key = $base . implode('>', array_slice($p, 0, $i + 1));
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        if ($i === 0) {
            return $memo[$key] = [[$s0, [], $st0]];
        }
        $line = $p[$i - 1];
        $out = [];
        foreach ($level($i - 1) as list($cur, $combo, $state)) {
            $children = [];
            foreach ($transfers[$line . '>' . $p[$i]] as list($x, $y)) {
                if ($x === $cur || !isset($m['stationLines'][$cur][$line], $m['stationLines'][$x][$line])) {
                    continue;
                }
                // 已走的部分就違反規則（重複經過車站、鐵路改搭捷運又搭回、排除名單）：不必再往下組合
                $ns = appPrefixExtend($m, $state, ['Type' => 'ride', 'From' => $cur, 'To' => $x, 'LineUID' => $line, 'System' => substr($line, 0, strpos($line, '-'))]);
                if ($ns !== null && $x !== $y) {
                    $ns = appPrefixExtend($m, $ns, ['Type' => 'walk', 'From' => $x, 'To' => $y]);
                }
                if ($ns !== null) {
                    $children[] = [$y, array_merge($combo, [[$x, $y]]), $ns];
                }
            }
            foreach (array_reverse($children) as $c) {
                $out[] = $c;
            }
        }
        return $memo[$key] = $out;
    };
    return $level($last);
}

/** 組出一條基本路由（段落陣列）；不合理回 null */
function appNetworkRoute(array $m, $from, $to, array $p, array $s, array $g, array $combo)
{
    $legs = [];
    if ($s[0] !== $from) {
        $legs[] = ['Type' => 'walk', 'From' => $from, 'To' => $s[0], 'Minutes' => null, 'MinutesGiven' => false];
    }
    $cur = $s[0];
    foreach ($p as $i => $line) {
        $exit = $i < count($combo) ? $combo[$i][0] : $g[0];
        if ($cur === $exit || !isset($m['stationLines'][$cur][$line], $m['stationLines'][$exit][$line])) {
            return null;
        }
        $legs[] = ['Type' => 'ride', 'From' => $cur, 'To' => $exit, 'LineUID' => $line, 'Class' => null,
                   'System' => substr($line, 0, strpos($line, '-')), 'Through' => false];
        if ($i < count($combo)) {
            if ($combo[$i][0] !== $combo[$i][1]) {
                $legs[] = ['Type' => 'walk', 'From' => $combo[$i][0], 'To' => $combo[$i][1], 'Minutes' => null, 'MinutesGiven' => false];
            }
            $cur = $combo[$i][1];
        }
    }
    if ($g[0] !== $to) {
        $legs[] = ['Type' => 'walk', 'From' => $g[0], 'To' => $to, 'Minutes' => null, 'MinutesGiven' => false];
    }
    return appCollapseSystemLegs($legs);
}

/**
 * 同一鐵路系統（臺鐵、高鐵）的連續搭乘合成一段「系統直達段」：LineUID＝業者代碼（TRA），點對點查詢不分路線直接查站到站直達；
 * 經過的路線（TDX 路線串，例如西部幹線→宜蘭線）存在 Path（[[LineUID, From, To], ...] 的段落），前端需要時再拿來顯示
 */
function appCollapseSystemLegs(array $legs)
{
    $out = [];
    foreach ($legs as $l) {
        $k = count($out) - 1;
        if ($l['Type'] === 'ride' && in_array($l['System'], FINDER_TRAIN_SYSTEMS, true)) {
            $piece = ['Type' => 'ride', 'From' => $l['From'], 'To' => $l['To'], 'LineUID' => $l['LineUID'], 'System' => $l['System']];
            if ($k >= 0 && $out[$k]['Type'] === 'ride' && $out[$k]['LineUID'] === $l['System'] && $out[$k]['To'] === $l['From']) {
                $out[$k]['To'] = $l['To'];
                $out[$k]['Path'][] = $piece;
                continue;
            }
            $out[] = ['Type' => 'ride', 'From' => $l['From'], 'To' => $l['To'], 'LineUID' => $l['System'], 'Class' => $l['Class'] ?? null,
                      'System' => $l['System'], 'Through' => false, 'Path' => [$piece]];
            continue;
        }
        $out[] = $l;
    }
    return $out;
}

/** 路線串（Path）的里程（沿途站距；缺資料當很遠） */
function appPathKm(array $m, array $path)
{
    $km = 0.0;
    foreach ($path as $pl) {
        $st = appRideStations($m, $pl);
        $d = $st === null ? null : transferRideDistance($pl['System'], $st)[0];
        $km += $d ?? 9999.0;
    }
    return $km;
}

/** 搭乘段經過的路線段落：系統直達段用 Path，一般搭乘段就是自己 */
function appLegPath(array $l)
{
    return $l['Path'] ?? [['Type' => 'ride', 'From' => $l['From'], 'To' => $l['To'], 'LineUID' => $l['LineUID'], 'System' => $l['System']]];
}

// ================================================================
// 2. 同系統快慢車展開

/**
 * 把連續的同系統搭乘段（臺鐵、高鐵、機捷）視為一段旅程，取得沿途車站與每一站往下一站的路線
 * 回傳 ['stations' => [...], 'lines' => [第 i 站往第 i+1 站的路線, ...]]
 */
function appSegmentPath(array $m, array $legs)
{
    $st = [];
    $ln = [];
    foreach ($legs as $leg) {
        $seq = $m['lineStations'][$leg['LineUID']];
        $ia = array_search($leg['From'], $seq, true);
        $ib = array_search($leg['To'], $seq, true);
        $slice = $ia <= $ib ? array_slice($seq, $ia, $ib - $ia + 1) : array_reverse(array_slice($seq, $ib, $ia - $ib + 1));
        if ($st && end($st) === $slice[0]) {
            array_shift($slice);
        }
        foreach ($slice as $u) {
            if ($st) {
                $ln[] = $leg['LineUID'];
            }
            $st[] = $u;
        }
    }
    return ['stations' => $st, 'lines' => $ln];
}

// ================================================================
// 3、4. 排除、估計、排序

/** 路由的轉乘次數：搭乘段數 − 1，不算交會站直通 */
function appRouteTransfers(array $legs)
{
    $n = 0;
    foreach ($legs as $l) {
        if ($l['Type'] === 'ride' && empty($l['Through'])) {
            $n++;
        }
    }
    return max(0, $n - 1);
}

/** 估計分鐘：各段行駛（依等級）＋步行＋同站換車；估不出回 null */
function appRouteEstimate(array $m, array &$legs)
{
    $total = 0.0;
    $prev = null;
    foreach ($legs as &$l) {
        if ($l['Type'] === 'walk') {
            $w = transferWalk($m, $l['From'], $l['To'], true, true);
            if ($w === null) {
                return null;
            }
            $l['Minutes'] = $l['Minutes'] ?? $w['Minutes'];
            $l['DataMinutes'] = $w['Minutes'];
            $l['Source'] = $w['Source'];
            $total += $l['Minutes'];
        } else {
            $t = appLegMinutes($l['LineUID'], $l['From'], $l['To'], $l['Class']);
            if ($t === null && isset($l['Path']) && count($l['Path']) > 1) {
                // 系統直達段沒有直達車（基隆→臺東）：用經過的路線段加總估計，實際由補充資料（交會站換車）串出班次
                $t = 0.0;
                foreach ($l['Path'] as $pl) {
                    $x = appLegMinutes($l['LineUID'], $pl['From'], $pl['To'], $l['Class']);
                    if ($x === null) {
                        $t = null;
                        break;
                    }
                    $t += $x;
                }
            }
            if ($t === null) {
                return null;
            }
            $l['EstimatedMinutes'] = $t;
            $total += $t;
            if ($prev !== null && $prev['Type'] === 'ride' && empty($l['Through'])) {
                $total += transferWalk($m, $l['From'], $l['From'])['Minutes'];   // 同一站：有換車資料用它，沒有是 0（不會是 null）
            }
        }
        $prev = $l;
    }
    unset($l);
    return round($total, 1);
}

/**
 * 搭乘段沿途的車站（含上下車站，依行進順序；有快取）。依路線的營運路線站序（appLinePaths）找同時有兩站的那一條，
 * 取最短的一段；有支線的路線（中和新蘆線蘆洲支線、淡水信義線新北投支線、松山新店線小碧潭支線）跨支線不能直接搭，回 null
 */
function appRideStations(array $m, array $l)
{
    static $cache = [];
    $k = $l['LineUID'] . '|' . $l['From'] . '|' . $l['To'];
    if (array_key_exists($k, $cache)) {
        return $cache[$k];
    }
    $best = null;
    foreach (appLinePaths($m, $l['LineUID']) as $seq) {
        // 環狀（首末站相同）：兩個方向都可以跨過首站繞，取比較短的一邊
        $n = count($seq) - 1;
        if ($n > 2 && $seq[0] === $seq[$n]) {
            $ring = array_slice($seq, 0, $n);
            $ia = array_search($l['From'], $ring, true);
            $ib = array_search($l['To'], $ring, true);
            if ($ia !== false && $ib !== false && $ia !== $ib) {
                foreach ([1, -1] as $step) {
                    $arc = [];
                    for ($i = $ia; ; $i = ($i + $step + $n) % $n) {
                        $arc[] = $ring[$i];
                        if ($i === $ib) {
                            break;
                        }
                    }
                    if ($best === null || count($arc) < count($best)) {
                        $best = $arc;
                    }
                }
            }
            continue;
        }
        $ia = array_keys($seq, $l['From'], true);
        $ib = array_keys($seq, $l['To'], true);
        foreach ($ia as $i) {
            foreach ($ib as $j) {
                if ($i === $j) {
                    continue;
                }
                if ($best === null || abs($j - $i) + 1 < count($best)) {
                    $best = $i < $j ? array_slice($seq, $i, $j - $i + 1) : array_reverse(array_slice($seq, $j, $i - $j + 1));
                }
            }
        }
    }
    return $cache[$k] = $best;
}

/**
 * 路線可以一路搭下去的站序：捷運、輕軌用營運路線（metro_travel 的路線＋方向 0，去掉重複）；沒有資料的（臺鐵、高鐵、起訖矩陣的系統）用路線站序。有快取
 */
function appLinePaths(array $m, $lu)
{
    static $paths = null;
    if ($paths === null) {
        $paths = [];
        $tmp = [];
        foreach (appDb()->all('SELECT system, line_id, route_id, direction, train_type, station_uid FROM metro_travel ORDER BY system, line_id, route_id, direction, train_type, seq') as $r) {
            $tmp[$r['system'] . '-' . $r['line_id']][$r['route_id'] . '|' . $r['direction'] . '|' . $r['train_type']][] = $r['station_uid'];
        }
        foreach ($tmp as $line => $list) {
            $seen = [];
            foreach ($list as $seq) {
                $key = implode(',', $seq);
                $rev = implode(',', array_reverse($seq));
                if (count($seq) < 2 || isset($seen[$key]) || isset($seen[$rev])) {
                    continue;
                }
                $seen[$key] = true;
                $paths[$line][] = $seq;
            }
        }
    }
    return $paths[$lu] ?? [$m['lineStations'][$lu] ?? []];
}

/** 有支線的路線在分岔站同站換車：分岔站清單（兩條站序都有、而且其中一條的相鄰站不在另一條上）；有快取 */
function appLineJunctions(array $m, $lu)
{
    static $cache = [];
    if (isset($cache[$lu])) {
        return $cache[$lu];
    }
    $ps = appLinePaths($m, $lu);
    $out = [];
    foreach ($ps as $a => $p) {
        foreach ($ps as $b => $q) {
            if ($a === $b) {
                continue;
            }
            $inQ = array_flip($q);
            foreach ($p as $i => $u) {
                if (!isset($inQ[$u])) {
                    continue;
                }
                foreach ([$i - 1, $i + 1] as $n) {
                    if (isset($p[$n]) && !isset($inQ[$p[$n]])) {
                        $out[$u] = true;
                    }
                }
            }
        }
    }
    return $cache[$lu] = array_keys($out);
}

// ================================================================
// 生活圈幹線規則（使用者規則 2026-11，transfer/data/transfer_regions.json）
//
// 起訖站的生活圈不同而且不相鄰（跨越兩個生活圈以上）時用幹線判斷：高鐵或臺鐵對號的轉乘只能在起點、終點的生活圈
// 或與它們相鄰的生活圈（西部中途換幹線不列，例如五堵→愛河之心在新竹、苗栗、臺中換臺鐵或高鐵）；東部往來西部另外可以
// 在北邊（北北基）或南邊（高雄）的生活圈轉乘。純區間車接區間車（例如區間車接力）、捷運之間的轉乘不受限制。
// 生活圈車站表裡沒有的車站不檢查。指定路由（journeys 的 routes、route_trains）不套用

/** 生活圈車站表：['of' => StationUID → 生活圈, 'city' => 縣市代碼 → 生活圈, 'adj' => 生活圈 → [相鄰 => true], 'east' => [東部 => true], 'gate' => [轉乘生活圈]] */
function appRegions()
{
    static $r = null;
    if ($r === null) {
        $j = json_decode((string) @file_get_contents(TRANSFER_DATA_DIR . '/transfer_regions.json'), true);
        $r = ['of' => [], 'city' => [], 'adj' => [], 'east' => [], 'gate' => [], 'hsrCheck' => [], 'hubs' => [], 'trunks' => [], 'junctions' => [], 'junctionAt' => []];
        if (is_array($j)) {
            foreach ($j['Regions'] ?? [] as $k => $list) {
                foreach ($list as $u) {
                    $r['of'][$u] = $k;
                }
            }
            foreach ($j['Cities'] ?? [] as $k => $list) {
                $r['city'] += array_fill_keys($list, $k);
            }
            foreach ($j['Adjacent'] ?? [] as $k => $list) {
                $r['adj'][$k] = array_fill_keys($list, true);
            }
            $r['east'] = array_fill_keys($j['East'] ?? [], true);
            $r['gate'] = $j['Gateways'] ?? [];
            $r['hsrCheck'] = array_fill_keys($j['HsrPassCheck'] ?? [], true);
            foreach ($j['TraHubs'] ?? [] as $u => $x) {
                $r['hubs'][$u] = array_fill_keys($x['Trunks'] ?? [], true);
            }
            foreach ($j['TraTrunks'] ?? [] as $k => $x) {
                $r['trunks'][$k] = $x['Stations'] ?? [];
            }
            foreach ($j['TraJunctions'] ?? [] as $x) {
                $tr = $x['Trunks'] ?? [];
                sort($tr);
                $r['junctions'][implode('', $tr)] = $x['Station'];
                $r['junctionAt'][$x['Station']] = true;
            }
        }
    }
    return $r;
}

/** 兩個縣市代碼的生活圈是不是不同而且不相鄰（中間至少隔一個生活圈）；離島和表裡沒有的當成不是 */
function appCitiesApart($a, $b)
{
    $R = appRegions();
    $a = $R['city'][$a ?? ''] ?? null;
    $b = $R['city'][$b ?? ''] ?? null;
    return $a !== null && $b !== null && $a !== $b && !isset($R['adj'][$a][$b]);
}

/** 起訖站要不要套用幹線規則：套用時回傳允許高鐵／對號轉乘的生活圈 [生活圈 => true]，不套用（同一或相鄰生活圈、表裡沒有）回 null */
function appRegionRule($from, $to)
{
    $R = appRegions();
    $a = $R['of'][$from] ?? null;
    $b = $R['of'][$to] ?? null;
    if ($a === null || $b === null || $a === $b || isset($R['adj'][$a][$b])) {
        return null;
    }
    $ok = [$a => true, $b => true] + ($R['adj'][$a] ?? []) + ($R['adj'][$b] ?? []);
    if (isset($R['east'][$a]) !== isset($R['east'][$b])) {
        foreach ($R['gate'] as $g) {
            $ok[$g] = true;   // 東部往來西部：北邊或南邊轉乘
        }
    }
    return $ok;
}

/** 搭乘段是不是幹線：高鐵，或可能搭到對號列車的臺鐵（車種不是 local；展開前不分車種的也算） */
function appLegTrunk(array $l)
{
    $sys = $l['System'] ?? strtok($l['LineUID'], '-');
    return $sys === 'THSR' || ($sys === 'TRA' && ($l['Class'] ?? null) !== APP_CLASS_LOCAL);
}

/** 一次轉乘（$prev 下車 → $next 上車）是否符合幹線規則 $ok：兩段都不是幹線不檢查；轉乘點以 $prev 的下車站判斷，表裡沒有的不檢查 */
function appRegionTransferOk(array $ok, array $prev, array $next)
{
    if (!appLegTrunk($prev) && !appLegTrunk($next)) {
        return true;
    }
    $R = appRegions();
    // 臺鐵幹線跨線的換車站（TraJunctions：臺北、高雄、臺東）：臺鐵換臺鐵不受限制
    if (($prev['System'] ?? null) === 'TRA' && ($next['System'] ?? null) === 'TRA' && $prev['To'] === $next['From'] && isset($R['junctionAt'][$prev['To']])) {
        return true;
    }
    $rg = $R['of'][$prev['To']] ?? ($R['of'][$next['From']] ?? null);
    return $rg === null || isset($ok[$rg]);
}

/** 整條路由（系統直達段合併後、補充資料切開後）是否符合幹線規則 */
function appRouteRegionOk($from, $to, array $legs)
{
    $ok = appRegionRule($from, $to);
    if ($ok === null) {
        return true;
    }
    $prev = null;
    foreach ($legs as $l) {
        if ($l['Type'] !== 'ride') {
            continue;
        }
        if ($prev !== null && !appRegionTransferOk($ok, $prev, $l)) {
            return false;
        }
        $prev = $l;
    }
    return true;
}

/** 高鐵站與它轉乘群組裡的車站 → 高鐵站 StationUID（appPrefixExtend 的「高鐵下車後不再經過另一個高鐵站」用） */
function appHsrStationOf(array $m)
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach ($m['groupOf'] as $u => $gids) {
            if (strpos($u, 'THSR-') !== 0) {
                continue;
            }
            $map[$u] = $u;
            foreach ($gids as $gid) {
                foreach ($m['groups'][$gid]['Stations'] ?? [] as $x) {
                    $map[$x['StationUID']] = $map[$x['StationUID']] ?? $u;
                }
            }
        }
    }
    return $map;
}

/** 車站的生活圈（生活圈車站表；沒有回 null） */
function appRegionOf($u)
{
    return appRegions()['of'][$u] ?? null;
}

/** 兩個車站是不是在不同的生活圈（任一個不在表裡時當成相同，不檢查） */
function appRegionDiffer($a, $b)
{
    $ra = appRegionOf($a);
    $rb = appRegionOf($b);
    return $ra !== null && $rb !== null && $ra !== $rb;
}

/** 臺鐵車站屬於哪幾條幹線（TraTrunks）：StationUID → [e／w／s => true]；不在幹線上的（支線）沒有 */
function appTraTrunkOf(array $m)
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (appRegions()['trunks'] as $k => $ranges) {
            foreach (appRouteBanScope($m, $ranges) as $u => $_) {
                $map[$u][$k] = true;
            }
        }
    }
    return $map;
}

/** 臺鐵對號轉乘大站（TraHubs）：StationUID → [幹線 => true] */
function appTraHubs()
{
    return appRegions()['hubs'];
}

/** 基本路由經生活圈大站轉乘（TRA.HubTransfer）後最好的估計分鐘；沒有中長途臺鐵段或都估不出回 null */
function appRouteHubEstimate(array $m, array $legs, $extra)
{
    $hit = false;
    foreach ($legs as $l) {
        $hit = $hit || ($l['Type'] === 'ride' && appTraHubLeg($l));
    }
    return $hit ? appRouteSupEstimate($m, $legs, $extra, ['TRA.HubTransfer']) : null;
}

/** 基本路由套用補充資料（$only＝只用這些 Logic；null＝全部）後最好的估計分鐘；都估不出回 null */
function appRouteSupEstimate(array $m, array $legs, $extra, $only)
{
    $best = null;
    foreach (appApplySupplements($m, $legs, $extra, $only) as $v) {
        $e = appRouteEstimate($m, $v['legs']);
        if ($e !== null && ($best === null || $e < $best)) {
            $best = $e;
        }
    }
    return $best;
}

/** 臺鐵搭乘段要不要用生活圈大站轉乘：搭乘段起訖的生活圈不同而且不相鄰（中長途），而且有大站表 */
function appTraHubLeg(array $leg)
{
    return ($leg['System'] ?? null) === 'TRA' && appTraHubs() && appRegionRule($leg['From'], $leg['To']) !== null;
}

/** 高鐵站經過規則要不要檢查這個上下車站（HsrPassCheck：桃園、新竹、苗栗、彰化、雲林、嘉義、台南；直達車多的南港、台北、板橋、台中、左營不檢查） */
function appHsrPassChecked($h)
{
    return isset(appRegions()['hsrCheck'][$h]);
}

/** 在高鐵站 $hsrOff 下車後，這一段搭乘經過的車站 $stations 沒有經過另一個生活圈的高鐵站（含它轉乘群組的車站）；下車站不在 HsrPassCheck 時不檢查 */
function appHsrRideOk(array $hsrMap, $hsrOff, array $stations)
{
    if (!appHsrPassChecked($hsrOff)) {
        return true;
    }
    foreach ($stations as $u) {
        if (isset($hsrMap[$u]) && appRegionDiffer($hsrMap[$u], $hsrOff)) {
            return false;
        }
    }
    return true;
}

/** 上高鐵前經過的高鐵站（含轉乘群組）：加進 $passed（高鐵站 StationUID => true） */
function appHsrPassed(array $hsrMap, array $passed, array $stations)
{
    foreach ($stations as $u) {
        if (isset($hsrMap[$u])) {
            $passed[$hsrMap[$u]] = true;
        }
    }
    return $passed;
}

/** 有接其他鐵路的高鐵站（轉乘群組裡有其他車站；彰化、雲林、嘉義沒有，坐到那裡也轉不了車） */
function appHsrLinked($h)
{
    static $linked = null;
    if ($linked === null) {
        $linked = [];
        foreach (appHsrStationOf(appModel()) as $u => $hsr) {
            if ($u !== $hsr) {
                $linked[$hsr] = true;
            }
        }
    }
    return isset($linked[$h]);
}

/**
 * 高鐵上車（$on 上車、$off 下車，$stations 是這段高鐵經過的車站）。上車站在 HsrPassCheck 時檢查：
 *   上車前經過的高鐵站 $passed 不能在 $on 以外的生活圈（先經過別的生活圈的高鐵站不搭）；
 *   這段高鐵中途經過起點生活圈（$fromRg）有接其他鐵路的高鐵站時，上車站要在起點生活圈（以自己生活圈的高鐵站上車）。
 * 下車站在 HsrPassCheck 時檢查：中途經過終點生活圈（$toRg）有接其他鐵路的高鐵站時，下車站要在終點生活圈。
 * 南港、台北、板橋、台中、左營不在清單內（直達車多），例如桃園、中壢經由板橋上高鐵可以
 */
function appHsrBoardOk(array $passed, $on, $off, array $stations, $fromRg, $toRg)
{
    $checkOn = appHsrPassChecked($on);
    $checkOff = appHsrPassChecked($off);
    if ($checkOn) {
        foreach (array_keys($passed) as $h) {
            if (appRegionDiffer($h, $on)) {
                return false;
            }
        }
    }
    $mid = array_slice($stations, 1, -1);
    foreach ($mid as $u) {
        if (!appHsrLinked($u) || ($rg = appRegionOf($u)) === null) {
            continue;
        }
        if ($checkOn && $fromRg !== null && $rg === $fromRg && appRegionOf($on) !== $fromRg) {
            return false;
        }
        if ($checkOff && $toRg !== null && $rg === $toRg && appRegionOf($off) !== $toRg) {
            return false;
        }
    }
    return true;
}

/** 逐段檢查排除規則的狀態（appPrefixExtend 用）；dp＝排除名單有沒有內容 */
function appPrefixState()
{
    return ['seen' => [], 'prevKey' => null, 'seg' => -1, 'segOf' => [], 'lastRide' => null, 'ban' => [],
            'dp' => (bool) appDirectPartners(), 'hsrOff' => null, 'hsrPre' => [], 'rgFrom' => null, 'rgTo' => null];
}


/**
 * 在已走的部分後面加一段，檢查排除規則（與 appRouteRevisits 相同的規則，但只看新加的這一段）：
 * 重複經過車站（同轉乘群組視為同一站）、鐵路中途只改搭捷運又搭回同一個鐵路系統、排除名單（DirectPairs）。違反回 null，否則回新狀態
 */
function appPrefixExtend(array $m, array $st, array $l)
{
    // 生活圈幹線規則（appRegionRule）：上下兩段有一段是高鐵或臺鐵（展開前不分車種）時，轉乘點要在允許的生活圈。
    // 同一鐵路系統在交會站換線（臺鐵西部幹線接宜蘭線）不是轉乘，最後會合成一段系統直達段，不檢查
    if (!empty($st['rg'])) {
        if ($l['Type'] === 'ride') {
            $p = $st['rgPrev'];
            $sameSystem = $p !== null && !$st['rgWalk'] && $p['System'] === $l['System'] && $p['To'] === $l['From']
                && in_array($l['System'], FINDER_TRAIN_SYSTEMS, true);
            if ($p !== null && !$sameSystem && !appRegionTransferOk($st['rg'], $p, $l)) {
                return null;
            }
            $st['rgPrev'] = $l;
            $st['rgWalk'] = false;
        } else {
            $st['rgWalk'] = true;
        }
    }
    if ($l['Type'] === 'ride') {
        // 不能直接搭（跨支線）
        $rideSt = appRideStations($m, $l);
        if ($rideSt === null) {
            return null;
        }
        // 高鐵站經過規則（appHsrBoardOk、appHsrRideOk，以生活圈判斷，同一生活圈不檢查）：
        //   下車後的轉乘路線不能再經過另一個生活圈的高鐵站（含它轉乘群組的車站，例如臺鐵新左營＝高鐵左營）——
        //   經過就表示留在高鐵上坐到那一站比較快（例如高鐵台南下車轉沙崙線，再經新左營往高雄）；
        //   上車前也不能先經過另一個生活圈的高鐵站不搭；高鐵會經過起點（終點）生活圈的高鐵站時，要從那一站上車（下車）
        if ($l['System'] === 'THSR') {
            $hsr = appHsrStationOf($m);
            $on = $hsr[$l['From']] ?? $l['From'];
            $off = $hsr[$l['To']] ?? $l['To'];
            if (!appHsrBoardOk($st['hsrPre'], $on, $off, $rideSt, $st['rgFrom'], $st['rgTo'])) {
                return null;
            }
            $st['hsrOff'] = $off;
        } elseif ($st['hsrOff'] !== null) {
            if (!appHsrRideOk(appHsrStationOf($m), $st['hsrOff'], $rideSt)) {
                return null;
            }
        } else {
            $st['hsrPre'] = appHsrPassed(appHsrStationOf($m), $st['hsrPre'], $rideSt);   // 上高鐵前經過的高鐵站生活圈
        }
        // 同一條路線同站換車（支線分岔站）：兩段合起來能直接搭到，就不必換
        $pr = $st['lastRide'] ?? null;
        if ($pr !== null && $pr['LineUID'] === $l['LineUID'] && $pr['To'] === $l['From']
            && appRideStations($m, ['LineUID' => $l['LineUID'], 'From' => $pr['From'], 'To' => $l['To']]) !== null) {
            return null;
        }
        $st['lastRide'] = ['LineUID' => $l['LineUID'], 'From' => $l['From'], 'To' => $l['To']];
    } else {
        $st['lastRide'] = null;
    }
    static $infoCache = [];
    // 重複經過
    foreach (appLegKeys($m, $l) as $g) {
        if ($g === $st['prevKey']) {
            continue;
        }
        if (isset($st['seen'][$g])) {
            return null;
        }
        $st['seen'][$g] = true;
        $st['prevKey'] = $g;
    }
    // 經由排除（RouteBans，設定）：同一系統連續搭乘，經過 From 範圍的站、再經過 Via 的站、又到 To 範圍的站 → 不列
    if (appRouteBans()) {
        $st['ban'] = appRouteBanStep($m, $l, $st['ban']);
        if ($st['ban'] === null) {
            return null;
        }
    }
    // 排除名單：每一段（基本路由的一條路線搭乘或一次步行）各算一段；名單上兩站都經過時，要有一段同時包含兩站
    // （也就是兩站之間直接搭同一條路線）。換線、換系統、步行、繞環島都算拆開。同站換快慢車是展開後的事，不受影響
    if ($st['dp']) {
        $st['seg']++;
        $k = $l['Type'] . '|' . ($l['LineUID'] ?? '') . '|' . $l['From'] . '|' . $l['To'];
        $info = $infoCache[$k] ?? ($infoCache[$k] = appLegPartnerInfo($m, $l) ?? false);
        if ($info !== false) {
            $c = $st['seg'];
            // segOf：站 => 出現的段落（最早 << 8 | 最晚）。已出現過的夥伴站若最晚的段落早於這一段，又是這一段某站的夥伴，
            // 就沒有任何一段同時包含兩站 → 違反（上車站 From 若之前出現過，以它最早出現的段落比較）；兩邊取比較少的逐一比對
            $seg = $st['segOf'];
            if ($seg && $info['n']) {
                $fromLo = isset($seg[$info['from']]) ? $seg[$info['from']] >> 8 : $c;
                if (count($seg) <= $info['n']) {
                    foreach ($seg as $b => $r) {
                        if ((($r & 255) < $c && isset($info['ext'][$b])) || (($r & 255) < $fromLo && isset($info['extFrom'][$b]))) {
                            return null;
                        }
                    }
                } else {
                    foreach ($info['ext'] as $b => $_) {
                        if (isset($seg[$b]) && ($seg[$b] & 255) < $c) {
                            return null;
                        }
                    }
                    foreach ($info['extFrom'] as $b => $_) {
                        if (isset($seg[$b]) && ($seg[$b] & 255) < $fromLo) {
                            return null;
                        }
                    }
                }
            }
            foreach ($info['stations'] as $u) {
                $seg[$u] = (isset($seg[$u]) ? $seg[$u] >> 8 : $c) << 8 | $c;
            }
            $st['segOf'] = $seg;
        }
    }
    return $st;
}

/**
 * 段落的排除名單資訊（appPrefixExtend 會快取）：stations＝沿途有在名單裡的車站；ext＝上車站以外各站在段落外的夥伴；extFrom＝上車站在段落外的夥伴；
 * from＝上車站；n＝ext＋extFrom 的數量。車站都換成 appPairStation（臺北-環島視同臺北）。段落沒有名單裡的車站回 null
 */
function appLegPartnerInfo(array $m, array $l)
{
    $partners = appDirectPartners();
    $all = [];
    foreach ($l['Type'] === 'ride' ? appRideStations($m, $l) : [$l['From'], $l['To']] as $u) {
        $all[appPairStation($m, $u)] = true;
    }
    $from = appPairStation($m, $l['From']);
    $out = ['stations' => [], 'ext' => [], 'extFrom' => [], 'n' => 0, 'from' => $from];
    foreach ($all as $u => $_) {
        if (!isset($partners[$u])) {
            continue;
        }
        $out['stations'][] = $u;
        foreach ($partners[$u] as $b) {
            if (!isset($all[$b])) {
                $out[$u === $from ? 'extFrom' : 'ext'][$b] = true;
            }
        }
    }
    $out['n'] = count($out['ext']) + count($out['extFrom']);
    return $out['stations'] ? $out : null;
}

/**
 * 排除名單比對用的站碼：同一轉乘群組裡同一個鐵路系統的車站視為同一站（臺鐵臺北-環島 TRA-1001 視同臺北 TRA-1000），取代碼最小的；有快取
 */
function appPairStation(array $m, $u)
{
    static $cache = [];
    if (isset($cache[$u])) {
        return $cache[$u];
    }
    $best = $u;
    $sys = substr($u, 0, strpos($u, '-'));
    if (in_array($sys, FINDER_TRAIN_SYSTEMS, true)) {
        foreach ($m['groupOf'][$u] ?? [] as $gid) {
            foreach ($m['groups'][$gid]['Stations'] as $x) {
                if ($x['System'] === $sys && strcmp($x['StationUID'], $best) < 0) {
                    $best = $x['StationUID'];
                }
            }
        }
    }
    return $cache[$u] = $best;
}

/** 排除名單的夥伴表：站 => [另一站, ...] */
function appDirectPartners()
{
    static $partners = null;
    if ($partners === null || !appRouteRulesEnabled()) {
        $p = [];
        $m = appModel();
        foreach (appDirectPairs() as list($a, $b)) {
            $a = appPairStation($m, $a);
            $b = appPairStation($m, $b);
            $p[$a][] = $b;
            $p[$b][] = $a;
        }
        if (!appRouteRulesEnabled()) {
            return $p;
        }
        $partners = $p;
    }
    return $partners;
}

/** 段落沿途車站的比較鍵（轉乘群組；連續相同的已合併；有快取） */
function appLegKeys(array $m, array $l)
{
    static $cache = [];
    $k = $l['Type'] . '|' . ($l['LineUID'] ?? '') . '|' . $l['From'] . '|' . $l['To'];
    if (isset($cache[$k])) {
        return $cache[$k];
    }
    $out = [];
    foreach ($l['Type'] === 'ride' ? appRideStations($m, $l) : [$l['From'], $l['To']] as $u) {
        $g = appStationKey($m, $u);
        if (!$out || end($out) !== $g) {
            $out[] = $g;
        }
    }
    return $cache[$k] = $out;
}

/** 車站的比較鍵：所屬轉乘群組（屬於多個群組時取代碼最小的），沒有群組用 StationUID */
function appStationKey(array $m, $u)
{
    static $cache = [];
    if (isset($cache[$u])) {
        return $cache[$u];
    }
    $g = $m['groupOf'][$u] ?? [];
    return $cache[$u] = !$g ? $u : (count($g) === 1 ? $g[0] : min($g));
}

/**
 * 不列的走法：重複經過同一個車站（同轉乘群組視為同一站）、鐵路中途只改搭捷運又搭回同一個鐵路系統
 * （臺鐵→高鐵→臺鐵不算：中間是另一個鐵路系統），以及違反人工維護的直達站對（DirectPairs）
 */
function appRouteRevisits(array $m, array $legs)
{
    $st = appPrefixState();
    foreach ($legs as $l) {
        $st = appPrefixExtend($m, $st, $l);
        if ($st === null) {
            return true;
        }
    }
    return false;
}

/**
 * 找路規則檔 transfer_route_rules.json（人工維護、受版控；查詢時直接讀）：DirectPairs（排除名單）、LineTransfers（加速清單）。
 * appRouteRulesEnabled(false) 可暫時關掉（產生器估算時用，避免規則影響規則本身的計算）
 */
function appRouteRules()
{
    static $rules = null;
    if ($rules === null) {
        $j = json_decode((string) @file_get_contents(transferDataFile('RouteRules')), true);
        $rules = ['DirectPairs' => [], 'LineTransfers' => [], 'NoTransferStations' => [], 'RouteBans' => []];
        $rules['RouteBans'] = appCompileRouteBans(is_array($j) ? ($j['RouteBans'] ?? []) : []);
        $rules['RoutePatterns'] = appCompileRoutePatterns(is_array($j) ? ($j['RouteBans'] ?? []) : []);
        foreach (is_array($j) ? ($j['NoTransferStations'] ?? []) : [] as $x) {
            if (empty($x['Disabled']) && !empty($x['Station'])) {
                $rules['NoTransferStations'][$x['Station']] = $x['AliasOf'] ?? true;   // AliasOf：代表的車站（同一個車站的另一個站碼）
            }
        }
        $rules['Search'] = appConfigRequire(is_array($j) && is_array($j['Search'] ?? null) ? $j['Search'] : [], APP_ROUTE_SEARCH_KEYS, 'transfer_route_rules.json 的 Search');
        foreach (is_array($j) ? ($j['DirectPairs'] ?? []) : [] as $x) {
            if (empty($x['Disabled']) && isset($x['Stations'][0], $x['Stations'][1])) {
                $rules['DirectPairs'][] = [$x['Stations'][0], $x['Stations'][1]];
            }
        }
        foreach (is_array($j) ? ($j['LineTransfers'] ?? []) : [] as $x) {
            if (empty($x['Disabled']) && isset($x['Lines'][0], $x['Lines'][1]) && is_array($x['Groups'] ?? null)) {
                $k = $x['Lines'][0] < $x['Lines'][1] ? $x['Lines'][0] . '|' . $x['Lines'][1] : $x['Lines'][1] . '|' . $x['Lines'][0];
                $rules['LineTransfers'][$k] = array_flip($x['Groups']);
            }
        }
    }
    return appRouteRulesEnabled() ? $rules : ['DirectPairs' => [], 'LineTransfers' => [], 'RouteBans' => [], 'RoutePatterns' => [],
                                              'NoTransferStations' => $rules['NoTransferStations'], 'Search' => $rules['Search']];
}

/**
 * 經由排除（RouteBans）編譯：每條規則 From、To 是範圍清單 [{Line, StationRange?}, ...]（To 省略＝同 From），Via 是車站清單。
 * 回傳 ['rules' => [['System', ...], ...], 'index' => 站 => [[規則, 角色位元(1=From,2=Via,4=To)], ...]]
 */
function appCompileRouteBans(array $list)
{
    $m = appModel();
    $rules = [];
    $index = [];
    foreach ($list as $x) {
        if (!empty($x['Disabled']) || empty($x['From']) || empty($x['Via']) || !empty($x['Transfers'])) {
            continue;   // Transfers（轉乘走法）的規則另外編譯（appCompileRoutePatterns）
        }
        $from = appRouteBanScope($m, $x['From']);
        $to = appRouteBanScope($m, $x['To'] ?? $x['From']);
        if (!$from || !$to) {
            continue;
        }
        $first = $x['From'][0]['Line'] ?? '';
        $ri = count($rules);
        $rules[] = ['System' => substr($first, 0, strpos($first, '-')), 'Any' => !empty($x['AnySystem'])];
        $role = [];
        foreach ($from as $u => $_) {
            $role[$u] = ($role[$u] ?? 0) | 1;
        }
        foreach ($x['Via'] as $u) {
            $role[$u] = ($role[$u] ?? 0) | 2;
        }
        foreach ($to as $u => $_) {
            $role[$u] = ($role[$u] ?? 0) | 4;
        }
        foreach ($role as $u => $r) {
            $index[$u][] = [$ri, $r];
        }
    }
    return $rules ? ['rules' => $rules, 'index' => $index] : [];
}

/**
 * 範圍清單 → 車站集合。清單的每一項可以是（多種寫法混用，一起進同一個過濾）：
 *   "TRTC-G19"                        單一車站（StationUID）
 *   {"Stations": ["TRA-0990", ...]}   車站清單
 *   {"Regex": "^TRTC-G0[1-9]$"}       StationUID 符合正規表示式的車站（例如從 railtime 的 bypassStationReg 改寫）
 *   {"Line": "TRA-WL", "StationRange": [A, B]}  路線（必填）上 A 到 B 之間（含）的車站；StationRange 選填（省略＝整條路線）：
 *       一般路線取兩站之間（不分先後）；環狀線（營運路線首末站相同，例如高雄輕軌）依路線站序從 A 往後數到 B（跨過終點接回起點），
 *       所以兩站的先後決定是哪一邊的弧，要另一邊就把兩站對調
 */
function appRouteBanScope(array $m, array $items)
{
    $out = [];
    foreach ($items as $it) {
        if (is_string($it)) {
            $out[$it] = true;
            continue;
        }
        if (isset($it['Stations']) && is_array($it['Stations'])) {
            foreach ($it['Stations'] as $u) {
                $out[$u] = true;
            }
            continue;
        }
        if (isset($it['Regex'])) {
            $re = '/' . str_replace('/', '\/', (string) $it['Regex']) . '/';
            foreach (array_keys($m['names']) as $u) {
                if (@preg_match($re, $u)) {
                    $out[$u] = true;
                }
            }
            continue;
        }
        $seq = $m['lineStations'][$it['Line'] ?? ''] ?? null;
        if (!$seq) {
            continue;
        }
        $range = $it['StationRange'] ?? null;
        if (!is_array($range) || count($range) < 2) {
            foreach ($seq as $u) {
                $out[$u] = true;
            }
            continue;
        }
        $ia = array_search($range[0], $seq, true);
        $ib = array_search($range[count($range) - 1], $seq, true);
        if ($ia === false || $ib === false) {
            continue;
        }
        $circle = false;
        foreach (appLinePaths($m, $it['Line']) as $p) {
            $circle = $circle || (count($p) > 2 && $p[0] === $p[count($p) - 1]);
        }
        if ($circle) {
            $n = count($seq);
            for ($i = $ia; ; $i = ($i + 1) % $n) {
                $out[$seq[$i]] = true;
                if ($i === $ib) {
                    break;
                }
            }
        } else {
            for ($i = min($ia, $ib); $i <= max($ia, $ib); $i++) {
                $out[$seq[$i]] = true;
            }
        }
    }
    return $out;
}

/**
 * 轉乘走法排除（RouteBans 裡帶 Transfers 的規則，例如從 railtime 的 bypassStationReg 改寫）：
 *   Transfers  依序的轉乘站 [範圍清單, ...]（每一項是一個轉乘點，同轉乘群組視為同一站）；整條路由的轉乘站串（正向或反向）
 *              與它完全相同才排除
 *   Ends       （選填）只在起訖符合時生效：Pair [A, B]＝起站在 A、迄站在 B（或反過來）；Any＝起站或迄站在清單內；All＝兩站都在
 * 範圍清單的寫法同 appRouteBanScope。編譯成 [['Ends' => [...群組集合], 'Transfers' => [群組集合, ...]], ...]
 */
function appCompileRoutePatterns(array $list)
{
    $m = appModel();
    $keys = function (array $items) use ($m) {
        $out = [];
        foreach (array_keys(appRouteBanScope($m, $items)) as $u) {
            $out[appStationKey($m, $u)] = true;
        }
        return $out;
    };
    $out = [];
    foreach ($list as $x) {
        if (!empty($x['Disabled']) || empty($x['Transfers']) || !is_array($x['Transfers'])) {
            continue;
        }
        $tr = [];
        foreach ($x['Transfers'] as $t) {
            $tr[] = $keys(is_array($t) && !isset($t['Line']) && !isset($t['Regex']) && !isset($t['Stations']) ? $t : [$t]);
        }
        $ends = [];
        foreach (['Any', 'All'] as $k) {
            if (!empty($x['Ends'][$k])) {
                $ends[$k] = $keys($x['Ends'][$k]);
            }
        }
        if (!empty($x['Ends']['Pair'][0]) && !empty($x['Ends']['Pair'][1])) {
            $ends['Pair'] = [$keys($x['Ends']['Pair'][0]), $keys($x['Ends']['Pair'][1])];
        }
        $out[] = ['Ends' => $ends, 'Transfers' => $tr];
    }
    return $out;
}

/** 這組起訖要檢查的轉乘走法排除（Ends 符合的） */
function appRoutePatternsFor(array $m, $from, $to)
{
    $a = appStationKey($m, $from);
    $b = appStationKey($m, $to);
    $out = [];
    foreach (appRouteRules()['RoutePatterns'] ?? [] as $p) {
        $e = $p['Ends'];
        if ((isset($e['Any']) && !isset($e['Any'][$a]) && !isset($e['Any'][$b]))
            || (isset($e['All']) && !(isset($e['All'][$a]) && isset($e['All'][$b])))
            || (isset($e['Pair']) && !((isset($e['Pair'][0][$a]) && isset($e['Pair'][1][$b])) || (isset($e['Pair'][0][$b]) && isset($e['Pair'][1][$a]))))) {
            continue;
        }
        // 轉乘點就是起站或迄站本身（例如臺北站出發換捷運）：本站算步行、走法已經不是規則寫的那一種，這條規則不用
        foreach ($p['Transfers'] as $set) {
            if (isset($set[$a]) || isset($set[$b])) {
                continue 2;
            }
        }
        $out[] = $p['Transfers'];
    }
    return $out;
}

/** 完整路由是否符合某條轉乘走法排除：轉乘點（下車站、上車站的群組）串與規則相同（正向或反向） */
function appRoutePatternHit(array $m, array $legs, array $patterns)
{
    if (!$patterns) {
        return false;
    }
    $rides = array_values(array_filter($legs, function ($l) { return $l['Type'] === 'ride'; }));
    $pts = [];
    for ($i = 0; $i + 1 < count($rides); $i++) {
        if (empty($rides[$i + 1]['Through'])) {
            $pts[] = [appStationKey($m, $rides[$i]['To']), appStationKey($m, $rides[$i + 1]['From'])];
        }
    }
    if (!$pts) {
        return false;   // 不轉乘的路由（同一路線直達）一定列出，不受轉乘走法排除影響
    }
    foreach ($patterns as $pat) {
        if (count($pat) !== count($pts)) {
            continue;
        }
        foreach ([$pat, array_reverse($pat)] as $p) {
            $hit = true;
            foreach ($p as $i => $set) {
                if (!isset($set[$pts[$i][0]]) && !isset($set[$pts[$i][1]])) {
                    $hit = false;
                    break;
                }
            }
            if ($hit) {
                return true;
            }
        }
    }
    return false;
}

/** 經由排除規則（編譯後；沒有規則回空陣列） */
function appRouteBans()
{
    return appRouteRules()['RouteBans'];
}

/**
 * 經由排除的狀態推進（appPrefixExtend 用）。$ban＝各規則的階段（0 省略；1＝經過 From 範圍的站、2＝之後經過 Via 的站），
 * 在 2 又到 To 範圍的站回 null。步行或換系統（不是該規則系統的搭乘）時規則重來；AnySystem 的規則看整條路由（跨系統繞回同一條線），
 * 不重來、任何系統的搭乘都算。每段、每個起始狀態有快取
 */
function appRouteBanStep(array $m, array $l, array $ban)
{
    static $cache = [];
    $cfg = appRouteBans();
    $sys = $l['Type'] === 'ride' ? $l['System'] : null;
    // 不是搭乘、或換了系統：那些規則重來（AnySystem 的規則看整條路由，不重來）
    foreach ($ban as $ri => $p) {
        if (!$cfg['rules'][$ri]['Any'] && $cfg['rules'][$ri]['System'] !== $sys) {
            unset($ban[$ri]);
        }
    }
    if ($sys === null) {
        return $ban;
    }
    ksort($ban);
    $k = $l['LineUID'] . '|' . $l['From'] . '|' . $l['To'] . '|' . http_build_query($ban);
    if (array_key_exists($k, $cache)) {
        return $cache[$k];
    }
    $p = $ban;
    foreach (appRideStations($m, $l) ?? [] as $u) {
        foreach ($cfg['index'][$u] ?? [] as list($ri, $role)) {
            if (!$cfg['rules'][$ri]['Any'] && $cfg['rules'][$ri]['System'] !== $sys) {
                continue;
            }
            $cur = $p[$ri] ?? 0;
            if ($cur === 2 && ($role & 4)) {
                return $cache[$k] = null;
            }
            if ($cur === 1 && ($role & 2)) {
                $p[$ri] = 2;
            } elseif ($cur === 0 && ($role & 1)) {
                $p[$ri] = 1;
            }
        }
    }
    return $cache[$k] = $p;
}

/** 找路規則開關（預設開） */
function appRouteRulesEnabled($set = null)
{
    static $on = true;
    if ($set !== null) {
        $on = (bool) $set;
    }
    return $on;
}

/** 排除名單：[[站A, 站B], ...]（不分方向） */
function appDirectPairs()
{
    return appRouteRules()['DirectPairs'];
}

/** 搜尋範圍參數（transfer_route_rules.json 的 Search，鍵見 APP_ROUTE_SEARCH_KEYS）。規則關掉時照樣適用 */
function appRouteSearch()
{
    return appRouteRules()['Search'];
}

/** 不當轉乘站的車站：StationUID => AliasOf 或 true（起訖本身是它時照用；規則關掉時仍生效，它是資料上的別名站，不是找路的取捨） */
function appNoTransferStations()
{
    return appRouteRules()['NoTransferStations'];
}

/** 加速清單：兩條路線之間可以用的轉乘群組；沒有規則回 null（不限制） */
function appLineTransferGroups($a, $b)
{
    $k = $a < $b ? $a . '|' . $b : $b . '|' . $a;
    return appRouteRules()['LineTransfers'][$k] ?? null;
}

/**
 * 路由里程：每個搭乘段沿路線上的車站，相鄰兩站取路網最短里程加總（transfer 的里程資料：臺鐵、捷運用 TDX 累計里程，高鐵用座標推算）；
 * 步行不算。各段的公里數寫回 $legs[i]['DistanceKm']；任何一段算不出來回 null
 */
/**
 * 全程區間車的估計分鐘（使用者規則 2026-11）：各搭乘段的里程（appRouteDistance）÷ 區間車平均速度（Search.LocalRelaySpeedKmh，
 * 依系統，沒寫的系統用 Other）＋轉乘步行分鐘。區間車永遠搭最慢的車，速度大致固定，比里程就是比時間；
 * 加上步行是因為捷運站與臺鐵站之間的步行（烏日 8 分、新烏日 5 分）不算里程。算不出回 null
 */
function appRouteLocalMinutes(array $m, array $legs)
{
    $speed = appRouteSearch()['LocalRelaySpeedKmh'] ?? null;
    if (!is_array($speed) || appRouteDistance($m, $legs) === null) {
        return null;
    }
    $t = 0.0;
    foreach ($legs as $l) {
        if ($l['Type'] === 'walk') {
            $w = transferWalk($m, $l['From'], $l['To'], true, true);
            if ($w === null) {
                return null;
            }
            $t += (float) $w['Minutes'];
            continue;
        }
        $v = (float) ($speed[$l['System'] ?? strtok($l['LineUID'], '-')] ?? $speed['Other'] ?? 0);
        if ($v <= 0) {
            return null;
        }
        $t += $l['DistanceKm'] / $v * 60;
    }
    return round($t, 1);
}

function appRouteDistance(array $m, array &$legs)
{
    $total = 0.0;
    $src = 'tdx';
    foreach ($legs as &$l) {
        if ($l['Type'] !== 'ride') {
            continue;
        }
        $km = 0.0;
        $ks = 'tdx';
        foreach (appLegPath($l) as $pl) {
            $slice = appRideStations($m, $pl);
            if ($slice === null) {
                return null;
            }
            list($pk, $ps) = transferRideDistance($l['System'], $slice);
            if ($pk === null) {
                return null;
            }
            $km += $pk;
            $ks = $ps === 'estimate' ? 'estimate' : $ks;
        }
        $km = round($km, 1);
        $l['DistanceKm'] = $km;
        $total += $km;
        if ($ks === 'estimate') {
            $src = 'estimate';
        }
    }
    unset($l);
    return [round($total, 1), $src];
}

/** 路由有沒有經過某站（上下車站或沿途） */
function appRouteVia(array $m, array $legs, $via)
{
    foreach ($legs as $l) {
        if ($l['From'] === $via || $l['To'] === $via) {
            return true;
        }
        if ($l['Type'] === 'ride') {
            foreach (appLegPath($l) as $pl) {
                if (in_array($via, appRideStations($m, $pl) ?? [], true)) {
                    return true;
                }
            }
        }
    }
    return false;
}

/**
 * 轉乘最少的走法保留（使用者規則 2026-11）：路由清單依綜合指數排序後，轉乘少但慢的走法（臺鐵直達、區間車接力）會排到很後面，
 * 取前 limit 條時可能被擠掉。依「轉乘次數 → 綜合指數」排序（原本先比轉乘次數的順序）的前這麼多條一定在前 limit 條內。
 * 只保留「最少轉乘 8 條、多一次 3 條」不夠：同轉乘次數的走法很多時（機場第二航廈→臺中捷運：中壢區間車接力、機捷先回台北再南下…），
 * 實際有直通車、班次轉乘比路由少的區間車接力排在第 10 條，被擠掉
 */
/**
 * 依 Search.KeepFewest 調整順序：要保留、卻排在 limit 以外的路由，移到第 limit 條的位置之前（擠出排在最後、不必保留的路由），
 * 其他路由順序不變。$list 已依綜合指數排好；回傳調整後的清單
 */
function appRouteKeepFewest(array $list, $limit)
{
    $list = array_values($list);
    if (!$list || $limit === null || count($list) <= $limit) {
        return $list;
    }
    $order = array_keys($list);
    usort($order, function ($a, $b) use ($list) {
        return [$list[$a]['TransferCount'], $list[$a]['Index'] ?? INF, $a] <=> [$list[$b]['TransferCount'], $list[$b]['Index'] ?? INF, $b];
    });
    $keep = array_fill_keys(array_slice($order, 0, min((int) appRouteSearch()['KeepFewest'], $limit)), true);
    $late = array_values(array_filter(array_keys($keep), function ($i) use ($limit) { return $i >= $limit; }));
    if (!$late) {
        return $list;
    }
    // 前 limit 條裡從後面數、不必保留的，讓出位置
    $head = array_slice($list, 0, $limit, true);
    $drop = [];
    foreach (array_reverse(array_keys($head)) as $i) {
        if (count($drop) >= count($late)) {
            break;
        }
        if (!isset($keep[$i])) {
            $drop[] = $i;
        }
    }
    $front = [];
    foreach ($head as $i => $r) {
        if (!in_array($i, $drop, true)) {
            $front[] = $r;
        }
    }
    foreach ($late as $i) {
        $front[] = $list[$i];
    }
    $rest = [];
    foreach ($list as $i => $r) {
        if ($i >= $limit && !isset($keep[$i])) {
            $rest[] = $r;
        } elseif (in_array($i, $drop, true)) {
            $rest[] = $r;
        }
    }
    // 讓出位置的接在後面，維持指數順序
    usort($rest, function ($a, $b) { return [$a['Index'] ?? INF, $a['TransferCount']] <=> [$b['Index'] ?? INF, $b['TransferCount']]; });
    return array_merge($front, $rest);
}

/**
 * 路由的主幹：搭乘里程加總最多的系統（有一段算不出里程時改用行駛分鐘）。
 * 例如臺北→高鐵苗栗→臺鐵豐富→高雄的主幹是臺鐵（高鐵 92 公里、臺鐵 263 公里）
 */
function appRouteMainSystem(array $legs)
{
    $km = [];
    $mins = [];
    $kmOk = true;
    foreach ($legs as $l) {
        if ($l['Type'] !== 'ride') {
            continue;
        }
        $sys = $l['System'] ?? strtok($l['LineUID'], '-');
        $kmOk = $kmOk && isset($l['DistanceKm']);
        $km[$sys] = ($km[$sys] ?? 0) + (float) ($l['DistanceKm'] ?? 0);
        $mins[$sys] = ($mins[$sys] ?? 0) + (float) ($l['EstimatedMinutes'] ?? 0);
    }
    $w = $kmOk ? $km : $mins;
    if (!$w) {
        return null;
    }
    arsort($w);
    return array_key_first($w);
}


/** 營運業者保底時，主幹再依車種等級分開保底的系統（臺鐵：對號、非對號各要一條） */
const APP_ROUTE_COVER_CLASS_SYSTEMS = ['TRA'];

/**
 * 路由的營運業者鍵（保底用）：
 *   op:<系統>      每個搭乘段的系統（TRTC、NTMC、TRA、THSR…）
 *   main:<系統>    主幹（appRouteMainSystem：里程最多的系統，跨縣市時是臺鐵或高鐵）
 *   main:TRA.express／main:TRA.local  主幹是臺鐵時：可搭對號（有對號段，或不限車種的直達段：長途直達車就是對號列車）／
 *                  全程非對號（區間車接力）
 */
function appRouteCoverKeys(array $legs)
{
    $keys = [];
    $classes = [];
    foreach ($legs as $l) {
        if ($l['Type'] !== 'ride') {
            continue;
        }
        $sys = $l['System'] ?? strtok($l['LineUID'], '-');
        $keys['op:' . $sys] = true;
        $classes[$sys][] = $l['Class'] ?? null;
    }
    $main = appRouteMainSystem($legs);
    if ($main !== null) {
        $keys['main:' . $main] = true;
        if (in_array($main, APP_ROUTE_COVER_CLASS_SYSTEMS, true)) {
            $allLocal = array_unique($classes[$main]) === [APP_CLASS_LOCAL];
            $keys['main:' . $main . '.' . ($allLocal ? APP_CLASS_LOCAL : APP_CLASS_EXPRESS)] = true;
        }
    }
    return array_keys($keys);
}

/**
 * 可以拿來保底的路由：捷運、輕軌不能夾在兩段臺鐵／高鐵中間（例如臺鐵到臺中、換臺中捷運再搭高鐵南下），
 * 這種刻意下車換捷運再上車的走法不拿來補，它的業者也不算「應該要有」
 */
function appRouteCoverEligible(array $legs)
{
    $seenTrain = false;
    $metroAfterTrain = false;
    foreach ($legs as $l) {
        if ($l['Type'] !== 'ride') {
            continue;
        }
        $train = in_array($l['System'] ?? strtok($l['LineUID'], '-'), FINDER_TRAIN_SYSTEMS, true);
        if ($train && $metroAfterTrain) {
            return false;
        }
        if ($train) {
            $seenTrain = true;
        } elseif ($seenTrain) {
            $metroAfterTrain = true;
        }
    }
    return true;
}

/**
 * 營運業者保底：$items 是排好序的候選，先取前 $limit 個；所有可保底的候選（appRouteCoverEligible）出現過、
 * 前 $limit 個裡卻沒有（或不夠 Search.CoverCounts 指定條數）的業者鍵（appRouteCoverKeys），各補該鍵最好的路由（$better 比較，小的好），
 * 擠掉清單最後一個「拿掉也不會讓任何鍵消失」的路由；重複到每個鍵都有為止。
 * $limit 為 null 時取全部已選的、只補不擠（展開前的挑選用，$picked 是已選的索引）。
 * $legsOf 從候選取出段落。回傳選中的索引（依原本順序）
 */
function appRouteCoverPick(array $items, $limit, callable $legsOf, callable $better, array $picked = null)
{
    $keys = [];
    $ok = [];
    foreach ($items as $i => $it) {
        $keys[$i] = appRouteCoverKeys($legsOf($it));
        $ok[$i] = appRouteCoverEligible($legsOf($it));
    }
    // 每個鍵要保底幾條：Search.CoverCounts（找路規則檔），沒寫的鍵 1 條；不超過候選裡有的條數。
    // 全程區間車（main:TRA.local）2 條（使用者規則 2026-11）：只搭區間車時的走法常只有接力路由，上車站不同（大慶、松竹）各一條，
    // 估計分鐘依最快的區間快算、偏向離起站近的上車站，只留一條會漏掉另一個上車站
    $want = appRouteSearch()['CoverCounts'] ?? [];
    $need = [];
    foreach ($items as $i => $it) {
        if ($ok[$i]) {
            foreach ($keys[$i] as $k) {
                $need[$k] = min(($need[$k] ?? 0) + 1, (int) ($want[$k] ?? 1));
            }
        }
    }
    $sel = $picked ?? array_slice(array_keys($items), 0, $limit);
    $sel = array_fill_keys($sel, true);
    $count = function () use (&$sel, $keys) {
        $c = [];
        foreach (array_keys($sel) as $i) {
            foreach ($keys[$i] as $k) {
                $c[$k] = ($c[$k] ?? 0) + 1;
            }
        }
        return $c;
    };
    $fixed = [];   // 補進來的不再被擠掉
    $lmCache = [];
    for ($guard = array_sum($need); $guard > 0; $guard--) {
        $have = $count();
        $missing = array_values(array_filter(array_keys($need), function ($k) use ($have, $need) { return ($have[$k] ?? 0) < $need[$k]; }));
        if (!$missing) {
            break;
        }
        sort($missing);
        $best = null;
        // 全程區間車（main:TRA.local）的保底依「里程換算的行駛分鐘＋轉乘步行分鐘」（appRouteLocalMinutes）挑最短的（使用者規則 2026-11：
        // 只搭區間車的人永遠搭最慢的車，比的是走最短的路；估計分鐘依最快的區間快算，會偏向別條）；其他鍵用 $better
        $localKey = $missing[0] === 'main:TRA.' . APP_CLASS_LOCAL;
        $lm = function ($i) use ($items, $legsOf, &$lmCache) {
            return $lmCache[$i] = $lmCache[$i] ?? (appRouteLocalMinutes(appModel(), $legsOf($items[$i])) ?? INF);
        };
        foreach ($items as $i => $it) {
            if (!$ok[$i] || isset($sel[$i]) || !in_array($missing[0], $keys[$i], true)) {
                continue;
            }
            if ($best === null || ($localKey ? [$lm($i), $better($it, $items[$best])] < [$lm($best), 0] : $better($it, $items[$best]) < 0)) {
                $best = $i;
            }
        }
        if ($best === null) {
            unset($need[$missing[0]]);
            continue;
        }
        if ($limit !== null && count($sel) >= $limit) {
            // 從後面找一個拿掉後每個鍵都還有的（補進來的那條會補上它缺的鍵，所以先算進去）
            foreach (array_reverse(array_keys($sel)) as $i) {
                if (isset($fixed[$i])) {
                    continue;
                }
                $after = $have;
                foreach ($keys[$i] as $k) {
                    $after[$k]--;
                }
                foreach ($keys[$best] as $k) {
                    $after[$k] = ($after[$k] ?? 0) + 1;
                }
                $lost = false;
                foreach ($keys[$i] as $k) {
                    if (isset($need[$k]) && $after[$k] < $need[$k]) {
                        $lost = true;
                        break;
                    }
                }
                if (!$lost) {
                    unset($sel[$i]);
                    break;
                }
            }
        }
        $sel[$best] = true;
        $fixed[$best] = true;
    }
    $out = array_keys($sel);
    sort($out);
    return $out;
}

/**
 * 鐵路直達保底（使用者規則 2026-12：臺鐵直達是保底的查詢）：起訖站同屬臺鐵（或高鐵），時刻表上有直達車停靠兩站時，
 * 每一種直達車實際走的路線串（臺鐵山線／海線、北迴／南迴，依列車的 TripLine 與路線清單推算，與 StopTimes 的通過站相同）各組成一條
 * 系統直達段（appCollapseSystemLegs 的格式），併進基本路由的 Paths。中長途分解與指數搜尋各只產生它們找到的那一條路線串，
 * 其他路線串的直達車（新竹→彰化的海線、臺東→臺北的北迴）會從路由清單消失。
 * 照樣逐段檢查排除規則（appPrefixExtend、appRoutePatternHit：例如高雄→臺東不經北部），被擋的不加。回傳 [段落清單, ...]
 */
function appRailDirectRoutes(array $m, $from, $to, $extra)
{
    $sys = explode('-', $from, 2)[0];
    if ($sys !== explode('-', $to, 2)[0] || !in_array($sys, FINDER_TRAIN_SYSTEMS, true) || !appSystemAllowed($extra, $sys)) {
        return [];
    }
    $db = appDb();
    $span = [];   // train_key => [上車 seq, 下車 seq]
    foreach ($db->all('SELECT a.train_key, a.seq AS sa, b.seq AS sb FROM train_stop a JOIN train_stop b ON b.train_key = a.train_key AND b.seq > a.seq '
                      . 'WHERE a.station_uid = ? AND b.station_uid = ?', [$from, $to]) as $r) {
        $span[$r['train_key']] = [(int) $r['sa'], (int) $r['sb']];
    }
    if (!$span) {
        return [];
    }
    $stops = [];
    foreach (array_chunk(array_keys($span), 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach ($db->all("SELECT train_key, seq, station_uid FROM train_stop WHERE train_key IN ($in) ORDER BY train_key, seq", $chunk) as $r) {
            list($sa, $sb) = $span[$r['train_key']];
            if ($r['seq'] >= $sa && $r['seq'] <= $sb) {
                $stops[$r['train_key']][] = $r['station_uid'];
            }
        }
    }
    $info = appTrainRows(array_keys($stops));
    $st0 = appIndexState0($from, $to);
    $patterns = appRoutePatternsFor($m, $from, $to);
    $seen = [];
    $out = [];
    foreach ($stops as $key => $list) {
        $i = $info[$key]['info'] ?? [];
        $lineIds = array_map(function ($l) use ($sys) { return $sys . '-' . $l; }, $i['LineIDs'] ?? []);
        $tripLine = (int) ($i['TripLine'] ?? 0);
        $sig = implode(',', $list) . '|' . implode(',', $lineIds) . '|' . $tripLine;
        if (isset($seen[$sig])) {
            continue;
        }
        $seen[$sig] = true;
        $legs = [];
        foreach (appTrainPath($m, $list, $lineIds, $tripLine) as $p) {
            if ($p['LineUID'] === null) {
                continue 2;
            }
            $legs[] = ['Type' => 'ride', 'From' => $p['From']['StationUID'], 'To' => $p['To']['StationUID'], 'LineUID' => $p['LineUID'],
                       'Class' => null, 'System' => $sys, 'Through' => false];
        }
        $r = appCollapseSystemLegs($legs);
        $rsig = json_encode($r);
        if (count($r) !== 1 || isset($out[$rsig]) || appRoutePatternHit($m, $r, $patterns)) {
            continue;
        }
        $st = $st0;
        foreach ($legs as $l) {
            $st = appPrefixExtend($m, $st, $l);
            if ($st === null) {
                continue 2;
            }
        }
        $out[$rsig] = $r;
    }
    return array_values($out);
}

/**
 * 核心 A。$opt：extra、max_transfers（null 不限）、via（StationUID）、limit。
 * 回傳路由清單：[['legs' => 段落, 'route' => 代碼, 'TransferCount', 'EstimatedMinutes'], ...]，依轉乘次數、估計分鐘排序
 */
function appCoreRoutes(array $m, $from, $to, array $opt)
{
    $extra = $opt['extra'] ?? 0;
    $cfg = appRouteSearch();
    // 起訖是別名站（臺北-環島）：直接當它代表的車站（臺北）查
    $alias = appNoTransferStations();
    foreach (['from', 'to'] as $v) {
        if (is_string($alias[$$v] ?? null)) {
            $$v = $alias[$$v];
        }
    }
    if ($from === $to) {
        return [];
    }
    // 中長途（起訖生活圈不相鄰）：分解成「生活圈端＋幹線＋生活圈端」組合（app/trunk.php）；不套用時一般找路
    $trunk = empty($opt['via']) && empty($opt['noTrunk']) ? appTrunkBaseRoutes($m, $from, $to, $opt) : null;
    $trunkMode = $trunk !== null && $trunk['routes'];   // 分解組不出路由時退回整段搜尋
    // 基本路由：系統直達段不分路線，經不同路線的同一走法（臺鐵北迴、南迴）合成一條，各自的路線串放進 Paths
    $byCode = [];
    // 短程（同生活圈、相鄰生活圈）與中長途的生活圈端：綜合指數最小的前 K 條（app/indexroute.php 的 appIndexRoutes；使用者規則 2026-11）。
    // 不依轉乘次數截斷：轉乘多但實際比較快的走法（捷運平行轉乘、班距短的轉乘）不會先被丟掉
    $baseRoutes = $trunkMode ? $trunk['routes'] : appIndexRoutes($m, $from, $to, $extra, null, null, !empty($opt['_pool']));
    // 鐵路直達保底：時刻表上每一種直達車的路線串都要在（排在找到的路由之後，只補 Paths 或補上整條直達）。
    // 已有的路由只把路線串補進 Paths 當參考，不參與選主要路線串（Path：補充資料與里程用），找路結果不因保底改變
    $railDirect = appRailDirectRoutes($m, $from, $to, $extra);
    $refOnly = [];   // 路由代碼 => 段 => 只當參考的路線串
    foreach (array_merge($baseRoutes, $railDirect) as $bi => $legs) {
        $code = appRouteFormat(['Legs' => $legs]);
        if (!isset($byCode[$code])) {
            foreach ($legs as &$l) {
                if (isset($l['Path'])) {
                    $l['Paths'] = [$l['Path']];
                }
            }
            unset($l);
            $byCode[$code] = $legs;
            continue;
        }
        foreach ($legs as $i => $l) {
            if (isset($l['Path']) && !in_array($l['Path'], $byCode[$code][$i]['Paths'], true)) {
                $byCode[$code][$i]['Paths'][] = $l['Path'];
                if ($bi >= count($baseRoutes)) {
                    $refOnly[$code][$i][] = $l['Path'];
                }
            }
        }
    }
    // 有好幾種路線串時，主要的（Path）取里程最短的（只當參考的不算），排在 Paths 第一個，其他依里程
    foreach ($byCode as $code => &$legs) {
        foreach ($legs as $i => &$l) {
            if (count($l['Paths'] ?? []) > 1) {
                $km = function ($a, $b) use ($m) { return appPathKm($m, $a) <=> appPathKm($m, $b); };
                $ref = $refOnly[$code][$i] ?? [];
                $main = array_values(array_filter($l['Paths'], function ($p) use ($ref) { return !in_array($p, $ref, true); }));
                usort($main, $km);
                usort($l['Paths'], $km);
                $l['Path'] = $main[0];
                $l['Paths'] = array_merge([$main[0]], array_values(array_filter($l['Paths'], function ($p) use ($main) { return $p !== $main[0]; })));
            }
        }
        unset($l);
    }
    unset($legs);
    $base = array_values($byCode);
    // 先依基本估計取前幾個再展開
    $scored = [];
    $noEst = [];
    foreach ($base as $legs) {
        // 基本路由在 appNetworkRoutes 逐段組合時已經過排除規則（重複經過、排除名單），這裡不必再檢查
        $relayOnly = $trunkMode && array_filter($legs, function ($l) { return !empty($l['_relayOnly']); });
        $est = $relayOnly ? null : appRouteEstimate($m, $legs);
        if ($relayOnly) {
            // 中長途分解的全程區間車（相連臺鐵段合成一段）：只用區間車接力
            if (($supEst = appRouteSupEstimate($m, $legs, $extra, ['TRA.LocalRelay'])) !== null) {
                $scored[] = [appRouteTransfers($legs), $supEst, $legs, ['TRA.LocalRelay']];
            }
        } elseif ($est !== null) {
            $scored[] = [appRouteTransfers($legs), $est, $legs];
        } elseif ($trunkMode && ($supEst = appRouteSupEstimate($m, $legs, $extra, null)) !== null) {
            // 中長途分解：幹線段沒有直達車（區間車接力、交會站換車才串得出來），用補充資料改寫後最好的估計排序，展開時只用補充路由
            $scored[] = [appRouteTransfers($legs), $supEst, $legs, ['*']];
        } elseif (!$trunkMode && appRouteTransfers($legs) > 0 && ($hubEst = appRouteHubEstimate($m, $legs, $extra)) !== null) {
            // 有轉乘、臺鐵段沒有直達車（五堵→新左營＋高雄捷運）：中長途的臺鐵段經生活圈大站轉對號串得出來，用最好的那種估計排序，
            // 展開時只套用大站轉乘（其他補充資料不套，避免多轉乘的路由大量增加）
            $scored[] = [appRouteTransfers($legs), $hubEst, $legs, ['TRA.HubTransfer']];
        } else {
            $noEst[] = $legs;   // 沒有直達車（例如枋山→東海）：本身串不出班次，但補充資料（區間車接力）可能可以
        }
    }
    // 展開前的篩選用「估計分鐘＋每次轉乘 Search.NetworkTransferMinutes 分」，避免轉乘少但繞遠的走法擠掉快的走法
    $tm = (float) $cfg['NetworkTransferMinutes'];
    usort($scored, function ($a, $b) use ($tm) { return $a[1] + $tm * $a[0] <=> $b[1] + $tm * $b[0]; });
    $out = [];
    // 取前 NetworkLimit 個展開；不轉乘的（同一路線或同一鐵路系統直通）一律保留：最少轉乘的選項永遠要有。
    // 營運業者保底：前 NetworkLimit 個沒有、但其他基本路由有的業者（例如高鐵走法擠掉了臺鐵南下），各補最好的一條
    $pickIdx = [];
    foreach ($scored as $i => $x) {
        if ($i < $cfg['NetworkLimit'] || $x[0] === 0) {
            $pickIdx[] = $i;
        }
    }
    $pickIdx = appRouteCoverPick($scored, null, function ($x) { return $x[2]; }, function ($a, $b) {
        return [$a[0], $a[1]] <=> [$b[0], $b[1]];
    }, $pickIdx);
    // 區間車接力最快路徑保底（使用者規則 2026-11，Search.LocalRelayBestExtra）：只搭區間車的人永遠搭最慢的車，比的是走最短的路——
    // 中長途分解的全程區間車接力候選裡，「里程換算的行駛分鐘＋轉乘步行分鐘」（appRouteLocalMinutes）最小的一條一定展開
    // （估計分鐘依最快的區間快算，會把它排到 NetworkLimit 之外）
    $localBest = in_array((int) $extra, array_map('intval', $cfg['LocalRelayBestExtra'] ?? []), true);
    if ($localBest) {
        $best = null;
        foreach ($scored as $i => $x) {
            if (($x[3] ?? null) !== ['TRA.LocalRelay']) {
                continue;
            }
            $v = appRouteLocalMinutes($m, $x[2]);
            if ($v !== null && ($best === null || $v < $best[1])) {
                $best = [$i, $v];
            }
        }
        if ($best !== null && !in_array($best[0], $pickIdx, true)) {
            $pickIdx[] = $best[0];
        }
    }
    $pick = [];
    foreach ($pickIdx as $i) {
        $pick[] = $scored[$i];
    }
    foreach ($noEst as $legs) {
        if (appRouteTransfers($legs) === 0) {
            $pick[] = [0, null, $legs];
        }
    }
    $supCount = [];   // 補充資料的 MaxRoutes：同一個名稱（含後綴）在這次查詢最多幾條（$pick 依估計由好到壞，先到先留）
    foreach ($pick as $x) {
        // 基本路由本身＋補充資料（transfer_route_supplements.json，人工經驗：區間車接力、轉對號、快慢車換車…）每條符合的多一條
        $baseCode = appRouteFormat(['Legs' => $x[2]]);
        $variants = isset($x[3]) ? appApplySupplements($m, $x[2], $extra, $x[3] === ['*'] ? null : $x[3])
                                 : array_merge([['Name' => null, 'legs' => $x[2]]], appApplySupplements($m, $x[2], $extra));
        foreach ($variants as $variant) {
            $legs = $variant['legs'];
            // 生活圈幹線規則：補充資料會在中途站切開（區間車到大站換對號、交會站換車），切開的轉乘點也要符合
            if (!appRouteRegionOk($from, $to, $legs)) {
                continue;
            }
            // 路由層排除：extra 含 1 時不搭臺鐵快車
            $bad = false;
            foreach ($legs as $l) {
                if ($l['Type'] === 'ride' && !appClassAllowed($extra, $l['System'], $l['Class'] ?? APP_CLASS_LOCAL) && $l['Class'] !== null) {
                    $bad = true;
                }
            }
            if ($bad || (!empty($opt['via']) && !appRouteVia($m, $legs, $opt['via']))) {
                continue;
            }
            // 補充資料只在同一串車站上分切（沿途車站不變），基本路由已過排除規則，這裡不必再檢查
            $est = appRouteEstimate($m, $legs);
            if ($est === null) {
                continue;
            }
            $tc = appRouteTransfers($legs);
            if (isset($opt['max_transfers']) && $tc > $opt['max_transfers']) {
                continue;
            }
            $code = appRouteFormat(['Legs' => $legs]);
            if (isset($out[$code])) {
                continue;
            }
            if (!empty($variant['Max'])) {
                if (($supCount[$variant['Name']] ?? 0) >= $variant['Max']) {
                    continue;
                }
                $supCount[$variant['Name']] = ($supCount[$variant['Name']] ?? 0) + 1;
            }
            $railAccess = false;
            foreach ($legs as &$l) {
                $railAccess = $railAccess || !empty($l['_railAccess']);
                unset($l['_part'], $l['_relayOnly'], $l['_railAccess']);   // 中長途分解的段落標記（只給補充資料判斷用）
            }
            unset($l);
            $dist = appRouteDistance($m, $legs);
            $out[$code] = ['route' => $code, 'legs' => $legs, 'TransferCount' => $tc, 'EstimatedMinutes' => $est, 'Index' => appRouteIndex($m, $legs, true),
                           'DistanceKm' => $dist[0] ?? null, 'DistanceSource' => $dist[1] ?? null,
                           'Supplement' => $variant['Name'], 'BaseRoute' => $baseCode, 'Rescued' => isset($x[3]), 'RailAccess' => $railAccess];
        }
    }
    $out = array_values($out);
    // 排序（使用者規則 2026-11）：綜合指數（appRouteIndex：行車分鐘依車種等級＋轉乘步行＋轉乘候車，見 indexroute.php）由小到大，
    // 不先比轉乘次數——轉乘要多走路、多等車，已經算在指數裡；算不出指數的排最後 → 轉乘次數 → 里程 → 估計分鐘。
    // 轉乘最少的走法另外保留（appRouteKeepFewest），路由不排除繞遠的走法，真的比較快的由 journeys 依時刻挑出
    usort($out, function ($a, $b) {
        return [$a['Index'] ?? INF, $a['TransferCount'], $a['DistanceKm'] ?? INF, $a['EstimatedMinutes']]
           <=> [$b['Index'] ?? INF, $b['TransferCount'], $b['DistanceKm'] ?? INF, $b['EstimatedMinutes']];
    });
    $minKm = null;
    foreach ($out as $r) {
        if ($r['DistanceKm'] !== null && ($minKm === null || $r['DistanceKm'] < $minKm)) {
            $minKm = $r['DistanceKm'];
        }
    }
    foreach ($out as &$r) {
        $r['DistanceRatio'] = $r['DistanceKm'] !== null && $minKm ? round($r['DistanceKm'] / $minKm, 2) : null;   // 跟最短里程的路由相比
    }
    unset($r);
    $limit = $opt['limit'] ?? $cfg['DefaultLimit'];
    // 區間車接力最快路徑保底：全程區間車的路由（appRouteCoverKeys 的 main:TRA.local）裡 appRouteLocalMinutes 最小的一條
    // （同分取指數小的），取前 limit 條之後沒有它就補進去，讓串接時刻表時一定有這條
    $shortLocal = null;
    if ($localBest) {
        $bestV = null;
        foreach ($out as $i => $r) {
            if (!in_array('main:TRA.' . APP_CLASS_LOCAL, appRouteCoverKeys($r['legs']), true) || ($v = appRouteLocalMinutes($m, $r['legs'])) === null) {
                continue;
            }
            if ($shortLocal === null || [$v, $r['Index'] ?? INF] < [$bestV, $out[$shortLocal]['Index'] ?? INF]) {
                $shortLocal = $i;
                $bestV = $v;
            }
        }
    }
    // 取前 limit 條時做營運業者保底（appRouteCoverPick）：每個業者、主幹（臺鐵對號／非對號、高鐵）至少一條，擠掉排在最後的
    $legsOf = function ($r) { return $r['legs']; };
    $better = function ($a, $b) {
        return [$a['TransferCount'], $a['EstimatedMinutes']] <=> [$b['TransferCount'], $b['EstimatedMinutes']];
    };
    if (empty($opt['variants'])) {
        $out = appRouteKeepFewest($out, $limit);
        $sel = [];
        $idx = appRouteCoverPick($out, $limit, $legsOf, $better);
        if ($shortLocal !== null && !in_array($shortLocal, $idx, true)) {
            $idx[] = $shortLocal;
        }
        foreach ($idx as $i) {
            $sel[] = $out[$i];
        }
        return $sel;
    }
    // journeys 用：取前 limit 條基本路由（同樣做業者保底），它們的補充路由一律帶上（補充路由轉乘段數多，照排序會被擠出去）
    // 靠生活圈大站轉乘救回來的基本路由（Rescued：有轉乘、臺鐵段沒有直達車）本身不在 $out：用它最好的一條補充路由代表，跟其他基本路由一起取前 limit 條
    $stand = [];
    foreach ($out as $i => $r) {
        if (!empty($r['Rescued']) && (!isset($stand[$r['BaseRoute']]) || $better($r, $out[$stand[$r['BaseRoute']]]) < 0)) {
            $stand[$r['BaseRoute']] = $i;
        }
    }
    $standIdx = array_flip($stand);
    $baseList = [];
    $bases = [];
    foreach ($out as $i => $r) {
        if (!empty($r['RailAccess'])) {
            // 中長途的臺鐵接駁（app/trunk.php 的 AccessRail）：不佔前 limit 條的名額，一律帶上（不擠掉原本選得到的路由）
            $bases[$r['BaseRoute']] = true;
            continue;
        }
        if ($r['Supplement'] === null || isset($standIdx[$i])) {
            $baseList[] = $r;
        }
    }
    $baseList = appRouteKeepFewest($baseList, $limit);
    $present = [];
    foreach ($baseList as $r) {
        $present[$r['BaseRoute']] = true;
    }
    foreach (appRouteCoverPick($baseList, $limit, $legsOf, $better) as $i) {
        $bases[$baseList[$i]['BaseRoute']] = true;
    }
    if ($shortLocal !== null) {
        $bases[$out[$shortLocal]['BaseRoute']] = true;   // 區間車接力最快路徑保底（它的基本路由與補充路由一起帶上）
    }
    // 本身串不出班次的直達路由（不在 $out）：它的補充路由一律帶上，跟「直達一律保留」一致
    foreach ($out as $r) {
        if (!isset($present[$r['BaseRoute']])) {
            $bases[$r['BaseRoute']] = true;
        }
    }
    $sel = array_values(array_filter($out, function ($r) use ($bases) { return isset($bases[$r['BaseRoute']]); }));
    return appRouteSupplementDedupe($sel, $shortLocal !== null ? [$out[$shortLocal]['route'] => true] : []);
}

/**
 * 補充路由去重（使用者規則 2026-11）：同一條補充資料把同一段臺鐵改寫成同一個樣子的（例如永樂→板橋的臺鐵段改成「區間車到蘇澳新、對號到板橋」），
 * 只對綜合指數最好的那條基本路由套用；其他基本路由（同一段臺鐵、後面接不同捷運）不再各帶一條。
 * 改寫的那一段＝基本路由與補充路由頭尾相同的段落以外的部分（appRouteRewriteKey），搭乘段全是臺鐵才去重：
 * 高鐵換快慢車（台中）這類改寫的是最後一段高鐵，前面接駁不同（輕軌轉捷運、轉臺鐵）趕得上的班次就不同，各自保留。
 * 不去重：基本路由不在清單上的（大站轉乘救回來的、本身沒有直達車的）、$keep 指定的路由（全程區間車最快路徑保底）
 */
function appRouteSupplementDedupe(array $sel, array $keep)
{
    $base = [];
    foreach ($sel as $r) {
        if ($r['Supplement'] === null) {
            $base[$r['route']] = $r;
        }
    }
    $best = [];   // 改寫鍵 => [索引, 排名]
    $drop = [];
    foreach ($sel as $i => $r) {
        $b = $base[$r['BaseRoute']] ?? null;
        if ($r['Supplement'] === null || $b === null || isset($keep[$r['route']])) {
            continue;
        }
        $key = appRouteRewriteKey($b['legs'], $r['legs']);
        if ($key === null) {
            continue;   // 改寫的段落不全是臺鐵
        }
        $key = $r['Supplement'] . '|' . $key;
        $rank = [$b['Index'] ?? INF, $b['TransferCount'], $i];
        if (!isset($best[$key])) {
            $best[$key] = [$i, $rank];
        } elseif ($rank < $best[$key][1]) {
            $drop[$best[$key][0]] = true;
            $best[$key] = [$i, $rank];
        } else {
            $drop[$i] = true;
        }
    }
    return array_values(array_diff_key($sel, $drop));
}

/** 補充路由改寫了基本路由的哪一段：去掉兩者頭尾相同的段落，回傳「原本的段落 > 改寫後的段落」；改寫的搭乘段不全是臺鐵時回 null */
function appRouteRewriteKey(array $baseLegs, array $legs)
{
    $k = function ($l) {
        return $l['Type'] . ':' . $l['From'] . '>' . $l['To'] . ':' . ($l['LineUID'] ?? '') . ':' . ($l['Class'] ?? '');
    };
    $a = array_map($k, $baseLegs);
    $b = array_map($k, $legs);
    $p = 0;
    while ($p < count($a) && $p < count($b) && $a[$p] === $b[$p]) {
        $p++;
    }
    $q = 0;
    while ($q < count($a) - $p && $q < count($b) - $p && $a[count($a) - 1 - $q] === $b[count($b) - 1 - $q]) {
        $q++;
    }
    foreach ([array_slice($baseLegs, $p, count($a) - $p - $q), array_slice($legs, $p, count($b) - $p - $q)] as $part) {
        foreach ($part as $l) {
            if ($l['Type'] === 'ride' && ($l['System'] ?? strtok($l['LineUID'], '-')) !== 'TRA') {
                return null;
            }
        }
    }
    return implode(',', array_slice($a, $p, count($a) - $p - $q)) . ' > ' . implode(',', array_slice($b, $p, count($b) - $p - $q));
}
