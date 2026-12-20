<?php
/**
 * 運具（transport）：離線資料依交通工具分開存放、分開建資料庫。
 *
 * 資料來源（service，例如 tdx）與運具是兩個維度：鐵路與公車都是 TDX 的資料（service=tdx），
 * 用 transport 區分。離線資料的 API（/txapi/download、/txapi/admin_download、/txapi/admin_download_to_sqlite）
 * 一律要帶 transport：rail、bus 或 all（全部已提供的運具）；沒帶或值不對回 400。
 *
 * 這是架構面的對照（不是給人調整的設定），所以寫成 PHP 常數。新增運具時在 TRANSPORTS 加一列，
 * 做好資料庫的建檔函式後登記到 TRANSPORT_DB_FUNCS，相關 API 就會開放。
 *
 * 各運具的路徑（資料根目錄底下，見 libs/env_path.php）：
 *   download/tdx/<TDX 路徑>.json            原始檔；屬於哪個運具看 tdx_paths
 *   download/tdx.<transport>.syncing        同步進行中的標記
 *   sqlite/<db>.sqlite                      離線資料庫；換上新版時保留 <db>_backup、<db>_backup_old 兩份
 *   mirror_files（運具有附加檔時）           mirror 時一起帶的檔（相對資料根目錄；結尾 / 是目錄）：公車的中間檔與清單檔
 */

const TRANSPORTS = [
    'rail' => ['db' => 'rail', 'tdx_paths' => ['/v2/Rail/', '/v3/Rail/'], 'title' => '軌道',     'core' => true],
    'bus'  => ['db' => 'bus',  'tdx_paths' => ['/v2/Bus/'],               'title' => '公車客運', 'core' => false,
               'mirror_files' => ['download/tdx.extract/bus/', 'download/tdx.bus.manifest.json']],
];

// 參數值 all：全部已提供的運具
const TRANSPORT_ALL = 'all';

// 各運具資料庫的處理函式（函式名稱）：狀態、確保最新（過期就重建）、整份重建；mirror：附加檔（mirror 路徑 => 檔案）。
// 還沒做好的運具不列，相關 API 回 501「尚未提供」
// usable：現有的資料庫能不能用（status 的結果 → bool）；open_check：開放前檢查（非核心運具，回 ['ok', 'problems', 'summary']）；
// download_status：admin_download/status 另外附的下載狀態（回陣列，併進該運具的狀態）
const TRANSPORT_DB_FUNCS = [
    'rail' => ['status' => 'finderDbStatus', 'ensure' => 'finderDbEnsure', 'build' => 'finderDbBuild', 'usable' => 'finderDbUsable'],
    'bus'  => ['status' => 'busDbStatus',    'ensure' => 'busDbEnsure',    'build' => 'busDbBuild',    'usable' => 'busDbUsable',
               'mirror' => 'busMirrorFiles', 'open_check' => 'busOpenCheck', 'download_status' => 'busDownloadStatus'],
];

// 各運具資料庫結構版本的常數名稱（常數定義在 finderdb.php、busdb.php，這個檔先載入，所以只記名稱）：換回時比對備份的 schema_version
const TRANSPORT_DB_SCHEMA = ['rail' => 'FINDERDB_SCHEMA_VERSION', 'bus' => 'BUS_DB_SCHEMA_VERSION'];

// 運具開放狀態檔（不進版控；admin_transport 經開放前檢查後寫入，不開放給設定管理頁直接改）：
//   {"bus": {"open": true, "changed_at": "…", "changed_by": "…"}, "history": [{"transport", "open", "at", "by"}, …]}
// 用函式不用常數：pipeline.php 只載入這個檔（不載入 config.php），定義時還沒有 APP_CUSTOM_LIBS
const TRANSPORT_HISTORY_KEEP = 50;   // 開關紀錄保留筆數

/** 開放狀態檔的路徑 */
function transportOpenFile()
{
    return APP_CUSTOM_LIBS . '/txapi/transports.json';
}

/** 開放狀態檔的內容（每次重讀） */
function transportState()
{
    $file = transportOpenFile();
    $j = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($j) ? $j : [];
}

/** 改開放狀態並記一筆紀錄；讀、改、寫全程持鎖（同時開關不會互相蓋掉），寫不進去丟例外 */
function transportSetOpen($t, $open, $by)
{
    $file = transportOpenFile();
    if (!is_dir(dirname($file))) {
        @mkdir(dirname($file), 0755, true);
    }
    $lock = @fopen($file . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('cannot lock custom/libs/txapi/transports.json');
    }
    try {
        $st = transportState();
        $at = downloadFmtTime(time());
        $st[$t] = ['open' => (bool) $open, 'changed_at' => $at, 'changed_by' => $by];
        $hist = $st['history'] ?? [];
        array_unshift($hist, ['transport' => $t, 'open' => (bool) $open, 'at' => $at, 'by' => $by]);
        $st['history'] = array_slice($hist, 0, TRANSPORT_HISTORY_KEEP);
        $json = json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $tmp = $file . '.' . getmypid() . '.tmp';   // 先寫暫存檔再改名：讀的一方不會讀到寫一半的檔
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('cannot write custom/libs/txapi/transports.json');
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    transportOpen(null);   // 清掉這次請求的快取
    return $st[$t];
}

/**
 * 運具是否已對外開放：核心運具（core）一律開放；其他運具看 custom/libs/txapi/transports.json 的 {"<transport>": {"open": true}}。
 * 沒有這個檔或沒列的運具＝未開放（該運具的 public_ 查詢回 50321，後臺身分照常可查）。$t＝null：清掉快取
 */
function transportOpen($t)
{
    static $state = null;
    if ($t === null) {
        $state = null;
        return false;
    }
    if (!isset(TRANSPORTS[$t])) {
        return false;
    }
    if (!empty(TRANSPORTS[$t]['core'])) {
        return true;
    }
    $state = $state ?? transportState();
    return !empty($state[$t]['open']);
}

/**
 * 運具的資料庫能不能提供查詢（public_info/init、後臺開關頁用）：存在，而且最新、usable，或過期原因都只是來源檔有變
 * （查詢時會自動重建，重建失敗也先用現有的）。結構版本改了、缺表、讀不到時不算。回傳 [bool, status]
 */
function transportUsable($t)
{
    if (!transportImplemented($t)) {
        return [false, null];
    }
    try {
        $st = transportDbCall($t, 'status');
    } catch (Throwable $e) {
        return [false, null];
    }
    if (empty($st['exists'])) {
        return [false, $st];
    }
    if ($st['fresh'] || transportDbCall($t, 'usable', [$st])) {
        return [true, $st];
    }
    foreach ($st['stale'] as $reason) {
        if (strncmp($reason, 'source changed', 14) !== 0) {
            return [false, $st];
        }
    }
    return [true, $st];
}

/** 運具是否已提供（有資料庫的建檔函式） */
function transportImplemented($t)
{
    return isset(TRANSPORT_DB_FUNCS[$t]);
}

/** 已提供的運具 */
function transportImplementedList()
{
    return array_values(array_filter(array_keys(TRANSPORTS), 'transportImplemented'));
}

/** 參數可用的值（TRANSPORTS 的鍵＋all） */
function transportValues()
{
    return array_merge(array_keys(TRANSPORTS), [TRANSPORT_ALL]);
}

/** TDX 路徑屬於哪個運具（看 tdx_paths 的開頭）；都不屬於回 null */
function transportOfPath($path)
{
    foreach (TRANSPORTS as $t => $cfg) {
        foreach ($cfg['tdx_paths'] as $prefix) {
            if (strncmp((string) $path, $prefix, strlen($prefix)) === 0) {
                return $t;
            }
        }
    }
    return null;
}

/** 運具的資料庫名稱（SqliteDao 用的名稱，sqlite/<名稱>.sqlite） */
function transportDbName($t)
{
    return TRANSPORTS[$t]['db'];
}

/**
 * 讀 transport 參數，回傳要處理的運具清單（all 展開成已提供的運具）。
 * 沒帶或值不對回 400；指定了還沒提供的運具回 501。$allowAll＝false 時不接受 all（例如 rollback 一次只換一個）
 */
function transportParam($allowAll = true)
{
    $v = strtolower(trim((string) ($_GET['transport'] ?? '')));
    $values = $allowAll ? transportValues() : array_keys(TRANSPORTS);
    if ($v === '' || !in_array($v, $values, true)) {
        sendJson(400, ['ok' => false, 'error' => $v === '' ? 'Missing transport' : 'Unknown transport: ' . $v,
                       'transports' => $values,
                       'hint' => 'transport 必帶：' . implode('、', array_keys(TRANSPORTS)) . ($allowAll ? '，或 all（全部已提供的運具）' : '')]);
    }
    if ($v === TRANSPORT_ALL) {
        return transportImplementedList();
    }
    if (!transportImplemented($v)) {
        sendJson(501, ['ok' => false, 'error' => 'Transport not available yet: ' . $v, 'message' => TRANSPORTS[$v]['title'] . '的離線資料尚未提供',
                       'available' => transportImplementedList()]);
    }
    return [$v];
}

/** 參數原值（回應裡標示用）：rail、bus 或 all */
function transportParamRaw()
{
    return strtolower(trim((string) ($_GET['transport'] ?? '')));
}

/** 呼叫運具資料庫的處理函式（$kind：status、ensure、build） */
function transportDbCall($t, $kind, array $args = [])
{
    return call_user_func_array(TRANSPORT_DB_FUNCS[$t][$kind], $args);
}
