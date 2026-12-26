---
name: ai-assistant
description: 前端 AI 助理（聊天圓球）的維護：後端 app_ai、給 LLM 的提示文件、操作指令表、前端執行指令、用真的 LLM 測試問句。改了網站的頁面、網址參數、表單條件、說明頁文字，或要調整助理的回答範圍、語言時照做。
---

# AI 助理

用戶在聊天室說一句話，LLM 回「一段話＋操作指令」，由網頁換頁、填表單、組網址查詢。LLM 不知道任何時刻與票價，一律讓網頁去查。

```
AssistantChat → stores/assistant.js → ai/client.js（CHANG_JSON SDK）
  → 直接連（預設）：ai/context.js 組情境 → 聊天機器人服務的 convert_to_json → LLM
  → 本站轉發：POST /txapi/app_ai/chat（libs/txapi/ai/ai.php：組提示、加金鑰、SSE）→ 聊天機器人服務 → LLM
  ← reply_chat ＋ data.steps ← ai/steps.js 檢查 → ai/plan.js 換成網址與表單值 → stores/assistant.js 執行
```

## 設定

`AI_CHAT_API_URL`（聊天機器人服務的 api.php 網址）、`AI_CHAT_SECRET` 只填在 `custom/libs/config.json` 或後臺「設定管理」，兩個都有值才啟用。
`public_info/init` 帶 `Ai` 前端才顯示圓球。前端和後端不同網域時，前端網域要在 `ALLOWED_ORIGINS`。

### 兩種連法（`AI_CHAT_DIRECT`）

| | `true` 直接連（預設） | `false` 本站轉發 |
| --- | --- | --- |
| 誰呼叫聊天機器人服務 | 瀏覽器 | 本站的 PHP（`app_ai/hello`、`app_ai/chat`） |
| 金鑰 | 不離開主機；每次送出前由 `app_ai/token` 換一張短效 token 給瀏覽器 | 不離開主機 |
| 情境、語言判斷、整理回應 | `client/src/ai/context.js` | `ai.php` 的 `aiContextText()` 等，**兩份內容相同，改一邊要改另一邊** |
| 提示文件 | `public_info/ai_prompt`（可快取，一個分頁抓一次） | 後端直接讀檔 |
| 本站的次數限制 `QUERY_AI_CHAT_*` | 管不到 | 有效 |

- 切換只改設定，重新整理網頁就生效；直接連時 `app_ai/chat` 回 50322
- **短效 token**：後端用 `AI_CHAT_SECRET` 向服務的 `issue_chat_token` 換（有效 `AI_TOKEN_SECONDS` 秒），前端每次送出都換新的（包含再試的那次）；萬一送到時已過期（`TOKEN_EXPIRED`），換一張重送一次。
  服務只在請求開始時檢查，所以回答很久也不會中途失效；token 只能對話，不能改設定、讀紀錄。`app_ai/token` 只有全站共用的每 IP 次數限制，沒有專用的
- **來源不符時給假 token**：`app_ai/token` 只有本站網頁、`ALLOWED_ORIGINS` 的網域、後臺 PAT 換得到真的；其他來源，以及沒帶來源、`null`（就算 `ALLOWED_ORIGINS` 有開放），一樣回 200，
  給格式、長度、回應時間都相仿的亂數，不呼叫服務。服務的 token 改格式時，`ai.php` 的 `AI_DECOY_TOKEN_BYTES`、`aiDecoyToken()` 要跟著改；
  本站或服務搬家後，要在正式站比一次真假的回應時間，差太多就調 `AI_DECOY_MS`（別用本機量的，網路距離不同）。
  **某個正當網域圓球出得來、每句都沒有回應、服務回 403 時，先看它有沒有在 `ALLOWED_ORIGINS`**
- 直接連的條件：聊天機器人服務要允許跨網域呼叫（CORS，含 `Authorization` 標頭）。不符合時圓球不出現
- 沒有回應或圓球不出現時，原因寫在瀏覽器主控台（`[ai] hello`、`[ai] chat`：錯誤種類、HTTP 狀態、服務的錯誤碼）；換 token 失敗的詳細原因、本站轉發時的錯誤寫在 PHP 的錯誤紀錄
- 開網頁的連線檢查只確認換得到 token，不呼叫對話，所以不佔對話的每分鐘上限（仍算一次換 token）
- **服務的每分鐘上限到了**（429 `RATE_LIMITED`，換 token 和對話都可能）：聊天室說「忙碌中，請約 N 秒後再試」（42906），不自動重試。token 和金鑰共用對話的上限，換新的不會多出額度

### 要改次數限制與上限時，改哪裡

項目、說明與預設值都在 `server/libs/config.json` 的「AI 助理」群組（以那裡為準，程式裡沒有另外的預設值）：

| 要改什麼 | 設定項目 |
| --- | --- |
| 同一 IP 短時間（每分鐘）最多幾句（只在本站轉發時有效） | `QUERY_AI_CHAT_IP_TIMES`，時間窗秒數 `QUERY_AI_CHAT_IP_SECONDS` |
| 同一 IP 一天最多幾句（只在本站轉發時有效） | `QUERY_AI_CHAT_DAY_TIMES`，時間窗秒數 `QUERY_AI_CHAT_DAY_SECONDS` |
| 一句話最多幾個字、帶幾則前面的對話 | `AI_CHAT_MESSAGE_MAX`、`AI_CHAT_HISTORY_MAX` |
| 同一 IP 短時間最多查幾次方案 | `QUERY_PLAN_IP_TIMES`，時間窗秒數 `QUERY_PLAN_IP_SECONDS`（在「查詢限制」群組） |
| 首頁旅程（`app_trip/trips`）的次數、同時幾個、公車列幾種走法與幾班、附近試幾個車站 | `QUERY_TRIPS_IP_*`、`APP_TRIPS_BUS_*`、`APP_TRIPS_STATIONS*` |
| 同一 IP 同時最多算幾個方案、太忙時請對方等幾秒 | `QUERY_PLAN_IP_RUNNING`、`QUERY_PLAN_RETRY_SECONDS` |
| 方案最多算幾秒，走路速度、找站的距離、列幾張卡片等 | `APP_PLAN_` 開頭的項目（「方案查詢」群組） |
| 等 LLM 最多幾秒、連線檢查的結果留幾秒 | `AI_CHAT_TIMEOUT`、`AI_CHAT_HELLO_SECONDS` |
| 暫時關掉助理 | `AI_CHAT_ENABLED` 設成 `false`（不必清掉金鑰） |

- **只改某一站**：在該站的 `custom/libs/config.json` 寫同名項目，或在後臺「設定管理」改（同一個檔案）。不要為了一個站去改 `libs/config.json`，更新程式時會被蓋掉
- **改所有站的預設值**：改 `server/libs/config.json` 該項目的 `default` 後 commit；已經在 `custom/` 覆蓋過的站不受影響
- 次數設 0＝不限制；後臺身分（帶 PAT）不受次數限制。限制的程式在 `libs/txapi/querylimit.php` 的 `QUERY_LIMIT_MARKS`，只有要增減限制的種類時才動

## 提示文件（`libs/txapi/ai/prompt/`）

| 檔案 | 內容 |
| --- | --- |
| `role.md` | 身分、可以回答的範圍（業務／業務以外的專業問題／閒聊／替用戶做決定）、回話語言、寫法、不能被改掉的規則 |
| `commands.md` | 操作指令表與範例。**和 `client/src/ai/steps.js` 的 `SPEC` 一起改** |
| `site.md` | 各頁面的操作位置、網站沒有的功能。改介面時一起改 |
| `about.md` | 說明頁的內容，由 `client/language/zh-TW.json` 的 `about.*` 產生，不要手改：改說明頁後跑 `node server/agent/skills/ai-assistant/scripts/build_about.mjs`（`--check` 只檢查是不是最新） |
| `schema.json` | 要 LLM 輸出的 JSON 樣子 |

情境（現在時刻、日期對照表、目前畫面、查詢結果前幾列、前面的對話、回話語言）每次送出時組（`context.js` 的 `contextText`、`ai.php` 的 `aiContextText`）；軌道車站名稱表由 `aiStationsText()` 從離線資料產生。

## 已定案的規則

- **範圍**：業務以外的專業或技術問題一律不回答內容；閒聊可以幽默聊一兩句、附和用戶，但不替用戶做決定
- **語言**：以用戶這句話的內容為主，介面語言次之，瀏覽器語言只當輔助。文字種類由程式（`langOf`、`aiLangOf`）先判斷再告訴 LLM（繁簡、中英夾雜時 LLM 自己判斷不穩定）；拉丁字母的語言由 LLM 分辨。繁體回話裡夾的簡體字由程式換回來（`replyOf`、`aiReply`）
- LLM 只給站名、路線名，代碼由前端查；找不到時顯示前端的說明，不用 LLM 事先寫的「我幫你查」
- 只知道起站時只填表單；只知道目的地時請用戶提供位置；都不拿表單的預設站去查；末班車用「隔天 03:55 前抵達」、首班車用「04:00 後出發」查
- **接著改條件（「改成下午三點」「那回程呢」）改的是畫面上的那個查詢，而且留在原來那一頁**：首頁的旅程和軌道運輸各有自己的查詢，在別的頁面時是最後看的那一個（`stores/assistant.js` 的 `onScreen`）；用戶把起訖兩端都說了、和畫面上的不同，才算新的查詢，開軌道運輸（`plan.js` 的 `isNew`）；用戶只說了一端，另一端是 LLM 照畫面寫的不算（`onScreen`、`resolve.js` 的 `saidIn`）。
  LLM 只看得到名稱：首頁選的站牌、地圖上點的位置（畫面狀態寫「選定的位置」）、台鐵還是高鐵站，由前端照名稱認回原本選的那一端（`plan.js` 的 `onScreen`、`pinned`），不重新找
- LLM 供應商瞬間限流時自動再試一次，還是失敗才回錯誤（聊天室有「重試」）

## 圓球與彈窗

- 聊天室是懸浮彈窗，電腦和手機都不做成全頁。電腦貼著離圓球最近的螢幕角落、大小依螢幕縮放（`AssistantDock.vue` 的 `WIN`），可以邊聊邊看主畫面；手機四周留 10px 淺灰半透明遮罩，點遮罩或收合鈕變回圓球
- 和網址、瀏覽紀錄無關：開關不寫 `history`，返回鍵照平常換頁。以前手機打開時多寫一筆紀錄來攔返回鍵，結果查詢途中開關聊天室會把查詢結果退掉，不要再加回來
- 展開、收合是同一段 300ms 的 CSS 動畫（`AssistantDock.vue` 的 `ai-genie-up`／`ai-genie-down`，收合倒著放），第一格和圓球重疊；系統設定減少動態效果時只淡入淡出
- 手機往下捲時圓球縮到螢幕邊緣（露出一點，仍然可以點），停下 `REST_MS` 毫秒或往上捲再出現；拖動中、顯示回覆預覽時不縮。停著時 30% 透明，看得出底下還有內容；有未讀、正在回覆、拖動或滑鼠移上去時不透明

## 等待時再說話、停止

- 一次只送一句給 LLM。等回覆時用戶又說的話先排著（虛線框），回覆完用換行合併成一次送出（`client/src/ai/queue.js`）；合起來超過 `AI_CHAT_MESSAGE_MAX` 的留到下一次，不截斷。合併成一次只算一次次數限制
- 前一句失敗時不接著送（可能是次數限制），排隊的放回輸入框
- 停止鈕：前端立刻停，還沒做的操作（換頁、查詢）不做，晚到的回覆丟掉；排隊的放回輸入框；停掉的那句標「已停止」、可以重試，之後不當成對話內容。已經做完的操作不會還原
- 本站轉發時，後端也跟著斷：PHP 要送出資料才會發現對方離線，所以等 LLM 時每 `AI_PING_SECONDS` 秒送一個註解行，斷線後一兩秒內中斷對聊天機器人服務的連線
- **直接連時，聊天機器人服務會停掉對 LLM 的呼叫**：SDK 每次請求都帶一個 `cancel_token`，按停止或逾時時另外送 `cancel_request`（同一個 `cancel_token`、送出時的那張 token）。`client.js` 的 `onRequest` 改寫內容時一定要保留 `cancel_token`，`kind` 是 `cancel` 的請求不能改寫。已經產生的內容仍會計費
- 本站轉發時沒有這個通知：服務不知道我們斷線了，那一次仍會跑完並計費。按停止的那一句都照算次數限制

## 位置、方案卡片與問答

```
「我要到台北車站」→ ask_location → 聊天室出現「取得所在位置」按鈕 → 瀏覽器授權 → 網頁代送「我現在的座標位置是 25.0136, 121.4628」
→ LLM 看前面的對話知道目的地 → trip_plan {from:"@here", to:"台北"} → 前端呼叫一次 app_trip/plan → 左右滑的方案卡片 → 點了到完整動線頁
```

- 指令：`ask_location`（要位置）、`trip_plan`（整理方案）、`ask_options`（給 2～6 個可以點的回答）。說明在 `commands.md`
- **座標由前端從對話裡讀**（`positionInText`），LLM 只寫 `@here`，不讓它抄數字。取到小數 4 位、30 分鐘內有效；一律由用戶按按鈕才定位，不會自己跳授權詢問
- **沒說起點就先問位置**：表單上的起站是用戶選過的（或已經查過）才能沿用；預設站不能拿來查，也不寫進送給 LLM 的畫面狀態（`plan.js` 的 `noOrigin`、`state.js` 的 `chosen`）
- 用戶給了位置而 LLM 沒有下查詢指令時，前端照要位置時記下的指令做（`stores/assistant.js` 的 `then`）
- **一次帶參數到位、一次回結果**：`trip_plan` 把用戶說的條件（起訖、日期、時刻、只要哪種車、偏好、最多轉幾次）寫在同一個指令，前端把站名換成站碼後呼叫一次 `GET /txapi/app_trip/plan`，結果直接變成卡片，不再送回 LLM。
  起點、終點是地標，從用戶的位置出發，要比較各種搭法，或限制轉乘次數時用；站到站、沒有這些需求時用 `rail_search` 帶用戶到查詢頁
- 挑方案在 `server/libs/txapi/app/plan.php`（參數與回應見 `/txapi` 說明的 `app_trip/plan`）；`appPlanCompute` 的資料都由 `appPlanEnv` 的函式提供，測試時換成假資料
- 規則：鐵路排前面（最早到目的地的先列），公車有直達或轉乘一次的才列；出發時刻加上走到車站的估計時間；別的車站又晚又貴又要多轉的不列
- 卡片（`client/src/ai/cards.js`）最上面是**整趟**（起點到終點）的時刻、花費時間、票價，和完整動線頁用同一份計算（`utils/trip.js` 的 `tripRows`、`tripSummary`），兩邊的數字一定一樣；下面是在哪一站上車、那一站的「建議班次」和搭法。每種搭法只列最快的一班。文字要短，時刻用大字
  - 搭法：直達寫車次或路線；轉一次寫公司與線、在哪一站轉車；轉兩次以上寫公司與線、要轉幾次
  - **推估的都要寫明**：公車、步行、捷運與輕軌推算的時刻前面加「約」（鐵路看 `DepartureSource`／`ArrivalSource`）
- **起點或目的地不是車站時**：LLM 把地點寫在 `place`（起點是 `from_place`）、它認為的車站寫在 `to`（`from`）；後端用站牌資料查地點的座標（`appPlanFindPlace`），再挑車站（`appPlanAccess`）：
  候選是最近的車站、LLM 說的車站、最近的高鐵站，各查一次到目的地的公車，沒有公車可接的不用；最後比「到站時刻＋公車時間」。最近的車站不一定最快（佛光山最近的是六塊厝，但沒有公車，左營有直達的）。
  站牌資料裡查不到時，只能用 LLM 說的車站，標明是 AI 推測的；LLM 也沒給車站就說找不到。公車沒開放時沒有站牌資料可以核對，一律標推測
  用戶不要高鐵、LLM 說的卻是高鐵站時，換成同一處的台鐵站再比（高鐵左營 → 新左營）
- **用戶明說的條件優先，沒說才用預設**（現在出發、最早到目的地的先列）：
  「幾點前要到」→ `by=arr`（下車後還要的時間先扣掉）；最便宜、少轉乘、車程短 → `prefer`；不搭高鐵、只搭區間車 → `no_hsr`、`no_express`；只搭公車、鐵路、指名高鐵 → `only`
- **沒開的公車不列**（`plan.php` 的 `appPlanCatch`、`busod.php` 的 `appBusOdRuns`）：每班火車到站後，那天還有沒有接駁公車（從地標出發則是往前看）；主要路線沒開、並列的有開就換成那一條，都沒有就當成沒有公車、只寫距離。
  判斷順序：這個方向有班表只看班表（含停駛日）→ 沒有班表看首末班 → 都沒有就照列（例如 TDX 沒給班表的哈佛快線）。接駁公車寫的分鐘只有車程；等車的時間照班表算進排序與接駁，沒有發車時刻的多算 `APP_PLAN_BUS_WAIT` 分
- **接不上的不列**（`appPlanMeet`）：起點和終點同一套規則，只是過程顛倒。從地標出發時，公車要在火車開車前到站；到地標時，下車後還要有公車，而且趕得上「幾點前要到」。有接得上的方案時，接不上的都不列。首末班車也一樣：地標的末班車是趕得上最後一班接駁公車的那班火車
- **最近的車站接不上時多試幾站**（`appPlanMore`）：從地標附近公車直接開得到的車站裡挑，離另一端比地標近的優先（沒有才試其他的），火車班次多的先，最多 `APP_PLAN_MORE_STATIONS` 個，不維護大站清單；剩下的時間不到上限的 `APP_PLAN_MORE_PERCENT`% 就不試。
  還是接不上，兩頭才都列只寫距離的方案（可以搭計程車）。例如星期五從日月潭 11:00 前到台北：車埕、高鐵台中都趕不上，改到台中車站就可以
- **不確定就標出來**（方案的 `Uncertain`，分兩級）：公車照班次資料（班表、班距或首末班）推估的，卡片用小字寫「此為預估參考」；公車沒有任何班次資料、推估的火車或捷運時刻、只知道距離、推測的車站，用紅字和驚嘆號三角形寫「實際資料可能與預測結果不同」。走路的時間不算
- **卡片只是引導，重點是進入完整動線頁**（`#/trip`，`client/src/views/TripView.vue`）：從起點到終點的步行、火車捷運、公車接在同一條時間軸，不必再點進別的畫面；同一次查詢的其他方案用上方的 tab 或左右滑切換，不必回聊天室。網址參數和 `app_trip/plan` 一樣，沒說的日期、時刻用回應的 `At` 補上，`n` 是點的那一張；結果沿用聊天時查到的，不再查一次（`stores/trip.js` 的 `remember`）。手動輸入起訖也是同一頁、同一個查詢：等很久的方案照列，不設等待上限，卡片也不解釋；整趟跨過半夜 12 點的標「跨日」（方案的 `CrossDay`）。進入完整動線頁的按鈕要明顯，是卡片上最醒目的東西
- 離最近的車站與站牌都超過 `APP_NEAREST_MAX_METERS`（`libs/config.json`，經 `public_info/init` 的 `Ai.NearestMax` 給前端）→「離任何車站都還很遠」；有站但到不了（離島）→「沒有找到方案」
- **記憶體不夠當成查不到，不調高主機的上限**：用到 `memory_limit` 的 `APP_PLAN_MEMORY_PERCENT`% 就停（`appTick`）；一次讀進太多、來不及停而用完時，PHP 會直接結束程式，由 `appPlanGuard` 在結束時補上一樣的「沒有方案」。
  多試車站時才超過時間或記憶體的，照列第一輪算好的
- 有一部分沒查成功時照列查到的，並說方案可能不完整（回應的 `Incomplete`）；一個都沒有時當成查詢失敗（50323），不說「沒有方案」。查詢都成功、只是沒有方案時是正常結果，不重試
- 算太久回 50324、同一 IP 前一個還沒算完回 42905。前端（`ai/wait.js`）：後端說等幾秒而且等得起就等完再試，否則說明原因，讓用戶按「重試」；重試只重做指令，不再問 LLM

## 測試

- `cd client && npm test`：指令檢查、連線（換 token、情境、語言、重試、忙碌、停止、SSE）、操作計畫（不連網路）
- `cd server && php agent/skills/ai-assistant/scripts/plan_test.php`：挑方案的規則（假資料，不讀離線資料、不連網路）。改了 `plan.php` 就跑
- 真的 LLM 來回：`TDX_BASE=<本機後端> TDX_PAT=<後臺 PAT> node --import ./tests/bus/_setup/register.mjs tests/ai/ask_llm.mjs`（在 `client/` 執行）。
  題目在 `client/tests/ai/questions.mjs`，每題寫明最後的網址、表單值或回話條件（有好幾種都算對時寫成陣列），站在首頁問的加 `ctx.page: 'home'`；`--only=r,b` 只跑部分、`--jobs=3` 同時幾題、`--save=檔案` 存原始回應。
  連法看後端的 `AI_CHAT_DIRECT`，和網頁相同；本機要經過 HTTP 代理才能對外時加 `NODE_USE_ENV_PROXY=1`。沒帶 PAT 會碰到次數限制。改了提示文件、指令表、`plan.js` 或 `plan.php` 之後跑一次；LLM 每次回答不同，偶爾一兩題不符合時先用 `--only` 重問幾次再判斷
