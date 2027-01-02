/**
 * 首頁起訖的代碼：和路由字串（utils/routeCode.js）、app_trip/trips 的 from／to 是同一套寫法。不依賴 Vue，node:test 直接測（client/tests/trip/tripEnd.test.js）。
 *   TRA-1000                   車站（StationUID）
 *   STOP-<StopUID>             站牌
 *   BUS-<縣市>-<StationID>      站位（同一個地點的幾支站牌）；同一個地方登記成好幾個站位時接著寫：BUS-TPE-1793-NWT-50041
 *   GEO-<緯度>-<經度>           座標，乘以十萬的整數（路由字串用 . 分段，不能有小數點）；可再接 -<半徑公尺>，這一端的站牌範圍（沒寫時用進階條件的站牌範圍）
 * 有代碼＝鎖定了；沒有代碼、只有文字＝查詢時由後端比對
 */
import { distance } from '@/ai/resolve'
import { OD_RADIUS_DEFAULT, stationKeys } from '@/utils/busOd'

/** 代碼 → { kind: 'rail'|'stop'|'station'|'geo', … }；空的、寫錯的回 null */
export function parseEnd(code) {
  const s = String(code || '')
  if (!s) return null
  let m = /^STOP-([A-Z]{3}[A-Za-z0-9-]+)$/.exec(s)
  if (m) return { kind: 'stop', stop: m[1] }
  if (/^BUS(-[A-Z]{3}-[A-Za-z0-9]+)+$/.test(s)) {
    const [first, ...more] = [...s.matchAll(/-([A-Z]{3})-([A-Za-z0-9]+)/g)].map((x) => ({ scope: x[1], station: x[2] }))
    return [first, ...more].some((x) => x.station === '0') ? null : { kind: 'station', ...first, ...(more.length ? { more } : {}) }
  }
  m = /^GEO-(\d{6,7})-(\d{7,8})(?:-(\d{1,4}))?$/.exec(s)
  if (m) return { kind: 'geo', lat: Number(m[1]) / 1e5, lon: Number(m[2]) / 1e5, ...(m[3] ? { r: Number(m[3]) } : {}) }
  if (/^(STOP|BUS|GEO)-/.test(s)) return null
  return /^[A-Z]+-[A-Za-z0-9-]+$/.test(s) ? { kind: 'rail', uid: s } : null
}

/** 起訖欄位（components/EndField.vue）用的寫法：讀代碼、站位 → 代碼、座標 → 代碼。公車客運的起訖用 utils/busOd.js 的 odCodes */
export const tripCodes = { parse: parseEnd, stop: (g) => stopCode(g), point: (lat, lon, r) => geoCode(lat, lon, r) }

/** 讀出來的站牌、站位 → 代碼（記住站牌在哪個縣市用，stores/bus.js 的 cityOf） */
export const placeCode = (e) => (e.kind === 'station' ? `BUS-${e.scope}-${e.station}` : `STOP-${e.stop}`)

export const isRailEnd = (code) => parseEnd(code)?.kind === 'rail'

/** 座標 → 代碼；有 r（公尺）時接在後面，這一端只算這麼遠以內的站牌 */
export const geoCode = (lat, lon, r) => `GEO-${Math.round(Number(lat) * 1e5)}-${Math.round(Number(lon) * 1e5)}${r ? `-${Math.round(r)}` : ''}`

/** public_bus_stop 的站位（search 的 Groups、nearby 的 Stations）→ 代碼：沒有站位代碼的用第一支站牌 */
export function busStationCode(g) {
  return g.StationID && g.StationID !== '0' ? `BUS-${g.Scope}-${g.StationID}` : `STOP-${g.StopUIDs[0]}`
}

/** 清單上併成一筆的站位（mergeStops）→ 代碼：選了那一筆，裡面的站牌全部算進去 */
export function stopCode(g) {
  const keys = stationKeys(g)
  return keys.length ? `BUS-${keys.map((k) => `${k.Scope}-${k.StationID}`).join('-')}` : busStationCode(g)
}

/** 某一點附近 radius 公尺內的車站，近的在前：[{ station, meters }] */
export function stationsNear(stations, lat, lon, radius) {
  return stations
    .filter((s) => s.Position)
    .map((station) => ({ station, meters: Math.round(distance({ lat, lon }, { lat: station.Position.Lat, lon: station.Position.Lon })) }))
    .filter((x) => x.meters <= radius)
    .sort((a, b) => a.meters - b.meters)
}

/** 選用的交通工具 ↔ 網址的 use：全部都用時不寫 */
export const USES = ['rail', 'bus']
export const useText = (use) => (USES.every((k) => use[k]) ? '' : USES.filter((k) => use[k]).join(','))
export function parseUse(text) {
  const on = String(text || '').split(',').filter((k) => USES.includes(k))
  return Object.fromEntries(USES.map((k) => [k, !on.length || on.includes(k)]))
}

/** 長途的國道客運幹線（後端 app/coach.php）：''＝照一般的找、'coach'＝只看國道客運當幹線的、RouteUID＝只看那一條。寫錯的當成沒有 */
export const COACH = 'coach'
export const parseTrunk = (text) => (/^(coach|[A-Z]{3}[\w-]{1,37})$/.test(String(text || '')) ? String(text) : '')
const ENDS = ['from', 'to', 'fromText', 'toText']
const OTHER = { from: 'to', to: 'from', fromText: 'toText', toText: 'fromText' }
/** 換了起訖之後切換到哪裡（old、now 是兩次的表單）：沒換就不動；對調（回程）還是看國道客運，那一條路線的去回程不一定一樣所以不指定；換了地方回到一般的找法 */
export function trunkAfter(trunk, old, now) {
  if (!trunk || !old || ENDS.every((k) => (old[k] || '') === (now[k] || ''))) return trunk || ''
  return ENDS.every((k) => (old[OTHER[k]] || '') === (now[k] || '')) ? COACH : ''
}

/** 首頁比軌道運輸多出來的網址參數（起訖的文字、選用的交通工具、站牌範圍、最多轉乘、國道客運幹線），不必寫的是 undefined */
export const endQuery = (form) => ({
  ta: isRailEnd(form.from) ? undefined : form.fromText || undefined,
  tb: isRailEnd(form.to) ? undefined : form.toText || undefined,
  use: form.use || undefined,
  rad: form.r !== OD_RADIUS_DEFAULT ? String(form.r) : undefined,
  mt: form.max !== '' ? form.max : undefined,
  tk: form.trunk || undefined,
})

/** 打到一半的注音 */
const BOPOMOFO = /[\u02c7\u02ca\u02cb\u02d9\u3105-\u312f]/g
/** 拿去找的字：中文一個字就有意義（板→板橋），英文字母、數字至少兩個（ta、G5）；還不夠時回空字串 */
export function searchable(text) {
  const q = text.replace(BOPOMOFO, '').trim()
  return q.length > 1 || /[^\u0000-\u024f]/.test(q) ? q : ''
}
/** 公車站牌至少打幾個字才找（同後端的 APP_BUS_STOP_QUERY_MIN）：一個字符合的太多，車站和公車路線不限 */
export const STOP_QUERY_MIN = 2
/** 打了字，但還不夠找站牌（空白、打到一半的注音不算） */
export function tooShortForStops(text) {
  const n = [...String(text || '').replace(BOPOMOFO, '').replace(/\s+/g, '')].length
  return n > 0 && n < STOP_QUERY_MIN
}
