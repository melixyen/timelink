---
name: bus-data
description: 公車客運離線資料：TDX 下載（DataVersion 檢查、內容指紋、票價只在指定時抓）、抽取中間檔、建 sqlite/bus.sqlite 與換上前檢查、換回，票價模組與設定檔 bus_fare.json，以及查詢 API public_bus_*（路線、站牌、班表、票價計算規則）。更新公車資料、改票價設定、查建檔失敗、改公車查詢 API、在本機測試時照做。
---

# 公車客運離線資料

開發規格與實測紀錄在 [DEV_SPEC_BUS_INITIAL.md](DEV_SPEC_BUS_INITIAL.md)（第 13 節的實測結果與上線驗證筆記、附錄 A 的範圍）。
下載、mirror 的共用流程在 [data-pipeline](../data-pipeline/SKILL.md)，這裡只寫公車不同的部分。

## 檔案與流程

```
TDX /v2/Bus/{API}/{範圍路徑}
  → download/tdx/v2/Bus/{API}/{範圍路徑}.json        原始檔（每個範圍 Route、StopOfRoute、Schedule、Operator，票價 RouteFare 只在指定時抓）
  → download/tdx.bus.manifest.json                    清單檔：各原始檔的 sha1、內容指紋、大小、DataVersion、抓取時間；各範圍的版本、檢查時間、pending
  → download/tdx.extract/bus/<範圍>.json              中間檔：只含資料庫要的欄位（原始檔 sha1 或該範圍的票價設定變了才重抽）
  → sqlite/bus.sqlite                                 由全部中間檔整份重建（保留 bus_backup、bus_backup_old）
     download/tdx.bus.log.json                        更新紀錄：最近 BUS_LOG_KEEP 筆請求
     sqlite/bus.failed.json                           建檔失敗紀錄（成功後刪除）
```

| 程式（`libs/txapi/bus/`） | 內容 |
| --- | --- |
| `data/bus_rt_rules.json` | 範圍代碼 → TDX 範圍路徑、中文名（`busScopes()`）；動態 API 的參數規則 |
| `data/bus_fare.json` | 票價設定（版控，人維護；見下方「票價」） |
| `busjson.php` | 串流讀大型 JSON（`busJsonEach`，一次解一筆）、內容指紋（`busJsonFingerprint`） |
| `busdownload.php` | 下載清單、DataVersion 檢查、抓檔與內容指紋比對、清單檔、更新紀錄、mirror 附加檔 |
| `busextract.php` | 原始檔 → 中間檔（`busExtractScope`）、要不要重抽（`busExtractNeeded`） |
| `busfare.php` | 票價模組的格式化與還原 |
| `busdb.php` | 資料表結構 `BUS_DB_TABLES`、建檔 `busDbBuild`、檢查、狀態 `busDbStatus`、`busDbEnsure` |

## 下載（`/txapi/admin_download/sync?service=tdx&transport=bus`）

- 各範圍的 DataVersion 超過 `BUS_VERSION_CHECK_SECONDS` 沒查就查一次；版本變了（或原始檔缺少）才把該範圍的 API 列進清單檔的 `pending`，分批抓完
- DataVersion 屬於資料提供者，一個提供者的版本變了，它的範圍一起變；版本常常只換號、內容沒變
- 抓回來先完整解析一遍（壞檔不換上），再比內容指紋（去掉 `UpdateTime`、`VersionID` 的 sha1）：相同就不換檔，只記新的版本與檢查時間
- `force=1`：每個範圍先查版本，再全部重抓（仍比內容指紋）
- 票價：`category=fare` 時才抓，沒有檔的抓、`force=1` 重抓；票價設定是 `config` 的範圍只在 `category=fare&force=1` 時試抓（有資料時記品質旗標，提示改設定）。
  沒有票價檔不擋建檔，查詢時票價回 null
- 一次呼叫開始超過 `BUS_SYNC_MAX_SECONDS` 就不再開始下一項；全部完成（`done`）時自動建資料庫
- 帶 `group`／`category` 只同步一部分時，完成與否以不過濾的完整清單判斷：其他項目還沒同步就回 `partial: true`、不建檔
  （避免同一範圍的路線、站序、班表新舊混在一起）
- 每分鐘的 TDX 呼叫次數（`DOWNLOAD_MAX_PER_MINUTE`）：紀錄檔開不了或鎖不住時不給額度；token 過期的 401 重試也要先拿到額度
- `dry_run=1` 只列出要做的事（讀取權限即可）；`/txapi/admin_download/status?service=tdx&transport=bus` 回各範圍的版本、待抓的 API 與更新紀錄（讀取）

## 抽取規則（`busextract.php`，改規則時 `BUS_EXTRACT_VERSION` +1）

- 共同經營：同一個 SubRouteUID＋Direction 有多筆 StopOfRoute 時，StopUID 序列相同的合併成一個變體（業者記多個），不同的各成一個變體（依業者代碼排序編號），記 `cooperate_seq_diff`
- 站序照原值存，不要求連號（`seq_gap`）；站牌由 StopOfRoute 取得，經緯度乘 10 萬取整數
- 班表照公告存：班次存起站發車分鐘與站間偏移樣式（`trip_offset`，相同的共用）；只有起站時間的班次沒有偏移樣式（`schedule_first_stop_only`），不推算其他站
- 服務日原樣存（星期位元、`NationalHolidays`、`ServiceTag`、`SpecialDays`），範圍內相同的共用一個 `service_id`
- 時間：同一班次後面的站比前一站早超過 12 小時視為跨午夜；其他倒退照原值存並記 `schedule_time_order`。班距的結束早於開始時加 1440。
  時刻要是分 00–59、時 00–47（TDX 跨午夜可能寫 24 時以後，換成 1440 以後的分鐘），不合法的記 `schedule_time_invalid`
  （首末班存 null；班距略過）。查詢輸出的時刻一律 00–23 時，另給 `*Minute` 分鐘數
- KIN：TDX 只給當天班表，當成每天的班表（星期全開、忽略 `SpecialDays`），記 `schedule_single_day`；KHH 沒有班表（`schedule_none`）
- 單筆資料出錯記 `extract_record_error`（哪個 API、第幾筆）後繼續，這筆已寫入的列一起撤掉（不留半筆資料）；整個原始檔讀不了時該範圍抽取失敗，沿用舊的中間檔
- 同一站牌出現在多筆 StopOfRoute：以第一次的為準，之後的只補缺少的欄位（座標、名稱等）

品質旗標都在 `quality` 表（`scope`、`target`、`flag`、`detail`），票價的旗標見下方。

## 建檔、檢查、換回

- 判斷「資料有沒有變」只看清單檔的 sha1 與中間檔的戳記（格式版本、抽取時間、來源 sha1），**不看檔案修改時間**（FTP 上傳通常不保留）
- 清單檔沒有紀錄的原始檔（例如手動放進來的），建檔時補算 sha1 寫進清單檔
- 換上前檢查：範圍都在、每個範圍都有路線、子路線、站序、站牌；必要欄位不空；站序的站牌、子路線的路線、班次的服務日與偏移樣式都對得到；
  各表筆數和現用版的落差不超過 `BUS_BUILD_MAX_DIFF_PERCENT`（`quality` 表不比）。必要欄位是路線名、站名、站序的站牌（`BUS_DB_REQUIRED`）；
  站牌沒有經緯度不擋換上，只在建檔結果的 `notes` 列出筆數
- 站牌搜尋比對 `stop.name_key`（建檔時用 `busNameNorm` 把中、英文名正規化：全形轉半形、臺→台、去空白、小寫），查詢字串用同一個函式；
  改正規化規則時 `BUS_DB_SCHEMA_VERSION` +1 強制重建。關鍵字至少 `APP_BUS_STOP_QUERY_MIN` 個字（Melix 2027-01-02：兩個字），不到回 40020；
  網頁也不送（`client/src/utils/tripEnd.js` 的 `STOP_QUERY_MIN`），寫提示。路線名搜尋不限。現有資料沒有只有一個字的站名
- 檢查沒過、或有範圍抽取失敗：記 `sqlite/bus.failed.json`。之後的狀態和失敗時相同（資料沒再變）就先用現有的資料庫，不在每次查詢重試
- 現有的是舊版結構（`BUS_DB_SCHEMA_VERSION` +1 後還沒重建成功）時不先用：查詢回 50320、初始 API 不列公車；
  stale 是「schema version changed; <來源的狀態>」，原始檔補齊後自動再試。升版部署後建議馬上在後臺「離線資料」頁重建一次確認
- 確定資料真的大改：`/txapi/admin_download_to_sqlite/build?transport=bus&skip_diff=1`
- 換回上一版：`/txapi/admin_download_to_sqlite/rollback?transport=bus`；換回後不自動重建，下一次 `build` 成功才換上新版。
  備份的結構版本和現在的程式不同時回 409、不換回

## 票價（`data/bus_fare.json` → `fare_route` → 模組）

只存全票（TicketType 1、FareClass 1）。三層的關聯與模組表在規格第 8.2 節；程式在 `busfare.php`：

- 設定檔每個範圍一個 `source`：`tdx`（模組由 RouteFare 的 FarePricingType 決定，`expect` 列出預期的值）或 `config`（`default` 與依 RouteUID 列出的 `routes`）
- 每筆 RouteFare 格式化後立刻還原比對，不符記 `fare_roundtrip_mismatch`，**這條子路線的票價不採用**（模組改成 `unverified`，
  查詢回 null 與 `FareStatus: fare_unverified`）；全票價格不是整數時同樣不採用（`fare_price_invalid`），不截斷、不推算。
  對不到站序的起迄存 `fare_raw`（`fare_pair_unmatched`）
- 計費方式和 `expect` 不同記 `fare_pricing_type_changed`；`config` 的範圍 RouteFare 有資料記 `fare_config_has_tdx_data`；設定的路線不在資料裡記 `fare_config_route_missing`；
  `tdx` 範圍沒有票價檔記 `fare_missing`
- 改計費方式：改 `bus_fare.json` 並 commit（中間檔記著每個範圍的設定指紋 `busFareConfigStamp`：`tdx_pricing_type` 與該範圍的設定，改了只重抽那個範圍；`rules` 只影響查詢，改了不重抽）；需要新的算法時在 `BUS_FARE_MODULES` 加模組（格式化與還原函式都要寫，還原要能完整比對）
- 價格只來自官方資料（TDX 或主管機關公告），不推算
- 查詢時的計費規則（`app/busfare.php`，規則原文在 `bus_fare.json` 的 `rules`，改規則時兩邊一起改）：
  - 段次：段數 × 每段（tdx）或設定的 `prices[段數]`（config）。在緩衝區上車比照下一段、在緩衝區下車比照前一段，同一個緩衝區內上下車只收一段；
    上車段＝1＋起點在上車站以前（含）的緩衝區數，下車段＝1＋終點在下車站以前（不含）的緩衝區數，段數＝下車段−上車段＋1（至少 1）。
    config 的分段點當成一個緩衝區，與它相連的緩衝區站名併進去；`points: null` 回 null
  - TDX 段次沒有緩衝區資料：官方說明是「一段票」才算一段，其他回 null（`section_zones_missing`）
  - 緩衝區互相重疊時段數會重複算，回 null（`section_zones_overlap`）
  - 計費站區間：起或迄不是計費站時，上車往前、下車往後找最近的計費站（`Basis.Rule: nearest_fare_stop`），找不到回 null
  - 同一站在站序出現多次（環狀路線）：取距離最短的一組（下車站之前最近的上車點）
  - 上下車限制（-1 只可下車、1 只可上車、0 沒有限制）：**只看國道客運**（`BusRouteType` 13，Melix 2026-12-27），市區公車與一般公路客運每一站都可以上下車。
    資料庫的 `seq.boarding` 與 API 的 `StopBoarding` 照存 TDX 原值，不改、不清；判斷只在 `appBusLimitSql`（`bus.php`），API 另外給判斷後的 `BoardLimit`，網頁只看它。
    TDX 臺北、新北的標記不可信：連起點站都有標「只可下車」的，307 的捷運西門站也是。
    凡是要「從某站上車、到某站下車」的查詢都必須遵守
    （`fare/pair`、`fare/from`、`od/plan`，判斷用 `appBusCanBoard`、`appBusCanAlight`）；不能搭的組合回 40020，不給價格。新增這類 API 時一併加進 `query_check.mjs` 第 10 節
  - 起迄：站序矩陣直接查，對不到再查 `fare_raw`（StopID）；`od_raw` 只看 StopID
  - 共同經營：`fare_matrix.seq_ops` 的起站、迄站業者要和這組起迄所在的變體相符（只有一個變體時不比）
  - 整條路線 `public_bus_fare/from`（路線頁標各站票價，最多一個 request）：上車點用指定的變體與站序（不帶時第一個有上車站的變體、第一次出現），
    後面的站限同一變體，逐站呼叫同一個 `appBusFareCalc`；緩衝區、站序矩陣與展開結果在同一個 request 內只讀一次（`appBusFareMemo`）
  - 路線頁標段次緩衝區 `public_bus_fare/zones`：只算段次模組的緩衝區（`appBusFareSectionZones`，同 `fare/route`），多個業者合併去重，
    只回有資料的子路線（方向）；不展開票價矩陣
  - 班表 `public_bus_route/timetable` 的 `HasStopTimes`：子路線（變體）至少一班有站間時間（`trip_offset` 非空），最上層＝任一子路線有；
    前端從站牌頁進路線頁（`hl`）時，這個方向有旗標且站間時間有那個站序，班表才出現「起站發車｜本站」切換

## 查詢 API（`app/bus.php`、`app/busfare.php`、`app/busod.php`、`app/busruns.php`、`app/busthru.php`）

`/txapi/public_bus_route`、`public_bus_stop`、`public_bus_fare`、`public_bus_od`，說明在網站的 `/txapi/readme`（「公車 `public_bus_` API」一節）。

- 運具開關：`transportOpen('bus')` 讀 `custom/libs/txapi/transports.json`（`{"bus": {"open": true, …}, "history": […]}`），
  只由 `/txapi/admin_transport/enable`、`disable`（後臺「離線資料」頁的按鈕）寫入，不要手改：開放前要過 `busOpenCheck()`
  （資料庫存在、結構版本相同、上次建檔沒失敗、每個範圍都有路線、子路線、站序、站牌；不要求最新）。未開放回 503（50321）；
  後臺身分（登入或 PAT）照常可查，回應改 `Cache-Control: no-store`、不帶 ETag
- 前端啟動讀 `/txapi/public_info/init`（`Cache-Control: no-store`）：只列已開放且資料庫可用（`transportUsable`）的運具；公車不在裡面時前端隱藏公車導航，`/bus` 導回首頁
- 後臺：「離線資料」頁（`#/data?transport=bus`：開放與關閉、同步、重建與換回、各範圍版本、更新紀錄）、「查詢功能」「查詢測試」的公車分頁、
  「資料庫」頁的 `bus.sqlite` 欄位說明（`busDbBrowseDocs()`）；首頁檢查清單的公車項目標「選用」
- `meta.dataUpdatedAt` 讀 `bus.sqlite` 的 `_meta._built_at`（`appTransport('bus')` 由 `appBusGate()` 設定）
- 班表的 `date` 篩選：星期＋SpecialDays（停駛優先排除、加開加入）；例假日（後臺設定，`holiday.php`）看國定假日旗標（TNN），沒有的用星期日；ServiceTag（TXG）不篩，`Notes` 會註明
- 即時 API 網址依 `bus_rt_rules.json` 的 `realtime` 組出（雙北預估到站用 RouteUID）；網址是本站 `/api/basic/v2/Bus/...`
- 驗收：`TDX_BASE=<本站或本機開發伺服器> [TDX_PAT=<後臺 PAT>] node server/agent/skills/bus-data/scripts/query_check.mjs [--live]`
  （規格第 11 節的五個範例＋緩衝區、計費站、上下車限制規則；只用路線名搜尋找代碼，不寫死 UID；`--live` 實際打一次基隆 302 的預估到站）
- 本機回歸：`TDX_BASE=http://127.0.0.1:8098 TDX_PAT=<本機後臺 PAT> php server/agent/skills/bus-data/scripts/local_check.php`
  （要改本機資料才能重現的情境：時刻範圍、票價驗證、緩衝區重疊、環狀路線上車點、上下車限制、過濾同步 partial、舊結構 50320 與自動重建、
  後臺手動重建、換回的結構版本檢查；跑完重建資料庫、放回檔案。只接受本機伺服器）
- 票價與站牌搜尋回歸：`TDX_BASE=http://127.0.0.1:8098 [TDX_PAT=…] [REF_BASE=<參考伺服器>] node server/agent/skills/bus-data/scripts/regress_check.mjs [--only fare|search|zones|stoptimes|quality|od]`
  （`fare/from` 每一站＝逐站 `pair`；站牌搜尋不同 limit 的結果互相一致，limit 上限調大時等於全部補完再排序的舊算法；
  `fare/zones`＝`fare/route` 的緩衝區且站序對得上路線；班表 `HasStopTimes` 和站間時間一致；
  後臺品質摘要 `admin_download_to_sqlite/quality` 的計數和資料庫對得上（要 `TDX_PAT`；和資料庫對帳另外要 `admin_sqlite` 讀取權限，沒有就略過對帳）；起訖查詢的順序、轉乘點、票價與排序；不打 TDX）
- 起訖查詢 `public_bus_od/plan`（`busod.php`，規劃與實測 `/mnt/project-files/bus_od/plan-od-direct-transfer.md`，Melix 2026-12-23 定案）：
  Melix 原話「StationID 一樣就是同一套比對，要合併，這跟縣市無關」。離線資料跨範圍同號只有兩種：17 組範圍對（雙北 2,652、公路客運與各縣市…）
  同號必同地（300 m 內），其他同號必相距 1 km 以上，所以不同範圍同號加 500 m 確認。同一處常有好幾個 StationID（馬路兩側、公路客運與市區公車各自編號），
  起訖展開與轉乘點都另外算「同名 100 m 內」。兩支 SQL（起點之後、終點之前的所有站）＋記憶體比對；篩選（轉乘站離起訖 300 m 內、繞路 2 倍、
  慢於最佳 1.5 倍＋15 分）與卡片合併規則寫在檔頭。估計車程（`appBusOdMinutes`）：市區公車相鄰兩站直線 `APP_BUS_OD_LONG_METERS`（3000）公尺以上的那一段，車程乘以 `APP_BUS_OD_LONG_PERCENT`%
  （Melix 2026-12-29：一半；快速公車從站間距離就看得出來，不用靠路線名稱。有逐站時刻的市區公車在這種長段是原本估計的 0.42～0.52 倍，臺北、新北沒有逐站時刻，用走同一段路的客運對照是 0.33～0.57 倍，只對得到少數路段；公路客運接近 1，不改）。國道客運（`BusRouteType` 13，一般公路客運是 12）上下車站的生活圈不同而且不相鄰時
  乘以 `APP_BUS_OD_FREEWAY_PERCENT`%（Melix 2026-12-27：0.6 倍）。2026-12 的離線資料裡，有逐站時刻的國道客運跨這麼遠時，班表時間是原本估計的 0.63 倍（中位數）。
  國道客運班次有逐站時刻的直接照班表（`appBusRunTimes`，Melix 2026-12-29）：相鄰兩站取各班次的中位數，班表沒寫的中間站照距離分配；
  起訖查詢、旅程、路網檔（`tripnet.php` 的 `sec`、`lag`）用同一份，改了整理規則要把 `APP_NET_VERSION` +1。票價每段用 `appBusFareLegCalc`（和 `fare/pair` 同一個函式）。
  回歸：`regress_check.mjs --only od`
- 班次推算（`busruns.php`，旅程與 `app_trip/plan` 用；Melix 2026-12-29 定案）：離線資料多半只有起站的發車時刻或班距，某一站幾點有車都是推估的，畫面標「約」
  - 固定班表：起站的發車時刻＋開到這一站的車程（班次有站間時間的照它，沒有的照距離估）
  - 班距：從第一班起，每隔平均班距（最短與最長的平均）一班；前後時段相連時接著排，時段的結尾當成末班車
  - 只有對向有資料：對向開到底站再加 `APP_BUS_RUN_TURN_MINUTES`（3）分鐘，就是這個方向從起站發車的時刻，不檢查兩個方向的頭尾是不是同一站（例：循環線 611 只有方向 0 有班次）
  - 兩個方向都沒有（多半是高雄市）：只有首末班的看那段時間，連首末班都沒有的當成隨時有車，都多算 `APP_PLAN_BUS_WAIT`（10）分鐘等車
- 到底站接著開回程（`busthru.php`；Melix 2026-12-29 定案）：TDX 把一條路線拆成去程、回程，但大多數公車只有一端有調度站，在另一端是載著客人接著開的（例：823 從新昌市民活動中心，經過汐止到捷運南港展覽館站）。
  同一條子路線的兩個方向接起來看，去程上車、回程下車，算直達：
  - 上車站到下車站之間，去程的一站和回程的一站同名、或相距 100 公尺內，代表可以走到對面搭另一個方向，再過去就不接（各方向自己的最後一站不算，那裡本來就是折返點）
  - 去程最後一站離回程第一站超過 `APP_BUS_THRU_METERS`（500）公尺的不接：多半是去回程走不同路線的通勤專車。國道客運不接
  - 時刻：從去程起站的班次往後推，經過底站加 `APP_BUS_RUN_TURN_MINUTES`（3）分鐘，不看回程自己的班表（823 兩個方向的班表一樣，都是從舊莊發車的時刻）
  - 票價：官方資料只有單一方向的，兩個方向整條都是同一個票價才算得出來，其他當成沒有資料
  - 回應的乘車段多 `Through`（`Direction`＝接著開的方向、`Minutes`＝折返的時間），`To.StopSequence` 是那個方向的站序；前端的站牌列表（`utils/busLeg.js`）把兩個方向接在一起
  - 公車起訖頁的一次轉乘不找這種走法，只有直達；旅程兩種都找
- 旅程只查公車時（`busod.php` 的 `appBusOdWide`）：先找指定的站牌，沒有路線或查的時間沒有車，才放寬到兩端 `APP_BUS_OD_WIDEN_METERS`（300）公尺內的站牌互相找，走過去的時間算進整趟；還是沒有就停。公車客運的「起訖」頁不放寬
- 鐵路和公車混搭（`tripnet.php`）用的公車路網檔 `app_bus_net.bin` 從 `bus.sqlite` 整理（約 3 秒），三種時候會建（Melix 2026-12-29）：後臺更新資料後接著建（同步完成、手動重建、換回上一版，回應的 `bus_net`；本機鏡像 `--build` 也會）；
  查詢時還沒有檔案、或和現在的資料庫對不上，當場建；檔案在、但要查的公車不在裡面（資料可能被手動換過），全部重算再查一次。同時有好幾個人遇到時只有一個人建，其他人等它好了直接用（流程見 [data-pipeline](../data-pipeline/SKILL.md)「查詢途中的重建」）；規則在 [rail-transfer](../rail-transfer/SKILL.md)「旅程：鐵路和公車一起找」
- 資料品質摘要（唯讀）：後臺「離線資料」頁公車分頁，或 `/txapi/admin_download_to_sqlite/quality?transport=bus`（`busquality.php`）。
  只給人看，資料一律來自 TDX 自動更新，不在這裡手動修正
- 前端公車測試：`cd client && npm test`（Node 內建 `node:test`，不裝套件；`client/tests/bus/`：班表、本站時刻、緩衝區、動態、站牌頁地圖分組、收藏、選上車站）
- 本機開發伺服器：`php -S 127.0.0.1:8098 -t server server/index.php`；公車未開放時帶本機後臺 PAT

## mirror 與 FTP 上傳

- `pipeline.php mirror --transport=bus [--build]`：原始檔、中間檔、清單檔（最後）一起帶；本機程式的中間檔格式版本不同時由原始檔重抽，不打 TDX
- 本機建好後 FTP 上傳到主機：順序與不要傳的檔見規格第 10.3 節（原始檔 → 中間檔 → 清單檔最後；資料庫可省略）

## 在本機測試下載流程

本機沒有 TDX 金鑰。命令列（`php_sapi_name()` 是 cli）設了 `TDX_BASE` 時，`downloadFetch` 改經由該站的 `/api/`（Proxy）取得、不帶金鑰、帶 `Origin` 標頭
（`downloadUpstream()`；網站上一律直接打 TDX）。抽測時每分鐘最多 3 次、每次間隔 20 秒以上。

```
export TDX_BASE=https://<本站>
php -r '$_SERVER["REQUEST_URI"]="/"; foreach (["config.php","http.php","sqlite.php","tdx.php","proxy.php","ratelimit.php","railcache.php","txapi/txapi.php"] as $f) require "server/libs/$f";
        $_GET = ["transport" => "bus", "limit" => "1"]; downloadSync("tdx", ["bus"]);'
```

- 不連網就能測的：`downloadSyncTodo`（待辦）、`busExtractScope`（抽取）、`busDbBuild`（建檔）；原始檔可以先用 mirror 取得
- 規格第 13 節的驗證腳本 `scripts/verify.mjs`（Node.js）抓的原始回應只放在工作區的暫存目錄，不進 repo

## 實測（本機，2026-12-19 的資料）

- 全部範圍抽取約 30 秒，最大的是 TAO（票價檔約 159 MB，串流處理約 10 秒）；單一範圍峰值記憶體約 150 MB（THB）
- 由中間檔建資料庫約 4 秒，`bus.sqlite` 約 69 MB；狀態檢查一次約 3 毫秒
- 主機上的下載時間（大檔能不能在 `DOWNLOAD_FETCH_TIMEOUT` 內抓完）待上線驗證（規格第 13 節的上線驗證筆記）
