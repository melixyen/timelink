/** 首頁旅程的純函式：起訖代碼（utils/tripEnd.js）、路由字串的公車段（utils/routeCode.js）、公車段的顏色（utils/busLeg.js）、常用路線（composables/useSavedRoutes.js）。不連網路 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { createSaved } from '@/composables/useSavedRoutes'
import { BUS_COLOR, busLegColor, busLineColor, isBusLeg } from '@/utils/busLeg'
import { mergeStops, odCodes, parseOdEnd, stopSpec } from '@/utils/busOd'
import { busLine, parseRouteCode } from '@/utils/routeCode'
import { busStationCode, geoCode, isRailEnd, parseEnd, parseTrunk, parseUse, placeCode, searchable, stationsNear, tooShortForStops, tripCodes, trunkAfter, useText } from '@/utils/tripEnd'

test('起訖代碼：和後端 trips.php 的 appTripsEndCode 同樣的規則', () => {
  assert.deepEqual(parseEnd('TRA-1000'), { kind: 'rail', uid: 'TRA-1000' })
  assert.deepEqual(parseEnd('STOP-TPE12345'), { kind: 'stop', stop: 'TPE12345' })
  assert.deepEqual(parseEnd('BUS-TPE-2219'), { kind: 'station', scope: 'TPE', station: '2219' })
  assert.deepEqual(parseEnd('BUS-TPE-1793-TPE-1000079-NWT-50041'), { kind: 'station', scope: 'TPE', station: '1793', more: [{ scope: 'TPE', station: '1000079' }, { scope: 'NWT', station: '50041' }] })
  assert.deepEqual(['BUS-TPE-1793-NWT', 'BUS-TPE-1793-NWT-0', 'BUS-TPE-1793-50041'].map(parseEnd), [null, null, null])
  assert.deepEqual(parseEnd('GEO-2504780-12151700'), { kind: 'geo', lat: 25.0478, lon: 121.517 })
  assert.deepEqual(['', null, 'STOP-1', 'BUS-TPE-0', 'BUS-TPE', 'GEO-25-121', '台北', '<b>'].map(parseEnd), Array(8).fill(null))
  assert.deepEqual([isRailEnd('THSR-1000'), isRailEnd('STOP-TPE1'), isRailEnd('')], [true, false, false])
})

test('座標與站位的代碼', () => {
  assert.equal(geoCode(25.0478, 121.517), 'GEO-2504780-12151700')
  assert.equal(geoCode('25.0136', '121.4628'), 'GEO-2501360-12146280')
  assert.equal(busStationCode({ Scope: 'TPE', StationID: '2219', StopUIDs: ['TPE1'] }), 'BUS-TPE-2219')
  assert.equal(busStationCode({ Scope: 'TPE', StationID: '0', StopUIDs: ['TPE1'] }), 'STOP-TPE1')
})

test('附近的車站：半徑以內、近的在前，沒有座標的略過', () => {
  const at = (id, Lat, Lon) => ({ StationUID: id, Position: { Lat, Lon } })
  const list = stationsNear([at('far', 25.06, 121.517), at('b', 25.05, 121.517), at('a', 25.048, 121.517), { StationUID: 'none' }], 25.0478, 121.517, 400)
  assert.deepEqual(list.map((x) => x.station.StationUID), ['a', 'b'])
  assert.ok(list[0].meters >= 21 && list[0].meters <= 23)
})

test('選用的交通工具：都用時網址不寫，寫錯當成都用', () => {
  assert.deepEqual([useText({ rail: true, bus: true }), useText({ rail: true, bus: false }), useText({ rail: false, bus: true })], ['', 'rail', 'bus'])
  assert.deepEqual(['', 'rail', 'bus', 'rail,bus', 'boat'].map(parseUse), [
    { rail: true, bus: true }, { rail: true, bus: false }, { rail: false, bus: true }, { rail: true, bus: true }, { rail: true, bus: true },
  ])
})

test('國道客運幹線的切換：網址寫錯當成沒有；換了地方不留，對調時還是看國道客運', () => {
  assert.deepEqual(['coach', 'THB1728', 'TPE-1', '', undefined, 'thb1728', 'coach;', `THB${'1'.repeat(38)}`].map(parseTrunk), ['coach', 'THB1728', 'TPE-1', '', '', '', '', ''])
  const form = { from: 'TRA-1000', to: '', fromText: '', toText: '逢甲' }
  assert.equal(trunkAfter('THB1728', form, { ...form }), 'THB1728')
  assert.equal(trunkAfter('THB1728', null, form), 'THB1728')
  assert.equal(trunkAfter('THB1728', form, { ...form, toText: '西屯' }), '')
  assert.equal(trunkAfter('THB1728', form, { from: '', to: 'TRA-1000', fromText: '逢甲', toText: '' }), 'coach')
  assert.equal(trunkAfter('', form, { ...form, toText: '西屯' }), '')
})

test('路由字串：鐵路接公車', () => {
  const r = parseRouteCode('TRA-1000.TRA.local.TRA-0980.walk-7.STOP-THB1.INTERCITY-THB1088.STOP-THB2.walk.STOP-NWT3.CITY-NWT16111.sub-NWT161110-0-1.STOP-NWT4')
  assert.equal(r.ok, true)
  assert.deepEqual(r.legs.map((l) => (l.bus ? l.bus.route : l.type)), ['ride', 'walk', 'THB1088', 'walk', 'NWT16111'])
  assert.deepEqual(r.legs[4].bus, { kind: 'city', route: 'NWT16111', sub: 'NWT161110', dir: 0, variant: 1 })
  assert.deepEqual(['CITY-TPE1', 'INTERCITY-THB1', 'TRA', 'TRTC-BL'].map((x) => busLine(x)?.kind), ['city', 'intercity', undefined, undefined])
  assert.deepEqual(['STOP-A.CITY-TPE1.local.STOP-B', 'TRA-1000.sub-A-0.TRA-1001'].map((x) => parseRouteCode(x).ok), [false, false])
})

test('公車段的顏色：市區公車與公路客運', () => {
  assert.deepEqual([busLegColor({ Scope: 'TPE' }), busLegColor({ Scope: 'THB' }), busLineColor('INTERCITY-THB1'), busLineColor('TRA')], [BUS_COLOR.city, BUS_COLOR.intercity, BUS_COLOR.intercity, ''])
  assert.deepEqual([{ Type: 'ride', Mode: 'bus' }, { Type: 'ride' }, { Type: 'walk' }, null].map(isBusLeg), [true, false, false, false])
})

test('常用路線：有代碼的比代碼，只有文字的比文字', () => {
  const s = createSaved('t.fav', 't.recent')
  const a = { from: 'TRA-1000', to: '', fromText: '', toText: '九份' }
  s.toggleFav(a)
  assert.equal(s.isFav({ ...a, fromText: 'Taipei' }), true)
  assert.equal(s.isFav({ ...a, toText: '金瓜石' }), false)
  s.addRecent(a)
  s.addRecent({ from: 'TRA-1000', to: 'TRA-3300' })
  s.addRecent({ from: 'TRA-1000', to: 'TRA-1000' }) // 起訖相同不記
  s.addRecent({ from: 'TRA-1000', to: '', toText: '' }) // 沒填完不記
  assert.equal(s.recents.value.length, 2)
  assert.deepEqual(s.recentOnly.value, [{ from: 'TRA-1000', to: 'TRA-3300' }])
  s.toggleFav(a)
  assert.equal(s.favs.value.length, 0)
})

test('打字的候選：中文一個字、英文數字兩個字開始找；還沒選字的注音不算', () => {
  assert.deepEqual(['板', 'ta', 'G5', ' 台北 '].map(searchable), ['板', 'ta', 'G5', '台北'])
  assert.deepEqual(['', ' ', 't', '1', 'ㄅㄢ'].map(searchable), ['', '', '', '', ''])
  assert.equal(searchable('板ㄑㄧㄠ'), '板')
})

test('記住站牌縣市用的代碼：旅程和公車客運兩種寫法指到同一個', () => {
  const g = { Scope: 'NWT', StationID: '60077', StopUIDs: ['NWT1'] }
  assert.equal(tripCodes.stop(g), 'BUS-NWT-60077')
  assert.equal(placeCode(parseOdEnd('s:NWT:60077')), tripCodes.stop(g))
  assert.equal(placeCode(parseOdEnd('p:TTT77')), tripCodes.stop({ Scope: 'TTT', StationID: '0', StopUIDs: ['TTT77'] }))
  assert.equal(placeCode(tripCodes.parse('BUS-NWT-60077')), 'BUS-NWT-60077')
  assert.equal(tripCodes.point(25.0143, 121.4638), 'GEO-2501430-12146380')
  // 目前位置分頁選的範圍：寫在代碼後面，讀得回來；公車客運的起訖寫在 g: 的第三段
  assert.equal(tripCodes.point(25.0143, 121.4638, 250), 'GEO-2501430-12146380-250')
  assert.deepEqual(parseEnd('GEO-2501430-12146380-250'), { kind: 'geo', lat: 25.0143, lon: 121.4638, r: 250 })
  assert.equal(odCodes.point(25.0143, 121.4638, 250), 'g:25.01430,121.46380,250')
  assert.equal(odCodes.point(25.0143, 121.4638), 'g:25.01430,121.46380,300')
})

test('從清單選站牌：併成一筆的站位全部寫進代碼，和公車客運的起訖同一套；遠的、別的縣市的同名站牌不會進來', () => {
  const at = (Scope, StationID, Lat, Lon, name = '龍山寺') => ({ Scope, StationID, StationName: { Zh_tw: name }, StopUIDs: [`${Scope}${StationID}`], Position: { Lat, Lon } })
  // 第二個 50 公尺（後端自己帶得到，不必寫）、第三個 200 公尺、第四個 400 公尺、第五個在別的縣市
  const list = mergeStops([at('TPE', '1', 25, 121.5), at('TPE', '2', 25.00045, 121.5), at('NWT', '3', 25.0018, 121.5), at('TPE', '4', 25.0036, 121.5), at('TNN', '5', 23, 120.2)])
  assert.deepEqual(list.map(tripCodes.stop), ['BUS-TPE-1-NWT-3', 'BUS-TPE-4', 'BUS-TNN-5'])
  assert.equal(stopSpec(list[0]), 's:TPE:1,NWT:3')
  // 記縣市、判斷站牌種類用第一個
  assert.equal(placeCode(parseEnd('BUS-TPE-1-NWT-3')), 'BUS-TPE-1')
  // 沒有站位代碼的用站牌代碼
  assert.equal(tripCodes.stop({ Scope: 'TTT', StationID: '0', StopUIDs: ['TTT77'] }), 'STOP-TTT77')
})

test('公車站牌至少兩個字才找：空白、打到一半的注音不算', () => {
  assert.deepEqual(['板', 'a', '1', ' 板 ', '板ㄑㄧㄠ', '𠮷'].map(tooShortForStops), [true, true, true, true, true, true])
  assert.deepEqual(['板橋', 'st', '1號', '板 橋', '台北車站'].map(tooShortForStops), [false, false, false, false, false])
  assert.deepEqual(['', ' ', 'ㄅㄢ', undefined].map(tooShortForStops), [false, false, false, false], '沒有打字不算太短')
})
