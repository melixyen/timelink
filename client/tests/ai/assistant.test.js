/**
 * AI 助理的純函式：指令檢查（steps）、SSE 拆解（sse）、操作計畫（plan）、給 LLM 的畫面狀態（state）。不連網路。
 * LLM 真的來回的題目在 ask_llm.mjs（要後端與金鑰，不放進 npm test）
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { normalizeSteps } from '@/ai/steps'
import { createSseParser, sseFetch } from '@/ai/sse'
import { backToDraft, takeBatch } from '@/ai/queue'
import { createAiClient } from '@/ai/client'
import { planHref, planStep, railValues } from '@/ai/plan'
import { positionInText } from '@/ai/resolve'
import { railOrigins } from '@/ai/suggest'
import { buildState, dateOf, resultRows } from '@/ai/state'

const st = (uid, zh, en, lat = 25, lon = 121) => ({ StationUID: uid, System: uid.split('-')[0], StationName: { Zh_tw: zh, En: en }, Position: { Lat: lat, Lon: lon }, StationPosition: { PositionLat: lat, PositionLon: lon } })
const STATIONS = [
  st('TRA-1000', '臺北', 'Taipei'), st('THSR-1000', '台北', 'Taipei'), st('TRA-3300', '臺中', 'Taichung'),
  st('THSR-1040', '台中', 'Taichung'), st('THSR-1070', '左營', 'Zuoying'), st('TRA-7000', '花蓮', 'Hualien'),
]
// 2026-12-23 星期三 10:02
const NOW = new Date(2026, 11, 23, 10, 2)
const FORM = { mode: 'traveler', from: 'TRA-1000', to: 'TRA-7000', week: 3, time: '10:05', start: '07:00', end: '09:00', by: 'dep', sort: 'arrival', extra: 0 }
const group = (id, name, lat, lon, scope = 'TPE', match = 'exact') => ({ Scope: scope, City: scope, StationID: id, StationName: { Zh_tw: name }, Position: { Lat: lat, Lon: lon }, StopUIDs: [`${scope}${id}`], Match: match })
const env = (o = {}) => ({
  now: NOW, form: { ...FORM }, searched: false, hasBus: true, maxRange: 180,
  stations: async () => STATIONS, stationSearch: async () => [],
  busRoutes: async () => [], busStops: async () => [], busRoute: async () => null,
  position: null, nearestMax: 10000, journeys: async () => [], busNearest: async () => [], busPlan: async () => [], ...o,
})
const step = (method, params) => ({ method, params })
const route = (p) => p.effects.find((e) => e.type === 'route')

test('steps：不認得的 method、參數、值丟掉，最多四個', () => {
  assert.deepEqual(normalizeSteps(null), [])
  assert.deepEqual(normalizeSteps({ steps: [{ method: 'eval', params: { code: 'x' } }, { method: 'constructor', params: {} }] }), [])
  assert.deepEqual(normalizeSteps({ steps: [{ method: 'rail_search', params: { from: '台北', to: 'null', date: '2026-02-30', time: '9:05', submit: 'true', evil: 1 } }] }), [
    { method: 'rail_search', params: { from: '台北', time: '09:05', submit: true } },
  ])
  assert.deepEqual(normalizeSteps({ steps: [{ method: 'open_page', params: { page: 'admin' } }] }), [])
  assert.equal(normalizeSteps({ steps: Array(9).fill({ method: 'open_page', params: { page: 'bus' } }) }).length, 4)
})

test('sse：事件被切在任何位置都拆得出來，註解行略過', () => {
  const src = 'event: accepted\ndata: {"ok":true}\n\n: ping\n\nevent: reply\ndata: {"a":\ndata: 1}\n\n'
  for (let cut = 1; cut < src.length; cut += 1) {
    const push = createSseParser()
    const got = [...push(src.slice(0, cut)), ...push(src.slice(cut))]
    assert.deepEqual(got.map((x) => x.event), ['accepted', 'reply'])
    assert.equal(got[1].data, '{"a":\n1}')
  }
})

test('sse：reply 轉成 200、error 轉成 502、斷線當失敗、不是串流的原樣交回', async () => {
  const sse = (body) => async () => new Response(body, { headers: { 'Content-Type': 'text/event-stream; charset=utf-8' } })
  const ok = await sseFetch({ fetchFn: sse('event: accepted\ndata: {}\n\nevent: reply\ndata: {"success":true}\n\n') })('/x')
  assert.equal(ok.status, 200)
  const bad = await sseFetch({ fetchFn: sse('event: error\ndata: {"errorCode":50220}\n\n') })('/x')
  assert.equal(bad.status, 502)
  assert.equal((await bad.json()).errorCode, 50220)
  const cut = await sseFetch({ fetchFn: sse('event: accepted\ndata: {}\n\n') })('/x')
  assert.equal(cut.status, 502)
  const limited = await sseFetch({ fetchFn: async () => new Response('{"ok":false,"errorCode":42901}', { status: 429, headers: { 'Content-Type': 'application/json' } }) })('/x')
  assert.equal(limited.status, 429)
})

test('軌道：直接查詢組出網址，日期換成星期', async () => {
  const p = await planStep(step('rail_search', { from: '台北', to: '台中', date: '2026-12-24', time: '09:00', submit: true }), env())
  assert.equal(planHref(p.effects), '/search?a=TRA-1000&b=TRA-3300&w=4&time=09%3A00')
})

test('軌道：沒說時刻用現在；只說別的日子用 08:00；抵達、不搭高鐵、排序', async () => {
  assert.equal(route(await planStep(step('rail_search', { from: '台北', to: '台中' }), env())).query.time, '10:05')
  assert.equal(route(await planStep(step('rail_search', { from: '台北', to: '台中', date: '2026-12-25' }), env())).query.time, '08:00')
  const p = await planStep(step('rail_search', { from: '台北', to: '左營', to_system: '高鐵', time: '18:00', by: 'arr', no_express: true, prefer: 'cheapest' }), env())
  assert.deepEqual(route(p).query, { a: 'TRA-1000', b: 'THSR-1070', w: '3', time: '18:00', by: 'arr', noe: '1' })
  assert.equal(p.effects.find((e) => e.type === 'railSort').value, 'Cheapest')
})

test('軌道：首班車、末班車落在用戶說的那一個營運日', async () => {
  const last = route(await planStep(step('rail_search', { from: '台北', to: '台中', time: 'last' }), env())).query
  assert.deepEqual([last.w, last.time, last.by], ['4', '03:55', 'arr'])
  const first = route(await planStep(step('rail_search', { from: '台北', to: '台中', date: '2026-12-26', time: 'first' }), env())).query
  assert.deepEqual([first.w, first.time, first.by], ['6', '04:00', undefined])
  // 凌晨一點問今天的末班車：還在前一天的營運日
  const late = route(await planStep(step('rail_search', { from: '台北', to: '台中', time: 'last' }), env({ now: new Date(2026, 11, 24, 1, 0) }))).query
  assert.equal(late.w, '4')
})

test('軌道：研究模式的時段上限、跨午夜', () => {
  const v = railValues({ mode: 'research', time: '08:00', end: '14:00' }, 'A', 'B', env())
  assert.deepEqual([v.start, v.end], ['08:00', '11:00'])
  const n = railValues({ mode: 'research', time: '23:00', end: '01:00' }, 'A', 'B', env())
  assert.deepEqual([n.start, n.end], ['23:00', '01:00'])
})

test('軌道：缺一端只填表單，不拿預設站去查；填好等用戶按也一樣', async () => {
  for (const params of [{ to: '台中', submit: true }, { from: '台北', to: '台中', submit: false }]) {
    const p = await planStep(step('rail_search', params), env())
    assert.deepEqual(route(p).query, {})
    assert.equal(p.effects[0].type, 'railForm')
    assert.equal(p.effects[0].values.to, 'TRA-3300')
    assert.ok(p.effects.some((e) => e.type === 'highlight'))
  }
})

test('軌道：接著改條件時沿用畫面上的條件；回程對調', async () => {
  const e = env({ searched: true, form: { ...FORM, week: 5, time: '09:00', extra: 2, by: 'arr' } })
  assert.deepEqual(route(await planStep(step('rail_search', { time: '15:00', submit: true }), e)).query, { a: 'TRA-1000', b: 'TRA-7000', w: '5', time: '15:00', by: 'arr', noh: '1' })
  assert.deepEqual(route(await planStep(step('rail_search', { from: '花蓮', to: '台北', submit: true }), e)).query, { a: 'TRA-7000', b: 'TRA-1000', w: '5', time: '09:00', by: 'arr', noh: '1' })
})

test('軌道：LLM 漏寫系統時，看原句站名前面寫的系統', async () => {
  const list = [...STATIONS, st('TRTC-BL18', '市政府', 'Taipei City Hall'), st('TMRT-G9', '市政府', 'Taichung City Hall')]
  const go = async (text) => route(await planStep(step('rail_search', { from: '市政府站', to: '台中' }), env({ text, stations: async () => list }))).query.a
  assert.equal(await go('台中捷運市政府站到台中'), 'TMRT-G9')
  assert.equal(await go('捷運市政府站到台中'), 'TRTC-BL18')
  assert.equal(await go('市政府站到台中'), 'TRTC-BL18')
})

test('軌道：找不到站、同一站、定位失敗都回原因，不亂查', async () => {
  assert.deepEqual((await planStep(step('rail_search', { from: '台北', to: '火星', submit: true }), env())).error, { key: 'stationNotFound', name: '火星' })
  const same = await planStep(step('rail_search', { from: '台北', to: '台北', submit: true }), env())
  assert.equal(same.error.key, 'sameStation')
  assert.deepEqual(route(same).query, {})
  const s = step('rail_search', { from: '@here', to: '台中', submit: true })
  assert.deepEqual((await planStep(s, env())).ask, { key: 'locate', step: s })
  assert.equal((await planStep(step('rail_sort', { by: 'cheapest' }), env())).error.key, 'noResult')
})

test('公車：路線唯一直接開、同名多縣市給選項、沒開放時說明', async () => {
  const r = (uid, scope) => ({ RouteUID: uid, Scope: scope, RouteName: { Zh_tw: '284' }, Match: 'exact' })
  const two = env({ busRoutes: async () => [r('TPE11221', 'TPE'), r('TXG284', 'TXG')] })
  const many = await planStep(step('bus_route', { name: '284' }), two)
  assert.equal(planHref(many.effects), '/bus?q=284')
  assert.equal(many.choices.length, 2)
  assert.equal(planHref((await planStep(step('bus_route', { name: '284', city: '台北', view: 'timetable' }), two)).effects), '/bus/route/TPE11221?tt=1')
  const onPage = { ...two, routeUid: 'TXG284' }
  assert.equal(planHref((await planStep(step('bus_route', { name: '284', view: 'timetable' }), onPage)).effects), '/bus/route/TXG284?tt=1')
  assert.equal((await planStep(step('bus_route', { name: '999' }), env())).error.key, 'busRouteNotFound')
  assert.equal((await planStep(step('bus_route', { name: '284' }), env({ hasBus: false }))).error.key, 'busClosed')
})

test('公車起訖：同名地點挑兩端最近的；一端找不到仍帶入另一端', async () => {
  const stops = { 公館: [group('1', '公館', 24.5, 120.8, 'MIA'), group('2', '公館', 25.014, 121.534)], 台大醫院: [group('3', '台大醫院', 25.042, 121.518)] }
  const e = env({ busStops: async (q) => stops[q] || [] })
  const p = await planStep(step('bus_od', { from: '公館', to: '台大醫院' }), e)
  assert.match(route(p).query.from, /^g:25\.014/)
  assert.match(route(p).query.to, /^g:25\.042/)
  assert.equal(p.effects.filter((x) => x.type === 'busLabel').length, 2)
  const half = await planStep(step('bus_od', { from: '公館', to: '火星' }), e)
  assert.equal(half.error.key, 'busStopNotFound')
  assert.ok(route(half).query.from)
  assert.equal(route(half).query.to, undefined)
})

test('畫面狀態：沒查過不送預設站，查過才送條件與結果', () => {
  const base = { page: 'search', lang: 'ja', browserLang: 'en-US', form: FORM, journeys: [], stationZh: (u) => u, bus: {}, now: NOW }
  assert.deepEqual(buildState({ ...base, searched: false, chosen: false }), { page: '軌道查詢', lang: 'ja', browser_lang: 'en-US' })
  const s = buildState({ ...base, searched: true })
  assert.equal(s.rail_date, '2026-12-23')
  assert.equal(s.rail_from, 'TRA-1000')
  assert.equal(dateOf(2, NOW), '2026-12-29')
  const j = { DepartureTime: '09:00', ArrivalTime: '10:00', TravelMinutes: 60, TransferCount: 0, Fare: { Total: 100 }, Tags: ['Cheapest'], Legs: [{ Type: 'ride', From: { StationName: { Zh_tw: '臺北' } }, To: { StationName: { Zh_tw: '臺中' } }, System: 'TRA', TrainNo: '111' }] }
  assert.equal(resultRows([j])[0], '1. 09:00→10:00，60 分，轉乘 0 次，$100（最便宜），台北─台鐵 111 次→台中')
})

// ---------------------------------------------------------------- 位置與方案卡片

test('座標：從句子裡讀出來，先寫經度也可以，超出範圍不算', () => {
  assert.deepEqual(positionInText('我現在的座標位置是 25.0136, 121.4628'), { lat: 25.0136, lon: 121.4628 })
  assert.deepEqual(positionInText('121.4628，25.0136'), { lat: 25.0136, lon: 121.4628 })
  assert.deepEqual(positionInText('-33.8688, 151.2093'), { lat: -33.8688, lon: 151.2093 })
  assert.equal(positionInText('票價 25, 121 元'), null)
  assert.equal(positionInText('500.1, 200.2'), null)
})

test('steps：方案、要位置、選項的參數檢查', () => {
  const one = (method, params) => normalizeSteps({ steps: [{ method, params }] })
  assert.deepEqual(one('plans', { from: '@here', to: '台北', lat: 25, time: '9:00' }), [step('plans', { from: '@here', to: '台北', time: '09:00' })])
  assert.deepEqual(one('plans', { from: '@here' }), [])
  assert.deepEqual(one('ask_location', {}), [step('ask_location', {})])
  assert.deepEqual(one('ask_options', { options: ['查軌道', '查公車', '查公車', ''] }), [step('ask_options', { options: ['查軌道', '查公車'] })])
  assert.deepEqual(one('ask_options', { options: ['只有一個'] }), [])
})

const DEST = st('TRA-1000', '臺北', 'Taipei', 25.0478, 121.517)
const NEARBY = [DEST, st('TRTC-BL07', '板橋', 'Banqiao', 25.0136, 121.4628), st('TRA-1020', '板橋', 'Banqiao', 25.0143, 121.4638), st('TRTC-BL06', '府中', 'Fuzhong', 25.0085, 121.4593), st('TRA-1030', '浮洲', 'Fuzhou', 25.0042, 121.4447)]
const HERE_POS = { lat: 25.0136, lon: 121.4628 }
/** 班次：way 是 [上車站, 路線, 下車站, 走幾分鐘才到上車站] 的清單 */
const trip = (dep, arr, fare, way = [['TRA-1020', 'TRA-WL', 'TRA-1000']], source = ['timetable', 'timetable']) => ({
  DepartureTime: dep, ArrivalTime: arr, DepartureMinute: toM(dep), ArrivalMinute: toM(arr), TransferCount: way.length - 1, Fare: { Total: fare }, Tags: [],
  Legs: way.flatMap(([a, line, b, walk]) => [
    ...(walk ? [{ Type: 'walk', Minutes: walk }] : []),
    { Type: 'ride', LineUID: line, System: line.split('-')[0], From: { StationUID: a }, To: { StationUID: b }, DepartureTime: dep, ArrivalTime: arr, DepartureMinute: toM(dep), ArrivalMinute: toM(arr), DepartureSource: source[0], ArrivalSource: source[1] },
  ]),
})
const FUZHONG = [['TRTC-BL06', 'TRTC-BL', 'TRTC-BL12']]
const toM = (x) => Number(x.slice(0, 2)) * 60 + Number(x.slice(3))
const busStop = (distance, lat = 25.0134, lon = 121.4628) => ({ Scope: 'NWT', StationID: '1', StationName: { Zh_tw: '板橋公車站' }, Position: { Lat: lat, Lon: lon }, Distance: distance })
const busTrip = (min, transfers, limited = false) => ({ EstMinutes: min, Transfers: transfers, Limited: limited, Fare: { Total: 15 }, Legs: [] })
const near = (o) => env({ stations: async () => NEARBY, position: HERE_POS, ...o })
const plans = (params, e) => planStep(step('plans', params), e)

test('方案：沒有位置先要位置，有位置就不再要', async () => {
  const p = { to: '台北', time: '18:00' }
  assert.deepEqual((await planStep(step('ask_location', p), env())).ask, { key: 'locate', step: step('plans', p) })
  assert.equal((await plans({ from: '@here', to: '台北' }, env())).ask.key, 'locate')
  const r = await planStep(step('ask_location', p), near({ journeys: async () => [trip('18:10', '18:20', 22)] }))
  assert.equal(r.ask, undefined)
  assert.equal(r.cards.length > 0, true)
})

test('方案：同一個地方的車站只算一個；都不是台鐵高鐵時才多加一個', () => {
  const ids = (list) => railOrigins(list, HERE_POS, DEST, 10000).map((x) => x.station.StationUID)
  assert.deepEqual(ids(NEARBY), ['TRA-1020', 'TRTC-BL06'])
  assert.deepEqual(ids(NEARBY.filter((s) => s.StationUID !== 'TRA-1020')), ['TRTC-BL07', 'TRTC-BL06', 'TRA-1030'])
  assert.deepEqual(railOrigins(NEARBY, { lat: 35.68, lon: 139.76 }, DEST, 10000), [])
})

test('方案：鐵路在前、公車在後；出發時刻加上走到車站的時間；卡片帶查詢頁網址', async () => {
  const asked = []
  const r = await plans({ from: '@here', to: '台北', time: '09:00' }, near({
    journeys: async (v) => {
      asked.push([v.from, v.time])
      return v.from === 'TRA-1020'
        ? [trip('09:04', '09:14', 40, [['THSR-1010', 'THSR-HSRL', 'THSR-1000']]), trip('09:06', '09:18', 34), trip('09:10', '09:22', 22)]
        : [trip('09:20', '09:50', 40, [['TRTC-BL06', 'TRTC-BL', 'TRTC-BL12'], ['TRTC-BL12', 'TRTC-R', 'TRA-1000']])]
    },
    busNearest: async () => [busStop(26)],
    busPlan: async () => [busTrip(30, 1), busTrip(44, 0), busTrip(20, 0, true)],
  }))
  assert.deepEqual(asked, [['TRA-1020', '09:03'], ['TRTC-BL06', '09:12']])
  // 同一種搭法只留最快的一班；府中那班比較晚到、比較貴、還要轉乘：不列
  assert.deepEqual(r.cards.map((c) => [c.kind, c.journey.EstMinutes || c.journey.DepartureTime]), [['rail', '09:04'], ['rail', '09:06'], ['bus', 44], ['bus', 30]])
  // 公車 15 元比較便宜：鐵路不標「最便宜」
  assert.deepEqual(r.cards.slice(0, 2).map((c) => c.tags), [['Fastest'], []])
  assert.deepEqual(r.cards[0].open, { path: '/search', query: { a: 'TRA-1020', b: 'TRA-1000', w: '3', time: '09:03' } })
  assert.deepEqual(r.cards[2].open, { path: '/bus', query: { m: 'od', from: 'g:25.01360,121.46280,500', to: 'g:25.04780,121.51700,500' } })
  assert.equal(r.near.station.StationUID, 'TRA-1020')
})

test('方案：公車沒有直達或轉乘的就不列；公車沒開放就不查', async () => {
  const rail = { journeys: async () => [trip('09:04', '09:14', 22)] }
  assert.deepEqual((await plans({ to: '台北' }, near({ ...rail, busNearest: async () => [busStop(26)] }))).cards.map((c) => c.kind), ['rail'])
  const both = near({ ...rail, busNearest: async () => [busStop(26)], busPlan: async () => [busTrip(44, 0)] })
  assert.deepEqual((await plans({ to: '台北', only: 'bus' }, both)).cards.map((c) => c.kind), ['bus'])
  assert.deepEqual((await plans({ to: '台北', only: 'rail' }, both)).cards.map((c) => c.kind), ['rail'])
  const closed = near({ ...rail, hasBus: false, busNearest: async () => assert.fail('不該查公車') })
  assert.equal((await plans({ to: '台北' }, closed)).cards.length, 1)
})

test('方案：國外＝離站太遠；離島有站牌但到不了＝沒有方案；已經在目的地附近', async () => {
  const far = await plans({ to: '台北' }, near({ position: { lat: 35.6812, lon: 139.7671 }, journeys: async () => assert.fail('不該查') }))
  assert.deepEqual(far.error, { key: 'tooFar', name: '台北', km: 10 })
  const island = await plans({ to: '台北' }, near({ position: { lat: 23.5655, lon: 119.5661 }, busNearest: async () => [busStop(79, 23.5648, 119.566)] }))
  assert.equal(island.error.key, 'noPlan')
  assert.equal((await plans({ to: '台北' }, near({ position: { lat: 25.048, lon: 121.517 } }))).error.key, 'nearDest')
})

test('方案：站牌較遠時從那個站牌查；鐵路查詢失敗但公車有就照列，全失敗才算失敗', async () => {
  let params = null
  const down = async () => Promise.reject(new Error('down'))
  const bus = { busNearest: async () => [busStop(3200, 25.03, 121.44)], busPlan: async (p) => ((params = p), [busTrip(50, 0)]) }
  const r = await plans({ to: '台北' }, near({ journeys: down, ...bus }))
  assert.equal(r.cards.length, 1)
  assert.deepEqual([params.from_lat, params.from_lon, params.from_r], ['25.03000', '121.44000', '300'])
  await assert.rejects(plans({ to: '台北' }, near({ journeys: down, busNearest: down })), /down/)
})

test('方案：最早到的先列；標籤跨車站比，大家都一樣的不標', async () => {
  const r = await plans({ to: '台北' }, near({ journeys: async (v) => (v.from === 'TRA-1020' ? [trip('10:20', '10:50', 22)] : [trip('10:10', '10:40', 40, FUZHONG)]) }))
  assert.deepEqual(r.cards.map((c) => [c.station.StationUID, c.tags]), [['TRTC-BL06', ['Fastest']], ['TRA-1020', ['Cheapest']]])
})

test('方案：先走到旁邊的車站才上車時，卡片寫真的上車的那一站，時間也算到那一站', async () => {
  const thsr = st('THSR-1010', '板橋', 'Banqiao', 25.0139, 121.4644)
  const r = await plans({ to: '台北', time: '09:00' }, near({ stations: async () => [...NEARBY, thsr], journeys: async (v) => (v.from === 'TRA-1020' ? [trip('09:20', '09:28', 40, [['THSR-1010', 'THSR-HSRL', 'THSR-1000', 5]])] : []) }))
  assert.equal(r.cards.length, 1)
  assert.equal(r.cards[0].station.StationUID, 'THSR-1010')
  assert.equal(r.cards[0].access, 'walk')
  assert.deepEqual(r.cards[0].open.query, { a: 'THSR-1010', b: 'TRA-1000', w: '3', time: '09:08' })
})

// 地標：站牌資料的座標用來核對 LLM 挑的車站
const FAR = [st('TRA-7160', '羅東', 'Luodong', 24.678, 121.774), st('TRA-4470', '六塊厝', 'Liukuaicuo', 22.664, 120.4659), st('TRA-5000', '屏東', 'Pingtung', 22.6693, 120.4862)]
const landmark = (name, lat, lon, o = {}) => near({ stations: async () => [...NEARBY, ...FAR], busStops: async (q) => (q === name ? [{ ...group('9', name, lat, lon, 'KHH') }] : []), journeys: async () => [trip('09:20', '13:28', 800)], ...o })

test('地標：LLM 挑的車站離太遠就換成最接近的，並說明距離', async () => {
  const r = await plans({ to: '羅東', place: '佛光山' }, landmark('佛光山', 22.7573, 120.4455))
  assert.equal(r.cards[0].open.query.b, 'TRA-4470')
  const { goal } = r.cards[0]
  assert.deepEqual([goal.place, goal.bus, Math.round(goal.meters / 1000)], ['佛光山', null, 11])
  // 差不多近的就尊重 LLM 挑的（實際上比較好轉車）
  const keep = await plans({ to: '屏東', place: '佛光山' }, landmark('佛光山', 22.7573, 120.4455))
  assert.equal(keep.cards[0].open.query.b, 'TRA-5000')
})

test('地標：站名找不到或沒寫時，用地標的座標找最接近的車站；夜市、老街這類字尾可以省略', async () => {
  for (const to of [undefined, '不存在的站']) {
    const r = await plans({ to, place: '佛光山老街' }, landmark('佛光山', 22.7573, 120.4455))
    assert.equal(r.cards[0].goal.station.StationUID, 'TRA-4470')
  }
})

test('地標：查不到位置時標明車站是推測的；連車站都沒有就說找不到', async () => {
  const none = near({ journeys: async () => [trip('09:20', '09:28', 40)] })
  assert.equal((await plans({ to: '台北', place: '神秘洞穴' }, none)).note.key, 'guess')
  assert.deepEqual((await plans({ place: '神秘洞穴' }, none)).error, { key: 'placeNotFound', name: '神秘洞穴' })
  // 地標就在站名裡：不必說明
  assert.equal((await plans({ to: '台北', place: '台北車站' }, none)).note, null)
})

test('地標：直接查軌道時也核對，換掉了要說', async () => {
  const p = await planStep(step('rail_search', { from: '台北', to: '羅東', place: '佛光山', submit: true }), landmark('佛光山', 22.7573, 120.4455))
  assert.equal(route(p).query.b, 'TRA-4470')
  assert.deepEqual([p.note.key, p.moved], ['goal', true])
})

test('地標：名字相近的站牌散在各處時，挑站牌最多的那一帶，不是名字最短的', async () => {
  const stations = [st('TMRT-G7', '文華高中', 'Wenhua', 24.172, 120.6595), st('TMRT-G3', '舊社', 'Jiushe', 24.182, 120.708), ...NEARBY]
  const stops = [
    { ...group('1', '逢甲橋', 24.17848, 120.73715, 'TXG'), StopUIDs: ['a', 'b'] },
    { ...group('2', '逢甲大學(福星路)', 24.17934, 120.64513, 'TXG'), StopUIDs: ['c', 'd', 'e'] },
    { ...group('3', '逢甲大學(逢甲路)', 24.17878, 120.64414, 'TXG'), StopUIDs: ['f'] },
  ]
  const r = await plans({ to: '文華高中', place: '逢甲夜市' }, near({ stations: async () => stations, busStops: async (q) => (q === '逢甲' ? stops : []), journeys: async () => [trip('09:20', '11:28', 700)] }))
  assert.equal(r.cards[0].goal.station.StationUID, 'TMRT-G7')
})

// 最近的車站沒有公車、高鐵站有直達公車（佛光山）
const ZUOYING = st('THSR-1070', '左營', 'Zuoying', 22.6874, 120.3074)
const TEMPLE = { stations: async () => [...NEARBY, ...FAR, ZUOYING], busPlan: async (p) => (p.from_lat === '22.68740' ? [busTrip(110, 0)] : []) }

test('地標：比的是到目的地的時間，沒有公車可接的最近車站不用', async () => {
  const r = await plans({ to: '羅東', place: '佛光山', time: '09:00' }, landmark('佛光山', 22.7573, 120.4455, { ...TEMPLE, journeys: async (v) => (v.to === 'THSR-1070' ? [trip('09:20', '10:55', 1460)] : assert.fail('不該查別的站')) }))
  assert.equal(r.cards[0].open.query.b, 'THSR-1070')
  assert.deepEqual([r.cards[0].goal.bus.minutes, r.note], [110, null])
  const p = await planStep(step('rail_search', { from: '台北', place: '佛光山', submit: true }), landmark('佛光山', 22.7573, 120.4455, TEMPLE))
  assert.deepEqual([route(p).query.b, p.note.goal.bus.minutes], ['THSR-1070', 110])
})

test('地標：兩個車站都接得到公車時，早到目的地的先列', async () => {
  const o = { ...TEMPLE, busPlan: async (p) => [busTrip(p.from_lat === '22.68740' ? 110 : 60, 0)] }
  const run = (thsr, tra) => plans({ to: '屏東', place: '佛光山', time: '09:00' }, landmark('佛光山', 22.7573, 120.4455, { ...o, journeys: async (v) => (v.to === 'THSR-1070' ? [trip('09:20', thsr, 1460)] : [trip('09:06', tra, 800)]) }))
  assert.equal((await run('10:55', '13:28')).cards[0].goal.station.StationUID, 'THSR-1070')
  // 高鐵早到站，但轉公車之後比較晚到
  assert.notEqual((await run('10:55', '11:00')).cards[0].goal.station.StationUID, 'THSR-1070')
})

test('方案：沒說要以抵達為準就用出發查，不沿用表單；有說時扣掉下車後還要的時間', async () => {
  const asked = []
  const o = { ...TEMPLE, form: { ...env().form, by: 'arr' }, searched: true, journeys: async (v) => (asked.push([v.by, v.time]), [trip('09:20', '10:55', 1460)]) }
  await plans({ place: '佛光山', time: '09:00' }, landmark('佛光山', 22.7573, 120.4455, o))
  assert.deepEqual([...new Set(asked.map((x) => x[0]))], ['dep'])
  asked.length = 0
  await plans({ place: '佛光山', time: '15:00', by: 'arr' }, landmark('佛光山', 22.7573, 120.4455, o))
  assert.deepEqual(asked[0], ['arr', '13:00'])
})

test('方案：用戶明說的偏好優先，沒說才用最早到', async () => {
  const list = [trip('09:04', '09:14', 40), trip('09:06', '09:50', 15)]
  const o = near({ journeys: async (v) => (v.from === 'TRA-1020' ? list : []) })
  const first = async (p) => (await plans({ to: '台北', time: '09:00', ...p }, o)).cards[0]
  assert.equal((await first({})).journey.Fare.Total, 40)
  // 同一條線的不同班次票價不同：說要便宜時建議班次要換成便宜的那一班
  assert.equal((await first({ prefer: 'cheapest' })).journey.Fare.Total, 15)
  const bus = near({ journeys: async () => list, busNearest: async () => [busStop(26)], busPlan: async () => [busTrip(44, 0)] })
  assert.equal((await plans({ to: '台北', no_express: true }, bus)).cards.some((c) => c.kind === 'bus'), false)
  assert.deepEqual((await first({ no_hsr: true, no_express: true })).open.query, { a: 'TRA-1020', b: 'TRA-1000', w: '3', time: '09:03', noe: '1', noh: '1' })
})

test('地標：不搭高鐵就不坐到高鐵站；指名高鐵就只坐到高鐵站、只列高鐵', async () => {
  const hsr = [['THSR-1010', 'THSR-HSRL', 'THSR-1070']]
  const o = { ...TEMPLE, busPlan: async () => [busTrip(60, 0)], journeys: async (v) => [trip('09:20', '13:28', 800), ...(v.to === 'THSR-1070' ? [trip('09:20', '10:55', 1460, hsr)] : [])] }
  const run = (p) => plans({ to: '屏東', place: '佛光山', time: '09:00', ...p }, landmark('佛光山', 22.7573, 120.4455, o))
  assert.equal((await run({ no_hsr: true })).cards.some((c) => c.goal?.station.System === 'THSR'), false)
  const r = await run({ only: 'hsr' })
  assert.deepEqual(r.cards.map((c) => [c.kind, c.goal.station.StationUID, c.journey.Fare.Total]), [['rail', 'THSR-1070', 1460]])
})

test('排隊：放得下的合併成一次，放不下的留到下一次，不會截斷', () => {
  const x = (text, o = {}) => ({ text, auto: false, then: null, ...o })
  const list = [x('我要去台中'), x('改成下午三點'), x('長'.repeat(290))]
  assert.equal(takeBatch(list, 300).text, '我要去台中\n改成下午三點')
  assert.equal(takeBatch(list, 300).text.length, 290)
  assert.equal(takeBatch(list, 300), null)
  const then = { method: 'plans' }
  assert.deepEqual(takeBatch([x('座標', { auto: true, then }), x('搭高鐵')], 300), { text: '座標\n搭高鐵', auto: false, then })
  assert.equal(takeBatch([x('座標', { auto: true, then })], 300).auto, true)
})

test('停止：沒送出的放回輸入框，接在正在打的字前面，不含代送的座標', () => {
  assert.equal(backToDraft([{ text: '第一句' }, { text: '座標', auto: true }, { text: '第二句' }], '打到一半'), '第一句\n第二句\n打到一半')
  assert.equal(backToDraft([], '打到一半'), '打到一半')
})

test('停止：中斷連線，之後還能再送', async () => {
  const old = globalThis.fetch
  let aborted = 0
  globalThis.fetch = async (url, { signal, body }) => {
    if (JSON.parse(body).message !== '等很久') return new Response('event: reply\ndata: {"success":true,"reply_chat":"好","data":{"steps":[]}}\n\n', { headers: { 'Content-Type': 'text/event-stream' } })
    return new Response(new ReadableStream({ start: (c) => signal.addEventListener('abort', () => (aborted++, c.error(signal.reason))) }), { headers: { 'Content-Type': 'text/event-stream' } })
  }
  try {
    const c = createAiClient({ Chat: 'app_ai/chat', TimeoutSeconds: 5 })
    const wait = assert.rejects(c.send('等很久', {}, []))
    await new Promise((r) => setTimeout(r, 20))
    c.stop()
    // 停止後馬上送下一句，內容不能混到
    assert.equal((await c.send('下一句', {}, [])).reply, '好')
    await wait
    assert.equal(aborted, 1)
  } finally {
    globalThis.fetch = old
  }
})
