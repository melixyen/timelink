# agent/

給 AI 代理操作本站用的通則：演算法與資料規則（skills）、開發與驗證用的腳本。進版控、內容公開，
所以**只寫通則，不寫這個站的站址、主機特性、密碼、PAT**。

## 開始前：先讀私密筆記

這個站自己的細節放在主機的 `custom/agent/`（不進版控、禁止網址存取、隨 custom/ 備份）：站址、主機與部署方式、
後臺帳號與 PAT 的存放位置、排程等。操作本站前先讀那裡的 `README.md`；學到新的主機細節（例如主機的限制、部署注意事項）
也寫回 `custom/agent/`，不要寫進這個資料夾。

## 後臺 API（admin_ 開頭的 action）

需要後臺身分的操作一律是 `/txapi/admin_…`，帶 `Authorization: Bearer <PAT>`（主機拿掉 Authorization 時改用 `X-Admin-Token`）。
PAT 在後臺頁面（網址見 custom/agent/README.md）登入後的「我的帳號」產生，權限跟著帳號的角色；不接受其他任何密碼。
完整清單見 `/txapi/readme` 的「後臺」一節。腳本統一讀環境變數：`TDX_BASE`（站址）、`TDX_PAT`（後臺 PAT）。

## 線上 agent 的查詢指引（網站提供）

連到網站的 AI agent 讀不到這個資料夾（網址一律交給 index.php），所以「用自然語言查路線、班次」的指引由網站直接輸出：
`/txapi/readme/agent`（同一份也在 `/llms.txt`；根路徑 `/` 的 `agent_guide`、`hint` 與 `/txapi/readme` 開頭都指過去）。
內容在 `libs/txapi/agentguide.php`：站名解析、意圖與參數對照、怎麼讀結果、資料限制、查詢次數；第九節是公車、客運、國道客運幹線與景點（`app_trip/trips`、`public_bus_*`）。**改查詢 API 的參數或回應欄位時一起改**；
只寫公開查詢的用法，數值即時讀設定，不寫站址以外的主機細節、金鑰或 PAT。

車站與路線代碼表（給 LLM 放進 prompt，不必呼叫搜尋就能把站名換成 StationUID）：`/txapi/readme/stations`（`lang=zh|en|both`、`system=`），
`/llms-full.txt`＝指引＋代碼表。由 `docsStationCatalog()` 每次依目前的離線資料組出（finder 的車站與路線站序、轉乘群組檔、
`transfer_settings.json` 的 `Search.Aliases`（`En` 是英文說法，只列在代碼表）、`transfer_route_rules.json` 的別名站），只列站碼與站名；不在任何路線上的車站不列。
另外自動列出「同名、不同地點的車站」（站名相同卻不在同一個轉乘群組，例如臺鐵左營與高鐵左營、臺鐵新竹與高鐵新竹），避免 LLM 選到不能步行轉乘的同名站。
指引裡舉例的站碼要在代碼表裡（改範例時確認）。改了指引、代碼表或查詢 API 的參數後跑自然語言查詢測試 `node skills/rail-transfer/scripts/nl_query_test/run.js`（`tests/nl_cases.json` 的 108 句多國語言，只看組出的參數合法、符合語意，不看查詢結果；見該目錄 README.md）。

站名解析一律由 LLM 讀代碼表判斷（使用者 2026-12 決定）：指引與代碼表都明確要求 AI agent **不要用 `public_station/search` 解析站名**。
站名搜尋只比對字串、不懂「高鐵」「火車站」「捷運」等語意，是給網站搜尋框用的；不要為了讓 agent 好用而在指引裡加回搜尋的用法。

## skills/

每個 skill 一個資料夾，`SKILL.md` 為操作說明（開頭 YAML：`name`、`description`），輔助程式放在 `scripts/`。腳本語言：線上要能直接執行的用 PHP 命令列（與網站同語言）；開發中的測試驗證、或存取資料後要 commit 進 repo 的用 Node.js（不用套件）。
這條規則只管**新寫的**腳本（2026-12 起）：在這之前寫好的 PHP 開發工具（`skills/rail-transfer/scripts/route_regression.php`、`claude/compare/`、
`build_hanzi.php`、`build_route_rules.php`、`s2s_to_offsets.php`、`timetable_matrix.php` 等）維持 PHP，修改時沿用原語言，不要改寫成 Node.js。

| skill | 用途 |
| --- | --- |
| [ai-assistant](skills/ai-assistant/SKILL.md) | 前端的 AI 助理（聊天圓球）：後端 `app_ai` 與提示文件、操作指令表、前端怎麼把指令變成換頁與填表單、測試題（`client/tests/ai/`，會消耗 token，跑之前先問開發者）；改說明頁文字後重建提示文件 `scripts/build_about.mjs`（Node.js） |
| [bus-data](skills/bus-data/SKILL.md) | 公車客運離線資料：下載（DataVersion、內容指紋、票價只在指定時抓）、抽取中間檔、建 `sqlite/bus.sqlite` 與檢查、換回；票價模組與設定檔 `bus_fare.json`；查詢 API `public_bus_*` 與票價計算規則；開發規格 `DEV_SPEC_BUS_INITIAL.md`、驗證腳本 `scripts/verify.mjs`、驗收腳本 `scripts/query_check.mjs`、`scripts/transport_check.mjs`（運具開放與關閉；Node.js）、本機回歸 `scripts/local_check.php`；後臺「離線資料」頁與運具開關 |
| [data-pipeline](skills/data-pipeline/SKILL.md) | 資料更新流程：離線資料下載（TDX 同步、重建各運具的資料庫，`--transport` 必帶）與轉乘群組、里程重建，可分段或串接執行；本機新環境同步線上的離線資料（`mirror`）；腳本 `scripts/pipeline.php`，排程方式 |
| [holiday](skills/holiday/SKILL.md) | 例假日：用後臺 PAT 直接連線查詢、新增、修改、刪除年度節日（`admin_holiday`），不必開後臺頁面 |
| [metro-travel-time](skills/metro-travel-time/SKILL.md) | 捷運站間行駛時間（TDX S2STravelTime）存成路線站距表或原始起訖矩陣；獨立驗證腳本 `scripts/s2s_to_offsets.php` |
| [rail-travel-time](skills/rail-travel-time/SKILL.md) | 各營運公司、各路線的起訖時刻與站間行駛時間：擁有的資料種類（列車時刻表、車站時刻表、路線站間行駛時間、兩站間行駛時間矩陣、營運班距）、取得方法的優先順序（真實 → 真實加推算 → 完全推算）與計算、推算方法；更新資料、新增車站時照做 |
| [rail-fare](skills/rail-fare/SKILL.md) | 軌道票價離線資料（`libs/txapi/data/rail_fare.json`，受版控）：經由本站 `/api/` 下載 TDX 起迄站票價、拆解驗證、封裝後 commit；腳本 `scripts/fare_build.mjs`（Node.js） |
| [rail-transfer](skills/rail-transfer/SKILL.md) | 軌道轉乘：轉乘群組 TransferGroup 的產生與更新、路網結構搜尋、RAPTOR 時刻表轉乘查詢、固定路由組合的前後班次（func=follow）、車站搜尋（func=stations；字典腳本 `scripts/build_hanzi.php`），以及 railtime／rocptx 轉乘演算法的對照 |

## claude/

Claude 自己的比對工具、基準資料與重建指引（railtime 比對、高雄／北北基桃基準、效能基準），見 [claude/README.md](claude/README.md)。
改找路演算法或規則後，除了 rail-transfer 的回歸測試，也照那份指引跑比對。

## 網站目錄

在 git repo 裡，下面這些都在 `server/` 底下（`server/` 的內容＝網站根目錄，checkout 後可以目錄對目錄覆蓋到主機）；
`client/` 是查詢網站（只透過公開的 `/txapi/` 與本站溝通），說明見 repo 的 `client/README.md`。

程式、通用資料、私密資料分開存放：

| 位置 | 內容 | 版控 |
| --- | --- | --- |
| `libs/` | 程式、`libs/config.json` 設定項目與預設值、`libs/txapi/transfer/data/` 人工維護的轉乘輸入與漢字字典、`libs/txapi/transfer/data/transfer_regions.json` 生活圈車站表（找路的幹線規則）、`libs/txapi/data/name_supplements.json` 補充名稱（靜態資料缺的語言，輸出前由 `libs/txapi/names.php` 的 `txapiName()` 補上）、`libs/html/panel/` 公開面板、`libs/html/admin_panel/` 後臺 | 是 |
| `.htaccess`、`index.php` | 入口 | 是 |
| `agent/` | 本資料夾：AI 代理的通則與腳本（`agent/claude/` 是 Claude 的工具與資料） | 是 |
| `custom/libs/config.json` | 這個站的設定與私密值（金鑰、APP_SECRET_KEY、開放網域、SITE_HOST）；只放要覆蓋預設值的項目 | 否 |
| `custom/libs/txapi/transfer/data/` | 用離線資料算出的轉乘產生檔（群組、連結紀錄、里程）與 `history/` 舊版 | 否 |
| `custom/libs/txapi/admin/admin.sqlite` | 後臺帳號、角色權限、登入紀錄、PAT（表一律 `admin_` 開頭） | 否 |
| `custom/agent/` | 私密的主機維護筆記 | 否 |
| `download/tdx/`、`sqlite/` | TDX 下載檔（依運具分目錄：`v2/Rail/`、`v3/Rail/`、`v2/Bus/`）、各運具的離線資料庫（`sqlite/rail.sqlite`、`bus.sqlite` 與兩份備份）與快取；運具對照表在 `libs/txapi/transport.php`，離線資料的 API 一律帶 `transport=` | 否 |
| `download/tdx_proxy_files/` | 快取類暫存（token、TDX 快取、查詢次數、分析進度），丟了會自己重建 | 否 |

`custom/`、`download/`、`sqlite/` 都在「資料根目錄」底下，預設＝網站根目錄；網站根目錄放 `env_path.php`（不進版控）可以改到別處，程式一律用 `libs/env_path.php` 的 `appEnvPath()` 組路徑，不要再寫死 `__DIR__ . '/../sqlite'` 這類路徑（用法見 repo 根目錄 `README.md`「資料目錄的位置」）。
放在網站根目錄時都禁止網址存取。重新佈署程式只換 `libs/`、`.htaccess`、`index.php`（與 `agent/`），其他都不動；
產生檔在 `custom/`，佈署不會覆蓋。
