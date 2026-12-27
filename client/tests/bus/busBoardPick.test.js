/**
 * utils/busBoardPick.js（路線頁選上車站）回歸測試：能不能上車、最近的站、站名篩選、距離顯示
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { canAlight, canBoard, distanceM, distanceParts, filterStops, nearestStops, normName } from '../../src/utils/busBoardPick.js'

const stop = (uid, zh, en, lat, lon, o = {}) => ({ StopUID: uid, StopName: { Zh_tw: zh, En: en }, Position: lat == null ? null : { Lat: lat, Lon: lon }, ...o })
// 臺北車站附近往東一路排過去（每站約 100 公尺），最後一站是終點、第三站只下車、第四站沒有座標
const stops = [
  stop('A', '臺北車站', 'Taipei Main Station', 25.0478, 121.517),
  stop('B', '台大醫院', 'NTU Hospital', 25.0478, 121.518),
  stop('C', '捷運台大醫院站', 'MRT NTU Hospital Sta.', 25.0478, 121.519, { StopBoarding: -1 }),
  stop('D', '公園路', 'Gongyuan Rd.', null, null),
  stop('A', '臺北車站', 'Taipei Main Station', 25.0478, 121.517), // 環狀：同一站再出現一次
  stop('E', '終點站', 'Terminal', 25.0478, 121.521),
]

test('canBoard：終點站、只下車的站不能選，超出範圍也不行', () => {
  assert.deepEqual(
    stops.map((_, i) => canBoard(stops, i)),
    [true, true, false, true, true, false],
  )
  assert.equal(canBoard(stops, -1), false)
  assert.equal(canBoard(stops, 99), false)
  assert.equal(canBoard([], 0), false)
})

test('distanceM：經度差 0.001 度在北緯 25 度約 100 公尺', () => {
  const d = distanceM(25.0478, 121.517, 25.0478, 121.518)
  assert.ok(d > 95 && d < 105, String(d))
  assert.equal(distanceM(25, 121, 25, 121), 0)
})

test('nearestStops：只取能上車、有座標的站，同站只算第一次，依距離排序', () => {
  const r = nearestStops(stops, 25.0478, 121.5181, 5)
  assert.deepEqual(r.map((x) => x.index), [1, 0])
  assert.ok(r[0].meters < 20)
  assert.equal(nearestStops(stops, NaN, 121.5).length, 0)
  assert.equal(nearestStops(stops, 25.0478, 121.517, 1).length, 1)
})

test('filterStops：中英文名、臺台、大小寫與空白都比得到；不能上車的也列出但標 ok=false', () => {
  assert.deepEqual(filterStops(stops, '台北').map((x) => x.index), [0, 4])
  assert.deepEqual(filterStops(stops, 'ntu hos').map((x) => [x.index, x.ok]), [[1, true], [2, false]])
  assert.deepEqual(filterStops(stops, '台大醫院').map((x) => x.index), [1, 2])
  assert.equal(filterStops(stops, '').length, stops.length)
  assert.equal(filterStops(stops, '  ').length, stops.length)
  assert.equal(filterStops(stops, '不存在').length, 0)
  // 目前語系顯示的名稱也比
  assert.deepEqual(filterStops(stops, 'xyz', (s) => (s.StopUID === 'D' ? 'XYZ 路' : '')).map((x) => x.index), [3])
})

test('normName、distanceParts', () => {
  assert.equal(normName(' 臺北 Main '), '台北main')
  assert.deepEqual(distanceParts(4), { unit: 'm', n: 10 })
  assert.deepEqual(distanceParts(356), { unit: 'm', n: 360 })
  assert.deepEqual(distanceParts(999), { unit: 'm', n: 1000 })
  assert.deepEqual(distanceParts(1000), { unit: 'km', n: 1 })
  assert.deepEqual(distanceParts(12345), { unit: 'km', n: 12.3 })
  assert.equal(distanceParts(NaN), null)
})

test('canAlight：起點站、只上車的站不能當下車站；filterStops 可以換成照它判斷', () => {
  const list = [{}, { StopBoarding: 1 }, { StopBoarding: -1 }, {}].map((s, i) => ({ StopUID: String(i), StopName: { Zh_tw: `站${i}` }, ...s }))
  assert.deepEqual(list.map((_, i) => canAlight(list, i)), [false, false, true, true])
  assert.deepEqual(filterStops(list, '', null, canAlight).map((x) => x.ok), [false, false, true, true])
  assert.equal(canAlight(list, 9), false)
})
