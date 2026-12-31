# 公車客運離線資料：初始開發規格（DEV_SPEC_BUS_INITIAL）

> 公車客運離線資料服務的第一份開發規格（initial project spec）。之後的公車計畫用 `DEV_SPEC_BUS_` 開頭另開新檔。
>
> 來源：Melix 的〈公車客運離線資料服務：工作流程與待釐清問題〉（2026-12-19），以及同日與 Melix 逐項討論後定案的設計。
> 規格寫的是**定案的設計與要做的事**；標「驗證後決定」的項目，要等階段二的實測結果寫回本文件才定案。
> 五個階段都已完成；還要補資料或確認的項目寫在 [agent/TODO.md](../../TODO.md)。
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

- 公車的前端頁面、`llms.txt`（`agentguide.php`）的公車內容、即時到站服務（`llms.txt` 的部分 2026-12 已補，見指引第九節）。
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

階段三的實作（2026-12-19）：程式在 `server/libs/txapi/bus/`，流程、規則與實測寫在 [SKILL.md](SKILL.md)。
本機用暫存的原始檔跑過抽取、建檔、檢查、壞檔保留舊版、換回，經由本站 Proxy 抽測過 DataVersion 檢查與內容指紋；
主機上的完整同步（大檔的下載時間等）列在第 13 節的上線驗證筆記。

階段四的實作（2026-12-19）：程式在 `server/libs/txapi/app/bus.php`、`app/busfare.php`，定案的 func 與計費規則見第 11 節；
本機用驗收腳本 `scripts/query_check.mjs` 跑過五個範例與票價規則，基隆 302 的預估到站網址經由本站 Proxy 實際打過一次。

階段五的實作（2026-12-19）：後端在 `server/libs/txapi/admin/transport.php`、`transport.php`、`app/public.php`（`init`），
後臺在 `server/libs/html/admin_panel/pages/data.js`、`ui/transport.js`，前端在 `client/src/main.js`、`stores/transports.js`；
細節與本機驗收結果見 12.7 節，開關的驗收腳本 `scripts/transport_check.mjs`。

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
| 監控資料 | `/txapi/monitor` 的 `download` 改成依運具分開（`download.rail`…）；`/panel/#/download` 暫時只顯示 `rail`，運具分頁在階段五（已完成） |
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
- **更新判斷**（13.3 Q4、Q5、Q7）：不帶 `force` 時，先打各範圍的 DataVersion，和清單檔記錄的版本比，版本沒變的範圍跳過；
  變了就重抓該範圍的 Route、StopOfRoute、Schedule、Operator（DataVersion 一個範圍一個，分不出是哪個 API 變了）。
  版本號屬於資料提供者，一個提供者的版本變了，它的範圍一起重抓（例如提供者 010 涵蓋 THB 與 14 個縣市）。
  版本變了內容不一定變（實測 TPE、NWT 幾小時換一次版本，內容沒變），所以抓回來後算**內容指紋**：去掉每筆的 `UpdateTime`、`VersionID` 後的 sha1。
  指紋和既有檔相同就不換原始檔、不重抽、不重建，只在清單檔記下新的 DataVersion 與檢查時間；原始檔的 sha1 不變，mirror 也不會重下載。
  指紋用串流算（逐段去掉這兩個欄位再餵給 sha1），不整包讀進記憶體。
  指紋是原始位元組的 sha1，TDX 回應的欄位順序或空白改變時也會不同（內容其實沒變）；這種情況只是多換一次檔、多重建一次（約 30 秒），
  方向是安全的（不會把有變的內容當成沒變），所以不做欄位排序的正規化。
- `force=1` 不看版本全部重抓（仍用內容指紋決定要不要換檔）。票價（`category=fare`）只在指定時才抓；票價設定（8.2 節）是 `config` 的範圍平常不抓 RouteFare，
  只在 `category=fare&force=1` 時試抓，有資料就記品質旗標、提示改設定。
- **不分頁**（13.3 Q1–Q3）：每個 TDX 路徑一次完整請求（不帶 `$top`），curl 串流寫暫存檔；一個 TDX 路徑一個檔，不整包讀進記憶體。
  最大的檔是 TAO RouteFare 約 159 MB；階段三在主機上若抓不完（Q16）再加分頁，分頁時加 `$orderby`，合併後用主鍵去重並檢查總筆數。
- **存檔**：`downloadLooksLikeJson` 檢查後改名，同鐵路。
- **清單檔**：每個檔抓完就更新清單檔（sha1、內容指紋、大小、DataVersion、抓取時間、內容改變時間）；範圍的版本、檢查時間、
  還沒抓完的 API（`pending`）也記在清單檔，分批同步時接著抓。
- 一次 `sync` 呼叫開始超過 `BUS_SYNC_MAX_SECONDS` 就不再開始下一項；`dry_run=1` 只列出要做的事。
- 實作（階段三）：`libs/txapi/bus/busdownload.php`；`download.php` 的 `downloadSync` 依運具產生待辦（`downloadSyncTodo`），
  `downloadFetch` 換檔前呼叫驗收函式（公車：完整解析＋內容指紋）。命令列設了 `TDX_BASE` 時改經由該站的 Proxy 取得（只供本機測試，見 SKILL.md）。

驗收：首次建檔在主機上分次跑完；只改一個範圍的版本時只重抓那個範圍；版本變了但內容指紋相同時不換檔、不重建；請求紀錄（網址、狀態、大小、耗時、額度標頭）寫進更新紀錄。

## 7. 抽取與中間檔

- 每個範圍一份 `download/tdx.extract/bus/<範圍>.json`，只含第 8 節資料庫需要的欄位，格式化後存。
- 原始檔沒變（清單檔的 sha1 相同）、該範圍的票價設定也沒變的範圍不重抽。清單檔沒有紀錄的原始檔，建檔時補算 sha1 寫進清單檔。
- 中間檔格式：`{version, scope, extracted_at, sources: {API: {path, size, sha1}}, fare_config, tables: {表: {cols, rows}}}`，列的欄位順序同 `BUS_DB_TABLES`。
  `fare_config` 是 `bus_fare.json` 裡影響這個範圍抽取的部分（`tdx_pricing_type` 與該範圍的設定）的 sha1；和目前設定不同就重抽（2026-12-19 補上）
- 中間檔格式版本是 PHP 常數（例如 `BUS_EXTRACT_VERSION`），寫進清單檔。本機程式的格式版本和清單檔不同時，不用同步來的中間檔，改由原始檔重新抽取。
- 抽取時記錄哪個檔、哪一筆出錯，寫進更新紀錄與品質旗標。

## 8. 公車離線資料庫 `sqlite/bus.sqlite`

只放公車的離線查詢資料（基礎資料與票價放同一個檔），和鐵路的 `rail.sqlite` 分開。每次由所有範圍的中間檔整份重建（`SqliteDao::rebuild`）。

### 8.1 資料表（欄位名在實作時依實際回應確定）

以 TDX 的 UID 當鍵。

| 表 | 內容 | 來源 |
|---|---|---|
| `meta` | 資料版本、建檔時間、各範圍 DataVersion、中間檔格式版本 | 清單檔 |
| `scope` | 範圍代碼、TDX 路徑、中文名 | 附錄 A 的資料檔 |
| `operator` | 業者代碼、中英文名、電話 | Operator |
| `route` | RouteUID、範圍、中英文名、起迄站名 | Route |
| `subroute` | SubRouteUID、Direction、變體號、RouteUID、業者（共同經營時多個）、中英文名 | Route、StopOfRoute |
| `seq` | SubRouteUID、Direction、變體號、序號（原值，不要求連號）、StopUID、上下車限制；`stop_uid` 有索引（站牌 → 路線，不另建 `stop_route` 表） | StopOfRoute |
| `stop` | StopUID、StationID、中英文名、經緯度（乘 10 萬取整數） | StopOfRoute |
| `service` | 服務日原樣：`ServiceDay` 的星期（7 個位元）、`NationalHolidays`、`ServiceTag`，以及 `SpecialDays`（日期或區間、`ServiceStatus`、`Description`） | Schedule |
| `trip` | SubRouteUID、Direction、變體號、業者、服務日、起站發車分鐘、起站序號、站間偏移樣式（只有起站時間的路線沒有）、`TripID`、`IsLowFloor` | Schedule |
| `trip_offset` | 站間偏移樣式（`offset` 是 SQL 關鍵字，改名） | Schedule |
| `freq` | SubRouteUID、Direction、變體號、業者、服務日、開始、結束（分鐘）、最短與最長間隔 | Schedule |
| `fare_*` | 票價：`fare_route`、`fare_section`、`fare_matrix`、`fare_raw`、`fare_text` | 見 8.2 節 |
| `quality` | 範圍、對象、旗標（無班表、只有起站時間、單日班表、站序不連號、共同經營站序不同、票價對不到站序、計費方式改變等） | 建檔時產生 |

時刻表照路線公告的方式存（D19）。查詢時依路線的服務日，把星期或日期轉成對應的表；公告裡沒有的日期規則不自己推算。
實際的欄位、型別與索引以 `libs/txapi/bus/busdb.php` 的 `BUS_DB_TABLES` 為準；另有 `_sources`（各範圍中間檔的戳記，判斷要不要重建）。

依 13.3 的實測定案（Melix 確認，2026-12-19）：

- **共同經營**（Q9）：同一個 `SubRouteUID`＋`Direction` 有多筆時，站序相同的合併成一筆、業者記多個；站序不同的各存一個變體（變體號，以業者區分）並記品質旗標。
- **站序**（Q9）：序號照原值存，查詢依序號排序、不要求連號；不連號記品質旗標。
- **站牌**（Q15）：由 StopOfRoute 取得，不另外抓 Stop。
- **只有起站時間的班表**（Q13；TPE、NWT、TAO、TNN、LIE、KIN，TXG 大多是）：只存、只顯示起站發車時間，不推算其他站。
- **沒有班表**（Q10）：KHH 的 Schedule 0 筆，記「無班表」。
- **KIN**：TDX 只給當天的班表（`ServiceDay` 是 null，`SpecialDays` 是當天）。把抓到的那天的班表當成 KIN 全部日子的班表，不分平假日（Melix 定案）；
  建檔時忽略它的 `SpecialDays` 日期，並記品質旗標說明來源是單日班表。

### 8.2 票價模組（D20）

只存全票（`TicketType` 1、`FareClass` 1；Melix 定案，2026-12-19）。三層的關聯：

```
設定檔 bus_fare.json（版控，人維護）
  └ 每個範圍：資料來源（tdx／config）＋ 預設模組 ＋ 依路線編號（RouteUID）列出的例外路線與參數
建檔：依設定產生「路線 → 模組」對照表 fare_route（每個子路線一筆，自動產生）
  └ 依模組呼叫格式化函式，寫進該模組的資料表
查詢：讀 fare_route 取得模組與參數 → 呼叫同一個模組的還原函式 → 回價格；查不到回 null
```

**設定檔** `server/libs/txapi/bus/data/bus_fare.json`（草稿已建立，2026-12-19）：

- `tdx_pricing_type`：TDX 的 FarePricingType → 模組（0 `section`、1 `od`、2 `stage`）。
- `scopes.<前三碼>.source`：
  - `tdx`：各路線的模組由 RouteFare 決定。依 FarePricingType 對模組（範圍可用 `pricing_type` 覆蓋），`IsFreeBus` 且全部 0 元的歸 `free`，沒有票價內容的歸 `none`。
    `expect` 列出預期的 FarePricingType；資料出現別的值時記品質旗標並在更新紀錄提示「計費方式可能改變」。
  - `config`：不用 RouteFare。`default` 是整個範圍的模組與參數，`routes` 以 RouteUID 列出用其他模組的路線（`name` 是路線名稱，方便人看）。
    RouteFare 若開始有資料，記品質旗標並提示改設定。
- 每個 `config` 的模組都附 `ref`：價格的來源與日期（TDX 的官方說明原文，或 Melix 提供）。
- 改計費方式時改這個檔並 commit；需要新的算法時新增模組。

**模組**（名稱 → 格式化、還原函式與資料表的對照是 PHP 常數 `BUS_FARE_MODULES`）：

| 模組 | 參數 | 存法（資料表） | 還原（查詢） | 使用者（2026-12-19） |
|---|---|---|---|---|
| `section` 段次 | 每段價格（tdx）或依段數的總價 `prices`（config）；分段點 `points`、緩衝區 `buffers` | `fare_section`：子路線、方向、分段點與緩衝區的站序範圍（TDX 的 `StopID`，或設定的站名，建檔時對到站序） | 依分段點與緩衝區規則算段數，取價格；沒有分段點資料（`points: null`）回 null | TPE、NWT、KIN（tdx）；TNN 10、11、32、98、101（config） |
| `od` 起迄 | — | `fare_matrix`：站序矩陣 | 上下車站序查表 | TAO、KHH |
| `stage` 計費站區間 | — | `fare_matrix`：站序矩陣（只有計費站），依 `FareName` 分票名 | 上下車站先對到計費站（規則寫資料檔），再查表；回各票名的價格 | 其他 14 個範圍與 THB |
| `od_raw` 起迄原樣 | — | `fare_raw`：子路線、方向、起站與迄站的 `StopID`、價格 | 上下車站的 `StopID` 完全相同才回價格，否則 null | TXG |
| `fixed` 固定票價 | `price` | 只在 `fare_route` 記參數 | 任何起迄都回這個價格 | KEE 15（Melix 提供）、LIE 15、TNN 19 條 18 |
| `free` 免費 | — | 只在 `fare_route` 記模組 | 回 0 | TAO 46 條、NWT 348 條（tdx）；TNN H31、62（config） |
| `none` 無票價資料 | — | 只在 `fare_route` 記模組 | 回 null | TNN 依里程計費 137 條、雙層巴士、「固定票價」沒寫金額；KHH 47、CYI 2、CYQ 2、PEN 1、THB 1 條（沒有票價內容） |

站序矩陣（`od`、`stage` 共用）：

- 起站、迄站都換成 StopOfRoute 的站序號；每個起站一列，迄站依站序只記價格改變的位置：`[迄站序, 價格, 迄站序, 價格, …, 最後迄站序]`，缺的迄站記 `null`。
- 同一組起迄有兩筆不同價格的全票，兩個都存（例如 `"30/35"`，查詢回陣列；Melix 定案，2026-12-19）。`-1` 照存，查詢回 -1 由前端顯示「不提供售票」；`0` 照原值。
- 共同經營時各家業者的站用不同 `StopID`、站序號一致，一筆票價的起站與迄站可能分屬不同業者的站序：依「起站業者>迄站業者」分組存，還原時各自取 `StopID`。
- 對不到站序的起迄（站在別的子路線、環狀路線找不到迄站在後、沒有站序）存進 `fare_raw`，查詢方式同 `od_raw`，記品質旗標。

其他：

- 官方的票價說明原文（Route 的 `TicketPriceDescriptionZh/En`、`FareBufferZoneDescriptionZh/En`）另存 `fare_text`，給畫面顯示，不解析成價格。
- 主管機關公告的計費規則（例如臺北市跨越分段點或緩衝區加收一段、計費站的上下車對應）屬官方規則，可以套用；規則寫進版控的資料檔，不寫在程式裡。
- 查詢回 null 表示沒有票價，前端決定怎麼顯示；程式不推算票價。

## 9. 建檔、檢查、換上與換回

| 步 | 做什麼 | 失敗時 |
|---|---|---|
| 1 抽取 | 原始檔有變的範圍重抽中間檔 | 記錄出錯的檔與筆 |
| 2 建檔 | 由所有中間檔寫暫存資料庫 | 暫存檔丟掉，現用的不動 |
| 3 檢查 | 23 個範圍都在；各表筆數和現用版比，落差不超過 `BUS_BUILD_MAX_DIFF_PERCENT`（預設 20）；必要欄位（路線名、站名、站序的站牌）不空；跑驗收查詢範例。站牌沒有經緯度不擋換上，只在建檔結果的 `notes` 列出筆數（該站牌查不到附近、群組中心點不算它） | 不換上，記錄原因 |
| 4 換上 | 刪 `bus_backup_old.sqlite` → `bus_backup.sqlite` 改名為 `bus_backup_old.sqlite` → 現用的改名為 `bus_backup.sqlite` → 新版換上（D12） | — |
| 5 記錄 | 各範圍版本、請求次數、耗時、各表筆數差異寫進更新紀錄 | — |

`rollback` 把 `_backup` 換回現用，現用的改成 `_backup`。換上與換回都用 rename，查詢中的連線照常完成。
換上前另存現用的那一份用硬連結（不行才複製），現用的檔案一直都在，查詢不會碰到沒有檔案的空窗。
換回後寫入 `sqlite/<db>.pinned.json`（換回時間、前後兩版的 `_built_at`），有這個檔時來源檔有變也不自動重建（結構版本改了、缺表時仍會重建），
直到下一次 `build` 成功才刪除；`status` 的 `pinned` 顯示這個紀錄。`rollback` 一次只能指定一個運具，不接受 `all`。
鐵路的轉乘群組、連結與里程不跟著換回（另有 `admin_transfer` 的歷史版本）。

- 抽取失敗的範圍沿用舊的中間檔（同格式版本）；檢查沒過時現用的不動。兩種情況都記在 `sqlite/bus.failed.json`（時間、原因、當時的 stale），
  之後狀態和失敗時相同就先用現有的資料庫，不在每次查詢重試；資料再變或後臺指定 `build` 時才再試，成功後刪除。
- 例外是結構版本不符（`BUS_DB_SCHEMA_VERSION` +1 後還沒重建成功）：舊版的欄位對不上現在的程式，不能先用。
  查詢回 50320（「舊版結構，要重建後才能查詢」）、初始 API 不列公車；失敗紀錄相同時一樣不在每次查詢重試。
  stale 記成「schema version changed; <來源的狀態>」，原始檔補齊或中間檔有變時原因跟著變，下一次查詢或同步完成時自動再試。
- `rollback` 前比對備份的 `schema_version`（所有運具，常數名稱在 `TRANSPORT_DB_SCHEMA`）：和現在的程式不同就回 409、不換回，要用 `build`。
- 確定資料真的大改（筆數落差超過門檻）時用 `admin_download_to_sqlite/build?transport=bus&skip_diff=1`。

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

### 11.1 定案（2026-12-19，階段四）

| action | func |
|---|---|
| `public_bus_route` | `scopes`（範圍清單）、`list`（`scope` 必填）、`search`（`q`、`scope`、`limit`）、`detail`（`route`）、`timetable`（`route` 或 `subroute`＋`direction`、`date` 或 `week`、`stop`） |
| `public_bus_stop` | `search`（以站位＝同範圍同 StationID 歸一組，2026-12-20 改；原為同範圍同名）、`detail`（`stop` 可多個）、`station`（站位合併）、`nearby`（`lat`、`lon`、`radius`；以站位為單位、由近到遠，2026-12-20 改） |
| `public_bus_fare` | `pair`（`subroute`、`direction`、`from`、`to`）、`route`（`route`）、`from`（`subroute`、`direction`、`from`、`variant`、`seq`；2026-12-23 加，路線頁標各站票價：一次回上車站之後同一變體每一站的全票） |

- 錯誤代碼：50321 `TRANSPORT_NOT_OPEN`（HTTP 503）。開放狀態由 `transportOpen()` 讀 `custom/libs/txapi/transports.json`（階段五寫入），核心運具一律開放；
  後臺身分照常可查，回應不快取（`Cache-Control: no-store`）。部署階段四後、階段五的開關做好前，公車對外一律回未開放
- 搜尋：全形與半形、台與臺視為相同，空白與大小寫不計；完全相符 > 開頭相符 > 包含。站牌比對 `stop.name_key`（建檔時把中、英文名用同一個正規化函式 `busNameNorm` 處理好），查詢字串也照同一個函式處理。限制在設定 `APP_BUS_SEARCH_LIMIT_*`、`APP_BUS_NEARBY_RADIUS_*`
- 班表 `date`：星期＋SpecialDays（停駛排除、加開加入）；ServiceTag 不篩，原樣回傳並註明；國定假日旗標 2026-12-31 起依後臺「例假日」判斷
- 票價只有全票；一個價格回整數，多個（業者、票種不同）回陣列；-1、0 照回；查不到回 null 與 `FareStatus`。計費規則（Melix 定案，原文在 `bus_fare.json` 的 `rules`）：
  - 段次的緩衝區：在緩衝區上車比照下一段、在緩衝區下車比照前一段，同一個緩衝區內上下車只收一段（多段票可有多個緩衝區）。
    臺南設定的分段點當成一個緩衝區，與它相連的緩衝區站名併入
  - TDX 段次沒有緩衝區資料：官方說明是「一段票」才算一段，其他（兩段票等）回 null，不推算（例如臺北 907、內科通勤專車的兩段票，TDX 沒有給緩衝區）
  - 計費站區間：起或迄不是計費站時，上車往前、下車往後找最近的計費站，找不到回 null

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
- 公開、**不快取**（`Cache-Control: no-store`）：開關屬於設定類，改了要立即反映（Melix 定案，2026-12-19；取代原本的「可快取、開關一變 ETag 跟著變」）。
  「服務未開放」（50321）的錯誤回應同樣不快取。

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

### 12.7 實作紀錄（2026-12-19）

Melix 確認的細節：`sync` 帶 `dry_run=1` 只要讀取權限；新權限 `admin_transport` 預設不給非管理者角色（super 角色有全部權限）；其餘照建議。

| 項目 | 實作 |
|---|---|
| 開關 | `admin/transport.php`：`status`、`enable`、`disable`；狀態與開關紀錄（最近 `TRANSPORT_HISTORY_KEEP` 筆）寫在 `transports.json`（`transportSetOpen`）；開放前檢查是 `TRANSPORT_DB_FUNCS` 的 `open_check`（公車 `busOpenCheck`） |
| 資料庫可用 | `transportUsable()`：資料庫存在，而且最新、`usable`，或過期原因都只是來源檔有變（查詢時會自動重建、失敗先用現有的）；`init` 與開關頁用 |
| `init` | `public_info/init`：`{transports: [{Transport, Title, Core, DataUpdatedAt}]}`；核心運具一律列出 |
| 後臺狀態 | `admin_download/status`（讀取）：檔案、資料庫（筆數、備份）、開放狀態、TDX 額度；公車另有各範圍版本與更新紀錄（`TRANSPORT_DB_FUNCS` 的 `download_status`） |
| 後臺頁面 | 「離線資料」`#/data`；「查詢功能」「查詢測試」的運具分頁（清單來自 `admin_auth/me` 的 `transports`）；`bus.sqlite` 的欄位說明；檢查清單的 `optional` 狀態 |
| 公開面板 | 「下載狀態」的運具分頁；`/txapi/monitor` 多了 `transports` |
| 前端 | `index.html` 的載入畫面；`main.js` 的 `boot()`；`stores/transports.js` 的 `hasTransport()`；路由守衛；`App.vue` 導航過濾（手機底部列依按鈕數平分）。等待上限是 `VITE_INIT_TIMEOUT`（預設 5000 毫秒） |

驗收（本機，2026-12-19）：

- 公車關閉：`init` 只有鐵路；桌機導航、手機底部列（兩顆）沒有公車；直接輸入 `#/bus` 導回首頁；`public_bus_*` 回 503（50321）
- 公車開放：`init` 有公車；導航與 `#/bus` 正常
- `disable?transport=rail` 回 409；資料不完整（建檔失敗紀錄存在）時 `enable?transport=bus` 回 409 並列出原因
- `init` 失敗：載入畫面在等待上限內解開，只有鐵路，背景再試一次；`init` 逾時（7 秒才回）：5 秒先顯示鐵路，回來後補上公車

### 12.8 程式審查後的修正（2026-12-20）

Melix 確認：**查詢時自動重建維持不變**（第一次查詢觸發重建是自動化流程的備援），手動重建一律可用
（後臺「離線資料」頁的「重建」、`/txapi/admin_download_to_sqlite/build?transport=bus`、`pipeline.php mirror --build`）。

| 項目 | 修正 |
|---|---|
| 過濾同步 | 帶 `group`／`category` 時，完成與否用不過濾的完整清單判斷；還有其他項目時回 `partial`，不清同步標記、不建檔 |
| 票價驗證 | 全票價格不是整數、或格式化後還原不符：該子路線不採用（模組 `unverified`，查詢回 null 與 `fare_unverified`），不截斷、不推算 |
| 時刻 | 抽取時檢查分 00–59、時 00–47，不合法記 `schedule_time_invalid`；首末班輸出 00–23 時並加 `FirstBusMinute` 等分鐘數欄位 |
| 時刻表參數 | `route` 與 `subroute` 同時帶回 400；`stop` 不在這條路線（方向）上回 404 |
| 票價邊界 | 緩衝區重疊回 null（`section_zones_overlap`）；同一站出現多次時取距離最短的一組 |
| 上下車限制（2026-12-23 補） | `fare/pair` 原本沒看 `StopBoarding`：只可下車的站當上車站、只可上車的站當下車站時改回 40020，與 `fare/from`、`od/plan` 一致；環狀路線只在可上車、可下車的站位裡取最短的一組 |
| 搜尋字串 | 不是合法 UTF-8 回 400 |
| TDX 呼叫次數 | 紀錄檔開不了或鎖不住時不給額度；token 過期的 401 重試也要先拿到額度 |
| 換回 | 換回紀錄先寫入（寫不進去就不換）；備份沒記結構版本也拒絕換回；`pinned()` 驗證名稱 |
| 硬連結備份 | 前提寫進 `sqlite.php`：有備份的資料庫只用 `rebuild` 整份換檔，查詢一律唯讀開啟 |
| 寫檔 | 運具開關讀、改、寫全程持鎖並先寫暫存檔；開關檔與清單檔用 `JSON_THROW_ON_ERROR`，寫入失敗丟例外 |
| 抽取 | 單筆出錯時撤掉這筆已寫入的列；同一站牌之後的記錄補上前面缺的欄位。`BUS_EXTRACT_VERSION` 改成 2（全部範圍重抽一次） |
| 前端 | 掛載出錯時載入畫面改成錯誤訊息與重新整理按鈕 |

不處理（附理由）：查詢效能（實測路線搜尋 15 ms、最大時刻表 7 ms、站牌搜尋 25–30 ms）；串流 JSON 的畸形輸入（來源是 TDX、大小有上限、換檔前完整解析）；
`-1` 與正價並列（不同業者的官方原值）；UID 大寫（資料全是大寫）；prune 大小寫（主機是 Linux）。

回歸：`scripts/local_check.php`（要改本機資料才能重現的情境，跑完還原）、`scripts/query_check.mjs` 第 9 節（參數檢查與時刻格式）。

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

### 13.3 實測結果（2026-12-19）

用 `scripts/verify.mjs` 經 Proxy 打 153 次（全部沒有快取命中），中位數 0.8 秒、最長 4.5 秒。大小以 MB（10^6 位元組）計。

| # | 結果 |
|---|---|
| Q1 | 不帶 `$top` 就回完整資料：TPE Route 416 筆，和 `$top=1000000` 相同；最大的 3 個 Schedule（THB 1724、NWT 976、TPE 590 筆）也相同 |
| Q2 | 不帶 `$orderby` 的 `$skip=0`、`$skip=100` 和完整回應的順序一致，沒有重複 |
| Q3 | 23 個範圍 × 5 個 API 只有 3 個失敗（見 Q11），其餘一次完整請求都成功。原始檔合計約 535 MB：RouteFare 315、Schedule 123、StopOfRoute 91、Route 5、Operator 0.1。最大的檔：TAO RouteFare 159（4.1 秒）、THB RouteFare 89、THB Schedule 62、KHH RouteFare 35、THB StopOfRoute 19 |
| Q4 | `/v2/Bus/DataVersion/{範圍路徑}` 回 `{VersionID, UpdateTime, UpdateCheckTime}`，一個範圍一個版本，不分 API；回應標頭 `last-modified` 與 `UpdateTime` 相同 |
| Q5 | 版本號屬於**資料提供者**（各筆的 `ProviderID`），不是範圍：提供者 010 同時涵蓋 THB 與 14 個縣市（KEE、HSZ、HSQ、MIA、CHA、NAN、YUN、CYI、CYQ、PIF、ILA、HUA、TTT、PEN），版本一起變。TPE 在 15:12 → 19:12 從 8586 變 8587、NWT 從 9056 變 9057，重抓後 Route、StopOfRoute、Schedule 的內容（不計 `UpdateTime`、`VersionID`）**一筆都沒變**：版本變了不代表資料變了。第 1、7 天的比對待補 |
| Q7 | 每筆的 `VersionID` 等於該範圍當時的 DataVersion，`UpdateTime` 等於 DataVersion 的時間（整份一起換）；RouteFare、Operator 沒有 `VersionID`。不能代替 DataVersion，也不能判斷哪幾筆變了 |
| Q8 | `Route.SubRoutes[]` 有 `SubRouteUID`、`Direction`、首末班時間，沒有 `RouteUID`（在外層 Route 上） |
| Q9 | 同一個 `SubRouteUID`＋`Direction` 有多筆的：THB 79、CHA 8、ILA 5、NAN 4、PIF 2 組，**都是共同經營**：每家業者一筆，`Operators` 不同；THB 有 25 組連站序也不同。序號不連號（例如 1、2、3、5）：NWT 310、TPE 148、TNN 8、KHH 5、TXG 2、NAN 1 筆 |
| Q10 | KHH Schedule 回 200 但 0 筆，沒有班表 |
| Q11 | KEE、TNN、LIE 的 RouteFare 回 400（TDX 不提供）。另外 TXG 361 條只有 100 條有票價內容、KHH 301 條有 254 條、CYI、CYQ、PEN、THB 各有 1～2 條沒有 |
| Q12 | 計費方式依範圍固定：0（`SectionFares`，段次）TPE、NWT、KIN；1（`ODFares`，起迄）TAO、TXG、KHH；2（`StageFares`，計費站區間）其他 14 個範圍。段次用 `BufferZones` 給段序、方向與緩衝區起迄 `StopID`；起迄用 `OriginStop`、`DestinationStop` 的 `StopID`；區間用 `OriginStage`、`DestinationStage` 的 `Sequence` 與 `StopID`。RouteFare 用 `RouteID`、`SubRouteID`（沒有 UID）。TAO 有 68.8 萬組起迄（全國 85.6 萬組）。價格 `-1`：THB 11,563、HUA 150、PIF 24 筆；`0`：TAO 66,453 筆（`IsFreeBus` 路線，另有 1 筆在非免費路線）、NWT 4,872、PIF 201、KIN 117。`TicketType` 1、2、3；`FareClass` 1、10 最普遍，TPE、NWT、KIN 另有 2、3、4、5、7、9；計費站區間的 `FareName` 形如「全票_不分時段_四排座」。`IsForAllSubRoutes` 全部是 0 |
| Q13 | 星期在 `ServiceDay`（星期一到日各一個 0/1）。TPE、NWT 每個班次只標一個星期，另有 `Frequencys`（班距）。只有 TNN 有 `ServiceDay.NationalHolidays`（0/1），只有 TXG 有 `ServiceDay.ServiceTag`（平常日、節假日、春節、寒暑假、臨時調度）。`SpecialDays` 有三種：`{Dates[], ServiceStatus: 0, Description: "未營運"}`、`{DatePeriod{StartDate, EndDate}, ServiceStatus: 0, Description: "國定假日停駛"}`（提供者 010 的 12 個縣市與 THB，日期是近期的國定假日）、KIN 的 `{Dates: [當天], ServiceStatus: 1}`（`ServiceDay` 是 null，**只有當天的班表**）。TPE、NWT、TAO、TNN、LIE、KIN 的班次只有起站時間（`StopTimes` 只有 1 站），TXG 幾乎都只有起站；其他範圍有各站時間 |
| Q15 | StopOfRoute 的 `StationID` 除了 LIE（0%）都有填；TPE Stop 28,782 筆，等於 TPE StopOfRoute 裡不重複的 `StopUID` 數 |
| Q18 | 回應標頭 `x-ratelimit-limit-minute: 5` 與 `x-ratelimit-remaining-minute`（每個 token 每分鐘 5 次）；沒看到每日總量的標頭 |

**上線驗證筆記**（不擋開發，Melix 定案，2026-12-19；待確認的項目列在 [agent/TODO.md](../../TODO.md)）：以下項目不等結果，照 13.4 的定案開發；上線後由更新紀錄與 `verify.mjs` 確認，結果補回本節，有出入再調整。

- Q5 第 1、7 天：`verify.mjs fetch q5`、`q5d` 在之後幾天再跑，確認版本與內容的變動關係。
- Q14：上線後看更新紀錄 4 週，確認各項資料實際多久變一次。
- Q6：條件請求（304）是否算額度，上線後看更新紀錄。
- Q16：主機的時限、記憶體、磁碟，首次建檔時記錄峰值記憶體與耗時。
- Q17：和鐵路、Proxy 同時跑時每分鐘總數不超過上限。

### 13.4 定案（Melix 確認，2026-12-19；已寫進第 6、8、15 節）

1. **不分頁**（Q1–Q3）：每個 TDX 路徑一次完整請求，串流寫檔。拿掉 `BUS_PAGE_SIZES`；階段三在主機上若抓不完最大的檔（TAO RouteFare 159 MB，Q16）再加分頁。
2. **更新判斷**（Q4、Q5、Q7）：DataVersion 沒變的範圍跳過；變了就重抓該範圍的 Route、StopOfRoute、Schedule、Operator。
   抓回來後算「去掉 `UpdateTime`、`VersionID` 的內容指紋」，和既有檔相同就不換原始檔、不重抽，只在清單檔記下新的 DataVersion，
   這樣 mirror 不會因為版本號變了而重下載、資料庫也不重建。版本號屬於資料提供者，提供者 010 一變就是 15 個範圍一起重抓。
3. **共同經營**（Q9）：子路線以 `SubRouteUID`＋`Direction` 為鍵；站序相同的多筆合併成一筆、業者記多個；站序不同的各存一個變體（以業者區分）並記品質旗標。
   序號照原值存，查詢依序號排序、不要求連號；不連號記品質旗標。取代原本「重複取站數最多的」。
4. **班表**（Q10、Q13）：存 `ServiceDay` 的星期、`NationalHolidays`、`ServiceTag` 與 `SpecialDays` 原樣（日期、區間、`ServiceStatus`、`Description`）；
   只有起站時間的路線只顯示起站發車時間，不推算其他站。KHH 記「無班表」。KIN 只給當天的班表：**把抓到的那天的班表當成 KIN 全部日子的班表，不分平假日**（Melix 定案，2026-12-19）；建檔時忽略它的 `SpecialDays` 日期，並記品質旗標說明來源是單日班表。
5. **票價**（Q11、Q12）：只存全票，模組與存法照 8.2 節（Melix 定案，2026-12-19）。RouteFare 以 `RouteID` 對路線（前三碼＋`RouteID` 等於 `RouteUID`，建檔時檢查，對不上的記品質旗標）。
   原型（Node，scratch）逐筆格式化再還原，20 個有票價的範圍全部相符。只存全票時：起迄原樣約 40 MB，站序矩陣合計 4.66 MB（gzip 0.77 MB）；
   其中 THB 2.58、TAO 1.21、KHH 0.33 MB，其他範圍都在 0.12 MB 以下。
6. **不另外抓 Stop**（Q15）：站牌由 StopOfRoute 取得。

TXG、TNN、KEE 的處理（Melix 定案，2026-12-19；設定見 8.2 節）：

- KEE：基隆市公車全票固定 15 元，寫在設定檔，不用更新（Melix 提供）。
- TXG：361 條只有 100 條有起迄票價，共 301 組。起迄站的 `StopID` 是 TXG 真的站牌，但屬於別的路線（例如 105 的票價用 45 路的「西屯健行路口」）；
  依 `StationID`、站名、方向與順序找，沒有一組落在票價標示的路線上，92 筆找不到任何一條同時經過起迄兩站的路線。找不到對應方法，用 `od_raw` 原樣存。
  另用 TDX 的站位資料反查（`verify.mjs fetch station --scopes=TXG`，2026-12-19）：Station API 6,783 個站位列出旗下站牌與路線（每個站位 1～62 個站牌），
  票價的 323 個 `StopID` 都在裡面，`StopName` 也和站牌資料一致；StationGroup API 不接受 Taichung（400），改用 Station 的 `StationGroupID`。
  把起迄站擴大到同站位、同站位群組的所有站牌後，對到票價標示路線的仍是 0 組；不限路線時，301 組只有 28 組有任何一條路線依序經過起迄兩站。
  所以問題不在站牌 ID 的編碼，而是票價的路線標示與起迄組合對不上現行路網；站位關聯也對不到，維持 `od_raw`。
- TNN：依官方的票價說明，19 條固定 18 元、5 條二段票（分段點站名都對得到站序；32 路沒有寫分段點，查詢回 null）、2 條免費接駁，其他回 null。

## 14. 動態 API 參數規則（D13）

放版控的資料檔 `server/libs/txapi/bus/data/bus_rt_rules.json`（TDX 改版時改這個檔並 commit），內容：

- 各範圍的前三碼、TDX 路徑、中文名（附錄 A）。
- 預估到站（EstimatedTimeOfArrival）的查法：臺北、新北用 `RouteUID eq '…' and Direction eq …`，其他 21 個範圍用 `SubRouteUID eq '…' and Direction eq …`（實測，2026-12-19）。
- 車輛到離站（RealTimeNearStop）的查法：一律 `SubRouteUID eq '…' and Direction eq …`。
- 觀察到的動態來源：屏東、宜蘭、南投、金門、連江在測試時段只看到到離站、沒有即時預估（Q20）。

其他已實測的規則（寫進 SKILL.md，給之後做即時到站用）：

- RouteUID 不能從 SubRouteUID 推出（例如 TPE157462 對到 TPE16111）。
- 回應用 `StopUID` 對回子路線站序；雙北預估到站的回傳順序不是站序。
- `PlateNumb` 是 `"-1"` 或空字串表示沒車；只有 `StopStatus` = 0 且有 `EstimateTime` 才算即時預估。
- 臺南的預估到站只回最近一台車之後的站。
- 臺北 508區(大)、新北紅26 用 RouteUID 查會多回其他變體的站：用 StopUID 與子路線站序取交集排除（Q19：共用站的預估屬於哪個變體分不出來）。

## 15. 設定項目（新增，`libs/config.json`）

階段三定案（說明與預設值以 `libs/config.json` 為準）：

| 名稱 | 內容 |
|---|---|
| `BUS_SYNC_MAX_SECONDS` | 一次 `sync` 呼叫開始超過幾秒就不再開始下一項 |
| `BUS_VERSION_CHECK_SECONDS` | 各範圍的 DataVersion 多久內查過就不再查 |
| `BUS_BUILD_MAX_DIFF_PERCENT` | 換上前各表筆數落差上限 |
| `BUS_LOG_KEEP` | 更新紀錄保留幾筆 |
| `TIME_LIMIT_BUS_BUILD` | 重建公車資料庫（含抽取）的 PHP 執行時間上限 |
| `QUERY_MIRROR_IP_TIMES` | 既有項目（公車的中間檔與清單檔也算進 mirror 次數） |

不新增目錄位置的設定（D10）。不分頁，所以沒有分頁筆數的設定（13.4）。票價的範圍與模組設定放版控的資料檔 `bus_fare.json`（8.2 節），不放 `config.json`。

## 16. agent 文件與腳本

- `server/agent/skills/bus-data/SKILL.md`：公車資料的流程、規則與已實測的事實（階段三建立）。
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
- v2 原始檔（2026-12-19 實測，Q3）：23 個範圍合計約 535 MB，RouteFare 315、Schedule 123、StopOfRoute 91、Route 5、Operator 0.1。
  範圍別：THB 約 171（其中 RouteFare 89、Schedule 62）、TAO 約 171（其中 RouteFare 159）、TPE 約 26、NWT 約 27。
- v2 最小化估算（2026-12-19 的原始檔只留查詢需要的欄位、精簡 JSON，不是 SQLite）：路線 0.4、站牌 12.0、站序 3.8、班表 10.0 MB，
  不含票價約 26 MB；票價只留全票與半票約 55 MB，合計約 81 MB。SQLite 的實際大小在階段三補上。
