/**
 * 營運日：04:00 起算一天，半夜 00:00～03:59 還是前一天。
 * 首頁列首班、末班時（表單的 day：'first'｜'last'），星期（week）說的是哪一個營運日
 */
export const SERVICE_DAY_HOUR = 4
/** 首班、末班；寫錯的當成沒有 */
export const parseDay = (text) => (['first', 'last'].includes(String(text || '')) ? String(text) : '')

/** 往前推 4 小時：半夜的「今天」是前一天 */
export const serviceNow = (now = new Date()) => new Date(now.getTime() - SERVICE_DAY_HOUR * 3600000)

/** 改用時刻查之後是星期幾：半夜還在看前一天的首末班時，時刻說的是今天 */
export function weekOffDay(week, now = new Date()) {
  return now.getHours() < SERVICE_DAY_HOUR && Number(week) === serviceNow(now).getDay() ? now.getDay() : Number(week)
}
/** 表單不再列首班、末班（用戶選了時刻、出發或到達、現在、研究模式） */
export function leaveDay(form, now = new Date()) {
  if (!form.day) return
  form.week = weekOffDay(form.week, now)
  form.day = ''
}

/**
 * 列首班、末班時換時間（delta 分鐘）→ { week, time, by }：首班往後從它的出發時刻起算，末班往前從它的抵達時刻起算；反方向沒有車了，回 null。
 * top 是列出來的第一個方案，分鐘從 week 那天 0 時起算；時刻以 5 分鐘為一格
 */
export function shiftFromDay({ day, week }, top, delta) {
  const first = day === 'first'
  if (!top || delta > 0 !== first) return null
  const raw = (first ? top.DepartureMinute : top.ArrivalMinute) + delta
  const m = (first ? Math.ceil(raw / 5) : Math.floor(raw / 5)) * 5
  const pad = (n) => String(n).padStart(2, '0')
  const inDay = ((m % 1440) + 1440) % 1440
  return { week: (((Number(week) + Math.floor(m / 1440)) % 7) + 7) % 7, time: `${pad(Math.floor(inDay / 60))}:${pad(inDay % 60)}`, by: first ? 'dep' : 'arr' }
}
