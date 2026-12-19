# 公車客運離線資料：初始開發規格（DEV_SPEC_BUS_INITIAL）

> 公車客運離線資料服務的第一份開發規格（initial project spec）。之後的公車計畫用 `DEV_SPEC_BUS_` 開頭另開新檔。
>
> 來源：Melix 的〈公車客運離線資料服務：工作流程與待釐清問題〉（2026-12-19），以及同日與 Melix 逐項討論後定案的設計。
> 規格寫的是**定案的設計與要做的事**；標「驗證後決定」的項目，要等階段二的實測結果寫回本文件才定案。
>
> 這是公開 repo：本文件不寫站址、主機商、主機特性、PAT 與任何金鑰。站上的實際值放環境變數（`TDX_BASE`、`TDX_PAT`）、
> `custom/libs/config.json` 或主機的 `custom/agent/`。

## 0. 目標與範圍

**要做**

1. 鐵路的離線資料流程重構成「依運具（transport）分開」的架構，鐵路先改好、測好（階段一）。
2. 公車客運（22 縣市＋公路客運，共 23 個範圍）的離線資料：驗證、下載、抽取、建檔、檢查、換上與換回。
3. 公車的查詢 API（給前端讀離線資料用）。
4. 後臺：離線資料管理頁、查詢頁可切換運具、運具開放與關閉。
5. 初始 API `public_info/init` 與前端的啟動流程、路由開關（前端只做開關機制，不做公車頁面）。

**不做**

- 公車的前端頁面、`llms.txt`（`agentguide.php`）的公車內容、即時到站服務。
- 任何自動更新排程。只提供可以呼叫的 API，誰、何時呼叫由外部決定（本站目前沒有排程，都是想到或收到資料更新通知時才更新）。

**原則**

- 站上程式（含 agent 腳本）都用 PHP。
- 設定值放設定檔、沒有程式內的備用值；架構性的對照（例如 transport 對照表）用 PHP 常數，不給人調。
- 文件不寫死數量與設定值，`docs.php` 的說明讀設定插入。
- 票價只用官方資料（TDX RouteFare 與主管機關公告的計費規則），不自己推公式。
- 每個運具一個自己的離線資料庫。
- 之後還會有新的運具：所有依運具分開的東西都從 transport 對照表產生，新增運具＝對照表加一列＋寫它自己的下載清單、更新判斷、抽取與建檔程式。

## 1. 名詞

| 名詞 | 意思 |
|---|---|
| 資料來源（`service`） | 資料從哪裡來。鐵路和公車都是 TDX，都是 `service=tdx` |
| 運具（`transport`） | 交通工具的種類，對到 TDX 路徑的 `/v2/Rail/`、`/v2/Bus/`。值是 `rail`、`bus`，或 `all`（全部） |
| 範圍 | 公車的 23 個範圍（22 縣市＋公路客運），以前三碼表示（TPE、NWT…THB），對照見附錄 A |
| 原始檔 | 從 TDX 抓回來、原樣存的 JSON |
| 中間檔 | 從原始檔只抽出需要的欄位、格式化後的 JSON（每個範圍一份） |
| 清單檔（manifest） | 記錄各原始檔、中間檔的 sha1、DataVersion、抓取時間與中間檔格式版本 |
| 離線資料庫 | `sqlite/<名稱>.sqlite`，每個運具一個 |
| 資料根目錄 | `env_path.php` 決定的目錄（預設網站根目錄），`custom/`、`download/`、`sqlite/` 都在它底下 |

## 2. 定案的設計決策（2026-12-19）

| # | 決策 |
|---|---|
| D1 | `service` 是資料來源，鐵路和公車都是 `tdx`。新增參數 **`transport`** 區分運具 |
| D2 | 所有依運具分開的後臺與下載功能都**必須帶 `transport`**（`rail`／`bus`／`all`），沒帶回 400。`all`＝全部運具 |
| D3 | 後臺 API 共用（同一個 action，用 `transport` 分）；給前端讀資料的查詢 API 依運具分開 |
| D4 | 鐵路既有的查詢 action（`public_station`、`app_trip`…）不改名；**之後新加的運具**才在名稱中間加運具名（`public_bus_*`） |
| D5 | 每個運具一個離線資料庫；鐵路的 `finder.sqlite` 改名 `rail.sqlite` |
| D6 | 運具對照表用 PHP 常數（架構設定，不放 config） |
| D7 | 下載的額度、token、打法、存放路徑規則比照鐵路，**共用同一個每分鐘計數**（同一把 TDX 金鑰） |
| D8 | 原始檔、中間檔、清單檔都能 mirror：線上初始化過一次後，本機可以用線上的資料重建出一模一樣的資料庫，不必自己打 TDX |
| D9 | 資料可以跨環境搬：本機建好的資料可以直接 FTP 上傳到主機。資料不得含絕對路徑、主機資訊、加密或與環境綁定的編碼 |
| D10 | 不新增目錄參數：資料位置唯一的設定是 `env_path.php`（資料根目錄）。要安全管控就把整個資料根目錄移到 web root 以外 |
| D11 | 公開給前端用的 API 比照鐵路（公開、共用 IP 次數限制）；後臺與寫入一律要後臺身分（PAT） |
| D12 | 資料庫換上新版時保留上兩份：刪最舊的、上一份改名加 `_backup_old`、現用的改名加 `_backup` |
| D13 | 動態 API 參數規則進版控（資料檔），TDX 改版時改程式設定 |
| D14 | 公車是選用的運具；運具可以在後臺開放或關閉，開放前要檢查離線資料已完整；前端照初始 API 的 `transports` 顯示或隱藏功能 |
| D15 | 鐵路是核心運具（`core`），不能關閉 |
| D16 | 驗證（Q1–Q18）走 TDX Proxy 的 `/api/`，不另做試打 TDX 的 API |
| D17 | agent 腳本能共用就共用：擴充 `data-pipeline/scripts/pipeline.php`，不另開公車腳本 |
| D18 | mirror 次數上限 `QUERY_MIRROR_IP_TIMES` 的預設值改為 400 |
| D19 | 時刻表照路線公告的方式存（例如平日、假日兩種），查詢時再把星期或日期轉成對應的表；不套用鐵路的星期分類 |
| D20 | 票價依路線的計費方式分模組：分段計費只存各站牌所屬的段次；里程（起迄）計費才存點對點或矩陣 |

## 3. 開發階段

| 階段 | 內容 | 完成條件 |
|---|---|---|
| 一 | 鐵路重構（第 4 節） | 鐵路功能全部正常、回歸測試通過、部署到主機確認 |
| 二 | 公車驗證（第 13 節） | Q1–Q18 的結果寫回本文件，「驗證後決定」的項目定案 |
| 三 | 公車下載、抽取、建檔、檢查、換上（第 6–10 節） | 第 6–10 節的驗收項目通過 |
| 四 | 公車查詢 API（第 11 節） | 驗收的查詢範例都答得出來 |
| 五 | 後臺、運具開關、初始 API、前端啟動流程（第 12 節） | 第 12 節的驗收項目通過 |

前一階段完成才開始下一階段。每一階段的 commit 與 push 照 Melix 的指示。

## 4. 階段一：鐵路重構

### 4.1 運具對照表

新檔 `server/libs/txapi/transport.php`（PHP 常數）：

```php
const TRANSPORTS = [
    'rail' => ['db' => 'rail', 'tdx_paths' => ['/v2/Rail/', '/v3/Rail/'], 'title' => '軌道',     'core' => true],
    'bus'  => ['db' => 'bus',  'tdx_paths' => ['/v2/Bus/'],               'title' => '公車客運', 'core' => false],
];
```

- 這一階段 `bus` 已經列在表裡，但它的下載清單是空的，相關功能回「尚未提供」，直到階段三。
- `transport` 參數的驗證、錯誤訊息、`docs.php` 列出的可用值都從這張表產生，不寫死。
- `FINDERDB_NAME` 改成取 `TRANSPORTS['rail']['db']`，舊常數名保留，引用處不用改。

各運具的路徑都由表推出（一律用 `appEnvPath()` 組，程式裡不寫死目錄）：

| 項目 | 路徑（資料根目錄底下） |
|---|---|
| 原始檔 | `download/tdx/<TDX 路徑>.json`；屬於哪個運具看 `tdx_paths` |
| 中間檔 | `download/tdx.extract/<transport>/` |
| 清單檔 | `download/tdx.<transport>.manifest.json` |
| 同步進行中標記 | `download/tdx.<transport>.syncing` |
| 更新紀錄 | `download/tdx.<transport>.log.json`（不 mirror） |
| 離線資料庫 | `sqlite/<db>.sqlite` |
| 資料庫備份 | `sqlite/<db>_backup.sqlite`、`sqlite/<db>_backup_old.sqlite` |
| 分頁、建檔暫存 | `download/tdx_proxy_files/` 底下（暫存區，丟了會重來） |
| 運具開關狀態 | `custom/libs/txapi/transports.json` |

### 4.2 要改的地方

| 項目 | 改法 |
|---|---|
| `transport` 參數 | 第 5 節列的每個功能都必須帶；沒帶回 400 |
| 資料庫改名 | `finder.sqlite` → `rail.sqlite`。一次性遷移：找不到 `rail.sqlite` 但有 `finder.sqlite` 時自動改名（內容與 `_built_at` 不變，鐵路快取不會失效）；確認主機換過後拿掉這段遷移程式 |
| 清理（prune） | 只掃該運具 `tdx_paths` 的子目錄（現在會掃整個 `download/tdx/`，公車檔會被當成清單外的檔案刪掉） |
| 同步標記 | `download/tdx.syncing` → `download/tdx.<transport>.syncing`。鐵路轉乘群組「同步中不自動重建」只看 `rail` 的標記；`pipeline.php mirror` 一起改 |
| mirror 上限 | `QUERY_MIRROR_IP_TIMES` 預設 200 → 400 |
| 資料庫備份 | 換上新版時保留上兩份（D12），共用機制（`SqliteDao::rebuild` 的 `backup` 選項、`SqliteDao::rollback`），所有運具都適用；新增 `rollback`（第 9 節） |
| 運具的資料庫函式 | `transport.php` 的 `TRANSPORT_DB_FUNCS` 登記各運具的 `status`、`ensure`、`build` 函式；沒登記的運具回 501「尚未提供」，登記後相關 API 就開放 |
| 監控資料 | `/txapi/monitor` 的 `download` 改成依運具分開（`download.rail`…）；`/panel/#/download` 暫時只顯示 `rail`，運具分頁在階段五 |
| `pipeline.php` | 加 `--transport=rail|bus|all`（必帶）；`--build` 照 transport 建對應的資料庫 |
| 提示文字 | `admin/settings.php` 初始化清單、`finder.php`、`finderdb.php` 錯誤提示裡的網址加上 `transport=rail` |

### 4.3 要更新的文件

`AGENTS.md`、README（含「資料目錄的位置」補「整個資料根目錄放到 web root 以外」的例子）、`docs.php`（下載與後臺段落）、
`data-pipeline/SKILL.md`、`rail-travel-time/SKILL.md`、`metro-travel-time/SKILL.md`、`rail-transfer/SKILL.md`、`server/agent/README.md`
（skills 表、網站目錄表），以及所有寫到 `finder.sqlite`、`service=tdx` 呼叫方式的地方。文件要寫明：升級後 `transport` 必帶，`all` 是全部。

### 4.4 驗收

- 路由回歸測試 `php server/agent/skills/rail-transfer/scripts/route_regression.php` 全數通過。
- `sync`、`refresh`、`prune`、`mirror`、`build`、`rollback`、`download/list|download` 帶 `transport=rail` 結果與重構前相同；不帶回 400。
- 本機放一個假的 `download/tdx/v2/Bus/x.json`，`prune?transport=rail` 不會列到它。
- 主機部署後 `finder.sqlite` 自動改名為 `rail.sqlite`，查詢正常，`dataUpdatedAt` 不變。
- `pipeline.php mirror --transport=rail --build` 在新環境能重建出可查詢的本機資料。
- 改了 `docs.php` 以外的查詢說明才需要跑自然語言查詢測試；這一階段不改 `agentguide.php`。

## 5. 後臺下載 API（共用，帶 `transport`）

都在 `/txapi/admin_download` 與 `/txapi/admin_download_to_sqlite`，要後臺身分（後臺登入或 PAT）。

| 功能 | 路徑與參數 | 權限 | 說明 |
|---|---|---|---|
| 同步 | `admin_download/sync?service=tdx&transport=…` | `admin_download` 寫 | 抓需要更新的資料。`group`（鐵路：業者／系統；公車：範圍代碼，可多個）、`category`（資料類別）、`force=1`（不看版本全部重抓）、`limit`（這次最多打幾次）、`dry_run=1`（公車：只打 DataVersion 回報哪些範圍有變，不下載）。額度用完回 `remaining`、`next_in`，重複呼叫續跑；全部完成且資料有變時自動重建該運具的資料庫 |
| 單檔重抓 | `admin_download/refresh?service=tdx&transport=…&path=…` | 寫 | `path` 要屬於該運具的 `tdx_paths`，不一致回 400 |
| 清理 | `admin_download/prune?service=tdx&transport=…` | 讀（預覽）／寫（`confirm=1`） | 只處理該運具的子目錄 |
| 鏡像 | `admin_download/mirror?service=tdx&transport=…` | 讀 | 清單（大小、mtime、sha1）；帶 `path` 回傳該檔。公車的清單包含原始檔、中間檔與清單檔 |
| 狀態 | `admin_download_to_sqlite/status?transport=…` | `admin_download_to_sqlite` 讀 | 資料庫狀態、版本、備份 |
| 建資料庫 | `admin_download_to_sqlite/build?transport=…` | 寫 | 抽取（公車）、建檔、檢查、換上 |
| 換回 | `admin_download_to_sqlite/rollback?transport=…` | 寫 | 換回 `_backup` |
| 公開清單與下載 | `/txapi/download/list|download?service=tdx&transport=…` | 公開 | 比照鐵路（只讀主機上的檔案、不轉打 TDX，共用 IP 次數限制） |

公車的 `category` 沿用鐵路的詞：

| 公車 TDX API | `category` | 對應鐵路的 |
|---|---|---|
| Route | `line` | Line |
| StopOfRoute | `route` | StationOfRoute |
| Schedule | `timetable` | 時刻表 |
| RouteFare | `fare` | 票價 |
| Operator | `operator` | — |
| DataVersion | `version` | — |

權限路由（`ADMIN_ROUTES`）不依運具分：`admin_download`、`admin_download_to_sqlite` 的說明文字改成「各運具離線資料庫」。

## 6. 公車下載

- **打法比照鐵路**：主機用 `getAccessToken()` 換 token 後直接打 TDX（不經 Proxy 快取），每次請求先取 `downloadCallBudget(true)`，
  並看 `downloadRateRemaining()` 與 `DOWNLOAD_RATE_RESERVE`；和鐵路共用同一個每分鐘計數記錄檔。
- **網址**：`/api/basic/v2/Bus/{API}/{範圍路徑}?$format=JSON`（範圍路徑見附錄 A）。
- **更新判斷**：不帶 `force` 時，先打各範圍的 DataVersion，和清單檔記錄的版本比，只抓版本有變的範圍（DataVersion 分得出是哪個 API 變了，就只抓那個 API；驗證後決定）。
  `force=1` 不看版本全部重抓。票價（`category=fare`）只在指定時才抓。
- **分頁**：要不要分頁、每頁筆數由驗證（Q1–Q3）決定，做成設定。分頁先存暫存區，全部抓完才逐頁串流合併成一個 `<TDX 路徑>.json` 換上
  （一個 TDX 路徑一個檔；不整包讀進記憶體）。分頁時加 `$orderby`，合併後用主鍵去重並檢查總筆數（Q2）。可跨多次呼叫續抓。
- **存檔**：curl 串流寫暫存檔，`downloadLooksLikeJson` 檢查後改名，同鐵路。
- **清單檔**：每個檔抓完就更新清單檔（sha1、大小、DataVersion、抓取時間）。

驗收：首次建檔在主機上分次跑完；只改一個範圍的版本時只重抓那個範圍；請求紀錄（網址、狀態、大小、耗時、額度標頭）寫進更新紀錄。

## 7. 抽取與中間檔

- 每個範圍一份 `download/tdx.extract/bus/<範圍>.json`，只含第 8 節資料庫需要的欄位，格式化後存。
- 原始檔沒變（清單檔的 sha1 相同）的範圍不重抽。
- 中間檔格式版本是 PHP 常數（例如 `BUS_EXTRACT_VERSION`），寫進清單檔。本機程式的格式版本和清單檔不同時，不用同步來的中間檔，改由原始檔重新抽取。
- 抽取時記錄哪個檔、哪一筆出錯，寫進更新紀錄與品質旗標。

## 8. 公車離線資料庫 `sqlite/bus.sqlite`

只放公車的離線查詢資料（基礎資料與票價放同一個檔），和鐵路的 `rail.sqlite` 分開。每次由所有範圍的中間檔整份重建（`SqliteDao::rebuild`）。

### 8.1 資料表（草案，欄位名等驗證時的實際回應確定）

以 TDX 的 UID 當鍵。

| 表 | 內容 | 來源 |
|---|---|---|
| `meta` | 資料版本、建檔時間、各範圍 DataVersion、中間檔格式版本 | 清單檔 |
| `scope` | 範圍代碼、TDX 路徑、中文名 | 附錄 A 的資料檔 |
| `operator` | 業者代碼、中英文名、電話 | Operator |
| `route` | RouteUID、範圍、中英文名、起迄站名、票價說明、緩衝區說明、計費模組 | Route |
| `subroute` | SubRouteUID、Direction、RouteUID、業者、中英文名 | Route、StopOfRoute |
| `seq` | SubRouteUID、Direction、序號、StopUID、上下車限制 | StopOfRoute |
| `stop` | StopUID、StationID、中英文名、經緯度（乘 10 萬取整數） | StopOfRoute |
| `stop_route` | StopUID → SubRouteUID、Direction、序號 | 由 `seq` 算出 |
| `service` | 路線公告的服務類型原樣（例如平日、假日、特定日期），以及轉換規則所需的欄位 | Schedule（驗證後決定，Q13） |
| `trip` | SubRouteUID、Direction、服務類型、起站發車時間、站間偏移樣式 | Schedule |
| `offset` | 站間偏移樣式 | Schedule |
| `freq` | SubRouteUID、Direction、服務類型、開始、結束、最短與最長間隔 | Schedule |
| `quality` | 範圍、對象、旗標（無班表、時間格式錯、站序不連號等） | 建檔時產生 |

時刻表照路線公告的方式存（D19）。查詢時依路線的服務類型，把星期或日期轉成對應的表；公告裡沒有的日期規則不自己推算。

### 8.2 票價模組（D20）

每條路線依 RouteFare 的計費方式（FarePricingType）對到一個模組，查詢時依模組計算：

| 模組 | 計費方式 | 存法 |
|---|---|---|
| 段次 | FarePricingType 0 | 各站牌所屬的段次（分段點、緩衝區）＋各票種每段價格 |
| 起迄 | FarePricingType 1 | 點對點，或相同價格連續的迄站合併成區段的矩陣 |
| 計費站區間 | FarePricingType 2 | 計費站與區間價格 |
| 註記 | 價格 -1、0 | -1 顯示「不提供售票」，0 照原值 |

- 主管機關公告的計費規則（例如臺北市跨越分段點或緩衝區加收一段）屬官方規則，可以套用；規則依主管機關寫進版控的資料檔，不寫在程式裡。
- 沒有票價資料的範圍回「無票價資料」，不推算。
- 存哪些票種與身分：驗證後決定（Q12）。

## 9. 建檔、檢查、換上與換回

| 步 | 做什麼 | 失敗時 |
|---|---|---|
| 1 抽取 | 原始檔有變的範圍重抽中間檔 | 記錄出錯的檔與筆 |
| 2 建檔 | 由所有中間檔寫暫存資料庫 | 暫存檔丟掉，現用的不動 |
| 3 檢查 | 23 個範圍都在；各表筆數和現用版比，落差不超過 `BUS_BUILD_MAX_DIFF_PERCENT`（預設 20）；必要欄位不空；跑驗收查詢範例 | 不換上，記錄原因 |
| 4 換上 | 刪 `bus_backup_old.sqlite` → `bus_backup.sqlite` 改名為 `bus_backup_old.sqlite` → 現用的改名為 `bus_backup.sqlite` → 新版換上（D12） | — |
| 5 記錄 | 各範圍版本、請求次數、耗時、各表筆數差異寫進更新紀錄 | — |

`rollback` 把 `_backup` 換回現用，現用的改成 `_backup`。換上與換回都用 rename，查詢中的連線照常完成。
換上前另存現用的那一份用硬連結（不行才複製），現用的檔案一直都在，查詢不會碰到沒有檔案的空窗。
換回後寫入 `sqlite/<db>.pinned.json`（換回時間、前後兩版的 `_built_at`），有這個檔時來源檔有變也不自動重建（結構版本改了、缺表時仍會重建），
直到下一次 `build` 成功才刪除；`status` 的 `pinned` 顯示這個紀錄。`rollback` 一次只能指定一個運具，不接受 `all`。
鐵路的轉乘群組、連結與里程不跟著換回（另有 `admin_transfer` 的歷史版本）。

驗收：重建期間查詢讀到的是舊版完整資料；故意給壞檔時保留舊版；`rollback` 後查得到上一版資料。

## 10. mirror 與 FTP 上傳（可攜）

### 10.1 可攜的規則（D9）

- 只用 JSON 與 SQLite；不存絕對路徑、主機名稱，不加密，不用 PHP serialize；時間一律 ISO 8601 帶時區。
- 資料庫建好是單一檔，不留 `-wal`、`-shm`。
- **公車判斷「資料有沒有變」只看清單檔（sha1、DataVersion），不看檔案修改時間**（FTP 上傳通常不保留修改時間）。
  鐵路目前用修改時間判斷，上傳後主機會自動重建一次（只花運算、不耗 TDX 額度），這次不改。

### 10.2 mirror（本機同步線上）

原則同鐵路：`pipeline.php mirror --transport=bus [--build]`，下載原始檔、中間檔、清單檔，本機再建資料庫。
中間檔格式版本和本機程式不同時，本機由原始檔重新抽取（第 7 節），不打 TDX。

### 10.3 本機建好後用 FTP 上傳到主機

以資料根目錄為起點：

| 順序 | 路徑 | 內容 | 必傳 |
|---|---|---|---|
| 1 | `download/tdx/v2/Bus/`（整個目錄） | 原始檔 | 是 |
| 2 | `download/tdx.extract/bus/`（整個目錄） | 中間檔 | 是 |
| 3 | `download/tdx.bus.manifest.json` | 清單檔 | 是，**1、2 傳完才傳** |
| 4 | `sqlite/bus.sqlite` | 資料庫 | 可省略（主機會由中間檔自己建） |

- SQLite 用二進位模式傳；大檔先用暫存檔名上傳，完成後改成正式檔名；資料庫最後換上。
- 不要傳：`*.lock`、`download/tdx.bus.syncing`、`download/tdx.bus.log.json`、`*.build-*`、`download/tdx_proxy_files/`。
- 傳完呼叫 `admin_download_to_sqlite/status?transport=bus`，確認主機看到的版本和本機相同。

## 11. 公車查詢 API（階段四）

給前端讀公車離線資料用，比照鐵路的 `public_*`：公開、可快取、共用 IP 次數限制，只讀 `bus.sqlite`、不轉打 TDX。
運具未開放時回新的錯誤代碼（加在 `errors.php`，表示該運具的服務未開放）。

| action | func（草案，驗證後定案） |
|---|---|
| `public_bus_route` | 路線清單與搜尋、單一路線（子路線、站序）、班表或班距 |
| `public_bus_stop` | 單一站牌、站牌經過哪些路線 |
| `public_bus_fare` | 同一子路線兩站間的票價（依計費模組）與計費方式說明 |

驗收查詢範例（只用資料庫的欄位就答得出來）：臺北 307 往板橋的站序、某站牌經過哪些路線、公路客運某路線平日首班、
新北藍38 兩站間全票、基隆 302 預估到站要打的網址（用第 14 節的規則組出）。

文件：寫進 `/txapi/readme`（`docs.php`），做法比照鐵路；不寫進 `llms.txt`。

## 12. 後臺、運具開關、初始 API 與前端（階段五）

### 12.1 後臺 `/admin_panel/`

| 項目 | 做法 |
|---|---|
| **離線資料管理**（新頁） | 依 transport 分頁（從對照表產生），各分頁打自己運具的 API：狀態（資料庫、版本、兩份備份、各檔案；公車另列各範圍 DataVersion 與上次檢查時間）、先檢查（`dry_run`）、指定範圍與類別同步（自動接著呼叫，顯示進度與 `next_in`）、建資料庫、換回、更新紀錄、運具開放與關閉。讀取要 `admin_download` 讀權限，操作要對應的寫權限 |
| 查詢功能、查詢測試 | 加 transport 切換。公車選 `public_bus_*` 的 func，參數自由輸入（公車的路線、站牌選單留到下一個公車計畫） |
| 資料庫瀏覽 | 共用；補 `bus.sqlite` 的欄位關聯說明（比照 `finderDbBrowseDocs()`） |
| 設定管理 | 共用；`BUS_` 開頭的設定自動出現 |
| 首頁初始化檢查清單 | 「下載離線資料」「查詢資料庫」按運具各列一項（從對照表產生）；非核心運具標「選用」，沒做不算初始化未完成 |
| 權限 | 新增 `admin_transport`（讀：開放狀態；寫：開放、關閉） |

### 12.2 公開監控面板 `/panel/`

「下載狀態」頁加運具分頁，清單由對照表產生；公車顯示各範圍的檔案、版本與資料庫狀態。

### 12.3 運具開放與關閉

- API：`/txapi/admin_transport/status`、`enable?transport=…`、`disable?transport=…`（`admin_transport` 權限）。
- 開放前檢查：資料庫存在、建檔檢查通過、各範圍都有資料；沒通過就不開，回原因。
- 核心運具（`core: true`，目前是鐵路）不能關閉。
- 狀態存 `custom/libs/txapi/transports.json`；不開放給設定管理頁直接改（一定要經過開放前的檢查）。
- 關閉時，該運具的公開查詢 API 回「服務未開放」；後臺功能照常可用（可以先建好資料再開放）。

### 12.4 初始 API `public_info/init`

- 回傳 `{ transports: [...] }`：只列**已開放且資料庫可用**的運具。之後啟動要用的其他資料也放這裡。
- 公開、可快取；開關一變 ETag 跟著變。

### 12.5 前端（`client/`，只做開關機制）

- `index.html` 先顯示 loading mask。`main.js` 加一個 async 啟動函式：呼叫 `public_info/init`、存進 store 後才掛載 Vue 並解開 mask。
- 等待上限（例如 5 秒）；超時或失敗時只顯示核心運具（鐵路）並解開 mask，背景重試一次，成功就補上其他運具。
- 路由加 `meta.transport`（現有 `/bus` 標 `bus`）。不在 `transports` 裡的運具：路由不顯示、路由守衛擋下並導回首頁。
- 導航列（桌機、手機、底部列）與所有能跳轉的連結，都經同一個函式（例如 `hasTransport('bus')`）判斷是否顯示。
- 注意：這一步上線後，在公車開放之前，現有的「公車」施工中頁與導航項目會被隱藏。

### 12.6 驗收

- 關閉 bus：`init` 不含 bus；前端看不到公車導航與連結，直接輸入 `/bus` 被導回首頁；`public_bus_*` 回「服務未開放」。
- 資料不完整時 `enable?transport=bus` 被拒並說明原因；完整時開放成功，前端重新進站後看得到公車。
- `disable?transport=rail` 被拒。
- `init` 失敗或超時時，前端仍能進入鐵路功能。

## 13. 階段二：驗證

### 13.1 做法（D16）

- 走 TDX Proxy 的 `/api/basic/v2/Bus/…`（站址由 Melix 給，放環境變數 `TDX_BASE`），每分鐘最多 3 次、請求開始至少相隔 20 秒。
- Proxy 會快取 Route、Stop、StopOfRoute、Operator、RouteFare（以及一天的 Schedule）；回應標頭 `X-Proxy-Cache: HIT` 表示沒打 TDX，耗時不算。
  要避開快取就加一個不影響內容的查詢參數。DataVersion 沒有快取規則。
- Proxy 不轉送 `If-Modified-Since` 給有快取規則的 API，所以條件請求（Q6）透過 Proxy 測不到；改在階段三正式 `sync` 跑起來後看更新紀錄確認。
- 驗證用的腳本用 Node.js（開發中的驗證，不用套件），放 `server/agent/skills/bus-data/scripts/`；原始回應不進 repo。
- 結果寫回本文件（附實測日期），把「驗證後決定」的項目定案。

### 13.2 問題清單

| # | 問題 | 驗證方法 | 驗證前的做法 |
|---|---|---|---|
| Q1 | 不帶 `$top` 會不會一次回完整資料 | TPE Route 不帶 `$top` 與帶 `$select=RouteUID&$top=1000000` 比筆數；最大的 3 個 Schedule 也比 | 程式支援分頁 |
| Q2 | 不帶 `$orderby` 分頁的順序是否固定 | TPE Route `$top=100&$skip=0`、`$skip=100` 對完整回應 | 分頁加 `$orderby`，合併後去重 |
| Q3 | 各範圍、各 API 的大小、耗時、筆數 | 23 × 5 個 API 各打一次完整請求，失敗的改分頁 | Schedule、StopOfRoute 分頁 |
| Q4 | DataVersion 的路徑、格式與粒度 | 打 `/v2/Bus/DataVersion/City/Taipei`、`/v2/Bus/DataVersion/InterCity` | 當作每範圍一個版本 |
| Q5 | DataVersion 變了資料是否真的變 | 第 0、1、7 天各打一輪，有變與沒變的範圍抽查 Route、StopOfRoute | 不帶 `force` 時信任 DataVersion；有疑慮用 `force=1` |
| Q6 | 條件請求會不會回 304、算不算額度 | 階段三看更新紀錄（見 13.1） | 只靠 DataVersion |
| Q7 | 每筆的 `UpdateTime`、`VersionID` 能否代替 DataVersion | Q3 的回應統計 | 不用 |
| Q8 | Route 的子路線有沒有 SubRouteUID、Direction、RouteUID | Q3 的回應統計；附錄 B 的 20 組 | RouteUID 一律從 StopOfRoute 取 |
| Q9 | StopOfRoute 每個 SubRouteUID＋Direction 是否只有一筆、序號是否連號 | Q3 的回應統計 | 重複取站數最多的，記品質旗標 |
| Q10 | 高雄有沒有班表 | Q3 看 KHH Schedule | 沒有就記品質旗標 |
| Q11 | 臺南、基隆、連江有沒有票價 | Q3 看 RouteFare | 沒有就回「無票價資料」 |
| Q12 | RouteFare 三種計費方式的結構、-1 與 0、票種與身分 | Q3 的回應各存一筆範例並統計；雙北兩段票路線手算對照 | 先做起迄計費 |
| Q13 | Schedule 的服務類型欄位長怎樣、國定假日怎麼表示 | Q3 的 Schedule 列出所有服務類型欄位與範例值 | 照路線公告原樣存（D19） |
| Q14 | 各項資料實際多久變一次 | 用 `sync?dry_run=1` 每週手動檢查，滿 4 週 | 照計畫的暫定分類 |
| Q15 | 需不需要另外抓 Stop | 統計 StopOfRoute 的 StationID 填寫率；抽一個範圍打 Stop 比站牌數 | 不抓 Stop |
| Q16 | 主機的時限、記憶體、磁碟夠不夠 | 階段三在主機跑首次建檔時記錄峰值記憶體與耗時 | 每次執行限時、分次續跑 |
| Q17 | 額度怎麼和鐵路、Proxy 使用者共用 | 已定案（D7）；階段三確認兩邊同時跑時每分鐘總數不超過上限 | — |
| Q18 | TDX 的計次方式（分頁每頁算一次？有無每日總量） | 查 TDX 方案說明；Q3 記錄 `x-ratelimit` 標頭 | 每頁算一次 |

## 14. 動態 API 參數規則（D13）

放版控的資料檔 `server/libs/txapi/bus/data/bus_rt_rules.json`（TDX 改版時改這個檔並 commit），內容：

- 各範圍的前三碼、TDX 路徑、中文名（附錄 A）。
- 預估到站（EstimatedTimeOfArrival）的查法：臺北、新北用 `RouteUID eq '…' and Direction eq …`，其他 21 個範圍用 `SubRouteUID eq '…' and Direction eq …`（實測，2026-12-19）。
- 車輛到離站（RealTimeNearStop）的查法：一律 `SubRouteUID eq '…' and Direction eq …`。
- 觀察到的動態來源：屏東、宜蘭、南投、金門、連江在測試時段只看到到離站、沒有即時預估（Q20，之後再確認）。

其他已實測的規則（寫進 SKILL.md，給之後做即時到站用）：

- RouteUID 不能從 SubRouteUID 推出（例如 TPE157462 對到 TPE16111）。
- 回應用 `StopUID` 對回子路線站序；雙北預估到站的回傳順序不是站序。
- `PlateNumb` 是 `"-1"` 或空字串表示沒車；只有 `StopStatus` = 0 且有 `EstimateTime` 才算即時預估。
- 臺南的預估到站只回最近一台車之後的站。
- 臺北 508區(大)、新北紅26 用 RouteUID 查會多回其他變體的站：用 StopUID 與子路線站序取交集排除（Q19：共用站的預估屬於哪個變體分不出來）。

## 15. 設定項目（新增，`libs/config.json`）

名稱與預設值在實作時定案，以下是必要的項目：

| 名稱（暫定） | 內容 |
|---|---|
| `BUS_PAGE_SIZES` 或各 API 一項 | 分頁每頁筆數（驗證後決定；計畫建議的起始值：Route 1000、StopOfRoute 300、Schedule 100、RouteFare 200、Operator 1000） |
| `BUS_SYNC_MAX_SECONDS` | 一次 `sync` 呼叫最多跑幾秒 |
| `BUS_BUILD_MAX_DIFF_PERCENT` | 換上前各表筆數落差上限，預設 20 |
| `BUS_LOG_KEEP` | 更新紀錄保留幾筆 |
| `QUERY_MIRROR_IP_TIMES` | 既有項目，預設改為 400 |

不新增目錄位置的設定（D10）。

## 16. agent 文件與腳本

- `server/agent/skills/bus-data/SKILL.md`：公車資料的流程、規則與已實測的事實（階段三完成時建立；本規格完成的部分移過去，本文件只留未解決的項目）。
- `pipeline.php` 共用（D17）：`download`、`mirror`、`--build` 都帶 `--transport`。
- `server/agent/README.md` 的 skills 表加 bus-data。

## 附錄 A：23 個範圍

| 前三碼 | TDX 路徑 | | 前三碼 | TDX 路徑 |
|---|---|---|---|---|
| TPE | City/Taipei | | NWT | City/NewTaipei |
| KEE | City/Keelung | | TAO | City/Taoyuan |
| TXG | City/Taichung | | TNN | City/Tainan |
| KHH | City/Kaohsiung | | HSZ | City/Hsinchu |
| HSQ | City/HsinchuCounty | | MIA | City/MiaoliCounty |
| CHA | City/ChanghuaCounty | | NAN | City/NantouCounty |
| YUN | City/YunlinCounty | | CYI | City/Chiayi |
| CYQ | City/ChiayiCounty | | PIF | City/PingtungCounty |
| ILA | City/YilanCounty | | HUA | City/HualienCounty |
| TTT | City/TaitungCounty | | PEN | City/PenghuCounty |
| KIN | City/KinmenCounty | | LIE | City/LienchiangCounty |
| THB | InterCity（公路客運） | | | |

## 附錄 B：雙北 20 組 SubRouteUID → RouteUID 對照（實測，2026-12-19）

驗收第 14 節規則用：這 20 組用 `RouteUID eq '…' and Direction eq …` 查預估到站，全部涵蓋 StopOfRoute 站序。

| 範圍 | SubRouteUID | Direction | RouteUID | 路線 |
|---|---|---|---|---|
| TPE | TPE157462 | 1 | TPE16111 | 307 莒光往板橋前站 |
| TPE | TPE10334 | 0 | TPE10334 | 基隆路幹線 |
| TPE | TPE108510 | 0 | TPE10851 | 內湖幹線 |
| TPE | TPE112430 | 0 | TPE11243 | 39 |
| TPE | TPE10711 | 0 | TPE10711 | 羅斯福路幹線 |
| TPE | TPE103260 | 0 | TPE10326 | 648 |
| TPE | TPE10328 | 0 | TPE10328 | 643 |
| TPE | TPE104420 | 0 | TPE10442 | 508區(大) |
| TPE | TPE10821 | 0 | TPE10821 | 紅5 |
| TPE | TPE10293 | 0 | TPE10293 | 民生幹線 |
| NWT | NWT159777 | 0 | NWT16619 | 紅26 未進漁人碼頭 |
| NWT | NWT159877 | 0 | NWT18118 | 966 |
| NWT | NWT157510 | 0 | NWT16487 | 藍38 |
| NWT | NWT158438 | 0 | NWT10163 | 656 |
| NWT | NWT158437 | 0 | NWT16123 | 667 |
| NWT | NWT157291 | 0 | NWT16296 | 藍15 |
| NWT | NWT158645 | 0 | NWT10325 | 909 |
| NWT | NWT157515 | 0 | NWT16492 | 綠9 耕莘 |
| NWT | NWT157504 | 0 | NWT16481 | 綠13 |
| NWT | NWT157658 | 0 | NWT16610 | 綠5 |

## 附錄 C：已知的大小（參考）

- 原始檔（第三方 2026-10-24 抓的 v2，Route＋StopOfRoute＋Schedule 合計）：臺北約 24 MB、新北約 24 MB、基隆約 9 MB、
  公路客運約 80 MB（其中 Schedule 約 61 MB）。其他 19 個範圍沒有數據。
- 最小化後（用 2026-11-14 的 GTFS 全國檔算，不是 v2）：不含票價 JSON 約 18.6 MB、SQLite 約 20.9 MB；含成人全票 JSON 約 31.2 MB、SQLite 約 39.7 MB。
- v2 最小化後的實際大小：階段二、三實測後補上。
