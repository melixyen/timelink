<?php
/**
 * 公車離線資料庫 sqlite/bus.sqlite（DEV_SPEC_BUS_INITIAL 第 8、9 節）。
 *
 * 由所有範圍的中間檔（busextract.php）整份重建：抽取 → 寫暫存資料庫 → 檢查 → 換上（保留 _backup、_backup_old）。
 * 檢查沒過時不換上，現用的不動（丟 BusDbCheckFailed）。
 *
 * 狀態與鐵路（finderdb.php）同一套：busDbStatus、busDbUsable、busDbEnsure、busDbBuild，登記在 TRANSPORT_DB_FUNCS。
 * stale 的鍵是範圍代碼；原始檔或中間檔有變記「source changed: …」，同步進行中或換回（pinned）時先用現有的。
 * 建檔失敗（抽取出錯、檢查沒過）記在 sqlite/bus.failed.json（失敗時間、原因、當時的 stale）：之後的狀態和失敗時相同就先用現有的，
 * 不在每次查詢重試；資料再有變化（stale 不同）或後臺指定重建時才再試，成功後刪除。
 * 例外：現有的是舊版結構（schema_version 和 BUS_DB_SCHEMA_VERSION 不同）時不能先用，查詢回 50320（BusDbSchemaMismatch）；
 * 這時 stale 記「schema version changed; <來源的狀態>」，原始檔補齊後原因會變，下一次查詢或同步完成時自動再試。
 */

const BUS_DB_NAME = TRANSPORTS['bus']['db'];
const BUS_DB_SCHEMA_VERSION = 3;   // 資料表結構或轉換規則改變時 +1，強制重建（2：stop.name_key；3：上下車限制只留國道客運的）
const BUS_TYPE_FREEWAY = 13;       // BusRouteType：國道客運（11 市區公車、12 一般公路客運）
const BUS_DB_FAILED_FILE = SQLITE_DIR . '/' . BUS_DB_NAME . '.failed.json';

/**
 * 資料表：欄位（順序就是中間檔與 busfare.php 格式化的列的順序）、主鍵、索引。
 * extract：列來自中間檔（每個範圍一份）；其他表由建檔時產生。
 */
const BUS_DB_TABLES = [
    'scope' => ['extract' => false, 'title' => '範圍',
        'cols' => ['scope' => 'TEXT NOT NULL', 'path' => 'TEXT NOT NULL', 'name' => 'TEXT NOT NULL', 'extracted_at' => 'TEXT',
                   'sources' => 'TEXT'],
        'pk' => 'scope'],
    'operator' => ['extract' => true, 'title' => '業者',
        'cols' => ['scope' => 'TEXT NOT NULL', 'operator_id' => 'TEXT NOT NULL', 'name_zh' => 'TEXT', 'name_en' => 'TEXT',
                   'phone' => 'TEXT', 'url' => 'TEXT', 'code' => 'TEXT'],
        'pk' => 'scope, operator_id'],
    'route' => ['extract' => true, 'title' => '路線',
        'cols' => ['route_uid' => 'TEXT NOT NULL', 'scope' => 'TEXT NOT NULL', 'name_zh' => 'TEXT NOT NULL', 'name_en' => 'TEXT',
                   'dep_zh' => 'TEXT', 'dep_en' => 'TEXT', 'dest_zh' => 'TEXT', 'dest_en' => 'TEXT', 'route_type' => 'INTEGER',
                   'operators' => 'TEXT'],
        'pk' => 'route_uid',
        'index' => ['route_scope' => 'scope, name_zh']],
    'subroute' => ['extract' => true, 'title' => '子路線（含方向與共同經營的變體）',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'direction' => 'INTEGER NOT NULL', 'variant' => 'INTEGER NOT NULL',
                   'route_uid' => 'TEXT NOT NULL', 'operators' => 'TEXT', 'name_zh' => 'TEXT', 'name_en' => 'TEXT',
                   'first_bus' => 'TEXT', 'last_bus' => 'TEXT', 'holiday_first_bus' => 'TEXT', 'holiday_last_bus' => 'TEXT'],
        'pk' => 'subroute_uid, direction, variant',
        'index' => ['subroute_route' => 'route_uid']],
    'seq' => ['extract' => true, 'title' => '站序（序號照原值）',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'direction' => 'INTEGER NOT NULL', 'variant' => 'INTEGER NOT NULL',
                   'seq' => 'INTEGER NOT NULL', 'stop_uid' => 'TEXT NOT NULL', 'boarding' => 'INTEGER'],
        'index' => ['seq_sub' => 'subroute_uid, direction, variant, seq', 'seq_stop' => 'stop_uid']],
    'stop' => ['extract' => true, 'title' => '站牌（經緯度乘 10 萬取整數）',
        'cols' => ['stop_uid' => 'TEXT NOT NULL', 'scope' => 'TEXT NOT NULL', 'stop_id' => 'TEXT', 'station_id' => 'TEXT',
                   'name_zh' => 'TEXT NOT NULL', 'name_en' => 'TEXT', 'lat' => 'INTEGER', 'lon' => 'INTEGER', 'city' => 'TEXT'],
        'pk' => 'stop_uid',
        'index' => ['stop_name' => 'name_zh', 'stop_station' => 'station_id']],
    'service' => ['extract' => true, 'title' => '服務日（原樣）',
        'cols' => ['service_id' => 'TEXT NOT NULL', 'scope' => 'TEXT NOT NULL', 'weekmask' => 'INTEGER', 'holidays' => 'INTEGER',
                   'tag' => 'TEXT', 'special' => 'TEXT'],
        'pk' => 'service_id'],
    'trip' => ['extract' => true, 'title' => '班次（起站發車分鐘）',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'direction' => 'INTEGER NOT NULL', 'variant' => 'INTEGER NOT NULL',
                   'operator_id' => 'TEXT', 'service_id' => 'TEXT NOT NULL', 'dep' => 'INTEGER NOT NULL', 'first_seq' => 'INTEGER',
                   'offset_id' => 'TEXT', 'trip_id' => 'TEXT', 'low_floor' => 'INTEGER'],
        'index' => ['trip_sub' => 'subroute_uid, direction, variant, dep']],
    'trip_offset' => ['extract' => true, 'title' => '站間偏移樣式',
        'cols' => ['offset_id' => 'TEXT NOT NULL', 'scope' => 'TEXT NOT NULL', 'stops' => 'TEXT NOT NULL'],
        'pk' => 'offset_id'],
    'freq' => ['extract' => true, 'title' => '班距',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'direction' => 'INTEGER NOT NULL', 'variant' => 'INTEGER NOT NULL',
                   'operator_id' => 'TEXT', 'service_id' => 'TEXT NOT NULL', 'start_min' => 'INTEGER NOT NULL', 'end_min' => 'INTEGER NOT NULL',
                   'min_headway' => 'INTEGER', 'max_headway' => 'INTEGER'],
        'index' => ['freq_sub' => 'subroute_uid, direction, variant']],
    'fare_route' => ['extract' => true, 'title' => '票價：路線 → 模組',
        'cols' => ['scope' => 'TEXT NOT NULL', 'route_uid' => 'TEXT', 'subroute_uid' => 'TEXT', 'operator_id' => 'TEXT',
                   'module' => 'TEXT NOT NULL', 'params' => 'TEXT', 'ref' => 'TEXT'],
        'index' => ['fare_route_sub' => 'subroute_uid', 'fare_route_route' => 'route_uid']],
    'fare_section' => ['extract' => true, 'title' => '票價：段次的分段點與緩衝區',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'operator_id' => 'TEXT', 'direction' => 'INTEGER', 'kind' => 'TEXT NOT NULL',
                   'section_seq' => 'INTEGER', 'origin_stop_id' => 'TEXT', 'dest_stop_id' => 'TEXT', 'origin_seq' => 'INTEGER',
                   'dest_seq' => 'INTEGER', 'stop_name' => 'TEXT'],
        'index' => ['fare_section_sub' => 'subroute_uid, direction']],
    'fare_matrix' => ['extract' => true, 'title' => '票價：站序矩陣（起迄、計費站區間）',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'operator_id' => 'TEXT', 'direction' => 'INTEGER NOT NULL', 'seq_ops' => 'TEXT',
                   'fare_name' => 'TEXT', 'origin_seq' => 'INTEGER NOT NULL', 'cp' => 'TEXT NOT NULL'],
        'index' => ['fare_matrix_sub' => 'subroute_uid, direction, origin_seq']],
    'fare_raw' => ['extract' => true, 'title' => '票價：起迄原樣',
        'cols' => ['subroute_uid' => 'TEXT NOT NULL', 'operator_id' => 'TEXT', 'direction' => 'INTEGER', 'origin_stop_id' => 'TEXT NOT NULL',
                   'dest_stop_id' => 'TEXT NOT NULL', 'fare_name' => 'TEXT', 'price' => ''],
        'index' => ['fare_raw_sub' => 'subroute_uid, direction, origin_stop_id']],
    'fare_text' => ['extract' => true, 'title' => '票價：官方說明原文',
        'cols' => ['route_uid' => 'TEXT NOT NULL', 'ticket_zh' => 'TEXT', 'ticket_en' => 'TEXT', 'buffer_zh' => 'TEXT', 'buffer_en' => 'TEXT'],
        'pk' => 'route_uid'],
    'quality' => ['extract' => true, 'title' => '品質旗標',
        'cols' => ['scope' => 'TEXT NOT NULL', 'target' => 'TEXT', 'flag' => 'TEXT NOT NULL', 'detail' => 'TEXT'],
        'index' => ['quality_flag' => 'flag', 'quality_target' => 'target']],
];

// 建檔時由同一列其他欄位算出的欄位（不在中間檔裡，接在 cols 後面）：表 => [欄位 => [型別, 函式（列的關聯陣列 → 值）]]
const BUS_DB_DERIVED = [
    'stop' => ['name_key' => ['TEXT', 'busDbStopNameKey']],
];

// 建檔後的檢查：必要欄位不空（表 => 欄位）。站牌經緯度不在這裡：沒有座標的站牌仍可查站名與路線，只在檢查結果列出筆數（busDbCheck 的 notes）
const BUS_DB_REQUIRED = [
    'route' => ['name_zh'],
    'stop' => ['name_zh'],
    'seq' => ['stop_uid'],
];

/** 站名比對用的正規化：全形轉半形、臺→台、去掉空白、轉小寫（站牌搜尋的查詢字串用同一個函式） */
function busNameNorm($s)
{
    $s = mb_convert_kana((string) $s, 'as', 'UTF-8');
    $s = str_replace('臺', '台', $s);
    return strtolower(preg_replace('/\s+/u', '', $s));
}

/** stop.name_key：中、英文名正規化後以換行接起來（查詢字串已去掉空白，不會跨兩個名稱相符） */
function busDbStopNameKey(array $r)
{
    return busNameNorm($r['name_zh']) . "\n" . busNameNorm($r['name_en'] ?? '');
}

class BusDbIncomplete extends RuntimeException
{
    public $missing = [];
}

class BusDbCheckFailed extends RuntimeException
{
    public $problems = [];
}

/** 現有的資料庫是舊版結構（欄位對不上現在的程式），而且這次沒有重建成功：不能拿來查詢 */
class BusDbSchemaMismatch extends RuntimeException
{
    public $failed = null;
}

function busDbCreateSchema(SqliteDao $db)
{
    foreach (BUS_DB_TABLES as $t => $d) {
        $cols = [];
        foreach ($d['cols'] as $c => $type) {
            $cols[] = trim($c . ' ' . $type);
        }
        foreach (BUS_DB_DERIVED[$t] ?? [] as $c => $def) {
            $cols[] = $c . ' ' . $def[0];
        }
        if (!empty($d['pk'])) {
            $cols[] = 'PRIMARY KEY (' . $d['pk'] . ')';
        }
        $db->exec('CREATE TABLE "' . $t . '" (' . implode(', ', $cols) . ')');
        foreach ($d['index'] ?? [] as $name => $on) {
            $db->exec('CREATE INDEX "' . $name . '" ON "' . $t . '" (' . $on . ')');
        }
    }
    $db->exec('CREATE TABLE _sources (scope TEXT PRIMARY KEY, extract_stamp TEXT NOT NULL, sources TEXT)');
}

// ================================================================
// 狀態

/**
 * 資料庫狀態（同 finderDbStatus 的格式）。$scopes：只看這些範圍；$withCounts：加上各表筆數、備份。
 * stale：範圍 => 原因（中間檔要重抽或已重抽但還沒建進資料庫時是 source changed）
 */
function busDbStatus(array $scopes = null, $withCounts = false)
{
    $scopes = $scopes ?? array_keys(busScopes());
    $out = ['db' => BUS_DB_NAME, 'exists' => SqliteDao::exists(BUS_DB_NAME), 'fresh' => false, 'schema' => null,
            'built_at' => null, 'size' => null, 'stale' => [], 'pinned' => SqliteDao::pinned(BUS_DB_NAME), 'failed' => busDbFailed()];
    if ($withCounts) {
        $out['backups'] = SqliteDao::backups(BUS_DB_NAME);
    }
    if (!$out['exists']) {
        foreach ($scopes as $s) {
            $out['stale'][$s] = 'database not built';
        }
        return $out;
    }
    try {
        $db = SqliteDao::open(BUS_DB_NAME, ['readonly' => true]);
        $out['schema'] = $db->meta('schema_version');
        $out['built_at'] = $db->meta('built_at');
        $out['size'] = filesize(SQLITE_DIR . '/' . BUS_DB_NAME . '.sqlite');
        $rec = [];
        if ($db->tableExists('_sources')) {
            foreach ($db->all('SELECT scope, extract_stamp FROM _sources') as $r) {
                $rec[$r['scope']] = $r;
            }
        }
        $manifest = busManifest();
        $schemaOk = (int) $out['schema'] === BUS_DB_SCHEMA_VERSION;
        foreach ($scopes as $s) {
            $why = null;
            if (!isset($rec[$s])) {
                $why = 'scope not built';
            } elseif (($x = busExtractNeeded($s, null, $manifest)) !== null) {
                // 只看清單檔與中間檔的內容（sha1、戳記），不看檔案修改時間（第 10.1 節）
                $why = 'source changed: ' . preg_replace('/^source changed: /', '', $x);
            } elseif ($rec[$s]['extract_stamp'] !== busExtractStamp(busExtractHead($s))) {
                $why = 'source changed: extract updated';
            }
            // 結構版本不符時也附上來源的狀態：原始檔補齊或中間檔重抽後原因會變，失敗紀錄就不再相符，會再試一次重建
            if (!$schemaOk) {
                $why = 'schema version changed' . ($why !== null ? '; ' . $why : '');
            }
            if ($why !== null) {
                $out['stale'][$s] = $why;
            }
        }
        if ($withCounts) {
            $out['counts'] = [];
            foreach (array_keys(BUS_DB_TABLES) as $t) {
                $out['counts'][$t] = $db->tableExists($t) ? (int) $db->value('SELECT COUNT(*) FROM "' . $t . '"') : null;
            }
        }
        $db->close();
    } catch (SqliteDaoException $e) {
        foreach ($scopes as $s) {
            $out['stale'][$s] = 'cannot read database: ' . $e->getMessage();
        }
    }
    $out['fresh'] = !$out['stale'];
    return $out;
}

/** 上次建檔失敗的紀錄；沒有回 null */
function busDbFailed()
{
    $j = is_file(BUS_DB_FAILED_FILE) ? json_decode((string) @file_get_contents(BUS_DB_FAILED_FILE), true) : null;
    return is_array($j) ? $j : null;
}

function busDbSetFailed($error, array $detail = null)
{
    if ($error === null) {
        @unlink(BUS_DB_FAILED_FILE);
        return;
    }
    $st = busDbStatus();
    @file_put_contents(BUS_DB_FAILED_FILE, json_encode(['at' => downloadFmtTime(time()), 'error' => $error, 'detail' => $detail,
        'stale' => $st['stale']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}

/** 現有的資料庫是現在程式的結構版本（沒有資料庫回 false） */
function busDbSchemaOk(array $status)
{
    return $status['exists'] && (int) $status['schema'] === BUS_DB_SCHEMA_VERSION;
}

/** 上次建檔失敗、之後資料沒再變（stale 和失敗時相同）：不在每次查詢重試 */
function busDbFailedSame(array $status)
{
    return $status['exists'] && $status['failed'] && ($status['failed']['stale'] ?? null) == $status['stale'];
}

/** 結構版本不符時丟 BusDbSchemaMismatch（舊版不能拿來查詢）；$prev：這次重建失敗的例外 */
function busDbRequireSchema(array $status, Throwable $prev = null)
{
    if (busDbSchemaOk($status)) {
        return;
    }
    $e = new BusDbSchemaMismatch('Bus database schema ' . $status['schema'] . ' differs from ' . BUS_DB_SCHEMA_VERSION
        . ' and the rebuild did not succeed' . ($status['failed'] ? ': ' . $status['failed']['error'] : ''), 0, $prev);
    $e->failed = $status['failed'];
    throw $e;
}

/**
 * 現有的資料庫能不能用（同 finderDbUsable：同步進行中或換回時，只有來源變了的先用現有的）；
 * 上次建檔失敗、之後資料沒再變（stale 和失敗時相同）也先用現有的。結構版本不符的一律不能用
 */
function busDbUsable(array $status)
{
    if ($status['fresh']) {
        return true;
    }
    if (!busDbSchemaOk($status)) {
        return false;   // 舊版結構：欄位對不上現在的程式，不管有沒有失敗紀錄都不能用
    }
    if (busDbFailedSame($status)) {
        return true;
    }
    if (!$status['exists'] || (!$status['pinned'] && !downloadSyncRunning('tdx', 'bus'))) {
        return false;
    }
    foreach ($status['stale'] as $reason) {
        if (strncmp($reason, 'source changed', 14) !== 0) {
            return false;
        }
    }
    return true;
}

/**
 * 開放前檢查（admin_transport enable 用；第 12.3 節）：資料庫存在、結構版本相同、上次建檔沒有失敗、
 * 每個範圍都有路線、子路線、站序、站牌。不要求 fresh（來源有更新但還沒重建時仍可開放，查詢照常用現有的）。
 * 回傳 ['ok' => bool, 'problems' => [...], 'summary' => 範圍 => 各表筆數]
 */
function busOpenCheck()
{
    $st = busDbStatus();
    $problems = [];
    $summary = [];
    if (!$st['exists']) {
        return ['ok' => false, 'problems' => ['database not built'], 'summary' => $summary];
    }
    if ((int) $st['schema'] !== BUS_DB_SCHEMA_VERSION) {
        $problems[] = 'schema version changed: rebuild the database';
    }
    if ($st['failed']) {
        $problems[] = 'last build failed at ' . ($st['failed']['at'] ?? '?') . ': ' . ($st['failed']['error'] ?? '');
    }
    try {
        $db = SqliteDao::open(BUS_DB_NAME, ['readonly' => true]);
        $q = [
            'route' => 'SELECT scope, COUNT(*) n FROM route GROUP BY scope',
            'subroute' => 'SELECT r.scope, COUNT(*) n FROM subroute s JOIN route r ON r.route_uid = s.route_uid GROUP BY r.scope',
            'seq' => 'SELECT r.scope, COUNT(*) n FROM seq q JOIN (SELECT DISTINCT subroute_uid, route_uid FROM subroute) s'
                . ' ON s.subroute_uid = q.subroute_uid JOIN route r ON r.route_uid = s.route_uid GROUP BY r.scope',
            'stop' => 'SELECT scope, COUNT(*) n FROM stop GROUP BY scope',
        ];
        $counts = [];
        foreach ($q as $t => $sql) {
            foreach ($db->all($sql) as $r) {
                $counts[$r['scope']][$t] = (int) $r['n'];
            }
        }
        $db->close();
    } catch (SqliteDaoException $e) {
        return ['ok' => false, 'problems' => array_merge($problems, ['cannot read database: ' . $e->getMessage()]), 'summary' => $summary];
    }
    foreach (array_keys(busScopes()) as $s) {
        $summary[$s] = [];
        foreach (array_keys($q) as $t) {
            $summary[$s][$t] = $counts[$s][$t] ?? 0;
        }
        $empty = array_keys(array_filter($summary[$s], function ($n) { return $n === 0; }));
        if ($empty) {
            $problems[] = $s . ': no ' . implode(', ', $empty);
        }
    }
    return ['ok' => !$problems, 'problems' => $problems, 'summary' => $summary];
}

/**
 * 需要時重建（同 finderDbEnsure 的回傳格式，另加 failed）。重建失敗而現有的資料庫還在時，回報失敗、先用現有的；
 * 沒有現有的資料庫時丟例外（BusDbIncomplete 等）。查詢只用整份狀態，$scopes 只影響要看哪些範圍。
 * 現有的是舊版結構時不能先用：上次失敗、資料沒再變就不重試，和這次重建又失敗一樣丟 BusDbSchemaMismatch
 */
function busDbEnsure(array $scopes = null)
{
    $kept = function (array $st) {
        return ['rebuilt' => false, 'report' => null, 'pinned' => $st['pinned'], 'deferred' => !$st['fresh'] && !$st['pinned'],
                'failed' => $st['failed']];
    };
    $st = busDbStatus($scopes);
    if (busDbUsable($st)) {
        return $kept($st);
    }
    return SqliteDao::lock(BUS_DB_NAME, function () use ($scopes, $kept) {
        $st = busDbStatus($scopes);
        if (busDbUsable($st)) {
            return $kept($st);
        }
        if (busDbFailedSame($st)) {
            busDbRequireSchema($st);   // 走到這裡只會是舊版結構（結構相符時 busDbUsable 已經回 true）
        }
        try {
            return ['rebuilt' => true, 'report' => busDbBuild(), 'pinned' => null, 'deferred' => false, 'failed' => null];
        } catch (Throwable $e) {
            if (!SqliteDao::exists(BUS_DB_NAME)) {
                throw $e;
            }
            $st = busDbStatus($scopes);
            busDbRequireSchema($st, $e);
            return $kept($st);
        }
    });
}

// ================================================================
// 建檔

/**
 * 抽取需要重抽的範圍。回傳 [範圍 => 抽取報告或 ['skipped' => true]]；原始檔缺少或壞掉的範圍記 error。
 * 舊的中間檔（同格式版本）還在時，抽取失敗仍沿用舊的。
 */
function busDbExtractAll(callable $rawFile = null)
{
    busExtractAdopt($rawFile);   // 清單檔沒有紀錄的原始檔先補 sha1
    $manifest = busManifest();
    $out = [];
    foreach (array_keys(busScopes()) as $s) {
        $why = busExtractNeeded($s, $rawFile, $manifest);
        if ($why === null) {
            $out[$s] = ['skipped' => true];
            continue;
        }
        try {
            $out[$s] = busExtractScope($s, $rawFile) + ['reason' => $why];
        } catch (Throwable $e) {
            $out[$s] = ['error' => str_replace(DOWNLOAD_DIR, 'download', $e->getMessage()), 'reason' => $why, 'kept_old' => busExtractHead($s) !== null];
        }
    }
    return $out;
}

/**
 * 整份重建。$opts：
 *   skip_diff：不做筆數落差檢查（確定資料大改時，後臺或命令列指定）
 *   raw_file：換原始檔位置（測試用）
 * 中間檔缺少丟 BusDbIncomplete；檢查沒過丟 BusDbCheckFailed（現用的不動）。失敗、或有範圍抽取出錯（沿用舊的中間檔）時寫失敗紀錄。
 */
function busDbBuild(array $opts = [])
{
    @set_time_limit(TIME_LIMIT_BUS_BUILD);
    $t0 = microtime(true);
    $extract = busDbExtractAll($opts['raw_file'] ?? null);
    $missing = [];
    foreach (array_keys(busScopes()) as $s) {
        if (busExtractHead($s) === null || (int) (busExtractHead($s)['version'] ?? 0) !== BUS_EXTRACT_VERSION) {
            $missing[$s] = $extract[$s]['error'] ?? 'extract not found';
        }
    }
    if ($missing) {
        $e = new BusDbIncomplete('Bus extract is incomplete; database not written: ' . implode(', ', array_keys($missing)));
        $e->missing = $missing;
        busDbSetFailed($e->getMessage(), $missing);
        throw $e;
    }
    $old = busDbCounts();
    $checks = null;
    try {
        $counts = busDbWrite($old, $opts, $checks);
    } catch (Throwable $e) {
        $e = $e instanceof SqliteDaoException && $e->getPrevious() instanceof BusDbCheckFailed ? $e->getPrevious() : $e;
        busDbSetFailed($e->getMessage(), $e instanceof BusDbCheckFailed ? $e->problems : null);
        throw $e;
    }
    clearstatcache();
    $errors = array_filter(array_map(function ($x) { return $x['error'] ?? null; }, $extract));
    busDbSetFailed($errors ? 'Extract failed (old extract kept): ' . implode(', ', array_keys($errors)) : null, $errors ?: null);
    return [
        'db'      => BUS_DB_NAME,
        'counts'  => $counts,
        'diff'    => $checks['diff'],
        'notes'   => $checks['notes'],
        'extract' => $extract,
        'size'    => filesize(SQLITE_DIR . '/' . BUS_DB_NAME . '.sqlite'),
        'seconds' => round(microtime(true) - $t0, 2),
        'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
    ];
}

/** 寫暫存資料庫、檢查、換上；回傳各表筆數。$checks 帶回檢查結果 */
function busDbWrite(array $old = null, array $opts = [], &$checks = null)
{
    return SqliteDao::rebuild(BUS_DB_NAME, function (SqliteDao $db) use ($old, $opts, &$checks) {
        busDbCreateSchema($db);
        foreach (busScopes() as $s => $sc) {
            $x = busExtractLoad($s);
            $stamp = busExtractStamp($x);
            $db->transaction(function (SqliteDao $db) use ($s, $sc, $x, $stamp) {
                foreach ($x['tables'] as $t => $d) {
                    busDbInsertRows($db, $t, $d['cols'], $d['rows']);
                }
                $db->run('INSERT INTO scope (scope, path, name, extracted_at, sources) VALUES (?, ?, ?, ?, ?)',
                    [$s, $sc['path'], $sc['name'], $x['extracted_at'] ?? null, json_encode($x['sources'], JSON_UNESCAPED_SLASHES)]);
                $db->run('INSERT INTO _sources (scope, extract_stamp, sources) VALUES (?, ?, ?)',
                    [$s, $stamp, json_encode($x['sources'], JSON_UNESCAPED_SLASHES)]);
            });
            unset($x);
        }
        busDbBoardingFreewayOnly($db);
        $counts = [];
        foreach (array_keys(BUS_DB_TABLES) as $t) {
            $counts[$t] = (int) $db->value('SELECT COUNT(*) FROM "' . $t . '"');
        }
        $checks = busDbCheck($db, $counts, $old, !empty($opts['skip_diff']));
        if ($checks['problems']) {
            $e = new BusDbCheckFailed('Bus database check failed: ' . implode('; ', $checks['problems']));
            $e->problems = $checks['problems'];
            throw $e;
        }
        $db->meta('schema_version', BUS_DB_SCHEMA_VERSION);
        $db->meta('extract_version', BUS_EXTRACT_VERSION);
        $db->meta('built_at', downloadFmtTime(time()));
        $db->exec('ANALYZE');
        return $counts;
    }, ['backup' => true]);   // 換上前保留上兩份（bus_backup、bus_backup_old），可用 rollback 換回
}

/**
 * 上下車限制（StopBoarding）只看國道客運，其他路線一律清成空的（＝可上下車）。
 * 市區公車與一般公路客運每一站都可以上下車，TDX 的標記不可信：臺北、新北連起點站都有標「只可下車」的，
 * 同一站位不同路線也互相矛盾（307 的捷運西門站）。查詢、票價、頁面都讀這一欄，不必各自再判斷
 */
function busDbBoardingFreewayOnly(SqliteDao $db)
{
    $db->run('UPDATE seq SET boarding = NULL WHERE boarding IS NOT NULL AND subroute_uid NOT IN
              (SELECT s.subroute_uid FROM subroute s JOIN route r ON r.route_uid = s.route_uid WHERE r.route_type = ?)', [BUS_TYPE_FREEWAY]);
}

/** 用中間檔的欄位寫入（欄位要和結構一致，busExtractLoad 已檢查）；BUS_DB_DERIVED 的欄位在這裡算出來接在後面 */
function busDbInsertRows(SqliteDao $db, $table, array $cols, array $rows)
{
    if (!$rows) {
        return;
    }
    $derived = BUS_DB_DERIVED[$table] ?? [];
    $all = array_merge($cols, array_keys($derived));
    $sql = 'INSERT INTO "' . $table . '" (' . implode(', ', $all) . ') VALUES (' . implode(', ', array_fill(0, count($all), '?')) . ')';
    $st = $db->pdo()->prepare($sql);
    foreach ($rows as $r) {
        if ($derived) {
            $assoc = array_combine($cols, $r);
            foreach ($derived as $def) {
                $r[] = $def[1]($assoc);
            }
        }
        $st->execute($r);
    }
}

/** 現用資料庫的各表筆數；沒有或讀不到回 null */
function busDbCounts()
{
    if (!SqliteDao::exists(BUS_DB_NAME)) {
        return null;
    }
    try {
        $db = SqliteDao::open(BUS_DB_NAME, ['readonly' => true]);
        $out = [];
        foreach (array_keys(BUS_DB_TABLES) as $t) {
            $out[$t] = $db->tableExists($t) ? (int) $db->value('SELECT COUNT(*) FROM "' . $t . '"') : null;
        }
        $db->close();
        return $out;
    } catch (SqliteDaoException $e) {
        return null;
    }
}

/**
 * 換上前的檢查（第 9 節第 3 步）：
 *   範圍都在；各表筆數和現用版比，落差不超過 BUS_BUILD_MAX_DIFF_PERCENT（$skipDiff 時不比）；必要欄位不空；
 *   站序的站牌都有資料、子路線都有路線、班次的服務日與偏移樣式都在。
 * 回傳 ['problems' => [...], 'diff' => 表 => [舊, 新, 百分比]]
 */
function busDbCheck(SqliteDao $db, array $counts, array $old = null, $skipDiff = false)
{
    $p = [];
    $diff = [];
    $want = array_keys(busScopes());
    $have = array_column($db->all('SELECT scope FROM scope'), 'scope');
    if ($miss = array_diff($want, $have)) {
        $p[] = 'missing scopes: ' . implode(',', $miss);
    }
    foreach (['route', 'subroute', 'seq', 'stop'] as $t) {
        foreach ($want as $s) {
            $n = $t === 'subroute' || $t === 'seq'
                ? (int) $db->value('SELECT COUNT(*) FROM "' . $t . '" WHERE subroute_uid LIKE ?', [$s . '%'])
                : (int) $db->value('SELECT COUNT(*) FROM "' . $t . '" WHERE scope = ?', [$s]);
            if ($n === 0) {
                $p[] = $t . ' has no rows for ' . $s;
            }
        }
    }
    foreach (BUS_DB_REQUIRED as $t => $cols) {
        foreach ($cols as $c) {
            $n = (int) $db->value('SELECT COUNT(*) FROM "' . $t . '" WHERE ' . $c . ' IS NULL OR ' . $c . " = ''");
            if ($n) {
                $p[] = $t . '.' . $c . ' empty in ' . $n . ' rows';
            }
        }
    }
    foreach ([
        'seq without stop'        => 'SELECT COUNT(*) FROM seq LEFT JOIN stop USING (stop_uid) WHERE stop.stop_uid IS NULL',
        'subroute without route'  => 'SELECT COUNT(*) FROM subroute LEFT JOIN route USING (route_uid) WHERE route.route_uid IS NULL',
        'trip without service'    => 'SELECT COUNT(*) FROM trip LEFT JOIN service USING (service_id) WHERE service.service_id IS NULL',
        'trip without offset'     => 'SELECT COUNT(*) FROM trip t LEFT JOIN trip_offset o USING (offset_id) WHERE t.offset_id IS NOT NULL AND o.offset_id IS NULL',
    ] as $what => $sql) {
        $n = (int) $db->value($sql);
        if ($n) {
            $p[] = $what . ': ' . $n;
        }
    }
    $notes = [];
    $n = (int) $db->value('SELECT COUNT(*) FROM stop WHERE lat IS NULL OR lon IS NULL');
    if ($n) {
        $notes[] = 'stop without position: ' . $n;   // 不擋建檔：查不到附近站牌、群組中心點只用有座標的站牌
    }
    if ($old) {
        foreach ($counts as $t => $n) {
            $o = $old[$t] ?? null;
            if (!$o) {
                continue;
            }
            $pct = round(abs($n - $o) * 100 / $o, 1);
            $diff[$t] = [$o, $n, $pct];
            if (!$skipDiff && $pct > BUS_BUILD_MAX_DIFF_PERCENT && $t !== 'quality') {
                $p[] = $t . ' rows changed ' . $pct . '% (' . $o . ' → ' . $n . ')';
            }
        }
    }
    return ['problems' => $p, 'notes' => $notes, 'diff' => $diff];
}

// ================================================================
// 資料庫瀏覽（admin_sqlite）的欄位說明與關聯（登記在 sqlitebrowse.php 的 SQLITEBROWSE_DOCS）

function busDbBrowseDocs()
{
    $d = function ($t) {
        return BUS_DB_TABLES[$t]['title'];
    };
    $sub = ['subroute_uid' => 'SubRouteUID', 'direction' => '方向（0 去程、1 返程；環狀路線依 TDX）',
            'variant' => '變體號：共同經營、站序不同時以業者區分（0 起），站序相同的合併成 0'];
    $subRel = ['subroute_uid' => ['subroute', 'subroute_uid']];
    $mask = '服務星期位元（bit 0＝星期日 … bit 6＝星期六）';
    return [
        'scope' => ['desc' => $d('scope'), 'columns' => [
            'scope' => '範圍代碼（前三碼，例如 TPE、THB）', 'path' => 'TDX 路徑（City/Taipei、InterCity）', 'name' => '中文名',
            'extracted_at' => '中間檔抽取時間', 'sources' => '中間檔的來源原始檔（JSON：API → 路徑、大小、sha1）']],
        'operator' => ['desc' => $d('operator'), 'columns' => [
            'scope' => '範圍代碼', 'operator_id' => 'OperatorID', 'name_zh' => '中文名', 'name_en' => '英文名', 'phone' => '電話',
            'url' => '網址', 'code' => 'OperatorCode'],
            'relations' => ['scope' => ['scope', 'scope']]],
        'route' => ['desc' => $d('route'), 'columns' => [
            'route_uid' => 'RouteUID（前三碼＋RouteID）', 'scope' => '範圍代碼', 'name_zh' => '路線中文名', 'name_en' => '路線英文名',
            'dep_zh' => '起站中文名', 'dep_en' => '起站英文名', 'dest_zh' => '迄站中文名', 'dest_en' => '迄站英文名',
            'route_type' => 'BusRouteType', 'operators' => '業者 OperatorID（JSON 陣列）'],
            'relations' => ['scope' => ['scope', 'scope']]],
        'subroute' => ['desc' => $d('subroute'), 'columns' => $sub + [
            'route_uid' => '所屬 RouteUID（從 StopOfRoute 取，不能由 SubRouteUID 推出）', 'operators' => '業者（JSON 陣列；共同經營時多個）',
            'name_zh' => '子路線中文名', 'name_en' => '子路線英文名', 'first_bus' => '首班車（HH:MM）', 'last_bus' => '末班車',
            'holiday_first_bus' => '假日首班車', 'holiday_last_bus' => '假日末班車'],
            'relations' => ['route_uid' => ['route', 'route_uid']]],
        'seq' => ['desc' => $d('seq'), 'columns' => $sub + [
            'seq' => '站序號（StopSequence 原值，不一定連號）', 'stop_uid' => 'StopUID',
            'boarding' => 'StopBoarding（0 可上下車、1 只可上車、-1 只可下車）；只留國道客運的，其他路線為空＝可上下車'],
            'relations' => $subRel + ['stop_uid' => ['stop', 'stop_uid']]],
        'stop' => ['desc' => $d('stop'), 'columns' => [
            'stop_uid' => 'StopUID', 'scope' => '範圍代碼', 'stop_id' => 'StopID', 'station_id' => 'StationID（同站位的站牌相同；LIE 沒有）',
            'name_zh' => '站牌中文名', 'name_en' => '站牌英文名', 'lat' => '緯度 × 100000（整數）', 'lon' => '經度 × 100000（整數）',
            'city' => 'LocationCityCode',
            'name_key' => '搜尋用：中、英文名正規化（全形轉半形、臺→台、去空白、小寫）後以換行接起來，建檔時算出'],
            'relations' => ['scope' => ['scope', 'scope']]],
        'service' => ['desc' => $d('service'), 'columns' => [
            'service_id' => '服務日代碼（範圍:流水號；同一組 ServiceDay＋SpecialDays 共用）', 'scope' => '範圍代碼',
            'weekmask' => $mask . '；沒有 ServiceDay 時為空', 'holidays' => 'ServiceDay.NationalHolidays（只有 TNN）',
            'tag' => 'ServiceDay.ServiceTag（只有 TXG）',
            'special' => 'SpecialDays 原樣（JSON；ServiceStatus 0 停駛、1 加開；查詢時停駛優先）'],
            'relations' => ['scope' => ['scope', 'scope']]],
        'trip' => ['desc' => $d('trip'), 'columns' => $sub + [
            'operator_id' => '業者 OperatorID', 'service_id' => '服務日代碼', 'dep' => '起站發車時間（自 00:00 起的分鐘）',
            'first_seq' => '起站的站序號', 'offset_id' => '站間偏移樣式（只有起站時間的班次為空，不推算其他站）',
            'trip_id' => 'TripID', 'low_floor' => 'IsLowFloor'],
            'relations' => $subRel + ['service_id' => ['service', 'service_id'], 'offset_id' => ['trip_offset', 'offset_id'],
                                      'operator_id' => ['operator', 'operator_id']]],
        'trip_offset' => ['desc' => $d('trip_offset'), 'columns' => [
            'offset_id' => '樣式代碼（範圍:流水號）', 'scope' => '範圍代碼',
            'stops' => '各站相對起站發車的分鐘（JSON：[站序, 分鐘] 或到離站不同時 [站序, 到站, 離站]）']],
        'freq' => ['desc' => $d('freq'), 'columns' => $sub + [
            'operator_id' => '業者 OperatorID', 'service_id' => '服務日代碼', 'start_min' => '開始（自 00:00 起的分鐘）',
            'end_min' => '結束（分鐘）', 'min_headway' => '最短間隔（分鐘）', 'max_headway' => '最長間隔（分鐘）'],
            'relations' => $subRel + ['service_id' => ['service', 'service_id']]],
        'fare_route' => ['desc' => $d('fare_route'), 'columns' => [
            'scope' => '範圍代碼', 'route_uid' => 'RouteUID', 'subroute_uid' => 'SubRouteUID', 'operator_id' => '業者 OperatorID',
            'module' => '票價模組（section、od、stage、od_raw、fixed、free、none；見 bus_fare.json）', 'params' => '模組參數（JSON）',
            'ref' => '價格來源（設定檔的 ref）'],
            'relations' => $subRel + ['route_uid' => ['route', 'route_uid']]],
        'fare_section' => ['desc' => $d('fare_section'), 'columns' => [
            'subroute_uid' => 'SubRouteUID', 'operator_id' => '業者 OperatorID', 'direction' => '方向',
            'kind' => 'point 分段點、buffer 緩衝區', 'section_seq' => '段序（TDX BufferZones 的 SectionSequence）',
            'origin_stop_id' => '起點 StopID', 'dest_stop_id' => '終點 StopID', 'origin_seq' => '起點站序號', 'dest_seq' => '終點站序號',
            'stop_name' => '設定檔的站名（config 範圍）'],
            'relations' => $subRel],
        'fare_matrix' => ['desc' => $d('fare_matrix'), 'columns' => [
            'subroute_uid' => 'SubRouteUID', 'operator_id' => '業者 OperatorID', 'direction' => '方向',
            'seq_ops' => '起站、迄站所屬業者的站序：同一家為 "op"，不同為 "opA>opB"', 'fare_name' => '票名（stage 的 FareName）',
            'origin_seq' => '起站序號', 'cp' => '迄站依站序只記價格改變處（JSON：[迄站序, 價格, …, 最後迄站序]；null 為缺）'],
            'relations' => $subRel],
        'fare_raw' => ['desc' => $d('fare_raw'), 'columns' => [
            'subroute_uid' => 'SubRouteUID', 'operator_id' => '業者 OperatorID', 'direction' => '方向',
            'origin_stop_id' => '起站 StopID', 'dest_stop_id' => '迄站 StopID', 'fare_name' => '票名', 'price' => '價格（兩個全票價時為 "30/35"）'],
            'relations' => $subRel],
        'fare_text' => ['desc' => $d('fare_text'), 'columns' => [
            'route_uid' => 'RouteUID', 'ticket_zh' => 'TicketPriceDescriptionZh', 'ticket_en' => 'TicketPriceDescriptionEn',
            'buffer_zh' => 'FareBufferZoneDescriptionZh', 'buffer_en' => 'FareBufferZoneDescriptionEn'],
            'relations' => ['route_uid' => ['route', 'route_uid']]],
        'quality' => ['desc' => $d('quality'), 'columns' => [
            'scope' => '範圍代碼', 'target' => '對象（子路線|方向、RouteUID 等）', 'flag' => '旗標（seq_gap、no_schedule、single_day…）',
            'detail' => '細節']],
    ];
}
