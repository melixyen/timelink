<?php
/**
 * 給 AI agent 的查詢指引（Markdown）：用自然語言幫使用者查臺灣的軌道、公車、客運路線與班次時，怎麼把一句話變成 API 呼叫、怎麼讀結果。
 *
 * 線上的 agent 只拿得到網站，讀不到 repo 的 agent/ 資料夾，所以指引由網站直接提供：
 *   GET /txapi/readme/agent   本指引（Markdown）
 *   GET /llms.txt             同一份（AI agent 慣用的入口）
 * 根路徑（GET /）的 agent_guide、hint 與 /txapi/readme 開頭都指到這裡。
 * 數值（查詢次數、筆數上限、時段長度）即時讀設定，不寫死；只寫公開查詢的用法，不放站址以外的主機細節、金鑰或 PAT。
 * 改查詢 API 的參數或回應欄位時，這份要一起改。
 */

/** 指引的網址（根路徑、readme、/txapi 清單共用） */
function docsAgentGuideUrl()
{
    return 'https://' . ($_SERVER['HTTP_HOST'] ?? SITE_HOST) . '/txapi/readme/agent';
}

function docsAgentGuide()
{
    $host = $_SERVER['HTTP_HOST'] ?? SITE_HOST;
    $b = 'https://' . $host . '/txapi';
    $q = queryLimitSettings();
    $perMin = $q['minute'] > 0 ? $q['minute'] . ' 次' : '不限';
    $perHour = $q['hour'] > 0 ? $q['hour'] . ' 次' : '不限';
    $range = queryLimitText($q['range'], 'minutes');
    $jDef = (int) APP_JOURNEYS_LIMIT_DEFAULT;
    $jMax = (int) APP_JOURNEYS_LIMIT_MAX;
    $depDef = (int) APP_DEPARTURES_COUNT_DEFAULT;
    $depMax = (int) APP_DEPARTURES_COUNT_MAX;
    $tripsMax = (int) QUERY_TRIPS_IP_TIMES > 0 ? (int) QUERY_TRIPS_IP_SECONDS . ' 秒 ' . (int) QUERY_TRIPS_IP_TIMES . ' 次' : '不限';
    $busWait = (int) APP_PLAN_BUS_WAIT;
    $stopQueryMin = max(1, (int) APP_BUS_STOP_QUERY_MIN);
    $busScopeList = implode('、', array_map(function ($c, $x) { return $c . ' ' . $x['name']; }, array_keys(busScopes()), busScopes()));
    $busClosed = transportOpen('bus') ? '' : "**公車、客運目前沒有開放**：`public_bus_*` 與只要公車的查詢會回 503（50321），`trips`、`plan` 只找得到鐵路。以下是開放後的用法。\n\n";
    $tomorrow = (new DateTime('tomorrow', new DateTimeZone('Asia/Taipei')))->format('Y-m-d');   // 範例用：台灣時間的明天

    return <<<MD
# TimeLink 查詢指引（給 AI agent）

> For AI agents: this site answers Taiwan public transport questions — rail (TRA, THSR, metro, light rail), city buses and intercity coaches: routes, transfers and timetables.
> Places that are not rail stations (sights, schools, bus stops), buses and coaches: see section 九 (`app_trip/trips`).
> All query APIs below are public JSON over HTTPS GET, no key needed. Resolve station names to `StationUID` yourself from the station code list
> (`https://{$host}/llms-full.txt` = this guide + the list; list only: `{$b}/readme/stations`), then call the trip APIs.
> Do not use the station search API to interpret station names: it is plain string matching for the website's search box.
> Read this whole page before your first query. Full reference: `{$b}/readme`.

這份是給「用自然語言幫使用者查臺灣大眾運輸路線、班次」的 AI agent 看的操作指引：臺鐵、高鐵、各地捷運與輕軌的轉乘路線、
時刻與班次（第一～八節），以及公車、客運和從景點出發或到景點的走法（第九節）。所有查詢都是公開的 `GET`，回 JSON，**不需要金鑰或登入**。完整參數說明在 `{$b}/readme`，
每個 action 不帶 func 時（例如 `{$b}/app_trip`）回功能清單、參數與範例，不計入查詢次數。

**車站與路線代碼表（必讀）**：`https://{$host}/llms-full.txt`＝本指引＋代碼表（建議整份放進 prompt）；只要代碼表用 `{$b}/readme/stations`
（`lang=zh`、`en`、`both`（預設）；`system=TRA,THSR` 只列部分系統以節省篇幅）。代碼表依目前的離線資料即時產生，
列出每條路線依站序的 StationUID 與站名、跨系統的轉乘群組、別名；回應有 `ETag`，可以快取，帶 `If-None-Match` 沒變時回 304。
如果你讀到的是只有指引的版本（`/llms.txt`、`{$b}/readme/agent`），第一次查詢前先取得代碼表。

## 一、標準流程

1. **把地名換成車站代碼**：由你讀代碼表、依使用者的語意判斷 `StationUID`（例如 `TRA-1000`），規則見第二節。
   鐵路的查詢 API 只收代碼，直接給站名會回 40420「找不到車站」。起點或終點不是車站、或使用者要搭公車、客運時看第九節
2. **依使用者的意圖選 API 與參數**（第三節的對照表）；日期、時間換成台灣時間的 `date`、`start`、`end` 或 `search_time`
3. **讀結果、轉述**：先看每個方案的 `RouteText`、出發與到達時間、`Tags`，再依使用者需要補細節（第五節）
4. **說明資料限制**（第六節）：時刻表是定期時刻表、捷運時刻多為推算

有代碼表時，一個問題通常 1～2 次呼叫就夠：查詢 1 次（＋追問的列車停靠站）。代碼都是英數字，網址不必編碼。

## 二、站名解析

站名一律由你讀代碼表判斷，**不要呼叫站名搜尋 API（`public_station/search`）來解析使用者說的站名**：
它是網站搜尋框用的字串比對，不懂「高鐵」「火車站」「捷運」這類語意（例如搜「高鐵台中」可能比對到名稱含這幾個字的台中捷運站，
「台中高鐵」「板橋車站」這類說法可能搜不到），用它判斷站名只會比你自己讀表更容易選錯。

- 每條路線一行，依站序列出「StationUID 中文站名 英文站名」；StationUID 的前綴是系統（TRA 臺鐵、THSR 高鐵、TRTC 台北捷運…，見表頭的系統代碼）
- **同名的站分屬不同系統**（例如「台中」有臺鐵臺中 TRA-3300、高鐵台中 THSR-1040、台中捷運的高鐵臺中站 TMRT-G17），依使用者的說法挑：
  - 說「高鐵○○」：選 THSR 的站
  - 說「○○火車站」「搭火車」：優先 TRA
  - 說「捷運○○站」：選該地捷運系統
  - 其他語言：日文「新幹線」指高鐵、「在来線」指臺鐵、「駅」＝站、「空港」＝機場；韓文、泰文、越南文等音譯的地名，先換成中文或英文站名再查表
  - 判斷不出來、而且選哪個會影響結果時，反問使用者；不影響時（例如同一轉乘群組、步行可達）選最符合語意的一個並說明
- 「轉乘群組」列出同一地點可步行轉乘的不同車站（例如臺北的臺鐵、高鐵、捷運、機捷）：查路線（journeys、routes、direct）時用其中任何一站都可以，
  API 會自動加上步行轉乘；使用者明說要搭哪個系統時選那一站。查單一車站的班次（departures、timetable）只查給的那一站，
  依使用者說的路線、系統選站（問火車用臺鐵站、問捷運用捷運站）；看不出系統時自己判斷查哪一站，或群組裡每一站各查一次
- 只說城市（台北、台中、高雄…）沒說系統時：城際移動用臺鐵站（API 會一併列出轉高鐵的走法），使用者說要搭高鐵就用那個城市的高鐵站
  （名稱不同的見「同名、不同地點的車站」，例如高雄的高鐵站是左營 THSR-1070）；同一城市裡的移動用捷運站
- 「同名、不同地點的車站」列出名稱相同、但不在同一處的車站（彼此不能步行轉乘）：例如臺鐵左營 TRA-4350（舊城）與高鐵左營 THSR-1070
  （在臺鐵新左營旁）；高鐵新竹、台中、台南不在臺鐵同名站，而在六家、新烏日、沙崙。依使用者要搭的系統、要去的地方或另一端的城市選
  （「頂埔到南港展覽館」是板南線的頂埔，「市政府」看是台北還是台中）
- 「別名」列出俗稱（例如「北車」「桃園機場」）與資料上的別名站
- 俗稱、英文、拼音、錯別字：先依常識對到表裡的正式站名
- **地標、景點**：要從門口走到門口、包含公車的走法時用 `app_trip/trips`（第九節）。使用者只問搭火車、捷運，或景點就在車站旁邊時，
  依常識換成最近的車站（例如九份→臺鐵瑞芳、西門町→西門、士林夜市→劍潭），
  並告訴使用者你用了哪一站；離車站還有一段距離時（要轉公車、步行超過十幾分鐘）一併說明。離軌道站很遠的地方，自己判斷最合適的車站
- 表裡真的找不到使用者說的地名，或判斷沒有合適的車站時，告訴使用者（可以請他給附近的車站），不要猜一個站碼去查
- 單一車站的路線、前後站、可步行轉乘的車站與步行分鐘：`{$b}/public_station/detail?station=TRA-1000`

## 三、意圖與 API 對照

| 使用者這樣問 | 呼叫 |
| --- | --- |
| 搭公車、國道客運，或 X、Y 不是車站（景點、學校、醫院、站牌） | 用 `app_trip/trips`，見第九節。以下各列是兩端都是車站的鐵路查詢 |
| 「X 到 Y 怎麼去」「最快的走法」（給一個出發時刻） | `app_trip/journeys?from=X&to=Y&search_time=HH:MM&stops=0`：各種走法（高鐵、臺鐵對號、只搭區間車…）各列最快一班，回應最精簡 |
| 「幾點前要到 Y」 | `app_trip/journeys?from=X&to=Y&search_time=HH:MM&by=arr&stops=0`（HH:MM 是要到達的時刻） |
| 「X 點到 Y 點之間出發的班次」「X 點以後有哪些班次」 | `app_trip/journeys?from=X&to=Y&start=HH:MM&end=HH:MM&stops=0`（只給 `start`＝往後 {$range}）；時段最長 {$range}（只有 journeys 有這個限制，direct、timetable 不限）。`search_time` 與 `start` 的差別：`search_time` 列各種走法的最快一班（回應最精簡）；`start`（＋`end`）列時段內出發的各個班次。「X 點以後」「X 點左右」兩種都可以，依使用者要最快一班還是班次清單自己決定 |
| 「X 點到 Y 點之間抵達」 | 同上再加 `by=arr` |
| 「首班車」「最早幾點能到」 | `app_trip/journeys?from=X&to=Y&first=1&stops=0`；沒說日期、現在已過今天的首班車時，指的是明天的首班車，帶明天的 `date` |
| 「末班車」「最晚幾點出發還到得了」 | `app_trip/journeys?from=X&to=Y&last=1&stops=0` |
| 「不要搭高鐵」 | 加 `extra=2` |
| 「不搭對號車」 | 加 `extra=1`（不搭臺鐵莒光、自強、普悠瑪、太魯閣；高鐵照搭） |
| 「只搭區間車」 | 加 `extra=3`（高鐵、臺鐵對號都不搭；結果的 `FastestLocal` 標籤也是這個條件） |
| 「不要轉車」 | `max_transfers=0`（只列不轉乘的方案）；只要直達車的班次清單時用下面的 `direct` |
| 「轉最少次」 | `sort=transfers`（轉乘少的排前面，其他方案照列） |
| 「要經過某站」 | `via=<StationUID>`；兩站以上改用 `app_trip/trips` 的 `via1`～`via3`（第九節） |
| 「X 到 Y 有哪些直達車」（同一班車、不轉乘的時刻表） | `app_trip/direct?from=X&to=Y&start=HH:MM&end=HH:MM`（`class=local`／`express` 只看慢車或快車；不能指定單一車種，要普悠瑪、太魯閣等從結果的車種挑）；時段內 0 筆時不帶 `start`、`end` 再查一次，告訴使用者全天的直達班次 |
| 「這班車停哪些站、幾點到」 | `app_train/stops?train=<Train 或 RunCode>&date=YYYY-MM-DD`（從查詢結果的 `Legs[]` 拿 `RunCode`，臺鐵、高鐵也可以直接用車次 `TRA-1132`、`THSR-1305`；`date` 選填，給了會在 `RunsOnWeek` 告訴你那天有沒有行駛；不給時 `RunsOnWeek` 是 null，看 `Weekdays`（行駛的星期）與 `Note`） |
| 「某站下一班車」「某站某線往某方向的下一班」「現在還有車嗎」 | `app_station/departures?station=X`（各方向的前 {$depDef} 班，`count` 最多 {$depMax}；說了路線就加 `line`；結果依方向分組，從中挑使用者說的方向；`destination` 是**列車的終點站**，填中途站會查不到；`date` 選填，不給＝今天） |
| 「從 X 到 Y 的下一班」（要去 Y、沒指定路線） | `app_trip/journeys?from=X&to=Y&stops=0`（不給時間＝現在），不要用 departures 的 `destination` |
| 「某站的時刻表」 | `app_station/timetable?station=X&start=HH:MM&end=HH:MM`（可加 `line`、`direction`、`destination`、`date`） |
| 「有哪些路線可以走」「要轉幾次」（不看時刻） | `app_trip/routes?from=X&to=Y`（要搭的時間或班次就用 journeys） |

- `journeys` 回傳的方案數：`limit` 預設 {$jDef}、最多 {$jMax}
- **一定加 `stops=0`**，除非要列出途中每一站的時刻：預設會附途中各站時刻，回應可達上百 KB
- `full_search` 是研究工具，很慢且同一 IP 有次數限制，**不要用**

## 四、日期與時間

- 一律用**台灣時間**（UTC+8）。「今天」「明天」「下週一」請自己換算成 `date=YYYY-MM-DD`；都不給時用現在的營運日
- 使用者只說時刻、沒說日期，而那個時刻今天已經過了（例如晚上問「早上八點」「下午三點左右」）：多半指明天，帶明天的 `date` 並告訴使用者；
  首班車同理。剛過不久（一小時內）今天、明天都說得通，照你的判斷選一天並告訴使用者。時刻表（`timetable`、`direct`）查今天或明天都可以，自己判斷
  「今晚」「末班車」「還有車嗎」是今天
- 只說「早上」「下午」「晚上」沒說幾點：早上（上午、morning）＝06:00～12:00、下午（afternoon）＝12:00～18:00、晚上（evening）＝18:00～24:00。
  `direct`、`timetable` 給 `start`、`end`；`journeys` 時段最長 {$range}，只給 `start`（06:00、12:00、18:00）
- 一週從星期一算到星期日：「這週X」＝這一週的星期X，已經過了就用下一個星期X並告訴使用者；「下週X」＝下一週的星期X（今天是星期日時，下週一就是明天）；
  只說「星期X」＝下一個星期X（今天就是星期X、但說的時段已經過了時用下週）
- 時刻參數 `HH:MM` 是一般的時鐘時間，照使用者說的給即可：星期三凌晨 `00:20` 就給星期三的 `date` 與 `00:20`，API 會自動換算到前一天營運日的末班車段
- 營運日是 04:00 到隔天 03:59；回應的 `*Time` 是 00～23 時，`*Minute` 是營運日的分鐘數（深夜超過 1440）方便排序
- 只給 `start` 不給 `end` 時，時段是 start 起算 {$range}；`search_time` 不能和 `start`、`end`、`first`、`last` 同時用

## 五、讀結果

`app_trip/journeys` 成功時：`{"ok": true, "data": {"From", "To", "count", "picks", "tags", "journeys": [...]}, "meta": {...}}`

- 每個方案（`journeys[]`）：
  - `RouteText`：一行看懂的走法，例如「臺北 ─步行 4 分→ 台北 ─高鐵→ 台中 ─步行 10 分→ 新烏日 ─臺鐵→ 臺中」，可直接轉述
  - `DepartureTime`、`ArrivalTime`、`TravelMinutes`（總分鐘）、`TransferCount`（轉乘次數）、`CategoryName`（走法類別，例如「高鐵」「臺鐵區間（西部幹線）」）
  - `Tags`：這個方案在哪方面最好；名稱對應的中文在 `data.tags`（例如 `Fastest` 最早到達、`ShortestTime` 最短行車時間、`FewestTransfers` 最少轉乘、
    `Direct` 直達、`FastestNoHSR` 不搭高鐵最快、`FastestLocal` 只搭區間車最快）。`data.picks` 是各標籤對應到 `journeys` 的第幾個
  - `Legs[]`：每一段。`Type`＝`walk`（步行，`Minutes`）或 `ride`（搭車：`From`、`To`、`DepartureTime`、`ArrivalTime`、`TrainType.Name` 車種、
    `TrainNo` 車次（臺鐵、高鐵才有）、`HeadSign`／`Destination` 往哪裡、`RunCode` 班次代碼、`Week` 所屬營運日的星期、`DataTier`）
- 轉述建議：先講最符合使用者條件的 1～3 個方案（出發→到達、總時間、轉乘幾次、搭什麼車），需要時再補每段的車次與月台方向
- 捷運、輕軌沒有車次：`Train`、`TrainNo` 是 null，**不要**把 `RunCode` 當車次唸給使用者
- 沒有方案（`count`＝0）：時段內沒有車，改用 `first=1`／`last=1` 或放寬時段再查
- 失敗：`{"ok": false, "errorCode", "errorMsg"}`，代碼表 `{$b}/errors`。40420 找不到車站（多半是沒先換成代碼）、40020 參數值有誤、40021 缺必填參數、40022 沒有這個 func、40023 路由代碼有誤

## 六、要告訴使用者的資料限制

- 時刻是**定期時刻表**，依星期幾查；問的是某一天時帶 `date=YYYY-MM-DD`，例假日才會用假日班次（回應 `meta.holiday` 是節日名稱，只帶 `week` 時不看）。不含當天的誤點、停駛、連假加開或調整的班次。重要行程請使用者出發前再確認業者公告
- 捷運、輕軌的時刻多半是依班距與站間行駛時間**推算**（`DataTier`＝`derived` 或 `mixed`）：說「約幾點」
- 轉乘步行分鐘是估計值
- 票價只有全票（單程、成人）：`journeys`、`route_trains` 每個方案帶分段票價 `Fare`（`Total` 合計、`Segments` 各計費段；捷運同一系統換線不出站算一筆，臺鐵連續搭區間車、區間快車、復興號算一筆），最便宜的方案標 `Cheapest`，要依票價排序用 `sort=fare`；單查一組起訖（同一系統）用 `app_trip/fare`；轉乘優惠、電子票證折扣與優待票不提供
- 不提供座位、即時到站（公車也是照班表）、門牌地址定位；公車、客運的限制見第九節

## 七、查詢次數與身分

- 同一 IP 每分鐘 {$perMin}、每小時 {$perHour}（各查詢都算；不帶 func 的功能清單、本指引不算）；`trips` 另外限 {$tripsMax}，
  一次問一個，前一個回來再問下一個（同時太多回 42905）。超過回 HTTP 429（42901、42902），
  照回應的 `Retry-After` 秒數等待；不要迴圈重試、不要同一問題重複查
- 不需要任何身分。若你拿到本站後臺的 PAT（`Authorization: Bearer <PAT>`），查詢就不受上述次數限制；PAT 只放在 header、不要放進網址或對話，
  只做查詢時請用只有讀取權限的帳號
- `Authorization` 是本站的身分，不會送去 TDX

## 八、範例

**「明天早上九點前要從台北到台中，不想搭高鐵」**（明天＝{$tomorrow}）

代碼表：臺北 TRA-1000、臺中 TRA-3300（不搭高鐵，所以用臺鐵站）

```
GET {$b}/app_trip/journeys?from=TRA-1000&to=TRA-3300&date={$tomorrow}&search_time=09:00&by=arr&extra=2&stops=0
```

回答：列出 `Tags` 含 `Fastest` 的方案與直達的方案（`RouteText`、出發與到達時間、車種與車次），並提醒是定期時刻表。

**「從板橋到淡水，現在出發」**

代碼表：板橋的轉乘群組有 TRA-1020、THSR-1010、TRTC-BL07、NTMC-Y16，使用者沒說系統，往淡水搭捷運最常見，選 TRTC-BL07 並說明；
淡水 TRTC-R28（淡海輕軌另有淡水行政中心、淡水漁人碼頭，名稱不同）

```
GET {$b}/app_trip/journeys?from=TRTC-BL07&to=TRTC-R28&stops=0   （不給時間＝現在）
```

**「從台北101到桃園機場」**（地標）

代碼表：台北101/世貿 TRTC-R03；別名「桃園機場」→ 機場第一航廈 TYMC-A12、機場第二航廈 TYMC-A13，使用者沒說航廈時選第一航廈並說明

```
GET {$b}/app_trip/journeys?from=TRTC-R03&to=TYMC-A12&stops=0
```

**「剛剛那班自強號會停哪些站？」**

```
GET {$b}/app_train/stops?train=TRA-109&date={$tomorrow}     （train 用上一個回應 Legs[] 的 RunCode）
```

## 九、公車、客運，與不是車站的地點

{$busClosed}一趟怎麼走都用 `app_trip/trips`：鐵路、公車、客運、步行一起找，日期、時刻、`by`、`first`、`last`、`extra`、`max_transfers`、`sort` 的寫法同 `journeys`
（沒有 `stops`；經由站寫 `via1`～`via3`，不是 `via`）。

| 使用者這樣問 | 呼叫 |
| --- | --- |
| 「台北車站到日月潭怎麼去」（有一端不是車站） | `app_trip/trips?from=TRA-1000&to_text=日月潭&to_scope=NAN&date=…&search_time=09:00` |
| 「坐公車去」「只搭客運」 | 加 `use=bus`；「不要公車、客運」且兩端都是車站時用 `journeys` |
| 「我想搭國道客運」（跨好幾個縣市，例如台北到台中、高雄） | 加 `trunk=coach`：只列國道客運當長途那一段的走法，每條路線一種，兩頭自動接捷運、火車、公車 |
| 「不要搭國道客運」 | `app_trip/trips` 加 `extra=4`（可以和 1、2 相加，例如高鐵、國道客運都不搭是 `extra=6`）；市區公車、一般公路客運照列 |
| 「改搭 1610」（指定哪一條客運） | `trunk=coach&trunk_route=<RouteUID>`，RouteUID 從上一個回應的 `data.Trunks` 挑，不在裡面的先用 `public_bus_route/search` 找 |
| 「去九份的末班車」「首班車」（兩端都是車站、只問火車捷運時用 `journeys`） | `app_trip/trips?from=TRA-1000&to_text=九份&to_scope=NWT&date=…&last=1`（首班 `first=1`），見下面「首班、末班」 |
| 「台北到高雄，先經過苗栗高鐵站和大慶」（一定要經過的地方，最多三個） | 加 `via1=THSR-1035&via2=TRA-3320`，照順序；不是車站時用 `via1_text`、`via1_scope`。到各站的時刻看每個方案的 `Vias`（`Through` 是坐在車上經過）。不能指定停留多久：要在那裡玩的，一段一段查。不能和 `trunk=coach` 一起用 |
| 「307 開到哪裡、停哪些站」 | `public_bus_route/search?q=307&scope=TPE` → `public_bus_route/detail?route=<RouteUID>` |
| 「307 幾點有車」 | `public_bus_route/timetable?route=<RouteUID>&direction=0&date=…`（加 `stop=<StopUID>` 有那一站的時刻） |
| 「這個站牌有哪些公車」「附近有什麼站牌」 | `public_bus_stop/search?q=<站牌名，至少 {$stopQueryMin} 個字>&scope=…` → `public_bus_stop/station?station=<StationID>&scope=<Scope>`；座標用 `public_bus_stop/nearest?lat=…&lon=…` |
| 「搭這條公車多少錢」 | `public_bus_fare/pair?subroute=<SubRouteUID>&direction=0&from=<StopUID>&to=<StopUID>`（代碼從 `detail` 拿） |
| 「這兩個站牌之間有哪些公車」（不看時刻） | `public_bus_od/plan?from_stop=<StopUID>&to_stop=<StopUID>` |

**地點怎麼給**（起點 `from…`、終點 `to…` 寫法相同，每一端給一種）

- 車站：`from=<StationUID>`，照第二節挑
- 景點、學校、醫院、站牌：`to_text=<站牌上會寫的簡短名稱>`，**一定一起給 `to_scope`**（那個地方在哪個縣市）。同名的地方很多，沒給可能找到別的縣市去
  （只寫「墾丁」會找到新北的「新墾丁路口」，加 `to_scope=PIF` 才是屏東墾丁）。不確定時寫可能性：`KHH:0.8,TNN:0.2`
- 知道座標：`to=GEO-<緯度×100000>-<經度×100000>`，例如 `GEO-2503360-12156450`；再給 `to_text` 當顯示的名稱
- 知道站牌：`STOP-<StopUID>`，或整個站位 `BUS-<Scope>-<StationID>`
- **用文字查一定要核對 `data.From`、`data.To` 的站名與座標**：名稱是照站牌比對的，不是地圖。例如「阿里山」會找到阿里山鄉衛生所，不是森林遊樂區；
  不對時改給座標或站牌再查一次
- 門牌地址查不到（`Reason` 是 `placeNotFound`）：換成附近的地標或座標
- `scope` 代碼：{$busScopeList}（公路客運、國道客運的路線都在 THB）

**讀結果**（`data.journeys[]` 的欄位同 `journeys`）

- `Kind`：`rail` 只有鐵路、`mixed` 混搭、`bus` 只有公車客運。公車段的 `Mode` 是 `bus`，路線看 `RouteName`，往哪裡看 `Headsign`，上下車站牌看 `From`、`To`
- 公車的時刻照班表或班距推估（`DepartureSource`、`ArrivalSource` 是 `estimate`）：說「約幾點」。`Uncertain` 有 `bus` 的更不準，那條公車沒有班次資料，用多等 {$busWait} 分鐘估計
- `Fare.Total` 是 null＝有一段查不到票價，**說「票價不明」，不要當成免費**，也不要自己補數字；查得到的各段在 `Fare.Segments`。客運有好幾種票時用最低的全票
- `Trunk.Mode` 是 `coach` 的方案，長途那一段是國道客運；`data.Trunks` 是這一趟可以選的國道客運（`RouteUID`、`RouteName`、上下車站、`EstMinutes` 整趟大約幾分鐘，不含等車）。
  沒給 `trunk` 時也會多列一種有好處的客運（比較便宜、比較早到，或那時候沒有火車）；`trunk=none` 不列當長途那一段的，完全不搭國道客運用 `extra=4`
- 步行段的 `Far` 是 true：太遠走不到、又沒有公車接，分鐘數是開車的估計，請使用者搭計程車
- 0 筆時看 `Reason`：`placeNotFound` 找不到地點（`Missing` 是哪一端，或 `via1`…）、`nearDest` 起訖太近、`noLand` 中間隔著海（離島、國外），只能搭船或飛機，本站查不到、`noPlan` 到不了。`Incomplete` 不是空的，代表有資料沒查成，不要說「沒有車」

**首班、末班**（有一端不是車站，或要搭公車、客運時）

- `date` 給使用者說的那一天（同 `journeys`，營運日到隔天 03:59），不能和時刻、時段、`by` 一起給。各種走法各列一班，**第一筆**就是最晚出發的（首班是最早到的）。隔天 04:00 以後才到的夜班客運不算在末班裡，要問夜班車就用 `search_time` 查
- 一律說「大約」，並請使用者提早：公車時刻是推估的
- `meta.no_schedule` 是 true：只有沒有班次資料的公車到得了，列出來的時刻是假設的。說「查不到首末班時間，請向客運公司確認」，不要報那個時刻
- `meta.complete` 是 false：沒有找完，說可能還有更早（更晚）的

**國道客運的限制**

- 起訖在同一個或相鄰的生活圈（例如台北到宜蘭、桃園）時，`trunk=coach` 會是 `noPlan`；改用 `use=bus`，一樣找得到客運
- 沒有班表的客運不會被當成長途那一段；要換一次國道客運才到得了的走法也找不到
- 公車、客運公司的名稱（統聯、國光）不能當條件：用路線編號查，路線的公司看 `public_bus_route/detail` 的 `Operators`
- 不含塞車、加班車、座位與優惠票

**「明天早上九點台北到台中，我想搭國道客運」**

```
GET {$b}/app_trip/trips?from=TRA-1000&to=TRA-3300&date={$tomorrow}&search_time=09:00&trunk=coach
```

回答：列前 1～3 種（哪一條客運、在哪裡上下車、約幾點到、票價），並說車程照班表、塞車會更久。

MD;
}

/**
 * 車站與路線代碼表（Markdown，給 LLM 當 prompt 的一部分）：每次依目前的離線資料（finder 資料庫的車站、路線站序，轉乘群組檔，
 * 搜尋別名、別名站）動態組出，只列站碼與站名，讓 LLM 不必呼叫搜尋就能把站名換成 StationUID。
 *   $systems：只列這些系統（空＝全部）；$lang：zh、en、both
 * 不在任何路線站序上的車站（非營業站等）自然不會列出。
 */
function docsStationCatalog(array $systems = [], $lang = 'both')
{
    appDb();
    $m = appModel();
    $in = function ($sys) use ($systems) {
        return !$systems || in_array($sys, $systems, true);
    };
    $nm = function ($n) use ($lang) {
        $zh = trim((string) ($n['Zh_tw'] ?? ''));
        $en = preg_replace('/\s+/', ' ', trim((string) ($n['En'] ?? '')));
        if ($lang === 'zh' || $en === '') {
            return $zh;
        }
        return $lang === 'en' ? $en : $zh . ' ' . $en;
    };
    $sysOf = function ($uid) {
        return explode('-', $uid, 2)[0];
    };
    $stName = function ($u) use ($m, $nm) {
        return $u . ' ' . $nm($m['names'][$u] ?? ['Zh_tw' => $u]);
    };
    $alias = appNoTransferStations();   // 資料上的別名站：同一個車站的另一個站碼
    $lines = [];
    $stations = [];
    foreach (appLineInfo() as $lu => $l) {
        if ($in($l['System']) && !empty($m['lineStations'][$lu])) {
            $lines[$lu] = $l;
            foreach ($m['lineStations'][$lu] as $u) {
                $stations[$u] = true;
            }
        }
    }
    $groups = transferLoadGroups();
    $updated = appDataUpdatedAt();
    if ($updated) {
        $updated = (new DateTime($updated))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i') . '（台灣時間）';
    }
    $scope = $systems ? '（只列 ' . implode('、', $systems) . '）' : '';

    $o = [];
    $o[] = '# 車站與路線代碼表' . $scope;
    $o[] = '';
    $o[] = '資料更新：' . ($updated ?: '未知') . '；' . count($stations) . ' 個車站、' . count($lines) . ' 條路線。'
         . '查詢 API 的 `from`、`to`、`via`、`station` 填 StationUID（每個站名前面的代碼，例如 `TRA-1000`），`line` 填 LineUID。'
         . '同名的站分屬不同系統時看「轉乘群組」；地標依常識換成表裡最近的車站，或用 `app_trip/trips` 直接給地標名稱（見查詢指引第九節）。站名由你讀本表判斷，不要用站名搜尋 API 解析。';
    $o[] = '';
    $o[] = '系統代碼（營運單位）：' . implode('、', array_map(function ($id) {
        $op = appSystemOperator($id);
        return $id . ' ' . $op['OperatorName'];
    }, array_values(array_unique(array_map(function ($l) { return $l['System']; }, $lines)))));
    $o[] = '';
    $o[] = '## 轉乘群組（同一地點、可步行轉乘的不同車站）';
    foreach ($groups['TransferGroups'] ?? [] as $g) {
        if ($g['Type'] !== 'multi') {
            continue;
        }
        $mem = [];
        foreach ($g['Stations'] as $x) {
            if (isset($stations[$x['StationUID']])) {
                $mem[] = $stName($x['StationUID']);
            }
        }
        if (count($mem) >= 2) {
            $o[] = '- ' . $nm($g['GroupName']) . '：' . implode('、', $mem);
        }
    }
    // 同名、不同地點：站名相同（台／臺視為同字、不計「車站」「站」）卻不在同一個轉乘群組的車站，例如臺鐵左營（舊城）與高鐵左營
    $place = [];
    foreach ($groups['TransferGroups'] ?? [] as $g) {
        if ($g['Type'] === 'multi') {
            foreach ($g['Stations'] as $x) {
                $place[$x['StationUID']] = $g['TransferGroupID'];
            }
        }
    }
    $byName = [];
    foreach (array_keys($stations) as $u) {
        if (is_string($alias[$u] ?? null)) {
            continue;
        }
        $k = str_replace('臺', '台', (string) ($m['names'][$u]['Zh_tw'] ?? ''));
        $k = preg_replace('/(?<=.)(車站|站)$/u', '', $k);
        $byName[$k][$place[$u] ?? $u][] = $u;
    }
    $same = [];
    foreach ($byName as $k => $places) {
        if (count($places) < 2) {
            continue;
        }
        $parts = [];
        foreach ($places as $pid => $us) {
            $t = implode('、', array_map($stName, $us));
            if (isset($place[$us[0]])) {
                $others = array_values(array_filter(array_map(function ($x) { return $x['StationUID']; }, $groups['TransferGroups'][array_search($pid, array_column($groups['TransferGroups'], 'TransferGroupID'))]['Stations'] ?? []),
                    function ($x) use ($us, $stations) { return !in_array($x, $us, true) && isset($stations[$x]); }));
                if ($others) {
                    $t .= '（與 ' . implode('、', array_map($stName, $others)) . ' 同一地點）';
                }
            }
            $parts[] = $t;
        }
        $same[] = '- ' . $k . '：' . implode(' ／ ', $parts);
    }
    if ($same) {
        $o[] = '';
        $o[] = '## 同名、不同地點的車站（彼此不能步行轉乘；依使用者要去的地方、要搭的系統或另一端的城市選）';
        array_push($o, ...$same);
    }
    $al = [];
    $groupName = [];
    foreach ($groups['TransferGroups'] ?? [] as $g) {
        $groupName[$g['TransferGroupID']] = $nm($g['GroupName']);
    }
    foreach (transferSettings('Search.Aliases') as $a) {
        $an = $a['Name'] . ($lang !== 'zh' && !empty($a['En']) ? ' ' . $a['En'] : '');   // En：英文說法（只列在代碼表，站名搜尋不比對）
        if (isset($a['TransferGroupID'])) {
            $al[] = '- ' . $an . ' → ' . ($groupName[$a['TransferGroupID']] ?? $a['TransferGroupID']) . '（轉乘群組）';
        } else {
            $us = array_values(array_filter((array) ($a['StationUIDs'] ?? []), function ($u) use ($stations) { return isset($stations[$u]); }));
            if ($us) {
                $al[] = '- ' . $an . ' → ' . implode('、', array_map($stName, $us));
            }
        }
    }
    foreach ($alias as $u => $of) {
        if (is_string($of) && isset($stations[$u])) {
            $al[] = '- ' . $stName($u) . ' 與 ' . $stName($of) . ' 是同一個車站（查詢一律用 ' . $of . '）';
        }
    }
    if ($al) {
        $o[] = '';
        $o[] = '## 別名';
        array_push($o, ...$al);
    }
    $o[] = '';
    $o[] = '## 路線站序（依路線的車站順序）';
    foreach ($lines as $lu => $l) {
        $op = appSystemOperator($l['System']);
        $o[] = '### ' . $lu . ' ' . $nm($l['LineName']) . '（' . $op['OperatorName'] . '）';
        $o[] = implode(' · ', array_map($stName, $m['lineStations'][$lu]));
    }
    return implode("\n", $o) . "\n";
}

/** 輸出 Markdown：附 ETag（內容雜湊），If-None-Match 相同回 304 */
function docsSendMarkdown($md)
{
    $etag = '"' . md5($md) . '"';
    header('Content-Type: text/markdown; charset=utf-8');
    header('Cache-Control: no-cache');
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    http_response_code(200);
    echo $md;
    exit;
}

/** 代碼表的參數：system（可多個）、lang（zh／en／both，預設 both） */
function docsCatalogParams()
{
    $lang = strtolower(trim((string) ($_GET['lang'] ?? 'both')));
    if (!in_array($lang, ['zh', 'en', 'both'], true)) {
        appFail(40020, ['param' => 'lang', 'detail' => '可用 zh、en、both']);
    }
    return [appParamSystems(), $lang];
}

/** GET /txapi/readme/stations：只有代碼表 */
function docsSendStationCatalog()
{
    list($systems, $lang) = docsCatalogParams();
    docsSendMarkdown(docsStationCatalog($systems, $lang));
}

/** GET /llms-full.txt：查詢指引＋代碼表 */
function docsSendAgentGuideFull()
{
    list($systems, $lang) = docsCatalogParams();
    docsSendMarkdown(docsAgentGuide() . "\n---\n\n" . docsStationCatalog($systems, $lang));
}

/** GET /txapi/readme/agent、GET /llms.txt */
function docsSendAgentGuide()
{
    docsSendMarkdown(docsAgentGuide());
}
