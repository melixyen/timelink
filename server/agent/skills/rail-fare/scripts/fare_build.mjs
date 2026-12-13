#!/usr/bin/env node
/**
 * 軌道票價離線資料：經由本站的 /api/（TDX 轉發）下載各系統的起迄站票價，拆解、驗證後封裝成
 * server/libs/txapi/data/rail_fare.json（受版控；格式見同目錄的 rail_fare.md，維護流程見 ../SKILL.md）。
 *
 *   node fare_build.mjs [all]      下載＋封裝（預設）
 *   node fare_build.mjs fetch      只下載原始檔到暫存目錄
 *   node fare_build.mjs build      只用暫存目錄裡的原始檔封裝
 *
 * 選項：
 *   --base=URL       本站網址，預設環境變數 TDX_BASE（必填，不寫進任何檔案）
 *   --origin=URL     送給 /api/ 的 Origin 標頭（要在本站的 ALLOWED_ORIGINS 內），預設與 --base 相同
 *   --tmp=DIR        原始檔的暫存目錄，預設 <系統暫存目錄>/timelink-rail-fare
 *   --out=FILE       產物，預設 server/libs/txapi/data/rail_fare.json
 *   --only=TRA,THSR  只處理這些系統（fetch 用；build 一律需要全部的原始檔）
 *   --refetch        暫存目錄已有原始檔也重新下載
 *   --interval=N     兩次下載之間至少隔幾秒，預設 21（本站呼叫 TDX 每分鐘最多 3 次）
 *   --keep           成功後保留暫存目錄（預設刪除）
 *
 * 只用 Node.js 內建模組（不裝套件）。原始檔只放暫存目錄：封裝成功就刪除；失敗時保留，再執行一次會接著用，不重複下載。
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const DEFAULT_OUT = path.resolve(HERE, '../../../../libs/txapi/data/rail_fare.json');

// ------------------------------------------------------------------
// 要下載的系統（TDX 路徑）；optional：TDX 沒有資料時略過，不算失敗

const SYSTEMS = [
    { sys: 'TRA', path: '/api/basic/v3/Rail/TRA/ODFare', kind: 'tra' },
    { sys: 'THSR', path: '/api/basic/v2/Rail/THSR/ODFare', kind: 'thsr' },
    { sys: 'TRTC', path: '/api/basic/v2/Rail/Metro/ODFare/TRTC', kind: 'metro' },
    { sys: 'NTMC', path: '/api/basic/v2/Rail/Metro/ODFare/NTMC', kind: 'metro' },
    { sys: 'KRTC', path: '/api/basic/v2/Rail/Metro/ODFare/KRTC', kind: 'metro' },
    { sys: 'KLRT', path: '/api/basic/v2/Rail/Metro/ODFare/KLRT', kind: 'metro' },
    { sys: 'TYMC', path: '/api/basic/v2/Rail/Metro/ODFare/TYMC', kind: 'metro' },
    { sys: 'TMRT', path: '/api/basic/v2/Rail/Metro/ODFare/TMRT', kind: 'metro' },
    { sys: 'NTDLRT', path: '/api/basic/v2/Rail/Metro/ODFare/NTDLRT', kind: 'metro' },
    { sys: 'NTALRT', path: '/api/basic/v2/Rail/Metro/ODFare/NTALRT', kind: 'metro', optional: true },
    { sys: 'TRTCMG', path: '/api/basic/v2/Rail/Metro/ODFare/TRTCMG', kind: 'metro' },
    { sys: 'AFR', path: '/api/basic/v3/Rail/AFR/ODFare', kind: 'afr' },
];

// 2026-12-13 經由本站 /api/ 實際下載的 TDX 筆數（參考用：不同時只警告，新站、票價改版時筆數本來就可能變）
const REFERENCE_COUNTS = { TRA: 1034100, THSR: 132, TRTC: 14884, NTMC: 340, KRTC: 1480, KLRT: 1406, TYMC: 462, TMRT: 306, NTDLRT: 196, NTALRT: 81, TRTCMG: 16, AFR: 426 };

// 只收全票：TicketType 1（一般票／單程）、FareClass 1（成人）
const TICKET_TYPE = 1;
const FARE_CLASS = 1;

// 臺鐵車種（TDX TrainType／時刻表 TrainTypeCode）→ 票價等級。11（EMU3000）不在 Swagger 的列舉裡，但 TDX 資料有，
// 依 Melix 2026-12 的決定歸自強（E）；同一等級各車種價格不同時封裝會停下來，所以合併有逐筆驗證。
// 騰雲座艙（商務座）另列 E2，只有 TDX 給了艙等 2 的價格才有（2026-12 的資料沒有，全部是艙等 1）
const TRA_TIER_OF = { 1: 'E', 2: 'E', 3: 'E', 11: 'E', 4: 'C', 5: 'L', 6: 'L', 10: 'L', 7: 'O' };
const TIER_NAMES = {
    TRA: { E: '自強（含太魯閣、普悠瑪、EMU3000）', E2: '自強商務座（EMU3000 騰雲座艙）', C: '莒光', L: '區間（含復興、區間快）', O: '普快' },
    THSR: { 1: '標準座', 2: '商務座', 3: '自由座' },
    TYMC: { 0: '不分車種', 1: '普通車', 2: '直達車' },
    // 阿里山林業鐵路：TDX /v3/Rail/AFR/TrainType 的車種（票價只有中興號、阿里山號、祝山線有資料）
    AFR: { 1: '中興號', 2: '區間', 3: '主題式列車', 5: '阿里山號', 6: '祝客', 7: '祝客（祝山線）', 8: '檜木車廂' },
    '*': { 0: '不分車種' },
};
const CABIN_SUFFIX = { 1: '', 2: '2', 3: '3' };   // 臺鐵的艙等：1 標準座（不加後綴）、2 商務座、3 自由座

// ------------------------------------------------------------------
// 參數

function parseArgs(argv) {
    const opt = { cmd: 'all' };
    for (const a of argv) {
        const m = /^--([a-z-]+)(?:=(.*))?$/.exec(a);
        if (m) {
            opt[m[1]] = m[2] === undefined ? true : m[2];
        } else if (['all', 'fetch', 'build'].includes(a)) {
            opt.cmd = a;
        } else {
            fail(`不認得的參數：${a}`, 2);
        }
    }
    return opt;
}

function log(...a) {
    process.stderr.write(a.join(' ') + '\n');
}

class FareError extends Error {}

function fail(msg, code = 1) {
    log('錯誤：' + msg);
    process.exit(code);
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ------------------------------------------------------------------
// 下載（經由本站 /api/）

function rawFile(tmp, sys) {
    return path.join(tmp, sys + '.raw');
}

async function fetchOne(s, opt, tmp) {
    const url = opt.base.replace(/\/+$/, '') + s.path + '?$format=JSON';
    const file = rawFile(tmp, s.sys);
    const part = file + '.part';
    for (let attempt = 0; attempt < 2; attempt++) {
        const t0 = Date.now();
        let res;
        try {
            res = await fetch(url, { headers: { Origin: opt.origin, Accept: 'application/json', 'Accept-Encoding': 'gzip' } });
        } catch (e) {
            throw new FareError(`${s.sys}：連不到本站（${e.message}）`);
        }
        if (res.status === 429 && attempt === 0) {
            const wait = Math.max(1, parseInt(res.headers.get('retry-after') || '60', 10));
            log(`  ${s.sys}：429，${wait} 秒後重試`);
            await res.body?.cancel();
            await sleep(wait * 1000);
            continue;
        }
        if (res.status !== 200) {
            const body = (await res.text()).slice(0, 300);
            if (s.optional) {
                log(`  ${s.sys}：HTTP ${res.status}，略過（選配系統）${body ? '：' + body : ''}`);
                return { sys: s.sys, skipped: true, status: res.status };
            }
            throw new FareError(`${s.sys}：HTTP ${res.status} ${body}`);
        }
        // fetch 會自動解開 Content-Encoding: gzip；臺鐵整包是 .json.gz 附件，本體仍是 gzip，原樣存下（build 時再判斷）
        await pipeline(Readable.fromWeb(res.body), fs.createWriteStream(part));
        fs.renameSync(part, file);
        const size = fs.statSync(file).size;
        log(`  ${s.sys}：${(size / 1048576).toFixed(1)} MB，${((Date.now() - t0) / 1000).toFixed(1)} 秒` +
            `（X-Proxy-Cache: ${res.headers.get('x-proxy-cache') || '-'}）`);
        return { sys: s.sys, size };
    }
    throw new FareError(`${s.sys}：重試後仍被限流`);
}

async function fetchAll(opt, tmp) {
    if (!opt.base) {
        throw new FareError('沒有本站網址：設環境變數 TDX_BASE 或加 --base=URL');
    }
    opt.origin = opt.origin || new URL(opt.base).origin;
    const only = opt.only ? new Set(String(opt.only).split(',').map((x) => x.trim().toUpperCase())) : null;
    const interval = Math.max(0, Number(opt.interval ?? 21)) * 1000;
    fs.mkdirSync(tmp, { recursive: true });
    const out = [];
    let last = 0;
    for (const s of SYSTEMS) {
        if (only && !only.has(s.sys)) {
            continue;
        }
        if (!opt.refetch && fs.existsSync(rawFile(tmp, s.sys))) {
            log(`  ${s.sys}：暫存目錄已有原始檔，不重新下載（--refetch 可重抓）`);
            continue;
        }
        const wait = last + interval - Date.now();
        if (last && wait > 0) {
            await sleep(wait);
        }
        last = Date.now();
        out.push(await fetchOne(s, opt, tmp));
    }
    return out;
}

// ------------------------------------------------------------------
// 串流拆解：不把整包載入記憶體。最外層陣列（v2 是整份、臺鐵 v3 是 ODFares）裡的每個物件逐筆 JSON.parse，
// 陣列以外的部分（臺鐵的 UpdateTime、EffectiveDate、SrcVersion…）留成外框另外解析

async function readRecords(file, onRecord) {
    try {
        return await readRecordsStream(file, onRecord);
    } catch (e) {
        if (e instanceof FareError) throw e;
        throw new FareError(`${path.basename(file)}：讀取或解析失敗（${e.message}），原始檔可能不完整，用 --refetch 重新下載`);
    }
}

async function readRecordsStream(file, onRecord) {
    const fd = fs.openSync(file, 'r');
    const head = Buffer.alloc(2);
    fs.readSync(fd, head, 0, 2, 0);
    fs.closeSync(fd);
    let stream = fs.createReadStream(file);
    if (head[0] === 0x1f && head[1] === 0x8b) {
        stream = stream.pipe(zlib.createGunzip());
    }
    stream.setEncoding('utf8');

    let skeleton = '';      // 紀錄陣列以外的內容
    let carry = '';         // 跨 chunk 的未完成紀錄
    let depth = 0;          // 目前的巢狀深度（{ 與 [）
    let arrDepth = -1;      // 紀錄陣列所在深度（找到第一個 [ 之前為 -1）
    let inStr = false;
    let esc = false;
    let count = 0;

    for await (const chunk of stream) {
        const buf = carry + chunk;
        let i = carry.length;
        let recStart = carry.length ? 0 : -1;
        let skelFrom = recStart === -1 && arrDepth < 0 ? 0 : -1;   // 紀錄陣列之前（-1）與之後（-2）都是外框
        for (; i < buf.length; i++) {
            const c = buf.charCodeAt(i);
            if (inStr) {
                if (esc) {
                    esc = false;
                } else if (c === 92) {   // \
                    esc = true;
                } else if (c === 34) {   // "
                    inStr = false;
                }
                continue;
            }
            if (c === 34) {
                inStr = true;
            } else if (c === 123 || c === 91) {   // { [
                if (c === 91 && arrDepth === -1) {
                    arrDepth = depth + 1;
                    if (skelFrom !== -1) {
                        skeleton += buf.slice(skelFrom, i + 1);   // 含這個 [
                        skelFrom = -1;
                    }
                } else if (arrDepth !== -1 && depth === arrDepth && recStart === -1) {
                    if (c !== 123) {
                        throw new FareError(`${path.basename(file)}：紀錄陣列裡出現非物件`);
                    }
                    recStart = i;
                }
                depth++;
            } else if (c === 125 || c === 93) {   // } ]
                depth--;
                if (arrDepth !== -1 && depth === arrDepth && recStart !== -1 && c === 125) {
                    onRecord(JSON.parse(buf.slice(recStart, i + 1)));
                    count++;
                    recStart = -1;
                } else if (arrDepth !== -1 && depth === arrDepth - 1 && c === 93) {
                    arrDepth = -2;    // 紀錄陣列結束，之後都是外框
                    skelFrom = i;
                }
            }
        }
        if (skelFrom !== -1) {
            skeleton += buf.slice(skelFrom);
        }
        carry = recStart !== -1 ? buf.slice(recStart) : '';
    }
    if (carry || depth !== 0 || inStr) {
        throw new FareError(`${path.basename(file)}：JSON 不完整（檔案被截斷？）`);
    }
    let frame = null;
    try {
        frame = JSON.parse(skeleton);
    } catch {
        throw new FareError(`${path.basename(file)}：外框不是 JSON`);
    }
    return { count, frame: Array.isArray(frame) ? {} : frame };
}

// ------------------------------------------------------------------
// 正規化：每個系統得到 pairs = Map(o → Map(d → {key: price}))

function addPrice(store, o, d, key, price, where) {
    if (!Number.isFinite(price)) {
        throw new FareError(`${where}：價格不是數字（${price}）`);
    }
    let row = store.get(o);
    if (!row) {
        store.set(o, (row = new Map()));
    }
    let cell = row.get(d);
    if (!cell) {
        row.set(d, (cell = {}));
    }
    if (key in cell && cell[key] !== price) {
        throw new FareError(`${where}：${o}→${d} 的 ${key} 有兩種價格（${cell[key]}、${price}），不取其一，請人工確認`);
    }
    cell[key] = price;
}

function wantFare(f) {
    return Number(f.TicketType) === TICKET_TYPE && Number(f.FareClass) === FARE_CLASS;
}

function needIds(r, where) {
    if (typeof r.OriginStationID !== 'string' || typeof r.DestinationStationID !== 'string' || !Array.isArray(r.Fares)) {
        throw new FareError(`${where}：紀錄缺少 OriginStationID／DestinationStationID／Fares`);
    }
}

/** 臺鐵 Direction：0／1，或「順行」「逆行」字串 */
function traDirection(v) {
    if (v === 0 || v === '0' || v === '順行') return 0;
    if (v === 1 || v === '1' || v === '逆行') return 1;
    return null;
}

async function normalizeTRA(file) {
    // 先收齊兩個方向，再每組起迄只留距離短的方向
    const byPair = new Map();   // "o|d" → {0: {dist, fares: [[key, price, trainType]]}, 1: …}
    const unknownTypes = new Set();
    const cabins = new Set();
    let same = 0;
    const { count, frame } = await readRecords(file, (r) => {
        needIds(r, 'TRA');
        if (r.OriginStationID === r.DestinationStationID) {   // 同一站（臺鐵是環島票）不收
            same++;
            return;
        }
        const dir = traDirection(r.Direction);
        if (dir === null) {
            throw new FareError(`TRA：不認得的 Direction（${JSON.stringify(r.Direction)}）`);
        }
        const tt = Number(r.TrainType);
        const tier = TRA_TIER_OF[tt];
        if (tier === undefined) {
            unknownTypes.add(String(r.TrainType));
            return;
        }
        const k = r.OriginStationID + '|' + r.DestinationStationID;
        let p = byPair.get(k);
        if (!p) {
            byPair.set(k, (p = {}));
        }
        const side = p[dir] || (p[dir] = { dist: Number(r.TravelDistance), fares: [] });
        if (Number(r.TravelDistance) !== side.dist) {
            throw new FareError(`TRA：${k} 方向 ${dir} 的 TravelDistance 不一致（${side.dist}、${r.TravelDistance}）`);
        }
        for (const f of r.Fares) {
            if (!wantFare(f)) continue;
            const cabin = Number(f.CabinClass ?? 1) || 1;
            if (!(cabin in CABIN_SUFFIX)) {
                throw new FareError(`TRA：不認得的 CabinClass（${f.CabinClass}）`);
            }
            cabins.add(cabin);
            side.fares.push([tier + CABIN_SUFFIX[cabin], Number(f.Price), tt]);
        }
    });
    if (unknownTypes.size) {
        throw new FareError(`TRA：票價資料有對照表沒有的車種 ${[...unknownTypes].join('、')}，請先在 TRA_TIER_OF 補上（附官方依據）`);
    }
    const store = new Map();
    const equal = [];
    let dropped = 0;
    for (const [k, p] of byPair) {
        const [o, d] = k.split('|');
        let side = p[0] || p[1];
        if (p[0] && p[1]) {
            if (p[0].dist === p[1].dist) {
                equal.push(`${o}→${d}（${p[0].dist} km）`);
                continue;
            }
            side = p[0].dist < p[1].dist ? p[0] : p[1];
            dropped++;
        }
        for (const [key, price, tt] of side.fares) {
            addPrice(store, o, d, key, price, `TRA 車種 ${tt}`);
        }
    }
    if (equal.length) {
        throw new FareError(`TRA：${equal.length} 組起迄兩個方向距離相同，無法判斷短的一側，請人工確認：${equal.slice(0, 10).join('、')}${equal.length > 10 ? '…' : ''}`);
    }
    return { store, count, frame, notes: { droppedLongSide: dropped, sameStationSkipped: same, cabins: [...cabins].sort() } };
}

async function normalizeTHSR(file) {
    const store = new Map();
    let same = 0;
    const { count, frame } = await readRecords(file, (r) => {
        needIds(r, 'THSR');
        if (r.OriginStationID === r.DestinationStationID) {
            same++;
            return;
        }
        for (const f of r.Fares) {
            if (!wantFare(f)) continue;
            addPrice(store, r.OriginStationID, r.DestinationStationID, String(Number(f.CabinClass ?? 1)), Number(f.Price), 'THSR');
        }
    });
    return { store, count, frame, notes: same ? { sameStationSkipped: same } : {} };
}

/** 阿里山林業鐵路（v3，外框同臺鐵）：等級＝TDX 的車種代碼（價格依車種不同，艙等跟著車種，不另分）；Direction 都是 0，起迄兩個順序各一筆 */
async function normalizeAFR(file) {
    const store = new Map();
    let same = 0;
    const { count, frame } = await readRecords(file, (r) => {
        needIds(r, 'AFR');
        if (r.OriginStationID === r.DestinationStationID) {
            same++;
            return;
        }
        const tier = String(Number(r.TrainType));
        if (tier === 'NaN') {
            throw new FareError(`AFR：不認得的 TrainType（${JSON.stringify(r.TrainType)}）`);
        }
        for (const f of r.Fares) {
            if (!wantFare(f)) continue;
            addPrice(store, r.OriginStationID, r.DestinationStationID, tier, Number(f.Price), `AFR 車種 ${tier}`);
        }
    });
    return { store, count, frame, notes: same ? { sameStationSkipped: same } : {} };
}

async function normalizeMetro(file, sys) {
    const store = new Map();
    const citizens = new Set();
    let same = 0;
    const { count, frame } = await readRecords(file, (r) => {
        needIds(r, sys);
        if (r.OriginStationID === r.DestinationStationID) {   // 同站進出不收
            same++;
            return;
        }
        const tier = String(Number(r.TrainType ?? 0) || 0);
        for (const f of r.Fares) {
            if (!wantFare(f)) continue;
            const cz = f.CitizenCode ? String(f.CitizenCode) : '';
            if (cz) citizens.add(cz);
            addPrice(store, r.OriginStationID, r.DestinationStationID, tier + (cz ? '|' + cz : ''), Number(f.Price), sys);
        }
    });
    return { store, count, frame, notes: { ...(same ? { sameStationSkipped: same } : {}), ...(citizens.size ? { citizenCodes: [...citizens].sort() } : {}) } };
}

// ------------------------------------------------------------------
// 封裝：stations（排序）、keys（排序）、tuples（去重的價格組，與 keys 等長，沒有值為 null）、matrix（tuples 索引，沒有為 -1）

function pack(store) {
    const ids = new Set();
    const keySet = new Set();
    for (const [o, row] of store) {
        ids.add(o);
        for (const [d, cell] of row) {
            ids.add(d);
            Object.keys(cell).forEach((k) => keySet.add(k));
        }
    }
    const stations = [...ids].sort();
    const keys = [...keySet].sort();
    const tuples = [];
    const tupleIdx = new Map();
    const matrix = stations.map((o) => stations.map((d) => {
        const cell = store.get(o)?.get(d);
        if (!cell) return -1;
        const t = keys.map((k) => (k in cell ? cell[k] : null));
        const sig = t.join(',');
        if (!tupleIdx.has(sig)) {
            tupleIdx.set(sig, tuples.length);
            tuples.push(t);
        }
        return tupleIdx.get(sig);
    }));
    return { stations, keys, tuples, matrix };
}

/** 任兩站（不分方向）的覆蓋情形：兩個方向都沒有、只有一個方向（查詢時用反向補）、兩個方向價格不同 */
function coverage(p) {
    let none = 0;
    let oneWay = 0;
    let asym = 0;
    const n = p.stations.length;
    for (let i = 0; i < n; i++) {
        for (let j = i + 1; j < n; j++) {
            const a = p.matrix[i][j];
            const b = p.matrix[j][i];
            if (a < 0 && b < 0) none++;
            else if (a < 0 || b < 0) oneWay++;
            else if (a !== b) asym++;
        }
    }
    return { none, oneWay, asym };
}

function frameMeta(frame) {
    const out = {};
    for (const k of ['UpdateTime', 'SrcUpdateTime', 'EffectiveDate', 'ExpireDate', 'SrcVersion']) {
        if (frame && frame[k] !== undefined && frame[k] !== null && frame[k] !== '') out[k] = frame[k];
    }
    return out;
}

/** 輸出：矩陣每個起站一行（git diff 看得出哪些起站變了），其他部分不縮排；不寫產生時間，同樣的資料輸出完全相同 */
function serialize(meta, systems) {
    const j = (v) => JSON.stringify(v);
    const parts = ['{"meta":' + j(meta)];
    for (const [sys, p] of systems) {
        parts.push(`${j(sys)}:{"stations":${j(p.stations)},"keys":${j(p.keys)},"tuples":${j(p.tuples)},"matrix":[\n` +
            p.matrix.map((row) => j(row)).join(',\n') + '\n]}');
    }
    return parts.join(',\n') + '\n}\n';
}

/** 與現有產物比較：每個系統新增、刪除、改價的起迄組數 */
function diffReport(oldData, systems) {
    const lines = [];
    for (const [sys, p] of systems) {
        const o = oldData?.[sys];
        if (!o) {
            lines.push(`  ${sys}：新系統`);
            continue;
        }
        const cell = (d, a, b) => {
            const ia = d.stations.indexOf(a);
            const ib = d.stations.indexOf(b);
            const t = ia < 0 || ib < 0 ? -1 : d.matrix[ia][ib];
            return t < 0 ? null : Object.fromEntries(d.keys.map((k, i) => [k, d.tuples[t][i]]).filter((x) => x[1] !== null));
        };
        let added = 0;
        let removed = 0;
        let changed = 0;
        const all = [...new Set([...o.stations, ...p.stations])];
        for (const a of all) {
            for (const b of all) {
                const x = cell(o, a, b);
                const y = cell(p, a, b);
                if (!x && y) added++;
                else if (x && !y) removed++;
                else if (x && y && JSON.stringify(x) !== JSON.stringify(y)) changed++;
            }
        }
        lines.push(`  ${sys}：${added + removed + changed === 0 ? '沒有變動' : `新增 ${added}、刪除 ${removed}、改價 ${changed} 組起迄`}`);
    }
    for (const sys of Object.keys(oldData || {})) {
        if (sys !== 'meta' && !systems.has(sys)) lines.push(`  ${sys}：這次沒有資料（產物裡會被移除）`);
    }
    return lines.join('\n');
}

async function buildAll(opt, tmp) {
    const systems = new Map();
    const meta = {
        format: 1,
        source: 'TDX 運輸資料流通服務平臺（經由本站 /api/ 取得）',
        fare: '全票：TicketType 1（一般票／單程）、FareClass 1（成人）',
        tierOf: { TRA: TRA_TIER_OF },
        tierNames: {},
        systems: {},
    };
    for (const s of SYSTEMS) {
        const file = rawFile(tmp, s.sys);
        if (!fs.existsSync(file)) {
            if (s.optional) {
                log(`  ${s.sys}：沒有原始檔，略過（選配系統）`);
                continue;
            }
            throw new FareError(`${s.sys}：暫存目錄沒有原始檔（${file}），先執行 fetch`);
        }
        const t0 = Date.now();
        const r = s.kind === 'tra' ? await normalizeTRA(file) : s.kind === 'thsr' ? await normalizeTHSR(file)
            : s.kind === 'afr' ? await normalizeAFR(file) : await normalizeMetro(file, s.sys);
        if (r.store.size === 0) {
            if (s.optional) {
                log(`  ${s.sys}：TDX 沒有票價資料，略過（選配系統）`);
                continue;
            }
            throw new FareError(`${s.sys}：沒有任何全票票價`);
        }
        const p = pack(r.store);
        systems.set(s.sys, p);
        const pairs = p.matrix.reduce((n, row) => n + row.filter((x) => x >= 0).length, 0);
        meta.systems[s.sys] = { ...frameMeta(r.frame), records: r.count, pairs };
        const names = TIER_NAMES[s.sys] || TIER_NAMES['*'];
        meta.tierNames[s.sys] = Object.fromEntries(p.keys.map((k) => [k, names[k.split('|')[0]] ?? k]));
        const cov = coverage(p);
        const ref = REFERENCE_COUNTS[s.sys];
        log(`  ${s.sys}：${r.count} 筆 → ${p.stations.length} 站、${pairs} 組起迄、${p.tuples.length} 種價格組、keys ${p.keys.join(' ')}` +
            `（${((Date.now() - t0) / 1000).toFixed(1)} 秒）` +
            `；任兩站：兩向都沒有 ${cov.none}、只有單向 ${cov.oneWay}、兩向價格不同 ${cov.asym}` +
            (ref !== undefined && ref !== r.count ? `　⚠ 參考筆數 ${ref}，請確認是否被截斷` : '') +
            (Object.keys(r.notes).length ? '　' + JSON.stringify(r.notes) : ''));
    }
    const text = serialize(meta, systems);
    const out = opt.out ? path.resolve(opt.out) : DEFAULT_OUT;
    let oldData = null;
    if (fs.existsSync(out)) {
        try {
            oldData = JSON.parse(fs.readFileSync(out, 'utf8'));
        } catch {
            oldData = null;
        }
    }
    JSON.parse(text);   // 自我檢查
    fs.mkdirSync(path.dirname(out), { recursive: true });
    fs.writeFileSync(out + '.tmp', text);
    fs.renameSync(out + '.tmp', out);
    log(`寫入 ${out}：${(Buffer.byteLength(text) / 1024).toFixed(1)} KB（gzip ${(zlib.gzipSync(text).length / 1024).toFixed(1)} KB）`);
    log('與上一版比較：\n' + diffReport(oldData, systems));
    return { out, bytes: Buffer.byteLength(text), systems: Object.fromEntries([...systems].map(([k, p]) => [k, p.stations.length])) };
}

// ------------------------------------------------------------------

async function main() {
    const opt = parseArgs(process.argv.slice(2));
    opt.base = opt.base || process.env.TDX_BASE || '';
    const tmp = path.resolve(opt.tmp || path.join(os.tmpdir(), 'timelink-rail-fare'));
    log(`暫存目錄：${tmp}`);
    const summary = { ok: true, cmd: opt.cmd };
    try {
        if (opt.cmd === 'fetch' || opt.cmd === 'all') {
            log('下載：');
            summary.fetched = await fetchAll(opt, tmp);
        }
        if (opt.cmd === 'build' || opt.cmd === 'all') {
            log('封裝：');
            summary.build = await buildAll(opt, tmp);
            if (!opt.keep) {
                fs.rmSync(tmp, { recursive: true, force: true });
                log('已刪除暫存目錄');
            }
        }
    } catch (e) {
        if (!(e instanceof FareError)) throw e;
        log('錯誤：' + e.message);
        log(`原始檔保留在 ${tmp}（修正後再執行會接著用，不重複下載；不需要時直接刪除這個目錄）`);
        summary.ok = false;
        summary.error = e.message;
    }
    process.stdout.write(JSON.stringify(summary) + '\n');
    process.exit(summary.ok ? 0 : 1);
}

main();
