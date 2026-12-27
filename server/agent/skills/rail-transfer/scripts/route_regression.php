<?php
/**
 * 路由回歸測試：agent/skills/rail-transfer/tests/route_cases.json 的案例，檢查路由演算法、找路規則改動後還找得到最佳的走法。
 * 檔案裡不存班次時刻（使用者規則 2026-12：存時刻的話時刻表一改就失敗），判斷分兩種：
 *
 * 一、每次都檢查（用目前的時刻表當場算，時刻表改了也成立）
 *   - 最佳值（RAPTOR 對照）：同一份時刻表、同一個排除條件（extra），RAPTOR 直接在班次上搜尋（不經過路由）算出
 *     出發時刻模式（depart、first）時段內出發的最早到達、抵達時刻模式（arrive、last）時段內抵達的最晚出發，以及最少轉乘次數。
 *     journeys（與 /txapi/app_trip/journeys 同一個計算 appJourneysCompute）的代表方案（appJourneyRepCmp：出發時刻模式最早到達、
 *     抵達時刻模式最晚出發）與最少轉乘比它差算失敗
 *     （路由不見、串接或篩選掉了）；比它好只提示（RAPTOR 的模型差異）。
 *     案例不用特例站碼（例如臺北-環島 TRA-1001，資料上的別名站），起訖用一般車站
 *   - 結構：routes（appCoreRoutes，取前 50 條）的 routes_include 都要在、routes_exclude 不能出現在路由代碼；
 *     routes_via、journeys_via（每一項「站|站|…」）：路由清單、journeys 方案至少一條的路由代碼途中（頭尾以外）經過其中一站，
 *     用來確認繞島兩邊（例如南迴大武往臺北：經臺東、經高雄）的路由都有列出
 *   - 臺鐵、高鐵不分線：系統直達段只要時刻表有班車同時停兩站就算找到（路由代碼「站.TRA.站」「站.THSR.站」），走哪一條線不是判斷依據。
 *     系統直達段的 Paths（寫成「站.路線.站.路線.站」）只是參考資料：paths_include 檢查的是它頭尾兩站的系統直達段在不在
 *     （不在算失敗），那條路線串本身沒列出只提示；routes_exclude 的字串只出現在 Paths 時也只提示
 *   - 車站附近的站牌範圍（transfer_settings.json 的 BusStops）：寫的車站、轉乘群組都要存在，查得到設定的公尺數（--case 時不檢查）
 *   - 查詢條件：每個方案都要遵守 extra（不搭高鐵就沒有高鐵、不搭對號就沒有臺鐵對號車）、max_transfers、via（途中停靠站有那一站）、
 *     抵達時刻模式不晚於時段迄。案例有 via 或 max_transfers 時不和 RAPTOR 比最佳值（RAPTOR 找的是不限條件的最佳）
 *
 * 二、改程式前後比對（同一份時刻表）：改之前 --save 存快照，改之後 --compare 比對 Fastest、ShortestTime、FewestTransfers 三個標籤，
 *   與代表方案（rep），變差（較晚到／較早出發、行車較久、轉乘較多、方案不見）算失敗，變好或只是路由不同只提示；也比總耗時。
 *   快照記資料版本，版本不同（時刻表更新過）不比對，重新存一份。快照是暫存檔，不進版控。
 *
 *   php agent/skills/rail-transfer/scripts/route_regression.php                  全部執行（有失敗時結束代碼 1）
 *   php agent/skills/rail-transfer/scripts/route_regression.php --case=ID        只跑一條
 *   php agent/skills/rail-transfer/scripts/route_regression.php --save=FILE      同時存快照（改程式之前）
 *   php agent/skills/rail-transfer/scripts/route_regression.php --compare=FILE   同時和快照比對（改程式之後）
 */

$_SERVER['REQUEST_URI'] = '/';
$root = dirname(__DIR__, 4);
chdir($root);
foreach (['config.php', 'http.php', 'sqlite.php', 'tdx.php', 'proxy.php', 'ratelimit.php', 'railcache.php', 'txapi/txapi.php'] as $l) {
    require $root . '/libs/' . $l;
}

$opt = getopt('', ['case:', 'save:', 'compare:']);
$only = $opt['case'] ?? null;
$saveFile = $opt['save'] ?? null;
$cmpFile = $opt['compare'] ?? null;
$file = dirname(__DIR__) . '/tests/route_cases.json';
$doc = json_decode((string) file_get_contents($file), true);
if (!is_array($doc) || empty($doc['cases'])) {
    fwrite(STDERR, "讀不到 $file\n");
    exit(2);
}

appDb();
$m = appModel();
$ver = appDataUpdatedAt();
$base = null;
if ($cmpFile !== null) {
    $base = json_decode((string) @file_get_contents($cmpFile), true);
    if (!is_array($base) || !isset($base['cases'])) {
        fwrite(STDERR, "讀不到快照 $cmpFile\n");
        exit(2);
    }
    if (($base['DataUpdatedAt'] ?? null) !== $ver) {
        fwrite(STDERR, "快照的資料版本 " . ($base['DataUpdatedAt'] ?? '-') . "，目前 {$ver}：時刻表更新過，改程式前重新 --save 一份再比對\n");
        exit(2);
    }
}

$hm = function ($s) { return (int) substr($s, 0, 2) * 60 + (int) substr($s, 3, 2); };
$pick = function (array $j) {
    return ['dep' => $j['DepartureTime'], 'arr' => $j['ArrivalTime'], 'depMin' => $j['DepartureMinute'], 'arrMin' => $j['ArrivalMinute'],
            'transfers' => $j['TransferCount'], 'minutes' => $j['TravelMinutes'], 'route' => $j['route']];
};
// RAPTOR 對照：同一份時刻表、同一個排除條件，時段內的最佳值（出發時刻模式：最早到達分鐘；抵達時刻模式：最晚出發分鐘）與最少轉乘。
// 找到的方案出發（抵達）不在時段內的那一輪不算（列在 skip，只影響「比 RAPTOR 好」的提示，不會造成誤判失敗）
$oracle = function ($from, $to, $week, $back, $start, $end, $extra) {
    $d = &appRouterData($week);
    transferLowerBounds($d, $to);
    transferLowerBounds($d, $from, true);
    $saved = $d['tripBan'] ?? null;
    $d['tripBan'] = appRaptorBan($d, $week, $extra) ?: null;
    $best = null;
    $fewest = null;
    $skip = [];
    try {
        if (!$back) {
            foreach (transferRaptor($d, $from, $to, $start * 60) as $r) {
                if (intdiv($r['_dep'], 60) > $end) {
                    $skip[] = $r['RideCount'];
                    continue;
                }
                $best = min($best ?? PHP_INT_MAX, intdiv($r['_arr'], 60));
                $fewest = min($fewest ?? PHP_INT_MAX, $r['RideCount'] - 1);
            }
        } else {
            $deadline = $end * 60 + 59;
            for ($k = 1; $k <= TRANSFER_MAX_TRIPS; $k++) {
                $x = transferLatestDeparture($d, $from, $to, $deadline, $k, max(0, $start * 60 - 6 * 3600));
                if ($x === null) {
                    continue;
                }
                $arr = null;
                foreach (transferRaptor($d, $from, $to, $x, $k, [], $labels, null) as $r) {
                    $arr = min($arr ?? PHP_INT_MAX, $r['_arr']);
                }
                if ($arr === null || intdiv($arr, 60) < $start) {
                    $skip[] = $k;
                    continue;
                }
                $best = max($best ?? PHP_INT_MIN, intdiv($x, 60));
                $fewest = min($fewest ?? PHP_INT_MAX, $k - 1);
            }
        }
    } finally {
        $d['tripBan'] = $saved;
        unset($d);
    }
    return [$best, $fewest, $skip];
};
$snap = [];
$secAll = 0.0;

$pass = 0;
$fail = 0;
$t0 = microtime(true);
// 車站附近的站牌範圍：寫錯的代碼不會報錯，只會悄悄照預設，所以在這裡檢查
if ($only === null) {
    $errs = [];
    $want = [];
    foreach (transferSettings('BusStops.Stations') as $x) {
        $uids = isset($x['TransferGroupID']) ? array_column($m['groups'][$x['TransferGroupID']]['Stations'] ?? [], 'StationUID') : ($x['StationUIDs'] ?? []);
        if (!$uids || array_filter($uids, function ($u) { return !appDb()->row('SELECT 1 FROM station WHERE uid = ?', [$u]); })) {
            $errs[] = "{$x['Name']}：沒有這個車站或轉乘群組";
        }
        foreach ($uids as $u) {
            $want[$u] = max($want[$u] ?? 0, $x['Meters']);
        }
    }
    foreach ($want as $u => $meters) {
        if ($meters <= 0 || appStationBusMeters($u, 1) !== $meters) {
            $errs[] = "{$u}：應該是 {$meters} 公尺";
        }
    }
    if (appStationBusMeters('沒有這一站', 1) !== 1) {
        $errs[] = '沒列的車站要照預設';
    }
    $errs ? $fail++ : $pass++;
    printf("%s %-36s %s\n", $errs ? '✗' : '✓', 'bus-stop-range', '車站附近的站牌範圍（BusStops）');
    foreach ($errs as $x) {
        echo "    - $x\n";
    }
}
foreach ($doc['cases'] as $c) {
    if ($only !== null && $c['id'] !== $only) {
        continue;
    }
    $mode = $c['mode'] ?? 'depart';
    if ($mode === 'first' || $mode === 'last') {
        list($start, $end) = [APP_SERVICE_DAY_START, APP_SERVICE_DAY_END];
    } elseif ($mode === 'arrive') {
        $end = $hm($c['arrive']);
        $start = max(0, $end - (int) $doc['ArriveWindowMinutes']);   // 抵達時段長度寫在案例檔（ArriveWindowMinutes）
    } else {
        list($start, $end) = [$hm($c['start']), $hm($c['end'])];
    }
    $back = $mode === 'arrive' || $mode === 'last';
    $extra = (int) ($c['extra'] ?? 0);
    $maxT = isset($c['max_transfers']) ? (int) $c['max_transfers'] : null;
    $via = $c['via'] ?? null;
    $q = ['from' => $c['from'], 'to' => $c['to'], 'extra' => $extra, 'week' => (int) $c['week'], 'date' => null, 'mode' => $mode,
          'start' => $start, 'end' => $end, 'sort' => $back ? 'late' : 'arrival', 'limit' => 50, 'stops' => $via !== null,
          'opt' => ['extra' => $extra, 'max_transfers' => $maxT, 'via' => $via, 'limit' => APP_JOURNEY_ROUTES, 'variants' => true]];
    $tc = microtime(true);
    list($data) = appJourneysCompute($q);
    $sec = microtime(true) - $tc;
    $secAll += $sec;
    $got = ['fastest' => null, 'shortest' => null, 'fewest' => null];
    // 代表方案用 picks（Tags 並列最佳的也標，不一定是代表方案）
    $picks = (array) $data['picks'];
    foreach (['Fastest' => 'fastest', 'ShortestTime' => 'shortest', 'FewestTransfers' => 'fewest'] as $tag => $k) {
        if (isset($picks[$tag])) {
            $got[$k] = $pick($data['journeys'][$picks[$tag]]);
        }
    }
    // 代表方案（appJourneyRepCmp）：出發時刻模式最早到達、抵達時刻模式最晚出發（Fastest 標籤一律是最早到達）
    $got['rep'] = null;
    if ($data['journeys']) {
        $tmp = $data['journeys'];
        usort($tmp, appJourneyRepCmp($back, false));
        $got['rep'] = $pick($tmp[0]);
    }
    $rlist = appCoreRoutes($m, $c['from'], $c['to'], ['extra' => $extra, 'max_transfers' => $maxT, 'via' => $via, 'limit' => 50]);
    $routes = array_column($rlist, 'route');
    // 系統直達段經過的路線串（Paths）寫成「站.路線.站.路線.站」：參考資料，只用來提示
    $pathText = [];
    foreach ($rlist as $r) {
        foreach ($r['legs'] as $l) {
            foreach ($l['Paths'] ?? (isset($l['Path']) ? [$l['Path']] : []) as $p) {
                $x = [$p[0]['From']];
                foreach ($p as $pl) {
                    $x[] = $pl['LineUID'];
                    $x[] = $pl['To'];
                }
                $pathText[] = $r['route'] . ' | ' . implode('.', $x);
            }
        }
    }
    $inAny = function (array $list, $x) {
        foreach ($list as $t) {
            if (strpos($t, $x) !== false) {
                return $t;
            }
        }
        return null;
    };

    $errs = [];
    $notes = [];
    // 查詢條件一定要遵守（與時刻表無關）：排除的車種不出現、轉乘不超過上限、每個方案經過 via、抵達時刻模式不晚於時段迄
    foreach ($data['journeys'] as $j) {
        $rides = array_filter($j['Legs'], function ($l) { return ($l['Type'] ?? '') === 'ride'; });
        foreach ($rides as $l) {
            if (($extra & 2) && $l['System'] === 'THSR') {
                $errs[] = "extra={$extra} 不搭高鐵，方案卻有高鐵：{$j['RouteText']}";
                break;
            }
            if (($extra & 1) && $l['System'] === 'TRA' && ($l['Class'] ?? '') === 'express') {
                $errs[] = "extra={$extra} 不搭臺鐵對號車，方案卻有：{$j['RouteText']}";
                break;
            }
        }
        if ($maxT !== null && $j['TransferCount'] > $maxT) {
            $errs[] = "max_transfers={$maxT}，方案轉乘 {$j['TransferCount']} 次：{$j['RouteText']}";
        }
        if ($via !== null) {
            $hit = false;
            foreach ($rides as $l) {
                foreach ($l['StopTimes'] ?? [] as $st) {
                    $hit = $hit || ($st['StationUID'] ?? null) === $via;
                }
            }
            if (!$hit) {
                $errs[] = "via={$via}，方案沒經過：{$j['RouteText']}";
            }
        }
        if ($mode === 'arrive' && $j['ArrivalMinute'] > $end) {
            $errs[] = '抵達時刻模式，方案 ' . appHM($j['ArrivalMinute']) . ' 才到，晚於 ' . appHM($end) . "：{$j['RouteText']}";
        }
    }
    // 路由代碼途中（頭尾以外）經過的站
    $viaHit = function (array $codes, $entry) {
        $want = explode('|', $entry);
        foreach ($codes as $code) {
            $tok = explode('.', $code);
            if (array_intersect(array_slice($tok, 1, -1), $want)) {
                return true;
            }
        }
        return false;
    };
    foreach ($c['routes_via'] ?? [] as $x) {
        if (!$viaHit($routes, $x)) {
            $errs[] = "路由清單沒有經過 $x 的路由";
        }
    }
    foreach ($c['journeys_via'] ?? [] as $x) {
        if (!$viaHit(array_column($data['journeys'], 'route'), $x)) {
            $errs[] = "journeys 沒有經過 $x 的方案";
        }
    }
    foreach ($c['routes_include'] ?? [] as $r) {
        if (!in_array($r, $routes, true)) {
            $errs[] = "路由少了 $r";
        }
    }
    foreach ($c['paths_include'] ?? [] as $x) {
        // 路線串頭尾兩站的系統直達段（站.系統.站）要在路由裡；路線串本身只是參考
        $tok = explode('.', $x);
        $seg = $tok[0] . '.' . explode('-', $tok[0])[0] . '.' . end($tok);
        if ($inAny($routes, $seg) === null) {
            $errs[] = "路由少了系統直達段 {$seg}（參考路線串 {$x}）";
        } elseif ($inAny($pathText, $x) === null) {
            $notes[] = "參考：Paths 沒有路線串 {$x}（{$seg} 在，臺鐵、高鐵不分線，不算失敗）";
        }
    }
    foreach ($c['routes_exclude'] ?? [] as $x) {
        foreach ($routes as $t) {
            if (strpos($t, $x) !== false) {
                $errs[] = "路由不該含有「{$x}」：$t";
            }
        }
        foreach ($pathText as $t) {
            if (strpos($t, $x) !== false) {
                $notes[] = "參考：Paths 含有「{$x}」：$t";
            }
        }
    }
    // 一、最佳值：和 RAPTOR 在同一份時刻表算出的比
    // RAPTOR 套不上 via、max_transfers（找的是不限條件的最佳）：有這兩個條件時不比，只做上面的硬性檢查
    if ($via !== null || $maxT !== null) {
        $notes[] = '有 via 或 max_transfers：不和 RAPTOR 比最佳值';
    } else {
        list($oBest, $oFewest, $oSkip) = $oracle($c['from'], $c['to'], (int) $c['week'], $back, $start, $end, $extra);
        $fa = $got['rep'];
        $pBest = $fa === null ? null : ($back ? $fa['depMin'] : $fa['arrMin']);
        $what = $back ? '最晚出發' : '最早到達';
        if ($oBest !== null && $pBest === null) {
            $errs[] = "沒有方案，RAPTOR 有（{$what} " . appHM($oBest) . '）';
        } elseif ($oBest !== null && ($back ? $pBest < $oBest : $pBest > $oBest)) {
            $errs[] = "{$what} " . appHM($pBest) . '，RAPTOR 是 ' . appHM($oBest) . "（結果的路由 {$fa['route']}）";
        } elseif ($pBest !== null && $pBest !== $oBest) {
            $notes[] = "{$what} " . appHM($pBest) . ' 比 RAPTOR（' . ($oBest === null ? '找不到' : appHM($oBest)) . '）好' . ($oSkip ? '（RAPTOR 有幾輪在時段外）' : '');
        }
        $pFewest = $data['journeys'] ? min(array_column($data['journeys'], 'TransferCount')) : null;
        if ($oFewest !== null && $pFewest !== null && $pFewest > $oFewest) {
            $errs[] = "最少轉乘 {$pFewest} 次，RAPTOR 是 {$oFewest} 次";
        } elseif ($pFewest !== null && $oFewest !== null && $pFewest < $oFewest) {
            $notes[] = "最少轉乘 {$pFewest} 次比 RAPTOR（{$oFewest} 次）少";
        }
    }
    // 二、和改程式前的快照比（同一份時刻表）
    $snap[$c['id']] = $got + ['seconds' => round($sec, 3)];
    if ($base !== null && isset($base['cases'][$c['id']])) {
        $b0 = $base['cases'][$c['id']];
        // 各標籤的比較鍵（越小越好）
        $key = [
            'rep' => function ($x) use ($back) { return [$back ? -$x['depMin'] : $x['arrMin'], $x['transfers']]; },
            'fastest' => function ($x) { return [$x['arrMin'], $x['transfers']]; },
            'shortest' => function ($x) { return [$x['minutes'], $x['transfers']]; },
            'fewest' => function ($x) { return [$x['transfers'], $x['arrMin']]; },
        ];
        $show = function ($x) { return $x === null ? '（沒有）' : "{$x['dep']}→{$x['arr']} 轉乘 {$x['transfers']} 行車 {$x['minutes']} 分 {$x['route']}"; };
        foreach ($key as $k => $fk) {
            $e = $b0[$k] ?? null;
            $g = $got[$k];
            if ($e === null && $g === null) {
                continue;
            }
            $cmp = $e === null ? -1 : ($g === null ? 1 : $fk($g) <=> $fk($e));
            if ($cmp > 0) {
                $errs[] = "{$k} 比改之前差：" . $show($e) . ' → ' . $show($g);
            } elseif ($cmp < 0) {
                $notes[] = "{$k} 比改之前好：" . $show($e) . ' → ' . $show($g);
            } elseif ($e['route'] !== $g['route'] || $e['dep'] !== $g['dep']) {
                $notes[] = "{$k} 一樣好、方案不同：" . $show($e) . ' → ' . $show($g);
            }
        }
    }
    if ($errs) {
        $fail++;
        printf("✗ %-36s %s\n", $c['id'], $c['name']);
        foreach ($errs as $x) {
            echo "    - $x\n";
        }
    } else {
        $pass++;
        printf("✓ %-36s %s\n", $c['id'], $c['name']);
    }
    foreach ($notes as $x) {
        echo "    · $x\n";
    }
}
printf("\n%d 通過、%d 失敗（journeys 計算 %.1f 秒，全部 %.1f 秒）\n", $pass, $fail, $secAll, microtime(true) - $t0);
if ($base !== null) {
    $bs = 0.0;
    foreach ($snap as $id => $x) {
        $bs += $base['cases'][$id]['seconds'] ?? 0;
    }
    printf("耗時比較（journeys 計算，同一批案例）：改之前 %.1f 秒，現在 %.1f 秒\n", $bs, $secAll);
}
if ($saveFile !== null) {
    file_put_contents($saveFile, json_encode(['DataUpdatedAt' => $ver, 'SavedAt' => date('Y-m-d H:i:s'), 'cases' => $snap],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    echo "已存快照：$saveFile\n";
}
exit($fail ? 1 : 0);
