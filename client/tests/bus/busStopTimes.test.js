/**
 * 班表「起站發車｜本站」切換（utils/busTimetable.js hasStopTimesAt、atStopTable）與
 * 站牌清單段次緩衝區（utils/busFareZones.js zoneMarks）的回歸測試
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { atStopTable, dayTable, hasStopTimesAt, hourRows, shownMinute, stopSeqIn, tripTimeAt } from '../../src/utils/busTimetable.js'
import { zoneMarks } from '../../src/utils/busFareZones.js'

const stop = (uid, seq, zh) => ({ StopUID: uid, StopSequence: seq, StopName: { Zh_tw: zh || uid } })
// 1 號子路線：S1→S2→S3（S2 有站間時間）；2 號子路線：S1→S3（沒有站間時間）
const detail = {
  Route: { RouteName: { Zh_tw: '99' } },
  SubRoutes: [
    { SubRouteUID: 'R1', Direction: 0, Variant: 0, SubRouteName: { Zh_tw: '99' }, Stops: [stop('S1', 1), stop('S2', 2), stop('S3', 3)] },
    { SubRouteUID: 'R2', Direction: 0, Variant: 0, SubRouteName: { Zh_tw: '99A' }, Stops: [stop('S1', 1), stop('S3', 2)] },
  ],
}
const svc = { ServiceID: 'D', Weeks: [0, 1, 2, 3, 4, 5, 6] }
const trip = (id, dep, off) => ({ TripID: id, DepartureMinute: dep, ServiceID: 'D', OffsetID: off ?? null })
const tt = (has = true) => ({
  HasStopTimes: has,
  Services: [svc],
  OffsetPatterns: { P1: [[1, 0], [2, 10, 12], [3, 25]], P2: [[1, 0], [3, 20]] },
  SubRoutes: [
    { SubRouteUID: 'R1', Direction: 0, Variant: 0, SubRouteName: { Zh_tw: '99' }, HasStopTimes: has,
      Trips: [trip('a', 23 * 60 + 55, 'P1'), trip('b', 6 * 60, 'P1'), trip('c', 7 * 60), trip('e', 12 * 60, 'P1'), trip('f', 18 * 60, 'P1')],
      Frequencies: [] },
    { SubRouteUID: 'R2', Direction: 0, Variant: 0, SubRouteName: { Zh_tw: '99A' }, HasStopTimes: false,
      Trips: [trip('d', 6 * 60 + 30)], Frequencies: [{ StartMinute: 600, EndMinute: 660, ServiceID: 'D', MinHeadwayMins: 10 }] },
  ],
})

test('stopSeqIn、tripTimeAt：站序取第一次出現；沒有那個站序回 null', () => {
  const loop = { Stops: [stop('A', 1), stop('B', 2), stop('A', 3)] }
  assert.equal(stopSeqIn(loop, 'A'), 1)
  assert.equal(stopSeqIn(loop, 'Z'), null)
  const offs = { P1: [[1, 0], [2, 10, 12]] }
  assert.deepEqual(tripTimeAt({ DepartureMinute: 100, OffsetID: 'P1' }, offs, 2), { arr: 110, dep: 112 })
  assert.equal(tripTimeAt({ DepartureMinute: 100, OffsetID: 'P1' }, offs, 3), null)
  assert.equal(tripTimeAt({ DepartureMinute: 100, OffsetID: null }, offs, 2), null)
})

test('hasStopTimesAt：後端旗標＋那站有站間時間才給切換', () => {
  assert.equal(hasStopTimesAt(tt(), detail, 0, 'S2'), true)
  assert.equal(hasStopTimesAt(tt(), detail, 0, 'S3'), true)
  assert.equal(hasStopTimesAt(tt(), detail, 1, 'S2'), false) // 沒有這個方向
  assert.equal(hasStopTimesAt(tt(), detail, 0, 'S9'), false) // 不在路線上
  assert.equal(hasStopTimesAt(tt(false), detail, 0, 'S2'), false) // 後端說沒有
  const old = tt()
  delete old.HasStopTimes // 舊版後端沒有旗標：不給切換
  assert.equal(hasStopTimesAt(old, detail, 0, 'S2'), false)
  // 站間時間沒有那個站序
  const noSeq = tt()
  noSeq.OffsetPatterns = { P1: [[1, 0], [3, 25]] }
  assert.equal(hasStopTimesAt(noSeq, detail, 0, 'S2'), false)
})

test('atStopTable：依本站時刻重排、跨日照營運日排最後；算不出的班次與班距時段另外計數', () => {
  const base = dayTable(tt(), detail, 0, '2026-12-23')
  assert.equal(base.trips.length, 6)
  assert.equal(base.freqs.length, 1)
  const at = atStopTable(base, tt().OffsetPatterns, 'S2')
  assert.deepEqual(at.trips.map((x) => [x.TripID, x.at, x.atArr]), [['b', 372, 370], ['e', 732, 730], ['f', 1092, 1090], ['a', 1447, 1445]])
  assert.equal(at.missing, 2) // c 沒有站間時間、d 的子路線不經過 S2
  assert.equal(at.freqHidden, 1)
  assert.equal(at.freqs.length, 0)
  assert.equal(at.first, '06:12')
  assert.equal(at.last, '00:07')
  assert.equal(at.atStop, 'S2')
  assert.equal(shownMinute(at.trips[0]), 372)
  assert.equal(shownMinute(base.trips[0]), base.trips[0].DepartureMinute)
  const rows = hourRows(at.trips, at.start)
  assert.deepEqual(rows.map((r) => [r.hour, r.night, r.list.length]), [[6, false, 1], [12, false, 1], [18, false, 1], [0, true, 1]])
  // 子路線記號說明只留還有班次的
  assert.ok(base.legend.length === 2)
  assert.deepEqual(at.legend.map((g) => [g.mark, g.n]), [['', 4]])
  // 起站發車的表不受影響
  assert.equal(base.trips[0].at, undefined)
})

test('zoneMarks：對到這組站序才標，起迄站序與站名都要對得上', () => {
  const sub = { SubRouteUID: 'R1', Direction: 0, Stops: [stop('S1', 1, '甲'), stop('S2', 2, '乙'), stop('S3', 3, '丙'), stop('S4', 4, '丁')] }
  const data = {
    SubRoutes: [
      { SubRouteUID: 'R1', Direction: 0, BufferZones: [
        { FromStopSequence: 2, ToStopSequence: 3, FromStopName: '乙', ToStopName: '丙' },
        { FromStopSequence: 4, ToStopSequence: 4, FromStopName: '丁', ToStopName: '丁' },
        { FromStopSequence: 1, ToStopSequence: 9, FromStopName: '甲', ToStopName: '壬' }, // 迄站不在站序上
        { FromStopSequence: 1, ToStopSequence: 2, FromStopName: '錯', ToStopName: '乙' }, // 站名對不上
      ] },
      { SubRouteUID: 'R1', Direction: 1, BufferZones: [{ FromStopSequence: 1, ToStopSequence: 1, FromStopName: '甲', ToStopName: '甲' }] },
    ],
  }
  const { zones, marks } = zoneMarks(data, sub)
  assert.deepEqual(zones.map((z) => [z.from, z.to]), [[1, 2], [3, 3]])
  assert.deepEqual([...marks.entries()], [[1, { start: true, end: false }], [2, { start: false, end: true }], [3, { start: true, end: true }]])
  assert.equal(zoneMarks(data, { ...sub, Direction: 2 }).marks.size, 0)
  assert.equal(zoneMarks(null, sub).marks.size, 0)
  assert.equal(zoneMarks(data, null).marks.size, 0)
})
