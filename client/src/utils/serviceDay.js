/**
 * 營運日：04:00 起算一天，半夜 00:00～03:59 還是前一天。
 * 首頁列首班、末班時（表單的 day：'first'｜'last'），星期（week）說的是哪一個營運日
 */
export const SERVICE_DAY_HOUR = 4
/** 首班、末班；寫錯的當成沒有 */
export const parseDay = (text) => (['first', 'last'].includes(String(text || '')) ? String(text) : '')

/**
 * 台灣現在的日期與時刻：getDay、getHours 這些讀出來就是台灣的，不管裝置在哪個時區（班次都是台灣時間）。
 * 只拿來讀日期、時刻；要算過了多久用 Date.now()
 */
export function taipeiNow(now = new Date()) {
  const d = new Date(now.getTime() + 8 * 3600000)
  return new Date(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate(), d.getUTCHours(), d.getUTCMinutes(), d.getUTCSeconds(), d.getUTCMilliseconds())
}

/** 往前推 4 小時：半夜的「今天」是前一天 */
export const serviceNow = (now = taipeiNow()) => new Date(now.getTime() - SERVICE_DAY_HOUR * 3600000)

/** 從今天起七天內，星期是 week 的那一天（今天就是今天） */
export function dateOfWeek(week, now = taipeiNow()) {
  const diff = (((Number(week) - now.getDay()) % 7) + 7) % 7
  return { date: new Date(now.getFullYear(), now.getMonth(), now.getDate() + diff), diff }
}
/** 日期 → YYYY-MM-DD（照本機的日期，不換算時區） */
export const ymdOf = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
/** 查 date（YYYY-MM-DD）得到的結果裡，營運日是星期 week 的那一天（前後三天內） */
export function nearDate(date, week) {
  const d = new Date(`${date}T00:00:00`)
  const diff = ((((Number(week) - d.getDay() + 3) % 7) + 7) % 7) - 3
  return ymdOf(new Date(d.getFullYear(), d.getMonth(), d.getDate() + diff))
}
/** 旅客模式的表單查的是哪一天（YYYY-MM-DD）：首班、末班說的是營運日 */
export const queryDateOf = ({ week, day }, now = taipeiNow()) => ymdOf(dateOfWeek(week, day ? serviceNow(now) : now).date)

/** 改用時刻查之後是星期幾：半夜還在看前一天的首末班時，時刻說的是今天 */
export function weekOffDay(week, now = taipeiNow()) {
  return now.getHours() < SERVICE_DAY_HOUR && Number(week) === serviceNow(now).getDay() ? now.getDay() : Number(week)
}
/** 表單不再列首班、末班（用戶選了時刻、出發或到達、現在、研究模式） */
export function leaveDay(form, now = taipeiNow()) {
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
