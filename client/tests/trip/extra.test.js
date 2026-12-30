/** 不搭的車：哪一頁有哪幾項、網址怎麼寫 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { extraFor, extraOn, extraOptions, extraQuery, readExtra } from '../../src/utils/extra.js'

const q = (o) => JSON.parse(JSON.stringify(o))

test('國道客運只有選了公車才有；軌道運輸頁（沒有 uses）只有兩項', () => {
  const bits = (uses) => extraOptions(uses).map((x) => x.bit)
  assert.deepEqual([bits(), bits({ rail: true, bus: true }), bits({ rail: false, bus: true }), bits({ rail: true, bus: false })], [[1, 2], [1, 2, 4], [4], [1, 2]])
  assert.deepEqual([extraFor(7), extraFor(7, { rail: false, bus: true }), extraFor(6, { rail: true, bus: true })], [3, 4, 6])
  assert.deepEqual(extraOn(5, { rail: true, bus: true }).map((x) => x.key), ['search.extra.noExpress', 'search.extra.noCoach'])
})

test('網址：noe、noh、noc 有勾才寫；noc 只有旅程認得', () => {
  assert.deepEqual([q(extraQuery(6, true)), q(extraQuery(6, false)), q(extraQuery(0, true))], [{ noh: '1', noc: '1' }, { noh: '1' }, {}])
  assert.deepEqual([readExtra({ noe: '1', noc: '1' }, true), readExtra({ noe: '1', noc: '1' }, false), readExtra({ noh: '0' }, true)], [5, 1, 0])
})
