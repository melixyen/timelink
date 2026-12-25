/**
 * 車站、站牌的記號：用形狀和顏色分辨是哪一種站（地圖選站的標記、圖例與起訖的候選清單共用）。
 * 形狀以 (0,0) 為中心、半徑約 10，Google 地圖的 Marker 與 SVG 都用同一條路徑
 */
const SHAPES = {
  tra: 'M-9-9H9V9H-9Z',
  thsr: 'M0-12L12 0L0 12L-12 0Z',
  metro: 'M-10 0A10 10 0 1 0 10 0A10 10 0 1 0-10 0Z',
  lrt: 'M-5.5-9.5H5.5L11 0L5.5 9.5H-5.5L-11 0Z',
  city: 'M0-11L11.5 8.5H-11.5Z',
  intercity: 'M0-11.5L11-3.5L6.8 9.5H-6.8L-11-3.5Z',
}
const COLORS = { tra: '#2d5a9e', thsr: '#e0702a', metro: '#008659', lrt: '#6d8e1f', city: '#13284a', intercity: '#8b1e1e' }
/** 圖例的順序與名稱（語系檔的 key） */
export const MARK_KINDS = [
  { kind: 'tra', use: 'rail', key: 'train.tra' },
  { kind: 'thsr', use: 'rail', key: 'diagram.thsr' },
  { kind: 'metro', use: 'rail', key: 'train.metro' },
  { kind: 'lrt', use: 'rail', key: 'train.lrt' },
  { kind: 'city', use: 'bus', key: 'trip.kind.city' },
  { kind: 'intercity', use: 'bus', key: 'trip.kind.intercity' },
]

export const markShape = (kind) => SHAPES[kind] || SHAPES.metro
export const markColor = (kind) => COLORS[kind] || COLORS.metro

/** 車站的系統代碼 → 種類 */
export function railKind(system) {
  if (system === 'TRA') return 'tra'
  if (system === 'THSR') return 'thsr'
  return /LRT$/.test(system || '') ? 'lrt' : 'metro'
}
export const busKind = (scope) => (scope === 'THB' ? 'intercity' : 'city')
