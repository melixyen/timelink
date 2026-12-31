<?php
/**
 * 客端 API 的共用層（public_ 與 app_ 開頭的 action）。
 *
 *   public_  任何人、不看身分：結果只隨離線資料更新而變，回應可被 CDN 與瀏覽器快取（ETag、Cache-Control: public）
 *   app_     客端網站與 App：同一個路徑，依 Authorization 判斷 Guest／Member／後臺身分，之後依等級套用限制
 *
 * 共用的回應格式：{"ok": true, "action", "func", "data": …, "meta": {"tier", "dataUpdatedAt", …}}；
 * 失敗沿用 errors.php 的 errorCode／errorName／errorMsg。欄位名稱沿用 TDX 的大寫開頭寫法（StationUID、LineUID…）。
 *
 * 模組：
 *   app.php         身分、回應、參數（extra 等）、子功能分派
 *   trainclass.php  列車的慢車／快車分類與 extra 判斷（設定在 transfer_seed.json 的 ClassChange）
 *   route.php       路由代碼（route）的解析、產生、驗證與顯示文字
 *   public.php      public_station、public_line、public_info
 *   timetable.php   核心 B（點對點時刻表）與 app_trip/direct、app_station、app_train
 *   line.php        app_line/timetable（路線時刻表）
 *   supplement.php  路由補充資料（transfer_route_supplements.json：區間車接力、轉對號、快慢車換車）
 *   trunk.php       中長途分解：生活圈端（到高鐵站、臺鐵大站）＋幹線＋生活圈端（transfer_regions.json 的 Trunk）
 *   routing.php     核心 A（路由演算法：路網層＋同系統快慢車展開）
 *   journey.php     組合：app_trip/routes、route_trains、journeys（串接與分類排序）
 *   fare.php        票價（離線資料 libs/txapi/data/rail_fare.json）：app_trip/fare、fare_table 與查詢函式 railFare()、appFareLeg()
 *   bus.php         公車（離線資料 sqlite/bus.sqlite）：public_bus_route、public_bus_stop；運具未開放回 50321
 *   busfare.php     公車票價：public_bus_fare（段次、起迄、計費站區間等計費模組的查詢）
 *   busod.php       公車起訖：public_bus_od（直達與一次轉乘，不看時刻）
 *   tripnet.php     旅程的鐵路＋公車路由搜尋：找路由（不看時刻）、對時刻
 *   coach.php       旅程的國道客運幹線：從客運反推，兩頭再接轉乘
 *   via.php         旅程的經由站：起點 → 經由 → 終點逐段找走法，接成整趟再對時刻
 *   busruns.php     公車班次推算：某條子路線在某一天幾點開到某一站（旅程、方案查詢用）
 *   ../ai/ai.php    AI 助理：app_ai（連線檢查、SSE 對話；提示文件在 ../ai/prompt/）
 */

require_once __DIR__ . '/../names.php';   // 補充名稱 txapiName()
require_once __DIR__ . '/trainclass.php';
require_once __DIR__ . '/route.php';
require_once __DIR__ . '/public.php';
require_once __DIR__ . '/timetable.php';
require_once __DIR__ . '/routing.php';
require_once __DIR__ . '/indexroute.php';   // 綜合指數找路（生活圈端與短程查詢）
require_once __DIR__ . '/supplement.php';
require_once __DIR__ . '/trunk.php';
require_once __DIR__ . '/localdiv.php';   // 生活圈內的多元性保底（最短距離、轉乘樞紐）
require_once __DIR__ . '/journey.php';
require_once __DIR__ . '/line.php';
require_once __DIR__ . '/fare.php';
require_once __DIR__ . '/bus.php';
require_once __DIR__ . '/place.php';  // 名稱 → 地點（同名時兩端一起挑）
require_once __DIR__ . '/plan.php';   // 一次查完的方案 app_trip/plan（鐵路＋公車）
require_once __DIR__ . '/coach.php';    // 旅程的國道客運幹線（反推，接在 trips.php 後面）
require_once __DIR__ . '/tripnet.php';  // 旅程的鐵路＋公車路由搜尋（找路由、對時刻）
require_once __DIR__ . '/trips.php';  // 首頁的旅程查詢 app_trip/trips（鐵路＋公車，格式同 journeys）
require_once __DIR__ . '/via.php';    // 旅程的經由站（接在 trips.php 後面）
require_once __DIR__ . '/../ai/ai.php';   // AI 助理 app_ai

/** 會員 token 的前綴（會員系統還沒做；後臺 PAT 是 ADMIN_PAT_PREFIX） */
const APP_MEMBER_TOKEN_PREFIX = 'tlm_';

/** extra 位元：排除哪些列車（0＝不排除） */
const APP_EXTRA_NO_EXPRESS = 1;   // 不搭臺鐵對號快車（莒光、自強以上）
const APP_EXTRA_NO_HSR = 2;       // 不搭高鐵
const APP_EXTRA_MAX = 3;
const APP_EXTRA_NO_COACH = 4;     // 不搭國道客運（BusRouteType 13）；只有旅程 app_trip/trips 收，鐵路的查詢用不到

/** public_ 回應的快取秒數（離線資料一天更新一次左右；ETag 讓過期後的重新驗證不必重傳） */
// APP_PUBLIC_MAX_AGE（public_ 回應的 Cache-Control 秒數）：設定項目（libs/config.json）

/** 前端要讀得到的回應標頭（CORS） */
const APP_EXPOSE_HEADERS = 'X-Auth, X-Tier, ETag, X-Query-Limit-Minute, X-Query-Remaining-Minute, X-Query-Limit-Hour, X-Query-Remaining-Hour, X-TDX-Credential, Deprecation';

/** 超過呼叫端給的時間上限（appTick） */
class AppTimeout extends RuntimeException
{
}

/** 記憶體快用完了（appTick） */
class AppMemoryLow extends RuntimeException
{
}

/**
 * 查詢的迴圈裡用：超過 $until（microtime 的秒數，INF＝不限時間）丟 AppTimeout、記憶體快用完丟 AppMemoryLow 停下來。null＝都不檢查。
 * 記憶體看兩條線（Melix 2026-12-29）：
 *   實際用量（memory_get_usage()）超過 APP_PLAN_MEMORY_PERCENT：先清暫存（appMemoryTrim），清完降到那條線的 APP_MEMORY_TRIM_PERCENT% 以下就繼續，不然才停
 *   向系統要的量（memory_get_usage(true)）超過 APP_MEMORY_SYSTEM_PERCENT：先回收零散的空格（gc_mem_caches），還超過才清暫存；本身不會讓查詢停止。
 *     PHP 真正用完記憶體是在要新的一大塊、加上去超過 memory_limit 時，空格多、實際用得不多時這條線防的是這個
 * 向系統要的量那條線：清過一次以後，實際用量要再多用上限的 APP_MEMORY_CLEAN_GAP% 才再清，免得在線的上下一直清、一直重算
 *（實際用量那條線不用：清完要降到 APP_MEMORY_TRIM_PERCENT% 以下才繼續，再碰到時已經多用了一段）
 */
function appTick($until)
{
    if ($until === null) {
        return;
    }
    if (microtime(true) > $until) {
        throw new AppTimeout('timeout');
    }
    $limit = appMemoryLimit();
    if ($limit <= 0) {
        return;
    }
    $max = appMemoryMax();
    $use = memory_get_usage();
    if ($max > 0 && $use > $max) {
        appMemoryTrim();
        $use = memory_get_usage();
        if ($use > $max * APP_MEMORY_TRIM_PERCENT / 100) {
            throw new AppMemoryLow('記憶體用了 ' . intdiv($use, 1048576) . ' MB，超過上限 ' . ini_get('memory_limit') . ' 的 ' . (int) APP_PLAN_MEMORY_PERCENT . '%');
        }
        return;
    }
    $sys = $limit * (int) APP_MEMORY_SYSTEM_PERCENT / 100;
    $last = &appMemoryCleaned();
    if ($sys > 0 && memory_get_usage(true) > $sys && $use >= $last + $limit * APP_MEMORY_CLEAN_GAP / 100) {
        gc_mem_caches();
        if (memory_get_usage(true) > $sys) {
            appMemoryTrim();
        }
        $last = memory_get_usage();
    }
}

/** 清完暫存後要降到停止線的百分之幾以下才繼續；不然馬上又會碰到，一直放、一直重算 */
const APP_MEMORY_TRIM_PERCENT = 92;
/** 上次清完以後，實際用量再多用 memory_limit 的百分之幾才再清 */
const APP_MEMORY_CLEAN_GAP = 5;

/** 上次清完暫存或回收空格後的實際用量（位元組） */
function &appMemoryCleaned()
{
    static $last = 0;
    return $last;
}

/** 放掉可以再算、再讀的暫存：展開過的發車時刻、每個搭乘段的班次、找路線的中間結果；放完把空出來的記憶體還給系統（gc_mem_caches） */
function appMemoryTrim()
{
    $all = &appRouterCache();
    foreach (array_keys($all) as $week) {
        $all[$week]['depCache'] = $all[$week]['stationDep'] = [];
    }
    $memo = &appNetworkPrefixMemo();
    $memo = [];
    $legs = &appLegTrainsMemo();
    $legs = [];
    appRailMinutesTable(true);
    gc_mem_caches();
    $last = &appMemoryCleaned();
    $last = memory_get_usage();
}

/**
 * 找完一輪班次後，實際用量超過 memory_limit 的百分之幾就放掉展開過的發車時刻（appMemoryRoom）。
 * 要高於長途查詢的基本用量（128M 時約 55%～65%），不然每一輪都清、下一輪又全部重讀；也要低於停止線 APP_PLAN_MEMORY_PERCENT
 */
const APP_MEMORY_ROOM_PERCENT = 70;

/**
 * 找完一輪班次時用：放掉 $d（appRouterData）裡展開過的捷運發車時刻。以抵達為準、查末班車時會展開整天的，留著接下來的找路線就沒有空間；要用時會再讀。
 * 用量還少時留著，下一輪比較快
 */
function appMemoryRoom(array &$d)
{
    $limit = appMemoryLimit();
    if ($limit > 0 && memory_get_usage() > $limit * APP_MEMORY_ROOM_PERCENT / 100) {
        $d['depCache'] = $d['stationDep'] = [];
        gc_mem_caches();
    }
}

/** 主機的 memory_limit（位元組）；不限制（-1）或讀不出來時回 0 */
function appMemoryLimit()
{
    if (!preg_match('/^(\d+)\s*([KMG]?)/i', (string) ini_get('memory_limit'), $m)) {
        return 0;
    }
    return (int) ($m[1] * ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($m[2])]);
}

/** 實際用量到多少位元組就先清暫存、清完不夠就停：memory_limit 的 APP_PLAN_MEMORY_PERCENT%；主機不限制（-1）或設定是 0 時回 0 */
function appMemoryMax()
{
    return (int) (appMemoryLimit() * (int) APP_PLAN_MEMORY_PERCENT / 100);
}

/**
 * 這次請求的身分：['tier' => guest|member|admin, 'auth' => none|invalid|member|admin]
 *   - 沒帶 token：guest（X-Auth: none）
 *   - 後臺登入或有效的後臺 PAT：admin（不受客端限制）
 *   - 帶了 token 但無效、過期，或會員 token（會員系統還沒開放）：guest（X-Auth: invalid），前端據此提示重新登入
 */
function appIdentity()
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }
    $h = trim(function_exists('requestAuthorizationHeader') ? requestAuthorizationHeader() : (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    $hasToken = $h !== '' || trim((string) ($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '')) !== '';
    if (function_exists('adminCurrent') && adminCurrent() !== null) {
        return $id = ['tier' => 'admin', 'auth' => 'admin'];
    }
    return $id = ['tier' => 'guest', 'auth' => $hasToken ? 'invalid' : 'none'];
}

/**
 * 已標記 deprecated 的功能（action/func）：照常可以用，成功與失敗的回應都多帶 Deprecation 標頭（RFC 9745，值是標記的時間），
 * 成功時 meta 多一個 deprecated，不帶 func 的功能清單也標出來。since 是標記的日期（台灣時間），use 是改用哪一支。沒有定停用日期，所以不帶 Sunset。
 */
const APP_DEPRECATED = [
    'app_trip/plan' => ['since' => '2026-12-30', 'use' => 'app_trip/trips'],
];

/** 這次請求的功能如果已標記 deprecated，回 APP_DEPRECATED 的那一筆，否則 null */
function appDeprecated($action, $func)
{
    return APP_DEPRECATED[$action . '/' . $func] ?? null;
}

/** 每個 public_／app_ 回應共用的標頭 */
function appHeaders($public)
{
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Expose-Headers: ' . APP_EXPOSE_HEADERS);
    if (!$public) {
        $id = appIdentity();
        header('X-Auth: ' . $id['auth']);
        header('X-Tier: ' . $id['tier']);
    }
}

/** 目前這次請求的 action 與 func（appDispatch 設定） */
function appContext($action = null, $func = null)
{
    static $ctx = ['action' => '', 'func' => ''];
    if ($action !== null) {
        $ctx = ['action' => $action, 'func' => $func];
    }
    return $ctx;
}

/** 這次請求查的運具（預設 rail；公車的 public_bus_* 由 appBusGate 設定）：決定 meta.dataUpdatedAt 讀哪個資料庫 */
function appTransport($t = null)
{
    static $cur = 'rail';
    if ($t !== null) {
        $cur = $t;
    }
    return $cur;
}

/** 這次回應不可快取（例如運具還沒開放、後臺身分先行測試時）：public_ 也改回 Cache-Control: no-store、不帶 ETag */
function appNoStore($set = null)
{
    static $v = false;
    if ($set !== null) {
        $v = (bool) $set;
    }
    return $v;
}

/** 離線資料的建置時間（ISO 8601）；沒有資料庫回 null。$t：運具（預設這次請求的運具） */
function appDataUpdatedAt(?SqliteDao $db = null, $t = null)
{
    static $cache = [];
    $t = $t ?? appTransport();
    if (!array_key_exists($t, $cache)) {
        $v = null;
        try {
            $db = $db ?? SqliteDao::open(transportDbName($t), ['readonly' => true]);
            $v = json_decode((string) $db->value("SELECT value FROM _meta WHERE key = '_built_at'"), true) ?: null;
        } catch (Throwable $e) {
            $v = null;
        }
        $cache[$t] = $v;
    }
    return $cache[$t];
}

/**
 * 成功回應並結束。public_ 加上快取標頭與 ETag（If-None-Match 相同回 304）；app_ 一律不快取（結果可能依身分不同）
 */
function appSend($data, array $meta = [])
{
    appWrite($data, $meta);
    exit;
}

/** appSend 的輸出，不結束程式（程式結束時的收尾函式裡用：那裡 exit 會讓後面的收尾都不執行） */
function appWrite($data, array $meta = [])
{
    $ctx = appContext();
    $public = strpos($ctx['action'], 'public_') === 0;
    appHeaders($public);
    $meta = ($public ? [] : ['tier' => appIdentity()['tier']]) + ['dataUpdatedAt' => appDataUpdatedAt()] + $meta;
    $old = appDeprecated($ctx['action'], $ctx['func']);
    if ($old !== null) {
        $meta['deprecated'] = $old;
    }
    $public = $public && !appNoStore();
    $body = json_encode(['ok' => true, 'action' => $ctx['action'], 'func' => $ctx['func'], 'data' => $data, 'meta' => $meta],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    header('Content-Type: application/json; charset=utf-8');
    if ($public) {
        $etag = '"' . substr(sha1($body), 0, 20) . '"';
        header('Cache-Control: public, max-age=' . APP_PUBLIC_MAX_AGE);
        header('ETag: ' . $etag);
        $inm = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($inm !== '' && in_array($etag, array_map('trim', explode(',', $inm)), true)) {
            http_response_code(304);
            return;
        }
    } else {
        header('Cache-Control: no-store');
    }
    http_response_code(200);
    echo $body;
}

/** 錯誤回應（errors.php 的代碼）；加上客端共用標頭 */
function appFail($code, array $vars = [], array $extra = [])
{
    $ctx = appContext();
    appHeaders(strpos($ctx['action'], 'public_') === 0);
    appError($code, $vars, $extra);
}

/**
 * 子功能分派：$funcs = ['list' => [處理函式, 說明, 參數說明, 範例], …]。
 * 沒帶 func 回功能清單（JSON），不認得的 func 回 40022
 */
function appDispatch($action, array $funcs)
{
    $func = strtolower(trim((string) ($_GET['func'] ?? '')));
    appContext($action, $func);
    if ($func === '') {
        $list = [];
        foreach ($funcs as $name => $f) {
            $list[] = ['func' => $name, 'url' => txapiUrl($action, $name), 'desc' => $f[1], 'params' => $f[2], 'example' => $f[3]]
                + (($old = appDeprecated($action, $name)) !== null ? ['deprecated' => true, 'replacement' => $old['use']] : []);
        }
        appSend(['funcs' => $list, 'readme' => txapiUrl('readme')]);
    }
    if (!isset($funcs[$func])) {
        appFail(40022, ['func' => $action . '/' . $func], ['funcs' => array_keys($funcs)]);
    }
    $old = appDeprecated($action, $func);
    if ($old !== null) {   // 執行前就設好：參數錯誤、次數超過、記憶體用完的回應也帶到
        header('Deprecation: @' . (new DateTime($old['since'], new DateTimeZone('Asia/Taipei')))->getTimestamp());
    }
    call_user_func($funcs[$func][0]);
}

// ================================================================
// 參數

/** 字串參數（去掉前後空白）；沒給回 $default */
function appParam($name, $default = null)
{
    $v = $_GET[$name] ?? null;
    if (is_array($v)) {
        appFail(40020, ['param' => $name, 'detail' => '只能給一個值']);
    }
    $v = $v === null ? '' : trim((string) $v);
    return $v === '' ? $default : $v;
}

/** 必填參數 */
function appParamRequired($name, $hint)
{
    $v = appParam($name);
    if ($v === null) {
        appFail(40021, ['param' => $name, 'detail' => $hint]);
    }
    return $v;
}

/** 整數參數（含上下限）；沒給回 $default */
function appParamInt($name, $default, $min, $max)
{
    $v = appParam($name);
    if ($v === null) {
        return $default;
    }
    if (!preg_match('/^-?\d+$/', $v) || (int) $v < $min || (int) $v > $max) {
        appFail(40020, ['param' => $name, 'detail' => "要是 {$min}～{$max} 的整數"]);
    }
    return (int) $v;
}

/** 逗號分隔的清單參數（大寫、去重） */
function appParamList($name)
{
    $v = appParam($name);
    if ($v === null) {
        return [];
    }
    return array_values(array_unique(array_filter(array_map('trim', explode(',', strtoupper($v))), 'strlen')));
}

/** extra：排除的列車等級位元（0～3，預設 0＝不排除）。bit 1＝不搭臺鐵對號快車（莒光、自強以上），bit 2＝不搭高鐵。$coach：也收 bit 4＝不搭國道客運（0～7） */
function appParamExtra($coach = false)
{
    $v = appParam('extra', '0');
    if (!preg_match('/^[0-9]$/', $v) || (int) $v > APP_EXTRA_MAX + ($coach ? APP_EXTRA_NO_COACH : 0)) {
        appFail(40020, ['param' => 'extra', 'detail' => $coach ? '要是 0～7：1＝不搭臺鐵對號快車（莒光、自強以上）、2＝不搭高鐵、4＝不搭國道客運，要排除幾種就相加，0＝不排除'
                                                                : '要是 0～3：0＝不排除，1＝不搭臺鐵對號快車（莒光、自強以上），2＝不搭高鐵，3＝兩者都不搭']);
    }
    return (int) $v;
}

/** 系統代碼清單參數（system=TRA,TRTC）；不認得的回 40020 */
function appParamSystems($name = 'system')
{
    $list = appParamList($name);
    $all = array_merge(FINDER_TRAIN_SYSTEMS, FINDERDB_METRO_SYSTEMS);
    foreach ($list as $s) {
        if (!in_array($s, $all, true)) {
            appFail(40020, ['param' => $name, 'detail' => '不認得的系統代碼 ' . $s . '，可用：' . implode('、', $all)]);
        }
    }
    return $list;
}

// ================================================================
// 資料

/** 開啟離線資料庫（唯讀）與轉乘群組；還沒準備好回 503（50320），正在重建、等太久回 50325 */
function appDb(?array $tables = null)
{
    static $db = null;
    if ($db !== null) {
        return $db;
    }
    try {
        finderDbEnsure($tables ?? TRANSFER_TABLES);
        $db = SqliteDao::open(FINDERDB_NAME, ['readonly' => true]);
    } catch (RebuildBusy $e) {
        throw $e;   // 入口（actionRun）回 50325
    } catch (FinderDbIncomplete $e) {
        appFail(50320, ['detail' => '靜態資料還沒下載完整'], ['missing' => $e->missing]);
    } catch (Throwable $e) {
        appFail(50320, ['detail' => '離線資料庫無法開啟']);
    }
    if (!transferLoadGroups()) {
        appFail(50320, ['detail' => '轉乘群組還沒產生']);
    }
    return $db;
}

/** 路網模型（車站名稱、路線站序、轉乘群組、步行分鐘…，見 transfer/network.php） */
function appModel()
{
    return transferNetworkModel(appDb());
}

/** 車站參數 → StationUID（接受 TDX 寫法與大小寫差異）；找不到回 404（40420） */
function appStationParam($name, $hint = '車站代碼 StationUID，例如 TRA-1000')
{
    $v = appParamRequired($name, $hint);
    $p = finderParseUID($v);
    $row = $p ? finderStation(appDb(), $p[0], $p[1]) : null;
    if (!$row) {
        appFail(40420, ['what' => '車站', 'id' => $v]);
    }
    return $row['uid'];
}

/** 路線參數 → LineUID（不分大小寫）；找不到回 404（40420） */
function appLineParam($name, $hint = '路線代碼 LineUID，例如 TRA-WL、TRTC-BL')
{
    $v = appParamRequired($name, $hint);
    $m = appModel();
    foreach (array_keys($m['lineStations']) as $lu) {
        if (strcasecmp($lu, $v) === 0) {
            return $lu;
        }
    }
    appFail(40420, ['what' => '路線', 'id' => $v]);
}
