/**
 * AI 助理：把一個操作指令變成網頁要做的事（effects），不直接動畫面。
 * 瀏覽器由 stores/assistant.js 執行 effects；測試（真的 LLM 來回）用同一份程式，只換掉 env。
 *
 * env：
 *   now            現在時刻（Date）
 *   text           用戶的原句
 *   form           軌道表單目前的值（stores/search.js 的 form）
 *   searched       畫面上有沒有軌道查詢結果
 *   hasBus         公車有沒有開放
 *   maxRange       研究模式最長幾分鐘
 *   stations()     全部軌道車站
 *   stationSearch(q)  後端站名搜尋（支援拼音），本地找不到才用
 *   busRoutes(q)、busStops(q)  搜尋結果（已依 stores/bus.js 的順序排好）
 *   busRoute(uid)  路線明細
 *   routeUid       目前打開的公車路線頁（RouteUID），沒有就是空字串
 *   position       用戶在對話裡已經給過的座標 { lat, lon }，沒有就是 null
 *   nearestMax     離最近的車站、站牌超過幾公尺就不給方案（後端設定 APP_NEAREST_MAX_METERS）
 *   journeys(values)  軌道查詢（values 是表單的形狀）→ 班次；busNearest(pos) → 最近的站位；busPlan(params) → 公車起訖方案
 *
 * 回傳 { effects, did?, ask?, choices?, options?, cards?, near?, error? }
 *   effects  { type: 'route', path, query }｜{ type: 'railForm', values }｜{ type: 'railSort', value }｜{ type: 'highlight', target }
 *            ｜{ type: 'busLabel', spec, label }｜{ type: 'locale', lang }｜{ type: 'pref', cat, key, value }
 *   did      做了什麼（{ key, … }，顯示文字由 stores/assistant.js 依目前語言組）
 *   choices  有好幾個符合時給用戶點的選項 [{ kind, item, step }]，點了就執行 step
 *   ask      { key: 'locate', step }：要用戶按「取得所在位置」，step 是拿到位置後要做的指令；{ key: 'whichRoute', name }：問是哪一條
 *   options  給用戶點的回答（文字），點了就當成他說的話送出
 *   note     目的地不是車站時要告訴用戶的說明 { key: 'goal', goal }（到哪一站、之後怎麼接）或 { key: 'guess', place, station }；moved：LLM 挑的車站被換掉了
 *   cards    方案卡片（見 suggest.js），near 是離起點最近的站
 *   error    { key, name } 做不到的原因
 */
import { HERE } from '@/ai/steps'
import { compareRank, placeGoals, rankOf, suggestPlans } from '@/ai/suggest'
import { cityScopes, distance, findStation, nameOf, nearestStation, norm, placeNameVariants, routeNameVariants, stopNameVariants, systemInText } from '@/ai/resolve'
import { formatOdEnd, OD_RADIUS_DEFAULT } from '@/utils/busOd'
import { nextSlot } from '@/utils/nextSlot'

const MAX_CHOICES = 6
/** 地標：這個距離內的站牌算同一區；離車站這麼近就不必另外說明 */
const PLACE_ZONE = 1000
const SAME_SPOT = 600
/** 首班車：營運日從 04:00 起；末班車：隔天 03:55 以前抵達的最後一班（後端會往前找到末班車） */
const FIRST_TIME = '04:00'
const LAST_TIME = '03:55'
const SERVICE_DAY_HOUR = 4
const QUICK = { default: '', fastest: 'Fastest', shortest: 'ShortestTime', transfers: 'FewestTransfers', cheapest: 'Cheapest' }
const SORT = { fastest: 'arrival', shortest: 'duration', transfers: 'transfers', cheapest: 'fare' }

class PlanError extends Error {
  constructor(key, name = '') {
    super(key)
    this.info = { key, name }
  }
}

/** 起點是「我這裡」而對話裡還沒有座標：不自己去定位，先請用戶按「取得所在位置」 */
class NeedLocation extends Error {}
const askLocate = (step) => ({ effects: [], ask: { key: 'locate', step } })

/** 執行得了就回計畫；做不到（找不到站名等）回 { effects, error }，網路錯誤照樣往外丟 */
export async function planStep(step, env) {
  const fn = PLAN[step.method]
  if (!fn) return { effects: [], error: { key: 'unknown', name: '' } }
  try {
    return await fn(step.params, env)
  } catch (e) {
    if (e instanceof PlanError) return { effects: e.effects || [], error: e.info }
    if (e instanceof NeedLocation) return askLocate(step)
    throw e
  }
}

const PLAN = {
  rail_search: planRail,
  rail_sort: planRailSort,
  station: planStation,
  bus_route: planBusRoute,
  bus_stop: planBusStop,
  bus_od: planBusOd,
  plans: planPlans,
  ask_location: planAskLocation,
  ask_options: (p) => ({ effects: [], options: p.options }),
  open_page: planPage,
  set_language: (p) => ({ effects: [{ type: 'locale', lang: p.lang }] }),
  set_preference: planPreference,
}

// ---------------------------------------------------------------- 軌道

async function pickStation(name, system, env) {
  const list = await env.stations()
  if (name === HERE) {
    const pos = here(env)
    const near = nearestStation(list, pos)
    if (!near || near.meters > env.nearestMax) throw new PlanError('noStationNear')
    return near.station
  }
  const hit = findStation(list, name, system || systemInText(env.text, name))
  if (hit) return hit
  const remote = env.stationSearch ? await env.stationSearch(name).catch(() => []) : []
  const uid = remote[0]?.StationUID
  const found = uid && list.find((s) => s.StationUID === uid)
  if (!found) throw new PlanError('stationNotFound', name)
  return found
}
function here(env) {
  if (env.position) return env.position
  throw new NeedLocation()
}

const weekOf = (ymd) => {
  const [y, m, d] = ymd.split('-').map(Number)
  return new Date(y, m - 1, d).getDay()
}
const toMin = (hm) => {
  const [h, m] = hm.split(':').map(Number)
  return h * 60 + m
}
const toHm = (v) => {
  const n = ((v % 1440) + 1440) % 1440
  return `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`
}

/** 指令參數＋目前表單 → 新的表單值 */
export function railValues(p, from, to, env) {
  const cur = env.form
  const a = from || cur.from
  const b = to || cur.to
  // 起訖都換了＝新的查詢，沒說的條件回到預設；只改部分條件、對調起訖（回程）、起訖沒變時沿用目前的條件
  const samePair = (a === cur.from && b === cur.to) || (a === cur.to && b === cur.from)
  const fresh = !!(from && to) && !(samePair && env.searched)
  const slot = nextSlot(env.now)
  const today = env.now.getDay()

  const v = {
    from: a,
    to: b,
    mode: p.mode || (fresh ? 'traveler' : cur.mode),
    by: p.by || (fresh ? 'dep' : cur.by),
    extra: fresh ? 0 : cur.extra,
    week: p.date ? weekOf(p.date) : fresh ? today : Number(cur.week),
    time: cur.time,
    start: cur.start,
    end: cur.end,
    sort: cur.sort,
  }
  if (p.no_express !== undefined) v.extra = p.no_express ? v.extra | 1 : v.extra & ~1
  if (p.no_hsr !== undefined) v.extra = p.no_hsr ? v.extra | 2 : v.extra & ~2

  let time = p.time
  // 新的查詢沒說時刻：今天用現在；指定了別的日子用早上八點
  if (!time && fresh) time = p.date && v.week !== today ? '08:00' : 'now'
  if (time === 'now') {
    time = slot.time
    v.week = slot.week
  } else if (time === 'first') {
    // 沒說哪一天、今天的首班車已經開走：指的是明天的
    if (!p.date && fresh && env.now.getHours() >= SERVICE_DAY_HOUR + 2) v.week = (today + 1) % 7
    time = FIRST_TIME
    v.by = 'dep'
    v.mode = 'traveler'
  } else if (time === 'last') {
    // 那一天的末班車＝隔天 03:55 前抵達的最後一班；半夜問「今天的末班車」時還在前一天的營運日
    const midnight = !p.date && env.now.getHours() < SERVICE_DAY_HOUR
    if (!midnight) v.week = (v.week + 1) % 7
    time = LAST_TIME
    v.by = 'arr'
    v.mode = 'traveler'
  }

  if (v.mode === 'research') {
    const start = time || (cur.mode === 'research' ? cur.start : cur.time)
    const keep = ((toMin(cur.end) - toMin(cur.start)) % 1440 + 1440) % 1440 || 120
    let range = p.end ? ((toMin(p.end) - toMin(start)) % 1440 + 1440) % 1440 : cur.mode === 'research' && !fresh ? keep : 120
    if (!range) range = 120
    v.start = start
    v.end = toHm(toMin(start) + Math.min(range, env.maxRange))
    if (p.prefer) v.sort = SORT[p.prefer]
  } else if (time) v.time = time
  else if (cur.mode === 'research' && p.mode === 'traveler') v.time = cur.start
  return v
}

/** 表單值 → 時刻檢索的網址（和 SearchView 的 formQuery 同一形狀，打開就會查詢） */
export function railQuery(v) {
  const research = v.mode === 'research'
  const q = { a: v.from, b: v.to, w: String(v.week) }
  if (research) Object.assign(q, { m: 'research', startTime: v.start, endTime: v.end })
  else q.time = v.time
  if (v.by === 'arr') q.by = 'arr'
  if (v.extra & 1) q.noe = '1'
  if (v.extra & 2) q.noh = '1'
  return q
}

async function planRail(p, env) {
  const from = p.from ? await pickStation(p.from, p.from_system, env) : null
  const end = p.place ? await planGoal(p, from && posOf(from), env) : null
  const goal = end && (from ? await bestGoal(end.goals, (g) => railValues(p, from.StationUID, g.station.StationUID, env), p.prefer, env) : end.goals[0])
  const to = goal ? goal.station : p.to ? await pickStation(p.to, p.to_system, env) : null
  const note = end?.note || (goal?.place ? { key: 'goal', goal } : null)
  const moved = !!goal && goal.station !== end.said
  const v = railValues(p, from?.StationUID, to?.StationUID, env)
  // 起訖沒說完整、畫面上也沒有查過的結果可以沿用：只填表單，不拿表單的預設站去查
  const known = (from && to) || env.searched
  const submit = p.submit !== false && !!known
  const did = { key: submit ? 'railSearch' : 'railFill', values: v, when: p.time === 'first' || p.time === 'last' ? p.time : '' }
  if (v.from === v.to) {
    return { effects: [{ type: 'railForm', values: v }, { type: 'route', path: '/search', query: {} }], error: { key: 'sameStation', name: p.to || p.from || '' } }
  }
  if (!submit) {
    return { effects: [{ type: 'railForm', values: v }, { type: 'route', path: '/search', query: {} }, { type: 'highlight', target: 'railForm' }], did, note, moved }
  }
  const effects = []
  if (v.mode === 'research' && p.prefer) effects.push({ type: 'railForm', values: { sort: v.sort } })
  effects.push({ type: 'route', path: '/search', query: railQuery(v) })
  if (v.mode !== 'research' && p.prefer) effects.push({ type: 'railSort', value: QUICK[p.prefer] })
  return { effects, did, note, moved }
}

function planRailSort(p, env) {
  if (!env.searched) throw new PlanError('noResult')
  return { effects: [{ type: 'railSort', value: QUICK[p.by] }] }
}

async function planStation(p, env) {
  const s = await pickStation(p.name, p.system, env)
  const query = { s: s.StationUID }
  if (p.date) query.w = String(weekOf(p.date))
  return { effects: [{ type: 'route', path: '/station', query }], did: { key: 'station', station: s.StationUID } }
}

// ---------------------------------------------------------------- 公車

function needBus(env) {
  if (!env.hasBus) throw new PlanError('busClosed')
}
/** 依縣市篩選；雙北的路線、站牌互通（台北市的路線在新北也有站），該縣市沒有時放寬到全部 */
function inCity(list, city) {
  const scopes = cityScopes(city)
  if (!scopes.length) return list
  const hit = list.filter((x) => scopes.includes(x.Scope) || scopes.includes(x.City))
  return hit.length ? hit : list
}
const isExact = (x, field, names) => x.Match === 'exact' || names.some((n) => norm(x[field]?.Zh_tw) === norm(n))
function uniq(list, key) {
  const seen = new Set()
  return list.filter((x) => (seen.has(key(x)) ? false : seen.add(key(x))))
}

async function planBusRoute(p, env) {
  needBus(env)
  const names = routeNameVariants(p.name)
  const found = []
  for (const n of names) found.push({ q: n, list: inCity(await env.busRoutes(n), p.city) })
  const exact = uniq(found.flatMap((f) => f.list.filter((r) => isExact(r, 'RouteName', names))), (r) => r.RouteUID)
  const used = found.find((f) => f.list.some((r) => exact.includes(r))) || found.find((f) => f.list.length) || found[0]
  const list = { type: 'route', path: '/bus', query: { q: used.q } }
  const open = async (r) => {
    const query = {}
    if (p.view === 'timetable') query.tt = '1'
    if (p.board) {
      const hl = await boardStop(r.RouteUID, p.board, env)
      if (hl) query.hl = hl
    }
    return { type: 'route', path: `/bus/route/${r.RouteUID}`, query }
  }
  // 好幾個縣市都有這條路線、又沒說哪裡的：用戶正在看其中一條時就是那一條（「那它的班表呢」）
  const here = p.city ? null : exact.find((r) => r.RouteUID === env.routeUid)
  const one = here || (exact.length === 1 ? exact[0] : null)
  if (one) return { effects: [await open(one)], did: { key: 'busRoute', route: one, timetable: p.view === 'timetable' } }
  if (exact.length > 1) {
    return {
      effects: [list],
      ask: { key: 'whichRoute', name: used.q },
      choices: exact.slice(0, MAX_CHOICES).map((r) => ({ kind: 'busRoute', item: r, open: { path: `/bus/route/${r.RouteUID}`, query: p.view === 'timetable' ? { tt: '1' } : {} } })),
    }
  }
  if (used.list.length) return { effects: [list], did: { key: 'busRouteList', name: used.q } }
  const e = new PlanError('busRouteNotFound', p.name)
  e.effects = [list]
  throw e
}

/** 上車站名 → 這條路線上可以上車的那一站的 StopUID（找不到就不標） */
async function boardStop(uid, name, env) {
  const detail = await env.busRoute(uid).catch(() => null)
  const names = stopNameVariants(name).map(norm)
  let loose = ''
  for (const sub of detail?.SubRoutes || []) {
    const stops = (sub.Stops || []).slice(0, -1).filter((s) => s.StopBoarding !== -1)
    const hit = stops.find((s) => names.includes(norm(s.StopName?.Zh_tw)))
    if (hit) return hit.StopUID
    if (!loose) loose = stops.find((s) => norm(s.StopName?.Zh_tw).includes(names[0]))?.StopUID || ''
  }
  return loose
}

/** 站牌名稱的搜尋：依序試幾種寫法，第一個有「完全相同」的就用它；都沒有完全相同時用第一個有結果的 */
async function searchStops(name, city, env) {
  let first = null
  for (const q of stopNameVariants(name)) {
    const list = inCity(await env.busStops(q), city)
    const exact = list.filter((g) => isExact(g, 'StationName', [q]))
    if (exact.length) return { q, list, exact }
    if (list.length && !first) first = { q, list, exact: [] }
  }
  return first
}

async function planBusStop(p, env) {
  needBus(env)
  const r = await searchStops(p.name, p.city, env)
  if (!r) {
    const e = new PlanError('busStopNotFound', p.name)
    e.effects = [{ type: 'route', path: '/bus', query: { m: 'stop', q: p.name } }]
    throw e
  }
  if (r.exact.length === 1) {
    const g = r.exact[0]
    return { effects: [{ type: 'route', path: `/bus/stop/${g.StopUIDs[0]}`, query: {} }], did: { key: 'busStop', stop: g } }
  }
  return { effects: [{ type: 'route', path: '/bus', query: { m: 'stop', q: r.q } }], did: { key: 'busStopList', name: r.q } }
}

const posOf = (g) => ({ lat: g.Position.Lat, lon: g.Position.Lon })

/**
 * 站名 → 候選地點：同名的站位在馬路兩側、不同業者各有一個，用「座標＋半徑」把附近的一起算進來，
 * 直達的公車才不會因為站在對面而漏掉。相距 300 公尺內的同名站位算同一個地點
 */
async function odPlaces(name, city, env) {
  const r = await searchStops(name, city, env)
  if (!r) throw new PlanError('busStopNotFound', name)
  const pool = (r.exact.length ? r.exact : r.list.slice(0, 20)).filter((g) => g.Position)
  const places = []
  for (const g of pool) {
    const at = places.find((x) => distance(x.pos, posOf(g)) <= OD_RADIUS_DEFAULT)
    if (at) at.count += g.StopUIDs?.length || 1
    else places.push({ pos: posOf(g), label: g.StationName, group: g, count: g.StopUIDs?.length || 1 })
  }
  if (!places.length) throw new PlanError('busStopNotFound', name)
  return places
}

async function planBusOd(p, env) {
  needBus(env)
  const side = async (name) => {
    if (!name) return null
    if (name === HERE) return [{ pos: here(env), here: true }]
    return odPlaces(name, p.city, env)
  }
  // 一端找不到時，找得到的那一端照樣填，另一端留給用戶自己選
  let missing = null
  const attempt = async (name) => {
    try {
      return await side(name)
    } catch (e) {
      if (!(e instanceof PlanError)) throw e
      missing = missing || e
      return null
    }
  }
  const from = await attempt(p.from)
  const to = await attempt(p.to)
  // 同名的地方在好幾個縣市：挑兩端離得最近的那一組
  let a = from?.[0] || null
  let b = to?.[0] || null
  if (from && to) {
    let best = Infinity
    for (const x of from) {
      for (const y of to) {
        const d = distance(x.pos, y.pos)
        if (d < best) [best, a, b] = [d, x, y]
      }
    }
  }
  const effects = []
  const query = { m: 'od' }
  for (const [k, x] of [['from', a], ['to', b]]) {
    if (!x) continue
    query[k] = formatOdEnd({ kind: 'geo', lat: x.pos.lat, lon: x.pos.lon, r: OD_RADIUS_DEFAULT })
    effects.push({ type: 'busLabel', spec: query[k], label: x.label || null })
  }
  effects.push({ type: 'route', path: '/bus', query })
  if (missing) {
    missing.effects = effects
    throw missing
  }
  return { effects, did: { key: a && b ? 'busOd' : 'busOdHalf', from: a, to: b } }
}

// ---------------------------------------------------------------- 方案卡片

const isHere = (name) => !name || name === HERE

/** 地標（站牌資料裡查得到的）→ { pos, label }；同名的在好幾個地方時先看離 near 近的，再挑站牌最多的那一帶。查不到回 null */
async function findPlace(word, city, near, env) {
  if (!env.hasBus) return null
  for (const name of placeNameVariants(word)) {
    const places = await odPlaces(name, city, env).catch((e) => {
      if (!(e instanceof PlanError)) throw e
      return []
    })
    if (!places.length) continue
    const close = near ? places.filter((x) => distance(x.pos, near) <= env.nearestMax) : []
    const pool = close.length ? close : places
    // 同名的字會落在不相干的地方（「逢甲」：逢甲橋、逢甲大學）：挑周圍站牌最多的那一帶，再取其中站牌最多的
    const around = (a) => pool.filter((x) => distance(x.pos, a.pos) <= PLACE_ZONE)
    const size = (a) => around(a).reduce((n, x) => n + x.count, 0)
    return around(pool.reduce((a, b) => (size(b) > size(a) ? b : a))).reduce((a, b) => (b.count > a.count ? b : a))
  }
  return null
}

/**
 * 目的地：坐到哪一站（goals，見 suggest.js 的 placeGoals）、真正要到的地方（target）、place＝用戶說的地點（不是車站時）。
 *   說的是車站                    → 就是那一站
 *   說的是地標，站牌資料裡查得到   → 用座標核對 LLM 挑的車站，並比較從哪一站接公車最快
 *   說的是地標，查不到位置         → 只能照 LLM 說的，note 寫明是推測的
 */
async function planGoal(p, origin, env) {
  let missing = null
  const said = p.to
    ? await pickStation(p.to, p.to_system, env).catch((e) => {
        if (!(e instanceof PlanError)) throw e
        missing = e
        return null
      })
    : null
  const asSaid = (note) => ({ said, goals: [{ station: said, meters: 0, minutes: 0, bus: null }], target: { pos: posOf(said), label: said.StationName }, place: '', note })
  const word = p.place || (said ? '' : p.to)
  if (!word) {
    if (!said) throw missing || new PlanError('placeNotFound', '')
    return asSaid(null)
  }
  const place = await findPlace(word, p.city, said && posOf(said), env)
  if (!place) {
    if (!said) throw new PlanError('placeNotFound', word)
    const a = norm(word)
    const b = norm(nameOf(said))
    return asSaid(a.includes(b) || b.includes(a) ? null : { key: 'guess', place: word, station: said })
  }
  const goals = await placeGoals({ pos: place.pos, said, origin, noHsr: p.no_hsr, hsr: p.only === 'hsr' }, env)
  return { said, goals: goals.map((g) => ({ ...g, place: g.meters > SAME_SPOT ? word : '' })), target: place, place: word, note: null }
}

/** 直接查軌道時只能帶一個到達站：各查一次，挑最符合偏好的（沒說就是最早到目的地的） */
async function bestGoal(goals, valuesFor, prefer, env) {
  if (goals.length < 2) return goals[0]
  const runs = await Promise.all(
    goals.map(async (g) => {
      const v = valuesFor(g)
      const list = v.from === v.to ? [] : await env.journeys(v).catch(() => [])
      return { g, rank: list.map((j) => rankOf(j, g, v.by, prefer)).sort(compareRank)[0] }
    }),
  )
  const found = runs.filter((r) => r.rank)
  return (found.length ? found.reduce((a, b) => (compareRank(b.rank, a.rank) < 0 ? b : a)) : runs[0]).g
}

async function planPlans(p, env) {
  if (p.only === 'bus') needBus(env)
  const pos = isHere(p.from) ? here(env) : null
  let origin = { pos }
  if (!pos) {
    const station = await pickStation(p.from, p.from_system, env)
    origin = { pos: posOf(station), station }
  }
  const { goals, target, place, note } = await planGoal(p, origin.pos, env)
  // 首末班車的查詢時刻是固定的整天範圍，不是走到車站的時間：不挪，也不寫在卡片上
  const timed = !['first', 'last'].includes(p.time)
  const valuesFor = (station, goal, minutes) => {
    const v = railValues({ date: p.date, time: p.time, by: p.by, no_hsr: p.no_hsr, no_express: p.no_express }, station.StationUID, goal.station.StationUID, { ...env, searched: false })
    // 出發時刻往後挪到走得到車站的時候；「幾點前要到」往前挪掉下車後還要的時間
    const shift = v.by === 'arr' ? -goal.minutes : minutes
    if (!timed || !shift) return v
    const at = toMin(v.time) + shift
    return { ...v, time: toHm((at + 1440) % 1440), week: String((Number(v.week) + Math.floor(at / 1440) + 7) % 7) }
  }
  // 「只搭區間車」也就不要公車
  const r = await suggestPlans({ origin, goals, target, only: p.only || (p.no_express ? 'rail' : undefined), prefer: p.prefer, noHsr: p.no_hsr, valuesFor }, env)
  const name = place || p.place || nameOf({ StationName: target.label })
  if (r.reason) return { effects: [], error: { key: r.reason, name, km: Math.round(env.nearestMax / 1000) } }
  return {
    effects: [],
    near: r.near,
    // 只列公車時沒有用到車站，不必說明
    note: r.cards.some((c) => c.kind === 'rail') ? note : null,
    cards: r.cards.map((c) => ({ ...c, timed, open: c.kind === 'rail' ? { path: '/search', query: railQuery(c.values) } : { path: '/bus', query: { m: 'od', from: c.from, to: c.to } } })),
  }
}

/** 位置已經有了就直接整理方案，不再問一次 */
function planAskLocation(p, env) {
  return env.position && (p.to || p.place) ? planPlans(p, env) : askLocate({ method: 'plans', params: p })
}

// ---------------------------------------------------------------- 其他

function planPage(p, env) {
  if (p.page === 'bus') needBus(env)
  const query = {}
  if (p.page === 'about' && p.section) query.s = p.section
  if (p.page === 'bus' && p.tab && p.tab !== 'route') query.m = p.tab
  return { effects: [{ type: 'route', path: p.page === 'search' ? '/search' : `/${p.page}`, query }] }
}

function planPreference(p, env) {
  needBus(env)
  return {
    effects: [{ type: 'pref', cat: 'bus', key: 'showPlates', value: p.value !== false }],
    did: { key: p.value !== false ? 'platesOn' : 'platesOff' },
  }
}

/** effects 執行完會停在哪個網址（沒有換頁時回空字串）；測試與「再看一次」連結用 */
export function planHref(effects) {
  const r = [...effects].reverse().find((e) => e.type === 'route')
  if (!r) return ''
  const q = new URLSearchParams(r.query).toString()
  return r.path + (q ? `?${q}` : '')
}
