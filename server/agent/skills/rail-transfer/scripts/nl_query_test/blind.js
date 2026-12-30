// 盲測：讓一個沒看過程式與測試答案的 agent，只讀 /llms-full.txt（查詢指引＋代碼表），把 tests/nl_cases.json 的句子換成查詢網址，再評分。
//
//   node blind.js prepare <資料夾> [http://127.0.0.1:8099]
//       寫出 guide.txt（/llms-full.txt）、sentences.txt（編號＋原文，不含答案）、context.txt（今天的台灣日期、星期、現在時刻）
//       與 task.md（給盲測 agent 的說明）。只把這個資料夾交給盲測 agent
//   node blind.js score <答案.jsonl> [http://127.0.0.1:8099] [--only=1,2]
//       答案每行 {"id": 編號, "url": "/txapi/..."（地標找不到合適的車站時 null）, "on_empty": "/txapi/..."（選填：0 筆時的第二次查詢）, "note": "..."（選填）}
//       只評組出的參數，不呼叫查詢 API、不看查詢結果（結果對不對是路由回歸測試的事）。兩件事都對才算通過，否則失敗（結束碼 1）：
//       (1) 合法：參數名稱、格式、互斥組合、站碼與路線代碼在代碼表（照 API 自己的參數規格）
//       (2) 符合語意：功能（func）、站碼（在可接受的清單裡）、每個意圖參數（日期、時刻、by、extra、sort…）與預期相同、
//           journeys 帶 stops=0、direct 帶時段時有「0 筆時不帶時段再查一次」。只有明確列出的等價寫法例外：不帶 date＝今天、
//           說的時刻今天已過＝明天（剛過不到一小時兩天都算對）、時刻表（timetable、direct）今天明天都算對、
//           沒有 by 時 start=T 與 search_time=T 互通、app_train/stops 的 date 選填、
//           案例列出的其他可接受功能（只比站碼與日期；用 journeys 查直達要帶 max_transfers=0）
//       只說城市（種類 city）、地標（land）的站：LLM 自己判斷用哪一站，只要合法；地標判斷沒有合適的車站（url 為 null）也算對
//       日期換算用答題當時的時間（答案同資料夾的 context.txt）。站台（預設本機）只用來讀指引、代碼表與 API 的參數規格
const fs = require('fs');
const path = require('path');
const T = require('./common.js');

const TASK = `# 盲測任務

你是線上 AI agent，替使用者把自然語言的交通查詢換成 TimeLink 的查詢網址。

- 只能讀這個資料夾裡的 \`guide.txt\`（網站給 AI agent 的查詢指引與車站、路線代碼表）、\`context.txt\`（現在的日期時間）、
  \`sentences.txt\`（使用者的問題）。不要讀其他檔案、不要上網、不要呼叫 API，全部依 guide.txt 判斷
- 每句輸出一行 JSON（JSON Lines），寫到這個資料夾的 \`answers.jsonl\`：
  \`{"id": 編號, "url": "/txapi/...?...", "on_empty": "/txapi/...?..."（選填）, "note": "簡短說明你的判斷（選填）"}\`
  - \`url\`：你會呼叫的第一個查詢網址（路徑從 \`/txapi/\` 開始，參數照指引）
  - \`on_empty\`：指引要求「查不到（0 筆）時再查一次」的情況才寫，寫那個第二次的網址
  - 一句只輸出一行；需要先問使用者才能確定的，照你的最佳判斷組網址，並在 note 說明
  - 地標、景點判斷沒有合適的查法時，\`url\` 寫 null，在 note 寫你會怎麼問使用者
- 站名一律自己讀代碼表判斷，外文、俗稱也要換成最合適的車站代碼；地標、景點照指引處理
`;

async function prepare(folder) {
    fs.mkdirSync(folder, { recursive: true });
    const guide = await T.getText('/llms-full.txt');
    fs.writeFileSync(path.join(folder, 'guide.txt'), guide);
    fs.writeFileSync(path.join(folder, 'sentences.txt'), T.C.map((c) => `${c.id}\t${c.text}\n`).join(''));
    const t = T.twNow();
    const hm = t.toISOString().slice(11, 16);
    fs.writeFileSync(path.join(folder, 'context.txt'), `現在是台灣時間 ${T.iso(t)}（星期${'日一二三四五六'[t.getUTCDay()]}）${hm}\n`);
    fs.writeFileSync(path.join(folder, 'task.md'), TASK);
    console.log(`已寫出 ${folder}：guide.txt（${[...guide].length} 字）、sentences.txt（${T.C.length} 句）、context.txt、task.md`);
    return 0;
}

const IGNORE = new Set(['stops', 'limit', 'lang', 'date']);   // 不影響意圖的參數（stops 另外檢查，date 另外比）

/** 出發時刻的兩種寫法由 LLM 自己決定、視為相同：search_time=T（各種走法最快一班）與 start=T（時段從 T 起的班次，可帶 end）。
 *  只比時刻 T；預期只寫 start（沒寫 end）時同理 */
function windowEquiv(p, exp) {
    if ('by' in exp || 'by' in p) return p;
    const t = exp.search_time || (!('end' in exp) ? exp.start : undefined);
    const got = p.search_time || p.start;
    if (t !== undefined && got === t) {
        const q = {};
        for (const [k, v] of Object.entries(p)) if (!['start', 'end', 'search_time'].includes(k)) q[k] = v;
        for (const k of ['search_time', 'start']) if (k in exp) q[k] = exp[k];
        return q;
    }
    return p;
}

/** 意圖參數的錯誤（盲測的主要評分）。用其他可接受的功能時，只比站碼與日期（參數意義不同） */
function intentErrors(c, func, p) {
    const errs = [];
    const exp = {};
    for (const [k, v] of Object.entries(c.params)) if (k !== 'date') exp[k] = String(v);
    const dates = T.datesOf(c);
    const got = p.date || T.dateOf('D0');
    if (!(func === 'app_train/stops' && !('date' in p)) && !dates.has(got)) {
        errs.push(`date=${p.date || '-（今天）'}（預期 ${[...dates].sort().join('或')}）`);
    }
    if (func === 'app_trip/journeys' && p.stops !== '0') errs.push(`stops=${p.stops || '-'}（journeys 照指引一定加 stops=0）`);
    if (func !== c.func) {
        if (c.func === 'app_trip/direct' && func === 'app_trip/journeys' && p.max_transfers !== '0') {
            errs.push(`max_transfers=${p.max_transfers || '-'}（用 journeys 查直達要帶 max_transfers=0）`);
        }
        return errs;
    }
    const q = windowEquiv(p, exp);
    const skip = new Set([...Object.keys(c.mentions), ...IGNORE]);
    for (const x of ['from', 'to']) for (const y of ['', '_text', '_scope']) skip.add(x + y);   // 起訖上面已經比過
    for (const k of [...new Set([...Object.keys(exp), ...Object.keys(q)])].filter((k) => !skip.has(k)).sort()) {
        if (exp[k] !== q[k]) errs.push(`${k}=${q[k] ?? '-'}（預期 ${exp[k] ?? '-'}）`);
    }
    return errs;
}

/** 「0 筆時再查一次」：指引要求 direct 帶時段時，0 筆就不帶 start、end 再查一次（on_empty） */
function emptyErrors(func, p, a, catalog) {
    const errs = [];
    let f2, p2;
    if (a.on_empty) {
        [f2, p2] = T.paramsOf(a.on_empty);
        errs.push(...T.paramErrors(f2, p2, catalog).map((e) => '0 筆時的網址：' + e));
    }
    if (func === 'app_trip/direct' && ('start' in p || 'end' in p)) {
        const want = {};
        for (const [k, v] of Object.entries(p)) if (!['start', 'end', 'by'].includes(k)) want[k] = v;
        const same = p2 && Object.keys(want).length === Object.keys(p2).length && Object.entries(want).every(([k, v]) => p2[k] === v);
        if (!a.on_empty) errs.push('direct 帶時段：少了 0 筆時不帶 start、end 再查一次（on_empty）');
        else if (f2 !== func || !same) errs.push('0 筆時的網址應該是同樣的參數拿掉 start、end：' + new URLSearchParams(want).toString());
    }
    return errs;
}

async function score(file, only) {
    const ctx = path.join(path.dirname(path.resolve(file)), 'context.txt');
    if (fs.existsSync(ctx)) {
        const m = fs.readFileSync(ctx, 'utf8').match(/(\d{4}-\d{2}-\d{2})\D+(\d{1,2}:\d{2})/);
        T.setNow(m[1], m[2]);
        console.log(`答題時間（context.txt）：${m[1]} ${m[2]}\n`);
    }
    const catalog = await T.loadCatalog();
    await T.loadSpec();
    const ans = new Map();
    for (const ln of fs.readFileSync(file, 'utf8').split('\n')) {
        if (ln.trim()) {
            const a = JSON.parse(ln);
            ans.set(Number(a.id), a);
        }
    }
    let fails = 0;
    let n = 0;
    for (const c of T.C) {
        if (only && !only.has(c.id)) continue;
        n++;
        const a = ans.get(c.id);
        const errs = [];
        const land = Object.values(c.mentions).some((m) => m.kind === 'land');
        if (!a) {
            errs.push('沒有答案');
        } else if (!a.url) {
            if (!land) errs.push('沒有網址（只有說到地標的句子可以不查、請使用者確認）');   // 地標由 LLM 判斷，判斷沒有合適的車站也算對
        } else {
            const [func, p] = T.paramsOf(a.url);
            // 一、合法：參數名稱、格式、互斥組合、站碼在代碼表（照 API 規格）
            errs.push(...T.paramErrors(func, p, catalog).map((e) => '不合法 ' + e));
            // 二、符合語意：功能、站碼、意圖參數
            if (!c.funcs.includes(func)) errs.push(`功能 ${func}（預期 ${c.funcs.join('或')}）`);
            for (let [k, m] of Object.entries(c.mentions)) {
                // 用其他可接受的功能時參數名稱不同：單一車站的 departures、timetable 用 station 對起站
                if ((func === 'app_station/departures' || func === 'app_station/timetable') && (k === 'from' || k === 'to')) {
                    if (k === 'to') continue;
                    k = 'station';
                }
                const end = k.replace(/_text$/, '');
                const v = p[k] ?? (func === 'app_trip/trips' ? p[end] ?? p[end + '_text'] : undefined);   // trips 也收文字、座標
                if (m.kind === 'place' && p[k] !== undefined && !(p[end + '_scope'] || '').includes(m.scope)) errs.push(`${end}_scope 要有 ${m.scope}（「${m.say}」）`);
                if (v === undefined) errs.push(`少了 ${k}（「${m.say}」）`);
                else if (m.kind === 'city' || m.kind === 'land' || m.kind === 'place') continue;   // 只說城市、地標、景點：LLM 自己判斷用哪一站，只要合法
                else if (!m.accept.includes(v)) errs.push(`${k}=${v} 不對（「${m.say}」可接受 ${JSON.stringify(m.accept.slice(0, 5))}）`);
            }
            errs.push(...intentErrors(c, func, p).map((e) => '參數 ' + e));
            errs.push(...emptyErrors(func, p, a, catalog));
        }
        if (errs.length) {
            fails++;
            console.log(`${String(c.id).padStart(3)} ${c.lang.padEnd(5)} FAIL  ${c.text}`);
            if (a) {
                console.log(`       答案 ${a.url}${a.on_empty ? '  0 筆時 ' + a.on_empty : ''}`);
                if (a.note) console.log('       說明 ' + a.note);
            }
            for (const e of errs) console.log('       - ' + e);
        }
    }
    console.log(`\n${n} 句：參數組對 ${n - fails}、組錯 ${fails}（只看參數，不呼叫查詢 API）`);
    return fails ? 1 : 0;
}

async function main() {
    const { only, pos } = T.parseArgs(process.argv.slice(2));
    if (pos.length === 2 && pos[0] === 'prepare') return prepare(pos[1]);
    if (pos.length === 2 && pos[0] === 'score') return score(pos[1], only);
    console.log(fs.readFileSync(__filename, 'utf8').split('\n').filter((l) => l.startsWith('//')).map((l) => l.slice(3)).join('\n'));
    return 2;
}

main().then((code) => process.exit(code), (e) => {
    console.error(e);
    process.exit(2);
});
