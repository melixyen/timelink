/** 旅程的公車段（utils/busLeg.js）：打開站牌列表時標出搭乘範圍。不連網路 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { busStopRows } from '@/utils/busLeg'

test('公車的站牌列表：同一個子路線、方向、變體，用站序認上下車的站', () => {
  const stop = (StopSequence, StopUID) => ({ StopSequence, StopUID })
  const sub = (o, uids) => ({ SubRouteUID: 'S', Direction: 0, Variant: 0, ...o, Stops: uids.map((u, i) => stop(i + 1, u)) })
  // 環狀：A 在頭尾各出現一次
  const detail = { SubRoutes: [sub({ Direction: 1 }, ['C', 'B', 'A']), sub({ Variant: 1 }, ['A', 'C']), sub({}, ['A', 'B', 'C', 'D', 'A'])] }
  const leg = (from, to, o = {}) => ({ SubRouteUID: 'S', Direction: 0, Variant: 0, From: from, To: to, ...o })
  const mark = (l) => busStopRows(detail, l).map((r) => `${r.stop.StopUID}${r.board ? '上' : r.alight ? '下' : r.inRide ? '=' : ''}`).join(' ')
  assert.equal(mark(leg(stop(2, 'B'), stop(4, 'D'))), 'A B上 C= D下 A')
  assert.equal(mark(leg(stop(3, 'C'), stop(5, 'A'))), 'A B C上 D= A下')
  assert.equal(mark(leg(stop(1, 'C'), stop(3, 'A'), { Direction: 1 })), 'C上 B= A下')
  // 資料更新後站序移動了：用站牌找，下車的站一定在上車之後
  assert.equal(mark(leg(stop(9, 'C'), stop(12, 'A'))), 'A B C上 D= A下')
  assert.deepEqual([busStopRows(detail, leg(stop(1, 'X'), stop(2, 'B'))), busStopRows(detail, leg(stop(1, 'A'), stop(2, 'B'), { Variant: 7 })), busStopRows(null, leg(stop(1, 'A'), stop(2, 'B')))], [[], [], []])
})

test('公車的站牌列表：坐過底站、接著開回程的，兩個方向接在一起', () => {
  const stop = (StopSequence, StopUID) => ({ StopSequence, StopUID })
  const sub = (Direction, uids) => ({ SubRouteUID: 'S', Direction, Variant: 0, Stops: uids.map((u, i) => stop(i + 1, u)) })
  const detail = { SubRoutes: [sub(0, ['A', 'B', 'C']), sub(1, ['D', 'B', 'E'])] }
  const leg = (from, to) => ({ SubRouteUID: 'S', Direction: 0, Variant: 0, From: from, To: to, Through: { Direction: 1, Minutes: 3 } })
  const mark = (l) => busStopRows(detail, l).map((r) => `${r.stop.StopUID}${r.board ? '上' : r.alight ? '下' : r.inRide ? '=' : ''}`).join(' ')
  assert.equal(mark(leg(stop(3, 'C'), stop(3, 'E'))), 'A B C上 D= B= E下')
  // 下車的站在去程也有時，要找回程的那一站
  assert.equal(mark(leg(stop(1, 'A'), stop(2, 'B'))), 'A上 B= C= D= B下 E')
})
