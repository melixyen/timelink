/**
 * 旅程方案（app_trip/trips）的公車段：格式同鐵路的搭乘段，多 Mode='bus' 與 public_bus_od/plan 的欄位
 * （RouteUID、SubRouteUID、Direction、Variant、Headsign、Service、Alternatives…）。結果頁各元件用這裡的函式認公車段、取顏色與代號
 */
import { busLine } from '@/utils/routeCode'

/** 市區公車深藍、公路客運暗紅（同公車頁與地圖） */
export const BUS_COLOR = { city: '#13284a', intercity: '#8b1e1e' }

export const isBusLeg = (leg) => leg?.Type === 'ride' && leg.Mode === 'bus'
export const busLegColor = (leg) => BUS_COLOR[leg.Scope === 'THB' ? 'intercity' : 'city']
/** 路由字串的公車連接代碼（CITY-…、INTERCITY-…）的顏色；不是公車回空字串 */
export function busLineColor(line) {
  const b = busLine(line)
  return b ? BUS_COLOR[b.kind] : ''
}

/**
 * 公車段 → 這條路線的站牌列（public_bus_route/detail 的 data）：同一個子路線、方向、變體的整條站序，標出搭乘範圍。
 * 坐過底站、同一班車接著開另一個方向的（leg.Through），後面接另一個方向的整條站序，下車的站在那裡面找。
 * 用站序認上下車的站（環狀路線同一支站牌會出現兩次），站序對不上（資料更新過）時才用站牌找；找不到這條站序或上下車的站回空陣列
 */
export function busStopRows(detail, leg) {
  const list = (dir) => (detail?.SubRoutes || []).find((s) => s.SubRouteUID === leg.SubRouteUID && s.Direction === dir && s.Variant === leg.Variant)?.Stops || []
  const head = list(leg.Direction)
  const stops = leg.Through ? [...head, ...list(leg.Through.Direction)] : head
  const find = (end, after) => {
    const same = (s, i) => i > after && s.StopUID === end.StopUID
    const i = stops.findIndex((s, k) => same(s, k) && s.StopSequence === end.StopSequence)
    return i >= 0 ? i : stops.findIndex(same)
  }
  const a = find(leg.From, -1)
  const b = a < 0 ? -1 : find(leg.To, leg.Through ? Math.max(a, head.length - 1) : a)
  if (b < 0) return []
  return stops.map((s, i) => ({ stop: s, inRide: i >= a && i <= b, board: i === a, alight: i === b }))
}
