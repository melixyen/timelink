/**
 * composables/useBusSaved.js（公車收藏與最近看過）回歸測試：收藏切換、上限、最近看過移到最前、
 * 收藏的名稱跟著更新、移除、壞掉的 localStorage 內容。用記憶體版的 localStorage，vue 用 client/node_modules 的
 */
import test from 'node:test'
import assert from 'node:assert/strict'

const store = new Map([
  ['timelink.bus.favStops', 'not json'], // 壞掉的內容：當成空的
  ['timelink.bus.recentStops', JSON.stringify([{ id: 'TPE|1' }, { nope: 1 }, null])],
])
globalThis.localStorage = {
  getItem: (k) => (store.has(k) ? store.get(k) : null),
  setItem: (k, v) => store.set(k, String(v)),
  removeItem: (k) => store.delete(k),
}
const { BUS_FAV_MAX, BUS_RECENT_MAX, busStationKey, useBusSaved } = await import('../../src/composables/useBusSaved.js')
const saved = useBusSaved()
const stored = (k) => JSON.parse(store.get(k) || '[]')

test('載入時略過壞掉的內容', () => {
  assert.deepEqual(saved.favs('stop'), [])
  assert.deepEqual(saved.recentOnly('stop').map((x) => x.id), ['TPE|1'])
})

test('站位鍵：沒有 StationID 時用 StopUID', () => {
  assert.equal(busStationKey('TPE', '1884', 'TPE11476'), 'TPE|1884')
  assert.equal(busStationKey('LIE', null, 'LIE123'), 'LIE|LIE123')
})

test('收藏切換、最多 20 筆、新的排最前', () => {
  const r = (i) => ({ id: `TPE${i}`, scope: 'TPE', name: { Zh_tw: String(i) } })
  saved.toggleFav('route', r(0))
  assert.ok(saved.isFav('route', 'TPE0'))
  saved.toggleFav('route', r(0))
  assert.ok(!saved.isFav('route', 'TPE0'))
  for (let i = 0; i < BUS_FAV_MAX + 5; i++) saved.toggleFav('route', r(i))
  assert.equal(saved.favs('route').length, BUS_FAV_MAX)
  assert.equal(saved.favs('route')[0].id, `TPE${BUS_FAV_MAX + 4}`)
  assert.equal(stored('timelink.bus.favRoutes').length, BUS_FAV_MAX)
  assert.equal(saved.counts.value.route, BUS_FAV_MAX)
})

test('最近看過：移到最前、最多 8 筆、已收藏的同時更新名稱，recentOnly 不重複列收藏', () => {
  const top = saved.favs('route')[0]
  for (let i = 0; i < BUS_RECENT_MAX + 3; i++) saved.addRecent('route', { id: `NWT${i}`, scope: 'NWT' })
  saved.addRecent('route', { id: 'NWT2', scope: 'NWT' })
  const renamed = { ...top, name: { Zh_tw: '新名字' } }
  saved.addRecent('route', renamed)
  const ids = stored('timelink.bus.recentRoutes').map((x) => x.id)
  assert.equal(ids.length, BUS_RECENT_MAX)
  assert.deepEqual(ids.slice(0, 2), [top.id, 'NWT2'])
  assert.equal(saved.favs('route')[0].name.Zh_tw, '新名字')
  assert.ok(!saved.recentOnly('route').some((x) => x.id === top.id))
})

test('移除與清除最近看過', () => {
  saved.addRecent('stop', { id: 'TPE|9', stop: 'TPE99' })
  saved.toggleFav('stop', { id: 'TPE|9', stop: 'TPE99' })
  const match = (x) => x.stop === 'TPE99'
  assert.ok(saved.has('stop', match))
  saved.remove('stop', match)
  assert.ok(!saved.has('stop', match))
  saved.clearRecent('stop')
  assert.deepEqual(stored('timelink.bus.recentStops'), [])
})
