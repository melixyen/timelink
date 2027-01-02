---
name: rail-transfer
description: 本站 軌道轉乘的資料與演算法——轉乘群組 TransferGroup（TRANSGRP_ 代碼、StationUID 成員、步行分鐘來源優先順序）的產生與更新、路網模型、RAPTOR（journeys 的補充演算法）、車站搜尋（func=stations）、客端轉乘查詢 app_trip（路由＋時刻表串接），以及 railtime（tratrtc.html）與 rocptx（router.v2.js）轉乘演算法的對照。新增車站或系統、TDX 轉乘資料更新、調整轉乘查詢時使用。
---

# 軌道轉乘：轉乘群組、路網模型、RAPTOR、客端轉乘查詢

本 skill 存放於 `agent/skills/rail-transfer/`（進版控）。程式在 `libs/txapi/transfer/`，人工維護的輸入在 `libs/txapi/transfer/data/`，用離線資料算出的產生檔在主機的 `custom/libs/txapi/transfer/data/`（不進版控，舊版在 `history/`）：

| 檔案 | 內容 |
| --- | --- |
| `transfer.php` | `/txapi/transfer` 入口與說明文件（func=help／groups／lines／stations；admin_transfer 的 build_groups／history／restore） |
| `groups.php` | 轉乘群組產生器 `transferBuildGroups()`、讀取 `transferLoadGroups()` |
| `network.php` | 路網模型 `transferNetworkModel()`、步行 `transferWalk()`、轉乘影片、排除記號 |
| `router.php` | 路網時刻資料 `transferRouterData()`、RAPTOR `transferRaptor()`、反向最晚出發 `transferLatestDeparture()`、一段全天可搭的車 `transferLegTrips()` |
| `search.php` | 車站搜尋 `transferSearchStations()`（func=stations） |
| `data/hanzi_pinyin.json` | 車站搜尋的漢字字典（Big5 漢字拼音、異體與簡繁歸一），由 `scripts/build_hanzi.php` 從 Unicode Unihan 產生 |
| `data/transfer_seed.json` | 人工補充：TDX 沒有的跨系統群組、railtime／rocptx 步行分鐘、同站換車分鐘、群組代碼的漢語拼音、設定 |
| `custom/libs/txapi/transfer/data/transfer_groups.json` | 產生結果（給其他專案用的完整陣列，`/txapi/transfer/groups?raw=1` 下載） |

查詢只讀 `sqlite/rail.sqlite` 與 `transfer_groups.json`，不呼叫 TDX。

## 使用者指定的規則（2026-10）

- 車站一律用 TDX **StationUID**（北捷各線各站不同碼，例如臺北車站 `TRTC-BL12`、`TRTC-R10`）
- 路線用「**系統-LineID**」（`TRA-WL`、`TRTC-BL`、`KRTC-R`、`THSR-HSRL`）＝ finder `line` 表主鍵；TDX 沒有 LineUID
- 群組代碼 `TRANSGRP_` ＋ 漢語拼音：代表車站依 **臺鐵 ＞ 高鐵 ＞ 捷運 ＞ 輕軌**（`Settings.SystemPriority`），取英文站名小寫、去掉 station／main station；
  例：臺北車站 `TRANSGRP_taipei`；高鐵臺中＋新烏日＋臺中捷運高鐵臺中站 `TRANSGRP_xinwuri`。英文站名是意譯時（Museum of Fine Arts）
  在 seed 的 `IdNames` 指定拼音（`meishuguan`）。名稱重複才依同一順序加 `1`、`2`（`taoyuan1` 臺鐵、`taoyuan2` 高鐵）
- **同站換車也建成單站群組**（`Type: single`），例如 `TRANSGRP_qidu`、機捷 A8 `TRANSGRP_changgengyiyuan`
- 步行分鐘盡量用 TDX，沒有才用 railtime／rocptx，最後才用座標推算
- 轉乘群組存成 JSON 檔；轉乘演算法的 PHP 收在 `libs/txapi/transfer/`

## 轉乘群組的產生（groups.php）

使用者指定（2026-10）：成員「自動先做兩種」＋「特定的人工輸入」；每次自動更新只比對有沒有新車站可以加入，**不整批換掉**，要移除由人工刪除；
臺鐵同站換車沿用原本的設計（人工大站＋TDX 交會站＋時刻表自動選站），不要用人工清單取代（2026-10 曾改成只用人工 44 站，使用者要求改回：原本的設計比較好，人工大站清單只用於加速）。

1. 車站名稱、路線取 finder 的 `station`、`line_station`；座標取 download 的 `Station`（臺鐵 v2、高鐵、各捷運）
2. 自動偵測的連結（每次 build_groups 都偵測一次）：
   - TDX 捷運 `LineTransfer`（跨線；From＝To 是支線分岔站七張 G03、大橋頭 O12、北投 R22 → 同站換車）、TDX 臺鐵 v3 `LineTransfer`（不同站碼時）、
     TDX 捷運 `TransferStations`（同一實體車站的各線代碼）→ `Kind=group`
   - TDX 捷運 `StationTransfer`（TRTC、NTMC、TYMC）→ `Kind=pair`（兩站不在同一群組就另成兩站群組，例如機捷 A1↔北捷北門 G13）
   - 座標距離（seed `Settings.AutoLink`）：不同系統兩站相距 ≤ 300 公尺（`auto:distance`），或同名（`transferNormName`：臺／台、去掉「車站、站」）
     相距 ≤ 450 公尺（`auto:samename`）→ `Kind=group`
3. 連結紀錄檔 `custom/libs/txapi/transfer/data/transfer_links.json`（只增不減）：新偵測到的加入（`AddedAt`）；已有的這次沒偵測到也保留，標 `Detected=false` 給人工檢查；
   seed `ExcludePairs` 列的會被刪掉且不再加入。2026-10 初次建立 87 筆（auto:distance 44、tdx:LineTransfer 20、tdx:StationTransfer 19、auto:samename 4），
   與原本的群組相比只多了萬華（臺鐵）↔龍山寺（BL10，213 公尺）
4. 合併：紀錄檔的 group 連結＋seed `Groups`（人工群組）→ union-find 群組；紀錄檔的 pair 連結＋seed `Pairs`（人工兩站，北門↔機捷 A1）→ 不在同一群組時另成兩站群組
4b. 排除記號（seed `Bypass`，2026-10 使用者要求）：群組與步行資料保留，`Transfers[]` 標 `Bypass`、`BypassAllowAtEnds`、`BypassNote`，群組內全部標記時群組 `Bypass=true`；
   查詢時不在這裡**中途**轉乘（`transferWalk($m, $u, $v, $atEnd)`：起站出發步行、走到迄站傳 `$atEnd=true`，`AllowAtEnds=true` 時仍可用；中途轉乘、反向搜尋的中途一律不用；時間下界照算）。
   目前：萬華（TRA-1010）↔龍山寺（TRTC-BL10），前後已有臺北、板橋可轉。例：樹林→西門改在板橋轉；萬華出發到西門仍可走到龍山寺搭板南線。
   與 `ExcludePairs` 的差別：ExcludePairs 直接刪掉連結（群組也消失），Bypass 只是不在這裡中途轉
   **查詢時直接讀** seed 的 `Bypass`（`transferSeedBypass()`，network.php 建模型時套用），改了馬上生效、不必跑 build_groups；群組檔裡的 `Bypass` 標記是給其他專案看的，下次 build_groups 才更新。
5. 步行分鐘（有向）優先順序：TDX `LineTransfer` → TDX `StationTransfer`（只給單向時反向沿用，`Source` 加 `(反向)`）→ seed `Walks`（railtime／rocptx）
   → 座標推算 `round(4 + 公尺 ÷ 70)`，限 3～15 分（`estimate`）
6. 同站換車（`TrainChange`）優先順序：TDX 臺鐵／捷運 LineTransfer（交會站、支線分岔）→ seed `TrainChange`（railtime 臺鐵大站 1～4 分、南港、二水、
   rocptx A8 2 分、淡海 V09）→ 預設（臺鐵、高鐵 3、捷運 2）。臺鐵另依時刻表自動選站：全星期合計快車（`TrainTypeCode` 1、2、3、4、11）停靠 ≥ 10 班
   或列車起訖 ≥ 10 班；高鐵每站都可換車。2026-10：臺鐵換車站 83 站
7. 在多站群組內的車站，換車資訊放在該成員的 `TrainChange`；不在任何多站群組才建單站群組
8. 輸出 `Lines`（站序、依站序經過的群組）、`LineLinks`（兩條路線可在哪些群組轉乘）

### 更新流程

1. 自動：資料更新流程的 groups 階段跑 `func=build_groups`（見 [data-pipeline](../data-pipeline/SKILL.md)），回應的 `links.added`、`links.notDetected` 是要人工看的地方
2. 人工增加：兩站轉乘加到 seed `Pairs`、多站群組加到 seed `Groups`、同站換車站或分鐘加到 seed `TrainChange`、英文意譯站名補 `IdNames`
3. 人工移除：把兩站加到 seed `ExcludePairs`（下次 build_groups 會從 `transfer_links.json` 刪掉並不再加入）；人工群組直接從 seed 刪；
   只是「不建議在這裡轉乘」但要保留資料時，用 seed `Bypass` 排除記號
4. 改 seed 後部署 seed（可再跑 `pipeline.php groups` 或 `func=build_groups`）
   **自動重建（2026-11 使用者要求；2026-12 擴大到資料更新）**：部署 seed、下載或鏡像新資料後都不必手動 build_groups。
   transferEnsureGroups 依 transferGroupsCheck 比對 `custom/…/transfer_groups_stamp.json` 記錄的兩個值，任一不同（或沒有群組檔）就重建
   （transferRebuildGroups，與 func=build_groups 共用）：
   - `SeedSha1`：transfer_seed.json 的 sha1
   - `DataSig`（transferGroupsDataSig）：`Sources` 清單（重建時由 transferGroupsDataPaths 算出存下：transferSourceFiles 列的產生器直接讀的檔，
     加上 TRANSFER_GROUP_TABLES 的 finder 來源檔）各檔的大小與修改時間、groups.php／distance.php／finderdb.php 的修改時間、
     transfer_settings.json 的 Distance 與 GroupSources、TRANSFER_SCHEMA_VERSION 與 FINDERDB_SCHEMA_VERSION。
     查詢時只 stat 存下的清單、不讀檔案內容，也不重組清單；改 Router 參數等其他設定不會觸發
   - 產生器改讀別的 download 檔時要加進 transferSourceFiles（改了 groups.php 本身就會觸發一次重建，新的清單隨之存下）

   誰會觸發、怎麼避免重複與寫壞（2026-12 檢查寫入風險後加上）：
   - 三個入口共用寫入鎖（transferGroupsLockFile，`custom/…/transfer_groups.lock`；流程是 `libs/rebuild.php` 的 rebuildOnce），同時只有一個在寫：
     查詢時（transferLoadGroups → transferEnsureGroups()：有舊群組時拿不到鎖、或鐵路資料庫正由別人重建，就用舊的、不等；沒有群組檔才等）、
     下載同步完成（admin_download/sync 在 done 時、mirror --build：transferEnsureGroups(true)，排隊並在這次做完）、
     func=build_groups（排隊；preview 不寫檔不鎖）。拿到鎖後重新檢查（讀最新紀錄檔、重算簽章），別人剛建好就不再做。
     同一個行程拿著鎖時不再檢查、也不能重入（避免產生器讀到 transferLoadGroups 時在鎖裡等同一把鎖）
   - 下載同步進行中（`download/tdx.rail.syncing`，downloadSyncRunning；分批 sync 與 mirror 都會建立）且有舊群組時，查詢不重建：
     新舊資料混在一起時偵測到的轉乘連結會永久留在 transfer_links.json（只增不減），舊版紀錄（TRANSFER_HISTORY_KEEP 份）也會被中間版本擠掉。
     同步完成時刪除標記並重建；中途放棄的標記超過 `DOWNLOAD_SYNC_MARK_EXPIRE` 秒沒更新就失效
   - 寫入失敗（產生檔、紀錄檔）丟例外，不會被當成「內容沒變」而把紀錄檔記成最新；失敗時用舊群組、記 error_log，
     查詢時同一份輸入在 `TRANSFER_AUTO_REBUILD_RETRY` 秒內不再重試（同步完成、mirror --build 不受限，修好後重跑就會重試）；
     產生檔目錄不可寫時直接不重建
   - 路由快取的版本戳（appRouteCacheStamp）不算 transfer_groups_stamp.json：重建但內容沒變、或只寫了失敗紀錄時，路由快取不失效
   - 2026-12 量測（同一份資料，dev 與 branch 交錯各跑多輪）：重建完之後每個請求只多這次比對，journeys 的總耗時差距在同版本互比的雜訊內，
     查詢結果逐字相同；多個請求同時遇到要重建時只有一個重建（其他用舊群組或等它做完後跳過）
5. 驗證：`func=groups&station=<UID>`，再用 `app_trip/journeys` 查幾組代表路線

## 舊的 /txapi/transfer 查詢（2026-11 移除）

`func=network`（路網結構搜尋）、`func=route`（獨立的 RAPTOR 時刻表查詢，含 profile 多次搜尋、Tags／TagBits、長等候改晚出發）、`func=follow`（固定路由組合的前後班次）、
加速清單（`func=accel`、`admin_transfer/learn`、`transfer_accel.json`、`transfer_accel_learned.json`、`rail-transfer-learn` skill）在 2026-11 重構時移除：
前端與後臺都已改用 `app_trip`，這些只剩對照用途。下面「RAPTOR」一節保留核心的做法（journeys 的補充演算法仍用它）；
其中 profile 搜尋、標籤、`transferShiftLongWait`、`TRANSFER_MIN_GAIN` 是舊 func=route 的記錄。

## RAPTOR（transferRaptor；舊 func=route 的記錄與現在的核心）

- 第 k 輪＝搭第 k 班車（最多 `Router.MaxTrips` 班），出發後 `Router.HorizonSeconds` 秒內到達（transfer_settings.json；例如 6 班、12 小時）
- 例假日是第 8 種日子（`weekmask` 的 bit 7，建資料庫時標好）：星期的加減照舊用 0～6，真正篩班次時才經 `holidayDayType()` 換算（`libs/txapi/holiday.php`）。
  新增篩班次的地方要一起經過它，不要直接 `1 << $week`
- 列車（臺鐵、高鐵）：`train`、`train_stop` 依星期篩選，每班一條 trip；到站秒＝離站 sort_min×60 −（離站−到站）
- 捷運、輕軌：營運路線＝`metro_travel` 的站距表（route／direction／train_type），機捷、淡海、安坑用 `metro_travel_od`
  以 `StationOfRoute` 站序、首站到各站秒數為偏移。在 j 站上車＝j 站 `metro_dep` 下一班（同路線、終點在本營運路線 j 站之後；
  終點在同路線其他營運路線就不是這條的車；環狀線或終點不明看方向；機捷依 `train_type_code` 1 普通／2 直達），到站＝上車＋偏移差
- 掃描：列車從最早可上車的停靠站往後更新；捷運沿站序掃，遇到可上車且等同首站離站更早的發車就改搭
- 轉乘：同群組步行（`Transfers` 分鐘）；同站換車只在有 `TrainChange` 的車站；起站可先步行到同群組車站，迄站可由同群組車站步行抵達
- 每輪迄站變早就記一個方案；從 start 多次搜尋（下一次從上一批最早發車＋1 分），留下互不支配的方案（較晚出發、較早到達、轉乘較少）
- 沒帶 `end` 時最多 12 次搜尋（約涵蓋 start 後 1～3 小時）；帶 `end` 時一路搜尋到 end（全日 `start=04:00&end=27:59`，汐科→關山約 80 次、1 秒），上限 600 次／15 秒（`TRANSFER_ROUTE_BUDGET`），回應 `stop` 說明停在哪裡（end／none 為完整，runs／budget 為截斷）
- 上車站的選擇：同一班車有多個停靠站都趕得上時，選「最早就能在那一站候車」的站（到達不變，前段少坐、候車餘裕多）。例：汐科→南港上 448 次，而不是往回坐到松山；422 次在八堵上，不會把區間車多坐到瑞芳。快車沒停南港時（402、408、426）才會回頭到松山或臺北上車
- 測試：汐科（TRA-0970）→關山（TRA-6050）週一全日 16 個方案，沒有直達車；多數為「區間車到南港／松山／臺北／七堵／八堵轉自強或普悠瑪」，另有轉 2 次的（408 到臺東折返坐莒光 653、426 到玉里轉區間快、228 到花蓮轉 324）
- 分類：Direct 不轉乘最早到達、Shortest 行程最短、Fastest 最早到達、Best（到達 − start ＋ 轉乘 × 8 分 ＋ 步行 × 0.5 額外權重）、FewestTransfers
- `DataTier`：列車段 real；捷運段至少 mixed（到站推算），班距模擬的出發為 derived

### 方案標籤與里程（2026-10 使用者要求）

- 每個方案有 `Tags`（{標籤: bool}）、`TagBits`（bit 相加整數）、`Labels`（true 的標籤名）；回應有 `tags`（定義）與 `picks`（每個標籤一個代表方案的索引）
- 標籤與 bit：Direct 1（直達，屬性）、Fastest 2（最早到達）、ShortestTime 4（全程時間最短）、ShortestDistance 8（軌道里程最短）、FewestTransfers 16（轉乘最少）、Best 32（推薦，只有一個）。並列都標，Best 例外。定義在 router.php `TRANSFER_TAGS`
- 里程（distance.php，資料檔 `custom/libs/txapi/transfer/data/transfer_distance.json`，build_groups 時一起產生；沒有檔案時當場從 download 算）：臺鐵 StationOfLine 累計里程（西部幹線竹南—彰化標 WL-M 山線，海線 WL-C，依列車 TripLine 1／2 排除另一條）、捷運輕軌 StationOfRoute 累計里程（為 0 時用座標直線，estimate）、高鐵沒有里程資料，用相鄰站座標直線（estimate，比實際短約 6%）。搭乘段＝每兩個相鄰停靠站的路網最短里程加總；捷運只走同一路線的邊。TRA-1001 視同 TRA-1000。
  路線代碼（使用者 2026-11 要求統一整理，曾兩次因代碼不合查不到里程）：里程圖邊上標 TDX LineID（不帶系統前綴，WL、BL、HSRL），
  Distance.SplitSegments 另標分段（WL 的竹南—彰化山線＝WL-M）；路線資料 appModel 用 LineUID（TRA-WL，山線併在 TRA-WL）。
  transferDistanceBetween／transferRideDistance 的 $lines 給 LineUID 或 LineID 都可以，入口由 transferDistanceLineTags 統一轉換（去掉系統前綴、加上分段代碼：TRA-WL → WL、WL-M），
  呼叫端不要自己切字串；$avoid 是里程圖代碼（TripLine 的 WL-C／WL-M）。全路線相鄰站與頭尾站以兩種寫法查都查得到、結果相同（2026-11 檢查 554 組）
- 參考值：臺北→高雄 371.4 km、花蓮→臺東 150.9 km、竹南→彰化 山線 85.6／海線 90.3 km、頂埔→南港展覽館 26.7 km、A1→A13 35.9 km
- 互不支配只看出發、到達、轉乘（時間與轉乘都一樣才比里程）。曾經把里程也列入，但會留下「同樣到達、較早出發、只差幾公里」的雜訊方案，而且和反向跳過不相容（跳過只保證時間上的不支配），已拿掉
- 多轉乘的方案要每多轉一次至少早到 3 分鐘（`TRANSFER_MIN_GAIN`）才留下，否則被轉乘較少、出發不早於它的方案淘汰（例：花蓮→蘆洲不再出現在大橋頭多換一次蘆洲支線、只早 1 分鐘的方案）

### 搜尋次數與剪枝（2026-10）

- 為什麼要搜很多次：func=route 的全日查詢是「時刻表輪廓」（profile）——從 start 搜一次得到最早到達，再從那個方案出發後 1 分鐘再搜，直到 end。每次只往後推到下一個出發，所以起站接駁車很密的時候（高雄有區間車＋高雄捷運到新左營），會一班一班接駁車重搜、都接同一班高鐵同時到達。高雄→東湖全日原本 126 次，其中 81 次只是換到更晚的接駁車
- 下界剪枝（`transferLowerBounds`）：每站到迄站最短行駛時間（相鄰停靠站間全部班次的最小值＋步行，反向 Dijkstra），標籤時刻＋下界 ≥ 上界就不展開（A*）。只有在知道上界後才有用
- 沿用上界：前幾次找到、出發 ≥ 這次 t 的方案依「最多搭 k 班」取最早到達當第 k 輪上界。下一次 t 不能超過這些方案的出發
- 反向跳過（`transferLatestDeparture`）：跟前兩次到達時刻＋班數都相同的方案（只重複一次就算常白算，第一次反向搜尋要載入沿線捷運時刻表約 0.1 秒），反向 RAPTOR（下車期限往前推；比 floor 早、或扣掉「起站到該站最短時間」後不比 floor 晚的剪掉）算最晚出發 L，下一次 t = min(L)。在 [出發, L] 出發的方案不會更早到、轉乘不會更少，所以只對（出發、到達、轉乘）的互不支配是精確的
- 驗證：42 組（含科工館、麟洛、山里、漢本往返捷運）四種組合（都關、只跳、只上界、都開）方案集合完全相同；搜尋次數 3363→2407、時間少約 18%。高雄→東湖 126→87 次、汐科→關山 83→48 次；捷運站往小站（例如東湖→山里 124→23 次）省最多，小站出發幾乎不用跳（班次少，本來就沒有重複）
- 長等候改晚出發（`transferShiftLongWait`）：方案中轉乘等候超過 30 分鐘（`TRANSFER_SHIFT_WAIT`），對最後一次長等候之前的部分反向搜尋最晚出發，再正向搜一次替換（同樣到達、班數不變）。例：東湖→漢本 08–12 查詢原本列「11:07 東湖出發、南港等 8 小時坐區間車 4046」，改成 18:49 出發。所以 end 查詢的少數方案出發會晚於 end
- 捷運時刻表每站只查一次並依時刻表群組（終點＋方向）分好（`stationDep`），每條營運路線只判斷群組、不逐班判斷

### 資料與演算法分離（2026-10 使用者要求）

- 使用者要求：純資料（靜態資料）一律存成 JSON，PHP 演算法讀檔，格式要讓 PHP 與 Node.js 都能解析（物件、陣列、字串、數字；不用正規表示式）
- `libs/txapi/transfer/settings.php` 讀 `data/transfer_settings.json`，以 define() 產生 TRANSFER_MAX_TRIPS、TRANSFER_HORIZON；`transferSettings('Router.MaxTrips')` 讀任一欄位；`transferDataFile('Seed')` 取檔案路徑（Files 對照表）
- settings 的 `BusStops`：車站附近多少公尺內的公車站牌都算，一站一站設定（主要車站與站牌較遠的車站；用法見 ai-assistant 的 SKILL，`route_regression.php` 檢查代碼）
- settings 另含 Distance（StationAliases、SplitSegments 山線區段、TripLineAvoidTags、THSRLineTag）與 GroupSources（捷運 LineTransfer／StationTransfer／TransferStations 讀哪些系統、OperatorAliases、SharedStationIdOperators、ZeroPadStationId）

### 驗證參考值（週一，2026-10，舊 func=route）

| 查詢 | 結果 |
| --- | --- |
| 基隆→東湖 08:00 | 115 自強 08:09→南港 08:44，步行→BL 南港→南港展覽館，步行→BR 到東湖 09:00（轉 2，derived：文湖線為模擬時刻） |
| 花蓮→臺中 08:00 | 最快：209 自強到南港轉高鐵 1311 到台中、走到新烏日轉區間車 12:14；直通：10:19 普悠瑪 271 到 14:36 |
| 南港→高雄 08:00 | 最快：高鐵 0207 到左營、新左營轉 161 自強 10:28；直通：109 自強 08:01→13:05 |
| 臺北→機場第二航廈 08:00 | 步行 7 分到 A1，08:15→08:54 |
| 新北投→小碧潭 | R-3 到北投換 R-1、中正紀念堂轉 G-1、七張換 G-3（轉 3） |
| 崁頂→淡水漁人碼頭 | V-1 到濱海沙崙換 V-2（轉 1） |
| 汐科→苑裡 | 區間快到南港轉高鐵到台中、新烏日轉區間車；或松山轉普悠瑪 |
| 150 組隨機起訖（週三 09:00） | 全部 0.1～0.3 秒；沒有方案的只有沒有班次的車站（新馬 TRA-7140） |

## 前端查詢需求（2026-10 使用者要求：做成台灣版 ekitan／jorudan 的核心轉乘查詢，只分星期幾與幾點出發）

轉乘查詢用 `app_trip/journeys`（見下方「客端 API」）；車站輸入快篩用 `func=stations`；每一站的時刻表用 `app_station/timetable`。

### 途中各站時刻 StopTimes 與站間行駛時間（2026-10 使用者要求）

- **使用者規則（2026-10-31 改）：捷運沒有整列車時刻表，StopTimes 只有上車站、下車站用車站時刻表的時刻，中間各站不參考各站時刻表，
  依站間行駛時間比例內插（`transferRideStopsSpread`，Source＝interpolated），前端開頭明確標註推算。**
  起因：TDX 新北環狀線站別時刻表有相鄰站同一分鐘的錯誤（景安＝中和、大坪林＝十四張＝秀朗橋），逐站對時刻表會對到錯的班次。
  舊規則（逐站推算這班車對到各站時刻表的哪一班、串成途中各站時刻）已停用；2026-11 起 runs.php 的整列車也不用於查詢（見「捷運整列車 runs」）。
  台高鐵給車次、捷運沒有車次給路線編號（`DisplayNo`／`DisplayNoType`）
- 使用者規則（站間行駛時間）：**以兩站間直接的資料為主，沒有才用該路線一站一站加起來推算**（時刻表與推算的差異可能是有沒有算停站時間）。
  `transferPatternTravel()`：起訖矩陣系統（機捷、淡海、安坑）用 metro_travel_od 的直接秒數，其他（S2STravelTime 只有相鄰兩站）用 metro_travel 累加。
  用在 RAPTOR 的到站、反向搜尋、下界（直接資料也加成邊，下界不高估）、核心 B 的一段全天可搭的車、StopTimes。改了之後機捷部分方案早到 1 分（例如環北→新北產業園區、機場第二航廈→高鐵桃園），
  其他系統不變；剪枝與不剪枝結果相同（8 組含機捷、輕軌）
- StopTimes 實作 `router.php`：`transferRideStops()`（`$arrSec` 下車站時刻）、`transferRideStopsSpread()`（捷運中間站內插）。
  整列車串車（runs.php，決定下車站時刻）：逐站「前一站離站＋兩站間直接行駛時間（＋停站）」，±1 分鐘內對時刻表（至少比前一站晚「行駛時間 × 0.6 − 59 秒」，transferRunMinDep：TDX 新北環狀線往新北產業園區的景安與中和、大坪林與十四張、秀朗橋站別時刻表同一分鐘，同分鐘不採用、改內插；不採用的那一班由 transferRunConsumeEarly 標成已用掉，否則第二輪會從它串出不存在的車，例如從十四張出發、其實是大坪林那班的重複）；有真實到站時間（機捷、高捷、新北捷運、輕軌）比到站——機捷 A8 普通車停站 4 分鐘等直達車，比離站會對錯
- 曾改用「時刻表相鄰兩站發車時間差的眾數」當標準行車時間（對到率較高），使用者指定改回站間行駛時間為主
- 試過「先定兩端再填中間」（使用者提議，2026-10）：先用點對點時長對到下車站時刻表，再把中途站按行駛時間比例分配後對時刻表。比逐站接著推差：
  上車站→倒數第二站，下車站對到率北捷 BL 78%→56%、高捷紅線 100%→25%、環狀線 94%→20%；中途站對到率也下降。原因是點對點時長與時刻表的差會隨距離累積
  （高捷紅線小港→岡山 TDX S2S 69.5 分、時刻表約 50 分，差 19 分；北捷 BL 全線差 1～3 分），超過班距一半就對到別班車；逐站推每段誤差不到 1 分，對到後歸零，所以不累積。
  兩種方法都對到下車站時，北捷 87～96% 相同、高捷紅線 0% 相同（點對點對到的是別班車）。維持逐站接著推
- 高捷 S2STravelTime 的 RunTime 都是 60 秒的倍數（120、180），整體比時刻表長很多；轉乘查詢的高捷到站（用 S2S）因此偏晚，屬資料問題
- 驗證（週一、全部營運路線每 7 班抽 1 班、整條線、不含終點站）：中途站對到時刻表的比例，北捷 BL 96%、R 96%、G 98%、O 100%，高捷紅線 100%、橘線 67%
  （O12 之後 S2S 與時刻表差 2 分以上），新北捷運環狀線 90%、安坑 100%、淡海 99%、高雄輕軌 99%、機捷 80%、新北 LB 71%，文湖線、臺中捷運 0%（只有模擬時刻）；沒有時間倒退

### 中長途分解：生活圈端＋幹線（2026-11 使用者設計，`app/trunk.php`）

- 起訖生活圈不相鄰（appRegionRule 套用）時，appCoreRoutes 不再整段搜尋（appTrunkBaseRoutes；組不出路由才退回整段）：
  1. 幹線站＝起點（終點）生活圈與相鄰生活圈的高鐵站、TraHubs 大站；起站（終站）本身是臺鐵站或高鐵站也算（直接上幹線：汐止直接搭對號、全程區間車接力）
  2. 生活圈端：起站→每個幹線站與一般查詢共用同一套找路（appCoreRoutes，參數同 journeys：前 APP_JOURNEY_ROUTES 條基本路由、帶補充路由，只多不搭高鐵；
     noTrunk）；不設排除／不搭高鐵／不搭對號三次搜尋共用同一次找路，不搭對號時濾掉補充路由切出的對號段。每站取原本演算法排序（轉乘次數 → 速度等級 → 里程 → 估計分鐘）的前
     AccessPerStation＝3 名（使用者規則 2026-11；本機比對 N＝2 會掉「高鐵台南轉沙崙線回嘉義」這類方案，N＝4、5 因 MaxCombos 上限反而擠掉好組合）。終點端對稱
     - 候選臺鐵大站依停靠屬性（TraHubs 的 e／w／s）挑選：只挑兩端有共同幹線的大站（臺北往高雄只用 w，南港、樹林、八堵只標 e 不列）；沒有共同幹線時不篩，由跨線交會站換車；
       起站是別條幹線的大站時照樣找其他大站（宜蘭只標 e，往臺中找北北基標 w 的大站）；往回坐一站的走法（汐止→南港、五堵→七堵）保留（使用者 2026-11）
     - 2026-11 本機驗證 88 組：第一頁依最早到達排序、過慢的排在後面，最早到達／最短行車時間／最少轉乘標的都是完整清單裡最好的，保底方案都在第一頁，各模式最快都不晚於 RAPTOR
  3. 每端依「生活圈端＋幹線估計（appTrunkQuick：同系統直達最短分鐘；東部往來西部經 Gateways 換車）＋另一端最好」每個系統留前 Keep 個幹線站
  4. 幹線（appTrunkLegs）：appNetworkRoutes 只用臺鐵／高鐵（systems 參數），同系統只取直達一段，東部往來西部可多一次轉乘
  5. 組合後過高鐵站經過規則（appTrunkHsrOk，與 appPrefixExtend 同判斷），並排除折返經過大站（appTrunkBackHub：生活圈端搭臺鐵經過的大站、幹線又經過，例如東湖→南港→臺鐵往回到七堵、內壢往北到板橋再搭對號南下；五堵→七堵這種往反方向一站不經過大站的照留）；
     2026-11 本機比對 16 組起訖：這兩項讓臺鐵小站出發的中長途路由少 10%～60%、時間快 0.03～0.07 秒，第一頁只少了往回坐的走法、多了比較快的終點端走法；「同路線只差轉乘站只留一條」沒有效果（空出的名額被補上），不採用；依估計取前 MaxCombos 條（臺鐵、高鐵幹線各至少一半）交回一般流程。段落帶 `_part`（access／trunk／egress），補充資料只改寫幹線段（生活圈端已在短程找路套用過），TRA.HubTransfer 在分解時不用；幹線段沒有直達車的（全程區間車）用補充路由的估計排序
- 參數在 transfer_regions.json 的 `Trunk`（Enabled 可關掉回到整段搜尋）。routes、journeys 的 meta.trunk 列出兩端留下的幹線站、候選數、組合數、耗時
- 區間車接力（TRA.LocalRelay）：區間車能直達、而且不是中長途的段不切（汐止→板橋不在臺北切開）
- 臺鐵跨幹線換車（使用者規則，transfer_regions.json 的 TraJunctions）：中長途臺鐵幹線段兩端的 TraTrunks 沒有共同的（例如花蓮 e、臺中 w），
  appTrunkLegs 多一個在交會站換車的版本（appTrunkJunctions）：東↔西在臺北、西↔南迴在高雄、南迴↔東在臺東；這三站的臺鐵換臺鐵不受生活圈轉乘限制（appRegionTransferOk）。
  花蓮→臺中不搭高鐵由 15:18 變 12:23 到（臺北換對號）
- 全程區間車（使用者規則）：不論起訖站都不必先到大站——分解的幹線段前後接臺鐵（先搭到大站、大站下車再搭區間車）時不產生區間車接力；
  改由 appTrunkMergeTra 把幹線前後相連的臺鐵段合成一段（五堵→松山＋松山→高雄＝五堵→高雄、臺北→豐原＋豐原→松竹＝臺北→松竹，標 _relayOnly、只套用區間車接力）。
  起站（終站）本身是臺鐵站時一定保留當幹線站（五堵往南沒有直達車也要能直接接力）。五堵→愛河之心不搭高鐵的區間車接力由 15 條降為 3 條
- 生活圈端：起訖站與幹線站在同一個轉乘群組（台北車站→臺鐵臺北、臺鐵臺北→高鐵台北）時直接步行（一般找路至少要搭一段車，找不到只步行的走法；
  修正前臺北→高雄要先坐臺鐵到板橋才上高鐵）

### 生活圈幹線規則（2026-11 使用者要求）

- 使用者規則：起訖站的生活圈不同而且不相鄰（跨越兩個生活圈以上）時用幹線判斷——高鐵或臺鐵對號的轉乘只能在起點、終點的生活圈或與它們
  相鄰的生活圈（起訖兩側都一律允許相鄰，所以臺南仍可當高雄目的地的換車點）；西部不列中途換幹線（新竹、苗栗、臺中換臺鐵或高鐵）；
  東部往來西部另外只能在北北基或高雄轉乘。只管「有一方是高鐵或可能搭對號的臺鐵（Class 不是 local）」的轉乘，區間車接力、捷運之間不受限制
- 生活圈以縣市為集合：北北基、新竹縣市、嘉義縣市、彰化與南投（南投只有從二水延伸的集集線）各一區，其他縣市各自一區；key 是代表地名的小寫拼音。
  車站表 `libs/txapi/transfer/data/transfer_regions.json`（Regions、Adjacent 雙向、East、Gateways）；臺鐵依 TDX 車站地址、高鐵依 LocationCity、
  捷運輕軌依系統產生（機捷 A1～A6 在北北基，其餘含林口 A9 在桃園，林口是使用者指定）。新車站不在表裡時不檢查，要人工補
- 實作 `app/routing.php`：appRegionRule（套用時回傳允許的生活圈）、appPrefixExtend 逐段檢查（找路組合時就剪掉，省下後面的組合與串接；
  同一鐵路系統在交會站換線不算轉乘）、appRouteRegionOk（補充資料切開後的路由再檢查一次）
- **相鄰不能直接排除**（使用者指示）：高雄、臺南相鄰的車站可能同時透過高鐵台南或左營轉乘
- **高鐵站經過規則**（使用者規則，以生活圈判斷：**同一生活圈內不檢查**，汐止從南港、台北、板橋上高鐵都要列；上車、下車兩端對稱）。
  **只對 HsrPassCheck 的上下車站檢查**（transfer_regions.json：桃園、新竹、苗栗、彰化、雲林、嘉義、台南；南港、台北、板橋、台中、左營停靠的直達車多，不檢查，所以桃園、中壢經由板橋上高鐵可以；appHsrPassChecked）：
  - 下車後的轉乘路線不能再經過另一個生活圈的高鐵站（含它轉乘群組的車站，appHsrStationOf）：appHsrRideOk。例如高鐵台南下車轉沙崙線，再經新左營或紅線左營站往高雄
  - 上車前不能先經過另一個生活圈的高鐵站不搭（appHsrPassed 記下上車前經過的高鐵站）：appHsrBoardOk
  - 高鐵中途會經過起點（終點）生活圈「有接其他鐵路」的高鐵站時，要從那一站上車（下車）：appHsrBoardOk。例如中壢不搭臺鐵到板橋上高鐵再經過桃園。
    彰化、雲林、嘉義高鐵站轉乘群組沒有其他車站（appHsrLinked＝false），不算
  - 高鐵站的轉乘群組只含直接相連的車站（左營：新左營、高捷左營），不會誤殺
  - 已知資料缺口：桃園、內壢、中壢的臺鐵站沒有轉乘群組（沒接機捷老街溪 A22、環北 A21），路網上到不了高鐵桃園站
- 起因：效能（城際多樣性保底之後 journeys 約 2.3 倍）與大量中途無意義轉乘。前 50 條路由（正式站舊版）套兩條規則的刪減：
  汐止→愛河之心 33（保留 17）、五堵→愛河之心 30、臺北→高雄 41、新竹→高雄 33、基隆→屏東 43、臺北→臺中 21、花蓮→臺中 20、台北車站→南屯 14

### 城際多樣性保底（2026-11 使用者要求）

- **2026-11 改用 RAPTOR 補充**（使用者規則）：路由會經過臺鐵或高鐵時，journeys 用 RAPTOR（transfer/router.php 的 transferRaptor）找三種模式各一班：
  使用者的排除條件本身、再加「不搭高鐵」（FastestNoHSR）、再加「只搭區間車」（不搭高鐵也不搭臺鐵對號，FastestLocal，取代原本的「不搭臺鐵對號最快」FastestNoExpress）。
  原本為了保底另外用各位元呼叫 appCoreRoutes 的做法拿掉。
  - **RAPTOR 要遵守使用者的找路條件**（2026-12 修正）：RAPTOR 直接在時刻上搜尋、不經過路由，原本補進來的班次不受 `via`、`max_transfers` 限制
    （臺北→新竹 via 臺鐵桃園卻補了高鐵方案；臺北→臺東 max_transfers=0 卻補了轉一次的高鐵＋臺鐵並標最早到達）。現在指定 `via` 時不跑 RAPTOR
    （與路網主幹相同，只用符合條件的路由）；指定 `max_transfers` 時 RAPTOR 找到的班次轉乘超過上限就不用（appJourneyRaptorSupplement 的 $maxTransfers）。
    找路由時的次數是照路線算的，同一條線沒有直達車、中途多換一次的要排完班次才知道，所以排完再擋一次（`appJourneysWithin`，旅程在 `appTripsFind` 最後也擋，2027-01）。指定路由（routes）不擋。
    沒帶這兩個參數的查詢結果不變（路由回歸測試與改前逐字相同）
  - **2026-11 改為 RAPTOR 只跑使用者目前的模式一次**（使用者規則）：沒排除＝全部最快、排除高鐵＝不含高鐵最快、排除對號＝不含對號最快、都排除＝都不含最快；
    兩種保底模式只從原本的演算法串出的方案挑（不另外找路由、不跑 RAPTOR）。用戶主動勾選該模式時 RAPTOR 就會找出該模式最快的一班。
    本機 20 組起訖 × 4 種排除條件：計算時間 −12%（RAPTOR −39%），方案數與列車數不變；333 個標籤 27 個變晚（18 個晚 1 分，
    其餘 12～64 分：內壢、桃園→愛河之心不搭高鐵經新竹接對號、中壢→林邊、臺北→臺中與往南屯只搭區間），勾選該模式後全部找得回來。
    另外對保底模式各找一次路由（appCoreRoutes）的做法比對過：路由數 1.8 倍、時間與 dev 相同，多半仍追不回來，不採用
  - 只找使用者設定的出發時刻之後最早到達、或抵達時刻之前最晚出發的一班（不查整個時段）
  - 出發時刻模式：用原本的演算法在該模式已找到的最早到達當上限剪枝（2026-11 起同一分鐘到也放行：同時到但轉乘較少、出發較晚的可以補進來，由 appJourneyCovered 判斷；找不到就表示原本的已是最佳）；找到時用**固定路由回查法**倒回
    （使用者規則 2026-11，appRaptorFixedLater）：路由固定，以抵達分鐘當期限做反向串接（appChainRouteBack，逐段改搭最晚趕得上的班次），用 appJourneyOut 轉成方案。
    不換路由：換上車站才能更晚出發的（例如永春→高雄只搭區間車，換到臺北上 2013 次可晚 1 小時 41 分），原本的演算法多半已有那個走法，最後一起排序篩選；
    RAPTOR 只是補充。板南線 390 次比對：與反向 RAPTOR＋重算相同 64%，其餘中位數早 6 分出發；每次 1 毫秒對 33 毫秒。抵達時刻、末班模式的反向搜尋是主搜尋，不變
  - RAPTOR 補充不超出出發時段（2026-11）：往後延（appRaptorFixedLater）不超過時段結束，RAPTOR 的班次本身在時段結束之後出發的不列。
    全台隨機 400 組（10 個系統、隨機出發時刻與排除條件）對照只用 RAPTOR：最早到達從未被 RAPTOR 比下去；放行同時到之後，合併版一定等於或優於只用 RAPTOR
    （同時到時轉乘較少、出發較晚 21 組優於；原本 4 組被上限剪掉的同時到、轉乘較少方案補上）
  - 抵達時刻模式（前端「到達的列車」）的對稱（2026-11 本機驗證 14 組起訖：出發模式每個方案以抵達時刻改查、抵達模式每個方案以出發時刻改查，237＋219 筆都找得到同樣好或更好的）：
    RAPTOR 反向搜尋以原本演算法已有的最晚出發當下限（各搭車班數依序找，下限提高到目前找到的；只找不早於它的），比對 56 組結果相同、RAPTOR 少 49%；
    保底標籤與「整體代表方案」比對時，抵達時刻模式用最晚出發的那筆（與保底同一種挑法），修正前淡水→新店這類純捷運會多標不搭高鐵最快、只搭區間車最快
  - 原本的演算法已有同樣好（同時或較早到、同時或較晚出發、轉乘不多）或同一組班次的方案時用原本的（appJourneyCovered），不重複列；
    使用者條件本身的那班沒被涵蓋就併入方案一起做互不支配，其他兩種模式當保底代表（appRaptorJourneyOut 轉成方案格式，_sig 與原本同一種班次代碼）
  - 各模式排除的臺鐵、高鐵班次（appRaptorBan）設在路網資料的 tripBan，transferRaptor／transferLatestDeparture 逐站取班次時直接略過（不複製路網資料）；下界用完整路網算，各模式共用
  - 倒回後的重算用剛找到的抵達時刻當上限剪枝（抵達時刻模式用期限）；2026-11 本機比對 74 組起訖＋24 組抵達時刻、首班、末班查詢輸出完全相同，RAPTOR 部分少約 17%
  - 倒回檢查的效益（2026-11 本機量測，板南線永春、忠孝復興往東部、南部、雲嘉 390 次）：87% 能晚出發（中位數 22 分，最多 210 分），途中最長候車中位數 30→9.5 分；
    journeys 裡拿掉倒回時 72 組有 26 組第一頁不同（代表方案提早 2～39 分出發同時到），只省 7%，所以保留
  - 2026-11 本機比對：16 組起訖 07:00 起第一班車，RAPTOR 單次約 0.08 秒；原本演算法落後的（內壢經新竹接 107 次、花蓮經臺北換車、
    新竹高鐵台中換直達車、區間車在橋頭轉紅線）由補充補上；其他 RAPTOR 佔優勢的邏輯不整合回原本的演算法（使用者指示）
- 原規則（2026-11 早期）：沒勾任何排除車種（extra＝0）、路由會經過臺鐵或高鐵時，journeys 一定要有「不搭高鐵最快」與「不搭臺鐵對號最快」的方案，讓選擇多元。
  **不可以直接刪除沒效率的走法**（使用者指示，路由清單的繞遠／重複走法先不處理）
- 實作 `app/journey.php`：`APP_JOURNEY_DIVERSITY`（標籤 → extra 位元，要加保底就加一行＋前端語言檔加 `journey.tag.<標籤>`）；
  appJourneysCompute 另外用每個位元呼叫 appCoreRoutes（併進候選、用該位元取班次），從全部方案（互不支配與繞遠篩選之前）挑符合該位元的最快方案
  （appJourneyAllowed：臺鐵依實際列車等級、高鐵整段），一定列入並標籤（與 Fastest 同一方案時不另標）
- 起因：一般找路展開前依「估計分鐘＋轉乘×10」只取 NetworkLimit 條，高鐵很快時臺鐵直達會被擠掉（汐止→愛河之心 50 條全是高鐵）；
  營運業者保底的 main:TRA 又被「高鐵到台中再轉臺鐵」這種臺鐵里程較多的混搭路由滿足，臺鐵直達補不回來。保底多找一次路由才串得到
- 回歸測試影響：保底方案也參與最少轉乘標籤的比較，轉乘較少的臺鐵直達可能接手 FewestTransfers

### 生活圈內的多元性保底（2026-12 Melix 設計，`app/localdiv.php`）

- 起因：汐止→中原（星期日 09:00）「09:06 區間車在臺北下車轉板南線」被同類別（臺鐵區間）的板橋那班蓋掉，旅客模式只列出 09:56 自強在臺北轉的那班；
  走法類別只看主要運具、互不支配也會淘汰晚到又多轉的走法，臺北生活圈內不同轉乘點的走法沒有保底
- 套用條件：起訖站都在 `transfer_regions.json` 的 `LocalDiversity.Regions`（目前 taipei，北北基）同一個生活圈，起訖站的公司不同、而且都不是 `SkipOperators`（臺北捷運）。
  同一間公司（汐止→樹林都是臺鐵）不套用。研究模式、旅客模式（search_time）都套用；指定路由（routes）、經由（via）不套用；max_transfers 時轉乘超過上限的不補
- 1. 最短距離：生活圈內路網（不搭高鐵）移動距離最短的路線（Dijkstra：站距 transferRideDistance 加總，步行轉乘＝步行分鐘 × transfer_seed.json 的
  `WalkEstimate.MetersPerMinute`；同距離取轉乘少；不連續步行）。路由清單沒有時補進去一起串接。步行原本算 0 公里時會挑出臺鐵、板南線並行區段換來換去的走法
  （板橋→萬華走到龍山寺搭板南線到臺北、頂埔→南港展覽館換 4 次），改用步行距離後就不會
- 2. 轉乘樞紐（`Hub`＝TRANSGRP_taipei）：從路由清單挑在臺北車站下車換車（前後都是搭乘段的步行轉乘；起訖站本身在臺北車站時頭尾的步行不算）、
  不搭 `HubExcludeSystems`（高鐵：不在臺北轉高鐵）、整條不離開生活圈的路線，依估計分鐘（EstimatedMinutes）由快到慢：
  第一條比路由清單最快的估計慢 `HubSlowerPercent`% 以上就整個不加；之後的要在第一條的 `HubSpreadPercent`% 內，
  而且去掉第一段（起點那一段）與最後一段（往終點那一段）後經過的路線和已選的完全不同；最多 `HubMaxRoutes` 條。
  含高鐵時第一條會是「臺北轉高鐵到板橋」（估計 40.8 分），其他都超過它的 10%，而且它最早一班 10:44，所以排除高鐵
- 每條保底路由列最好的一班（appJourneyRepCmp：出發時刻模式最早到達、抵達時刻模式最晚出發；研究模式在時段內），一定列出（不受 limit 截掉），帶 `LocalPick`（`ShortestDistance`／`Hub`）
- 2026-12 本機（星期日）：汐止→中原 09:00 多出臺北轉板南線到新埔、臺北轉淡水信義線經古亭到景安、臺北轉機捷到新北產業園區（Hub），
  南港轉板南線經忠孝新生到景安（ShortestDistance）；路由回歸案例（旅客模式、研究模式）只有這組起訖有變化；計算時間在誤差內（保底本身約 0.002 秒）

### 查詢限制與錯誤代碼（2026-10 使用者要求）

- 同一 IP 每分鐘、每小時的查詢次數上限（`libs/txapi/querylimit.php`，設定見下方，例如每分鐘 60 次、每小時 1000 次；`/txapi/transfer`、`/txapi/finder` 與 public_、app_ 合計，func=help／list 與後臺身分不計），來源網域不限；
  IP 用 REMOTE_ADDR（主機前面的 CDN 需已換成真實 IP），計數存 `download/tdx_proxy_files/cache/querylimit.sqlite`（只存雜湊）
- 查詢時段有上限（`QUERY_MAX_RANGE_MINUTES`；使用者當初的決定是回歸 railtime 原本「間隔不要超過三小時」，例如 180 分鐘）：app_trip 的 end − start（只給一端時補這個長度）
- 上限在 `custom/libs/config.json`（沒寫的用 `libs/config.json` 預設值）（QUERY_RATE_LIMIT_PER_MINUTE、QUERY_RATE_LIMIT_PER_HOUR、QUERY_MAX_RANGE_MINUTES）；錯誤代碼表 `libs/txapi/errors.php` 的 `APP_ERRORS`（40001、42901、42902 等），`/txapi/errors` 查詢

### 捷運整列車 runs（2026-10 使用者要求：起訖站時間越接近正確值越好，依路線資料不同用不同演算法）

- **2026-11 使用者規則：查詢不用整列車（`TRANSFER_USE_RUNS`＝false）。** 捷運查 A 站到 B 站時，班次一律取 A 站官方公告的車站時刻表
  （營運路線 pattern＝發車＋站間行駛時間，下車站推算），除非是沒有公告各站時刻表的路線（文湖線、臺中捷運，車站時刻表本身是模擬的）。
  理由：捷運的車可能從中間各站發車（首班車），不像火車都從起站出發；各站時刻表也有錯（環狀線景安＝中和），串車會串出不存在的車。
  不要再提議用複本時刻表辨識或上下車站兩表配對修串車（使用者否決）。runs.php 保留但不用；app_line/timetable 的捷運因此改用營運路線首站發車推算（`app/line.php`）
- 營運路線的短程車：`transferPatternReach()`（列車終點在營運路線上就只到終點站）。RAPTOR 順向依「能搭到第幾站」分組各掃一次
  （`transferPatternReaches()`、`transferPatternDeparturesReach(..., true)`），反向與核心 B（transferLegTrips）只取開得到下車站的車（`transferPatternDeparturesReach()`）。
  模擬驗證：象山 07:00 往北投、07:05 往淡水，象山→淡水只會搭 07:05（原本 pattern 會算成搭 07:00 直達淡水）
- 以下是整列車的做法（停用中）：

- `libs/txapi/transfer/runs.php`：有真實站別時刻表的路線（`transferRunsRealLines()`：metro_group 有 source＝timetable）把各站時刻表串成整列車，再依停靠站序分組成路線（`$d['mroutes']`），
  RAPTOR 以路線掃描（`transferMRouteNext()` 二分搜尋；`fifo`＝各站時刻隨班次遞增）；只有模擬時刻的路線（文湖線、臺中捷運）仍用 pattern
- 串接：每條營運路線先只從首站發車串（蘆洲支線的車要從蘆洲串，不能在大橋頭被當成新的一班），再從各站沒被串到的班次串；
  每站 `transferRunMatch()`：直接行駛時間推算 ±90 秒 → 對不到改用 `transferRunSegmentMode()`（兩站時刻表發車差的眾數，例如高捷 O12→O13 資料 4.3 分、時刻表 2 分）
  → 再對不到時放寬到 10 分鐘但要「最接近的一班差距小於前後班距 1/3」（深夜時刻表的行駛時間和白天不同）
- 未對到的站：前後都有對到 → 按行駛時間比例內插（interpolated）；之後都沒有 → 最後對到的時刻＋行駛時間×這班車已對到區段的「時刻表÷行駛時間」比例（estimate，限 0.5～1.5）
- 週一中途站對到時刻表：北捷 BL／G 100%、R 99.8%、O 99.9%，高捷 100%，新北 LB 99.9%、環狀線 93.5%，安坑、高雄輕軌 100%、淡海 98.5%，機捷 78%（A13 有不在 A12 時刻表的班次，屬資料問題）
- 修正的既有錯誤：pattern 時代短程車（終點在營運路線中途）會被當成開到營運路線終點（例如象山→淡水搭往北投的車直達淡水）；runs 之後 0 筆
- 快取：`sqlite/transfer_runs_<星期遮罩>.ser`（約 6 MB／天，資料庫建置時間或 runs.php 改了就重算，建置約 1.3 秒、峰值記憶體約 100 MB；讀快取約 0.1 秒）
- 驗證：15 組含捷運、輕軌的起訖 06–10 時，剪枝與不剪枝結果相同

### 轉乘實景影片（2026-10 使用者要求）

- railtime 的轉乘資料（`ttlib/data.js` transStation 的 `video`，鍵是出發的車站或路線；`calc_tymetro.html` 的臺北車站轉乘導覽）有特定兩站間的 YouTube 影片（作者 melix7），
  整理成 `transfer_seed.json` 的 `Videos`：`From`、`To`（StationUID，有方向）、`Type`（YouTube）、`ID`、`Title`、`Source`、`Ref`（railtime 的 transStation id）、`Note`
- 方向用 YouTube oEmbed 的影片標題確認（例如「轉乘-南港站台鐵轉捷運」＝TRA-0980→TRTC-BL22）。臺北車站「台鐵高鐵轉機捷」「機捷轉台鐵高鐵」同時掛在臺鐵與高鐵；頭前庄、景安、大坪林只有捷運轉環狀線一個方向
- 共 25 筆（13 個轉乘點），全部對得到轉乘群組裡的轉乘。查詢時直接讀（`network.php` 的 `transferSeedVideos()`／`transferVideos()`）；
  輸出在 app_trip/journeys 的轉乘步行段、groups 的 Transfers、public_station 的轉乘，網址由 `transfer_settings.json` 的 `Media` 樣式補上

### 車站搜尋（search.php）

- 使用者規則：基礎 API，輸入站名快篩，模糊比對前十筆；參考 railtime（`TT.fn.findStationByString`：臺→台、英文比對手寫的 estring＝拼音＋英文），
  建立中文字與英文字的所有可能：台北／臺北都能搜到，英文用 TDX 英文站名與中文站名的漢語拼音
- 自動產生、不逐站手寫：`data/hanzi_pinyin.json`（Unihan：讀音取 kMandarin、kXHC1983、kTGHZ2013、kHanyuPinlu 聯集，多音字全列；異體只取簡繁與字形層級 kHKGlyph，
  避免 kMatthews 把 綠／氯 這類不同字歸一）＋ `transfer_settings.json` 的 `Search`（ExtraFold、Aliases 例如 北車、權重）
- 比對欄位：中文站名（含去掉「車站／站」、括號內別稱）、別名、站碼與 StationUID、英文、拼音（多音字組合）、拼音首字母；
  方式：完全相同＜開頭＜包含＜依序包含（台車→台北車站）＜英文差一個字母（banciao→板橋）
- 字典重建：`php agent/skills/rail-transfer/scripts/build_hanzi.php`（自動下載 Unihan.zip）；回應有 `missingChars` 時表示站名用到字典沒有讀音的字

## 客端 API（libs/txapi/app/，2026-10 開始）

規劃文件是使用者的「TimeLink 客端 API 規劃」。`finder`、`transfer` 維持現狀（Guest 也能用），客端用的穩定格式另外放：

- `public_`：不分身分、可快取（ETag）；`app_`：同一路徑依 Authorization 判斷 Guest／Member（會員系統還沒做，全部 Guest，只有同一 IP 查詢次數限制）
- 架構：兩個演算法核心＋組合。核心 A 路由演算法（不看時刻，含同系統快慢車展開）；核心 B 點對點時刻表（兩站間直達班次，三種排序）。
  組合：routes＝A、direct＝B、route_trains＝route 每段 B 再串接、journeys＝A→每段 B→串接＋RAPTOR 補充→去重複→分類排序（計算管線見 app/journey.php 的 appJourneysCompute）
- 查詢流程：① 找所有路由 → ② 路由層排除（bit 2 去掉高鐵、bit 1 去掉含臺鐵 express 段）→ ③ 每段取時刻 → ④ 列車層排除（在核心 B 取時刻時就排除，
  因為串接每段只接最早到的那班，取完再濾會漏掉區間車組合）→ ⑤ 分類排序（最早到達、最短行車時間、最少轉乘）
- `extra` 是排除位元（2026-10 使用者改定）：bit 1＝不搭臺鐵對號（莒光、自強以上），bit 2＝不搭高鐵，3＝兩者都不搭；預設 0 不排除
- 慢車／快車：`transfer_seed.json` 的 `ClassChange`（臺鐵依車種代碼，LocalTypeCodes 6、7、10 是慢車，其他都是快車；高鐵、機捷依停靠站）。
  換車站在補充資料 `transfer_route_supplements.json` 的 Meta（appRelayStations、appClassChangeStations 讀 appSupplementMeta）：區間車接力 10 站（臺北、新竹、彰化、嘉義、高雄、潮州、枋寮、臺東、花蓮、蘇澳新，都已有同站換車；枋寮是 TrainChangeAuto 自動選到）；高鐵台中、機捷 A8 換車
- 路由代碼 `route`：`車站.連接.車站…`，只用英數字與 `-` `.`（各種網址編碼都不會動）。連接＝路線代碼、業者代碼（`TRA`／`THSR`＝系統直達段，不分路線查站到站）（可接 `local`／`express`）或 `walk`／`walk-<分鐘>`；
  關鍵字要整個元素完全命中（名稱在第一個 `-` 之前）。解析與驗證在 `app/route.php`，`/txapi/public_info/route` 可直接檢查
- 核心 B（`app/timetable.php` 的 appCoreDirect）：用 transferRouterData（與 RAPTOR 同一份路網時刻）＋ transferLegTrips 取兩站間每一班，取資料時就依 extra、class 排除；
  環狀線（高雄輕軌）兩個方向都到得了時，行車時間中位數超過最短方向 1.5 倍的方向不列
- 班次代碼 `RunCode`（帶給 app_train/stops）：臺鐵、高鐵＝train_key（TRA-1132）；捷運整列車＝`SYS-LINE-R<sha1(mroute key) 前 8 碼>-<班>-w<星期>`；
  營運路線（文湖線、臺中捷運等沒有真實站別時刻表的）＝`SYS-LINE-P<雜湊>-<站序>-<時刻群組>-<秒>-w<星期>`。單站時刻表的捷運班次用「時刻群組＋發車分鐘」對回整列車。
  `Train` 只放真實車次代碼（臺鐵、高鐵＝RunCode）；捷運沒有車次，`Train`、`TrainNo` 一律 null（系統編的代碼不能被前端當車次顯示）
- 途中各站與通過站：journeys、route_trains 的搭乘段帶 `StopTimes`（appRideStopTimes：transferRideStops＋appPassStations 插入通過站 `Pass`＝true），只對最後回傳的方案算（appJourneyStops）；
  app_train/stops 的 `pass=1` 同樣插入通過站。通過站只算 appClassHasSplit 的系統（臺鐵、高鐵、機捷），沿用 appTrainPath 找兩停靠站間的路線；其他捷運的 lineStations 含支線（見下），不補
- 核心 A（`app/routing.php`）理念（使用者）：從路網與轉乘站推導所有可能，推導途中遇到排除條件就整串剪掉；**寫死的只能是通則**，其他取捨一律放設定檔（transfer_route_rules.json），能用排除名單做到的就編輯名單，不加死碼。
  - **綜合指數找路（2026-11 使用者規則，app/indexroute.php）**：短程查詢（同生活圈、相鄰生活圈）與中長途分解的生活圈端共用（以幹線站為目的地和去幹線站轉車的交通行為相同）。
    不用 Deeper 依轉乘次數截斷（轉乘多但真的快的走法會被丟掉，RAPTOR 才會找出比原本演算法快的走法），改依綜合指數取前 Search.IndexK（20）條不繞圈的路徑：
    指數（分）＝站間行駛分鐘加總＋中間站數 × IndexStopMinutes（1）＋每次轉乘的步行分鐘＋要轉搭那一站的全天平均班距一半（appHeadways：平日每方向「末班−首班」÷（班數−1），
    捷運用車站時刻表、臺鐵高鐵用停靠，快取 app_headways.ser）；起站第一次上車不加候車，同一鐵路系統在交會站接續（系統直達段）不加候車、算一站停靠。
    搜尋：車站層級路網的 A*（啟發值＝反向 Dijkstra 的行駛＋步行下界），每次取指數最小的部分路徑，搭某條路線到該路線上的決策站（轉乘站、支線分岔站、迄站群組）；
    排除規則沿用 appPrefixExtend、appRoutePatternHit，延後到從佇列取出時才檢查；同一站（依抵達路線）最多展開 K 次；下界超過「最好的 × IndexCutoffRatio（2）＋ IndexCutoffPlus（30）」停止。
    同一路由代碼、不同路線串（豐原→大甲經成追線、經彰化）分開算，appCoreRoutes 再合併成 Paths。路由帶 `Index`；生活圈端（appTrunkAccess）依 Index 取前 AccessPerStation 名。
    十四張→松山：大坪林→古亭→松江南京（轉 3 次）原本排第 14（每次轉乘加 10 分），改後第 2（指數 50.0，直達 46.1）。
  - **只跑綜合指數（2026-11 使用者選方案 A；規則：演算法必須完全優於或等於原本的，最佳解不能變差）**：短程與生活圈端只用綜合指數找路，不再跑原本的 Deeper 列舉。
    曾做過「原本的找路與指數各跑一次取聯集」（Search.IndexUnion），沒上過 dev 也沒 deploy，已刪除。
    補強（單用指數前 K 名會漏「某個出發時刻才最好」的走法）：
    - 直接轉乘演算法（Search.IndexOneTransfer，appIndexOneTransfer）：起訖（含同群組車站）所在路線兩兩配對，同線列直達、不同線時兩線上的轉乘站同站或同群組就是一次轉乘，補上指數截斷會丟掉的轉乘少但慢的走法。
    - 起訖兩端同群組的每個車站各自至少 Search.IndexPerEnd（3）條：主搜尋已經有 3 條用到該站就不另外找；不夠才限定該站再找一次，
      截斷線沿用主搜尋最好的指數（bestHint，找不到的站不必探到自己的截斷線，汐止→板橋這類段落 1764 次展開降到幾十次）。不當轉乘站的別名站（臺北-環島）不當下車站。
    - 已經過迄站排除名單夥伴站（DirectPairs）的部分路徑提早丟棄（迄站一定會經過，之後必然違反）。
    - 最少轉乘保底（Search.IndexMinTransfer＝3）：直達與一次轉乘都沒有時，用原本的列舉只找最少轉乘那一層（appNetworkRoutes deeper＝0，0.001～0.006 秒），依指數取前 3 條。
      指數搜尋每站（依抵達路線）展開上限會被之後才違反規則的部分路徑用掉：興南→淡海新市鎮的高鐵走法佔滿紅樹林，機捷直達台北車站轉淡水線（轉 2 次）排不進來，
      使用者選「轉乘最少」排序時第一筆變成轉 3 次。補上後與 dev 一致（環北→大直、領航→耕莘安康院區同）。
    - 生活圈端最少轉乘：轉乘最少的走法不在依指數的前 AccessPerStation 名時另外附上（appTrunkAccess 的 extra）。
      古亭→臺鐵松山前 3 名是經臺北、松江南京、東門轉乘的，直達（松山新店線）排第 4，古亭→新竹新莊「轉乘最少」因此從轉 2 次變成轉 3 次。
      附上的走法組出的組合不參加 MaxCombos 的估計排序（不擠掉原本選得到的）；組合裡搭乘段數最少的一條都沒選到時，每個幹線系統補估計最好的一條。
      試過「跳過從另一個臺鐵大站搭臺鐵進幹線站的生活圈端走法」：忠孝復興→南港─臺鐵→臺北再轉西部幹線往斗六、東湖→南港往高雄這類（南港沒有直達車）是正當走法，會漏，撤掉。
    - 生活圈端臺鐵接駁（使用者規則 2026-11，AccessRail、RailCombos）：幹線站不是臺鐵（高鐵站）時，依指數的前 AccessPerStation 名都沒搭臺鐵，
      另外留指數最好、有搭臺鐵的一條（台北小巨蛋→高鐵台北：松山新店線到松山搭臺鐵到臺北排第 4）。平常比捷運慢，但接得上早一班高鐵
      （台北小巨蛋→苗栗 11:48→12:57，只走捷運要晚 1 小時；中山→臺中捷運同類）。它組出的組合不參加 MaxCombos 的排名，另外依估計留 RailCombos（4）條；
      這些路由帶 _railAccess 段落標記，appCoreRoutes 標 RailAccess，不佔 journeys 前 limit 條的名額、一律帶上——第一版沒有另外附加，
      多出來的組合把「松山搭區間車接力到豐富」這類路由擠出前 25 條，反而多丟 18 個方案。
      驗證：100 組 × 平日週六 × 5 時段 × extra 0～3（4000 次）與不加比，遺失 0、各排序第一名全同、多 5 個較好方案；
      與改用綜合指數找路前（9119e01）比，找不到同等或更好替代的方案 133 → 128。速度：清空路由快取 0.307／0.274 → 0.314／0.281 秒、快取命中 0.164／0.156 → 0.170／0.153 秒（誤差範圍內）。
    - 生活圈端臺鐵大站候選依路網距離（使用者規則 2026-11，appTrunkNetDist）：從起站沿路網往外擴展（各路線相鄰兩站、轉乘群組內的車站，長度用座標直線距離；不走高鐵），
      依第一次碰到的距離排序臺鐵大站（高鐵站仍依直線距離）。臺鐵是路網不是單線：文心中清往外先碰到臺中（9.0 km）、豐原、彰化（20.0），
      經成追線才到海線的沙鹿（29.9）、清水；直線距離會把海線排在彰化前面，往南的順向大站彰化進不了候選，大慶往南直達的組合因此做不出來。
      順向大站規則（與 TRA.HubTransfer 相同）：選出的臺鐵大站都不比起站更接近另一端時，依路網距離補一個順向大站（範圍含相鄰生活圈）。
    - 營運業者保底條數（Search.CoverCounts）：全程區間車（main:TRA.local）保底 2 條，大慶、松竹這類不同上車站的區間車接力各留一條。
      補進來的全程區間車依「里程換算的行駛分鐘＋轉乘步行分鐘」（appRouteLocalMinutes）挑最短的（使用者規則 2026-11），不用估計分鐘（依最快的區間快算，會偏向別條）：
      台北小巨蛋→高鐵苗栗經松山的接力（2253 次松山直達豐富）原本被經板橋的擠掉，最少轉乘從 1 次變 2 次。100 組各標籤代表方案不變，速度持平
    - 區間車接力最快路徑保底（Search.LocalRelayBestExtra＝extra 0、3；LocalRelaySpeedKmh）：只搭區間車的人永遠搭最慢的車，比的是走最短的路。
      全程區間車接力候選裡「里程 ÷ 區間車平均時速＋轉乘步行分鐘」（appRouteLocalMinutes）最小的一條，展開前（NetworkLimit 之外也展開）與交給串接前都保底。
      起因：九張犁→都會公園只搭區間車，接力路由的估計分鐘用最快的區間快（嘉義→岡山 67 分，一般區間車 101 分），停區間快的岡山被高估，
      新烏日→橋頭（12:16 到）被刷掉；只比里程時，前幾名只差 0.3 km，捷運烏日站與臺鐵烏日站步行 8 分沒算進去，挑到的反而趕不上 3167 次。
    - 串接時依排除條件分開做互不支配（appChainPareto 的 $modes，journeys 用）：使用者條件再加上不搭對號、不搭高鐵、都不搭，各條件只在可以搭的組合裡比，
      任一條件下沒被淘汰的都留下（全搭時被「區間車＋對號、同時到、晚出發」淘汰的組合，在只搭區間車時可能是最好的）。
      注意：串接本身是每段挑最早到的車，中途有對號超越時不會產生全程區間車的版本（九張犁 08:04 的 3167 次在 extra=0 被串成「3167→105 自強→3167」），
      全程區間車靠區間車接力路由產生，不靠這裡。
    - 研究模式（時段查詢，不是 search_time）只列時段內的班次（使用者規則 2026-11）：appJourneysCompute 在串接與 RAPTOR 補充之後，出發時刻（by=arr 是抵達時刻）不在時段內的拿掉，
      RAPTOR 抵達時刻模式往前找到時段開始前就抵達的不再列出；旅客模式（search_time）才盡可能提供班次（首末班、時段外的最佳解）。full_search 本來就只留時段內的
    - 旅客模式 deadline 校驗（使用者規則 2026-11）：從查詢時刻起第一班車到達的時間是 deadline，比它早到的組合都要找到。search_time 的 RAPTOR 補充：
      出發時刻模式出發不受時段結束限制、到達找到營運日結束（不受 Router.HorizonSeconds）；抵達時刻模式搜尋下限不受「時段開始前 6 小時」限制，以已找到的最晚出發剪枝。
      驗證：100 組 × 4 個時刻 × extra 0～3 各條件最快一班 1512／1512 等於標準答案（基本演算法全日串接＋不限時段的 RAPTOR）；長途小站清晨、晚間 20 組 0 漏。
    - 機捷桃園段往返臺北經臺鐵中壢（補充資料 ViaTra，使用者規則 2026-11，手動維護）：機場第一航廈～老街溪的車站往返臺北生活圈時，
      路由經過臺北、板橋轉乘群組之後到機捷下車的那一段，換成「臺鐵 臺北／板橋→中壢 → 步行老街溪 → 機捷」（回程對稱）。整條路由層級的 Logic
      （APP_SUPPLEMENT_ROUTE_LOGIC，不是逐段改寫）；換掉沿途車站，所以自己重新跑 appPrefixExtend 與 appRoutePatternHit；每個樞紐站最多 MaxRoutes（2）條
      （appCoreRoutes 依估計由好到壞先到先留）；樞紐站前一段已經是臺鐵的不改（在樞紐原地換臺鐵，和另一個樞紐那條重複）。
      原因：台電大樓→興南的指數前 20 名全是「…→高鐵台北／板橋→桃園→機捷」的捷運轉法變體，臺鐵＋機捷（指數 113.4，實際 82 分）排不進來，
      RAPTOR 只在使用者條件下補一班、多樣性標籤只從已有的路由挑，都補不到；dev 靠段數列舉（4 段在最少＋deeper 以內）才有。
      Logic 不限業者：捷運路線、車種寫在 Meta.Line、Meta.Class，別的捷運要「改搭臺鐵到某站再轉回來」只要加一條設定。
      完整比對（加上後）：台電大樓→興南出發、抵達、末班都與 dev 一致；同站較好從 16 次變 52 次（中壢、老街溪附近的查詢），新的變差只有時段最後 5 分鐘 1 次。
    - 站間步行取代法（核心共用）：同一轉乘群組有兩個以上候選幹線站（臺鐵南港＋高鐵南港）時，生活圈端共用群組之間的核心路段，只對這種候選啟用（usePool）。
    - 原本的列舉（appNetworkRoutes＋Deeper）短程與生活圈端已移除（2026-11 重構；IndexRoutes 開關、appTrunkAccess 的 dev 分支、API 的 deeper 參數、
      Search.Deeper、APP_DEEPER_MAX 一起拿掉）：Deeper 依轉乘次數截斷，轉乘多但實際比較快的走法（捷運平行轉乘、班距短的轉乘）會被丟掉。
      appNetworkRoutes 本身留著（中長途幹線段、TRA.Via、最少轉乘保底用，深度由呼叫端寫死 0 或 1）。「轉乘最少」排序看的是 journeys 依時刻挑出的方案（見下方驗證）。
    試過「最後轉乘站多元」「生活圈端前 5」「保底併進主搜尋」「記憶共用」，漏失比補回多或沒有加速，撤掉。
  - **臺鐵候車依生活圈（使用者規則 2026-11，transfer_regions.json 的 TraWaitMinutes，手寫）**：該生活圈 TraHubs 大站全日平均候車（班距一半的平均），
    新竹 3.7、臺北 4.7 … 苗栗 12.1、宜蘭 13.9、花蓮 18.4 分；指數在這個生活圈搭臺鐵一律用它，臺鐵第一次上車也算候車（班次少、要照時刻表趕車，
    終點端從幹線站出來的第一次上車其實是轉乘）。高鐵左營→聖功醫院「紅線到凹子底換輕軌」因此進入前 3（原本被「新左營搭臺鐵到科工館」及其補充變體擠掉）。
    生活圈端維持每站前 3（試過前 5：組合上限 48 擠掉區間車接力組合，汐止、東湖→愛河之心只搭區間最快晚 11 分，改回 3）。
    嚴格比對：真正漏掉的最佳解 0 筆；剩下的差異都屬於使用者同意不處理的類別（時段最後 5 分鐘、幹線中途換車、不是最佳解、50 筆上限）；新版較好 38 次
  - **journeys 的 search_time 與 full_search（使用者規則 2026-11）**（app/journey.php 的 appJourneysAtCompute、appJourneysFullCompute，回應格式與 journeys 相同）：
    - 一般 journeys 併入兩個優點（使用者規則 2026-11）：排除條件 extra 再加 1、2、3 的最快各用 RAPTOR 保底（寬條件已證明最快且符合時沿用；新標籤 FastestNoExpress），
      互不支配清單裡沒有的走法類別附上最快的一班（CategoryPick）。100 組 × extra 0～3 與合併前比：第一筆三種排序 1199/1200 相同（另 1 個早 1 分）、各條件最快 445 相同 55 變好，
      時間 快取沒命中 0.181→0.187 秒、命中 0.098→0.114 秒
    - `search_time=HH:MM`（＋by=dep|arr）：內部就是一般查詢（appJourneysCompute 的 pickAt）。by=dep 時段＝時刻起系統最長查詢區間，挑每個走法類別（appJourneyCategory：
      主要運具，有高鐵＝高鐵；否則臺鐵分對號／區間＋路線；都沒有＝行車時間最長的捷運）與每個排除條件最早到達的一班；by=arr 時段＝時刻往前，挑最晚出發的一班；
      超過最短行車時間 2 倍＋60 分又不少轉乘的類別不列；最少轉乘、最短行車時間的第一名也附上，三個排序標籤標在這三班（by=arr 的 Fastest＝最晚出發），前端切換排序不重查。
      最少轉乘、最短行車時間只在接近查詢時刻的班次裡挑（使用者規則 2026-11）：範圍是設定 `QUERY_NEAR_RANGE_MINUTES`（預設值在 server/libs/config.json，各站在 custom/libs/config.json 或後臺「設定管理」覆蓋；
      例如 30 分），by=dep＝最早到達那班出發之後這麼多分鐘內出發的，by=arr＝最晚出發那班的抵達時刻之前這麼多分鐘內抵達的（使用者規則 2026-11：與 by=dep 對稱，以前用所有班次裡最晚抵達的，慢的走法晚到會把範圍拉晚），最早到達（最晚出發）那班一定算在內。
      標準時間（使用者規則 2026-11：前端帶標準時間，API 按時間查對應的班次）：week＋search_time（研究模式的 start、end 也是）是日曆上的那個時刻，
      appServicePieces 換算成營運日：星期三 02:00＝星期二營運日的 26:00；時段跨過 04:00 時前一天深夜與當天清晨兩個營運日各查一段（appJourneysCompute 的 pieces），
      換到同一條時間軸（appServiceAxis：最後一個營運日，前一天深夜的班次 *Minute 小於 240 或負的；時段起點在那天 00:00 前時改用第一個營運日）合併後一起篩選、排序、標籤。
      方案帶 Week（所屬營運日，前端查停靠站帶它）；meta week＝使用者給的星期、service_week＝時間軸的營運日。24 時以後的寫法照收（＝week 那天的深夜）。
      其他只查單一營運日資料的 API（direct、route_trains、單站時刻表、即將發車、路線時刻表）用同一套語意（appServiceSlices，使用者規則 2026-11：參數語意兼容，星期三 24:20 與星期四 00:20 同義）：
      時段跨過 04:00 時 direct、route_trains、單站時刻表各營運日查一段、位移後合併（班次帶 Week）；路線時刻表有分頁，跨 04:00 回 40020，next 寫成相對於查詢 week 的標準時間。
      這個時刻查不到班次（深夜沒車）時：by=dep 往後一段一段（每段系統最長查詢時段）找到首班車，by=arr 往前找到末班車，可以跨營運日（星期三 02:00 出發＝星期三首班車、
      02:00 抵達＝星期二深夜末班車），找到後以首班出發（末班抵達）時刻為查詢時刻重查一次；參數照舊。時段內沒有、只有 RAPTOR（不受時段限制）在時段外找到的不算首末班，繼續找。
      用實際的查詢推算首末班，不只看車站時刻表（車站末班車之後可能已接不上轉乘）。meta `base`（first／last）、`base_time`（標準時間）、`base_week`。
      前端結果上方有「10／30／60 分鐘前｜後」快速重新查詢（比照 ekitan、jorudan，旅客模式移查詢時刻，研究模式移整個時段；跨過午夜時星期跟著換；研究模式送標準時間，end 早於 start 當跨午夜）。
      前端「時刻檢索」頁（日文「乗換案内」）預設旅客模式（只帶 search_time），研究模式才有 start、end。目標是前端只帶一個時間時，第一頁像 ekitan、jorudan 列出各種走法最接近時刻的那幾班。
      試過 search_time 自己的串接（只看 60 分鐘內）＋多條件 RAPTOR（transferRaptorModes，一次算 4 個條件），以及 RAPTOR 主導版（每站依路由組合多標籤、生活圈過濾系統、不重複經過同一站）：
      前者和一般查詢一樣快（讀時刻資料才是大宗），後者組合數爆增、比較慢又會漏（長途只搭區間車被擠掉），都撤掉
    - `full_search=1`（研究工具，公開；同一 IP 在時間窗 QUERY_FULL_SEARCH_IP_SECONDS 秒內最多 QUERY_FULL_SEARCH_IP_TIMES 次（libs/config.json，例如 30 秒 1 次）：執行標記 REQUEST_JOURNEYS__FULL_SEARCH_LIMIT_IP，querylimit.php 的 queryLimitMark 與 QUERY_LIMIT_MARKS（每個標記的時間窗秒數與可執行次數），querylimit.sqlite 的 marks 表＝每個 IP、每個標記一列（主鍵 IP 雜湊＋標記，start＝時間窗開始、cnt＝次數；時間窗內 cnt＋1、超過重新開始 cnt＝1；同一 IP UPDATE、新的 IP 才 INSERT），查與寫同一個交易；後臺身分不受限）：extra 再加 0～3 每個條件：原本的演算法串整個時段＋RAPTOR 從時段開始每次由上一批最早出發的下一分鐘再找、掃到時段結束
      （抵達時刻模式從「時段開始前就到得了的最晚出發」起掃，掃描起點不早於營運日 04:00——更早出發 RAPTOR 找不到任何方案），每班再用固定路由倒回取同時到達的最晚出發；
      各條件各自在時段內互不支配，方案帶 Modes、Source（routes／raptor／both）。計算時間上限是設定 APP_JOURNEY_FULL_SECONDS（libs/config.json），沒算完 meta.complete＝false。
      驗證：175 次（出發 120、抵達 40、末班 15）一般 journeys 的每個方案 full_search 都有同樣好或更好的；3 小時時段中位數 0.7～0.9 秒，整天（first／last）最慢 10.5 秒
    - 路由清單快取 appCoreRoutesCached（journeys、search_time、full_search）：鍵＝起訖、找路參數、appRouteCacheStamp（資料建置時間＋app/、transfer/ 程式、轉乘規則與產生檔、設定檔的修改時間），
      存 TDX_CACHE_DIR/app_routes/，最多 APP_ROUTE_CACHE_MAX 組（libs/config.json，例如 5000）。命中時 journeys 0.26→0.14 秒；冷的一次查詢大部分時間其實是時刻資料的載入（快取找路後，省下的時間有一部分移到串接與 RAPTOR）
  - 驗證（2026-11 本機，嚴格標準：dev 的每個方案新版都有出發不早、到達不晚、轉乘不多的方案，各標籤不變差）：
    出發時刻：同站（臺鐵與捷運同轉乘群組：板橋、南港、松山、臺北、萬華、鶯歌、中壢 × 21 個捷運站，往返 × 2 時段 × 2 種排除）1176 次變差 27、回歸 80 次變差 1、全台隨機 400 次變差 16、山海線 1024 次變差 4，
    幾乎都是使用者同意不處理的（時段最後 5 分鐘、幹線中途換車、50 筆上限、不是最佳解）；新版較好 38 次；計算時間 dev 577 秒、新版 554 秒。
    抵達時刻（by=arr）、首班（first）、末班（last）各 780 次（回歸 80＋隨機 400＋同站抽 300）：時間最佳漏掉的 5、3、3 筆（多半在抵達時段開頭 10 分鐘內，或差 1～2 分轉乘較少）；
    「轉乘最少」排序（sort=transfers）第一筆 780 次變差 1 次（永靖→台北小城：dev 轉 2 次 5 小時 12 分、新版轉 3 次 2 小時 31 分，原本就列為「不是最佳解」）。
  - 路網 BFS（appNetworkRoutes；中長途的幹線段、TRA.Via、最少轉乘保底用它）：成本＝搭乘的系統段數（同一鐵路系統在交會站換線成本 0）；同一路線最多搭 Search.MaxLineUses（2）次，不分鐵路捷運（文湖線→板南線→文湖線、山線→海線→山線這類捷徑要能找到）；最多 Search.MaxLines 條路線；deeper 由呼叫端指定。
  - 有支線的捷運路線（中和新蘆線蘆洲支線、淡水信義線新北投支線、松山新店線小碧潭支線）：appLinePaths 用 metro_travel 的營運路線站序，appRideStations 只在同一條站序上直接搭，跨支線回 null；appLineJunctions 找分岔站，BFS 給這種路線自連邊、在分岔站同站換車（蘆洲→大橋頭→三重）；兩段合起來能直接搭到的同線換車不列。transfer 模組的 lineStations 是一條直線（迴龍接三重國小、淡水接新北投），不能直接拿來切沿途車站。
  - 通則（寫死）：重複經過同一個車站（上下車站與沿途都算，同轉乘群組視為同一站，appStationKey）；跨支線不能直接搭。里程上限（起訖直線距離倍數）試過後使用者要求拿掉（不是基礎），改用 RouteBans 範圍規則。
  - 設定（transfer_route_rules.json）：DirectPairs（兩站都經過時要有一段同時包含兩站＝直接搭同一路線；每段搭乘或步行各算一段。以 StationUID 判斷，同轉乘群組同一鐵路系統的車站視同一站 appPairStation；不要改成轉乘群組判斷，試過會誤殺高鐵台中轉臺鐵）、LineTransfers、NoTransferStations（AliasOf）、Search。
  - 已刪除的死碼（使用者要求，實驗證明被通則＋名單涵蓋）：鐵路→只搭捷運→同一鐵路系統（隨機 150 組起訖拿掉後多 0 條）、同系統繞圈（多 0 條）、同系統鐵路車站之間步行（改成 NoTransferStations.AliasOf）、路線不重複搭（它擋掉了南港軟體園區→南港展覽館→板南線→忠孝復興→文湖線這類捷徑）。
  - 不轉乘的路由（同一路線或同一鐵路系統直通）一定保留：appCoreRoutes 取前 Search.NetworkLimit 個展開時不受限；排序轉乘次數優先所以排在前面。
  - 路由清單排序（使用者規則 2026-11 改）：綜合指數（appRouteIndex($m, $legs, true)）由小到大 → 轉乘次數 → 里程 → 估計分鐘，不先比轉乘次數——轉乘要多走路、多等車，已算在指數裡。
    排序用的指數，搭乘段用實際行駛分鐘（appIndexLegClassMinutes，appLegMinutes，含途中停靠）：臺鐵、高鐵、機場捷運生活圈內用慢車（區間車、普通車），跨生活圈（上下車站生活圈不同；有一邊不在生活圈時搭乘 ≥ Search.IndexExpressKm 公里）用快車（對號、直達車）；補充路由已指定等級的段落用該等級。找路（A*、轉乘一次、最少轉乘層）的指數維持逐站行駛＋每站停靠（與 A* 啟發值一致）。
    生活圈內的高鐵段（上下車站同一生活圈：南港、台北、板橋之間）另加上車成本 Search.IndexHsrLocalBoard（例如 3 分：買票劃位、進站閘門、月台較深）；中長途不加。加了以後東湖→樹林「板南線到板橋轉臺鐵」62.7 排在「南港轉高鐵到板橋／台北」62.8 之前；100 組 journeys 各標籤第一名與不加時完全相同。
    逐站累加會把停靠算兩次（捷運多 15～25%），臺鐵逐站取最快的車再加停靠跟搭得到的車差更多（臺北→高雄臺鐵直達 489 分，實際對號 230 分；科工館→新左營 27 分，實際區間車 13 分），所以排序用的指數各系統一律用實際行駛分鐘，否則會偏向某一邊。
    轉乘最少保留（appRouteKeepFewest，Search.KeepFewest，例如 12）：依「轉乘次數 → 綜合指數」排序（原本先比轉乘次數的順序）的前 KeepFewest 條，取前 limit 條（journeys 25 條）時一定選進來。依指數排序時轉乘少但慢的走法（臺鐵直達、區間車接力）會排到很後面；只保留「最少 8 條、多一次 3 條」時，機場第二航廈→臺中捷運（extra 2）的中壢區間車接力（路由轉 3 次、實際有直通車班次只轉 2 次）排同轉乘次數第 10 條被擠掉，轉乘最少的方案從 2 次變 3 次。
    原本的「轉乘次數 → 主幹速度等級（高鐵 4、臺鐵 3、捷運 2、輕軌 1）→ 里程」：等級排在里程前面，主幹是臺鐵的一律贏過捷運，繞去搭臺鐵也一樣（東湖→樹林經南京復興、松山轉臺鐵排第 3，贏過板南線到板橋轉臺鐵）。改後東湖→樹林：南港、臺北、經南港轉高鐵兩條、板橋（南港展覽館）…，松山排在板橋兩條之後。
    驗證（100 組，時段 09～12 extra 0～3＋search_time 出發 09:00／抵達 18:00，與改前比各標籤第一名）：2209 相同、3 變好、2 變差（各 1 分：同一班車改從岡山下車；search_time 接近時刻範圍的起點變了，挑到同路由早一班），125 個同時刻改留另一條等價走法。時刻表上的贏家路由在清單的名次：最早到達排第 1 由 61% → 76%（前 3 由 89% → 95%、前 10 由 97% → 100%），最短行車時間排第 1 由 56% → 74%；轉乘最少的贏家靠保留機制選進來。
  - journeys 的慢方案：行車時間超過最短的 1.5 倍再多 30 分、因轉乘較少才留下的（高鐵為主時的臺鐵直達），依抵達、行車時間、出發排序時排在其他方案後面，不拿最早到達、最短行車時間的標籤；前端路徑清單（routeGroups）同樣排後面。
  - 營運業者保底（appRouteCoverPick）：展開前取前 NetworkLimit 個、輸出前取前 limit 條（journeys 取基本路由）時，候選中出現過、選中的卻沒有的業者鍵（appRouteCoverKeys：每段的系統 `op:`、主幹＝行駛分鐘最多的系統 `main:`、臺鐵主幹再分 `main:TRA.express` 可搭對號（含不限車種直達）／`main:TRA.local` 全程區間車）各補一條轉乘最少、估計最短的；輸出階段擠掉排在最後、拿掉也不會讓任何鍵消失的。捷運夾在兩段臺鐵／高鐵中間的路由（appRouteCoverEligible）不拿來補，它的鍵也不算應有。案例：新店→小港原本前 40 個基本路由全是高鐵走法，臺鐵直達（轉乘 2 次）在展開前就被截掉；保底後排第 1，區間車接力也補進來。核心 B 環狀線繞遠方向的直達照列（LongWay，排在後面）；journeys 各標籤代表方案不在前 limit 個也附上。
  - railtime 比對（tratrtc.html 的 getRoute_allRouteByFromTo，node 載入 ttlib，站碼以站名對應）：北北基桃 406 組起訖，railtime 的路由我們沒有的 75 條中 65 條是重複經過車站（railtime 沒有這條通則，例如汐止→板橋→板南線→忠孝復興），其餘是轉乘多又繞遠、排在 NetworkLimit 之後的，或站名資料缺漏；最佳抵達 200 組比對新版不比舊版差（支線修正後 2 組變好）。
- **系統直達段**（使用者 2026-10 設計）：臺鐵、高鐵的連續搭乘在 appNetworkRoute 組好後由 appCollapseSystemLegs 合成一段，LineUID＝業者代碼（`TRA`），點對點查站到站直達（八堵不停的 402 次也查得到，不必再合併 Through 單元）；經過的路線串放 `Path`（[{LineUID, From, To}...]），同代碼的路由去重時聯集成 `Paths`，主要的（`Path`）取里程最短（appPathKm）。DFS 剪枝仍用合併前逐路線的段落（RouteBans、DirectPairs、重複經過都照舊）。appLegMinutes 對業者代碼用系統站到站最短；沒有直達車時估計用 Path 各段加總。核心 B 對 TRA／THSR 不分路線（line＝null）。前端顯示用 `Paths`（appRouteDescribe 帶 OperatorName、Direct）。
  - **鐵路直達保底**（使用者規則 2026-12：臺鐵直達是保底的查詢）：appRailDirectRoutes 從時刻表找出起訖站之間所有直達車（停靠兩站的列車），依列車的 TripLine 與路線清單推算各自走的路線串（appTrainPath，與 StopTimes 的通過站相同），每種一條系統直達段併進基本路由的 Paths；照樣逐段檢查排除規則（appPrefixExtend、appRoutePatternHit）。起因：中長途分解（appTrunkBaseRoutes）與指數搜尋只產生它們找到的那一條路線串，新竹→彰化的海線、臺東→臺北的北迴、花蓮→高雄的南迴直達從路由清單消失（班次本身依起訖站配對取得，所以 journeys 仍有那些車，但 routes 與 Paths 少了走法）。每組起訖多 2～6 毫秒（只在找路時，之後讀路由快取）；journeys 回應不變。已有的路由只把保底的路線串補進 Paths 當參考，不參與選主要路線串（Path：補充資料與里程依它）：保底的南迴路線串里程較短，曾經搶走花蓮→高雄直達的主要路線串，八堵交會站換車、經北部的區間車接力兩條補充路由因此消失（只搭區間車、不搭對號的代表方案跟著不見），改成只當參考後與 dev 逐字相同（bench、高雄、北北基桃 905 組起訖三個標籤，與 31 組起訖 × 6 種條件的完整 journeys）
- **補充資料**（`libs/txapi/transfer/data/transfer_route_supplements.json`，人工維護、受版控；`app/supplement.php`）：自動找完、估計排序後，對取出的每條基本路由逐一比對 `Supplements` 陣列，條件百分之百符合的各多一條路由（一條補充只多一條；同一路由裡所有符合的搭乘段一起改寫）。條件都是陣列：`Operators`（必填，["TRA"]，跨業者 ["TRA","TRTC"]）、`Classes`（會用到的等級，extra 排除其中任何一種就不套用）、`From`／`To`（車站代碼或 [{Line, StationRange?}] 範圍，可混寫）、`ViaLines`／`ViaStations`。`Logic` 指定處理函式（APP_SUPPLEMENT_LOGIC），業者前綴的只讀自己的 `Meta`：
  - `TRA.LocalRelay`：全程區間車，在 Meta.RelayStations 分切，每小段能直達就一段，不能就在其他同站換車站再切
  - `TRA.HubTransfer`（2026-11 使用者規則）：中長途（搭乘段起訖的生活圈不相鄰，appTraHubLeg）的臺鐵段，除了起訖站直達，也經由生活圈大站轉對號（transfer_regions.json 的 `TraHubs`，參考 railtime tra.station_ary 的 big，南港另外加 e、新左營另外加 w；`TraTrunks` 定義 e 東部幹線樹林—臺東、w 西部幹線基隆—潮州含海線、s 南迴新左營—臺東，共用區段兩條都算）。
    上車端：起站是這條幹線的大站就從起站上；不是時取起點生活圈內離起站最近的大站，往行進方向、往反方向各最多 Meta.PerSide 個（補充資料 TRA.HubTransfer 的 Meta，例如 2）（使用者規則：五堵往南只要松山、臺北或七堵，不用板橋；汐科往花蓮用七堵、八堵或南港、松山；往反方向的先搭區間車回大站，對號再經過起站），生活圈內往前已經沒有大站（鶯歌、鳳鳴往南）就沿站序找第一個大站（桃園）；起站有對號停靠時也保留起站上車。下車端對稱（到達前、越過終點各兩個）。
    臺鐵段前面（後面）接捷運、輕軌等其他系統時（appSupNeighborSystem 給 Logic 的 _PrevSystem／_NextSystem），那一端只能在端點本身上下對號（端點有對號停靠時），不產生「大站下車、區間車到小站再轉捷運」（內壢→內惟轉輕軌這類基本路由每條原本展開 5～8 種，路由數因此暴增）；捷運、輕軌在大站直接轉的走法由其他基本路由涵蓋。
    同分取捨（journeys 互不支配、保底代表）：出發、到達、轉乘都相同時，幹線（臺鐵對號、高鐵）坐得久的優先（appJourneyTrunkMinutes）：對號在最靠近目的地的大站下車（愛河之心→汐止坐到松山，不在板橋下）、最靠近起點的大站上車。
    幹線：上車端看起站往前第一個只屬於一條幹線的車站（五堵往南 w、往宜蘭 e），下車端從終點往回看。一段可以有好幾種改法（回 `Alternatives`，每種各一條路由，名稱帶「松山上、新左營下」），中長途不再套用 ExpressTransfer，起訖站是捷運、輕軌時臺鐵段也用同一規則。
    有轉乘、臺鐵段又沒有直達車的基本路由（五堵→新左營＋高雄捷運），原本在套用補充資料前就被丟掉（只留不轉乘的），現在用大站轉乘後最好的估計（appRouteHubEstimate）排進展開清單，展開時只套用大站轉乘。修正前五堵、內壢往高雄捷運不搭高鐵時，只剩機捷繞路（五堵→臺北→機捷→老街溪→中壢轉對號），汐止只有汐止直接上的對號
  - `TRA.ExpressTransfer`（中長途不套用）：Meta.Board／Alight（big 大站＝快車每日停靠 ≥10 且有同站換車；major 主要站＝快車停靠次數 ≥ 沿途最多那站 × MajorRatio）四種組合，區間車到上快車站、對號到下快車站、區間車到終點
  - `TRA.ChangeAt`：在 Meta.Stations（路線交會站）換車；OnlyLineChange＝只在路線串真的換線的地方切，切出的後段標 Through（同一班車繼續坐也串得到，不算轉乘）。
    各段不限車種（使用者規則 2026-11：試過 Meta.Class＝local 只搭區間車，文華高中→林邊「自強到屏東換區間快」這種較短行車時間的走法就沒了；
    RAPTOR 的固定路由回測不換路由也補不回來，所以維持不限車種）。Meta.Class 可以限定車種
  - 補充路由去重（appRouteSupplementDedupe，使用者規則 2026-11）：journeys 用的路由清單（appCoreRoutes variants）選好基本路由後，同一條補充資料把同一段改寫成同一個樣子的
    （appRouteRewriteKey：基本路由與補充路由頭尾相同的段落以外的部分，搭乘段全是臺鐵才去重），只留綜合指數最好的那條基本路由的。
    高鐵換快慢車（台中）不去重：它改寫最後一段高鐵，前面接駁不同（輕軌轉捷運、轉臺鐵）趕得上的高鐵班次就不同，試過一起去重時高雄展覽館→高鐵苗栗的最短行車時間差 5～7 分。永樂→新埔民生 20 條基本路由原本各帶 3 條補充（60 條，臺鐵段只有 4 個下車站），去重後 12 條。
    不去重：基本路由不在清單上的（大站轉乘救回來的、本身沒有直達車的）、全程區間車最快路徑保底那條
  - 補充資料切出的鐵路段在哪裡切段（appSupPiece）：在每個路線交會站（TDX 路線邊界：八堵、屏東、臺東、竹南、彰化…）切，第二段起 Through（可續坐也可換車）；
    對號段另外依 transfer_route_supplements.json 的 ExpressSplit（appSupExpressSplit，使用者規則 2026-11）：同時經過西部、東部幹線的對號段也在臺北切（西部、東部對號在臺北轉車）。
    transfer_regions.json 的 TraJunctions（臺北、高雄、臺東）只用在中長途分解（appTrunkJunctions），相鄰生活圈的查詢（永樂→新埔民生）不經過分解，所以以前只在八堵切
  - `TRA.Via`：搭乘段改成「起站→Meta.Via 的站→迄站」兩段臺鐵系統直達段（各取里程最短的路線串），每個換車站各一條（Alternatives）。
    用在路線串路徑不經過、實際上常在那裡換車折返的車站。2026-11 使用者規則：山線（造橋～成功）與海線（談文～追分）之間經竹南、彰化換車，往返各一條補充資料。
    起因：成追線班次少，最快常是到彰化（或竹南）折返；原本的系統直達段經不同路線串的走法合成同一條路由、主要路徑取里程最短（成追線），
    交會站換車只切在成功、追分，加上排除名單「成功—追分」把經彰化折返的走法刪掉（該項已設 Disabled，產生器重算沿用）。
    本機 32 組山海線起訖（往返）× 06～21 點 × 不限／只搭區間：RAPTOR 比原本演算法早到的時段 420 → 35（剩下的是臺中換成追線班次、轉兩次以上），
    方案數 +29%，其他 80 組查詢輸出不變，計算時間 +13%（只限山海線之間）
  - `ClassChange`：高鐵台中、機捷 A8 換快車或慢車（起訖一端快車很少停時）
  補充路由帶 `Supplement`（名稱）與 `BaseRoute`（基本路由代碼），routes API 也輸出。journeys 用 `variants`：取前 limit 條基本路由，它們的補充路由全部帶上（補充路由段數多，照排序會被擠出去）；本身沒有直達車、不在清單的直達路由（枋山→東海）它的補充路由也帶上。
- routes 不排除繞遠的走法（使用者 2026-10：高鐵往回坐一站再轉臺鐵，抵達較快就有保留價值，由時刻端判斷）；改算里程（appRouteDistance，transferRideDistance 沿路線相鄰站加總），依轉乘次數 → 里程 → 估計分鐘排序，附 DistanceRatio
- 組合（`app/journey.php`）：不停交會站的直達車（臺北 06:05 往花蓮的 402 次不停八堵）由系統直達段處理（舊的 appChainUnits 合併單元已刪）；補充路由切出的 Through 段串接時同一班車繼續坐也算得到。互不支配同分時取搭車數少的。appChainRoute 串接時同一班車繼續坐優先（發車不早於到站即可，不加換車分鐘），合併成一段輸出；journeys 合併所有路由的方案後取互不支配、去掉行車時間超過最短的 1.5 倍＋30 分又沒有比較少轉乘的。反向串接 appChainRouteBack（arrive、last 模式）：最後一段在抵達時段內每班都試，往前每段取「到達 ≤ 下一段發車−換車分鐘」中最晚發車的（appLatestBy，appLegTrains 的 arrs／late 索引），同一班車繼續坐優先；已用前向串接交叉驗證（反向每個方案從同一出發時刻前向都到得了）。起終點步行在迴圈裡加減，不要再另外加（曾經重複加過終點步行）
- 臺鐵換車回測（appChainMergeTra，使用者規則 2026-11）：appChainRoute 每段接「最早到下一個接力站」的車，接力途中可能多換幾次車、最後還是接上同一班車
  （中原→高鐵台南只搭區間車：板橋搭 1141 到新竹、換 2523 到彰化、再換 2173；其實 2173 也停板橋、比 1141 晚開）。串接後每段臺鐵（不論對號或區間車）往回驗證：
  這段的車也停在前面連續臺鐵段的上車站（該段的班次表 vid 找得到這班車）、而且在那一站的發車不早於原本那段，就改在那一站直接上這班車，前面幾段的班次直接覆寫，
  能往回多遠就多遠（換到旅程第一段時出發時刻跟著變，要在時段內）；到達不變、轉乘變少，與其他路由重複的由互不支配濾掉。上例變成板橋直接上 2173、彰化換 3227，轉 3 次。
  100 組：最少轉乘 16 個查詢少轉一次（高雄展覽館→高鐵苗栗鼓山直達豐富、媽祖田→凱旋鶯歌直接搭自強等），其他標籤不變，速度持平
- 已完成：共用層、route 代碼、列車分類、public_、核心 B、app_trip/direct、app_station、app_train、核心 A、app_trip/routes|route_trains|journeys（depart、arrive、first、last 模式；first／last 是整個營運日 04:00～27:59）、app_line/timetable（`app/line.php`）。
- 時段參數（使用者 2026-10 定）：所有時間參數用 `start`／`end`，`by=dep|arr` 指定比出發或抵達（appTimeWindow；direct、route_trains、journeys 共用，by=arr 用 appChainRouteBack）；舊的 depart／arrive／time 照收不混用。direct 每班帶 `Path`（appTrainPath：沿停靠站找共同路線，不停交會站時在交會站切開；TripLine 2 優先海線）；
  搭乘段的 `LineUID`＝這段的代表路線（appTrainMainLine，使用者規則 2026-11：起訖站同一條路線就是那條、共同路線多條取 Path 里程長的；起訖不同路線且一站有兩條以上路線時取列車在那一站行駛的路線，臺東經花蓮往臺北＝東部幹線、經潮州＝南迴線；其他取 Path 里程比例最高的），
  以前取整班車 LineIDs[0]，潮州開出的自強號在高雄→板橋被標成南迴線；`TrainLines`＝整班列車經過的全部路線。前端路線資訊欄主要路線在前、Path 其他路線小標籤接在後面，路由文字用主要路線；方向用 TDX 的 `Direction` 0／1（使用者：TDX 有就用 TDX 的值；臺鐵 0 順行＝順時針［西部北上、東部南下］、1 逆行；高雄輕軌 0＝順時針），`direction=0|1` 篩選（舊名 dir 照收）；繞東部的車照列、由使用者判斷（使用者：只要經過路線、停靠站、時刻都查得到）。
- 使用者 2026-10 決定：只給 start 時 end＝start＋系統最長查詢時段（QUERY_MAX_RANGE_MINUTES，appTimeWindowSpan；只給 end 往前同樣長度）；路線時刻表支援 by=arr（比最後一個顯示車站的時刻 ArrivalSortMinute），單站時刻表不用；時刻欄位不寫 24 時以後，維持 00～23 時，但每個時刻都附營運日分鐘數（*Minute、Times 的 ArrMinute／DepMinute、停靠站的 ArrivalMinute／DepartureMinute，appMinuteNear／appStopMinutes），前端用分鐘數判斷跨日；離線資料只用星期幾（不接指定日期時刻表）；會員系統先保留
- 使用者 2026-10 決定（不要再提案）：方向不靠 TDX 的 Direction 判斷（找車一律看同一班車先停上車站、後停下車站，區間車、支線自然正確；大橋頭往迴龍、往蘆洲在 TDX 都是 Direction 0，只看 Direction 會錯）；路網搜尋不用方向剪枝，也不加「同一營運路線同方向不搭兩次」：有時是必要且比較快，例如新店→松山在古亭轉中和新蘆線到松江南京再搭回松山新店線、南港展覽館→土城在南港轉高鐵到板橋再搭回板南線（實測 17,790 條基本路由中同一路線反方向再搭的 569 條裡有 8 條是最佳解）。
- 要用線上 TDX 資料時（例如指定用 TDX 最新時刻表，見 `agent/TODO.md`）：用 railCacheFetchData($path, $forceCheck)（libs/railcache.php），與 /api/ 共用快取；憑證看 X-TDX-Authorization（requestUserToken；/txapi/ 的 Authorization 是本站身分，不送 TDX），沒帶用本站金鑰，自帶被拒不改用本站金鑰；回傳 source（cache／revalidated／tdx／stale／error）與 credential
- 路線時刻表 app_line/timetable：臺鐵、高鐵用路網時刻資料的車次（只有停靠站），捷運用整列車 mroutes，沒有的路線（文湖線、臺中捷運）用營運路線首站發車＋站間時間推算。appLineCells 把停靠站依序對到列：相鄰兩停靠站都在路線上才相連，中間的列是「通過」；不相連的單一站丟掉（山線車在海線的竹南、彰化），多數相鄰站往反方向的車排除。臺鐵 TripLine 1＝山線、2＝海線，兩站間沒停靠時用它避免把海線車畫成通過山線。環狀線（有班次首末站相同）首站接在最後。欄依 SortMinute（換算到第一個顯示車站的時刻，appLineOffsets 用相鄰列的時間差中位數累加）排序，start／end 也比它，翻頁用 next

## railtime 與 rocptx 的轉乘演算法（2026-10 讀過，唯讀參考）

### railtime（tratrtc.html＝index.html，ttlib/fn.js、data.js）

- 車站 ID：`tra_` ＋ v3 站碼、`trtc_` 舊數字碼或 `trtc_br01`、`tymetro_a01`；路線 `tra_xibu`（西部幹線基隆—竹南）、`tra_shan`、`tra_hai`、
  `tra_zhjy`、`tra_jygx`、`tra_pingdong`、`tra_yilan`、`tra_beihui`、`tra_huadong` 等（臺鐵路線切成區段），`trtc_1～7`、`tymetro_1`
- `transStation`（80 筆）：`changeLine`、`changeStation`、`walkMinute`；臺鐵大站同站換車也是一筆（例如 `qidutra1`）
- `routeMap`：每對路線手寫可用的轉乘站清單，並以起訖站的區域（`sect`，17 區）過濾；`routeSystem` 三類規則：
  `direct`（同公司可直通的路線組）、`trans`（依起站區域或車站決定轉車站）、`cross`（跨公司依序經過的轉乘站，每段遞迴求解）
- 臺鐵長途（`getTRA_linkRouteV1`）：路線 `link` DFS 找路線串 → 依區間車運行範圍（`running_ary`）切區間車段 →
  跨兩區以上時在第一、最後大站（`big`）之間改搭快車（`mustStop`），另加主要站、另一頭較近大站、快車本身停起站等變化；
  東西部互通經臺北切開（南迴的高雄、臺東切法已寫但未開）
- 時刻串接：每段取時刻表，下一段取「到站＋walkMinute」後第一班（同一列車不加），同一銜接只留最晚出發的（bestStart／bestEnd）

### rocptx（src/router.v2.js）

- 只處理單一捷運系統：每條線切成 block（轉乘站自成 transfer block、兩轉乘站之間的車站合成 station block），
  `near`＝同線相鄰 block、`toIDList`＝轉乘到他線車站；從起站 block 廣度展開（最多 100 輪、找到 20 條就停），
  濾掉重複經過同一轉乘站的迂迴路徑，組成搭乘段＋LineTransfer 轉乘，加總 S2S 行駛時間；依搭乘段數、站數、時間排序
- 跨公司轉乘目標直接略過；不看時刻表；機捷 A8 動態加一筆 TrainType1↔2 轉乘 2 分

### 本站與兩者的差異

- 不手寫路線組合或大站規則：轉乘群組由 TDX 與座標產生，路網結構由群組推導，時刻表搜尋（RAPTOR）用真實車次自動找出區間車轉快車、東西部互通、跨系統轉乘
- 單一 StationUID 與「系統-LineID」，臺鐵路線用 TDX 的 WL、EL 等（不切區段；區段只用於顯示，finder `line_section`）

## 試過、放棄的演算法（不要再試；改良前先讀這裡）

### 捷運段互不支配（2026-11，放棄）

- 動機：同生活圈與相鄰生活圈的查詢，路由清單被同一站上下火車的捷運排列組合佔滿。東湖→鶯歌（`TRTC-BR22`→`TRA-1070`）27 條路由裡，
  有 10 條是繞經淡水信義線、中和新蘆線、環狀線、西門轉乘的接法，佔一整天串接時間約 47%，卻沒有一條貢獻過帶標籤的方案。
- 做法：基本路由除了起點端（或迄點端）的捷運段以外完全相同（同一站上火車或高鐵、之後走法一樣）時，依捷運段的轉乘次數與綜合指數
  （appRouteIndex）刪減。試過三種條件，都會讓「最短行車時間」找不到真正最佳解：

  | 版本 | 刪減條件 | 100 組結果（相較不刪） | 速度 |
  |---|---|---|---|
  | 1 | 轉乘不比較少、指數又不比較好（轉乘相同也比指數） | 最短行車時間 23 個查詢變差、最少轉乘 1 個變差 | 研究快約 10%、旅客快約 9% |
  | 2 | 只在轉乘比較少、指數也不比較差時才刪 | 最短行車時間 6 個查詢變差（差 1～5 分） | 研究快約 10%、旅客快約 8% |
  | 3 | 同一組裡每個轉乘次數只留指數最低的一條 | 最短行車時間 17 個查詢變差、1 個查詢的「不搭對號最快」消失 | 未量完（結果變差即停止） |

- 會變差的測試案例（星期二 `week=2`、星期六 `week=6`；`full_search` 確認過改前那班是時段內唯一的最短行車）：
  - 版本 1、3：文心森林公園→辛亥（`TMRT-G10a`→`TRTC-BR05`）在臺北下火車後，「淡水信義線到大安轉文湖線」與「板南線到忠孝復興轉文湖線」
    都轉 2 次，大安的指數稍差被刪，實際同一班火車經大安快 6～8 分；研究 09:00～12:00 出發 extra=2，星期六 06:00～09:00 extra=3、07:00～10:00 抵達 extra=2、20:00～23:00 extra=2
  - 版本 2：
    - 高雄展覽館→高鐵苗栗（`KLRT-C8`→`THSR-1035`）研究 06:00～09:00 出發 extra=2：輕軌到哈瑪星→橘線到美麗島→紅線到高雄車站接臺鐵 116，251 分；
      被刪後最短 256 分
    - 中壢→動物園（`TRA-1100`→`TRTC-BR01`）研究 17:00～20:00 出發 extra=0、2：臺鐵 194 到臺北→淡水信義線到中山→松山新店線到南京復興→文湖線，76 分；被刪後 79 分
    - 環北→大直（`TYMC-A21`→`TRTC-BR14`）星期六研究 06:00～09:00 出發、07:00～10:00 抵達 extra=2（98 分 → 100、101 分）、星期二旅客 08:00 出發 extra=0（高鐵 1514，68 分 → 69 分）：
      經中山、南京復興接文湖線被經忠孝復興或大安取代
  - 版本 3：中壢→動物園研究 09:00～12:00 出發 extra=1、3（86 → 88 分）；20:00～23:00 出發 extra=0 的「不搭對號最快」消失
- 缺點（為什麼不能用指數事先刪）：
  1. 刪掉的路由只在這一段被排除，下游補不回來：串接只串清單上的路由，RAPTOR 補充只找各條件的最早到達（抵達模式最晚出發），
     不替最短行車時間找替代走法
  2. 同一班火車到站後走哪種捷運接法最快，取決於當下各線班次怎麼銜接（隨時間變動），指數是固定的平均候車與步行，差距在一次轉乘的估計誤差內
     （上面案例都只差 3.7～4.5）時判斷不了；多轉一次但夾著很短的捷運段（中山→南京復興 3 分、美麗島→高雄車站 2 分）常常反而比較快
  3. 時刻本身有推算：文湖線全線發車時刻是推算的（metro_group simulated），所有捷運的到站時刻都是用站間行駛時間推算（estimate）；
     2～6 分的優劣在推算誤差內，但刪掉就連推算出來比較快的那班也看不到
  4. 改門檻（指數差距超過幾分才刪）也只是換一批會刪錯的時段，不是根本解
  5. 連鎖效應：刪掉一條路由會讓展開前（NetworkLimit）多出名額，改變全程區間車保底選中的路由（已另外修正：保底改用里程＋步行挑選，appRouteCoverPick）
- 不採用的替代方向：捷運端點依時刻計算（路由只表示火車、高鐵核心與上下車站，串接時在捷運網路上算最早到達）。
  違反「路由與時刻分離」的設計原則（使用者 2026-11：路由和時刻要分開，路由與時刻一起搜尋的工作只交給 RAPTOR；捷運沒有整列車時刻表，RAPTOR 只在臺鐵、高鐵有價值），
  也等於在串接裡多一套聯合搜尋、增加每次查詢的負擔
- 符合原則的加速方向：結果不變、只減少重複計算，驗證標準是 100 組回應逐字相同。
  - 同一段兩站間的時刻表早就依段落（起訖站、路線、車種、排除條件）快取在記憶體（appLegTrains 的靜態快取），第一次讀取後同一次請求不再重讀
  - 2026-11 再加：同一段、同一班車的輸出格式（appRideOut：車次資訊、經過的路線、代表路線、里程）、途中各站時刻（appRideStopTimes）、
    同一條路由的路由文字（appJourneyOut 的 RouteText）在一次請求裡只算一次，請求結束由 PHP 回收。
    100 組回應與改前逐字相同；研究模式快約 2%、旅客模式快約 5%（東湖→鶯歌組方案格式那段 0.053 → 0.034 秒）
  - 量測（東湖→鶯歌研究 08:00～11:00，整個查詢約 0.2 秒）：載入時刻資料 0.05 秒、第一次讀各段時刻表 0.07 秒（44 個不重複的段）、
    串接迴圈 0.015 秒、組方案格式 0.035 秒、RAPTOR 0.03～0.05 秒；串接迴圈本身已經很快。載入時刻資料是硬限制（見「已知限制」），不在優化範圍

## 已知限制

- 捷運到站為推算（上車站離站＋站間時間），沒有對到迄站時刻表
- 跨系統步行有一半是座標推算（estimate），有實際資料時加到 seed `Walks`
- 臺鐵 `臺北-環島`（TRA-1001）放在臺北群組，與臺北之間 4 分為推算
- 沒有班次的車站（新馬 TRA-7140 等）查不到方案，回 note
- 載入時刻資料（appRouterData：每次請求從 SQLite 載入，一次約 0.05 秒）是硬限制：主機沒有記憶體快取（APCu 等）設備，
  I/O 無法省（使用者 2026-11 決定）。**不要再提這部分的優化**，查詢加速只在找路、串接、RAPTOR 的計算上想辦法

### 找路規則檔與組合加速（transfer_route_rules.json）

- 檔案：`libs/txapi/transfer/data/transfer_route_rules.json`（`transferDataFile('RouteRules')`），兩種名單：
  - `DirectPairs`（排除名單，不這樣走）：`{"Stations":[A,B],"Line":..,"Source":"manual|generated","Evidence":{...},"Disabled":false}`。兩站都經過時，要有一段搭乘同時包含兩站（直接搭同一路線）。
  - `RouteBans`：`{"From":[{"Line":"TRA-WL","StationRange":["TRA-4080","TRA-4400"]}],"Via":["TRA-1000"],"To":[{"Line":"TRA-EL","StationRange":[...]}]}`。Line 必填、StationRange 選填（appRouteBanScope：一般路線取兩站之間；環狀線依 lineStations 順序從 A 往後數到 B 跨過終點，先後決定弧）；To 省略＝同 From。編譯成 站 => [規則, 角色位元 1=From 2=Via 4=To]（appCompileRouteBans），appRouteBanStep 依段推進各規則階段 0→1（From）→2（Via）→To＝排除；步行或換系統重來；每段每狀態快取。產生器 `--only=bans` 讀 `RouteBanRings`（Path 依環線方向串路線範圍、Boundaries 分界站要放在路線交會站、Parallel 山海線並行區間不當 Via、MinRatio 1.5），每對區段所有起訖都同一邊遠且比值 ≥ MinRatio 才產生，Via 取遠邊中間的分界站；同區段來回一律產生。臺鐵環島 16 區段產生 168 條。規則關掉時不生效。AnySystem＝跨系統也適用（整條路由不重來，Via 放遠邊全部車站）；高雄環狀輕軌試過後停用（Disabled）：兩方向班次不對稱，短的一邊沒車時轉高捷繞過去反而快，依里程擋會擋掉已知最佳解。
  - `RouteBans` 的轉乘走法排除（2026-10，使用者：railtime 52 筆能合併就合併、同性質只寫一次、多種資料格式一次進過濾）：`{"Transfers":[[範圍清單],...],"Ends":{"Pair":[A,B],"Any":[...],"All":[...]}}`。appCompileRoutePatterns 編成群組集合；appRoutePatternsFor 依起訖挑出生效的（轉乘點含起站或迄站的整條不用：本站那是步行，走法已不同）；appNetworkRoutes 組好完整路由時 appRoutePatternHit 比轉乘點串（下車站或上車站群組，正反向完全相同才排除；不轉乘的路由一律不擋）。範圍清單 appRouteBanScope 也收單一 StationUID、{Stations}、{Regex}。railtime 改寫用 `agent/claude/compare/railtime_bypass.php --write`（fromToLine→Ends.Pair、bypassStationReg→Ends.Any、bypassBothStationReg→Ends.All、transStation→Transfers；保留人工 Disabled）。驗證：每條規則依 Ends 抽 12 組（共 586 組）× 5 個時段，開關比較，最早到達／最少轉乘／最短行車時間有變差的規則停用（11 條，DisabledReason 記例子），其餘 41 條在這些起訖少了約 3% 基本路由、方案完全不變；50 條回歸與高雄、北北基桃、bench 基準都不變。railtime 的規則是不看時刻的經驗（例如松山換松山新店線），本站以時刻算出的最佳為準。
  - `Search`：Deeper、MaxLines、MaxLineUses、NetworkLimit、DefaultLimit、MaxQueue、MaxRoutes、Index*（綜合指數找路）（appRouteSearch，鍵見 APP_ROUTE_SEARCH_KEYS；使用者規則 2026-11：程式不寫預設值，缺鍵 appConfigRequire 直接報錯；規則關掉時仍適用）。另有 IndexPerEnd、IndexExpressKm、IndexHsrLocalBoard、KeepFewest、NetworkTransferMinutes（展開前挑選每次轉乘加幾分）、SupplementMaxCombos。
  - `LineTransfers`（加速清單，只這樣走）：`{"Lines":[L1,L2],"Groups":[gid,...]}`，兩條路線之間只用列出的轉乘群組；目前產生器判定每個群組都對某些起訖有用，所以是空的。
  - `NoTransferStations`（人工）：`{"Station":"TRA-1001","AliasOf":"TRA-1000",...}`，資料上的別名站不當轉乘站、與 AliasOf 之間不步行；起訖是它時 appCoreRoutes 直接換成 AliasOf 查（appNoTransferStations；規則關掉時仍生效）。DirectPairs 比對用 appPairStation：同一轉乘群組裡同一鐵路系統的車站取代碼最小的（TRA-1001 視同 TRA-1000），名單本身不必重複列別名。加入後 25 組起訖基本組合 2,087 → 1,611，最佳抵達不變。
- 產生器：`php agent/skills/rail-transfer/scripts/build_route_rules.php [--dry] [--only=lines|pairs] [--line=X]`。
  - DirectPairs：同線兩個轉乘站，直接搭（臺鐵用區間車時間）＋max(5 分, 10%) ≤ 規則關閉時 appCoreRoutes 找到的最佳其他走法（有步行或搭了別的路線，含同系統換線、繞環島；系統直達段看 appLegPath 的路線串，全程在這條路線才算直接搭），才列入。系統直達段改版後重跑：239 → 256 條（多了八堵—南港、八堵—瑞芳、竹中—六家等原本被自己的直達路由當成繞道而漏掉的），回歸與比對都沒有退步。
  - 人工項目、`Disabled` 都會保留；`--line` 只重算該線。資料更新（新路線、新轉乘站）後要重跑並提交 git。
- 執行方式（routing.php）：
  - appNetworkRoutes 路線圖 BFS 先從終點路線反向 0-1 BFS 算每條路線到終點的最少成本 h，展開時 成本＋h 超過 最少＋deeper 就不排入（找到的路線串不變，399 組隨機起訖驗證相同）。
  - appNetworkRoutes 展開轉乘站組合用深度優先，每加一段就用 appPrefixExtend 逐段檢查（跨支線、同線無謂換車、重複經過、RouteBans、DirectPairs）。違反的前綴不再往下展開，最後一段（到下車站＋步行到終點）也檢查。
  - 回傳的基本路由都已檢查過，所以 appCoreRoutes 不再呼叫 appRouteRevisits。快慢車展開只在同一串車站上分切，也不再檢查。
  - DirectPairs 狀態：segOf（站 => 最早段落 << 8 | 最晚段落），每段的夥伴資訊 appLegPartnerInfo 有快取。
  - appRouteRulesEnabled(false) 可關掉規則（產生器估算、效能比較用）。
- 臺鐵／高鐵估計分鐘：appRailMinutesTable() 預先算好 `'a|b' => [any, local, express]`，快取在 `TDX_CACHE_DIR/app_rail_minutes.ser`，以 dataUpdatedAt＋ClassChange md5 為鍵。
- 效能基準（25 組起訖，week 1 08:00–10:00）：

  | 版本／規則 | 基本組合 | coreA | 串接 |
  |---|---|---|---|
  | 舊版（展開取前 400） | 9,796 | 約 1.76 s | — |
  | 現行，規則關 | 2,456 | 約 0.83 s | 約 1.00 s |
  | 現行，規則開 | 2,087 | 約 0.82 s | 約 0.88 s |
  | 重構後（死碼移到設定、支線） | 1,664 | 約 0.86 s | 約 0.54 s |
  | RouteBans 取代里程上限 | 1,699 | 約 1.05 s | 約 0.65 s |
  | 系統直達段＋補充資料（variants） | 1,746 | 約 1.9 s | 約 1.3 s |
  | ＋路線圖剪枝下界（反向 0-1 BFS） | 1,734 | 約 1.4 s | 約 1.3 s |

  最佳抵達時間完全相同。

### 旅程：鐵路和公車一起找（`app/tripnet.php`，Melix 2026-12-29 定案）

**核心原則**（Melix 2026-12-30）：「給你所有方案，但你可以設排除交通工具的名單」。查詢條件只做排除（`extra`、`use`），不做「只搭某一種」：高鐵最快，長途本來就會列出來，加一個只搭高鐵的條件反而和設計相反。

分成兩段，互不相干：

1. **找路由**（`appTripNetFind`）：不對時刻，轉乘當成剛好接得上，每次轉乘固定加 `APP_NET_WAIT` 分鐘。只看站序、站間車程與步行，鐵路和公車同一套做法，一輪搭一班車。
   公車那時候沒車的跳過（`appTripNetOpen`）：路網檔記著每條路線星期幾、哪幾個小時從起站發車（`appBusRunHours`，寧可多算），推算到上車那一站、2 小時內沒有車的不搭；以抵達為準時不知道幾點出發，這一段不跳過，對時刻時才跳過
   - **從兩頭找公車**（Melix 2026-12-29）：起點這一頭最多連搭兩班；中途下車後只接「直達終點的」和「在直達路線最後 `APP_NET_TAIL_MINUTES` 分鐘內轉得到的」（`appTripNetTail`，從終點往回查），
     不在每個車站把附近的公車全部試一遍。國道客運不受這個限制
     - 試過「火車過了最靠近終點的那一站、又越來越遠，就不再抓附近的站牌」（Melix 2026-12-29）：放寬 1 公里＋20% 才幾乎不漏，CPU 只省 1%；完全不放寬也只省 3%，還會漏掉一些走法。
       從終點往回查已經把那些站牌擋掉了，所以沒有採用；國道客運加入幹線、或找路由又變慢時再試
   - **長途拆成兩端生活圈＋幹線**（Melix 2026-12-29，和 `trunk.php` 同一套）：兩端生活圈不同又不相鄰時，公車只在兩端的生活圈與相鄰的生活圈裡接車站（`appTripNetSides`），中間走鐵路。
     相鄰的也要算：埔里要搭到高鐵台中站，高雄北邊到高鐵台南站比較近。直達的國道客運另外由 `busod.php` 找，國道客運當幹線由 `coach.php` 反推（見下面）
2. **對時刻**（`appTripNetMatch`）：找到的路段再對時刻表與公車的班次推算（`busruns.php`），接得起來的才列。那時候沒有車的路線拿掉再找一次（`APP_NET_RETRY`；兩端都是車站時只找一次）
   - 回頭（`appTripNetReturns`，Melix 2026-12-29）：搭車離開以後又回到搭過、下過車的車站（含同一個轉乘群組）或站牌的不列，和鐵路找路的「重複經過車站」同一個通則；只有這種走法時照列
   - 備案（`appTripNetSpare`，Melix 2026-12-29）：挑出來只有一種搭法時，再補一種同類、在別的地方換車的，慢 `APP_NET_SPARE` 分鐘以內、最多多轉一次；兩端都是車站時不補。後面的 `appTripsDrop` 照樣會篩

| 起訖 | 鐵路、公車都選 | 只選鐵路 | 只選公車 |
| --- | --- | --- | --- |
| 兩端都是車站 | 鐵路的結果不變。鐵路明顯很慢時才找公車（`appTripsRailSlow`），補比最快的鐵路快 `APP_TRIPS_BUS_FASTER` 分鐘以上的（不算在鐵路的筆數裡），和最多一種比較便宜又少轉乘的（`appTripsCheaper`，見下面）；鐵路到不了時公車照列 | 和 `journeys` 一樣，公車完全不跑 | 兩站附近的站牌互相找 |
| 一端是站牌或座標 | 全部一起找，有路線、那時候有車就至少列一種有公車的 | 找附近的車站，前後步行 | 先找指定的站牌，找不到才放寬 |

- 鐵路明顯很慢：直線 `APP_TRIPS_BUS_RAIL_KM` 公里內，而且最快的鐵路超過 `APP_TRIPS_BUS_RAIL_MIN` ＋每公里 `APP_TRIPS_BUS_RAIL_PER_KM` 分鐘（Melix 2026-12-29），最多搭 `APP_TRIPS_BUS_RAIL_RIDES` 班車。找公車的 CPU 是只找鐵路的兩倍以上，承受不了太多人同時查；
  200 組車站裡公車快 5 分鐘以上的有 35 組，這個條件留住 25 組，沒留住的多半是 60 公里以上的長途
- 比較便宜、又少轉乘的（`appTripsCheaper`，Melix 2027-01-01）：例如汐止→木柵，台鐵到松山轉 66 路 $37、轉 1 次，鐵路要 $57、轉 2 次。
  - 條件：比列出的都便宜、轉乘也更少，最多比最快的鐵路晚到 `APP_TRIPS_BUS_CHEAPER_LATE` 分鐘（以抵達為準時是早出發；查一段時間時比全程），只補一種；查一段時間時是那一種在時段裡符合的每一班
  - 找公車的條件和上面一樣；鐵路已經有直達車，或有方案查不到票價時不找。經由站查詢的每一段不用（`cheaper` 是 false）
  - 原來的找完才另外找一次，只找班次數比鐵路少的。不要併成一次、把範圍放寬去找：試過會換掉 5 組原本列的公車。沒查成就不補，不影響原來的：最多用剩餘時間的 `APP_TRIPS_BUS_CHEAPER_PERCENT`%，其餘留給列方案（兩次共用同一個期限的話，它超時後原來的也列不出來）
  - 挑的時候每種路線組合留最快的一個，不能用 `appTripNetPick`：它只比時間和走路，會把便宜的擋掉
- 座標：範圍內的站牌和車站一起找，都沒有時用走得到的最近一個。車站本來就會算走到鄰近車站，不重複做
- 方案寫成路由文字再交給 `trips.php` 算時刻與票價，所以清單和「只搭這條路由」看到的一樣
- 到底站接著開回程的（規則見 [bus-data](../bus-data/SKILL.md)）：路網檔最後面多收一批樣式（檔頭 `thru` 起），去程那一段只能上車、回程那一段只能下車，找路由和對時刻的做法不變。過了底站只坐到附近 300 公尺內的不收，在底站下車走過去就好
- 時間上限 `APP_NET_SECONDS`，時間或記憶體不夠時略過這一段，前面查到的鐵路、公車直達照列
- 找路由和對時刻的資料用完就放掉，再算票價和時刻；多留一份就可能超過主機的記憶體上限。改了這一段要用 `php -d memory_limit=128M` 跑長途（例如大甲→壽豐）看最高用量
- 載入時刻資料（`transferRouterData`、`transferStationDep`）要一筆一筆讀（`$db->run()`），不要用 `$db->all()` 先把全部的列放進記憶體；發車時刻 `[秒, 群組, 車種, 到站秒]` 由各營運路線共用同一份，不要另外複製
- 以抵達為準、查末班車時，RAPTOR 會展開捷運整天的發車時刻：清單內容一樣的共用同一份（`transferPatternDepartures`），找完一輪、用量超過上限的 `APP_MEMORY_ROOM_PERCENT`% 就放掉（`appMemoryRoom`），接著找路線才有空間；這個值訂得比長途查詢的基本用量低，會每一輪都清掉、下一輪又全部重讀（深夜出發的長途會明顯變慢）。改了這裡要另外量長途的末班車（例如仁武→陽明教養院）
- 量記憶體時要從空的路線快取（`cache/app_routes`）開始，這時用得最多；並確認 `memory_limit` 真的有套用（程式裡再設過就會蓋掉命令列的）

### 旅程：首班、末班（`first=1`、`last=1`，`appTripsDay`、`appTripNetDay`，2026-12-30）

參數和營運日的規則同 `journeys`。和一般查詢用同一套找法，各種走法都列，只是比時刻、不管等多久：

- 一般查詢從半夜 03:55 往回查會漏掉末班：對時刻時略過「前後 2 小時內沒有車」的公車（`appTripNetServed`），末班車早就開走了；查首末班時整個營運日都看（`appTripNetClock` 的 `$whole`）
- 找路由不看時刻、只留最快的，最快的路線不一定開得最晚，所以一輪一輪找：找到最晚的一班以後，只用在它之後還有車的公車再找一次路由，到沒有更晚的為止，最後照一般查詢的找法再確認一次（首班方向相反）
- 沒有班次資料的公車（`appTripNetUnknown`）不能當成半夜還有車：先當成沒有車，沒有別的走法才用 `APP_TRIPS_DAY_GUESS` 的時刻查一次，`meta.no_schedule` 標出來
- 只有搭計程車才到得了的（`appTripsMixed`）排最後才找：整天的班次要展開很多，有別的走法時不必算。只有國道客運到得了時照樣一起比、一起列
- 並列的公車路線挑開得最早（最晚）的那一條（`appPlanCatch` 的 `$env['best']`）；一般查詢用第一條搭得到的
- 首頁和 AI 助理用這個查（2026-12-30；之前是「隔天 03:55 前抵達」「04:00 後出發」）：網址 `day=first|last`，表單值 `day`（`client/src/utils/serviceDay.js`）。首頁表單沒有選首末班的地方（Melix 2026-12-17 改版、12-30 決定），由 AI 助理的小卡或連結打開；
  只選鐵路、兩端都是車站時也用 `trips`，不用 `journeys`（它照早晚列整天的班次，不是每種走法各列一班）。軌道運輸那一頁沒有這個狀態，舊網址的 `time=03:55`、`time=04:00` 照原來的查
- 沒帶 `first`、`last` 的查詢結果不變。檢查：`tripnet_test.php` 的首末班部分

### 旅程：經由站（`app/via.php`，Melix 2026-12-31）

`app_trip/trips` 的 `via1`～`via3`（最多 `APP_TRIPS_VIAS` 個），寫法同起訖，照順序都要經過。旅程和軌道運輸都用這個（軌道運輸帶 `use=rail`）。Melix 定案的規則：

- 同一班車開過經由站也算，不必下車，前後合成一段
- 只要有得換，一定列一個在每個經由站都下車換車的：說「在那裡轉車」時，不可以全是直接開過去的（Melix 2027-01-01）。鐵路、公車都選時，也列一個在經由站改搭公車的（「在松山轉公車」），慢太多的不列
- 不做停留時間，只留換車的時間
- 對調起訖一律鏡像：起點、終點互換，經由站順序反過來

做法：

1. **找走法**（`appTripsViaWays`）：兩個地點之間各查一次一般的旅程，下一段從這一段最早到的時刻查；以抵達為準時從終點往回查。兩端都是車站時另外加上鐵路路由清單的每一條（`appTripsViaRail`），不然清單沒有列代表的走法（例如高鐵直達）接不到
2. **接起來**（`appTripsViaCombos`、`appTripsViaJoint`）：排列組合估時刻，留 `APP_TRIPS_VIA_COMBOS` 種，接成整條路由。捷運、公車同一條線同方向的在這裡合成一段；台鐵、高鐵在對時刻時自己會接
3. **對時刻**（`appTripsViaAt`）：整條路由重算，再從另一頭往回收一次，等車的時間不會排在半路。近的時段沒有車就看一整天（末班、半夜才接得起來）
4. **挑選**（`appTripsViaBest`）：最早到、最少轉乘、最短、最便宜，加上不輸它們的，再補還沒出現的交通工具搭法

- 下車換車的（`appTripsViaOff`）：挑出來的都是坐過去的時候，把會接到同一班車的地方寫成 `車站.walk.同一站` 再對一次時刻，換車時間用 `appChangeMinutes`，而且不可以又是同一班；放進 `appTripsRank` 的 `$more`，不會被挑掉。聊天小卡（`plan.js` 的 `pickCards`）也留一張給它
- 在經由站改搭公車的（`appTripsViaToBus`）：兩個車站之間平常只列比鐵路快的公車，所以從經由站出發的那幾段另外找直接搭公車的，組合分開留、不和一般的搶名額，也放進 `$more`。整趟超過最快的 1.5 倍加 30 分就不列。這一步時間或記憶體不夠時只放棄它自己，其他的照列；改了這裡要用 `memory_limit=128M`、不用 opcache 查經由站（`via_test.php` 最後有）
- 票價：去經由站再折回來時，頭尾一張票會太便宜或查不到，在經由站分成兩張（`appTripsViaFare`）
- 有經由站時不找國道客運幹線，`trunk=coach` 回 40020
- 檢查：`via_test.php`

### 旅程：國道客運當長途幹線（`app/coach.php`，Melix 2026-12-29 設計：反推法）

鐵路的幹線是先挑車站再接兩頭（`trunk.php`）；國道客運各站只有部分路線，所以反過來從客運推。只用在兩端生活圈不同又不相鄰的查詢：

1. **找客運**（`appCoachLinks`）：起點生活圈上得了、終點生活圈下得了的國道客運，記下兩頭停的每一站，遵守只能上車、只能下車
2. **兩頭找路**（`appCoachReach`）：起點往外找到每一個上車站，終點反過來操作。公車、火車、捷運、輕軌都用，不出生活圈、不搭高鐵，也不拿別條幹線客運來接駁；第二班以後的公車只看直接開到客運站牌附近的
3. **排名**（`appCoachRank`）：每條路線取整趟（接過去＋客運＋下車後）最快的一組上下車站，每次轉乘多算 `Trunk.TransferMinutes` 分（Melix 2026-12-29：照整趟時間，不只看客運車程）
4. **接起來**（`appCoachPlans`）：前幾名交給 `appTripNetMatch` 對時刻，寫成路由文字再由 `trips.php` 算時刻和票價，清單和「只搭這條路由」看到的一樣

- 不能只放寬 `appTripNetSides`：高鐵快的時候，客運在找路由（`APP_NET_SLACK_MAX`）、挑選（`appTripNetPick`）和最後的 `appTripsDrop` 都會被刷掉，所以自己一類，由 `appTripsRank` 的 `$more` 加進清單，不參加挑選
- 什麼時候列（`appCoachWorth`，Melix 2026-12-29）：比原來的都早到、都便宜或原來沒有方案時列一種，兩端都是車站也一樣；其他的用 `trunk=coach` 才看得到，`trunk_route` 指定哪一條
- 沒有直達的（或那時候沒有車）才找相鄰生活圈上下車的（Melix 2026-12-29，`APP_COACH_ADJACENT`）
- 上下車看沿途每一站。客運站清單 `FreewayHubs`（`transfer_regions.json`，Melix 2026-12-29 決定列清單）只在差不多快時優先，依 2026-12-20 的離線資料列了 20 處，資料更新後用 `coach_test.php --hubs` 看要不要補
- 這個方向沒有班表的子路線不當幹線（`appCoachRunning`），也不拿來接駁：接駁公車可以當成等幾分鐘就有，一天沒幾班的長途客運不行。2026-12-20 的資料有 111 個樣式沒有班表，多半是同一條路線的其他走法，整條沒有的只有 1871、1873 和 1828 往彰化
- 不搭國道客運（`extra` 含 4，Melix 2026-12-30）：不找這一段；生活圈裡的也不用標成國道客運的路線（`route_type` 13，只有公路客運的資料有），市區公車、一般公路客運照列，走高速公路的也是。
  從一開始就不用（`appBusOdPlan`、`appBusOdReach` 的 `$noCoach`，`tripnet.php` 的 `appTripNetCoaches`），不是查完再濾：查完再濾會有不少題變成沒有方案，別的走法早就被國道客運擠掉了
- 可以選的幹線只列整趟比最快的慢 `APP_COACH_SLOWER_PERCENT`％ 以內的
- 要不要多列一種，是和「最後真的會列的」方案比（先 `appTripsDrop`）；原來的方案有一段沒有票價時，光查得到的那幾段就比客運貴，也算客運便宜
- 畫面：回應有 `Trunks`（或已經切過去）時，首頁結果上面出現「長途」切換（`client/src/components/trip/TrunkSwitch.vue`）：全部走法、國道客運（`trunk=coach`），再選一條就帶 `trunk_route`；網址是 `tk`。換了起訖回到全部走法
- 沒查成（逾時、記憶體不夠、資料重建中）不影響原來的方案：照列，`Incomplete` 會有 `bus`；一個方案都沒有時和整個查詢沒查成一樣處理（逾時、查詢失敗回 503），不說成沒有車

### 路由回歸測試（改路由演算法或找路規則後一定要跑）

- `php agent/skills/rail-transfer/scripts/coach_test.php`：國道客運幹線（什麼時候列、原來的方案都還在、上下車限制、時刻接得上、指定幹線、路由文字再查一次）。起訖從資料裡抽，不寫死。`--times` 比較車程、`--hubs` 列客運站候選、`--report=清單.json` 逐組和原來的方案比。改了 `coach.php`、`trips.php`、`tripnet.php` 就跑

- `php agent/skills/rail-transfer/scripts/trips_test.php`：`app_trip/trips` 的起訖代碼、公車路由字串、合成方案與挑選、公車估計車程（方案用假的；別名站讀轉乘規則，本機要有鐵路的離線資料）。改了 `trips.php`、`route.php`、`busod.php` 就跑
- `php agent/skills/rail-transfer/scripts/via_test.php`：旅程的經由站，用本機資料實際查（照順序經過、時刻接得上、同車合成一段、來回票價、首末班、前後班）
- `php agent/skills/rail-transfer/scripts/tripnet_test.php`：旅程的鐵路＋公車一起找（公車路網檔、起訖點的規則、快幾分鐘才補、保底、以抵達為準、一段時間、路由文字再查一次）。用本機的鐵路和公車離線資料，只檢查規則，不寫死班次。改了 `tripnet.php`、`busruns.php`、`trips.php` 就跑
- `php agent/skills/rail-transfer/scripts/holiday_test.php`：例假日用的班次（資料庫和原始時刻表比、整個查詢和星期日比、前後的營運日、只給星期時不變、公車服務日）。改了 `holiday.php`、`finderdb.php` 的 `weekmask`、或篩班次的地方就跑
- `php agent/skills/rail-transfer/scripts/route_regression.php`：跑 `agent/skills/rail-transfer/tests/route_cases.json` 的案例，全部要通過；`--case=ID` 只跑一條。
- 案例檔不存班次時刻（使用者規則 2026-12：存時刻的話時刻表一改就失敗）。每次執行都用目前的時刻表當場判斷：
  - 最佳值對照 RAPTOR：同一份時刻表、同一個排除條件，RAPTOR 直接在班次上搜尋（不經過路由）算出時段內的最早到達（抵達時刻模式：最晚出發）與最少轉乘；journeys（與 API 同一個 appJourneysCompute，帶 variants）的代表方案、最少轉乘比它差就是路由不見或被篩掉，算失敗。比它好只提示（RAPTOR 的模型差異）。案例不用特例站碼（例如臺北-環島 TRA-1001，資料上的別名站），起訖用一般車站。
  - 結構：routes 的 routes_include（一定要有）、routes_exclude（路由代碼不能含有）、routes_via／journeys_via（路由清單／journeys 方案至少一條途中經過「站|站|…」其中一站）。
  - 查詢條件：每個方案都要遵守 extra（不搭高鐵就沒有高鐵、不搭對號就沒有臺鐵對號車）、max_transfers、via（途中停靠站有那一站）、抵達時刻模式不晚於時段迄。
    有 via 或 max_transfers 的案例不和 RAPTOR 比最佳值（RAPTOR 找的是不限條件的最佳）。查詢結果對不對都在這裡測，自然語言查詢測試只看參數
- 改程式前後比對（同一份時刻表）：改之前 `--save=快照檔`，改之後 `--compare=快照檔`，比代表方案與三個標籤（Fastest／ShortestTime／FewestTransfers），變差（較晚到或較早出發、行車較久、轉乘較多、方案不見）算失敗，變好、一樣好但方案不同只提示；也列出前後的計算耗時。快照記資料版本，時刻表更新過就不比對（重新存一份）；快照是暫存檔，放 scratchpad，不進版控。
- 臺鐵、高鐵不分線（不像捷運、輕軌）：只要時刻表有班車同時停兩站，系統直達段「站.TRA.站」就算找到，走哪一條線不是判斷依據。系統直達段的 Paths（「站.路線.站…」）是參考資料，留著看可能的走線：paths_include 只檢查路線串頭尾兩站的系統直達段在路由裡（不在才算失敗），路線串本身沒列出只提示；routes_exclude 的字串只出現在 Paths 時也只提示。
- 繞島兩邊的路由要都列出：例如南迴的大武往返臺北、松山、樹林，直通車少，經臺東（北迴、花東）或經高雄、新左營（西部幹線、高鐵）轉車都要在路由清單與 journeys 裡（用 routes_via、journeys_via 檢查）。
- 比 RAPTOR 差或比改之前差都是退步，要修演算法或規則，不能改案例遷就結果。時刻表更新後不必改案例檔；結構欄位（routes_include 等）因為路網或車站真的改了而不成立時，才人工改。
- 案例涵蓋：汐止→樹林只走臺鐵、汐止→忠孝復興不經板橋、直達一定列出（大坪林→松山、南港展覽館→動物園）、海線保留、環島不回頭、支線換車、文湖線→板南線捷徑、機捷與高鐵快慢車換車、輕軌兩方向班次不對稱、南迴往北部繞島兩邊、arrive／first／last 模式、extra 排除、max_transfers、via。新增情境時加案例（id 不重複）。


### 自然語言查詢測試（改指引、代碼表或查詢 API 後跑）

- `scripts/nl_query_test/`（Node.js，開發中的測試工具）：`tests/nl_cases.json` 的 108 句多國語言的自然語言查詢。**只看組出的參數，不呼叫查詢 API、不看查詢結果**
  （使用者規則 2026-12：自然語言查詢的關鍵是能不能正確組合出查詢參數）：參數要符合語意（功能、站碼、日期時刻、排除條件…）而且合法（API 收得下）。
  `run.js` 檢查代碼表能不能照指引規則對到站碼、每句的正確參數合法；`blind.js` 盲測沒看過答案的 agent 只讀指引組出的網址。
  查詢結果對不對（不搭高鐵就沒有高鐵、幾點前到、不轉乘、經由某站…）是上面路由回歸測試的事。用法見該目錄的 README.md
