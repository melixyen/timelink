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
import { CHINESE_BODY, contextText, HANS, HANT, JA_HANS, JA_KANJI, JA_SAME, langOf, replyOf, STATE_KEYS } from '@/ai/context'
import { fetchToken } from '@/ai/direct'
import { api } from '@/api/txapi'
import { config } from '@/config'
import { askedRow, doubtOf, planHref, planStep, railValues } from '@/ai/plan'
import { positionInText } from '@/ai/resolve'
import { noVias } from '@/utils/via'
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
  position: null, nearestMax: 10000, trips: async () => assert.fail('不該查方案'), ...o,
})
const step = (method, params) => ({ method, params })
const route = (p) => p.effects.find((e) => e.type === 'route')

test('steps：不認得的 method、參數、值丟掉，最多四個', () => {
  assert.deepEqual(normalizeSteps(null), [])
  assert.deepEqual(normalizeSteps({ steps: [{ method: 'eval', params: { code: 'x' } }, { method: 'constructor', params: {} }] }), [])
  assert.deepEqual(normalizeSteps({ steps: [{ method: 'trip_plan', params: { from: '台北', to: 'null', date: '2026-02-30', time: '9:05', submit: 'true', evil: 1 } }] }), [
    { method: 'trip_plan', params: { from: '台北', time: '09:05', submit: true } },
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

test('時刻：沒說用現在；只說別的日子用 08:00；抵達、排除條件、首末班車', () => {
  const v = (p, o) => {
    const { from: _f, to: _t, week, time, by, extra, day } = railValues(p, 'A', 'B', env(o))
    return day ? [week, day, by, extra] : [week, time, by, extra]
  }
  assert.deepEqual(v({}), [3, '10:05', 'dep', 0])
  assert.deepEqual(v({ date: '2026-12-24', time: '09:00' }), [4, '09:00', 'dep', 0])
  assert.deepEqual(v({ date: '2026-12-25' }), [5, '08:00', 'dep', 0])
  assert.deepEqual(v({ time: '18:00', by: 'arr', no_express: true, no_hsr: true }), [3, '18:00', 'arr', 3])
  // 首班車、末班車：星期是用戶說的那一個營運日；凌晨一點問今天的末班車：還在前一天的營運日；首班車已經開走：明天的
  assert.deepEqual(v({ time: 'last' }), [3, 'last', 'dep', 0])
  assert.deepEqual(v({ date: '2026-12-26', time: 'first' }), [6, 'first', 'dep', 0])
  assert.deepEqual([v({ time: 'first' }), v({ time: 'first' }, { now: new Date(2026, 11, 24, 1, 0) })], [[4, 'first', 'dep', 0], [4, 'first', 'dep', 0]])
  assert.deepEqual(v({ time: 'last' }, { now: new Date(2026, 11, 24, 1, 0) }), [3, 'last', 'dep', 0])
})

test('首班、末班：小卡和它打開的首頁是同一個查詢；接著改別的條件時留著，說了時刻就不是了', async () => {
  const [r, sent] = await ask('trip_plan', { from: '台北', place: '九份', time: 'last', no_hsr: true }, { journeys: [byRail()] })
  assert.deepEqual([sent[0].day, sent[0].week], ['last', 3])
  assert.deepEqual(r.cards[0].open.query, { a: 'TRA-1000', tb: '九份', w: '3', day: 'last', noh: '1', card: '1' })
  assert.equal(r.cards[0].by, 'arr')
  assert.match(askedRow(r.asked, () => '台北'), /，末班車，不搭高鐵$/)
  // 小卡接著改
  const more = async (p, planned) => (await ask('trip_plan', p, { journeys: [byRail()] }, { planned }))[1][0]
  const next = await more({ date: '2026-12-25' }, r.asked)
  assert.deepEqual([next.day, next.week], ['last', 5])
  assert.equal((await more({ time: '15:00' }, r.asked)).day, undefined)
  // 首頁接著改：交通工具、日子、起訖對調留著；時刻、幾點前到、一段時間不留
  const go = async (p, form, o) => planHref((await planStep(step('trip_plan', p), env(homeOf({ day: 'last', ...form }, o)))).effects)
  assert.equal(await go({ only: 'bus' }), '/?a=TRA-1000&b=TRA-3300&w=5&day=last&use=bus')
  assert.equal(await go({ date: '2026-12-26' }), '/?a=TRA-1000&b=TRA-3300&w=6&day=last')
  assert.equal(await go({ from: '台中', to: '台北' }), '/?a=TRA-3300&b=TRA-1000&w=5&day=last')
  assert.equal(await go({ time: 'first' }), '/?a=TRA-1000&b=TRA-3300&w=5&day=first')
  assert.equal(await go({ time: '15:00' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=15%3A00')
  assert.equal(await go({ by: 'arr' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&by=arr')
  assert.equal(await go({ mode: 'research', time: '08:00', end: '10:00' }), '/?a=TRA-1000&b=TRA-3300&w=5&m=research&startTime=08%3A00&endTime=10%3A00')
  // 半夜一點看著前一天的末班車：改別的還是那一天；改看時刻是今天
  const night = { now: new Date(2026, 11, 24, 1, 0) }
  assert.equal(await go({ no_hsr: true }, { week: 3 }, night), '/?a=TRA-1000&b=TRA-3300&w=3&day=last&noh=1')
  assert.equal(await go({ time: 'last' }, { week: 3 }, night), '/?a=TRA-1000&b=TRA-3300&w=3&day=last')
  assert.equal(await go({ time: '08:00' }, { week: 3 }, night), '/?a=TRA-1000&b=TRA-3300&w=4&time=08%3A00')
  // 軌道運輸沒有首班、末班：照舊換成時刻，表單也不會留著 day
  const rail = await planStep(step('trip_plan', { time: 'last' }), env({ searched: true }))
  assert.deepEqual([planHref(rail.effects), rail.did.values.week], ['/search?a=TRA-1000&b=TRA-7000&w=4&time=03%3A55&by=arr', 3])
  const { day, week, time, by } = (await planStep(step('trip_plan', { to: '台中', time: 'first', submit: false }), env())).effects[0].values
  assert.deepEqual([day, week, time, by], ['', 3, '04:00', 'dep'])
  // 只找得到沒有班次資料的公車：要說明時刻是假設的
  const trips = async () => ({ data: { journeys: [byBus()], Reason: '', Incomplete: [] }, meta: { last: true, no_schedule: true } })
  assert.equal((await planStep(step('trip_plan', { from: '台北', to: '台中', time: 'last' }), env({ trips }))).assumed, 'last')
  assert.equal(r.assumed, '')
})

test('時刻：研究模式的時段上限、跨午夜', () => {
  const v = railValues({ mode: 'research', time: '08:00', end: '14:00' }, 'A', 'B', env())
  assert.deepEqual([v.start, v.end], ['08:00', '11:00'])
  const n = railValues({ mode: 'research', time: '23:00', end: '01:00' }, 'A', 'B', env())
  assert.deepEqual([n.start, n.end], ['23:00', '01:00'])
})

test('起訖：說只要填表單、或只說了起點時，填好等用戶按；起訖都說了就填在旅程', async () => {
  const fill = async (params, o) => {
    const p = await planStep(step('trip_plan', params), env(o))
    assert.deepEqual([route(p).query, p.effects[0].type, p.effects.at(-1).type], [{}, 'railForm', 'highlight'])
    return [route(p).path, p.effects[0].values.from, p.effects[0].values.to]
  }
  assert.deepEqual(await fill({ to: '台中', submit: false }), ['/search', 'TRA-1000', 'TRA-3300'])
  assert.deepEqual(await fill({ from: '台中' }), ['/search', 'TRA-3300', 'TRA-7000'])
  assert.deepEqual(await fill({ from: '台北', to: '台中', submit: false }), ['/', 'TRA-1000', 'TRA-3300'])
})

test('畫面上有結果：接著改條件時沿用畫面上的條件；回程對調', async () => {
  const e = env({ searched: true, form: { ...FORM, week: 5, time: '09:00', extra: 2, by: 'arr' } })
  assert.equal(planHref((await planStep(step('trip_plan', { time: '15:00' }), e)).effects), '/search?a=TRA-1000&b=TRA-7000&w=5&time=15%3A00&by=arr&noh=1')
  assert.deepEqual(route(await planStep(step('trip_plan', { from: '花蓮', to: '台北' }), e)).query, { a: 'TRA-7000', b: 'TRA-1000', w: '5', time: '09:00', by: 'arr', noh: '1' })
})

test('同名車站：看原句站名前面寫的系統；散在不同城市、沒說系統時送名稱，由後端依縣市的可能性挑', async () => {
  const list = [...STATIONS, st('TRTC-BL18', '市政府', 'Taipei City Hall', 25.04, 121.57), st('TMRT-G9', '市政府', 'Taichung City Hall', 24.16, 120.65)]
  const go = async (text, p) => {
    const { from, fromText, from_scope } = (await ask('trip_plan', { from: '市政府站', to: '台中', ...p }, { journeys: [byRail()] }, { text, stations: async () => list }))[1][0]
    return [from, fromText, from_scope].filter(Boolean)
  }
  assert.deepEqual(await go('台中捷運市政府站到台中'), ['TMRT-G9'])
  assert.deepEqual(await go('捷運市政府站到台中'), ['TRTC-BL18'])
  assert.deepEqual(await go('市政府站到台中', { from_area: { TXG: 0.7, TPE: 0.3 } }), ['市政府', 'TXG:0.7,TPE:0.3'])
  assert.deepEqual(await go('市政府站到台中'), ['市政府'])
})

test('軌道：找不到站、同一站、沒有位置都回原因，不亂查', async () => {
  assert.deepEqual((await planStep(step('station', { name: '火星' }), env())).error, { key: 'stationNotFound', name: '火星' })
  assert.equal((await ask('trip_plan', { from: '台北', to: '台北' }, { journeys: [] }))[0].error.key, 'sameStation')
  const same = await planStep(step('trip_plan', { to: '台北' }), env({ searched: true }))
  assert.deepEqual([same.error.key, route(same).query], ['sameStation', {}])
  const s = step('trip_plan', { from: '@here', to: '台中' })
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

test('bus_route 帶上車站：循環線的最後一站也標得到；兩個方向都有時用後面還有站的那一個', async () => {
  const stop = (id, name) => ({ StopUID: id, StopName: { Zh_tw: name }, BoardLimit: 0 })
  const loop = env({
    busRoutes: async () => [{ RouteUID: 'NWT1', Scope: 'NWT', RouteName: { Zh_tw: '823' }, Match: 'exact' }],
    busRoute: async () => ({ SubRoutes: [
      { Stops: [stop('A', '舊莊站'), stop('B', '水碓'), stop('C', '新昌市民活動中心')] },
      { Stops: [stop('D', '汐止火車站'), stop('E', '水碓'), stop('F', '舊莊站')] },
    ] }),
  })
  const hl = async (board) => planHref((await planStep(step('bus_route', { name: '823', board }), loop)).effects)
  assert.equal(await hl('新昌市民活動中心'), '/bus/route/NWT1?hl=C')
  assert.equal(await hl('舊莊站'), '/bus/route/NWT1?hl=A')
  assert.equal(await hl('沒有這一站'), '/bus/route/NWT1')
})

test('找站牌：可能性高的縣市先列；幾乎確定又只有一個才直接開', async () => {
  const first = []
  const e = env({ busStops: async (q, c) => (first.push(c), q === '龍山寺' ? [group('1', '龍山寺'), group('2', '龍山寺', 24, 120, 'CHA')] : []) })
  const go = async (p) => planHref((await planStep(step('bus_stop', p), e)).effects)
  assert.equal(await go({ name: '龍山寺', area: { CHA: 0.6, TPE: 0.4 } }), '/bus?m=stop&q=%E9%BE%8D%E5%B1%B1%E5%AF%BA&c=CHA%2CTPE')
  assert.equal(await go({ name: '龍山寺', area: { CHA: 1 } }), '/bus/stop/CHA2')
  assert.equal(await go({ name: '龍山寺' }), '/bus?m=stop&q=%E9%BE%8D%E5%B1%B1%E5%AF%BA')
  assert.deepEqual(first.slice(0, 3), ['CHA,TPE', 'CHA', ''])
  assert.equal((await planStep(step('bus_stop', { name: '火星' }), e)).error.key, 'busStopNotFound')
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
  // 列首班、末班：不寫時刻；半夜一點看的是前一天的營運日
  const late = buildState({ ...base, page: 'home', form: { ...FORM, day: 'last' }, now: new Date(2026, 11, 24, 1, 0), searched: true })
  assert.deepEqual([late.rail_date, late.rail_time, late.rail_by], ['2026-12-23', '末班車', undefined])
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

const HOME_FORM = { ...FORM, to: 'TRA-3300', week: 5, time: '09:00', fromText: '', toText: '', use: '', r: 300, max: '', trunk: '' }
const homeOf = (form = {}, o = {}) => ({ home: true, searched: true, form: { ...HOME_FORM, ...form }, ...o })
const home = (form, o) => env(homeOf(form, o))

test('首頁：接著改條件、換目的地、回程都留在首頁；全新的起訖列小卡', async () => {
  const go = async (params, form) => planHref((await planStep(step('trip_plan', params), home(form))).effects)
  assert.equal(await go({ time: '15:00' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=15%3A00')
  assert.equal(await go({ no_hsr: true }, { use: 'rail', r: 500, max: '1' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&noh=1&use=rail&rad=500&mt=1')
  assert.equal(await go({ to: '花蓮' }), '/?a=TRA-1000&b=TRA-7000&w=5&time=09%3A00')
  assert.equal(await go({ from: '台中', to: '台北' }), '/?a=TRA-3300&b=TRA-1000&w=5&time=09%3A00')
  assert.equal(await go({ mode: 'research', time: '08:00', end: '10:00' }), '/?a=TRA-1000&b=TRA-3300&w=5&m=research&startTime=08%3A00&endTime=10%3A00')
  // 換交通工具、最多轉乘：旅程自己就有
  assert.equal(await go({ only: 'bus', max_transfers: 1 }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&use=bus&mt=1')
  assert.equal(await go({ only: 'all' }, { use: 'bus' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00')
  // 長途搭國道客運：三種交通工具都用，前後的捷運照樣接；改時間時留著，換了地方或改說別種時不留
  assert.equal(await go({ only: 'coach' }, { use: 'rail' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&tk=coach')
  assert.equal(await go({ time: '15:00' }, { trunk: 'THB1728' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=15%3A00&tk=THB1728')
  assert.equal(await go({ to: '花蓮' }, { trunk: 'THB1728' }), '/?a=TRA-1000&b=TRA-7000&w=5&time=09%3A00')
  assert.equal(await go({ from: '台中', to: '台北' }, { trunk: 'THB1728' }), '/?a=TRA-3300&b=TRA-1000&w=5&time=09%3A00&tk=coach')
  assert.equal(await go({ only: 'all' }, { trunk: 'coach' }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00')
  // 不搭國道客運和長途搭國道客運互相取代；其他「不搭」留著
  assert.equal(await go({ no_coach: true }, { trunk: 'coach', extra: 2 }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&noh=1&noc=1')
  assert.equal(await go({ time: '15:00' }, { extra: 4 }), '/?a=TRA-1000&b=TRA-3300&w=5&time=15%3A00&noc=1')
  assert.equal(await go({ only: 'coach' }, { extra: 4 }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00&tk=coach')
  assert.equal(await go({ no_coach: false }, { extra: 4 }), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00')
  const [fresh, sent] = await ask('trip_plan', { from: '花蓮', to: '左營' }, { journeys: [byRail()] }, homeOf())
  assert.deepEqual([fresh.effects, fresh.cards.length, sent], [[], 1, [{ ...SOON, from: 'TRA-7000', to: 'THSR-1070' }]])
  const sort = await planStep(step('trip_plan', { time: '15:00', prefer: 'cheapest' }), home())
  assert.deepEqual(sort.effects.map((e) => e.type), ['route', 'railSort'])
})

test('首頁：起訖是站牌、座標、打字的地點時，照畫面上的名稱認得出是哪一端', async () => {
  const stop = { to: 'BUS-TPE-9449', toText: '故宮路口' }
  const point = { from: 'GEO-2501360-12146280', fromText: '' }
  const go = async (params, form) => Object.fromEntries(new URLSearchParams(planHref((await planStep(step('trip_plan', params), home(form))).effects).slice(2)))
  const same = { w: '5', time: '09:00' }
  assert.deepEqual(await go({ time: '15:00' }, stop), { ...same, a: 'TRA-1000', b: 'BUS-TPE-9449', tb: '故宮路口', time: '15:00' })
  assert.deepEqual(await go({ from: '故宮路口', to: '台北' }, stop), { ...same, a: 'BUS-TPE-9449', b: 'TRA-1000', ta: '故宮路口' })
  assert.deepEqual(await go({ from: '台中', to: '選定的位置' }, point), { ...same, a: 'TRA-3300', b: 'GEO-2501360-12146280' })
  assert.deepEqual(await go({ from: '選定的位置', to: '花蓮' }, point), { ...same, a: 'GEO-2501360-12146280', b: 'TRA-7000' })
  assert.deepEqual(await go({ from: '故宮路口', to: '花蓮' }, stop), { ...same, a: 'BUS-TPE-9449', b: 'TRA-7000', ta: '故宮路口' })
  assert.deepEqual(await go({ from: '九份', to: '台北' }, { to: '', toText: '九份' }), { ...same, b: 'TRA-1000', ta: '九份' })
  // 還沒查過、只在表單選好：兩端都說了就查，選的位置照用
  assert.deepEqual((await ask('trip_plan', { from: '選定的位置', to: '花蓮', time: '15:00' }, { journeys: [byRail()] }, homeOf(point, { searched: false, fromChosen: true })))[1], [{ ...SOON, time: '15:00', from: 'GEO-2501360-12146280', to: 'TRA-7000' }])
  // 兩端都不是車站、都沒有代碼：不能當成同一站
  assert.deepEqual(await go({ time: '15:00' }, { from: '', fromText: '九份', to: '', toText: '佛光山' }), { ...same, time: '15:00', ta: '九份', tb: '佛光山' })
})

test('首頁：還沒查過時說改時間、只填表單，填在首頁的表單', async () => {
  for (const params of [{ time: '15:00' }, { to: '花蓮', submit: false }]) {
    const p = await planStep(step('trip_plan', params), home({}, { searched: false }))
    assert.deepEqual([planHref(p.effects), p.effects.map((e) => e.type)], ['/', ['railForm', 'route', 'highlight']])
  }
})

test('首頁：改去地標、從地標出發時列方案，另一端和條件用畫面上的', async () => {
  const sent = async (p, form) => (await ask('trip_plan', p, { journeys: [byRail()] }, { home: true, searched: true, form: { ...HOME_FORM, ...form } }))[1][0]
  const terms = { week: 5, time: '09:00', by: 'dep', extra: 0 }
  const point = { from: 'GEO-2501360-12146280' }
  const jiufen = { to: '', toText: '九份' }
  assert.deepEqual(await sent({ place: '九份' }, point), { ...point, ...jiufen, ...terms })
  // 選好的站牌原樣帶去，不用名稱重新找
  const gugong = { from: 'BUS-TPE-9449', fromText: '故宮路口' }
  assert.deepEqual(await sent({ place: '九份' }, { ...gugong, use: 'bus', max: '1' }), { ...gugong, ...jiufen, ...terms, use: 'bus', max: '1' })
  assert.deepEqual(await sent({ from: '九份' }, { to: 'STOP-TPE1234', toText: '故宮路口' }), { from: '', fromText: '九份', to: 'STOP-TPE1234', toText: '故宮路口', ...terms })
  assert.deepEqual(await sent({ from: '九份', submit: true }, { ...point, to: 'GEO-2504780-12151700' }), { from: '', fromText: '九份', to: 'GEO-2504780-12151700', ...terms })
  // LLM 把沒改的那一端也抄一次：畫面上的「選定的位置」還是座標，時刻也沿用
  assert.deepEqual(await sent({ from: '選定的位置', to: '台中', place: '九份' }, point), { ...terms, ...point, ...jiufen })
})

test('回程、重說一次：高鐵站還是高鐵站，不會因為同名換成台鐵', async () => {
  const on = { searched: true, form: { ...FORM, from: 'THSR-1000', to: 'THSR-1040', week: 5, time: '09:00', extra: 1 } }
  const q = async (p, e = on) => route(await planStep(step('trip_plan', p), env(e))).query
  assert.deepEqual(await q({ from: '台中', to: '台北' }), { a: 'THSR-1040', b: 'THSR-1000', w: '5', time: '09:00', noe: '1' })
  assert.deepEqual(await q({ from: '台北', to: '台中', time: '15:00' }), { a: 'THSR-1000', b: 'THSR-1040', w: '5', time: '15:00', noe: '1' })
  // 用戶只說了一端，另一端是 LLM 照畫面寫的：沿用畫面上的站、日期與時刻；兩端都說了才是新的查詢
  const other = { from: '台北', to: '花蓮' }
  const kept = { a: 'THSR-1000', b: 'TRA-7000', w: '5', time: '09:00', noe: '1' }
  for (const text of ['改去花蓮好了', '花蓮に変更して', 'Change it to Hualien']) assert.deepEqual(await q(other, { ...on, text }), kept, text)
  assert.deepEqual(await q({ from: '花蓮', to: '台中' }, { ...on, text: '改從花蓮出發' }), { ...kept, a: 'TRA-7000', b: 'THSR-1040' })
  const fresh = async (p, text) => (await ask('trip_plan', p, { journeys: [byRail()] }, { ...on, text }))[1][0]
  assert.deepEqual(await fresh(other), { ...SOON, from: 'TRA-1000', to: 'TRA-7000' })
  for (const text of ['台北到花蓮', '台北から花蓮まで', 'Taipei to Hualien', '从台北到花莲', '타이베이에서 화롄까지']) assert.equal((await fresh(other, text)).time, '10:05', text)
})

test('小卡：接著改條件時再列一次，沒說的沿用上次的；起訖都是新的才重來', async () => {
  const [one] = await ask('trip_plan', { from: '台北', place: '佛光山', to: '左營', to_area: { KHH: 1 }, date: '2026-12-25', time: '09:00', prefer: 'cheapest' }, { journeys: [byRail()], To: { StationUID: 'BUS-KHH-1' } })
  const planned = one.asked
  const again = async (p, text, o) => (await ask('trip_plan', p, { journeys: [byRail()] }, { planned, text, ...o }))
  const base = { week: 5, time: '09:00', by: 'dep', extra: 0, from: 'TRA-1000', to: 'BUS-KHH-1', toText: '佛光山' }
  const [r, sent] = await again({ time: '15:00' }, '改成下午三點')
  assert.deepEqual([r.effects, r.cards.length, sent], [[], 1, [{ ...base, time: '15:00' }]])
  assert.deepEqual([r.asked.prefer, r.asked.time], ['cheapest', '15:00'])
  // 回程、只換一端、LLM 把沒改的也抄一次
  assert.deepEqual((await again({ from: '佛光山', to: '台北' }, '那回程呢'))[1], [{ ...base, from: 'BUS-KHH-1', fromText: '佛光山', to: 'TRA-1000', toText: undefined }].map(({ toText, ...x }) => x))
  assert.deepEqual((await again({ to: '花蓮' }, '改去花蓮'))[1], [{ week: 5, time: '09:00', by: 'dep', extra: 0, from: 'TRA-1000', to: 'TRA-7000' }])
  assert.deepEqual((await again({ from: '台北', place: '佛光山', to: '左營', only: 'bus' }, '那搭公車呢'))[1], [{ ...base, use: 'bus' }])
  // 起訖都是這句話新說的：上次的時刻、偏好不留
  const [fresh, two] = await again({ from: '台中', to: '花蓮' }, '台中到花蓮')
  assert.deepEqual([two, fresh.asked.prefer], [[{ ...SOON, from: 'TRA-3300', to: 'TRA-7000' }], undefined])
  // 只要換排序：照新的排序再列一次
  const [sorted] = (await ask('rail_sort', { by: 'transfers' }, { journeys: [byRail()] }, { planned }))
  assert.deepEqual([sorted.cards.length, sorted.asked.prefer], [1, 'transfers'])
  // 小卡之後的那句話改的是小卡，不是畫面上更早查的
  assert.equal((await again({ time: '15:00' }, '改成下午三點', { searched: true }))[0].cards.length, 1)
  // 給 LLM 看的條件
  const zh = (uid) => ({ 'TRA-1000': '台北' })[uid] || ''
  assert.equal(askedRow(r.asked, zh), '查詢條件：台北 → 佛光山，2026-12-25，15:00，最便宜')
  assert.equal(askedRow({ from: '@here', to: '台中', time: '18:00', by: 'arr', only: 'bus', no_hsr: true, max_transfers: 1 }, zh), '查詢條件：用戶的位置 → 台中，18:00 前抵達，只搭公車，不搭高鐵，最多轉 1 次')
})

test('小卡：從用戶的位置出發，接著改條件還是從那裡', async () => {
  const [one] = await ask('trip_plan', { from: '@here', to: '台中' }, { journeys: [byRail()] })
  assert.equal(one.asked.from, '@here')
  assert.equal((await ask('trip_plan', { to: '花蓮' }, { journeys: [byRail()] }, { planned: one.asked, text: '那改去花蓮呢' }))[1][0].from, HERE_CODE)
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
  assert.deepEqual(one('trip_plan', { max_transfers: 9 }), [])
  assert.deepEqual(one('trip_plan', { time: '15:00' }), [step('trip_plan', { time: '15:00' })])
  // 縣市的可能性：不認得的代碼、太小的不收，大的在前
  assert.deepEqual(one('trip_plan', { to: '龍山寺', to_area: { tnn: 0.1, TPE: '0.85', XXX: 1, CHA: 0.01 } }), [step('trip_plan', { to: '龍山寺', to_area: { TPE: 0.85, TNN: 0.1 } })])
  assert.deepEqual(one('bus_stop', { name: '公館', area: ['TPE'] }), [step('bus_stop', { name: '公館' })])
  assert.deepEqual(one('trip_plan', { from_place: '佛光山', to: '台北', max_transfers: 9 }), [step('trip_plan', { from_place: '佛光山', to: '台北' })])
  assert.deepEqual(one('plans', { from: '@here', to: '台北' }), [])
  assert.deepEqual(one('ask_location', {}), [step('ask_location', {})])
  assert.deepEqual(one('ask_options', { options: ['查軌道', '查公車', '查公車', ''] }), [step('ask_options', { options: ['查軌道', '查公車'] })])
  assert.deepEqual(one('ask_options', { options: ['只有一個'] }), [])
})

// 找起訖、排班次在後端（server/agent/skills/rail-transfer/scripts/trips_test.php）；這裡只測指令 → 查詢的表單值、查到的方案 → 卡片
const HERE_POS = { lat: 25.0136, lon: 121.4628 }
const HERE_CODE = 'GEO-2501360-12146280'
const stop = (uid, zh) => ({ StationUID: uid, StationName: { Zh_tw: zh } })
const train = (o = {}) => ({ Type: 'ride', System: 'TRA', LineUID: 'TRA-WL', TrainNo: '131', From: stop('TRA-1000', '臺北'), To: stop('TRA-3300', '臺中'), DepartureMinute: 605, ArrivalMinute: 725, TravelMinutes: 120, DepartureSource: 'timetable', ArrivalSource: 'timetable', ...o })
const busRide = (o = {}) => ({ Type: 'ride', Mode: 'bus', Scope: 'TPE', LineName: { Zh_tw: '307' }, From: stop('STOP-TPE1', '板橋公車站'), To: stop('STOP-TPE2', '臺北車站'), DepartureMinute: 610, ArrivalMinute: 650, TravelMinutes: 40, DepartureSource: 'estimate', ArrivalSource: 'estimate', ...o })
const walk = (Meters, o = {}) => ({ Type: 'walk', Minutes: 5, Meters, ...o })
const trip = (Legs, o = {}) => ({ Legs, DepartureMinute: 605, ArrivalMinute: 725, TravelMinutes: 120, TransferCount: Legs.filter((l) => l.Type === 'ride').length - 1, Fare: { Total: 375 }, Tags: [], ...o })
const byRail = (o) => trip([train()], o)
const byBus = (o) => trip([walk(26), busRide(), walk(80)], o)
/** 執行指令；data 是旅程的回應。回傳 [結果, 每次查詢的 { values（和表單預設不同的）, scope }] */
const HOME_VALUES = { fromText: '', toText: '', use: '', r: 300, max: '', trunk: '', day: '', ...noVias() }
async function ask(method, params, data, o = {}) {
  const sent = []
  const trips = async (values, scope) => {
    sent.push({ values: { ...values }, scope })
    const res = typeof data === 'function' ? data(values) : data
    return { data: { From: null, To: null, journeys: [], Reason: '', Missing: '', Incomplete: [], ...res }, meta: {} }
  }
  const r = await planStep(step(method, params), env({ position: HERE_POS, trips, ...o }))
  return [r, sent.map(({ values, scope }) => {
    const { mode: _m, start: _s, end: _e, sort: _o, ...rest } = values
    return { ...Object.fromEntries(Object.entries(rest).filter(([k, v]) => v !== HOME_VALUES[k])), ...(scope.from && { from_scope: scope.from }), ...(scope.to && { to_scope: scope.to }) }
  })]
}
/** 沒說時間：現在的下一個時刻、出發 */
const SOON = { week: 3, time: '10:05', by: 'dep', extra: 0 }

test('方案：沒有位置先要位置，有位置就不再要', async () => {
  const p = { to: '台中', time: '18:00' }
  assert.deepEqual((await planStep(step('ask_location', p), env())).ask, { key: 'locate', step: step('trip_plan', { ...p, from: '@here' }) })
  assert.equal((await planStep(step('trip_plan', { from: '@here', to: '台中' }), env())).ask.key, 'locate')
  const [r, sent] = await ask('ask_location', p, { journeys: [byRail()] })
  assert.equal(r.ask, undefined)
  assert.deepEqual(sent, [{ ...SOON, from: HERE_CODE, to: 'TRA-3300', time: '18:00' }])
})

test('方案：條件一次帶齊，只查一次；地標和縣市的可能性都帶去', async () => {
  const [, sent] = await ask('trip_plan', { from: '@here', to: '左營', to_system: '高鐵', place: '佛光山', to_area: { KHH: 1 }, date: '2026-12-25', time: '10:00', by: 'arr', prefer: 'transfers', max_transfers: 1 }, { journeys: [byRail()] })
  assert.deepEqual(sent, [{ from: HERE_CODE, to: '', toText: '佛光山', to_scope: 'KHH:1', week: 5, time: '10:00', by: 'arr', extra: 0, max: '1' }])
})

test('方案：起點可以是車站或地標；站名找不到時當成地點', async () => {
  const from = async (p) => (await ask('trip_plan', { to: '台北', ...p }, { journeys: [byRail()] }))[1][0]
  assert.deepEqual(await from({ from: '左營' }), { ...SOON, from: 'THSR-1070', to: 'TRA-1000' })
  assert.deepEqual(await from({ from: '左營', from_place: '佛光山', from_area: { KHH: 0.9, NAN: 0.1 } }), { ...SOON, from: '', fromText: '佛光山', from_scope: 'KHH:0.9,NAN:0.1', to: 'TRA-1000' })
  // 車站也送名稱：別的縣市有同名的地方；用戶說了系統就用那一站
  assert.deepEqual(await from({ from: '台中', from_area: { TXG: 1 } }), { ...SOON, from: '', fromText: '台中', from_scope: 'TXG:1', to: 'TRA-1000' })
  assert.equal((await from({ from: '台中', from_system: '高鐵', from_area: { TXG: 1 } })).from, 'THSR-1040')
  assert.deepEqual(await from({ from: '佛光山' }), { ...SOON, from: '', fromText: '佛光山', to: 'TRA-1000' })
  assert.deepEqual(await from({ from: '左營', to: '神秘洞穴' }), { ...SOON, from: 'THSR-1070', to: '', toText: '神秘洞穴' })
})

test('方案：不搭對號車只限制台鐵、公車照樣查；指名高鐵時不帶「不搭高鐵」；公車沒開放不查', async () => {
  const sent = async (p) => (await ask('trip_plan', { to: '台中', ...p }, { journeys: [byRail()] }))[1][0]
  assert.deepEqual(await sent({ no_hsr: true, no_express: true }), { ...SOON, from: HERE_CODE, to: 'TRA-3300', extra: 3 })
  assert.equal((await sent({ no_express: true, only: 'rail' })).use, 'rail')
  assert.equal((await sent({ only: 'hsr', no_hsr: true })).extra, 0)
  assert.equal((await sent({ no_coach: true })).extra, 4)
  assert.equal((await sent({ only: 'coach', no_coach: true })).extra, 0)
  assert.equal((await sent({ only: 'bus' })).use, 'bus')
  assert.equal((await planStep(step('trip_plan', { to: '台中', only: 'bus' }), env({ position: HERE_POS, hasBus: false }))).error.key, 'busClosed')
  assert.equal((await planStep(step('trip_plan', { to: '台中', only: 'coach' }), env({ position: HERE_POS, hasBus: false }))).error.key, 'busClosed')
})

test('方案：長途搭國道客運當幹線；兩地太近沒有這種走法時改找只搭公車客運的', async () => {
  const p = { to: '台中', only: 'coach' }
  const [r, sent] = await ask('trip_plan', p, { journeys: [byBus()] })
  assert.deepEqual([sent.map((x) => [x.use, x.trunk]), r.cards.length, r.cards[0].open.query.tk], [[[undefined, 'coach']], 1, 'coach'])
  const [again, two] = await ask('trip_plan', p, (values) => (values.trunk ? { journeys: [], Reason: 'noPlan' } : { journeys: [byBus()] }))
  assert.deepEqual([two.map((x) => [x.use, x.trunk]), again.cards[0].open.query.use, again.cards[0].open.query.tk], [[[undefined, 'coach'], ['bus', undefined]], 'bus', undefined])
})

test('方案：只搭火車、目的地是地標時也查公車接駁，全程公車的不列；都沒有才只查鐵路', async () => {
  const p = { to: '左營', to_system: '高鐵', place: '佛光山', only: 'rail' }
  const mixed = trip([train({ To: stop('THSR-1070', '左營') }), walk(50), busRide()])
  const [r, sent] = await ask('trip_plan', p, { journeys: [byBus(), mixed] })
  assert.deepEqual([sent.length, sent[0].use, r.cards.length, r.cards[0].open.query.card], [1, undefined, 1, '2'])
  const [again, two] = await ask('trip_plan', p, (values) => ({ journeys: [values.use ? byRail() : byBus()] }))
  assert.deepEqual([two.map((x) => x.use), again.cards.length, again.cards[0].open.query.use], [[undefined, 'rail'], 1, 'rail'])
  // 高鐵：旅程沒有「只看高鐵」，只列有搭高鐵的，點開還是原來那一筆
  const hsr = trip([train({ System: 'THSR', LineUID: 'THSR-THSR', TrainNo: '617' })])
  assert.deepEqual((await ask('trip_plan', { to: '台中', only: 'hsr' }, { journeys: [byRail(), hsr] }))[0].cards.map((c) => c.open.query.card), ['2'])
})

test('方案：說搭火車時，車站那一端先搭客運、火車之間夾客運的不列；只有這種走法時照列', async () => {
  const p = { from: '台北', to: '新城', place: '太魯閣', only: 'rail' }
  const first = trip([busRide(), train(), walk(50), busRide()])
  const between = trip([train(), busRide(), train(), walk(50), busRide()])
  const good = trip([train(), walk(50), busRide()])
  assert.deepEqual((await ask('trip_plan', p, { journeys: [first, between, good] }))[0].cards.map((c) => c.open.query.card), ['3'])
  assert.deepEqual((await ask('trip_plan', p, { journeys: [first, between] }))[0].cards.map((c) => c.open.query.card), ['1', '2'])
})

test('方案：問幾點前要到時，已經開走的不列；都開走了就說沒有方案', async () => {
  const now = new Date(2026, 11, 23, 17, 30)
  const p = { from: '台北', to: '台中', date: '2026-12-24', time: '06:00', by: 'arr' }
  // 出發時刻是相對 12/24 的分鐘數：-738＝前一天 11:42（已經開走）、-300＝前一天 19:00
  const [old, next] = [byRail({ DepartureMinute: -738 }), byRail({ DepartureMinute: -300 })]
  assert.deepEqual((await ask('trip_plan', p, { journeys: [old, next] }, { now }))[0].cards.map((c) => c.open.query.card), ['2'])
  assert.equal((await ask('trip_plan', p, { journeys: [old] }, { now }))[0].error.key, 'noPlan')
})

test('指令裡的站名、地名寫簡體字時換成繁體字', async () => {
  const [r] = await ask('trip_plan', { from: '高雄机场', to: '台中', place: '垦丁转运站' }, { journeys: [byBus()] })
  assert.equal(r.found.values.toText, '墾丁轉運站')
})

test('方案：卡片打開旅程的同一個查詢、同一個方案；查到的結果一起交出去', async () => {
  const [r] = await ask('trip_plan', { to: '台中', no_hsr: true }, { journeys: [byRail(), byBus()], Incomplete: ['bus'] })
  // 沒說的時刻換成實際查的，網址分享出去、過幾分鐘再開都是同一個查詢
  const query = { a: HERE_CODE, b: 'TRA-3300', w: '3', time: '10:05', noh: '1' }
  assert.deepEqual(r.cards.map((c) => c.open), [{ path: '/', query: { ...query, card: '1' } }, { path: '/', query: { ...query, card: '2' } }])
  assert.deepEqual([r.found.values.from, r.found.res.data.journeys.length, r.found.here], [HERE_CODE, 2, HERE_POS])
  assert.deepEqual([r.near.Kind, r.near.Station.StationUID, r.partial, r.note], ['rail', 'TRA-1000', true, null])
  // 打的字換成後端找到的地點，名稱留著
  const [s] = await ask('trip_plan', { from: '台北', to: '九份' }, { journeys: [byRail()], To: { StationUID: 'BUS-NWT-1' } })
  assert.deepEqual(s.cards[0].open.query, { a: 'TRA-1000', b: 'BUS-NWT-1', tb: '九份', w: '3', time: '10:05', card: '1' })
  // 不是從用戶的位置出發：不說「離你最近的站」
  assert.deepEqual([s.near, s.cards[0].mine, s.cards[0].place], [null, false, { from: null, to: '九份' }])
  // 只有公車：說的是上車的站牌
  const [b] = await ask('trip_plan', { to: '台中' }, { journeys: [byBus()] })
  assert.deepEqual([b.near.Kind, b.near.Stop.StationName.Zh_tw, b.near.Meters], ['bus', '板橋公車站', 26])
})

test('方案：最多六張，照說的偏好排；鐵路、公車都有時兩種都列', async () => {
  const cards = async (p, journeys) => (await ask('trip_plan', { to: '台中', ...p }, { journeys }))[0].cards.map((c) => c.open.query.card)
  const many = Array.from({ length: 7 }, (_, i) => byRail({ Fare: { Total: 700 - i * 100 } }))
  assert.deepEqual(await cards({}, many), ['1', '2', '3', '4', '5', '6'])
  assert.deepEqual(await cards({}, [...many, byBus()]), ['1', '2', '3', '4', '5', '8'])
  assert.deepEqual(await cards({ prefer: 'cheapest' }, many), ['7', '6', '5', '4', '3', '2'])
  assert.deepEqual(await cards({ prefer: 'cheapest' }, [byRail({ Fare: { Total: null } }), byRail()]), ['2', '1'])
  assert.deepEqual(await cards({ prefer: 'transfers' }, [trip([train(), train()]), byRail()]), ['2', '1'])
  assert.deepEqual(await cards({ prefer: 'fastest' }, [byRail(), byRail({ TravelMinutes: 5 })]), ['1', '2'])
})

test('方案：說了要在哪裡轉車，一定有一張真的在那裡下車換車，有改搭公車的也要有一張', async () => {
  const via = (j, Through) => ({ ...j, Vias: [{ ArrivalMinute: 0, Through }] })
  const cards = async (journeys, p = {}) => (await ask('trip_plan', { to: '台中', ...p }, { journeys }))[0].cards.map((c) => c.open.query.card)
  const pass = Array.from({ length: 6 }, () => via(byRail(), true))
  assert.deepEqual(await cards([...pass, via(byRail(), false)]), ['1', '2', '3', '4', '5', '7'])
  assert.deepEqual(await cards([...pass, via(byRail(), false), via(byBus(), false)]), ['1', '2', '3', '4', '8', '7'])
  // 依偏好排時也一樣；本來就列得到的不動
  assert.deepEqual((await cards([...pass, via(byRail({ Fare: { Total: 9999 } }), false)], { prefer: 'cheapest' })).at(-1), '7')
  assert.deepEqual(await cards([via(byRail(), false), ...pass]), ['1', '2', '3', '4', '5', '6'])
})

test('方案：地標不在資料裡就用 LLM 說的車站，並說那是推測的', async () => {
  const lost = (more) => (values) => (values.to ? { journeys: [more] } : { Reason: 'placeNotFound', Missing: 'to' })
  const [r, sent] = await ask('trip_plan', { to: '台中', place: '神秘洞穴' }, lost(byRail()))
  assert.deepEqual([sent.map((x) => x.to), sent[1].toText, r.note.key, r.note.place, r.note.station.StationUID], [['', 'TRA-3300'], undefined, 'guess', '神秘洞穴', 'TRA-3300'])
  // 只列公車時也要說明，公車是到那一站；地標就是那一站時不算推測
  assert.equal((await ask('trip_plan', { to: '台中', place: '神秘洞穴' }, lost(byBus())))[0].note.key, 'guess')
  assert.equal((await ask('trip_plan', { to: '台中', place: '台中車站' }, lost(byRail())))[0].note, null)
})

test('方案：不確定分兩級，公車照班次資料推估的只註明預估，其他的才用紅字', () => {
  const level = (why) => { const d = doubtOf({ Uncertain: why }); return d.unsure ? 'red' : d.estimate ? 'note' : '' }
  assert.deepEqual([[], undefined, ['busEstimate'], ['bus'], ['busEstimate', 'distance'], ['bus', 'busEstimate'], ['train']].map(level), ['', '', 'note', 'red', 'red', 'red', 'red'])
})

test('方案：沒有方案時說原因，名稱是找不到的那一端；查詢失敗往外丟', async () => {
  const error = async (p, data, o) => (await ask('trip_plan', p, data, o))[0].error
  assert.deepEqual(await error({ to: '台中' }, { Reason: 'noPlan' }, { position: { lat: 25.01, lon: 121.01 } }), { key: 'noPlan', name: '台中', km: 10 })
  // 附近連一站都沒有：是離得太遠
  assert.equal((await error({ to: '台中' }, { Reason: 'noPlan' }, { position: { lat: 23.2, lon: 119.4 } })).key, 'tooFar')
  // 起訖之間沒有陸路（離島）；用戶人在離任何車站都很遠的地方時照樣說離得太遠
  assert.equal((await error({ from: '台北', to: '台中' }, { Reason: 'noLand' })).key, 'noLand')
  assert.equal((await error({ to: '台中' }, { Reason: 'noLand' }, { position: { lat: 35.68, lon: 139.76 } })).key, 'tooFar')
  assert.equal((await error({ to: '台中', place: '佛光山' }, { Reason: 'noPlan' })).name, '佛光山')
  assert.equal((await error({ from_place: '洞穴', to: '台中' }, { Reason: 'placeNotFound', Missing: 'from' })).name, '洞穴')
  assert.equal((await error({ from: '台北', to: '台中', only: 'hsr' }, { journeys: [byRail()] })).key, 'noPlan')
  await assert.rejects(ask('trip_plan', { to: '台中' }, {}, { trips: async () => Promise.reject(new Error('down')) }), /down/)
})

test('方案：要自己過去十公里以上的不列；附近有站牌時不說離得太遠', async () => {
  const drive = (meters, ...rest) => trip([{ ...walk(meters), Far: true }, ...rest])
  const far = { position: { lat: 23.2, lon: 119.4 } }
  const go = async (data) => (await ask('trip_plan', { to: '台中' }, data, far))[0]
  // 後端沒有距離（Meters 是 null）時，用車站的座標算
  assert.equal((await go({ journeys: [drive(61000, train()), drive(null, train())], From: { StopMeters: null } })).error.key, 'tooFar')
  assert.equal((await go({ journeys: [drive(61000, train())], From: { StopMeters: 120 } })).error.key, 'noPlan')
  const { cards } = await go({ journeys: [drive(61000, train()), drive(7000, busRide())], From: { StopMeters: 7000 } })
  assert.deepEqual(cards.map((c) => c.open.query.card), ['2'], '第幾筆照查到的算')
})

test('地標：接著改去地標時沿用表單的起站與時刻；寫在站名的位置也一樣當成地點查', async () => {
  const sent = async (p, o) => (await ask('trip_plan', p, { journeys: [byRail()] }, o))[1]
  const form = { ...FORM, week: 5, time: '15:00', by: 'arr', extra: 2 }
  const rest = { week: 5, time: '15:00', by: 'arr', extra: 2 }
  assert.deepEqual(await sent({ place: '佛光山' }, { searched: true, form }), [{ from: 'TRA-1000', to: '', toText: '佛光山', ...rest }])
  assert.deepEqual(await sent({ to: '九份' }, { searched: true, form }), [{ from: 'TRA-1000', to: '', toText: '九份', ...rest }])
  assert.deepEqual(await sent({ from: '九份' }, { searched: true, form }), [{ from: '', fromText: '九份', to: 'TRA-7000', ...rest }])
  assert.deepEqual(await sent({ from: '九份', to: '佛光山' }), [{ ...SOON, from: '', fromText: '九份', to: '', toText: '佛光山' }])
  // 真的沒有這個地方
  assert.deepEqual((await ask('trip_plan', { from: '台北', to: '火星' }, { Reason: 'placeNotFound', Missing: 'to' }))[0].error, { key: 'placeNotFound', name: '火星', km: 10 })
})

test('只填表單、看一段時段：直接開旅程；地標看時段時先定下是哪一個地方', async () => {
  const [r, none] = await ask('trip_plan', { from: '台北', to: '左營', to_system: '高鐵', place: '佛光山', submit: false }, {})
  const v = r.effects.find((e) => e.type === 'railForm').values
  assert.deepEqual([planHref(r.effects), v.from, v.to, v.toText, none, r.cards], ['/', 'TRA-1000', '', '佛光山', [], undefined])
  const [from] = await ask('trip_plan', { from: '九份', to: '台中', submit: false }, {})
  assert.deepEqual([from.effects[0].values.fromText, from.effects[0].values.to], ['九份', 'TRA-3300'])
  const range = { mode: 'research', time: '08:00', end: '10:00' }
  const query = { w: '3', m: 'research', startTime: '08:00', endTime: '10:00' }
  const [w, one] = await ask('trip_plan', { from: '台北', place: '佛光山', ...range }, { To: { StationUID: 'BUS-KHH-1' } })
  assert.deepEqual([route(w), one.length], [{ type: 'route', path: '/', query: { a: 'TRA-1000', b: 'BUS-KHH-1', tb: '佛光山', ...query } }, 1])
  const [x, zero] = await ask('trip_plan', { from: '台北', to: '台中', ...range, only: 'rail' }, {})
  assert.deepEqual([route(x).path, route(x).query, zero], ['/', { a: 'TRA-1000', b: 'TRA-3300', ...query, use: 'rail' }, []])
})

test('沒說起點：先問能不能用目前的位置，不拿表單的預設站去查', async () => {
  const never = { position: null, trips: async () => assert.fail('不該查') }
  const wants = async (params, o = {}) => (await planStep(step('trip_plan', params), env({ ...never, ...o }))).ask
  assert.deepEqual(await wants({ to: '台中', time: '09:00' }), { key: 'locate', step: step('trip_plan', { to: '台中', time: '09:00', from: '@here' }) })
  assert.equal((await wants({ place: '佛光山' })).step.method, 'trip_plan')
  // 起站是用戶在表單選過的就用那一站
  const data = { journeys: [byRail()] }
  assert.deepEqual((await ask('trip_plan', { place: '佛光山' }, data, { position: null, fromChosen: true }))[1], [{ ...SOON, from: FORM.from, to: '', toText: '佛光山' }])
  // 只要填表單：照填，不必有起點
  assert.equal(await wants({ to: '台中', submit: false }), undefined)
  assert.equal(await wants({ place: '佛光山', submit: false }), undefined)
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
    await assert.rejects(api.trips({ to: 'X1' }), (e) => e.code === 50324)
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
  assert.deepEqual(savedStep(step('rail_search', { from: '台北', to: '台中', submit: true })), step('trip_plan', { from: '台北', to: '台中', submit: true }))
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
  assert.ok(text.includes('今天 2026-12-24（四 Thu）、明天 2026-12-25（五 Fri）、後天 2026-12-26（六 Sat）、2026-12-27（日 Sun）'))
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
  // 中英夾雜看句子主體：有中文的語法用字是中文，漢字只是站名時是外文
  assert.equal(of('明天 morning 從 Taoyuan HSR station 去 Hsinchu Science Park，要最快的'), '繁體中文')
  assert.equal(of('明天 morning 从 Taoyuan HSR station 去 Hsinchu Science Park，要最快的'), '簡體中文')
  assert.match(of('How to get to 台中 from 台北 tomorrow 9am'), /拉丁/)
  assert.equal(of('台北到 Kaohsiung 怎麼搭'), '繁體中文')
  assert.equal(of('OK', { lang: 'en' }), '英文')
  assert.equal(of('OK', { lang: 'zh-TW' }, [{ role: 'user', text: '타이베이' }]), '韓文')
  assert.equal(of('我現在的座標位置是', { auto: true, lang: 'ja' }), '日文')
})

test('回應：繁體回話換掉夾雜的簡體字，指令最多四個', () => {
  const r = replyOf({ reply_chat: ' 从这里到那里，里程 ', data: { steps: ['壞的', ...Array(6).fill({ method: 'x' })] } }, '繁體中文')
  assert.equal(r.reply, '從這裡到那裡，里程')
  assert.equal(r.data.steps.length, 4)
  assert.equal(replyOf({ reply_chat: '台湾の国鉄、实际の转车を查询します' }, '日文').reply, '台湾の国鉄、実際の転車を查詢します')
  assert.equal(replyOf({ reply_chat: '運賃は1,387円、NT$ 265円です' }, '日文').reply, '運賃はNT$1,387、NT$265です')
  assert.equal(replyOf({ reply_chat: '487円程度、30円50円、大人487円です' }, '日文').reply, 'NT$487程度、NT$30NT$50、大人NT$487です')
  assert.equal(replyOf({ reply_chat: 'R14円山駅で降り、R14 円山と14円山も同じ' }, '日文').reply, 'R14円山駅で降り、R14 円山と14円山も同じ')
  assert.equal(replyOf({ reply_chat: 'R14원산역까지 25원' }, '韓文').reply, 'R14원산역까지 NT$25')
  assert.equal(replyOf({ reply_chat: '台中县の驿、两方、处理、药局、樱、天气' }, '日文').reply, '台中県の駅、両方、処理、薬局、桜、天気')
  assert.equal(replyOf({ reply_chat: '从这里' }, '簡體中文').reply, '从这里')
  assert.deepEqual(replyOf({}, '繁體中文'), { reply: '', needMore: false, data: { steps: [] } })
})

test('前後端兩份對照表相同（context.js、ai.php）', () => {
  const php = readFileSync(new URL('../../../server/libs/txapi/ai/ai.php', import.meta.url), 'utf8')
  const str = (name) => php.match(new RegExp(`const ${name} = '(.*?)';`))[1]
  assert.equal(HANS, str('AI_HANS_CHARS'))
  assert.equal(HANT, str('AI_HANT_CHARS'))
  assert.deepEqual([JA_SAME, JA_HANS, JA_KANJI], [str('AI_JA_SAME'), str('AI_JA_HANS'), str('AI_JA_KANJI')])
  assert.equal([...JA_HANS].length, [...JA_KANJI].length)
  assert.equal([...HANS].length, [...HANT].length)
  assert.equal(CHINESE_BODY.source, php.match(/const AI_CHINESE_BODY = '\/(.*?)\/u';/)[1])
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

test('經由站：指令整理成最多三個，看不懂的丟掉；空陣列是不要經由', () => {
  const via = (v) => normalizeSteps([step('trip_plan', { to: '台中', via: v })])[0].params.via
  assert.deepEqual(via([{ name: '苗栗', system: '高鐵', area: { MIA: 1, XX: 1 }, evil: 1 }, '大慶', { system: '台鐵' }, 3.5, { place: '九份' }]), [{ name: '苗栗', system: '高鐵', area: { MIA: 1 } }, { name: '大慶' }, { name: '3.5' }])
  assert.deepEqual([via([]), via(null), via([{}])], [[], undefined, undefined])
})

test('經由站：新的查詢列小卡，接著改時沿用、改掉、拿掉，回程順序反過來', async () => {
  const data = { journeys: [byRail()] }
  const VIA = [{ name: '台中', system: '高鐵' }, { place: '九份', area: { NWT: 1 } }]
  const [r, sent] = await ask('trip_plan', { from: '台北', to: '左營', via: VIA }, { ...data, Vias: [{ StationUID: 'THSR-1040' }, { StationUID: 'BUS-NWT-1' }] })
  assert.deepEqual([sent[0].vias, sent[0].via1, sent[0].via2, sent[0].via2Text], [2, 'THSR-1040', undefined, '九份'])
  assert.deepEqual([r.cards[0].open.query.v1, r.cards[0].open.query.v2, r.cards[0].open.query.tv2], ['THSR-1040', 'BUS-NWT-1', '九份'])
  assert.equal(askedRow(r.asked, (u) => STATIONS.find((s) => s.StationUID === u)?.StationName.Zh_tw), '查詢條件：臺北 → 左營，經由 台中、九份')
  const next = async (p) => (await ask('trip_plan', p, data, { planned: r.asked }))[1][0]
  const same = await next({ time: '15:00' })
  assert.deepEqual([same.via1, same.via2], ['THSR-1040', 'BUS-NWT-1'])
  const back = await next({ from: '左營', to: '台北' })
  assert.deepEqual([back.from, back.to, back.via1, back.via2], ['THSR-1070', 'TRA-1000', 'BUS-NWT-1', 'THSR-1040'])
  assert.equal((await next({ via: [] })).vias, undefined)
  assert.equal((await next({ from: '花蓮', to: '台中' })).vias, undefined)
})

test('經由站：畫面上的查詢接著改；回到起點、軌道運輸頁也可以；國道客運幹線不能一起用', async () => {
  const go = async (params, form = {}) => planHref((await planStep(step('trip_plan', params), home(form))).effects)
  const V = { vias: 2, via1: 'TRA-7000', via2: 'THSR-1040' }
  assert.equal(await go({ via: [{ name: '花蓮' }] }), '/?a=TRA-1000&b=TRA-3300&w=5&v1=TRA-7000&time=09%3A00')
  assert.equal(await go({ time: '15:00' }, V), '/?a=TRA-1000&b=TRA-3300&w=5&v1=TRA-7000&v2=THSR-1040&time=15%3A00')
  assert.equal(await go({ from: '台中', to: '台北' }, V), '/?a=TRA-3300&b=TRA-1000&w=5&v1=THSR-1040&v2=TRA-7000&time=09%3A00')
  assert.equal(await go({ via: [] }, V), '/?a=TRA-1000&b=TRA-3300&w=5&time=09%3A00')
  assert.equal(await go({ to: '台北' }, V), '/?a=TRA-1000&b=TRA-1000&w=5&v1=TRA-7000&v2=THSR-1040&time=09%3A00')
  assert.equal(await go({ only: 'coach' }, V), '/?a=TRA-1000&b=TRA-3300&w=5&v1=TRA-7000&v2=THSR-1040&time=09%3A00&use=bus')
  assert.equal(await go({ via: [{ name: '花蓮' }] }, { trunk: 'coach' }), '/?a=TRA-1000&b=TRA-3300&w=5&v1=TRA-7000&time=09%3A00')
  const rail = await planStep(step('trip_plan', { via: [{ name: '花蓮' }] }), env({ searched: true, form: { ...FORM, to: 'TRA-3300' } }))
  assert.equal(planHref(rail.effects), '/search?a=TRA-1000&b=TRA-3300&w=3&v1=TRA-7000&time=10%3A05')
  assert.equal(buildState({ page: 'home', lang: 'ja', browserLang: '', form: { ...FORM, ...V }, searched: true, journeys: [], stationZh: (u) => u, bus: {}, now: NOW }).rail_via, 'TRA-7000、THSR-1040')
})
