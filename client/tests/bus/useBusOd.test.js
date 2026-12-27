/**
 * composables/useBusOd.js（公車首頁「起訖」分頁的狀態）回歸測試：選好兩端不查、按「尋找」才查；改了欄位時結果與網址不變；
 * 網址的起訖沒變時（開關地圖、進出路線頁）不蓋掉選到一半的欄位，換了才接手。後端換成假的
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { createApp, nextTick } from 'vue'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useBusOd } from '../../src/composables/useBusOd.js'
import { useBusStore } from '../../src/stores/bus.js'

const A = 's:NWT:60077'
const B = 's:TPE:1793'
const C = 'p:TPE11476'
const NAMES = { [A]: '板橋車站', [B]: '捷運西門站', [C]: '龍山寺' }
const station = (spec) => ({ Scope: spec.split(':')[1], StationID: spec.split(':')[2], StopUIDs: [spec.slice(2)], StationName: { Zh_tw: NAMES[spec] }, City: 'Taipei' })

async function open(url, setup = () => {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/bus/:kind?/:id?', component: {} }] })
  await router.push(url)
  const app = createApp({}).use(createPinia()).use(router)
  const bus = app.runWithContext(() => useBusStore())
  const asked = []
  bus.peekOdPlan = () => null
  bus.getOdPlan = async (key) => {
    asked.push(key)
    const [from, to] = key.split('|')
    return { Origin: { Stations: [station(from)] }, Destination: { Stations: [station(to)] }, Journeys: [], Total: { Direct: 0, Transfer: 0 } }
  }
  bus.getStationBy = bus.getStation = async () => null
  setup(bus)
  const od = app.runWithContext(() => useBusOd())
  const settle = async () => {
    for (let i = 0; i < 5; i++) await new Promise((r) => setTimeout(r))
    await nextTick()
  }
  await settle()
  const url_ = () => [router.currentRoute.value.query.from, router.currentRoute.value.query.to]
  return { od, bus, router, asked, settle, url: url_, form: () => [od.from.value, od.to.value] }
}

test('選好兩端不會自己查，按「尋找」才查並寫進網址', async () => {
  const x = await open('/bus?m=od')
  x.od.setEnd('from', A, NAMES[A])
  await x.settle()
  x.od.submit()
  assert.equal(x.od.asked.value, null, '少一端時按了也不查')
  x.od.setEnd('to', B, NAMES[B])
  await x.settle()
  assert.equal(x.asked.length, 0)
  assert.deepEqual(x.url(), [undefined, undefined])
  x.od.submit()
  await x.settle()
  assert.equal(x.asked.length, 1)
  assert.deepEqual(x.url(), [A, B])
  assert.equal(x.od.editing.value, false)
})

test('從帶兩端的網址打開：直接查，名稱用查詢結果的', async () => {
  const x = await open(`/bus?m=od&from=${A}&to=${B}`)
  assert.equal(x.asked.length, 1)
  assert.deepEqual([x.od.askedName('from'), x.od.askedName('to')], ['板橋車站', '捷運西門站'])
})

test('查過以後改欄位：結果與網址還是查的那一組，對調後名稱跟著換', async () => {
  const x = await open(`/bus?m=od&from=${A}&to=${B}`)
  x.od.setEnd('from', B)
  x.od.setEnd('to', A)
  await x.settle()
  assert.equal(x.asked.length, 1)
  assert.deepEqual(x.url(), [A, B])
  assert.deepEqual([x.od.nameOf('from'), x.od.nameOf('to')], ['捷運西門站', '板橋車站'])
  assert.deepEqual([x.od.askedName('from'), x.od.askedName('to')], ['板橋車站', '捷運西門站'])
  assert.ok(x.od.data.value)
})

test('開關地圖、進出路線頁：選到一半的欄位留著；路線頁點好的站填進欄位但不查', async () => {
  const x = await open(`/bus?m=od&from=${A}&to=${B}`)
  await x.router.push({ path: '/bus', query: { m: 'od', from: A, to: B, map: 'od', side: 'to' } })
  x.od.setEnd('to', C, NAMES[C])
  x.router.back()
  await x.settle()
  assert.deepEqual(x.form(), [A, C])
  await x.router.push('/bus/route/TPE10307?odpick=from')
  x.bus.odPick = { side: 'from', spec: B, label: NAMES[B] }
  x.router.back()
  await x.settle()
  assert.deepEqual(x.form(), [B, C])
  assert.equal(x.od.editing.value, true)
  assert.equal(x.asked.length, 1)
})

test('網址換成別的起訖（上一頁、AI 助理）：蓋掉欄位；只有一端時清掉結果、不查', async () => {
  const x = await open(`/bus?m=od&from=${A}&to=${B}`)
  x.od.setEnd('to', C)
  await x.router.push(`/bus?m=od&from=${B}&to=${A}`)
  await x.settle()
  assert.deepEqual(x.form(), [B, A])
  assert.equal(x.asked.length, 2)
  assert.equal(x.od.editing.value, false)
  await x.router.push(`/bus?m=od&to=${C}`)
  await x.settle()
  assert.deepEqual(x.form(), ['', C])
  assert.equal(x.od.asked.value, null)
  assert.equal(x.asked.length, 2)
})

test('「收起」：有一端還沒選好時回到查的那一組，兩端都好時留著改的', async () => {
  const x = await open(`/bus?m=od&from=${A}&to=${B}`)
  x.od.setEnd('to', '')
  x.od.fold()
  assert.deepEqual(x.form(), [A, B])
  x.od.setEnd('to', C)
  x.od.fold()
  assert.deepEqual(x.form(), [A, C])
  assert.equal(x.od.editing.value, false)
})

test('手機：返回鍵從結果回到填好的表單，下一頁再看到結果；改條件重查不多寫一筆', async () => {
  const x = await open('/bus?m=od')
  const step = async (fn) => {
    fn()
    await x.settle()
  }
  x.od.setEnd('from', A)
  x.od.setEnd('to', B)
  await step(() => x.od.submit(true))
  assert.deepEqual(x.url(), [A, B])
  await step(() => x.router.back())
  assert.deepEqual(x.url(), [undefined, undefined])
  assert.deepEqual(x.form(), [A, B])
  assert.equal(x.od.asked.value, null)
  assert.deepEqual([x.od.nameOf('from'), x.od.nameOf('to')], ['板橋車站', '捷運西門站'], '名稱是查詢結果裡的，回到表單還要寫得出來')
  await step(() => x.router.forward())
  assert.ok(x.od.asked.value)
  await step(() => {
    x.od.setEnd('to', C, NAMES[C])
    x.od.submit(true)
  })
  assert.deepEqual(x.url(), [A, C])
  await step(() => x.router.back())
  assert.deepEqual([x.url(), x.form()], [[undefined, undefined], [A, C]], '退一次就回到表單，欄位是最後查的')
})

test('電腦：按「尋找」不多寫瀏覽紀錄', async () => {
  const x = await open('/bus')
  await x.router.push('/bus?m=od')
  x.od.setEnd('from', A)
  x.od.setEnd('to', B)
  x.od.submit()
  await x.settle()
  x.router.back()
  await x.settle()
  assert.equal(x.router.currentRoute.value.fullPath, '/bus')
})

test('結果還沒回來就返回：晚到的結果不會把畫面叫回來', async () => {
  const x = await open('/bus?m=od')
  let done
  x.bus.getOdPlan = () => new Promise((r) => (done = r))
  x.od.setEnd('from', A, NAMES[A])
  x.od.setEnd('to', B, NAMES[B])
  x.od.submit(true)
  await x.settle()
  assert.equal(x.od.loading.value, true)
  x.router.back()
  await x.settle()
  done({ Origin: { Stations: [] }, Destination: { Stations: [] }, Journeys: [], Total: { Direct: 0, Transfer: 0 } })
  await x.settle()
  assert.deepEqual([x.od.asked.value, x.od.loading.value, x.od.data.value], [null, false, null])
})

test('去別頁再回來：選到一半的欄位還在', async () => {
  const x = await open('/bus', (bus) => (bus.home.od = { from: A, to: '' }))
  assert.deepEqual(x.form(), [A, ''])
  assert.equal(x.asked.length, 0)
})

test('結果上方的「‹」：前一筆是表單就退回去；分享連結直接打開的換成表單，欄位都還在', async (t) => {
  const before = globalThis.window
  t.after(() => (globalThis.window = before))
  const x = await open('/bus')
  await x.router.push('/bus?m=od')
  x.od.setEnd('from', A, NAMES[A])
  x.od.setEnd('to', B, NAMES[B])
  x.od.submit(true)
  await x.settle()
  assert.deepEqual(x.url(), [A, B])
  globalThis.window = { history: { state: { back: '/bus?m=od' } } }
  x.od.back()
  await x.settle()
  assert.deepEqual([x.url(), x.form(), x.od.asked.value], [[undefined, undefined], [A, B], null])
  x.router.back()
  await x.settle()
  assert.equal(x.router.currentRoute.value.fullPath, '/bus', '退回表單那一筆，不多寫紀錄')

  for (const back of [null, '/', `/bus?m=od&from=${A}&to=${C}`]) {
    const y = await open(`/bus?m=od&from=${A}&to=${B}`)
    globalThis.window = { history: { state: { back } } }
    y.od.back()
    await y.settle()
    assert.deepEqual([y.router.currentRoute.value.fullPath, y.form(), y.od.asked.value], ['/bus?m=od', [A, B], null], String(back))
  }
})
