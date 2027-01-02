import assert from 'node:assert/strict'
import { test } from 'node:test'
import { nextSlot } from '@/utils/nextSlot'
import { leaveDay, nearDate, parseDay, queryDateOf, serviceNow, shiftFromDay, taipeiNow, ymdOf } from '@/utils/serviceDay'

// 2026-12-24 星期四
const at = (h) => new Date(2026, 11, 24, h, 0)

test('營運日：04:00 起算，半夜還是前一天', () => {
  assert.deepEqual([serviceNow(at(3)).getDay(), serviceNow(at(4)).getDay()], [3, 4])
  assert.deepEqual([parseDay('first'), parseDay('last'), parseDay('all'), parseDay()], ['first', 'last', '', ''])
})

test('表單查的是哪一天：從今天起七天內的那個星期幾；半夜列首末班時從前一天算', () => {
  assert.equal(queryDateOf({ week: 4, day: '' }, at(10)), '2026-12-24')
  assert.equal(queryDateOf({ week: 5, day: '' }, at(10)), '2026-12-25')
  assert.equal(queryDateOf({ week: '3', day: '' }, at(1)), '2026-12-30')
  assert.equal(queryDateOf({ week: 3, day: 'last' }, at(1)), '2026-12-23')
  assert.equal(queryDateOf({ week: 0, day: '' }, new Date(2026, 11, 31, 10)), '2027-01-03')
})

test('不再列首末班：半夜看的是前一天的，換成今天；別的日子不動', () => {
  const leave = (form, h) => (leaveDay(form, at(h)), [form.day, form.week])
  assert.deepEqual(leave({ day: 'last', week: 3 }, 1), ['', 4])
  assert.deepEqual(leave({ day: 'last', week: 5 }, 1), ['', 5])
  assert.deepEqual(leave({ day: 'last', week: 3 }, 10), ['', 3])
  assert.deepEqual(leave({ day: '', week: 3 }, 1), ['', 3])
})

test('列首末班時換時間：首班往後、末班往前，從列出來的那一班算起', () => {
  const top = { DepartureMinute: 333, ArrivalMinute: 1503 }
  assert.deepEqual(shiftFromDay({ day: 'first', week: 4 }, top, 10), { week: 4, time: '05:45', by: 'dep' })
  // 隔天 01:03 到的末班：30 分前還在隔天，90 分前回到當天
  assert.deepEqual(shiftFromDay({ day: 'last', week: 6 }, top, -30), { week: 0, time: '00:30', by: 'arr' })
  assert.deepEqual(shiftFromDay({ day: 'last', week: 6 }, top, -90), { week: 6, time: '23:30', by: 'arr' })
  assert.deepEqual([shiftFromDay({ day: 'first', week: 4 }, top, -10), shiftFromDay({ day: 'last', week: 4 }, top, 10), shiftFromDay({ day: 'last', week: 4 }, undefined, -10)], [null, null, null])
})

test('結果裡另一個營運日是哪一天：前後三天內的那個星期幾', () => {
  assert.equal(nearDate('2027-01-01', 5), '2027-01-01')
  assert.equal(nearDate('2027-01-01', 4), '2026-12-31')
  assert.equal(nearDate('2027-01-01', '6'), '2027-01-02')
  assert.equal(nearDate('2027-01-01', 1), '2027-01-04')
})

test('裝置在哪個時區，「今天」「現在」都是台灣的', (t) => {
  const old = process.env.TZ
  t.after(() => (old === undefined ? delete process.env.TZ : (process.env.TZ = old)))
  // 台灣 1/2（六）23:10、1/4（一）02:30
  t.mock.timers.enable({ apis: ['Date'], now: Date.parse('2027-01-02T23:10:00+08:00') })
  for (const tz of ['Asia/Taipei', 'Asia/Tokyo', 'America/Los_Angeles', 'UTC']) {
    process.env.TZ = tz
    t.mock.timers.setTime(Date.parse('2027-01-02T23:10:00+08:00'))
    assert.deepEqual([nextSlot(), ymdOf(taipeiNow()), queryDateOf({ week: 0, day: '' })], [{ time: '23:10', week: 6 }, '2027-01-02', '2027-01-03'], tz)
    t.mock.timers.setTime(Date.parse('2027-01-04T02:30:00+08:00'))
    assert.deepEqual([serviceNow().getDay(), queryDateOf({ week: 0, day: 'last' })], [0, '2027-01-03'], tz)
  }
})
