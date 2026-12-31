# AGENTS.md

給 AI 代理（Claude Code、Codex 等）的入口。開發規則、已定案的設計決策與要先讀的文件在 [README.md](README.md) 的「開發接續」一節，
agent 資料夾的規則與 skills 在 [server/agent/README.md](server/agent/README.md)。這是公開 repo：站址、PAT、密碼不寫在這裡，
由 Melix 在對話開頭提供，只放環境變數。

## 開發規範：每次改動 code，都要檢查 AI 助理有沒有同步

聊天圓球的 LLM 只知道參考文件寫的事，也只能用指令表裡的指令操作網頁。程式改了、這兩邊沒跟著改，助理就會教錯步驟、開錯頁，而且不會有任何錯誤訊息。
所以**改完 code、commit 之前，一定要逐項對照下表**，確認過不受影響才可以不改：

| 這次改到 | 要檢查、一起改的 |
| --- | --- |
| 頁面、導航、路由、按鈕名稱與位置、操作步驟、手機和電腦的差別 | 參考文件 `server/libs/txapi/ai/prompt/site.md` |
| 說明頁的文字（`client/language/*.json` 的 `about.*`）、按鈕在各語言的字 | 跑 `node server/agent/skills/ai-assistant/scripts/build_about.mjs` 重新產生 `prompt/about.md`，不要手改 |
| 新增、改名、拿掉功能；查詢條件、可以選的值、網址參數 | 三處一起改：指令說明 `prompt/commands.md`、指令表 `client/src/ai/steps.js` 的 `SPEC`、把指令變成網頁動作的 `client/src/ai/plan.js` |
| 頁面名稱、送給 LLM 的目前畫面與查詢結果 | `client/src/ai/state.js`、`client/src/ai/context.js`，以及內容相同的 `server/libs/txapi/ai/ai.php` |
| 助理可以回答的範圍、回話語言與寫法 | `prompt/role.md` |

- 參考文件照**現在的畫面**寫：按鈕、分頁、欄位用畫面上的字，手機和電腦不同就分開寫；拿掉的功能不能留在文件裡
- 改到參考文件或指令時：先 `cd client && npm test`，並檢查內容合不合理；新的頁面或指令要補題目（`client/tests/ai/questions.mjs`）
- **跑測試題之前一定要先問過開發者，不要自己決定**：不論是問真的 LLM 服務，或由 AI 代理自己作答，都會消耗 token。問的時候寫明要用哪一種、跑哪些題、總共幾題（重問的也算），題數每次都要開發者確認，上次同意的不能沿用；一題最多兩句話（只問一句，或助理反問後用戶再回一句）；同意後才跑，和改之前比，答對的題數不能變少
- 回報時寫明參考文件和指令改了哪些，或是檢查過不用改
- 做法與測試指令：[server/agent/skills/ai-assistant/SKILL.md](server/agent/skills/ai-assistant/SKILL.md)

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

## 用戶要增刪例假日（國定假日、補假）

用後臺 PAT 直接連線操作線上的後臺，不改程式也不用部署。指令、錯誤碼與日期要以什麼為準：
[server/agent/skills/holiday/SKILL.md](server/agent/skills/holiday/SKILL.md)。

## 查詢途中會建檔的，一律用同一套流程

離線資料庫、轉乘群組、公車路網檔、整理好的小檔，都可能在查詢途中才建（第一次用到、來源變了）。這種地方一律用
`server/libs/rebuild.php` 的 `rebuildOnce()`（只存一份整理結果的小檔用 `rebuildCache()`），**不要自己寫鎖、不要直接寫檔**：

- 同時只有一個人建。後面的人看到有人在建就不再建：舊的完整滿足這次要查的就先用舊的，不行才等，最多 `REBUILD_WAIT_SECONDS` 秒，超過回 503（50325）；方案查詢（`appPlanTry` 記下的失敗）只有一個方案都沒有時才回，用 `appPlanFailure()` 判斷
- 舊的能不能先用由各處判斷（`old`）。判斷不了、或舊的和別的資料對不起來時，不給 `old`，一律等
- 更新資料的一方（後臺同步、手動重建、`mirror --build`）要的是新的：不用舊的，排隊等到輪到自己
- 新增或改到這種地方後，跑 `php server/agent/skills/data-pipeline/scripts/rebuild_test.php`；它也會檢查有沒有別處自己寫鎖或直接寫檔

目前有哪些、各自怎麼判斷：[server/agent/skills/data-pipeline/SKILL.md](server/agent/skills/data-pipeline/SKILL.md)「查詢途中的重建」

## 要改次數限制、上限、逾時這類數值

所有可調的數值都在 `server/libs/config.json`（每項有分組、說明與預設值）；某一站要用不同的值時寫在該站的 `custom/libs/config.json` 或後臺「設定管理」，不改程式。
AI 助理（聊天圓球）的每分鐘與每日次數是 `QUERY_AI_CHAT_IP_TIMES`、`QUERY_AI_CHAT_DAY_TIMES`，對照表見
[server/agent/skills/ai-assistant/SKILL.md](server/agent/skills/ai-assistant/SKILL.md)「要改次數限制與上限時，改哪裡」。
