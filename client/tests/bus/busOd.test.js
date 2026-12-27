/**
 * utils/busOd.js（公車起訖查詢）回歸測試：端點寫法、API 參數、路線頁網址、票價與營運時段文字、快速排序、圖表區段
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import {
  formatOdEnd, mergeStops, odChartBlocks, odCodes, odFareTotal, odKey, odLegFare, odLegRoute, odParams, odRouteText, odServiceText, parseOdEnd, placeOfStop, sortOdJourneys, stopSpec,
} from '../../src/utils/busOd.js'

test('端點字串：站位、站牌、座標來回轉換', () => {
  assert.deepEqual(parseOdEnd('s:TPE:2219'), { kind: 'station', scope: 'TPE', station: '2219', key: 'TPE:2219' })
  assert.deepEqual(parseOdEnd('s:tpe:2219'), { kind: 'station', scope: 'TPE', station: '2219', key: 'TPE:2219' })
  assert.deepEqual(parseOdEnd('p:TPE16924'), { kind: 'stop', stop: 'TPE16924' })
  assert.deepEqual(parseOdEnd('g:25.04780,121.51700,300'), { kind: 'geo', lat: 25.0478, lon: 121.517, r: 300 })
  assert.deepEqual(parseOdEnd('g:25.0478,121.517'), { kind: 'geo', lat: 25.0478, lon: 121.517, r: 300 })
  for (const bad of ['', 'x', 's:TPE:0', 's:TP:1', 'g:95,121,300', 'g:25,121,0', 'g:25,121,1500', 'p:', null, undefined]) {
    assert.equal(parseOdEnd(bad), null, String(bad))
  }
  for (const s of ['s:TPE:2219', 'p:TPE16924', 'g:25.04780,121.51700,300', 's:THB:25675']) {
    assert.equal(formatOdEnd(parseOdEnd(s)), s)
  }
  assert.equal(formatOdEnd({ kind: 'geo', lat: 25.047812345, lon: 121.5, r: 200.4 }), 'g:25.04781,121.50000,200')
  assert.equal(formatOdEnd(null), '')
})

test('API 參數：三種寫法各對到 from_／to_ 參數，任一端不對回 null', () => {
  assert.deepEqual(odParams('s:TPE:2219', 'p:TPE16924'), { from_station: 'TPE:2219', to_stop: 'TPE16924' })
  assert.deepEqual(odParams('g:25.0478,121.517,500', 's:NWT:1000045', 30), {
    from_lat: '25.04780', from_lon: '121.51700', from_r: '500', to_station: 'NWT:1000045', limit: '30',
  })
  assert.equal(odParams('s:TPE:2219', ''), null)
  assert.equal(odKey('a', 'b', 10), 'a|b|10')
})

test('同名站位併成一筆：選了要把後端從第一個帶不到的也算進去', () => {
  // 捷運西門站的一部分：台北市、新北市各登記一次，另有公路客運；50041 離第一個 190 公尺
  const g = (Scope, StationID, Lat, Lon, name = '捷運西門站') => ({ Scope, StationID, StationName: { Zh_tw: name }, Position: { Lat, Lon }, StopUIDs: [`${Scope}${StationID}`] })
  const list = mergeStops([
    g('TPE', '1793', 25.04173, 121.50829), g('TPE', '1000079', 25.04252, 121.50827), g('NWT', '1793', 25.04173, 121.50829),
    g('NWT', '50041', 25.03999, 121.50788), g('THB', '122741', 25.04243, 121.50822), g('NWT', '9', 25.0417, 121.5083, '西門站'),
    g('NWT', '77', 25.06, 121.5083),
  ])
  assert.deepEqual(list.map((x) => [x.Scope, x.StationID, x.Same.length]), [['TPE', '1793', 4], ['THB', '122741', 1], ['NWT', '9', 1], ['NWT', '77', 1]])
  assert.equal(stopSpec(list[0]), 's:TPE:1793,TPE:1000079,NWT:50041')
  assert.equal(stopSpec(list[1]), 's:THB:122741')
  // 沒有站位代碼的用站牌
  assert.equal(stopSpec({ Scope: 'TNN', StationID: null, StopUIDs: ['TNN5'] }), 'p:TNN5')
  const spec = 's:TPE:1793,NWT:50041'
  assert.deepEqual(parseOdEnd(spec), { kind: 'station', scope: 'TPE', station: '1793', key: 'TPE:1793', more: ['NWT:50041'] })
  assert.equal(formatOdEnd(parseOdEnd(spec)), spec)
  assert.deepEqual(odParams(spec, 's:TPE:2219'), { from_station: 'TPE:1793,NWT:50041', to_station: 'TPE:2219' })
  for (const bad of ['s:TPE:1793,', 's:TPE:1793,x', 's:TPE:1793,NWT:0']) assert.equal(parseOdEnd(bad), null, bad)
})

const leg = (name, o = {}) => ({
  Type: 'ride', RouteUID: 'TPE1', RouteName: { Zh_tw: name }, SubRouteUID: 'TPE10', Direction: 1, Variant: 0, Scope: 'TPE',
  From: { StopUID: 'TPE100' }, To: { StopUID: 'TPE200' }, EstMinutes: 12, FareSegment: 0, ...o,
})
const journey = (o = {}) => ({
  Kind: 'direct', EstMinutes: 20, Stops: 6, Legs: [leg('307')], Fare: { Total: 15, TotalVaries: false, Segments: [{ Legs: [0], Price: 15, Prices: null }] }, ...o,
})

test('乘車段 → 路線頁網址（d、sub、v、hl 上車、to 下車）', () => {
  assert.deepEqual(odLegRoute(leg('307')), {
    path: '/bus/route/TPE1',
    query: { d: '1', sub: 'TPE10', v: '0', hl: 'TPE100', to: 'TPE200' },
  })
})

test('票價：合計、多個票價、查不到、不售票', () => {
  assert.deepEqual(odFareTotal(journey()), { text: '$15', missing: false, varies: false, value: 15 })
  assert.equal(odFareTotal(journey({ Fare: { Total: 230, TotalVaries: true, Segments: [{ Price: 230, Prices: [230, 265] }] } })).text, '$230+')
  assert.deepEqual(odFareTotal(journey({ Fare: { Total: null, Segments: [{ Price: null }] } })), { text: '', missing: true })
  assert.deepEqual(odFareTotal(journey({ Fare: { Total: null, Segments: [] } })), { text: '', missing: false })
  const j = journey({ Fare: { Total: null, Segments: [{ Price: null, Prices: null, NoSale: true }] } })
  assert.deepEqual(odLegFare(j, j.Legs[0]), { price: null, prices: null, noSale: true })
  assert.deepEqual(odLegFare(journey(), { FareSegment: 3 }), { price: null, prices: null, noSale: false })
})

test('營運時段與路線名串', () => {
  assert.equal(odServiceText({ FirstTime: '06:50', LastTime: '17:00' }), '06:50–17:00')
  assert.equal(odServiceText(null), '')
  const j = journey({ Kind: 'transfer', Legs: [leg('218'), { Type: 'walk', Meters: 60, Minutes: 1 }, leg('三峽-捷運台大醫院站')] })
  assert.equal(odRouteText(j), '218 → 三峽-捷運台大醫院站')
})

test('快速排序：預設保留後端順序；最快、最少站數、最便宜（查不到的排最後），同值保持原順序', () => {
  const a = journey({ EstMinutes: 30, Stops: 5, Fare: { Total: null, Segments: [{}] } })
  const b = journey({ EstMinutes: 20, Stops: 9, Fare: { Total: 30, Segments: [{}] } })
  const c = journey({ EstMinutes: 20, Stops: 5, Fare: { Total: 15, Segments: [{}] } })
  assert.deepEqual(sortOdJourneys([a, b, c], 'default'), [a, b, c])
  assert.deepEqual(sortOdJourneys([a, b, c], 'fastest'), [b, c, a])
  assert.deepEqual(sortOdJourneys([a, b, c], 'stops'), [a, c, b])
  assert.deepEqual(sortOdJourneys([a, b, c], 'cheapest'), [c, b, a])
  assert.deepEqual(sortOdJourneys(null, 'fastest'), [])
})

test('圖表區段：乘車段用估計分鐘、步行段用分鐘，至少 1', () => {
  const j = journey({ Legs: [{ Type: 'walk', Meters: 120, Minutes: 2 }, leg('1', { EstMinutes: 0, Scope: 'THB', Service: { Limited: true } })] })
  assert.deepEqual(odChartBlocks(j), [
    { kind: 'walk', minutes: 2, label: '120m' },
    { kind: 'ride', minutes: 1, label: '1', scope: 'THB', limited: true },
  ])
})

test('起訖欄位用的代碼：站牌（併起來的全部寫進去）、只有站牌代碼的、座標', () => {
  assert.equal(odCodes.stop({ Scope: 'NWT', StationID: '60077', StopUIDs: ['NWT1'] }), 's:NWT:60077')
  assert.equal(odCodes.stop({ Scope: 'TTT', StationID: '0', StopUIDs: ['TTT77'] }), 'p:TTT77')
  assert.equal(odCodes.point(25.0143, 121.4638), 'g:25.01430,121.46380,300')
  for (const spec of ['s:NWT:60077', 's:TPE:1793,NWT:50041', 'p:TTT77', 'g:25.01430,121.46380,300']) assert.ok(odCodes.parse(spec), spec)
  // 旅程的代碼在公車客運不算選定
  for (const code of ['TRA-1000', 'BUS-TPE-1793', 'STOP-TPE1', 'GEO-2501430-12146380', '板橋']) assert.equal(odCodes.parse(code), null, code)
})

test('placeOfStop：路線上的一支站牌 → 同一個地方的同名站牌全部算進去，自己排第一個；搜尋結果沒有它時只有這一支', () => {
  const g = (Scope, StationID, stop, Lat, Zh_tw = '捷運西門站') => ({ Scope, StationID, StopUIDs: [stop], StationName: { Zh_tw }, Position: { Lat, Lon: 121.5 } })
  const groups = [g('TPE', '1793', 'TPE1', 25.042), g('NWT', '50041', 'NWT1', 25.044), g('TPE', '9', 'TPE9', 25.2), g('THB', '5', 'THB1', 25.042)]
  assert.equal(stopSpec(placeOfStop(groups, { StopUID: 'NWT1', StationID: '50041' })), 's:NWT:50041,TPE:1793')
  assert.equal(stopSpec(placeOfStop(groups, { StopUID: 'TPE9', StationID: '9' })), 's:TPE:9')
  assert.equal(stopSpec(placeOfStop(groups, { StopUID: 'TPE7', StationID: '7' })), 's:TPE:7')
  assert.equal(stopSpec(placeOfStop(undefined, { StopUID: 'TPE7', StationID: '' })), 'p:TPE7')
})
