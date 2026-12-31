/** 經由站的表單欄位與網址（utils/via.js） */
import test from 'node:test'
import assert from 'node:assert/strict'
import { dropVia, flipVias, noVias, packVias, readVias, viaQuery, viaSlots, viasOf, viaValues } from '@/utils/via'

const form = (...list) => ({ from: 'A', to: 'B', ...viaValues(list.map((x) => (typeof x === 'string' ? { code: x } : x))) })

test('經由站：擺出來的、填了的，沒填的格子收掉', () => {
  const f = form('X', '', { text: '九份' })
  assert.deepEqual([viaSlots(f), viasOf(f)], [['via1', 'via2', 'via3'], ['via1', 'via3']])
  assert.deepEqual(packVias(f), { vias: 2, via1: 'X', via1Text: '', via2: '', via2Text: '九份', via3: '', via3Text: '' })
  assert.deepEqual(viasOf({}), [])
  assert.deepEqual(packVias({}), noVias())
  // 收起來的格子裡留著的字不算
  assert.deepEqual(viasOf({ ...f, vias: 1 }), ['via1'])
})

test('經由站：拿掉一格往前遞補；對調時順序反過來，空的格子跟著排', () => {
  const f = form('X', 'Y', 'Z')
  assert.deepEqual(dropVia(f, 'via2'), viaValues([{ code: 'X' }, { code: 'Z' }]))
  assert.deepEqual(flipVias(f), viaValues([{ code: 'Z' }, { code: 'Y' }, { code: 'X' }]))
  assert.deepEqual(flipVias(form({ text: '九份' }, '')), viaValues([{}, { text: '九份' }]))
})

test('經由站：網址來回一樣，最多三個，沒有的參數是 undefined（換條件時清掉舊的）', () => {
  const f = form('X', { text: '九份' })
  assert.deepEqual(viaQuery(f, true), { v1: 'X', v2: undefined, v3: undefined, tv1: undefined, tv2: '九份', tv3: undefined })
  assert.deepEqual(readVias(viaQuery(f, true), (code, text) => ({ code, text })), packVias(f))
  // 軌道運輸只有代碼
  assert.equal(viaQuery(f).tv2, undefined)
  assert.deepEqual(readVias({ v1: 'X', tv2: '九份' }), viaValues([{ code: 'X' }]))
  assert.equal(viaValues(Array(5).fill({ code: 'X' })).vias, 3)
})
