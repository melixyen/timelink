/** AI 助理的小卡用的旅程方案拆段（ai/journey.js）。不連網路 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { edgeEstimates, splitTrip, WORTH } from '@/ai/journey'

const rail = (o = {}) => ({ Type: 'ride', System: 'TRA', DepartureSource: 'timetable', ArrivalSource: 'timetable', TravelMinutes: 30, ...o })
const bus = (no, o = {}) => ({ Type: 'ride', Mode: 'bus', LineName: { Zh_tw: no }, DepartureSource: 'estimate', ArrivalSource: 'estimate', TravelMinutes: 20, ...o })
const walk = (Meters, Minutes, o = {}) => ({ Type: 'walk', Meters, Minutes, ...o })

test('splitTrip：火車前後的公車、步行算接駁；車站之間的轉乘步行不算', () => {
  const j = { Legs: [walk(100, 2), bus('307'), walk(50, 1), rail(), { Type: 'transfer', Minutes: 5 }, rail({ System: 'THSR' }), walk(200, 3), bus('哈佛快線', { TravelMinutes: 60 }), walk(30, 1)] }
  const { rail: hasRail, rides, before, after } = splitTrip(j)
  assert.deepEqual([hasRail, rides.map((l) => l.System)], [true, ['TRA', 'THSR']])
  assert.deepEqual(before, { routes: [{ Zh_tw: '307' }], minutes: 23, meters: 150, far: false })
  assert.deepEqual(after, { routes: [{ Zh_tw: '哈佛快線' }], minutes: 64, meters: 230, far: false })
})

test('splitTrip：兩段鐵路中間的公車算在主要的搭乘裡；車站到車站沒有接駁；要自行前往的標 far', () => {
  assert.deepEqual(splitTrip({ Legs: [rail(), bus('接駁'), rail()] }).rides.length, 3)
  const plain = splitTrip({ Legs: [rail()] })
  assert.deepEqual([plain.before, plain.after], [null, null])
  assert.deepEqual(splitTrip({ Legs: [rail(), walk(7300, 110, { Far: true })] }).after, { routes: [], minutes: 110, meters: 7300, far: true })
})

test('splitTrip：全程公車', () => {
  const s = splitTrip({ Legs: [walk(26, 1), bus('307'), walk(5, 1), bus('藍1')] })
  assert.deepEqual([s.rail, s.rides.length, s.before, s.after], [false, 2, null, null])
})

test('edgeEstimates：頭尾是步行、公車、沒有時刻表的車才算推估', () => {
  assert.deepEqual(edgeEstimates({ Legs: [rail(), bus('307')] }), { from: false, to: true })
  assert.deepEqual(edgeEstimates({ Legs: [walk(100, 2), rail()] }), { from: true, to: false })
  assert.deepEqual(edgeEstimates({ Legs: [rail({ DepartureSource: 'headway' })] }), { from: true, to: false })
})

test('WORTH：沒有票價的排最後', () => {
  assert.equal(WORTH.cheapest({ Fare: { Total: null } }), Infinity)
  assert.equal(WORTH.cheapest({ Fare: { Total: 0 } }), 0)
})
