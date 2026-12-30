# 開發待辦

最後更新：2026-12-29。**全站的待辦只寫在這一份**，其他文件（交接文件、README、SKILL、規格）只寫已經定案或做好的東西，要提待辦就連到這裡。

- 做完就從這裡刪掉，做法寫進對應的 SKILL、`/txapi/readme` 或規格；新發現、這一輪不處理的才加進來
- 每一項寫：要做什麼、為什麼、從哪裡改。介面的改動先出試排圖（中文、英文、日文、印尼文），Melix 同意才做
- 這是公開 repo：不寫站址、主機商、密碼與 PAT

## 一、下一輪：介面

依建議的順序。三項都不影響查詢結果，可以一項一項做、分開看。

1. **公車起訖補「常用」和「最近查詢」，排序用字和旅程統一**：旅程、軌道運輸都有，只有公車起訖沒有；同一種排序兩邊寫法不同
2. **起訖欄位空著時，列出最近用過的站**：現在一定要打字才有清單
3. **說明頁補公車客運的操作說明**：現在只有一段介紹。`about.*` 九種語言，改完重建助理的 `prompt/about.md`

## 二、要 Melix 決定或操作

1. **部署 `dev`**（`home_trip` 已經合併）。部署後要在線上試的：真的 Google 地圖（開發容器載不到）——小視窗的大小和位置、旅程與公車起訖在地圖上選點
2. **佈署方式選 B 或 C**，選了再實作：
   - B（GitHub Actions＋FTP 同步）：workflow 先呼叫主機工具備份；同步要排除 `custom/`、`download/`、`sqlite/`、`backup/` 與主機工具，不能開會刪除遠端檔案的選項
   - C（GitHub Actions 打包＋主機端解壓）：新增 `admin_deploy` 路由（只有這個權限的後臺 PAT 能用），先備份、解壓覆蓋 `libs/`、`agent/`，健康檢查失敗自動還原
   - 兩種都改不到網站根目錄的 `index.php`、`.htaccess`，那兩個檔案有變動時由 Melix 用 FTP 上傳
3. **刪除遠端分支 `ai_chat`、`bus_d1`**：內容都已經合併，AI 代理沒有刪除分支的權限
4. **會員系統**（暫停，Melix 開工時再說）：會員 token 的格式與簽發方式（先保留 `tlm_` 前綴）、各等級上限（`APP_TIERS`）。開工前所有人都是 Guest、不另設限制

## 三、之後的功能

1. **景點資料（spot point）與熱門轉乘路線**：地標目前用站牌名稱找座標，站牌沒有那個名稱的地方找不到或不準，例如寧夏夜市、華西街夜市、東區商圈。
   方向：固定資料列出景點的座標與別名，熱門的走法也可以寫進去當參考。
   只是「車站離公車站牌比較遠」的，不用等這一項，改 `transfer_settings.json` 的 `BusStops`
2. **沒有逐站時刻的國道客運，車程估得準一點**：有逐站時刻的已經照班表（`appBusRunTimes`），沒有的還是距離估計，跨生活圈的乘以 `APP_BUS_OD_FREEWAY_PERCENT`。
   可以試的：同樣兩站有別條客運的班表就照那一條、同一對生活圈用自己的比例。先用真資料比過會不會真的比較準
3. **每班車的時刻改用 TDX 線上最新資料**：路由照離線資料找，再經由 `X-TDX-Authorization` 更新時刻；`railCacheFetchData()` 已經可以和 `/api/` 共用快取
4. **公車即時到站**：各範圍的查詢規則已實測，放在 `libs/txapi/bus/data/bus_rt_rules.json`，注意事項在 [DEV_SPEC_BUS_INITIAL.md](skills/bus-data/DEV_SPEC_BUS_INITIAL.md) 第 14 節
5. **國道客運幹線的轉車**：後端（`app/coach.php`）、結果頁的切換、客運站清單（`FreewayHubs`）都做好了，還差：
   - 沒有直達時在客運站轉一次客運：先看真資料有多少起訖需要
6. **`app_trip/plan` 退場**：Melix 2026-12-30 決定文件都引導用 `trips`，並標記 deprecated（`app.php` 的 `APP_DEPRECATED`：`Deprecation` 標頭、`meta.deprecated`、功能清單），沒有定日期。
   自己的專案沒有在呼叫（2026-12-30 查過：本專案的網頁、AI 助理、後臺、面板都沒有；`plan` 是 2026-12-24 才有的，之後還有更新的專案只剩 changbot，還沒查）。拿掉以前要先：
   - 查 changbot；確認外面還有沒有人在用（流量記錄只分種類，看不出是哪一支）；定停用日期、加 `Sunset` 標頭，過一段時間再拿掉
   - 能拿掉的只有對外的入口：`appTripPlan`、`appPlanParams`、`appPlanAnswer`、`QUERY_PLAN_IP_*`、`APP_DEPRECATED` 那一筆、說明與測試，前端 `utils/apiError.js` 的 `FEATURES` 與語言檔裡的 `plan`；`plan.php` 其他函式 `trips.php`、`tripnet.php`、`place.php` 在用（`appPlanCompute`、`appPlanBusAt`、`appPlanGuard`…），`QUERY_PLAN_RETRY_SECONDS` 也是
   - `trips` 要補的只有首班、末班，2026-12-30 已補（`first=1`、`last=1`）。其他三項 Melix 2026-12-30 決定不補：地標查不到時改用給的車站、`tooFar` 與 `Near`（呼叫的人自己做得到），指名只搭高鐵（違反「列出所有方案，由用戶排除」的原則，見 `rail-transfer` 的「旅程」）。換過來的寫法在 `docs.php` 的 `app_trip/plan` 對照表

## 四、資料待補、待確認

不擋開發，有新資料或剛好用到時再處理。

| 項目 | 現況 | 怎麼做 |
| --- | --- | --- |
| 臺南 32 路票價 | 二段票，官方說明沒寫分段點，查詢回 null | 找到分段點後補進 `bus_fare.json` |
| 騰雲座艙（EMU3000 商務座）、新馬站票價 | TDX 沒有，查不到 | TDX 有了再照 [rail-fare](skills/rail-fare/SKILL.md) 更新 |
| 屏東、宜蘭、南投、金門、連江的即時預估到站 | 實測時只有到離站，沒有預估（規格的 Q20） | 做即時到站時再測一次 |
| 公車 DataVersion 變了，內容是否真的變（規格的 Q5、Q14） | 有內容指紋擋著，不影響結果 | 看後臺更新紀錄，或 `verify.mjs fetch q5` |
| 條件請求（304）算不算額度、首次建檔的記憶體與耗時、三邊同時跑的呼叫次數（Q6、Q16、Q17） | 照現在的設定運作正常 | 看後臺更新紀錄，結果補回規格 13.3 |
