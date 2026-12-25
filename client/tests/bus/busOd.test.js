/**
 * utils/busOd.js（公車起訖查詢）回歸測試：端點寫法、API 參數、路線頁網址、票價與營運時段文字、快速排序、圖表區段
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import {
  formatOdEnd, odChartBlocks, odFareTotal, odKey, odLegFare, odLegRoute, odPartRoute, odParams, odRouteText, odServiceText, parseOdEnd, sortOdJourneys,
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

test('odPartRoute：整個方案 → 起訖查詢頁，用第一段上車、最後一段下車的站位；沒有站位代碼的用站牌', () => {
  const at = (Scope, StationID, StopUID) => ({ Scope, StationID, StopUID })
  const legs = [{ Type: 'walk' }, { Type: 'ride', From: at('THB', '121911', 'THB1'), To: at('THB', '5', 'THB2') }, { Type: 'ride', From: at('NWT', '6', 'NWT3'), To: at('NWT', '0', 'NWT4') }, { Type: 'walk' }]
  const { path, query } = odPartRoute({ Legs: legs })
  assert.deepEqual([path, query], ['/bus', { m: 'od', from: 's:THB:121911', to: 'p:NWT4' }])
  assert.ok(odParams(query.from, query.to))
})
