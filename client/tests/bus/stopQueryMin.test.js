/** 公車站牌至少打兩個字才問後端；車站、公車路線一個字照找。後端換成假的 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { api } from '../../src/api/txapi.js'
import { useEndSearch } from '../../src/composables/useEndSearch.js'
import { useBusStore } from '../../src/stores/bus.js'
import { usePublicStationStore } from '../../src/stores/publicStation.js'

const GROUP = { Scope: 'TPE', StationID: '1', StopUIDs: ['TPE1'], StationName: { Zh_tw: '板橋車站' }, Match: 'prefix', City: 'TPE' }
function open(uses) {
  const asked = []
  api.busStopSearch = async (q) => (asked.push(q), { data: { Total: 1, Groups: [GROUP] } })
  api.busRouteSearch = async (q) => (asked.push(`route ${q}`), { data: { Total: 1, Routes: [] } })
  const app = createApp({}).use(createPinia())
  return app.runWithContext(() => {
    const stations = usePublicStationStore()
    stations.searchLocal = (q) => ('板橋'.includes(q) ? [{ StationUID: 'TRA-1020', System: 'TRA' }] : [])
    stations.searchRemote = async () => []
    stations.ensureLoaded = async () => {}
    return { asked, bus: useBusStore(), find: uses && useEndSearch(() => uses) }
  })
}
const wait = () => new Promise((r) => setTimeout(r, 300))

test('字不夠時 store 不問站牌，當成沒有；兩個字與路線照問', async () => {
  const { bus, asked } = open()
  for (const q of ['板', 'a']) assert.deepEqual(await bus.searchStops(q), { Total: 0, Groups: [] })
  assert.deepEqual(await bus.getSameName('板', 'TPE'), { Total: 0, Groups: [] })
  assert.deepEqual(asked, [])
  await bus.searchStops('板橋')
  await bus.searchStops('st')
  await bus.searchRoutes('1')
  assert.deepEqual(asked, ['板橋', 'st', 'route 1'])
})

test('起訖欄位，車站和站牌都找：一個字只列車站並提示，兩個字才找站牌', async () => {
  const { find, asked } = open({ rail: true, bus: true })
  find.search('板')
  await wait()
  assert.deepEqual([find.rail.value.length, find.stops.value.length, find.few.value, asked], [1, 0, true, []])
  find.search('板橋')
  await wait()
  assert.deepEqual([find.rail.value.length, find.stops.value.length, find.few.value, asked], [1, 1, false, ['板橋']])
  // 刪回一個字：剛才的站牌不留著
  find.search('板')
  assert.deepEqual([find.stops.value.length, find.few.value], [0, true])
  find.stop()
  assert.equal(find.few.value, false)
})

test('起訖欄位，只找站牌：一個字不查，只有提示；清掉就沒有', async () => {
  const { find, asked } = open({ rail: false, bus: true })
  for (const q of ['板', 'a']) {
    find.search(q)
    assert.deepEqual([find.asked.value, find.searching.value, find.few.value], ['', false, true], q)
  }
  await wait()
  assert.deepEqual(asked, [])
  find.search('')
  assert.equal(find.few.value, false)
  find.search('st')
  await wait()
  assert.deepEqual([asked, find.stops.value.length, find.few.value], [['st'], 1, false])
})

test('只找車站：一個字照找，沒有站牌的提示', () => {
  const { find } = open({ rail: true, bus: false })
  find.search('板')
  assert.deepEqual([find.rail.value.length, find.few.value], [1, false])
  find.stop()
})
