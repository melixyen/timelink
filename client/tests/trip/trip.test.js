/** 完整動線頁的純函式：網址參數（utils/trip.js）、把方案攤成時間軸、手動輸入的字認不認得是車站（ai/resolve.js）。不連網路 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { exactStation } from '@/ai/resolve'
import { busStopRows, isTripQuery, tripKey, tripLink, tripParams, tripRows, tripSummary } from '@/utils/trip'

const AT = { Date: '2026-12-29', Time: '09:00', By: 'dep', Day: '2026-12-29' }
const rail = (from, to, dep, arr, o = {}) => ({ Type: 'ride', From: { StationUID: from }, To: { StationUID: to }, DepartureMinute: dep, ArrivalMinute: arr, DepartureSource: 'timetable', ArrivalSource: 'timetable', ...o })
const ride = (n, o = {}) => ({ Type: 'ride', From: { StopUID: `${n}a` }, To: { StopUID: `${n}b` }, RouteName: { Zh_tw: n }, ...o })
const walk = (Minutes, Meters) => ({ Type: 'walk', Minutes, Meters })
const times = (list) => list.map(([DepartureMinute, ArrivalMinute]) => ({ DepartureMinute, ArrivalMinute }))
const none = { Access: '', Bus: null, Minutes: 0, Meters: 0 }
const railCard = (o = {}) => ({ Kind: 'rail', Start: none, Goal: none, RailMinute: 596, DepartureMinute: 596, ArrivalMinute: 719, Journey: { DepartureMinute: 596, Legs: [rail('A', 'B', 596, 719)], Fare: { Total: 205 } }, ...o })
/** 一列寫成一個字串，比對整條時間軸 */
const show = (rows) => rows.map((r) => ({
  end: () => `${r.side}@${r.minute}`, stop: () => `${r.point.StationUID || r.point.StopUID}@${r.minute}${r.est ? '~' : ''}`,
  ride: () => `[${r.mode} ${r.minutes}]`, move: () => `(${[r.walk && `走${r.walk}`, r.wait && `等${r.wait}`, r.meters && `${r.meters}m`, r.far && '自行前往'].filter(Boolean).join(' ')})`,
})[r.kind]())

test('網址參數：只留認得的，陣列取第一個；起訖都有才查', () => {
  assert.deepEqual(tripParams({ from: 'TRA-1000', to_place: ['佛光山', 'x'], n: '2', foo: '1', date: '', no_hsr: 1 }), { from: 'TRA-1000', to_place: '佛光山', no_hsr: '1' })
  assert.deepEqual([{ from: 'A' }, { from: 'A', to_place: 'x' }, { from_lat: '25', to: 'B' }, { from_lat: '25', from_lon: '121', to: 'B' }, {}].map(isTripQuery), [false, true, false, true, false])
  assert.equal(tripKey(tripParams({ to: 'B', from: 'A' })), tripKey(tripParams({ from: 'A', to: 'B' })))
})

test('網址：沒說的日期、時刻換成實際查的；帶第幾個方案', () => {
  assert.deepEqual(tripLink({ from: 'A', to: 'B', time: 'now' }, AT, 2), { path: '/trip', query: { from: 'A', to: 'B', date: '2026-12-29', time: '09:00', by: 'dep', n: '2' } })
  assert.deepEqual(tripLink({ from: 'A', to: 'B' }, { ...AT, Time: 'last' }).query, { from: 'A', to: 'B', date: '2026-12-29', time: 'last', by: 'dep' })
})

test('時間軸：車站到車站，轉乘分步行與候車', () => {
  const legs = [rail('A', 'B', 600, 630), { ...walk(5), From: {}, To: {} }, rail('C', 'D', 640, 660, { ArrivalSource: 'derived' }), rail('D', 'E', 663, 700)]
  assert.deepEqual(show(tripRows(railCard({ RailMinute: 600, Journey: { DepartureMinute: 600, Legs: legs } }), AT)),
    ['A@600', '[rail 30]', 'B@630', '(走5 等5)', 'C@640', '[rail 20]', 'D@660~', '(等3)', 'D@663', '[rail 37]', 'E@700'])
})

test('時間軸：下火車轉公車，走到站牌、等車、下車後走到目的地', () => {
  const Goal = { Access: 'bus', Minutes: 171, Meters: 9000, Bus: { Journey: { Legs: [walk(2, 90), ride('5657'), walk(6, 400)], Fare: { Total: 60 } }, Times: times([[798, 800], [800, 884], [884, 890]]) } }
  const card = railCard({ Goal, ArrivalMinute: 890 })
  const rows = tripRows(card, AT)
  assert.deepEqual(show(rows), ['A@596', '[rail 123]', 'B@719', '(走2 等79 90m)', '5657a@800~', '[bus 84]', '5657b@884~', '(走6 400m)', 'to@890'])
  assert.deepEqual(tripSummary(card, rows), { from: 596, to: 890, estFrom: false, estTo: true, minutes: 294, transfers: 1, total: 265, varies: false })
  // 每一段帶的是 API 給的原始資料，沒有複製或改寫
  assert.equal(rows[1].leg, card.Journey.Legs[0])
  assert.equal(rows[5].leg, Goal.Bus.Journey.Legs[1])
})

test('時間軸：先搭公車再搭火車', () => {
  const Start = { Access: 'bus', Minutes: 50, Meters: 4000, Bus: { Journey: { Legs: [walk(3, 200), ride('1062')], Fare: { Total: null } }, Times: times([[540, 543], [543, 580]]) } }
  const card = railCard({ Start, DepartureMinute: 540 })
  const rows = tripRows(card, AT)
  assert.deepEqual(show(rows), ['from@540', '(走3 200m)', '1062a@543~', '[bus 37]', '1062b@580~', '(等16)', 'A@596', '[rail 123]', 'B@719'])
  assert.equal(tripSummary(card, rows).total, null)
})

test('時間軸：走路到車站、沒有公車要自行前往', () => {
  const card = railCard({ Start: { Access: 'walk', Minutes: 6, Meters: 350, Bus: null }, Goal: { Access: 'ride', Minutes: 20, Meters: 8000, Bus: null }, DepartureMinute: 590, ArrivalMinute: 739 })
  assert.deepEqual(show(tripRows(card, AT)), ['from@590', '(走6 350m)', 'A@596', '[rail 123]', 'B@719', '(走20 8000m 自行前往)', 'to@739'])
})

test('時間軸：第一段先走到旁邊的車站', () => {
  const legs = [{ ...walk(8), From: {}, To: {} }, rail('C', 'D', 640, 660)]
  assert.deepEqual(show(tripRows(railCard({ RailMinute: 640, DepartureMinute: 640, Journey: { DepartureMinute: 640, Legs: legs } }), AT)).slice(0, 3), ['from@632', '(走8)', 'C@640'])
})

test('時間軸：公車方案；班次的營運日和查詢的日期不同天時，換算到查詢的那一天', () => {
  const card = { Kind: 'bus', DepartureMinute: 600, ArrivalMinute: 670, Times: times([[600, 604], [604, 630], [640, 665], [665, 670]]), Journey: { Legs: [walk(4, 300), ride('307'), ride('99'), walk(5, 350)], Fare: { Total: 30, TotalVaries: true } } }
  const rows = tripRows(card, AT)
  assert.deepEqual(show(rows), ['from@600', '(走4 300m)', '307a@604~', '[bus 26]', '307b@630~', '(等10)', '99a@640~', '[bus 25]', '99b@665~', '(走5 350m)', 'to@670'])
  assert.deepEqual([tripSummary(card, rows).transfers, tripSummary(card, rows).varies], [1, true])
  // 末班車：分鐘從隔天 0 時起算，22:00 是 -120
  const late = railCard({ RailMinute: -120, DepartureMinute: -120, Journey: { DepartureMinute: 1320, Legs: [rail('A', 'B', 1320, 1380)] } })
  assert.deepEqual(show(tripRows(late, { ...AT, Day: '2026-12-30' })), ['A@1320', '[rail 60]', 'B@1380'])
})

test('手動輸入：完全是站名（可以寫系統、寫「站」）才當車站，只是包含站名的當地點', () => {
  const st = (StationUID, Zh_tw, En = '') => ({ StationUID, System: StationUID.split('-')[0], StationName: { Zh_tw, En } })
  const list = [st('TRA-1000', '臺北', 'Taipei'), st('TRTC-BL12', '台北車站', 'Taipei Main Station'), st('THSR-1040', '台中', 'Taichung'), st('TRA-3300', '臺中', 'Taichung'), st('TMRT-G17', '高鐵台中站'), st('TRA-3190', '后里')]
  const uid = (s) => exactStation(list, s)?.StationUID || null
  assert.deepEqual(['台中', '高鐵台中', '捷運高鐵台中', '高鐵台中站', '台北', 'taipei', 'TRA-3190', '台中科博館', '台中公園', '九份', '里', ''].map(uid), ['TRA-3300', 'THSR-1040', 'TMRT-G17', 'THSR-1040', 'TRA-1000', 'TRA-1000', 'TRA-3190', null, null, null, null, null])
})

test('公車的站牌列表：同一個子路線、方向、變體，用站序認上下車的站', () => {
  const stop = (StopSequence, StopUID) => ({ StopSequence, StopUID })
  const sub = (o, uids) => ({ SubRouteUID: 'S', Direction: 0, Variant: 0, ...o, Stops: uids.map((u, i) => stop(i + 1, u)) })
  // 環狀：A 在頭尾各出現一次
  const detail = { SubRoutes: [sub({ Direction: 1 }, ['C', 'B', 'A']), sub({ Variant: 1 }, ['A', 'C']), sub({}, ['A', 'B', 'C', 'D', 'A'])] }
  const leg = (from, to, o = {}) => ({ SubRouteUID: 'S', Direction: 0, Variant: 0, From: from, To: to, ...o })
  const mark = (l) => busStopRows(detail, l).map((r) => `${r.stop.StopUID}${r.board ? '上' : r.alight ? '下' : r.inRide ? '=' : ''}`).join(' ')
  assert.equal(mark(leg(stop(2, 'B'), stop(4, 'D'))), 'A B上 C= D下 A')
  assert.equal(mark(leg(stop(3, 'C'), stop(5, 'A'))), 'A B C上 D= A下')
  assert.equal(mark(leg(stop(1, 'C'), stop(3, 'A'), { Direction: 1 })), 'C上 B= A下')
  // 資料更新後站序移動了：用站牌找，下車的站一定在上車之後
  assert.equal(mark(leg(stop(9, 'C'), stop(12, 'A'))), 'A B C上 D= A下')
  assert.deepEqual([busStopRows(detail, leg(stop(1, 'X'), stop(2, 'B'))), busStopRows(detail, leg(stop(1, 'A'), stop(2, 'B'), { Variant: 7 })), busStopRows(null, leg(stop(1, 'A'), stop(2, 'B')))], [[], [], []])
})
