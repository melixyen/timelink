# Claude 工作交接

最後更新：2026-12-27。給下一個接手的 Claude 對話：目前做到哪裡、接手後先做什麼、操作上踩過的坑。**待辦不在這裡，全部寫在 [TODO.md](TODO.md)**。

協作規則與已定案的設計決策寫在 repo 根目錄 `README.md` 的「開發接續」一節，這裡不重複。這個檔案進版控、公開，**不寫站址、主機操作方式、密碼與 PAT**；那些在主機上的 `custom/agent/README.md`。狀態變了就更新這份。

## 一、接手後先做

1. 讀根目錄 `README.md`「開發接續」與 `AGENTS.md`，再讀 [TODO.md](TODO.md)。連線方式、站址與憑證由 Melix 在對話開頭提供，憑證只放環境變數，不寫進任何檔案
2. 從要接著做的分支開始（目前是 `home_trip`，見第二節），不是直接從 `dev`
3. 本機沒有離線資料時，照 `AGENTS.md`「本機環境同步線上的離線資料」用 PAT 鏡像一次；不要自己向 TDX 下載
4. 確認環境正常，全部要通過：
   ```
   cd client && npm install && npm test && npm run build
   php server/agent/skills/rail-transfer/scripts/route_regression.php
   php server/agent/skills/rail-transfer/scripts/trips_test.php
   php server/agent/skills/rail-transfer/scripts/tripnet_test.php
   php server/agent/skills/ai-assistant/scripts/plan_test.php
   ```
5. 要改線上的檔案時才需要主機工具：照 `custom/agent/README.md` 取回 `dev_sync.php`，本機與線上的輸出用 `server/agent/claude/compare/livecmp.php` 比對

commit、推到哪個分支、合併，都要 Melix 在對話裡明說；推送被拒（403）就告訴 Melix，不要繞過。

## 二、目前狀態

- **線上＝`dev`**：軌道運輸、公車客運、AI 助理與「完整動線」頁都已上線（2026-12-27 用公開的 API 說明核對過）
- **`home_trip` 分支**：首頁改成「旅程」（鐵路和公車一起找），還沒合併到 `dev`、還沒佈署。和 `dev` 的主要差別：
  - 首頁 `/`（也是 `/trip`）是旅程：`client/src/views/TripView.vue`、`client/src/stores/tripSearch.js`，後端 `server/libs/txapi/app/trips.php`（`app_trip/trips`）。舊的「完整動線」頁已退場，網址不轉換
  - 旅程、軌道運輸、公車起訖共用起訖欄位 `EndField.vue`、選站視窗 `StationPicker.vue`（車站和公車站牌）、路網圖與地圖元件（地圖供應商可以抽換，做法見 `client/README.md`）
  - 助理問起訖一律列小卡，點了開旅程。同名地點依兩端的生活圈、距離和縣市可能性挑（`server/libs/txapi/app/place.php`）
  - 公車的上下車限制只看國道客運，市區公車與一般公路客運每一站都可以上下車（TDX 臺北、新北的標記不可信）。資料庫照存原值，查詢時才判斷（`bus.php` 的 `appBusLimitSql`）
  - 鐵路、公車一起找的規則在 `rail-transfer` 的「旅程：鐵路和公車一起找」。主要車站找站牌的範圍可以一站一站設定（`transfer_settings.json` 的 `BusStops`），國道客運跨生活圈的估計車程乘以 `APP_BUS_OD_FREEWAY_PERCENT`
- 下一輪先做介面（[TODO.md](TODO.md) 第一節）
- 規則與做法寫在各個 SKILL：找路與旅程在 `rail-transfer`、`ai-assistant`，公車在 `bus-data`，畫面在 `client/README.md`

## 三、操作注意（踩過的坑）

- 改線上一律先備份（`dev_sync.php push` 會自動先備份），部署後用 `livecmp.php` 與回歸測試驗證
- `dev_sync.php pull` 會把本機檔案換成線上版本：本機改了還沒部署的檔案會被蓋掉，pull 前先 `status`
- pull 依開始時抓的檔案清單下載：pull 期間線上才改的檔案不會抓到，pull 完再 `status` 一次
- pull 會保留線上的修改時間；沒保留的話，本機會以為離線資料比資料庫新而自己重建 rail.sqlite（舊名 finder.sqlite）、transfer_runs，跟線上不再是同一份
- 停止背景程式不要用 `pkill -f <字串>`：會比對到自己的 shell 指令而把自己砍掉。用 `ps -eo pid,args | awk '/809[9]/'` 找到 pid 再 kill
- 本機伺服器（`serve`）要用工具的背景執行啟動；在 shell 裡用 `( … & )` 起的會隨那次指令結束被收掉
- 判斷本機伺服器有沒有在跑不要用 `ps | grep`（同樣會比對到自己），直接 `curl` 試 `/txapi/status`
- `curl --noproxy '*'` 的星號要加引號，否則會被 shell 展開
- `agent/claude/compare/` 的工具由 `boot.php` 切換工作目錄；參數裡的檔案路徑已自動轉成絕對路徑
- 網站自己呼叫 TDX 每分鐘最多 3 次；離線資料由主機排程更新，本機不要自己下載
- railtime 要比對時 clone 到暫存目錄，只讀，不改、不推
- 使用者在對話裡貼出的 token、密碼不要拿來用（也不要寫進檔案），請他撤銷
- 改找路演算法或規則：回歸測試全過、`agent/claude/README.md` 的比對沒有退步，才能部署；不能直接改基準
- 改了助理的參考文件或指令，要不要跑測試題、用真的 LLM 服務還是由 AI 代理作答，都先問過 Melix（會消耗 token），不要自己決定；做法見 `ai-assistant` 的 SKILL
- 開發容器載不到真的 Google 地圖，地圖的畫面要佈署後才能確認
