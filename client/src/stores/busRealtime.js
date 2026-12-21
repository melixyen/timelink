/**
 * 公車動態（預估到站＋車輛到離站）— 路線站牌表用。
 *
 * 資料來源：public_bus_route/detail 每個子路線的 RealTime 網址，經本站 TDX Proxy
 * （tdx.jiapi.net 的 /api/）轉發，前端不放 TDX API KEY、不直打 TDX。
 * 即時資料不快取：Proxy 的快取規則（server/libs/railcache.php CACHE_RULES）沒有
 * EstimatedTimeOfArrival／RealTimeNearStop，這兩支一律直接轉發；前端 fetch 也帶
 * cache: 'no-store'，避免瀏覽器快取。
 *
 * 運算與顯示邏輯同 busp.html（melixyen/railtime）打開公車動態頁：
 * - 先打 RealTimeNearStop（車輛到離站，拿車牌），再打 EstimatedTimeOfArrival（預估到站）
 * - 以 StopUID 把車牌合併到預估到站的站上
 * - EstimateTime >= 0 顯示分鐘（<1 分＝即將進站），否則依 StopStatus 顯示狀態
 * - 臺北、新北的預估到站以 RouteUID 查，會回同一路線其他子路線的站：
 *   用這個子路線的站序 StopUID 取交集
 *
 * @typedef {object} BusEta
 * @property {string} StopUID
 * @property {number|null} minutes  預估幾分鐘到站（EstimateTime 秒數換算）；null＝沒有預估
 * @property {number|null} status   StopStatus：0 正常、1 尚未發車、2 交管不停靠、3 末班車已過、4 今日未營運
 * @property {string[]} plates      目前在這站到離站的車牌（RealTimeNearStop）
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
 * @returns {Promise<{eta: Map<string, BusEta>, updatedAt: string|null}>}
 *   eta 只含這個子路線站序上的站；updatedAt 是 TDX 回應的 UpdateTime（取最新一筆）
 */
export async function loadEta(subRoute) {
  const rt = subRoute?.RealTime
  if (!rt?.EstimatedTimeOfArrival) return { eta: new Map(), updatedAt: null }
  const stopUids = new Set((subRoute.Stops || []).map((s) => s.StopUID))

  // busp.html 順序：先車輛到離站（車牌），再預估到站，StopUID 合併
  let near = []
  if (rt.RealTimeNearStop) {
    try {
      near = await fetchRealtime(rt.RealTimeNearStop)
    } catch (e) {
      if (e?.status === 429) throw e // 限流要往上報，畫面提示並暫停 polling（同 busp.html）
      near = [] // 其他失敗：車牌拿不到不擋預估到站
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
    const sec = typeof r.EstimateTime === 'number' ? r.EstimateTime : null
    eta.set(r.StopUID, {
      StopUID: r.StopUID,
      minutes: sec !== null && sec >= 0 ? Math.floor(sec / 60) : null,
      status: typeof r.StopStatus === 'number' ? r.StopStatus : null,
      plates: platesByStop.get(r.StopUID) || [],
    })
  }
  // 只有車輛到離站、沒有預估的站（部分範圍 ETA 未觀測到）也要顯示車牌
  for (const [uid, plates] of platesByStop) {
    if (!eta.has(uid)) eta.set(uid, { StopUID: uid, minutes: null, status: null, plates })
  }
  return { eta, updatedAt }
}

export default { loadEta }
