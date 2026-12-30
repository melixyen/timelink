// 自然語言查詢測試（tests/nl_cases.json 的多國語言句子）：只看參數，不呼叫查詢 API、不看查詢結果。
//   (1) 代碼表能不能照指引規則逐字對到站碼 (2) 每句人工判斷的正確參數合不合法（參數名稱、格式、互斥組合、站碼）。
// 查詢結果對不對是路由回歸測試（../route_regression.php）的事。說明見同目錄 README.md。
// 用法：node run.js [http://127.0.0.1:8099] [--only=1,2,3]（站台只用來讀代碼表與 API 的參數規格）
const T = require('./common.js');

async function main() {
    const { only } = T.parseArgs(process.argv.slice(2));
    const catalog = await T.loadCatalog();
    await T.loadSpec();
    const stat = {};
    let fails = 0;
    for (const c of T.C) {
        if (only && !only.has(c.id)) continue;
        const res = [];
        for (const [k, m] of Object.entries(c.mentions)) {
            const [cl, cands] = T.classify(m.say, m.kind, m.accept, catalog);
            stat[m.kind] = stat[m.kind] || {};
            stat[m.kind][cl] = (stat[m.kind][cl] || 0) + 1;
            if (cl !== 'ok' && cl !== 'train' && cl !== 'place') res.push(`${k}「${m.say}」[${m.kind}]→${cl} ${JSON.stringify([...cands].sort().slice(0, 6))}`);
        }
        const [url, p] = T.build(c);
        const errs = T.paramErrors(c.func, p, catalog);
        const bad = Object.values(c.mentions).filter((m) => m.kind !== 'train' && m.kind !== 'place').flatMap((m) => m.accept).filter((u) => !(u in catalog.stations));
        if (bad.length) errs.push('可接受清單有代碼表沒有的站碼 ' + JSON.stringify(bad));
        if (errs.length) fails++;
        const flag = errs.length ? 'FAIL' : res.length ? 'note' : 'pass';
        if (flag !== 'pass') {
            console.log(`${String(c.id).padStart(3)} ${c.lang.padEnd(5)} ${flag}  ${c.text}`);
            for (const r of res) console.log('       catalog: ' + r);
            for (const e of errs) console.log('       參數: ' + e);
            if (errs.length) console.log('       ' + url);
        }
    }
    console.log('\n代碼表比對（種類 → 結果數）：');
    for (const [kind, v] of Object.entries(stat)) {
        console.log('  ' + kind.padEnd(6) + ' ' + Object.entries(v).map(([k, n]) => `${k} ${n}`).join('、'));
    }
    console.log('正確參數不合法：' + fails);
    return fails ? 1 : 0;
}

main().then((code) => process.exit(code), (e) => {
    console.error(e);
    process.exit(2);
});
