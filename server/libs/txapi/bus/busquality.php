<?php
/**
 * 公車離線資料的品質摘要（唯讀，後臺「離線資料」頁的公車分頁；bus_d7）：
 *   /txapi/admin_download_to_sqlite/quality?transport=bus[&limit=50]   （admin_download_to_sqlite 讀取權限）
 *
 * 資料一律來自 TDX 自動更新，這裡只統計現用的 bus.sqlite 給人看，不提供修正、不寫任何東西：
 *   - 建檔時記下的品質旗標（quality 表）：各旗標筆數、各範圍分布、前幾筆對象
 *   - 由站牌表即時算的檢查：站位的站牌相距過遠、一個站位多個站名、缺英文站名、沒有 StationID、沒有座標
 * 站位的定義同站牌搜尋（spec-station-group：Scope＋StationID；StationID 空、null 或 "0" 的站牌各自算一個站位）。
 * 全部用 SQL 彙總，只有「相距過遠」的候選站位（外框超過門檻的一半）才取出站牌在 PHP 算兩兩最遠距離。
 */

const BUS_QUALITY_SPREAD_M = 300;        // 同一站位的站牌兩兩最遠超過這個距離（公尺）列為「相距過遠」
const BUS_QUALITY_LIMIT_DEFAULT = 50;    // 每一項列出的筆數
const BUS_QUALITY_LIMIT_MAX = 500;

// 品質旗標的中文名稱與說明（規則見 agent/skills/bus-data/SKILL.md、busextract.php、busfare.php）
const BUS_QUALITY_FLAGS = [
    'seq_gap'                    => ['站序不連號', '站序照原值存，不要求連號；查詢不受影響'],
    'cooperate_seq_diff'         => ['共同經營站序不同', '同一子路線同方向有多家業者、站序不同，分成多個變體'],
    'subroute_not_in_route'      => ['子路線不在路線資料', 'StopOfRoute 有、Route 沒有的子路線'],
    'route_missing'              => ['路線資料缺漏', 'Route 沒有這條路線，路線名稱由 StopOfRoute 補'],
    'route_duplicate'            => ['路線重複', '同一個 RouteUID 出現多次，以第一筆為準'],
    'subroute_no_stops'          => ['子路線沒有站牌', '這組子路線＋方向沒有站序'],
    'schedule_none'              => ['沒有班表', '整個範圍沒有班表（KHH）'],
    'schedule_first_stop_only'   => ['班次只有起站時間', '不推算其他站的時刻，路線頁不出現「本站」切換'],
    'schedule_single_day'        => ['單日班表', 'TDX 只給當天班表，當成每天的班表（KIN）'],
    'schedule_time_order'        => ['站間時間倒退', '班次內後面的站比前一站早，照原值存'],
    'schedule_time_invalid'      => ['時刻格式不合法', '首末班存 null；班距略過'],
    'schedule_variant_unmatched' => ['班表對不到變體', '班表的業者對不到站序的變體'],
    'schedule_subroute_missing'  => ['班表的子路線不在站序', '班表有、站序沒有的子路線'],
    'extract_record_error'       => ['單筆資料出錯', '這筆資料略過（哪個 API、第幾筆）'],
    'fare_missing'               => ['沒有票價檔', '票價查詢回 null'],
    'fare_pair_unmatched'        => ['票價起迄對不到站序', '原樣存在 fare_raw，查詢時以 StopID 再對一次'],
    'fare_roundtrip_mismatch'    => ['票價還原比對不符', '這條子路線的票價不採用（fare_unverified）'],
    'fare_price_invalid'         => ['票價不是整數', '這條子路線的票價不採用'],
    'fare_pricing_type_changed'  => ['計費方式和設定不同', '計費方式可能改變，要看設定檔'],
    'fare_pricing_type_unknown'  => ['不認得的計費方式', '這條子路線沒有票價'],
    'fare_config_has_tdx_data'   => ['設定是 config 但 TDX 有票價', '可以考慮改用 TDX 票價（改設定檔）'],
    'fare_config_route_missing'  => ['設定的路線不在資料裡', 'bus_fare.json 的 routes 有、資料沒有'],
];

/** 站位鍵的 SQL 條件：有 StationID（不是 null、空字串、"0"） */
const BUS_QUALITY_HAS_STATION = "(station_id IS NOT NULL AND station_id <> '' AND station_id <> '0')";

/**
 * 品質摘要。$limit：每一項列出的筆數。資料庫不存在或讀不了時回 ['exists' => false] 或丟 SqliteDaoException
 */
function busQualitySummary($limit = BUS_QUALITY_LIMIT_DEFAULT)
{
    $limit = max(1, min(BUS_QUALITY_LIMIT_MAX, (int) $limit));
    if (!SqliteDao::exists(BUS_DB_NAME)) {
        return ['exists' => false];
    }
    $t0 = microtime(true);
    $db = SqliteDao::open(BUS_DB_NAME, ['readonly' => true]);
    try {
        $names = [];
        foreach (busScopes() as $k => $s) {
            $names[$k] = $s['name'] ?? $k;
        }
        $scopes = [];
        $row = function ($s) use (&$scopes, $names) {
            if (!isset($scopes[$s])) {
                $scopes[$s] = ['scope' => $s, 'name' => $names[$s] ?? $s, 'stops' => 0, 'stations' => 0, 'flags' => 0,
                               'spread' => 0, 'multi_name' => 0, 'no_en' => 0, 'no_station' => 0, 'no_pos' => 0];
            }
            return $s;
        };
        foreach (array_keys($names) as $s) {
            $row($s);
        }

        // 各範圍的站牌、站位數與缺漏
        $has = BUS_QUALITY_HAS_STATION;
        foreach ($db->all("SELECT scope, COUNT(*) AS n,
                COUNT(DISTINCT CASE WHEN $has THEN station_id END) AS st,
                SUM(CASE WHEN $has THEN 0 ELSE 1 END) AS nost,
                SUM(CASE WHEN name_en IS NULL OR TRIM(name_en) = '' THEN 1 ELSE 0 END) AS noen,
                SUM(CASE WHEN lat IS NULL OR lon IS NULL THEN 1 ELSE 0 END) AS nopos
            FROM stop GROUP BY scope") as $r) {
            $s = $row($r['scope']);
            $scopes[$s]['stops'] = (int) $r['n'];
            $scopes[$s]['stations'] = (int) $r['st'] + (int) $r['nost'];   // 沒有 StationID 的站牌各自算一個站位
            $scopes[$s]['no_station'] = (int) $r['nost'];
            $scopes[$s]['no_en'] = (int) $r['noen'];
            $scopes[$s]['no_pos'] = (int) $r['nopos'];
        }

        // 品質旗標
        $flags = [];
        foreach ($db->all('SELECT flag, scope, COUNT(*) AS n FROM quality GROUP BY flag, scope') as $r) {
            $f = $r['flag'];
            if (!isset($flags[$f])) {
                $meta = BUS_QUALITY_FLAGS[$f] ?? [$f, ''];
                $flags[$f] = ['flag' => $f, 'title' => $meta[0], 'desc' => $meta[1], 'total' => 0, 'scopes' => [], 'items' => []];
            }
            $flags[$f]['total'] += (int) $r['n'];
            $flags[$f]['scopes'][$r['scope']] = (int) $r['n'];
            $scopes[$row($r['scope'])]['flags'] += (int) $r['n'];
        }
        foreach ($flags as $f => &$x) {
            arsort($x['scopes']);
            $x['items'] = array_map(function ($r) {
                return ['scope' => $r['scope'], 'target' => $r['target'], 'detail' => $r['detail']];
            }, $db->all('SELECT scope, target, detail FROM quality WHERE flag = ? ORDER BY scope, target LIMIT ' . $limit, [$f]));
        }
        unset($x);
        uasort($flags, function ($a, $b) {
            return $b['total'] <=> $a['total'] ?: strcmp($a['flag'], $b['flag']);
        });

        // 一個站位多個中文站名
        $multi = $db->all("SELECT scope, station_id, COUNT(*) AS stops, COUNT(DISTINCT name_zh) AS n,
                GROUP_CONCAT(DISTINCT name_zh) AS names
            FROM stop WHERE $has GROUP BY scope, station_id HAVING COUNT(DISTINCT name_zh) > 1
            ORDER BY n DESC, stops DESC, scope, station_id");
        foreach ($multi as $r) {
            $scopes[$row($r['scope'])]['multi_name']++;
        }
        $multiItems = array_map(function ($r) use ($db) {
            $names = [];
            foreach ($db->all('SELECT name_zh, COUNT(*) AS c FROM stop WHERE scope = ? AND station_id = ? GROUP BY name_zh ORDER BY c DESC, name_zh',
                              [$r['scope'], $r['station_id']]) as $n) {
                $names[] = ['name' => $n['name_zh'], 'stops' => (int) $n['c']];
            }
            return ['scope' => $r['scope'], 'station_id' => $r['station_id'], 'stops' => (int) $r['stops'], 'names' => $names];
        }, array_slice($multi, 0, $limit));

        // 站位的站牌相距過遠：外框（經緯度 ×10 萬的整數）超過門檻一半的才算兩兩最遠距離
        $half = (int) ceil(BUS_QUALITY_SPREAD_M / 2 / 1.11);   // 緯度 1e-5 度約 1.11 公尺；經度更短，用同一個數只會多取候選
        $cand = $db->all("SELECT scope, station_id FROM stop WHERE $has AND lat IS NOT NULL AND lon IS NOT NULL
            GROUP BY scope, station_id HAVING COUNT(*) > 1 AND (MAX(lat) - MIN(lat) > $half OR MAX(lon) - MIN(lon) > $half)");
        $spread = [];
        foreach ($cand as $c) {
            $stops = $db->all('SELECT stop_uid, name_zh, lat, lon FROM stop WHERE scope = ? AND station_id = ? AND lat IS NOT NULL AND lon IS NOT NULL ORDER BY stop_uid',
                              [$c['scope'], $c['station_id']]);
            $best = 0;
            $pair = null;
            $n = count($stops);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $d = busQualityDistance($stops[$i]['lat'] / 1e5, $stops[$i]['lon'] / 1e5, $stops[$j]['lat'] / 1e5, $stops[$j]['lon'] / 1e5);
                    if ($d > $best) {
                        $best = $d;
                        $pair = [$stops[$i], $stops[$j]];
                    }
                }
            }
            if ($best > BUS_QUALITY_SPREAD_M) {
                $scopes[$row($c['scope'])]['spread']++;
                $spread[] = ['scope' => $c['scope'], 'station_id' => $c['station_id'], 'stops' => $n, 'max_m' => (int) round($best),
                             'pair' => array_map(function ($s) {
                                 return ['stop_uid' => $s['stop_uid'], 'name' => $s['name_zh']];
                             }, $pair)];
            }
        }
        usort($spread, function ($a, $b) {
            return $b['max_m'] <=> $a['max_m'] ?: strcmp($a['scope'] . $a['station_id'], $b['scope'] . $b['station_id']);
        });

        // 缺英文站名、沒有座標（前幾筆）
        $list = function ($where) use ($db, $limit) {
            return array_map(function ($r) {
                return ['scope' => $r['scope'], 'stop_uid' => $r['stop_uid'], 'name' => $r['name_zh'],
                        'station_id' => in_array($r['station_id'], [null, '', '0'], true) ? null : $r['station_id']];
            }, $db->all("SELECT scope, stop_uid, name_zh, station_id FROM stop WHERE $where ORDER BY scope, stop_uid LIMIT " . $limit));
        };

        $sum = function ($k) use ($scopes) {
            return array_sum(array_column($scopes, $k));
        };
        $out = [
            'exists'    => true,
            'built_at'  => $db->meta('built_at'),
            'schema'    => $db->meta('schema_version'),
            'limit'     => $limit,
            'spread_m'  => BUS_QUALITY_SPREAD_M,
            'totals'    => ['stops' => $sum('stops'), 'stations' => $sum('stations'), 'flags' => $sum('flags'),
                            'spread' => count($spread), 'multi_name' => count($multi), 'no_en' => $sum('no_en'),
                            'no_station' => $sum('no_station'), 'no_pos' => $sum('no_pos')],
            'scopes'    => array_values($scopes),
            'flags'     => array_values($flags),
            'checks'    => [
                'spread'     => array_slice($spread, 0, $limit),
                'multi_name' => $multiItems,
                'no_en'      => $list("name_en IS NULL OR TRIM(name_en) = ''"),
                'no_station' => $list('NOT ' . $has),
                'no_pos'     => $list('lat IS NULL OR lon IS NULL'),
            ],
            'seconds'   => round(microtime(true) - $t0, 3),
        ];
    } finally {
        $db->close();
    }
    return $out;
}

/** 兩點距離（公尺，球面近似；同前端 utils/busBoardPick.js 的 distanceM） */
function busQualityDistance($lat1, $lon1, $lat2, $lon2)
{
    $r = M_PI / 180;
    $a = sin(($lat2 - $lat1) * $r / 2) ** 2 + cos($lat1 * $r) * cos($lat2 * $r) * sin(($lon2 - $lon1) * $r / 2) ** 2;
    return 2 * 6371000 * asin(min(1, sqrt($a)));
}
