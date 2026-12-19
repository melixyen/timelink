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
 */

const BUS_DB_NAME = TRANSPORTS['bus']['db'];
const BUS_DB_SCHEMA_VERSION = 1;   // 資料表結構或轉換規則改變時 +1，強制重建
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

// 建檔後的檢查：必要欄位不空（表 => 欄位）
const BUS_DB_REQUIRED = [
    'route' => ['name_zh'],
    'stop' => ['name_zh', 'lat', 'lon'],
    'seq' => ['stop_uid'],
];

class BusDbIncomplete extends RuntimeException
{
    public $missing = [];
}

class BusDbCheckFailed extends RuntimeException
{
    public $problems = [];
}

function busDbCreateSchema(SqliteDao $db)
{
    foreach (BUS_DB_TABLES as $t => $d) {
        $cols = [];
        foreach ($d['cols'] as $c => $type) {
            $cols[] = trim($c . ' ' . $type);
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
        foreach ($scopes as $s) {
            if ((int) $out['schema'] !== BUS_DB_SCHEMA_VERSION) {
                $out['stale'][$s] = 'schema version changed';
                continue;
            }
            if (!isset($rec[$s])) {
                $out['stale'][$s] = 'scope not built';
                continue;
            }
            // 只看清單檔與中間檔的內容（sha1、戳記），不看檔案修改時間（第 10.1 節）
            $why = busExtractNeeded($s, null, $manifest);
            if ($why !== null) {
                $out['stale'][$s] = 'source changed: ' . preg_replace('/^source changed: /', '', $why);
                continue;
            }
            if ($rec[$s]['extract_stamp'] !== busExtractStamp(busExtractHead($s))) {
                $out['stale'][$s] = 'source changed: extract updated';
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

/**
 * 現有的資料庫能不能用（同 finderDbUsable：同步進行中或換回時，只有來源變了的先用現有的）；
 * 上次建檔失敗、之後資料沒再變（stale 和失敗時相同）也先用現有的
 */
function busDbUsable(array $status)
{
    if ($status['fresh']) {
        return true;
    }
    if ($status['exists'] && $status['failed'] && ($status['failed']['stale'] ?? null) == $status['stale']) {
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
 * 需要時重建（同 finderDbEnsure 的回傳格式，另加 failed）。重建失敗而現有的資料庫還在時，回報失敗、先用現有的；
 * 沒有現有的資料庫時丟例外（BusDbIncomplete 等）。查詢只用整份狀態，$scopes 只影響要看哪些範圍。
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
        try {
            return ['rebuilt' => true, 'report' => busDbBuild(), 'pinned' => null, 'deferred' => false, 'failed' => null];
        } catch (Throwable $e) {
            if (!SqliteDao::exists(BUS_DB_NAME)) {
                throw $e;
            }
            return $kept(busDbStatus($scopes));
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

/** 用中間檔的欄位寫入（欄位要和結構一致，busExtractLoad 已檢查） */
function busDbInsertRows(SqliteDao $db, $table, array $cols, array $rows)
{
    if (!$rows) {
        return;
    }
    $sql = 'INSERT INTO "' . $table . '" (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    $st = $db->pdo()->prepare($sql);
    foreach ($rows as $r) {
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
    return ['problems' => $p, 'diff' => $diff];
}
