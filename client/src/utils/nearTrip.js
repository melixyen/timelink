/**
 * 同一種搭法的前後班次（composables/useNearTrips.js 用）：查哪幾段時間、查到的怎麼接上去。
 * 分鐘一律從查詢那一天 0 時起算；一次最多查 range 分鐘，只看同一個營運日（04:00 起算）
 */
import { SERVICE_DAY_HOUR } from './serviceDay.js'

const DAY = 1440
const START = SERVICE_DAY_HOUR * 60
/** 從 0 時起算的分鐘 → 是第幾個營運日 */
const dayOf = (m) => Math.floor((m - START) / DAY)
const hm = (m) => `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`

/** 要查的時段：往後（d=1）看出發時刻，從這一班的下一分鐘起；往前（d=-1）看抵達時刻，到這一班的前一分鐘為止。沒有了回 null */
export function nearWindow(d, { dep, arr }, range) {
  if (d > 0) {
    const last = (dayOf(dep) + 1) * DAY + START - 1
    return dep + 1 > last ? null : { by: 'dep', from: dep + 1, to: Math.min(dep + range, last) }
  }
  const to = arr - 1
  const first = dayOf(dep) * DAY + START
  return to < first ? null : { by: 'arr', from: Math.max(to - range + 1, first, dayOf(to) * DAY + START), to }
}
/** 那一段沒有查到時接著查的下一段 */
export function moreWindow(d, { from, to }, { dep }, range) {
  if (d > 0) return dayOf(to + 1) > dayOf(dep) ? null : nearWindow(1, { dep: to }, range)
  return nearWindow(-1, { dep, arr: from }, range)
}
/** 時段 → API 參數；week 是查詢那一天的星期。半夜寫成前一個營運日的 24 時以後（時段不會跨營運日） */
export function windowParams({ by, from, to }, week) {
  const k = dayOf(from)
  return { by, week: (((Number(week) + k) % 7) + 7) % 7, start: hm(from - k * DAY), end: hm(to - k * DAY), day: k }
}

/** 方案裡每一個出發、抵達分鐘都加 n（不改原本的） */
export function moveMinutes(v, n) {
  if (!n || v === null || typeof v !== 'object') return v
  if (Array.isArray(v)) return v.map((x) => moveMinutes(x, n))
  return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, typeof x === 'number' && /^(Departure|Arrival)\w*Minute$/.test(k) ? x + n : moveMinutes(x, n)]))
}

/**
 * 查到的班次（journey 的分鐘和 edge 同一個起點）裡，接在 edge 這一班之後（d=1）或之前（d=-1）的，依出發先後排。
 * 抵達時刻和 edge 一樣的不算（後面接到同一班車，換了等於沒換）；抵達相同的留最晚出發的，早出發卻晚到的不列
 */
export function nearTrips(list, edge, d) {
  const out = []
  const late = list
    .filter((j) => (j.DepartureMinute - edge.DepartureMinute) * d > 0 && (d > 0 ? j.ArrivalMinute !== edge.ArrivalMinute : j.ArrivalMinute < edge.ArrivalMinute))
    .sort((a, b) => b.DepartureMinute - a.DepartureMinute || a.ArrivalMinute - b.ArrivalMinute)
  for (const j of late) if (!out.length || j.ArrivalMinute < out[0].ArrivalMinute) out.unshift(j)
  return out
}

/**
 * 查前後班用的路由字串：上下車的站與路線照原本的，台鐵、高鐵沒寫車種的補上這一班搭的（對號還是對號、區間車還是區間車）；
 * 公車不指定子路線（只差停靠方式的算同一種搭法，同查詢的算法）
 */
export function nearRoute({ route, Legs = [] }) {
  const out = []
  const toks = String(route).split('.')
  toks.forEach((tok, i) => {
    if (/^sub-/.test(tok) && /^(CITY|INTERCITY)-/.test(toks[i - 1])) return
    out.push(tok)
    if (!/^(TRA|THSR)$/.test(tok) || /^(local|express)$/.test(toks[i + 1])) return
    const cls = Legs.find((l) => l.Type === 'ride' && l.From?.StationUID === toks[i - 1])?.Class
    if (cls) out.push(cls)
  })
  return out.join('.')
}
