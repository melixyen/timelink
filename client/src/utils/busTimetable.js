/**
 * 公車路線班表（public_bus_route/timetable 不帶日期一次拿整條路線，前端依日期篩選）：
 * - 依方向合併各子路線、共同經營變體的班次（公路客運的班次多半在 A1、B1 這類子路線，主路線沒有）
 * - 依日期篩選同後端 appBusServiceOn：SpecialDays 指定停駛優先、指定加開，否則看星期
 * - 營運日的起點：班次（含班距時段）在一天裡最大的空檔之後；空檔不到 3 小時（24 小時營運）從 00:00 起
 *   深夜跨日的班次（例如 00:30）排在最後，首末班也依這個順序
 * - 例假日（後臺設定，init 的 Holidays）：看服務日的國定假日旗標（NationalHolidays），沒有這個旗標的用星期日
 * ServiceTag 沒有日曆可判斷，篩選時不看（每班詳細內容另外列出）
 */

const TZ = 'Asia/Taipei'

/** 臺北時間今天的日期 YYYY-MM-DD */
export function taipeiToday(now = new Date()) {
  return new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now)
}
/** 臺北時間現在是一天的第幾分鐘 */
export function taipeiMinute(now = new Date()) {
  const p = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(now)
  const get = (k) => Number(p.find((x) => x.type === k)?.value || 0)
  return get('hour') * 60 + get('minute')
}
/** 日期加減天數（YYYY-MM-DD，以 UTC 計算，不受時區影響） */
export function addDays(date, n) {
  const d = new Date(`${date}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + n)
  return d.toISOString().slice(0, 10)
}
/** 日期的星期（0＝星期日） */
export const weekOf = (date) => new Date(`${date}T00:00:00Z`).getUTCDay()
export const isDate = (s) => /^\d{4}-\d{2}-\d{2}$/.test(String(s || '')) && !Number.isNaN(Date.parse(`${s}T00:00:00Z`))

/** 分鐘 → HH:MM（跨日的 1440 以後照 00 時寫） */
export function hm(m) {
  const x = (((Math.round(m) % 1440) + 1440) % 1440) | 0
  return `${String(Math.floor(x / 60)).padStart(2, '0')}:${String(x % 60).padStart(2, '0')}`
}

/** 一筆 SpecialDays 是否涵蓋這一天 */
function specialHit(sp, date) {
  if ((sp?.Dates || []).includes(date)) return true
  const p = sp?.DatePeriod
  return !!(p?.StartDate && p?.EndDate && String(p.StartDate).slice(0, 10) <= date && date <= String(p.EndDate).slice(0, 10))
}

/** 服務日這一天有沒有行駛（同後端 appBusServiceOn） */
export function serviceOn(svc, date, holiday = false) {
  if (!svc) return false
  let on = false
  for (const sp of svc.SpecialDays || []) {
    if (!specialHit(sp, date)) continue
    const st = Number(sp.ServiceStatus)
    if (st === 0) return false // 停駛優先
    if (st === 1) on = true
  }
  if (on) return true
  if (holiday) return svc.NationalHolidays == null ? (svc.Weeks || []).includes(0) : !!svc.NationalHolidays
  return (svc.Weeks || []).includes(weekOf(date))
}

/** 這一天適用的特殊日（停駛、加開）說明 */
export function specialOn(svc, date) {
  return (svc?.SpecialDays || []).filter((sp) => specialHit(sp, date))
}

/** 營運日的起點（分鐘）：最大空檔之後；空檔不到 3 小時從 0 起 */
export function dayStartOf(minutes) {
  const xs = [...new Set(minutes.map((m) => ((m % 1440) + 1440) % 1440))].sort((a, b) => a - b)
  if (xs.length < 2) return 0
  let gap = -1
  let start = 0
  for (let i = 0; i < xs.length; i++) {
    const next = i + 1 < xs.length ? xs[i + 1] : xs[0] + 1440
    if (next - xs[i] > gap) {
      gap = next - xs[i]
      start = next % 1440
    }
  }
  return gap >= 180 ? start : 0
}
/** 依營運日起點排序用的分鐘（起點之前的算跨日，加 1440） */
export const dayMin = (m, start) => {
  const x = ((m % 1440) + 1440) % 1440
  return x < start ? x + 1440 : x
}

/** 一班車的識別（放在網址 trip=） */
export const tripKey = (x) => [x.SubRouteUID, x.Direction, x.Variant, x.kind === 'freq' ? `f${x.StartMinute}` : `${x.TripID ?? ''}@${x.DepartureMinute}`].join('~')

/** 子路線的標記：子路線名去掉開頭的路線名剩下的字（1610A → A），太長或重複時用 a、b、c… */
function makeMarks(subs, routeZh) {
  const out = new Map()
  const used = new Set()
  let n = 0
  // a…z、aa、ab…（同車站時刻表的附註記號），跳過已用的
  const letter = () => {
    for (;;) {
      let s = ''
      let k = ++n
      while (k > 0) {
        k -= 1
        s = String.fromCharCode(97 + (k % 26)) + s
        k = Math.floor(k / 26)
      }
      if (!used.has(s)) return s
    }
  }
  for (const s of subs) {
    const name = s.SubRouteName?.Zh_tw || ''
    let m = routeZh && name.startsWith(routeZh) ? name.slice(routeZh.length).trim() : ''
    if (!m && name && name !== routeZh) m = name.length <= 3 ? name : ''
    if (m.length > 3 || used.has(m)) m = ''
    if (!m && name === routeZh && !used.has('')) {
      out.set(s.SubRouteUID, '') // 和路線同名的主子路線不加標記
      used.add('')
      continue
    }
    if (!m) m = letter()
    used.add(m)
    out.set(s.SubRouteUID, m)
  }
  return out
}

/**
 * 一個方向、一天的班表
 * @param {object} tt   public_bus_route/timetable 的 data（不帶日期）
 * @param {object} detail public_bus_route/detail 的 data（子路線站序）
 * @param {number} dir  方向
 * @param {string} date YYYY-MM-DD
 * @param {boolean} holiday 這一天是例假日
 * @returns {{ trips, freqs, legend, start, first, last, total, hasAny, unjudged }}
 */
export function dayTable(tt, detail, dir, date, holiday = false) {
  const svcs = new Map((tt?.Services || []).map((s) => [s.ServiceID, s]))
  const subsAll = (tt?.SubRoutes || []).filter((s) => s.Direction === dir)
  const hasAny = subsAll.some((s) => s.Trips.length || s.Frequencies.length)
  const stopsOf = new Map((detail?.SubRoutes || []).map((s) => [`${s.SubRouteUID}|${s.Direction}|${s.Variant}`, s]))
  const trips = []
  const freqs = []
  const usedSubs = new Map()
  let unjudged = false
  for (const s of subsAll) {
    const k = `${s.SubRouteUID}|${s.Direction}|${s.Variant}`
    const base = { SubRouteUID: s.SubRouteUID, Direction: s.Direction, Variant: s.Variant, SubRouteName: s.SubRouteName, sub: stopsOf.get(k) || null }
    for (const t of s.Trips) {
      const svc = svcs.get(t.ServiceID)
      if (!serviceOn(svc, date, holiday)) continue
      unjudged ||= !!svc?.ServiceTag
      trips.push({ ...base, ...t, kind: 'trip' })
      usedSubs.set(s.SubRouteUID, s)
    }
    for (const f of s.Frequencies) {
      const svc = svcs.get(f.ServiceID)
      if (!serviceOn(svc, date, holiday)) continue
      unjudged ||= !!svc?.ServiceTag
      freqs.push({ ...base, ...f, kind: 'freq' })
      usedSubs.set(s.SubRouteUID, s)
    }
  }
  // 營運日起點：班次發車時間＋班距時段（頭、尾、中間每小時一點）
  const pts = trips.map((x) => x.DepartureMinute)
  for (const f of freqs) {
    for (let m = f.StartMinute; m < f.EndMinute; m += 60) pts.push(m)
    pts.push(f.EndMinute)
  }
  const start = dayStartOf(pts)
  trips.sort((a, b) => dayMin(a.DepartureMinute, start) - dayMin(b.DepartureMinute, start))
  freqs.sort((a, b) => dayMin(a.StartMinute, start) - dayMin(b.StartMinute, start))
  const ord = pts.map((m) => dayMin(m, start))
  const first = ord.length ? hm(Math.min(...ord)) : ''
  const last = ord.length ? hm(Math.max(...ord)) : ''
  const routeZh = detail?.Route?.RouteName?.Zh_tw || ''
  const subs = [...usedSubs.values()]
  const marks = subs.length > 1 ? makeMarks(subs, routeZh) : new Map()
  for (const x of [...trips, ...freqs]) x.mark = marks.get(x.SubRouteUID) || ''
  const legend = subs
    .filter((s) => marks.has(s.SubRouteUID))
    .map((s) => {
      const sub = [...stopsOf.values()].find((x) => x.SubRouteUID === s.SubRouteUID && x.Direction === dir)
      return { mark: marks.get(s.SubRouteUID), name: s.SubRouteName, sub, n: trips.filter((t) => t.SubRouteUID === s.SubRouteUID).length }
    })
  return { trips, freqs, legend, start, first, last, total: trips.length, hasAny, unjudged }
}

/** 班表格子顯示的分鐘：本站時刻（atStopTable 加的 at）優先，否則起站發車 */
export const shownMinute = (x) => (x.at ?? x.DepartureMinute)

/** 依營運日順序分小時（hour 是 0～23，深夜跨日的排在最後並標 night） */
export function hourRows(trips, start) {
  const map = new Map()
  for (const x of trips) {
    const dm = dayMin(shownMinute(x), start)
    const h = Math.floor(dm / 60)
    if (!map.has(h)) map.set(h, [])
    map.get(h).push(x)
  }
  return [...map.entries()].sort((a, b) => a[0] - b[0]).map(([h, list]) => ({ key: h, hour: h % 24, night: h >= 24, list }))
}

/**
 * 一班車在各站的時刻（OffsetPatterns：[站序, 到站分鐘, 離站分鐘?]，相對於這班的發車時間）。
 * 對到子路線站序（detail 的 Stops[].StopSequence）；沒有站間時間回 null
 */
export function tripStops(trip, offsets) {
  const pat = trip?.OffsetID ? offsets?.[trip.OffsetID] : null
  const stops = trip?.sub?.Stops || []
  if (!Array.isArray(pat) || !pat.length) return null
  const bySeq = new Map(stops.map((s) => [s.StopSequence, s]))
  return pat.map((p) => {
    const arr = trip.DepartureMinute + p[1]
    const dep = trip.DepartureMinute + (p[2] ?? p[1])
    return { seq: p[0], stop: bySeq.get(p[0]) || null, arr, dep }
  })
}

/**
 * 星期清單的簡寫分組：[1,2,3,4,5] → [[1,5]]、[0,6] → [[6,0]]（週六、週日連在一起）、[1,3] → [[1,1],[3,3]]
 */
export function weekRuns(weeks) {
  const set = new Set(weeks)
  if (set.size === 7) return [[1, 0]]
  const order = [1, 2, 3, 4, 5, 6, 0]
  const runs = []
  let cur = null
  for (const w of order) {
    if (set.has(w)) {
      if (cur) cur[1] = w
      else cur = [w, w]
    } else if (cur) {
      runs.push(cur)
      cur = null
    }
  }
  if (cur) runs.push(cur)
  return runs
}

/** 這一站在子路線站序裡的站序（同一站出現多次時取第一次；同後端 public_bus_route/timetable 的 stop） */
export function stopSeqIn(sub, stopUid) {
  const hit = (sub?.Stops || []).find((x) => x.StopUID === stopUid)
  return hit ? hit.StopSequence : null
}

/** 一班車在某站的時刻（OffsetPatterns 有那個站序才有）：{ arr, dep }（分鐘，可能超過 1440），沒有回 null */
export function tripTimeAt(trip, offsets, seq) {
  const pat = trip?.OffsetID ? offsets?.[trip.OffsetID] : null
  if (seq == null || !Array.isArray(pat)) return null
  const p = pat.find((x) => x[0] === seq)
  if (!p) return null
  return { arr: trip.DepartureMinute + p[1], dep: trip.DepartureMinute + (p[2] ?? p[1]) }
}

/**
 * 班表能不能切到「本站」時刻：這個方向至少一班（不分日期）算得出這一站的時刻。
 * 後端 public_bus_route/timetable 的 HasStopTimes 旗標（子路線有站間時間）是前提：沒有旗標（舊版後端）或都是 false 就不給切換
 * @param {object} tt     public_bus_route/timetable 的 data
 * @param {object} detail public_bus_route/detail 的 data（子路線站序）
 */
export function hasStopTimesAt(tt, detail, dir, stopUid) {
  if (!tt?.HasStopTimes || !stopUid) return false
  const stopsOf = new Map((detail?.SubRoutes || []).map((s) => [`${s.SubRouteUID}|${s.Direction}|${s.Variant}`, s]))
  const offsets = tt.OffsetPatterns || {}
  for (const s of tt.SubRoutes || []) {
    if (s.Direction !== dir || !s.HasStopTimes) continue
    const seq = stopSeqIn(stopsOf.get(`${s.SubRouteUID}|${s.Direction}|${s.Variant}`), stopUid)
    if (seq == null) continue
    if (s.Trips.some((t) => tripTimeAt(t, offsets, seq))) return true
  }
  return false
}

/**
 * dayTable() 的結果改成在某站的時刻（「本站」）：每班加 at（在這站的離站分鐘），依 at 重排、重算營運日起點與首末班。
 * 算不出這站時刻的班次不列（missing 計數），班距發車的時段沒有各站時間也不列（freqHidden 計數）
 */
export function atStopTable(table, offsets, stopUid) {
  if (!table) return table
  const trips = []
  let missing = 0
  for (const x of table.trips) {
    const tm = tripTimeAt(x, offsets, stopSeqIn(x.sub, stopUid))
    if (tm) trips.push({ ...x, at: tm.dep, atArr: tm.arr })
    else missing++
  }
  const start = dayStartOf(trips.map((x) => x.at))
  trips.sort((a, b) => dayMin(a.at, start) - dayMin(b.at, start))
  const ord = trips.map((x) => dayMin(x.at, start))
  return {
    ...table,
    trips,
    freqs: [],
    // 子路線記號說明只留這站還有班次的
    legend: table.legend.filter((g) => trips.some((t) => t.mark === g.mark)).map((g) => ({ ...g, n: trips.filter((t) => t.mark === g.mark).length })),
    start,
    first: ord.length ? hm(Math.min(...ord)) : '',
    last: ord.length ? hm(Math.max(...ord)) : '',
    total: trips.length,
    atStop: stopUid,
    missing,
    freqHidden: table.freqs.length,
  }
}
