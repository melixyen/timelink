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
| 方案卡片與首頁旅程（`app_trip/trips`）的次數、同時幾個、公車列幾種走法與幾班、附近試幾個車站 | `QUERY_TRIPS_IP_*`、`APP_TRIPS_BUS_*`、`APP_TRIPS_STATIONS*` |
| 慢慢退場的 `app_trip/plan`：次數、同時幾個、太忙時請對方等幾秒 | `QUERY_PLAN_IP_*`、`QUERY_PLAN_RETRY_SECONDS` |
| 同名的地點怎麼挑：生活圈、距離、車站、站牌數、縣市可能性各加扣幾分 | `APP_PLACE_` 開頭的項目（「方案查詢」群組） |
| 方案最多算幾秒，走路速度、找站的距離等（旅程也用） | `APP_PLAN_` 開頭的項目（「方案查詢」群組） |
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
| `about.md` | 說明頁的內容，由 `client/language/zh-TW.json` 的 `about.*` 產生，不要手改：改說明頁後跑 `node server/agent/skills/ai-assistant/scripts/build_about.mjs`（`--check` 只檢查是不是最新）。最後一節「按鈕名稱對照」是各語言介面上的按鈕字，也由語言檔產生；會教用戶按的按鈕改名、新增時，改 `build_about.mjs` 的 `BUTTONS` |
| `schema.json` | 要 LLM 輸出的 JSON 樣子 |

情境（現在時刻、日期對照表、目前畫面、查詢結果前幾列、前面的對話、回話語言）每次送出時組（`context.js` 的 `contextText`、`ai.php` 的 `aiContextText`）；軌道車站名稱表由 `aiStationsText()` 從離線資料產生。

## 已定案的規則

- **範圍**：業務以外的專業或技術問題一律不回答內容；閒聊可以幽默聊一兩句、附和用戶，但不替用戶做決定。補票、罰款、申訴、遺失物請用戶洽營運機關，不代為回答（Melix 2026-12-28）
- **語言**：以用戶這句話的內容為主，介面語言次之，瀏覽器語言只當輔助。文字種類由程式（`langOf`、`aiLangOf`）先判斷再告訴 LLM（繁簡、中英夾雜時 LLM 自己判斷不穩定）；拉丁字母的語言由 LLM 分辨。中英夾雜時看句子主體：英文詞比漢字多，但有中文的語法用字（從、去、要、明天…，`CHINESE_BODY`、`AI_CHINESE_BODY`，兩份相同）就算中文，沒有時漢字只是站名。繁體回話裡夾的簡體字由程式換回來（`replyOf`、`aiReply`）
- **外國旅客**：LLM 對韓文、泰文、越南文的地名常認錯，常見的列在 `commands.md`「用外文或簡體字說的地名」，發現認錯的補在那裡。指令裡的簡體字由程式換成繁體（`plan.js` 的 `inTraditional`，字表是 `context.js` 的 `HANS`、`HANT`，`ai.php` 有同一份，繁體也會寫的字不要放）；日文回話夾的簡體字、寫成「円」「원」的票價也由程式改（`replyOf`、`aiReply`）
- 只搭火車（`only: rail`）去沒有車站的地方：公車只用來接到那裡，火車那一端和兩班火車之間不夾客運，只有這種走法時才列；問「幾點前要到」時，已經開走的不列
- LLM 只給站名、路線名，代碼由前端查；找不到時顯示前端的說明，不用 LLM 事先寫的「我幫你查」
- 只知道起站時只填表單；只知道目的地時請用戶提供位置；都不拿表單的預設站去查；首班車、末班車用 `trips` 的 `first=1`、`last=1` 查（表單值 `day`，`week` 是問的那個營運日；半夜 04:00 前問今天的末班車是前一天），小卡和打開的首頁（網址 `day=last`）是同一個查詢；只找得到沒有班次資料的公車時（`meta.no_schedule`）小卡下面說明時刻是假設的。
  軌道運輸那一頁（`/search`，用戶正在看它的結果時才會改到）沒有首末班，照舊換成「隔天 03:55 前抵達」「04:00 後出發」（`plan.js` 的 `clockOf`）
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
→ LLM 看前面的對話知道目的地 → trip_plan {from:"@here", to:"台北"} → 前端查一次旅程（app_trip/trips）→ 左右滑的方案卡片 → 點了在旅程（首頁）打開那個方案
```

- 指令：`ask_location`（要位置）、`trip_plan`（所有起訖問題，見下一條）、`ask_options`（給 2～6 個可以點的回答）。說明在 `commands.md`
- **起訖問題只有 `trip_plan` 一個指令**：不管說的是鐵路、高鐵、捷運、公車還是沒說，都先在聊天室列卡片，點了才開旅程（`plan.js` 的 `planTrip`）。不列卡片的只有三種：
  - 畫面上已經有查詢結果，用戶接著改條件（「改成下午三點」「那回程呢」）→ 直接改那一頁（旅程或軌道運輸）。剛列完卡片、還沒點開時沒有那一頁，改的是卡片那次的條件，重新列一次（`env.planned`）
  - 看一段時間的所有班次（`mode:research`）→ 直接開旅程
  - 只填表單先不查（`submit:false`）→ 直接開旅程，填好等用戶按
- **說的是哪個縣市，由 LLM 回可能性**：`commands.md` 有縣市代碼表，LLM 依整句話替起點、終點（`from_area`、`to_area`）和站牌（`bus_stop` 的 `area`）回每個縣市 0～1 的可能性，最多 5 個（`steps.js` 的 `area` 檢查）。
  只用來加分和排序，不排除別的縣市，因為 LLM 會判斷錯：
  - 起訖：換成 `app_trip/trips` 的 `*_scope`，由後端 `server/libs/txapi/app/place.php` 挑（同一個生活圈、兩端的距離、有沒有車站、站牌多不多一起算分，分數在 `APP_PLACE_*`）。所以同名的車站（`isAmbiguous`）和帶了可能性的都把**站名**送去後端，不在前端先選一個。
    夜市、老街這類景點常要用簡稱去找（「士林夜市」→「士林」），很多地方都有：別的生活圈有一個有名得多的（`APP_PLACE_KNOWN`）、簡稱只在站名的括號裡，或在站名中間又離另一端超過 `APP_PLACE_NEAR_KM`，就不加同一個生活圈的分
  - 找站牌：可能性高的縣市排前面，其他縣市照樣列在後面（`public_bus_stop/search` 的 `first`、公車客運頁網址的 `c`）；`SURE` 以上時只看那個縣市的，剛好一筆就直接打開那個站牌
- **座標由前端從對話裡讀**（`positionInText`），LLM 只寫 `@here`，不讓它抄數字。取到小數 4 位、30 分鐘內有效；一律由用戶按按鈕才定位，不會自己跳授權詢問
- **沒說起點就先問位置**：表單上的起站是用戶選過的（或已經查過）才能沿用；預設站不能拿來查，也不寫進送給 LLM 的畫面狀態（`state.js` 的 `chosen`）
- 用戶給了位置而 LLM 沒有下查詢指令時，前端照要位置時記下的指令做（`stores/assistant.js` 的 `then`）
- **一次帶參數到位、一次回結果**：`trip_plan` 把用戶說的條件（起訖、日期、時刻、只要哪種車、偏好、最多轉幾次）寫在同一個指令，前端（`plan.js` 的 `askTrip`）換成首頁旅程的表單值，用旅程自己的查詢（`stores/tripSearch.js` 的 `look` → `GET /txapi/app_trip/trips`）查，結果直接變成卡片，不再送回 LLM。
  畫面狀態裡的最近方案第一行是這次查的條件（`askedRow`），LLM 才接得上「那改搭高鐵呢」
- **卡片就是旅程查到的方案**：最多列 `MAX_CARDS` 張，依用戶說的偏好排（最便宜、少轉乘、車程短），鐵路、公車都有時兩種都列。卡片只是引導，重點是進入旅程：每張卡片的網址是 `/?…&card=N`（N 是查到的第幾筆），打開的條件、方案、時刻和卡片一樣；
  查到的結果留在 `tripSearch.js` 的 `remember`，打開時不再查一次。旅程的時刻表只看星期，所以 `date` 換成 `w`。按鈕要明顯，是卡片上最醒目的東西
- 查詢的規則在 `server/libs/txapi/app/trips.php`（參數與回應見 `/txapi` 說明的 `app_trip/trips`；測試 `server/agent/skills/rail-transfer/scripts/trips_test.php`、`tripnet_test.php`）。找地標、挑接駁公車、判斷公車那時候有沒有開，和 `app_trip/plan` 用同一套（`plan.php`、`busod.php`）。
  `app_trip/plan` 已標記 deprecated（`app.php` 的 `APP_DEPRECATED`）、慢慢退場：網頁和 AI 助理都不呼叫它，只留給已經在用的外部程式；要加功能就加在 `trips`，文件也都引導用 `trips`（Melix 2026-12-30）
- 卡片（`client/src/ai/cards.js`、`journey.js` 把方案拆成「到車站、火車捷運、下車後」三段）最上面是**整趟**（起點到終點）的時刻、花費時間、票價；下面是在哪一站上車、那一站的「建議班次」和搭法。文字要短，時刻用大字
  - 搭法：直達寫車次或路線；轉一次寫公司與線、在哪一站轉車；轉兩次以上寫公司與線、要轉幾次
  - **推估的都要寫明**：公車、步行、捷運與輕軌推算的時刻前面加「約」（看 `DepartureSource`／`ArrivalSource`）；整趟跨過半夜 12 點的標「跨日」
- **起點或目的地不是車站時**：LLM 把地點寫在 `place`（起點是 `from_place`）、它認為的車站寫在 `to`（`from`）。查的是地點（後端用站牌資料找座標，同名時照上面說的縣市可能性挑）；
  站牌資料裡查不到時，才用 LLM 說的車站再查一次，標明是 AI 推測的（地標就在站名裡的不算推測）；LLM 也沒給車站就說找不到
- **用戶明說的條件優先，沒說才用預設**（現在出發、最早到目的地的先列）：
  「幾點前要到」→ `by=arr`；不搭高鐵、只搭區間車 → `no_hsr`、`no_express`（不搭對號車只限制台鐵，公車照樣列；卡片和研究模式一樣，Melix 2026-12-28）；只搭公車、鐵路、指名高鐵、長途指名國道客運（`coach`，首頁旅程的 `trunk`；兩地太近沒有這種走法時改查只搭公車） → `only`。
  只搭火車而目的地是地標時，照樣把接駁公車算進去，只是不列全程公車的；都沒有才只查鐵路。旅程沒有「只看高鐵」，卡片只列有搭高鐵的
- **不確定就標出來**（方案的 `Uncertain`，分兩級）：公車照班次資料（班表、班距或首末班）推估的，卡片用小字寫「此為預估參考」；公車沒有任何班次資料、推估的火車或捷運時刻、只知道距離，用紅字和驚嘆號三角形寫「實際資料可能與預測結果不同」。走路的時間不算
- 以下是 `plan.php` 的規則（旅程共用，寫明只有 `app_trip/plan` 的除外）：
  - **沒開的公車不列**（`plan.php` 的 `appPlanCatch`、`busruns.php` 的 `appBusOdRuns`）：每班火車到站後，那天還有沒有接駁公車（從地標出發則是往前看）；主要路線沒開、並列的有開就換成那一條，都沒有就當成沒有公車、只寫距離。
    判斷順序：這個方向有班表或班距就照它推算（含停駛日）→ 沒有的看對向（開到底站再加 `APP_BUS_RUN_TURN_MINUTES` 分）→ 都沒有看首末班 → 連首末班都沒有就照列（例如 TDX 沒給班表的哈佛快線），多算 `APP_PLAN_BUS_WAIT` 分等車
  - **接不上的不列**（`appPlanMeet`）：起點和終點同一套規則，只是過程顛倒。從地標出發時，公車要在火車開車前到站；到地標時，下車後還要有公車，而且趕得上「幾點前要到」
  - **首末班車比時刻，不比車程**（`appPlanBus`、`appPlanKnown`，只有 `app_trip/plan` 的 `time=first`、`last`）：車程最短的公車不一定開得最早、最晚，所以多看幾個公車方案（`APP_PLAN_DAY_JOURNEYS`，同一條路線的子路線分開看），
    首班列最早到的、末班列最晚開的；和旅程一樣另外考慮附近幾個車站（`appTripsNearby`）；沒有班次資料的公車不知道開到幾點，有別的可用時不列。說了偏好（便宜、少轉乘）先照偏好
  - **不叫人走去比較遠的站**（`trips.php` 的 `appTripsCloser`，只有旅程有）：走路去搭的那班車，中途會停走路更近的站時，改在那一站上車，下車也一樣（台北101 不用走到象山，在台北101/世貿上同一班）。同一條路由從那一站重查，時刻、票價照查到的；會比較早出門或比較晚到時不改
  - **鐵路、公車各至少一種**（`trips.php` 的 `appTripsDrop`，只有旅程有）：有一端是站牌或座標、兩種都要找時，慢很多而被拿掉的那一邊留一種搭法；`use` 只選一種時不管。
    兩端都是車站時不保底：鐵路明顯很慢時才找公車，而且要比最快的鐵路快 `APP_TRIPS_BUS_FASTER` 分鐘以上才列，另外最多補一種比較便宜又少轉乘的（`APP_TRIPS_BUS_CHEAPER_LATE`）。完整的規則在 [rail-transfer](../rail-transfer/SKILL.md)「旅程：鐵路和公車一起找」
    公車路線有好幾條子路線（停靠方式不同，例如國道客運）時一起對班次（`appTripsBusWays`），不能只看估計最快的那一條，它可能一天只有幾班
  - **車站附近多遠以內的站牌都算**（`plan.php` 的 `appStationBusMeters`）：`server/libs/txapi/transfer/data/transfer_settings.json` 的 `BusStops` 一站一站設定公尺數（寫 `TransferGroupID` 是整個群組，或寫 `StationUIDs`），
    主要車站 500，轉運站或熱門景點的站牌更遠的另外加大（臺南轉運站、往太魯閣的「興田」）。沒列的車站：起訖站用 `APP_BUS_NEARBY_RADIUS_DEFAULT`，要接公車的車站用 `APP_PLAN_BUS_HERE`。用戶自己在「進階條件」選了別的範圍時，起訖站照用戶選的。
    某一站找不到該有的公車時，先量站牌離車站多遠，改這張表就好，改完跑 `route_regression.php`
  - **最近的車站接不上時多試幾站**（`appPlanMore`）：從地標附近公車直接開得到的車站裡挑，離另一端比地標近的優先，火車班次多的先，最多 `APP_PLAN_MORE_STATIONS` 個，不維護大站清單
- 從用戶的位置出發時，沒有公車接、要自己過去超過 `APP_NEAREST_MAX_METERS` 的方案不列（旅程頁照列）
- 離最近的車站與站牌都超過 `APP_NEAREST_MAX_METERS`（`libs/config.json`，經 `public_info/init` 的 `Ai.NearestMax` 給前端）→「離任何車站都還很遠」；起訖之間沒有陸路（離島、國外，`trips.php` 的 `appTripsByLand`，`Reason` 是 `noLand`）→「要搭船或飛機」；有站但到不了 →「沒有找到方案」
- **記憶體不夠當成查不到，不調高主機的上限**：實際用到 `memory_limit` 的 `APP_PLAN_MEMORY_PERCENT`% 時（`appTick`），先放掉可以再算的暫存（`appMemoryTrim`），放完還在那條線的 92% 以上才停；向系統要的量（含可以再用的空格）到 `APP_MEMORY_SYSTEM_PERCENT`% 時先回收空格（`gc_mem_caches`），還超過才放暫存，這條線本身不停，回收過一次後實際用量再多用上限的 5% 才再回收；一次讀進太多、來不及停而用完時，PHP 會直接結束程式，由 `appPlanGuard` 在結束時補上一樣的「沒有方案」。
  多試車站時才超過時間或記憶體的，照列第一輪算好的
- 有一部分沒查成功時照列查到的，並說方案可能不完整（回應的 `Incomplete`）；一個都沒有時當成查詢失敗（50323），不說「沒有方案」。查詢都成功、只是沒有方案時是正常結果，不重試
- 算太久回 50324、同一 IP 前一個還沒算完回 42905。前端（`ai/wait.js`）：後端說等幾秒而且等得起就等完再試，否則說明原因，讓用戶按「重試」；重試只重做指令，不再問 LLM

## 測試

- `cd client && npm test`：指令檢查、連線（換 token、情境、語言、重試、忙碌、停止、SSE）、操作計畫（不連網路）
- `cd server && php agent/skills/ai-assistant/scripts/plan_test.php`：挑方案的規則（假資料，不讀離線資料、不連網路）。改了 `plan.php` 就跑
- 測試題（`client/tests/ai/questions.mjs`）：改了提示文件、指令表、`plan.js`、`trips.php` 或 `plan.php` 之後可以用下面兩種方式測。**兩種都會消耗 token，跑之前一定要先問過開發者**：用哪一種、跑哪些題、大約幾題，不要自己決定（Melix 2026-12-27）
- 由 AI 代理作答：在 `client/` 執行，前面都加 `TDX_BASE=<本機後端> node --import ./tests/bus/_setup/register.mjs`：
  1. `tests/ai/ask_llm.mjs --list --only=h` 印出題目與當時的畫面（不印標準答案）
  2. 只照 `server/libs/txapi/ai/prompt/` 的文件作答，文件沒寫的就當作不知道，存成 `{ "h01": { "reply": "回話", "steps": [指令…] } }`
  3. `tests/ai/ask_llm.mjs --answers=檔案` 核對；不符合時先看是文件沒寫清楚，還是題目的標準答案過期
- 問真的 LLM 服務：`TDX_BASE=<本機後端> TDX_PAT=<後臺 PAT> node --import ./tests/bus/_setup/register.mjs tests/ai/ask_llm.mjs`（在 `client/` 執行）。
  題目在 `client/tests/ai/questions.mjs`，每題寫明最後的網址、表單值或回話條件（有好幾種都算對時寫成陣列），站在首頁問的加 `ctx.page: 'home'`；`--only=r,b` 只跑部分、`--jobs=3` 同時幾題、`--save=檔案` 存原始回應。
  連法看後端的 `AI_CHAT_DIRECT`，和網頁相同；本機要經過 HTTP 代理才能對外時加 `NODE_USE_ENV_PROXY=1`。沒帶 PAT 會碰到次數限制。LLM 每次回答不同，偶爾一兩題不符合時先用 `--only` 重問幾次再判斷
