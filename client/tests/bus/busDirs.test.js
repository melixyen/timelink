/** utils/busDirs.js（路線的方向、子路線怎麼分，路線頁和選站視窗共用）測試 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { routeDirs, subKey, subLabel } from '../../src/utils/busDirs.js'

const zh = (Zh_tw) => ({ Zh_tw })
const name = (o) => o?.Zh_tw || ''
const sub = (uid, dir, n, label, extra = {}) => ({ SubRouteUID: uid, Variant: 0, Direction: dir, SubRouteName: zh(label), Stops: Array(n).fill({}), ...extra })
const route = { RouteUID: 'THB7500', RouteName: zh('7500') }

test('依方向分組，去程在前；沒有資料時是空的', () => {
  const dirs = routeDirs({ Route: route, SubRoutes: [sub('THB750002', 1, 5, '7500'), sub('THB750001', 0, 5, '7500')] })
  assert.deepEqual(dirs.map((g) => [g.dir, g.main.SubRouteUID]), [[0, 'THB750001'], [1, 'THB750002']])
  assert.deepEqual(routeDirs(null), [])
})

test('代表的那一組：和路線同名的 → 代碼以路線代碼開頭的 → 站數最多的', () => {
  const main = (...list) => routeDirs({ Route: route, SubRoutes: list })[0].main.SubRouteUID
  assert.equal(main(sub('THB7500D', 0, 9, '7500D'), sub('X1', 0, 3, '7500')), 'X1')
  assert.equal(main(sub('X1', 0, 9, '7500A'), sub('THB7500D', 0, 3, '7500D')), 'THB7500D')
  assert.equal(main(sub('X1', 0, 3, '7500A'), sub('X2', 0, 9, '7500B')), 'X2')
})

test('同方向多組的名稱：重複時加業者', () => {
  const a = sub('A', 0, 1, '7500', { Operators: [{ OperatorName: zh('甲客運') }] })
  const b = sub('B', 0, 1, '7500', { Operators: [{ OperatorName: zh('乙客運') }] })
  const c = sub('C', 0, 1, '')
  assert.deepEqual([a, b].map((s) => subLabel(s, [a, b], '7500', name)), ['7500（甲客運）', '7500（乙客運）'])
  assert.equal(subLabel(c, [c], '7500', name), '7500')
  assert.notEqual(subKey(a), subKey(b))
})
