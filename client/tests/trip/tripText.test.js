/** 旅程畫面的文字：要自行前往的那一段、沒有陸路相連 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { farText } from '@/ai/cards'

const DIR = new URL('../../language/', import.meta.url)

test('要自行前往的那一段：不知道距離時只寫分鐘，不寫成 10 公尺', () => {
  // 測試裡的 t 回鍵值本身（tests/bus/_setup）
  assert.deepEqual([farText(12980, 57), farText(null, 61), farText(undefined, 61)], ['trip.far', 'trip.farTime', 'trip.farTime'])
})

test('九種語言都有這幾句', () => {
  const files = readdirSync(DIR).filter((f) => f.endsWith('.json'))
  assert.equal(files.length, 9)
  for (const f of files) {
    const text = JSON.parse(readFileSync(new URL(f, DIR), 'utf8'))
    for (const k of ['trip.farTime', 'trip.none.noLand', 'ai.fail.noLand', 'bus.hint.stopShort']) assert.ok(text[k], `${f} ${k}`)
    assert.ok(text['trip.farTime'].includes('{n}'), f)
  }
})
