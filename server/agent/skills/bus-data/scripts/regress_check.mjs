#!/usr/bin/env node
/**
 * 公車查詢 API 的離線回歸測試（bus_d7 的票價、站牌搜尋驗證固定下來，之後改程式可以直接重跑）。Node.js，不用套件，不打 TDX。
 *
 *   1. fare：public_bus_fare/from（上車站到後面每一站）每一站的 Price、FareStatus，要和逐站呼叫 public_bus_fare/pair 相同。
 *      每個範圍依路線清單等距挑幾條路線，每條取第一個子路線、方向，上車站是第 1 站和 1/3 處的站。
 *      環狀路線同一站出現好幾次時，pair 會改取最短的一段（站序和 from 不同），這種組合不比，另外計數
 *   2. search：public_bus_stop/search 的前 N 筆要和「全部站位補完再排序」的舊算法相同（bus_d7 只補排得進前 limit 名的桶）。
 *      - 同一個查詢用不同 limit 查，小 limit 的結果要是大 limit 結果的開頭（每個 limit 切在不同的桶，桶切錯就會不同）
 *      - limit 最大值（APP_BUS_SEARCH_LIMIT_MAX，預設 100）不小於站位總數（Total）時，大 limit 那次會補完全部的桶，就等於舊算法；
 *        本機要完整比對時，在資料根目錄的 custom/libs/config.json 把 APP_BUS_SEARCH_LIMIT_MAX 調大（例如 100000），只在本機
 *      - 有 REF_BASE 時另外和參考伺服器比（例如用 git worktree 開 bus_d7 之前的 dev d385862，同一份資料、另一個 port）：
 *        兩邊 limit=100 的結果要完全相同
 *   3. zones：public_bus_fare/zones（路線頁標段次緩衝區）要等於 public_bus_fare/route 各段次模組 BufferZones 的合併去重；
 *      緩衝區起迄站序要在 public_bus_route/detail 同一子路線、方向的某個變體上，且站名相同（前端對不上就不標，這裡計數）
 *   4. stoptimes：public_bus_route/timetable 的 HasStopTimes（子路線至少一班有站間時間）要和 Trips／OffsetPatterns 一致，
 *      最上層 HasStopTimes＝任一子路線有；另外統計各範圍中間站算得出本站時刻（班表會出現「起站發車｜本站」切換）的路線數
 *   5. quality：後臺 admin_download_to_sqlite/quality（公車資料品質摘要，唯讀）要和資料庫對得上（要 TDX_PAT，沒帶就略過）：
 *      各範圍加總＝totals；站牌數、旗標數、缺英文名、沒有 StationID 的筆數＝admin_sqlite 的計數；相距過遠的每一筆都超過門檻、
 *      依距離排序，且用站牌表的座標重算兩站距離相同；多站名每一筆至少兩個名稱、各名稱站牌數加總＝站位站牌數
 *   6. od：public_bus_od/plan（起訖直達與一次轉乘）的固定案例：必須出現的直達路線；每段上下車站在同一子路線且順序對、
 *      上車站不是只下車、下車站不是只上車；上車站在起點、下車站在終點；轉乘點是同一站位（同站牌、同 StationID、同名 100 m 內）、
 *      不用直達路線；每段票價＝public_bus_fare/pair；排序（限時段在後、估計時間）；雙北同 StationID 合併、碰巧同號的不合併；參數錯誤碼
 *
 * 用法：
 *   TDX_BASE=http://127.0.0.1:8098 [TDX_PAT=<後臺 PAT>] [REF_BASE=http://127.0.0.1:8099]
 *     node server/agent/skills/bus-data/scripts/regress_check.mjs [--only fare|search|zones|stoptimes|quality|od] [--per-scope 4] [--scopes TPE,NWT]
 *
 *   TDX_BASE    本機開發伺服器（或本站）網址；不寫進任何檔案
 *   TDX_PAT     後臺 PAT（公車還沒開放、或要避開每分鐘查詢次數限制時帶；本機也可以在 custom/libs/config.json 把
 *               QUERY_RATE_LIMIT_PER_MINUTE、QUERY_RATE_LIMIT_PER_HOUR 設成 0）
 *   REF_BASE    參考伺服器（選用，只用在 search）
 *   --per-scope 票價每個範圍挑幾條路線（預設 4；票價逐站打 pair，一條路線約 2×站數 個 request）
 *   --scopes    只測這些範圍（預設 public_bus_route/scopes 的全部範圍）
 *
 * 結束碼：全部通過 0，有不同 1，參數錯 2。
 */

const argv = process.argv.slice(2);
const argOf = (name, def) => {
  const i = argv.indexOf(name);
  return i >= 0 && argv[i + 1] ? argv[i + 1] : def;
};
const base = (process.env.TDX_BASE || '').replace(/\/+$/, '');
const refBase = (process.env.REF_BASE || '').replace(/\/+$/, '');
const pat = process.env.TDX_PAT || '';
const only = argOf('--only', '');
const perScope = Math.max(1, parseInt(argOf('--per-scope', '4'), 10) || 4);
const scopeArg = argOf('--scopes', '').toUpperCase().split(',').filter(Boolean);
const ONLY = ['fare', 'search', 'zones', 'stoptimes', 'quality', 'od'];
if (!base || (only && !ONLY.includes(only))) {
  console.error('請設定 TDX_BASE；--only 只能是 ' + ONLY.join('、'));
  process.exit(2);
}

let failed = 0;
let passed = 0;
let requests = 0;
const ok = (cond, msg) => {
  if (cond) passed++;
  else {
    failed++;
    console.log('  ✘ ' + msg);
  }
  return cond;
};

/** 呼叫 txapi；回 data，失敗回 { __error: errorCode, detail } */
async function call(root, path, params = {}) {
  const url = root + '/txapi/' + path + '?' + new URLSearchParams(params);
  for (let attempt = 0; ; attempt++) {
    requests++;
    const res = await fetch(url, { headers: pat ? { Authorization: 'Bearer ' + pat } : {} });
    const j = await res.json().catch(() => ({}));
    if (res.status === 429) {
      // 重試幾次仍是 429：額度用完了，後面的比對都會假失敗，直接中止（沒帶 TDX_PAT 時受公開 API 的次數上限）
      if (attempt >= 3) throw new Error(`${path} 持續回 429（查詢次數上限）${pat ? '' : '；帶 TDX_PAT 不受公開 API 次數限制'}`);
      const wait = Math.min(parseInt(res.headers.get('retry-after'), 10) || 30, 60);
      console.log(`  （${path} 回 429，等 ${wait} 秒）`);
      await new Promise((r) => setTimeout(r, wait * 1000));
      continue;
    }
    if (!j.ok) return { __error: j.errorCode || res.status, detail: j.errorVars?.detail || j.errorMsg || '' };
    return j.data;
  }
}
const api = (path, params) => call(base, path, params);
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// ---------------------------------------------------------------- 1. 票價
async function checkFare() {
  console.log('▸ fare：public_bus_fare/from 每一站 vs 逐站 public_bus_fare/pair');
  let scopes = scopeArg;
  if (!scopes.length) {
    const d = await api('public_bus_route/scopes');
    if (d.__error) throw new Error('public_bus_route/scopes ' + d.__error);
    scopes = d.Scopes.map((s) => s.Scope);
  }
  let pairs = 0;
  let skipped = 0;
  let boards = 0;
  let withPrice = 0;
  const t0 = Date.now();
  for (const scope of scopes) {
    const list = await api('public_bus_route/list', { scope });
    if (list.__error) {
      ok(false, `${scope} 路線清單失敗：${list.__error} ${list.detail}`);
      continue;
    }
    const routes = list.Routes || [];
    const n = Math.min(perScope, routes.length);
    let scopePairs = 0;
    let scopeBad = 0;
    for (let k = 0; k < n; k++) {
      const r = routes[Math.floor(((k + 0.5) * routes.length) / n)];
      const detail = await api('public_bus_route/detail', { route: r.RouteUID });
      const sub = detail.__error ? null : (detail.SubRoutes || []).find((s) => (s.Stops || []).length >= 2);
      if (!sub) continue;
      const stops = sub.Stops;
      for (const bi of [...new Set([0, Math.floor(stops.length / 3)])]) {
        if (bi >= stops.length - 1) continue;
        const b = stops[bi];
        if (b.BoardLimit === -1) continue; // 只可下車的站不能當上車站（fare/from 回 40020）
        const params = { subroute: sub.SubRouteUID, direction: sub.Direction, from: b.StopUID, variant: sub.Variant, seq: b.StopSequence };
        const from = await api('public_bus_fare/from', params);
        const label = `${scope} ${r.RouteName?.Zh_tw || r.RouteUID} ${sub.SubRouteUID}/${sub.Direction}/${sub.Variant} 從第 ${b.StopSequence} 站`;
        if (from.__error) {
          ok(false, `${label}：fare/from 失敗 ${from.__error} ${from.detail}`);
          scopeBad++;
          continue;
        }
        boards++;
        const want = stops.slice(bi + 1).filter((s) => s.StopSequence > b.StopSequence && s.BoardLimit !== 1).map((s) => s.StopUID);
        ok(same(from.Stops.map((s) => s.StopUID), want), `${label}：fare/from 的站和路線站序（同一變體、上車站之後、可下車）不同`);
        for (const s of from.Stops) {
          const p = await api('public_bus_fare/pair', { subroute: sub.SubRouteUID, direction: sub.Direction, from: b.StopUID, to: s.StopUID });
          // 環狀路線同一站出現好幾次時，pair 取「下車站之前最近的上車點」（坐最短的一段），可能和 from 指定的站序不同：
          // 這種組合兩支 API 算的不是同一段，不比
          if (!p.__error && (p.From?.StopSequence !== b.StopSequence || p.To?.StopSequence !== s.StopSequence
            || p.From?.Variant !== from.Variant || p.To?.Variant !== from.Variant)) {
            skipped++;
            continue;
          }
          pairs++;
          scopePairs++;
          const pairPrice = p.__error ? null : p.Price;
          const pairStatus = p.__error ? `error ${p.__error}` : p.FareStatus;
          if (s.Price !== null) withPrice++;
          if (!ok(same(s.Price, pairPrice) && s.FareStatus === pairStatus,
            `${label} → 第 ${s.StopSequence} 站 ${s.StopUID}：from ${JSON.stringify(s.Price)}/${s.FareStatus}，pair ${JSON.stringify(pairPrice)}/${pairStatus}`)) scopeBad++;
        }
      }
    }
    console.log(`  ${scope}：${n} 條路線、${scopePairs} 組站${scopeBad ? `，${scopeBad} 個不同` : '，全部相同'}`);
  }
  console.log(`  共 ${boards} 個上車站、${pairs} 組站（${withPrice} 組有價格）${skipped ? `，${skipped} 組環狀路線 pair 換了站序不比` : ''}，${((Date.now() - t0) / 1000).toFixed(1)} 秒`);
}

// ---------------------------------------------------------------- 2. 站牌搜尋
// 兩個英文字母（結果多、桶多）、路名、站名、英文、數字、跨範圍；bus_d7 驗證時的 25 個查詢
const SEARCH_QUERIES = ['an', 'ng', 'st', '路口', '中正', '車站', '巷口', '台北車站', '臺北車站', '11', '公園', '國小', '市場', '醫院',
  '捷運', 'Taipei', 'Main', 'MRT', '轉運站', '火車站', '新竹', '高雄', '中山路', '民生', '和平'];
// 查詢參數組合（範圍篩選會改變桶）
const SEARCH_SCOPES = ['', 'TPE', 'NWT,TPE', 'THB', 'KHH,TXG,TNN'];
const SMALL_LIMITS = [1, 7, 30, 63];

async function searchMax() {
  const d = await api('public_bus_stop/search', { q: 'an', limit: 100000 });
  if (!d.__error) return 100000;
  const m = /～\s*(\d+)/.exec(d.detail || '');
  return m ? parseInt(m[1], 10) : 100;
}
const groupKey = (g) => `${g.Scope}|${g.StationID ?? ''}|${(g.StopUIDs || []).join(',')}|${g.Match}`;

async function checkSearch() {
  console.log('▸ search：public_bus_stop/search 前 N 筆 vs 全部補完再排序');
  const max = await searchMax();
  console.log(`  limit 上限 ${max}${max < 1000 ? '（結果比上限多的查詢只能比對不同 limit 互相一致；要完整比對舊算法，本機把 APP_BUS_SEARCH_LIMIT_MAX 調大）' : ''}`);
  let cases = 0;
  let full = 0;
  const t0 = Date.now();
  for (const q of SEARCH_QUERIES) {
    for (const scope of SEARCH_SCOPES) {
      const params = scope ? { q, scope } : { q };
      const big = await api('public_bus_stop/search', { ...params, limit: max });
      const tag = `q=${q}${scope ? ' scope=' + scope : ''}`;
      if (big.__error) {
        ok(false, `${tag}：limit=${max} 失敗 ${big.__error} ${big.detail}`);
        continue;
      }
      cases++;
      if (big.Total <= max) full++;
      const bigKeys = big.Groups.map(groupKey);
      for (const lim of [...SMALL_LIMITS, 100].filter((x) => x < max)) {
        const d = await api('public_bus_stop/search', { ...params, limit: lim });
        if (d.__error) {
          ok(false, `${tag} limit=${lim}：失敗 ${d.__error}`);
          continue;
        }
        ok(d.Total === big.Total, `${tag} limit=${lim}：Total ${d.Total}，limit=${max} 是 ${big.Total}`);
        const keys = d.Groups.map(groupKey);
        const at = keys.findIndex((k, i) => k !== bigKeys[i]);
        ok(keys.length === Math.min(lim, big.Total) && at < 0,
          `${tag} limit=${lim}：${at >= 0 ? `第 ${at + 1} 筆不同（${keys[at]} vs ${bigKeys[at]}）` : `筆數 ${keys.length}`}`);
        // 名稱、座標也要一樣（補完站牌後才算得出來）
        const atBody = d.Groups.findIndex((g, i) => !same(g, big.Groups[i]));
        ok(atBody < 0, `${tag} limit=${lim}：第 ${atBody + 1} 筆的名稱或座標不同`);
      }
      if (refBase) {
        const [a, b] = await Promise.all([api('public_bus_stop/search', { ...params, limit: 100 }), call(refBase, 'public_bus_stop/search', { ...params, limit: 100 })]);
        ok(!a.__error && !b.__error && same(a, b), `${tag}：和參考伺服器不同`);
      }
    }
  }
  console.log(`  ${cases} 組查詢（其中 ${full} 組結果不超過 limit 上限，等於和舊算法完整比對）${refBase ? '，另外和參考伺服器比對' : ''}，${((Date.now() - t0) / 1000).toFixed(1)} 秒`);
}

// ---------------------------------------------------------------- 3、4 共用：各範圍等距挑路線
async function sampleRoutes(n) {
  let scopes = scopeArg;
  if (!scopes.length) {
    const d = await api('public_bus_route/scopes');
    if (d.__error) throw new Error('public_bus_route/scopes ' + d.__error);
    scopes = d.Scopes.map((s) => s.Scope);
  }
  const out = [];
  for (const scope of scopes) {
    const list = await api('public_bus_route/list', { scope });
    if (list.__error) {
      ok(false, `${scope} 路線清單失敗：${list.__error} ${list.detail}`);
      continue;
    }
    const routes = list.Routes || [];
    const k = Math.min(n, routes.length);
    for (let i = 0; i < k; i++) out.push({ scope, route: routes[Math.floor(((i + 0.5) * routes.length) / k)] });
  }
  return out;
}

// ---------------------------------------------------------------- 3. 段次緩衝區
async function checkZones() {
  console.log('▸ zones：public_bus_fare/zones vs public_bus_fare/route 的 BufferZones，站序對到路線站序');
  const t0 = Date.now();
  const picks = await sampleRoutes(perScope * 5);
  let routesWith = 0;
  let zonesAll = 0;
  let zonesMatch = 0;
  const byScope = new Map();
  for (const { scope, route } of picks) {
    const uid = route.RouteUID;
    const [z, fr, detail] = await Promise.all([api('public_bus_fare/zones', { route: uid }), api('public_bus_fare/route', { route: uid }),
      api('public_bus_route/detail', { route: uid })]);
    if (!ok(!z.__error && !fr.__error && !detail.__error, `${uid}：zones／route／detail 失敗`)) continue;
    // fare/route 的段次模組合併去重（同後端 appPublicBusFareZones）
    const want = [];
    for (const s of fr.SubRoutes || []) {
      const m = new Map();
      for (const mod of s.Modules || []) {
        if (mod.Module !== 'section') continue;
        for (const b of mod.BufferZones || []) m.set(`${b.FromStopSequence}|${b.ToStopSequence}`, b);
      }
      const list = [...m.values()].sort((a, b) => a.FromStopSequence - b.FromStopSequence || a.ToStopSequence - b.ToStopSequence);
      if (list.length) want.push({ SubRouteUID: s.SubRouteUID, Direction: s.Direction, BufferZones: list });
    }
    ok(same(z.SubRoutes, want), `${uid}：zones 和 fare/route 的緩衝區不同`);
    if (z.SubRoutes.length) routesWith++;
    const sc = byScope.get(scope) || { routes: 0, with: 0, zones: 0, match: 0 };
    sc.routes++;
    if (z.SubRoutes.length) sc.with++;
    for (const s of z.SubRoutes) {
      const subs = (detail.SubRoutes || []).filter((x) => x.SubRouteUID === s.SubRouteUID && x.Direction === s.Direction);
      for (const b of s.BufferZones) {
        zonesAll++;
        sc.zones++;
        const hit = subs.some((x) => {
          const at = (q) => (x.Stops || []).find((st) => st.StopSequence === q);
          const a = at(b.FromStopSequence);
          const e = at(b.ToStopSequence);
          return a && e && (!b.FromStopName || a.StopName?.Zh_tw === b.FromStopName) && (!b.ToStopName || e.StopName?.Zh_tw === b.ToStopName);
        });
        if (hit) {
          zonesMatch++;
          sc.match++;
        }
      }
    }
    byScope.set(scope, sc);
  }
  for (const [scope, sc] of byScope) {
    if (sc.with) console.log(`  ${scope}：${sc.routes} 條路線、${sc.with} 條有緩衝區，${sc.match}/${sc.zones} 個對得上站序`);
  }
  console.log(`  共 ${picks.length} 條路線、${routesWith} 條有緩衝區；${zonesMatch}/${zonesAll} 個緩衝區對得上路線站序（對不上的前端不標），${((Date.now() - t0) / 1000).toFixed(1)} 秒`);
}

// ---------------------------------------------------------------- 4. 本站時刻旗標
async function checkStopTimes() {
  console.log('▸ stoptimes：public_bus_route/timetable 的 HasStopTimes 和站間時間一致');
  const t0 = Date.now();
  const picks = await sampleRoutes(perScope * 5);
  const byScope = new Map();
  for (const { scope, route } of picks) {
    const uid = route.RouteUID;
    const [tt, detail] = await Promise.all([api('public_bus_route/timetable', { route: uid }), api('public_bus_route/detail', { route: uid })]);
    if (!ok(!tt.__error && !detail.__error, `${uid}：timetable／detail 失敗`)) continue;
    const pats = tt.OffsetPatterns || {};
    const has = (t) => !!t.OffsetID && Array.isArray(pats[t.OffsetID]) && pats[t.OffsetID].length > 0;
    let any = false;
    for (const s of tt.SubRoutes) {
      const want = s.Trips.some(has);
      any ||= want;
      ok(s.HasStopTimes === want, `${uid} ${s.SubRouteUID}/${s.Direction}/${s.Variant}：HasStopTimes ${s.HasStopTimes}，班次推得出 ${want}`);
    }
    ok(tt.HasStopTimes === any, `${uid}：最上層 HasStopTimes ${tt.HasStopTimes}，子路線 ${any}`);
    // 中間站（第一個方向代表子路線站數一半處）會不會出現切換（同前端 hasStopTimesAt）
    const sub = (detail.SubRoutes || []).find((x) => (x.Stops || []).length >= 3);
    let toggle = false;
    if (sub && tt.HasStopTimes) {
      const mid = sub.Stops[Math.floor(sub.Stops.length / 2)].StopUID;
      for (const s of tt.SubRoutes) {
        if (s.Direction !== sub.Direction || !s.HasStopTimes) continue;
        const d = (detail.SubRoutes || []).find((x) => x.SubRouteUID === s.SubRouteUID && x.Direction === s.Direction && x.Variant === s.Variant);
        const seq = (d?.Stops || []).find((x) => x.StopUID === mid)?.StopSequence;
        if (seq != null && s.Trips.some((t) => t.OffsetID && (pats[t.OffsetID] || []).some((p) => p[0] === seq))) toggle = true;
      }
    }
    const sc = byScope.get(scope) || { routes: 0, flag: 0, toggle: 0 };
    sc.routes++;
    if (tt.HasStopTimes) sc.flag++;
    if (toggle) sc.toggle++;
    byScope.set(scope, sc);
  }
  console.log('  ' + [...byScope].map(([s, c]) => `${s} ${c.toggle}/${c.flag}/${c.routes}`).join('、') + '（中間站有切換／有旗標／路線數）');
  console.log(`  共 ${picks.length} 條路線，${((Date.now() - t0) / 1000).toFixed(1)} 秒`);
}

// ---------------------------------------------------------------- 5. 資料品質摘要（後臺，唯讀）

/** 後臺 API（回應不包 data，整份回傳）；失敗回 { __error } */
async function admin(path, params = {}) {
  const u = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => (Array.isArray(v) ? v : [v]).forEach((x) => u.append(k, x)));
  requests++;
  const res = await fetch(base + '/txapi/' + path + '?' + u, { headers: { Authorization: 'Bearer ' + pat } });
  const j = await res.json().catch(() => ({}));
  return j.ok ? j : { __error: j.errorCode || res.status, detail: j.errorMsg || j.error || '' };
}
const sqlCount = async (table, f = []) => {
  const r = await admin('admin_sqlite/rows', { db: 'bus', table, per: 10, 'f[]': f });
  return r.__error ? null : r.total;
};
function distM(a, b) {
  const r = Math.PI / 180;
  const x = Math.sin(((b[0] - a[0]) * r) / 2) ** 2 + Math.cos(a[0] * r) * Math.cos(b[0] * r) * Math.sin(((b[1] - a[1]) * r) / 2) ** 2;
  return 2 * 6371000 * Math.asin(Math.min(1, Math.sqrt(x)));
}

async function checkQuality() {
  console.log('\n[quality] 後臺公車資料品質摘要');
  if (!pat) {
    console.log('  沒有 TDX_PAT，略過（後臺 API 要 PAT）');
    return;
  }
  const t0 = Date.now();
  const q = await admin('admin_download_to_sqlite/quality', { transport: 'bus', limit: 500 });
  if (!ok(!q.__error && q.exists, 'quality 失敗：' + (q.__error || '') + ' ' + (q.detail || ''))) return;
  const keys = ['stops', 'stations', 'flags', 'spread', 'multi_name', 'no_en', 'no_station', 'no_pos'];
  for (const k of keys) ok(q.scopes.reduce((a, s) => a + s[k], 0) === q.totals[k], `各範圍 ${k} 加總不等於 totals`);
  ok(q.flags.reduce((a, f) => a + f.total, 0) === q.totals.flags, '各旗標加總不等於 totals.flags');
  for (const f of q.flags) {
    ok(Object.values(f.scopes).reduce((a, n) => a + n, 0) === f.total, `${f.flag}：各範圍加總不等於 total`);
    ok(f.items.length === Math.min(f.total, q.limit), `${f.flag}：列出 ${f.items.length} 筆`);
  }
  // 和資料庫對帳要 admin_sqlite 讀取權限（和 admin_download 分開給）：沒有就略過對帳，不算不同
  const probe = await admin('admin_sqlite/tables', { db: 'bus' });
  if (probe.__error) {
    console.log(`  PAT 沒有 admin_sqlite 讀取權限（${probe.__error}），略過和資料庫的對帳`);
  }
  const canSql = !probe.__error;
  if (canSql) {
  ok((await sqlCount('stop')) === q.totals.stops, '站牌數和 admin_sqlite 不同');
  ok((await sqlCount('quality')) === q.totals.flags, '旗標數和 admin_sqlite 不同');
  ok((await sqlCount('stop', ['name_en:empty:'])) === q.totals.no_en, '缺英文名和 admin_sqlite 不同');
  const noSt = (await sqlCount('stop', ['station_id:empty:'])) + (await sqlCount('stop', ['station_id:eq:0']));
  ok(noSt === q.totals.no_station, `沒有 StationID ${q.totals.no_station}，admin_sqlite ${noSt}`);
  }
  const sp = q.checks.spread;
  ok(sp.length === Math.min(q.totals.spread, q.limit), '相距過遠列出筆數');
  for (let i = 0; i < sp.length; i++) {
    const x = sp[i];
    ok(x.max_m > q.spread_m, `${x.scope} ${x.station_id}：${x.max_m} 公尺沒超過門檻`);
    if (i) ok(sp[i - 1].max_m >= x.max_m, '相距過遠沒有依距離排序');
    if (!canSql) continue;
    const pos = [];
    for (const p of x.pair) {
      const r = await admin('admin_sqlite/rows', { db: 'bus', table: 'stop', per: 10, 'f[]': ['stop_uid:eq:' + p.stop_uid] });
      const row = r.rows?.[0];
      const c = r.columns || [];
      pos.push(row ? [row[c.indexOf('lat')] / 1e5, row[c.indexOf('lon')] / 1e5] : null);
    }
    ok(pos[0] && pos[1] && Math.abs(distM(pos[0], pos[1]) - x.max_m) <= 1, `${x.scope} ${x.station_id}：重算距離不同`);
  }
  for (const x of q.checks.multi_name) {
    ok(x.names.length > 1, `${x.scope} ${x.station_id}：只有一個名稱`);
    ok(x.names.reduce((a, n) => a + n.stops, 0) === x.stops, `${x.scope} ${x.station_id}：名稱站牌數加總不等於站牌數`);
  }
  console.log(`  站牌 ${q.totals.stops}、站位 ${q.totals.stations}、旗標 ${q.totals.flags}、相距過遠 ${q.totals.spread}、多站名 ${q.totals.multi_name}、` +
    `缺英文名 ${q.totals.no_en}、沒有 StationID ${q.totals.no_station}、沒有座標 ${q.totals.no_pos}（後端 ${q.seconds} 秒，共 ${((Date.now() - t0) / 1000).toFixed(1)} 秒）`);
}

// ---------------------------------------------------------------- 6. od
/** 起訖查詢的固定案例：[名稱, 參數, 必須出現的直達路線名（可空）] */
/** 起訖案例都明確帶轉乘方案數（站上可改預設值 APP_BUS_OD_LIMIT_DEFAULT，不依賴它） */
const OD_LIMIT = 10;
const OD_CASES = [
  ['公館→捷運景美站（站位鍵）', { from_station: 'TPE:2219', to_station: 'TPE:1000548' }, ['通勤13']],
  ['公館（路線站牌）→捷運景美站', { from_stop: 'TPE16924', to_station: 'TPE:2445' }, []],
  ['臺北車站→板橋車站（座標，雙北）', { from_lat: 25.0478, from_lon: 121.517, to_lat: 25.0143, to_lon: 121.4635 }, ['310區']],
  ['台北101→中正紀念堂（座標）', { from_lat: 25.0336, from_lon: 121.565, to_lat: 25.035, to_lon: 121.52 }, ['信義幹線']],
  ['臺北車站→逢甲大學（公路客運＋台中市）', { from_lat: 25.049, from_lon: 121.517, to_lat: 24.179, to_lon: 120.646 }, []],
  ['埔里→日月潭水社（鄉間）', { from_lat: 23.966, from_lon: 120.968, to_lat: 23.8671, to_lon: 120.9026 }, ['6289']],
  ['金城→山外（金門）', { from_lat: 24.433, from_lon: 118.317, to_lat: 24.444, to_lon: 118.414 }, []],
];

async function checkOd() {
  console.log('\n[od] public_bus_od/plan 起訖查詢');
  const t0 = Date.now();
  // 範圍間同 StationID 合併：TPE:1000045 與 NWT:1000045 同一處 → 起點站牌數相同
  const a = await call(base, 'public_bus_od/plan', { from_station: 'TPE:1000045', to_station: 'TPE:1000548' });
  const b = await call(base, 'public_bus_od/plan', { from_station: 'NWT:1000045', to_station: 'TPE:1000548' });
  ok(!a.__error && !b.__error && a.Origin.StopTotal === b.Origin.StopTotal, '雙北同 StationID 沒有合併成同一組起點');
  // 碰巧同號、相距很遠的不合併：公館（StationID 1000045、2219 在高雄、桃園、台南、台中也有同號的站）的起點站位都要在 500 m 內
  const p0 = !a.__error && a.Origin.Stations[0]?.Position;
  ok(p0 && a.Origin.Stations.every((s) => s.Position && distM([p0.Lat, p0.Lon], [s.Position.Lat, s.Position.Lon]) <= 500), '公館起點混進其他縣市碰巧同號的站');
  // 參數錯誤
  const e1 = await call(base, 'public_bus_od/plan', { from_station: 'TPE:2219', from_stop: 'TPE16924', to_station: 'TPE:2445' });
  ok(e1.__error === 40021, '起點給兩種寫法應回 40021，回 ' + e1.__error);
  const e2 = await call(base, 'public_bus_od/plan', { from_station: 'TPE:999999999', to_station: 'TPE:2445' });
  ok(e2.__error === 40420, '找不到站位應回 40420，回 ' + e2.__error);
  const stopCache = new Map();
  const stopDetail = async (uid) => {
    if (!stopCache.has(uid)) stopCache.set(uid, (await call(base, 'public_bus_stop/detail', { stop: uid })).Stops?.[0] || null);
    return stopCache.get(uid);
  };
  const onRoute = async (leg, end) => {
    const s = await stopDetail(leg[end].StopUID);
    // 坐過底站、接著開回程的（Through），下車站在另一個方向
    const dir = end === 'To' && leg.Through ? leg.Through.Direction : leg.Direction;
    const r = s?.Routes?.find((x) => x.SubRouteUID === leg.SubRouteUID && x.Direction === dir && x.Variant === leg.Variant
      && x.StopSequence === leg[end].StopSequence);
    return r || null;
  };
  let journeys = 0;
  let fares = 0;
  for (const [name, params, mustDirect] of OD_CASES) {
    const d = await call(base, 'public_bus_od/plan', { ...params, limit: OD_LIMIT });
    if (!ok(!d.__error, name + '：' + (d.__error || '') + ' ' + (d.detail || ''))) continue;
    const oStops = new Set(d.Origin.Stations.flatMap((s) => s.StopUIDs));
    const dStops = new Set(d.Destination.Stations.flatMap((s) => s.StopUIDs));
    const directRoutes = new Set(d.Journeys.filter((j) => j.Kind === 'direct').map((j) => j.Legs.find((l) => l.Type === 'ride').RouteUID));
    for (const m of mustDirect) {
      ok(d.Journeys.some((j) => j.Kind === 'direct' && j.Legs.some((l) => l.Type === 'ride' && l.RouteName.Zh_tw === m)), `${name}：沒有直達 ${m}`);
    }
    ok(d.Journeys.filter((j) => j.Kind === 'transfer').length <= OD_LIMIT, `${name}：轉乘方案超過 limit=${OD_LIMIT}`);
    for (const j of d.Journeys) {
      journeys++;
      const rides = j.Legs.filter((l) => l.Type === 'ride');
      ok(rides.length === (j.Kind === 'direct' ? 1 : 2), `${name}：${j.Kind} 的乘車段數 ${rides.length}`);
      ok(oStops.has(rides[0].From.StopUID), `${name}：上車站 ${rides[0].From.StopUID} 不在起點`);
      ok(dStops.has(rides[rides.length - 1].To.StopUID), `${name}：下車站 ${rides[rides.length - 1].To.StopUID} 不在終點`);
      for (const l of rides) {
        // 上下車站都在這個子路線（方向、變體）上、站序先後對、上車站不是只下車、下車站不是只上車
        const f = await onRoute(l, 'From');
        const t = await onRoute(l, 'To');
        ok(f && t && (l.Through ? l.Through.Direction === 1 - l.Direction : l.From.StopSequence < l.To.StopSequence), `${name}：${l.RouteName.Zh_tw} ${l.From.StopUID}→${l.To.StopUID} 不在同一子路線或順序錯`);
        ok(!f || f.BoardLimit !== -1, `${name}：${l.RouteName.Zh_tw} 在只下車的站上車`);
        ok(!t || t.BoardLimit !== 1, `${name}：${l.RouteName.Zh_tw} 在只上車的站下車`);
        // 票價＝public_bus_fare/pair（取 0 以上的最低價）
        if (l.Through) continue;   // pair 只查得到同一個方向的
        const seg = j.Fare.Segments[l.FareSegment];
        const p = await call(base, 'public_bus_fare/pair', { subroute: l.SubRouteUID, direction: l.Direction, from: l.From.StopUID, to: l.To.StopUID });
        const prices = p.__error || p.Price === null ? [] : [].concat(p.Price).filter((x) => x >= 0);
        ok(seg && (seg.Price ?? null) === (prices.length ? Math.min(...prices) : null), `${name}：${l.RouteName.Zh_tw} 票價 ${seg?.Price} 和 pair ${p.Price} 不同`);
        fares++;
      }
      if (j.Kind === 'transfer') {
        const [l1, l2] = rides;
        ok(!directRoutes.has(l1.RouteUID) && !directRoutes.has(l2.RouteUID) && l1.RouteUID !== l2.RouteUID, `${name}：轉乘用到直達路線或同一路線`);
        const same = l1.To.StopUID === l2.From.StopUID
          || (l1.To.StationID && l1.To.StationID === l2.From.StationID && (l1.To.Scope === l2.From.Scope || distM([l1.To.Position.Lat, l1.To.Position.Lon], [l2.From.Position.Lat, l2.From.Position.Lon]) <= 500))
          || (l1.To.StopName.Zh_tw === l2.From.StopName.Zh_tw && distM([l1.To.Position.Lat, l1.To.Position.Lon], [l2.From.Position.Lat, l2.From.Position.Lon]) <= 100);
        ok(same, `${name}：轉乘 ${l1.To.StopName.Zh_tw}→${l2.From.StopName.Zh_tw} 不是同一站位`);
        const walk = j.Legs.find((l, i) => l.Type === 'walk' && i > 0 && i < j.Legs.length - 1);
        ok(l1.To.StopUID === l2.From.StopUID || !walk || walk.Meters <= 500, `${name}：轉乘步行超過 500 m`);
      }
    }
    // 排序：沒有限時段的在前，同一類依估計時間
    const order = (kind) => d.Journeys.filter((j) => j.Kind === kind).map((j) => [j.Limited ? 1 : 0, j.EstMinutes]);
    for (const kind of ['direct', 'transfer']) {
      const o = order(kind);
      ok(o.every((x, i) => i === 0 || o[i - 1][0] < x[0] || (o[i - 1][0] === x[0] && o[i - 1][1] <= x[1] + 1)), `${name}：${kind} 排序不對`);
    }
    console.log(`  ${name}：直達 ${d.Total.Direct}、轉乘 ${d.Total.Transfer}，後端 ${d.Stats.Ms.Total} ms`);
  }
  console.log(`  方案 ${journeys}、乘車段票價比對 ${fares}（共 ${((Date.now() - t0) / 1000).toFixed(1)} 秒）`);
}

try {
  if (!only || only === 'fare') await checkFare();
  if (!only || only === 'search') await checkSearch();
  if (!only || only === 'zones') await checkZones();
  if (!only || only === 'stoptimes') await checkStopTimes();
  if (!only || only === 'quality') await checkQuality();
  if (!only || only === 'od') await checkOd();
} catch (e) {
  console.error('執行失敗：' + (e?.message || e));
  process.exit(1);
}
console.log(`\n通過 ${passed}、不同 ${failed}（共 ${requests} 個 request）`);
process.exit(failed ? 1 : 0);
