---
name: data-pipeline
description: 本站的資料更新流程：離線資料下載（TDX 同步、重建各運具的離線資料庫）、轉乘群組與里程重建（groups），以及本機新環境同步線上的離線資料（mirror），可以只跑其中一段，也可以串起來一段做完再做下一段。更新資料、排程、檢查流程或建立本機測試環境時照做。
---

# 資料更新流程（可分段、可串接）

所有程式都是 PHP：網站本身（`libs/`）與 AI 代理用的腳本（`agent/skills/*/scripts/*.php`）。腳本只需要 PHP 命令列與 curl 擴充，
透過網站的後臺 API（admin_ 開頭的 action，帶後臺 PAT）執行，所以在 AI 代理的工作區、你的電腦、或主機的排程都能跑。
站址與憑證只放環境變數：`TDX_BASE`（站址）、`TDX_PAT`（後臺 PAT；admin_ 開頭的 action 只接受 PAT）。這個站的實際站址與 PAT 存放位置見 `custom/agent/` 的私密筆記。

票價不在這個流程裡：票價是受版控的離線資料（`libs/txapi/data/rail_fare.json`），很少變動，由 AI 代理照 `agent/skills/rail-fare/SKILL.md` 更新後 commit、跟著程式部署。

## 運具（transport）

離線資料依運具分開：`rail`（軌道，`download/tdx/v2/Rail/`、`v3/Rail/` → `sqlite/rail.sqlite`）、`bus`（公車客運，`download/tdx/v2/Bus/`
→ 中間檔 `download/tdx.extract/bus/` → `sqlite/bus.sqlite`）。對照表是 `libs/txapi/transport.php` 的 `TRANSPORTS`。資料來源還是 `service=tdx`，運具用 `transport` 區分。
公車的更新規則（DataVersion、內容指紋、票價、建檔檢查）見 [bus-data](../bus-data/SKILL.md)。

- 2026-12 起 `download`、`mirror` 階段**必帶** `--transport=rail|bus|all`（API 必帶 `transport=`），沒帶就停（API 回 400）；`all` 是全部已提供的運具
- 各運具的原始檔目錄、同步標記（`download/tdx.<transport>.syncing`）、資料庫與備份分開，同步公車不會擋到鐵路、清理鐵路不會刪到公車
- `groups` 是鐵路的轉乘群組，不帶 `--transport`

## 一行指令

```
TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php agent/skills/data-pipeline/scripts/pipeline.php download --transport=rail          # 只下載鐵路
TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php agent/skills/data-pipeline/scripts/pipeline.php download --transport=bus           # 只更新公車（先查版本，有變才抓）
TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php agent/skills/data-pipeline/scripts/pipeline.php groups                             # 只重建轉乘群組與里程
TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php agent/skills/data-pipeline/scripts/pipeline.php download groups --transport=rail   # 先下載，完成後接著重建轉乘群組
TDX_BASE=https://<線上主機> TDX_PAT=<後臺 PAT> php agent/skills/data-pipeline/scripts/pipeline.php mirror --transport=all --build # 本機：同步線上的離線資料並重建本機資料庫
```

階段照寫的順序執行，前一個失敗就停下來。過程寫到 STDERR，最後一行 STDOUT 是摘要（JSON）；結束碼 0 成功、1 失敗、2 用法錯誤。舊的階段名 `learn` 照收，等於 `groups`。

| 選項 | 說明 |
| --- | --- |
| `--transport=T` | download、mirror 必帶：`rail`、`bus` 或 `all`（全部已提供的運具） |
| `--base=URL` | 網站，預設環境變數 `TDX_BASE`，再沒有用 `http://localhost` |
| `--key=PAT` | 後臺 PAT；建議用環境變數 `TDX_PAT`，不留在命令列歷史 |
| `--max-minutes=N` | 整個流程最多跑幾分鐘，預設 180；超過就停，進度留在網站上，下次接著做 |
| `--build` | mirror：同步完立刻重建本機該運具的離線資料庫（鐵路 `sqlite/rail.sqlite`，再加轉乘群組；公車 `sqlite/bus.sqlite`；不加時第一次查詢自動重建） |
| `--prune` | mirror：刪掉本機該運具目錄（鐵路是 `download/tdx/v2/Rail/`、`v3/Rail/`；公車是 `download/tdx/v2/Bus/` 與中間檔目錄 `download/tdx.extract/bus/`）裡主機清單沒有的檔案；其他運具的檔案不動 |
| `--dry-run` | mirror：只列出要下載、要刪除的檔案，不寫入 |
| `--dir=PATH` | mirror：本機資料根目錄，預設 `libs/env_path.php` 的 `appEnvPath()`（`--build` 只能用預設） |

## 階段一：離線資料下載（download）

```
重複 GET /txapi/admin_download/sync?service=tdx&transport=rail（Authorization: Bearer <PAT>）
  ├─ 每次最多抓 limit 個到期的檔案（參數，預設與上限見 download.php）；向 TDX 的呼叫受 `DOWNLOAD_MAX_PER_MINUTE`（每分鐘幾次，例如 3 次）限制、
  │  保留 `DOWNLOAD_RATE_RESERVE` 的流量餘額（都在 libs/config.json），超過就停，回應 next_in 秒後再呼叫
  ├─ 連續 3 次都有檔案失敗就停止
  └─ 運具的 remaining = 0（done）時，網站自動判斷該運具的下載檔有沒有變：
        有變 → 重建該運具的資料庫（鐵路 sqlite/rail.sqlite，等同 /txapi/admin_download_to_sqlite/build?transport=rail），_meta.built_at 更新
        沒變 → 不重建
```

- 哪些檔案、多久更新一次：`libs/txapi/download.php` 的下載清單（`/txapi/download/list?service=tdx&transport=rail` 可看）
- 公車不看存檔天數：先查各範圍的 DataVersion（一次請求算一項），版本變了才重抓，內容指紋相同就不換檔；票價只在 `category=fare` 時抓。
  全部完成時抽取有變的範圍、整份重建 `sqlite/bus.sqlite`，檢查沒過不換上（細節見 [bus-data](../bus-data/SKILL.md)）
- 只想看這次要做什麼：`sync` 加 `dry_run=1`（不向 TDX 取得）
- 只想重建資料庫：`/txapi/admin_download_to_sqlite/build?transport=rail`（後臺寫入權限）
- 換上新版時保留上兩份（`sqlite/rail_backup.sqlite`、`rail_backup_old.sqlite`）。新資料有問題時 `/txapi/admin_download_to_sqlite/rollback?transport=rail`
  換回上一版（再呼叫一次換回來）；換回後來源檔有變也不自動重建，修好資料後 `build` 才換上新版。轉乘群組不跟著換回（用 `admin_transfer` 的歷史版本）

## 本機同步線上的離線資料（mirror）

新建的本機開發環境（或 AI 代理的工作區）要和線上主機用**同一份離線資料**做查詢測試、比對時用。在本機執行，`TDX_BASE` 指向線上主機：

```
TDX_BASE=https://<線上主機> TDX_PAT=<後臺 PAT> php agent/skills/data-pipeline/scripts/pipeline.php mirror --transport=all --build
```

```
GET /txapi/admin_download/mirror?service=tdx&transport=all（Authorization: Bearer <PAT>，admin_download 讀取權限）
  ├─ 主機上已存檔的 TDX 下載檔清單：file（相對資料根目錄）、transport、size、mtime、sha1；還沒存檔的列在 missing
  └─ 本機沒有、或大小／sha1 不同的才下載：GET …/mirror?service=tdx&transport=all&path=<path>（只給既有存檔，不會讓主機向 TDX 下載、不耗額度）
       ├─ 先寫 .part，sha1 與標頭 X-Mirror-Sha1 相符才改名；mtime 設成主機的 X-Mirror-Mtime
       └─ 存到本機資料根目錄的 download/tdx/（appEnvPath()，網站根目錄的 env_path.php 可以改位置）；只接受這次運具目錄底下的路徑
--build：在本機載入網站程式，各運具跑一次資料庫的 ensure（鐵路 finderDbEnsure()、公車 busDbEnsure()），依新的來源檔重建
         sqlite/rail.sqlite、bus.sqlite（鐵路看來源檔 mtime、大小；公車看清單檔的 sha1 與中間檔的戳記，沒變就不重建）
```

主機要先升級到帶 `transport` 的版本（舊版主機不認得 `transport`，清單沒有 `transports`，`--transport=all` 會因為路徑不在運具目錄而停下）。

- 需要後臺帳號產生的 PAT（後臺「我的帳號」），角色要有 `admin_download` 的讀取權限；沒帶或錯誤回 401、沒有權限回 403
- 可以重複執行：已相同的檔案不下載，只補 mtime
- 公車另外帶中間檔（`download/tdx.extract/bus/`，本機不必重抽）與清單檔（`download/tdx.bus.manifest.json`，排在最後）；
  本機程式的中間檔格式版本和主機不同時，`--build` 由原始檔重新抽取（不打 TDX）
- 避免被頻繁 dump：主機限制同一 IP 在時間窗 `QUERY_MIRROR_IP_SECONDS` 秒內最多呼叫 mirror `QUERY_MIRROR_IP_TIMES` 次（libs/config.json，
  各站可覆蓋；例如「2 小時內 400 次」）。清單與每個檔案各算一次（全新環境＝檔案數＋1，之後只下載有變的檔案）；後臺身分也受限；
  超過回 429（錯誤代碼 42904，附 `Retry-After`）
- 只同步 TDX 下載檔。轉乘產生檔（轉乘群組、里程，`custom/libs/txapi/transfer/data/`）不同步：`--build` 時同步完立刻重建，不加時第一次查詢依新資料自動重建（還沒有群組檔時自動建立）
- 同步期間有 `download/tdx.<transport>.syncing` 標記，查詢不會用新舊混雜的資料重建離線資料庫與轉乘群組（先用現有的，同步完成才重建）；中途失敗時標記會留著，超過 `DOWNLOAD_SYNC_MARK_EXPIRE` 秒沒更新就視為放棄（libs/config.json），再執行一次 mirror 即可
- 後臺帳號、設定與私密值（`custom/`）不在同步範圍，本機自己建立

## 階段二：轉乘群組與里程重建（groups）

```
GET /txapi/admin_transfer/build_groups（Authorization: Bearer <PAT>）
  ├─ 由下載檔（TDX 捷運與臺鐵轉乘資料、車站座標）偵測轉乘連結，與 transfer_links.json 比對：只加入新的，不移除舊的
  ├─ 加上 transfer_seed.json 的人工群組、人工兩站、同站換車，產生轉乘群組與里程；人工排除（ExcludePairs）的連結刪掉
  ├─ 回應的 links.added（新加入）、links.notDetected（沒再偵測到）給人工檢查
  └─ 內容沒變就不重寫 custom/libs/txapi/transfer/data/ 的 transfer_groups.json／transfer_distance.json／transfer_links.json（有變時舊版留在 history/）
```

前後用 `GET /txapi/admin_transfer/history` 的 sha256 比對哪些產生檔有變動。轉乘加速清單（原本的 learn 演算、`transfer_accel_learned.json`）
只給舊的 `/txapi/transfer/route` 用，2026-11 隨舊查詢一起移除；主機上留下的 `transfer_accel_learned.json` 不再讀取，可以刪掉。

## 什麼時候跑哪一段

| 情況 | 指令 |
| --- | --- |
| 定期更新資料 | `download groups --transport=rail`（下載全部完成時網站就會重建鐵路資料庫與轉乘群組、連結、里程，資料沒變就不做；groups 再跑一次 build_groups，回報 `links.added`、`links.notDetected` 供人工檢查。只跑 `download`、或用後臺手動同步也不會用到舊群組：同步完成時重建，漏掉的話查詢讀群組時比對 `transfer_seed.json` 的雜湊與資料輸入簽章（產生器讀的 download 檔大小與修改時間、產生器程式、`transfer_settings.json` 的 Distance／GroupSources）也會自動重建。同步進行中（`download/tdx.rail.syncing`）查詢不重建，避免新舊資料混雜時建出的轉乘連結永久留下） |
| 改了 `transfer_seed.json`（人工轉乘群組、步行分鐘）、轉乘產生器程式或 `transfer_settings.json` 的 Distance／GroupSources | 部署即可，第一次查詢自動重建轉乘群組 |

## 排程（不需要 AI 代理）

整個流程是確定性的，可以交給主機的排程（cron），每天一次：

```
TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php /<網站根目錄>/agent/skills/data-pipeline/scripts/pipeline.php download groups --transport=rail --max-minutes=50 >> /<可寫的路徑>/pipeline.log 2>&1
TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> php /<網站根目錄>/agent/skills/data-pipeline/scripts/pipeline.php download --transport=bus --max-minutes=50 >> /<可寫的路徑>/pipeline.log 2>&1
```

公車可以每小時跑一次（版本檢查間隔 `BUS_VERSION_CHECK_SECONDS`；版本沒變時每個範圍只花一次請求）。鐵路與公車共用每分鐘的下載額度，錯開時間跑。

沒跑完的部分（下載未完）存在網站上，下次排程會接著做。AI 代理只需要看摘要或日誌，處理失敗（例如 TDX 改格式）。

groups 階段的摘要 `stages.groups.changedFiles` 列出這次有變動的產生檔（主機的 `custom/libs/txapi/transfer/data/`：群組、連結紀錄、里程）。
產生檔不進版控、佈署不會覆蓋；每次改寫前舊版留在 `history/`，轉車出問題用 `/txapi/admin_transfer/restore` 換回（`func=history` 看清單）。

## 查詢途中的重建

流程與鎖在 `libs/rebuild.php`（`rebuildOnce`），規則見 [AGENTS.md](../../../../AGENTS.md)「查詢途中會建檔的，一律用同一套流程」。
別人正在建的時候，後面的查詢怎麼做：

| 建什麼 | 什麼時候要建 | 別人正在建時 |
| --- | --- | --- |
| 鐵路資料庫 `rail.sqlite` | 沒有、來源檔變了、結構版本變了 | 只是來源檔變了：先用舊的。沒有、結構不同、缺表：等 |
| 公車資料庫 `bus.sqlite` | 同上 | 同上 |
| 轉乘群組、里程 | 人工設定、來源檔或程式變了 | 有舊的就先用；鐵路資料庫正在重建時也先用舊的，等新的資料庫好了再產生 |
| 公車路網檔 `app_bus_net.bin` | 沒有、和現在的公車資料庫對不上、要查的公車不在裡面 | 一律等（約 3 秒）：舊的路網和新的資料庫對不起來 |
| 平均班距、行駛分鐘表、車站座標、整列車 | 沒有、來源變了 | 一律等（不到 1 秒）；等太久或寫不進去就自己算這一次的 |

- 鎖用 flock：建到一半當掉、逾時被中斷，系統會自動放開，下一個人接手
- 一律先寫暫存檔、寫完整了再換名，正在讀的人不會讀到一半的
- 每種查詢各自一份的結果快取（`app_routes/`、轉打 TDX 的快取）不用這個流程：重算只影響那一個查詢
- 測試：`php server/agent/skills/data-pipeline/scripts/rebuild_test.php`

## 腳本一覽（都是 PHP 命令列）

| 腳本 | 用途 |
| --- | --- |
| `data-pipeline/scripts/pipeline.php` | 本流程：download、groups、mirror，可分可串 |
| `data-pipeline/scripts/rebuild_test.php` | 測試查詢途中重建的共同流程（同時多人只建一次、先用舊的、等太久、當掉後接手），並檢查沒有別處自己寫鎖 |
| `data-pipeline/scripts/client.php` | 共用的網站 HTTP 用戶端（`TdxSite`），其他腳本 require 它 |
| `rail-transfer/scripts/build_hanzi.php` | 車站搜尋的漢字字典（`libs/txapi/transfer/data/hanzi_pinyin.json`），由 Unicode Unihan 產生；很少需要重跑（func=stations 回應有 `missingChars` 時） |
| `metro-travel-time/scripts/s2s_to_offsets.php` | 獨立重算 TDX S2STravelTime 的儲存型態與路線站距表，交叉比對 API |
| `rail-travel-time/scripts/timetable_matrix.php` | 獨立由車站時刻表串車推算起訖矩陣，交叉比對 API |

後兩支是刻意不載入 `libs/` 的獨立重寫版，和網站的實作互相驗證；2026-10 由 Python 改寫成 PHP，輸出與原版逐筆相同。
