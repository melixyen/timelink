// 自然語言查詢測試的共用程式（run.js、blind.js 用）：案例、代碼表比對、日期換算、正確答案、參數合法檢查。
// 只看參數，不呼叫查詢 API；站台只用來讀代碼表（/txapi/readme/stations）與 API 的參數規格（/txapi/app_trip 等不帶 func 的功能清單）。
// 開發中的測試工具用 Node.js（使用者規則：線上直接執行的用 PHP，開發測試驗證用 Node.js），不需要套件。
const fs = require('fs');
const path = require('path');

const CASES_FILE = path.join(__dirname, '..', '..', 'tests', 'nl_cases.json');
const C = JSON.parse(fs.readFileSync(CASES_FILE, 'utf8')).cases;
for (const c of C) c.func = c.funcs[0];

let BASE = 'http://127.0.0.1:8099';

/** 命令列參數：站台網址、--only=1,2；回傳 {only, pos 其他位置參數} */
function parseArgs(argv) {
    let only = null;
    const pos = [];
    for (const a of argv) {
        if (a.startsWith('http')) BASE = a.replace(/\/+$/, '');
        else if (a.startsWith('--only=')) only = new Set(a.slice(7).split(',').map(Number));
        else if (!a.startsWith('--')) pos.push(a);
    }
    return { only, pos };
}

async function getText(url) {
    const r = await fetch(BASE + url);
    return r.text();
}

// ================================================================
// 代碼表比對：照指引的規則逐字比對（台／臺、簡繁、拆「高鐵」「火車」「捷運」等詞、去「站」「車站」「駅」）

const S2T = {
    '铁': '鐵', '车': '車', '门': '門', '场': '場', '机': '機', '园': '園', '东': '東', '纪': '紀', '馆': '館',
    '动': '動', '龙': '龍', '湾': '灣', '义': '義', '兰': '蘭', '莲': '蓮', '营': '營', '桥': '橋', '凤': '鳳',
    '臺': '台', '亚': '亞', '经': '經', '过': '過', '线': '線', '轻': '輕', '轨': '軌', '运': '運',
    '驿': '駅', '驛': '駅', '冈': '岡', '庄': '莊', '寿': '壽', '乐': '樂', '丰': '豐', '万': '萬',
    '华': '華', '县': '縣', '区': '區', '码': '碼', '头': '頭', '鱼': '魚', '贸': '貿',
};

/** 正規化：簡轉繁（只有站名用得到的字）、小寫、去掉空白與標點（只留文字與數字） */
function norm(s) {
    return Array.from(s, (ch) => S2T[ch] || ch).join('').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
}

const MODE = [   // [詞, 系統]：說法含這個詞時拆掉，只留那個系統的站
    ['高鐵', ['THSR']], ['新幹線', ['THSR']], ['hsr', ['THSR']], ['highspeedrail', ['THSR']], ['thsr', ['THSR']],
    ['台鐵', ['TRA']], ['火車', ['TRA']], ['train', ['TRA']], ['在来線', ['TRA']],
    ['捷運', 'METRO'], ['地鐵', 'METRO'], ['mrt', 'METRO'], ['metro', 'METRO'],
];
const SUFFIX = ['火車站', '車站', '站', '駅', 'mainstation', 'trainstation', 'station', 'の', 'の新幹線駅'];

/** 讀代碼表：stations {StationUID: [中文, 英文]}、groups [[群組名, [StationUID]]]、keys {正規化說法: Set(StationUID)}、lines Set(LineUID) */
async function loadCatalog() {
    const t = await getText('/txapi/readme/stations?lang=both');
    const stations = {};
    const groups = [];
    const keys = new Map();
    const lines = new Set();
    const addKey = (k, uids) => {
        if (!k) return;
        if (!keys.has(k)) keys.set(k, new Set());
        for (const u of uids) keys.get(k).add(u);
    };
    let sec = '';
    for (const ln of t.split('\n')) {
        if (ln.startsWith('## ')) {
            sec = ln;
            continue;
        }
        if (ln.startsWith('### ')) {
            lines.add(ln.slice(4).split(' ')[0]);
            continue;
        }
        if (!ln.trim()) continue;
        if (sec.includes('路線站序')) {
            for (const item of ln.split(' · ')) {
                const m = item.trim().match(/^(\S+) (\S+)(?: (.*))?$/);
                if (m) stations[m[1]] = [m[2], m[3] || ''];
            }
        } else if (sec.includes('轉乘群組') && ln.startsWith('- ')) {
            const i = ln.indexOf('：');
            const name = ln.slice(2, i);
            const rest = ln.slice(i + 1);
            const uids = [...rest.matchAll(/(?:^|、)([A-Z]+-[A-Za-z0-9]+(?:-[A-Za-z0-9]+)?) /g)].map((m) => m[1]);
            groups.push([name, uids]);
        } else if (sec.includes('別名') && ln.startsWith('- ')) {
            const m = ln.match(/^- (.+?) → (.+)$/);
            if (m) {
                const tgt = m[2];
                let uids = [...tgt.matchAll(/[A-Z]+-[A-Za-z0-9]+/g)].map((x) => x[0]);
                if (!uids.length) {   // 指向轉乘群組：用群組名稱
                    const gname = tgt.replace(/（.*$/, '').trim();
                    uids = groups.filter(([g]) => g === gname).flatMap(([, us]) => us);
                    if (!uids.length) uids = ['?' + gname];
                }
                for (const a of [m[1], ...splitOnce(m[1], ' ')]) addKey(norm(a), uids);   // 「中文 English」兩種說法
            }
        }
    }
    for (const [u, [zh, en]] of Object.entries(stations)) {
        for (const part of [zh, ...zh.split('/')]) {
            addKey(norm(part), [u]);
            for (const suf of ['車站', '站']) {
                if (part.endsWith(suf) && part.length > suf.length + 1) addKey(norm(part.slice(0, -suf.length)), [u]);
            }
        }
        for (const part of [en, ...en.split('/')]) {
            const n = norm(part);
            addKey(n, [u]);
            for (const suf of ['mainstation', 'station']) {
                if (n.endsWith(suf) && n.length > suf.length) addKey(n.slice(0, -suf.length), [u]);
            }
        }
    }
    for (const [gname, uids] of groups) {
        for (const part of splitOnce(gname, ' ')) addKey(norm(part), uids);
    }
    return { stations, groups, keys, lines };
}

/** 以第一個分隔字切成最多兩段（Python 的 split(sep, 1)） */
function splitOnce(s, sep) {
    const i = s.indexOf(sep);
    return i < 0 ? [s] : [s.slice(0, i), s.slice(i + sep.length)];
}

/** 拆交通方式詞→去掉站名後綴→查中英站名、別名、群組名。回傳候選站碼 Set（已依系統篩選） */
function resolve(mention, keys) {
    let q = norm(mention);
    let sysf = null;
    for (const [w, s] of MODE) {
        if (q.includes(w) && q !== w) {
            const q2 = q.split(w).join('');
            if (q2) {
                q = q2;
                sysf = s;
                break;
            }
        }
    }
    let cands = null;
    for (const cand of [q, ...SUFFIX.filter((s) => q.endsWith(s) && q.length > s.length).map((s) => q.slice(0, -s.length))]) {
        if (keys.has(cand)) {
            cands = new Set(keys.get(cand));
            break;
        }
    }
    if (!cands || !cands.size) return new Set();
    let f = [...cands];
    if (sysf === 'METRO') f = f.filter((u) => !u.startsWith('TRA-') && !u.startsWith('THSR-'));
    else if (sysf) f = f.filter((u) => sysf.includes(u.split('-')[0]));
    return f.length ? new Set(f) : cands;
}

/** 代碼表比對結果：ok、ambiguous（同名多站）、missing（代碼表沒有這個說法）、rule（只說城市，照指引選了別的系統的站）、WRONG（對到錯的站） */
function classify(mention, kind, acc, catalog) {
    if (kind === 'train' || kind === 'place') return [kind, new Set()];   // place：給文字，由 API 照站牌找，不查代碼表
    const cands = resolve(mention, catalog.keys);
    cands.delete('TRA-1001');
    if (!cands.size) return ['missing', cands];
    const accSet = new Set(acc);
    if (![...cands].some((u) => accSet.has(u))) return [kind === 'city' ? 'rule' : 'WRONG', cands];
    const inGroup = catalog.groups.some(([, g]) => [...cands].every((u) => g.includes(u)));
    if ([...cands].every((u) => accSet.has(u)) || inGroup) return ['ok', cands];
    return ['ambiguous', cands];
}

// ================================================================
// 日期與時刻（台灣時間；Date 物件的 UTC 欄位當台灣時間用）

let NOW = null;   // 台灣時間的「現在」；null＝真的現在。盲測評分用答題當時的時間（context.txt）

function setNow(ymd, hm) {
    const [y, mo, d] = ymd.split('-').map(Number);
    const [h, mi] = hm.split(':').map(Number);
    NOW = new Date(Date.UTC(y, mo - 1, d, h, mi));
}

function twNow() {
    return NOW || new Date(Date.now() + 8 * 3600 * 1000);
}

const iso = (d) => d.toISOString().slice(0, 10);

function addDays(d, n) {
    return new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() + n));
}

/** 相對日期代碼 → YYYY-MM-DD：D0 今天、D1 明天、SAT／SUN／MON 下一個星期幾（今天就是那天時取下一週） */
function dateOf(code) {
    const d = twNow();
    if (code === 'D0') return iso(d);
    if (code === 'D1') return iso(addDays(d, 1));
    const wd = { MON: 1, SAT: 6, SUN: 0 }[code];
    return iso(addDays(d, ((wd - d.getUTCDay() + 7) % 7) || 7));
}

function tmin(hhmm) {
    const [h, m] = hhmm.split(':').map(Number);
    return h * 60 + m;
}

const FIRST_PASSED = 7 * 60;   // 首班車多在 06:00 前開出：這個時刻以後問「首班車」（沒說日期）指明天
const PASSED_GRACE = 60;       // 說的時刻比現在早不到這麼多分鐘時，今天、明天都說得通，兩個都算對

function nowMin() {
    const t = twNow();
    return t.getUTCHours() * 60 + t.getUTCMinutes();
}

/** 可接受的日期（Set of YYYY-MM-DD）。句子說了日期就是那天；沒說時照指引：說的時刻今天已經過了（首班車同理）＝明天，
 *  否則＝今天（不帶 date）；剛過不到 PASSED_GRACE 分鐘時兩天都算對；末班車＝今天；時刻表（timetable、direct）今天、明天都算對 */
function datesOf(c) {
    const pr = c.params;
    if ('date' in pr) return new Set([dateOf(pr.date)]);
    const d0 = dateOf('D0');
    const d1 = dateOf('D1');
    if (c.func === 'app_station/timetable' || c.func === 'app_trip/direct') return new Set([d0, d1]);
    if (pr.last) return new Set([d0]);
    if (pr.first) return new Set([nowMin() >= FIRST_PASSED ? d1 : d0]);
    const t = pr.search_time || pr.start;
    if (t === undefined) return new Set([d0]);
    const late = nowMin() - tmin(t);
    return late <= 0 ? new Set([d0]) : late <= PASSED_GRACE ? new Set([d0, d1]) : new Set([d1]);
}

/** 人工判斷的正確參數（每個站取可接受清單的第一個）→ [網址, 參數] */
function build(c) {
    const p = {};
    for (const [k, m] of Object.entries(c.mentions)) {
        p[k] = m.accept[0];
        if (m.scope) p[k.replace(/_text$/, '_scope')] = m.scope;   // 景點：一起給縣市
    }
    for (const [k, v] of Object.entries(c.params)) p[k] = k === 'date' ? dateOf(v) : String(v);
    const ds = datesOf(c);
    if (!('date' in p) && !ds.has(dateOf('D0'))) p.date = [...ds].sort()[0];   // 說的時刻今天已過：明天
    if (c.func === 'app_trip/journeys') p.stops = '0';   // 指引：journeys 一定加 stops=0
    return [urlOf(c.func, p), p];
}

function urlOf(func, p) {
    return '/txapi/' + func + '?' + new URLSearchParams(p).toString();
}

/** 網址 → [功能, 參數]（同名參數取最後一個，空值不算） */
function paramsOf(url) {
    const u = new URL(url, 'http://x');
    const func = u.pathname.replace('/txapi/', '').replace(/^\/+|\/+$/g, '');
    const p = {};
    for (const [k, v] of u.searchParams) {
        if (v !== '') p[k] = v;
    }
    return [func, p];
}

// ================================================================
// 參數合不合法（不呼叫查詢 API，只讀規格）

const STATION = new Set(['from', 'to', 'via', 'station', 'destination']);
const TIME = new Set(['start', 'end', 'search_time', 'depart', 'arrive']);
const CHOICE = {   // 「功能 參數」或參數 → 可用的值（照 API 的 appParamChoice）
    'app_trip/journeys by': ['dep', 'arr', 'departure', 'arrival'],
    by: ['dep', 'arr'],
    'app_trip/journeys sort': ['arrival', 'transfers', 'duration'],
    'app_trip/direct sort': ['depart', 'arrival', 'duration'],
    'app_trip/trips sort': ['arrival', 'transfers', 'duration', 'fare'],
    'app_trip/trips use': ['rail', 'bus', 'rail,bus', 'bus,rail'],
    trunk: ['coach', 'none'],
    first: ['1'], last: ['1'], pass: ['1'], full_search: ['1'],
    stops: ['0', '1'], direction: ['0', '1'], class: ['local', 'express'],
};
const REQUIRED = {
    'app_trip/journeys': ['from', 'to'], 'app_trip/direct': ['from', 'to'], 'app_trip/routes': ['from', 'to'],
    'app_station/departures': ['station'], 'app_station/timetable': ['station'], 'app_train/stops': ['train'],
    'public_bus_route/search': ['q'], 'public_bus_route/detail': ['route'], 'public_bus_stop/search': ['q'],
};
const ENDS = {   // 每一端給其中一種就好：功能 → 參數名稱的後綴（from、from_text…）
    'app_trip/trips': ['', '_text'],
};
const PLACE = /^(STOP-[A-Z]{3}\w+|BUS(-[A-Z]{3}-\w+)+|GEO-\d+-\d+(-\d+)?)$/;   // trips 的 from、to 另外收站牌、站位、座標

let spec = null;

/** 功能 → {參數: 說明}（API 自己的功能清單） */
async function loadSpec() {
    if (spec) return spec;
    spec = {};
    for (const action of ['app_trip', 'app_station', 'app_train', 'public_bus_route', 'public_bus_stop']) {
        const d = JSON.parse(await getText('/txapi/' + action));
        for (const f of d.data.funcs) spec[action + '/' + f.func] = f.params;
    }
    return spec;
}

/** 說明裡的「a～b」→ [a, b] */
function intRange(desc) {
    const m = (desc || '').match(/(\d+)～(\d+)/);
    return m ? [Number(m[1]), Number(m[2])] : null;
}

/** 不合法的地方（空陣列＝合法）。要先 await loadSpec()。p：參數（值是字串） */
function paramErrors(func, p, catalog) {
    if (!spec[func]) return ['沒有這個功能 ' + func];
    const params = spec[func];
    const errs = [];
    for (const k of REQUIRED[func] || []) {
        if (!p[k]) errs.push('少了必填的 ' + k);
    }
    for (const end of ENDS[func] ? ['from', 'to'] : []) {
        if (!ENDS[func].some((x) => p[end + x])) errs.push('少了' + (end === 'from' ? '起點' : '終點') + '（' + ENDS[func].map((x) => end + x).join('、') + '）');
    }
    for (const [k, v] of Object.entries(p)) {
        if (!(k in params) && !(k === 'week' && (params.date || '').includes('week'))) {
            errs.push(`${k} 不是 ${func} 的參數`);
            continue;
        }
        const ch = CHOICE[func + ' ' + k] || CHOICE[k];
        if (STATION.has(k)) {
            if (!(v in catalog.stations) && !(func === 'app_trip/trips' && PLACE.test(v))) errs.push(`${k}=${v} 不在代碼表`);
        } else if (k === 'line') {
            if (!catalog.lines.has(v)) errs.push(`line=${v} 不在代碼表`);
        } else if (TIME.has(k)) {
            const m = v.match(/^(\d{1,2}):(\d{2})$/);
            if (!m || Number(m[2]) > 59 || Number(m[1]) > 29) errs.push(`${k}=${v} 要是 HH:MM`);
        } else if (k === 'date') {
            const m = v.match(/^(\d{4})-(\d{2})-(\d{2})$/);
            const d = m && new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
            if (!d || iso(d) !== v) errs.push(`date=${v} 要是 YYYY-MM-DD`);
        } else if (k === 'week') {
            if (!/^[0-6]$/.test(v)) errs.push(`week=${v} 要是 0～6`);
        } else if (ch) {
            if (!ch.includes(v)) errs.push(`${k}=${v} 要是 ${[...ch].sort().join('／')}`);
        } else if (['extra', 'max_transfers', 'limit', 'count'].includes(k)) {
            const r = intRange(params[k]) || (k === 'extra' ? [0, 3] : null);
            if (!/^\d+$/.test(v) || (r && !(r[0] <= Number(v) && Number(v) <= r[1]))) {
                errs.push(`${k}=${v} 要是 ${r ? r[0] + '～' + r[1] : ''} 的整數`);
            }
        } else if (k === 'scope' || k.endsWith('_scope')) {
            if (!/^[A-Z]{3}(:[01](\.\d+)?)?(,[A-Z]{3}(:[01](\.\d+)?)?)*$/.test(v)) errs.push(`${k}=${v} 要是縣市代碼（例如 NAN、KHH:0.8,TNN:0.2）`);
        } else if (k === 'train') {
            if (!/^[A-Z]+-\S+$/.test(v)) errs.push(`train=${v} 要是 系統-車次（例如 TRA-152）或 RunCode`);
        }
    }
    if ('from' in p && p.from === p.to) errs.push('起訖是同一站');
    if ('date' in p && 'week' in p) errs.push('date、week 只給一個');
    if (p.trunk_route && p.trunk !== 'coach') errs.push('trunk_route 要和 trunk=coach 一起給');
    if (func === 'app_trip/journeys' || func === 'app_trip/trips') {
        const day = ['first', 'last'].filter((k) => k in p);
        const timed = ['start', 'end', 'by', 'depart', 'arrive'].filter((k) => k in p);
        if (day.length > 1 || (day.length && timed.length)) {
            errs.push('first、last 是整天，不能再給時段（start、end、by）或另一個：' + [...day, ...timed].join(','));
        }
        if ('search_time' in p) {
            const bad = ['start', 'end', 'first', 'last', 'routes'].filter((k) => k in p);   // trips 也一樣
            if (bad.length) errs.push('search_time 不能與 ' + bad.join(',') + ' 併用');
        }
    }
    return errs;
}

module.exports = {
    C, CASES_FILE, parseArgs, getText, get BASE() { return BASE; },
    norm, loadCatalog, resolve, classify,
    setNow, twNow, iso, dateOf, datesOf, tmin, build, urlOf, paramsOf,
    loadSpec, paramErrors,
};
