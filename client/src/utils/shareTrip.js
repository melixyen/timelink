/**
 * 分享一個方案：網址除了查詢條件，多記是哪一個方案（j）與哪一天（on，YYYY-MM-DD，研究模式只有星期幾就不寫）。
 * j＝出發時刻-抵達時刻-走法（路由字串的雜湊）。不記第幾個：時刻表更新或排序不同時，第幾個會變成別的方案
 */

/** 路由字串 → 短代碼（FNV-1a 32 位元，36 進位） */
export function routeHash(text) {
  let h = 0x811c9dc5
  for (let i = 0; i < text.length; i++) h = Math.imul(h ^ text.charCodeAt(i), 0x01000193)
  return (h >>> 0).toString(36)
}

const digits = (hm) => String(hm || '').replace(':', '')
const hashOf = (j) => routeHash(String(j.route || j.RouteText || ''))
export const shareKey = (j) => `${digits(j.DepartureTime)}-${digits(j.ArrivalTime)}-${hashOf(j)}`

export function parseShareKey(text) {
  const m = /^(\d{2})(\d{2})-(\d{4})-([0-9a-z]{1,7})$/.exec(String(text || ''))
  return m && { dep: Number(m[1]) * 60 + Number(m[2]), time: `${m[1]}:${m[2]}`, hash: m[4] }
}

/** 查到的方案裡是哪一個 → { index, exact, time }：找不到那一班時是同一種走法裡出發最接近的，走法也沒有了 index 是 -1；j 寫錯回 null */
export function findShared(list, text) {
  const want = parseShareKey(text)
  if (!want) return null
  const same = list.findIndex((j) => shareKey(j) === text)
  if (same >= 0) return { index: same, exact: true, time: want.time }
  return { index: sameWay(list, want)[0] ?? -1, exact: false, time: want.time }
}
/** 同一種走法的是第幾個（可能好幾個），出發最接近的先；want：parseShareKey */
function sameWay(list, want) {
  const gap = (j) => {
    const d = Math.abs((parseShareKey(shareKey(j))?.dep ?? 0) - want.dep)
    return Math.min(d, 1440 - d)
  }
  return list.map((j, i) => i).filter((i) => hashOf(list[i]) === want.hash).sort((a, b) => gap(list[a]) - gap(list[b]) || a - b)
}
/**
 * 分享的那一班要從哪幾個方案往前後找（第幾個，先找接近的）：走法相同、車種不同的各一個。
 * 走法（hash）不分對號車、區間車，時刻最近的那一個可能是另一種車；kindOf(j)：換前後班時用的路由（utils/nearTrip.js 的 nearRoute，有車種）
 */
export function shareSeeds(list, text, kindOf) {
  const want = parseShareKey(text)
  const kinds = new Set()
  return want ? sameWay(list, want).filter((i) => !kinds.has(kindOf(list[i])) && kinds.add(kindOf(list[i]))) : []
}

const pad = (n) => String(n).padStart(2, '0')
export const isoDate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
/** 網址的 on → 那一天（當地時間）；寫錯回 null */
export function parseDate(text) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(text || ''))
  if (!m) return null
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]))
  return isoDate(d) === m[0] ? d : null
}
export const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n)
