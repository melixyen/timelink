/**
 * 公車起訖查詢（public_bus_od/plan）的前端共用：端點寫法、API 參數、連到路線頁的網址、摘要文字。
 * 不依賴 Vue，node:test 直接測（client/tests/bus/busOd.test.js）。
 *
 * 端點（網址 #/bus?m=od&from=…&to=… 的值）：
 *   s:<Scope>:<StationID>      站位（站名搜尋、地圖上點一個站位）；站名搜尋併成一筆的同名站位可以有好幾個，逗號分隔
 *   p:<StopUID>                站牌（沒有站位代碼的站）
 *   g:<lat>,<lon>,<半徑公尺>    地圖選點或目前位置
 */

import { distanceM } from './busBoardPick.js'

export const OD_RADII = [200, 300, 500]
export const OD_RADIUS_DEFAULT = 300

/** 端點字串 → { kind: 'station'|'stop'|'geo', … }；格式不對回 null */
export function parseOdEnd(spec) {
  const s = String(spec || '').trim()
  if (/^s:/i.test(s)) {
    const keys = s.slice(2).split(',').map((x) => /^([A-Z]{3}):([^:,]+)$/i.exec(x))
    if (keys.some((x) => !x || x[2] === '0')) return null
    const [key, ...more] = keys.map((x) => `${x[1].toUpperCase()}:${x[2]}`)
    return { kind: 'station', scope: key.slice(0, 3), station: key.slice(4), key, ...(more.length ? { more } : {}) }
  }
  let m = /^p:([A-Z]{3}[A-Za-z0-9_-]+)$/i.exec(s)
  if (m) return { kind: 'stop', stop: m[1].toUpperCase() }
  m = /^g:(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)(?:,(\d+))?$/.exec(s)
  if (m) {
    const lat = Number(m[1])
    const lon = Number(m[2])
    const r = m[3] ? Number(m[3]) : OD_RADIUS_DEFAULT
    if (lat < -90 || lat > 90 || lon < -180 || lon > 180 || r < 1 || r > 1000) return null
    return { kind: 'geo', lat, lon, r }
  }
  return null
}

/** { kind, … } → 端點字串（座標取 5 位小數） */
export function formatOdEnd(e) {
  if (!e) return ''
  if (e.kind === 'station') return `s:${[`${e.scope}:${e.station}`, ...(e.more || [])].join(',')}`
  if (e.kind === 'stop') return `p:${e.stop}`
  if (e.kind === 'geo') return `g:${Number(e.lat).toFixed(5)},${Number(e.lon).toFixed(5)},${Math.round(e.r || OD_RADIUS_DEFAULT)}`
  return ''
}

/** 同名、彼此這麼近的站位（公尺）是同一個地方：馬路兩側、不同縣市各自登記、不同業者 */
export const SAME_PLACE_M = 300
/** 後端從一個站位往外，把這麼近的同名站位一起算（busod.php 的 APP_BUS_OD_SAME_NAME_M 是 100，它用平均座標量，這裡抓緊一點） */
const COVERED_M = 80

/** 站名搜尋的站位：同一個地方的同名站位併成一筆（市區公車、公路客運分開），`Same` 是併進來的全部，第一個是自己 */
export function mergeStops(groups) {
  const out = []
  for (const g of groups || []) {
    const at = g.Position && out.find((x) =>
      x.Position && x.StationName?.Zh_tw === g.StationName?.Zh_tw && (x.Scope === 'THB') === (g.Scope === 'THB') &&
      distanceM(x.Position.Lat, x.Position.Lon, g.Position.Lat, g.Position.Lon) <= SAME_PLACE_M)
    if (at) at.Same.push(g)
    else out.push({ ...g, Same: [g] })
  }
  return out
}

/** 路線上的一支站牌 → 它那個地方（同打字找到的那一筆，見 mergeStops，自己排第一個）；groups 是用它的站名搜尋的結果，裡面沒有它時就只有這一支 */
export function placeOfStop(groups, stop) {
  const own = (groups || []).find((g) => g.StopUIDs.includes(stop.StopUID))
  if (!own) return { Scope: stop.StopUID.slice(0, 3), StationID: stop.StationID, StopUIDs: [stop.StopUID] }
  return mergeStops([own, ...groups.filter((g) => g !== own)])[0]
}

const hasStation = (g) => !!g.StationID && String(g.StationID) !== '0' && !/[:,]/.test(g.StationID)

/** 站位（mergeStops 併過的也可以）→ 要寫進代碼的站位：併進來的，後端從前面的帶不到的也要寫，選了才會全部算到 */
export function stationKeys(g) {
  const keys = []
  for (const x of (g.Same || [g]).filter(hasStation)) {
    const covered = keys.some((k) => k.StationID === x.StationID ||
      (k.Position && x.Position && distanceM(k.Position.Lat, k.Position.Lon, x.Position.Lat, x.Position.Lon) <= COVERED_M))
    if (!covered) keys.push(x)
  }
  return keys
}

/** 站位 → 端點字串 */
export function stopSpec(g) {
  const keys = stationKeys(g)
  if (!keys.length) return formatOdEnd({ kind: 'stop', stop: g.StopUIDs[0] })
  return `s:${keys.map((k) => `${k.Scope}:${k.StationID}`).join(',')}`
}

/** 起訖欄位（components/EndField.vue）用的寫法，同 utils/tripEnd.js 的 tripCodes */
export const odCodes = { parse: parseOdEnd, stop: stopSpec, point: (lat, lon, r) => formatOdEnd({ kind: 'geo', lat, lon, r }) }

/** 起訖兩個端點字串 → public_bus_od/plan 的參數；任一端格式不對回 null */
export function odParams(fromSpec, toSpec, limit) {
  const out = {}
  for (const [p, spec] of [['from', fromSpec], ['to', toSpec]]) {
    const e = parseOdEnd(spec)
    if (!e) return null
    if (e.kind === 'station') out[`${p}_station`] = [e.key, ...(e.more || [])].join(',')
    else if (e.kind === 'stop') out[`${p}_stop`] = e.stop
    else {
      out[`${p}_lat`] = e.lat.toFixed(5)
      out[`${p}_lon`] = e.lon.toFixed(5)
      out[`${p}_r`] = String(e.r)
    }
  }
  if (limit) out.limit = String(limit)
  return out
}

/** 快取鍵（同樣的起訖不重打） */
export function odKey(fromSpec, toSpec, limit) {
  return `${fromSpec}|${toSpec}|${limit || ''}`
}

/**
 * 乘車段 → 路線頁網址：方向、子路線、變體固定，hl＝上車站（標上車、各站票價、本站時刻），to＝下車站（標下車、區段底色）
 */
export function odLegRoute(leg) {
  return {
    path: `/bus/route/${leg.RouteUID}`,
    query: {
      d: String(leg.Direction),
      sub: leg.SubRouteUID,
      v: String(leg.Variant ?? 0),
      hl: leg.From?.StopUID,
      to: leg.To?.StopUID,
    },
  }
}

/** 方案的乘車段 */
export function odRides(j) {
  return (j?.Legs || []).filter((l) => l.Type === 'ride')
}

/** 方案的路線名串（「218 → 三峽-捷運台大醫院站」），給圖表、無障礙文字用 */
export function odRouteText(j, name = (o) => o?.Zh_tw || '') {
  return odRides(j)
    .map((l) => name(l.RouteName))
    .join(' → ')
}

/** 全票合計的顯示：{ text: '$30'|'$230 起'|'', missing: 有段查不到 } */
export function odFareTotal(j, fmt = (n) => `$${n}`) {
  const f = j?.Fare
  if (!f?.Segments?.length) return { text: '', missing: false }
  if (typeof f.Total !== 'number') return { text: '', missing: true }
  return { text: `${fmt(f.Total)}${f.TotalVaries ? '+' : ''}`, missing: false, varies: !!f.TotalVaries, value: f.Total }
}

/** 單段票價：{ price: 數字|null, prices: [..]|null, noSale } */
export function odLegFare(j, leg) {
  const seg = j?.Fare?.Segments?.[leg?.FareSegment]
  if (!seg) return { price: null, prices: null, noSale: false }
  return { price: typeof seg.Price === 'number' ? seg.Price : null, prices: seg.Prices || null, noSale: !!seg.NoSale }
}

/** 營運時段文字「06:50–17:00」（沒有資料回空字串） */
export function odServiceText(s) {
  if (!s || !s.FirstTime || !s.LastTime) return ''
  return `${s.FirstTime}–${s.LastTime}`
}

/** 快速排序：fastest（估計時間）、stops（站數）、cheapest（全票合計，查不到的排最後）；同值保持後端順序 */
export function sortOdJourneys(list, by) {
  const arr = (list || []).map((j, i) => ({ j, i }))
  const val = (j) => {
    if (by === 'stops') return j.Stops
    if (by === 'cheapest') return typeof j.Fare?.Total === 'number' ? j.Fare.Total : Infinity
    if (by === 'fastest') return j.EstMinutes
    return null
  }
  if (!by || by === 'default') return arr.map((x) => x.j)
  arr.sort((a, b) => {
    const va = val(a.j)
    const vb = val(b.j)
    return va === vb ? a.i - b.i : va < vb ? -1 : 1
  })
  return arr.map((x) => x.j)
}

/** 圖表欄的區段：[{ kind: 'walk'|'ride', minutes, label, scope }]，高度依分鐘數 */
export function odChartBlocks(j, name = (o) => o?.Zh_tw || '') {
  return (j?.Legs || []).map((l) =>
    l.Type === 'ride'
      ? { kind: 'ride', minutes: Math.max(1, l.EstMinutes || 0), label: name(l.RouteName), scope: l.Scope, limited: !!l.Service?.Limited }
      : { kind: 'walk', minutes: Math.max(1, l.Minutes || 0), label: `${l.Meters}m` },
  )
}
