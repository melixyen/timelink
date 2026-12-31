# 前端專案說明（client/）

接軌時刻 TimeLink 的前端：Vue 3.5 + Pinia + Vite + Vue Router + vue-i18n。
所有查詢都打 TimeLink 自訂 API（`/txapi/`），路由與時刻表組合由後端計算，前端負責查詢與呈現。

## 開發

```bash
cd client
npm install
npm run dev      # http://localhost:5173
```

開發模式直接呼叫查詢服務 `https://tdx.jiapi.net`（CORS 已全面開放）；若想改走同源路徑，可把
`VITE_TDX_BASE_URL` 設成空字串，此時會使用 `vite.config.js` 內的 `/txapi` proxy。

```bash
npm run build    # 產出 dist/
npm run preview  # 預覽建置結果
npm run demo        # 直式路徑元件 demo（client/demo/，不接 API）
npm run build:demo  # demo 打包到 demo-dist/
```

## 路由模式

使用 **hash 模式**（`createWebHashHistory`），適合直接丟到靜態主機（沒有 rewrite 規則）：

- 網址形如 `index.html#/search?a=TRA-1000&b=TRTC-BR22`
- 首頁 `#/` 是旅程查詢（鐵路＋公車，路由名稱 `home`），`#/search` 只查軌道運輸。兩頁用同一個畫面元件 `SearchView`、網址寫法也相同，舊的 `#/?a=…&b=…` 照樣能用
- 換頁回到頂端以路由名稱判斷；說明頁帶 `?s=<節>` 時由頁面自己捲到那一節
- 進入頁面只載入一次，之後只切換 `#hash`，不會重新下載整包檔案
- 必要時才出現的小按鈕（例如回到路由圖表）由各頁用 `<Teleport defer>` 放到 `App.vue` 的固定位置：
  桌面版是左下角浮動區 `#float-dock`（距左、下各 5px，32×32 深底反白圖示 `.float-btn`，`data-tip` 在右邊顯示提示）；
  浮動區最上面是桌面版的回到頂端（白底 `.float-btn--light`，整頁捲過半個視窗高才出現）；
  手機版不浮動，放在底部列「回到頂端」左邊的 `#bottom-dock`（24×24）

## 打包後的路徑（base）

`vite.config.js` 設定 `base: './'`，打包結果使用**相對路徑**：

- `dist/index.html` 引用 `./assets/index-xxx.js`、`./assets/index-xxx.css`
- 動態載入的頁面 chunk 也以相對路徑於執行時計算（`import.meta.url`），不寫死 `/assets/`
- `src/assets/icons/` 的小圖示（例如步行小人 `walker.webp`）一律內嵌成 base64 打進 JS（`build.assetsInlineLimit`），不另外產生檔案；換圖直接換同名檔
- 因此 `dist/` 可以放在靜態主機的**任意目錄**下直接使用，例如
  `https://example.com/app/`、`https://cdn.example.com/timelink/`，不需要設定站台根路徑
- 路由本身是 hash 模式，與 base 路徑無衝突（`https://example.com/app/#/lines`）
- 若要部署在站台根目錄，維持預設值即可；若要與後端同網域使用同源 `/txapi`，
  建置前設 `VITE_TDX_BASE_URL=`（空字串）

## 公共資料的載入（Pinia）

`/txapi/public_*` 的資料在第一次需要時載入一次，之後一直放在 store 裡共用，
**切換路由不會重新請求**：

| Store | 資料 | API |
| --- | --- | --- |
| `stores/publicInfo.js` | 系統／營運單位 | `/txapi/public_info/systems` |
| `stores/publicStation.js` | 車站清單、車站搜尋（依關鍵字快取） | `/txapi/public_station/list`、`/search` |
| `stores/publicLine.js` | 路線清單、路線站序（依路線代碼快取） | `/txapi/public_line/list`、`/detail` |
| `stores/transports.js` | 可用的運具（啟動時載入，`hasTransport()` 決定導航、路由與連結要不要顯示某運具） | `/txapi/public_info/init` |

每個 store 都提供 `ensureLoaded()`：已載入就直接回傳，載入中則共用同一個進行中的請求，
不會重複打 API。需要強制重新載入時傳 `{ force: true }`。
查詢結果（`stores/search.js`）與站名搜尋結果也會保留，切回頁面時條件未變就不重查。

啟動流程（`main.js` 的 `boot()`）：`index.html` 先顯示載入畫面，取得 `public_info/init` 的可用運具、存進 `stores/transports.js` 後才掛載畫面。
等待上限 `VITE_INIT_TIMEOUT`；逾時或失敗時只顯示軌道並解開載入畫面，背景再試一次，成功就補上其他運具。
掛載出錯時載入畫面改成「無法載入，請重新整理」與重新整理按鈕（中英並列），錯誤記在主控台。
路由標 `meta.transport`（例如 `/bus`）的頁面，運具不可用時路由守衛導回首頁；導航與連結一律經過 `hasTransport()`。

## 前端設定（`src/config/`）

```
src/config/
├─ index.js   總出口：匯出 envConfig、menuConfig 與分組工具
├─ env.js     環境變數（client/.env）── 部署環境會不同的項目
└─ menu.js    純前端顯示設定 ── 業者分組與順序、路線順序
```

### `menu.js`：業者（營運單位）分組與順序

選站視窗的路線清單、車站清單與路線頁的分組順序，都由這裡的設定決定，
**前端拿到後端資料後不依後端回傳的順序**，而是依下列設定：

```js
export const menuConfig = {
  operators: [
    { id: 'TRA', subIDs: [], lines: ['TRA-WL', 'TRA-WL-C', ...] },
    { id: 'THSR', subIDs: [], lines: ['THSR-HSRL'] },
    { id: 'TRTC', subIDs: [], lines: ['TRTC-BL', 'TRTC-R', ...] },
    { id: 'NTMC', subIDs: ['NTDLRT', 'NTALRT'], lines: [...] }, // 新北捷運：三個系統合併成一組
    { id: 'TYMC', subIDs: [], lines: ['TYMC-A'] },
    { id: 'TMRT', subIDs: [], lines: ['TMRT-G'] },
    { id: 'KRTC', subIDs: ['KLRT'], lines: [...] },              // 高雄捷運：兩個系統合併成一組
  ],
}
```

- `id`：業者代號；`subIDs`：要合併進這一組的業者／系統代號
- `lines`：該業者底下路線的顯示順序（LineUID）；未列出的路線接在後面，依原有順序
- 渲染規則：業者代號出現在 `operators` 裡的依此順序與分組渲染；
  **沒有出現在設定裡的業者，最後依後端回傳的原有順序渲染**
- 對應目前設定的顯示結果：臺鐵 → 高鐵 → 臺北捷運 → 新北捷運（3 系統合併）→
  桃園捷運 → 臺中捷運 → 高雄捷運（2 系統合併）

工具函式（`src/config/menu.js`）：
`groupByOperator(items, nameOf)`、`groupLinesByOperator(lines, nameOf)`、
`resolveOperatorId(item)`

## 環境變數（設定檔 `client/.env`）

**所有配置類項目都集中在 `client/.env`**，fork 後直接修改這個檔案即可（修改後要重新啟動
dev server 或重新 build）。程式透過 `src/config/env.js` 讀取，缺值時使用該檔的預設值。

```bash
cp .env .env.local   # 本機想覆蓋時另存 .env.local（.env.local 不進版控）
```

| 變數 | 預設值 | 說明 |
| --- | --- | --- |
| `VITE_TDX_BASE_URL` | `https://tdx.jiapi.net` | 後端查詢服務網址；自己架設後端時改成自己的。設成空字串＝使用同源 `/txapi`（前端與後端同網域時） |
| `VITE_API_TIMEOUT` | `30000` | 單次 API 逾時（毫秒） |
| `VITE_INIT_TIMEOUT` | `5000` | 啟動時等可用運具（`public_info/init`）的上限（毫秒）；超過或失敗時先只顯示軌道並解開載入畫面，背景再試一次 |
| `VITE_APP_NAME` | `接軌時刻` | 產品名稱（頁首、頁尾、瀏覽器標題） |
| `VITE_APP_SUBTITLE` | `TimeLink` | 產品副標題 |
| `VITE_ORG_NAME` | `極光駭客` | 發行單位／所屬組織 |
| `VITE_APP_VERSION` | `0.1.0` | 顯示用版本號 |
| `VITE_HOMEPAGE_URL` | `https://tdx.jiapi.net/` | 首頁連結（留空不顯示） |
| `VITE_CONTACT_EMAIL` | （空） | 聯絡信箱（留空不顯示） |
| `VITE_DATA_SOURCE_NAME` | `TDX 運輸資料流通服務平臺` | 資料來源名稱 |
| `VITE_DATA_SOURCE_URL` | `https://tdx.transportdata.tw/` | 資料來源連結 |
| `VITE_LICENSE_NAME` | `政府資料開放授權條款` | 授權名稱 |
| `VITE_LICENSE_URL` | `https://data.gov.tw/license` | 授權連結 |
| `VITE_DEFAULT_FROM_STATION` | `TRA-1000` | 預設出發站（車站代碼；預設為臺北） |
| `VITE_DEFAULT_TO_STATION` | `TRA-0960` | 預設到達站（車站代碼；預設為汐止） |
| `VITE_DEFAULT_START_TIME` | `07:00` | 預設乘車時間起點 |
| `VITE_DEFAULT_END_TIME` | `09:00` | 預設乘車時間終點 |
| `VITE_DEFAULT_WEEK` | `auto` | 預設星期幾：`auto`＝今天，或 0（星期日）～6（星期六） |
| `VITE_DEFAULT_RESULT_LIMIT` | `10` | 查詢結果預設顯示筆數 |
| `VITE_MAX_RANGE_MINUTES` | `180` | 查詢時段最長分鐘數（需與後端限制一致） |
| `VITE_STATION_SEARCH_LIMIT` | `10` | 站名搜尋預設筆數 |
| `VITE_DEV_PORT` | `5173` | dev server 埠號 |
| `VITE_DEV_PROXY_TARGET` | `https://tdx.jiapi.net` | 開發模式同源 `/txapi` proxy 的轉發目標 |
| `VITE_GA_ID` | （空） | Google Analytics measurement ID，留空不載入 |
| `VITE_MAP_PROVIDER` | `google` | 整站的街道地圖用哪一家（`src/maps/index.js` 的 `PROVIDERS`；目前只有 Google），見「地圖」 |
| `VITE_GOOGLE_MAPS_KEY` | （瀏覽器金鑰） | Google Maps JavaScript API 的瀏覽器金鑰，打開地圖時才載入；留空＝地圖改成外部連結 |

## 起訖欄位（旅程、軌道運輸、公車客運共用）

起訖是 `components/EndPair.vue`：兩個 `EndField` 和中間的對調鈕。欄位怎麼用由參數決定，三頁只差這幾個：

| 參數 | 旅程 | 軌道運輸（預設值） | 公車客運的起訖 | 說明 |
| --- | --- | --- | --- | --- |
| `uses` | 跟著「搭乘」的開關 | 只有鐵路 | 只有公車 | 找哪幾種站，也決定哪些代碼算選定。只找公車時候選全部列出來 |
| `ways` | 車站、地圖、目前位置 | 只有車站 | 站牌、地圖、目前位置 | 欄位下面的按鈕：`stations`（只找公車時寫「站牌」）、`map`、`here`，按了由頁面 `provide('browseStations')` 打開視窗 |
| `fuzzy` | 開放 | 不開放 | 不開放 | 模糊比對：沒有選定、只打字也能查 |
| `codes` | `tripCodes` | `tripCodes` | `odCodes` | 代碼的寫法：`utils/tripEnd.js` 的 `BUS-…`、`GEO-…`，或 `utils/busOd.js` 的 `s:…`、`p:…`、`g:…` |
| `names` | 不給 | 不給 | `useBusOd` 的 `nameOf` | 選定的地方叫什麼。沒有給時用選的時候記下的文字 |

- 經由站（`vias`，旅程和軌道運輸開放，公車客運的起訖沒有）：起點和終點中間的「＋ 經由」一次多一格，最多三格，每格是同一個 `EndField`，× 是拿掉整格。表單欄位是 `vias`（擺了幾格）、`via1`～`via3`、`via1Text`…，
  規則都在 `utils/via.js`：查詢時空的格子收掉；對調時順序反過來；網址是 `v1`～`v3`、`tv1`～`tv3`（軌道運輸只有代碼）。有經由站時軌道運輸也查 `app_trip/trips`（帶 `use=rail`），「選擇路由」只有查到的走法，沒有「長途」切換；
  常用路線與最近查詢把經由站算進去，經由不同就是不同筆
- 選定（表單裡有代碼）：黃底，左邊出現短框
- 只打字、沒有選定：
  - 開放模糊比對：白底，下方細條寫用文字比對，查詢時由後端比對；查完寫出實際用的地方，按「選定」就改成選定那裡
  - 一定要選定：紅底白字，下方細條寫還沒選定。打的字只用來找站，不進表單、網址與常用路線；「尋找」、換時間、選擇路由都不能按。
    網址帶來的代碼查不到車站時也是這樣
- 短框（規則在 `utils/stationMark.js`）：捷運、輕軌寫車站標示上的編號（BL12）；台鐵、高鐵的車站代碼旅客用不到，寫是哪一家（外文 TRA、THSR）；公車、客運同一個顏色，靠字分辨（City Bus、Intercity Bus）。
  下方細條寫營運單位與路線（台北捷運・板南線），量過放不下時營運單位改寫代碼（TRTC）
- 站名占中間到右邊，一行放不下就排兩行、縮小字，高度固定（`EndField` 的 `fit()`）。輸入框不能換行，所以平常顯示的是另一份文字，點進去才看到輸入框。
  清除鈕貼著右邊，對調鈕壓在起點站牌的右下角，那塊的細條讓出位置
- 打字的候選（`composables/useEndSearch.js`）：中文一個字、英文數字兩個字開始找；車站先列本地找到的，再補後端模糊比對的（拼音、簡體），站牌問後端。
  還沒選定的字，點回欄位會再列一次候選
- 同名、300 公尺內的站位是同一個地方，候選只列一筆，市區公車與公路客運分開（`utils/busOd.js` 的 `mergeStops`），選了把併進來的站牌全部算進去；離得遠的同名站位列出經過的路線（`composables/useStopRoutes.js`，和找站牌共用）
- 縣市：**站牌寫所在的縣市**（`City`），**路線寫主管的縣市**（`Scope`；307 在基隆、台北、台中、屏東各有一條）。站位代碼 `BUS-<縣市>-…` 裡的是主管的縣市，不能拿來顯示；
  所在縣市在搜尋、附近站牌與 `app_trip/trips` 的回應裡（`stores/bus.js` 的 `cityOf`），還不知道時只寫「站牌」
- 目前位置：這次打開網頁後按的才寫「目前位置」，重新打開、最近查詢裡寫「選定的位置」；下方細條寫站牌範圍，不寫經緯度

## 選站視窗（旅程、軌道運輸、公車客運共用）

起訖的車站和公車站牌都在同一個視窗裡挑（`components/StationPicker.vue`）：先選一條路線，再從它的站裡點一個；鐵路還可以在路網圖上點。有哪幾項由 `uses` 決定：

| 從哪裡打開 | 寬度不到 1024 | 1024 以上 |
| --- | --- | --- |
| 旅程，鐵路和公車都找 | 三個分頁自己一排：路線清單、路網圖、公車站牌 | 左欄上面切換軌道運輸、公車站牌 |
| 旅程只找鐵路、軌道運輸 | 標題旁兩個分頁：路線清單、路網圖 | 兩邊並排，沒有切換 |
| 旅程只找公車、公車客運的起訖 | 沒有分頁 | 沒有切換 |

選的是車站就打開鐵路，選的是站牌就打開公車，都沒有時是上次用的（localStorage `timelink.stationPicker`＝鐵路的分頁，`timelink.stationPicker.kind`＝鐵路或公車）。

**鐵路**：路線清單（`StationList`）與路網圖（`RailwayMap`）。
兩邊連動：清單選了路線，圖移到那條線；圖上點了車站，清單換到那條線、停在那一站。清單點一下就選好，圖上點了要再按確定。

- 旅程、軌道運輸的視窗由 `EndPicker` 帶著，放在 `SearchView`、起訖共用，`EndPair` 用 `inject('browseStations')` 打開；公車客運的由 `BusOdForm` 帶著。
  不放在表單裡：平板轉向時表單會換位置重建，視窗不能跟著關掉。
  選好的車站怎麼寫進表單、有沒有街道地圖、找哪幾種站，由各頁在 `composables/useSearchPage.js` 的 `setEnd`、`mapPicker`、`uses` 決定；查詢與找站各頁照舊
- 路網圖是整個台灣一張圖，可以一路捲下去；圖由 `public/canvasTaiwanRailwayMap` 畫，只畫看得到的地方。
  圖的下面一排是六個生活圈，點一下就跳過去，標著的是現在看到的那一個：離畫面正中間越近的車站算越多，加起來最多的那一個。
  按過的生活圈在畫面裡還看得到就一直標它（寬螢幕同時看得到東西兩岸）
- 路線清單最上面是依系統分組的路線（chip 帶路線代表色），一開始列全部車站。
  選一條路線後只列該線的車站，並依站序排列、標示可轉乘的路線；再按一次同一條路線即取消篩選

視窗裡是照路線或路網的印象直接點，沒有找站名的輸入框；要用站名找，在起訖欄位直接打字。只有找公車路線有輸入框（路線太多，列不完）。

| 資料 | 來源 | 需求 |
| --- | --- | --- |
| 路線清單（名稱、代表色、站數） | `GET /txapi/public_line/list?system=` | 每個系統 1 支 |
| 車站 → 所屬路線（`Lines` 欄位） | `GET /txapi/public_station/list` | 已載入，**不需額外請求**即可篩選路線 |
| 路線站序、轉乘路線、區段 | `GET /txapi/public_line/detail?line=` | 選該路線時才查，結果快取 |
| 全站「路線 → 站序」一次取得（備援） | `GET /txapi/finder/rail_stations` | 1 支（約 90 KB），可一次建立全部路線的站序索引 |

`public_station/list` 的 `Lines` 欄位即為線→站的反向索引（545 站中 14 站同時屬於多條路線，
例如八堵同時屬於西部幹線與東部幹線），因此路線篩選本身不需要任何額外 API。

**公車站牌**：找路線（`components/bus/BusRouteList.vue`）與那條路線的站牌（`components/bus/BusRouteStops.vue`）。

- 打路線編號列出符合的路線，還沒打字時列收藏與最近看過的。手機選了路線就換成它的站牌，「← 全部路線」回去；電腦左邊路線、右邊兩個方向的站牌並排
- 方向、子路線的分法和路線頁共用（`utils/busDirs.js`）。每一站都可以選，不擋最後一站、第一站，也不擋國道客運只能下車、只能上車的站（循環線的最後一站還能繼續搭；選的是地點，會找所有經過的公車）
- 選了一支站牌，同一個地方的同名站牌全部算進去，和打字選的一樣（`utils/busOd.js` 的 `placeOfStop`：用站名再搜尋一次）；查詢不限定是這條路線
- 選的路線與站牌記在 `stores/bus.js`（`notePick`）：再打開時停在那一站，選另一端時接著看同一條路線

## 地圖（路線地圖、站牌位置、地圖選站、旅程選點共用）

全站的街道地圖是同一套元件，分兩層。自己畫的路網圖（`RailwayMap.vue`）不是街道地圖，不在這裡。

- `components/map/MapWindow.vue`：整頁滑出的地圖視窗，各功能都用這一個，props、事件、插槽都直接寫在它上面；`alive`、`visible` 分開，藏起來時地圖不銷毀
- `components/map/MapView.vue`：地圖本身（載入、畫圖、點選、小視窗、失敗的退路）。`MapWindow` 裡面就是它；以後要放在頁面中間就直接用它
- 各功能只給資料：`BusRouteMap`（標籤、連線）、`BusStopMap`（標籤）、`BusNearbyMap` 與 `TripMapPicker`（點、圓、站的標記），不碰任何一家的地圖 API

| props | 內容 |
| --- | --- |
| `markers` | `[{ id, lat, lng, title, z, mark, fixed }]`；`mark` 是畫法（`maps/marks.js`：`tagMark` 寫字的標籤、`dotMark` 圓點、任意 SVG 路徑），`fixed`＝不能點。多帶的欄位原樣交給 `pick` 與 `popup` |
| `lines`、`circles` | `[{ id, points, color, width, opacity }]`、`[{ id, lat, lng, r, color }]`（`r` 是公尺） |
| `focus` | 要看的地方：`{ lat, lng, zoom }` 或 `{ points, padding, maxZoom }`，給一個新的就移過去 |
| `v-model:view`、`viewKey` | 記住位置與縮放：`viewKey` 相同時，下次打開還原 |
| `center`、`zoom` | 還沒有 `focus` 時停在哪裡 |

資料換了，地圖自己比對：新的加、變的改、沒了的拿掉；有加減時小視窗關掉。

| 事件 | 什麼時候 |
| --- | --- |
| `tap` | 點地圖空白的地方（`{ lat, lng }`） |
| `pick` | 點標記（`markers` 的那一項） |
| `zoom` | 縮放級數變了（縮小時換成圓點用） |
| `ready`、`close` | 地圖好了、關掉視窗 |

| 插槽 | 內容 |
| --- | --- |
| `bar`、`side` | 地圖上方的一排；清單（手機在下方、桌機在右邊）。只有 `MapWindow` 有 |
| 預設 | 壓在地圖上的按鈕、狀態列 |
| `popup` | 點標記後的小視窗（參數 `marker`），用一般的 Vue 樣板寫 |
| `failed` | 地圖載不出來時（參數 `reason`）；`MapFallback.vue` 是每個地點一個外部連結的清單 |

### 換一家地圖

整站只用一家，由 `.env` 的 `VITE_MAP_PROVIDER` 決定。要接新的（例如 OpenStreetMap）：在 `src/maps/` 寫一個檔案，照 `index.js` 開頭註解的 `Provider`、`MapHandle` 做出同樣的函式，
登記在 `PROVIDERS`，名稱加進語系檔（`map.name.*`，「在{map}開啟」用），金鑰之類的設定放 `config/env.js`。各功能的程式不用改。只有 `maps/google.js` 可以碰 `window.google`。

各家和 Google 不同、要在自己的檔案裡處理的地方：

- 金鑰：OpenStreetMap 的圖磚不用金鑰（`usable` 固定回 `true`），但要標示來源、遵守圖磚的使用規定；`onFail` 沒有就回傳空的函式。程式庫在 `load` 裡用 `import()`，打開地圖才下載
- 標記：Google 吃 SVG 路徑加文字；Leaflet、MapLibre 用 HTML 標記，把 `mark` 畫成 `<svg>`，`label` 的位置跟著 `scale` 放大
- 點擊：點標記不能同時算點地圖（MapLibre 會往下傳，要擋）；線與圓不能擋點擊
- 座標：Leaflet 收 `{ lat, lng }`；MapLibre 是先經度再緯度，縮放級數要減 1，圓要自己換成多邊形
- 縮放停下來：Google 是 `idle`，其他家多半是 `moveend`
- 小視窗：內容打開後還會變（路線晚一點才查到），不會自己量大小的要在內容變動時重量
- 大小：Leaflet 要在藏起來又顯示、版面變動後自己呼叫 `invalidateSize()`（`resize`）；縮放鈕放右下角，左上角有我們的按鈕

## 多語系（i18n）

- 語言檔放在 `client/language/`，每個檔案都是**一層的 JSON，只有 key–value 配對**：
  `zh-TW.json`、`zh-CN.json`、`en.json`、`ja.json`、`th.json`、`vi.json`、`id.json`、`es.json`、`ko.json`
- 使用 `vue-i18n`（composition 模式），在 `src/i18n/index.js` 集中註冊
- 語言判斷順序：網址參數 `?lang=` → localStorage（使用者選過的語言）→ 瀏覽器標頭
  （`navigator.languages`；`zh-Hant`／`zh-TW`／`zh-HK` → 繁中，`zh-Hans`／`zh-CN` → 簡中，
  `ja` → 日文，`en` → 英文，`th` → 泰文，`vi` → 越南文，`id`（舊碼 `in`）→ 印尼文，
  `es` → 西班牙文，`ko` → 韓文）→ 都判斷不到時**預設英文**
- 右上角有語言選單可即時切換，切換後會同步更新 `<html lang>` 與網頁標題
- 元件用 `useI18n()` 的 `t()`；Pinia store 用 `src/i18n` 匯出的 `t()`（同樣會隨語言更新）
- 資料欄位（車站名、路線名、營運單位、車種）用 `src/utils/format.js` 的 `nameOf()` 取 API 的 `Zh_tw`／`En`／`Ja`／`Ko` 欄位：
  **選取的語系有就用選取的語系，沒有就用英文，還是沒有才用中文**；特定語言的例外（日文：日文 → 中文 → 英文）
  由後端 `GET /txapi/public_info/names` 提供（表在 `server/libs/txapi/names.php` 的 `TXAPI_NAME_FALLBACK`），
  前端啟動時載入（`src/i18n/nameRules.js`），不在前端寫死；
  泰文、越南文、印尼文、西班牙文沒有對應欄位，一律使用英文名稱。
  後端缺的語言由後端的補充名稱（`server/libs/txapi/data/name_supplements.json`）補上，前端不另外翻譯資料名稱；
  後端只提供單一語言的欄位（例如路徑文字、轉乘教學標題）則保留原文
- 語言檔各自打包成一個 chunk，啟動時只下載目前語系與備援的英文；切換語言時才下載新語系，
  下載完放進記憶體才切換（下載期間與失敗時維持原本的語言，下載時顯示不能取消的載入遮罩，見 `src/i18n/index.js` 的 `setLocale`）
- 新增語言：複製一份 `language/*.json`、在 `src/i18n/index.js` 的 `FILE`（語系代碼 → 檔名）與 `SUPPORTED_LOCALES`
  加一筆即可

### 新增／修改翻譯的規則

- **每個語言檔都必須包含全部的 key**，且 key 集合與 `zh-TW.json` 完全一致：
  新增 key 時要**同時翻譯並加進所有語言檔**，不能只加到部分檔案（漏翻的語系會直接顯示英文）
- 語言檔之間的 `{placeholder}` 必須一致（例如 `{count}`、`{time}`），不可漏掉或多加
- 語言選單的語言名稱（`app.lang.<代碼>`）在每個語言檔都要列出**所有**語言，
  **只寫語言名稱本身**（`繁體中文`、`简体中文`、`English`、`日本語`、`ไทย`、`Tiếng Việt`、
  `Bahasa Indonesia`、`Español`、`한국어`），不要加上國家
- **翻譯時的用詞依據是該語言主要使用國家的用法**，也就是「用該國的話翻」，
  而不是把同一句話照字面翻過去：

  | 語言 | 翻譯依據 | 注意事項 |
  | --- | --- | --- |
  | `zh-TW` | 台灣 | 繁體中文，臺灣用語（如「捷運」「時刻表」） |
  | `zh-CN` | 中國 | 簡體中文，中國大陸用語 |
  | `en` | 美國 | 英文 |
  | `ja` | 日本 | 日語，日本用語 |
  | `th-TH` | 泰國 | 泰語，泰國用語 |
  | `vi-VN` | 越南 | 越南語，越南用語 |
  | `id-ID` | 印尼 | 印尼語，印尼用語（印尼與馬來西亞用詞不同） |
  | `es-ES` | 西班牙 | 西班牙語，西班牙用語（與拉丁美洲用詞不同） |
  | `ko-KR` | **南韓** | 韓文，**以大韓民國（南韓）的用語為準**，不可使用北韓用語 |

  例：韓文的「時刻表」用南韓的 `시간표`（非 `시각표`）、輕軌用 `경전철`；
  西班牙文的慢車用西班牙的 `Regional`（非拉美常見的 `Local`）
- 可用 `client/language/` 底下的檔案互相比對 key 與 placeholder 是否一致


## 使用的 API

| 功能 | API |
| --- | --- |
| 系統與營運單位 | `GET /txapi/public_info/systems` |
| 車站清單（545 站） | `GET /txapi/public_station/list` |
| 車站搜尋（中文／英文／拼音／站碼） | `GET /txapi/public_station/search?q=&limit=` |
| 路線清單（依系統） | `GET /txapi/public_line/list?system=` |
| 路線站序與轉乘 | `GET /txapi/public_line/detail?line=` |
| 全站路線站序（一次取得，備援） | `GET /txapi/finder/rail_stations` |
| 時刻表轉乘方案 | `GET /txapi/app_trip/journeys?from=&to=&week=&start=&end=&by=&sort=&extra=&limit=` |
| 首頁的旅程、AI 助理的方案卡片（鐵路與公車一起，方案格式同 journeys；失敗不自動重試） | `GET /txapi/app_trip/trips?from=&to=&from_text=&to_text=&use=&week=&search_time=&by=&sort=&extra=&r=&max_transfers=` |
| 列車停靠站與時刻（停靠站視窗） | `GET /txapi/app_train/stops?train=<RunCode>&week=&pass=1` |
| AI 助理（直接呼叫聊天機器人服務；網址由 `public_info/init` 的 `Ai.Direct` 給，每次送出前換一張短效 token） | `GET /txapi/public_info/ai_prompt`、`POST /txapi/app_ai/token`、服務的 `convert_to_json` |
| AI 助理（後端設定成由本站轉發時，SSE） | `GET /txapi/app_ai/hello`、`POST /txapi/app_ai/chat` |

查詢限制（後端限制）：同一 IP 每分鐘 60 次、每小時 1000 次；查詢時段最長 3 小時。

## 專案結構

```
client/
├─ index.html
├─ vite.config.js
├─ .env                    所有配置類項目（後端網址、產品名稱、預設查詢條件…）
├─ language/                語言檔（一層 JSON，key–value；每個檔案都要有全部的 key）
│  ├─ zh-TW.json  zh-CN.json  en.json  ja.json
│  ├─ th.json（泰文）vi.json（越南文）id.json（印尼文）es.json（西班牙文）ko.json（韓文）
├─ src/
│  ├─ main.js              進入點：boot() 先取得可用運具，再掛載（Pinia + Router + i18n）
│  ├─ App.vue              框架、選單、語言切換、頁尾聲明
│  ├─ config/              前端設定：index.js、env.js（環境變數）、menu.js（業者與路線順序）
│  ├─ api/txapi.js         /txapi 呼叫層（統一錯誤處理、重試、同請求合併）
│  ├─ i18n/index.js        語言註冊、瀏覽器標頭判斷、切換語言
│  ├─ router/index.js      路由：說明 / 時刻表 / 車站 / 路線
│  ├─ stores/
│  │  ├─ publicInfo.js      系統／營運單位（載入一次共用）
│  │  ├─ publicStation.js   車站清單與站名搜尋（載入一次共用、搜尋有快取）
│  │  ├─ publicLine.js      路線清單與路線站序（載入一次共用、站序有快取）
│  │  └─ search.js         查詢條件與查詢結果（Pinia）
│  │  ├─ tripSearch.js     首頁旅程的查詢條件與結果（用 search.js 的 setupSearch）
│  │  └─ assistant.js      AI 助理：連線、對話紀錄、執行操作指令
│  ├─ ai/                  AI 助理的純函式：steps（檢查 LLM 的指令）→ plan（換成網址與表單值）、resolve（名稱→代碼）、state（目前畫面→文字）、context（組給 LLM 的情境）、direct（換 token）、sse、client
│  ├─ maps/                街道地圖的供應商：index（選哪一家與介面）、google、marks（標記的畫法）、layer（清單對到地圖上）
│  ├─ vendor/              別的專案的程式：chang_json_sdk.js（MIT）
│  ├─ components/
│  │  ├─ ai/               AssistantDock（可拖動的圓球與視窗）、AssistantChat（對話）、useDrag
│  │  ├─ HomeHero.vue      首頁主視覺（標題、支援的營運單位、發車看板時鐘、說明連結）
│  │  ├─ EndPair.vue       起訖兩塊站牌、經由站與對調鈕（旅程、軌道運輸、公車客運共用）；一塊是 EndField.vue，候選與地圖的記號是 StationMark.vue
│  │  ├─ EndPicker.vue     選起訖的視窗（旅程、軌道運輸共用）：車站（StationPicker）與街道地圖
│  │  ├─ StationPicker.vue 選車站的視窗：路線清單（StationList.vue）、路網圖（RailwayMap.vue）、公車站牌（bus/BusRouteList.vue、bus/BusRouteStops.vue）；分頁是 SegTabs.vue
│  │  ├─ map/              街道地圖（全站共用，見「地圖」）：MapWindow（整頁視窗）、MapView（地圖本身）、MapFallback（載不出來時的連結清單）
│  │  ├─ JourneyCard.vue   組合結果卡片（區段／時刻／車站／資訊／路線；票價合計與每張票的票價）
│  │  ├─ ResultOverview.vue 結果總覽：頁籤切換路由圖表／路徑清單，底下共用快速排序
│  │  ├─ JourneyDiagram.vue 路由圖表（每個組合一欄 SVG 直向路線圖，點了捲到該組合的卡片）
│  │  ├─ QuickSort.vue     快速排序（排序圖示＋預設／最早到／時間短／懶得轉／最便宜）
│  │  ├─ NearThinking.vue  找前一班、後一班時蓋在卡片上的轉圈圈
│  │  ├─ ShareSheet.vue    分享一個方案的視窗（文字、QR Code、複製）
│  │  ├─ TrainStopsModal.vue 列車停靠站與時刻視窗（點「列車時刻」「列車資訊」欄開啟）
│  │  ├─ RouteColumns.vue  路徑清單：每條路徑一欄直式路徑條，欄頂勾選；最快 1／2／3 切換
│  │  ├─ RouteStrip.vue    直式路徑條：只靠一條路由代碼畫（站名、路線色由使用的地方提供；捷運路線名稱繞線段旋轉）
│  │  └─ LocaleSwitcher.vue 語言切換選單
│  ├─ views/               SearchView / TripView / BusView / AboutView / StationsView / LinesView
│  ├─ utils/format.js      時間、顏色格式化與多語系名稱欄位挑選
│  └─ utils/routeCode.js   路由代碼解析（語法同後端 appRouteParse，只看語法）
└─ .gitignore              client/ 層次往下的忽略規則
```

## 頁面

- `/` 旅程（`TripView.vue`；`/trip` 是同一頁，網址參數也一樣）：鐵路與公車一起查，畫面、動作、三層跳轉就是軌道運輸那一頁（`SearchView`），不同的地方集中在：
  - `composables/useSearchPage.js`：一頁要提供的東西（store、網址、表單、選站、常用路線、起訖名稱、空結果的說明），沒有 `provide` 時是軌道運輸；`tripPage.js` 是首頁的。結果元件一律用 `useSearch()` 取 store，不直接用 `useSearchStore`
  - `stores/tripSearch.js`：用 `stores/search.js` 的 `setupSearch()`，換掉起訖、查詢與路由清單。只選鐵路、兩端都是車站時直接打 `journeys`，結果和軌道運輸一樣
  - `components/trip/TripSearchForm.vue`：「搭乘」一排開關（`TransportToggle`：一種交通工具一個核取方塊，至少留一種；完整名稱是提示）→ 起訖（`EndPair`，見「起訖欄位」）→ `SearchBoard`、`SearchAdvanced`，都和軌道運輸的表單共用。選站的方法與條件跟著選用的交通工具出現
  - `components/trip/TrunkSwitch.vue`：長途結果上面的「長途」切換（全部走法｜國道客運，再選一條路線），由 `tripPage.js` 的 `resultSwitch` 交給 `SearchView`：手機在換時間的按鈕下面，電腦在快速排序下面。
    回應有 `Trunks` 或已經切過去時才出現；選了就重新查詢。換了起訖回到全部走法，對調起訖時還是看國道客運（`trunkAfter`）
  - 起訖代碼的寫法（`utils/tripEnd.js`）和路由字串、API 的 `from`／`to` 是同一套：
    車站 `TRA-1000`、站牌 `STOP-<StopUID>`、站位 `BUS-<縣市>-<StationID>`（從清單選的，併進來的其他站位接著寫，後端全部算進去；地圖上選的只寫那一個）、座標 `GEO-<緯度×10⁵>-<經度×10⁵>`
  - 不打字的選法是起訖下面一排按鈕：車站、地圖、目前位置（只選公車時沒有車站）
    - 車站：見「選站視窗」
    - 地圖（`TripMapPicker`）：點一個位置，列出方圓 400 公尺內的車站（本地算距離）與站位（`public_bus_stop/nearby`），形狀與顏色見 `utils/stationMark.js`
  - 首班、末班（`form.day`＝`first`｜`last`，網址 `day=`，這時不寫 `time`、`by`，`w` 是 04:00 起算的營運日；`utils/serviceDay.js`）：查 `trips` 的 `first=1`、`last=1`。表單沒有選的地方，由 AI 助理的小卡或連結打開；
    標題列寫「12/31（四）末班車」，表單的「時刻」旁邊也標、時鐘是空的、出發到達都不選。選時刻、出發或到達、「設成現在」、研究模式就回到照時刻查；換日子、對調或換起訖、交通工具、篩選、長途切換都留著。
    換時間的按鈕：末班只能往前、首班只能往後，從列出來的第一個方案算起（末班用抵達、首班用出發時刻），按了就回到照時刻查。`meta.no_schedule` 時結果上面說明時刻是假設的。最近查詢只記起訖，和時刻一樣不記
  - 網址：和軌道運輸相同（`a b m w time by startTime endTime r noe noh card train`），多了 `ta`、`tb`（文字或名稱）、`use`（只用一種時）、`noc`（`1`＝不搭國道客運，這時沒有 `tk`）、`rad`（站牌範圍；預設值不寫、查詢時也不送，由後端照各車站的設定找）、`mt`（最多轉乘）、`tk`（切到國道客運幹線：`coach` 或那一條的 RouteUID）
  - 公車段是 `Mode: 'bus'` 的搭乘段（`utils/busLeg.js`）：路由圖表、路徑條、時間軸、選擇路由共用原本的元件，標誌寫路線號碼；時刻前面標「約」；
    時間軸多營運時段、可以搭的其他路線與路線頁連結；第三層是站牌列表（`TripBusStops`），網址 `train=leg<段號>`
- `/search` 軌道運輸（導覽列名稱，英文 Railway）時刻檢索：出發站／到達站（一定要選定車站，見「起訖欄位」）、乘車時間、星期幾、出發或到達時刻、排序、不搭的列車；
  結果依接軌時刻的呈現方式列出每一種組合（區段、列車時刻、車站、列車資訊、路線資訊）。
  還沒查詢、網址也沒帶起訖站時，上方顯示主視覺 `HomeHero`，查詢面板疊在它下緣；查詢後主視覺收起。
  結果卡片上方是結果總覽 `ResultOverview`：上方方框頁籤（`train-tabs` 的 `box`）切換「路由圖表」與「路徑」（直式路徑清單 `RouteColumns`：每條路徑一欄 `RouteStrip`，欄頂勾選，最快 1／2／3 切換；路徑數用頁籤的計數圓圈 `badge`，不寫進名稱），
  目前頁籤存在 `search.overviewTab`（重新查詢不重設）；底下是兩者共用的快速排序 `QuickSort`（只有這一處）。
  路由圖表 `JourneyDiagram`：每個組合一欄（同 JR 東日本：無邊框的灰底欄，轉乘次數、步行膠囊用白底；欄寬 64px，手機一屏約 4～5 欄），
  欄頂花費時間（一小時以上用緊湊寫法 `diagram.duration`，如「1時27分」）與出發時刻、欄底轉乘次數與抵達時刻（轉乘次數分兩行「轉乘／2 次」、直達一行，固定高度；各語系寬度才收得進欄裡），
  中間用 SVG 畫出經過的路線（捷運圓形標誌寫路線代號、臺鐵方形標誌寫車種簡稱、高鐵寫 THSR，線條用路線色）、轉乘站與步行。
  各欄共用一條時間軸（同一個每分鐘幾 px 的比例，依目前列出的組合動態算出夠用的最小值：每欄最精簡的高度 ÷ 全程分鐘數，取最小的那一欄，
  讓最長、最單純的那一欄剛好畫成最精簡的樣子，不需要精準刻度時就用很少的 px）：出發越晚欄頂越低、抵達越晚欄底越低，間距依時刻差換算、至少差 5px，
  同時刻的對齊。搭乘線條只依搭乘分鐘數；換車處同 JR 東日本不畫線、留白寫站名，留白長度依「步行＋等車」分鐘數，
  有步行分鐘數、前後車站代碼（StationUID）不同時加步行膠囊（灰色走路小人圖示＋分鐘數，不寫「步行」文字；圖示是 `src/assets/icons/walker.webp`，換圖直接換檔），最後要走到目的地時欄底畫結束點；
  路線標誌的位置同 JR 東日本：第一段在線條最上面、最後一段在最下面、中間的段與直達在線條中間；站名與標誌較佔高度、欄底不夠低時，差額加到換車的留白（直達的才加到搭乘線條）；
  欄由左到右和下方卡片同順序（依排序方式、快速排序、路徑勾選），時間軸的高低只看時刻、和左右順序無關；
  快速排序用排序小圖示代替標題，「預設／最早到／時間短／懶得轉／最便宜」用簡短輕鬆的字（`diagram.sort.*`，各語系都要短、避免撐寬，
  滑鼠移上去顯示完整名稱）；換順序時圖表捲回最左邊。
  欄底票價下面是排序標籤（同 JR 東日本 app 的「早／楽／安」）：後端的 `Tags`（Fastest／ShortestTime／FewestTransfers／Cheapest；同 JR，並列最佳的後端也都標），
  一個字或三個英文字母＋顏色（`diagram.badge.*`：中文 早／快／懶／省、日文 早／短／楽／安、其他語系用英文 Ely／Fst／Non／Chp；旅客模式以抵達為準時 Fastest 是最晚出發：晚／遅／Lat），
  顏色沿用日本轉乘 app 的慣用色（最早到 藍、懶得轉 綠、最便宜 橘，時間短用紫色）；英文縮寫用 Arial（沒有時退回 Helvetica、Roboto），字距收緊後依實際寬度 `scaleX` 縮成和一個中文字一樣寬，
  滑鼠移上去（`title`）顯示完整名稱；一列最多三個，所有欄保留同樣的列數。「最便宜」依後端的分段票價合計 `Fare.Total` 由低到高（查不到票價的排最後，同後端 `sort=fare`；後端標 `Cheapest` 的方案是代表，並列時排最前面），
  研究模式的排序選項也有「票價越便宜的越上面」（`sort=fare`）。
  票價（全票，後端 journeys／route_trains 每個方案的 `Fare`；計費分段規則見 `server/libs/txapi/data/rail_fare.md`「整合到路由」）：
  路由圖表欄底抵達時刻下面寫合計（有一段查不到時寫「—」，title 說明）；卡片標題列寫合計，列車資訊欄在每張票的第一段寫票價，
  合併計費（捷運、淡海輕軌換線不出站，環狀線併入臺北捷運，臺鐵區間車、區間快車、復興號接續）時再寫「一張票搭到 X」，同一張票的後面幾段寫「與前段同一張票」。
  金額用 `formatFare()`：幣別寫法固定，中文（繁體、簡體）「$67」、其他語系「NT$67」（外國旅客在台灣看到的標價都是 NT$；不用 Intl 的貨幣格式，西文會寫 TWD、越南文把符號放後面），
  數字照語系分位；路由圖表欄寬窄，各語系都寫「$67」，滑鼠移上去的提示仍用一般寫法
  左右捲動，點一欄捲到下方同一個組合的詳細時刻（卡片 `id="journey-<索引>"`，短暫亮框）；
  跳過去時記下原本的捲動位置，出現回上一頁的箭頭（`diagram.back`，桌面版左下角、手機版「回到頂端」旁），按了捲回圖表原位置，
  圖表大半還在畫面上時不顯示，重新查詢、換排序或勾選後不再提供。圖表與卡片都用 `visibleJourneys`，路徑勾選會同步
- `/bus` 公車客運（英文 Bus，`BusView.vue` 外殼＋`views/bus/`，開發指引 bus_d2）：只打本站離線 API `/txapi/public_bus_*`，不直打 TDX、本版不接動態
  - 三種畫面同一個路由紀錄（`/bus/:kind(route|stop)?/:id?`，name 一律是 `bus`，導覽列在二層也亮著）；換頁的捲動由 `BusView` 處理：往前回到頂端，上一頁還原位置
  - `#/bus?q=284`（找站牌加 `m=stop`）查詢首頁：全國一起找（不帶 scope、`limit=100`），結果在前端重排：完全相符絕對最前 → 開頭相符 → 包含，
    同級依地理序（`stores/bus.js` 的 `GEO_ORDER`：北→南、西→東、本島→外島，公路客運 THB 放本島最後；路線看主管的縣市，站牌看所在的縣市），超過 100 筆提示多打幾個字；
    找站牌一列一個站位（範圍＋StationID，API 已分組），標籤寫所在的縣市，名稱與縣市都相同的補上經過的路線好分辨（`composables/useStopRoutes.js`），點下去進站牌頁；
    網址帶 `c=TPE,NWT` 時這幾個縣市的站牌依序排最前面（AI 助理依用戶的話判斷），其他縣市照樣列在後面，改了站名就不帶；
    找站牌分頁另有「地圖選站」（`components/bus/BusNearbyMap.vue`，整頁滑出，參考 railtime busp.html）：手機定位或點地圖取點，
    半徑 250／500／800 公尺畫圓，`public_bus_stop/nearby` 每個站位一個標記（最多 100 個，總數較多時提示縮小半徑），點標記看經過路線、進站牌頁；
    路線模式有數字／符號鍵盤（`components/bus/BusKeypad.vue`，手機黏在底部導覽上面可收起，桌機在左欄），輸入框預設不叫出手機鍵盤；
    鍵盤整組換頁（鍵表 `components/bus/busKeys.js`）：數字頁（左欄常用字、右兩欄顏色）→ 常用字 → 字母 → 其他字，手機左右滑、進場從最後一頁 400ms 滑回數字頁、
    右邊半透明露出下一頁，桌機各頁上下排；顏色鍵直接換掉輸入改以該色開頭，其他鍵接在後面；鍵上文字依介面語言顯示，送出一律是中文
    還沒搜尋時，提示文字下方列出這個分頁（路線或站牌）的收藏與最近看過（`components/bus/BusSavedList.vue`、`composables/useBusSaved.js`：
    只存在這台裝置的 localStorage，路線與站位分開存，每筆存名稱與起訖或站牌數；收藏每種最多 20、最近看過每種最多 8）；
    路線頁、站牌頁標題列右邊的星號切換收藏，打開就記入最近看過；找不到（資料更新後消失）時在訊息旁提供移除
  - `#/bus?m=od&from=<端點>&to=<端點>` 起訖分頁（第三個分頁，`BusOdForm.vue`）：起點、終點用共用的欄位（見「起訖欄位」），選法可以混用：
    直接打站名、站牌（見「選站視窗」）、
    地圖（`BusNearbyMap` 的 `pick` 模式，網址 `map=od&side=&lat=&lng=&r=`，半徑 200／300／500 公尺，用整個範圍或只用一個站位），另有「目前位置」（300 公尺）。
    端點寫法 `s:<Scope>:<StationID>`（併起來的可以有好幾個，逗號分隔）、`p:<StopUID>`、`g:<lat>,<lon>,<r>`（`utils/busOd.js`），狀態在 `composables/useBusOd.js`。
    和旅程、軌道運輸一樣按「尋找」才查，網址的 `from`、`to` 是查的那一組；改了欄位還沒按時，結果與網址都不變。直接打開帶兩端的網址會馬上查；選到一半的欄位記在 store，去別頁再回來還在
    手機第一次按「尋找」多寫一筆瀏覽紀錄：返回鍵回到填好的表單，下一頁再看到結果；改條件重查只取代這一筆。電腦不多寫
    手機上按「尋找」後，欄位收成一列「起點 ▶ 終點」（樣式同查詢結果的藍色帶子，寫直達、轉乘數），按「改條件」展開、「收起」收回。電腦不收，結果上方寫是哪一組
    每查一次打一次 `public_bus_od/plan`（直達與一次轉乘，轉乘先 10 個、「看更多」30 個）；結果比照軌道：方案清單｜路由圖表兩個頁籤、
    快速排序（建議、最快、最少站數、最便宜），方案卡（`BusOdCard.vue`）直式列出各段，乘車段是車頭卡（路線、往哪裡、站數、估計分鐘、這段全票、營運時段、限時段），
    點下去進路線頁（`hl` 上車、`to` 下車），同一段可搭的其他路線列在下面；路由圖表（`BusOdChart.vue`）每方案一欄、縱軸是估計分鐘。
    最快的要 2 小時以上且兩端靠近軌道車站時提示改搭軌道，連到時刻檢索（`#/search?a=&b=`）
  - `#/bus/route/<RouteUID>?d=<方向>&sub=<SubRouteUID>&v=<變體>&hl=<StopUID>` 路線站牌表：去回程、同方向多個子路線／共同經營變體的切換只改網址參數（replace）；
    沒指定時先顯示子路線名和路線名相同的那組；`hl` 高亮並捲到那一站；每站右邊留動態欄（`stores/busRealtime.js` 空殼）
    各站票價：`hl` 在目前這組站序上時把它當上車站，打一次 `public_bus_fare/from` 拿後面每一站的全票，上車站標「上車」、後面各站名下方標價格
    （多種全票顯示範圍如「$230–285」、-1 寫「不售票」、算不出留白；失敗或整條算不出時不顯示）
    段次緩衝區：`public_bus_fare/zones` 整條路線一次，起迄站序與站名都對得上這組站序才在清單左側畫淺色側邊條（`utils/busFareZones.js`），清單上方一行說明
    班表（`tt=1`）帶 `hl` 且後端 `HasStopTimes`、站間時間有那站時，出現「起站發車｜本站」切換（`tta=1`＝本站，預設起站發車）：
    本站時刻依站間時間推算，算不出的班次與班距時段只列在起站發車（`utils/busTimetable.js` `hasStopTimesAt`、`atStopTable`）
    選上車站（選用的附加功能，查法仍以輸入路線編號為主）：站牌清單上方小按鈕，打開面板用目前位置找這個方向最近的站（超過 1 公里註明距離）
    或站名篩選（`utils/busBoardPick.js`），選好寫進 `hl`（replace）；`hl` 在這組站序上時改顯示「上車：站名 ✕」。每一站都可以選；選了最後一站或只下車的站時沒有票價可以標
    `to`（起訖查詢點進來的下車站）：標「下車」，`hl` 到 `to` 之間的站加底色
  - `#/bus/stop/<StopUID>[?r=<RouteUID>]` 站牌頁：`public_bus_stop/station` 以範圍＋StationID 合併站牌，經過路線去重、依地理序＋路線名排序，`r` 標出剛才的路線；
    頁尾列同範圍同名但不同站位的站牌（不自動合併）；站牌實體縣市（City）和所屬機關不同時兩個都標
  - 兩種地圖開著時網址帶 `map=`（路線地圖 `map=1`、`mapAll=1`；地圖選站 `map=near&lat=&lng=&r=`，點與半徑用 replace 更新）：
    打開地圖是一次 push，從地圖點標記進站牌頁後按上一頁會回到地圖，關地圖是上一頁（`utils/busMapRoute.js`）。
    進站牌頁時地圖只是藏起來不銷毀（共用的 `MapWindow`，見「地圖」）；
    路線頁在 `BusView` 用 `KeepAlive` 保留（每條路線一份、最多 5 條，暫停時讀自己的網址參數），所以上一頁是同一張地圖（縮放、標記、開著的小視窗都在），
    不重建、不重打 API；頁面真的被丟掉時才照網址參數與 store 的縮放／中心點還原。附近站位的結果另存 sessionStorage（座標＋半徑，最多 10 組）
  - QR Code／分享、票價說明是不記 history 的 `V3Sheet`；QR 用 npm `qrcode` 在前端產生（開啟時才載入）；
    路線頁的地圖（`components/bus/BusRouteMap.vue`，整頁滑出）把這條路線所有站牌用自訂標籤（站序. 站名）畫在地圖上並連線，可切換去回程都畫，
    縮小到 15 級以下改成小圓點（起訖站與高亮站一律顯示標籤），點標記可進站牌頁；站牌頁的地圖（`BusStopMap.vue`）只畫這個站位的站牌，標籤寫往哪裡。
    地圖載不出來、金鑰被拒時退回每站一個外部連結；沒設金鑰時是外部連結清單（`BusMapPopup.vue`）。共用的部分見「地圖」
  - 首頁、路線頁、站牌頁與班表載入失敗時，錯誤訊息旁有「重試」按鈕（找不到路線或站牌時不顯示）
  - 名稱一律「臺」顯示成「台」（`busName()`）；縣市標籤中文用 `public_bus_route/scopes` 的名稱，其他語系用內建英文名
- `/about` 說明：分節（快速開始、查詢條件、兩種模式、看懂結果、旅程與 AI 助理、進階功能、資料與服務），沒開放的功能（公車客運、AI 助理）不列，
  左側目錄（手機改成橫向捲動）、可用關鍵字篩選並標出符合的字；`?s=<節 id>` 直接跳到那一節，可分享。
  文字在語系檔 `about.*`，各節的項目清單在 `AboutView.vue` 的 `SECTIONS`
- `/stations` 車站：全部車站清單，可搜尋
- `/lines` 路線：全部路線清單，可展開站序
- `/station` 車站路線表與日式車站時刻表（`StationView.vue`，資料是 `app_station/timetable` 不帶時段的整個營運日，不改後端）：
  - `#/station?s=<StationUID>` 車站路線表：經過這站的路線與各方向（臺鐵順行／逆行、高鐵南下／北上、捷運依終點站，環狀線加下一站）
  - `&l=<LineUID>&d=<Direction>` 這站這條路線這個方向的車站時刻表：由早到晚每小時一橫排（深夜 00～03 時排在最後），
    格內大字分鐘，小字車種、車次、經由（山線／海線、支線）、行先；附註（特定日期行駛）用 a、b、c，本站始發用 ●。
    桌機滑鼠移上去有提示、表格下方列出用到的記號；手機底部浮動說明列只寫目前畫面上看得到的記號
  - `&t=<RunCode>` 打開那班車的列車時刻表（只有臺鐵、高鐵；捷運沒有列車時刻表，格子不能點）
  - `&w=<0～6>` 星期（0＝星期日），省略時用現在的營運日（凌晨 04:00 前算前一天）
  - 臺鐵依「列車離開本站以後走的路線」分組（`utils/stationTimetable.js`：用 `finder/rail_stations` 的站序建路網，
    沿列車的路線找到終點站，山海線用 TripLine 排除另一條走廊；本站始發、終點在支線上的歸到那條支線），所以轉乘站、支線的主要到發站會分開
  - 只有每班都是真實時刻（`DataTier=real`）的方向能打開；推算的方向在路線表灰掉
  - 連結循環：列車時刻表的車站名稱、查詢結果時間軸搭乘段的上下車站名稱 → 車站路線表 → 車站時刻表 → 列車時刻表 → …
    （捷運只連時刻來源是車站時刻表的上下車站）

查詢條件會寫入網址參數，複製網址即可重現同一組條件：`a` 出發站、`b` 到達站、`w` 星期（0＝星期日）、`m=research` 研究模式（旅客模式省略）、
`time` 查詢時刻（旅客模式）、`startTime`／`endTime` 時段（研究模式）、`by=arr` 依到達時刻（出發省略）、`r` 指定路由（研究模式）、
`noe=1` 不搭對號列車、`noh=1` 不搭高鐵、`noc=1` 不搭國道客運（只有旅程；沒勾省略）、`lang` 語言。

卡片右上角的「分享」（`composables/useShareTrip.js`，旅程、軌道運輸共用）給的網址多了 `j`（出發時刻-抵達時刻-走法的雜湊）與 `on`（日期，研究模式沒有），寫法與找法在 `utils/shareTrip.js`。
不寫第幾張卡片，時刻表更新後才不會變成別的方案。打開時查完就換成 `card`：那一班沒有了，打開同一種走法最接近的一班並註明；走法也沒有了，只列結果。
手機支援系統分享時直接打開；不支援、在電腦，或連結裡有沒有名稱的座標（目前位置、地圖上的一點）要先提醒時，開 `components/ShareSheet.vue`。

卡片時間兩旁的「前一班／後一班」（`composables/useNearTrips.js`，旅程、軌道運輸共用；手機的 `CardDeck.vue` 另外可以左右滑）：走法不變，整趟換成前後的班次。
按了才查：把這張卡片的路由字串當成指定路由，用同一支查詢 API 往後（看出發）或往前（看抵達）一段一段找到營運日的頭尾，查到的幾班記著，再往下換先用記著的；要查哪一段、怎麼接在 `utils/nearTrip.js`。
抵達時刻一樣的不算另一班，抵達相同的留最晚出發的。只換那一張卡片，其他卡片、排序、路由圖表與網址都不變，重新整理會回到原本那一班；分享的是換過的班次。

旅程、軌道運輸的返回與下一頁（`views/SearchView.vue`）只看網址與瀏覽紀錄：手機的表單、結果、卡片（`card`）、時刻表（`train`）一層一筆，
網址有起訖、畫面上沒有那次的結果就照網址查。畫面上的返回與關閉看前一筆（`history.state.back`）：前一筆就是上一層才退回去，否則取代現在這一筆，不自己記次數。

### AI 助理（`components/ai/`、`stores/assistant.js`）

- `public_info/init` 有 `Ai` 才下載聊天元件，再確認連得上聊天機器人服務，成功才出現圓球；後端沒設定、連不上時什麼都不顯示，其他功能不受影響
- 圓球可以拖到任何地方（位置記在 `localStorage` 的 `timelink.ai.ball`），沒讀過的回覆顯示紅色數字與內容預覽；聊天室是從圓球長出來的懸浮彈窗（電腦貼著離圓球最近的螢幕角落、可以拖標題列移動；手機四周留 10px 遮罩，點遮罩或收合鈕變回圓球），回覆動了網頁時手機自動縮回圓球；聊天室和網址、瀏覽紀錄無關，返回鍵照平常換頁（聊天室開著時頁面退一頁，聊天室保持開著）
- 對話只存在 `sessionStorage`（`timelink.ai.chat`）
- LLM 回的 `data.steps` 先經過 `ai/steps.js` 檢查（不認得的一律丟掉），`ai/plan.js` 換成網址、表單值；網址的寫法變了要一起改。指令表與測試方式見 `server/agent/skills/ai-assistant/SKILL.md`

### 停靠站視窗（`TrainStopsModal.vue`）

結果表格的「列車時刻」「列車資訊」欄點下去，開啟該班車的停靠站與時刻：

- 搭乘區間（上車站到下車站）用 journeys 一起回傳的 `StopTimes`（含通過站），與查詢結果的時刻一致
- 臺鐵、高鐵：開啟時再查 `app_train/stops?train=<RunCode>&pass=1` 取全程時刻表；搭乘區間醒目顯示，區間以外的車站 `opacity: 0.8`；查不到時只列搭乘區間
- 捷運、輕軌：沒有整列車時刻表，只列搭乘區間（不查 `app_train/stops`）。開頭標註只有上下車站是車站時刻表的時刻、中間各站依站間行駛時間比例推算；
  上車站時刻也是推算的路線（文湖線、臺中捷運）另外註明
- 有到站、離站兩個時刻時分開顯示（到／開），只有一個時只顯示那一個；通過（不停）的車站顯示「通過」；推算的時刻用斜體
- 車次只顯示真實車次 `TrainNo`；捷運沒有車次（後端 `Train`、`TrainNo` 為 null），顯示「無車次資訊」。
  `RunCode` 是查 `app_train/stops` 用的系統代碼，不顯示

## 資料來源

交通部 TDX 運輸資料流通服務平臺（https://tdx.transportdata.tw/），依政府資料開放授權條款提供；
查詢結果由本站整理計算，僅供參考，實際以各營運單位公告為準。
