#!/usr/bin/env node
/**
 * 公車離線資料：階段二驗證（DEV_SPEC_BUS_INITIAL.md 第 13 節）。Node.js，不用套件。
 *
 * 經由本站的 TDX Proxy（/api/basic/v2/Bus/…）取得回應，存到 --out 目錄（原始回應不進 repo），再離線統計。
 * 每次請求先等前一次「不是快取命中」的請求開始滿 20 秒（每分鐘最多 3 次打到 TDX）；X-Proxy-Cache: HIT 的下一個請求不必等。
 * 每個請求的結果記在 <out>/results.jsonl；同一個 key 已經成功過就跳過（中斷後重跑會接著做，--refetch 強制重打）。
 *
 * 用法：
 *   TDX_BASE=https://<本站> node server/agent/skills/bus-data/scripts/verify.mjs fetch <階段…> --out=DIR
 *   node server/agent/skills/bus-data/scripts/verify.mjs analyze --out=DIR        # 不打網路，輸出 <out>/report.md
 *
 * 階段：
 *   q4    DataVersion（City/Taipei、InterCity）
 *   q1    臺北 Route 完整回應 vs $select=RouteUID&$top=1000000 的筆數
 *   q2    臺北 Route $top=100 的 $skip=0、$skip=100（不帶 $orderby）對照完整回應的順序
 *   q3    23 個範圍 × Route、StopOfRoute、Schedule、RouteFare、Operator 的完整請求
 *   q1s   q3 裡最大的 3 個 Schedule 再用 $select=RouteUID&$top=1000000 比筆數（要先跑 q3）
 *   q15   臺北 Stop（和 StopOfRoute 的站牌數比）
 *   station  --scopes=TXG,… 的 Station、StationGroup、Stop（研究票價的 StopID 能否經由站位對到路線的站牌）
 *   q5    23 個範圍的 DataVersion（key 帶當天日期：第 0、1、7 天各跑一次，比對版本變了資料是否真的變）
 *   q5d   DataVersion 和 q3 不同的範圍（或 --scopes=TPE,… 指定）重抓 Route、StopOfRoute（--apis=… 改 API），比對資料是否真的變（先跑 q5）
 *
 * 選項：
 *   --base=URL     本站網址，預設環境變數 TDX_BASE（不寫進任何檔案）
 *   --origin=URL   送給 /api/ 的 Origin，預設與 base 相同
 *   --out=DIR      存放原始回應與結果的目錄（必填，放在 repo 以外）
 *   --gap=SEC      兩次打到 TDX 的請求開始間隔，預設 20
 *   --refetch      已成功的也重打
 *   --only=KEY,…   只做這些 key（例如 q3 的 TPE.Route）
 */

import fs from 'node:fs';
import path from 'node:path';
import { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';

const SCOPES = {
    TPE: 'City/Taipei', NWT: 'City/NewTaipei', KEE: 'City/Keelung', TAO: 'City/Taoyuan',
    TXG: 'City/Taichung', TNN: 'City/Tainan', KHH: 'City/Kaohsiung', HSZ: 'City/Hsinchu',
    HSQ: 'City/HsinchuCounty', MIA: 'City/MiaoliCounty', CHA: 'City/ChanghuaCounty', NAN: 'City/NantouCounty',
    YUN: 'City/YunlinCounty', CYI: 'City/Chiayi', CYQ: 'City/ChiayiCounty', PIF: 'City/PingtungCounty',
    ILA: 'City/YilanCounty', HUA: 'City/HualienCounty', TTT: 'City/TaitungCounty', PEN: 'City/PenghuCounty',
    KIN: 'City/KinmenCounty', LIE: 'City/LienchiangCounty', THB: 'InterCity',
};
const APIS = ['Route', 'StopOfRoute', 'Schedule', 'RouteFare', 'Operator'];

const log = (m) => process.stderr.write(`[${new Date().toISOString().slice(11, 19)}] ${m}\n`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function parseArgs(argv) {
    const pos = [];
    const opt = {};
    for (const a of argv.slice(2)) {
        if (a.startsWith('--')) {
            const [k, v] = a.slice(2).split(/=(.*)/s);
            opt[k] = v === undefined ? true : v;
        } else {
            pos.push(a);
        }
    }
    return { pos, opt };
}

// ------------------------------------------------------------------
// 請求清單

function requestsFor(phase, out, opt = {}) {
    const r = [];
    const add = (key, p, q = '') => r.push({ key, path: p, query: q });
    if (phase === 'q4') {
        add('q4.City.Taipei', '/v2/Bus/DataVersion/City/Taipei');
        add('q4.InterCity', '/v2/Bus/DataVersion/InterCity');
    } else if (phase === 'q1') {
        add('TPE.Route', '/v2/Bus/Route/City/Taipei');
        add('q1.TPE.Route.top', '/v2/Bus/Route/City/Taipei', '$select=RouteUID&$top=1000000');
    } else if (phase === 'q2') {
        add('q2.TPE.Route.skip0', '/v2/Bus/Route/City/Taipei', '$top=100&$skip=0');
        add('q2.TPE.Route.skip100', '/v2/Bus/Route/City/Taipei', '$top=100&$skip=100');
    } else if (phase === 'q3') {
        for (const [code, sp] of Object.entries(SCOPES)) {
            for (const api of APIS) {
                add(`${code}.${api}`, `/v2/Bus/${api}/${sp}`);
            }
        }
    } else if (phase === 'q1s') {
        const done = loadResults(out);
        const sched = [...done.values()].filter((x) => /^[A-Z]{3}\.Schedule$/.test(x.key) && x.status === 200)
            .sort((a, b) => b.bytes - a.bytes).slice(0, 3);
        if (sched.length < 3) {
            throw new Error('q1s 要先跑完 q3（找最大的 3 個 Schedule）');
        }
        for (const s of sched) {
            add(`q1s.${s.key}.top`, s.path, '$select=RouteUID&$top=1000000');
        }
    } else if (phase === 'q5') {
        const day = new Date(Date.now() + 8 * 3600e3).toISOString().slice(0, 10);   // 臺灣日期
        for (const [code, sp] of Object.entries(SCOPES)) {
            add(`q5.${day}.${code}`, `/v2/Bus/DataVersion/${sp}`);
        }
    } else if (phase === 'q5d') {
        // 版本變了的範圍（或 --scopes 指定的）重抓 Route、StopOfRoute，和 q3 的回應比對資料是否真的變。
        // 加 $skip=0（不影響內容）避開 Proxy 快取。
        const done = loadResults(out);
        const day = new Date(Date.now() + 8 * 3600e3).toISOString().slice(0, 10);
        let codes = opt.scopes ? String(opt.scopes).split(',') : null;
        if (!codes) {
            codes = Object.keys(SCOPES).filter((code) => {
                const base = done.get(`${code}.Route`)?.status === 200 ? readRaw(out, `${code}.Route`) : null;
                const dv = done.get(`q5.${day}.${code}`)?.status === 200 ? readRaw(out, `q5.${day}.${code}`) : null;
                return base && dv && base[0] && String(base[0].VersionID) !== String(dv.VersionID);
            });
        }
        for (const code of codes) {
            for (const api of opt.apis ? String(opt.apis).split(',') : ['Route', 'StopOfRoute']) {
                add(`q5d.${day}.${code}.${api}`, `/v2/Bus/${api}/${SCOPES[code]}`, '$skip=0');
            }
        }
    } else if (phase === 'q15') {
        add('q15.TPE.Stop', '/v2/Bus/Stop/City/Taipei');
    } else if (phase === 'station') {
        // 站位與站牌的對照（--scopes=TXG,…）：Station（站位 → 旗下站牌）、StationGroup（站位群組）、Stop（站牌 → 站位）
        for (const code of String(opt.scopes || 'TXG').split(',')) {
            for (const api of ['Station', 'StationGroup', 'Stop']) {
                add(`station.${code}.${api}`, `/v2/Bus/${api}/${SCOPES[code]}`);
            }
        }
    } else {
        throw new Error('不認得的階段：' + phase);
    }
    return r;
}

// ------------------------------------------------------------------
// 結果紀錄

function resultsFile(out) {
    return path.join(out, 'results.jsonl');
}

/** key → 最後一筆結果 */
function loadResults(out) {
    const m = new Map();
    const f = resultsFile(out);
    if (fs.existsSync(f)) {
        for (const line of fs.readFileSync(f, 'utf8').split('\n')) {
            if (line.trim()) {
                const j = JSON.parse(line);
                m.set(j.key, j);
            }
        }
    }
    return m;
}

function rawFile(out, key) {
    return path.join(out, 'raw', key + '.json');
}

// ------------------------------------------------------------------
// 取得

let lastStart = 0;
let lastHit = true;

async function fetchOne(req, opt) {
    const qs = '$format=JSON' + (req.query ? '&' + req.query : '');
    const url = opt.base.replace(/\/+$/, '') + '/api/basic' + req.path + '?' + qs;
    const file = rawFile(opt.out, req.key);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    for (let attempt = 0; attempt < 3; attempt++) {
        if (!lastHit) {
            const wait = lastStart + opt.gap * 1000 - Date.now();
            if (wait > 0) {
                await sleep(wait);
            }
        }
        lastStart = Date.now();
        let res;
        try {
            res = await fetch(url, { headers: { Origin: opt.origin, Accept: 'application/json', 'Accept-Encoding': 'gzip' } });
        } catch (e) {
            lastHit = false;
            return { status: 0, error: '連不到本站：' + e.message };
        }
        const headers = {};
        res.headers.forEach((v, k) => {
            if (k.startsWith('x-') || k === 'retry-after' || k === 'content-type' || k === 'last-modified') {
                headers[k] = v;
            }
        });
        const cache = res.headers.get('x-proxy-cache') || '';
        if (res.status === 429) {
            const wait = Math.max(1, parseInt(res.headers.get('retry-after') || '60', 10));
            log(`  ${req.key}：429，${wait} 秒後重試`);
            await res.body?.cancel();
            lastHit = false;
            await sleep(wait * 1000);
            continue;
        }
        if (res.status !== 200) {
            const body = (await res.text()).slice(0, 500);
            lastHit = cache === 'HIT';
            return { status: res.status, ms: Date.now() - lastStart, cache, headers, error: body };
        }
        const part = file + '.part';
        await pipeline(Readable.fromWeb(res.body), fs.createWriteStream(part));
        fs.renameSync(part, file);
        lastHit = cache === 'HIT';
        const ms = Date.now() - lastStart;
        const bytes = fs.statSync(file).size;
        let count = null;
        try {
            const j = JSON.parse(fs.readFileSync(file, 'utf8'));
            count = Array.isArray(j) ? j.length : (j && typeof j === 'object' ? 'object' : typeof j);
        } catch (e) {
            count = 'invalid JSON: ' + e.message.slice(0, 80);
        }
        return { status: 200, ms, cache, headers, bytes, count };
    }
    return { status: 429, error: '重試後仍被限流' };
}

async function cmdFetch(phases, opt) {
    if (!opt.base) {
        throw new Error('沒有本站網址：設環境變數 TDX_BASE 或加 --base=URL');
    }
    const only = opt.only ? new Set(String(opt.only).split(',')) : null;
    for (const phase of phases) {
        const done = loadResults(opt.out);
        const reqs = requestsFor(phase, opt.out, opt).filter((r) => !only || only.has(r.key));
        log(`== ${phase}：${reqs.length} 個請求`);
        for (const req of reqs) {
            const prev = done.get(req.key);
            if (prev && prev.status === 200 && !opt.refetch) {
                continue;
            }
            const r = await fetchOne(req, opt);
            const rec = { key: req.key, path: req.path, query: req.query, at: new Date().toISOString(), ...r };
            fs.appendFileSync(resultsFile(opt.out), JSON.stringify(rec) + '\n');
            log(`  ${req.key}：HTTP ${r.status}` + (r.bytes != null ? `，${(r.bytes / 1048576).toFixed(2)} MB，${r.count} 筆` : '')
                + (r.ms != null ? `，${(r.ms / 1000).toFixed(1)} 秒` : '') + (r.cache ? `（${r.cache}）` : '')
                + (r.error ? '：' + r.error.slice(0, 200) : ''));
        }
    }
}

// ------------------------------------------------------------------
// 統計

function readRaw(out, key) {
    const f = rawFile(out, key);
    return fs.existsSync(f) ? JSON.parse(fs.readFileSync(f, 'utf8')) : null;
}

/** 欄位結構：路徑（陣列以 [] 表示）→ 出現次數、型別、非空次數、範例值 */
function schemaOf(rows, acc = new Map(), prefix = '') {
    const visit = (v, p) => {
        let e = acc.get(p);
        if (!e) {
            e = { n: 0, filled: 0, types: new Set(), samples: new Set() };
            acc.set(p, e);
        }
        e.n++;
        const t = Array.isArray(v) ? 'array' : v === null ? 'null' : typeof v;
        e.types.add(t);
        if (v !== null && v !== '' && !(Array.isArray(v) && v.length === 0)) {
            e.filled++;
        }
        if (t === 'array') {
            v.forEach((x) => visit(x, p + '[]'));
        } else if (t === 'object') {
            for (const [k, x] of Object.entries(v)) {
                visit(x, p + '.' + k);
            }
        } else if (e.samples.size < 6) {
            e.samples.add(JSON.stringify(v).slice(0, 60));
        }
    };
    rows.forEach((r) => visit(r, prefix));
    return acc;
}

function schemaTable(acc) {
    const lines = ['| 欄位 | 出現 | 非空 | 型別 | 範例 |', '|---|---|---|---|---|'];
    for (const [p, e] of [...acc.entries()].sort((a, b) => a[0].localeCompare(b[0]))) {
        if (p === '') {
            continue;
        }
        lines.push(`| \`${p}\` | ${e.n} | ${e.filled} | ${[...e.types].join('/')} | ${[...e.samples].join(' ').replace(/\|/g, '\\|')} |`);
    }
    return lines.join('\n');
}

const zh = (s) => s.Zh_tw ?? s.zh_tw ?? '';

function cmdAnalyze(opt) {
    const res = loadResults(opt.out);
    const md = [];
    const h = (t) => md.push('', '## ' + t, '');
    md.push('# 公車離線資料驗證報告', '', `產生時間：${new Date().toISOString()}；結果 ${res.size} 筆。原始回應不進 repo。`);

    // Q3 總表
    h('Q3 各範圍、各 API 的大小、耗時、筆數');
    md.push('| 範圍 | ' + APIS.map((a) => a + '（MB／筆／秒／快取）').join(' | ') + ' |', '|---|' + APIS.map(() => '---').join('|') + '|');
    const tot = Object.fromEntries(APIS.map((a) => [a, 0]));
    for (const code of Object.keys(SCOPES)) {
        const cells = APIS.map((a) => {
            const r = res.get(`${code}.${a}`);
            if (!r) {
                return '—';
            }
            if (r.status !== 200) {
                return `HTTP ${r.status}`;
            }
            tot[a] += r.bytes;
            return `${(r.bytes / 1048576).toFixed(2)}／${r.count}／${(r.ms / 1000).toFixed(1)}／${r.cache || '-'}`;
        });
        md.push(`| ${code} | ${cells.join(' | ')} |`);
    }
    md.push(`| 合計 MB | ${APIS.map((a) => (tot[a] / 1048576).toFixed(1)).join(' | ')} |`);
    const misses = [...res.values()].filter((r) => r.status === 200 && r.cache !== 'HIT');
    const sec = misses.map((r) => r.ms / 1000).sort((a, b) => a - b);
    if (sec.length) {
        md.push('', `打到 TDX（不是 HIT）的請求 ${sec.length} 個，耗時中位數 ${sec[sec.length >> 1].toFixed(1)} 秒，最長 ${sec[sec.length - 1].toFixed(1)} 秒`);
    }
    const errs = [...res.values()].filter((r) => r.status !== 200);
    if (errs.length) {
        md.push('', '失敗的請求：', ...errs.map((r) => `- ${r.key}：HTTP ${r.status} ${(r.error || '').slice(0, 200)}`));
    }

    // Q18 標頭
    h('Q18 回應標頭（額度）');
    const hdrKeys = new Map();
    for (const r of res.values()) {
        for (const [k, v] of Object.entries(r.headers || {})) {
            if (!hdrKeys.has(k)) {
                hdrKeys.set(k, new Set());
            }
            if (hdrKeys.get(k).size < 5) {
                hdrKeys.get(k).add(v);
            }
        }
    }
    md.push(...[...hdrKeys.entries()].map(([k, v]) => `- \`${k}\`：${[...v].join('、')}`));

    // Q4
    h('Q4 DataVersion');
    for (const k of ['q4.City.Taipei', 'q4.InterCity']) {
        const j = readRaw(opt.out, k);
        md.push(`- ${k}（HTTP ${res.get(k)?.status ?? '—'}）：\`${JSON.stringify(j)?.slice(0, 500)}\``);
    }

    // Q5：各範圍、各天的 DataVersion；資料的 ProviderID（版本號是資料提供者的，不是範圍的）
    h('Q5 各範圍的 DataVersion（依日期）與資料提供者');
    const days = [...new Set([...res.keys()].filter((k) => k.startsWith('q5.')).map((k) => k.split('.')[1]))].sort();
    md.push(`| 範圍 | ProviderID | ${days.join(' | ')} |`, `|---|---|${days.map(() => '---').join('|')}|`);
    for (const code of Object.keys(SCOPES)) {
        const route = res.get(`${code}.Route`)?.status === 200 ? readRaw(opt.out, `${code}.Route`) : null;
        const prov = route ? [...new Set(route.map((x) => x.ProviderID))].join(',') : '—';
        const cells = days.map((d) => {
            const j = res.get(`q5.${d}.${code}`)?.status === 200 ? readRaw(opt.out, `q5.${d}.${code}`) : null;
            return j ? `${j.VersionID}（${String(j.UpdateTime).slice(5, 16)}）` : '—';
        });
        md.push(`| ${code} | ${prov} | ${cells.join(' | ')} |`);
    }

    // Q5：版本變了的範圍重抓（q5d）後，和 q3 的回應比對（去掉 UpdateTime、VersionID）
    const strip = (v) => Array.isArray(v) ? v.map(strip) : v && typeof v === 'object'
        ? Object.fromEntries(Object.entries(v).filter(([k]) => k !== 'UpdateTime' && k !== 'VersionID').map(([k, x]) => [k, strip(x)]))
        : v;
    const recKey = {
        Route: (x) => x.RouteUID,
        StopOfRoute: (x) => `${x.SubRouteUID}|${x.Direction}|${x.Operators?.[0]?.OperatorID ?? ''}`,
        Schedule: (x) => `${x.SubRouteUID}|${x.Direction}|${x.OperatorID ?? x.Operators?.[0]?.OperatorID ?? ''}`,
    };
    const q5d = [...res.keys()].filter((k) => k.startsWith('q5d.') && res.get(k).status === 200).sort();
    if (q5d.length) {
        md.push('', '重抓比對（q5d 對 q3；不計 UpdateTime、VersionID）：', '');
        for (const k of q5d) {
            const [, day, code, api] = k.split('.');
            const a = readRaw(opt.out, `${code}.${api}`);
            const b = readRaw(opt.out, k);
            if (!a || !b) {
                continue;
            }
            const ma = new Map(a.map((x) => [recKey[api](x), JSON.stringify(strip(x))]));
            const mb = new Map(b.map((x) => [recKey[api](x), JSON.stringify(strip(x))]));
            const added = [...mb.keys()].filter((x) => !ma.has(x));
            const removed = [...ma.keys()].filter((x) => !mb.has(x));
            const changed = [...mb.keys()].filter((x) => ma.has(x) && ma.get(x) !== mb.get(x));
            const ver = (j) => [...new Set(j.map((x) => x.VersionID))].join(',');
            md.push(`- ${code} ${api}（${day}）：版本 ${ver(a)} → ${ver(b)}，筆數 ${a.length} → ${b.length}；新增 ${added.length}、刪除 ${removed.length}、內容變 ${changed.length}`
                + (added.length + removed.length + changed.length
                    ? `；例：${[...added.slice(0, 3).map((x) => '+' + x), ...removed.slice(0, 3).map((x) => '-' + x), ...changed.slice(0, 3).map((x) => '~' + x)].join(' ')}`
                    : ''));
        }
    }

    // Q1、Q2
    h('Q1、Q2 不帶 $top 是否完整、分頁順序');
    const full = readRaw(opt.out, 'TPE.Route');
    const top = readRaw(opt.out, 'q1.TPE.Route.top');
    if (full && top) {
        md.push(`- 臺北 Route：完整 ${full.length} 筆，\`$top=1000000\` ${top.length} 筆`);
    }
    for (const r of [...res.values()].filter((x) => x.key.startsWith('q1s.'))) {
        const base = res.get(r.key.slice(4, -4));
        md.push(`- ${r.key.slice(4, -4)}：完整 ${base?.count} 筆，\`$top=1000000\` ${r.count} 筆`);
    }
    const s0 = readRaw(opt.out, 'q2.TPE.Route.skip0');
    const s1 = readRaw(opt.out, 'q2.TPE.Route.skip100');
    if (full && s0 && s1) {
        const ids = full.map((x) => x.RouteUID);
        const p = [...s0, ...s1].map((x) => x.RouteUID);
        const same = p.every((id, i) => id === ids[i]);
        md.push(`- 分頁（不帶 $orderby）前 200 筆與完整回應的前 200 筆順序${same ? '相同' : '不同'}；分頁內重複 ${p.length - new Set(p).size} 筆`);
    }

    // 各 API 的欄位結構（所有範圍合併）
    const byApi = {};
    for (const a of APIS) {
        byApi[a] = {};
        for (const code of Object.keys(SCOPES)) {
            const j = res.get(`${code}.${a}`)?.status === 200 ? readRaw(opt.out, `${code}.${a}`) : null;
            if (Array.isArray(j)) {
                byApi[a][code] = j;
            }
        }
    }
    for (const a of APIS) {
        h(`欄位結構：${a}（全部範圍合併）`);
        const acc = new Map();
        Object.values(byApi[a]).forEach((rows) => schemaOf(rows, acc));
        md.push(schemaTable(acc));
    }

    // Q7
    h('Q7 每筆的 UpdateTime、VersionID');
    for (const a of APIS) {
        const parts = [];
        for (const [code, rows] of Object.entries(byApi[a])) {
            const v = new Set(rows.map((x) => x.VersionID));
            const u = rows.map((x) => x.UpdateTime).filter(Boolean).sort();
            parts.push(`${code} VersionID ${v.size} 種${v.size <= 3 ? '（' + [...v].join('、') + '）' : ''}，UpdateTime ${u[0] ?? '—'}～${u[u.length - 1] ?? '—'}`);
        }
        md.push(`- **${a}**：${parts.join('；')}`);
    }

    // Q8
    h('Q8 Route 的子路線');
    for (const [code, rows] of Object.entries(byApi.Route)) {
        let subs = 0;
        let withRouteUID = 0;
        let withDir = 0;
        let diffUID = 0;
        for (const r of rows) {
            for (const s of r.SubRoutes || []) {
                subs++;
                if (s.SubRouteUID) {
                    withDir += s.Direction !== undefined ? 1 : 0;
                }
                if (s.RouteUID !== undefined) {
                    withRouteUID++;
                }
                if (s.SubRouteUID && !String(s.SubRouteUID).startsWith(r.RouteUID)) {
                    diffUID++;
                }
            }
        }
        md.push(`- ${code}：路線 ${rows.length}，子路線 ${subs}（有 Direction ${withDir}、子路線帶 RouteUID ${withRouteUID}、SubRouteUID 不以 RouteUID 開頭 ${diffUID}）`);
    }

    // Q9、Q15
    h('Q9 StopOfRoute 每個 SubRouteUID＋Direction 的筆數與序號；Q15 StationID 填寫率');
    for (const [code, rows] of Object.entries(byApi.StopOfRoute)) {
        const cnt = new Map();
        let stops = 0;
        let station = 0;
        let gaps = 0;
        let noSub = 0;
        const gapSamples = [];
        const stopUids = new Set();
        for (const r of rows) {
            if (!r.SubRouteUID) {
                noSub++;
            }
            const k = `${r.SubRouteUID ?? r.RouteUID}|${r.Direction}`;
            cnt.set(k, (cnt.get(k) || 0) + 1);
            const seq = (r.Stops || []).map((s) => s.StopSequence);
            if (seq.some((s, i) => s !== i + 1)) {
                gaps++;
                if (gapSamples.length < 3) {
                    const at = seq.findIndex((x, i) => x !== i + 1);
                    gapSamples.push(`${r.SubRouteUID}/${r.Direction} 第 ${at + 1} 站起：${seq.slice(Math.max(0, at - 2), at + 4).join(',')}（${seq.length} 站，最大序號 ${Math.max(...seq)}）`);
                }
            }
            for (const s of r.Stops || []) {
                stops++;
                station += s.StationID ? 1 : 0;
                stopUids.add(s.StopUID);
            }
        }
        const dup = [...cnt.values()].filter((n) => n > 1).length;
        md.push(`- ${code}：${rows.length} 筆（沒有 SubRouteUID ${noSub}），重複的 SubRouteUID＋Direction ${dup} 組，序號不是 1..n 的 ${gaps} 筆，`
            + `站牌 ${stops}（StationID 有填 ${(station * 100 / Math.max(1, stops)).toFixed(1)}%，不同 StopUID ${stopUids.size}）`
            + (gapSamples.length ? `；例：${gapSamples.join('；')}` : ''));
    }
    const stopTpe = readRaw(opt.out, 'q15.TPE.Stop');
    if (stopTpe) {
        md.push(`- 臺北 Stop：${stopTpe.length} 筆`);
    }

    // Q10、Q13
    h('Q10、Q13 Schedule');
    for (const [code, rows] of Object.entries(byApi.Schedule)) {
        let tt = 0;
        let fq = 0;
        let special = 0;
        const days = new Map();
        const stLen = [];
        let both = 0;
        let neither = 0;
        for (const r of rows) {
            both += r.Timetables?.length && r.Frequencys?.length ? 1 : 0;
            neither += !r.Timetables?.length && !r.Frequencys?.length ? 1 : 0;
            for (const t of r.Timetables || []) {
                tt++;
                stLen.push((t.StopTimes || []).length);
                special += t.SpecialDays ? 1 : 0;
                const k = JSON.stringify(t.ServiceDay ?? null);
                days.set(k, (days.get(k) || 0) + 1);
            }
            for (const f of r.Frequencys || []) {
                fq++;
                const k = JSON.stringify(f.ServiceDay ?? null);
                days.set(k, (days.get(k) || 0) + 1);
            }
        }
        const wk = (k) => {
            const o = JSON.parse(k);
            return o ? ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'].map((d) => o[d] ? d[0] + d[1] : '').join('') || '無' : 'null';
        };
        const top3 = [...days.entries()].sort((a, b) => b[1] - a[1]).slice(0, 4).map(([k, n]) => `${wk(k)}×${n}`).join('、');
        stLen.sort((a, b) => a - b);
        const one = stLen.filter((n) => n === 1).length;
        md.push(`- ${code}：${rows.length} 筆（班次與班距都有 ${both}、都沒有 ${neither}），班次 ${tt}（每班站數 ${stLen[0] ?? '—'}～${stLen[stLen.length - 1] ?? '—'}，`
            + `中位數 ${stLen[stLen.length >> 1] ?? '—'}，只有 1 站的 ${tt ? (one * 100 / tt).toFixed(0) : 0}%；帶 SpecialDays ${special}）、班距 ${fq}；`
            + `ServiceDay 樣式 ${days.size} 種，最多的：${top3}`);
    }

    // Q11、Q12
    h('Q11、Q12 RouteFare');
    for (const [code, rows] of Object.entries(byApi.RouteFare)) {
        const types = new Map();
        let neg = 0;
        let zero = 0;
        const walk = (v) => {
            if (Array.isArray(v)) {
                v.forEach(walk);
            } else if (v && typeof v === 'object') {
                for (const [k, x] of Object.entries(v)) {
                    if (k === 'Price') {
                        neg += x === -1 ? 1 : 0;
                        zero += x === 0 ? 1 : 0;
                    }
                    walk(x);
                }
            }
        };
        const parts = new Map();
        const cls = new Set();
        const tkt = new Set();
        let all = 0;
        let free = 0;
        for (const r of rows) {
            types.set(r.FarePricingType, (types.get(r.FarePricingType) || 0) + 1);
            walk(r);
            all += r.IsForAllSubRoutes ? 1 : 0;
            free += r.IsFreeBus ? 1 : 0;
            for (const k of ['SectionFares', 'ODFares', 'StageFares']) {
                if (r[k]?.length) {
                    parts.set(k, (parts.get(k) || 0) + 1);
                }
            }
            JSON.stringify(r, (k, v) => {
                if (k === 'FareClass') {
                    cls.add(v);
                }
                if (k === 'TicketType') {
                    tkt.add(v);
                }
                return v;
            });
        }
        md.push(`- ${code}：${rows.length} 筆，FarePricingType ${[...types.entries()].map(([k, n]) => `${k}×${n}`).join('、')}`
            + `（${[...parts.entries()].map(([k, n]) => `${k}×${n}`).join('、')}）；IsForAllSubRoutes ${all}、IsFreeBus ${free}；`
            + `Price -1 有 ${neg}、0 有 ${zero}；TicketType ${[...tkt].sort().join(',')}；FareClass ${[...cls].sort().join(',')}`);
    }
    const fareTypes = new Map();
    for (const [code, rows] of Object.entries(byApi.RouteFare)) {
        for (const r of rows) {
            if (!fareTypes.has(r.FarePricingType)) {
                fareTypes.set(r.FarePricingType, { code, r });
            }
        }
    }
    for (const [t, { code, r }] of fareTypes) {
        md.push('', `FarePricingType ${t} 範例（${code} RouteID ${r.RouteID} ${typeof r.RouteName === 'string' ? r.RouteName : zh(r.RouteName || {})}，前 1500 字）：`, '```json', JSON.stringify(r).slice(0, 1500), '```');
    }

    fs.writeFileSync(path.join(opt.out, 'report.md'), md.join('\n') + '\n');
    log('報告：' + path.join(opt.out, 'report.md'));
}

// ------------------------------------------------------------------

async function main() {
    const { pos, opt } = parseArgs(process.argv);
    const cmd = pos.shift();
    if (!opt.out || !['fetch', 'analyze'].includes(cmd)) {
        log('用法：TDX_BASE=<本站> node verify.mjs fetch <q4|q1|q2|q3|q1s|q15 …> --out=DIR；node verify.mjs analyze --out=DIR');
        process.exit(2);
    }
    opt.out = path.resolve(opt.out);
    opt.base = opt.base || process.env.TDX_BASE || '';
    opt.origin = opt.origin || opt.base.replace(/\/+$/, '');
    opt.gap = Number(opt.gap || 20);
    fs.mkdirSync(opt.out, { recursive: true });
    if (cmd === 'fetch') {
        await cmdFetch(pos, opt);
    } else {
        cmdAnalyze(opt);
    }
}

main().catch((e) => {
    log('錯誤：' + e.message);
    process.exit(1);
});
