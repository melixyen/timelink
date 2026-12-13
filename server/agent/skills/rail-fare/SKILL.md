---
name: rail-fare
description: 軌道票價離線資料（libs/txapi/data/rail_fare.json，受版控）的維護：用 fare_build.mjs 經由本站 /api/ 向 TDX 下載各系統起迄站票價、拆解驗證、封裝，檢查後 commit。票價改版、要加系統或改格式時照做。
---

# 軌道票價（離線資料，受版控）

票價很少變動（多年一次），所以不放在主機排程的離線資料下載裡，而是由 AI 代理照這份流程產生 `libs/txapi/data/rail_fare.json` 後 commit，
跟著 `libs/` 部署。檔案格式、票價鍵、查詢方式在同目錄的 `libs/txapi/data/rail_fare.md`。

原則：

- 只收全票（TicketType 1 一般票／單程、FareClass 1 成人）
- 票價只用 TDX 給的值，不推算、不用公式補；同一組起迄、同一等級出現兩種價格就停下來，不取其一
- 這是 AGENTS.md「不自己向 TDX 下載」的唯一例外：經由本站 `/api/` 轉發（用本站金鑰、受本站流量限制），不直接打 TDX

## 什麼時候更新

- 臺鐵、高鐵、各捷運公告調整票價（以生效日為準，生效後 TDX 更新了再跑）
- TDX 出現新車種代碼（工具會停下來報「對照表沒有的車種」）
- 要新增系統、改格式

## 執行

需要本站網址（環境變數 `TDX_BASE`，由 Melix 在對話開頭提供，不寫進任何檔案）。`/api/` 會檢查來源網域：工具預設送 `Origin: <TDX_BASE>`，
本站自己的網域要在 `ALLOWED_ORIGINS` 裡（不在時回 403，改用 `--origin=` 指定名單內的網域）。

```bash
TDX_BASE=https://<本站> node server/agent/skills/rail-fare/scripts/fare_build.mjs          # 下載＋封裝
TDX_BASE=https://<本站> node server/agent/skills/rail-fare/scripts/fare_build.mjs fetch    # 只下載
node server/agent/skills/rail-fare/scripts/fare_build.mjs build                             # 只用已下載的原始檔封裝
```

| 選項 | 說明 |
| --- | --- |
| `--base=URL` | 本站網址，預設 `TDX_BASE` |
| `--origin=URL` | 送給 `/api/` 的 Origin，預設與 base 相同 |
| `--tmp=DIR` | 原始檔暫存目錄，預設 `<系統暫存目錄>/timelink-rail-fare` |
| `--out=FILE` | 產物，預設 `server/libs/txapi/data/rail_fare.json` |
| `--only=TRA,THSR` | 只下載這些系統（補抓失敗的系統用） |
| `--refetch` | 暫存目錄已有原始檔也重新下載 |
| `--interval=N` | 兩次下載至少隔幾秒，預設 21（本站呼叫 TDX 每分鐘最多 3 次） |
| `--keep` | 成功後保留暫存目錄 |

過程寫到 STDERR，最後一行 STDOUT 是摘要 JSON；結束碼 0 成功、1 失敗、2 參數錯誤。

### 原始檔與暫存目錄

- 原始回應只放暫存目錄（不進 repo、不放 `download/`）。臺鐵整包是 `.json.gz` 附件，解壓後約數百 MB，工具串流解壓、逐筆解析，不整包載入記憶體
- **封裝成功就刪除暫存目錄**；失敗時保留，修正後再執行會接著用、不重複下載（不需要時直接刪掉）
- 下載共 12 次呼叫（臺鐵、高鐵、8 個捷運輕軌系統、貓空纜車、阿里山林業鐵路），約 4 分鐘。被限流（429）會依 `Retry-After` 等一次再試
- 2026-12-13 實測：臺鐵整包壓縮 16.5 MB、解壓 659 MB（103 萬筆，超過 Node 單一字串上限，所以一定要串流），經由 `/api/` 下載 4.6 秒；封裝約 8 秒，產物 431 KB（gzip 159 KB）
- 同一站（起站＝迄站）的紀錄不收：臺鐵的環島票、捷運的同站進出

## 驗證（commit 前）

工具會自動停下來的情況：

- 同一組起迄、同一等級有兩種價格（臺鐵不同車種合併成同一等級時也檢查）
- 臺鐵出現對照表沒有的車種（在 `fare_build.mjs` 的 `TRA_TIER_OF` 補上，附官方依據）
- 臺鐵同一組起迄兩個方向距離相同（無法判斷短的一側）
- 原始檔不完整（gzip 截斷、JSON 不完整）

人工看報告：

1. 每個系統的筆數：和工具裡的參考筆數（2026-12-13 實際下載）差很多時，先確認是不是被截斷（TDX 的 `$top`）；「任兩站」的覆蓋情形和上一版差很多時也要查
2. 臺鐵的 keys：有沒有 `E2`（EMU3000 騰雲座艙）；`cabins` 只有 `[1]` 時代表 TDX 沒給商務座價格
3. 「與上一版比較」：哪些系統、多少組起迄改價。和公告的調整範圍對得上才 commit
4. `git diff libs/txapi/data/rail_fare.json`：矩陣一行一個起站，看得出是哪些起站變了
5. 抽查幾組：`/txapi/app_trip/fare?from=…&to=…` 對照各營運單位網站的票價

## 已知限制

- `/api/` 轉發把整個回應讀進記憶體、逾時是 `HTTP_TIMEOUT`（預設 30 秒）。臺鐵整包太大而逾時時，在後臺「設定管理」暫時調高 `HTTP_TIMEOUT` 再跑 `--only=TRA`，跑完改回
- 轉乘優惠、電子票證折扣、優待票 TDX 沒有完整提供，不收
- 臺鐵兩個方向只留短的一側（Melix 2026-12 決定）：繞東部的直達車實際票價可能較高，整合到路由時要注意

## 腳本

| 腳本 | 用途 |
| --- | --- |
| `scripts/fare_build.mjs` | 下載、拆解、驗證、封裝（Node.js 22，只用內建模組） |
