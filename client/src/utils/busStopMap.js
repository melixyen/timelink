/**
 * 站牌頁地圖（components/bus/BusStopMap.vue）的資料整理：把一個站位的站牌依座標分組。
 * 雙北等縣市同一站位的站牌大多共用同一個座標（離線資料 26,388 個多站牌站位中有 23,120 個全部同座標），
 * 所以地圖上一個座標畫一個標記，標記裡再依「往哪裡」列出經過的路線。
 * 這個檔案不 import 任何東西（名稱由呼叫端傳 nameOf 轉成目前語系），client/tests/bus/ 用 node:test 直接測
 */

/** 座標 key：小數 5 位（約 1 公尺）相同視為同一位置 */
export const posKey = (lat, lon) => `${Number(lat).toFixed(5)},${Number(lon).toFixed(5)}`

/**
 * @param {Array} poles   public_bus_stop/station 的 Stops
 * @param {Object} [opt]
 * @param {Function} [opt.nameOf]  多語名稱物件 → 字串（預設取 Zh_tw）
 * @param {String} [opt.current]   使用者點進來的 StopUID（標出它所在的位置）
 * @returns {Array<{ key, lat, lon, uids: string[], current: boolean, heads: Array<{ name, routes: string[], terminal: boolean }>, routeCount: number }>}
 *   heads：依「往 X」分組（同一個去向合併），路線多的排前面；終點（IsLastStop）另成一組 terminal=true 排最後；
 *   沒有座標的站牌略過；位置依站牌數多→少、再依 key 排序（結果穩定）
 */
export function groupStopPoles(poles, opt = {}) {
  const nameOf = opt.nameOf || ((o) => (o && o.Zh_tw) || '')
  const byPos = new Map()
  for (const p of poles || []) {
    const lat = p?.Position?.Lat
    const lon = p?.Position?.Lon
    if (!Number.isFinite(lat) || !Number.isFinite(lon)) continue
    const key = posKey(lat, lon)
    if (!byPos.has(key)) byPos.set(key, { key, lat, lon, uids: [], current: false, headMap: new Map(), routeSet: new Set() })
    const g = byPos.get(key)
    g.uids.push(p.StopUID)
    if (opt.current && p.StopUID === opt.current) g.current = true
    for (const r of p.Routes || []) {
      const terminal = !!r.IsLastStop
      const head = terminal ? '' : nameOf(r.Headsign) || ''
      const hk = terminal ? '\u0000terminal' : head
      if (!g.headMap.has(hk)) g.headMap.set(hk, { name: head, routes: [], terminal })
      const rn = nameOf(r.RouteName) || r.RouteUID || ''
      const h = g.headMap.get(hk)
      if (rn && !h.routes.includes(rn)) h.routes.push(rn)
      g.routeSet.add(`${r.RouteUID}|${r.Direction}`)
    }
  }
  const cmp = (a, b) => String(a).localeCompare(String(b), 'zh-Hant', { numeric: true })
  return [...byPos.values()]
    .map((g) => {
      const heads = [...g.headMap.values()]
      heads.forEach((h) => h.routes.sort(cmp))
      heads.sort((a, b) => a.terminal - b.terminal || b.routes.length - a.routes.length || cmp(a.name, b.name))
      return { key: g.key, lat: g.lat, lon: g.lon, uids: g.uids, current: g.current, heads, routeCount: g.routeSet.size }
    })
    .sort((a, b) => b.uids.length - a.uids.length || cmp(a.key, b.key))
}

/**
 * 標記上的短標籤：{ head, more, terminal }
 * head：路線最多的去向（沒有就空字串）；more：其他去向的數目（終點不算）；terminal：這個位置只有終點（只能下車）
 */
export function stopTagParts(group) {
  const heads = (group?.heads || []).filter((h) => !h.terminal && h.name)
  if (!heads.length) return { head: '', more: 0, terminal: (group?.heads || []).some((h) => h.terminal) }
  return { head: heads[0].name, more: heads.length - 1, terminal: false }
}
