/** 前一班、後一班：查哪一段時間、查到的怎麼接 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { moreWindow, moveMinutes, nearRoute, nearTrips, nearWindow, windowParams } from '../../src/utils/nearTrip.js'

const j = (dep, arr) => ({ DepartureMinute: dep, ArrivalMinute: arr })
const times = (list) => list.map((x) => [x.DepartureMinute, x.ArrivalMinute])

test('後一班看出發、前一班看抵達，不超過營運日的頭尾', () => {
  assert.deepEqual(nearWindow(1, { dep: 567, arr: 690 }, 180), { by: 'dep', from: 568, to: 747 })
  assert.deepEqual(nearWindow(-1, { dep: 567, arr: 690 }, 180), { by: 'arr', from: 510, to: 689 })
  // 27:00 出發：只查到 27:59
  assert.deepEqual(nearWindow(1, { dep: 1620, arr: 1650 }, 180), { by: 'dep', from: 1621, to: 1679 })
  assert.equal(nearWindow(1, { dep: 1679, arr: 1700 }, 180), null)
  // 04:10 出發、04:20 到
  assert.deepEqual(nearWindow(-1, { dep: 250, arr: 260 }, 180), { by: 'arr', from: 240, to: 259 })
})

test('沒查到就再往外找，直到營運日的頭尾', () => {
  const walk = (d, edge) => {
    const out = []
    for (let w = nearWindow(d, edge, 180); w; w = moreWindow(d, w, edge, 180)) out.push([w.from, w.to])
    return out
  }
  const late = walk(1, { dep: 1200, arr: 1260 })
  assert.deepEqual([late[0], late.at(-1)], [[1201, 1380], [1561, 1679]])
  const early = walk(-1, { dep: 600, arr: 700 })
  assert.deepEqual([early[0], early.at(-1)], [[520, 699], [240, 339]])
  // 過夜的客運：抵達在下一個營運日，一段時間不跨 04:00
  assert.deepEqual(walk(-1, { dep: 1400, arr: 1750 })[0], [1680, 1749])
})

test('時段換成 API 參數：半夜算前一個營運日，星期跟著換', () => {
  assert.deepEqual(windowParams({ by: 'dep', from: 568, to: 747 }, 4), { by: 'dep', week: 4, start: '09:28', end: '12:27', day: 0 })
  assert.deepEqual(windowParams({ by: 'dep', from: 1501, to: 1679 }, 4), { by: 'dep', week: 4, start: '25:01', end: '27:59', day: 0 })
  assert.deepEqual(windowParams({ by: 'arr', from: 30, to: 60 }, 0), { by: 'arr', week: 6, start: '24:30', end: '25:00', day: -1 })
})

test('接上去：到達一樣的跳過，抵達相同留最晚出發的，早出發晚到的不列', () => {
  const edge = j(567, 690)
  assert.deepEqual(times(nearTrips([j(572, 690), j(577, 700), j(580, 700), j(585, 730), j(590, 720)], edge, 1)), [[580, 700], [590, 720]])
  assert.deepEqual(times(nearTrips([j(560, 690), j(540, 660), j(545, 660), j(500, 670), j(480, 600)], edge, -1)), [[480, 600], [545, 660]])
  assert.deepEqual(nearTrips([j(567, 690), j(570, 690)], edge, 1), [])
})

test('分鐘換起點：只動出發、抵達，不動原本的物件', () => {
  const a = { DepartureMinute: 10, TravelMinutes: 5, Legs: [{ ArrivalMinute: 15, Minutes: 3 }] }
  assert.deepEqual(moveMinutes(a, 1440), { DepartureMinute: 1450, TravelMinutes: 5, Legs: [{ ArrivalMinute: 1455, Minutes: 3 }] })
  assert.equal(a.DepartureMinute, 10)
  assert.equal(moveMinutes(a, 0), a)
})

test('路由字串：補上這一班的車種，公車不鎖子路線', () => {
  const ride = (from, Class) => ({ Type: 'ride', From: { StationUID: from }, Class })
  assert.equal(nearRoute({ route: 'TRA-1000.TRA.TRA-1020.walk.THSR-1010.THSR.THSR-1070.walk.KRTC-R16.KRTC-R.KRTC-R11', Legs: [ride('TRA-1000', 'local'), ride('THSR-1010', 'express'), ride('KRTC-R16')] }),
    'TRA-1000.TRA.local.TRA-1020.walk.THSR-1010.THSR.express.THSR-1070.walk.KRTC-R16.KRTC-R.KRTC-R11')
  // 已經寫了的不重複；中途站沒換車（併成一段）的不補
  assert.equal(nearRoute({ route: 'TRA-1.TRA.local.TRA-2.TRA.TRA-3', Legs: [ride('TRA-1', 'local')] }), 'TRA-1.TRA.local.TRA-2.TRA.TRA-3')
  assert.equal(nearRoute({ route: 'TRA-1000.walk-3.STOP-THB1.INTERCITY-THB7513.sub-THB7513A1-0.STOP-THB2', Legs: [] }), 'TRA-1000.walk-3.STOP-THB1.INTERCITY-THB7513.STOP-THB2')
})
