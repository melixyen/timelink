/**
 * 公車動態（預估到站，選用車輛到離站）— 路線站牌表、站牌頁（站位經過路線）用。
 *
 * 資料來源：public_bus_route/detail 每個子路線的 RealTime 網址，經本站 TDX Proxy
 * （tdx.jiapi.net 的 /api/）轉發，前端不放 TDX API KEY、不直打 TDX。
 * 即時資料不快取：Proxy 的快取規則（server/libs/railcache.php CACHE_RULES）沒有
 * EstimatedTimeOfArrival／RealTimeNearStop，這兩支一律直接轉發；前端 fetch 也帶
 * cache: 'no-store'，避免瀏覽器快取。
 *
 * 預設只打 EstimatedTimeOfArrival（預估到站），車輛位置用各站的預估秒數推算（inferBusStops）。
 * 使用者在偏好頁（公車客運）開了「檢視車牌」（useUserPreference().bus.showPlates）才另外打
 * RealTimeNearStop（車輛到離站），顯示車輛實際所在的站與車牌，邏輯同 busp.html（melixyen/railtime）：
 * - 先打 RealTimeNearStop（拿車牌），再打 EstimatedTimeOfArrival
 * - 以 StopUID 把車牌合併到預估到站的站上
 * 共同：
 * - EstimateTime >= 0 顯示分鐘（<1 分＝即將進站），否則依 StopStatus 顯示狀態
 * - 臺北、新北的預估到站以 RouteUID 查，會回同一路線其他子路線的站：
 *   用這個子路線的站序 StopUID 取交集
 *
 * @typedef {object} BusEta
 * @property {string} StopUID
 * @property {number|null} seconds  預估幾秒到站（EstimateTime）；null＝沒有預估（含 -1 等負值）
 * @property {number|null} minutes  預估幾分鐘到站（seconds 換算）；null＝沒有預估
 * @property {number|null} status   StopStatus：0 正常、1 尚未發車、2 交管不停靠、3 末班車已過、4 今日未營運
 * @property {string[]} plates      目前在這站到離站的車牌（RealTimeNearStop；沒開「檢視車牌」時一律空）
 */

import { config } from '@/config'

/** 經 Proxy 打一支即時 API（不快取）；回傳陣列，失敗丟錯 */
async function fetchRealtime(path) {
  const base = String(config.apiBaseUrl || '').replace(/\/+$/, '')
  const res = await fetch(base + path, {
    headers: { Accept: 'application/json' },
    cache: 'no-store',
  })
  if (!res.ok) {
    const err = new Error(`realtime ${res.status}`)
    err.status = res.status
    // 限流等待秒數（同 busp.html apiQueue）：retry-after＋1、上限 60 秒；沒有就看 ratelimit-reset，再沒有用 60 秒
    const ra = parseInt(res.headers.get('retry-after'), 10)
    const reset = parseInt(res.headers.get('ratelimit-reset'), 10)
    err.retrySec = ra > 0 ? Math.min(ra + 1, 60) : reset > 0 ? Math.min(reset + 1, 60) : 60
    throw err
  }
  const data = await res.json()
  return Array.isArray(data) ? data : []
}

/**
 * 某子路線各站的公車動態。
 * @param {object} subRoute detail 的 SubRoutes[] 項目（含 RealTime 網址與 Stops 站序）
 * @param {{plates?: boolean}} [opts] plates：檢視車牌（另打 RealTimeNearStop）
 * @returns {Promise<{eta: Map<string, BusEta>, updatedAt: string|null, plates: boolean}>}
 *   eta 只含這個子路線站序上的站；updatedAt 是 TDX 回應的 UpdateTime（取最新一筆）；
 *   plates＝這次有成功取得車輛到離站（車輛位置用車牌那份；false 時用 inferBusStops 推算）
 */
export async function loadEta(subRoute, { plates = false } = {}) {
  const rt = subRoute?.RealTime
  if (!rt?.EstimatedTimeOfArrival) return { eta: new Map(), updatedAt: null, plates: false }
  const stopUids = new Set((subRoute.Stops || []).map((s) => s.StopUID))

  // 檢視車牌（busp.html 順序）：先車輛到離站（車牌），再預估到站，StopUID 合併
  let near = []
  let nearOk = false
  if (plates && rt.RealTimeNearStop) {
    try {
      near = await fetchRealtime(rt.RealTimeNearStop)
      nearOk = true
    } catch (e) {
      if (e?.status === 429) throw e // 限流要往上報，畫面提示並暫停 polling（同 busp.html）
      near = [] // 其他失敗：車牌拿不到不擋預估到站，車輛位置改用推算
    }
  }
  const platesByStop = new Map()
  for (const n of near) {
    if (!n?.StopUID || !stopUids.has(n.StopUID)) continue
    // 有車判準：車牌非空、非 "-1" 占位
    const plate = String(n.PlateNumb || '').trim()
    if (!plate || plate === '-1') continue
    if (!platesByStop.has(n.StopUID)) platesByStop.set(n.StopUID, [])
    if (!platesByStop.get(n.StopUID).includes(plate)) platesByStop.get(n.StopUID).push(plate)
  }

  const rows = await fetchRealtime(rt.EstimatedTimeOfArrival)
  const eta = new Map()
  let updatedAt = null
  for (const r of rows) {
    if (!r?.StopUID || !stopUids.has(r.StopUID)) continue
    if (r.UpdateTime && (!updatedAt || r.UpdateTime > updatedAt)) updatedAt = r.UpdateTime
    const sec = typeof r.EstimateTime === 'number' && r.EstimateTime >= 0 ? r.EstimateTime : null
    eta.set(r.StopUID, {
      StopUID: r.StopUID,
      seconds: sec,
      minutes: sec !== null ? Math.floor(sec / 60) : null,
      status: typeof r.StopStatus === 'number' ? r.StopStatus : null,
      plates: platesByStop.get(r.StopUID) || [],
    })
  }
  // 只有車輛到離站、沒有預估的站（部分範圍 ETA 未觀測到）也要顯示車牌
  for (const [uid, list] of platesByStop) {
    if (!eta.has(uid)) eta.set(uid, { StopUID: uid, seconds: null, minutes: null, status: null, plates: list })
  }
  return { eta, updatedAt, plates: nearOk }
}

/**
 * 只用預估到站推算車輛位置（沒開「檢視車牌」、或車輛到離站失敗時）。
 *
 * 照站序往下看：正常情況前一站的預估秒數會小於下一站（離車越遠的站等越久）。
 * 某站有預估秒數，而前一站沒發車、或前一站的秒數比這站大，代表有一班車已經離開前一站、
 * 正在這站或正前往這站 → 車輛指標標在這站（意思是「有一班車會在或正前往這個位置」）。
 *
 * 「前一站」怎麼算：
 * - 有預估秒數（EstimateTime >= 0）：拿來比
 * - 尚未發車（1）、末班車已過（3）、今日未營運（4）：當成沒發車（下一個有秒數的站就標車）
 * - 交管不停靠（2）、預估到站沒有這站、或狀態正常（0）卻沒有秒數（-1、空值）：這站沒資訊，
 *   跳過它，跟更前面一站比（避免資料缺一站就多標一台車）
 * - 第一站之前沒有站：第一站有預估秒數就標（車在起點等發車或正開往起點）
 * - 秒數相同不算新的一台（同一台車連續兩站同時預估）
 *
 * @param {Array<{StopUID: string}>} stops 子路線站序
 * @param {Map<string, BusEta>} eta loadEta 的結果
 * @returns {Set<number>} 標車輛指標的站（stops 的索引）
 */
export function inferBusStops(stops, eta) {
  const out = new Set()
  if (!eta || !eta.size) return out
  let prev = null // 前一個有資訊的站：秒數；null＝沒發車（或還沒有前一站）
  for (let i = 0; i < (stops || []).length; i++) {
    const e = eta.get(stops[i]?.StopUID)
    if (!e) continue
    if (e.seconds !== null && e.seconds !== undefined) {
      if (prev === null || prev > e.seconds) out.add(i)
      prev = e.seconds
    } else if (e.status === 1 || e.status === 3 || e.status === 4) {
      prev = null
    }
    // 其他（交管不停靠、正常但沒秒數）：沒資訊，prev 不變
  }
  return out
}

// ================================================================
// 站牌頁（站位）：經過路線在這個站位的預估到站

/**
 * 範圍代碼 → TDX 路徑（同 server/libs/txapi/bus/data/bus_rt_rules.json 的 scopes.path）。
 * 站位 API 沒有附即時網址，站牌頁自己組；新增範圍時兩邊一起改
 */
export const TDX_SCOPE_PATH = {
  TPE: 'City/Taipei', NWT: 'City/NewTaipei', KEE: 'City/Keelung', TAO: 'City/Taoyuan', TXG: 'City/Taichung',
  TNN: 'City/Tainan', KHH: 'City/Kaohsiung', HSZ: 'City/Hsinchu', HSQ: 'City/HsinchuCounty', MIA: 'City/MiaoliCounty',
  CHA: 'City/ChanghuaCounty', NAN: 'City/NantouCounty', YUN: 'City/YunlinCounty', CYI: 'City/Chiayi',
  CYQ: 'City/ChiayiCounty', PIF: 'City/PingtungCounty', ILA: 'City/YilanCounty', HUA: 'City/HualienCounty',
  TTT: 'City/TaitungCounty', PEN: 'City/PenghuCounty', KIN: 'City/KinmenCounty', LIE: 'City/LienchiangCounty',
  THB: 'InterCity',
}
/** 預估到站的 SubRouteUID 不可靠、要用 RouteUID 對的範圍（同 bus_rt_rules.json realtime.eta.by_route_uid） */
export const ETA_BY_ROUTE_SCOPES = ['TPE', 'NWT']
/** 一個 request 最多篩幾個站牌（$filter 用 or 串，避免網址太長） */
export const STATION_STOP_CHUNK = 30

const scopeOfUid = (uid) => String(uid || '').slice(0, 3).toUpperCase()

/**
 * 站位的預估到站要打哪些 request：站牌依主管機關（StopUID 前三碼）分組，每組打該機關的
 * EstimatedTimeOfArrival，$filter 用 StopUID eq … or … 一次查這組全部站牌；超過 STATION_STOP_CHUNK 根再拆。
 * 一個站位跨幾個機關就打幾個 request（目前站位都在同一機關，一般是 1 個）。
 * @param {string[]} stopUids
 * @returns {Array<{scope: string, stopUids: string[], path: string}>}
 */
export function stationEtaPlan(stopUids) {
  const by = new Map()
  for (const uid of stopUids || []) {
    const sc = scopeOfUid(uid)
    if (!TDX_SCOPE_PATH[sc]) continue
    if (!by.has(sc)) by.set(sc, [])
    if (!by.get(sc).includes(uid)) by.get(sc).push(uid)
  }
  const out = []
  for (const [scope, list] of by) {
    for (let i = 0; i < list.length; i += STATION_STOP_CHUNK) {
      const part = list.slice(i, i + STATION_STOP_CHUNK)
      const filter = part.map((u) => `StopUID eq '${u}'`).join(' or ')
      out.push({
        scope,
        stopUids: part,
        path: `/api/basic/v2/Bus/EstimatedTimeOfArrival/${TDX_SCOPE_PATH[scope]}?$filter=${encodeURIComponent(filter)}&$format=JSON`,
      })
    }
  }
  return out
}

/**
 * @typedef {object} StationEtaRow
 * @property {string} StopUID
 * @property {string} RouteUID
 * @property {string} SubRouteUID
 * @property {number} Direction
 * @property {number|null} seconds
 * @property {number|null} minutes
 * @property {number|null} status
 */

/**
 * 站位各站牌的預估到站（依 stationEtaPlan 逐個 request 打，不平行，避免瞬間多個 request）。
 * 某機關失敗不擋其他機關：回傳 failed 列出失敗的機關，畫面保留那個機關上一份資料；
 * 遇到 429 立刻往上丟（畫面暫停 polling），不再打後面的 request。全部失敗才丟錯。
 * @param {string[]} stopUids
 * @returns {Promise<{rows: StationEtaRow[], updatedAt: string|null, ok: string[], failed: string[]}>}
 *   ok／failed：成功、失敗的機關（同一機關拆成多個 request 時有一個失敗就算失敗）
 */
export async function loadStationEta(stopUids) {
  const plan = stationEtaPlan(stopUids)
  const rows = []
  const failed = new Set()
  let updatedAt = null
  let lastErr = null
  for (const p of plan) {
    if (failed.has(p.scope)) continue
    let data
    try {
      data = await fetchRealtime(p.path)
    } catch (e) {
      if (e?.status === 429) throw e
      failed.add(p.scope)
      lastErr = e
      continue
    }
    const mine = new Set(p.stopUids)
    for (const r of data) {
      if (!r?.StopUID || !mine.has(r.StopUID)) continue
      if (r.UpdateTime && (!updatedAt || r.UpdateTime > updatedAt)) updatedAt = r.UpdateTime
      const sec = typeof r.EstimateTime === 'number' && r.EstimateTime >= 0 ? r.EstimateTime : null
      rows.push({
        scope: p.scope,
        StopUID: r.StopUID,
        RouteUID: r.RouteUID || '',
        SubRouteUID: r.SubRouteUID || '',
        Direction: typeof r.Direction === 'number' ? r.Direction : null,
        seconds: sec,
        minutes: sec !== null ? Math.floor(sec / 60) : null,
        status: typeof r.StopStatus === 'number' ? r.StopStatus : null,
      })
    }
  }
  const scopes = [...new Set(plan.map((p) => p.scope))]
  const ok = scopes.filter((s) => !failed.has(s))
  if (scopes.length && !ok.length) throw lastErr || new Error('realtime failed')
  return { rows, updatedAt, ok, failed: [...failed] }
}

/**
 * 站牌頁一列經過路線（RouteUID＋方向＋往哪裡）的動態：從這個站位的預估到站挑出
 * 這條路線、這個方向、停這列站牌的資料；臺北、新北不比 SubRouteUID（預估到站的子路線不可靠）。
 * 有多筆時取最快到的；都沒有秒數時取第一筆的狀態。
 * @param {StationEtaRow[]} rows
 * @param {{RouteUID: string, Direction: number, StopUIDs: string[], SubRouteUIDs: string[]}} r
 * @returns {StationEtaRow|null}
 */
export function pickRouteEta(rows, r) {
  if (!rows?.length || !r) return null
  const stops = new Set(r.StopUIDs || [])
  const subs = new Set(r.SubRouteUIDs || [])
  const bySub = !ETA_BY_ROUTE_SCOPES.includes(scopeOfUid(r.RouteUID))
  let best = null
  for (const e of rows) {
    if (!stops.has(e.StopUID) || e.RouteUID !== r.RouteUID) continue
    if (e.Direction !== null && e.Direction !== r.Direction) continue
    if (bySub && e.SubRouteUID && subs.size && !subs.has(e.SubRouteUID)) continue
    if (!best) best = e
    else if (e.seconds !== null && (best.seconds === null || e.seconds < best.seconds)) best = e
  }
  return best
}

export default { loadEta, inferBusStops, stationEtaPlan, loadStationEta, pickRouteEta }
