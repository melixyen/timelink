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
