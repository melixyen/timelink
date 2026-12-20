<?php
/**
 * 公車票價模組（DEV_SPEC_BUS_INITIAL 第 8.2 節）：只存全票（TicketType 1、FareClass 1）。
 *
 * 三層的關聯：
 *   設定檔 bus/data/bus_fare.json（版控，人維護）：每個範圍的資料來源（tdx／config）、預設模組、依 RouteUID 列出的例外路線
 *   建檔：依設定產生「路線 → 模組」對照（fare_route），依模組呼叫格式化函式寫進該模組的資料表
 *   查詢：讀 fare_route 取得模組與參數 → 呼叫同一個模組的還原函式（價格計算在階段四的查詢 API）
 *
 * 模組名稱 → 格式化、還原函式的對照是架構面的對照，寫成常數 BUS_FARE_MODULES。
 * 每個模組的格式化都要能完整還原原始資料：抽取時逐筆格式化再還原比對，不符的記品質旗標（busFareRoundTrip）。
 *
 * 資料表（列的欄位順序同 busdb.php 的 BUS_DB_TABLES）：
 *   fare_route   scope, route_uid, subroute_uid, operator_id, module, params, ref
 *                範圍預設：route_uid、subroute_uid 都是 null；config 的例外路線：只有 route_uid；tdx：每筆 RouteFare 一列
 *   fare_section subroute_uid, operator_id, direction, kind, section_seq, origin_stop_id, dest_stop_id, origin_seq, dest_seq, stop_name
 *                tdx 的緩衝區（kind=buffer，原樣的 StopID 加上對到的站序）；config 的分段點（point）、緩衝區（buffer）依站名對到站序
 *   fare_matrix  subroute_uid, operator_id, direction, seq_ops, fare_name, origin_seq, cp
 *                站序矩陣（od、stage）：每個起站一列；cp 是「價格改變的位置」[迄站序, 價格, …, 最後迄站序]，缺的迄站價格是 null；
 *                seq_ops 是起站、迄站所屬業者的站序（共同經營時各家用不同 StopID）：同一家為 "op"，不同為 "opA>opB"
 *   fare_raw     subroute_uid, operator_id, direction, origin_stop_id, dest_stop_id, fare_name, price
 *                od_raw 的全部起迄，以及 od、stage 對不到站序的例外
 * 價格：一個價格存整數；同一組起迄有兩筆以上不同的全票，排序後以 / 連接成字串（例如 "30/35"；相同的價格只算一次）。-1（不提供售票）、0 照原值。
 */

const BUS_FARE_CONFIG = __DIR__ . '/data/bus_fare.json';

// 模組 → 函式（format：原始資料 → 資料表的列；decode：資料表的列 → 原始資料的比對形式，用來驗證可完整還原）
const BUS_FARE_MODULES = [
    'section' => ['title' => '段次',       'format' => 'busFareFormatSection', 'decode' => 'busFareDecodeSection'],
    'od'      => ['title' => '起迄',       'format' => 'busFareFormatMatrix',  'decode' => 'busFareDecodeMatrix'],
    'stage'   => ['title' => '計費站區間', 'format' => 'busFareFormatMatrix',  'decode' => 'busFareDecodeMatrix'],
    'od_raw'  => ['title' => '起迄原樣',   'format' => 'busFareFormatRaw',     'decode' => 'busFareDecodeRaw'],
    'fixed'   => ['title' => '固定票價',   'format' => null,                   'decode' => null],
    'free'    => ['title' => '免費',       'format' => null,                   'decode' => null],
    'none'    => ['title' => '無票價資料', 'format' => null,                   'decode' => null],
    // 官方資料有不是整數的價格，或轉換後還原比對不符：不採用（查詢回 null 與 fare_unverified），不推算
    'unverified' => ['title' => '票價資料未通過驗證', 'format' => null,             'decode' => null],
];

/** 票價設定（bus_fare.json）；讀不到或格式不對丟例外 */
function busFareConfig()
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = json_decode((string) @file_get_contents(BUS_FARE_CONFIG), true);
        if (!is_array($cfg) || !isset($cfg['scopes'], $cfg['tdx_pricing_type'])) {
            throw new RuntimeException('Invalid fare config: ' . BUS_FARE_CONFIG);
        }
        foreach ($cfg['scopes'] as $code => $s) {
            foreach (array_merge([$s['default'] ?? null], array_values($s['routes'] ?? [])) as $m) {
                if ($m !== null && !isset(BUS_FARE_MODULES[$m['module'] ?? ''])) {
                    throw new RuntimeException('Unknown fare module in ' . $code . ': ' . json_encode($m));
                }
            }
        }
    }
    return $cfg;
}

/**
 * 範圍的票價設定指紋：tdx 計費方式對照（tdx_pricing_type）＋該範圍的設定。記在中間檔的表頭，設定改了就重抽這個範圍
 * （只看會影響抽取的部分：rules 只影響查詢，改了不用重抽）
 */
function busFareConfigStamp($scope)
{
    $cfg = busFareConfig();
    return sha1(json_encode([$cfg['tdx_pricing_type'], $cfg['scopes'][$scope] ?? null], JSON_UNESCAPED_UNICODE));
}

/** 範圍的票價設定；沒有列在設定檔的範圍當作 tdx */
function busFareScope($scope)
{
    return busFareConfig()['scopes'][$scope] ?? ['source' => 'tdx'];
}

/** 範圍要不要抓 RouteFare（資料來源是 tdx 的才抓） */
function busFareNeedsTdx($scope)
{
    return (busFareScope($scope)['source'] ?? 'tdx') === 'tdx';
}

function busFareIsFull(array $f)
{
    return (int) ($f['TicketType'] ?? 0) === 1 && (int) ($f['FareClass'] ?? 0) === 1;
}

/** 價格清單 → 存的值：相同的價格只算一次；一個是整數，多個不同的排序後以 / 連接 */
function busFarePriceValue(array $prices)
{
    $prices = array_values(array_unique(array_map('intval', $prices)));
    sort($prices);
    return count($prices) === 1 ? $prices[0] : implode('/', $prices);
}

// ================================================================
// tdx：一筆 RouteFare → 模組與資料表的列

/**
 * 一筆 RouteFare 格式化。$seqIdx：'SubRouteUID|Direction' => [['op' => OperatorID, 'seq' => [[StopSequence, StopID], …]], …]
 * （StopOfRoute 每筆一個，共同經營有多個；站序由小到大）。
 * 回傳 ['route' => fare_route 的列, 'section' => […], 'matrix' => […], 'raw' => […], 'quality' => [[旗標, 對象, 說明], …], 'canon' => 比對用]
 */
function busFareFormatTdx($scope, array $r, array $seqIdx)
{
    $cfg = busFareScope($scope);
    $type = (int) ($r['FarePricingType'] ?? -1);
    $routeUid = $scope . $r['RouteID'];
    $subUid = $scope . ($r['SubRouteID'] ?? $r['RouteID']);
    $op = (string) ($r['OperatorID'] ?? '');
    $out = ['section' => [], 'matrix' => [], 'raw' => [], 'quality' => []];
    $canon = busFareCanon($r);
    $out['canon'] = $canon;

    if (!in_array($type, $cfg['expect'] ?? [$type], true)) {
        $out['quality'][] = ['fare_pricing_type_changed', $subUid, '計費方式 ' . $type . ' 不在設定的 ' . json_encode($cfg['expect'] ?? []) . '，計費方式可能改變'];
    }
    $prices = array_unique(array_values($canon));
    if (($bad = busFareInvalidPrices($r)) !== []) {
        $module = 'unverified';
        $out['quality'][] = ['fare_price_invalid', $subUid, '價格不是整數：' . implode('、', array_slice($bad, 0, 5))];
    } elseif (!$canon) {
        $module = 'none';
    } elseif (!empty($r['IsFreeBus']) && $prices === ['0']) {
        $module = 'free';
    } else {
        $module = $cfg['pricing_type'][(string) $type] ?? busFareConfig()['tdx_pricing_type'][(string) $type] ?? null;
        if ($module === null) {
            $module = 'none';
            $out['quality'][] = ['fare_pricing_type_unknown', $subUid, '不認得的計費方式 ' . $type];
        }
    }
    $params = null;
    $fn = BUS_FARE_MODULES[$module]['format'];
    if ($fn !== null) {
        $params = $fn($scope, $r, $seqIdx, $out, $module);
    } elseif ($module === 'unverified') {
        $params = ['reason' => 'price_invalid'];
    }
    $out['route'] = [$scope, $routeUid, $subUid, $op, $module, $params === null ? null : json_encode($params, JSON_UNESCAPED_UNICODE), null];
    return $out;
}

/**
 * 比對用的形式：鍵 → 價格字串（多筆排序後以 / 連接）
 *   段次：'S|' + 緩衝區原樣的 JSON
 *   起迄、計費站區間：'方向|起站 StopID|迄站 StopID|票名'
 */
/** 全票價格裡不是整數的值（字串）；都合法回 [] */
function busFareInvalidPrices(array $r)
{
    $bad = [];
    foreach (['SectionFares', 'ODFares', 'StageFares'] as $k) {
        foreach ($r[$k] ?? [] as $o) {
            foreach ($o['Fares'] ?? [] as $f) {
                $p = $f['Price'] ?? null;
                if (busFareIsFull($f) && !is_int($p) && !(is_string($p) && preg_match('/^-?\d+$/', $p))) {
                    $bad[] = json_encode($p);
                }
            }
        }
    }
    return array_values(array_unique($bad));
}

/** 還原比對不符時改成不採用：清掉模組的資料列，fare_route 記 unverified（原因在 params） */
function busFareMarkUnverified(array $f, $reason)
{
    $f['section'] = [];
    $f['matrix'] = [];
    $f['raw'] = [];
    $f['route'][4] = 'unverified';
    $f['route'][5] = json_encode(['reason' => $reason], JSON_UNESCAPED_UNICODE);
    return $f;
}

function busFareCanon(array $r)
{
    $m = [];
    $put = function ($k, $p) use (&$m) {
        $m[$k][] = (int) $p;
    };
    foreach ($r['SectionFares'] ?? [] as $s) {
        $zones = array_map(function ($b) {
            return [$b['SectionSequence'] ?? null, $b['Direction'] ?? null, $b['FareBufferZoneOrigin']['StopID'] ?? null, $b['FareBufferZoneDestination']['StopID'] ?? null];
        }, $s['BufferZones'] ?? []);
        foreach ($s['Fares'] ?? [] as $f) {
            if (busFareIsFull($f)) {
                $put('S|' . json_encode($zones, JSON_UNESCAPED_UNICODE), $f['Price']);
            }
        }
    }
    foreach (['ODFares' => ['OriginStop', 'DestinationStop'], 'StageFares' => ['OriginStage', 'DestinationStage']] as $k => $ab) {
        foreach ($r[$k] ?? [] as $o) {
            foreach ($o['Fares'] ?? [] as $f) {
                if (busFareIsFull($f)) {
                    $put($o['Direction'] . '|' . ($o[$ab[0]]['StopID'] ?? '') . '|' . ($o[$ab[1]]['StopID'] ?? '') . '|' . ($f['FareName'] ?? ''), $f['Price']);
                }
            }
        }
    }
    $out = [];
    foreach ($m as $k => $ps) {
        $out[$k] = (string) busFarePriceValue($ps);
    }
    return $out;
}

// ---------------- 段次

/** 段次：參數是每段價格；緩衝區原樣存，並依同子路線同方向的站序對到 StopSequence（對不到的站序是 null） */
function busFareFormatSection($scope, array $r, array $seqIdx, array &$out)
{
    $subUid = $scope . ($r['SubRouteID'] ?? $r['RouteID']);
    $op = (string) ($r['OperatorID'] ?? '');
    $per = null;
    foreach ($r['SectionFares'] ?? [] as $s) {
        foreach ($s['Fares'] ?? [] as $f) {
            if (busFareIsFull($f)) {
                $per = (int) $f['Price'];
            }
        }
        foreach ($s['BufferZones'] ?? [] as $b) {
            $dir = (int) ($b['Direction'] ?? 0);
            $a = $b['FareBufferZoneOrigin']['StopID'] ?? null;
            $d = $b['FareBufferZoneDestination']['StopID'] ?? null;
            $out['section'][] = [$subUid, $op, $dir, 'buffer', $b['SectionSequence'] ?? null, $a, $d,
                                 busFareSeqOfStop($seqIdx, $subUid, $dir, $a), busFareSeqOfStop($seqIdx, $subUid, $dir, $d), $b['BufferZoneDescription'] ?? null];
        }
    }
    return ['per' => $per];
}

/** StopID 在子路線某方向的站序（任一業者的站序；第一次出現）；找不到回 null */
function busFareSeqOfStop(array $seqIdx, $subUid, $dir, $stopId)
{
    foreach ($seqIdx[$subUid . '|' . $dir] ?? [] as $c) {
        foreach ($c['seq'] as $s) {
            if ($s[1] === $stopId) {
                return $s[0];
            }
        }
    }
    return null;
}

function busFareDecodeSection(array $routeRow, array $sections)
{
    $params = json_decode((string) $routeRow[5], true);
    $zones = [];
    foreach ($sections as $s) {
        $zones[] = [$s[4], $s[2], $s[5], $s[6]];
    }
    return ['S|' . json_encode($zones, JSON_UNESCAPED_UNICODE) => (string) $params['per']];
}

// ---------------- 起迄、計費站區間（站序矩陣）

/**
 * 一組起迄在站序上的位置。起站與迄站可以各自在不同業者的站序（共同經營時各家用不同 StopID，站序號一致）。
 * 計費站用 Sequence（StopID 要相符）；起迄用 StopID（迄站序要大於起站序；同一站出現多次時起站取第一次、迄站取之後第一次）。
 * 回傳 [seq_ops, 起站序, 迄站序] 或 null
 */
function busFareLocate(array $cands, array $a, array $b, $stage)
{
    foreach ($cands as $ca) {
        $others = array_filter($cands, function ($x) use ($ca) { return $x !== $ca; });
        foreach (array_merge([$ca], $others) as $cb) {
            $ij = null;
            if ($stage) {
                $sa = $ca['bySeq'][$a['Sequence'] ?? -1] ?? null;
                $sb = $cb['bySeq'][$b['Sequence'] ?? -1] ?? null;
                if ($sa !== null && $sb !== null && $sa === ($a['StopID'] ?? null) && $sb === ($b['StopID'] ?? null)) {
                    $ij = [(int) $a['Sequence'], (int) $b['Sequence']];
                }
            } else {
                foreach ($ca['byId'][$a['StopID'] ?? ''] ?? [] as $i) {
                    foreach ($cb['byId'][$b['StopID'] ?? ''] ?? [] as $j) {
                        if ($j > $i) {
                            $ij = [$i, $j];
                            break 2;
                        }
                    }
                }
            }
            if ($ij) {
                return [$ca['op'] === $cb['op'] ? $ca['op'] : $ca['op'] . '>' . $cb['op'], $ij[0], $ij[1]];
            }
        }
    }
    return null;
}

/** 站序候選：業者自己的放第一個，並建 StopSequence → StopID、StopID → [StopSequence…] 的索引 */
function busFareCands(array $seqIdx, $subUid, $dir, $op)
{
    $list = $seqIdx[$subUid . '|' . $dir] ?? [];
    usort($list, function ($x, $y) use ($op) {
        return ($x['op'] === $op ? 0 : 1) - ($y['op'] === $op ? 0 : 1);
    });
    foreach ($list as &$c) {
        $c['bySeq'] = [];
        $c['byId'] = [];
        foreach ($c['seq'] as $s) {
            $c['bySeq'][$s[0]] = $c['bySeq'][$s[0]] ?? $s[1];
            $c['byId'][$s[1]][] = $s[0];
        }
    }
    return $list;
}

/** 站序矩陣（od、stage）；對不到站序的起迄放 fare_raw */
function busFareFormatMatrix($scope, array $r, array $seqIdx, array &$out, $module)
{
    $stage = $module === 'stage';
    $subUid = $scope . ($r['SubRouteID'] ?? $r['RouteID']);
    $op = (string) ($r['OperatorID'] ?? '');
    [$ka, $kb] = $stage ? ['OriginStage', 'DestinationStage'] : ['OriginStop', 'DestinationStop'];
    $pairs = $stage ? ($r['StageFares'] ?? []) : ($r['ODFares'] ?? []);
    $cells = [];   // dir => seq_ops => 票名 => 起站序 => 迄站序 => [價格…]
    $raw = [];     // 'dir|a|b|name' => [價格…]
    $candCache = [];
    foreach ($pairs as $o) {
        $dir = (int) $o['Direction'];
        $cands = $candCache[$dir] ?? ($candCache[$dir] = busFareCands($seqIdx, $subUid, $dir, $op));
        $hit = busFareLocate($cands, $o[$ka] ?? [], $o[$kb] ?? [], $stage);
        foreach ($o['Fares'] ?? [] as $f) {
            if (!busFareIsFull($f)) {
                continue;
            }
            $name = (string) ($f['FareName'] ?? '');
            if ($hit === null) {
                $raw[$dir . '|' . ($o[$ka]['StopID'] ?? '') . '|' . ($o[$kb]['StopID'] ?? '') . '|' . $name][] = (int) $f['Price'];
                continue;
            }
            $cells[$dir][$hit[0]][$name][$hit[1]][$hit[2]][] = (int) $f['Price'];
        }
    }
    foreach ($cells as $dir => $byOps) {
        foreach ($byOps as $ops => $byName) {
            $parts = explode('>', (string) $ops);
            $seqB = busFareSeqNumbers($seqIdx, $subUid, $dir, end($parts));
            $pos = array_flip($seqB);
            foreach ($byName as $name => $rows) {
                ksort($rows);
                foreach ($rows as $i => $dests) {
                    $out['matrix'][] = [$subUid, $op, (int) $dir, (string) $ops, (string) $name, (int) $i, json_encode(busFareChangePoints($dests, $seqB, $pos))];
                }
            }
        }
    }
    foreach ($raw as $k => $ps) {
        [$dir, $a, $b, $name] = explode('|', $k, 4);
        $out['raw'][] = [$subUid, $op, (int) $dir, $a, $b, $name, busFarePriceValue($ps)];
    }
    if ($raw) {
        $out['quality'][] = ['fare_pair_unmatched', $subUid, count($raw) . ' 組起迄對不到站序，原樣存'];
    }
    return null;
}

/** 某業者的站序號（由小到大）；找不到該業者時用第一筆 */
function busFareSeqNumbers(array $seqIdx, $subUid, $dir, $op)
{
    $list = $seqIdx[$subUid . '|' . $dir] ?? [];
    $c = null;
    foreach ($list as $x) {
        if ($x['op'] === $op) {
            $c = $x;
            break;
        }
    }
    $c = $c ?? ($list[0] ?? ['seq' => []]);
    return array_values(array_unique(array_map(function ($s) { return $s[0]; }, $c['seq'])));
}

/**
 * 一個起站的迄站價格 → 變價點：依站序走過第一個到最後一個迄站，價格改變（含缺的迄站＝null）時記 [站序, 價格]，最後加上最後一個迄站序。
 * $dests：迄站序 => [價格…]；$seq：站序號清單；$pos：站序號 => 位置
 */
function busFareChangePoints(array $dests, array $seq, array $pos)
{
    $vals = [];
    foreach ($dests as $j => $ps) {
        $vals[$j] = busFarePriceValue(array_values($ps));
    }
    $idx = array_map(function ($j) use ($pos) { return $pos[$j]; }, array_keys($vals));
    $lo = min($idx);
    $hi = max($idx);
    $cp = [];
    $last = '__none__';
    for ($k = $lo; $k <= $hi; $k++) {
        $j = $seq[$k];
        $v = array_key_exists($j, $vals) ? $vals[$j] : null;
        if ($k === $lo || $v !== $last) {
            $cp[] = $j;
            $cp[] = $v;
        }
        $last = $v;
    }
    $cp[] = $seq[$hi];
    return $cp;
}

/** 變價點 → 迄站序 => 價格（$seq：迄站所屬業者的站序號清單） */
function busFareExpandChangePoints(array $cp, array $seq)
{
    $pos = array_flip($seq);
    $out = [];
    $n = count($cp);
    for ($t = 0; $t + 1 < $n; $t += 2) {
        $from = $pos[$cp[$t]] ?? null;
        $to = $t + 2 < $n - 1 ? ($pos[$cp[$t + 2]] ?? null) - 1 : ($pos[$cp[$n - 1]] ?? null);
        if ($from === null || $to === null || $cp[$t + 1] === null) {
            continue;
        }
        for ($k = $from; $k <= $to; $k++) {
            $out[$seq[$k]] = $cp[$t + 1];
        }
    }
    return $out;
}

/** 站序矩陣與例外 → 比對形式（$seqIdx 同格式化時用的） */
function busFareDecodeMatrix(array $matrix, array $raw, array $seqIdx)
{
    $m = [];
    $add = function ($k, $v) use (&$m) {
        $m[$k] = isset($m[$k]) ? $m[$k] . '/' . $v : (string) $v;
    };
    foreach ($matrix as $x) {
        [$subUid, , $dir, $ops, $name, $i, $cpJson] = $x;
        $parts = explode('>', $ops);
        $opA = $parts[0];
        $opB = end($parts);
        $idA = busFareStopIdBySeq($seqIdx, $subUid, $dir, $opA);
        $seqB = busFareSeqNumbers($seqIdx, $subUid, $dir, $opB);
        $idB = busFareStopIdBySeq($seqIdx, $subUid, $dir, $opB);
        foreach (busFareExpandChangePoints(json_decode($cpJson, true), $seqB) as $j => $v) {
            $add($dir . '|' . ($idA[$i] ?? '?') . '|' . ($idB[$j] ?? '?') . '|' . $name, $v);
        }
    }
    foreach ($raw as $x) {
        $add($x[2] . '|' . $x[3] . '|' . $x[4] . '|' . $x[5], $x[6]);
    }
    foreach ($m as $k => $v) {
        $m[$k] = (string) busFarePriceValue(explode('/', $v));
    }
    return $m;
}

function busFareStopIdBySeq(array $seqIdx, $subUid, $dir, $op)
{
    $list = $seqIdx[$subUid . '|' . $dir] ?? [];
    $c = null;
    foreach ($list as $x) {
        if ($x['op'] === $op) {
            $c = $x;
            break;
        }
    }
    $c = $c ?? ($list[0] ?? ['seq' => []]);
    $out = [];
    foreach ($c['seq'] as $s) {
        $out[$s[0]] = $out[$s[0]] ?? $s[1];
    }
    return $out;
}

// ---------------- 起迄原樣

/** 起迄原樣：全部起迄照 StopID 存，查詢時 StopID 完全相同才有價格 */
function busFareFormatRaw($scope, array $r, array $seqIdx, array &$out)
{
    $subUid = $scope . ($r['SubRouteID'] ?? $r['RouteID']);
    $op = (string) ($r['OperatorID'] ?? '');
    foreach (busFareCanon($r) as $k => $v) {
        if (strncmp($k, 'S|', 2) === 0) {
            continue;
        }
        [$dir, $a, $b, $name] = explode('|', $k, 4);
        $ps = array_map('intval', explode('/', $v));
        $out['raw'][] = [$subUid, $op, (int) $dir, $a, $b, $name, busFarePriceValue($ps)];
    }
    return null;
}

function busFareDecodeRaw(array $raw)
{
    $m = [];
    foreach ($raw as $x) {
        $m[$x[2] . '|' . $x[3] . '|' . $x[4] . '|' . $x[5]] = (string) $x[6];
    }
    return $m;
}

/**
 * 格式化後還原，和原始的比對形式比。free 只記旗標（全線 0 元）、none 沒有資料，不比。
 * 回傳 null（相符）或說明
 */
function busFareRoundTrip(array $f, array $seqIdx)
{
    $module = $f['route'][4];
    $canon = $f['canon'];
    if (in_array($module, ['free', 'none', 'unverified'], true)) {
        return null;
    }
    if ($module === 'section') {
        $back = busFareDecodeSection($f['route'], $f['section']);
    } elseif ($module === 'od_raw') {
        $back = busFareDecodeRaw($f['raw']);
    } else {
        $back = busFareDecodeMatrix($f['matrix'], $f['raw'], $seqIdx);
    }
    if ($module === 'section') {
        $canon = array_map(function ($v) { return (string) $v; }, $canon);
    }
    ksort($canon);
    ksort($back);
    if ($canon === $back) {
        return null;
    }
    $diff = array_slice(array_keys(array_diff_assoc($canon, $back) + array_diff_assoc($back, $canon)), 0, 3);
    return '還原後不符：原 ' . count($canon) . ' 組、還原 ' . count($back) . ' 組，例：' . implode('、', $diff);
}

// ================================================================
// config：設定檔給的模組

/**
 * config 範圍的 fare_route 與 fare_section。
 * $routes：RouteUID => ['subroutes' => ['SubRouteUID|Direction' => [['op'=>…, 'seq' => [[StopSequence, StopID, 站名], …]], …]]]
 * 回傳 ['route' => [...], 'section' => [...], 'quality' => [...]]
 */
function busFareFormatConfig($scope, array $routes)
{
    $cfg = busFareScope($scope);
    $out = ['route' => [], 'section' => [], 'quality' => []];
    $def = $cfg['default'] ?? ['module' => 'none'];
    $out['route'][] = [$scope, null, null, null, $def['module'], busFareParamsJson($def), $def['ref'] ?? null];
    foreach ($cfg['routes'] ?? [] as $routeUid => $m) {
        if (!isset($routes[$routeUid])) {
            $out['quality'][] = ['fare_config_route_missing', $routeUid, '票價設定的路線不在 Route／StopOfRoute（' . ($m['name'] ?? '') . '）'];
            continue;
        }
        $out['route'][] = [$scope, $routeUid, null, null, $m['module'], busFareParamsJson($m), $m['ref'] ?? null];
        if ($m['module'] !== 'section') {
            continue;
        }
        // 分段點、緩衝區的站名對到各子路線（每個方向、每個業者的站序）的站序
        foreach ($routes[$routeUid]['subroutes'] as $key => $list) {
            [$subUid, $dir] = explode('|', $key);
            foreach ($list as $c) {
                foreach (['point' => $m['points'] ?? [], 'buffer' => $m['buffers'] ?? []] as $kind => $names) {
                    foreach ((array) $names as $name) {
                        foreach ($c['seq'] as $s) {
                            if ($s[2] === $name) {
                                $out['section'][] = [$subUid, $c['op'], (int) $dir, $kind, null, $s[1], $s[1], $s[0], $s[0], $name];
                            }
                        }
                    }
                }
            }
        }
    }
    return $out;
}

/** 模組參數（去掉 module、name、ref、note 以外的欄位）；沒有參數回 null */
function busFareParamsJson(array $m)
{
    $p = array_diff_key($m, array_flip(['module', 'name', 'ref', 'note']));
    return $p ? json_encode($p, JSON_UNESCAPED_UNICODE) : null;
}
