<?php
/**
 * 自訂功能的 Markdown 操作文件。
 *
 * 由 /txapi/readme 輸出。網站根路徑（GET /）維持回傳健康檢查 JSON，
 * 並在其中附上 readme 連結，讓 AI agent 或開發者知道去哪裡讀文件。
 * 文件中的快取時間、開關、允許網域都是即時讀取目前設定，改 custom/libs/config.json 後會自動反映（私人設定只顯示預設值）。
 * 不會輸出任何金鑰或密碼。
 */

function docsFmtSeconds($s)
{
    $s = (int) $s;
    if ($s % 86400 === 0) {
        return ($s / 86400) . ' 天';
    }
    if ($s % 3600 === 0) {
        return ($s / 3600) . ' 小時';
    }
    if ($s % 60 === 0) {
        return ($s / 60) . ' 分鐘';
    }
    return $s . ' 秒';
}

function docsRender()
{
    $host = $_SERVER['HTTP_HOST'] ?? SITE_HOST;
    $po = configPublicOrigins();
    $origins = implode('、', array_map(function ($o) {
        if ($o === 'null') return '`null`（直接從硬碟開啟的 HTML 等）';
        if ($o === '') return '（沒有 Origin／Referer）';
        return '`' . $o . '`';
    }, $po['shown'])) ?: '（無）';
    if ($po['customized']) {
        $origins .= '，以及設定在 custom 內的自訂網域（不公開顯示）';
    }
    $hasCache = function_exists('cachePolicy');
    $cacheOn = $hasCache && !railCacheDisabled();

    $actions = '';
    foreach (APP_ACTIONS as $name => $fn) {
        $actions .= '| `' . $name . '` | `/txapi/' . $name . '` | ' . (function_exists($fn) ? '可用' : '未載入') . " |\n";
    }

    $policy = '';
    if ($hasCache) {
        $rs = cachePolicy('rail', 'static');
        $rt = cachePolicy('rail', 'timetable');
        $bs = cachePolicy('bus', 'static');
        $bt = cachePolicy('bus', 'timetable');
        $daily = cacheSetting('RAIL_CACHE_DAILY', 3600);
        $past = cacheSetting('RAIL_CACHE_DAILY_PAST', 365 * 86400);
        $f = 'docsFmtSeconds';
        $policy = <<<MD
| 模式 | 分類 | 新鮮期（過了向 TDX 確認） | 最長保存（過了整份重抓） | config 常數 |
| --- | --- | --- | --- | --- |
| 軌道 | 靜態資料 | {$f($rs['fresh'])} | {$f($rs['max'])} | `RAIL_CACHE_STATIC_FRESH`、`RAIL_CACHE_STATIC_MAX` |
| 軌道 | 定期時刻表 | {$f($rt['fresh'])} | {$f($rt['max'])} | `RAIL_CACHE_TIMETABLE` |
| 軌道 | Today 時刻表 | 到台灣時間午夜 | 同左 | — |
| 軌道 | 今天與未來日期時刻表 | {$f($daily)} | 同左 | `RAIL_CACHE_DAILY` |
| 軌道 | 過去日期時刻表 | {$f($past)} | 同左 | `RAIL_CACHE_DAILY_PAST` |
| 公車 | 靜態資料 | {$f($bs['fresh'])} | {$f($bs['max'])} | `BUS_CACHE_STATIC_FRESH`、`BUS_CACHE_STATIC_MAX` |
| 公車 | 班表 | {$f($bt['fresh'])} | {$f($bt['max'])} | `BUS_CACHE_TIMETABLE` |
MD;
    }

    $list = function ($mode, $cat) {
        if (!defined('CACHE_RULES')) {
            return '—';
        }
        $names = array_keys(array_filter(CACHE_RULES[$mode], function ($c) use ($cat) { return $c === $cat; }));
        return implode('、', array_map(function ($n) { return '`' . $n . '`'; }, $names));
    };
    $railStatic = $list('rail', 'static');
    $railTime = $list('rail', 'timetable');
    $railDaily = $list('rail', 'daily');
    $busStatic = $list('bus', 'static');
    $busTime = $list('bus', 'timetable');
    $cacheState = $hasCache ? ($cacheOn ? '**啟用中**' : '**已停用**（`DISABLE_CACHE = true`）') : '未載入';
    $configured = isConfigured() ? '已設定' : '**未設定**';
    $product = PRODUCT_NAME;
    $service = PRODUCT_SERVICE_NAME;
    $ql = function_exists('queryLimitSettings') ? queryLimitSettings() : ['minute' => 0, 'hour' => 0, 'range' => 0];
    $qMin = queryLimitText($ql['minute']);
    $qHour = queryLimitText($ql['hour']);
    $qRange = queryLimitText($ql['range'], 'minutes');
    $depCount = APP_DEPARTURES_COUNT_DEFAULT;
    $aiMin = (int) QUERY_AI_CHAT_IP_TIMES;
    $aiMinSec = (int) QUERY_AI_CHAT_IP_SECONDS;
    $aiDay = (int) QUERY_AI_CHAT_DAY_TIMES;
    $aiDaySec = (int) QUERY_AI_CHAT_DAY_SECONDS;
    $journeyRoutes = APP_JOURNEY_ROUTES;
    $fullSec = APP_JOURNEY_FULL_SECONDS;
    $fullIp = (int) QUERY_FULL_SEARCH_IP_SECONDS;
    $nearMin = (int) QUERY_NEAR_RANGE_MINUTES;
    $ld = appLocalDivConfig();   // 生活圈內的多元性保底（transfer_regions.json 的 LocalDiversity）
    list($ldSlow, $ldSpread, $ldMax) = [$ld['HubSlowerPercent'], $ld['HubSpreadPercent'], $ld['HubMaxRoutes']];
    $fullTimes = (int) QUERY_FULL_SEARCH_IP_TIMES;
    $planSec = (int) QUERY_PLAN_IP_SECONDS;
    $planTimes = (int) QUERY_PLAN_IP_TIMES;
    $tripsSec = (int) QUERY_TRIPS_IP_SECONDS;
    $tripsTimes = (int) QUERY_TRIPS_IP_TIMES;
    $tripsRun = (int) QUERY_TRIPS_IP_RUNNING;
    $planMeters = max(1, (int) APP_NEAREST_MAX_METERS);
    $landKm = max(1, (int) APP_TRIPS_LAND_KM);
    $stopQueryMin = max(1, (int) APP_BUS_STOP_QUERY_MIN);
    $planMax = (int) APP_PLAN_SECONDS;
    $planRun = (int) QUERY_PLAN_IP_RUNNING;
    $planWait = (int) APP_PLAN_BUS_WAIT;
    $planMore = (int) APP_PLAN_MORE_STATIONS;
    $mirrorSec = (int) QUERY_MIRROR_IP_SECONDS;
    $mirrorTimes = (int) QUERY_MIRROR_IP_TIMES;
    $railFiles = count(downloadCatalog('tdx', ['rail']));
    $transportValues = implode('、', array_map(function ($v) { return '`' . $v . '`'; }, transportValues()));
    $transportDbs = implode('、', array_map(function ($t) { return '`' . $t . '`→`sqlite/' . TRANSPORTS[$t]['db'] . '.sqlite`'; }, array_keys(TRANSPORTS)));
    $dlSec = (int) QUERY_DOWNLOAD_IP_SECONDS;
    $dlTimes = (int) QUERY_DOWNLOAD_IP_TIMES;
    $cfgTable = docsConfigTable();
    $logDays = (int) ADMIN_LOG_RETENTION_DAYS;
    $setupHours = (int) ADMIN_SETUP_HOURS;
    $trafficDays = (int) TRAFFIC_LOG_RETENTION_DAYS;
    $adminRoutes = "| 權限路由 | 讀取 | 寫入 |\n| --- | --- | --- |\n";
    foreach (ADMIN_ROUTES as $r => $x) {
        $adminRoutes .= '| `' . $r . '`（' . $x[0] . '） | ' . $x[1] . ' | ' . $x[2] . " |\n";
    }

    $busScopeCount = count(busScopes());
    $busScopeList = implode('、', array_map(function ($c, $x) { return '`' . $c . '`' . $x['name']; }, array_keys(busScopes()), busScopes()));
    $busLimitDef = (int) APP_BUS_SEARCH_LIMIT_DEFAULT;
    $busLimitMax = (int) APP_BUS_SEARCH_LIMIT_MAX;
    $busRadiusDef = (int) APP_BUS_NEARBY_RADIUS_DEFAULT;
    $busRadiusMax = (int) APP_BUS_NEARBY_RADIUS_MAX;
    $busFreeway = (int) APP_BUS_OD_FREEWAY_PERCENT;
    $busLongKm = round((int) APP_BUS_OD_LONG_METERS / 1000, 1);
    $busLong = (int) APP_BUS_OD_LONG_PERCENT;
    $nearestMax = (int) APP_NEAREST_MAX_METERS;
    $busTitle = TRANSPORTS['bus']['title'];
    $coreTitles = implode('、', array_map(function ($c) { return $c['title']; }, array_filter(TRANSPORTS, function ($c) { return !empty($c['core']); })));
    $busOpen = transportOpen('bus') ? '**已開放**' : '**未開放**（回 503，`errorCode` 50321；後臺身分照常可查，回應不快取）';
    $agentGuide = docsAgentGuideUrl();
    return <<<MD
# {$product}

> **AI agent：要用自然語言幫使用者查路線、班次，先讀 [{$agentGuide}]({$agentGuide})**（查詢指引：站名解析、意圖與參數對照、怎麼讀結果、資料限制）。
> 指引加上車站與路線代碼表（放進 prompt 用）：`https://{$host}/llms-full.txt`；只有代碼表：`/txapi/readme/stations`（`lang`、`system`）。本文件是完整參考。

{$product} 由兩部分組成：

- **{$service}**（`/api/`）：把前端對 TDX（運輸資料流通服務）的請求轉發過去，由本服務代管 access token，
  並把查過的資料存進快取以節省 TDX 用量
- **查詢服務**（`/txapi/`）：定期從 TDX 更新離線資料，建構時刻、轉乘等查詢

- TDX 金鑰：{$configured}
- 靜態資料快取：{$cacheState}

## {$service} 用法

把原本打 `https://tdx.transportdata.tw` 的網址換成 `https://{$host}`，路徑與參數完全不變：

```
https://{$host}/api/basic/v2/Rail/TRA/Station?\$format=JSON
→ https://tdx.transportdata.tw/api/basic/v2/Rail/TRA/Station?\$format=JSON
```

- 只轉發 `/api/` 開頭的路徑，方法限 GET、HEAD、POST
- **CORS 全面開放**：所有回應都帶 `Access-Control-Allow-Origin: *`，任何網頁都能呼叫、也讀得到錯誤訊息；
  preflight（OPTIONS）一律回 204
- **來源限制在伺服器端判斷**：看 `Origin`，沒有時看 `Referer`，不在允許名單內就回
  `403 {"Message":"Origin not allowed.","origin":"…"}`、不轉發。目前允許：{$origins}
- TDX 的流量限制是整把金鑰共用，可用 `/txapi/ratelimit` 查詢（只統計本服務的金鑰）

## 金鑰：用本服務的，或自帶

預設由本服務代管 TDX 金鑰，前端什麼都不用帶。想改用自己的 TDX 額度時，照原本呼叫 TDX 的方式帶上憑證即可：

| 情況 | 前端怎麼帶 | 本服務的行為 |
| --- | --- | --- |
| 用本服務的金鑰 | 不帶 `Authorization`，或 `Authorization: Bearer auto` | 用設定檔（custom/libs/config.json）的金鑰換 token 並轉發 |
| 自帶 access token | `X-TDX-Authorization: Bearer <你的 access token>`（建議），或 `Authorization: Bearer <你的 access token>` | 原樣使用你的 token 轉發；401、429 等錯誤直接回給你，不會改用本服務的金鑰 |
| 自帶金鑰換 token | POST `/auth/realms/TDXConnect/protocol/openid-connect/token`，body 帶 `grant_type=client_credentials&client_id=<ID>&client_secret=<SECRET>` | 轉給 TDX 換真的 token，原樣回傳 |
| 舊版前端換 token | 同上路徑，但不帶 `client_secret` 或值為 `auto` | 回傳假 token `tdx-proxy`，之後帶著它呼叫 API 會自動改用本服務的金鑰 |

- `Authorization` 不是 `Bearer` 格式（例如舊 PTX 的 hmac 簽章）時一律視為沒帶，改用本服務的金鑰
- `Bearer auto`、`Bearer tdx-proxy`，以及 rocptx library 未設定金鑰時預設送出的
  `Bearer FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF`，都代表「用本服務的金鑰」；
  換 token 時 `client_secret` 為 `auto` 或這組 FFFF 預設值，也一律回傳假 token
- 因此使用 rocptx 時，只要把請求網址從 `tdx.transportdata.tw` 換成本服務即可，不需要設定金鑰或呼叫 `initToken`
- 自帶 token 的請求不計入 `/txapi/ratelimit` 的統計；可快取的資料仍會共用快取，命中時不會消耗你的額度
- 兩個標頭都有時以 `X-TDX-Authorization` 為準（值是 `auto` 等別名＝明確用本服務的金鑰）；這個標頭不會轉給 TDX
- 實際向 TDX 發出請求時，回應帶 `X-TDX-Credential`：`user`（用了你的 token）或 `server`（本服務的金鑰）；快取命中沒有呼叫 TDX 就不帶

## 自訂功能：txapi（`/txapi/`）

本站自訂的 API 都在 `/txapi/` 底下（TimeLink eXecute API），TDX 原樣轉發在 `/api/`，兩者不重疊：

```
GET https://{$host}/txapi/<action>                 例如 /txapi/readme
GET https://{$host}/txapi/<action>/<func>?參數     例如 /txapi/app_trip/journeys?from=…&to=…
GET https://{$host}/txapi                          action 清單（JSON）
```

action 是第二層、func 是第三層（沒有 func 的 action 只有兩層），其餘參數一律放網址參數。
需要後臺身分的 action 一律以 `admin_` 開頭（帶 `Authorization: Bearer <PAT>`）。
不支援 `/?action=` 寫法（回 404，錯誤代碼 40402）。
除了 `readme` 與各 action 的說明文件（Markdown），其餘回應都是 JSON（`ok` 表示成功與否）。

| action | 網址 | 狀態 |
| --- | --- | --- |
{$actions}
### `/txapi/readme` — 本文件

```
GET https://{$host}/txapi/readme
```

回傳這份 Markdown 文件。快取時間、開關、允許網域都是即時讀取目前設定。

### `/txapi/status` — 健康檢查

```
GET https://{$host}/
GET https://{$host}/txapi/status
```

兩者相同：回傳 `service`、`configured`（是否已設定 TDX 金鑰），以及本文件的網址 `readme`。
不需要密碼，不消耗 TDX 額度。

### `/txapi/ratelimit` — 流量限制

```
GET https://{$host}/txapi/ratelimit[?probe=1]
```

每次轉發 TDX 時都會記下回應裡的限流 header，查詢時直接讀紀錄，不消耗額度。

| 參數 | 說明 |
| --- | --- |
| `probe=1` | 實際打一支很小的 TDX API 取得最新數字（消耗 1 次額度）；距上次紀錄不到 30 秒時會略過 |

回傳重點：

- `tdx.limits`：各時間窗口的 `limit`、`remaining`、`used`
- `tdx.reset_in`：窗口還有幾秒重置；`tdx.stale` 為 `true` 表示紀錄已過期、數字僅供參考
- `proxy`：今天呼叫 TDX 的次數、被限流（429）的次數、每分鐘最高呼叫數、昨天的統計

不需要密碼。

### `/txapi/monitor` — 監控資訊

```
GET https://{$host}/txapi/monitor
```

給監控面板用的公開資訊，不需要密碼，不消耗 TDX 額度，也不能清除快取：

- `service`：金鑰是否已設定、允許的網域
- `ratelimit`：與 `/txapi/ratelimit` 相同的流量紀錄
- `cache`：快取開關、各模式筆數與容量、命中統計、目前的快取時間設定，以及每一筆快取的清單
- `download`、`transports`：依運具分開的下載清單、資料庫狀態與是否對外開放（公車另有各範圍的資料版本與上次檢查時間）

### 監控面板 `/panel/`

```
https://{$host}/panel/
```

手機優先的 Vue 3 單頁面板（CDN 載入、不需 build），讀 `/txapi/monitor` 顯示服務狀態、TDX 流量、
快取容量、快取時間設定與快取清單，可搜尋、篩選，每 60 秒自動更新。
分頁：`#/` 總覽、`#/cache` 快取統計、`#/list` 快取清單、`#/download` 下載狀態。
只顯示公開資訊，沒有登入功能。頁尾顯示 TDX 資料來源聲明與所屬單位（設定的 `SITE_NOTICE_HTML`、`ORG_NAME_HTML`）。
檔案在 `libs/html/panel/`（架構說明見其中的 `README.md`），由 `.htaccess` 對應。

### `/txapi/download` — 靜態資料下載（寫入）

```
GET https://{$host}/txapi/download                                         說明（Markdown）
GET https://{$host}/txapi/download/list?service=tdx&transport=rail                   可下載清單（JSON）
GET https://{$host}/txapi/download/download?service=tdx&transport=rail&path=/v2/Rail/TRA/Station   下載檔案
```

把 TDX 的完整靜態資料存到伺服器、以檔案下載提供，目錄結構對應 API 路徑（`download/tdx/v2/Rail/TRA/Station.json`）。
`service` 是資料來源（`tdx`），`transport` 是運具（{$transportValues}；`all`＝全部已提供的運具），除了說明以外都**必帶**，
沒帶回 400（2026-12 起；舊的呼叫方式要補上）。各運具的原始檔目錄、同步標記與離線資料庫分開（{$transportDbs}），互不干擾。
鐵路的範圍為軌道轉乘查詢所需的最小基礎資料：臺鐵、高鐵、臺北捷運、新北捷運（環狀線、三鶯線、淡海輕軌、安坑輕軌）、
機場捷運、臺中捷運、高雄捷運與輕軌的車站、路線、站序與里程、轉乘、定期時刻，與捷運站間行駛時間，共 {$railFiles} 個檔案。
能由其他項目推導的 API 不下載，推導方式、分組與清單見 `/txapi/download` 的說明；同步在後臺 `/txapi/admin_download`（`func=sync`，分批進行）。

### `/txapi/finder` — 靜態資料查詢（讀取）

```
GET https://{$host}/txapi/finder                                           說明（Markdown）
GET https://{$host}/txapi/finder/list                                 可用功能、依賴的資料表、是否最新（JSON）
GET https://{$host}/txapi/finder/rail_station_time?station=TRA-1000&week=1     某站某星期幾全日時刻
GET https://{$host}/txapi/finder/rail_train_time?key=TRA-123                   列車與完整停靠站
GET https://{$host}/txapi/finder/rail_stations?operator=TRTC                    營運單位 → 路線 → 站序的車站清單與路線代表色
GET https://{$host}/txapi/finder/metro_travel_time?from=TRTC-BL12&to=TRTC-BL01  捷運兩站間行駛秒數（或 system= 列出累計時間表）
GET https://{$host}/txapi/finder/metro_trip_time?from=TRTC-BL12&to=TRTC-BL05&week=1  捷運兩站間每班的出發與抵達時刻
```

只從 SQLite 資料庫（`sqlite/rail.sqlite`，由 download 的檔案轉成）檢索，不讀 JSON、不呼叫 TDX、不消耗額度。
每個 func 登記它查詢的資料表，執行前先確認資料表是最新，來源檔有更新就先重建再查詢（下載同步進行中、或換回上一版後除外：先用現有的資料庫，同步完成或手動 `build` 時才重建）；下載資料不完整時回 503 與缺少的 path。
臺鐵、高鐵、捷運的時刻整理成同一種格式（以臺鐵 v3 欄位為基底，所有欄位一律存在、沒有值為空字串）。
車站時刻每筆帶 `TrainKey`，可再用 `rail_train_time&key=` 查該班列車；捷運沒有車次資料，列車查詢回空陣列。

### `/txapi/transfer` — 軌道轉乘

```
GET https://{$host}/txapi/transfer                                                   說明（Markdown）
GET https://{$host}/txapi/transfer/groups?station=TRA-1000                       轉乘群組（TransferGroup）；raw=1 下載完整 JSON
GET https://{$host}/txapi/transfer/lines                                          路線站序與路線連結
GET https://{$host}/txapi/transfer/stations?q=台北                                車站搜尋（前 10 筆）
```

轉乘群組是可互相步行轉乘的一組車站（StationUID，跨營運單位），以及可同站換車的車站；路線以「系統-LineID」表示。
轉乘查詢在 `/txapi/app_trip`（下方）；這裡只提供轉乘群組、路線與車站搜尋，只讀 finder 資料庫與 `libs/txapi/transfer/data/*.json`。

### 查詢限制與錯誤代碼（`/txapi/transfer`、`/txapi/finder`、`public_`、`app_`）

- 同一 IP 每分鐘最多 {$qMin}、每小時最多 {$qHour}查詢（說明文件不計），超過回 HTTP 429 與 `Retry-After`；來源網域不限
- `app_trip` 的查詢時段最長 {$qRange}
- 特定的重功能另外有執行標記，限制同一 IP 在一段時間內最多執行幾次（querylimit.sqlite 的 marks：每個 IP、每個標記一列，記時間窗的開始與次數；超過回 429（42904）與 `Retry-After`）：`journeys` 的 `full_search=1`（標記 `REQUEST_JOURNEYS__FULL_SEARCH_LIMIT_IP`）{$fullIp} 秒內 {$fullTimes} 次（後臺身分不受限；`QUERY_FULL_SEARCH_IP_SECONDS`、`QUERY_FULL_SEARCH_IP_TIMES`）；`app_trip/plan`（標記 `REQUEST_APP_TRIP__PLAN_LIMIT_IP`）{$planSec} 秒內 {$planTimes} 次（後臺身分不受限；`QUERY_PLAN_IP_SECONDS`、`QUERY_PLAN_IP_TIMES`）；`app_trip/trips`（標記 `REQUEST_APP_TRIP__TRIPS_LIMIT_IP`）{$tripsSec} 秒內 {$tripsTimes} 次（後臺身分不受限；`QUERY_TRIPS_IP_SECONDS`、`QUERY_TRIPS_IP_TIMES`）；`admin_download` 的 `mirror`（本機同步線上的離線資料，標記 `REQUEST_ADMIN_DOWNLOAD__MIRROR_LIMIT_IP`）{$mirrorSec} 秒內 {$mirrorTimes} 次，清單與每個檔案各算一次（後臺身分也受限；`QUERY_MIRROR_IP_SECONDS`、`QUERY_MIRROR_IP_TIMES`）；`download` 的 `download`（公開的離線資料檔案下載，標記 `REQUEST_DOWNLOAD__DOWNLOAD_LIMIT_IP`）{$dlSec} 秒內 {$dlTimes} 次，每個檔案各算一次、`help` 與 `list` 不算（比照 mirror，後臺身分也受限；`QUERY_DOWNLOAD_IP_SECONDS`、`QUERY_DOWNLOAD_IP_TIMES`）
- 上限設定在 `custom/libs/config.json`（`QUERY_RATE_LIMIT_PER_MINUTE`、`QUERY_RATE_LIMIT_PER_HOUR`、`QUERY_MAX_RANGE_MINUTES`）
- 錯誤回應帶 `errorCode`、`errorName`、`errorMsg`，以及代入訊息的值 `errorVars`（物件，例 `{"limit": 30, "retry": 12}`；前端可依 `errorCode` 用自己的語言組訊息）；代碼表 `GET https://{$host}/txapi/errors`（`libs/txapi/errors.php` 的 `APP_ERRORS`）

### `/txapi/admin_download_to_sqlite` — 各運具離線資料庫的狀態、重建與換回（後臺）

```
GET  https://{$host}/txapi/admin_download_to_sqlite/status?transport=rail     狀態與備份（讀取權限）
POST https://{$host}/txapi/admin_download_to_sqlite/build?transport=rail      重建（寫入權限）
POST https://{$host}/txapi/admin_download_to_sqlite/rollback?transport=rail   換回上一版（寫入權限）
GET  https://{$host}/txapi/admin_download_to_sqlite/quality?transport=bus[&limit=50]   公車資料品質摘要（讀取權限，唯讀，只有公車）
```

`quality`：統計現用的 `bus.sqlite`（資料一律來自 TDX 自動更新，這裡不提供修正）：建檔時記下的品質旗標（各旗標筆數、各範圍分布、前 `limit` 筆對象），
以及由站牌表即時算的檢查：同一站位的站牌兩兩相距超過 300 公尺、一個站位多個中文站名、缺英文站名、沒有 StationID、沒有座標（各範圍筆數與前 `limit` 筆，`limit` 最多 500）。

`transport` 必帶（{$transportValues}；`rollback` 一次只能一個運具，不接受 `all`）。帶一個運具時回應格式同以往，`all` 時 `status`、`rebuilt` 依運具分開。
把 download 的最新內容整份轉成該運具的 SQLite（先寫暫存檔，完成後一次取代舊檔，查詢中的請求不受影響）。
換上新版時保留上兩份：`sqlite/<db>_backup.sqlite`（上一版）、`sqlite/<db>_backup_old.sqlite`（上上版）。
`rollback` 把上一版換成現用的、現用的變成上一版（再呼叫一次就換回來）；換回後來源檔有變也不自動重建，直到下一次 `build`
（`status` 的 `pinned` 記著換回的時間與版本）。上一版的資料庫結構版本和現在的程式不同時回 409、不換回（要用 `build`）。鐵路的轉乘群組、連結與里程不跟著換回（另有 `admin_transfer` 的歷史版本）。
下載清單任何一項缺檔或不是合法 JSON 就回 409 與缺少的 `missing[].path`，不寫入。
`admin_download` 的 `func=sync` 該運具全部完成時也會自動更新（資料沒變就不重建）。鐵路的狀態也見 `/txapi/finder/list`。

### `/txapi/admin_holiday` — 例假日（後臺）

```
GET  https://{$host}/txapi/admin_holiday/list      全部的例假日 holidays 與快選名稱 names（讀取權限）
POST https://{$host}/txapi/admin_holiday/save      新增 {"date":"2027-01-01","zh":"元旦","en":"New Year's Day"}；修改另帶 old_date＝原本的日期（寫入權限）
POST https://{$host}/txapi/admin_holiday/delete    刪除 {"date":"2027-01-01"}（寫入權限）
```

AI 代理或腳本帶 `Authorization: Bearer <PAT>` 就能直接操作，參數可以用 JSON 或表單。成功時回改完之後的完整清單，下一次查詢就生效。
那一天已經有了回 409，要刪或要改的那一天不在清單裡回 404，日期或名稱不對回 400，沒有用 POST 回 405。

### `/txapi/admin_transport` — 運具對外開放與關閉（後臺）

```
GET  https://{$host}/txapi/admin_transport/status                  各運具的開放狀態、資料庫是否可用、開關紀錄（讀取權限）
POST https://{$host}/txapi/admin_transport/enable?transport=bus    開放：先跑開放前檢查，沒通過回 409 與 problems（寫入權限）
POST https://{$host}/txapi/admin_transport/disable?transport=bus   關閉（寫入權限）
```

開放前檢查：資料庫存在、結構版本相同、上次建檔沒有失敗、每個範圍都有路線、子路線、站序、站牌（不要求最新）。
核心運具（{$coreTitles}）一律開放，`enable`、`disable` 都回 409。狀態與最近的開關紀錄存在 `custom/libs/txapi/transports.json`
（不開放給設定管理頁直接改，一定要經過開放前檢查）。關閉時該運具的 `public_` API 回 503（50321），後臺身分照常可查（回應不快取），
前端（`public_info/init`）不列出該運具。後臺「離線資料」頁（`/admin_panel/#/data`）有按鈕。

### `/txapi/admin_sqlite` — SQLite 資料庫唯讀瀏覽（後臺）

```
GET https://{$host}/txapi/admin_sqlite                                      說明（Markdown）
GET https://{$host}/txapi/admin_sqlite/tables                          資料庫與資料表清單、筆數
GET https://{$host}/txapi/admin_sqlite/schema?db=finder&table=train    欄位、索引、關聯
GET https://{$host}/txapi/admin_sqlite/rows?db=finder&table=train_stop&f[]=train_key:eq:TRA-123&per=50&page=1
```

後臺 `/admin_panel/#/sqlite` 的資料來源，要讀取權限（後臺登入或 PAT），說明也一樣。只接受 GET，資料庫以唯讀方式開啟，不接受 SQL 語法：
資料庫、資料表、欄位、運算子、排序方向都以白名單驗證，篩選值一律參數綁定。
後端分頁，每頁 10、50、100、500 筆（預設 100）。瀏覽不會觸發重建。

### `/txapi/admin_cache` — 快取管理（後臺）

```
GET https://{$host}/txapi/admin_cache[?list=1]                              統計與清單（讀取權限）
GET https://{$host}/txapi/admin_cache/purge?purge=all|<路徑前綴>       清除（寫入權限）
```

| 參數 | 說明 |
| --- | --- |
| （無） | 軌道、公車分開列出筆數、占用空間、命中率、目前生效的快取時間 |
| `list=1` | 另外列出每一筆快取的路徑、大小、抓取時間、剩餘新鮮時間 |
| `purge=all` | 清除全部快取與統計 |
| `purge=<路徑前綴>` | 清除路徑以此開頭的快取，例如 `purge=/api/basic/v2/Bus/Route/City/Taipei` |

## 客端 API（`public_`、`app_` 開頭的 action）

給客端網站與 App（類似 ekitan、jorudan 的時刻與轉乘查詢）用的穩定格式，底層用 finder、transfer 的資料與演算法。

| 前綴 | 給誰 | 身分 | 規則 |
| --- | --- | --- | --- |
| `public_` | 任何人 | 不看身分 | 登不登入結果都一樣；回應帶 `Cache-Control: public` 與 `ETag`（`If-None-Match` 相同回 304） |
| `app_` | 客端網站與 App | Guest 或 Member | 同一個路徑，依 `Authorization: Bearer <token>` 判斷身分；回應帶 `X-Auth`（none／invalid／admin）、`X-Tier` |

- **自帶 TDX token**：`app_`、`public_` 的 `Authorization` 是本站的身分（會員 token、後臺 PAT），**不會**送去 TDX。需要向 TDX 取線上資料的功能
  （未來的票價、指定使用 TDX 最新時刻表等）一律看 `X-TDX-Authorization: Bearer <你的 TDX access token>`：有帶就用你的額度（被 TDX 拒絕時直接回錯誤，不改用本站金鑰），
  沒帶就用本站內建的金鑰；有呼叫 TDX 時回應帶 `X-TDX-Credential`（user／server）。與 `/api/` 共用快取，快取命中時不呼叫 TDX；TDX 失敗但有舊資料時用舊資料並註明
- 會員系統還沒開放：沒帶 token 或 token 無效都是 Guest，Guest 目前只有上面的同一 IP 查詢次數限制；後臺登入或後臺 PAT 不受限制
- 沒帶 func（例如 `/txapi/public_station`）回該 action 的功能清單（JSON），不計入查詢次數
- 成功：`{"ok": true, "action", "func", "data": …, "meta": {"dataUpdatedAt", …}}`（`app_` 的 meta 另有 `tier`）；
  失敗：`errorCode`、`errorName`、`errorMsg`（代碼 40020～40023、40420、50320、50321、50325 見 `/txapi/errors`）
- 503（50325）是離線資料正在更新、等太久：照 `Retry-After` 的秒數再試一次就好。方案查詢（`app_trip/plan`、`app_trip/trips`）只有一個方案都沒有時才回 50325；有一部分查得到時照樣回方案，沒查成的部分列在 `Incomplete`
- 欄位名稱沿用 TDX 的大寫開頭寫法（`StationUID`、`LineUID`…）
- 多語系名稱（`StationName`、`LineName`、`OperatorNames`、`TrainType.Name`）是 `{Zh_tw, En, Ja}` 物件；TDX 或本站寫死的資料缺某個語言時，
  依補充名稱 `libs/txapi/data/name_supplements.json` 補上（例如高鐵、高捷路線與營運單位的英文）。營運單位另有中文字串 `OperatorName`（相容舊版）
- 名稱物件依語言取哪個欄位、缺的時候怎麼退回：`/txapi/public_info/names`（`Orders[語言代碼前兩碼]`，沒有時 `Default`）。
  預設「選取的語系 → 英文 → 中文」；日文「日文 → 中文 → 英文」（臺鐵、高捷站名多半沒有日文，用漢字）。規則在 `libs/txapi/names.php` 的 `TXAPI_NAME_FALLBACK`

### `public_` API

```
GET https://{$host}/txapi/public_station/list?system=TRA&line=TRA-WL          車站清單（帶 line 時依站序）
GET https://{$host}/txapi/public_station/search?q=taibei&limit=10             站名搜尋（網站搜尋框用；AI agent 用代碼表）
GET https://{$host}/txapi/public_station/detail?station=TRA-1000              單一車站：路線與前後站、同站換車、轉乘群組
GET https://{$host}/txapi/public_line/list?system=TRA                         路線清單
GET https://{$host}/txapi/public_line/detail?line=TRA-WL                      路線站序、顯示區段、各站可轉乘的路線
GET https://{$host}/txapi/public_info/init                                    前端啟動：已開放且資料庫可用的運具（不快取）
GET https://{$host}/txapi/public_info/systems                                 系統、時刻資料性質、慢車／快車分類
GET https://{$host}/txapi/public_info/calendar                                營運日定義、資料更新時間
GET https://{$host}/txapi/public_info/names                                   多語系名稱的欄位與退回順序
GET https://{$host}/txapi/public_info/route?route=…&extra=0                   解析路由代碼
```

### 公車 `public_bus_` API

{$busTitle}的離線資料（`sqlite/bus.sqlite`，{$busScopeCount} 個範圍：{$busScopeList}）。規則同上面的 `public_`：公開、可快取、共用同一 IP 的查詢次數，
只讀離線資料庫、不轉打 TDX。目前狀態：{$busOpen}。非核心運具要經後臺開放（狀態存在 `custom/libs/txapi/transports.json`）。

```
GET https://{$host}/txapi/public_bus_route/scopes                                        範圍清單（RouteUID 前三碼、中文名、路線數）
GET https://{$host}/txapi/public_bus_route/list?scope=KEE                                範圍內的路線清單（scope 必填，可多個）
GET https://{$host}/txapi/public_bus_route/search?q=藍38&scope=NWT&limit={$busLimitDef}             路線名搜尋
GET https://{$host}/txapi/public_bus_route/detail?route=TPE16111                         子路線、各站、首末班、票價說明、即時 API 網址
GET https://{$host}/txapi/public_bus_route/timetable?route=TPE16111&direction=1&date=2026-12-21&stop=TPE15325   班表與班距
GET https://{$host}/txapi/public_bus_stop/search?q=市政府&scope=TPE                       站名搜尋（q 至少 {$stopQueryMin} 個字，不到回 400（40020）；以站位為單位：同範圍同 StationID 的站牌一組；first=TPE,NWT 這些縣市的排最前面，不排除其他的）
GET https://{$host}/txapi/public_bus_stop/detail?stop=TPE15325                           站牌與經過的路線（stop 可多個）
GET https://{$host}/txapi/public_bus_stop/station?stop=TPE15325                          站位合併：同範圍同 StationID 的所有站牌與經過路線（或 station=<StationID>&scope=TPE）
GET https://{$host}/txapi/public_bus_stop/nearby?lat=25.0478&lon=121.5170&radius={$busRadiusDef}       附近站位（由近到遠）
GET https://{$host}/txapi/public_bus_stop/nearest?lat=25.0478&lon=121.5170&limit=3        最近的站位（直線 {$nearestMax} 公尺內，不必給半徑；沒有就 Total 0）
GET https://{$host}/txapi/public_bus_fare/pair?subroute=TPE157462&direction=1&from=TPE15294&to=TPE15325   兩站間全票
GET https://{$host}/txapi/public_bus_fare/route?route=TPE16111                          各子路線的計費方式
GET https://{$host}/txapi/public_bus_fare/from?subroute=TPE157462&direction=1&from=TPE15300   從上車站到後面每一站的全票（一次回整條路線）
GET https://{$host}/txapi/public_bus_fare/zones?route=TPE10142                          段次緩衝區的站序區間（只回有資料的子路線）
GET https://{$host}/txapi/public_bus_od/plan?from_station=TPE:2219&to_station=TPE:1000548   起訖查詢：直達與一次轉乘（起訖也可用 _stop 或 _lat／_lon／_r）
```

- 代碼：路線 `RouteUID`、子路線 `SubRouteUID`、站牌 `StopUID` 都是 TDX 的 UID（範圍代碼開頭）。`RouteUID` 不能從 `SubRouteUID` 推出，用 `detail` 的回應對照
- 站位合併 `station`：`StationID` 只在範圍內唯一（部分範圍是小數字編號），合併鍵是範圍＋`StationID`；站牌沒有 `StationID`（null 或 0，如連江、金門部分站）時只回單站，`StationID` 回 null
- 站位：`stop/search`、`stop/nearby` 以站位（範圍＋`StationID`）為單位，一筆附旗下全部 `StopUIDs`（和 `station` 一致，不只名稱符合或半徑內的）；沒有 `StationID` 的站牌各自一筆、`StationID` 為 null。
  `StationName` 取旗下站牌最常見的名稱；`limit` 套在站位數上。`nearby` 回 `Stations`（`Distance`＝最近站牌的公尺數，由近到遠，超過 `limit` 的不回）、
  `Total`＝站位數、`StopTotal`＝站牌數
- 子路線：同一 `SubRouteUID` 可能有兩個方向（`Direction` 0＝去程、1＝返程），這時 `subroute` 參數要一起帶 `direction`。
  共同經營但站序不同的分成不同 `Variant`（依業者排序，0 起算）；站序 `StopSequence` 照 TDX 原值（可能不連續）
- 搜尋：全形與半形、台與臺視為相同；完全相符（`Match: exact`）排最前，其次是開頭相符（prefix），再來是包含（contains）。
  `limit` 1～{$busLimitMax}（預設 {$busLimitDef}）；`nearby` 的 `radius` 1～{$busRadiusMax} 公尺（預設 {$busRadiusDef}）
- 時間：`HH:MM`（過午夜取除以 1440 的餘數），另附 `*Minute` 分鐘數。`week` 0＝星期日 … 6＝星期六（同鐵路）
- 班表 `timetable`：`Trips`（每班的發車時間、`ServiceID`、`OffsetID`）與 `Frequencies`（班距）。帶 `date` 時依星期、例假日與 `SpecialDays`
  （停駛排除、加開加入）篩選；帶 `week` 時只依星期。例假日看國定假日旗標（`NationalHolidays`），沒有這個旗標的用星期日，回應的 `meta.holiday` 是節日名稱。
  服務日原樣附在 `Services`；**`ServiceTag` 不篩選**，回應的 `Notes` 會註明。帶 `stop` 時每班附該站的 `StopTime`；沒有站間時間的班次只有起站時間，不推算
- 即時：`detail` 的每個子路線附 `RealTime`（預估到站、車輛到離站的網址，經由本站 `/api/` 轉發 TDX）。臺北、新北的預估到站用 `RouteUID` 查，
  會回同一路線其他子路線的站，要用 `StopUID` 對回該子路線的站序取交集
- 票價 `fare/pair`：只有全票。`Price` 一個價格是整數、多個（不同業者或票種）是陣列；-1＝不提供售票；查不到是 `null`，原因看 `FareStatus`。
  上車站是只可下車的站（`BoardLimit`＝-1）、或下車站是只可上車的站（1）時回 40020，不給價格（`fare/from` 也不列這種下車站）。
  `BoardLimit` 只有國道客運會有，市區公車與一般公路客運一律是 0（每一站都可以上下車）；`StopBoarding` 是 TDX 原值，只供參考
  計費方式依範圍與路線：段次（`section`）、起迄（`od`）、計費站區間（`stage`）、起迄原樣（`od_raw`）、固定、免費、無資料。
  段次的緩衝區：在緩衝區上車比照下一段、在緩衝區下車比照前一段，同一個緩衝區內上下車只收一段。
  計費站區間：起或迄不是計費站時，上車往前、下車往後找最近的計費站（`Basis.Rule: nearest_fare_stop`），找不到回 `null`。計算依據在 `Calculations[].Basis`
- 整條路線票價 `fare/from`：一次回上車站之後（同一個 `Variant` 的站序）每一站的全票，每站的 `Price`、`FareStatus` 和 `fare/pair` 算法相同（計算依據不附，要看用 `pair` 查）。
  `variant` 不帶時用第一個有上車站的變體；環狀路線同一站出現多次時用 `seq` 指定上車的是第幾站（不帶時用第一次出現的）
- 起訖查詢 `od/plan`：起點、終點各用一種寫法：`from_station`（站位鍵 `Scope:StationID`，可多個）、`from_stop`（StopUID，可多個）、
  `from_lat`＋`from_lon`（`from_r` 半徑，預設 {$busRadiusDef}、上限 {$busRadiusMax} 公尺），終點同樣用 `to_`。
  同 `StationID` 不分範圍合併（不同範圍要在 500 m 內，碰巧同號的不併）；用站位或站牌指定時，同名 100 m 內的對向站位一起比對。
  直達＝起點之後的站序裡有終點；一次轉乘＝起點之後與終點之前有同一站位（同站牌、同 `StationID`，或同名 100 m 內，換到不同站牌時中間是步行段）。
  不看時刻：依站間距離估計時間（`EstMinutes`、`DataTier: estimate`）排序；市區公車相鄰兩站直線 {$busLongKm} 公里以上的那一段（快速公車中間不停）車程乘以 {$busLong}%（`APP_BUS_OD_LONG_METERS`、`APP_BUS_OD_LONG_PERCENT`）；國道客運上下車站中間隔了一個生活圈以上（台北到新竹以南）時，大半在高速公路上，車程乘以 {$busFreeway}%（`APP_BUS_OD_FREEWAY_PERCENT`）；國道客運班次有逐站時刻的照班表（各班次的中位數），不用距離估。每段附營運時段 `Service`（不到 4 小時 `Limited`，排在後面）。
  回應比照軌道方案：`Journeys[]` 的 `Kind`（direct｜transfer）、`Tags`（Fastest、FewestStops、Cheapest）、`Legs`（ride｜walk）、
  `Fare.Segments`（每段全票，同 `fare/pair`，各段相加、不算轉乘優惠）；轉乘的同一段可以搭的其他路線在 `Alternatives`。
  轉乘方案依轉乘站與路線合併，`limit` 1～30（預設 10），直達全列；最快的要 2 小時以上且兩端都靠近軌道車站時 `SuggestRail` 並附 `Rail` 的起訖車站

### `app_` API（時刻）

```
GET https://{$host}/txapi/app_trip/direct?from=TRA-1000&to=TRA-1210&date=2026-10-26&start=07:00&end=09:00&extra=0&sort=depart
GET https://{$host}/txapi/app_station/timetable?station=TRA-1000&week=1&direction=1&destination=TRA-1210
GET https://{$host}/txapi/app_station/departures?station=TRTC-BL12&count=3
GET https://{$host}/txapi/app_train/stops?train=TRA-1132&week=1
GET https://{$host}/txapi/app_line/timetable?line=TRA-WL&from=TRA-1000&to=TRA-1210&week=1&start=07:00&end=09:00
```

| API | 內容 |
| --- | --- |
| `app_trip/direct` | 起訖站間行車時刻表：同一班車停兩站的所有班次（點對點時刻表）。環狀線繞遠方向的直達班次也列出，`LongWay`＝true、排在後面。`extra` 排除列車、`class=local／express` 只要慢車或快車、`line` 捷運只看某條路線；`sort`＝`depart` 最早出發（預設）、`arrival` 最早抵達、`duration` 最短時間。臺鐵繞東部（或繞西部）的直達車也列出，由使用者判斷。每班帶 `Path`（這段經過的路線：`[{LineUID, LineName, From: {StationUID…}, To: {StationUID…}}]`，每段是路線代號與該路線內的起訖站代號，例如臺北→八堵 西部幹線、八堵→臺東 東部幹線…）、`LineUID`（這段搭乘的代表路線：起訖站在同一條路線上就是那條，共同路線有好幾條時取 `Path` 經過里程較長的；起訖不在同一條路線、其中一站有兩條以上路線時取列車在那一站行駛的路線，例如臺東經花蓮往臺北＝東部幹線、臺東經潮州往臺南＝南迴線；其他取 `Path` 里程比例最高的；不是整班車的第一條路線）、`TrainLines`（臺鐵、高鐵：整班列車經過的全部路線 `[{LineUID, LineName}]`；journeys、route_trains 的搭乘段相同）與 TDX 的行駛方向 `Direction`（0／1；臺鐵 0 順行＝順時針：西部北上、東部南下，1 逆行＝逆時針），`direction=0／1` 只列該方向；`RunCode` 可帶給 `app_train/stops` 取沿途停靠站與時刻。start、end 都省略時為全日 |
| `app_station/timetable` | 單站時刻表：依路線與方向分組（`groups`，標籤「往○○」），可用 `direction`、`line`、`destination`、`class`、`start`／`end` 篩選；不受 `extra` 影響 |
| `app_station/departures` | 即將發車：`start`（預設現在；舊名 `time` 照收）以後各方向的前 `count` 班（預設 {$depCount}） |
| `app_train/stops` | 列車各站時刻：臺鐵、高鐵用車次代碼（`TRA-1132`），捷運用時刻 API 回傳的班次代碼 `RunCode`。捷運例假日的班次（代碼結尾 `-w7`）`meta.week` 是 7、`meta.weekday` 是 `Holiday`。捷運班次只列到這班車的終點站；代碼對不到當天時刻表的發車時回 40420。`pass=1` 時在停靠站之間插入通過（不停）的車站：`Pass`＝true、沒有時刻（停靠站 `Pass`＝false）；只有臺鐵、高鐵、機捷等有快慢車之分的系統會有通過站，臺鐵海線車不算經過山線（反之亦然） |
| `app_line/timetable` | 路線時刻表：一條路線、一個方向的所有班次。`Stations` 是列（依行進方向的站序，整天沒有車停的站不列），`Trains` 是欄，每班的 `Times` 對齊 `Stations`：`{Arr, Dep}` 停靠、`{Pass: true}` 通過、`null` 不經過。`direction`（0＝依路線站序、1＝反向）或 `from`／`to`（只取一段，方向依兩站先後）；`start`／`end` 比的是班次在第一個顯示車站的時刻 `SortMinute`（中途發車的車依一般行駛時間推算），欄也依它排序；`extra`、`class` 篩選；`limit`（預設 100、上限 300），超過時 `more`＝true、`next` 是下一頁的 `start`。臺鐵海線車不算經過山線（反之亦然）；環狀線（高雄輕軌）首站接在最後；沒有真實站別時刻表的捷運路線（文湖線等）用首站發車推算，`Source`＝`estimate` |
| `app_trip/routes` | 起訖站間轉乘路由（不看時刻）：搭哪些路線、在哪裡轉乘、每段的車種等級、估計分鐘與里程，每個帶 `route`；`extra`、`max_transfers`、`via`。依綜合指數由小到大排序（各段實際行駛分鐘：臺鐵、高鐵、機場捷運在生活圈內用慢車、跨生活圈用快車，生活圈內搭高鐵另加 3 分上車成本；＋轉乘步行＋轉乘時的平均候車，不另外先比轉乘次數）→ 轉乘次數 → 里程 → 估計分鐘；取前 `limit` 條時轉乘次數最少的幾條（與多一次的幾條）一定保留，繞遠的走法不排除、排在後面（`DistanceRatio`＝里程是最短路由的幾倍），真的比較快的由 `journeys` 依時刻挑出。**營運業者保底**：取前 `limit` 條時，所有路由中出現過、前 `limit` 條卻沒有的業者與主幹（行駛分鐘最多的系統；臺鐵主幹再分可搭對號、全程區間車），各補一條轉乘最少、估計最短的，擠掉排在最後的（例如新店→小港前幾十條都是高鐵時，仍會有臺鐵直達與區間車接力各一條）；捷運夾在兩段臺鐵／高鐵中間的走法（臺鐵到臺中換臺中捷運再搭高鐵）不拿來補。`journeys` 選路由時同樣保底 |
| `app_trip/route_trains` | 帶入 `route`，取時段（`start`～`end`，`by=dep` 出發／`arr` 抵達在時段內）內所有串得起來的列車組合（同一路由的前後班次），依出發排序（每個方案帶分段票價 `Fare`，同 journeys）。只照這條路由查：系統直達段（`TRA`）只查一班車坐到底的直達車，要中途換車就把換車站寫進路由；要系統自己找各種走法用 `journeys` |
| `app_trip/journeys` | 起訖站間各種轉乘列車組合：找路由、每段取時刻、串接。時段：`start`～`end`＋`by`（`dep` 出發時刻在時段內，預設；`arr` 抵達時刻在時段內，反向串接）；或 `first=1`（當天最早能到，首班）、`last=1`（當天最晚還能到，末班；反向串接），不能與時段併用。`sort`＝`arrival` 最早到達、`transfers` 最少轉乘、`duration` 最短行車時間、`fare` 最便宜（`Fare.Total` 由低到高，查不到票價的排最後；不看慢不慢）；沒給時 by=dep／first 用 `arrival`，by=arr／last 依出發由晚到早。每個方案帶 `Tags` 與 `route`，`picks` 是各條件的代表方案（`Tags` 的 `Fastest`、`ShortestTime`、`FewestTransfers`、`Cheapest` 並列最佳的也都標：主要指標＝到達時刻（以抵達為準、代表方案是最晚出發時為出發時刻）、行車時間、轉乘次數、票價合計和代表方案相同的方案；`picks` 只指向代表方案）（不在前 `limit` 個時也會附在後面，例如比較慢的直達仍標「最少轉乘」）；行車時間超過最短方案 1.5 倍再多 30 分、因轉乘較少而留下的方案（例如高鐵為主時的臺鐵直達），依 `arrival`、`duration` 與出發排序時一律排在其他方案後面，也不會標最早到達、最短行車時間；meta 的 `mode` 是採用的模式。**城際多樣性保底**：路由會經過臺鐵或高鐵時，用 RAPTOR 在使用者的條件下另外找一班（出發時刻之後最早到達、或抵達時刻之前最晚出發；往後算到的會固定路由逐段倒回檢查能不能晚一點出發仍同時到），原本的演算法已有同樣好的方案就用原本的，沒有才補進來（RAPTOR 不經過路由：指定 `via` 時不跑，指定 `max_transfers` 時轉乘超過上限的不補）（時段查詢只列時段內的班次：出發時刻、或 by=arr 的抵達時刻不在時段內的不列；`search_time` 才盡可能提供時段外的班次）；「再加不搭臺鐵對號」「再加不搭高鐵」「再加只搭區間車」三種模式最快的方案一定附上，標 `FastestNoExpress`、`FastestNoHSR`、`FastestLocal`（與最早到達是同一個方案時不另外標）；這三種模式也各用 RAPTOR 保底（以原本的演算法在該模式的最快當上界；限制比較寬的模式已證明最快的方案也符合時沿用，不再跑）。**走法類別**：每個方案帶 `Category`、`CategoryName`（主要運具）；互不支配的清單裡沒有的類別，附上它最快的一班並標 `CategoryPick`（例如臺北→中壢機捷到老街溪走過去），**生活圈內的多元性保底**：起訖站都在臺北生活圈（北北基）、公司不同、都不是臺北捷運時（研究模式與 `search_time` 都套用，`routes`、`via` 不套用），另外一定列出生活圈內（不搭高鐵）移動距離最短的走法（步行依分鐘換算距離）最好的一班，標 `LocalPick`＝`ShortestDistance`；以及在臺北車站下車換車（不轉高鐵、不離開生活圈）的走法一到 {$ldMax} 條各最好的一班，標 `LocalPick`＝`Hub`（依估計分鐘由快到慢：第一條比最快的估計慢 {$ldSlow}% 以上就不加，其餘要在第一條的 {$ldSpread}% 內、而且除了第一段與最後一段以外經過的路線都和已選的不同），meta 的 `diversity` 列出有保底的條件，`raptor` 列出耗時與補進來的班次。搭乘段帶 `StopTimes`（上車站到下車站的各站：`StationUID`、`StationName`、`ArrivalTime`、`DepartureTime`、`Source`、`Pass`；通過站 `Pass`＝true、沒有時刻；捷運沒有整列車時刻表，只有上下車站是車站時刻表的時刻，中間各站依站間行駛時間比例推算，`Source`＝`interpolated`），`stops=0` 不帶（route_trains 相同）。`routes`＝逗號分隔的路由代碼（最多 {$journeyRoutes} 條，起訖要與 `from`、`to` 相同）時不找路、只串接這幾條，也不做跨路由的互不支配與繞遠排除，每條串得起來的班次都列（meta 帶 `fixed`＝true）。**`search_time=HH:MM`**（不帶 `start`、`end`、`first`、`last`）：前端只帶一個時間時用，第一頁像 ekitan、jorudan 一樣列出 A 到 B 各種走法裡最接近這個時刻的那幾班。內部就是一般查詢：`by=dep`（預設）時段＝這個時刻起系統最長查詢區間，挑各組合條件下**最早到達**的一班；`by=arr` 時段＝這個時刻往前（抵達時刻在時段內），挑各組合條件下**最晚出發**的一班。組合條件＝每個**走法類別**（主要運具：有搭高鐵＝高鐵；否則臺鐵，再分對號、區間與經過的路線；都沒有＝行車時間最長的捷運；前後怎麼轉乘不另分）＋每個排除條件（`extra` 再加 0～3）最快的一班；行車時間超過最短的 2 倍再加 60 分、轉乘又不比它少的類別不列。**最少轉乘**、**最短行車時間**的第一名也一定附上，只在接近查詢時刻的班次裡挑（`QUERY_NEAR_RANGE_MINUTES`，目前 {$nearMin} 分：`by=dep` 是最早到達那班出發之後這麼多分鐘內出發的，`by=arr` 是最晚出發那班的抵達時刻之前這麼多分鐘內抵達的；最早到達／最晚出發的那班一定算在內），`Fastest`（`by=arr` 時是最晚出發的那班）、`FewestTransfers`、`ShortestTime` 標在這三班；接近查詢時刻的班次裡票價合計最低的那班也一定附上（`Cheapest` 標在最後列出的班次裡票價最低的，同價的都標，不限接近查詢時刻）；保底的排除條件（`extra` 再加不搭對號、不搭高鐵、都不搭）也各附上接近時刻的最少轉乘、最短行車時間（接近範圍以該條件最早到達／最晚出發的那班為起點，不加標籤、不受 `limit` 截掉），旅客一次看到搭或不搭高鐵、臺鐵對號在各種排序下的最佳選擇，前端在三種排序之間切換不必重新查詢。例如臺北→中壢列出臺鐵對號、臺鐵區間、高鐵轉機捷、機捷到老街溪走過去。`search_time` 是標準時間（見下方「時間」）。這個時刻沒有可搭的班次時（例如深夜沒車），`by=dep` 往後一段一段找到首班車、`by=arr` 往前一段一段找到末班車（可以跨營運日：星期三 `02:00` 出發＝星期三的首班車，`02:00` 抵達＝星期二深夜的末班車；以實際查得到的首末班為準），再以它為查詢時刻列出，meta 帶 `base`（`first`／`last`）、`base_time`（首班車出發／末班車抵達的標準時間）與 `base_week`（那個時刻的星期）；查詢參數不變。meta 帶 `search_time`、`near_minutes`。**`full_search=1`**（研究工具，公開；同一 IP {$fullIp} 秒內 {$fullTimes} 次，超過回 429（42904），後臺身分不受限）：時段參數同上，把 `extra` 再加上 0～3 每個排除條件（全搭、不搭臺鐵對號、不搭高鐵、只搭區間車）在時段內所有互不支配的方案都找出來（每個條件：原本的演算法串整個時段＋RAPTOR 從時段開始逐一出發時刻掃到結束），合成一份清單依 `sort` 排序（`limit` 預設 500），每個方案帶 `Modes`（在哪些排除條件下是互不支配的方案）、`Source`（`routes` 原本的演算法、`raptor`、`both`）；最多算 {$fullSec} 秒，沒算完時 meta `complete`＝false、`stopped` 說明停在哪裡。找到的路由清單依起訖與資料版本快取（`APP_ROUTE_CACHE_MAX`），同一組起訖再查時不必重新找路。**分段票價**：每個方案帶 `Fare`＝`{Total, Complete, Segments}`（全票，來源同 `app_trip/fare`），`Segments[]`＝`{Legs（Legs[] 的位置）, System, From, To, Tier, TierName, Price, Note}`，搭乘段帶 `FareSegment`（第幾個計費段）：捷運與淡海輕軌同一系統換線不出站，連續的搭乘段合成一筆（第一段上車→最後一段下車；中間搭了別的系統再回來是新的一筆）；新北捷運環狀線前後接臺北捷運、整筆起訖都是臺北捷運有的車站（共構站換成臺北捷運站碼）時併入臺北捷運、用臺北捷運的票價，否則分開算；臺鐵區間車、區間快車、復興號（同一個票價）接續搭時合成一筆，到換搭自強、莒光、普快或換系統為止；臺鐵自強、莒光、普快，高鐵（標準座），淡海以外的輕軌每段各一筆；艙等一律標準座位。有一段查不到時 `Total`＝null、`Complete`＝false；轉乘優惠、電子票證折扣不含。票價合計最低的方案標 `Cheapest`（全部查不到時不標） |
| `app_trip/trips` | 首頁的旅程查詢：鐵路與公車一起找，方案格式同 `journeys`（公車段多一些欄位），起訖可以是車站、站牌、站位、座標或文字。同一 IP {$tripsSec} 秒內最多 {$tripsTimes} 次。說明在下方「`app_trip/trips`」 |
| `app_trip/plan` | **deprecated：慢慢退場，請改用 `app_trip/trips`。** 一次帶齊條件、一次回結果的方案查詢（鐵路與公車）：起點、終點可以是車站、地標或座標，找附近的車站與站牌、比較坐到哪一站、查班次與接駁公車，回傳排好序的方案。同一 IP {$planSec} 秒內最多 {$planTimes} 次。說明在下方「`app_trip/plan`」 |
| `app_trip/fare` | 起訖站間的**全票**票價（單程、成人）：離線資料 `libs/txapi/data/rail_fare.json`（TDX 起迄站票價，受版控，格式見同目錄的 `rail_fare.md`）。起訖要在同一個系統（跨系統要分段查，回 `Note` 說明）；這個方向 TDX 沒有時用反方向的票價（`Reversed`＝true）；`Fares`＝這組起迄所有等級的價格（`Tier`、`Name`、`Price`）：臺鐵 `E` 自強（含太魯閣、普悠瑪、EMU3000）、`E2` 自強商務座（EMU3000 騰雲座艙，TDX 有給才有）、`C` 莒光、`L` 區間（含復興、區間快）、`O` 普快；高鐵 `1` 標準座、`2` 商務座、`3` 自由座；捷運、輕軌、貓空纜車 `0`；阿里山林業鐵路 `1` 中興號、`5` 阿里山號、`7` 祝客（祝山線）。阿里山林業鐵路（`AFR-360`）與貓空纜車（`TRTCMG-MK01`）不在 TimeLink 的車站清單，也可以查（站名為 null）。`train_type`＝臺鐵（或阿里山林業鐵路）車種代碼（時刻 API 的 `TrainType.Code`）時另外回這個車種的 `Price`，`cabin`＝艙等（預設 1）。`Source` 是 TDX 的資料更新時間與有效日期。票價只用 TDX 給的值，不推算；轉乘優惠、電子票證折扣不含。沒有票價資料時回 503（50320） |
| `app_trip/fare_table` | 整包票價資料（前端自己查）：`meta` 與每個系統的 `stations`、`keys`、`tuples`、`matrix`，查法見 `rail_fare.md`；`system`＝只回一個系統 |

```
GET https://{$host}/txapi/app_trip/routes?from=TRA-0950&to=TRA-1210&extra=0
GET https://{$host}/txapi/app_trip/journeys?from=TRA-0950&to=TRA-1210&date=2026-10-26&start=08:00&end=10:00&sort=arrival
GET https://{$host}/txapi/app_trip/journeys?from=TRA-0950&to=TRA-1210&date=2026-10-26&start=09:00&end=10:00&by=arr
GET https://{$host}/txapi/app_trip/route_trains?route=TRA-0950.TRA.local.TRA-1000.TRA.express.TRA-3300&week=1&start=08:00&end=10:00
```

找路與串接的做法（查詢流程依序）：

1. **路由**（核心 A）：從路網與轉乘站推導所有可能的走法，推導途中每接一段就檢查排除條件，違反的前綴整串不再展開。路線連結圖找路線串（同一鐵路系統在交會站換線不算轉乘；同一路線最多搭 2 次，例如文湖線→板南線→文湖線、山線→海線→山線；有支線的捷運路線依營運路線站序，跨支線要在分岔站換車，例如蘆洲→大橋頭→三重），再逐段選轉乘站。寫死的只有通則：**重複經過同一個車站**（上下車站與沿途通過的站都算，同一個轉乘群組視為同一站；例如汐止到忠孝復興經板橋轉板南線會重複經過臺北，不列）、跨支線不能直接搭（在分岔站換車）。其餘都在**找路規則檔** `transfer/data/transfer_route_rules.json`（受版控）：`Search` 搜尋範圍參數（深度、路線數、同路線次數、上限）；`DirectPairs` 排除名單（不這樣走）——路由經過名單上的兩站時，兩站之間必須直接搭同一條路線（一段搭乘內完成；換線、換系統、步行、繞環島都算拆開），例如臺鐵南港、松山、臺北、萬華、板橋兩兩之間不繞捷運或高鐵，高鐵南港、台北、板橋兩兩之間不繞臺鐵或捷運；`LineTransfers` 加速清單（只這樣走）——兩條路線之間只用列出的轉乘群組；`RouteBans` 經由排除——同一系統連續搭乘中，經過 `From` 範圍的站、再經過 `Via` 的站、又到 `To` 範圍的站（省略＝同 `From`）就不列（`AnySystem`＝跨系統也算，整條路由一起看）；範圍是 `[{Line, StationRange?}]`，`Line` 必填，`StationRange` [A, B] 選填，只算該路線 A 到 B 之間的車站（環狀線依路線站序從 A 往後數到 B，兩站先後決定是哪一邊的弧）；範圍清單的每一項也可以寫單一車站代碼、`{Stations: [...]}` 或 `{Regex: "^TRTC-G0[1-9]$"}`，混寫一起進同一個過濾。`RouteBans` 另一種寫法是**轉乘走法排除**：`Transfers`（依序的轉乘站，每項一個範圍清單，同轉乘群組視為同一站）＋選填的 `Ends`（`Pair` [A, B] 起站在 A、迄站在 B 或反過來；`Any` 起站或迄站在清單內；`All` 兩站都在），整條路由的轉乘站串（正反向）完全相同時不列，不轉乘的直達不受影響；railtime（接軌時刻）的 52 條「依起訖站排除的轉乘走法」（bypassStationReg、bypassBothStationReg）就是用這個寫法併進來的（`Source`＝`railtime`），其中與本站已知最佳結果衝突的 11 條停用（`Disabled`，附 `DisabledReason`）。臺鐵環島由產生器依 `RouteBanRings` 把環切成 16 個區段，兩區段之間遠的一邊里程 ≥ 近的一邊 1.5 倍時，排除經由遠的一邊（例如嘉義～大橋到八堵～浮洲不經玉里、高雄到臺東不經北部）；`NoTransferStations` 不當轉乘站的車站——資料上的別名站（臺鐵臺北-環島 `TRA-1001`，`AliasOf` 臺北 `TRA-1000`），路由不在那裡轉乘，起訖是它時直接當臺北查；排除名單比對時同一轉乘群組裡同一鐵路系統的車站視為同一站。排除名單由 `agent/skills/rail-transfer/scripts/build_route_rules.php` 依估計時間產生（直接搭比任何其他走法快至少 max(5 分, 10%) 才列入；人工項目與 `Disabled` 會保留），每筆附 `Evidence`。**不轉乘的路由（同一路線、同一鐵路系統直通）一定會列出**（臺鐵、高鐵起訖之間時刻表上每一種直達車走的路線串，例如山線／海線、北迴／南迴，都列在該路由的 `Paths`），即使比轉乘慢，排序在前（轉乘次數優先）。
   **系統直達段**：臺鐵、高鐵的連續搭乘合成一段，連接寫業者代碼（`TRA`、`THSR`），代表不分路線直接查兩站之間的直達班車（例如八堵不停的車也查得到）；經過的路線串放在該段的 `Paths`（第一條是里程最短的，其他是同起訖的其他路線串，例如山線、海線），前端需要時再拿來顯示；
   **綜合指數找路**（`app/indexroute.php`，短程查詢與中長途分解的生活圈端共用）：不依轉乘次數截斷，而是依綜合指數（站間行駛分鐘＋中間站數 × 1 分停靠＋每次轉乘的步行分鐘與轉搭那一站全天平均班距的一半；臺鐵候車依生活圈手寫，`transfer_regions.json` 的 `TraWaitMinutes`）由小到大取前 20 條不繞圈的路徑（A* 搜尋，排除條件相同），另外把直達與一次轉乘的走法全部列出，最少要轉 2 次以上時另外保留最少轉乘那一層的前 3 條（轉乘少但慢的方案不會漏），起訖同群組的每個車站各至少 3 條；每條路由帶 `Index`（綜合指數，分鐘），生活圈端依 `Index` 取每個幹線站前 3 條（轉乘最少的不在前 3 時另外附上）。轉乘多但真的快的走法（捷運平行轉乘）因此不會被先丟掉。「最少轉乘」排序（`sort=transfers`）依時刻串出的方案排序，不受影響
   **補充資料**（`transfer/data/transfer_route_supplements.json`，人工維護、受版控）：自動找完後，每條路由逐一比對補充資料，條件（`Operators` 業者、`Classes` 車種等級、`From`／`To` 上下車站或路線範圍、`ViaLines`／`ViaStations`，都是陣列）百分之百符合的各多一條路由，由 `Logic` 指定的函式依 `Meta` 改寫：`TRA.LocalRelay` 臺鐵全程區間車在接力站換車、`TRA.HubTransfer` 中長途（搭乘段起訖的生活圈不相鄰）經由生活圈大站轉對號（`transfer/data/transfer_regions.json` 的 `TraHubs`：上車端取起點生活圈內離起站最近的大站，往行進方向、往反方向各最多兩個，往行進方向沒有時沿站序往下找第一個大站，下車端對稱；每種大站組合各一條；臺鐵段前後接捷運、輕軌時那一端只在端點本身上下對號（轉乘在大站，不產生大站下車再搭區間車到小站轉捷運）；出發、到達、轉乘都相同的方案取對號坐得久的（最靠近目的地的大站下車）；起訖站是捷運、輕軌時臺鐵段也一樣）、`TRA.ExpressTransfer` 區間車到大站換對號／大站換區間車（中長途改用大站轉乘）、`TRA.ChangeAt` 在指定的路線交會站換車（各段不限車種）、`TRA.Via` 改經指定車站換車（山線、海線車站之間經竹南、彰化折返，每個換車站各一條）、`ClassChange` 高鐵在台中、機捷在 A8 換快車或慢車。`ViaTra` 機捷機場第一航廈～老街溪的車站往返臺北生活圈時，路由經過臺北或板橋之後到機捷下車的那一段改成「臺鐵到中壢、老街溪轉機捷」（回程對稱；換掉沿途車站，所以重新檢查排除規則；每個樞紐站最多 `MaxRoutes` 條，取估計最好的基本路由改出來的）。補充路由切出的臺鐵段：區間車段在每個路線交會站切段（可續坐、也可換車），對號段也在路線交會站切段，同時經過西部、東部幹線的對號段另外在臺北切段（同檔 `ExpressSplit`）。journeys 用的路由清單裡，同一條補充資料把同一段臺鐵改寫成同一個樣子的（例如同一段臺鐵、後面接不同捷運的好幾條基本路由；高鐵換快慢車不去重），只留綜合指數最好的那條基本路由的。補充路由帶 `Supplement`（補充項目名稱）與 `BaseRoute`（從哪條自動路由展開）
   **中長途分解**（`app/trunk.php`，`transfer/data/transfer_regions.json` 的 `Trunk`）：起訖站的生活圈不相鄰時，拆成「起點端（起站→起點生活圈與相鄰生活圈的高鐵站、臺鐵大站）＋幹線（只搭臺鐵、高鐵）＋終點端」組合：兩端先各自做一般的短程找路（與單純查往大站、高鐵站的路由一致），依估計每個系統留前幾個幹線站，再與幹線組合；meta `trunk` 列出兩端留下的幹線站與組合數
2. **路由層排除**：`extra` 含 2 時高鐵路線不進圖；含 1 時不產生臺鐵對號段。**生活圈幹線規則**（`transfer/data/transfer_regions.json`）：起訖站的生活圈不同而且不相鄰時，高鐵或臺鐵對號的轉乘只能在起點、終點的生活圈或與它們相鄰的生活圈（例如臺北→高雄不在新竹、臺中換高鐵或臺鐵），東部往來西部另外可以在北北基或高雄轉乘；純區間車接區間車、捷運之間的轉乘不受限制，表裡沒有的車站不檢查，指定路由（`routes`、`route_trains`）不套用。生活圈以縣市為集合：北北基、新竹縣市、嘉義縣市、彰化與南投各一區，其他縣市各自一區。**高鐵站經過規則**（以生活圈判斷，同一生活圈內不檢查，例如汐止從南港、台北、板橋上高鐵都列；只對在桃園、新竹、苗栗、彰化、雲林、嘉義、台南上下車的檢查（`HsrPassCheck`），南港、台北、板橋、台中、左營停靠的直達車多，不檢查，例如桃園經由板橋上高鐵可以）：高鐵下車後的轉乘路線不能再經過另一個生活圈的高鐵站（含它轉乘群組裡的車站，例如臺鐵新左營＝高鐵左營），例如高鐵台南下車轉沙崙線、再經新左營往高雄不列；上車前也不能先經過另一個生活圈的高鐵站不搭；高鐵會經過起點（終點）生活圈有接其他鐵路的高鐵站時，要從那一站上車（下車），例如中壢不搭臺鐵到板橋上高鐵再經過桃園
3. **每段取時刻**（核心 B）並**排除列車**：依該段的車種等級與 `extra`
4. **串接**：每一班接下一段「到站＋轉乘分鐘」後最早到的那班；同一班車繼續坐（交會站直通、接力站沒換車）不算轉乘、不加分鐘；同一個銜接只留最晚出發的
5. **補充演算法（RAPTOR）**：路由經過臺鐵或高鐵時，用 RAPTOR 在使用者條件與各保底條件下各找一班，基本演算法（1～4）沒有同樣好的才補進來。只搭捷運、輕軌時不跑：捷運只有車站時刻表、沒有整列車的時刻表，RAPTOR 在有每班車時刻的臺鐵、高鐵才有價值
6. **去重複**：同一組班次（不同路由串出同一組車）只留一個（轉乘最少的）
7. **分類排序**：所有路由的方案合在一起，留下互不支配的（出發較晚、到達較早、轉乘較少），明顯繞遠的不列，再依 `sort` 排序並標上 Fastest、ShortestTime、FewestTransfers、Direct

#### `app_trip/trips`

```
GET https://{$host}/txapi/app_trip/trips?from=TRA-1000&to_text=九份&week=1&search_time=09:00
GET https://{$host}/txapi/app_trip/trips?from=THSR-1040&to=BUS-TPE-2219&use=bus&week=1&start=09:00&end=11:00&by=arr&r=500
```

| 參數 | 說明 |
| --- | --- |
| `from`、`to` | 代碼：車站 `TRA-1000`、站牌 `STOP-<StopUID>`、站位 `BUS-<縣市>-<StationID>`（同一個地方登記成好幾個站位時接著寫，例如 `BUS-TPE-1793-NWT-50041`，全部算進去；同名、在其中任何一個 100 m 內的本來就會算到，不必寫）、座標 `GEO-<緯度>-<經度>`（乘以十萬的整數，可再接 `-<半徑公尺>`） |
| `from_text`、`to_text` | 沒有代碼時用文字找：同名的車站、站牌一起比，起點和終點一起挑（在同一個生活圈的優先，再看遠近、有沒有車站、站牌多不多；分數在 `APP_PLACE_*`）。夜市、老街這類景點沒有同名的站牌時用簡稱找（「士林夜市」→「士林」），別的生活圈有一個有名得多的就選那個。有代碼時是顯示用的名稱 |
| `from_scope`、`to_scope` | 文字的地點在哪個縣市（代碼同 `public_bus_stop` 的 scope，逗號分隔）。不確定時接每個縣市的可能性 0～1（`KHH:0.8,TNN:0.2`；沒寫是 1）：可能性高的優先，不會排除別的縣市。說的縣市沒有、找到的又離另一端很遠時，當成找不到（`Missing`） |
| `via1`、`via2`、`via3` | 經由站：照順序一定要經過的地方，最多三個（`APP_TRIPS_VIAS`），寫法和 `from`、`to` 完全一樣（文字用 `via1_text`、`via1_scope`）。不能和 `trunk=coach` 一起給。說明見下 |
| `use` | `rail`、`bus`，逗號分隔；沒給是全部。公車還沒開放時只找鐵路；只要公車、或起訖是站牌、站位的回 503（50321） |
| `week` 或 `date`；`search_time`，或 `start`、`end`；`by`、`sort`、`extra`、`limit`、`max_transfers` | 同 `journeys`；`extra` 多一個 4（不搭國道客運），範圍 0～7 |
| `first=1`、`last=1` | 首班（那個營運日最早到得了的）、末班（最晚出發、當天還到得了的）。規則同 `journeys`：`week`／`date` 是那個營運日（04:00～27:59，沒給是現在這個營運日），不能和 `search_time`、`start`、`end`、`by` 或另一個一起給。說明見下 |
| `r` | 車站、座標附近多少公尺內的站牌都算。沒給是 {$busRadiusDef}，主要車站照各站自己的設定（`transfer/data/transfer_settings.json` 的 `BusStops`，例如臺北 500、新城 650）；座標附近都沒有時用最近的站牌（10 公里內，`APP_NEAREST_MAX_METERS`），過去那一段算進整趟 |
| `routes` | 只查這幾條路由（逗號分隔，可以有公車段；頭尾要和 `from`、`to` 相同），要和 `start`、`end`，或 `first`、`last` 一起給 |
| `trunk` | 長途的國道客運幹線：沒給時照原來的找，另外多找一種有好處的；`coach` 只列國道客運當幹線的，一條路線一種（最多 `APP_COACH_ROUTES` 條）；`none` 不找，其他找法還是可能搭到國道客運，完全不搭用 `extra=4`（不能和 `coach` 一起給） |
| `trunk_route` | 指定用哪一條國道客運當幹線（RouteUID，`data.Trunks` 裡的），要和 `trunk=coach` 一起給 |

- `data.From`、`data.To` 是實際用的起訖（`StationUID` 是上面的代碼，好幾個站位時是第一個；公車站牌另有 `City`，站牌所在的縣市，和代碼裡主管的縣市可能不同；座標另有 `StopMeters`，離最近的站牌幾公尺，沒有時是 null）。沒有方案時 `Reason` 是 `noPlan`、`nearDest`（起訖太近）、`noLand`（中間沒有陸路相連：離最近的車站超過 {$landKm} 公里的離島、國外，`APP_TRIPS_LAND_KM`，和小琉球、綠島；同一個島上照常查）或 `placeNotFound`（`Missing` 是哪一端：`from`、`to`、`via1`…）；`Incomplete` 是查不成的資料
- 怎麼找看兩端是什麼。**兩端都是車站**：鐵路的方案就是 `journeys` 的結果，兩站直線 `APP_TRIPS_BUS_RAIL_KM` 公里內、而且鐵路要花超過 `APP_TRIPS_BUS_RAIL_MIN` ＋每公里 `APP_TRIPS_BUS_RAIL_PER_KM` 分鐘時，另外補比最快的鐵路還快 `APP_TRIPS_BUS_FASTER` 分鐘以上、有搭公車的方案；沒有那麼快、但比列出的都便宜、轉乘也更少，而且最多比最快的鐵路晚到 `APP_TRIPS_BUS_CHEAPER_LATE` 分鐘的，再多列一種。都沒有就只列鐵路；鐵路到不了時公車照列。**有一端是站牌或座標**：鐵路和公車放在同一張路網裡一起找（最多搭 `APP_NET_RIDES` 班），中間哪一段搭公車都可以
- **國道客運幹線**：兩端的生活圈不同又不相鄰時，從國道客運反推：先找起點生活圈上得了、終點生活圈下得了的路線，兩頭再用公車、火車、捷運、輕軌接到它停的每一站（各最多 `APP_COACH_ACCESS_RIDES` 班，不出生活圈、不搭高鐵），整趟最快的當幹線。沒有直達的才找相鄰生活圈上下車的（`APP_COACH_ADJACENT`）。原來的方案都照列；比它們都早到、都便宜（不能慢太多）或原來沒有方案時才多列一種（`APP_COACH_LIST`）。這種方案多 `Trunk`（`Mode`、`RouteUID`）；`data.Trunks` 是可以選的幹線，照整趟估計的時間排：`RouteUID`、`RouteName`、最好的一組上下車站 `From`、`To`、`RideMinutes`、`EstMinutes`（整趟，不含等車）、`Transfers`、`Source`（車程照 `timetable` 或 `estimate`）
- 只選公車時先找指定的站牌，之間沒有路線、或查的時間沒有車，才放寬到兩端 `APP_BUS_OD_WIDEN_METERS` 公尺內的站牌，走過去的時間算進整趟
- 只選鐵路、起訖不是車站時，除了最近的車站，也試附近幾個班次多的車站（`APP_TRIPS_STATIONS`、`APP_TRIPS_STATIONS_KM`）。走路去搭的那班車中途會停走路更近的站時，改在那一站上車；下車也一樣
- 查一個時刻、那個營運日已經沒有方案時列隔天首班起（以抵達為準時是前一天末班以前），`meta` 帶 `base`、`base_time`、`base_week`，同 `journeys`
- **首班、末班**（`first=1`、`last=1`）：比的是時刻，不管要等多久。和一般查詢一樣，各種走法都列，每一種列它的首班（末班）；`first` 依到達由早到晚、`last` 依出發由晚到早，第一筆就是整體的首班（末班）；隔天 04:00 以後才到的夜班客運不算；`sort`、`use`、`extra`、`max_transfers`、`trunk` 照樣可以用。
  兩端都是車站時，`APP_TRIPS_BUS_RAIL_KM` 公里內的公車只要比最早（最晚）的鐵路早到（晚開）`APP_TRIPS_BUS_FASTER` 分鐘以上就列，不看鐵路慢不慢；比較便宜又少轉乘的也照樣多列一種。
  完全沒有班次資料的公車不知道開到幾點，不會當成半夜還有車；沒有別的走法時才用，`meta.no_schedule` 是 true、`Uncertain` 有 `bus`，這時的時刻只是用 06:00 出發（末班 22:00 前到）查的，**不是首末班時刻**。
  `meta.complete` 是 false 時，時間或記憶體不夠，沒有找完，可能還有更早（更晚）的
- 方案的 `Kind`：`rail` 只有鐵路（兩端都是車站時就是 `journeys` 的結果）、`mixed` 鐵路接公車或步行、`bus` 只有公車
- 公車段是 `Type` 為 `ride`、`Mode` 為 `bus` 的段：`LineUID` 是路由字串的寫法，`From`、`To` 的 `StationUID` 是 `STOP-…`，其他欄位同 `public_bus_od/plan`。多 `Through` 的，是坐到底站後同一班車接著開另一個方向（`Through.Direction`），`To.StopSequence` 是那個方向的站序。時刻照班表或班距推估（`DepartureSource`、`ArrivalSource` 是 `estimate`）；這個方向沒有資料時用對向開到底站的時刻推算，兩個方向都沒有時多算 `APP_PLAN_BUS_WAIT` 分鐘等車
- 步行段的 `Far` 為 true：走不到、也沒有接得上的公車，分鐘數是開車的估計（`Meters` 是 null 時只知道分鐘）；有別的走法時不列這種方案
- 慢很多、轉乘和票價也沒有比較好的公車與接駁方案不列（至少留一種搭法）。有一端是站牌或座標、鐵路和公車都要找（`use` 沒給或 `rail,bus`）時例外：有搭鐵路的、有搭公車的各至少列一種搭法，再慢也列（那個時段沒有車、或查不到的除外）
- 直達的公車路線有好幾條子路線（停靠方式不同）時一起對班次，列最近的一班；有的子路線沒有班次資料、有的有時，只用有的
- **經由站**（`via1`～`via3`）：兩個地點之間各查一次再接起來，整條路由重新對時刻、算票價。同一班車開過經由站也算（要有停靠），不必下車，前後合成一段；另外只要有得換，一定有一個方案在每個經由站都下車換車（`Vias` 的 `Through` 都是 false；`route` 在那一站可能寫成 `車站.walk.同一站`，意思是換別班車）；鐵路、公車都找時，不會慢太多的話也有一個在經由站改搭公車。不指定停留多久，只留換車的時間；起點和終點可以是同一個地方。
  `data.Vias` 是實際用的經由站（同 `From`）；每個方案的 `Vias` 是到、離經由站的時刻（`ArrivalTime`、`DepartureTime`、`ArrivalMinute`、`DepartureMinute`），`Through` 為 true 是坐在車上經過；走到經由站的步行段有 `Via`。
  不找國道客運幹線（沒有 `Trunks`）。用 `routes` 查同一種走法的前後班時，經由站要照樣帶
- 所有 `*Minute` 都從查詢那一天 0 時起算（`service_week` 等於 `week`）。同一 IP 同時最多 {$tripsRun} 個，超過回 429（42905）

#### `app_trip/plan`

**deprecated（2026-12-30 起）**：慢慢退場，請改用 `app_trip/trips`。留給已經在用的程式，照常可以查，但不再加新功能；還沒有定停用的日期。
回應多帶 `Deprecation` 標頭（RFC 9745，標記時間的 Unix 秒數，例如 `@1798560000`；錯誤的回應也有）和 `meta.deprecated`（`since`、`use`），其他欄位和狀態碼不變。對照：

| `plan` | `trips` |
| --- | --- |
| `from`、`to`、`from_scope`、`to_scope`、`date`、`week`、`by`、`max_transfers` | 一樣 |
| `from_place`、`to_place` | `from_text`、`to_text` |
| `from_lat`＋`from_lon`、`to_lat`＋`to_lon` | `from`、`to` 寫 `GEO-<緯度>-<經度>`（乘以十萬的整數） |
| `time=HH:MM` | `search_time=HH:MM` |
| `only=rail`、`only=bus` | `use=rail`、`use=bus` |
| `no_express=1`、`no_hsr=1` | `extra=1`、`extra=2`（兩個都要是 `3`） |
| `prefer=fastest`、`cheapest`、`transfers`、`shortest` | `sort=arrival`、`fare`、`transfers`、`duration`（只換排列的順序） |
| `time=first`、`time=last` | `first=1`、`last=1`（`date` 一樣是那一天；沒給 `date` 時 `trips` 是現在這個營運日，今天的首班已經開走也不會換成明天） |
| `time=now` 或沒給時刻 | 沒有。自己給 `search_time`；都不給時是從現在起的一段時間，不是一個時刻 |
| `only=hsr` | 沒有。從結果挑 `Legs` 裡 `System` 是 `THSR` 的 |
| 車站和地標一起給（查不到地標就用車站，`Destination.Guess`） | 沒有。先用 `to_text` 查，`Reason` 是 `placeNotFound` 再改用車站查一次 |
| `Reason` 的 `tooFar`、`Near`（離起點最近的站） | 沒有。離站牌多遠看 `From.StopMeters`、`To.StopMeters`（只有座標有） |
| `Cards`（只有分鐘數） | `journeys`（格式同 `app_trip/journeys`，有 `DepartureTime`、`ArrivalTime`） |

```
GET https://{$host}/txapi/app_trip/plan?from_lat=25.0136&from_lon=121.4628&to=TRA-1000
GET https://{$host}/txapi/app_trip/plan?from=TRA-1000&to=THSR-1070&to_place=佛光山&to_scope=KHH&date=2026-10-26&time=15:00&by=arr&prefer=cheapest&max_transfers=2
```

| 參數 | 說明 |
| --- | --- |
| `from`、`to` | StationUID。和 `*_place` 一起給時是「你認為離地標最近的車站」，後端用座標核對，太遠就換掉 |
| `from_place`、`to_place` | 地標名稱（景點、醫院、學校…），用站牌資料找座標；`from_scope`、`to_scope` 是縣市代碼（寫法同 `app_trip/trips`），同名時優先。兩端都是地標時一起挑 |
| `from_lat`＋`from_lon`、`to_lat`＋`to_lon` | 座標。每一端至少要給車站、地標、座標其中一種 |
| `date` 或 `week`、`time`、`by` | `time` 是 `HH:MM`、`now`、`first`（首班車）、`last`（末班車）；沒給就是現在出發，指定了別的日子時是 08:00。`by=arr` 是幾點前要到 |
| `only` | `rail` 只要鐵路捷運、`bus` 只要公車、`hsr` 只搭高鐵；沒給都列 |
| `prefer` | `fastest`（預設）、`cheapest`、`transfers`、`shortest`：先列哪一種 |
| `no_hsr=1`、`no_express=1` | 不搭高鐵、不搭臺鐵對號快車 |
| `max_transfers` | 最多轉乘幾次，起點到車站、車站到終點的公車也算 |

回應 `data`：`Cards` 是方案（鐵路在前、公車在後）。鐵路帶 `Station`（上車站）、`Start`／`Goal`（起點到車站、車站到終點怎麼接，`Bus` 是公車、null＝沒有公車或走得到）、`Journey`（同 journeys 的方案）、
`Query`（用同樣條件再查 journeys 的值）、`Tags`；公車帶 `Stop`、`Journey`（同 `public_bus_od/plan`）、`Query`。`Goals` 是比較過的下車站，`Near` 是離起點最近的車站或站牌。
沒有方案時 `Cards` 是空的，`Reason` 說原因：`placeNotFound` 找不到地標（`Missing` 是哪一端）、`nearDest` 已經在終點附近、`tooFar` 離車站與站牌都超過 {$planMeters} 公尺、`noPlan` 有站但到不了。
`At` 是實際查的條件：`Date`、`Time`（`HH:MM`、`first`、`last`）、`By`，照這個再查一次是同一個查詢；`Day` 是下面這些分鐘數從哪一天 0 時起算（末班車是 `Date` 的隔天）。
每個方案帶 `DepartureMinute`、`ArrivalMinute`（整趟，含前後的步行與公車）；鐵路另有 `RailMinute`（火車或捷運的開車時刻，對應 `Journey.DepartureMinute`）。`Start`、`Goal` 的 `Access` 是怎麼到車站：`walk`、`ride`（走不到又沒有公車）、`bus`、空字串（就是那個車站）。
接駁公車的 `Bus.Journey` 是整個公車方案，欄位和內容同 `public_bus_od/plan`；`Bus.Times` 是每一段（順序同 `Journey.Legs`）對上這班火車後推估的 `DepartureMinute`、`ArrivalMinute`，公車方案的在 `Times`。主要的路線那時候沒開、並列的路線有開時，換成並列的那一條，里程和票價不明（null）。
`Incomplete` 列出這次沒查成功的部分（`place`、`rail`、`bus`），不是空的時候不要當成「沒有」。`Destination.Guess`＝true：查不到地標的位置，車站是照參數給的，沒有核對過。
`Start`／`Goal` 的 `Minutes` 含等車，`Bus.Minutes` 與公車的 `EstMinutes` 只有車程（依距離推估）。

- **接得上才列**：起點和終點同一套規則，只是過程顛倒。公車那天沒開、那個時刻以後當天已經沒有車的不列；接駁公車要在火車開車前到站，下車後也要還有公車；轉乘的每一段都對時刻。有接得上的方案時，接不上的都不列。班表有發車時刻的照時刻，只知道班距或首末班、或完全沒有資料的多算 {$planWait} 分鐘等車。
  看班表的服務日（含停駛日）與時刻，這個方向沒有班表的看首末班；營運日以 04:00 換日。例假日看資料寫的國定假日，沒寫的用星期日。
  地標最近的車站都接不上時，再試最多 {$planMore} 個公車開得到的車站（離另一端比較近的優先）；多試的時候算不完就照列已經算好的。還是沒有，才列只知道距離的方案（可以搭計程車）：那一頭的 `Bus` 是 null
- **首班車、末班車**（`time=first`、`last`）：公車方案照時刻排（首班最早到的、末班最晚開的先列；給了 `prefer` 先照它），並多試附近幾個車站。只看地點附近的車站，要在很遠的車站才接得到的公車（例如左營經枋寮到墾丁）可能漏掉，可以用 `trips` 查隔天的 `search_time=03:55&by=arr` 對一次
- **`Uncertain`**：這個方案不確定的地方，空陣列＝都照時刻表。`train` 有推估的班次時刻、`busEstimate` 有公車而且照班次資料推估（班表、班距或首末班）、`bus` 有公車但沒有任何班次資料、`distance` 車站到地標只知道距離、`place` 車站是照參數給的、沒有核對過。只有 `busEstimate` 時註明是預估參考就好，有其他的要提醒用戶實際資料可能不同
- **`CrossDay`**：true＝整趟（說了時刻時從那個時刻算起，含接駁）跨過半夜 12 點，例如今晚出發、隔天早上才接得上。等很久的方案照列
- **沒有方案和失敗是兩回事**：查詢都成功、只是沒有方案時回 200 與 `Reason`，不必重試。一個方案都沒有而且有資料查不成時回 503（50323）；超過 {$planMax} 秒回 503（50324），不回算到一半的方案。主機的記憶體不夠算完時當成沒有方案（`noPlan`）
- **同一 IP 同時最多 {$planRun} 個**：前一個還沒算完時回 429（42905）與 `Retry-After`，過幾秒再試
- 速度、距離、張數等數值在 `libs/config.json` 的「方案查詢」群組，各站可以覆蓋

時段參數（`app_trip` 的 direct、route_trains、journeys 共用）：`start`～`end`（`HH:MM` 標準時間，也照收 24 時以後的寫法，見下方「時間」；`end` 早於 `start` 且都在 24 時前＝跨午夜），`by=dep`（出發時刻在時段內，預設）或 `by=arr`（抵達時刻在時段內）。只給 `start` 時 `end`＝`start`＋系統最長可查詢時段（`QUERY_MAX_RANGE_MINUTES`，目前 {$qRange}；不限時到營運日結束）；只給 `end` 時往前同樣長度；都省略時從現在起算（direct 為全日）。route_trains、journeys 最長沿用 `QUERY_MAX_RANGE_MINUTES`。舊參數照收：`depart`＝`start`（by=dep）、`arrive`＝`end`（by=arr），不能混用。meta 回 `by`、`start`、`end`。單站、路線時刻表的 `start`／`end` 比的是發車時刻。

- 日期：`date=YYYY-MM-DD` 或 `week=0～6`，都省略時用**現在的營運日**（凌晨 00:00～03:59 算前一天）；目前依定期時刻表的星期
- 時間參數（`app_trip` 的 journeys、direct、route_trains，`app_line/timetable`，`app_station` 的 timetable、departures）是**標準時間**，`week`／`date` 是那個時刻的日曆日，由 API 換算成對應營運日的時刻表：星期三 `02:00`＝星期二營運日的 `26:00`。也照收營運日的 24 時以後寫法（＝`week` 那一天營運日的深夜），所以**星期三 `24:20` 與星期四 `00:20` 同義**（使用者規則 2026-11：參數語意兼容）。`end` 早於 `start`＝跨午夜（`22:00`～`01:00`）。時段跨過 `04:00`（例如 `03:00`～`06:00`）時，journeys、direct、route_trains、單站時刻表把前一天深夜與當天清晨兩個營運日都查、合在一起；路線時刻表（有分頁）回 40020，請分成 04:00 前、後兩段查
- 回應的 `*Time` 為 `00`～`23` 時，另附 `*Minute`＝時刻所在營運日的分鐘數（深夜可超過 1440）方便排序。方案、班次帶 `Week`（所屬營運日的星期，查 `app_train/stops` 帶這個）；meta 的 `week`（與 `date`）是查詢給的，`service_week`（給了 `date` 時另有 `service_date`）是 `*Minute` 所在的營運日（合併兩個營運日時，前一天深夜的班次 `*Minute` 可能小於 240 或是負的），`start`、`end` 回標準時間；路線時刻表的 `next`（下一頁的 `start`）也是標準時間，與查詢的 `week` 一起用
- 每一班都有 `RunCode`（班次代碼），可直接帶給 `app_train/stops`。捷運的班次代碼含星期與資料雜湊，只在同一份離線資料內有效
- `Train` 是真實的車次代碼（臺鐵、高鐵，例如 `TRA-1132`；`TrainNo` 是車次號碼）；捷運、輕軌沒有車次，`Train`、`TrainNo` 都是 null，系統編的班次代碼只放在 `RunCode`，不要當車次顯示
- 捷運、輕軌的到站多為推算：每班帶 `DepartureSource`／`ArrivalSource` 或 `Source`、`DataTier`（real／mixed／derived），前端可標示「約」

### 路由代碼 `route`

看得懂、放進網址參數不必編碼的路由寫法，只用英數字與 `-` `.`（JS `encodeURIComponent`、`URLSearchParams`，
PHP `urlencode`、`rawurlencode`、`http_build_query` 都不會編碼這些字元）。

- 結構：`車站.連接.車站.連接 … 車站`，每兩個車站之間一個「連接」，中途的車站就是轉乘站
- 搭車：路線代碼，或業者代碼（`TRA`、`THSR`，系統直達段：不分路線查站到站直達班車；舊的臺鐵、高鐵路線代碼仍可用，只查該路線），可再接車種等級 `local`（慢車：臺鐵區間、區間快，高鐵各站停，機捷普通車）或 `express`（快車：臺鐵莒光以上、高鐵直達與跳站、機捷直達車），省略為不限
- 步行到另一個車站：`walk`，或 `walk-<分鐘>` 指定分鐘（只寫 `walk` 用轉乘群組的分鐘）
- 公車（只有 `app_trip/trips` 收）：市區公車 `CITY-<RouteUID>`、公路客運 `INTERCITY-<RouteUID>`，兩端是站牌 `STOP-<StopUID>`。同一條路線有好幾條子路線時再接 `sub-<SubRouteUID>-<方向>`（有變體時再加 `-<變體>`）指定
- 關鍵字（`walk`、`local`、`express`、`sub`）要整個元素完全命中（名稱在第一個 `-` 之前，之後是參數）才算，其他一律當車站或路線代碼

```
TRA-0900.TRA.TRA-1000.walk.TRTC-BL12.TRTC-BL.TRTC-BL15.walk.TRTC-BR10.TRTC-BR.TRTC-BR22     基隆→東湖
TRA-1000.TRA.local.TRA-0980.walk-7.STOP-THB312540.INTERCITY-THB1088.STOP-THB269511                  台北→四腳亭（區間車到南港轉公路客運 1088）
TRA-0950.TRA.local.TRA-1000.TRA.express.TRA-3300                                              五堵→臺中（區間車到臺北換自強號）
```

### 排除的列車等級 `extra`

找路與時刻組合的 `app_` API 都有 `extra`（0～3，預設 0），用位元決定**不搭**哪些列車：

| bit | 名稱 | 開啟後排除 |
| --- | --- | --- |
| 1 | 不搭臺鐵對號 | 臺鐵莒光、自強（推拉式、EMU3000）、普悠瑪、太魯閣 |
| 2 | 不搭高鐵 | 高鐵 |

`extra=0`（預設）不排除；`1` 臺鐵只搭區間車與區間快；`2` 不搭高鐵；`3` 兩者都不搭。捷運、輕軌一律可搭。`app_trip/trips` 另外有 4＝不搭國道客運（可以相加，0～7）：
不找國道客運幹線，其他段也不搭標成國道客運的路線（`BusRouteType` 13）；市區公車與一般公路客運照列，走高速公路的也是；回應的 `meta.NoCoach` 是 true。慢車與快車的分法在
`libs/txapi/transfer/data/transfer_seed.json` 的 `ClassChange`（臺鐵依車種代碼；高鐵、機捷依停靠站，起訖之間每站都停的是慢車）；快慢車換車站、區間車接力站在補充資料 `transfer_route_supplements.json` 的 `Meta`。

### AI 助理 `app_ai`

給本站前端的聊天圓球用，不是公開查詢 API：只給同網域或 `ALLOWED_ORIGINS` 列出的網站（其他來源回 403，`errorCode` 40304；後臺身分不限）。
設定檔的 `AI_CHAT_API_URL` 與 `AI_CHAT_SECRET` 都有填、`AI_CHAT_ENABLED` 沒有關掉時才啟用；啟用時 `public_info/init` 的 `data` 多一個 `Ai`（連線路徑與上限），沒有啟用時沒有這個欄位。

設定 `AI_CHAT_DIRECT` 決定由誰呼叫聊天機器人服務：

- **`true`（預設）前端直接呼叫**：`Ai.Direct` 有 `Url`（服務網址）、`Token`（`app_ai/token`）、`Prompt`（提示文件的路徑 `public_info/ai_prompt`，可快取）。
  每次送出前 `POST` 到 `app_ai/token` 換一張短效的對話 token（`{"Token", "ExpiresIn"}`），以 `Authorization: Bearer` 送到服務；金鑰不送出。換不到時回 502（50220）；服務說太頻繁時回 429（42906）與 `Retry-After`
- **`false` 由本站轉發**：用下面兩支。`true` 時 `chat` 停用、`false` 時 `token` 停用（50322）

```
GET  https://{$host}/txapi/app_ai/hello    連得上聊天機器人服務時回 {"Ready": true}，否則 503（50322）；不會用到 LLM
POST https://{$host}/txapi/app_ai/chat     送出一句話，以 SSE 回覆
```

- `chat` 的內容是 JSON：`message`（用戶的一句話）、`state`（目前畫面的文字描述，只收固定欄位）、`history`（前幾則 `{role: user|assistant, text}`）。角色設定、文件、操作指令表都由後端組，前端不能改
- SSE 事件：`accepted`（收到了）→ 每隔幾秒一行 `: ping` → `reply`（`reply_chat` 回話、`is_need_next_chat`、`data.steps` 操作指令）或 `error`（50220）→ `done`。還沒開始串流就失敗的（參數錯誤、次數限制）回一般的 JSON 錯誤
- 次數限制（只有本站轉發時）：同一 IP 的短時間窗與一天各一道（目前 {$aiMin} 次／{$aiMinSec} 秒、{$aiDay} 次／{$aiDaySec} 秒），超過回 429。要改值：各站在 `custom/libs/config.json` 或後臺「設定管理」設 `QUERY_AI_CHAT_IP_TIMES`、`QUERY_AI_CHAT_DAY_TIMES`，預設值在 `libs/config.json`
- 對話內容不存在本站。用戶在聊天室按「取得所在位置」並允許瀏覽器定位後，座標（取到小數 4 位，約 11 公尺）會放在那句話裡送到聊天機器人服務；附近車站、班次、公車方案由網頁用 `app_trip/trips` 一次取得（座標由網頁帶，不經過 LLM），距離上限是 `Ai.NearestMax`

## 後臺（`admin_` 開頭的 action）

需要後臺身分的操作一律以 `admin_` 開頭，一看就知道 `Authorization: Bearer` 帶的是後臺 PAT（不是 TDX token）。

- 登入：後臺頁面（網址不公開，向管理者索取）；或 API 帶 `Authorization: Bearer <PAT>`（主機拿掉 Authorization 時改用 `X-Admin-Token`）
- PAT：登入後在「我的帳號」選名稱與到期日產生（`tdxp_` 開頭，原文只顯示一次）；權限跟著帳號的角色
- 權限：以路由（下表）為單位，角色可勾讀取、寫入；`manager` 角色擁有全部路由的讀寫。面板選單只顯示有讀取權限的路由
- 用 cookie 登入時，寫入動作要 POST 並帶 `X-CSRF-Token`（`/txapi/admin_auth/me` 回傳）
- 已登入或帶 PAT 的請求不計查詢次數，轉乘查詢也不限時間範圍
- 新主機沒有預設帳號：網站第一次執行後 {$setupHours} 小時內，打開後臺會出現「首次設定」，由你建立第一個管理者帳號（`/txapi/admin_auth/setup`）；逾時或要重來，在網站根目錄放 `admin-setup.txt`（內容空白＝重新開放；內容 `reset`＝清除所有帳號後重新開放），FTP、主機檔案管理或 git 佈署都可以
- 登入紀錄保留 {$logDays} 天

{$adminRoutes}

| action | func | 說明 |
| --- | --- | --- |
| `admin_auth` | `login`（POST username、password）、`logout`、`me`、`password`（POST old_password、new_password）、`tokens`、`token_create`（POST name、expires=YYYY-MM-DD）、`token_revoke`（POST id） | 自己的登入、密碼與 PAT，任何帳號都能用 |
| `admin_accounts` | `users`、`roles`、`routes`、`logs`、`tokens`；`user_create`、`user_update`、`user_delete`、`role_create`、`role_update`、`role_delete`、`token_revoke` | 帳號、角色與權限、登入紀錄（時間、IP）、所有 PAT |
| `admin_settings` | `view`、`checklist`；`save`（POST changes）、`download`（POST，整包 custom/） | 設定管理：檢視、初始化檢查清單（新主機上線的步驟與下一步）、項目編輯器、整包下載（不提供上傳，請用 FTP） |
| `admin_cache` | `summary`、`purge` | 見上方 |
| `admin_download` | `status`、`sync`、`prune`、`refresh`、`mirror`（都要帶 `service=tdx`、`transport`） | 見 `/txapi/download` 說明。讀取權限即可的：`status`（後臺「離線資料」頁：檔案、資料庫、開放狀態、TDX 額度；公車另有各範圍的 DataVersion、上次檢查時間、待抓的 API 與更新紀錄，`log=` 筆數）、`mirror`（主機上已存檔的清單與檔案，給本機新環境同步離線資料）、`sync` 帶 `dry_run=1`（只列要做的事）、`prune` 不帶 `confirm` |
| `admin_download_to_sqlite` | `status`、`build`、`rollback`、`quality`（都要帶 `transport`；`quality` 只有 `bus`） | 見上方 |
| `admin_transport` | `status`；`enable`、`disable`（POST，帶 `transport`） | 見上方：運具對外開放與關閉 |
| `admin_holiday` | `list`；`save`（POST date、zh、en，改日期時帶 old_date）、`delete`（POST date） | 例假日：年度節日的日期與中英文名稱（後臺「例假日」）。查詢帶 `date`（或沒帶 `week`、用現在）時，例假日用時刻表自己註明的國定假日班次，沒註明的用星期日的 |
| `admin_transfer` | `build_groups`、`history`、`restore` | 轉乘群組產生、產生檔舊版與換回。`transfer_seed.json` 改過（雜湊與上次重建不同）、或下載／同步了新的離線資料時，第一次查詢會自動重建轉乘群組與里程（不必手動 `build_groups`） |
| `admin_finder` | `status`；其餘同 `/txapi/finder` 的查詢 | 面板「查詢功能」（`admin_finder`）、「查詢測試」（`admin_finder_try`） |
| `admin_traffic` | `list`、`ip`、`blocks`；`block`、`unblock`（POST） | 各 IP 的請求頻率與總量（保留 {$trafficDays} 天）、封鎖與解鎖；被封鎖的 IP 回 403（40303），已登入或帶 PAT 的請求除外 |
| `admin_sqlite` | `help`、`tables`、`schema`、`rows`（只接受 GET） | 見上方：SQLite 資料庫唯讀瀏覽（後臺「資料庫」） |


## 靜態資料快取

軌道與公車的靜態資料會存在伺服器上，重複請求直接回快取，不消耗 TDX 額度。

### 會快取的 API

| 模式 | 分類 | 資源名稱 |
| --- | --- | --- |
| 軌道 | 靜態資料 | {$railStatic} |
| 軌道 | 定期時刻表 | {$railTime} |
| 軌道 | 指定日期時刻表 | {$railDaily} |
| 公車 | 靜態資料 | {$busStatic} |
| 公車 | 班表 | {$busTime} |

資源名稱指路徑中的那一段，例如 `/api/basic/v3/Rail/TRA/Station` 是 `Station`、
`/api/basic/v2/Bus/StopOfRoute/City/Taipei` 是 `StopOfRoute`。
沒列在表上的（列車與公車即時動態、到站預估、剩餘座位、`Alert`、`News` 等）一律不快取。

### 快取時間

{$policy}

- 新鮮期內直接回快取
- 過了新鮮期就用 `If-Modified-Since` 向 TDX 確認；沒變時 TDX 只回 304，不重新下載，但仍計入 TDX 流量
- 超過最長保存就整份重新下載

### 快取鍵

快取以「路徑 + 參數」區分：參數不同（例如多了 `\$filter`、`\$top`、`\$select`）就是不同資料，各存一份。
語意相同、只是寫法不同的請求會共用同一份快取：

- 參數順序不同：`\$format=JSON&\$top=30` = `\$top=30&\$format=JSON`
- 編碼不同：`%24format` = `\$format`、`%20` = `+` = 空白、路徑中的 `%E5%8F%B0` = `台`
- 參數名稱大小寫不同：`\$Format` = `\$format`；`\$format` 的值也不分大小寫（`JSON` = `json`）
- 多餘的 `&`、空參數會忽略

實際轉給 TDX 的網址仍是前端原本的寫法，正規化只用於快取比對。
`\$filter` 等參數值本身的大小寫與內容不做改動（值不同就視為不同查詢）。

### 回應 header

| Header | 說明 |
| --- | --- |
| `X-Proxy-Cache: HIT` | 直接由快取回應 |
| `X-Proxy-Cache: MISS` | 剛向 TDX 取得並存入快取 |
| `X-Proxy-Cache: REVALIDATED` | 向 TDX 確認資料未變，由快取回應 |
| `X-Proxy-Cache: STALE` | TDX 失敗或被限流，暫時回傳過期的快取 |
| `X-Proxy-Cache: BYPASS` | 不快取、直接轉發 TDX 的回應：TDX 回的是檔案附件（見下方），或這次存不下來 |
| `X-Proxy-Cache-Category` | 這筆資料的分類：`static`、`timetable`、`daily` |
| `Age` | 距離上次向 TDX 取得或確認過了幾秒 |

以上 header 都已開放跨網域讀取。瀏覽器端最多再快取 10 分鐘（`Cache-Control: private`）。

TDX 少數大型整包資料（例如不帶起訖站的 `/v3/Rail/TRA/ODFare`）本身是 **`.json.gz` 檔案附件**
（`Content-Type: application/octet-stream`、`Content-Disposition: attachment; filename=….json.gz`），
不是一般 JSON。這類回應**不快取**，每次都直接轉發（header 與內容和直連 TDX 相同，也會消耗 TDX 額度），
前端需自行解壓一次 gzip 才是 JSON。

## 設定（custom/libs/config.json）

程式、通用資料、私密資料分開存放：`libs/` 只有程式、預設值與人工維護的資料（隨程式佈署）；
所有設定項目、預設值與說明在 `libs/config.json`（隨程式佈署）；這個站自己的設定與私密值寫在資料根目錄（預設＝網站根目錄，網站根目錄的 `env_path.php` 可以改到別處）的
`custom/libs/config.json`：一個 JSON 物件，只放要覆蓋的項目（例如 `{"QUERY_RATE_LIMIT_PER_MINUTE": 30}`），
有的名稱就用它的值，沒有才用預設值；底線開頭的名稱是註記。不存在時自動建立（只有一組隨機的 `APP_SECRET_KEY`）。
後臺「設定管理」只改這個檔裡被編輯的項目，舊版存在 `custom/libs/config_history/`；舊格式 `custom/libs/config.php` 會自動轉成 JSON。

`custom/`（禁止網址存取、不進版控、要備份）：`libs/config.json` 覆蓋值與私密值、`libs/txapi/transfer/data/` 轉乘產生檔與舊版、
`libs/txapi/admin/` 後臺帳號資料庫、`agent/` 私密的維護筆記。快取類暫存在 `download/tdx_proxy_files/`，丟了會自己重建。
重新佈署程式時只換 `libs/`、`.htaccess`、`index.php`，其他都不動。

目前的設定（公開版：私人設定只顯示預設值與「custom 有自訂」，金鑰只顯示是否已設定；實際值要後臺 `admin_settings` 讀取權限）：

{$cfgTable}
MD;
}

/** 設定表（Markdown，公開版）：私人設定只顯示預設值與是否自訂，金鑰只顯示已設定／未設定 */
function docsConfigTable()
{
    $md = "| 常數 | 值 | 說明 |\n| --- | --- | --- |\n";
    $items = configItems();
    foreach (configReport(false) as $name => $r) {
        if ($r['level'] === 'secret') {
            $v = '`' . $r['value'] . '`';
        } else {
            $v = '`' . str_replace('|', '\\|', json_encode($r['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '`';
            if ($r['level'] === 'private') {
                $v = '預設 ' . $v . ($r['customized'] ? '（custom 有自訂）' : '');
            } elseif ($r['source'] === 'custom') {
                $v .= '（custom）';
            }
        }
        $desc = str_replace(["\n", '|'], [' ', '\\|'], $items[$name]['desc']);
        $md .= '| `' . $name . '` | ' . $v . ' | ' . $desc . " |\n";
    }
    if (configCustomError()) {
        $md .= "\n**注意**：自訂設定檔讀取失敗，目前全部用預設值（詳細見後臺設定頁）\n";
    }
    return $md;
}

/** GET /txapi/readme；/txapi/readme/agent 是給 AI agent 的查詢指引（agentguide.php） */
function actionReadme()
{
    $func = strtolower(trim((string) ($_GET['func'] ?? '')));
    if ($func === 'agent') {
        docsSendAgentGuide();
    }
    if ($func === 'stations') {
        docsSendStationCatalog();
    }
    if ($func !== '') {
        sendJson(404, ['ok' => false, 'error' => 'Unknown readme: ' . $func, 'readme' => TXAPI_PREFIX . '/readme', 'agent' => TXAPI_PREFIX . '/readme/agent', 'stations' => TXAPI_PREFIX . '/readme/stations']);
    }
    http_response_code(200);
    header('Content-Type: text/markdown; charset=utf-8');
    header('Cache-Control: no-store');
    echo docsRender();
    exit;
}

/** 健康檢查內容：根路徑與 /txapi/status 共用，附上文件連結。設定值依權限：有 admin_settings 讀取權限才顯示實際值 */
function statusInfo()
{
    $host = $_SERVER['HTTP_HOST'] ?? SITE_HOST;
    $full = function_exists('adminCan') && adminCan('admin_settings', 'read');
    $settings = ['file' => 'custom/libs/config.json', 'scope' => $full ? 'full' : 'public', 'values' => configReport($full)];
    if ($full) {
        $settings['unknownKeys'] = configUnknownKeys();
        $settings['error'] = configCustomError();
    } elseif (configCustomError()) {
        $settings['error'] = '自訂設定檔讀取失敗（詳細見後臺）';
    }
    return [
        'product'    => PRODUCT_NAME,
        'service'    => PRODUCT_SERVICE_NAME,
        'configured' => isConfigured(),
        'readme'     => 'https://' . $host . '/txapi/readme',
        'agent_guide' => docsAgentGuideUrl(),
        'agent_guide_full' => 'https://' . $host . '/llms-full.txt',
        'station_codes' => 'https://' . $host . '/txapi/readme/stations',
        'panel'      => 'https://' . $host . '/panel/',
        'site'       => siteInfo(),
        'settings'   => $settings,
        'hint'       => 'AI agents answering Taiwan public transport questions (rail, bus and coach routes, transfers, timetables) in natural language: GET agent_guide first '
            . '(also at /llms.txt; agent_guide_full = guide + station/line code list for your prompt) — public JSON APIs, no key needed. '
            . 'AI agents and developers: GET the readme URL for full Markdown documentation of this proxy, '
            . 'its custom API under /txapi/<action>/<func> (TimeLink eXecute API), caching rules and settings. Admin actions start with admin_ and need a PAT (Authorization: Bearer). '
            . '用自然語言查路線、班次的 AI agent 先讀 agent_guide；完整說明請讀 readme 網址（Markdown）。',
    ];
}

/** 商品名稱、單位、開發者、頁尾聲明與資料收集提示（config 的 PRODUCT_NAME、ORG_NAME、PRIVACY_NOTICE_HTML、ORG_NAME_HTML、DEVELOPER_NAME、DEVELOPER_EMAIL、SITE_NOTICE_HTML），給面板與後臺頁尾用 */
function siteInfo()
{
    $org = (string) ORG_NAME;
    return [
        'product'     => (string) PRODUCT_NAME,
        'service'     => (string) PRODUCT_SERVICE_NAME,
        'org'         => $org,
        'org_html'    => (string) ORG_NAME_HTML !== '' ? (string) ORG_NAME_HTML : htmlspecialchars($org, ENT_QUOTES, 'UTF-8'),
        'developer'   => (string) DEVELOPER_NAME,
        'email'       => (string) DEVELOPER_EMAIL,
        'notice_html' => (string) SITE_NOTICE_HTML,
        'privacy_html' => str_replace('{days}', (string) (int) TRAFFIC_LOG_RETENTION_DAYS, (string) PRIVACY_NOTICE_HTML),
    ];
}

/** GET /txapi/status */
function actionStatus()
{
    sendJson(200, statusInfo());
}
