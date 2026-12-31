/**
 * 經由站：起點與終點中間要照順序先經過的地方，最多三個（旅程、軌道運輸的表單共用）。寫法和起訖一樣，一個是一組代碼與文字：
 *   via1、via1Text、via2、…   填了的經由站
 *   vias                     表單上擺了幾格（按一次「＋ 經由」多一格，還沒選的也算）；查詢時空的格子收掉
 * 網址：v1、v2、v3 是代碼，tv1、tv2、tv3 是文字（只有旅程）。不依賴 Vue，node:test 直接測（client/tests/trip/via.test.js）
 */
export const VIA_MAX = 3
export const VIAS = Array.from({ length: VIA_MAX }, (_, i) => `via${i + 1}`)
export const isVia = (side) => VIAS.includes(side)

/** 沒有經由站的表單欄位 */
export const noVias = () => ({ vias: 0, ...Object.fromEntries(VIAS.flatMap((k) => [[k, ''], [`${k}Text`, '']])) })
/** 表單上擺出來的經由站 */
export const viaSlots = (f) => VIAS.slice(0, f?.vias || 0)
/** 填了的經由站 */
export const viasOf = (f) => viaSlots(f).filter((k) => f[k] || (f[`${k}Text`] || '').trim())

/** [{ code, text }, …] → 表單欄位（其他格子清空） */
export function viaValues(list) {
  const out = noVias()
  list.slice(0, VIA_MAX).forEach(({ code, text }, i) => {
    out[VIAS[i]] = code || ''
    out[`${VIAS[i]}Text`] = text || ''
  })
  out.vias = Math.min(list.length, VIA_MAX)
  return out
}
const listOf = (f, keys) => keys.map((k) => ({ code: f[k], text: f[`${k}Text`] }))
/** 空的格子收掉，填了的往前遞補 */
export const packVias = (f) => viaValues(listOf(f, viasOf(f)))
/** 拿掉一格 */
export const dropVia = (f, side) => viaValues(listOf(f, viaSlots(f).filter((k) => k !== side)))
/** 對調起訖時經由站的順序也反過來 */
export const flipVias = (f) => viaValues(listOf(f, viaSlots(f)).reverse())

/** 表單 → 網址參數；withText：打的字也寫（旅程） */
export function viaQuery(f, withText = false) {
  const out = {}
  VIAS.forEach((_, i) => (out[`v${i + 1}`] = out[`tv${i + 1}`] = undefined))
  viasOf(f).forEach((k, i) => {
    out[`v${i + 1}`] = f[k] || undefined
    if (withText) out[`tv${i + 1}`] = f[`${k}Text`] || undefined
  })
  return out
}
/** 網址 → 表單欄位；read(代碼, 文字) 回 { code, text }，兩個都空的不算 */
export function readVias(q, read = (code) => ({ code, text: '' })) {
  const str = (v) => (v === undefined || v === null ? '' : String(Array.isArray(v) ? v[0] : v))
  return viaValues(VIAS.map((_, i) => read(str(q[`v${i + 1}`]), str(q[`tv${i + 1}`]))).filter((x) => x.code || x.text))
}
