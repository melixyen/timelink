# AGENTS.md

給 AI 代理（Claude Code、Codex 等）的入口。開發規則、已定案的設計決策與要先讀的文件在 [README.md](README.md) 的「開發接續」一節，
agent 資料夾的規則與 skills 在 [server/agent/README.md](server/agent/README.md)。這是公開 repo：站址、PAT、密碼不寫在這裡，
由 Melix 在對話開頭提供，只放環境變數。

## 本機環境同步線上的離線資料（查詢測試、比對前先做）

新建的本機開發環境（或 AI 代理的工作區）沒有 TDX 離線資料，路由與時刻表查詢跑不起來。不要自己向 TDX 下載：
用後臺 PAT 從線上主機鏡像已存檔的資料，本機就和線上用同一份資料。

```bash
export TDX_BASE=https://<線上主機>     # 站址由 Melix 提供
export TDX_PAT=<後臺 PAT>              # 後臺帳號「我的帳號」產生的 PAT，角色要有 admin_download 讀取權限
php server/agent/skills/data-pipeline/scripts/pipeline.php mirror --transport=all --build
```

- 會做什麼：讀 `GET /txapi/admin_download/mirror?service=tdx&transport=all`（帶 `Authorization: Bearer <PAT>`）的清單，本機沒有或內容不同（大小、sha1）的檔案才下載，
  驗證 sha1、mtime 設成和主機一樣，存到本機資料根目錄的 `download/tdx/`；`--build` 接著重建本機各運具的離線資料庫（鐵路 `sqlite/rail.sqlite`）與轉乘群組
- `--transport` 必帶：`rail`、`bus` 或 `all`（全部已提供的運具；對照表在 `server/libs/txapi/transport.php`）。離線資料的 API 也一律要帶 `transport=`，沒帶回 400
- 資料根目錄預設是 `server/`；要放到別處，在 `server/env_path.php`（不進版控）回傳路徑，見 README「資料目錄的位置」
- 可以重複執行（資料有更新時再跑一次就同步）；`--prune` 刪掉主機已不再有的舊檔
- 主機限制同一 IP 在一段時間內最多呼叫 mirror 幾次（避免被頻繁 dump；PAT 也受限）：時間窗秒數 `QUERY_MIRROR_IP_SECONDS`、次數 `QUERY_MIRROR_IP_TIMES`，
  實際值看 `server/libs/config.json`（預設值；各站在 `custom/libs/config.json` 或後臺「設定管理」覆蓋），例如「2 小時內 400 次」。清單與每個檔案各算一次，全新環境同步一次＝下載清單的檔案數＋1。
  不要反覆執行；超過回 429，回應會說還要等幾秒
- 只讀主機既有存檔，不會讓主機向 TDX 下載、不耗 TDX 額度；沒帶 PAT 或錯誤回 401，沒有權限回 403
- 不同步的：轉乘產生檔（`--build` 時同步完立刻重建，不加時第一次查詢依新資料自動重建）、`custom/` 的設定與後臺帳號
- 細節：[server/agent/skills/data-pipeline/SKILL.md](server/agent/skills/data-pipeline/SKILL.md)「本機同步線上的離線資料」；API 說明在網站的 `/txapi/download/help`

例外：票價（`server/libs/txapi/data/rail_fare.json`，受版控）由 AI 代理經由本站 `/api/` 下載、封裝後 commit，需要 `TDX_BASE`；流程在
[server/agent/skills/rail-fare/SKILL.md](server/agent/skills/rail-fare/SKILL.md)。票價很少變動，只在票價改版時跑，不要反覆執行。

查詢測試可以不經網頁伺服器，直接在命令列載入 `server/libs/` 呼叫函式（例如 `appCoreRoutes`、`appTripJourneys`）。

## 要改次數限制、上限、逾時這類數值

所有可調的數值都在 `server/libs/config.json`（每項有分組、說明與預設值）；某一站要用不同的值時寫在該站的 `custom/libs/config.json` 或後臺「設定管理」，不改程式。
AI 助理（聊天圓球）的每分鐘與每日次數是 `QUERY_AI_CHAT_IP_TIMES`、`QUERY_AI_CHAT_DAY_TIMES`，對照表見
[server/agent/skills/ai-assistant/SKILL.md](server/agent/skills/ai-assistant/SKILL.md)「要改次數限制與上限時，改哪裡」。
