/** 不搭的車（表單的 extra 位元，同後端的 extra）：1 台鐵對號、2 高鐵、4 國道客運。國道客運只有旅程選了公車時才有 */
export const NO_EXPRESS = 1
export const NO_HSR = 2
export const NO_COACH = 4
const LIST = [
  { bit: NO_EXPRESS, use: 'rail', key: 'search.extra.noExpress', q: 'noe' },
  { bit: NO_HSR, use: 'rail', key: 'search.extra.noHighSpeed', q: 'noh' },
  { bit: NO_COACH, use: 'bus', key: 'search.extra.noCoach', q: 'noc' },
]
/** 軌道運輸頁沒有選用的交通工具 */
const RAIL = { rail: true, bus: false }

/** 選用的交通工具（uses）可以選的幾項 */
export const extraOptions = (uses) => LIST.filter((x) => (uses || RAIL)[x.use])
/** 勾了而且用得到的幾項 */
export const extraOn = (extra, uses) => extraOptions(uses).filter((x) => extra & x.bit)
/** 只留用得到的位元 */
export const extraFor = (extra, uses) => extraOn(extra, uses).reduce((n, x) => n | x.bit, 0)
/** 網址參數：有勾才寫 =1。home：旅程（軌道運輸沒有 noc） */
export const extraQuery = (extra, home) => Object.fromEntries(LIST.filter((x) => home || x.use === 'rail').map((x) => [x.q, extra & x.bit ? '1' : undefined]))
export const readExtra = (q, home) => LIST.reduce((n, x) => n | ((home || x.use === 'rail') && q[x.q] === '1' ? x.bit : 0), 0)
