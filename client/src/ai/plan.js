/**
 * AI 助理：把一個操作指令變成網頁要做的事（effects），不直接動畫面。
 * 瀏覽器由 stores/assistant.js 執行 effects；測試（真的 LLM 來回）用同一份程式，只換掉 env。
 *
 * env：
 *   now            台灣現在時刻（utils/serviceDay.js 的 taipeiNow）
 *   text           用戶的原句
 *   form           畫面上那個查詢的表單（stores/search.js 的 form；首頁的旅程多了 fromText、toText、use、r、max、trunk，via1～via3 是經由站；day 有值時列首班、末班）
 *   home           那個查詢是首頁的旅程（接著改條件就留在首頁），否則是軌道運輸
 *   searched       那個查詢有沒有結果
 *   planned        剛列出小卡的那次 trip_plan 的條件（plan 的 asked），之後沒有再在網頁上查別的；沒有就是 null
 *   fromChosen     表單的起點是用戶或助理填過的（不是預設站）
 *   hasBus         公車有沒有開放
 *   maxRange       研究模式最長幾分鐘
 *   stations()     全部軌道車站
 *   stationSearch(q)  後端站名搜尋（支援拼音），本地找不到才用
 *   busRoutes(q)、busStops(q, first)  搜尋結果（已依 stores/bus.js 的順序排好；first：哪些縣市的排前面）
 *   busRoute(uid)  路線明細
 *   routeUid       目前打開的公車路線頁（RouteUID），沒有就是空字串
 *   position       用戶在對話裡已經給過的座標 { lat, lon }，沒有就是 null
 *   nearestMax     離最近的車站、站牌超過幾公尺就不給方案（後端設定 APP_NEAREST_MAX_METERS）
 *   trips(values, scope)  照首頁旅程的表單值查一次（app_trip/trips），回 { data: { From, To, Vias, journeys, Reason, Missing, Incomplete }, meta }；scope：文字的起訖、經由站在哪個縣市的可能性 { from, to, via1… }（areaScope 的寫法）
 *
 * 回傳 { effects, did?, ask?, choices?, options?, cards?, asked?, found?, near?, error? }
 *   effects  { type: 'route', path, query }｜{ type: 'railForm', values }｜{ type: 'railSort', value }｜{ type: 'highlight', target }｜{ type: 'locale', lang }｜{ type: 'pref', cat, key, value }
 *   did      做了什麼（{ key, … }，顯示文字由 stores/assistant.js 依目前語言組）
 *   choices  有好幾個符合時給用戶點的選項 [{ kind, item, step }]，點了就執行 step
 *   ask      { key: 'locate', step }：要用戶按「取得所在位置」，step 是拿到位置後要做的指令；{ key: 'whichRoute', name }：問是哪一條
 *   options  給用戶點的回答（文字），點了就當成他說的話送出
 *   note     要告訴用戶的說明 { key: 'guess', place, station }：找不到那個地標，用的是 LLM 說的車站
 *   assumed  first｜last：首班、末班只找得到沒有班次資料的公車，時刻是假設的，要說明
 *   cards    方案卡片：查到的 journeys 挑幾個（open 是首頁旅程的網址，打開就是同一個查詢、同一個方案），near 是離用戶最近的站；partial：這次有些資料沒查到，方案可能不完整；
 *            asked 是這次查的條件，下一句「改成下午三點」接著改（env.planned）
 *   found    已經查好的 { values（表單值）, res（回應）, here（用戶的位置） }：旅程打開同一個查詢時不必再查一次
 *   error    { key, name } 做不到的原因
 */
import { ridesOf, splitTrip, WORTH } from '@/ai/journey'
import { traditional } from '@/ai/context'
import { HERE } from '@/ai/steps'
import { dateOf, endZh } from '@/ai/state'
import { areaScope, cityScopes, distance, findStation, isAmbiguous, nameOf, nearestStation, norm, positionInText, routeNameVariants, saidIn, sameName, stopNameVariants, systemInText } from '@/ai/resolve'
import { OD_RADIUS_DEFAULT } from '@/utils/busOd'
import { nextSlot } from '@/utils/nextSlot'
import { leaveDay, parseDay, SERVICE_DAY_HOUR, serviceNow } from '@/utils/serviceDay'
import { extraQuery, NO_COACH, NO_EXPRESS, NO_HSR } from '@/utils/extra'
import { flipVias, noVias, VIAS, viaQuery, viasOf, viaValues } from '@/utils/via'
import { COACH, endQuery, geoCode, isRailEnd, trunkAfter } from '@/utils/tripEnd'

const MAX_CHOICES = 6
/** 最多幾張方案卡片；其他的在旅程頁都看得到 */
const MAX_CARDS = 6
/** 軌道運輸那一頁沒有首班、末班：首班車用營運日的頭 04:00 起，末班車用隔天 03:55 以前抵達的最後一班（後端會往前找到末班車） */
const FIRST_TIME = '04:00'
const LAST_TIME = '03:55'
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
/** 參數裡的站名、地名、路線名：簡體字換成繁體字 */
const NAMES = ['from', 'to', 'from_place', 'place', 'name', 'board', 'city']
const inTraditional = (p) => ({ ...p, ...Object.fromEntries(NAMES.filter((k) => typeof p?.[k] === 'string').map((k) => [k, traditional(p[k])])), ...(p?.via && { via: p.via.map(inTraditional) }) })

export async function planStep(step, env) {
  const fn = PLAN[step.method]
  if (!fn) return { effects: [], error: { key: 'unknown', name: '' } }
  try {
    return await fn(inTraditional(step.params), env)
  } catch (e) {
    if (e instanceof PlanError) return { effects: e.effects || [], error: e.info }
    if (e instanceof NeedLocation) return askLocate(step)
    throw e
  }
}

const PLAN = {
  rail_sort: planRailSort,
  station: planStation,
  bus_route: planBusRoute,
  bus_stop: planBusStop,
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

/** 表單上的經由站 [{ code, text }, …] */
const formVias = (form) => viasOf(form).map((k) => ({ code: form[k], text: isRailEnd(form[k]) ? '' : form[`${k}Text`] || '' }))

/** 指令參數（時刻、日期、排除條件）＋目前表單 → 新的表單值。首班、末班是 day（首頁的查法），week 是那個營運日；要開軌道運輸時再用 clockOf 換成時刻 */
export function railValues(p, from, to, env) {
  const cur = env.form
  const fresh = isNew(from, to, env)
  const slot = nextSlot(env.now)
  const today = env.now.getDay()

  // 原來列的是首班、末班，只改別的條件時照舊；說了時刻、出發或抵達、一段時間就不是了
  const kept = !fresh && !p.time && !p.by && p.mode !== 'research' ? cur.day || '' : ''
  const v = {
    // 首頁才有的欄位（HOME_ONLY）
    ...(env.home && !fresh && { fromText: from ? '' : cur.fromText, toText: to ? '' : cur.toText, use: cur.use, r: cur.r, max: cur.max, trunk: cur.trunk || '' }),
    from: from || cur.from,
    to: to || cur.to,
    // 經由站：新的查詢不沿用
    ...noVias(),
    ...(!fresh && viasOf(cur).length && viaValues(formVias(cur))),
    mode: p.mode || (fresh ? 'traveler' : cur.mode),
    by: p.by || (fresh ? 'dep' : cur.by),
    extra: fresh ? 0 : cur.extra,
    week: p.date ? weekOf(p.date) : fresh ? today : Number(cur.week),
    time: cur.time,
    start: cur.start,
    end: cur.end,
    sort: cur.sort,
    day: kept,
  }
  if (!fresh && cur.day && !kept && !p.date) leaveDay(Object.assign(v, { day: cur.day }), env.now)
  for (const [no, bit] of [[p.no_express, NO_EXPRESS], [p.no_hsr, NO_HSR], [p.only === 'coach' ? false : p.no_coach, NO_COACH]]) {
    if (no !== undefined) v.extra = no ? v.extra | bit : v.extra & ~bit
  }
  if (v.extra & NO_COACH && v.trunk) v.trunk = ''

  let time = p.time
  // 新的查詢沒說時刻：今天用現在；指定了別的日子用早上八點
  if (!time && fresh) time = p.date && v.week !== today ? '08:00' : 'now'
  if (time === 'now') {
    time = slot.time
    v.week = slot.week
  } else if (parseDay(time)) {
    // 沒說哪一天、今天的首班車已經開走：指的是明天的
    if (time === 'first' && !p.date && fresh && env.now.getHours() >= SERVICE_DAY_HOUR + 2) v.week = (today + 1) % 7
    // 半夜問「今天的末班車」時還在前一天的營運日
    if (time === 'last' && !p.date && v.week === today) v.week = serviceNow(env.now).getDay()
    Object.assign(v, { day: time, by: 'dep', mode: 'traveler' })
    time = ''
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

/** 首班、末班 → 軌道運輸那一頁的時刻 */
const clockOf = (v) => {
  if (!v.day) return v
  return { ...v, day: '', ...(v.day === 'first' ? { time: FIRST_TIME, by: 'dep' } : { time: LAST_TIME, by: 'arr', week: (v.week + 1) % 7 }) }
}
/** 要開的那一頁的表單值 */
const valuesFor = (path, v) => (path === '/' ? v : clockOf({ ...v, extra: v.extra & ~NO_COACH }))

const defined = (q) => Object.fromEntries(Object.entries(q).filter(([, x]) => x !== undefined))
/** 表單值 → 時刻檢索的網址（和 SearchView 的 formQuery 同一形狀，打開就會查詢） */
export function railQuery(v) {
  const research = v.mode === 'research'
  const q = { a: v.from, b: v.to, w: String(v.week), ...defined(viaQuery(v)) }
  if (research) Object.assign(q, { m: 'research', startTime: v.start, endTime: v.end })
  else if (v.day) q.day = v.day
  else q.time = v.time
  if (v.by === 'arr' && !v.day) q.by = 'arr'
  return Object.assign(q, JSON.parse(JSON.stringify(extraQuery(v.extra))))
}

/** 首頁的表單才有的欄位（stores/tripSearch.js）：起訖不是車站時的名稱、選用的交通工具、站牌範圍、最多轉乘、國道客運幹線 */
const HOME_ONLY = { fromText: '', toText: '', use: '', r: OD_RADIUS_DEFAULT, max: '', trunk: '' }
/** 首頁的網址（和 composables/tripPage.js 同一形狀）：起訖可以是站牌、座標或文字，空的不寫 */
const homeQuery = (v) => Object.fromEntries(Object.entries({ ...railQuery(v), ...extraQuery(v.extra, true), ...endQuery(v), ...viaQuery(v, true) }).filter(([, x]) => x))

// ---------------------------------------------------------------- 起訖查詢（trip_plan）

/** 起點、終點各自的參數；*_end 是表單或上次查詢已經定好的一端 { code, text } */
const END = {
  from: { name: 'from', system: 'from_system', place: 'from_place', area: 'from_area', end: 'from_end' },
  to: { name: 'to', system: 'to_system', place: 'place', area: 'to_area', end: 'to_end' },
}
const SIDES = ['from', 'to']
const other = { from: 'to', to: 'from' }
const omit = (p, keys) => Object.fromEntries(Object.entries(p).filter(([k]) => !keys.includes(k)))
const dropEnd = (p, side) => omit(p, Object.values(END[side]))
/** 把 p 的 side 那一端拿來當 as */
const takeEnd = (p, side, as = side) => Object.fromEntries(Object.entries(END[side]).filter(([, k]) => p[k] !== undefined).map(([f, k]) => [END[as][f], p[k]]))
/** 用戶說的名稱：地標優先（車站只是附近的） */
const saidOf = (p, side) => p[END[side].place] || p[END[side].name] || ''
const has = (p, side) => !!(saidOf(p, side) || p[END[side].end])
const whole = (p) => has(p, 'from') && has(p, 'to')
const isHere = (name) => name === HERE
const sameSaid = (a, b) => (isHere(a) || isHere(b) ? a === b : sameName(a, b))

/** 表單的一端（side）當成起點或終點（as）：選好的車站、站牌、座標和打的字原樣沿用 */
const endOfForm = (form, side, as = side) => ({ [END[as].end]: { code: form[side], text: isRailEnd(form[side]) ? '' : form[`${side}Text`] || '' } })

/** 表單查過的條件 → 指令的參數：用戶只說要改的時沿用 */
const termsOfForm = ({ form, now }) => ({
  date: dateOf(form.week, form.day ? serviceNow(now) : now), time: form.day || form.time, by: form.by, no_hsr: !!(form.extra & NO_HSR), no_express: !!(form.extra & NO_EXPRESS),
  // 旅程才有的：只選一種交通工具、站牌範圍、最多轉乘、國道客運幹線、不搭國道客運
  no_coach: !!(form.extra & NO_COACH), via: formVias(form).map((end) => ({ end })), use: form.use || '', trunk: form.trunk || '', r: form.r, max_transfers: form.max ? Number(form.max) : undefined,
})
/** 用戶改了交通工具：表單原來選的不留。「不搭高鐵」「不搭國道客運」和原來指名搭它的互相取代 */
const dropped = (old, p) => [
  ...(p.only ? ['use', 'trunk', 'only'] : []),
  ...(p.only === 'coach' ? ['no_coach'] : []),
  ...(p.no_coach ? ['trunk'] : []),
  ...((p.no_hsr && old.only === 'hsr') || (p.no_coach && old.only === 'coach') ? ['only'] : []),
]
/** 經由站的一個 → 起點的寫法（tripEnd 用）；end 是已經定好的 { code, text } */
const viaStep = (v) => ({ from: v.name, from_system: v.system, from_place: v.place, from_area: v.area, from_end: v.end })
const viaEnds = (p, env, how) => Promise.all((p.via || []).map((v) => tripEnd(viaStep(v), 'from', env, how)))
const merge = (old, p) => ({ ...omit(old, dropped(old, p)), ...p })

/**
 * 用戶說的起訖裡，哪幾端是上一次查詢的（old＝{ from, to } 名稱）。對調時（「那回程呢」）swap 是 true。
 * 說的兩端都相符，或相符的那一端用戶這句話沒說到（「改去高雄」LLM 有時把原來的起站一起寫）才算；否則是新的查詢（「台北到高雄」）。
 * pinned(side)：那一端不是車站（站牌、座標、打的字），只有名稱找不回來，相符就算
 */
async function sameEnds(p, old, env, pinned = () => false) {
  const hits = (swap) => SIDES.filter((k) => {
    const said = saidOf(p, k)
    return said && !p[END[k].system] && !systemInText(env.text, said) && sameSaid(said, old[swap ? other[k] : k])
  })
  const swap = hits(true).length > hits(false).length
  const same = hits(swap)
  const list = same.length ? await env.stations() : []
  const copied = (k) => (isHere(saidOf(p, k)) ? !positionInText(env.text) : !!env.text && !saidIn(env.text, saidOf(p, k), list))
  return { swap, keep: same.filter((k) => same.length === 2 || pinned(swap ? other[k] : k) || copied(k)) }
}

/** 上次列小卡的查詢，某一端叫什麼 */
const askedZh = (p, side, zh) => (isHere(saidOf(p, side)) ? '用戶的位置' : saidOf(p, side) || endZh({ [side]: p[END[side].end]?.code, [`${side}Text`]: p[END[side].end]?.text }, side, zh))
/** 給 LLM 看的：剛列的小卡是用什麼條件查的（用戶接著改時，它才知道原來是什麼） */
export function askedRow(p, zh) {
  const vias = (p.via || []).map((v) => askedZh(viaStep(v), 'from', zh)).filter(Boolean)
  const time = p.time && ({ now: '現在', first: '首班車', last: '末班車' }[p.time] || p.time)
  const terms = [
    vias.length && `經由 ${vias.join('、')}`, p.date, time && `${time}${p.by === 'arr' ? ' 前抵達' : ''}`, { rail: '只搭鐵路', bus: '只搭公車', hsr: '搭高鐵', coach: '長途搭國道客運' }[p.only],
    { fastest: '最早到', shortest: '車程最短', transfers: '轉乘最少', cheapest: '最便宜' }[p.prefer],
    p.no_hsr && '不搭高鐵', p.no_express && '不搭對號車', p.no_coach && '不搭國道客運', p.max_transfers !== undefined && `最多轉 ${p.max_transfers} 次`,
  ].filter(Boolean)
  return `查詢條件：${askedZh(p, 'from', zh)} → ${askedZh(p, 'to', zh)}${terms.length ? `，${terms.join('，')}` : ''}`
}

/** 接著改剛列出小卡的那次查詢 → 完整的條件；起訖都是新說的回 null */
async function followCards(p, env) {
  const old = env.planned
  const zh = await namesOf(env)
  const names = Object.fromEntries(SIDES.map((k) => [k, isHere(saidOf(old, k)) ? HERE : askedZh(old, k, zh)]))
  const { swap, keep } = await sameEnds(p, names, env)
  if (whole(p) && !keep.length) return null
  const ends = SIDES.map((k) => (has(p, k) && !keep.includes(k) ? takeEnd(p, k) : takeEnd(old, swap ? other[k] : k, k)))
  const terms = (x) => dropEnd(dropEnd(x, 'from'), 'to')
  const kept = terms(old)
  // 回程：經由站的順序也反過來
  if (swap && kept.via) kept.via = [...kept.via].reverse()
  return { ...merge(kept, terms(p)), ...ends[0], ...ends[1] }
}
const namesOf = async (env) => {
  const list = await env.stations()
  return (uid) => nameOf(list.find((s) => s.StationUID === uid))
}

/**
 * 起訖查詢。分成三種：
 *   接著改（只說了要改的條件，或說的是上一次的起訖）：剛列過小卡就再列一次小卡；畫面上是查詢結果就直接改那一頁
 *   新的查詢：在聊天室列小卡，點了才開旅程
 *   看一段時間的所有班次（research）、只填表單（submit＝false）：直接開旅程
 */
async function planTrip(step, env) {
  if (step.only === 'bus' || step.only === 'coach') needBus(env)
  let p = { ...step }
  // 這句話就是座標（按了「取得所在位置」）：從那裡出發
  if (!has(p, 'from') && !isHere(saidOf(p, 'to')) && env.position && positionInText(env.text)) p.from = HERE
  if (env.planned) p = (await followCards(p, env)) || p
  else {
    const zh = await namesOf(env)
    const { swap, keep } = await sameEnds(p, { from: endZh(env.form, 'from', zh), to: endZh(env.form, 'to', zh) }, env, (k) => !isRailEnd(env.form[k]))
    // 沒查過時，表單上的車站不算；選好的站牌、座標才算
    const kept = keep.filter((k) => env.searched || !isRailEnd(env.form[swap ? other[k] : k]))
    const form = swap && kept.length ? turned(env.form) : env.form
    if (env.searched && (kept.length || !whole(p))) return editPage(kept.reduce(dropEnd, p), { ...env, form })
    for (const k of kept) p = { ...dropEnd(p, k), ...endOfForm(form, k) }
  }
  if (p.submit === false || !has(p, 'to')) return fillForm(p, env)
  if (!has(p, 'from')) {
    // 沒說從哪裡出發：給過位置就從那裡；表單上選過起點就用它；都沒有就先問，不拿表單的預設站去查
    if (env.position) p.from = HERE
    else if (env.fromChosen) p = { ...p, ...endOfForm(env.form, 'from') }
    else return planAskLocation(p, env)
  }
  return p.mode === 'research' ? openRange(p, env) : planCards(p, env)
}
const turned = (f) => {
  const g = { ...f, from: f.to, to: f.from, fromText: f.toText, toText: f.fromText, ...flipVias(f) }
  return f.trunk ? { ...g, trunk: trunkAfter(f.trunk, f, g) } : g
}

/** LLM 有時把地標寫在站名的位置（to「九份」）：不是車站的改當地點，由後端用站牌資料找 */
async function asPlaces(p, env) {
  let q = p
  for (const k of SIDES) {
    const { name, system, place } = END[k]
    if (!p[name] || p[place] || isHere(p[name])) continue
    const station = await pickStation(p[name], p[system], env).catch((e) => {
      if (e instanceof PlanError) return null
      throw e
    })
    if (!station) q = { ...omit(q, [name, system]), [place]: p[name] }
  }
  return q
}

/** 搭乘工具、最多轉乘 → 旅程表單的欄位；沒說的不動。有經由站（v）時沒有國道客運幹線可以選，指名國道客運就只搭公車客運 */
const usesOf = (p, v) => ({ ...(p.only && { use: { bus: 'bus', coach: viasOf(v).length ? 'bus' : '', all: '' }[p.only] ?? 'rail' }), ...((p.only || viasOf(v).length) && { trunk: p.only === 'coach' && !viasOf(v).length ? COACH : '' }), ...(p.max_transfers !== undefined && { max: String(p.max_transfers) }) })

/** 畫面上有查詢結果，接著改：直接改那一頁（旅程或軌道運輸）。p 只有要改的，沒說的沿用表單 */
async function editPage(given, env) {
  const p = await asPlaces(given, env)
  const asks = p.submit !== false
  const research = p.mode === 'research' || (p.mode !== 'traveler' && env.form.mode === 'research')
  const moved = SIDES.some((k) => has(p, k))
  const all = () => ({ ...SIDES.reduce((o, k) => ({ ...o, ...(has(p, k) ? null : endOfForm(env.form, k)) }), {}), ...merge(omit(termsOfForm(env), moved ? ['trunk'] : []), p) })
  // 那一頁沒有的條件（地標要找車站和公車、只搭高鐵；軌道運輸沒有公車和轉乘次數）：列小卡
  const vias = await viaEnds(p, env, { exact: true })
  const landmark = !!(p.from_place || p.place || vias.some((e) => !e.code && !e.byName))
  if (asks && !research && (landmark || p.only === 'hsr' || (!env.home && (p.only === 'bus' || p.only === 'coach' || p.no_coach || p.max_transfers !== undefined)))) return planCards(all(), env)
  const home = env.home || landmark
  const ends = {}
  for (const k of SIDES) if (has(p, k)) ends[k] = await tripEnd(p, k, env, { exact: !home || research || !asks })
  let codes = SIDES.map((k) => ends[k] && (ends[k].code || ends[k].text))
  if (asks && (SIDES.some((k) => ends[k] && !ends[k].code) || vias.some((e) => !e.code))) {
    // 只有名稱、不確定是哪一個：先查一次，用後端找到的
    const got = await askTrip({ ...omit(all(), ['mode', 'end']), ...(home ? null : { only: 'rail' }) }, env)
    if (got.error?.key === 'placeNotFound') return { effects: [], error: got.error }
    if (home && !research) return openPage('/', got.values, p, { found: { values: got.values, res: got.res, here: got.at } })
    for (const k of SIDES) if (ends[k]) ends[k] = { code: got.values[k], text: got.values[`${k}Text`] }
    codes = SIDES.map((k) => ends[k]?.code)
    vias.forEach((e, i) => (vias[i] = { code: got.values[VIAS[i]], text: got.values[`${VIAS[i]}Text`] }))
  }
  const v = { ...(home && HOME_ONLY), ...railValues(p, ...codes, env), ...(p.via && viaValues(vias)) }
  if (home) Object.assign(v, usesOf(p, v))
  for (const k of SIDES) if (ends[k]) Object.assign(v, { [k]: ends[k].code }, home && { [`${k}Text`]: ends[k].text })
  if (v.trunk && !p.only) v.trunk = trunkAfter(v.trunk, env.form, v)
  const path = home ? '/' : '/search'
  if (v.from === v.to && (v.fromText || '') === (v.toText || '') && !viasOf(v).length) {
    return { effects: [{ type: 'railForm', values: valuesFor(path, v) }, { type: 'route', path, query: {} }], error: { key: 'sameStation', name: saidOf(p, 'to') || saidOf(p, 'from') } }
  }
  return asks ? openPage(path, v, p) : filled(path, v, p)
}

/** 打開旅程或軌道運輸並查詢 */
function openPage(path, v, p, more = {}) {
  const research = v.mode === 'research'
  const effects = [{ type: 'route', path, query: path === '/' ? homeQuery(v) : railQuery(clockOf(v)) }]
  if (p.prefer && research) effects.unshift({ type: 'railForm', values: { sort: v.sort } })
  else if (p.prefer) effects.push({ type: 'railSort', value: QUICK[p.prefer] })
  return { effects, did: { key: 'railSearch', values: v }, ...more }
}
const filled = (path, v, p) => ({ effects: [{ type: 'railForm', values: valuesFor(path, v) }, { type: 'route', path, query: {} }, { type: 'highlight', target: 'railForm' }], did: { key: 'railFill', values: v } })

/** 只填表單、等用戶按「尋找」：起訖都說了開旅程；只說了一部分就填在畫面上的那個表單，沒說的那一端不動 */
async function fillForm(given, env) {
  const p = await asPlaces(given, env)
  const ends = {}
  for (const k of SIDES) if (has(p, k)) ends[k] = await tripEnd(p, k, env, { exact: true })
  const vias = await viaEnds(p, env, { exact: true })
  const home = env.home || whole(p) || SIDES.some((k) => ends[k]?.text) || vias.some((e) => e.text)
  const v = { ...(home && whole(p) && HOME_ONLY), ...railValues(p, ...SIDES.map((k) => ends[k] && (ends[k].code || ends[k].text)), env), ...(p.via && viaValues(vias)) }
  if (home) Object.assign(v, usesOf(p, v))
  for (const k of SIDES) {
    if (ends[k]) Object.assign(v, { [k]: ends[k].code }, home && { [`${k}Text`]: ends[k].text })
    else if (home && !env.home) delete v[k]
  }
  return filled(home ? '/' : '/search', v, p)
}

/** 看一段時間的所有班次：開旅程的研究模式。有一端只有名稱時，先查一次把它是哪一個地方定下來 */
async function openRange(given, env) {
  const p = await asPlaces(given, env)
  const [from, to] = await Promise.all(SIDES.map((k) => tripEnd(p, k, env, { exact: true })))
  const vias = await viaEnds(p, env, { exact: true })
  const got = [from, to, ...vias].every((e) => e.code) ? { values: { ...HOME_ONLY, from: from.code, to: to.code, ...viaValues(vias) } } : await askTrip(omit(p, ['mode', 'end']), env)
  if (got.error?.key === 'placeNotFound') return { effects: [], error: got.error }
  const fresh = railValues(p, 'from', 'to', { ...env, home: false, searched: false })
  return openPage('/', { ...got.values, ...omit(fresh, [...SIDES, ...Object.keys(noVias())]), ...usesOf(p, got.values) }, p)
}

function planRailSort(p, env) {
  // 剛列的是小卡：照要的順序再列一次
  if (env.planned) return planTrip({ prefer: p.by === 'default' ? 'fastest' : p.by }, env)
  if (!env.searched) throw new PlanError('noResult')
  return { effects: [{ type: 'railSort', value: QUICK[p.by] }] }
}

async function planStation(p, env) {
  const s = await pickStation(p.name, p.system, env)
  const query = { s: s.StationUID }
  // 帶 on：那天是例假日時，車站頁改列假日班表（不是例假日就不看）
  if (p.date) Object.assign(query, { w: String(weekOf(p.date)), on: p.date })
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

/** 上車站名 → 這條路線上那一站的 StopUID（找不到就不標）。兩個方向都有時先用後面還有站、可以上車的那一個 */
async function boardStop(uid, name, env) {
  const detail = await env.busRoute(uid).catch(() => null)
  const names = stopNameVariants(name).map(norm)
  let loose = ''
  const lists = (detail?.SubRoutes || []).map((sub) => sub.Stops || [])
  const boards = lists.map((list) => list.slice(0, -1).filter((s) => s.BoardLimit !== -1))
  for (const stops of [...boards, ...lists]) {
    const hit = stops.find((s) => names.includes(norm(s.StopName?.Zh_tw)))
    if (hit) return hit.StopUID
    if (!loose) loose = stops.find((s) => norm(s.StopName?.Zh_tw).includes(names[0]))?.StopUID || ''
  }
  return loose
}

/** 站牌名稱的搜尋：依序試幾種寫法，第一個有「完全相同」的就用它；都沒有完全相同時用第一個有結果的。first：哪些縣市的排前面；only：只要那些縣市的（一個都沒有時放寬到全部） */
async function searchStops(name, first, only, env) {
  let found = null
  for (const q of stopNameVariants(name)) {
    const all = await env.busStops(q, first.join(','))
    const inside = only ? all.filter((g) => first.includes(g.City || g.Scope)) : []
    const list = inside.length ? inside : all
    const exact = list.filter((g) => isExact(g, 'StationName', [q]))
    if (exact.length) return { q, list, exact }
    if (list.length && !found) found = { q, list, exact: [] }
  }
  return found
}

/** 可能性到這麼高就當成確定在那個縣市 */
const SURE = 0.9

async function planBusStop(p, env) {
  needBus(env)
  const first = Object.keys(p.area || {})
  const listOf = (q) => ({ type: 'route', path: '/bus', query: { m: 'stop', q, ...(first.length && { c: first.join(',') }) } })
  const r = await searchStops(p.name, first, (p.area?.[first[0]] || 0) >= SURE, env)
  if (!r) {
    const e = new PlanError('busStopNotFound', p.name)
    e.effects = [listOf(p.name)]
    throw e
  }
  if (r.exact.length === 1) {
    const g = r.exact[0]
    return { effects: [{ type: 'route', path: `/bus/stop/${g.StopUIDs[0]}`, query: {} }], did: { key: 'busStop', stop: g } }
  }
  return { effects: [listOf(r.q)], did: { key: 'busStopList', name: r.q } }
}

// ---------------------------------------------------------------- 方案卡片

/** 說到首頁選的站牌、座標時換成那一端的代碼（只有名稱找不回來） */
function pinned(p, { form }) {
  let out = p
  for (const as of SIDES) {
    const side = SIDES.find((k) => !isRailEnd(form[k]) && sameName(saidOf(p, as), endZh(form, k, () => '')))
    if (side) out = { ...dropEnd(out, as), ...endOfForm(form, side, as) }
  }
  return out
}

/**
 * p 的一端 → { code, text, scope, station, name }：code、text 是首頁表單的欄位；scope 是地點在哪個縣市的可能性；station 是 LLM 說的車站，name 是說給用戶聽的名稱。
 * 站名找不到時當成地點名稱（LLM 有時把地標寫在站名的位置）。地點由後端用車站與站牌資料找（兩端一起挑）；
 * 車站也可能和別的縣市的地點同名（龍山寺：台北的捷運站、台南的站牌），LLM 說了在哪個縣市時一樣送名稱（byName）。
 * exact：能直接定下來的車站就用代碼，只有同名車站散在不同城市時才送名稱
 */
async function tripEnd(p, side, env, { exact = false } = {}) {
  const keys = END[side]
  const [end, name, system, place, area] = [p[keys.end], p[keys.name], p[keys.system], p[keys.place], p[keys.area]]
  if (end) return { ...end, station: null, name: end.text }
  if (isHere(place || name)) {
    const at = here(env)
    return { code: geoCode(at.lat, at.lon), text: '', station: null, name: '' }
  }
  const station = name && (await pickStation(name, system, env).catch((e) => {
    if (!(e instanceof PlanError)) throw e
    return null
  }))
  const word = place || (station ? '' : name)
  if (!station && !word) throw new PlanError('placeNotFound', '')
  const scope = areaScope(area)
  const zh = station ? String(station.StationName?.Zh_tw || '').replace(/臺/g, '台') : ''
  // 地標寫的就是那個車站（「台中車站」）：用車站查
  if (word && !(station && sameName(word, zh))) return { code: '', text: word, scope, station: station || null, name: word }
  const byName = !system && !systemInText(env.text, zh) && sameName(name, zh) && ((scope && !exact) || isAmbiguous(await env.stations(), zh))
  return byName ? { code: '', text: zh, scope, station, name: zh, byName } : { code: station.StationUID, text: '', station, name: zh }
}
/** 地標就在站名裡（「台北車站」），或站名就在地標裡：把那一站當成地標不算推測 */
const nameInside = (place, station) => {
  const [a, b] = [norm(place), norm(station.StationName?.Zh_tw)]
  return !!a && !!b && (a.includes(b) || b.includes(a))
}

/**
 * 完整的條件 → 查一次旅程。回傳
 * { values（首頁表單的值，起訖換成後端找到的）, res（回應）, journeys（合條件的 [{ j, i }]，i 是第幾筆）, from, to（tripEnd）, mine（從用戶的位置出發）, note, error }
 */
async function askTrip(step, env) {
  const p = pinned(step, env)
  const mine = isHere(saidOf(p, 'from'))
  const at = mine || isHere(saidOf(p, 'to')) ? here(env) : null
  const from = await tripEnd(p, 'from', env)
  const to = await tripEnd(p, 'to', env)
  const vias = await viaEnds(p, env)
  // 指名高鐵、國道客運時不帶「不搭」它；「不搭對號車」只限制台鐵，公車照樣列（研究模式 openRange 也一樣）
  const terms = { date: p.date, time: p.time, by: p.by, no_hsr: p.no_hsr && p.only !== 'hsr', no_express: p.no_express, no_coach: p.no_coach && p.only !== 'coach' }
  const railOnly = p.only === 'rail' || p.only === 'hsr'
  // 地標不在車站旁邊，只搭火車也要接公車：查的時候都選，再挑有搭火車的
  const landmark = (x) => !!x.text && !x.byName
  const onward = railOnly && [from, to, ...vias].some(landmark)
  const values = {
    ...HOME_ONLY,
    ...railValues(terms, 'from', 'to', { ...env, home: false, searched: false }),
    // 有經由站時沒有國道客運幹線可以選，改成只搭公車客運
    use: p.only === 'bus' || (p.only === 'coach' && vias.length) ? 'bus' : railOnly ? (onward ? '' : 'rail') : p.use || '',
    r: p.r || HOME_ONLY.r,
    max: p.max_transfers === undefined ? '' : String(p.max_transfers),
    trunk: vias.length ? '' : p.only === 'coach' ? COACH : (!p.only && !p.no_coach && p.trunk) || '',
  }
  const ends = { from, to, ...Object.fromEntries(vias.map((e, i) => [VIAS[i], e])) }
  const ask = (more) => {
    for (const k of Object.keys(ends)) Object.assign(values, { [k]: ends[k].code, [`${k}Text`]: ends[k].text })
    values.vias = vias.length
    return env.trips(Object.assign(values, more), Object.fromEntries(Object.entries(ends).map(([k, e]) => [k, e.scope])))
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
  // 只搭火車時，公車只用來接到地標：第一班和最後一班火車之間不夾公車，車站那一端也不先搭客運（台北到太魯閣先坐客運到宜蘭）。都是這種時才列
  const railOnlyRide = (j) => {
    const bus = ridesOf(j).map((l) => l.Mode === 'bus')
    const [a, b] = [bus.indexOf(false), bus.lastIndexOf(false)]
    return !bus.slice(a, b).includes(true) && (a === 0 || mine || landmark(from)) && (b === bus.length - 1 || landmark(to))
  }
  // 幾點前要到：已經開走的不列（傍晚問「明早六點前到」，最晚一班可能是今天上午的）。env.now 讀出來也是台灣的日期時刻，和裝置的時區無關
  const day = values.by === 'arr' && Date.parse(`${p.date || dateOf(values.week, env.now)}T00:00:00`)
  const gone = (j) => !!day && day + j.DepartureMinute * 60000 < env.now.getTime() - 60000
  const pick = () => {
    const list = (res.data.journeys || []).map((j, i) => ({ j, i })).filter((x) => fits(x.j) && !gone(x.j))
    const best = onward && p.only === 'rail' && !vias.length ? list.filter((x) => railOnlyRide(x.j)) : []
    return best.length ? best : list
  }
  if (!pick().length && onward && !res.data.Reason) res = await ask({ use: 'rail' })
  // 國道客運當長途幹線的走法只有兩地隔得夠遠才有；沒有時改找只搭公車客運的（台北到宜蘭）
  if (values.trunk === COACH && !pick().length && res.data.Reason === 'noPlan') res = await ask({ use: 'bus', trunk: '' })
  const journeys = pick()
  for (const [k, end] of [['from', res.data.From], ['to', res.data.To], ...vias.map((_, i) => [VIAS[i], res.data.Vias?.[i]])]) if (!values[k] && end) values[k] = end.StationUID
  let reason = journeys.length ? '' : res.data.Reason || 'noPlan'
  // 附近連一站都沒有：不是這個時間沒車，是離得太遠
  const closest = mine && Math.min(nearestStation(stations, at)?.meters ?? Infinity, res.data.From?.StopMeters ?? Infinity)
  if (['noPlan', 'noLand'].includes(reason) && mine && closest > env.nearestMax) reason = 'tooFar'
  const error = reason && { key: reason, name: (ends[res.data.Missing] || to).name, km: Math.round(env.nearestMax / 1000) }
  return { values, res, journeys, from, to, mine, at, note, error }
}

/** 在每個經由站都下車換車的方案（同一班車直接開過去的不算）；沒有經由站時是 false */
const changesAt = (j) => !!j.Vias?.length && !j.Vias.some((v) => v.Through)

/** 到了哪一個經由站以後，接著搭的是公車（「在松山轉公車」） */
const busAfter = (j) => j.Vias.some((v) => j.Legs.find((l) => l.Type === 'ride' && l.DepartureMinute >= v.ArrivalMinute)?.Mode === 'bus')

/** 查到的方案 → 要列的幾張：依說的偏好排；說了要在哪裡轉車時一定有一張真的在那裡換車，鐵路、公車都有時兩種都要看得到 */
function pickCards(list, prefer) {
  const worth = WORTH[prefer]
  const sorted = worth ? [...list].sort((a, b) => worth(a.j) - worth(b.j) || a.i - b.i) : list
  const must = [changesAt, (j) => changesAt(j) && busAfter(j), (j) => splitTrip(j).rail, (j) => !splitTrip(j).rail]
  const out = sorted.slice(0, MAX_CARDS)
  const kept = new Set(sorted.slice(0, 1))
  for (const fits of must) {
    const first = [...out, ...sorted].find((x) => fits(x.j))
    if (!first) continue
    // 換掉最後面那張不是為了別的條件留下來的
    if (!out.includes(first)) {
      const at = out.map((x) => kept.has(x)).lastIndexOf(false)
      if (at < 0) continue
      out[at] = first
    }
    kept.add(first)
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

async function planCards(p, env) {
  const { values, res, journeys, from, to, mine, at, note, error } = await askTrip(p, env)
  if (values.from && values.from === values.to && !viasOf(values).length) return { effects: [], error: { key: 'sameStation', name: to.name } }
  if (error) return { effects: [], error }
  const shown = pickCards(journeys, p.prefer)
  const query = homeQuery(values)
  // 接著改條件時起訖就是這次找到的地方，不再用名稱找一次；車站是推測的時候留著原來說的，下次照樣說明
  const via = viasOf(values).map((k) => ({ end: { code: values[k], text: isRailEnd(values[k]) ? '' : values[`${k}Text`] } }))
  const settled = (k) => (isHere(saidOf(p, k)) ? { [END[k].name]: HERE } : { [END[k].end]: { code: values[k], text: isRailEnd(values[k]) ? '' : values[`${k}Text`] } })
  return {
    effects: [],
    near: mine ? await nearOf(shown, at, env) : null,
    // 改查 LLM 說的車站時一律說明；只搭公車也是到那一站，不是用戶說的地方
    note,
    assumed: res.meta?.no_schedule ? values.day : '',
    partial: (res.data.Incomplete || []).length > 0,
    asked: note ? p : { ...dropEnd(dropEnd(p, 'from'), 'to'), ...settled('from'), ...settled('to'), ...(via.length && { via }) },
    // 旅程頁可以直接用這次查到的，不必再查一次
    found: { values, res, here: at },
    // mine：從用戶的位置出發（卡片寫「離你約…」）；by：arr＝第一個是最晚出發的（以抵達為準、末班）；place：起點、終點的名稱，車站是 null。點卡片開旅程：條件和這次查的一樣，打開那一個方案
    cards: shown.map(({ j, i }) => ({ ...j, mine, by: values.day === 'last' ? 'arr' : values.by, place: { from: isRailEnd(values.from) ? null : from.text, to: isRailEnd(values.to) ? null : to.text }, open: { path: '/', query: { ...query, card: String(i + 1) } } })),
  }
}

/** 從用戶的位置出發：給過位置就直接列小卡，沒有就先請他提供 */
function planAskLocation(p, env) {
  const step = { ...omit(p, ['submit']), from: HERE }
  return env.position && has(p, 'to') ? planTrip(step, env) : askLocate({ method: 'trip_plan', params: step })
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
