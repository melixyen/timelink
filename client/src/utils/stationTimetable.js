/**
 * 車站時刻表（車站路線表、日式車站時刻表）用的純函式：把 /txapi/app_station/timetable 的全日發車分成「路線＋方向」。
 *
 * 分組的路線＝列車離開本站以後走的那條路線：
 *   - 捷運、輕軌：發車本身的路線（LineUIDs[0]），後端的 Group 也是這樣分
 *   - 高鐵：只有一條路線，依方向分
 *   - 臺鐵：用路線站序（/txapi/finder/rail_stations）建路網，沿列車的路線（LineUIDs）從本站找到終點站，
 *     第一段走的路線就是這班的路線，所以轉乘站會自然分開（彰化北上：臺中線＝山線／西部幹線＝海線；
 *     二水往集集線、中洲往沙崙線等）。山海線（TripLine 1＝山線、2＝海線）用來排除另一條走廊。
 *     支線的主要到發站（列車從本站始發、終點在支線上，例如臺南往沙崙、新竹往內灣、六家）歸到那條支線。
 *     找不到路徑時（環島車起訖同站等）歸到本站的第一條路線
 * 方向用 TDX 的 Direction（臺鐵 0＝順行、1＝逆行；高鐵 0＝南下、1＝北上）
 * 只有真實時刻（DataTier＝real）的組可以打開；捷運有推算（平移、模擬）時刻的組不能打開
 */

/** 只有列車時刻表（有車次、可以查整班車各站時刻）的系統 */
export const TRAIN_SYSTEMS = ['TRA', 'THSR']

export function systemOfUid(uid) {
  const s = String(uid || '')
  const i = s.indexOf('-')
  return i > 0 ? s.slice(0, i) : s
}

/* ================= 臺鐵路網 ================= */

/**
 * 從路線站序建臺鐵路網：uid → [{ to, line }]（相鄰兩站，雙向）。
 * corridors：山線、海線兩條平行走廊的中間站（臺中線 WL-C 的起訖站是兩條線的分岔站；
 * 西部幹線在這兩站之間的車站是海線），給 TripLine 排除用
 * @param {Record<string, Array<{StationUID: string}>>} index lineStore.stationIndex
 * @param {Record<string, {IsBranch?: boolean}>} meta lineStore.lineMeta
 */
export function buildTraNet(index, meta = {}) {
  const adj = new Map()
  const lines = {}
  const add = (a, b, line) => {
    if (!adj.has(a)) adj.set(a, [])
    adj.get(a).push({ to: b, line })
  }
  Object.entries(index || {}).forEach(([uid, stations]) => {
    if (systemOfUid(uid) !== 'TRA' || !Array.isArray(stations)) return
    const list = stations.map((s) => s.StationUID).filter(Boolean)
    lines[uid] = list
    for (let i = 1; i < list.length; i += 1) {
      add(list[i - 1], list[i], uid)
      add(list[i], list[i - 1], uid)
    }
  })
  // 山線（臺中線）與海線：臺中線的起訖站之間，西部幹線上的中間站＝海線
  const mountain = new Set()
  const coast = new Set()
  const wlc = lines['TRA-WL-C']
  const wl = lines['TRA-WL']
  if (wlc && wlc.length > 2 && wl) {
    wlc.slice(1, -1).forEach((u) => mountain.add(u))
    const a = wl.indexOf(wlc[0])
    const b = wl.indexOf(wlc[wlc.length - 1])
    if (a >= 0 && b >= 0) {
      const [lo, hi] = a < b ? [a, b] : [b, a]
      wl.slice(lo + 1, hi).forEach((u) => {
        if (!mountain.has(u)) coast.add(u)
      })
    }
  }
  const branch = new Set(Object.keys(meta).filter((uid) => meta[uid]?.IsBranch && systemOfUid(uid) === 'TRA'))
  // 車站 → 經過的路線（代表路線用）
  const stLines = new Map()
  Object.entries(lines).forEach(([uid, list]) =>
    list.forEach((u) => {
      if (!stLines.has(u)) stLines.set(u, new Set())
      stLines.get(u).add(uid)
    }),
  )
  return { adj, lines, mountain, coast, branch, stLines }
}

/**
 * 從 from 沿 allowed 路線找到 to 的最短路徑（站數），回傳經過的路線（依序、每段一筆），找不到回 null。
 * block：不能經過的車站（山海線的另一條走廊）
 */
function traPath(net, from, to, allowed, block) {
  if (!from || !to || from === to) return null
  const prev = new Map([[from, null]])
  const queue = [from]
  while (queue.length) {
    const u = queue.shift()
    if (u === to) break
    for (const e of net.adj.get(u) || []) {
      if (prev.has(e.to)) continue
      if (allowed && !allowed.has(e.line)) continue
      if (block && block.has(e.to) && e.to !== to) continue
      prev.set(e.to, { from: u, line: e.line })
      queue.push(e.to)
    }
  }
  if (!prev.has(to)) return null
  const out = []
  for (let u = to; prev.get(u); u = prev.get(u).from) out.unshift(prev.get(u).line)
  return out
}

/** 臺鐵一班車離開本站以後走的路線（分組用）；找不到回 '' */
export function traAheadLine(net, stationUid, dep, cache) {
  const dest = dep?.Destination?.StationUID
  const tripLine = Number(dep?.TripLine || 0)
  const lines = (dep?.LineUIDs || []).filter((l) => net.lines[l])
  const key = `${stationUid}|${dest}|${tripLine}|${lines.join(',')}|${dep?.Origin?.StationUID === stationUid ? 1 : 0}`
  if (cache?.has(key)) return cache.get(key)
  const block = tripLine === 1 ? net.coast : tripLine === 2 ? net.mountain : null
  let path = traPath(net, stationUid, dest, lines.length ? new Set(lines) : null, block)
  if (!path && lines.length) path = traPath(net, stationUid, dest, null, block)
  let line = path ? path[0] : ''
  // 支線的主要到發站：本站始發、終點在支線上 → 歸到那條支線
  if (path && dep?.Origin?.StationUID === stationUid) {
    const last = path[path.length - 1]
    if (net.branch.has(last) && last !== line) line = last
  }
  cache?.set(key, line)
  return line
}

/**
 * 臺鐵一班車從本站到終點站的代表路線（和查詢結果搭乘段的 LineUID 同樣的優先順序，見後端 app_trip/direct 說明）：
 *   1. 本站和終點站在同一條路線上 → 那條（好幾條時：山海線依 TripLine，否則取兩站之間站數較多的）
 *   2. 終點站或本站有兩條以上路線 → 列車在那一站行駛的路線（例如臺北往臺東＝東部幹線）
 *   3. 其他：經過站數最多的路線
 * 找不到回 ''
 */
export function traMainLine(net, stationUid, dep, cache) {
  const dest = dep?.Destination?.StationUID
  if (!net || !dest || dest === stationUid) return ''
  const tripLine = Number(dep?.TripLine || 0)
  const allowed = (dep?.LineUIDs || []).filter((l) => net.lines[l])
  const key = `${stationUid}|${dest}|${tripLine}|${allowed.join(',')}`
  if (cache?.has(key)) return cache.get(key)
  const a = net.stLines.get(stationUid) || new Set()
  const b = net.stLines.get(dest) || new Set()
  const pool = allowed.length ? allowed : Object.keys(net.lines)
  let line = ''
  const common = pool.filter((l) => a.has(l) && b.has(l))
  if (common.length) {
    if (tripLine === 1 && common.includes('TRA-WL-C')) line = 'TRA-WL-C'
    else if (tripLine === 2 && common.includes('TRA-WL')) line = 'TRA-WL'
    else {
      const span = (l) => Math.abs(net.lines[l].indexOf(stationUid) - net.lines[l].indexOf(dest))
      line = common.slice().sort((x, y) => span(y) - span(x))[0]
    }
  } else {
    const block = tripLine === 1 ? net.coast : tripLine === 2 ? net.mountain : null
    let path = traPath(net, stationUid, dest, allowed.length ? new Set(allowed) : null, block)
    if (!path && allowed.length) path = traPath(net, stationUid, dest, null, block)
    if (path && path.length) {
      if (b.size > 1) line = path[path.length - 1]
      else if (a.size > 1) line = path[0]
      else {
        const n = new Map()
        path.forEach((l) => n.set(l, (n.get(l) || 0) + 1))
        line = Array.from(n.entries()).sort((x, y) => y[1] - x[1])[0][0]
      }
    }
  }
  cache?.set(key, line)
  return line
}

/* ================= 分組 ================= */

/**
 * 全日發車 → 路線＋方向的組。
 * @param {object} data app_station/timetable 的 data（Station、departures）
 * @param {{ net?: object, lineOrder?: (uid: string) => number }} opt
 * @returns {Array<{ key, line, dir, system, rows, real, dests }>} 依路線順序、方向排列
 */
export function groupStationDepartures(data, opt = {}) {
  const station = data?.Station || {}
  const uid = station.StationUID || ''
  const sys = station.System || systemOfUid(uid)
  const stationLines = station.Lines || []
  const rows = data?.departures || []
  const cache = new Map()
  const groups = new Map()
  rows.forEach((d) => {
    let line = ''
    if (sys === 'TRA' && opt.net) line = traAheadLine(opt.net, uid, d, cache)
    if (!line) line = sys === 'TRA' || sys === 'THSR' ? stationLines.find((l) => (d.LineUIDs || []).includes(l)) || stationLines[0] || (d.LineUIDs || [])[0] || sys : (d.LineUIDs || [])[0] || stationLines[0] || sys
    const dir = String(d.Direction ?? '')
    const key = `${line}|${dir}`
    if (!groups.has(key)) groups.set(key, { key, line, dir, system: sys, rows: [], dests: [] })
    groups.get(key).rows.push(d)
  })
  const list = Array.from(groups.values())
  list.forEach((g) => {
    g.real = g.rows.length > 0 && g.rows.every((r) => r.DataTier === 'real')
    const count = new Map()
    g.rows.forEach((r) => {
      const u = r.Destination?.StationUID
      if (!u) return
      const c = count.get(u) || { uid: u, name: r.Destination.StationName, n: 0 }
      c.n += 1
      count.set(u, c)
    })
    g.dests = Array.from(count.values()).sort((a, b) => b.n - a.n)
    g.rows.sort((a, b) => a.DepartureMinute - b.DepartureMinute)
  })
  // 環狀線：兩個方向的終點一樣時加上最常見的下一站
  const byDest = new Map()
  list.forEach((g) => {
    const k = `${g.line}|${g.dests.slice(0, 3).map((d) => d.uid).join(',')}`
    if (!byDest.has(k)) byDest.set(k, [])
    byDest.get(k).push(g)
  })
  byDest.forEach((gs) => {
    if (gs.length < 2) return
    gs.forEach((g) => {
      const n = new Map()
      g.rows.forEach((r) => {
        const u = r.NextStation?.StationUID
        if (u) n.set(u, { uid: u, name: r.NextStation.StationName, n: (n.get(u)?.n || 0) + 1 })
      })
      g.via = Array.from(n.values()).sort((a, b) => b.n - a.n)[0] || null
    })
  })
  const order = opt.lineOrder || (() => 0)
  return list.sort((a, b) => order(a.line) - order(b.line) || a.line.localeCompare(b.line) || a.dir.localeCompare(b.dir))
}

/* ================= 日式時刻表 ================= */

/** 時刻 → 每小時一排：[{ hour（0～23）, items }]，依營運日的分鐘數排序（深夜 00～03 時排在最後） */
export function hourRows(rows) {
  const map = new Map()
  ;(rows || []).forEach((r) => {
    const min = Number(r.DepartureMinute)
    if (!Number.isFinite(min)) return
    const h = Math.floor(min / 60)
    if (!map.has(h)) map.set(h, [])
    map.get(h).push(r)
  })
  return Array.from(map.entries())
    .sort((a, b) => a[0] - b[0])
    .map(([h, items]) => ({ key: h, hour: ((h % 24) + 24) % 24, items }))
}

/** 分鐘（兩位數）：DepartureTime「HH:MM」的分 */
export function minuteOf(r) {
  const m = /^(\d{1,2}):(\d{2})/.exec(String(r?.DepartureTime || ''))
  if (m) return m[2]
  const n = Number(r?.DepartureMinute)
  return Number.isFinite(n) ? String(((n % 60) + 60) % 60).padStart(2, '0') : ''
}

/**
 * 車種的顏色等級（日式時刻表的字色、底色）：
 *   ltd＝自強、普悠瑪、太魯閣（紅字）；emu3000＝自強 3000（紅底白字）；kuang＝莒光（橘）；
 *   fast＝區間快（綠）；slow＝復興、普快（藍）；local＝區間、捷運普通車；thsr＝高鐵；express＝捷運直達車等
 */
export function typeTone(r) {
  const sys = r?.System || ''
  if (sys === 'THSR') return 'thsr'
  const code = String(r?.TrainType?.Code || '')
  const name = [r?.TrainType?.Name?.Zh_tw, r?.TrainType?.Name?.En, typeof r?.TrainType?.Name === 'string' ? r.TrainType.Name : '', r?.ClassLabel]
    .filter(Boolean)
    .join(' ')
  if (sys === 'TRA') {
    if (/3000/.test(name)) return 'emu3000'
    if (/普悠瑪|太魯閣|自強|Tze-?Chiang|Puyuma|Taroko/i.test(name)) return 'ltd'
    if (/莒光|Chu-?Kuang/i.test(name)) return 'kuang'
    if (/區間快|Fast Local/i.test(name)) return 'fast'
    if (/復興|普快|Fu-?Hsing|Ordinary/i.test(name)) return 'slow'
    if (/^1[0-2]/.test(code)) return 'ltd'
    return 'local'
  }
  return r?.Class === 'express' ? 'express' : 'local'
}

/** 每日行駛之類不需要附註的文字 */
const PLAIN_NOTE = /^\s*(每日行駛|每日開行|daily)[。.\s]*$/i

/** 附註：去掉空白與「每日行駛」，沒有附註回空字串 */
export function noteText(r) {
  const s = String(r?.Note || '').trim()
  return !s || PLAIN_NOTE.test(s) ? '' : s
}
