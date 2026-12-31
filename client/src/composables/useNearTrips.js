/**
 * 卡片的「前一班／後一班」（旅程、軌道運輸共用）：走法不變，整趟換成前後的班次，其他卡片、排序與查詢條件都不動。
 * 手機左右滑、兩旁的按鈕都用 move()；按了才查（search.runsOf），一次查到的幾班記著，再往下換先用記著的。
 * 每張卡片（查到的方案）自己一份狀態，重新查詢就清掉
 */
import { shallowReactive, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { config } from '@/config'
import { apiErrorText } from '@/utils/apiError'
import { addDays } from '@/utils/busTimetable'
import { serviceDays } from '@/utils/format'
import { moreWindow, moveMinutes, nearRoute, nearTrips, nearWindow, windowParams } from '@/utils/nearTrip'
import { parseShareKey, shareKey } from '@/utils/shareTrip'

/** 一次最多拿幾班 */
const LIMIT = 12

export function useNearTrips({ search, dayBase }) {
  const { t } = useI18n()
  const lines = shallowReactive(new Map())
  watch(() => search.journeys, () => lines.clear())

  /** items：連續的幾班；at：現在是第幾個；busy：正在找哪一邊；ends：哪一邊沒有了；note：要寫在卡片上的話 */
  function lineOf(journey) {
    if (!lines.has(journey)) lines.set(journey, shallowReactive({ items: [journey], at: 0, busy: 0, ends: [], note: '' }))
    return lines.get(journey)
  }
  const alive = (journey, line) => lines.get(journey) === line
  /** 卡片現在要顯示的班次 */
  function shown(journey) {
    const line = lines.get(journey)
    return line ? line.items[line.at] : journey
  }
  /** 給卡片頭畫按鈕用的；全程步行、沒有路由字串的不能換，回 null */
  function view(journey) {
    if (!journey?.route || !(journey.Legs || []).some((l) => l.Type === 'ride')) return null
    const line = lines.get(journey)
    const now = shown(journey)
    return {
      busy: line?.busy || 0,
      ends: line?.ends || [],
      note: line?.note || '',
      moved: now === journey ? 0 : now.DepartureMinute > journey.DepartureMinute ? 1 : -1,
      home: journey.DepartureTime,
    }
  }

  /** 查一段時間 → 班次，分鐘和畫面上的方案同一個起點。route 沿用卡片的：後端回的寫得比較細，分享連結認的是卡片那一種 */
  async function ask(journey, win) {
    const { day, ...params } = windowParams(win, search.meta?.week ?? search.asked.week)
    const res = await search.runsOf(nearRoute(journey), { ...params, ...(search.meta?.date ? { date: addDays(search.meta.date, day) } : {}), limit: LIMIT })
    const shift = (day + serviceDays(res.meta) - dayBase.value) * 1440
    return (res.data?.journeys || []).map((j) => ({ ...moveMinutes(j, shift), route: journey.route, Tags: [] }))
  }
  /** 接在 edge 之後（d=1）或之前（d=-1）的幾班；這一段時間沒有就再往外找，到營運日的頭尾為止 */
  async function look(journey, edge, d) {
    const at = { dep: edge.DepartureMinute + dayBase.value * 1440, arr: edge.ArrivalMinute + dayBase.value * 1440 }
    const range = config.maxRangeMinutes
    for (let win = nearWindow(d, at, range); win; ) {
      const list = await ask(journey, win)
      const found = nearTrips(list, edge, d)
      if (found.length) return found
      // 列滿了都是到達時刻一樣的：從列到的地方接著找
      const full = list.length >= LIMIT && d > 0 ? Math.max(...list.map((j) => j.DepartureMinute)) + dayBase.value * 1440 : 0
      win = moreWindow(d, full > win.from ? { from: win.from, to: full } : win, at, range)
    }
    return []
  }

  /** 換到前一班（d=-1）、後一班（d=1）→ 有沒有換成 */
  async function move(journey, d) {
    const line = lineOf(journey)
    if (line.busy || line.ends.includes(d)) return false
    line.note = ''
    const at = line.at + d
    if (at >= 0 && at < line.items.length) {
      line.at = at
      return true
    }
    line.busy = d
    try {
      let found = await look(journey, shown(journey), d)
      if (!alive(journey, line)) return false
      // 走回原本那一班：用原本的，標記才會回來
      found = found.map((j) => (shareKey(j) === shareKey(journey) ? journey : j))
      if (!found.length) {
        line.ends = [...line.ends, d]
        line.note = t(d > 0 ? 'near.noLater' : 'near.noEarlier')
        return false
      }
      if (d > 0) line.items = [...line.items, ...found]
      else {
        line.items = [...found, ...line.items]
        line.at += found.length
      }
      line.at += d
      return true
    } catch (e) {
      line.note = apiErrorText(e)
      return false
    } finally {
      line.busy = 0
    }
  }
  /** 回到原本查到的那一班 */
  function home(journey) {
    const line = lineOf(journey)
    if (line.busy) return
    const i = line.items.indexOf(journey)
    if (i >= 0) line.at = i
    else Object.assign(line, { items: [journey], at: 0, ends: [] })
    line.note = ''
  }
  /** 打開分享連結（utils/shareTrip.js 的 j）：卡片換成分享的那一班 → 找到了沒有 */
  async function seek(journey, key) {
    const line = lineOf(journey)
    const now = journey.DepartureMinute + dayBase.value * 1440
    const want = parseShareKey(key).dep
    const dep = want + Math.round((now - want) / 1440) * 1440
    line.busy = dep > now ? 1 : -1
    try {
      const hit = (await ask(journey, { by: 'dep', from: dep, to: dep })).find((j) => shareKey(j) === key)
      if (hit && alive(journey, line)) Object.assign(line, { items: [hit], at: 0, ends: [] })
      return !!hit
    } catch {
      return false
    } finally {
      line.busy = 0
    }
  }

  return { shown, view, move, home, seek }
}
