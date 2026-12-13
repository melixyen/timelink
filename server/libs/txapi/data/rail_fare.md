# rail_fare.json：軌道票價（離線資料）

各軌道系統起迄站間的**全票**票價（TicketType 1 一般票／單程、FareClass 1 成人），資料來自 TDX 的起迄站票價 API，
不推算任何票價：TDX 沒給的就沒有。票價很少變動，所以這份檔案進版控，跟著 `libs/` 部署；更新時由 AI 代理照維護流程重新產生後 commit。

| 項目 | 位置 |
| --- | --- |
| 產生工具 | `agent/skills/rail-fare/scripts/fare_build.mjs`（Node.js，不用套件） |
| 維護流程（什麼時候更新、怎麼驗證、commit 前檢查） | `agent/skills/rail-fare/SKILL.md` |
| PHP 查詢函式 | `libs/txapi/app/fare.php`（`railFare()`、`railFares()`、`appFareLeg()`、路由分段的 `appFareJourney()`） |
| API | `/txapi/app_trip/fare`（一組起迄）、`/txapi/app_trip/fare_table`（整包） |

## 產生方式

```bash
TDX_BASE=https://<本站> node agent/skills/rail-fare/scripts/fare_build.mjs
```

經由本站的 `/api/`（TDX 轉發，用本站金鑰）下載，每次呼叫間隔 21 秒（本站呼叫 TDX 每分鐘最多 3 次）。
原始回應只放系統暫存目錄，封裝成功就刪除。選項、錯誤處理與驗證見 SKILL.md。

| 系統 | TDX 路徑 |
| --- | --- |
| TRA 臺鐵 | `/v3/Rail/TRA/ODFare`（整包是 `.json.gz` 附件，工具串流解壓、逐筆解析） |
| THSR 高鐵 | `/v2/Rail/THSR/ODFare` |
| TRTC、NTMC、KRTC、KLRT、TYMC、TMRT、NTDLRT、NTALRT、TRTCMG | `/v2/Rail/Metro/ODFare/{系統}`（安坑輕軌 NTALRT：TDX 有資料才收；TRTCMG＝貓空纜車） |
| AFR 阿里山林業鐵路 | `/v3/Rail/AFR/ODFare`（外框同臺鐵 v3） |

阿里山林業鐵路（AFR）與貓空纜車（TRTCMG）的車站不在 TimeLink 的車站清單（時刻與找路沒有涵蓋），票價照樣收；
`app_trip/fare` 接受 `AFR-360`、`TRTCMG-MK01` 這樣的 StationUID，站名回 `null`。

## 格式

```
{"meta":{…},
"TRA":{"stations":[…],"keys":[…],"tuples":[[…],…],"matrix":[
[…起站 0 到各站…],
[…起站 1 到各站…]
]},
"THSR":{…},
…
}
```

矩陣每個起站一行，其他部分不縮排：票價改版時 `git diff` 看得出是哪些起站的票價變了。檔案裡沒有產生時間，
同樣的 TDX 資料重跑一次輸出完全相同。

### meta

| 鍵 | 內容 |
| --- | --- |
| `format` | 格式版本（目前 1） |
| `source`、`fare` | 資料來源、票種說明 |
| `tierOf.TRA` | 臺鐵車種代碼（時刻表的 `TrainType.Code`）→ 票價等級 |
| `tierNames` | 每個系統的票價鍵 → 顯示名稱 |
| `systems` | 每個系統：TDX 的 `UpdateTime`、`SrcUpdateTime`、`EffectiveDate`、`ExpireDate`、`SrcVersion`（TDX 有給才有）、`records`（TDX 原始筆數）、`pairs`（有票價的起迄組數） |

### 每個系統

| 鍵 | 內容 |
| --- | --- |
| `stations` | TDX 站碼（排序），索引就是矩陣的列（起站）與欄（迄站）。StationUID＝`系統-站碼`，例如 `TRA-1000`、`TRTC-BL01` |
| `keys` | 票價鍵（排序），見下表 |
| `tuples` | 去重的價格組：每組與 `keys` 等長，對應位置是那個鍵的全票價格（新臺幣，整數），沒有為 `null` |
| `matrix` | `matrix[起站][迄站]`＝`tuples` 的索引；沒有這組起迄（含同一站）為 `-1` |

去程與回程各自存（`matrix[o][d]` 與 `matrix[d][o]`），不假設對稱。同一站（起站＝迄站）的紀錄不收（臺鐵的環島票、捷運的同站進出），對角線一律 `-1`。

### 票價鍵

| 系統 | 鍵 | 說明 |
| --- | --- | --- |
| 臺鐵 | `E` | 自強（TDX 車種 1 太魯閣、2 普悠瑪、3 自強、11 EMU3000；11 不在 Swagger 列舉但 TDX 資料有，價格與自強相同，依 Melix 2026-12 決定合併） |
| | `E2` | 自強商務座（EMU3000 騰雲座艙）：TDX 給了艙等 2 的價格才有，沒有就不列，不用標準座價格代替（2026-12 的 TDX 資料沒有，所以目前沒有這個鍵） |
| | `C` | 莒光（4） |
| | `L` | 區間（5 復興、6 區間、10 區間快） |
| | `O` | 普快（7） |
| 高鐵 | `1`、`2`、`3` | 艙等：標準座、商務座、自由座 |
| 捷運、輕軌、貓空纜車 | `0` | TDX 的車種：0 不分車種（機捷若分普通車 1、直達車 2，會分開成 `1`、`2`） |
| 阿里山林業鐵路 | `1`、`5`、`7` | TDX 的車種代碼（`/v3/Rail/AFR/TrainType`）：1 中興號、5 阿里山號、7 祝客（祝山線）。區間、主題式列車、檜木車廂等其他車種 TDX 沒有票價，查不到，不用其他車種的價格代替 |

臺鐵：同一組起迄、同一等級的各車種價格必須相同（工具逐筆檢查，不同就停止、不寫出檔案）。
TDX 每組起迄每個車種有順行、逆行兩筆（其中一筆繞環島另一側），**只留距離短的那筆**（Melix 2026-12 決定）。

## 查詢方式

```php
railFare('TRA', '1000', '1210', 3);        // 臺北→新竹 自強號全票；車種用時刻表的 TrainType.Code
railFare('TRA', '1000', '1210', 11, 2);    // EMU3000 騰雲座艙（有資料才有，否則 null）
railFare('THSR', '0990', '1070', null, 3); // 高鐵南港→左營 自由座
railFares('TRTC', 'BL01', 'R05');          // ['0' => 價格]
railFare('AFR', '360', '378', 5);          // 阿里山林業鐵路 嘉義→阿里山 阿里山號
```

步驟：`stations` 換成索引（`array_flip` 一次）→ `t = matrix[o][d]`，是 `-1` 時改查反向 `matrix[d][o]`（查詢一律帶任意兩站，正向沒有就用反向的票價；
兩個方向都是 `-1` 或站不存在＝沒有資料）→ `tuples[t][keys 裡該鍵的位置]`（`null`＝沒有這種票）。

2026-12 的資料兩個方向都有、價格也都相同；兩個方向都沒有的只有高雄捷運 O5／R10（同一個美麗島站）、新北捷運三鶯線（LB）和環狀線（Y）之間（兩線不直接相連，要分段查），
以及阿里山林業鐵路本線各站和祝山線（沼平、對高岳、神木）之間（在阿里山分段查）。
前端用 `/txapi/app_trip/fare_table` 取得整包後用同樣的步驟查。

## 整合到路由

時刻查詢（`app_trip/journeys`、`route_trains`）的每個方案都帶分段票價：`appFareAttach($journey)`（`libs/txapi/app/fare.php`）
用 `appFareJourney($legs)` 把搭乘段分成計費段，每個計費段查一次全票（`appFareLeg`）。分段規則（Melix 2026-12）：

- **捷運**（`TRTC`、`NTMC`、`KRTC`、`TYMC`、`TMRT`）：同一家公司換線不用出站，同一系統連續的搭乘段（中間只有站內轉乘的步行）合成一筆，
  「第一段上車站→最後一段下車站」查一次。中間搭了別的系統再回來就是新的一筆。例如東湖→南港（文湖線轉板南線）一筆、
  臺鐵南港→松山一筆、松山→行天宮（松山新店線轉中和新蘆線）一筆
- **淡海輕軌**（`NTDLRT`）：綠山線、藍海線在同一張票價表（跨線的起迄 TDX 有票價），同捷運合成一筆
- **新北捷運環狀線併入臺北捷運**：TDX 沒有跨公司票價，原則上分開算；但環狀線那一筆前或後接著臺北捷運，而且整筆的起訖都是臺北捷運有的車站
  （環狀線的共構站：大坪林、景安、板橋、新埔民生、頭前庄，依轉乘群組換成臺北捷運的站碼）時，和相鄰的臺北捷運合成一筆、用臺北捷運的票價
  （`Note` 註明）。例如永安市場→景安轉環狀線→大坪林＝臺北捷運永安市場→大坪林一筆；環狀線坐到中和（不是臺北捷運的站）就分開算。三鶯線不併
- **臺鐵票價等級 `L`**（區間車、區間快車、復興號，三者同一個票價）：下一段還是 `L` 就接續計費，到換公司或換搭其他等級那站為止
- **其他每段各一筆**：臺鐵自強、莒光、普快（普快有自己的票價），高鐵，淡海以外的輕軌（`KLRT`、`NTALRT`）
- 艙等一律用標準座位：高鐵標準座、臺鐵一般車廂（騰雲座艙、高鐵商務座、自由座目前不提供選擇）；跨系統分開計價；轉乘優惠、電子票證折扣 TDX 沒有提供，不自己加減

輸出：方案的 `Fare` ＝ `{Total, Complete, Segments}`，`Segments[]` ＝ `{Legs（Legs[] 的位置）, System, From, To, Tier, TierName, Price, Note}`；
每個搭乘段帶 `FareSegment`（屬於第幾個計費段）。有一段查不到（`Price`＝null）時 `Total`＝null、`Complete`＝false。
`journeys` 的 `sort=fare`（最便宜）依 `Total` 由低到高排，查不到的排最後；最便宜的方案標 `Cheapest`（票價合計相同的並列也都標；全部查不到時不標；
`search_time` 也是在最後列出的班次裡挑票價最低的，不限接近查詢時刻：「省」＝最便宜排序的第一名，同價的都標、貴的不標；
接近查詢時刻的班次裡最便宜的那班另外一定附上當候選）。
