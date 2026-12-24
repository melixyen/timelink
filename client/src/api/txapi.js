/**
 * TimeLink 自訂 API（/txapi/）前端呼叫層。
 *
 * - 開發模式：vite.config.js 已把 /txapi proxy 到 https://tdx.jiapi.net
 * - 建置後與後端同網域：直接使用同源 /txapi
 * - 其他情境：以 VITE_TDX_BASE_URL 指定完整網址前綴
 */

import { config } from '@/config'
import { newSeal } from '@/ai/direct'
import { toTaiNames } from '@/utils/tai'

/** API 網址前綴（設定於 .env 的 VITE_TDX_BASE_URL；空字串＝同源 /txapi） */
export const API_BASE = config.apiBaseUrl

/**
 * API 錯誤：code＝後端的 errorCode（沒有時是 HTTP 狀態碼，連不上是 0）、vars＝後端的 errorVars（代入訊息的值）、
 * kind＝'api'（後端回錯誤）｜'http'（不是 JSON 的錯誤回應）｜'network'（連不上、逾時）。
 * 顯示用的文字一律用 utils/apiError.js 的 apiErrorText()：有 errorCode 的依各語言的語言檔組訊息
 */
export class TxApiError extends Error {
  constructor(message, code = 0, payload = null, kind = 'api') {
    super(message)
    this.name = 'TxApiError'
    this.code = code
    this.payload = payload
    this.kind = kind
    this.vars = (payload && payload.errorVars) || {}
  }
}

function buildQuery(params = {}) {
  const search = new URLSearchParams()
  Object.entries(params).forEach(([key, value]) => {
    if (value === undefined || value === null || value === '') return
    search.append(key, String(value))
  })
  const q = search.toString()
  return q ? '?' + q : ''
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

/** 同一個 GET 同時只有一個進行中的請求，避免重複打同一支 API */
const inflight = new Map()

async function send(url) {
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), config.apiTimeout)
  let response
  try {
    response = await fetch(url, {
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    })
  } catch (e) {
    const error = new TxApiError(`Cannot connect to the search service: ${e.message}`, 0, null, 'network')
    error.status = 0
    throw error
  } finally {
    clearTimeout(timer)
  }
  const text = await response.text()
  let body = null
  if (text) {
    try {
      body = JSON.parse(text)
    } catch {
      body = null
    }
  }

  if (!response.ok || !body || body.ok === false) {
    const message = (body && (body.errorMsg || body.error || body.Message)) || `HTTP ${response.status}`
    const error = new TxApiError(message, (body && body.errorCode) || response.status, body, body ? 'api' : 'http')
    error.status = response.status
    throw error
  }

  // 顯示用字：站名、路線名、營運系統名稱的「臺」顯示成「台」（utils/tai.js；備註、錯誤訊息等自由文字不轉）
  return toTaiNames(body)
}

async function request(path, params = {}, { retry = true } = {}) {
  const url = `${API_BASE}${path}${buildQuery(params)}`
  if (inflight.has(url)) return inflight.get(url)

  const promise = (async () => {
    let lastError = null
    for (let attempt = 0; attempt < 3; attempt += 1) {
      try {
        return await send(url)
      } catch (e) {
        lastError = e
        // 連線被斷或伺服器暫時錯誤時重試
        const retriable = retry && (!e.status || e.status >= 500)
        if (!retriable || attempt === 2) break
        await sleep(400 * (attempt + 1))
      }
    }
    throw lastError
  })()

  inflight.set(url, promise)
  try {
    return await promise
  } finally {
    inflight.delete(url)
  }
}

export const api = {
  // 前端啟動資料：可用的運具（設定類，後端不快取）。帶兩段字串讓後端加密 AI 助理的金鑰，解開時要用同樣的（ai/direct.js）
  init: async () => {
    const seal = newSeal()
    const res = await request('/txapi/public_info/init', seal)
    if (res.data?.Ai?.Direct) res.data.Ai.Direct.Seal = seal
    return res
  },
  /** AI 助理由本站轉發時能不能用（path 是 init 的 Ai.Hello）：後端實際連過聊天機器人服務，成功才顯示圓球 */
  aiHello: (path) => request(path),
  /** AI 助理的提示文件（path 是 init 的 Ai.Direct.Prompt） */
  aiPrompt: (path) => request(path),
  // 系統、營運單位
  systems: () => request('/txapi/public_info/systems'),
  // 多語系名稱的取用規則（各語言的欄位與退回順序）
  nameRules: () => request('/txapi/public_info/names'),

  // 車站
  stations: (system) => request('/txapi/public_station/list', system ? { system } : {}),
  stationSearch: (q, limit = 10) => request('/txapi/public_station/search', { q, limit }),
  stationDetail: (station) => request('/txapi/public_station/detail', { station }),

  // 路線
  lines: (system) => request('/txapi/public_line/list', system ? { system } : {}),
  lineDetail: (line) => request('/txapi/public_line/detail', { line }),

  // 一次取得所有營運單位的「路線 → 站序」清單（finder 靜態資料查詢）
  railStations: () => request('/txapi/finder/rail_stations'),

  // 時刻與轉乘
  journeys: (params) => request('/txapi/app_trip/journeys', params),
  // 一次帶齊條件的方案查詢：起訖可以是車站、地標、座標，回傳排好序的鐵路與公車方案（AI 助理的方案卡片）。
  // 比一般查詢重，失敗時不自動重打；要等多久再試由呼叫端決定（ai/wait.js）
  tripPlan: (params) => request('/txapi/app_trip/plan', params, { retry: false }),
  routes: (params) => request('/txapi/app_trip/routes', params),
  routeTrains: (params) => request('/txapi/app_trip/route_trains', params),
  direct: (params) => request('/txapi/app_trip/direct', params),
  stationTimetable: (params) => request('/txapi/app_station/timetable', params),
  departures: (params) => request('/txapi/app_station/departures', params),
  trainStops: (params) => request('/txapi/app_train/stops', params),

  // 公車客運（離線資料，不直打 TDX）：搜尋一律不帶 scope（全國一次找），limit 上限 100
  busScopes: () => request('/txapi/public_bus_route/scopes'),
  busRouteSearch: (q, limit = 100) => request('/txapi/public_bus_route/search', { q, limit }),
  busRouteDetail: (route) => request('/txapi/public_bus_route/detail', { route }),
  busRouteTimetable: (params) => request('/txapi/public_bus_route/timetable', params),
  // 站名搜尋、附近站牌的結果以站位（範圍＋StationID）為單位，各附旗下全部 StopUIDs
  busStopSearch: (q, limit = 100, scope) => request('/txapi/public_bus_stop/search', { q, limit, scope }),
  busStopDetail: (stop) => request('/txapi/public_bus_stop/detail', { stop }),
  busStopStation: (stop) => request('/txapi/public_bus_stop/station', { stop }),
  busStopNearby: (lat, lon, radius, limit = 100) => request('/txapi/public_bus_stop/nearby', { lat, lon, radius, limit }),
  busFareRoute: (route) => request('/txapi/public_bus_fare/route', { route }),
  busFarePair: (params) => request('/txapi/public_bus_fare/pair', params),
  // 從上車站到後面每一站的全票（路線頁標各站票價，一個 request）：subroute、direction、from、variant、seq
  busFareFrom: (params) => request('/txapi/public_bus_fare/from', params),
  busFareZones: (route) => request('/txapi/public_bus_fare/zones', { route }),
  // 起訖查詢：直達與一次轉乘（起訖用 from_station／from_stop／from_lat＋from_lon＋from_r，終點同樣用 to_，見 utils/busOd.js）
  busOdPlan: (params) => request('/txapi/public_bus_od/plan', params),
}

export default api
