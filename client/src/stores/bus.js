import { ref } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'
import { isChineseLocale, nameOf } from '@/utils/format'
import { toTai } from '@/utils/tai'
import { busStationCode, tooShortForStops } from '@/utils/tripEnd'
import { i18n } from '@/i18n'

/**
 * 公車客運的共用資料與查詢快取（全部打本站離線 API /txapi/public_bus_*，不直打 TDX）。
 * - 地理序（GEO_ORDER）是產品決策：由北往南、由西往東、本島往外島；THB（公路客運）放本島最後。調整只改這一處
 * - scopes 只在第一次需要時抓一次，做縣市標籤
 * - 路線明細、站位合併、搜尋結果依參數快取，路線 ↔ 站牌來回切換不重打 API
 */
export const GEO_ORDER = [
  'KEE', 'TPE', 'NWT', 'TAO', 'ILA', 'HSZ', 'HSQ', 'MIA', 'TXG', 'CHA', 'NAN', 'YUN',
  'CYI', 'CYQ', 'TNN', 'KHH', 'PIF', 'HUA', 'TTT', 'THB', 'LIE', 'KIN', 'PEN',
]
const GEO_POS = Object.fromEntries(GEO_ORDER.map((c, i) => [c, i]))
export const geoIndex = (scope) => GEO_POS[scope] ?? 999

/** 範圍（與站牌 City 共用的代碼）名稱：API 還沒回來或語言不是中文時用這裡 */
const SCOPE_NAMES = {
  KEE: ['基隆市', 'Keelung'], TPE: ['臺北市', 'Taipei'], NWT: ['新北市', 'New Taipei'], TAO: ['桃園市', 'Taoyuan'],
  ILA: ['宜蘭縣', 'Yilan'], HSZ: ['新竹市', 'Hsinchu City'], HSQ: ['新竹縣', 'Hsinchu County'], MIA: ['苗栗縣', 'Miaoli'],
  TXG: ['臺中市', 'Taichung'], CHA: ['彰化縣', 'Changhua'], NAN: ['南投縣', 'Nantou'], YUN: ['雲林縣', 'Yunlin'],
  CYI: ['嘉義市', 'Chiayi City'], CYQ: ['嘉義縣', 'Chiayi County'], TNN: ['臺南市', 'Tainan'], KHH: ['高雄市', 'Kaohsiung'],
  PIF: ['屏東縣', 'Pingtung'], HUA: ['花蓮縣', 'Hualien'], TTT: ['臺東縣', 'Taitung'], THB: ['公路客運', 'Intercity'],
  LIE: ['連江縣', 'Lienchiang'], KIN: ['金門縣', 'Kinmen'], PEN: ['澎湖縣', 'Penghu'],
}

const collator = new Intl.Collator('zh-Hant-TW', { numeric: true, sensitivity: 'base' })
export const naturalCmp = (a, b) => collator.compare(a || '', b || '')

const MATCH_RANK = { exact: 0, prefix: 1, contains: 2 }
export const matchRank = (m) => MATCH_RANK[m] ?? 3

/** 名稱物件 {Zh_tw, En} 依目前語言取字；「臺」顯示成「台」（使用者規則 2026-11） */
export function busName(obj) {
  return toTai(nameOf(obj)) || ''
}

/**
 * 非中文介面的第二名稱（小字）：主名稱是外文時給中文名，主名稱是中文（例如日文介面）時給英文名；
 * 和主名稱相同（去掉空白比）或中文介面時回空字串。路線搜尋結果、站牌頁經過路線、路線頁頁首共用
 */
export function busAltName(obj) {
  if (!obj || typeof obj !== 'object' || isChineseLocale()) return ''
  const key = (s) => String(s || '').replace(/\s+/g, '')
  const main = key(busName(obj))
  const zh = toTai(obj.Zh_tw || '').trim()
  const en = (obj.En || '').trim()
  if (zh && key(zh) !== main) return zh
  if (en && key(en) !== main) return en
  return ''
}

/** 路線代碼的範圍（RouteUID、StopUID 的前三碼就是範圍代碼） */
export const scopeOf = (uid) => String(uid || '').slice(0, 3).toUpperCase()

/** 搜尋結果的排序：完全相符絕對最前 → 開頭相符 → 包含；同級依地理序，再依路線名自然排序 */
export function sortRoutes(list) {
  return [...list].sort(
    (a, b) =>
      matchRank(a.Match) - matchRank(b.Match) ||
      geoIndex(a.Scope) - geoIndex(b.Scope) ||
      naturalCmp(a.RouteName?.Zh_tw, b.RouteName?.Zh_tw) ||
      String(a.RouteUID).localeCompare(String(b.RouteUID)),
  )
}
/** 站牌在哪個縣市（所在地，不是主管的縣市：新北市的站牌有很多是台北市登記的）；公路客運自成一類，排在本島最後 */
const stopGeo = (g) => geoIndex(g.Scope === 'THB' ? 'THB' : g.City || g.Scope)
/** 站名搜尋的結果是站位（範圍＋StationID）：first 的縣市依序在最前面，再來完全相符 → 開頭 → 包含；同級依所在地的地理序、站名，同名的站牌多的在前 */
export function sortStopGroups(list, first = '') {
  const cities = first ? first.split(',') : []
  const near = (g) => (cities.includes(g.City || g.Scope) ? cities.indexOf(g.City || g.Scope) : cities.length)
  return [...list].sort(
    (a, b) =>
      near(a) - near(b) ||
      matchRank(a.Match) - matchRank(b.Match) ||
      stopGeo(a) - stopGeo(b) ||
      (a.StationName?.Zh_tw || '').length - (b.StationName?.Zh_tw || '').length ||
      naturalCmp(a.StationName?.Zh_tw, b.StationName?.Zh_tw) ||
      (b.StopUIDs?.length || 0) - (a.StopUIDs?.length || 0),
  )
}

/** 簡單的鍵值快取：同一把鍵進行中的請求共用 */
function makeCache(fetcher, max = 60) {
  const done = new Map()
  const pending = new Map()
  return {
    peek: (key) => done.get(key),
    async get(key, ...args) {
      if (done.has(key)) return done.get(key)
      if (pending.has(key)) return pending.get(key)
      const p = fetcher(...args)
        .then((res) => {
          const data = res?.data ?? null
          done.set(key, data)
          if (done.size > max) done.delete(done.keys().next().value)
          return data
        })
        .finally(() => pending.delete(key))
      pending.set(key, p)
      return p
    },
  }
}

/**
 * 附近站位的結果另外存在 sessionStorage（同一個分頁重新整理後，同樣的座標＋半徑不再打 API）；最多留 10 組
 */
const NEARBY_KEY = 'timelink.bus.nearby'
function nearbyAll() {
  try {
    return JSON.parse(sessionStorage.getItem(NEARBY_KEY) || '[]')
  } catch {
    return []
  }
}
function nearbySaved(key) {
  const hit = nearbyAll().find((x) => x.k === key)
  return hit ? hit.d : null
}
function nearbySave(key, data) {
  if (!data) return
  try {
    const list = nearbyAll().filter((x) => x.k !== key)
    list.push({ k: key, d: data })
    sessionStorage.setItem(NEARBY_KEY, JSON.stringify(list.slice(-10)))
  } catch {
    /* 存不下就算了 */
  }
}

export const useBusStore = defineStore('bus', () => {
  const scopes = ref({}) // Scope → ScopeName（API 的中文名）
  let scopesPromise = null

  function ensureScopes() {
    if (!scopesPromise) {
      scopesPromise = api
        .busScopes()
        .then((res) => {
          const map = {}
          for (const s of res?.data?.Scopes || []) map[s.Scope] = s.ScopeName
          scopes.value = map
        })
        .catch(() => {
          scopesPromise = null // 失敗時下次再試；標籤先用內建名稱
        })
    }
    return scopesPromise
  }

  /** 範圍（縣市）標籤：中文語系用 API 的名稱（臺→台），其他語系用英文 */
  function scopeLabel(code) {
    if (!code) return ''
    const zh = String(i18n.global.locale.value || '').startsWith('zh')
    const builtIn = SCOPE_NAMES[code]
    if (!zh) return builtIn ? builtIn[1] : code
    return toTai(scopes.value[code] || (builtIn && builtIn[0]) || code)
  }

  // 首頁的查詢狀態（離開首頁再回來時保留）
  // near：地圖選站上次的點與半徑 { lat, lng, radius }；nearView、routeView：地圖的中心與縮放（從站牌頁回到地圖時還原）
  // stopView：站牌頁地圖的中心與縮放（重新打開同一個站位的地圖時還原）
  const home = ref({ mode: 'route', q: '', near: null, nearView: null, routeView: null, stopView: null, odNear: null, odNearView: null, od: { from: '', to: '' } })
  // 起訖查詢：home.od＝欄位裡選好的兩端（去別頁再回來、給 AI 助理）；odLabels＝端點字串 → 顯示名稱（選站時記下，重新整理後改用查詢結果的站名）；
  // picks＝選站視窗從路線選的站：代碼 → { route, dir, stop }，再打開時停在那條路線那一站；lastPick＝最後選的那一次，選另一端時接著看同一條路線
  const odLabels = ref({})
  const picks = ref({})
  const lastPick = ref(null)
  function notePick(code, pick) {
    picks.value = { ...picks.value, [code]: pick }
    lastPick.value = pick
  }

  // 站牌代碼（utils/tripEnd.js）→ 所在縣市：代碼裡只有主管的縣市，選好的欄位要寫所在地
  const stopCities = ref({})
  function noteCities(res, groups) {
    const add = {}
    for (const g of groups || []) if (g.City) add[busStationCode(g)] = g.City
    stopCities.value = { ...stopCities.value, ...add }
    return res
  }

  const routeSearch = makeCache((q) => api.busRouteSearch(q, 100))
  const stopSearch = makeCache((q, first) => api.busStopSearch(q, 100, first).then((res) => noteCities(res, res?.data?.Groups)))
  const routeDetail = makeCache((uid) => api.busRouteDetail(uid))
  // 路線班表：不帶日期一次拿整條路線（各子路線、去回程），前端依日期篩選（utils/busTimetable.js）
  const routeTimetable = makeCache((uid) => api.busRouteTimetable({ route: uid }), 20)
  // 路線頁各站票價：子路線＋方向＋變體＋上車站（站序）一組
  const fareFrom = makeCache((params) => api.busFareFrom(params), 40)
  // 路線頁站牌清單的段次緩衝區（整條路線一次）
  const fareZones = makeCache((uid) => api.busFareZones(uid), 20)
  const station = makeCache((uid) => api.busStopStation(uid))
  const stationBy = makeCache((scope, id) => api.busStopStationBy(scope, id))
  const sameName = makeCache((q, scope) => api.busStopSearch(q, 100, scope))
  const stopDetail = makeCache((uids) => api.busStopDetail(uids))
  const nearby = makeCache((lat, lon, radius) => api.busStopNearby(lat, lon, radius, 100).then((res) => noteCities(res, res?.data?.Stations)), 20)
  const odPlan = makeCache((params) => api.busOdPlan(params), 20)

  return {
    scopes,
    ensureScopes,
    scopeLabel,
    home,
    odLabels,
    picks,
    lastPick,
    notePick,
    /** 站牌代碼 → 所在縣市；還不知道時是 undefined */
    cityOf: (code) => stopCities.value[code],
    noteCity: (code, city) => stopCities.value[code] || (stopCities.value = { ...stopCities.value, [code]: city }),
    /** 起訖查詢（key 見 utils/busOd.js 的 odKey） */
    getOdPlan: (key, params) => odPlan.get(key, params),
    peekOdPlan: (key) => odPlan.peek(key),
    searchRoutes: (q) => routeSearch.get(q, q),
    /** first：先列哪些縣市的（代碼，逗號分隔） */
    /** 字不夠的不問後端（會回 400），當成沒有 */
    searchStops: (q, first = '') => (tooShortForStops(q) ? Promise.resolve({ Total: 0, Groups: [] }) : stopSearch.get(`${q}|${first}`, q, first)),
    peekSearch: (mode, q, first = '') => (mode === 'stop' ? stopSearch.peek(`${q}|${first}`) : routeSearch.peek(q)),
    getRoute: (uid) => routeDetail.get(uid, uid),
    peekRoute: (uid) => routeDetail.peek(uid),
    getTimetable: (uid) => routeTimetable.get(uid, uid),
    peekTimetable: (uid) => routeTimetable.peek(uid),
    getFareFrom: (p) => fareFrom.get(`${p.subroute}|${p.direction}|${p.variant}|${p.from}|${p.seq}`, p),
    peekFareFrom: (p) => fareFrom.peek(`${p.subroute}|${p.direction}|${p.variant}|${p.from}|${p.seq}`),
    getFareZones: (uid) => fareZones.get(uid, uid),
    peekFareZones: (uid) => fareZones.peek(uid),
    getStation: (uid) => station.get(uid, uid),
    peekStation: (uid) => station.peek(uid),
    /** 同上，用範圍＋StationID 查 */
    getStationBy: (scope, id) => stationBy.get(`${scope}:${id}`, scope, id),
    getSameName: (q, scope) => (tooShortForStops(q) ? Promise.resolve({ Total: 0, Groups: [] }) : sameName.get(`${scope}|${q}`, q, scope)),
    getStopDetails: (uids) => stopDetail.get(uids.join(','), uids.join(',')),
    /** 附近站位（站位為單位，依距離由近到遠，最多 100 個） */
    getNearby: async (lat, lon, radius) => {
      const a = Number(lat).toFixed(5)
      const b = Number(lon).toFixed(5)
      const key = `${a},${b},${radius}`
      const saved = nearbySaved(key)
      if (saved) return saved
      const data = await nearby.get(key, a, b, radius)
      nearbySave(key, data)
      return data
    },
  }
})
