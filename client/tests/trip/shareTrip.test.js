/** 分享一個方案：網址的 j、on 怎麼寫、打開時怎麼找回來 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { addDays, findShared, isoDate, parseDate, parseShareKey, shareKey } from '../../src/utils/shareTrip.js'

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
