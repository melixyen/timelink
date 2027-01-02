/** 分享一個方案：網址的 j、on 怎麼寫、打開時怎麼找回來 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { nearRoute } from '../../src/utils/nearTrip.js'
import { addDays, findShared, isoDate, parseDate, parseShareKey, shareKey, shareSeeds } from '../../src/utils/shareTrip.js'

const plan = (dep, arr, route = 'TRA-1000.TRA-WL.TRA-4400') => ({ DepartureTime: dep, ArrivalTime: arr, route })

test('j 記出發、抵達與走法，換了位置還是找得到同一個', () => {
  const a = plan('09:27', '11:30')
  const list = [plan('09:27', '11:30', 'X.Y.Z'), plan('08:00', '10:00'), a]
  assert.match(shareKey(a), /^0927-1130-[0-9a-z]+$/)
  assert.deepEqual(findShared(list, shareKey(a)), { index: 2, exact: true, time: '09:27' })
})

test('那一班沒有了：同一種走法裡出發最接近的，跨半夜也算得對', () => {
  const list = [plan('09:30', '11:00', 'X.Y.Z'), plan('08:00', '10:00'), plan('10:00', '12:00'), plan('23:55', '01:00')]
  assert.deepEqual(findShared(list, shareKey(plan('09:27', '11:30'))), { index: 2, exact: false, time: '09:27' })
  assert.equal(findShared(list, shareKey(plan('00:05', '01:10'))).index, 3)
})

test('走法也沒有是 -1；沒有方案是 -1；寫錯是 null', () => {
  const j = shareKey(plan('09:27', '11:30'))
  assert.equal(findShared([plan('09:27', '11:30', 'X.Y.Z')], j).index, -1)
  assert.equal(findShared([], j).index, -1)
  assert.deepEqual([undefined, '', '3', '0927-1130', '0927-1130-<b>'].map((x) => findShared([], x)), [null, null, null, null, null])
  assert.equal(parseShareKey('0927-1130-abc').dep, 567)
})

test('日期用當地時間，寫錯的不認', () => {
  assert.equal(isoDate(parseDate('2026-12-31')), '2026-12-31')
  assert.equal(isoDate(addDays(parseDate('2026-12-31'), 7)), '2027-01-07')
  assert.deepEqual(['2026-02-30', '2026-1-1', 'x', undefined].map(parseDate), [null, null, null, null])
})

test('分享換過的前後班：走法相同、車種不同的卡片各找一次，接近的先', () => {
  const way = 'TRA-4400.TRA.TRA-4220'
  const ride = (dep, arr, Class) => ({ ...plan(dep, arr, way), Legs: [{ Type: 'ride', From: { StationUID: 'TRA-4400' }, Class }] })
  // 10:44 的區間車是從 10:08 那張換過去的；10:33 的自強比較接近，可是往前後找只會找到自強
  const list = [ride('10:33', '11:02', 'express'), ride('10:08', '11:10', 'local'), ride('11:30', '12:30', 'local'), plan('10:40', '11:00', 'X.Y.Z')]
  const key = shareKey(plan('10:44', '11:46', way))
  assert.deepEqual(shareSeeds(list, key, nearRoute), [0, 1])
  assert.deepEqual(shareSeeds(list, shareKey(plan('11:00', '12:00', way)), nearRoute), [0, 2])
  assert.deepEqual([shareSeeds([], key, nearRoute), shareSeeds(list, 'x', nearRoute)], [[], []])
})
