/**
 * 地圖標記的畫法，不分哪一家地圖：
 *   { path | circle, fill, stroke, width, scale, label: { text, color, y, halo } }
 * path 是 SVG 路徑，(0,0) 對準座標；circle 是圓的半徑；label 的中心在 (0, y)，halo＝描白邊，直接壓在地圖上也看得清楚
 */
let ctx = null
function textWidth(text) {
  ctx = ctx || document.createElement('canvas').getContext('2d')
  ctx.font = '700 12px system-ui, -apple-system, "Noto Sans TC", sans-serif'
  return ctx.measureText(text).width
}

/** 標籤的顏色：市區公車深藍、公路客運暗紅、標出來的那一站黃底 */
export const TAG = {
  city: { fill: '#13284a', stroke: '#0b1c36', color: '#ffffff' },
  intercity: { fill: '#8b1e1e', stroke: '#5c1010', color: '#ffffff' },
  on: { fill: '#ffd36b', stroke: '#13284a', color: '#13284a' },
}
/** 寫字的標籤：方框下緣有尖角，尖端對準座標 */
export function tagMark(text, { fill, stroke, color }) {
  const w = Math.ceil(textWidth(text) / 2) + 7
  return {
    path: `M ${-w} -27 L ${w} -27 L ${w} -7 L 5 -7 L 0 0 L -5 -7 L ${-w} -7 Z`,
    fill,
    stroke,
    width: 1.5,
    label: { text, color, y: -17 },
  }
}
/** 縮小時用的小圓點 */
export const dotMark = (color) => ({ circle: 4.5, fill: '#fff', stroke: color, width: 3 })
/** 選的那個點 */
export const POINT_MARK = { circle: 7, fill: '#d1342f', stroke: '#d1342f', width: 4 }

/** 以 { lat, lng } 為中心、半徑 r 公尺的圓，外框的兩個角（給 fit） */
export function circleBox({ lat, lng }, r) {
  const d = (r / 6378137) * (180 / Math.PI)
  const w = d / Math.cos((lat * Math.PI) / 180)
  return [{ lat: lat - d, lng: lng - w }, { lat: lat + d, lng: lng + w }]
}
/** 選一個點、看方圓 r 公尺：那個點的標記、圓、要看的範圍（地圖選站、旅程選點共用） */
export const pointMarker = (point) => ({ id: 'point', ...point, z: 2000, mark: POINT_MARK, fixed: true })
export const areaCircle = (point, r) => ({ id: 'area', ...point, r, color: '#1767d1' })
export const areaFocus = (point, r, padding) => ({ points: circleBox(point, r), padding })
