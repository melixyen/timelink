/**
 * 完整動線頁（#/trip）：網址參數，以及把 app_trip/plan 的一個方案攤成一條從起點到終點的時間軸。
 * 不依賴 Vue，node:test 直接測（client/tests/trip/trip.test.js）。
 *
 * 網址參數的名稱、寫法和 app_trip/plan 的參數完全一樣，手動查詢、AI 助理的卡片、分享的網址都是同一個查詢；
 * 另外 n＝第幾個方案（從卡片點過來時標出那一個）。
 */

const END_KEYS = ['', '_place', '_scope', '_lat', '_lon']
export const TRIP_KEYS = [...['from', 'to'].flatMap((p) => END_KEYS.map((k) => p + k)), 'date', 'time', 'by', 'only', 'prefer', 'no_hsr', 'no_express', 'max_transfers']

/** 網址或查詢條件 → app_trip/plan 的參數（只留認得的、有值的，順序固定） */
export function tripParams(query) {
  const out = {}
  for (const k of TRIP_KEYS) {
    const v = Array.isArray(query[k]) ? query[k][0] : query[k]
    if (v !== undefined && v !== null && v !== '') out[k] = String(v)
  }
  return out
}

const hasEnd = (q, p) => !!(q[p] || q[`${p}_place`] || (q[`${p}_lat`] && q[`${p}_lon`]))
/** 起點、終點都有才查 */
export const isTripQuery = (q) => hasEnd(q, 'from') && hasEnd(q, 'to')

/** 同樣的條件不重查用的鍵 */
export const tripKey = (params) => new URLSearchParams(params).toString()

/** 查過的條件＋後端實際用的日期、時刻（At）→ 可以重現同一個結果的網址參數；n：第幾個方案 */
export function tripLink(params, at, n) {
  const query = tripParams({ ...params, ...(at ? { date: at.Date, time: at.Time, by: at.By } : {}) })
  return { path: '/trip', query: n ? { ...query, n: String(n) } : query }
}

/** 'YYYY-MM-DD' 相差幾天 */
const daysApart = (a, b) => Math.round((Date.parse(`${a}T00:00:00Z`) - Date.parse(`${b}T00:00:00Z`)) / 86400000)

/**
 * 一個方案（app_trip/plan 的 Cards 之一）→ 依序的列。分鐘都從查詢的那一天（At.Date）0 時起算，超過 1440 是隔天：
 *   { kind: 'end', side: 'from'|'to', minute, est }                            起點或終點（不是車站、站牌時才有）
 *   { kind: 'stop', mode: 'rail'|'bus', point, leg, minute, est }              上車、下車的車站或站牌；point 是那一段的 From／To
 *   { kind: 'ride', mode, leg, journey, index, from, to, minutes, est }        一段搭乘；leg、journey 是 API 給的原始資料
 *   { kind: 'move', walk, wait, meters, far, same, legs }                      中間的步行、候車；far：走不到又沒有公車，要自行前往
 */
export function tripRows(card, at) {
  const shift = at?.Day && at?.Date ? daysApart(at.Day, at.Date) * 1440 : 0
  const segs = []
  const busSegs = (journey, times) => {
    ;(journey.Legs || []).forEach((leg, index) => {
      if (leg.Type !== 'ride') segs.push({ walk: leg.Minutes || 0, meters: leg.Meters, leg, mode: 'bus' })
      else segs.push({ mode: 'bus', leg, journey, index, from: times[index].DepartureMinute + shift, to: times[index].ArrivalMinute + shift, est: [true, true] })
    })
  }
  const access = (x) => {
    if (x.Bus?.Journey) busSegs(x.Bus.Journey, x.Bus.Times)
    else if (x.Access) segs.push({ walk: x.Minutes, meters: x.Meters, far: x.Access === 'ride' })
  }
  if (card.Kind === 'bus') busSegs(card.Journey, card.Times)
  else {
    access(card.Start)
    const off = card.RailMinute - card.Journey.DepartureMinute + shift
    card.Journey.Legs.forEach((leg, index) => {
      if (leg.Type !== 'ride') segs.push({ walk: Number(leg.Minutes) || 0, leg, index, mode: 'rail' })
      else {
        const est = [leg.DepartureSource !== 'timetable', leg.ArrivalSource !== 'timetable']
        segs.push({ mode: 'rail', leg, journey: card.Journey, index, from: leg.DepartureMinute + off, to: leg.ArrivalMinute + off, est })
      }
    })
    access(card.Goal)
  }

  const rows = []
  const walks = []
  let last = null
  const move = (gap) => {
    const walk = walks.reduce((n, s) => n + s.walk, 0)
    const known = walks.filter((s) => typeof s.meters === 'number')
    return {
      kind: 'move', walk, wait: Math.max(0, gap - walk), far: walks.some((s) => s.far), same: !walks.length,
      meters: known.length && known.length === walks.length ? known.reduce((n, s) => n + s.meters, 0) : null,
      legs: walks.splice(0).filter((s) => s.mode === 'rail'),
    }
  }
  const estStart = card.Kind === 'bus' || !!card.Start.Access
  for (const s of segs) {
    if (!s.journey) {
      walks.push(s)
      continue
    }
    if (last) rows.push(move(s.from - last.to))
    else if (walks.length) {
      const walk = walks.reduce((n, x) => n + x.walk, 0)
      const start = estStart ? card.DepartureMinute + shift : s.from - walk
      rows.push({ kind: 'end', side: 'from', minute: start, est: true }, move(s.from - start))
    }
    rows.push({ kind: 'stop', mode: s.mode, point: s.leg.From, leg: s.leg, minute: s.from, est: s.est[0] })
    rows.push({ kind: 'ride', mode: s.mode, leg: s.leg, journey: s.journey, index: s.index, from: s.from, to: s.to, minutes: s.to - s.from, est: s.est[0] || s.est[1] })
    rows.push({ kind: 'stop', mode: s.mode, point: s.leg.To, leg: s.leg, minute: s.to, est: s.est[1] })
    last = s
  }
  if (last && walks.length) {
    const walk = walks.reduce((n, s) => n + s.walk, 0)
    rows.push(move(walk), { kind: 'end', side: 'to', minute: last.to + walk, est: true })
  }
  return rows
}

/** 整趟的摘要：幾分到幾分、轉乘幾次、票價合計（有一段沒有票價資料時 total 是 null）；varies：公車有的班次票價不同，total 是最低的 */
export function tripSummary(card, rows) {
  const points = rows.filter((r) => r.minute !== undefined)
  const [a, b] = [points[0], points.at(-1)]
  const parts = [card.Start?.Bus?.Journey, card.Journey, card.Goal?.Bus?.Journey].filter(Boolean)
  const totals = parts.map((j) => j.Fare?.Total)
  return {
    from: a.minute, to: b.minute, estFrom: a.est, estTo: b.est, minutes: b.minute - a.minute,
    transfers: rows.filter((r) => r.kind === 'ride').length - 1,
    total: totals.every((n) => typeof n === 'number') ? totals.reduce((n, x) => n + x, 0) : null,
    varies: parts.some((j) => j.Fare?.TotalVaries),
  }
}

/**
 * 公車段 → 這條路線的站牌列（public_bus_route/detail 的 data）：同一個子路線、方向、變體的整條站序，標出搭乘範圍。
 * 用站序認上下車的站（環狀路線同一支站牌會出現兩次），站序對不上（資料更新過）時才用站牌找；找不到這條站序或上下車的站回空陣列
 */
export function busStopRows(detail, leg) {
  const sub = (detail?.SubRoutes || []).find((s) => s.SubRouteUID === leg.SubRouteUID && s.Direction === leg.Direction && s.Variant === leg.Variant)
  const stops = sub?.Stops || []
  const find = (end, after) => {
    const same = (s, i) => i > after && s.StopUID === end.StopUID
    const i = stops.findIndex((s, k) => same(s, k) && s.StopSequence === end.StopSequence)
    return i >= 0 ? i : stops.findIndex(same)
  }
  const a = find(leg.From, -1)
  const b = a < 0 ? -1 : find(leg.To, a)
  if (b < 0) return []
  return stops.map((s, i) => ({ stop: s, inRide: i >= a && i <= b, board: i === a, alight: i === b }))
}
