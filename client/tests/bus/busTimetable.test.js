/**
 * utils/busTimetable.js（路線頁班表）回歸測試：日期與星期、服務日判斷（同後端 appBusServiceOn）、
 * 營運日起點、跨日排序、子路線合併與標記、小時分組、每班各站時刻、星期簡寫
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import {
  addDays,
  dayMin,
  dayStartOf,
  dayTable,
  hm,
  hourRows,
  isDate,
  serviceOn,
  specialOn,
  taipeiMinute,
  taipeiToday,
  tripKey,
  tripStops,
  weekOf,
  weekRuns,
} from '../../src/utils/busTimetable.js'

test('臺北時間的今天與分鐘（UTC 16:30 已是臺北隔天 00:30）', () => {
  const now = new Date('2026-12-22T16:30:00Z')
  assert.equal(taipeiToday(now), '2026-12-23')
  assert.equal(taipeiMinute(now), 30)
})

test('日期加減、星期、日期格式', () => {
  assert.equal(addDays('2026-12-31', 1), '2027-01-01')
  assert.equal(addDays('2028-03-01', -1), '2028-02-29')
  assert.equal(weekOf('2026-12-23'), 3) // 星期三
  assert.equal(weekOf('2026-12-27'), 0) // 星期日
  assert.ok(isDate('2026-12-23'))
  assert.ok(!isDate('2026-13-40'))
  assert.ok(!isDate('20261223'))
  assert.ok(!isDate(''))
})

test('hm：分鐘轉 HH:MM，跨日照 00 時寫', () => {
  assert.equal(hm(0), '00:00')
  assert.equal(hm(359), '05:59')
  assert.equal(hm(1440 + 30), '00:30')
  assert.equal(hm(-30), '23:30')
})

test('serviceOn：停駛優先於加開，再看星期', () => {
  const svc = {
    Weeks: [1, 2, 3, 4, 5],
    SpecialDays: [
      { ServiceStatus: 0, Dates: ['2026-12-25'] },
      { ServiceStatus: 1, Dates: ['2026-12-27', '2026-12-25'] },
      { ServiceStatus: 1, DatePeriod: { StartDate: '2027-01-02T00:00:00+08:00', EndDate: '2027-01-03T00:00:00+08:00' } },
    ],
  }
  assert.equal(serviceOn(svc, '2026-12-23'), true) // 星期三
  assert.equal(serviceOn(svc, '2026-12-26'), false) // 星期六
  assert.equal(serviceOn(svc, '2026-12-27'), true) // 星期日加開
  assert.equal(serviceOn(svc, '2026-12-25'), false) // 同一天有停駛和加開：停駛優先
  assert.equal(serviceOn(svc, '2027-01-02'), true) // 期間加開（含起訖）
  assert.equal(serviceOn(svc, '2027-01-03'), true)
  assert.equal(serviceOn(null, '2026-12-23'), false)
  assert.equal(specialOn(svc, '2026-12-25').length, 2)
  assert.equal(specialOn(svc, '2026-12-23').length, 0)
})

test('serviceOn：例假日看國定假日旗標，沒有旗標的用星期日，指定日期仍優先', () => {
  const day = '2026-12-23' // 星期三
  assert.equal(serviceOn({ Weeks: [0, 6], NationalHolidays: null }, day, true), true)
  assert.equal(serviceOn({ Weeks: [1, 2, 3, 4, 5], NationalHolidays: null }, day, true), false)
  assert.equal(serviceOn({ Weeks: [1, 2, 3, 4, 5], NationalHolidays: 1 }, day, true), true)
  assert.equal(serviceOn({ Weeks: [0, 3, 6], NationalHolidays: 0 }, day, true), false)
  assert.equal(serviceOn({ Weeks: [0, 3, 6], NationalHolidays: 0 }, day), true)
  assert.equal(serviceOn({ Weeks: [0], SpecialDays: [{ ServiceStatus: 0, Dates: [day] }] }, day, true), false)
})

test('dayStartOf：最大空檔之後；空檔不到 3 小時從 0 起', () => {
  const day = [1440 + 30]
  for (let m = 360; m <= 1380; m += 60) day.push(m)
  assert.equal(dayStartOf(day), 360) // 00:30 到 06:00 最大空檔
  assert.equal(dayStartOf([360, 420, 1380, 1440 + 30]), 1380) // 07:00 到 23:00 的空檔更大：從 23:00 起
  assert.equal(dayStartOf([0, 120, 240, 360, 480, 600, 720, 840, 960, 1080, 1200, 1320]), 0) // 每 2 小時一班
  assert.equal(dayStartOf([600]), 0)
  assert.equal(dayMin(30, 360), 1470)
  assert.equal(dayMin(400, 360), 400)
})

/** 兩個子路線、兩個服務日的小班表（A 子路線一班跨日，B 子路線只有週末） */
function sample() {
  const tt = {
    Services: [
      { ServiceID: 'WD', Weeks: [1, 2, 3, 4, 5] },
      { ServiceID: 'WE', Weeks: [0, 6] },
    ],
    SubRoutes: [
      {
        SubRouteUID: 'THB1610', SubRouteName: { Zh_tw: '1610' }, Direction: 0, Variant: 0,
        Trips: [
          { TripID: 't1', ServiceID: 'WD', DepartureMinute: 1440 + 20, OffsetID: 'o1' },
          { TripID: 't2', ServiceID: 'WD', DepartureMinute: 360, OffsetID: 'o1' },
          { TripID: 't3', ServiceID: 'WD', DepartureMinute: 1380 },
          { TripID: 't5', ServiceID: 'WD', DepartureMinute: 900 },
          { TripID: 't6', ServiceID: 'WD', DepartureMinute: 1080 },
          { TripID: 't7', ServiceID: 'WD', DepartureMinute: 1200 },
        ],
        Frequencies: [],
      },
      {
        SubRouteUID: 'THB1610A', SubRouteName: { Zh_tw: '1610A' }, Direction: 0, Variant: 0,
        Trips: [{ TripID: 't4', ServiceID: 'WE', DepartureMinute: 480 }],
        Frequencies: [{ ServiceID: 'WD', StartMinute: 600, EndMinute: 720, MinHeadwayMins: 10, MaxHeadwayMins: 15 }],
      },
      { SubRouteUID: 'THB1610', SubRouteName: { Zh_tw: '1610' }, Direction: 1, Variant: 0, Trips: [], Frequencies: [] },
    ],
  }
  const detail = {
    Route: { RouteName: { Zh_tw: '1610' } },
    SubRoutes: [
      {
        SubRouteUID: 'THB1610', Direction: 0, Variant: 0,
        Stops: [{ StopSequence: 1, StopUID: 'THB1' }, { StopSequence: 2, StopUID: 'THB2' }, { StopSequence: 3, StopUID: 'THB3' }],
      },
      { SubRouteUID: 'THB1610A', Direction: 0, Variant: 0, Stops: [] },
    ],
  }
  return { tt, detail }
}

test('dayTable：平日只列平日班次，深夜跨日排最後，班距時段算進首末班', () => {
  const { tt, detail } = sample()
  const d = dayTable(tt, detail, 0, '2026-12-23')
  assert.equal(d.hasAny, true)
  assert.equal(d.total, 6)
  assert.equal(d.start, 360)
  assert.deepEqual(d.trips.map((x) => x.TripID), ['t2', 't5', 't6', 't7', 't3', 't1'])
  assert.equal(d.freqs.length, 1)
  assert.equal(d.first, '06:00')
  assert.equal(d.last, '00:20')
  // 兩個子路線都有車：主子路線（和路線同名）不加標記，1610A 標 A
  assert.equal(d.trips[0].mark, '')
  assert.equal(d.freqs[0].mark, 'A')
  assert.deepEqual(d.legend.map((x) => x.mark).sort(), ['', 'A'])
})

test('dayTable：週末只有 1610A 一班，沒有其他子路線時不加標記', () => {
  const { tt, detail } = sample()
  const d = dayTable(tt, detail, 0, '2026-12-26')
  assert.deepEqual(d.trips.map((x) => x.TripID), ['t4'])
  assert.equal(d.trips[0].mark, '')
  assert.equal(d.legend.length, 0)
  assert.equal(d.first, '08:00')
})

test('dayTable：另一個方向沒有班次時 hasAny 是 false', () => {
  const { tt, detail } = sample()
  const d = dayTable(tt, detail, 1, '2026-12-23')
  assert.equal(d.hasAny, false)
  assert.equal(d.total, 0)
  assert.equal(d.first, '')
})

test('hourRows：依營運日順序分小時，跨日的標 night', () => {
  const { tt, detail } = sample()
  const d = dayTable(tt, detail, 0, '2026-12-23')
  const rows = hourRows(d.trips, d.start)
  assert.deepEqual(rows.map((r) => [r.hour, r.night, r.list.length]), [
    [6, false, 1],
    [15, false, 1],
    [18, false, 1],
    [20, false, 1],
    [23, false, 1],
    [0, true, 1],
  ])
})

test('tripStops：依 OffsetPatterns 算各站時刻，對到子路線站序', () => {
  const { tt, detail } = sample()
  const d = dayTable(tt, detail, 0, '2026-12-23')
  const trip = d.trips.find((x) => x.TripID === 't2')
  const rows = tripStops(trip, { o1: [[1, 0], [2, 5, 6], [3, 12]] })
  assert.deepEqual(rows.map((r) => [r.seq, r.stop?.StopUID, r.arr, r.dep]), [
    [1, 'THB1', 360, 360],
    [2, 'THB2', 365, 366],
    [3, 'THB3', 372, 372],
  ])
  assert.equal(tripStops(d.trips.find((x) => x.TripID === 't3'), { o1: [] }), null)
})

test('tripKey：班次與班距時段的識別', () => {
  assert.equal(tripKey({ SubRouteUID: 'A', Direction: 0, Variant: 1, kind: 'trip', TripID: 'x', DepartureMinute: 360 }), 'A~0~1~x@360')
  assert.equal(tripKey({ SubRouteUID: 'A', Direction: 1, Variant: 0, kind: 'freq', StartMinute: 600 }), 'A~1~0~f600')
})

test('weekRuns：星期簡寫分組', () => {
  assert.deepEqual(weekRuns([1, 2, 3, 4, 5]), [[1, 5]])
  assert.deepEqual(weekRuns([0, 6]), [[6, 0]])
  assert.deepEqual(weekRuns([1, 3]), [[1, 1], [3, 3]])
  assert.deepEqual(weekRuns([0, 1, 2, 3, 4, 5, 6]), [[1, 0]])
})
