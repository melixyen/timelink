# TimeLink 後臺（標題用設定的 PRODUCT_NAME）

網址：`https://<本站>/admin_panel/`（hash 路由：`#/` 首頁、`#/finder`、`#/try`、`#/sqlite`、`#/data`、`#/holidays`、`#/traffic`、`#/accounts`、`#/settings`、`#/account`）

一進來先向 `/txapi/admin_auth/me` 確認登入狀態，沒登入只顯示登入畫面，不載入任何功能頁。
新主機還沒有任何帳號時，登入畫面換成「首次設定：建立管理者帳號」（`/txapi/admin_auth/setup`，網站第一次執行後 `ADMIN_SETUP_HOURS` 小時內開放；
逾時或要重來，在網站根目錄放 `admin-setup.txt`：內容空白＝重新開放，內容 `reset`＝清除所有帳號後重新開放）。
登入後瀏覽器保存 HttpOnly 的登入 cookie（`tdx_admin`），寫入動作自動帶 `X-CSRF-Token`；登入過期（40101）會自動回到登入畫面。
版面：左側直排選單（依 `site.js` 的 `perm` 只列有讀取權限的功能，手機收成抽屜）、頂端麵包屑與右上角個人資訊、
頁尾 TDX 資料來源聲明與所屬單位、開發者（來自 `/txapi/status` 的 `site`，即設定的 `SITE_NOTICE_HTML`、`ORG_NAME_HTML`、`DEVELOPER_NAME`、`DEVELOPER_EMAIL`）。

技術與 `/panel/` 相同：不需要 build 的 Vue 3 ＋ Vue Router（CDN importmap），共用 `../panel/ui/` 的元件、主題、登入與車站快查選單。

```
libs/html/admin_panel/
├── index.html        importmap ＋ ../panel/ui/theme.css ＋ app.js
├── app.js            路由、元件註冊（installUi）、確認登入
├── site.js           標題、選單分組、路由清單與權限
├── ui/
│   ├── checklist.js  初始化檢查清單（首頁；/txapi/admin_settings/checklist；非核心運具的項目標「選用」，不算未完成）
│   ├── transport.js  運具分頁（TransportTabs，清單來自 admin_auth/me 的 transports）、公車的查詢功能（BusFinder）與查詢測試（BusTry）
│   └── layout.js     AdminRoot（登入前後切換）LoginScreen AdminLayout（選單、麵包屑、個人資訊）AdminFooter
└── pages/
    ├── index.js      首頁：初始化檢查清單（admin_settings 讀取）、帳號、可用功能、我的權限
    ├── finder.js     查詢功能：運具分頁（?transport=）。鐵路：/txapi/finder 可用的 func、資料表是否最新、來源檔；公車：public_bus_* 的 func 與資料庫狀態（admin_finder）
    ├── try.js        查詢測試：運具分頁。鐵路：輸入參數呼叫 finder；公車：選 action、func，參數自由輸入（key=value）；看請求網址、回應時間與結果（admin_finder_try）
    ├── sqlite.js     資料庫：唯讀瀏覽 SQLite（資料表清單、結構、篩選、排序、後端分頁、關聯跳轉、單筆明細；admin_sqlite）
    ├── data.js       離線資料：運具分頁（?transport=），開放與關閉、下載檔案、資料庫狀態與備份、重建與換回、先檢查與同步（自動接續、倒數、停止）、公車各範圍版本與更新紀錄、公車資料品質摘要（唯讀）（admin_download；操作見下）
    ├── holidays.js   例假日：年度節日的日期與中英文名稱，名稱有快選（`libs/txapi/data/holiday_names.json`）；存 `custom/libs/txapi/holidays.json`（admin_holiday）
    ├── traffic.js    流量管理：各 IP 請求頻率與總量、封鎖與解鎖（admin_traffic）
    ├── accounts.js   帳號管理：帳號（停權／啟用）、角色與權限、登入紀錄、所有 PAT（admin_accounts）
    ├── settings.js   設定管理：檢視、項目編輯器、整包下載 custom/（admin_settings）
    └── account.js    我的帳號：改密碼、產生與撤銷 PAT
```

## 新增一頁

1. 在 `pages/` 放一支元件，從 `../../panel/ui/index.js` 取 `auth`、`can`、`api`
2. 在 `site.js` 的 `routes` 加 `{ path: 'foo', label: '名稱', group: 'system', perm: 'admin_xxx' }`（權限路由在 `libs/txapi/admin/admin.php` 的 `ADMIN_ROUTES`）

## 資料庫頁（`#/sqlite`）

- 狀態全部在網址：`#/sqlite?db=rail&t=train_stop&f=train_key:eq:TRA-123&q=&sort=seq&dir=desc&page=2&per=50`，
  可分享、上一頁返回
- 關聯欄位（例如 `train_stop.station_uid`）點了跳到目標表並帶 `欄位:eq:值`；被參照的主鍵旁有 `↳表名` 反向連結；
  JSON 欄位內的站碼（`info.StartingStationUID` 等）在單筆明細中可跳轉。關聯登記在 `libs/txapi/finderdb.php` 的 `finderDbBrowseDocs()`（鐵路）與 `libs/txapi/bus/busdb.php` 的 `busDbBrowseDocs()`（公車；備份用同一份說明）
- 權限：`admin_sqlite` 讀取（後臺登入或 PAT；`/txapi/admin_sqlite` 的說明也要權限）
- 只讀：後端 `libs/txapi/sqlitebrowse.php` 只接受 GET、以唯讀旗標開檔，識別字白名單、值參數綁定

## 離線資料頁（`#/data`）

- 資料來自 `/txapi/admin_download/status?transport=all`（`admin_download` 讀取），分頁依回應的運具產生，網址 `#/data?transport=bus`
- 「先檢查」呼叫 `sync` 帶 `dry_run=1`（讀取權限即可，不向 TDX 取得）；「開始同步」重複呼叫 `sync`（寫入權限）直到 `done`，
  兩次之間依回應的 `next_in` 倒數，有失敗或按「停止」就停；`force` 時每次都帶同一個 `since`
- 重建、換回呼叫 `/txapi/admin_download_to_sqlite/build`、`rollback`（`admin_download_to_sqlite` 寫入；公車可勾 `skip_diff`）
- 開放、關閉呼叫 `/txapi/admin_transport/enable`、`disable`（`admin_transport` 寫入）；開放前檢查沒過時列出原因。核心運具（鐵路）一律開放，不顯示按鈕
- 沒有對應寫入權限的按鈕不顯示
- 公車分頁的「資料品質摘要」：`/txapi/admin_download_to_sqlite/quality?transport=bus`（`admin_download_to_sqlite` 讀取），唯讀檢視：
  各範圍的站牌、站位、品質旗標、站牌相距過遠、多站名、缺英文名、沒有 StationID；資料一律來自 TDX 自動更新，這裡不提供修正。
  有 `admin_sqlite` 讀取權限時，各筆連到資料庫頁看原始列

## 網址對應

根目錄 `.htaccess` 把 `/admin_panel/` 對應到本目錄的 `index.html`，`/admin_panel/<檔案>` 對應到同名檔案；
`libs/html/.htaccess` 只開放靜態檔，PHP 一律拒絕。頁面本身不含機密，資料都要登入後由 `/txapi/admin_*` 取得。
