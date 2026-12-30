import assert from 'node:assert/strict'
import { test } from 'node:test'
import { leaveDay, parseDay, serviceNow, shiftFromDay } from '@/utils/serviceDay'

// 2026-12-24 星期四
const at = (h) => new Date(2026, 11, 24, h, 0)

test('營運日：04:00 起算，半夜還是前一天', () => {
  assert.deepEqual([serviceNow(at(3)).getDay(), serviceNow(at(4)).getDay()], [3, 4])
  assert.deepEqual([parseDay('first'), parseDay('last'), parseDay('all'), parseDay()], ['first', 'last', '', ''])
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
