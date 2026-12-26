/**
 * AI 助理的純函式：指令檢查（steps）、SSE 拆解（sse）、直接連聊天機器人服務（direct、context、client）、操作計畫（plan）、給 LLM 的畫面狀態（state）。不連網路。
 * LLM 真的來回的題目在 ask_llm.mjs（要後端與金鑰，不放進 npm test）
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { METHODS, normalizeSteps, savedStep } from '@/ai/steps'
import { createSseParser, sseFetch } from '@/ai/sse'
import { backToDraft, takeBatch } from '@/ai/queue'
import { waitTurn } from '@/ai/wait'
import { createAiClient } from '@/ai/client'
import { contextText, HANS, HANT, langOf, replyOf, STATE_KEYS } from '@/ai/context'
import { fetchToken } from '@/ai/direct'
import { api } from '@/api/txapi'
import { config } from '@/config'
import { doubtOf, planHref, planStep, railValues } from '@/ai/plan'
import { positionInText } from '@/ai/resolve'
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
  position: null, nearestMax: 10000, tripPlan: async () => assert.fail('不該查方案'), ...o,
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

test('軌道：說只要填表單、或只說了起點時，填好等用戶按', async () => {
  for (const params of [{ to: '台中', submit: false }, { from: '台北', to: '台中', submit: false }]) {
    const p = await planStep(step('rail_search', params), env())
    assert.deepEqual(route(p).query, {})
    assert.equal(p.effects[0].type, 'railForm')
    assert.equal(p.effects[0].values.to, 'TRA-3300')
    assert.ok(p.effects.some((e) => e.type === 'highlight'))
  }
  assert.equal((await planStep(step('rail_search', { from: '台中', submit: true }), env())).effects[0].values.from, 'TRA-3300')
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
  assert.deepEqual((await planStep(step('station', { name: '火星' }), env())).error, { key: 'stationNotFound', name: '火星' })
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
  assert.deepEqual(buildState({ ...base, searched: false, chosen: false }), { page: '軌道運輸', lang: 'ja', browser_lang: 'en-US' })
  // 只有到站是用戶說的：起站是預設站，不能送，LLM 會當成要從那裡出發
  const half = buildState({ ...base, searched: false, chosen: { from: false, to: true } })
  assert.deepEqual(['rail_from' in half && half.rail_from !== undefined, !!half.rail_to], [false, true])
  const s = buildState({ ...base, searched: true })
  assert.equal(s.rail_date, '2026-12-23')
  assert.equal(s.rail_from, 'TRA-1000')
  assert.equal(dateOf(2, NOW), '2026-12-29')
  const j = { DepartureTime: '09:00', ArrivalTime: '10:00', TravelMinutes: 60, TransferCount: 0, Fare: { Total: 100 }, Tags: ['Cheapest'], Legs: [{ Type: 'ride', From: { StationName: { Zh_tw: '臺北' } }, To: { StationName: { Zh_tw: '臺中' } }, System: 'TRA', TrainNo: '111' }] }
  assert.equal(resultRows([j])[0], '1. 09:00→10:00，60 分，轉乘 0 次，$100（最便宜），台北─台鐵 111 次→台中')
  // 首頁的旅程：結果也送，公車段寫路線；起訖不是車站時用它的名稱
  const ride = { ...j, Legs: [{ Type: 'ride', Mode: 'bus', From: { StationName: { Zh_tw: '瑞芳' } }, To: { StationName: { Zh_tw: '九份老街' } }, System: 'CITY', LineName: { Zh_tw: '788' } }] }
  const home = buildState({ ...base, page: 'home', stationZh: () => '', form: { ...FORM, from: '', to: '', fromText: '瑞芳', toText: '九份' }, searched: true, journeys: [ride] })
  assert.deepEqual([home.rail_from, home.rail_to], ['瑞芳', '九份'])
  assert.match(home.results[0], /瑞芳─公車 788→九份老街$/)
  // 座標沒有名稱：用固定的說法，LLM 才知道已經有起點
  assert.equal(buildState({ ...base, page: 'home', stationZh: () => '', form: { ...FORM, from: 'GEO-2501360-12146280', fromText: '', to: '', toText: '九份' }, searched: true }).rail_from, '選定的位置')
})

// ---------------------------------------------------------------- 首頁的旅程

const HOME_FORM = { ...FORM, to: 'TRA-3300', week: 5, time: '09:00', fromText: '', toText: '', use: '', r: 300, max: '' }
const home = (form = {}, o = {}) => env({ home: true, searched: true, form: { ...HOME_FORM, ...form }, ...o })

test('首頁：接著改條件、換目的地、回程都留在首頁；全新的起訖才開軌道運輸', async () => {
  const go = async (params, form) => planHref((await planStep(step('rail_search', { submit: true, ...params }), home(form))).effects)
  assert.equal(await go({ time: '15:00' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=15%3A00')
  assert.equal(await go({ no_hsr: true }, { use: 'rail', r: 500, max: '1' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&noh=1&use=rail&rad=500&mt=1')
  assert.equal(await go({ to: '花蓮' }), '/?a=TRA-1000&b=TRA-7000&w=5&time=09%3A00')
  assert.equal(await go({ from: '台中', to: '台北' }), '/?a=TRA-3300&b=TRA-1000&w=5&time=09%3A00')
  assert.equal(await go({ mode: 'research', time: '08:00', end: '10:00' }), '/?a=TRA-1000&b=TRA-3300&w=5&m=research&startTime=08%3A00&endTime=10%3A00')
  assert.equal(await go({ from: '花蓮', to: '左營' }), '/search?a=TRA-7000&b=THSR-1070&w=3&time=10%3A05')
  const sort = await planStep(step('rail_search', { time: '15:00', prefer: 'cheapest', submit: true }), home())
  assert.deepEqual(sort.effects.map((e) => e.type), ['route', 'railSort'])
})

test('首頁：起訖是站牌、座標、打字的地點時，照畫面上的名稱認得出是哪一端', async () => {
  const stop = { to: 'BUS-TPE-9449', toText: '故宮路口' }
  const point = { from: 'GEO-2501360-12146280', fromText: '' }
  const go = async (params, form, o) => Object.fromEntries(new URLSearchParams(planHref((await planStep(step('rail_search', { submit: true, ...params }), home(form, o))).effects).slice(2)))
  const same = { w: '5', time: '09:00' }
  assert.deepEqual(await go({ time: '15:00' }, stop), { ...same, a: 'TRA-1000', b: 'BUS-TPE-9449', tb: '故宮路口', time: '15:00' })
  assert.deepEqual(await go({ from: '故宮路口', to: '台北' }, stop), { ...same, a: 'BUS-TPE-9449', b: 'TRA-1000', ta: '故宮路口' })
  assert.deepEqual(await go({ from: '台中', to: '選定的位置' }, point), { ...same, a: 'TRA-3300', b: 'GEO-2501360-12146280' })
  assert.deepEqual(await go({ from: '選定的位置', to: '花蓮' }, point), { ...same, a: 'GEO-2501360-12146280', b: 'TRA-7000' })
  assert.deepEqual(await go({ from: '故宮路口', to: '花蓮' }, stop), { ...same, a: 'BUS-TPE-9449', b: 'TRA-7000', ta: '故宮路口' })
  assert.deepEqual(await go({ from: '九份', to: '台北' }, { to: '', toText: '九份' }), { ...same, b: 'TRA-1000', ta: '九份' })
  // 還沒查過、只在表單選好：兩端都說了就查；沒說起點而且用戶選過就用選的
  assert.deepEqual(await go({ from: '選定的位置', to: '花蓮', time: '15:00' }, point, { searched: false, fromChosen: true }), { ...same, time: '15:00', a: 'GEO-2501360-12146280', b: 'TRA-7000' })
  // 兩端都不是車站、都沒有代碼：不能當成同一站
  assert.deepEqual(await go({ time: '15:00' }, { from: '', fromText: '九份', to: '', toText: '佛光山' }), { ...same, time: '15:00', ta: '九份', tb: '佛光山' })
})

test('首頁：還沒查過時說改時間、只填表單，填在首頁的表單', async () => {
  for (const params of [{ time: '15:00', submit: true }, { to: '花蓮', submit: false }]) {
    const p = await planStep(step('rail_search', params), home({}, { searched: false }))
    assert.deepEqual([planHref(p.effects), p.effects.map((e) => e.type)], ['/', ['railForm', 'route', 'highlight']])
  }
})

test('首頁：改去地標、從地標出發時列方案，另一端和條件用畫面上的', async () => {
  const sent = async (method, p, form) => (await ask(method, p, { Cards: [railCard()] }, { home: true, searched: true, form: { ...HOME_FORM, ...form } }))[1][0]
  const terms = { date: '2026-12-25', time: '09:00', by: 'dep' }
  const point = { from: 'GEO-2501360-12146280' }
  assert.deepEqual(await sent('rail_search', { place: '九份' }, point), { from_lat: 25.0136, from_lon: 121.4628, to_place: '九份', ...terms })
  assert.deepEqual(await sent('rail_search', { place: '九份' }, { from: 'BUS-TPE-9449', fromText: '故宮路口', use: 'bus', max: '1' }), { from_place: '故宮路口', from_scope: 'TPE', to_place: '九份', ...terms, only: 'bus', max_transfers: 1 })
  assert.deepEqual(await sent('rail_search', { from: '九份' }, { to: 'STOP-TPE1234', toText: '故宮路口' }), { from_place: '九份', to_place: '故宮路口', to_scope: 'TPE', ...terms })
  assert.deepEqual(await sent('rail_search', { from: '九份', submit: true }, { ...point, to: 'GEO-2504780-12151700' }), { from_place: '九份', to_lat: 25.0478, to_lon: 121.517, ...terms })
  // LLM 照文件用 trip_plan：畫面上的「選定的位置」換回座標
  assert.deepEqual(await sent('trip_plan', { from: '選定的位置', to: '台中', place: '九份' }, point), { from_lat: 25.0136, from_lon: 121.4628, to: 'TRA-3300', to_place: '九份' })
})

test('回程、重說一次：高鐵站還是高鐵站，不會因為同名換成台鐵', async () => {
  const on = env({ searched: true, form: { ...FORM, from: 'THSR-1000', to: 'THSR-1040', week: 5, time: '09:00', extra: 1 } })
  const q = async (p, e = on) => route(await planStep(step('rail_search', { submit: true, ...p }), e)).query
  assert.deepEqual(await q({ from: '台中', to: '台北' }), { a: 'THSR-1040', b: 'THSR-1000', w: '5', time: '09:00', noe: '1' })
  assert.deepEqual(await q({ from: '台北', to: '台中', time: '15:00' }), { a: 'THSR-1000', b: 'THSR-1040', w: '5', time: '15:00', noe: '1' })
  // 說了別的系統、只有一端相同：不是原來那一組
  assert.equal((await q({ from: '台北', from_system: '台鐵', to: '台中' })).a, 'TRA-1000')
  const other = { from: '台北', to: '花蓮' }
  assert.deepEqual(await q(other), { a: 'TRA-1000', b: 'TRA-7000', w: '3', time: '10:05' })
  // 用戶只說了一端，另一端是 LLM 照畫面寫的：沿用畫面上的站、日期與時刻；兩端都說了才是新的查詢
  const kept = { a: 'THSR-1000', b: 'TRA-7000', w: '5', time: '09:00', noe: '1' }
  for (const text of ['改去花蓮好了', '花蓮に変更して', 'Change it to Hualien']) assert.deepEqual(await q(other, { ...on, text }), kept, text)
  assert.deepEqual(await q({ from: '花蓮', to: '台中' }, { ...on, text: '改從花蓮出發' }), { ...kept, a: 'TRA-7000', b: 'THSR-1040' })
  for (const text of ['台北到花蓮', '台北から花蓮まで', 'Taipei to Hualien', '从台北到花莲', '타이베이에서 화롄까지']) assert.equal((await q(other, { ...on, text })).time, '10:05', text)
})

test('排序：看的是畫面上那個查詢有沒有結果；回首頁開旅程', async () => {
  assert.equal((await planStep(step('rail_sort', { by: 'cheapest' }), home())).effects[0].type, 'railSort')
  assert.equal((await planStep(step('rail_sort', { by: 'cheapest' }), home({}, { searched: false }))).error.key, 'noResult')
  const open = async (page) => planHref((await planStep(normalizeSteps([step('open_page', { page })])[0], env())).effects)
  assert.deepEqual([await open('home'), await open('search'), await open('about')], ['/', '/search', '/about'])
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
  assert.deepEqual(one('trip_plan', { from: '@here', to: '台北', lat: 25, time: '9:00', max_transfers: '1' }), [step('trip_plan', { from: '@here', to: '台北', time: '09:00', max_transfers: 1 })])
  assert.deepEqual(one('trip_plan', { from: '@here', max_transfers: 9 }), [])
  assert.deepEqual(one('trip_plan', { from_place: '佛光山', to: '台北', max_transfers: 9 }), [step('trip_plan', { from_place: '佛光山', to: '台北' })])
  assert.deepEqual(one('plans', { from: '@here', to: '台北' }), [])
  assert.deepEqual(one('ask_location', {}), [step('ask_location', {})])
  assert.deepEqual(one('ask_options', { options: ['查軌道', '查公車', '查公車', ''] }), [step('ask_options', { options: ['查軌道', '查公車'] })])
  assert.deepEqual(one('ask_options', { options: ['只有一個'] }), [])
})

// 挑起站、下車站、排序在後端（server/agent/skills/ai-assistant/scripts/plan_test.php）；這裡只測指令 → 參數、回應 → 畫面
const HERE_POS = { lat: 25.0136, lon: 121.4628 }
const out = (s) => ({ StationUID: s.StationUID, System: s.System, StationName: s.StationName, Position: s.Position })
const access = (uid, o = {}) => ({ Station: out(STATIONS.find((s) => s.StationUID === uid)), Meters: 0, Minutes: 0, Place: '', Bus: null, ...o })
const railCard = (o = {}) => ({ Kind: 'rail', Station: access('TRA-1000').Station, Meters: 0, Access: '', Start: access('TRA-1000'), Goal: access('TRA-3300'), Query: { from: 'TRA-1000', to: 'TRA-3300', week: 3, by: 'dep', extra: 0, time: '09:00' }, Timed: true, Journey: { Legs: [] }, Tags: [], ...o })
const busCard = { Kind: 'bus', Stop: { StationName: { Zh_tw: '板橋公車站' } }, Meters: 26, Here: true, Query: { from_lat: 25.0136, from_lon: 121.4628, from_r: 500, to_lat: 25.0478, to_lon: 121.517, to_r: 500 }, Journey: { Legs: [] }, Tags: [] }
const answer = (o = {}) => ({ Origin: { Name: null }, Destination: { Name: { Zh_tw: '臺中' }, Guess: false }, Goals: [], Cards: [], Near: null, Reason: '', Missing: '', Incomplete: [], ...o })
/** 執行指令，回傳 [結果, 送出去的參數清單（去掉沒給的）] */
async function ask(method, params, data, o = {}) {
  const sent = []
  const r = await planStep(step(method, params), env({ position: HERE_POS, tripPlan: async (q) => (sent.push(JSON.parse(JSON.stringify(q))), answer(data)), ...o }))
  return [r, sent]
}
const ZUOYING_GOAL = access('THSR-1070', { Meters: 15000, Minutes: 120, Place: '佛光山', Bus: { Routes: [{ Zh_tw: '哈佛快線' }], Minutes: 110 } })

test('方案：沒有位置先要位置，有位置就不再要', async () => {
  const p = { to: '台中', time: '18:00' }
  assert.deepEqual((await planStep(step('ask_location', p), env())).ask, { key: 'locate', step: step('trip_plan', p) })
  assert.equal((await planStep(step('trip_plan', { from: '@here', to: '台中' }), env())).ask.key, 'locate')
  const [r, sent] = await ask('ask_location', p, { Cards: [railCard()] })
  assert.equal(r.ask, undefined)
  assert.deepEqual(sent, [{ from_lat: 25.0136, from_lon: 121.4628, to: 'TRA-3300', time: '18:00' }])
})

test('方案：條件一次帶齊，只查一次', async () => {
  const [, sent] = await ask('trip_plan', { from: '@here', to: '左營', to_system: '高鐵', place: '佛光山', city: '高雄', date: '2026-12-25', time: '10:00', by: 'arr', prefer: 'transfers', max_transfers: 1 }, { Cards: [railCard()] })
  assert.deepEqual(sent, [{ from_lat: 25.0136, from_lon: 121.4628, to: 'THSR-1070', to_place: '佛光山', to_scope: 'KHH', date: '2026-12-25', time: '10:00', by: 'arr', prefer: 'transfers', max_transfers: 1 }])
})

test('方案：起點可以是車站或地標；站名找不到時當成地點', async () => {
  const from = async (p) => (await ask('trip_plan', { to: '台北', ...p }, { Cards: [railCard()] }))[1][0]
  assert.deepEqual(await from({ from: '左營' }), { from: 'THSR-1070', to: 'TRA-1000' })
  assert.deepEqual(await from({ from: '左營', from_place: '佛光山', from_city: '高雄' }), { from: 'THSR-1070', from_place: '佛光山', from_scope: 'KHH', to: 'TRA-1000' })
  assert.deepEqual(await from({ from: '佛光山' }), { from_place: '佛光山', to: 'TRA-1000' })
  assert.deepEqual(await from({ from: '左營', to: '神秘洞穴' }), { from: 'THSR-1070', to_place: '神秘洞穴' })
})

test('方案：只搭區間車就不要公車；指名高鐵時不帶「不搭高鐵」；公車沒開放不查', async () => {
  const sent = async (p) => (await ask('trip_plan', { to: '台中', ...p }, { Cards: [railCard()] }))[1][0]
  const { from_lat: _a, from_lon: _b, to: _c, ...local } = await sent({ no_hsr: true, no_express: true })
  assert.deepEqual(local, { only: 'rail', no_hsr: 1, no_express: 1 })
  assert.equal((await sent({ only: 'hsr', no_hsr: true })).no_hsr, undefined)
  assert.equal((await planStep(step('trip_plan', { to: '台中', only: 'bus' }), env({ position: HERE_POS, hasBus: false }))).error.key, 'busClosed')
})

test('方案：卡片的網址、最近的站、推測的車站、資料不完整', async () => {
  const Near = { Kind: 'rail', Station: access('TRA-1000').Station, Meters: 90 }
  const [r, sent] = await ask('trip_plan', { to: '台中', no_hsr: true }, { Cards: [railCard(), busCard], Near, Incomplete: ['bus'], At: { Date: '2026-12-23', Time: '10:05', By: 'dep', Day: '2026-12-23' } })
  // 沒說的日期、時刻換成實際查的，網址分享出去、過幾分鐘再開都是同一個查詢
  const query = { from_lat: '25.0136', from_lon: '121.4628', to: 'TRA-3300', date: '2026-12-23', time: '10:05', by: 'dep', no_hsr: '1' }
  assert.deepEqual(r.cards.map((c) => c.open), [{ path: '/trip', query: { ...query, n: '1' } }, { path: '/trip', query: { ...query, n: '2' } }])
  assert.deepEqual([JSON.parse(JSON.stringify(r.trip.params)), r.trip.data.Cards.length], [sent[0], 2])
  assert.deepEqual([r.near, r.partial, r.note], [Near, true, null])
  const guess = { Destination: { Name: {}, Guess: true, Place: '神秘洞穴', Station: access('TRA-3300').Station } }
  assert.equal((await ask('trip_plan', { to: '台中', place: '神秘洞穴' }, { ...guess, Cards: [railCard()] }))[0].note.key, 'guess')
  // 只列公車時沒有用到車站，不必說明
  assert.equal((await ask('trip_plan', { to: '台中', place: '神秘洞穴' }, { ...guess, Cards: [busCard] }))[0].note, null)
  // 不是從用戶的位置出發：不說「離你最近的站」
  const [s] = await ask('trip_plan', { from: '台北', to: '台中' }, { Origin: { Name: { Zh_tw: '臺北' } }, Cards: [busCard], Near })
  assert.deepEqual([s.near, s.cards[0].mine], [null, false])
})

test('方案：不確定分兩級，公車照班次資料推估的只註明預估，其他的才用紅字', () => {
  const level = (why) => { const d = doubtOf({ Uncertain: why }); return d.unsure ? 'red' : d.estimate ? 'note' : '' }
  assert.deepEqual([[], undefined, ['busEstimate'], ['bus'], ['busEstimate', 'distance'], ['bus', 'busEstimate'], ['train']].map(level), ['', '', 'note', 'red', 'red', 'red', 'red'])
})

test('方案：沒有方案時說原因，名稱是找不到的那一端；查詢失敗往外丟', async () => {
  const error = async (p, data) => (await ask('trip_plan', p, data))[0].error
  assert.deepEqual(await error({ to: '台中' }, { Reason: 'tooFar' }), { key: 'tooFar', name: '台中', km: 10 })
  assert.equal((await error({ to: '台中', place: '佛光山' }, { Reason: 'noPlan' })).name, '佛光山')
  assert.equal((await error({ from_place: '洞穴', to: '台中' }, { Reason: 'placeNotFound', Missing: 'from' })).name, '洞穴')
  await assert.rejects(ask('trip_plan', { to: '台中' }, {}, { tripPlan: async () => Promise.reject(new Error('down')) }), /down/)
})

test('地標：查軌道時說的是地標就列方案；只說改去哪裡時沿用表單的起站與時刻', async () => {
  const [r, sent] = await ask('rail_search', { from: '台北', to: '左營', to_system: '高鐵', place: '佛光山', submit: true }, { Cards: [railCard()] })
  assert.deepEqual([r.cards.length, r.effects], [1, []])
  assert.deepEqual(sent, [{ from: 'TRA-1000', to: 'THSR-1070', to_place: '佛光山' }])
  const form = { ...FORM, week: 5, time: '15:00', by: 'arr', extra: 2 }
  const [, more] = await ask('rail_search', { place: '佛光山', submit: true }, { Cards: [railCard()] }, { searched: true, form })
  assert.deepEqual(more, [{ from: 'TRA-1000', to_place: '佛光山', date: '2026-12-25', time: '15:00', by: 'arr', no_hsr: 1 }])
})

test('地標：LLM 用 rail_search 卻把地標寫在站名的位置，一樣當成地點查，不說找不到車站', async () => {
  const sent = async (p, o) => (await ask('rail_search', { submit: true, ...p }, { Cards: [railCard()] }, o))[1]
  assert.deepEqual(await sent({ from: '台中', to: '九份' }), [{ from: 'TRA-3300', to_place: '九份' }])
  assert.deepEqual(await sent({ from: '九份', to: '台中', time: '15:00' }), [{ from_place: '九份', to: 'TRA-3300', time: '15:00' }])
  assert.deepEqual(await sent({ from: '九份', to: '佛光山' }), [{ from_place: '九份', to_place: '佛光山' }])
  // 接著問、只換一頭：另一頭和時刻沿用表單
  const on = { searched: true, form: { ...FORM, from: 'TRA-1000', to: 'TRA-3300', week: 5, time: '15:00', by: 'dep', extra: 0 } }
  const rest = { date: '2026-12-25', time: '15:00', by: 'dep' }
  assert.deepEqual(await sent({ to: '九份' }, on), [{ from: 'TRA-1000', to_place: '九份', ...rest }])
  assert.deepEqual(await sent({ from: '九份' }, on), [{ from_place: '九份', to: 'TRA-3300', ...rest }])
  // 都是車站的照原本的查詢頁，不查方案
  assert.deepEqual(await sent({ from: '台北', to: '台中' }), [])
  // 真的沒有這個地方
  assert.deepEqual((await ask('rail_search', { from: '台北', to: '火星', submit: true }, { Reason: 'placeNotFound', Missing: 'to' }))[0].error, { key: 'placeNotFound', name: '火星', km: 10 })
  // 只填表單：目的地換成附近的車站；起點是地標時表單填不進去，照樣說找不到
  const fill = await ask('rail_search', { from: '台北', to: '佛光山', submit: false }, { Goals: [ZUOYING_GOAL] })
  assert.equal(fill[0].effects[0].values.to, 'THSR-1070')
  const [no, none] = await ask('rail_search', { from: '九份', to: '台中', submit: false }, {})
  assert.deepEqual([no.error, none], [{ key: 'stationNotFound', name: '九份' }, []])
})

test('地標：只填表單、看一段時段時，用查到的下車站，換掉了要說', async () => {
  const data = { Cards: [railCard({ Goal: ZUOYING_GOAL })], Goals: [access('TRA-3300'), ZUOYING_GOAL] }
  const [r] = await ask('rail_search', { from: '台北', to: '花蓮', place: '佛光山', submit: false }, data)
  assert.equal(r.effects.find((e) => e.type === 'railForm').values.to, 'THSR-1070')
  assert.deepEqual([r.note.key, r.note.goal.Bus.Minutes, r.moved, r.cards], ['goal', 110, true, undefined])
  const [w] = await ask('rail_search', { from: '台北', to: '左營', to_system: '高鐵', place: '佛光山', mode: 'research', time: '08:00', end: '10:00', submit: true }, data)
  assert.deepEqual([route(w).query.b, route(w).query.m, w.moved], ['THSR-1070', 'research', false])
  // 那個時刻沒有班次，還是知道要坐到哪一站
  assert.equal((await ask('rail_search', { from: '台北', place: '佛光山', submit: false }, { Reason: 'noPlan', Goals: [ZUOYING_GOAL] }))[0].effects[0].values.to, 'THSR-1070')
  assert.equal((await ask('rail_search', { from: '台北', place: '洞穴', submit: false }, { Reason: 'placeNotFound', Missing: 'to' }))[0].error.name, '洞穴')
})

test('沒說起點：先問能不能用目前的位置，不拿表單的預設站去查', async () => {
  const never = { position: null, tripPlan: async () => assert.fail('不該查') }
  const wants = async (params, o = {}) => (await planStep(step('rail_search', params), env({ ...never, ...o }))).ask
  assert.deepEqual(await wants({ to: '台中', time: '09:00', submit: true }), { key: 'locate', step: step('trip_plan', { to: '台中', time: '09:00' }) })
  assert.equal((await wants({ place: '佛光山' })).step.method, 'trip_plan')
  // 只填表單、看一段時段：也要先知道從哪裡出發，才挑得出下車的車站
  const fill = { place: '佛光山', submit: false }
  assert.deepEqual(await wants(fill), { key: 'locate', step: step('rail_search', fill) })
  assert.equal((await wants({ place: '佛光山', mode: 'research', time: '08:00', end: '10:00' })).key, 'locate')
  const data = { Cards: [railCard({ Goal: ZUOYING_GOAL })] }
  assert.deepEqual((await ask('rail_search', fill, data))[1], [{ from_lat: 25.0136, from_lon: 121.4628, to_place: '佛光山' }])
  // 起站是用戶在表單選過的就用那一站
  assert.deepEqual((await ask('rail_search', { place: '佛光山' }, data, { position: null, fromChosen: true }))[1], [{ from: FORM.from, to_place: '佛光山' }])
  assert.deepEqual((await ask('rail_search', fill, data, { position: null, fromChosen: true }))[1], [{ from: FORM.from, to_place: '佛光山' }])
  // 只要填表單、目的地是車站：照填，不必有起點
  assert.equal((await planStep(step('rail_search', { to: '台中', submit: false }), env(never))).ask, undefined)
})

test('等一下再試：後端說要等而且等得起就等，其他錯誤不自動重試', async () => {
  const fail = (status, retryAfter) => Object.assign(new Error('x'), { status, payload: { retryAfter } })
  const run = async (errors, o = {}) => {
    const slept = []
    let n = 0
    const r = await waitTurn(async () => { n += 1; if (errors.length) throw errors.shift(); return 'ok' }, { sleep: async (ms) => slept.push(ms), ...o }).catch((e) => e.status)
    return [r, n, slept]
  }
  assert.deepEqual(await run([fail(429, 3), fail(429, 3)]), ['ok', 3, [3000, 3000]])
  assert.deepEqual(await run([fail(429, 40)]), [429, 1, []])
  assert.deepEqual(await run([fail(503, 3)]), [503, 1, []])
  assert.deepEqual(await run([fail(0)]), [0, 1, []])
  assert.deepEqual(await run(Array.from({ length: 9 }, () => fail(429, 4))), [429, 4, [4000, 4000, 4000]])
  assert.deepEqual(await run([fail(429, 3)], { stopped: () => true }), [429, 1, []])
})

test('方案查詢失敗時不自動重打，其他查詢照舊重試', async () => {
  const old = globalThis.fetch
  let n = 0
  config.apiTimeout = 5000
  globalThis.fetch = async () => (n++, new Response('{"ok":false,"errorCode":50324,"errorMsg":"x"}', { status: 503 }))
  try {
    await assert.rejects(api.tripPlan({ to: 'X1' }), (e) => e.code === 50324)
    assert.equal(n, 1)
    n = 0
    await assert.rejects(api.stations())
    assert.equal(n, 3)
  } finally {
    globalThis.fetch = old
  }
})

test('舊版網頁存的位置按鈕：換成現在的指令，看不懂的不留', () => {
  assert.deepEqual(savedStep({ method: 'old_name', params: { from: '@here', to: '台中', evil: 1 } }), step('trip_plan', { from: '@here', to: '台中' }))
  assert.deepEqual(savedStep(step('rail_search', { to: '台中' })), step('rail_search', { to: '台中' }))
  assert.deepEqual([savedStep({ method: 'old_name', params: {} }), savedStep(null), savedStep('x')], [null, null, null])
})

test('提示文件：沒有舊的 plans 指令，寫到的指令都存在', () => {
  const dir = new URL('../../../server/libs/txapi/ai/prompt/', import.meta.url)
  const all = readdirSync(dir).map((f) => readFileSync(new URL(f, dir), 'utf8')).join('\n') + readFileSync(new URL('../../../server/agent/skills/ai-assistant/SKILL.md', import.meta.url), 'utf8')
  assert.doesNotMatch(all, /\bplans\b/)
  for (const [, m] of all.matchAll(/"method":\s*"(\w+)"/g)) assert.ok(METHODS.includes(m), m)
})

test('排隊：放得下的合併成一次，放不下的留到下一次，不會截斷', () => {
  const x = (text, o = {}) => ({ text, auto: false, then: null, ...o })
  const list = [x('我要去台中'), x('改成下午三點'), x('長'.repeat(290))]
  assert.equal(takeBatch(list, 300).text, '我要去台中\n改成下午三點')
  assert.equal(takeBatch(list, 300).text.length, 290)
  assert.equal(takeBatch(list, 300), null)
  const then = { method: 'trip_plan' }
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

// ---------------------------------------------------------------- 直接連聊天機器人服務

test('情境：台灣時間（和裝置時區無關）、畫面狀態、前面的對話、回話語言', () => {
  // UTC 12/23 16:30＝台灣 12/24 00:30
  const text = contextText('改成<b>下午</b>', { page: '軌道運輸', lang: 'zh-TW', rail_from: '台北', evil: 'x', results: ['1. 甲', 5], auto: false }, [{ role: 'user', text: '太舊' }, { role: 'user', text: '去台中' }, { role: 'assistant', text: '好' }], { now: new Date('2026-12-23T16:30:00Z'), hasBus: false, historyMax: 2 })
  assert.ok(text.startsWith('現在：2026-12-24（星期四）00:30（台灣時間）\n'), text)
  assert.ok(text.includes('今天 2026-12-24（四）、明天 2026-12-25（五）、後天 2026-12-26（六）、2026-12-27（日）'))
  assert.ok(text.includes('公車客運目前沒有開放'))
  assert.ok(text.includes('目前畫面：page＝軌道運輸；rail_from＝台北\n'))
  assert.ok(text.includes('依這裡回答）：\n- 1. 甲\n前面的對話：\n用戶：去台中\n助理：好\n回話語言（用戶這句話的文字）：繁體中文。'))
  assert.ok(!text.includes('evil') && !text.includes('太舊'))
})

test('語言：看用戶這句話，看不出來看前面的話，再看介面語言', () => {
  const of = (m, s = {}, h = []) => langOf(m, s, h)[0]
  assert.equal(of('我要去台北车站'), '簡體中文')
  assert.equal(of('台北', { lang: 'zh-CN' }), '簡體中文')
  assert.equal(of('たいぺい'), '日文')
  assert.match(of('how to get to Taipei'), /拉丁/)
  assert.equal(of('OK', { lang: 'en' }), '英文')
  assert.equal(of('OK', { lang: 'zh-TW' }, [{ role: 'user', text: '타이베이' }]), '韓文')
  assert.equal(of('我現在的座標位置是', { auto: true, lang: 'ja' }), '日文')
})

test('回應：繁體回話換掉夾雜的簡體字，指令最多四個', () => {
  const r = replyOf({ reply_chat: ' 从这里到那里，里程 ', data: { steps: ['壞的', ...Array(6).fill({ method: 'x' })] } }, true)
  assert.equal(r.reply, '從這裡到那裡，里程')
  assert.equal(r.data.steps.length, 4)
  assert.equal(replyOf({ reply_chat: '从这里' }, false).reply, '从这里')
  assert.deepEqual(replyOf({}, true), { reply: '', needMore: false, data: { steps: [] } })
})

test('前後端兩份對照表相同（context.js、ai.php）', () => {
  const php = readFileSync(new URL('../../../server/libs/txapi/ai/ai.php', import.meta.url), 'utf8')
  const str = (name) => php.match(new RegExp(`const ${name} = '(.*?)';`))[1]
  assert.equal(HANS, str('AI_HANS_CHARS'))
  assert.equal(HANT, str('AI_HANT_CHARS'))
  assert.equal([...HANS].length, [...HANT].length)
  assert.deepEqual(STATE_KEYS, [...php.match(/const AI_STATE_KEYS = \[([\s\S]*?)\];/)[1].matchAll(/'(\w+)'/g)].map((m) => m[1]))
})

test('直接連：每次送出（包含再試）都換新 token、只在標頭；內容和後端轉發時相同；停止時通知服務取消、換 token 也中斷，之後不再送', async () => {
  const old = globalThis.fetch
  const calls = []
  let answers = []
  let tokens = 0
  const cancels = []
  let slow = false // 換 token 很慢：停在那裡等中斷
  let cut = 0
  globalThis.fetch = async (url, { method, headers, body, signal }) => {
    if (url.endsWith('/txapi/app_ai/token')) {
      assert.equal(method, 'POST')
      if (slow) return new Promise((_, no) => signal.addEventListener('abort', () => (cut++, no(signal.reason))))
      return Response.json({ ok: true, data: { Token: `cs1.${++tokens}`, ExpiresIn: 30 } })
    }
    const b = JSON.parse(body)
    if (url.endsWith('?action=cancel_request')) {
      cancels.push({ url, headers, body: b })
      return Response.json({ success: true })
    }
    calls.push({ url, headers, body: b })
    const a = answers.shift()
    if (a === 'wait') return new Promise((_, no) => signal.addEventListener('abort', () => no(signal.reason)))
    return Response.json(a)
  }
  const ok = { success: true, errcode: 0, reply_chat: '好', data: { steps: [{ method: 'open_page', params: { page: 'bus' } }] }, raw_body: 'x' }
  const down = { success: false, errcode: 5008, errmsg: 'LLM error' }
  let loads = 0
  try {
    const Direct = { Url: 'https://chat.example.com/api.php', Prompt: '/p', Token: '/txapi/app_ai/token' }
    const c = createAiClient({ Direct, TimeoutSeconds: 60, HistoryMax: 8 }, { loadPrompt: async () => (loads++, { data: { Role: '角色', Document: '文件', Schema: '{}' } }) })
    assert.equal(await c.hello(), true)
    assert.equal(calls.length, 0) // 只換 token，不呼叫服務
    answers = [ok]
    const r = await c.send('去公車頁', { lang: 'zh-TW' }, [])
    assert.deepEqual(r, { reply: '好', needMore: false, data: ok.data })
    const { url, headers, body } = calls.at(-1)
    assert.equal(url, 'https://chat.example.com/api.php?action=convert_to_json')
    // hello 用第一張、這一句用第二張；內容裡沒有 token
    assert.equal(headers.Authorization, 'Bearer cs1.2')
    assert.ok(!JSON.stringify(body).includes('cs1.'))
    assert.deepEqual(Object.keys(body), ['prompt_chat', 'prompt_json', 'role', 'document', 'prompt_next_chat', 'bypass_bot_data', 'disable_memory', 'readonly', 'cancel_token'])
    assert.match(body.cancel_token, /^[\w-]{8,64}$/)
    assert.ok(body.bypass_bot_data && body.disable_memory && body.readonly)

    answers = [down, ok]
    assert.equal((await c.send('再一次', {}, [])).reply, '好')
    assert.deepEqual(calls.slice(-2).map((x) => x.headers.Authorization), ['Bearer cs1.3', 'Bearer cs1.4'])
    answers = [{ success: false, errcode: 5010, errmsg: 'x' }]
    await assert.rejects(c.send('別種錯誤不重試', {}, []), (e) => e.code === 50220)
    assert.equal(loads, 1)

    // 等回覆時停止、等著再試時停止：都不再送，之後還能用
    for (const first of ['wait', down]) {
      answers = [first, ok]
      const stopped = assert.rejects(c.send('停', {}, []))
      await new Promise((go) => setTimeout(go, 30))
      const n = calls.length
      const { headers: h, body: b } = calls.at(-1)
      cancels.length = 0
      c.stop()
      // 還在等 LLM 的才要取消：同一個 cancel_token、送出時的那張 token，內容只有代號
      assert.deepEqual(cancels, first === 'wait' ? [{ url: 'https://chat.example.com/api.php?action=cancel_request', headers: h, body: { cancel_token: b.cancel_token } }] : [])
      const next = await c.send('下一句', {}, [])
      await stopped
      assert.equal(next.reply, '好')
      assert.deepEqual(calls.slice(n).map((x) => x.body.prompt_chat), ['下一句'])
    }

    // 換 token 時按停止：立刻中斷，沒有送出對話
    slow = true
    const n = calls.length
    const stopped = assert.rejects(c.send('換票中', {}, []))
    await new Promise((go) => setTimeout(go, 30))
    c.stop()
    await stopped
    assert.equal(cut, 1)
    assert.equal(calls.length, n)
    slow = false
    answers = [ok]
    assert.equal((await c.send('又可以了', {}, [])).reply, '好')
  } finally {
    globalThis.fetch = old
  }
})

test('換 token 失敗時說明原因，不送出對話', async () => {
  const old = globalThis.fetch
  globalThis.fetch = async () => Response.json({ ok: false, errorCode: 50220, errorMsg: '沒有回應' }, { status: 502 })
  try {
    await assert.rejects(fetchToken('/t'), (e) => e.code === 50220 && e.status === 502 && /沒有回應/.test(e.message))
  } finally {
    globalThis.fetch = old
  }
})

test('每分鐘上限到了：說約幾秒後再試、不自動重試；token 過期換一張重送一次', async () => {
  const old = globalThis.fetch
  const sent = []
  let tokens = 0
  let answers = []
  let tokenReply = null
  globalThis.fetch = async (url, { headers }) => {
    if (url.endsWith('/txapi/app_ai/token')) return tokenReply || Response.json({ ok: true, data: { Token: `cs1.${++tokens}` } })
    sent.push(headers.Authorization)
    const [status, body] = answers.shift()
    return Response.json(body, { status })
  }
  const ok = [200, { success: true, errcode: 0, reply_chat: '好', data: { steps: [] } }]
  const expired = [403, { success: false, errcode: 403, error_code: 'TOKEN_EXPIRED', errmsg: 'expired' }]
  const c = createAiClient({ Direct: { Url: 'https://chat.example.com/api.php', Token: '/txapi/app_ai/token' }, TimeoutSeconds: 60 }, { loadPrompt: async () => ({ data: {} }) })
  const fails = async (list, code, vars) => {
    answers = list
    sent.length = 0
    await assert.rejects(c.send('x', {}, []), (e) => {
      // apiErrorText 用 payload.errorCode 與 vars 找語言檔的訊息
      assert.equal(e.payload.errorCode, code)
      assert.deepEqual(e.vars, vars)
      return true
    })
  }
  try {
    await fails([[429, { success: false, error_code: 'RATE_LIMITED', error: 'x', retry_after: 17 }]], 42906, { retry: 17 })
    assert.equal(sent.length, 1)
    await fails([[429, { success: false, error_code: 'RATE_LIMITED', error: 'x' }]], 42906, { retry: 60 })
    answers = [expired, ok]
    sent.length = 0
    assert.equal((await c.send('x', {}, [])).reply, '好')
    assert.equal(sent.length, 2)
    assert.notEqual(sent[0], sent[1])
    await fails([expired, expired], 50220, {})
    assert.equal(sent.length, 2)
    // 金鑰錯誤也是 403，但沒有這個代碼：不重送
    await fails([[403, { success: false, errcode: 403, errmsg: 'x' }]], 50220, {})
    assert.equal(sent.length, 1)
    // 換 token 時就太頻繁：後端回 42906
    tokenReply = Response.json({ ok: false, errorCode: 42906, errorMsg: 'x', errorVars: { retry: 9 }, retryAfter: 9 }, { status: 429 })
    await fails([], 42906, { retry: 9 })
    assert.equal(sent.length, 0)
  } finally {
    globalThis.fetch = old
  }
})
