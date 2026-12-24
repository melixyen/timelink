/*
 * 來源：changbot 專案的 backend/fe_sdk/chang_json_sdk.js（MIT License，Copyright (c) 2026 melixyen）。
 * 和原檔唯一的不同：拿掉內建的預設網址。要更新時整份換掉，再把 this.url 的預設值改成空字串。
 */
/**
 * CHANG_JSON SDK
 * 以 ESModule 格式封裝，處理轉換對話為 JSON 格式的邏輯。
 *
 * @version 20261226
 *
 * ── 版本紀錄（細節見 chang_json_sdk.skill.md §版本紀錄）──────────────────
 *   20261226  新增 ERROR_CODE.TOKEN_EXPIRED：短效期對話 token（後端 action=issue_chat_token 換發）
 *             過期時後端回傳的代碼，收到後換發新 token 再送即可（type 仍為 'auth'）
 *   20261225  後端中斷：abort() / 逾時時另外通知後端（action=cancel_request）停止 LLM 呼叫，
 *             請求自動帶 cancel_token；config.serverCancel = false 可關閉。
 *             新增 ERRCODE.JSON_CONVERT_CANCELLED（5011，type 'aborted'）
 *   20261224  流量控管回應支援：ChangJsonError 新增 code（後端 error_code，
 *             例如 BOT_DISABLED / RATE_LIMITED）與 retryAfter（秒）；
 *             重試遇到 retryAfter 時改等後端指定的秒數（retry.maxRetryAfter 上限）
 *   20260823  錯誤模型 / 中斷與逾時 / 併發控制 / 多訂閱事件 / 多實例 /
 *             上下文管理 / 資料驗證 / 重試 / 傳輸設定 / 版本與特性偵測 /
 *             通訊紀錄簿 CHANG_JSON.records / 即時設定視圖 sdk.config /
 *             pure 系列（測試開發用：自帶 prompt 與 JSON 範例，SDK 不插手組合）
 *             ⚠ hello 連線判定收嚴、isThinking 改計數判定、上下文寫入規則調整、
 *               REACT unmount 不再 destroy 共用實例
 *   20260525  基準版本（hello / send / onChat / onStateChange / VUE / REACT）
 *   20260503  初版
 *
 * ── 相容性 ────────────────────────────────────────────────────────────
 *   所有新功能的預設值皆等同 20260525，直接覆蓋檔案升級不會改變既有行為。
 *   ⚠ 標記者為 bug 修正，預設採用新行為，可用 config.compat 逐項還原。
 *   新版附加資訊一律放在回應物件的 `$sdk` 命名空間下，不觸碰後端既有欄位。
 * ─────────────────────────────────────────────────────────────────────
 */

/** SDK 版本（日期版號，可直接字串比大小） @since 20260823 */
export const CHANG_JSON_VERSION = '20261226';

/** 歷史版本列表 @since 20260823 */
export const CHANG_JSON_VERSIONS = ['20260503', '20260525', '20260823', '20261224', '20261225', '20261226'];

/**
 * 後端錯誤碼對照（來源：backend/core/error_code.php）
 * 註：5007 / 5009 後端目前未實際回傳，SDK 會依 errmsg 特徵自行推斷對應的 error type。
 * @since 20260823
 */
export const ERRCODE = {
    UNAUTHORIZED: 403,
    BAD_REQUEST: 400,
    JSON_CONVERT_TIMEOUT: 5007,
    JSON_CONVERT_LLM_EXCEPTION: 5008,
    JSON_CONVERT_INVALID_JSON: 5009,
    JSON_CONVERT_MISSING_PARAMS: 5010,
    /** 請求已被 cancel_request 中斷，後端停止了 LLM 呼叫 @since 20261225 */
    JSON_CONVERT_CANCELLED: 5011
};

/**
 * 後端流量控管（backend/libs/TrafficGuard.php）回傳的文字錯誤代碼，對應 ChangJsonError.code。
 * 這類回應的格式是 { success: false, error_code, error, retry_after? }，沒有數字 errcode。
 * @since 20261224
 */
export const ERROR_CODE = {
    /** bot 已被系統停用（HTTP 403，type 仍為 'auth'） */
    BOT_DISABLED: 'BOT_DISABLED',
    /** 同一組 secret 每分鐘請求數超過系統上限（HTTP 429，type 為 'rate_limit'，通常帶 retryAfter） */
    RATE_LIMITED: 'RATE_LIMITED',
    /** 短效期對話 token 已過期（HTTP 403，type 為 'auth'），換發新 token 再送即可 @since 20261226 */
    TOKEN_EXPIRED: 'TOKEN_EXPIRED'
};

/**
 * 產生 cancel_token（後端要求 8~64 個 A-Z a-z 0-9 _ -）
 * @since 20261225
 */
function makeCancelToken() {
    try {
        if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
            const a = new Uint8Array(16);
            crypto.getRandomValues(a);
            return 'c' + Array.from(a, b => b.toString(16).padStart(2, '0')).join('');
        }
    } catch (e) { /* 改用 Math.random */ }
    let t = 'c';
    while (t.length < 25) t += Math.random().toString(36).slice(2);
    return t.slice(0, 33);
}

/** 遇到 retryAfter 時，重試最多願意等待的毫秒數預設值 @since 20261224 */
const DEFAULT_MAX_RETRY_AFTER = 30000;

/** 可重試的錯誤類型 @since 20260823 */
const RETRYABLE_TYPES = ['network', 'timeout', 'invalid_json', 'server', 'rate_limit'];

/** 後端固定 wrapper 欄位，用於偵測 data 是否為 fallback 整包回傳 @since 20260823 */
const WRAPPER_KEYS = ['reply_chat', 'is_about_to_json', 'want_action', 'permission_rate', 'is_need_next_chat', 'prompt_next_chat'];

/** hello() 會強制帶上的旗標 */
const HELLO_FORCED_FLAGS = {
    disable_memory: true,
    readonly: true,
    bypass_bot_data: true,
    disable_base_prompt: true
};

/** 只給 SDK 使用、不可送進 API body 的 option key @since 20260823 */
const SDK_ONLY_OPTION_KEYS = ['timeout', 'signal', 'instance', '__resultMode'];

/** 已知的 config key，未知的 key 會在 debug 模式提出警告 */
const KNOWN_CONFIG_KEYS = [
    'url', 'secret', 'form_default',
    'errorMode', 'timeout', 'concurrency', 'dedupeWindow', 'autoNextChat',
    'stripDebug', 'retry', 'history', 'authMode', 'headers', 'fetchImpl',
    'onRequest', 'onResponse', 'onValidate', 'onBeforeAction',
    'validate', 'permissionThreshold', 'offlineCheck', 'tickInterval',
    'debug', 'compat', 'instance', 'recordsMax',
    // @since 20261225
    'serverCancel'
];

/** config 名稱 → 實例內部欄位名（其餘同名） @since 20260823 */
const CONFIG_FIELD_MAP = {
    onRequest: 'onRequestHook',
    onResponse: 'onResponseHook',
    onValidate: 'onValidateHook',
    onBeforeAction: 'onBeforeActionHook'
};

/** config 中屬於物件、需要巢狀代理的 key @since 20260823 */
const CONFIG_NESTED_KEYS = ['form_default', 'headers', 'compat', 'retry', 'history'];

/**
 * SDK 統一錯誤型別。
 * 取代 20260525 的 `new Error("Invalid response format.")` 與 fetch 拋出的原生 SyntaxError。
 *
 * type 可能值：
 *   'auth'         金鑰驗證失敗（HTTP 401 / 403 或 errcode 403）
 *   'validation'   參數不合法（HTTP 400 或 errcode 5010）
 *   'rate_limit'   被限流（HTTP 429）
 *   'llm'          LLM 回傳例外（errcode 5008）
 *   'invalid_json' LLM 未回傳合法 JSON（errcode 5009，或 5008 且 errmsg 含 JSON Parse Error）
 *   'timeout'      逾時（SDK 端 timeout，或 errcode 5007 / errmsg 含 timeout）
 *   'aborted'      被 abort() 主動中斷
 *   'network'      連線層失敗（斷線、CORS、DNS、fetch 不存在）
 *   'server'       伺服器錯誤或回傳非 JSON 內容（例如 PHP fatal 吐 HTML、502）
 *   'unknown'      無法歸類
 *
 * @since 20260823
 */
export class ChangJsonError extends Error {
    constructor(info = {}) {
        super(info.message || 'CHANG_JSON error');
        // 部分執行環境需要手動修正原型鏈，確保 instanceof 正常
        Object.setPrototypeOf(this, ChangJsonError.prototype);

        this.name = 'ChangJsonError';
        this.type = info.type || 'unknown';
        this.errcode = info.errcode !== undefined ? info.errcode : null;
        /** 後端文字錯誤代碼（見 ERROR_CODE），無則為 null @since 20261224 */
        this.code = info.code !== undefined ? info.code : null;
        /** 後端建議的等待秒數（Retry-After / retry_after），無則為 null @since 20261224 */
        this.retryAfter = info.retryAfter !== undefined ? info.retryAfter : null;
        this.httpStatus = info.httpStatus !== undefined ? info.httpStatus : null;
        this.raw = info.raw !== undefined ? info.raw : null;
        this.response = info.response !== undefined ? info.response : null;
        this.requestId = info.requestId || null;
        this.cause = info.cause || null;
        this.sdkVersion = CHANG_JSON_VERSION;
    }

    /** 此錯誤是否值得重試 */
    get retryable() {
        return RETRYABLE_TYPES.indexOf(this.type) >= 0;
    }

    /** 可安全序列化的精簡形式（放進 $sdk.error 用） */
    toJSON() {
        return {
            name: this.name,
            type: this.type,
            message: this.message,
            errcode: this.errcode,
            code: this.code,
            retryAfter: this.retryAfter,
            httpStatus: this.httpStatus,
            requestId: this.requestId,
            retryable: this.retryable
        };
    }
}

/**
 * 解析 Retry-After 標頭（秒數或 HTTP 日期），回傳秒數；沒有或無法解析時回傳 null。
 * 跨域請求時瀏覽器只會開放後端 CORS 允許的標頭，所以後端 body 的 retry_after 優先。
 * @since 20261224
 */
function parseRetryAfter(response) {
    try {
        const v = response && response.headers && typeof response.headers.get === 'function'
            ? response.headers.get('Retry-After') : null;
        if (!v) return null;
        const n = Number(v);
        if (n > 0) return n;
        const t = Date.parse(v);
        if (!isNaN(t)) {
            const sec = Math.ceil((t - Date.now()) / 1000);
            return sec > 0 ? sec : null;
        }
    } catch (e) { /* 忽略 */ }
    return null;
}

/** 把任意例外正規化成 ChangJsonError */
function normalizeError(e, ctx) {
    if (e instanceof ChangJsonError) {
        if (!e.requestId && ctx) e.requestId = ctx.requestId;
        return e;
    }
    const requestId = ctx ? ctx.requestId : null;
    const name = e && e.name ? e.name : '';
    if (name === 'AbortError') {
        // 逾時觸發的 abort 由 ctx 標記區分
        if (ctx && ctx.timedOut) {
            return new ChangJsonError({
                type: 'timeout', requestId, cause: e,
                message: 'Request timed out after ' + ctx.timeout + 'ms (SDK client-side timeout).'
            });
        }
        return new ChangJsonError({ type: 'aborted', requestId, cause: e, message: 'Request aborted by caller.' });
    }
    return new ChangJsonError({
        type: 'network', requestId, cause: e,
        message: 'Network request failed: ' + ((e && e.message) || String(e))
    });
}

/** 實例序號，供通訊紀錄標記來源（靜態紀錄簿會混合多個實例的往來） @since 20260823 */
let _instanceSeq = 0;

/**
 * 通訊紀錄簿（靜態、全域共用一份，掛在 CHANG_JSON.records）
 *
 * 內部以 Set 保存，插入順序即時間順序；超過上限時從最舊的開始丟棄。
 * 可直接迭代（for...of），或用 toArray() 取回陣列（舊 → 新）。
 *
 * 每一筆 record：
 *   {
 *     push:            SDK 組好的 payload 物件（合併 form_default / options / 自動帶入的上下文之後）
 *     reply:           解析後的完整回應物件；與呼叫端拿到的是同一個參考，因此也帶有 $sdk
 *     raw_push:        實際送上網路的 body 字串（經過 authMode / onRequest 之後）
 *     raw_reply:       網路層收到的原始回應文字（JSON.parse 之前）
 *     push_timestamp:  送出時間（epoch ms）
 *     reply_timestamp: 回應收到時間（epoch ms）；未完成或連線失敗時為 null
 *     instance / requestId / kind / url:  SDK 加上的來源標記
 *   }
 *
 * ⚠ 安全提醒：raw_push 是「完整原始資料」，在預設的 authMode:'body' 下**包含 bot secret**，
 *   reply / raw_reply 也可能包含 raw_body（完整 system prompt）。把紀錄簿序列化貼到
 *   issue、log 或錯誤回報服務等同外洩金鑰與提示詞，請先自行過濾。
 *
 * 註：與 config.history（對話逐字稿注入 prompt 的設定）是兩個不同的功能。
 *
 * @since 20260823
 */
export class ChangJsonRecords {
    constructor(max = 10) {
        this._set = new Set();
        this._max = Math.max(0, Number(max) || 0);
    }

    /** 保留筆數上限；設定時立即裁切，設 0 等於停用紀錄 */
    get max() { return this._max; }
    set max(n) {
        this._max = Math.max(0, Number(n) || 0);
        this._trim();
    }

    /** 目前筆數 */
    get size() { return this._set.size; }

    /** 取回陣列（舊 → 新） */
    toArray() { return Array.from(this._set); }

    /** 最新一筆，沒有則為 null */
    last() {
        let out = null;
        for (const rec of this._set) out = rec;
        return out;
    }

    /** 依 requestId 找一筆 */
    find(requestId) {
        for (const rec of this._set) if (rec.requestId === requestId) return rec;
        return null;
    }

    clear() { this._set.clear(); }

    /** 可直接 for...of 迭代 */
    [Symbol.iterator]() { return this._set.values(); }

    /** JSON.stringify(CHANG_JSON.records) 會得到陣列 */
    toJSON() { return this.toArray(); }

    _trim() {
        while (this._set.size > this._max) {
            const oldest = this._set.values().next().value;
            this._set.delete(oldest);
        }
    }

    /** 送出當下先建立紀錄，讓進行中／中斷的請求也看得到（reply 為 null） */
    _begin(info) {
        if (this._max <= 0) return null;
        const rec = {
            push: info.push,
            reply: null,
            raw_push: info.raw_push,
            raw_reply: null,
            push_timestamp: Date.now(),
            reply_timestamp: null,
            instance: info.instance,
            requestId: info.requestId,
            kind: info.kind,
            url: info.url
        };
        this._set.add(rec);
        this._trim();
        return rec;
    }

    /** 回應（或失敗）時補完同一筆紀錄 */
    _settle(rec, out) {
        if (!rec) return;
        const o = out || {};
        rec.reply = o.reply !== undefined ? o.reply : null;
        rec.raw_reply = o.raw_reply !== undefined ? o.raw_reply : null;
        rec.reply_timestamp = Date.now();
    }
}

/**
 * CHANG_JSON
 */
export class CHANG_JSON {
    constructor(config = {}) {
        // ── 20260525 既有欄位（維持公開，行為不變）──
        this.url = "";   // TimeLink：不帶預設網址，一律由呼叫端指定（src/ai/client.js）
        this.secret = "YOUR_CHANG_API_SECRET";
        this.form_default = {};

        this.state = {
            isThinking: false,
            isConnected: false,
            // ↓ 20260823 新增欄位（加法，舊有 handler 忽略即可）
            pending: 0,
            elapsedMs: 0,
            lastError: null,
            lastRequestId: null
        };

        this.last_prompt_next_chat = "";

        this.onStateChangeCallback = null;
        this.onChatCallback = null;

        // ── 20260823 新增設定，預設值一律等同 20260525 行為 ──
        this.errorMode = 'legacy';        // 'legacy' | 'throw'
        this.timeout = 0;                 // 0 = 不逾時（同舊版）
        this.concurrency = 'parallel';    // 'parallel'（同舊版）| 'queue' | 'latest'
        this.dedupeWindow = 0;            // 0 = 不去重
        this.autoNextChat = true;         // 同舊版自動帶入 prompt_next_chat
        this.stripDebug = false;          // true = 移除 raw_body / pass1_result
        this.retry = null;                // null = 不重試
        this.history = null;              // null = 不管理對話歷史
        this.authMode = 'body';           // 'body'（同舊版）| 'header' | 'both'
        this.serverCancel = true;         // abort / 逾時時通知後端停止 LLM 呼叫 @since 20261225
        this.headers = {};
        this.fetchImpl = null;
        this.onRequestHook = null;
        this.onResponseHook = null;
        this.onValidateHook = null;
        this.onBeforeActionHook = null;
        this.validate = true;             // 只產生 $sdk.validation 資訊，不改變流程
        this.permissionThreshold = 1;     // 1 = 全部放行（僅產生 $sdk.permission 資訊）
        this.offlineCheck = true;
        this.tickInterval = 1000;
        this.debug = false;

        // 舊行為還原開關（預設全部 false = 採用修正後行為）
        this.compat = {
            helloLooseSuccess: false,
            helloForceFlags: false,
            thinkingBoolean: false,
            legacyContextWrite: false,
            reactDestroyOnUnmount: false
        };

        // ── 內部狀態 ──
        this.instanceId = 'i' + (++_instanceSeq);   // history 的來源標記 @since 20260823
        this._configProxy = null;
        this._listeners = { chat: [], state: [], request: [], response: [], error: [], abort: [], tick: [] };
        this._pending = new Map();
        this._seq = 0;
        this._contextSeq = 0;
        this._queueTail = Promise.resolve();
        this._dedupe = new Map();
        this._history = [];
        this._tickTimer = null;

        this._applyConfig(config);
    }

    /** SDK 版本 @since 20260823 */
    get version() {
        return CHANG_JSON_VERSION;
    }

    /** 目前進行中（含排隊中）的請求數 @since 20260823 */
    get pending() {
        return this._pending.size;
    }

    /**
     * 設定的即時讀寫視圖（Proxy）。
     * 讀取直通內部欄位、寫入即時生效，正規化邏輯與 setConfig() 完全相同。
     * 巢狀物件（form_default / headers / compat / retry / history）同樣可直接指派屬性。
     *
     *   sdk.config.timeout = 30000;
     *   sdk.config.compat.thinkingBoolean = true;
     *   sdk.config.recordsMax = 20;        // 通訊紀錄是靜態共用，這裡等同 CHANG_JSON.records.max
     *
     * @since 20260823
     */
    get config() {
        if (!this._configProxy) this._configProxy = this._buildConfigProxy();
        return this._configProxy;
    }

    _buildConfigProxy() {
        const sdk = this;
        const keys = KNOWN_CONFIG_KEYS.filter(k => k !== 'instance');
        const nestedCache = {};

        const nested = (key) => {
            if (!nestedCache[key]) {
                nestedCache[key] = new Proxy({}, {
                    get: (_, p) => {
                        const o = sdk[key];
                        return o ? o[p] : undefined;
                    },
                    // 走 _applyConfig 才能沿用 retry / history 的正規化與 form_default 的合併語意
                    set: (_, p, v) => {
                        sdk._applyConfig({ [key]: { ...(sdk[key] || {}), [p]: v } });
                        return true;
                    },
                    deleteProperty: (_, p) => {
                        if (sdk[key]) delete sdk[key][p];
                        return true;
                    },
                    has: (_, p) => !!sdk[key] && (p in sdk[key]),
                    ownKeys: () => Reflect.ownKeys(sdk[key] || {}),
                    getOwnPropertyDescriptor: (_, p) => {
                        const o = sdk[key] || {};
                        if (!Object.prototype.hasOwnProperty.call(o, p)) return undefined;
                        return { value: o[p], enumerable: true, configurable: true, writable: true };
                    }
                });
            }
            return nestedCache[key];
        };

        const read = (p) => {
            if (p === 'recordsMax') return CHANG_JSON.records ? CHANG_JSON.records.max : 0;
            if (CONFIG_NESTED_KEYS.indexOf(p) >= 0) return nested(p);
            return sdk[CONFIG_FIELD_MAP[p] || p];
        };

        return new Proxy({}, {
            get: (_, p) => (typeof p === 'symbol' ? undefined : read(p)),
            set: (_, p, v) => {
                if (typeof p === 'symbol') return false;
                sdk._applyConfig({ [p]: v });
                return true;
            },
            has: (_, p) => keys.indexOf(p) >= 0,
            ownKeys: () => keys.slice(),
            getOwnPropertyDescriptor: (_, p) => {
                if (keys.indexOf(p) < 0) return undefined;
                return { value: read(p), enumerable: true, configurable: true, writable: true };
            },
            deleteProperty: () => false
        });
    }

    /**
     * 更新初始化設定
     * 20260823 起同時接受所有新設定 key。
     * @param {Object} config
     */
    setConfig(config) {
        this._applyConfig(config);
    }

    /**
     * 單獨更新 form_default
     * @param {Object} form_default
     */
    setFormDefault(form_default) {
        this.form_default = { ...this.form_default, ...form_default };
    }

    _applyConfig(config) {
        const c = config || {};

        if (c.url !== undefined) this.url = c.url;
        if (c.secret !== undefined) this.secret = c.secret;
        if (c.form_default !== undefined) this.form_default = { ...this.form_default, ...c.form_default };

        if (c.errorMode !== undefined) this.errorMode = c.errorMode === 'throw' ? 'throw' : 'legacy';
        if (c.timeout !== undefined) this.timeout = Number(c.timeout) || 0;
        if (c.concurrency !== undefined) {
            this.concurrency = ['parallel', 'queue', 'latest'].indexOf(c.concurrency) >= 0 ? c.concurrency : 'parallel';
        }
        if (c.dedupeWindow !== undefined) this.dedupeWindow = Number(c.dedupeWindow) || 0;
        if (c.autoNextChat !== undefined) this.autoNextChat = !!c.autoNextChat;
        if (c.stripDebug !== undefined) this.stripDebug = !!c.stripDebug;
        if (c.retry !== undefined) this.retry = this._normalizeRetry(c.retry);
        if (c.history !== undefined) this.history = this._normalizeHistory(c.history);
        if (c.authMode !== undefined) {
            this.authMode = ['body', 'header', 'both'].indexOf(c.authMode) >= 0 ? c.authMode : 'body';
        }
        if (c.headers !== undefined) this.headers = { ...this.headers, ...c.headers };
        if (c.serverCancel !== undefined) this.serverCancel = c.serverCancel !== false;
        if (c.fetchImpl !== undefined) this.fetchImpl = c.fetchImpl;
        if (c.onRequest !== undefined) this.onRequestHook = c.onRequest;
        if (c.onResponse !== undefined) this.onResponseHook = c.onResponse;
        if (c.onValidate !== undefined) this.onValidateHook = c.onValidate;
        if (c.onBeforeAction !== undefined) this.onBeforeActionHook = c.onBeforeAction;
        if (c.validate !== undefined) this.validate = !!c.validate;
        if (c.permissionThreshold !== undefined) this.permissionThreshold = Number(c.permissionThreshold);
        if (c.offlineCheck !== undefined) this.offlineCheck = !!c.offlineCheck;
        if (c.tickInterval !== undefined) this.tickInterval = Number(c.tickInterval) || 1000;
        if (c.debug !== undefined) this.debug = !!c.debug;
        if (c.compat !== undefined) this.compat = { ...this.compat, ...c.compat };
        // 通訊紀錄是靜態共用，改上限等於改全域上限（並立即裁切）
        if (c.recordsMax !== undefined && CHANG_JSON.records) CHANG_JSON.records.max = c.recordsMax;

        for (const key of Object.keys(c)) {
            if (KNOWN_CONFIG_KEYS.indexOf(key) < 0) {
                this._warn('未知的 config 參數 "' + key + '"（本 SDK 版本 ' + CHANG_JSON_VERSION + '），請確認拼字或 SDK 版本。');
            }
        }
    }

    _normalizeRetry(retry) {
        if (!retry) return null;
        if (retry === true) return { max: 1, on: RETRYABLE_TYPES.slice(), delay: 800, maxRetryAfter: DEFAULT_MAX_RETRY_AFTER };
        return {
            max: retry.max !== undefined ? Number(retry.max) : 1,
            on: Array.isArray(retry.on) ? retry.on.slice() : RETRYABLE_TYPES.slice(),
            delay: retry.delay !== undefined ? Number(retry.delay) : 800,
            maxRetryAfter: retry.maxRetryAfter !== undefined ? Number(retry.maxRetryAfter) : DEFAULT_MAX_RETRY_AFTER
        };
    }

    _normalizeHistory(history) {
        if (!history) return null;
        const h = history === true ? {} : history;
        if (h.enabled === false) return null;
        return {
            enabled: true,
            max: h.max !== undefined ? Number(h.max) : 10,
            inject: h.inject || 'prompt_head'
        };
    }

    _warn(msg) {
        if (this.debug && typeof console !== 'undefined' && console.warn) {
            console.warn('[CHANG_JSON] ' + msg);
        }
    }

    // ────────────────────────────────────────────────────────────────
    // 狀態與事件
    // ────────────────────────────────────────────────────────────────

    /**
     * 更新狀態並觸發回調
     * @param {Object} newState
     */
    _setState(newState) {
        this.state = { ...this.state, ...newState };
        this._emit('state', this.state);
    }

    /** 只更新數值不廣播（給每秒 tick 用，避免對舊有 onStateChange 造成每秒噪音） */
    _setStateSilent(newState) {
        this.state = { ...this.state, ...newState };
    }

    /**
     * 設定狀態改變的回調
     * 註：此為 20260525 的「單一槽位」介面，重複呼叫會覆蓋前一個。
     *     需要多個訂閱者請改用 on('state', fn)。
     * @param {Function} callback
     */
    onStateChange(callback) {
        this.onStateChangeCallback = callback;
    }

    /**
     * 設定收到對話訊息的回調
     * 註：此為 20260525 的「單一槽位」介面，重複呼叫會覆蓋前一個。
     *     需要多個訂閱者請改用 on('chat', fn)。
     * @param {Function} callback
     */
    onChat(callback) {
        this.onChatCallback = callback;
    }

    /**
     * 訂閱事件，回傳退訂函式。可重複訂閱，與 onChat / onStateChange 併存。
     * 事件：'chat' | 'state' | 'request' | 'response' | 'error' | 'abort' | 'tick'
     * @since 20260823
     * @param {String} event
     * @param {Function} handler
     * @returns {Function} unsubscribe
     */
    on(event, handler) {
        if (!this._listeners[event]) {
            this._warn('未知的事件名稱 "' + event + '"');
            return () => {};
        }
        if (typeof handler !== 'function') return () => {};
        this._listeners[event].push(handler);
        if (event === 'tick' && this._pending.size) this._startTick();
        return () => this.off(event, handler);
    }

    /**
     * 取消訂閱。不帶 handler 時清除該事件的全部訂閱者。
     * @since 20260823
     */
    off(event, handler) {
        if (!this._listeners[event]) return;
        if (!handler) {
            this._listeners[event] = [];
            return;
        }
        const idx = this._listeners[event].indexOf(handler);
        if (idx >= 0) this._listeners[event].splice(idx, 1);
    }

    /**
     * 訂閱一次後自動退訂
     * @since 20260823
     */
    once(event, handler) {
        const off = this.on(event, (payload) => {
            off();
            handler(payload);
        });
        return off;
    }

    _emit(event, payload) {
        // 先觸發 20260525 的單一槽位回調，確保舊有程式碼行為完全不變
        if (event === 'chat' && this.onChatCallback) {
            this._safeCall(this.onChatCallback, payload);
        }
        if (event === 'state' && this.onStateChangeCallback) {
            this._safeCall(this.onStateChangeCallback, payload);
        }
        const list = this._listeners[event];
        if (!list || !list.length) return;
        for (const fn of list.slice()) {
            this._safeCall(fn, payload);
        }
    }

    _safeCall(fn, payload) {
        try {
            fn(payload);
        } catch (e) {
            // 回調自身的例外不得污染 SDK 流程（20260525 會讓 isThinking 卡死）
            if (typeof console !== 'undefined' && console.error) {
                console.error('[CHANG_JSON] listener error:', e);
            }
        }
    }

    /** 取得目前狀態的複本 @since 20260823 */
    getState() {
        return { ...this.state };
    }

    // ────────────────────────────────────────────────────────────────
    // 上下文與歷史
    // ────────────────────────────────────────────────────────────────

    /** 取得目前記憶中的 prompt_next_chat @since 20260823 */
    getContext() {
        return this.last_prompt_next_chat;
    }

    /** 直接指定 prompt_next_chat @since 20260823 */
    setContext(prompt_next_chat) {
        this.last_prompt_next_chat = prompt_next_chat || "";
        this._contextSeq = this._seq;
        return this;
    }

    /**
     * 清空上下文與對話歷史，但保留設定與所有訂閱者。
     * 與 destroy() 不同，reset() 之後實例仍可繼續使用。
     * @since 20260823
     */
    reset() {
        this.last_prompt_next_chat = "";
        this._contextSeq = this._seq;
        this._history = [];
        this._dedupe.clear();
        return this;
    }

    /** reset() 的語意別名 @since 20260823 */
    newSession() {
        return this.reset();
    }

    /** 取得 SDK 端維護的對話歷史複本 @since 20260823 */
    getHistory() {
        return this._history.slice();
    }

    _pushHistory(role, text) {
        if (!this.history || !this.history.enabled) return;
        if (!text) return;
        this._history.push({ role, text: String(text) });
        const limit = this.history.max * 2;
        if (this._history.length > limit) {
            this._history = this._history.slice(-limit);
        }
    }

    _buildHistoryBlock() {
        if (!this.history || !this.history.enabled) return '';
        if (!this._history.length) return '';
        const lines = this._history.map(m => (m.role === 'user' ? 'User: ' : 'Bot: ') + m.text);
        return '<ChatHistory>\n' + lines.join('\n') + '\n</ChatHistory>';
    }

    // ────────────────────────────────────────────────────────────────
    // 中斷控制
    // ────────────────────────────────────────────────────────────────

    /**
     * 中斷指定請求。
     * 20261225 起：請求已送出時，另外送 action=cancel_request 通知後端停止 LLM 呼叫
     *   （切斷與 LLM 供應商的連線、不再呼叫第二段與備援模型）；中斷前已產生的 token 仍會計費。
     *   後端尚未升級時這個通知會被忽略，行為與舊版相同。config.serverCancel = false 可關閉。
     * @since 20260823
     * @param {String} requestId
     * @returns {Boolean} 是否有找到對應的進行中請求
     */
    abort(requestId, reason) {
        const ctx = this._pending.get(requestId);
        if (!ctx) return false;
        this._abortCtx(ctx, reason);
        return true;
    }

    /**
     * 中斷所有進行中的請求
     * @since 20260823
     * @returns {Number} 被中斷的請求數
     */
    abortAll(reason) {
        const all = Array.from(this._pending.values());
        for (const ctx of all) this._abortCtx(ctx, reason);
        return all.length;
    }

    _abortCtx(ctx, reason) {
        if (ctx.aborted) return;
        ctx.aborted = true;
        ctx.abortReason = reason || null;
        const serverCancel = !!(this.serverCancel && ctx.sentToServer && ctx.cancelToken);
        this._emit('abort', { requestId: ctx.requestId, kind: ctx.kind, reason: ctx.abortReason, serverCancel });
        try {
            ctx.controller.abort();
        } catch (e) { /* 舊環境無 AbortController 時忽略 */ }
        if (serverCancel) this._sendServerCancel(ctx);
    }

    /**
     * 通知後端停止這個請求的 LLM 呼叫（fire-and-forget，任何錯誤都忽略）。
     * 認證方式與 convert_to_json 相同（authMode / headers / onRequest 皆套用，onRequest 收到的 kind 為 'cancel'）。
     * 使用 keepalive，頁面關閉時也盡量送出。
     * @since 20261225
     */
    _sendServerCancel(ctx) {
        if (ctx.cancelSent) return;
        ctx.cancelSent = true;
        try {
            const fetchFn = this._resolveFetch();
            const body = { cancel_token: ctx.cancelToken };
            const headers = { 'Content-Type': 'application/json', ...this.headers };
            const secret = ctx.authSecret || this.secret;
            if (this.authMode === 'header' || this.authMode === 'both') headers['Authorization'] = 'Bearer ' + secret;
            if (this.authMode !== 'header') body.secret = secret;
            let req = { url: `${this.url}?action=cancel_request`, headers, body, requestId: ctx.requestId, kind: 'cancel' };
            if (this.onRequestHook) {
                try {
                    const patched = this.onRequestHook(req);
                    if (patched && typeof patched === 'object') req = { ...req, ...patched };
                } catch (e) {
                    this._warn('onRequest hook 發生例外（cancel）：' + e.message);
                }
            }
            const p = fetchFn(req.url, { method: 'POST', headers: req.headers, body: JSON.stringify(req.body), keepalive: true });
            if (p && typeof p.catch === 'function') p.catch(() => { /* 舊版後端沒有 cancel_request，忽略 */ });
        } catch (e) { /* 忽略 */ }
    }

    // ────────────────────────────────────────────────────────────────
    // 對外主要方法
    // ────────────────────────────────────────────────────────────────

    /**
     * 驗證連線
     * 失敗時一律以例外拋出（20260525 亦為拋出行為，僅錯誤型別升級為 ChangJsonError）。
     *
     * ⚠ 20260823 起：
     *   1. options 可覆蓋 disable_memory / readonly / bypass_bot_data / disable_base_prompt
     *      （20260525 會靜默忽略，可用 compat.helloForceFlags 還原）
     *   2. 連線成功判定收嚴為 success === true
     *      （20260525 只要不是 success === false 就算成功，可用 compat.helloLooseSuccess 還原）
     *
     * @param {Object} options 可選的覆蓋參數
     * @returns {Promise<Object>} API 回應（Promise 帶 .abort() 與 .requestId）
     */
    hello(options = {}) {
        const lang = (typeof navigator !== 'undefined' && navigator.language) ? navigator.language : 'en';
        const forced = HELLO_FORCED_FLAGS;
        const payload = this.compat.helloForceFlags
            ? { ...this.form_default, ...options, ...forced }
            : { ...this.form_default, ...forced, ...options };

        payload.hello = Date.now().toString();
        if (!payload.prompt_chat) {
            payload.prompt_chat = `Hello! This is a connection test. Please respond in JSON format and reply in "${lang}" language.`;
        }
        if (!payload.prompt_json) payload.prompt_json = "{\"status\": \"ok\"}";

        return this._dispatch('hello', payload, options);
    }

    /**
     * 發送對話與轉換請求
     * @param {String} prompt_chat
     * @param {Object} options 動態覆蓋預設值的物件 (IChangJsonRequestBody)
     * @returns {Promise<Object>} 回傳的 Promise 額外帶有 .abort() 與 .requestId（@since 20260823）
     */
    send(prompt_chat, options = {}) {
        // ⚠ 20260823 修正：prompt_chat 移到 form_default 之後，避免 form_default.prompt_chat
        //   靜默蓋掉真正的使用者訊息；但保留舊語意子集——第一參數為空時仍沿用預設值。
        const payload = {
            secret: this.secret,
            ...this.form_default,
            ...options
        };
        if (prompt_chat !== undefined && prompt_chat !== null && prompt_chat !== '') {
            payload.prompt_chat = prompt_chat;
        } else if (payload.prompt_chat === undefined) {
            payload.prompt_chat = prompt_chat;
        }

        // 如果上次有 prompt_next_chat 且這次沒有特別指定，則自動帶入
        if (this.autoNextChat && this.last_prompt_next_chat && payload.prompt_next_chat === undefined) {
            payload.prompt_next_chat = this.last_prompt_next_chat;
        }

        // 對話歷史注入（預設關閉）
        const historyBlock = this._buildHistoryBlock();
        if (historyBlock) {
            const target = this.history.inject;
            payload[target] = [historyBlock, payload[target]].filter(Boolean).join('\n\n');
        }
        this._pushHistory('user', payload.prompt_chat);

        return this._dispatch('send', payload, options);
    }

    /**
     * send() 的永不 throw 版本。
     * @since 20260823
     * @returns {Promise<{ok: boolean, data: any, response: Object|null, error: ChangJsonError|null}>}
     */
    sendResult(prompt_chat, options = {}) {
        return this._toResult(this.send(prompt_chat, { ...options, __resultMode: true }));
    }

    /**
     * hello() 的永不 throw 版本。
     * @since 20260823
     */
    helloResult(options = {}) {
        return this._toResult(this.hello({ ...options, __resultMode: true }));
    }

    // ────────────────────────────────────────────────────────────────
    // pure 系列：測試與開發用的直通管道
    // ────────────────────────────────────────────────────────────────
    //
    // 定位：這條 API 本來就是「文字轉 JSON」工具。pure 不是要逃離 JSON，
    //       而是讓你「**自己帶 prompt 與 JSON 範例格式，SDK 一律不插手組合**」，
    //       用來測試 prompt、比對輸出、開發階段驗證格式。
    //
    // 與 send() 的差別：
    //   send()  —— SDK 會合併 form_default、自動帶入上下文、注入逐字稿、
    //              套用後端的 base_prompt 模板、回頭做驗證與權限判定。
    //   pure()  —— 只有你這次傳進來的東西會送出去；回來的也原封不動。
    //
    // 不做 —— form_default 合併、上下文自動帶入與寫回、逐字稿注入、
    //          $sdk 注入、validation、dataIsFallback、permission、stripDebug、
    //          onChat 廣播、legacy 模式的錯誤吞掉
    // 保留 —— 中斷 / 逾時 / 排隊 / 去重 / 重試 / 通訊紀錄簿 / 狀態與傳輸事件
    //          （這些是傳輸層行為，不碰內容）

    /**
     * 帶自己的 prompt 與 JSON 範例格式送出，取回 LLM 的第一手輸出文字
     * （後端的 raw_json，未經任何清理）。
     *
     * @since 20260823
     * @param {String} prompt_chat  要轉換的內容（必帶）
     * @param {String|Object} prompt_json  期望的 JSON 範例格式（必帶）。傳物件會自動 stringify
     * @param {Object} [options] 其他要自己攜帶的 prompt 參數：
     *                 role / document / prompt_head / prompt_pass2 / prompt_link_* …
     *                 以及 SDK 專用的 timeout / signal
     * @returns {Promise<String>} Promise 額外帶有 .abort() 與 .requestId
     */
    pure(prompt_chat, prompt_json, options = {}) {
        const p = this.pureRaw(prompt_chat, prompt_json, options);
        const mapped = p.then((res) => {
            if (!res || typeof res.raw_json !== 'string') {
                throw new ChangJsonError({
                    type: 'server',
                    requestId: p.requestId,
                    message: 'pure(): response has no raw_json string.',
                    response: res || null
                });
            }
            return res.raw_json;
        });
        return this._decorateAs(mapped, p);
    }

    /**
     * 同 pure()，但取回後端整包回應、原封不動。
     * 開發時特別有用：`raw_body` 就是後端實際組出來的 system / user 訊息，
     * 可以直接看到你的 prompt 最後長什麼樣子。
     * @since 20260823
     * @returns {Promise<Object>}
     */
    pureRaw(prompt_chat, prompt_json, options = {}) {
        let payload;
        try {
            payload = this._purePayload(prompt_chat, prompt_json, options);
        } catch (e) {
            // 必帶參數缺漏：回傳 rejected promise 而不是同步 throw，維持 Promise 介面一致
            const err = normalizeError(e);
            this._setState({ lastError: err.toJSON() });
            this._emit('error', err);
            const rejected = Promise.reject(err);
            try {
                rejected.abort = () => false;
                rejected.requestId = null;
            } catch (e2) { /* 某些環境的 Promise 不可擴充 */ }
            return rejected;
        }
        return this._dispatch('pure', payload, options);
    }

    /**
     * pure() 的永不 throw 版本。
     * @since 20260823
     * @returns {Promise<{ok: boolean, text: string|null, raw: Object|null, error: ChangJsonError|null}>}
     */
    pureResult(prompt_chat, prompt_json, options = {}) {
        const p = this.pureRaw(prompt_chat, prompt_json, { ...options, __resultMode: true });
        const wrapped = p.then(
            (res) => ({
                ok: true,
                text: (res && typeof res.raw_json === 'string') ? res.raw_json : null,
                raw: res || null,
                error: null
            }),
            (e) => {
                const err = normalizeError(e);
                return { ok: false, text: null, raw: err.response || null, error: err };
            }
        );
        return this._decorateAs(wrapped, p);
    }

    /** 把來源 promise 的 abort / requestId 轉貼到衍生的 promise 上 */
    _decorateAs(target, source) {
        try {
            target.abort = source.abort;
            target.requestId = source.requestId;
        } catch (e) { /* 某些環境的 Promise 不可擴充 */ }
        return target;
    }

    /**
     * 組出 pure 模式的 payload。
     * 刻意**不合併 form_default**：pure 的定位就是「只送你這次帶進來的東西」。
     */
    _purePayload(prompt_chat, prompt_json, options) {
        if (prompt_chat === undefined || prompt_chat === null || String(prompt_chat) === '') {
            throw new ChangJsonError({
                type: 'validation',
                message: 'pure(): prompt_chat 為必帶參數（要轉換的內容）。'
            });
        }

        // JSON 範例格式允許直接傳物件，省去呼叫端自己 stringify
        let schema = prompt_json;
        if (schema && typeof schema === 'object') {
            try {
                schema = JSON.stringify(schema);
            } catch (e) {
                throw new ChangJsonError({
                    type: 'validation',
                    message: 'pure(): prompt_json 物件無法序列化：' + e.message
                });
            }
        }
        if (typeof schema !== 'string' || !schema.trim()) {
            throw new ChangJsonError({
                type: 'validation',
                message: 'pure(): prompt_json 為必帶參數（期望的 JSON 範例格式，可傳字串或物件）。'
            });
        }
        if (this.debug) {
            try {
                JSON.parse(schema);
            } catch (e) {
                this._warn('pure(): prompt_json 不是合法 JSON，後端仍會原樣附在 prompt 末尾，但模型比較難照格式輸出。');
            }
        }

        return {
            // 只有這次呼叫帶進來的參數，不合併 form_default
            ...options,
            secret: this.secret,
            prompt_chat: prompt_chat,
            prompt_json: schema,
            // 直通的定義：跳過 Pass1、不套用後端 base_prompt 模板
            bypass_bot_data: true,
            disable_base_prompt: true
        };
    }

    _toResult(promise) {
        const wrapped = promise.then(
            (res) => ({
                ok: !!(res && res.$sdk ? res.$sdk.ok : (res && res.success !== false)),
                data: res ? res.data : null,
                response: res || null,
                error: (res && res.$sdk && res.$sdk.errorObject) ? res.$sdk.errorObject : null
            }),
            (e) => {
                const err = normalizeError(e);
                return { ok: false, data: null, response: err.response || null, error: err };
            }
        );
        wrapped.abort = promise.abort;
        wrapped.requestId = promise.requestId;
        return wrapped;
    }

    // ────────────────────────────────────────────────────────────────
    // 請求排程
    // ────────────────────────────────────────────────────────────────

    _dispatch(kind, payload, options) {
        const resultMode = !!(options && options.__resultMode);

        // SDK 專用參數不可送進 API body
        for (const key of SDK_ONLY_OPTION_KEYS) {
            if (payload[key] !== undefined) delete payload[key];
        }

        const ctx = this._createContext(kind, options, resultMode);
        ctx.promptJson = payload.prompt_json;

        // 去重：相同 payload 在時間窗內共用同一個進行中的請求
        if (this.dedupeWindow > 0) {
            const key = this._dedupeKey(kind, payload);
            const hit = this._dedupe.get(key);
            if (hit && (Date.now() - hit.ts) < this.dedupeWindow && this._pending.has(hit.requestId)) {
                this._warn('dedupe 命中，共用進行中的請求 ' + hit.requestId);
                return hit.promise;
            }
            ctx.dedupeKey = key;
        }

        if (this.concurrency === 'latest') {
            for (const other of Array.from(this._pending.values())) {
                if (other.requestId !== ctx.requestId) this._abortCtx(other, 'superseded');
            }
        }

        this._registerPending(ctx);

        let promise;
        if (this.concurrency === 'queue') {
            const run = () => this._runRequest(kind, payload, ctx);
            promise = this._queueTail.then(run, run);
            this._queueTail = promise.then(() => {}, () => {});
        } else {
            promise = this._runRequest(kind, payload, ctx);
        }

        promise = this._decorate(promise, ctx);

        if (ctx.dedupeKey) {
            this._dedupe.set(ctx.dedupeKey, { ts: Date.now(), requestId: ctx.requestId, promise });
        }
        return promise;
    }

    _createContext(kind, options, resultMode) {
        this._seq += 1;
        const seq = this._seq;
        const requestId = 'r' + seq + '-' + Date.now().toString(36);
        const timeout = (options && options.timeout !== undefined) ? Number(options.timeout) : this.timeout;
        const ctx = {
            kind, seq, requestId, timeout,
            controller: this._createController(),
            resultMode,
            cancelToken: makeCancelToken(),
            sentToServer: false,
            cancelSent: false,
            queuedAt: Date.now(),
            startedAt: 0,
            httpStatus: null,
            timer: null,
            aborted: false,
            timedOut: false
        };
        const externalSignal = options ? options.signal : null;
        if (externalSignal) {
            if (externalSignal.aborted) {
                this._abortCtx(ctx, 'external-signal');
            } else if (typeof externalSignal.addEventListener === 'function') {
                externalSignal.addEventListener('abort', () => this._abortCtx(ctx, 'external-signal'), { once: true });
            }
        }
        return ctx;
    }

    _createController() {
        if (typeof AbortController !== 'undefined') return new AbortController();
        // 極舊環境的降級：提供同介面的空殼，abort() 不會真的中斷連線
        return { signal: undefined, abort: () => {} };
    }

    _decorate(promise, ctx) {
        try {
            promise.abort = (reason) => this.abort(ctx.requestId, reason);
            promise.requestId = ctx.requestId;
        } catch (e) { /* 某些環境的 Promise 不可擴充 */ }
        return promise;
    }

    _dedupeKey(kind, payload) {
        const copy = { ...payload };
        delete copy.secret;
        delete copy.hello;
        try {
            return kind + '|' + JSON.stringify(copy);
        } catch (e) {
            return kind + '|' + Math.random();
        }
    }

    _registerPending(ctx) {
        this._pending.set(ctx.requestId, ctx);
        this._syncThinking(false);
        this._startTick();
    }

    /**
     * @param {Boolean} silent 只更新數值不廣播；由 _finish() 併成單一次 onStateChange，
     *                         避免舊有 handler 在一次請求結束時收到兩次狀態通知。
     */
    _releasePending(ctx, silent) {
        this._pending.delete(ctx.requestId);
        if (ctx.timer) {
            clearTimeout(ctx.timer);
            ctx.timer = null;
        }
        this._syncThinking(true, silent);
        if (!this._pending.size) this._stopTick();
    }

    /**
     * ⚠ 20260823：isThinking 改由進行中的請求數決定，修正 20260525 兩個請求並行時
     *   先回來的那個就把狀態設為 false 的問題。compat.thinkingBoolean = true 可還原。
     */
    _syncThinking(released, silent) {
        const pending = this._pending.size;
        const isThinking = this.compat.thinkingBoolean ? (released ? false : pending > 0) : pending > 0;
        if (silent) this._setStateSilent({ isThinking, pending });
        else this._setState({ isThinking, pending });
    }

    _startTick() {
        if (this._tickTimer) return;
        if (!this._listeners.tick.length) return; // 沒人訂閱就完全不啟動計時器
        if (!this._pending.size) return;
        this._tickTimer = setInterval(() => {
            let oldest = 0;
            const now = Date.now();
            for (const ctx of this._pending.values()) {
                const elapsed = now - (ctx.startedAt || ctx.queuedAt);
                if (elapsed > oldest) oldest = elapsed;
            }
            this._setStateSilent({ elapsedMs: oldest });
            this._emit('tick', { elapsedMs: oldest, pending: this._pending.size });
        }, this.tickInterval);
    }

    _stopTick() {
        if (!this._tickTimer) return;
        clearInterval(this._tickTimer);
        this._tickTimer = null;
        this._setStateSilent({ elapsedMs: 0 });
    }

    // ────────────────────────────────────────────────────────────────
    // 請求執行
    // ────────────────────────────────────────────────────────────────

    async _runRequest(kind, payload, ctx) {
        ctx.startedAt = Date.now();

        if (ctx.aborted) {
            this._releasePending(ctx, true);
            const err = new ChangJsonError({
                type: 'aborted', requestId: ctx.requestId,
                message: 'Request aborted before it started.'
            });
            return this._finish(kind, null, err, ctx, 0);
        }

        const retryCfg = this.retry;
        let attempt = 0;
        let outcome = null;

        for (;;) {
            let res = null;
            let err = null;
            try {
                const raw = await this._transport(payload, ctx);
                res = raw.body;
                err = this._detectBusinessError(raw, ctx);
            } catch (e) {
                err = normalizeError(e, ctx);
            }

            let canRetry = !!err && !!retryCfg && attempt < retryCfg.max &&
                retryCfg.on.indexOf(err.type) >= 0 && err.type !== 'aborted' && !ctx.aborted;

            // 後端指定了等待秒數（例如 429 限流）：照它等；超過 maxRetryAfter 就不重試，直接回報錯誤 @since 20261224
            let waitMs = canRetry ? retryCfg.delay * (attempt + 1) : 0;
            if (canRetry && err.retryAfter > 0) {
                const maxWait = retryCfg.maxRetryAfter !== undefined ? retryCfg.maxRetryAfter : DEFAULT_MAX_RETRY_AFTER;
                waitMs = err.retryAfter * 1000;
                if (waitMs > maxWait) {
                    this._warn('後端要求等待 ' + err.retryAfter + ' 秒，超過 retry.maxRetryAfter（' + maxWait + 'ms），不重試');
                    canRetry = false;
                }
            }

            if (canRetry) {
                attempt += 1;
                this._warn('第 ' + attempt + ' 次重試（' + err.type + '），等待 ' + waitMs + 'ms：' + err.message);
                await this._delay(waitMs);
                continue;
            }

            outcome = { res, err, attempt };
            break;
        }

        this._releasePending(ctx, true);
        return this._finish(kind, outcome.res, outcome.err, ctx, outcome.attempt);
    }

    _delay(ms) {
        return new Promise(resolve => setTimeout(resolve, ms));
    }

    /**
     * 內部共用的 fetch 邏輯
     * 20260525 相容入口：仍可直接呼叫 _fetchApi(payload) 取得解析後的物件。
     * @param {Object} payload
     * @returns {Promise<Object>}
     */
    async _fetchApi(payload) {
        if (!payload.secret) payload.secret = this.secret;
        const ctx = this._createContext('send', {}, false);
        const raw = await this._transport(payload, ctx);
        const err = this._detectBusinessError(raw, ctx);
        if (err && !raw.body) throw err;
        return raw.body;
    }

    async _transport(payload, ctx) {
        const fetchFn = this._resolveFetch();

        if (this.offlineCheck && !this.fetchImpl &&
            typeof navigator !== 'undefined' && navigator.onLine === false) {
            throw new ChangJsonError({
                type: 'network', requestId: ctx.requestId,
                message: 'Browser reports offline (navigator.onLine === false).'
            });
        }

        const url = `${this.url}?action=convert_to_json`;
        const body = { ...payload };

        // 確保 payload 包含 secret，如果 hello() 沒帶會自動補
        const secret = body.secret || this.secret;
        ctx.authSecret = secret; // cancel_request 使用同一個 secret
        const headers = { 'Content-Type': 'application/json', ...this.headers };
        if (this.authMode === 'header' || this.authMode === 'both') {
            headers['Authorization'] = 'Bearer ' + secret;
        }
        if (this.authMode === 'header') {
            delete body.secret;
        } else {
            body.secret = secret;
        }
        // 讓後端能被 cancel_request 中斷；舊版後端會忽略這個欄位 @since 20261225
        if (this.serverCancel && ctx.cancelToken && body.cancel_token === undefined) {
            body.cancel_token = ctx.cancelToken;
        }

        let req = { url, headers, body, requestId: ctx.requestId, kind: ctx.kind };
        if (this.onRequestHook) {
            try {
                const patched = this.onRequestHook(req);
                if (patched && typeof patched === 'object') req = { ...req, ...patched };
            } catch (e) {
                this._warn('onRequest hook 發生例外：' + e.message);
            }
        }
        this._emit('request', { requestId: ctx.requestId, kind: ctx.kind, url: req.url, body: req.body });

        // 只序列化一次，確保 raw_push 與實際送出的位元組完全一致
        const rawPush = JSON.stringify(req.body);
        const record = CHANG_JSON.records._begin({
            instance: this.instanceId,
            requestId: ctx.requestId,
            kind: ctx.kind,
            url: req.url,
            push: { ...payload },
            raw_push: rawPush
        });

        if (ctx.timeout > 0) {
            ctx.timer = setTimeout(() => {
                ctx.timedOut = true;
                this._abortCtx(ctx, 'timeout');
            }, ctx.timeout);
        }

        let response;
        let text;
        try {
            ctx.sentToServer = true;
            response = await fetchFn(req.url, {
                method: 'POST',
                headers: req.headers,
                body: rawPush,
                signal: ctx.controller.signal
            });
            text = await response.text();
        } catch (e) {
            // 連線失敗 / 中斷 / 逾時：紀錄留著，但沒有任何回應內容
            CHANG_JSON.records._settle(record, {});
            if (ctx.timer) { clearTimeout(ctx.timer); ctx.timer = null; }
            throw e;
        }

        if (ctx.timer) {
            clearTimeout(ctx.timer);
            ctx.timer = null;
        }

        ctx.httpStatus = response.status;

        let parsed = null;
        let parseFailed = false;
        try {
            parsed = JSON.parse(text);
        } catch (e) {
            parseFailed = true;
        }

        // reply 存的是解析後物件的「參考」，_finish() 之後會自動帶上 $sdk
        CHANG_JSON.records._settle(record, { raw_reply: text, reply: parsed });

        if (this.onResponseHook) {
            try {
                this.onResponseHook({ requestId: ctx.requestId, kind: ctx.kind, response, text, body: parsed });
            } catch (e) {
                this._warn('onResponse hook 發生例外：' + e.message);
            }
        }
        this._emit('response', {
            requestId: ctx.requestId, kind: ctx.kind,
            httpStatus: response.status, ok: response.ok, body: parsed
        });

        if (parseFailed) {
            // 20260525 在此丟出無上下文的 SyntaxError（例如 PHP fatal 吐 HTML 時）
            throw new ChangJsonError({
                type: 'server',
                requestId: ctx.requestId,
                httpStatus: response.status,
                raw: typeof text === 'string' ? text.slice(0, 2000) : null,
                message: 'Server returned a non-JSON response (HTTP ' + response.status + '). Raw content kept in error.raw.'
            });
        }

        return { body: parsed, httpStatus: response.status, ok: response.ok, retryAfter: parseRetryAfter(response) };
    }

    _resolveFetch() {
        if (typeof this.fetchImpl === 'function') return this.fetchImpl;
        if (typeof fetch === 'function') return (...args) => fetch(...args);
        throw new ChangJsonError({
            type: 'network',
            message: 'No fetch implementation available. Provide config.fetchImpl (e.g. node-fetch) when running outside a browser.'
        });
    }

    /** 將後端回應正規化成錯誤（沒有錯誤時回傳 null） */
    _detectBusinessError(raw, ctx) {
        const body = raw.body;
        const httpStatus = raw.httpStatus;

        // 流量控管回應（TrafficGuard）：{ success:false, error_code, error, retry_after? } @since 20261224
        const code = (body && typeof body.error_code === 'string') ? body.error_code : null;
        const retryAfter = (body && Number(body.retry_after) > 0) ? Number(body.retry_after) : (raw.retryAfter || null);

        if (!raw.ok) {
            const message = (body && (body.errmsg || body.error)) || ('HTTP ' + httpStatus);
            return new ChangJsonError({
                type: this._typeFromHttp(httpStatus),
                httpStatus,
                errcode: (body && body.errcode !== undefined) ? body.errcode : null,
                code,
                retryAfter,
                message: '[' + httpStatus + '] ' + message,
                response: body,
                requestId: ctx.requestId
            });
        }

        if (body && body.success === false) {
            const errcode = body.errcode;
            const errmsg = body.errmsg || 'Request failed.';
            return new ChangJsonError({
                type: this._typeFromErrcode(errcode, errmsg),
                httpStatus,
                errcode: errcode !== undefined ? errcode : null,
                code,
                retryAfter,
                message: errmsg,
                response: body,
                requestId: ctx.requestId
            });
        }

        // api.php 的 404 / 500 分支只有 { error: "..." }，沒有 success 欄位
        if (body && body.success === undefined && body.error) {
            return new ChangJsonError({
                type: 'server',
                httpStatus,
                message: String(body.error),
                response: body,
                requestId: ctx.requestId
            });
        }

        if (!body || typeof body !== 'object') {
            return new ChangJsonError({
                type: 'server',
                httpStatus,
                message: 'Server returned an unexpected response shape.',
                response: body,
                requestId: ctx.requestId
            });
        }

        return null;
    }

    _typeFromHttp(status) {
        if (status === 401 || status === 403) return 'auth';
        if (status === 400) return 'validation';
        if (status === 429) return 'rate_limit';
        if (status >= 500 || status === 404) return 'server';
        return 'unknown';
    }

    /**
     * 依 errcode 推斷錯誤型別。
     * ⚠ 後端目前只會回 5008 / 5010 / 403 / 400；5007（timeout）與 5009（invalid json）
     *   雖有定義卻從未實際回傳，因此下方針對 5008 的 errmsg 特徵比對屬於 SDK 端推斷。
     */
    _typeFromErrcode(errcode, errmsg) {
        const msg = String(errmsg || '').toLowerCase();
        switch (errcode) {
            case ERRCODE.UNAUTHORIZED: return 'auth';
            case ERRCODE.BAD_REQUEST: return 'validation';
            case ERRCODE.JSON_CONVERT_MISSING_PARAMS: return 'validation';
            case ERRCODE.JSON_CONVERT_TIMEOUT: return 'timeout';
            case ERRCODE.JSON_CONVERT_INVALID_JSON: return 'invalid_json';
            case ERRCODE.JSON_CONVERT_CANCELLED: return 'aborted';
            case ERRCODE.JSON_CONVERT_LLM_EXCEPTION:
                if (msg.indexOf('json parse error') >= 0) return 'invalid_json';
                if (msg.indexOf('timed out') >= 0 || msg.indexOf('timeout') >= 0) return 'timeout';
                return 'llm';
            default:
                return 'llm';
        }
    }

    // ────────────────────────────────────────────────────────────────
    // 收尾：組裝 $sdk、廣播事件、決定 resolve / reject
    // ────────────────────────────────────────────────────────────────

    _finish(kind, res, err, ctx, retries) {
        const durationMs = Date.now() - (ctx.startedAt || ctx.queuedAt);
        const ok = !err;

        this._setState({
            lastError: err ? err.toJSON() : null,
            lastRequestId: ctx.requestId
        });

        // pure 系列在這裡就返回：不注入 $sdk、不 stripDebug、不做任何內容加工
        if (kind === 'pure') {
            if (err) {
                this._emit('error', err);
                if (!err.response) err.response = res || null;
                throw err;
            }
            return res;
        }

        if (res && typeof res === 'object') {
            if (this.stripDebug) {
                // raw_body 內含完整 system prompt（role / document / memory blocks），
                // 移除可避免它流入 app 狀態、localStorage 或錯誤回報服務。
                delete res.raw_body;
                delete res.pass1_result;
            }
            const meta = {
                version: CHANG_JSON_VERSION,
                requestId: ctx.requestId,
                kind,
                httpStatus: ctx.httpStatus,
                ok,
                durationMs,
                retries,
                aborted: !!(err && err.type === 'aborted'),
                error: err ? err.toJSON() : null,
                dataIsFallback: ok ? this._detectFallback(res) : false,
                validation: ok ? this._runValidate(res, ctx) : null,
                permission: ok ? this._runPermission(res) : null
            };
            // 完整 Error 物件不列入列舉，避免 JSON.stringify(res) 產生雜訊
            try {
                Object.defineProperty(meta, 'errorObject', {
                    value: err || null, enumerable: false, writable: true, configurable: true
                });
            } catch (e) {
                meta.errorObject = err || null;
            }
            res.$sdk = meta;
        }

        if (kind === 'hello') {
            return this._finishHello(res, err, ctx);
        }

        if (ok) {
            this._writeContext(res, ctx.seq);
            this._pushHistory('bot', res && res.reply_chat);
            this._emit('chat', res);
            return res;
        }

        this._emit('error', err);

        if (this.errorMode === 'throw') {
            if (!err.response) err.response = res || null;
            throw err;
        }

        // legacy 模式：與 20260525 相同——有 body 就照樣 resolve、照樣觸發 onChat；
        // 連線層失敗（沒有 body）維持拋出。
        if (res) {
            this._writeContext(res, ctx.seq);
            this._emit('chat', res);
            return res;
        }
        throw err;
    }

    _finishHello(res, err, ctx) {
        const loose = !!this.compat.helloLooseSuccess;

        // compat：20260525 的 hello 完全不看 HTTP 狀態與 error 欄位，
        // 只要 body 不是 success === false 就算連線成功。
        if (loose && err && res && res.success !== false) {
            err = null;
        }

        if (err) {
            this._setState({ isConnected: false });
            this._emit('error', err);
            if (!err.response) err.response = res || null;
            throw err;
        }

        const success = loose
            ? (res && res.success !== false)
            : (res && res.success === true);

        if (!success) {
            // ⚠ 20260823：20260525 只要不是 success === false 就算連線成功，
            //   導致 { "error": "Action not found" } 之類的回應被誤判為已連線。
            const strictErr = new ChangJsonError({
                type: 'server',
                requestId: ctx.requestId,
                httpStatus: ctx.httpStatus,
                message: 'Invalid response format: hello did not return success === true.',
                response: res
            });
            this._setState({ isConnected: false, lastError: strictErr.toJSON() });
            this._emit('error', strictErr);
            throw strictErr;
        }

        if (!res.reply_chat || !res.reply_chat.trim()) {
            res.reply_chat = 'Hello!';
        }
        this._setState({ isConnected: true });
        this._emit('chat', res);
        return res;
    }

    /**
     * 寫入下一次的對話導引。
     * ⚠ 20260823：失敗回應不再清空上下文，且過期回應不覆蓋較新的上下文。
     *   compat.legacyContextWrite = true 可還原 20260525 的「最後回來的覆蓋一切」。
     */
    _writeContext(res, seq) {
        if (!this.autoNextChat) return;

        if (this.compat.legacyContextWrite) {
            this.last_prompt_next_chat = (res && res.prompt_next_chat) ? res.prompt_next_chat : "";
            return;
        }

        if (!res || res.success === false) return;
        if (seq < this._contextSeq) return;
        this._contextSeq = seq;
        this.last_prompt_next_chat = res.prompt_next_chat ? res.prompt_next_chat : "";
    }

    /** 偵測後端 data 是否為 wrapper fallback（LLM 漏給 data 時後端會整包回傳） */
    _detectFallback(res) {
        const d = res && res.data;
        if (!d || typeof d !== 'object' || Array.isArray(d)) return false;
        let hits = 0;
        for (const k of WRAPPER_KEYS) {
            if (Object.prototype.hasOwnProperty.call(d, k)) hits += 1;
        }
        return hits >= 2;
    }

    /** 以 prompt_json 的頂層欄位對 data 做輕量比對 */
    _runValidate(res, ctx) {
        if (!this.validate) return null;
        const tpl = ctx.promptJson;
        let result;

        if (typeof tpl !== 'string' || !tpl.trim()) {
            result = { checked: false, reason: 'no prompt_json' };
        } else {
            let tplObj = null;
            try {
                tplObj = JSON.parse(tpl);
            } catch (e) {
                tplObj = null;
            }
            if (!tplObj || typeof tplObj !== 'object' || Array.isArray(tplObj)) {
                result = { checked: false, reason: 'prompt_json is not a JSON object' };
            } else {
                const expected = Object.keys(tplObj).filter(k => k !== 'reply_chat');
                const data = res && res.data;
                if (!data || typeof data !== 'object' || Array.isArray(data)) {
                    result = { checked: true, ok: false, missing: expected, unexpected: [], reason: 'data is not an object' };
                } else {
                    const actual = Object.keys(data);
                    const missing = expected.filter(k => actual.indexOf(k) < 0);
                    const unexpected = actual.filter(k => expected.indexOf(k) < 0);
                    result = { checked: true, ok: missing.length === 0, missing, unexpected };
                }
            }
        }

        if (this.onValidateHook) {
            try {
                const custom = this.onValidateHook(res && res.data, res, result);
                if (custom === false) result = { ...result, ok: false, custom: false };
                else if (custom === true) result = { ...result, custom: true };
                else if (custom && typeof custom === 'object') result = { ...result, ...custom };
            } catch (e) {
                this._warn('onValidate hook 發生例外：' + e.message);
            }
        }
        return result;
    }

    /**
     * 產生權限資訊。SDK 本身不執行任何動作，這裡只提供攔截點與判定結果，
     * 由呼叫端決定要不要執行 data 內的指令。
     */
    _runPermission(res) {
        const rate = typeof res.permission_rate === 'number' ? res.permission_rate : 0;
        const threshold = typeof this.permissionThreshold === 'number' ? this.permissionThreshold : 1;
        const info = {
            rate,
            threshold,
            allowed: rate <= threshold,
            want_action: res.want_action || null,
            readonly: !!(this.form_default && this.form_default.readonly)
        };
        if (this.onBeforeActionHook) {
            try {
                const verdict = this.onBeforeActionHook({ ...info, data: res.data, response: res });
                if (verdict === false) info.allowed = false;
            } catch (e) {
                this._warn('onBeforeAction hook 發生例外：' + e.message);
                info.allowed = false;
            }
        }
        return info;
    }

    /**
     * 銷毀實例
     * 20260823 起會先中斷所有進行中的請求，再清除訂閱者與內部狀態。
     */
    destroy() {
        this.abortAll('destroy');
        this._stopTick();
        this.onStateChangeCallback = null;
        this.onChatCallback = null;
        for (const key of Object.keys(this._listeners)) this._listeners[key] = [];
        this._pending.clear();
        this._dedupe.clear();
        this._history = [];
        this.state = {
            isThinking: false,
            isConnected: false,
            pending: 0,
            elapsedMs: 0,
            lastError: null,
            lastRequestId: null
        };
        this.last_prompt_next_chat = "";
    }
}

/** 版本與錯誤型別（靜態） @since 20260823 */
CHANG_JSON.VERSION = CHANG_JSON_VERSION;
CHANG_JSON.VERSIONS = CHANG_JSON_VERSIONS;
CHANG_JSON.ERRCODE = ERRCODE;
/** @since 20261224 */
CHANG_JSON.ERROR_CODE = ERROR_CODE;
CHANG_JSON.Error = ChangJsonError;
CHANG_JSON.Records = ChangJsonRecords;

/**
 * 通訊紀錄簿：靜態、全域共用一份，所有實例的往來都寫進這裡。
 * 預設保留最近 10 筆，可用 CHANG_JSON.records.max 或任一實例的 config.recordsMax 調整。
 * @since 20260823
 */
CHANG_JSON.records = new ChangJsonRecords(10);

// 註：'records' 指靜態通訊紀錄簿 CHANG_JSON.records；
//     'history' 指 config.history 的對話逐字稿注入。兩者是不同的功能。
CHANG_JSON.FEATURES = [
    'errorMode', 'sendResult', 'abort', 'timeout', 'concurrency', 'dedupe',
    'events', 'context', 'history', 'retry', 'validate', 'permission',
    'authHeader', 'interceptors', 'fetchImpl', 'stripDebug', 'tick', 'compat',
    'records', 'config', 'pure',
    // @since 20261224
    'errorCode', 'retryAfter',
    // @since 20261225
    'serverCancel'
];

/**
 * 特性偵測，用於同一份 SDK 被多個專案共用、版本可能不一致的情境。
 * @since 20260823
 */
CHANG_JSON.supports = function (feature) {
    return CHANG_JSON.FEATURES.indexOf(feature) >= 0;
};

/**
 * 以現代預設值建立實例（errorMode: throw / 60 秒逾時 / 排隊 / 去重 / 移除 debug 欄位 / readonly）。
 * 既有的 new CHANG_JSON() 維持 20260525 的預設值不變。
 * @since 20260823
 */
CHANG_JSON.create = function (config = {}) {
    const merged = {
        errorMode: 'throw',
        timeout: 60000,
        concurrency: 'queue',
        stripDebug: true,
        dedupeWindow: 800,
        ...config,
        form_default: { readonly: true, ...(config.form_default || {}) }
    };
    return new CHANG_JSON(merged);
};

/**
 * Vue Plugin 靜態方法
 */
CHANG_JSON.VUE = {
    /** provide / inject 用的 key @since 20260823 */
    KEY: 'changJson',

    /** 最近一次 install() 建立的實例 @since 20260823 */
    instance: null,

    install(VueOrApp, options = {}) {
        const sdkInstance = options.instance instanceof CHANG_JSON
            ? options.instance
            : new CHANG_JSON(options);

        CHANG_JSON.VUE.instance = sdkInstance;

        // 判斷是 Vue2 還是 Vue3
        if (VueOrApp.config && VueOrApp.config.globalProperties) {
            // Vue 3
            VueOrApp.config.globalProperties.$changJson = sdkInstance;
            if (typeof VueOrApp.provide === 'function') {
                VueOrApp.provide(CHANG_JSON.VUE.KEY, sdkInstance);
            }
        } else if (VueOrApp.prototype) {
            // Vue 2
            VueOrApp.prototype.$changJson = sdkInstance;
        } else {
            // Fallback
            VueOrApp.$changJson = sdkInstance;
        }
    },

    /**
     * 建立獨立實例，不掛載到全域。
     * 用於一個頁面需要多個對話視窗 / 多個 bot 的情境。
     * @since 20260823
     */
    createInstance(options = {}) {
        return new CHANG_JSON(options);
    }
};

/**
 * React Hook 靜態方法 (需由 React 專案引入 hooks 來使用，此處提供基本工廠函式)
 * 注意：實際在 React 中，使用者需要自己 import { useState, useEffect }
 * 這個方法只是一個概念性的 Wrapper 供參考
 *
 * ⚠ 20260823：unmount 時只退訂，不再呼叫 sdk.destroy()，
 *   修正 React 18 StrictMode 重複掛載會把共用實例清空的問題。
 *   compat.reactDestroyOnUnmount = true 可還原舊行為。
 */
CHANG_JSON.REACT = function useChangJson(reactHooks, options = {}) {
    const { useState, useEffect, useRef } = reactHooks;

    const sdkRef = useRef(null);
    if (!sdkRef.current) {
        sdkRef.current = options.instance instanceof CHANG_JSON ? options.instance : new CHANG_JSON(options);
    }
    const sdk = sdkRef.current;

    const [state, setState] = useState(sdk.state);
    const [lastResponse, setLastResponse] = useState(null);

    useEffect(() => {
        const offState = sdk.on('state', (newState) => {
            setState({ ...newState });
        });
        const offChat = sdk.on('chat', (res) => {
            setLastResponse(res);
        });

        return () => {
            offState();
            offChat();
            if (sdk.compat && sdk.compat.reactDestroyOnUnmount) {
                sdk.destroy();
            }
        };
    }, [sdk]);

    return {
        sdk,
        state,
        lastResponse,
        hello: (opts) => sdk.hello(opts),
        send: (chat, opts) => sdk.send(chat, opts),
        sendResult: (chat, opts) => sdk.sendResult(chat, opts),
        abortAll: () => sdk.abortAll(),
        reset: () => sdk.reset()
    };
};

/**
 * 正式版 React Hook 工廠：傳入 React 命名空間，取得一個真正的 hook。
 * @since 20260823
 *
 *   const useChangJson = CHANG_JSON.createReactHook(React);
 *   const { state, send } = useChangJson({ secret: '...' });
 */
CHANG_JSON.createReactHook = function (React, factoryOptions = {}) {
    const { useState, useEffect, useRef, useCallback } = React;

    return function useChangJson(options = {}) {
        const sdkRef = useRef(null);
        if (!sdkRef.current) {
            sdkRef.current = options.instance instanceof CHANG_JSON
                ? options.instance
                : new CHANG_JSON({ ...factoryOptions, ...options });
        }
        const sdk = sdkRef.current;
        const owned = useRef(!(options.instance instanceof CHANG_JSON));

        const [state, setState] = useState(() => sdk.getState());
        const [lastResponse, setLastResponse] = useState(null);
        const [lastError, setLastError] = useState(null);

        useEffect(() => {
            const offState = sdk.on('state', (s) => setState({ ...s }));
            const offChat = sdk.on('chat', (res) => { setLastResponse(res); setLastError(null); });
            const offError = sdk.on('error', (err) => setLastError(err));
            setState(sdk.getState());
            return () => {
                offState();
                offChat();
                offError();
                if (owned.current) sdk.abortAll('unmount');
            };
        }, [sdk]);

        const send = useCallback((chat, opts) => sdk.send(chat, opts), [sdk]);
        const sendResult = useCallback((chat, opts) => sdk.sendResult(chat, opts), [sdk]);
        const hello = useCallback((opts) => sdk.hello(opts), [sdk]);
        const abortAll = useCallback(() => sdk.abortAll(), [sdk]);
        const reset = useCallback(() => sdk.reset(), [sdk]);

        return { sdk, state, lastResponse, lastError, hello, send, sendResult, abortAll, reset };
    };
};

export default CHANG_JSON;
