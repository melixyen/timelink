/**
 * utils/busStopMap.js（站牌頁地圖）回歸測試：同座標的站牌合成一個位置、依去向分組路線、標籤文字的組成
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { groupStopPoles, posKey, stopTagParts } from '../../src/utils/busStopMap.js'

const zh = (s) => ({ Zh_tw: s, En: `${s}-en` })
const route = (name, head, o = {}) => ({ RouteUID: `TPE${name}`, RouteName: zh(name), Direction: 0, Headsign: zh(head), IsLastStop: false, ...o })
const pole = (uid, lat, lon, routes) => ({ StopUID: uid, StopName: zh('臺北車站'), Position: lat == null ? null : { Lat: lat, Lon: lon }, Routes: routes })

test('posKey：小數 5 位相同就是同一位置', () => {
  assert.equal(posKey(25.046541, 121.516721), posKey(25.046539, 121.516719))
  assert.notEqual(posKey(25.04654, 121.51672), posKey(25.04664, 121.51672))
})

test('groupStopPoles：同座標合併、沒有座標略過、站牌多的位置排前面', () => {
  const poles = [
    pole('A', 25.04654, 121.51672, [route('212', '國興路口'), route('22', '二二八和平公園')]),
    pole('B', 25.04654, 121.51672, [route('247', '二二八和平公園'), route('22', '二二八和平公園')]),
    pole('C', 25.0466, 121.517, [route('307', '板橋前站')]),
    pole('D', null, null, [route('9', '某地')]),
  ]
  const g = groupStopPoles(poles, { current: 'C' })
  assert.equal(g.length, 2)
  assert.deepEqual(g[0].uids, ['A', 'B'])
  assert.equal(g[0].current, false)
  assert.equal(g[1].current, true)
  // 去向依路線數排序，路線名自然排序、去重
  assert.deepEqual(g[0].heads.map((h) => [h.name, h.routes]), [
    ['二二八和平公園', ['22', '247']],
    ['國興路口', ['212']],
  ])
  assert.equal(g[0].routeCount, 3)
  assert.deepEqual(stopTagParts(g[0]), { head: '二二八和平公園', more: 1, terminal: false })
  assert.deepEqual(stopTagParts(g[1]), { head: '板橋前站', more: 0, terminal: false })
})

test('groupStopPoles：終點另成一組排最後，只有終點時標籤是終點', () => {
  const poles = [
    pole('A', 25, 121, [route('1', '臺北車站', { IsLastStop: true }), route('2', '松山')]),
    pole('B', 25.1, 121, [route('3', '臺北車站', { IsLastStop: true })]),
    pole('C', 25.2, 121, []),
  ]
  const g = groupStopPoles(poles)
  const a = g.find((x) => x.uids[0] === 'A')
  assert.deepEqual(a.heads.map((h) => [h.terminal, h.name, h.routes]), [[false, '松山', ['2']], [true, '', ['1']]])
  assert.deepEqual(stopTagParts(a), { head: '松山', more: 0, terminal: false })
  assert.deepEqual(stopTagParts(g.find((x) => x.uids[0] === 'B')), { head: '', more: 0, terminal: true })
  assert.deepEqual(stopTagParts(g.find((x) => x.uids[0] === 'C')), { head: '', more: 0, terminal: false })
})

test('groupStopPoles：nameOf 換語系名稱', () => {
  const g = groupStopPoles([pole('A', 25, 121, [route('22', '二二八和平公園')])], { nameOf: (o) => o?.En || '' })
  assert.deepEqual(g[0].heads[0], { name: '二二八和平公園-en', routes: ['22-en'], terminal: false })
})
