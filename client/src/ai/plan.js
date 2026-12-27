/**
 * AI 助理：把一個操作指令變成網頁要做的事（effects），不直接動畫面。
 * 瀏覽器由 stores/assistant.js 執行 effects；測試（真的 LLM 來回）用同一份程式，只換掉 env。
 *
 * env：
 *   now            現在時刻（Date）
 *   text           用戶的原句
 *   form           畫面上那個查詢的表單（stores/search.js 的 form；首頁的旅程多了 fromText、toText、use、r、max）
 *   home           那個查詢是首頁的旅程（接著改條件就留在首頁），否則是軌道運輸
 *   searched       那個查詢有沒有結果
 *   fromChosen     表單的起點是用戶或助理填過的（不是預設站）
 *   hasBus         公車有沒有開放
 *   maxRange       研究模式最長幾分鐘
 *   stations()     全部軌道車站
 *   stationSearch(q)  後端站名搜尋（支援拼音），本地找不到才用
 *   busRoutes(q)、busStops(q)  搜尋結果（已依 stores/bus.js 的順序排好）
 *   busRoute(uid)  路線明細
 *   routeUid       目前打開的公車路線頁（RouteUID），沒有就是空字串
 *   position       用戶在對話裡已經給過的座標 { lat, lon }，沒有就是 null
 *   nearestMax     離最近的車站、站牌超過幾公尺就不給方案（後端設定 APP_NEAREST_MAX_METERS）
 *   trips(values, scope)  照首頁旅程的表單值查一次（app_trip/trips），回 { data: { From, To, journeys, Reason, Missing, Incomplete }, meta }；scope：文字的起訖在哪些縣市 { from, to }
 *
 * 回傳 { effects, did?, ask?, choices?, options?, cards?, near?, error? }
 *   effects  { type: 'route', path, query }｜{ type: 'railForm', values }｜{ type: 'railSort', value }｜{ type: 'highlight', target }
 *            ｜{ type: 'busLabel', spec, label }｜{ type: 'locale', lang }｜{ type: 'pref', cat, key, value }
 *   did      做了什麼（{ key, … }，顯示文字由 stores/assistant.js 依目前語言組）
 *   choices  有好幾個符合時給用戶點的選項 [{ kind, item, step }]，點了就執行 step
 *   ask      { key: 'locate', step }：要用戶按「取得所在位置」，step 是拿到位置後要做的指令；{ key: 'whichRoute', name }：問是哪一條
 *   options  給用戶點的回答（文字），點了就當成他說的話送出
 *   note     要告訴用戶的說明 { key: 'guess', place, station }：找不到那個地標，用的是 LLM 說的車站
 *   cards    方案卡片：查到的 journeys 挑幾個（open 是首頁旅程的網址，打開就是同一個查詢、同一個方案），found 是那次查詢的 { values（表單值）, res（回應）, here（用戶的位置） }，
 *            near 是離用戶最近的站；partial：這次有些資料沒查到，方案可能不完整
 *   error    { key, name } 做不到的原因
 */
import { ridesOf, splitTrip, WORTH } from '@/ai/journey'
import { HERE } from '@/ai/steps'
import { dateOf, endZh } from '@/ai/state'
import { cityScopes, distance, findStation, nameOf, nearestStation, norm, routeNameVariants, saidIn, sameName, stopNameVariants, systemInText } from '@/ai/resolve'
import { formatOdEnd, OD_RADIUS_DEFAULT } from '@/utils/busOd'
import { nextSlot } from '@/utils/nextSlot'
import { endQuery, geoCode, isRailEnd } from '@/utils/tripEnd'

const MAX_CHOICES = 6
/** 最多幾張方案卡片；其他的在旅程頁都看得到 */
const MAX_CARDS = 6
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
  trip_plan: planTrip,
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

/** 起訖都換了＝新的查詢，沒說的條件回到預設；只改部分條件、對調起訖（回程）、起訖沒變時是接著改畫面上的那個查詢 */
function isNew(from, to, { form, searched }) {
  const samePair = (from === form.from && to === form.to) || (from === form.to && to === form.from)
  return !!(from && to) && !(samePair && searched)
}

/** 指令參數＋目前表單 → 新的表單值 */
export function railValues(p, from, to, env) {
  const cur = env.form
  const fresh = isNew(from, to, env)
  const slot = nextSlot(env.now)
  const today = env.now.getDay()

  const v = {
    // 首頁才有的欄位（HOME_ONLY）
    ...(env.home && !fresh && { fromText: from ? '' : cur.fromText, toText: to ? '' : cur.toText, use: cur.use, r: cur.r, max: cur.max }),
    from: from || cur.from,
    to: to || cur.to,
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

/** 首頁的表單才有的欄位（stores/tripSearch.js）：起訖不是車站時的名稱、選用的交通工具、站牌範圍、最多轉乘 */
const HOME_ONLY = { fromText: '', toText: '', use: '', r: OD_RADIUS_DEFAULT, max: '' }
/** 首頁的網址（和 composables/tripPage.js 同一形狀）：起訖可以是站牌、座標或文字，空的不寫 */
const homeQuery = (v) => Object.fromEntries(Object.entries({ ...railQuery(v), ...endQuery(v) }).filter(([, x]) => x))

/** 不知道起站：沒說、畫面上沒有查過的結果、表單的起站也沒人選過。這時表單上的是預設站，不能拿來查 */
const noOrigin = (p, env) => !p.from && !env.searched && !env.fromChosen

/** LLM 有時把地標寫在站名的位置（rail_search 的 to「九份」）：不是車站的改當地點，和 trip_plan 一樣由後端用站牌資料找 */
async function asPlaces(p, env) {
  const isStation = (name, system) => pickStation(name, system, env).then(() => true, (e) => {
    if (e instanceof PlanError) return false
    throw e
  })
  const q = { ...p }
  if (p.to && !p.place && !(await isStation(p.to, p.to_system))) Object.assign(q, { place: p.to, to: undefined, to_system: undefined })
  if (p.from && p.from !== HERE && !(await isStation(p.from, p.from_system))) Object.assign(q, { from_place: p.from, from: undefined, from_system: undefined })
  return q
}

const turned = (f) => ({ ...f, from: f.to, to: f.from, fromText: f.toText, toText: f.fromText })
/**
 * 用戶說的起訖是畫面上的（「那回程呢」、重說一次原來的）：那一端從指令拿掉、沿用表單的；對調時連表單一起對調。
 * 只看站名分不出是台鐵還是高鐵站，也找不回首頁選的站牌和座標。車站要查過了，而且兩端都相符，或相符的那一端用戶沒說到
 *（「改去高雄」LLM 有時把畫面上的起站一起寫）才算；否則是新的查詢（「台北到高雄」）。
 * 回傳 [指令, env]
 */
async function onScreen(p, env) {
  const said = { from: p.from, to: p.place || p.to }
  if (!said.from || !said.to) return [p, env]
  const list = await env.stations()
  const zh = (uid) => nameOf(list.find((s) => s.StationUID === uid))
  const hits = (form) => ['from', 'to'].filter((k) => !p[`${k}_system`] && !systemInText(env.text, said[k]) && sameName(said[k], endZh(form, k, zh)))
  const back = turned(env.form)
  const form = hits(back).length > hits(env.form).length ? back : env.form
  const both = env.searched && hits(form).length === 2
  const copied = (k) => env.searched && !!env.text && !saidIn(env.text, said[k], list)
  const keep = hits(form).filter((k) => both || !isRailEnd(form[k]) || copied(k))
  if (!keep.length) return [p, env]
  const drop = { from: ['from', 'from_system'], to: ['to', 'to_system', 'place', 'city'] }
  const gone = keep.flatMap((k) => drop[k])
  return [Object.fromEntries(Object.entries(p).filter(([k]) => !gone.includes(k))), { ...env, form, fromChosen: env.fromChosen || keep.includes('from') }]
}

async function planRail(step, given) {
  let [p, env] = await onScreen(step, given)
  const direct = p.submit !== false && p.mode !== 'research'
  // 只說要去哪裡：和 ask_location 一樣，先問能不能用目前的位置
  if ((p.to || p.place) && direct && noOrigin(p, env)) {
    const { submit: _a, mode: _b, end: _c, ...trip } = p
    return planAskLocation(trip, env)
  }
  p = await asPlaces(p, env)
  const [hasFrom, hasTo] = [p.from || p.from_place, p.to || p.place]
  const landmark = !!(p.from_place || p.place)
  // 起點或終點是地標：直接列方案，沒說的那一端和條件沿用表單；畫面上正在看一段時段的班次時照樣看時段
  if (landmark && direct && (hasTo || env.searched) && ((hasFrom && hasTo) || !env.searched || env.form.mode !== 'research')) {
    const kept = hasFrom && hasTo ? {} : { ...endOfForm(env.form, hasFrom ? 'to' : 'from'), ...termsOfForm(env) }
    return planTrip({ ...kept, ...p }, env)
  }
  const from = hasFrom ? await tripEnd(fromOf(p), env) : null
  const to = hasTo ? await tripEnd(toOf(p), env) : null
  const codes = [from, to].map((x) => x && (x.code || x.text))
  // 首頁查過的接著改就留在首頁；新的查詢開軌道運輸，那裡選不了地標，有地標的開首頁
  const home = landmark || (env.home && !isNew(...codes, env))
  const v = { ...(home && HOME_ONLY), ...railValues(p, ...codes, env) }
  if (from) Object.assign(v, { from: from.code }, home && { fromText: from.text })
  if (to) Object.assign(v, { to: to.code }, home && { toText: to.text })
  const path = home ? '/' : '/search'
  // 起訖沒說完整、畫面上也沒有查過的結果可以沿用：只填表單，不拿表單的預設站去查
  const known = (step.from && (step.to || step.place)) || env.searched
  const submit = p.submit !== false && !!known
  const did = { key: submit ? 'railSearch' : 'railFill', values: v, when: p.time === 'first' || p.time === 'last' ? p.time : '' }
  if (v.from === v.to && (v.fromText || '') === (v.toText || '')) {
    return { effects: [{ type: 'railForm', values: v }, { type: 'route', path, query: {} }], error: { key: 'sameStation', name: p.to || p.from || '' } }
  }
  if (!submit) {
    return { effects: [{ type: 'railForm', values: v }, { type: 'route', path, query: {} }, { type: 'highlight', target: 'railForm' }], did }
  }
  const effects = []
  if (v.mode === 'research' && p.prefer) effects.push({ type: 'railForm', values: { sort: v.sort } })
  effects.push({ type: 'route', path, query: home ? homeQuery(v) : railQuery(v) })
  if (v.mode !== 'research' && p.prefer) effects.push({ type: 'railSort', value: QUICK[p.prefer] })
  return { effects, did }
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

/** 表單的一端（side）當成起點或終點（as）：選好的車站、站牌、座標和打的字原樣沿用 */
const endOfForm = (form, side, as = side) => ({ [`${as}_end`]: { code: form[side], text: isRailEnd(form[side]) ? '' : form[`${side}Text`] || '' } })

/** 查過的條件 → trip_plan 的參數：用戶只說「改去某地標」時沿用；還沒查過就沒有 */
function termsOfForm({ form, now, searched }) {
  if (!searched) return {}
  return {
    date: dateOf(form.week, now), time: form.time, by: form.by, no_hsr: !!(form.extra & 2), no_express: !!(form.extra & 1),
    // 首頁才有的：只選一種交通工具、最多轉乘
    use: form.use || '', max_transfers: form.max ? Number(form.max) : undefined,
  }
}

/** 說到首頁選的站牌、座標時換成那一端的代碼（只有名稱找不回來） */
function pinned(p, { form }) {
  let out = p
  for (const [as, name, keys] of [['from', p.from_place || p.from, ['from', 'from_system', 'from_place', 'from_city']], ['to', p.place || p.to, ['to', 'to_system', 'place', 'city']]]) {
    const side = ['from', 'to'].find((k) => !isRailEnd(form[k]) && sameName(name, endZh(form, k, () => '')))
    if (side) out = { ...Object.fromEntries(Object.entries(out).filter(([k]) => !keys.includes(k))), ...endOfForm(form, side, as) }
  }
  return out
}

/**
 * 起點或終點 → { code, text, scope, station, name }：code、text 是首頁表單的欄位；scope 是地點在哪些縣市；station 是 LLM 說的車站，name 是說給用戶聽的名稱。
 * 站名找不到時當成地點名稱（LLM 有時把地標寫在站名的位置），由後端用站牌資料找
 */
async function tripEnd({ end, name, system, place, city }, env) {
  if (end) return { ...end, station: null, name: end.text }
  const station = name && (await pickStation(name, system, env).catch((e) => {
    if (!(e instanceof PlanError) || name === HERE) throw e
    return null
  }))
  const word = place || (station ? '' : name)
  if (!station && !word) throw new PlanError('placeNotFound', '')
  // 地標寫的就是那個車站（「台中車站」）：用車站查
  if (word && !(station && sameName(word, nameOf(station)))) return { code: '', text: word, scope: cityScopes(city).join(','), station: station || null, name: word }
  return { code: station.StationUID, text: '', station, name: String(station.StationName?.Zh_tw || '').replace(/臺/g, '台') }
}
const fromOf = (p) => ({ end: p.from_end, name: p.from, system: p.from_system, place: p.from_place, city: p.from_city })
const toOf = (p) => ({ end: p.to_end, name: p.to, system: p.to_system, place: p.place, city: p.city })
/** 地標就在站名裡（「台北車站」），或站名就在地標裡：把那一站當成地標不算推測 */
const nameInside = (place, station) => {
  const [a, b] = [norm(place), norm(station.StationName?.Zh_tw)]
  return !!a && !!b && (a.includes(b) || b.includes(a))
}

/**
 * trip_plan 的條件 → 查一次旅程。回傳
 * { values（首頁表單的值，起訖換成後端找到的）, res（回應）, journeys（合條件的 [{ j, i }]，i 是第幾筆）, from, to（tripEnd）, mine（從用戶的位置出發）, note, error }
 */
async function askTrip(step, env) {
  const p = pinned(step, env)
  if (p.only === 'bus') needBus(env)
  const mine = isHere(p.from) && !p.from_place && !p.from_end
  const at = mine ? here(env) : null
  const from = await tripEnd(mine ? { end: { code: geoCode(at.lat, at.lon), text: '' } } : fromOf(p), env)
  const to = await tripEnd(toOf(p), env)
  // 指名高鐵時不帶「不搭高鐵」；「只搭區間車」也就不要公車
  const terms = { date: p.date, time: p.time, by: p.by, no_hsr: p.no_hsr && p.only !== 'hsr', no_express: p.no_express }
  const railOnly = p.only === 'rail' || p.only === 'hsr' || !!p.no_express
  // 地標不在車站旁邊，只搭火車也要接公車：查的時候都選，再挑有搭火車的
  const onward = railOnly && !!(from.text || to.text)
  const values = {
    ...HOME_ONLY,
    ...railValues(terms, 'from', 'to', { ...env, home: false, searched: false }),
    use: p.only === 'bus' ? 'bus' : railOnly ? (onward ? '' : 'rail') : p.use || '',
    max: p.max_transfers === undefined ? '' : String(p.max_transfers),
  }
  const ends = { from, to }
  const ask = (more) => {
    for (const k of ['from', 'to']) Object.assign(values, { [k]: ends[k].code, [`${k}Text`]: ends[k].text })
    return env.trips(Object.assign(values, more), { from: from.scope, to: to.scope })
  }
  let res = await ask()
  let note = null
  // 地標不在站牌資料裡：改用 LLM 說的車站，要告訴用戶那是推測的
  const lost = res.data.Reason === 'placeNotFound' && ends[res.data.Missing]
  if (lost?.station) {
    if (!nameInside(lost.text, lost.station)) note = { key: 'guess', place: lost.text, station: lost.station }
    ends[res.data.Missing] = { ...lost, code: lost.station.StationUID, text: '' }
    res = await ask()
  }
  const stations = mine ? await env.stations() : []
  // 用戶離上車的地方太遠，又沒有車接得過去：不叫他自行前往幾十公里
  const beyond = (j) => {
    const [walk, ride] = [j.Legs[0], ridesOf(j)[0]]
    if (!mine || !walk.Far) return false
    const stop = stations.find((s) => s.StationUID === ride.From.StationUID)?.Position
    return (stop ? distance(at, { lat: stop.Lat, lon: stop.Lon }) : walk.Meters) > env.nearestMax
  }
  const fits = (j) => (!railOnly || (p.only === 'hsr' ? ridesOf(j).some((l) => l.System === 'THSR') : splitTrip(j).rail)) && !beyond(j)
  const pick = () => (res.data.journeys || []).map((j, i) => ({ j, i })).filter((x) => fits(x.j))
  if (!pick().length && onward && !res.data.Reason) res = await ask({ use: 'rail' })
  const journeys = pick()
  for (const [k, end] of [['from', res.data.From], ['to', res.data.To]]) if (!values[k] && end) values[k] = end.StationUID
  let reason = journeys.length ? '' : res.data.Reason || 'noPlan'
  // 附近連一站都沒有：不是這個時間沒車，是離得太遠
  const closest = mine && Math.min(nearestStation(stations, at)?.meters ?? Infinity, res.data.From?.StopMeters ?? Infinity)
  if (reason === 'noPlan' && mine && closest > env.nearestMax) reason = 'tooFar'
  const error = reason && { key: reason, name: ends[res.data.Missing === 'from' ? 'from' : 'to'].name, km: Math.round(env.nearestMax / 1000) }
  return { values, res, journeys, from, to, mine, at, note, error }
}

/** 查到的方案 → 要列的幾張：依說的偏好排；鐵路、公車都有時兩種都要看得到 */
function pickCards(list, prefer) {
  const worth = WORTH[prefer]
  const sorted = worth ? [...list].sort((a, b) => worth(a.j) - worth(b.j) || a.i - b.i) : list
  const out = sorted.slice(0, MAX_CARDS)
  for (const rail of [true, false]) {
    const first = sorted.find((x) => splitTrip(x.j).rail === rail)
    if (first && !out.includes(first)) out[MAX_CARDS - 1] = first
  }
  return out
}

/** 離用戶最近的車站；列的都是公車時是上車的站牌 */
async function nearOf(shown, at, env) {
  if (shown.some((x) => splitTrip(x.j).rail)) {
    const near = nearestStation(await env.stations(), at)
    return near && { Kind: 'rail', Station: near.station, Meters: Math.round(near.meters) }
  }
  const [walk, ride] = [shown[0].j.Legs[0], ridesOf(shown[0].j)[0]]
  return walk.Type === 'ride' ? null : { Kind: 'bus', Stop: { StationName: ride.From.StationName }, Meters: walk.Meters }
}

async function planTrip(p, env) {
  const { values, res, journeys, from, to, mine, at, note, error } = await askTrip(p, env)
  if (error) return { effects: [], error }
  const shown = pickCards(journeys, p.prefer)
  const query = homeQuery(values)
  return {
    effects: [],
    near: mine ? await nearOf(shown, at, env) : null,
    // 只列公車時沒有用到車站，不必說明
    note: shown.some((x) => splitTrip(x.j).rail) ? note : null,
    partial: (res.data.Incomplete || []).length > 0,
    // 旅程頁可以直接用這次查到的，不必再查一次
    found: { values, res, here: at },
    // mine：從用戶的位置出發（卡片寫「離你約…」）；last：查末班車（查的是隔天凌晨抵達）；place：起點、終點的名稱，車站是 null。點卡片開旅程：條件和這次查的一樣，打開那一個方案
    cards: shown.map(({ j, i }) => ({ ...j, mine, last: p.time === 'last', by: values.by, place: { from: isRailEnd(values.from) ? null : from.text, to: isRailEnd(values.to) ? null : to.text }, open: { path: '/', query: { ...query, card: String(i + 1) } } })),
  }
}

/** 位置已經有了就直接整理方案，不再問一次 */
function planAskLocation(p, env) {
  return env.position && (p.to || p.place) ? planTrip(p, env) : askLocate({ method: 'trip_plan', params: p })
}

// ---------------------------------------------------------------- 其他

function planPage(p, env) {
  if (p.page === 'bus') needBus(env)
  const query = {}
  if (p.page === 'about' && p.section) query.s = p.section
  if (p.page === 'bus' && p.tab && p.tab !== 'route') query.m = p.tab
  return { effects: [{ type: 'route', path: p.page === 'home' ? '/' : `/${p.page}`, query }] }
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

/** 不確定的程度：公車照班次資料推估的只用小字說明（estimate），其他的（沒有資料、只知道距離…）用紅字提醒（unsure） */
export function doubtOf(c) {
  const why = c.Uncertain || []
  const unsure = why.some((x) => x !== 'busEstimate')
  return { unsure, estimate: !unsure && why.length > 0 }
}
