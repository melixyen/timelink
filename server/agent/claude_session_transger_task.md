# Claude 工作交接

最後更新：2026-12-06。給下一個接手的 Claude 對話：前一個對話做到哪裡、接手後先做什麼、還沒做完的事、操作上踩過的坑。

協作規則與已定案的設計決策寫在 repo 根目錄 `README.md` 的「開發接續」一節，這裡不重複。這個檔案進版控、公開，**不寫站址、主機操作方式、密碼與 PAT**；那些在主機上的 `custom/agent/README.md`。交接的事做完就更新這份（完成的項目刪掉）。

## 一、接手後先做

1. 讀根目錄 `README.md`「開發接續」，再讀 `custom/agent/README.md`（主機上，私密）。連線方式與憑證由 Melix 在對話開頭提供，憑證只放環境變數，不寫進任何檔案
2. 重建工作環境：照 `custom/agent/README.md`「Git 與新對話接續」取回 `dev_sync.php`、`pull`。之後 `git status` 應該沒有變更；有變更代表線上與 `dev` 不一致，先查清楚是哪邊比較新，不要直接覆蓋
3. 確認環境正常：
   ```
   php agent/skills/rail-transfer/scripts/route_regression.php        # 全部通過
   php custom/agent/scripts/dev_sync.php serve &                       # 本機伺服器 127.0.0.1:8099
   TDX_BASE=<線上站址> php agent/claude/compare/livecmp.php            # 本機與線上輸出全部一致
   ```
4. 試著 push 到 `dev`。被拒（403）就告訴 Melix，不要繞過；在那之前改好的檔案交給 Melix 推

## 二、目前狀態

- 線上、本機工作副本、GitHub `dev` 三邊一致（2026-10-25，含根目錄 `README.md`、本檔、`agent/claude/compare/livecmp.php`）；根目錄 `index.php` 已由 Melix 用 FTP 更新
- Melix 的兩份規劃文件（Claude 文件，連結在 `custom/agent/README.md`）已更新到 2026-10-25 的決定，只留未解決的項目
- 2026-12-06：AI agent 查詢指引、自然語言查詢測試與路由回歸測試的一批改動（見第五節）已 squash 合併到 GitHub `dev`，**還沒佈署到線上**；
  佈署時照第四節先備份，部署後跑回歸測試與 `livecmp.php`

## 三、待辦

依目前的優先順序：

1. **佈署方式**：等 Melix 在 B、C 之間決定，決定後實作
   - B（GitHub Actions＋FTP 同步）：workflow 先呼叫主機工具備份；同步要排除 `custom/`、`download/`、`sqlite/`、`backup/` 與主機工具，不能開會刪除遠端檔案的選項
   - C（GitHub Actions 打包＋主機端解壓）：新增 `admin_deploy` 路由（只有這個權限的後臺 PAT 能用），先備份、解壓覆蓋 `libs/`、`agent/`，健康檢查失敗自動還原
   - 兩種都改不到根目錄的 `index.php`、`.htaccess`，那兩個檔案有變動時要給 Melix 下載、用 FTP 上傳
2. **會員系統**（暫停，Melix 開工時再說）：會員 token 的格式與簽發方式（先保留 `tlm_` 前綴）、各等級上限（`APP_TIERS`）；開工前所有人都是 Guest、不另設限制
3. **票價**：工具、查詢函式與 API 已完成（`agent/skills/rail-fare/`、`libs/txapi/app/fare.php`、`app_trip/fare`、`fare_table`），
   `libs/txapi/data/rail_fare.json` 已產生（2026-12-13，12 個系統含阿里山林業鐵路、貓空纜車；臺鐵票價 EffectiveDate 2026-10-04；臺鐵新馬站 7140 TDX 沒有票價）。騰雲座艙（EMU3000 商務座）TDX 沒有票價，目前查不到。
   已整合到時刻查詢：journeys、route_trains 每個方案帶分段票價 `Fare`（`appFareJourney()`，規則見 `libs/txapi/data/rail_fare.md`「整合到路由」）、
   `sort=fare` 與 `Cheapest` 標籤；前端卡片與路由圖表顯示票價，快速排序有「最便宜」。艙等一律標準座位（Melix 2026-12：先不看艙等）
4. **未來功能**：路由用離線資料找出後每班車的時刻改用 TDX 線上最新資料（經由 `X-TDX-Authorization`，`railCacheFetchData()` 已經可以共用快取取資料）
5. `client/` 查詢網站
6. **待優化：火車站與轉乘站牌離得比較遠的地方**（Melix 2026-12：不是這個階段的工作）。例：中午從西部去太魯閣，到新城站（太魯閣）時，停在站前的公車（302、310、1133）已經沒有班次，
   剩下的 1129 離車站最近的站牌「興田」直線 589 公尺，超出找轉乘站牌的範圍（`APP_PLAN_BUS_HERE` 500 公尺），所以排成坐到景美（花蓮）再轉同一班 1129：走得通，但一般人不會這樣走。
   方向：擴充景點與轉乘點的資料（spot point），或把熱門的轉乘路線放進固定資料當參考；不是單純把範圍放大。測試題 k09 就是這個情況

## 四、操作注意（踩過的坑）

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

## 五、最近完成的工作（供參考，細節在各文件）

- 2026-12 AI agent 查詢指引（`libs/txapi/agentguide.php`）：站名一律由 LLM 讀代碼表判斷（不用站名搜尋）；補清楚轉乘群組選站、只說城市、
  日期（時刻已過＝明天、這週／下週）、早上下午晚上的時段、`start` 與 `search_time` 由 LLM 決定；別名加駁二
- 自然語言查詢測試（`agent/skills/rail-transfer/scripts/nl_query_test/`，Node.js，案例在 `tests/nl_cases.json`）：**只看組出的參數是否合法、
  是否符合語意，不呼叫查詢 API**；盲測（沒看過答案的 agent 只讀指引）四輪，最後一輪 100 句全對
- 路由回歸測試（`route_regression.php`）：不存班次時刻，最佳值每次對照 RAPTOR，改程式前後用 `--save`／`--compare` 快照；
  臺鐵、高鐵不分線（Paths 只當參考）；每個方案都要遵守 extra、max_transfers、via、抵達時刻；不用特例站碼（TRA-1001）
- 鐵路直達保底：路由的 Paths 補齊時刻表上每一種直達車的路線串（只當參考，不參與選主要路線串），大範圍比對與 dev 逐字相同
- 腳本語言規則：新寫的腳本線上直接執行的用 PHP、開發測試驗證用 Node.js；既有的 PHP 開發工具不改寫
- SQLite 資料庫瀏覽改成後臺功能（2026-12-07）：`/txapi/sqlite` 改名 `/txapi/admin_sqlite`，要後臺登入或 PAT 與 `admin_sqlite` 讀取權限（說明也要）；
  頁面從公開面板搬到後臺「查詢 › 資料庫」（`/admin_panel/#/sqlite`），公開面板拿掉分頁與頁尾連結。super 角色自動有權限，其他角色要在帳號管理勾選

- 找路：核心 A 加反向 0-1 BFS 下界剪枝（結果不變、約快 25%）；變體（variants）修正；系統直達段與補充資料；DirectPairs 產生器修正
- RouteBans 轉乘走法排除（起訖條件＋轉乘站序列），併入 railtime 52 條（11 條停用，原因寫在規則檔）
- API：時段 `start`／`end`＋`by`、分鐘數欄位、direct 的 `Path` 與 `direction`、路線時刻表 `by=arr`、`X-TDX-Authorization`
- 設定：32 個寫死的上限、逾時移到 `libs/config.json`
- Repo：public、`server/`／`client/`，機密掃描與覆蓋測試通過
