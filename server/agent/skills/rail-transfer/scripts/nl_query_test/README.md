# 自然語言查詢測試（開發中的測試工具，Node.js）

模擬「線上 AI agent 讀 `/llms-full.txt`（查詢指引＋車站與路線代碼表），把人的自然語言問題換成查詢網址」，
用 `../../tests/nl_cases.json` 的 108 句多國語言查詢（繁中、簡中、英、日、韓、越、泰、印尼、西、法、德）測試。

**只看組出的參數，不呼叫查詢 API、不看查詢結果**（使用者規則 2026-12）：
自然語言查詢的關鍵是能不能正確組合出查詢參數。參數要**符合語意**（功能、站碼、日期時刻、排除條件、排序…都和句子的意思一致），
而且**合法**（API 收得下）。查到的結果對不對（不搭高鐵就沒有高鐵、幾點前到、經由某站、最佳方案…）是路由與轉乘查詢的測試，
在 `../route_regression.php`（`../../tests/route_cases.json`）實際跑 API 計算。

- `run.js`：檢查題目本身（改了指引、代碼表、案例後跑）
  1. **代碼表能不能對到站碼**：照指引規則逐字比對（台／臺、簡繁、拆「高鐵」「火車」「捷運」「新幹線」等詞、去「站」「車站」「駅」，
     查中英站名、別名、轉乘群組名）。結果分 `ok`、`ambiguous`（同名多站，要靠指引的規則或上下文選）、
     `missing`（代碼表沒有這個說法，要靠 LLM 常識，例如地標、韓文泰文音譯）、`rule`（只說城市、LLM 照指引選了別的系統的站）、
     `WRONG`（對到錯的站，代碼表會誤導，一定要修）
  2. **每句人工判斷的正確參數合法**
- `blind.js`：盲測，評分一個沒看過答案的 agent 組出的網址（見下面）
- `common.js`：共用的案例讀取、代碼表比對、日期換算、正確答案，以及參數合法檢查：參數名稱、必填、格式與範圍、
  互斥組合（例如 `search_time` 不能與 `start`、`first` 併用）、站碼與路線代碼在代碼表。
  參數名稱與上下限取自 API 自己的功能清單（`/txapi/app_trip` 等不帶 func），程式改了參數跟著變

開發中的測試工具用 Node.js（使用者規則：線上直接執行的腳本用 PHP，開發測試驗證用 Node.js），不需要套件，不在網站上執行。
2026-12 由 Python 改寫：代碼表比對、正確答案與歷次盲測答案的評分和原版逐項相同。

## 什麼時候跑

- 改了查詢指引或代碼表（`libs/txapi/agentguide.php`）、別名（`transfer_settings.json` 的 `Search.Aliases`）
- 改了 journeys、routes、direct、departures、timetable、train stops、trips 與公車路線、站牌搜尋的參數
- 改了路由、串接、RAPTOR：跑 `../route_regression.php`（這裡不測查詢結果）

## 用法

```bash
cd server && php -S 127.0.0.1:8099 index.php        # 另開一個終端機：本機站台（讀代碼表與 API 參數規格用）
node agent/skills/rail-transfer/scripts/nl_query_test/run.js                  # 108 句全跑（幾秒）
node agent/skills/rail-transfer/scripts/nl_query_test/run.js --only=28,78     # 只跑幾句
node agent/skills/rail-transfer/scripts/nl_query_test/run.js https://<站台>   # 用別的站台的代碼表與規格
```

- 輸出只列參數不合法（`FAIL`）或代碼表沒有直接對到（`note`）的句子，最後是代碼表比對的統計；有不合法時結束碼是 1
- 日期用相對的（今天、明天、下一個星期六…），以台灣時間計算

## 盲測（沒看過答案的 agent 只讀指引）

測「一個沒看過程式、測試答案的 agent，只讀 `/llms-full.txt`，能不能自己把 108 句換成正確的網址」。

```bash
node blind.js prepare <資料夾>          # 寫出 guide.txt、sentences.txt（不含答案）、context.txt（現在日期時間）、task.md
# 開一個新的 agent（subagent），只准讀那個資料夾，照 task.md 把答案寫成 <資料夾>/answers.jsonl
node blind.js score <資料夾>/answers.jsonl   # 評分（日期換算用 context.txt 的答題時間）
```

每句兩件事都對才算通過，否則算組錯：

1. **合法**：參數合法檢查（答案的網址與「0 筆時」的網址都查）
2. **符合語意**：功能、站碼（在案例可接受的清單裡；只說城市、地標的站見下面）、每個意圖參數都和預期相同；`journeys` 帶 `stops=0`；
   `direct` 帶時段時要有「0 筆時不帶 `start`、`end` 再查一次」（`on_empty`）。多給、少給或值不同都算錯，只有明確列出的等價寫法例外：
   - 不帶 `date`＝今天；`app_train/stops` 的 `date` 選填
   - 沒說日期、說的時刻今天已經過了＝明天（首班車同理；剛過不到一小時今天、明天都算對）；末班車＝今天；
     時刻表（timetable、direct）今天、明天都算對（研究模式、旅客模式本來就不同）
   - 沒有 `by` 時 `start=T`（可帶 `end`）與 `search_time=T` 互通，由 LLM 依要最快一班還是班次清單自己決定，只比時刻
   - 案例列出的其他可接受功能（例如「要轉幾次」用 routes 或 journeys、給了時間又說不轉車用 journeys 或 direct），
     這時只比站碼與日期（用 journeys 查直達要帶 `max_transfers=0`）

   只說城市（種類 `city`，例如台北、Kaohsiung）、地標（`land`）的站，由 LLM 參照指引自己判斷用哪兩站，評分只看站碼合法；
   景點（`place`）看站碼、文字或座標合法，用文字時縣市（`to_scope`）要對；地標判斷沒有合適的車站時答案的 `url` 寫 null（請使用者確認）也算對。路線（平溪線、三鶯線…）一樣只看參數合法

盲測 agent 的回報（沒把握的句子、指引說不清楚的地方）是修指引的主要依據；修完再開一個新的 agent 重測，不要重用看過答案的 agent。

## 加句子

`../../tests/nl_cases.json` 的 `cases` 每句（欄位說明也寫在檔案的 `Fields`）：

- `id`：編號，不重複；`lang`：語言；`text`：原文
- `funcs`：可接受的 API 功能，第一個用來組正確答案，其他也算對（例如「要轉幾次」用 `app_trip/routes` 或 journeys）
- `mentions`：`{參數名: {"say": 原文說法, "kind": 種類, "accept": [可接受的 StationUID…]}}`，`accept` 第一個是人工判斷的最佳選擇；
  種類 `name` 站名、`city` 只說城市、`nick` 俗稱、`land` 地標景點、`trans` 外文音譯、`train` 車次（`city`、`land` 評分只看站碼合法）、
  `place` 不是車站的地點（參數名寫 `to_text`，`accept` 是站牌上的寫法，另外寫 `scope` 縣市代碼）。
  `name` 等其他種類：句子說了要**搭**哪個系統（坐地鐵、新幹線で）時只接受那個系統的站；只是用「高鐵站」指地點時，轉乘群組任一站都可以
- `params`：意圖參數；`date` 寫 `D0` 今天、`D1` 明天、`SAT`／`SUN`／`MON` 下一個星期幾（沒說日期就不寫，評分照上面的規則換算）

正確參數由人判斷：指引或代碼表改了以後，先確認句子的期望本身沒錯，再看程式。
