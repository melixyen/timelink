#!/usr/bin/env node
/**
 * 公車查詢 API（public_bus_*）的驗收：DEV_SPEC_BUS_INITIAL.md 第 11 節的五個範例，加上票價規則的檢查。站牌搜尋的正規化、參數檢查、時刻格式也在這裡。
 * 要改本機資料才能重現的情境（舊結構、過濾同步、換回）在 local_check.php。Node.js，不用套件。
 *
 * 用法：
 *   TDX_BASE=https://<本站> [TDX_PAT=<後臺 PAT>] node server/agent/skills/bus-data/scripts/query_check.mjs [--live]
 *
 *   TDX_BASE  本站網址（本機開發伺服器也可以，例如 http://127.0.0.1:8098）；不寫進任何檔案
 *   TDX_PAT   公車還沒開放時要帶後臺 PAT（後臺身分照常可查）；已開放時不用
 *   --live    另外實際打一次基隆 302 的預估到站網址（經由本站 /api/ 轉發 TDX，耗本站的 TDX 額度，只打一次）
 *
 * 範例只用路線名搜尋找代碼（不寫死 UID），資料更新後仍可跑；票價規則依回應裡的緩衝區、計費站挑站來比對。
 * 結束碼：全部通過 0，有失敗 1。
 */

const base = (process.env.TDX_BASE || '').replace(/\/+$/, '');
const pat = process.env.TDX_PAT || '';
const live = process.argv.includes('--live');
if (!base) {
  console.error('請設定 TDX_BASE');
  process.exit(2);
}

let failed = 0;
let passed = 0;
const ok = (cond, msg) => {
  if (cond) {
    passed++;
    console.log('  ✔ ' + msg);
  } else {
    failed++;
    console.log('  ✘ ' + msg);
  }
};

/** 上下車限制（BoardLimit：-1 只可下車、1 只可上車）：挑站時用，不能搭的組合 fare/pair 回 40020 */
const canBoard = (s) => s.BoardLimit !== -1;
const canAlight = (s) => s.BoardLimit !== 1;

/** 預期失敗的呼叫：回 [HTTP 狀態, errorCode, 出錯的參數] */
async function apiFail(path, params = {}) {
  const url = base + '/txapi/' + path + '?' + new URLSearchParams(params);
  const res = await fetch(url, { headers: pat ? { Authorization: 'Bearer ' + pat } : {} });
  const j = await res.json().catch(() => ({}));
  return [res.status, j.errorCode, j.errorVars?.param];
}

async function api(path, params = {}) {
  const url = base + '/txapi/' + path + '?' + new URLSearchParams(params);
  const res = await fetch(url, { headers: pat ? { Authorization: 'Bearer ' + pat } : {} });
  const j = await res.json();
  if (!j.ok) {
    throw new Error(path + ' ' + JSON.stringify(params) + ' → ' + j.errorCode + ' ' + j.errorMsg);
  }
  return j.data;
}

/** 路線名完全相符的第一條 */
async function findRoute(q, scope) {
  const d = await api('public_bus_route/search', { q, scope });
  const r = d.Routes.find((x) => x.Match === 'exact');
  if (!r) throw new Error('找不到路線 ' + scope + ' ' + q);
  return r;
}

const zh = (n) => (n && n.Zh_tw) || '';

async function pair(sub, dir, from, to) {
  return api('public_bus_fare/pair', { subroute: sub, direction: dir, from, to });
}

/**
 * 上下車限制只看國道客運（BusRouteType 13）：市區公車與一般公路客運的 BoardLimit 都要是 0，StopBoarding 照 TDX 原值（307 有標「只可下車」的）。
 * 國道客運找有上下車限制的子路線，每一種組合挑幾組站查 fare/pair（站只出現一次的，避免環狀路線有別的站位可搭）。
 * 不能搭的要回 400／40020 且指出參數；可以搭的（只可上車的站上車、只可下車的站下車）照常回答
 */
async function checkBoarding() {
  const PER = 3; // 每種組合查幾組
  const kinds = [
    { name: '只可下車的站上車', a: (s) => s.BoardLimit === -1, b: canAlight, param: 'from', n: 0, bad: [] },
    { name: '只可上車的站下車', a: canBoard, b: (s) => s.BoardLimit === 1, param: 'to', n: 0, bad: [] },
    { name: '只可上車的站上車、只可下車的站下車', a: (s) => s.BoardLimit === 1, b: (s) => s.BoardLimit === -1, param: null, n: 0, bad: [] },
  ];
  let from = 0;
  const fromBad = [];
  let plain = 0;
  const marked = [];
  let raw = 0;
  for (const scope of ['TPE', 'NWT', 'THB', 'TNN']) {
    const { Routes } = await api('public_bus_route/list', { scope });
    for (const r of Routes.filter((x) => x.BusRouteType !== 13).slice(0, 15).concat(scope === 'TPE' ? [{ RouteUID: 'TPE16111' }] : [])) {
      const d = await api('public_bus_route/detail', { route: r.RouteUID });
      plain++;
      if (d.SubRoutes.some((x) => x.Stops.some((y) => y.BoardLimit !== 0))) marked.push(r.RouteUID);
      if (r.RouteUID === 'TPE16111') raw = d.SubRoutes.flatMap((x) => x.Stops).filter((y) => y.StopBoarding === -1).length;
    }
  }
  ok(!marked.length, `市區公車、一般公路客運 ${plain} 條都沒有上下車限制${marked.length ? '，不符 ' + marked.slice(0, 3).join('；') : ''}`);
  ok(raw > 0, `原值照存：307 有 ${raw} 個站牌的 StopBoarding 是 -1`);
  for (const scope of ['THB']) {
    const Routes = (await api('public_bus_route/list', { scope })).Routes.filter((x) => x.BusRouteType === 13);
    let looked = 0;
    const need = Object.fromEntries(kinds.map((k) => [k.name, PER]));
    for (const r of Routes) {
      if (looked++ >= 60 || !Object.values(need).some((n) => n > 0)) break;
      const d = await api('public_bus_route/detail', { route: r.RouteUID });
      for (const sub of d.SubRoutes.filter((s) => d.SubRoutes.filter((x) => x.SubRouteUID === s.SubRouteUID && x.Direction === s.Direction).length === 1)) {
        const once = sub.Stops.filter((s) => sub.Stops.filter((x) => x.StopUID === s.StopUID).length === 1);
        for (const k of kinds) {
          if (need[k.name] <= 0) continue;
          const a = once.find((s) => k.a(s) && once.some((x) => x.StopSequence > s.StopSequence && k.b(x)));
          const b = a && once.find((x) => x.StopSequence > a.StopSequence && k.b(x));
          if (!b) continue;
          need[k.name]--;
          k.n++;
          const q = { subroute: sub.SubRouteUID, direction: sub.Direction, from: a.StopUID, to: b.StopUID };
          const label = `${sub.SubRouteUID}/${sub.Direction} ${a.StopSequence}→${b.StopSequence}`;
          const [st, code, param] = await apiFail('public_bus_fare/pair', q);
          if (k.param ? st !== 400 || code !== 40020 || param !== k.param : st !== 200) k.bad.push(`${label} HTTP ${st} ${code ?? ''} ${param ?? ''}`);
          if (k.param === 'from') {
            from++;
            const [s2, c2] = await apiFail('public_bus_fare/from', { subroute: sub.SubRouteUID, direction: sub.Direction, from: a.StopUID });
            if (s2 !== 400 || c2 !== 40020) fromBad.push(`${label} HTTP ${s2} ${c2 ?? ''}`);
          }
        }
      }
    }
  }
  for (const k of kinds) {
    ok(k.n > 0 && !k.bad.length, `fare/pair ${k.name}：${k.n} 組都${k.param ? '回 40020（' + k.param + '）' : '照常回答'}${k.bad.length ? '，不符 ' + k.bad.slice(0, 3).join('；') : ''}`);
  }
  ok(from > 0 && !fromBad.length, `fare/from 只可下車的站上車：${from} 組都回 40020${fromBad.length ? '，不符 ' + fromBad.slice(0, 3).join('；') : ''}`);
}

async function main() {
  console.log('1. 臺北 307 往板橋的站序');
  const r307 = await findRoute('307', 'TPE');
  const d307 = await api('public_bus_route/detail', { route: r307.RouteUID });
  const toBq = d307.SubRoutes.find((s) => zh(s.Stops[s.Stops.length - 1].StopName).includes('板橋'));
  ok(!!toBq, `${r307.RouteUID} 有終點是板橋的子路線：${toBq ? toBq.SubRouteUID + ' 方向 ' + toBq.Direction + '，' + toBq.Stops.length + ' 站' : '—'}`);
  if (toBq) {
    console.log('    ' + toBq.Stops.slice(0, 3).map((s) => s.StopSequence + ' ' + zh(s.StopName)).join('、') + ' … '
      + toBq.Stops.slice(-2).map((s) => s.StopSequence + ' ' + zh(s.StopName)).join('、'));
    const seqs = toBq.Stops.map((s) => s.StopSequence);
    ok(seqs.every((v, i) => i === 0 || v > seqs[i - 1]), '站序遞增');
  }

  console.log('2. 某站牌經過哪些路線');
  const mid = toBq.Stops[Math.floor(toBq.Stops.length / 2)];
  const sd = await api('public_bus_stop/detail', { stop: mid.StopUID });
  const routes = sd.Stops[0].Routes;
  ok(routes.some((x) => x.RouteUID === r307.RouteUID && x.SubRouteUID === toBq.SubRouteUID), `${mid.StopUID} ${zh(mid.StopName)} 經過 ${routes.length} 條（含 307）`);
  console.log('    ' + routes.slice(0, 8).map((x) => zh(x.RouteName) + '（往' + zh(x.Headsign) + '）').join('、'));

  console.log('3. 公路客運某路線平日首班');
  const thb = await findRoute('1570', 'THB');
  const tt = await api('public_bus_route/timetable', { route: thb.RouteUID, direction: 0, week: 1 });
  const trips = tt.SubRoutes.flatMap((s) => s.Trips.map((t) => ({ ...t, sub: s.SubRouteUID })));
  trips.sort((a, b) => a.DepartureMinute - b.DepartureMinute);
  ok(trips.length > 0, `${thb.RouteUID} ${zh(thb.RouteName)} 星期一去程首班 ${trips[0] ? trips[0].DepartureTime + '（' + trips[0].sub + '）' : '—'}，共 ${trips.length} 班`);

  console.log('4. 新北藍38 兩站間全票');
  const bl = await findRoute('藍38', 'NWT');
  const dbl = await api('public_bus_route/detail', { route: bl.RouteUID });
  const s0 = dbl.SubRoutes[0];
  const f = await pair(s0.SubRouteUID, s0.Direction, s0.Stops[0].StopUID, s0.Stops[s0.Stops.length - 1].StopUID);
  ok(f.Price !== null, `${zh(f.From.StopName)} → ${zh(f.To.StopName)}：${JSON.stringify(f.Price)}（${f.Calculations.map((c) => c.Module).join('、')}，${f.FareStatus}）`);

  console.log('5. 基隆 302 預估到站要打的網址');
  const kee = await findRoute('302', 'KEE');
  const dk = await api('public_bus_route/detail', { route: kee.RouteUID });
  const eta = dk.SubRoutes[0].RealTime.EstimatedTimeOfArrival;
  ok(eta.includes('/api/basic/v2/Bus/EstimatedTimeOfArrival/City/Keelung') && eta.includes(encodeURIComponent(dk.SubRoutes[0].SubRouteUID)),
    `${eta}`);
  if (live) {
    const res = await fetch(base + eta, { headers: { Origin: base } });
    const list = await res.json();
    ok(Array.isArray(list) && list.every((x) => x.SubRouteUID === dk.SubRoutes[0].SubRouteUID), `實際打一次：HTTP ${res.status}，${Array.isArray(list) ? list.length : '?'} 筆`);
  }

  console.log('6. 段次的緩衝區規則（上車比照下一段、下車比照前一段、緩衝區內只收一段）');
  const fr = await api('public_bus_fare/route', { route: r307.RouteUID });
  for (const s of fr.SubRoutes) {
    const m = s.Modules.find((x) => x.Module === 'section' && x.BufferZones && x.BufferZones.length === 1);
    if (!m) continue;
    const z = m.BufferZones[0];
    const st = d307.SubRoutes.find((x) => x.SubRouteUID === s.SubRouteUID && x.Direction === s.Direction).Stops;
    // 挑站時避開不能上車（下車）的站：緩衝區端點有上下車限制時改用緩衝區內最近的一站
    const before = st.filter((x) => x.StopSequence < z.FromStopSequence && canBoard(x)).pop();
    const after = st.find((x) => x.StopSequence > z.ToStopSequence && canAlight(x));
    const inZone = st.filter((x) => x.StopSequence >= z.FromStopSequence && x.StopSequence <= z.ToStopSequence);
    const zoneBoard = inZone.find(canBoard);
    const zoneAlight = inZone.filter(canAlight).pop();
    const per = m.Params.per;
    const cases = [
      [before, zoneAlight, per, '緩衝區前上車、緩衝區內下車＝一段'],
      [before, after, per * 2, '跨過緩衝區＝兩段'],
      [zoneBoard, after, per, '緩衝區內上車、之後下車＝一段'],
      [zoneBoard, zoneAlight, per, '緩衝區內上下車＝一段'],
    ];
    for (const [a, b, want, label] of cases) {
      if (!a || !b || a.StopSequence >= b.StopSequence) continue;
      const p = await pair(s.SubRouteUID, s.Direction, a.StopUID, b.StopUID);
      ok(p.Price === want, `${s.SubRouteUID} ${a.StopSequence}→${b.StopSequence} ${label}：${p.Price}（應為 ${want}）`);
    }
  }

  console.log('7. 計費站區間：起迄不是計費站時找前後最近的計費站');
  const thbFare = await api('public_bus_fare/route', { route: thb.RouteUID });
  const dthb = await api('public_bus_route/detail', { route: thb.RouteUID });
  let tested = false;
  for (const s of thbFare.SubRoutes) {
    const m = s.Modules.find((x) => x.Module === 'stage' && x.FareStops && x.FareStops.length >= 2);
    if (!m) continue;
    const fare = new Set(m.FareStops.map((x) => x.StopSequence));
    const st = dthb.SubRoutes.find((x) => x.SubRouteUID === s.SubRouteUID && x.Direction === s.Direction).Stops;
    const non = st.filter((x) => !fare.has(x.StopSequence));
    const a = non.find((x) => canBoard(x) && x.StopSequence > Math.min(...fare));
    const b = a && [...non].reverse().find((x) => canAlight(x) && x.StopSequence > a.StopSequence && x.StopSequence < Math.max(...fare));
    if (!a || !b) continue;
    const p = await pair(s.SubRouteUID, s.Direction, a.StopUID, b.StopUID);
    const c = p.Calculations.find((x) => x.Basis && x.Basis.Rule === 'nearest_fare_stop');
    ok(p.Price === null || !!c, `${s.SubRouteUID} ${a.StopSequence}→${b.StopSequence}：${JSON.stringify(p.Price)}`
      + (c ? `（用計費站 ${c.Basis.FareStops[0].FromFareStopSequence}→${c.Basis.FareStops[0].ToFareStopSequence}）` : `（${p.FareStatus}）`));
    tested = true;
    break;
  }
  if (!tested) console.log('    （這條路線沒有可測的非計費站，略過）');

  console.log('8. 站牌搜尋：全形與半形、台與臺、空白與大小寫視為相同，% _ 不當萬用字元');
  const ss = (q) => api('public_bus_stop/search', { q, limit: 50 });
  const tpe = await ss('臺北車站');
  ok(tpe.Total > 0 && (await ss('台北車站')).Total === tpe.Total, `「臺北車站」與「台北車站」都是 ${tpe.Total} 個站位`);
  const withSt = tpe.Groups.find((g) => g.StationID !== null);
  if (withSt) {
    const st = await api('public_bus_stop/station', { stop: withSt.StopUIDs[0] });
    ok(st.StationID === withSt.StationID && st.Stops.map((x) => x.StopUID).sort().join() === [...withSt.StopUIDs].sort().join(),
      `搜尋結果以站位為單位：${zh(withSt.StationName)}（${withSt.Scope} ${withSt.StationID}）${withSt.StopUIDs.length} 個站牌與 station 一致`);
  }
  const paren = tpe.Groups.find((g) => /[(（]/.test(zh(g.StationName)));
  if (paren) {
    const name = zh(paren.StationName);
    const half = name.replace(/（/g, '(').replace(/）/g, ')');
    const full = name.replace(/\(/g, '（').replace(/\)/g, '）');
    for (const q of [half, full, half.replace('(', ' (')]) {
      const r = await ss(q);
      ok(r.Groups.some((g) => g.Match === 'exact' && g.StopUIDs.join() === paren.StopUIDs.join()), `「${q}」完全相符 ${name}`);
    }
    const en = paren.StationName.En || '';
    const words = en.split(/\s+/).filter(Boolean);
    if (words.length >= 2) {
      const q = words.slice(0, 2).join(' ').toUpperCase();
      const r = await ss(q);
      ok(r.Groups.some((g) => g.StopUIDs.join() === paren.StopUIDs.join()) && (await ss(q.replace(/\s+/g, '').toLowerCase())).Total === r.Total,
        `英文「${q}」找得到 ${name}（共 ${r.Total} 個站位，去空白、小寫相同）`);
    }
  } else {
    console.log('    （「臺北車站」沒有含括號的站名，略過括號比對）');
  }
  ok((await ss('臺北%車站')).Total === 0 && (await ss('臺北_站')).Total === 0, '「臺北%車站」「臺北_站」沒有結果（% _ 照字面比對）');

  console.log('9. 參數檢查與時刻格式');
  const sub307 = d307.SubRoutes[0];
  let [st, code] = await apiFail('public_bus_route/timetable', { route: r307.RouteUID, subroute: sub307.SubRouteUID, direction: sub307.Direction });
  ok(st === 400, `時刻表同時帶 route 與 subroute：HTTP ${st}（${code}）`);
  const other = dthb.SubRoutes[0].Stops.find((x) => !d307.SubRoutes.some((s) => s.Stops.some((y) => y.StopUID === x.StopUID)));
  [st, code] = await apiFail('public_bus_route/timetable', { route: r307.RouteUID, stop: other.StopUID });
  ok(st === 404, `時刻表的站牌不在這條路線上（${other.StopUID}）：HTTP ${st}（${code}）`);
  const bad = await fetch(base + '/txapi/public_bus_stop/search?q=%FF%FE', { headers: pat ? { Authorization: 'Bearer ' + pat } : {} });
  [st, code] = [bad.status, (await bad.json().catch(() => ({}))).errorCode];   // URLSearchParams 編不出不合法的 UTF-8，直接寫網址
  ok(st === 400, `搜尋字串不是合法 UTF-8：HTTP ${st}（${code}）`);
  for (const q of ['站', 'a', ' 1 ', '山 ']) {
    [st, code] = await apiFail('public_bus_stop/search', { q });
    ok(st === 400 && code === 40020, `站牌搜尋只有一個字「${q}」：HTTP ${st}（${code}）`);
  }
  for (const q of ['車站', 'st', '1 號']) ok((await ss(q)).Total > 0, `站牌搜尋兩個字「${q}」找得到`);
  ok((await api('public_bus_route/search', { q: '1', limit: 5 })).Total > 0, '路線搜尋一個字照樣找（1）');
  const times = d307.SubRoutes.flatMap((s) => [[s.FirstBusTime, s.FirstBusMinute], [s.LastBusTime, s.LastBusMinute]]).filter((x) => x[0] !== null);
  ok(times.length > 0 && times.every(([t, m]) => /^([01]\d|2[0-3]):[0-5]\d$/.test(t) && Number.isInteger(m) && t === `${String(Math.floor(m / 60) % 24).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`),
    `首末班時刻 00–23 時、分鐘數一致（${times.length} 筆，例 ${times[0] ? times[0].join(' / ') : '—'}）`);

  console.log('10. 上下車限制：只可下車的站不能上車、只可上車的站不能下車（只看國道客運，預期答案依 BoardLimit，不和其他票價 API 互比）');
  await checkBoarding();

  console.log(`\n通過 ${passed}，失敗 ${failed}`);
  process.exit(failed ? 1 : 0);
}

main().catch((e) => {
  console.error('錯誤：' + e.message);
  process.exit(1);
});
