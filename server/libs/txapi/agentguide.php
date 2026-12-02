<?php
/**
 * 給 AI agent 的查詢指引（Markdown）：用自然語言幫使用者查臺灣軌道路線與班次時，怎麼把一句話變成 API 呼叫、怎麼讀結果。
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
    $range = queryLimitText($q['range'], '分鐘');
    $jDef = (int) APP_JOURNEYS_LIMIT_DEFAULT;
    $jMax = (int) APP_JOURNEYS_LIMIT_MAX;
    $depDef = (int) APP_DEPARTURES_COUNT_DEFAULT;
    $depMax = (int) APP_DEPARTURES_COUNT_MAX;
    $tomorrow = (new DateTime('tomorrow', new DateTimeZone('Asia/Taipei')))->format('Y-m-d');   // 範例用：台灣時間的明天

    return <<<MD
# TimeLink 查詢指引（給 AI agent）

> For AI agents: this site answers Taiwan rail trip questions (TRA, THSR, metro, light rail) — routes, transfers and timetables.
> All query APIs below are public JSON over HTTPS GET, no key needed. Resolve station names to `StationUID` with the station code list
> (`https://{$host}/llms-full.txt` = this guide + the list; list only: `{$b}/readme/stations`), then call the trip APIs.
> Read this whole page before your first query. Full reference: `{$b}/readme`.

這份是給「用自然語言幫使用者查臺灣軌道路線、班次」的 AI agent 看的操作指引：臺鐵、高鐵、各地捷運與輕軌的轉乘路線、
時刻與班次。所有查詢都是公開的 `GET`，回 JSON，**不需要金鑰或登入**。完整參數說明在 `{$b}/readme`，
每個 action 不帶 func 時（例如 `{$b}/app_trip`）回功能清單、參數與範例，不計入查詢次數。

**車站與路線代碼表**：`https://{$host}/llms-full.txt`＝本指引＋代碼表（建議整份放進 prompt）；只要代碼表用 `{$b}/readme/stations`
（`lang=zh`、`en`、`both`（預設）；`system=TRA,THSR` 只列部分系統以節省篇幅）。代碼表依目前的離線資料即時產生，
列出每條路線依站序的 StationUID 與站名、跨系統的轉乘群組、別名；回應有 `ETag`，可以快取，帶 `If-None-Match` 沒變時回 304。

## 一、標準流程

1. **把地名換成車站代碼**：從代碼表找 `StationUID`（例如 `TRA-1000`）；表裡沒有的地名（地標、地址）才用 `public_station/search`。
   查詢 API 只收代碼，直接給站名會回 40420「找不到車站」
2. **依使用者的意圖選 API 與參數**（第三節的對照表）；日期、時間換成台灣時間的 `date`、`start`、`end` 或 `search_time`
3. **讀結果、轉述**：先看每個方案的 `RouteText`、出發與到達時間、`Tags`，再依使用者需要補細節（第五節）
4. **說明資料限制**（第六節）：時刻表是定期時刻表、捷運時刻多為推算

有代碼表時，一個問題通常 1～2 次呼叫就夠：查詢 1 次（＋追問的列車停靠站）。代碼都是英數字，網址不必編碼。

## 二、站名解析

先查代碼表：

- 每條路線一行，依站序列出「StationUID 中文站名 英文站名」；StationUID 的前綴是系統（TRA 臺鐵、THSR 高鐵、TRTC 台北捷運…，見表頭的系統代碼）
- **同名的站分屬不同系統**（例如「台中」有臺鐵臺中 TRA-3300、高鐵台中 THSR-1040、台中捷運的高鐵臺中站 TMRT-G17），依使用者的說法挑：
  - 說「高鐵○○」：選 THSR 的站
  - 說「○○火車站」「搭火車」：優先 TRA
  - 說「捷運○○站」：選該地捷運系統
  - 判斷不出來、而且選哪個會影響結果時，反問使用者；不影響時（例如同一轉乘群組、步行可達）選最符合語意的一個並說明
- 「轉乘群組」列出同一地點可步行轉乘的不同車站（例如臺北的臺鐵、高鐵、捷運、機捷）：用其中任何一站查都可以，API 會自動加上步行轉乘；
  使用者明說要搭哪個系統時選那一站
- 「別名」列出俗稱（例如「北車」）與資料上的別名站
- 俗稱、英文、拼音、錯別字：先依常識對到表裡的正式站名
- **地標、景點、地址、機場俗稱**：本站只有車站，不做地址或地標定位。請依常識換成最近的車站（例如桃園機場→機場第一航廈、機場第二航廈），
  並告訴使用者你用了哪一站

沒有代碼表、或表裡真的找不到時，用站名搜尋：

```
GET {$b}/public_station/search?q=台中&limit=10
GET {$b}/public_station/search?q=台中&system=THSR          只找高鐵
```

- 回應 `data.stations[]`：`StationUID`、`System`（TRA 臺鐵、THSR 高鐵、TRTC 台北捷運、NTMC 新北捷運、TYMC 桃園機場捷運、KRTC 高雄捷運、
  TMRT 台中捷運、輕軌 NTDLRT／NTALRT／KLRT…，清單見 `{$b}/public_info/systems`）、`StationName`、`Lines`、`TransferGroups`（同一個轉乘群組＝可步行轉乘的車站）、`Position`
- 台／臺、簡繁、英文、拼音、站碼都能搜；網址參數要 URL 編碼
- 說「高鐵○○」時用 `system=THSR` 搜「○○」（直接搜「高鐵台中」會找到名稱含這幾個字的捷運站，不是高鐵站）
- 「台北車站」這類名稱可能只搜到捷運站：要搭臺鐵、高鐵時改搜「臺北」並挑 TRA、THSR
- 地標、景點搜不到（回 0 筆）：同上，換成最近的車站名再搜
- 單一車站的路線、前後站、可步行轉乘的車站與步行分鐘：`{$b}/public_station/detail?station=TRA-1000`

## 三、意圖與 API 對照

| 使用者這樣問 | 呼叫 |
| --- | --- |
| 「X 到 Y 怎麼去」「最快的走法」（給一個出發時刻） | `app_trip/journeys?from=X&to=Y&search_time=HH:MM&stops=0`：各種走法（高鐵、臺鐵對號、只搭區間車…）各列最快一班，回應最精簡 |
| 「幾點前要到 Y」 | `app_trip/journeys?from=X&to=Y&search_time=HH:MM&by=arr&stops=0`（HH:MM 是要到達的時刻） |
| 「X 點到 Y 點之間出發的班次」 | `app_trip/journeys?from=X&to=Y&start=HH:MM&end=HH:MM&stops=0`；時段最長 {$range} |
| 「X 點到 Y 點之間抵達」 | 同上再加 `by=arr` |
| 「首班車」「最早幾點能到」 | `app_trip/journeys?from=X&to=Y&first=1&stops=0` |
| 「末班車」「最晚幾點出發還到得了」 | `app_trip/journeys?from=X&to=Y&last=1&stops=0` |
| 「不要搭高鐵」「不搭對號車／只搭區間車」 | 加 `extra=2`（不搭高鐵）、`extra=1`（不搭臺鐵莒光、自強、普悠瑪、太魯閣）、`extra=3`（兩者都不搭） |
| 「不要轉車」「轉最少次」 | `max_transfers=0`，或 `sort=transfers` |
| 「要經過某站」 | `via=<StationUID>` |
| 「X 到 Y 有哪些直達車」（同一班車、不轉乘的時刻表） | `app_trip/direct?from=X&to=Y&start=HH:MM&end=HH:MM`（`class=local`／`express` 只看慢車或快車） |
| 「這班車停哪些站、幾點到」 | `app_train/stops?train=<Train 或 RunCode>&date=YYYY-MM-DD`（從查詢結果的 `Legs[]` 拿 `RunCode`，臺鐵、高鐵也可以直接用車次 `TRA-1132`、`THSR-1305`） |
| 「某站下一班車」「現在還有車嗎」 | `app_station/departures?station=X`（各方向的前 {$depDef} 班，`count` 最多 {$depMax}；`destination=Y` 只看往 Y 的車） |
| 「某站的時刻表」 | `app_station/timetable?station=X&start=HH:MM&end=HH:MM`（可加 `line`、`direction`、`destination`） |
| 「有哪些路線可以走」（不看時刻） | `app_trip/routes?from=X&to=Y` |

- `journeys` 回傳的方案數：`limit` 預設 {$jDef}、最多 {$jMax}
- **一定加 `stops=0`**，除非要列出途中每一站的時刻：預設會附途中各站時刻，回應可達上百 KB
- `full_search` 是研究工具，很慢且同一 IP 有次數限制，**不要用**

## 四、日期與時間

- 一律用**台灣時間**（UTC+8）。「今天」「明天」「下週一」請自己換算成 `date=YYYY-MM-DD`；都不給時用現在的營運日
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

- 時刻是**定期時刻表**，依星期幾查：不含當天的誤點、停駛、連假加開或調整的班次。重要行程請使用者出發前再確認業者公告
- 捷運、輕軌的時刻多半是依班距與站間行駛時間**推算**（`DataTier`＝`derived` 或 `mixed`）：說「約幾點」
- 轉乘步行分鐘是估計值
- 不提供票價、座位、地址或地標定位、公車

## 七、查詢次數與身分

- 同一 IP 每分鐘 {$perMin}、每小時 {$perHour}（站名搜尋與各查詢都算；不帶 func 的功能清單、本指引不算）。超過回 HTTP 429（42901、42902），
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

代碼表：台北101/世貿 TRTC-R03；桃園機場不是站名，換成機場捷運的機場第一航廈 TYMC-A12（第二航廈 TYMC-A13），回答時說明用了哪一站

```
GET {$b}/app_trip/journeys?from=TRTC-R03&to=TYMC-A12&stops=0
```

**「剛剛那班自強號會停哪些站？」**

```
GET {$b}/app_train/stops?train=TRA-109&date={$tomorrow}     （train 用上一個回應 Legs[] 的 RunCode）
```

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
         . '同名的站分屬不同系統時看「轉乘群組」；表裡找不到的地名（地標、地址）才用 `public_station/search`。';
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
    $al = [];
    $groupName = [];
    foreach ($groups['TransferGroups'] ?? [] as $g) {
        $groupName[$g['TransferGroupID']] = $nm($g['GroupName']);
    }
    foreach (transferSettings('Search.Aliases') as $a) {
        if (isset($a['TransferGroupID'])) {
            $al[] = '- ' . $a['Name'] . ' → ' . ($groupName[$a['TransferGroupID']] ?? $a['TransferGroupID']) . '（轉乘群組）';
        } else {
            $us = array_values(array_filter((array) ($a['StationUIDs'] ?? []), function ($u) use ($stations) { return isset($stations[$u]); }));
            if ($us) {
                $al[] = '- ' . $a['Name'] . ' → ' . implode('、', array_map($stName, $us));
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
