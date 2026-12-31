<?php
/**
 * AI 助理（前端聊天圓球）的後端。兩種連法，由設定 AI_CHAT_DIRECT 決定：
 *
 *   直接連（true，預設）：前端自己呼叫聊天機器人服務。public_info/init 給網址，每次送出前由 app_ai/token 換一張
 *     短效 token，public_info/ai_prompt 給提示文件，組情境、呼叫、整理回應都在前端（client/src/ai/direct.js、context.js）
 *   轉發（false）：前端呼叫 app_ai，由這裡組提示、加金鑰。直接連的時候 app_ai/chat 停用，程式留著，改設定就能切回來
 *
 *   app_ai/hello  連線檢查：設定齊全、聊天機器人服務連得上而且金鑰有效 → {"Ready": true}。不呼叫 LLM，結果暫存
 *   app_ai/chat   送出一句話（POST JSON），以 SSE 回應：accepted → （等待期間的註解行）→ reply 或 error → done
 *
 * LLM 由 changbot 的 JSON 轉換 API（convert_to_json）提供；網址與 bot secret 只放在 custom/libs/config.json
 * （AI_CHAT_API_URL、AI_CHAT_SECRET）。public_info/init 只在設定齊全時帶 Ai，前端沒拿到就不顯示圓球。
 * 兩種連法金鑰都不離開主機；直接連時瀏覽器拿到的 token 只能對話，幾十秒就失效。
 *
 * 送給 LLM 的角色、網站說明、指令表、輸出格式在 prompt/ 底下，兩種連法用同一份。
 * aiContextText、aiLangText、aiLangOf、aiScriptOf、aiText、aiReply 在 client/src/ai/context.js 有同樣的一份，改一邊要改另一邊。
 * 回來的是「操作指令」（steps），由前端解析、查站碼、換頁、填表單（client/src/ai/）。
 *
 * prompt/role.md      角色、回話規則
 * prompt/about.md     網站「說明」頁的內容（由 client/language/zh-TW.json 產生，見 agent/skills/ai-assistant）
 * prompt/site.md      各頁面與按鈕在哪裡、公車客運的操作
 * prompt/commands.md  操作指令表
 * prompt/schema.json  輸出格式範例
 */

const AI_PROMPT_DIR = __DIR__ . '/prompt';
const AI_HELLO_FILE = TDX_CACHE_DIR . '/ai_hello.json';
const AI_HELLO_FAIL_SECONDS = 30;       // 連線檢查失敗的結果最多保留幾秒
const AI_HELLO_TIMEOUT = 8;             // 連線檢查、換對話 token 最多等幾秒
const AI_TOKEN_SECONDS = 30;            // 對話 token 的有效秒數（服務收 30～180）：只在請求開始時檢查，換到就馬上用，取最短
const AI_PING_SECONDS = 1;              // 等 LLM 時每隔幾秒送一個註解行，讓中間的主機不會因為沒有資料而切斷；用戶按停止（斷線）也要送了才會發現，間隔越短停得越快
const AI_DECOY_TOKEN_BYTES = 102;       // 假 token 的位元組數，和服務的真 token 一樣長（cs1. 加 136 個字）；服務改格式時要跟著改
const AI_DECOY_MS = [5, 30];           // 回假 token 前等幾毫秒：要和正式站真的去換一張差不多久，不然從快慢就看得出來（服務離正式站很近，幾乎不花時間；搬家後要重量）
const AI_BUSY_SECONDS = 60;             // 服務說太頻繁（每分鐘上限）卻沒說要等幾秒時，請用戶等幾秒
const AI_ERRCODE_LLM = 5008;             // 聊天機器人服務：LLM 供應商呼叫失敗
const AI_RETRY_SECONDS = 3;             // 上面這種失敗停幾秒再試一次
const AI_BODY_MAX = 32768;              // 請求內容的上限（位元組）
const AI_HISTORY_TEXT_MAX = 400;        // 前面每則訊息最多帶幾個字
/** 目前畫面狀態只收這些欄位（值一律當文字，最多 AI_STATE_TEXT_MAX 個字） */
const AI_STATE_KEYS = ['page', 'rail_from', 'rail_to', 'rail_via', 'rail_date', 'rail_time', 'rail_end', 'rail_by', 'rail_mode',
                       'rail_no_express', 'rail_no_hsr', 'rail_no_coach', 'rail_coach', 'bus_query', 'bus_from', 'bus_to', 'bus_route', 'position'];
const AI_STATE_TEXT_MAX = 60;
/** 回話語言的參考值：state 的欄位 → 給 LLM 的說明（判斷順序寫在 prompt/role.md「用哪種語言回話」） */
const AI_LANG_KEYS = ['lang' => '介面語言（用戶在網站上選的，次要參考）', 'browser_lang' => '瀏覽器語言（用戶作業系統的，只當輔助）'];
/**
 * 常用的簡體字與對應的繁體字（一個字對一個字，兩串的順序相同）：分辨用戶打的是哪一種，
 * 並把 LLM 在繁體回話裡夾的簡體字換回來。一個簡體對好幾個繁體、或繁體也會用的字（台、里、后、面、只、干、复）不列
 */
const AI_HANS_CHARS = '这从发车点东么样时间国铁钟请问给应该们个为会对说话边过还进远运达转号线动态预计价钱费买卖换语设开关门网页询楼机场飞龙湾岛岗桥头内与业务两见现实际长马鸟鱼电处报书让认识谢听读写热闹较轻轨厅历张红绿蓝黄银标显无经区环岁单双义云医华兴团园圆图县旧总数则规码类级纪组细终结统继续节订记许试诉详误调课谁质购贵资赶载输迟适选递邮错随难题顺须频顾饭馆验惯愿虑戏护担择拥学宁宝寻导将层币帮广庆库归当录忆怀悬惊户执扩扫抢损摇敌断叠术权条来杂极构检欢气汇没济测浏满滨潜灯灵烦爱状独猫狮营获虽补观览觉誉轮软连离稳积称宫顶庙农丰阳复厂万荣凤树乐脚仑寿势圣岭镇军兰联卫冈丽体罗诚强艺围乡沟贤芦贸龟莲师监邻乌渔亚盐横汉峡风厦训员剑吴约专养块别综职协坜胜陆栅货莺爷锦温税临玛维窑办儿辅侨枫恒屿杨凯仓队产雾伦变劳琼传砖妈宪盘驻铭苏刘禄槟议陈静药视凉绕矿弹劲亲瑶纺尔创诊侧莱浓叶窝启财织郑践禅鸿齐练贡宾沪驾缆简麦鹏梦径妇驶闲众饶濑礼栖悦鸣垦弥疗笃纳坛吕备狱扬栈钢樱净鸡赖渊锡啬赛聪澜贞琏铜纸纬弯亿乔钮饰汤鹭剧萧欧暂壮锋驿纱挥卧辉鲁笼鲲镜涌峦声帅柜稣龄阁鲤战绣领储坝桧叙鹤冻猪钻晋刚阄腾销讯参炼湿种兽轩鳌贺灿润鸭';
const AI_HANT_CHARS = '這從發車點東麼樣時間國鐵鐘請問給應該們個為會對說話邊過還進遠運達轉號線動態預計價錢費買賣換語設開關門網頁詢樓機場飛龍灣島崗橋頭內與業務兩見現實際長馬鳥魚電處報書讓認識謝聽讀寫熱鬧較輕軌廳歷張紅綠藍黃銀標顯無經區環歲單雙義雲醫華興團園圓圖縣舊總數則規碼類級紀組細終結統繼續節訂記許試訴詳誤調課誰質購貴資趕載輸遲適選遞郵錯隨難題順須頻顧飯館驗慣願慮戲護擔擇擁學寧寶尋導將層幣幫廣慶庫歸當錄憶懷懸驚戶執擴掃搶損搖敵斷疊術權條來雜極構檢歡氣匯沒濟測瀏滿濱潛燈靈煩愛狀獨貓獅營獲雖補觀覽覺譽輪軟連離穩積稱宮頂廟農豐陽復廠萬榮鳳樹樂腳崙壽勢聖嶺鎮軍蘭聯衛岡麗體羅誠強藝圍鄉溝賢蘆貿龜蓮師監鄰烏漁亞鹽橫漢峽風廈訓員劍吳約專養塊別綜職協壢勝陸柵貨鶯爺錦溫稅臨瑪維窯辦兒輔僑楓恆嶼楊凱倉隊產霧倫變勞瓊傳磚媽憲盤駐銘蘇劉祿檳議陳靜藥視涼繞礦彈勁親瑤紡爾創診側萊濃葉窩啟財織鄭踐禪鴻齊練貢賓滬駕纜簡麥鵬夢徑婦駛閒眾饒瀨禮棲悅鳴墾彌療篤納壇呂備獄揚棧鋼櫻淨雞賴淵錫嗇賽聰瀾貞璉銅紙緯彎億喬鈕飾湯鷺劇蕭歐暫壯鋒驛紗揮臥輝魯籠鯤鏡湧巒聲帥櫃穌齡閣鯉戰繡領儲壩檜敘鶴凍豬鑽晉剛鬮騰銷訊參煉濕種獸軒鰲賀燦潤鴨';
/** 日文的回話：這些字日文也這樣寫，不換；另外幾個字日文的寫法和繁體字不同 */
const AI_JA_SAME = '从点国个会号价网楼机湾内与听写黄无区双云医旧数随愿担学宝将广当断条来没潜灯状独猫誉称厂万脚寿体芦横峡厦温税儿恒禄静凉瑶莱叶践禅麦梦径礼栖悦弥渊弯欧壮涌声桧叙猪晋参湿';
const AI_JA_HANS = '说历绿岁录户乡实读转应关继续变对单经检验选图围团览观钱边营总传铁发样乐荣归权杂战软轻显满滨县两处药樱驿气';
const AI_JA_KANJI = '説歴緑歳録戸郷実読転応関継続変対単経検験選図囲団覧観銭辺営総伝鉄発様楽栄帰権雑戦軟軽顕満浜県両処薬桜駅気';
const AI_STATE_RESULTS_MAX = 8;         // 目前查詢結果最多帶幾列
const AI_STATE_RESULT_TEXT_MAX = 160;
const AI_STEPS_MAX = 4;                 // 一次回答最多幾個操作指令

/** 系統代碼 → 指令裡用的系統名稱（車站名稱表依這個順序列出） */
const AI_SYSTEM_NAMES = ['TRA' => '台鐵', 'THSR' => '高鐵', 'TRTC' => '台北捷運', 'NTMC' => '新北捷運', 'NTDLRT' => '淡海輕軌', 'NTALRT' => '安坑輕軌',
                         'TYMC' => '桃園捷運', 'TMRT' => '台中捷運', 'KRTC' => '高雄捷運', 'KLRT' => '高雄輕軌'];

/** AI 助理有沒有設定好（網址與金鑰都有填，而且沒有關閉） */
function aiConfigured()
{
    return AI_CHAT_ENABLED && trim((string) AI_CHAT_API_URL) !== '' && trim((string) AI_CHAT_SECRET) !== '';
}

/** 前端是不是自己連聊天機器人服務（AI_CHAT_DIRECT） */
function aiDirect()
{
    return (bool) AI_CHAT_DIRECT;
}

/**
 * public_info/init 的 Ai：前端初始化連線用的資訊；沒有設定好，或直接連但不是本站的網頁時回 null（前端不顯示圓球）。
 * 直接連時多一個 Direct：Url（聊天機器人服務）、Token（換對話 token 的路徑）、Prompt（提示文件的路徑）
 */
function aiInitInfo()
{
    if (!aiConfigured()) {
        return null;
    }
    if (!aiDirect()) {
        return aiInitBase();
    }
    // 和 app_ai 同一個條件：只給本站的網頁
    return !aiOriginOk() ? null : aiInitBase() + ['Direct' => [
        'Url' => rtrim(trim((string) AI_CHAT_API_URL), '?'), 'Token' => txapiUrl('app_ai', 'token'), 'Prompt' => txapiUrl('public_info', 'ai_prompt')]];
}

/** 兩種連法都有的部分 */
function aiInitBase()
{
    return ['Hello' => txapiUrl('app_ai', 'hello'), 'Chat' => txapiUrl('app_ai', 'chat'),
            'MessageMax' => max(1, (int) AI_CHAT_MESSAGE_MAX), 'HistoryMax' => max(0, (int) AI_CHAT_HISTORY_MAX),
            'TimeoutSeconds' => max(1, (int) AI_CHAT_TIMEOUT), 'NearestMax' => max(1, (int) APP_NEAREST_MAX_METERS)];
}

function actionAppAi()
{
    appDispatch('app_ai', [
        'hello' => ['appAiHello', 'AI 助理的連線檢查：Ready＝可以對話（不呼叫 LLM，結果暫存）', [], txapiUrl('app_ai', 'hello')],
        'chat'  => ['appAiChat', 'AI 助理對話（POST JSON，SSE 回應）：回一段話與給前端執行的操作指令 steps。只提供本站的網頁使用',
                    ['message' => '用戶的一句話（必填）', 'state' => '目前畫面狀態（選填）', 'history' => '前幾則對話 [{role, text}]（選填）'],
                    txapiUrl('app_ai', 'chat')],
        'token' => ['appAiToken', '前端直接連時，每次送出前換一張短效的對話 token（POST）。只提供本站的網頁使用', [], txapiUrl('app_ai', 'token')],
    ]);
}

/** 只讓本站的網頁使用：同一個主機，或在 ALLOWED_ORIGINS（和使用本站 TDX 金鑰同一份名單）；後臺身分不限 */
function aiOriginOk()
{
    if (appIdentity()['tier'] === 'admin') {
        return true;
    }
    $o = getRequestOrigin();
    if ($o === null) {
        return false;
    }
    $self = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    return ($o['host'] !== '' && $o['host'] === $self) || isAllowedHost($o['host']);
}

/** 可以換到真的 token：上面的條件，而且要說得出來源。ALLOWED_ORIGINS 有開放空白與 null 的站，這兩種在這裡也不算 */
function aiTokenOriginOk()
{
    return aiOriginOk() && (appIdentity()['tier'] === 'admin' || !in_array(getRequestOrigin()['host'], ['', 'null'], true));
}

/** 看起來和真的一樣、但服務不認得的 token */
function aiDecoyToken()
{
    return 'cs1.' . rtrim(strtr(base64_encode(random_bytes(AI_DECOY_TOKEN_BYTES)), '+/', '-_'), '=');
}

/** 進入點共用的檢查 */
function aiGate()
{
    if (!aiConfigured()) {
        appFail(50322);
    }
    if (!aiOriginOk()) {
        appFail(40304);
    }
}

/** 建立呼叫聊天機器人服務的 curl（POST JSON） */
function aiCurl(array $payload, $timeout, $action = 'convert_to_json')
{
    $ch = curl_init(rtrim(trim((string) AI_CHAT_API_URL), '?') . '?action=' . $action);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . trim((string) AI_CHAT_SECRET)],
        CURLOPT_CONNECTTIMEOUT => min(HTTP_CONNECT_TIMEOUT, $timeout),
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    return $ch;
}

// ================================================================
// hello

/** GET app_ai/hello */
function appAiHello()
{
    aiGate();
    appSend(['Ready' => aiReady()]);
}

/**
 * 聊天機器人服務連得上而且金鑰有效。送一個缺必填欄位的請求：服務先驗金鑰（無效回 403）、再檢查參數（回 errcode 5010），
 * 不會用到 LLM。結果存檔，AI_CHAT_HELLO_SECONDS 內不再確認；換了網址或金鑰時舊結果不算
 */
function aiReady()
{
    $key = substr(hash('sha256', AI_CHAT_API_URL . '|' . AI_CHAT_SECRET), 0, 16);
    $c = json_decode((string) @file_get_contents(AI_HELLO_FILE), true);
    $keep = max(0, (int) AI_CHAT_HELLO_SECONDS);
    if (is_array($c) && ($c['key'] ?? '') === $key
        && time() - (int) ($c['at'] ?? 0) < (!empty($c['ok']) ? $keep : min($keep, AI_HELLO_FAIL_SECONDS))) {
        return !empty($c['ok']);
    }
    $ch = aiCurl(['prompt_chat' => '', 'prompt_json' => ''], AI_HELLO_TIMEOUT);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $body === false ? curl_error($ch) : '';
    curl_close($ch);
    $j = json_decode((string) $body, true);
    $ok = $status === 200 && is_array($j) && (int) ($j['errcode'] ?? 0) === 5010;
    if (!$ok) {
        error_log('[tdx-proxy] ai hello: HTTP ' . $status . ' ' . $err . ' errcode=' . ($j['errcode'] ?? $j['error_code'] ?? '-'));
    }
    if (is_dir(TDX_CACHE_DIR) || @mkdir(TDX_CACHE_DIR, 0755, true)) {
        @file_put_contents(AI_HELLO_FILE, json_encode(['key' => $key, 'at' => time(), 'ok' => $ok]), LOCK_EX);
    }
    return $ok;
}

// ================================================================
// token

/**
 * POST app_ai/token：用金鑰向聊天機器人服務換一張短效 token 給前端（{"Token", "ExpiresIn"}），前端拿它直接送出一次對話。
 * token 只能對話，不含金鑰；服務的原始回應不轉出。
 * 來源不符的不回錯誤，給一張假的：盜用的人看不出被擋。真的才會呼叫服務，假的不佔換發的次數
 */
function appAiToken()
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        appFail(40501);
    }
    if (!aiConfigured() || !aiDirect()) {
        appFail(50322);   // 沒有設定，或由本站轉發時不需要
    }
    if (!aiTokenOriginOk()) {
        usleep(random_int(...AI_DECOY_MS) * 1000);
        appSend(['Token' => aiDecoyToken(), 'ExpiresIn' => AI_TOKEN_SECONDS]);
    }
    $ch = aiCurl(['ttl' => AI_TOKEN_SECONDS], AI_HELLO_TIMEOUT, 'issue_chat_token');
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $body === false ? curl_error($ch) : '';
    curl_close($ch);
    $j = json_decode((string) $body, true);
    if ($status === 429) {   // 服務的每分鐘上限到了：不是故障，請用戶等一下
        $retry = is_array($j) ? (int) ($j['retry_after'] ?? 0) : 0;
        $retry = $retry > 0 ? $retry : AI_BUSY_SECONDS;
        header('Retry-After: ' . $retry);
        appFail(42906, ['retry' => $retry], ['retryAfter' => $retry]);
    }
    $token = is_array($j) && !empty($j['success']) && is_string($j['token'] ?? null) ? $j['token'] : '';
    if ($status !== 200 || $token === '') {
        error_log('[tdx-proxy] ai token: HTTP ' . $status . ' ' . $err . ' errcode=' . (is_array($j) ? ($j['errcode'] ?? $j['error_code'] ?? '-') : 'not json')
            . ' ' . mb_substr(is_array($j) && is_string($j['errmsg'] ?? null) ? $j['errmsg'] : '', 0, 200));
        appFail(50220);
    }
    appSend(['Token' => $token, 'ExpiresIn' => (int) ($j['expires_in'] ?? 0)]);
}

// ================================================================
// chat

/** 文字清理：去掉控制字元與角括號（提示用 XML 標籤分段，不讓輸入內容假裝成標籤），截到 $max 個字 */
function aiText($v, $max)
{
    if (!is_scalar($v)) {
        return '';
    }
    $s = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
    $s = mb_check_encoding($s, 'UTF-8') ? $s : '';
    $s = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $s);
    $s = str_replace(['<', '>'], ['＜', '＞'], $s);
    return trim(mb_substr($s, 0, $max));
}

/** POST app_ai/chat */
function appAiChat()
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        appFail(40501);
    }
    aiGate();
    if (aiDirect()) {
        appFail(50322);   // 前端自己連聊天機器人服務，這裡停用（AI_CHAT_DIRECT 改成 false 就切回來）
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, AI_BODY_MAX + 1);
    $in = strlen($raw) > AI_BODY_MAX ? null : json_decode($raw, true);
    if (!is_array($in)) {
        appFail(40020, ['param' => 'body', 'detail' => '要是 JSON 物件，最大 ' . (AI_BODY_MAX / 1024) . ' KB']);
    }
    $message = aiText($in['message'] ?? '', 100000);
    if ($message === '') {
        appFail(40021, ['param' => 'message', 'detail' => '用戶的一句話']);
    }
    if (mb_strlen($message) > (int) AI_CHAT_MESSAGE_MAX) {
        appFail(40020, ['param' => 'message', 'detail' => '最多 ' . (int) AI_CHAT_MESSAGE_MAX . ' 個字']);
    }
    // 一天的先查：已經用完一天份時不再佔短時間窗的次數
    queryLimitMark('REQUEST_APP_AI__CHAT_DAY_LIMIT_IP');
    queryLimitMark('REQUEST_APP_AI__CHAT_LIMIT_IP');

    $state = is_array($in['state'] ?? null) ? $in['state'] : [];
    $history = is_array($in['history'] ?? null) ? $in['history'] : [];
    $payload = aiPayload($message, $state, $history);
    $timeout = max(5, (int) AI_CHAT_TIMEOUT);
    @set_time_limit($timeout + 30);
    ignore_user_abort(false);

    aiSseStart();
    aiSseSend('accepted', ['ok' => true]);
    $begin = microtime(true);
    list($status, $body, $err) = aiCallWithPing($payload, $timeout);
    $j = json_decode((string) $body, true);
    // LLM 供應商瞬間限流或故障（errcode 5008，很快就回失敗）：停一下再試一次，用戶不必自己重送
    if ($status === 200 && (int) ($j['errcode'] ?? 0) === AI_ERRCODE_LLM && microtime(true) - $begin < $timeout / 3) {
        sleep(AI_RETRY_SECONDS);
        list($status, $body, $err) = aiCallWithPing($payload, max(5, (int) ($timeout - (microtime(true) - $begin))));   // 前後加起來不超過 AI_CHAT_TIMEOUT
        $j = json_decode((string) $body, true);
    }
    if ($status !== 200 || !is_array($j) || empty($j['success'])) {
        error_log('[tdx-proxy] ai chat: HTTP ' . $status . ' ' . $err . ' errcode=' . (is_array($j) ? ($j['errcode'] ?? $j['error_code'] ?? '-') : 'not json')
            . ' ' . mb_substr(is_array($j) && is_string($j['errmsg'] ?? null) ? $j['errmsg'] : '', 0, 200));
        $retry = is_array($j) ? (int) ($j['retry_after'] ?? 0) : 0;
        aiSseSend('error', ['ok' => false, 'errorCode' => 50220, 'errorName' => APP_ERRORS[50220]['name'], 'errorMsg' => APP_ERRORS[50220]['msg']]
            + ($retry > 0 ? ['retryAfter' => $retry] : []));
    } else {
        aiSseSend('reply', aiReply($j, aiLangOf($message, $state, $history)[0]));
    }
    aiSseSend('done', ['ok' => true]);
    exit;
}

/**
 * 聊天機器人服務的回應 → 給前端的內容：只挑要用的欄位（raw_body 有完整提示、model_url 有內部網址，都不送出）。
 * 欄位名稱沿用 convert_to_json，前端的 CHANG_JSON SDK 可以直接讀
 */
function aiReply(array $j, $lang = '')
{
    $data = is_array($j['data'] ?? null) ? $j['data'] : [];
    $steps = is_array($data['steps'] ?? null) ? array_values(array_filter($data['steps'], 'is_array')) : [];
    $text = is_string($j['reply_chat'] ?? null) ? trim($j['reply_chat']) : '';
    $table = array_combine(mb_str_split(AI_HANS_CHARS), mb_str_split(AI_HANT_CHARS));
    if ($lang === '日文') {
        $text = strtr($text, array_combine(mb_str_split(AI_JA_HANS), mb_str_split(AI_JA_KANJI)) + array_diff_key($table, array_flip(mb_str_split(AI_JA_SAME))));
    }
    // 票價都是新台幣：LLM 用日文、韓文回答時會寫成 487円、487원；站碼後面接站名的「R14円山」不是票價
    if ($lang === '日文' || $lang === '韓文') {
        $text = preg_replace('/(?<![A-Za-z0-9])(?:NT\$\s*)?(\d[\d,]*)\s*(?:円(?!山)|원)/u', 'NT\$$1', $text);
    }
    if ($lang === '繁體中文') {
        $text = strtr($text, $table);
        $text = preg_replace('/([哪這那])里(?!程)/u', '$1裡', $text);
    }
    return ['success' => true, 'errcode' => 0, 'errmsg' => '',
            'reply_chat' => $text,
            'is_need_next_chat' => !empty($j['is_need_next_chat']),
            'data' => ['steps' => array_slice($steps, 0, AI_STEPS_MAX)]];
}

function aiSseStart()
{
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    appHeaders(false);
    http_response_code(200);
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-store, no-transform');
    header('X-Accel-Buffering: no');   // nginx：不要累積整份才送
}

function aiSseSend($event, array $data)
{
    echo 'event: ' . $event . "\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
    flush();
}

/** 呼叫聊天機器人服務，等待期間每 AI_PING_SECONDS 秒送一個註解行；用戶離開（連線中斷）就停止。回傳 [HTTP 狀態碼, 內容, 錯誤] */
function aiCallWithPing(array $payload, $timeout)
{
    $ch = aiCurl($payload, $timeout);
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);
    $last = microtime(true);
    $errno = CURLE_OK;
    do {
        $st = curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $errno = $info['result'];
        }
        if ($running && curl_multi_select($mh, 0.5) === -1) {
            usleep(100000);
        }
        if ($running && microtime(true) - $last >= AI_PING_SECONDS) {
            $last = microtime(true);
            echo ": ping\n\n";
            flush();
        }
    } while ($running && $st === CURLM_OK);
    $out = [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($ch), $errno === CURLE_OK ? '' : curl_strerror($errno)];
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
    curl_multi_close($mh);
    return $out;
}

// ================================================================
// 提示

/** 給 LLM 的固定內容（和用戶、時間無關）：[角色, 文件（指令表、網站說明、說明頁、車站名稱表）, 輸出格式] */
function aiPromptDocs()
{
    $file = function ($name) {
        return trim((string) file_get_contents(AI_PROMPT_DIR . '/' . $name));
    };
    return [$file('role.md'), implode("\n\n", array_filter([$file('commands.md'), $file('site.md'), $file('about.md'), aiStationsText()])), $file('schema.json')];
}

/** GET public_info/ai_prompt：前端直接連聊天機器人服務時用的提示文件（內容就是版控裡的 prompt/ 與車站名稱，不含金鑰） */
function appPublicInfoAiPrompt()
{
    if (!aiConfigured()) {
        appFail(50322);
    }
    list($role, $doc, $schema) = aiPromptDocs();
    appSend(['Role' => $role, 'Document' => $doc, 'Schema' => $schema]);
}

/** convert_to_json 的參數：角色、文件、指令表、輸出格式由本站決定，用戶的內容只放在 prompt_chat 與情境區塊 */
function aiPayload($message, array $state, array $history)
{
    list($role, $doc, $schema) = aiPromptDocs();
    return [
        'prompt_chat'      => $message,
        'prompt_json'      => $schema,
        'role'             => $role,
        'document'         => $doc,
        'prompt_next_chat' => aiContextText($message, $state, $history),
        // 不用 bot 自己的資料與記憶（不同用戶的對話不能互相看到），也不讓它改自己的檔案；只跑一次 LLM
        'bypass_bot_data'  => true,
        'disable_memory'   => true,
        'readonly'         => true,
    ];
}

/** 目前時間、日期對照表、畫面狀態、前幾則對話 */
function aiContextText($message, array $state, array $history)
{
    $now = new DateTime('now', new DateTimeZone('Asia/Taipei'));
    $w = ['日', '一', '二', '三', '四', '五', '六'];
    $out = ['現在：' . $now->format('Y-m-d') . '（星期' . $w[(int) $now->format('w')] . '）' . $now->format('H:i') . '（台灣時間）'];
    $days = [];
    for ($i = 0; $i < 14; $i++) {
        $d = (clone $now)->modify('+' . $i . ' day');
        $days[] = ($i === 0 ? '今天 ' : ($i === 1 ? '明天 ' : ($i === 2 ? '後天 ' : ''))) . $d->format('Y-m-d') . '（' . $w[(int) $d->format('w')] . ' ' . $d->format('D') . '）'; // 也寫英文的星期，用外文問時才不會對錯天
    }
    $out[] = '日期對照（說「週X」「星期X」時選表裡最近的那一天；「下週X」選下一個星期一開始那週的）：' . implode('、', $days);
    $open = array_filter(array_keys(TRANSPORTS), function ($t) {
        return transportOpen($t) && ($t === 'rail' || transportUsable($t)[0]);
    });
    if (!in_array('bus', $open, true)) {
        $out[] = '注意：公車客運目前沒有開放，bus_ 開頭的指令都不能用，要如實告訴用戶。';
    }
    $lines = [];
    foreach (AI_STATE_KEYS as $k) {
        $v = aiText($state[$k] ?? '', AI_STATE_TEXT_MAX);
        if ($v !== '') {
            $lines[] = $k . '＝' . $v;
        }
    }
    if ($lines) {
        $out[] = '目前畫面：' . implode('；', $lines);
    }
    $rows = array_slice(array_values(array_filter(is_array($state['results'] ?? null) ? $state['results'] : [], 'is_string')), 0, AI_STATE_RESULTS_MAX);
    if ($rows) {
        $out[] = "目前畫面上的查詢結果（問哪一班最快、最便宜時依這裡回答）：\n" . implode("\n", array_map(function ($r) {
            return '- ' . aiText($r, AI_STATE_RESULT_TEXT_MAX);
        }, $rows));
    }
    $rows = array_slice(array_values(array_filter(is_array($state['plans'] ?? null) ? $state['plans'] : [], 'is_string')), 0, AI_STATE_RESULTS_MAX);
    if ($rows) {
        $out[] = "聊天室裡剛列給用戶的方案卡片（問這些方案時依這裡回答）：\n" . implode("\n", array_map(function ($r) {
            return '- ' . aiText($r, AI_STATE_RESULT_TEXT_MAX);
        }, $rows));
    }
    $talk = [];
    foreach (array_slice($history, -max(0, (int) AI_CHAT_HISTORY_MAX) ?: count($history)) as $h) {
        $text = is_array($h) ? aiText($h['text'] ?? '', AI_HISTORY_TEXT_MAX) : '';
        if ($text !== '') {
            $talk[] = (($h['role'] ?? '') === 'user' ? '用戶：' : '助理：') . $text;
        }
    }
    if ($talk) {
        $out[] = "前面的對話：\n" . implode("\n", $talk);
    }
    if (!empty($state['auto'])) {
        $out[] = '用戶這句話是他按了「取得所在位置」後由網頁代送的，不是他打的字。';
    }
    $out[] = aiLangText($message, $state, $history);
    return implode("\n", $out);
}

/**
 * 回話語言的判斷結果，放在情境的最後：以用戶這句話的文字為主，看不出來才看前面的話、介面語言、瀏覽器語言。
 * 文字種類由這裡先看好（LLM 自己判斷時繁簡、中英夾雜常常答錯語言）；拉丁字母有好幾種語言，留給 LLM 分辨
 */
function aiLangText($message, array $state, array $history)
{
    $refs = [];
    foreach (AI_LANG_KEYS as $k => $label) {
        $v = aiText($state[$k] ?? '', AI_STATE_TEXT_MAX);
        if ($v !== '') {
            $refs[$k] = $label . '＝' . $v;
        }
    }
    list($lang, $why) = aiLangOf($message, $state, $history);
    return '回話語言（' . $why . '）：' . $lang . '。除非用戶在這句話裡指定別種語言，整段 reply_chat 都用這種語言（就算用戶這句話只有代號、站名，或情境與文件是中文，也一樣），不要夾雜其他語言或另一種中文字體。'
        . ($refs ? '參考值：' . implode('；', $refs) . '。' : '');
}

/** [語言, 依據]：先看這句話，看不出來再從最近的往前看用戶說過的話；都看不出來時依介面語言、再依瀏覽器語言 */
function aiLangOf($message, array $state, array $history)
{
    $ui = (string) (is_string($state['lang'] ?? null) ? $state['lang'] : '');
    // 網頁代用戶送出的句子（按了「取得所在位置」）用的是介面語言，不能當成用戶打的字
    $lang = empty($state['auto']) ? aiScriptOf($message, $ui) : '';
    if ($lang !== '') {
        return [$lang, '用戶這句話的文字'];
    }
    foreach (array_reverse($history) as $h) {
        if (is_array($h) && ($h['role'] ?? '') === 'user' && ($lang = aiScriptOf(aiText($h['text'] ?? '', AI_HISTORY_TEXT_MAX), $ui)) !== '') {
            // 拉丁字母的語言由 LLM 分辨，要讓它看那一句，不是看這一句（可能是網頁代送的）
            $said = aiText($h['text'] ?? '', AI_STATE_TEXT_MAX);
            return [strpos($lang, '拉丁') === false ? $lang : '和用戶前面說的「' . $said . '」同一種語言（不是中文）', '這句話看不出語言，或是網頁代用戶送出的，看用戶前面說的話'];
        }
    }
    return [aiLangName($state['lang'] ?? '') ?: aiLangName($state['browser_lang'] ?? '') ?: '繁體中文', '用戶的話看不出語言，依介面或瀏覽器語言'];
}

/** 語言代碼（zh-TW、en-US、ja…，瀏覽器的清單取第一個）→ 語言名稱；不認得回空字串 */
function aiLangName($code)
{
    $code = strtolower(trim(explode(',', is_string($code) ? $code : '')[0]));
    if (strpos($code, 'zh') === 0) {
        return preg_match('/cn|sg|hans/', $code) ? '簡體中文' : '繁體中文';
    }
    $names = ['en' => '英文', 'ja' => '日文', 'ko' => '韓文', 'th' => '泰文', 'vi' => '越南文', 'id' => '印尼文', 'es' => '西班牙文'];
    return $names[substr($code, 0, 2)] ?? '';
}

/**
 * 中文句子的語法用字（站名、地名裡很少出現）：英文詞比漢字多，但有這些字時，句子主體還是中文（「明天 morning 從 Taoyuan 去 Hsinchu，要最快的」）；
 * 沒有時漢字只是夾在外文裡的站名（「How to get to 台中」）。和 client/src/ai/context.js 的 CHINESE_BODY 相同
 */
const AI_CHINESE_BODY = '/從|从|到|去|要|想|怎麼|怎么|嗎|吗|呢|的|我|你|幫|帮|請|请|搭|坐|哪|最|幾點|几点|明天|今天|後天|后天|早上|晚上|上午|下午|中午|可以|什麼|什么|現在|现在|出發|出发/u';

/** 一句話主要用哪種語言的文字寫；只有數字、站碼、OK 這類看不出來時回空字串 */
function aiScriptOf($text, $uiLang)
{
    if (preg_match('/[\x{3041}-\x{30fa}]/u', $text)) {
        return '日文';
    }
    if (preg_match('/[\x{ac00}-\x{d7a3}]/u', $text)) {
        return '韓文';
    }
    if (preg_match('/[\x{0e01}-\x{0e5b}]/u', $text)) {
        return '泰文';
    }
    $han = preg_match_all('/\p{Han}/u', $text, $m) ? $m[0] : [];
    $words = preg_match_all('/\p{Latin}{2,}/u', $text);
    if ($words * 2 > count($han) && !preg_match(AI_CHINESE_BODY, $text)) {
        // 單獨一兩個字母的詞（OK、HI、BR）看不出是哪種語言
        $short = $words === 1 && preg_match('/^\W*\p{Latin}{1,3}[\W\d]*$/u', $text);
        return $short ? '' : '用戶使用的那種拉丁字母語言（英文、西班牙文、越南文、印尼文等，由你依這句話分辨）';
    }
    if (!$han) {
        return '';
    }
    $hans = count(array_intersect($han, mb_str_split(AI_HANS_CHARS)));
    $hant = count(array_intersect($han, mb_str_split(AI_HANT_CHARS)));
    if ($hans === $hant) {
        return $uiLang === 'zh-CN' ? '簡體中文' : '繁體中文';
    }
    return $hans > $hant ? '簡體中文' : '繁體中文';
}

/** 各系統的車站名稱表（離線資料庫；讀不到時不附，前端仍會用站名搜尋比對） */
function aiStationsText()
{
    try {
        $db = SqliteDao::open(FINDERDB_NAME, ['readonly' => true]);
        $by = [];
        foreach ($db->all('SELECT system, name FROM station ORDER BY rowid') as $r) {
            $name = json_decode((string) $r['name'], true)['Zh_tw'] ?? '';
            if ($name !== '') {
                $by[$r['system']][str_replace('臺', '台', $name)] = true;
            }
        }
    } catch (Throwable $e) {
        return '';
    }
    $out = [];
    foreach (AI_SYSTEM_NAMES as $sys => $label) {
        if (!empty($by[$sys])) {
            $out[] = $label . '：' . implode('、', array_keys($by[$sys]));
        }
    }
    return $out ? "# 軌道車站名稱表（指令裡的站名只能用這裡有的寫法）\n" . implode("\n", $out) : '';
}
