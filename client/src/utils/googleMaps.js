/**
 * Google Maps JavaScript API 的延遲載入（開發指引 bus_d2 §10）：打開地圖時才注入 script，首頁不載入。
 * 金鑰在 client/.env 的 VITE_GOOGLE_MAPS_KEY（瀏覽器金鑰本來就會出現在前端，要在 Google Cloud Console 限制 referrer 與 API）；
 * 沒設金鑰時 hasMapsKey() 是 false，呼叫端改用「在 Google 地圖開啟」外連。
 * 金鑰無效或 referrer 不允許時 Google 會呼叫全域的 gm_authFailure：onAuthFailure() 註冊的函式會被通知，讓畫面退回外連
 */

export const MAPS_KEY = (import.meta.env.VITE_GOOGLE_MAPS_KEY || '').trim()
export const hasMapsKey = () => !!MAPS_KEY

let loading = null
let authFailed = false
const authListeners = new Set()

export function onAuthFailure(fn) {
  if (authFailed) fn()
  authListeners.add(fn)
  return () => authListeners.delete(fn)
}

function mapsLanguage(locale) {
  const l = String(locale || '').toLowerCase()
  if (l.startsWith('zh-cn')) return 'zh-CN'
  if (l.startsWith('zh')) return 'zh-TW'
  return l.slice(0, 2) || 'zh-TW'
}

/**
 * 載入並回傳 { Map, Marker, Polyline, InfoWindow, LatLngBounds, SymbolPath }。
 * 同時只有一個載入中的請求；失敗（連不上、逾時）後下次再試
 */
export function loadGoogleMaps(locale) {
  if (!MAPS_KEY) return Promise.reject(new Error('no-key'))
  if (authFailed) return Promise.reject(new Error('auth'))
  if (loading) return loading
  loading = new Promise((resolve, reject) => {
    const done = async () => {
      try {
        const g = window.google.maps
        const { Map, Polyline, InfoWindow } = await g.importLibrary('maps')
        const { Marker } = await g.importLibrary('marker')
        const { LatLngBounds } = await g.importLibrary('core')
        resolve({ Map, Marker, Polyline, InfoWindow, LatLngBounds, SymbolPath: g.SymbolPath, event: g.event })
      } catch (e) {
        reject(e)
      }
    }
    if (window.google?.maps?.importLibrary) {
      done()
      return
    }
    const cb = '__timelinkMapsReady'
    window[cb] = () => {
      delete window[cb]
      done()
    }
    window.gm_authFailure = () => {
      authFailed = true
      authListeners.forEach((fn) => fn())
    }
    const s = document.createElement('script')
    s.async = true
    s.src =
      'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(MAPS_KEY) +
      '&loading=async&callback=' + cb + '&language=' + mapsLanguage(locale) + '&region=TW'
    s.onerror = () => reject(new Error('load'))
    document.head.appendChild(s)
    setTimeout(() => reject(new Error('timeout')), 20000)
  }).catch((e) => {
    loading = null
    throw e
  })
  return loading
}

/** 在 Google 地圖開啟某一點（免金鑰） */
export const gmapUrl = (lat, lon) => `https://www.google.com/maps?q=${Number(lat).toFixed(5)},${Number(lon).toFixed(5)}`
