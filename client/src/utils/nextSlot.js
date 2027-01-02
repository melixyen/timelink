import { taipeiNow } from './serviceDay.js'

/**
 * 現在（台灣時間）之後最近的一個 5 分鐘刻度（時刻下拉以 5 分鐘為單位）：12:03 → 12:05、12:00 → 12:00；
 * 23:58 進位到隔天 00:00，星期也跟著換成隔天。回傳 { time: 'HH:MM', week }
 */
export function nextSlot(now = taipeiNow()) {
  const d = new Date(now.getTime())
  d.setSeconds(0, 0)
  const m = Math.ceil((d.getMinutes() + (now.getSeconds() || now.getMilliseconds() ? 1 : 0)) / 5) * 5
  d.setMinutes(0)
  d.setMinutes(m)
  const pad = (n) => String(n).padStart(2, '0')
  return { time: `${pad(d.getHours())}:${pad(d.getMinutes())}`, week: d.getDay() }
}
