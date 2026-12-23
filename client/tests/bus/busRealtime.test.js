/**
 * stores/busRealtime.js（公車動態）回歸測試：路線站牌表的預估到站與車牌合併、車輛位置推算，
 * 站牌頁的請求規劃（依機關分組、每 30 站拆一個）、部分機關失敗與 429、經過路線挑動態。
 * fetch 換成假的，不打網路；@/config 由 tests/bus/_setup/alias.mjs 換成測試用設定
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import {
  STATION_STOP_CHUNK,
  inferBusStops,
  loadEta,
  loadStationEta,
  pickRouteEta,
  stationEtaPlan,
} from '../../src/stores/busRealtime.js'

/** 假的 fetch：依網址回資料；值是數字時回那個 HTTP 狀態 */
function fakeFetch(routes) {
  const calls = []
  globalThis.fetch = async (url) => {
    calls.push(url)
    const key = Object.keys(routes).find((k) => url.includes(k))
    const v = key ? routes[key] : 404
    if (typeof v === 'number') {
      return { ok: false, status: v, headers: new Headers(v === 429 ? { 'retry-after': '5' } : {}), json: async () => ({}) }
    }
    return { ok: true, status: 200, headers: new Headers(), json: async () => v }
  }
  return calls
}

const eta = (StopUID, EstimateTime, extra = {}) => ({ StopUID, EstimateTime, StopStatus: 0, UpdateTime: '2026-12-23T10:00:00+08:00', ...extra })

test('loadEta：只留這個子路線的站，負的秒數當沒有預估，UpdateTime 取最新', async () => {
  fakeFetch({
    '/eta': [
      eta('A', 125),
      eta('B', -1, { StopStatus: 1 }),
      eta('Z', 30), // 不在站序上（同路線其他子路線）
      eta('C', 0, { UpdateTime: '2026-12-23T10:00:30+08:00' }),
    ],
  })
  const sub = { RealTime: { EstimatedTimeOfArrival: '/eta' }, Stops: [{ StopUID: 'A' }, { StopUID: 'B' }, { StopUID: 'C' }] }
  const r = await loadEta(sub)
  assert.equal(r.plates, false)
  assert.equal(r.updatedAt, '2026-12-23T10:00:30+08:00')
  assert.deepEqual([...r.eta.keys()], ['A', 'B', 'C'])
  assert.deepEqual(r.eta.get('A'), { StopUID: 'A', seconds: 125, minutes: 2, status: 0, plates: [] })
  assert.equal(r.eta.get('B').seconds, null)
  assert.equal(r.eta.get('B').status, 1)
  assert.equal(r.eta.get('C').minutes, 0)
})

test('loadEta：沒有即時網址時回空的，不打 API', async () => {
  const calls = fakeFetch({})
  const r = await loadEta({ RealTime: null, Stops: [] })
  assert.equal(r.eta.size, 0)
  assert.equal(calls.length, 0)
})

test('loadEta 檢視車牌：先打車輛到離站，車牌併到站上；車輛到離站失敗不擋預估到站', async () => {
  const sub = { RealTime: { EstimatedTimeOfArrival: '/eta', RealTimeNearStop: '/near' }, Stops: [{ StopUID: 'A' }, { StopUID: 'B' }] }
  let calls = fakeFetch({
    '/near': [{ StopUID: 'A', PlateNumb: 'KKA-1234' }, { StopUID: 'A', PlateNumb: '-1' }, { StopUID: 'B', PlateNumb: 'EAL-0001' }],
    '/eta': [eta('A', 60)],
  })
  let r = await loadEta(sub, { plates: true })
  assert.deepEqual(calls.map((u) => u.replace('https://example.test', '')), ['/near', '/eta'])
  assert.equal(r.plates, true)
  assert.deepEqual(r.eta.get('A').plates, ['KKA-1234'])
  assert.deepEqual(r.eta.get('B'), { StopUID: 'B', seconds: null, minutes: null, status: null, plates: ['EAL-0001'] })

  calls = fakeFetch({ '/near': 500, '/eta': [eta('A', 60)] })
  r = await loadEta(sub, { plates: true })
  assert.equal(r.plates, false)
  assert.equal(r.eta.get('A').seconds, 60)

  fakeFetch({ '/near': 429, '/eta': [] })
  await assert.rejects(loadEta(sub, { plates: true }), (e) => e.status === 429 && e.retrySec === 6)
})

test('inferBusStops：前一站秒數比較大或沒發車時，這站標一台車', () => {
  const stops = ['s0', 's1', 's2', 's3', 's4', 's5', 's6'].map((StopUID) => ({ StopUID }))
  const m = (list) => new Map(list.map(([StopUID, seconds, status = 0]) => [StopUID, { StopUID, seconds, status }]))
  // s0 300 → s1 30（車在 s1 前）→ s2 120 → s3 交管不停靠（跳過）→ s4 60（比 s2 小：又一台）→ s5 尚未發車 → s6 10
  const e = m([['s0', 300], ['s1', 30], ['s2', 120], ['s3', null, 2], ['s4', 60], ['s5', null, 1], ['s6', 10]])
  assert.deepEqual([...inferBusStops(stops, e)].sort(), [0, 1, 4, 6])
  // 秒數相同不算新的一台
  assert.deepEqual([...inferBusStops(stops.slice(0, 2), m([['s0', 60], ['s1', 60]]))], [0])
  assert.equal(inferBusStops(stops, new Map()).size, 0)
})

test('stationEtaPlan：依機關分組、去重、每 30 站拆一個，不認得的範圍略過', () => {
  const tpe = Array.from({ length: 45 }, (_, i) => `TPE${100 + i}`)
  const plan = stationEtaPlan([...tpe, 'TPE100', 'THB9', 'XXX1'])
  assert.deepEqual(plan.map((p) => [p.scope, p.stopUids.length]), [['TPE', STATION_STOP_CHUNK], ['TPE', 15], ['THB', 1]])
  assert.ok(plan[0].path.startsWith('/api/basic/v2/Bus/EstimatedTimeOfArrival/City/Taipei?$filter='))
  assert.ok(plan[2].path.startsWith('/api/basic/v2/Bus/EstimatedTimeOfArrival/InterCity?$filter='))
  assert.equal(decodeURIComponent(plan[2].path.split('$filter=')[1].split('&')[0]), "StopUID eq 'THB9'")
})

test('loadStationEta：一個機關失敗時保留其他機關，全部失敗才丟錯，429 直接往上丟', async () => {
  const uids = ['TPE1', 'NWT2']
  fakeFetch({
    'City/Taipei': [eta('TPE1', 90, { RouteUID: 'TPE10', SubRouteUID: 'TPE10', Direction: 0 }), eta('TPE9', 5)],
    'City/NewTaipei': 500,
  })
  const r = await loadStationEta(uids)
  assert.deepEqual(r.ok, ['TPE'])
  assert.deepEqual(r.failed, ['NWT'])
  assert.deepEqual(r.rows.map((x) => [x.scope, x.StopUID, x.minutes]), [['TPE', 'TPE1', 1]])

  fakeFetch({ 'City/Taipei': 500, 'City/NewTaipei': 503 })
  await assert.rejects(loadStationEta(uids))

  const calls = fakeFetch({ 'City/Taipei': 429, 'City/NewTaipei': [] })
  await assert.rejects(loadStationEta(uids), (e) => e.status === 429)
  assert.equal(calls.length, 1) // 429 之後不再打後面的機關
})

test('pickRouteEta：取最快到的；臺北新北不比子路線，其他範圍要對子路線', () => {
  const row = (o) => ({ scope: 'TPE', StopUID: 'TPE1', RouteUID: 'TPE10', SubRouteUID: 'TPE10', Direction: 0, seconds: null, minutes: null, status: 0, ...o })
  const rows = [
    row({ seconds: 300, minutes: 5 }),
    row({ StopUID: 'TPE2', seconds: 60, minutes: 1, SubRouteUID: 'TPE11' }),
    row({ Direction: 1, seconds: 10 }),
    row({ StopUID: 'TPE3', seconds: 5 }), // 這列沒停 TPE3
  ]
  const r = { RouteUID: 'TPE10', Direction: 0, StopUIDs: ['TPE1', 'TPE2'], SubRouteUIDs: ['TPE10'] }
  assert.equal(pickRouteEta(rows, r).seconds, 60)

  const thb = [
    { ...row({ seconds: 60 }), RouteUID: 'THB1', SubRouteUID: 'THB1A', StopUID: 'THB5' },
    { ...row({ seconds: 600 }), RouteUID: 'THB1', SubRouteUID: 'THB1B', StopUID: 'THB5' },
  ]
  const rt = { RouteUID: 'THB1', Direction: 0, StopUIDs: ['THB5'], SubRouteUIDs: ['THB1B'] }
  assert.equal(pickRouteEta(thb, rt).seconds, 600)
  assert.equal(pickRouteEta([], rt), null)
  // 都沒有秒數時取第一筆的狀態
  assert.equal(pickRouteEta([row({ status: 1 }), row({ status: 3 })], r).status, 1)
})
