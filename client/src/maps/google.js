/**
 * Google Maps JavaScript API（介面見 index.js）。打開地圖時才下載，首頁不載入。
 * 金鑰是 client/.env 的 VITE_GOOGLE_MAPS_KEY（瀏覽器金鑰本來就會出現在前端，要在 Google Cloud Console 限制 referrer 與 API）。
 * 金鑰無效或 referrer 不允許時，Google 載入之後才呼叫全域的 gm_authFailure
 */
import { config } from '@/config'

const KEY = config.googleMapsKey

let lib = null
let loading = null
let authFailed = false
const failListeners = new Set()

function language(locale) {
  const l = String(locale || '').toLowerCase()
  if (l.startsWith('zh-cn')) return 'zh-CN'
  if (l.startsWith('zh')) return 'zh-TW'
  return l.slice(0, 2) || 'zh-TW'
}

function script(locale) {
  return new Promise((resolve, reject) => {
    const done = async () => {
      try {
        const g = window.google.maps
        const { Map, Polyline, InfoWindow, Circle } = await g.importLibrary('maps')
        const { Marker } = await g.importLibrary('marker')
        const { LatLngBounds } = await g.importLibrary('core')
        lib = { Map, Marker, Polyline, InfoWindow, Circle, LatLngBounds, Point: g.Point, CIRCLE: g.SymbolPath.CIRCLE, event: g.event }
        resolve()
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
      failListeners.forEach((fn) => fn('auth'))
    }
    const s = document.createElement('script')
    s.async = true
    s.src =
      'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(KEY) +
      '&loading=async&callback=' + cb + '&language=' + language(locale) + '&region=TW'
    s.onerror = () => reject(new Error('load'))
    document.head.appendChild(s)
    setTimeout(() => reject(new Error('timeout')), 20000)
  })
}

/** 標記的畫法（marks.js）→ Marker 的 icon、label */
function markerOptions({ lat, lng, title, z, mark }) {
  const { label } = mark
  return {
    position: { lat, lng },
    title,
    zIndex: z,
    icon: {
      path: mark.path || lib.CIRCLE,
      scale: mark.path ? mark.scale || 1 : mark.circle,
      fillColor: mark.fill,
      fillOpacity: 1,
      strokeColor: mark.stroke,
      strokeWeight: mark.width,
      anchor: new lib.Point(0, 0),
      labelOrigin: new lib.Point(0, label?.y || 0),
    },
    label: label ? { text: label.text, color: label.color, fontSize: '12px', fontWeight: '700', className: label.halo ? 'map-halo' : '' } : null,
  }
}
const lineOptions = ({ points, color, width, opacity }) => ({ path: points, strokeColor: color, strokeWeight: width, strokeOpacity: opacity })
const circleOptions = ({ lat, lng, r, color }) => ({
  center: { lat, lng }, radius: r, strokeColor: color, strokeOpacity: 0.8, strokeWeight: 2, fillColor: color, fillOpacity: 0.08,
})

/** @type {import('./index.js').Provider} */
export const google = {
  nameKey: 'map.name.google',
  usable: () => !!KEY,
  link: (lat, lng) => `https://www.google.com/maps?q=${Number(lat).toFixed(5)},${Number(lng).toFixed(5)}`,

  async load(locale) {
    if (!KEY) throw new Error('no-key')
    if (authFailed) throw new Error('auth')
    loading = loading || script(locale)
    try {
      await loading
    } catch (e) {
      loading = null
      throw e
    }
  },

  onFail(fn) {
    failListeners.add(fn)
    return () => failListeners.delete(fn)
  },

  create(el, { center, zoom, onTap, onZoom, onIdle }) {
    const map = new lib.Map(el, {
      center,
      zoom,
      gestureHandling: 'greedy',
      clickableIcons: false,
      mapTypeControl: false,
      streetViewControl: false,
      fullscreenControl: false,
    })
    const info = new lib.InfoWindow()
    const listeners = [
      map.addListener('click', (e) => e.latLng && onTap({ lat: e.latLng.lat(), lng: e.latLng.lng() })),
      map.addListener('zoom_changed', () => onZoom(map.getZoom() || 0)),
      map.addListener('idle', () => {
        const c = map.getCenter()
        if (c) onIdle({ lat: c.lat(), lng: c.lng(), zoom: map.getZoom() })
      }),
    ]
    const overlay = (native, options) => ({
      native,
      update: (spec) => native.setOptions(options(spec)),
      remove: () => native.setMap(null),
    })
    return {
      marker(spec, tap) {
        const m = new lib.Marker({ map, clickable: !!tap, ...markerOptions(spec) })
        if (tap) m.addListener('click', tap)
        return overlay(m, markerOptions)
      },
      line: (spec) => overlay(new lib.Polyline({ map, clickable: false, ...lineOptions(spec) }), lineOptions),
      circle: (spec) => overlay(new lib.Circle({ map, clickable: false, ...circleOptions(spec) }), circleOptions),
      popup(content, marker) {
        // 每次包一個新的容器，換標記時才會重新量大小
        const box = document.createElement('div')
        box.append(content)
        info.setContent(box)
        info.open({ map, anchor: marker.native })
      },
      closePopup: () => info.close(),
      setView(view) {
        map.setCenter({ lat: view.lat, lng: view.lng })
        map.setZoom(view.zoom)
      },
      fit(points, { padding = 40, maxZoom } = {}) {
        const bounds = new lib.LatLngBounds()
        points.forEach((p) => bounds.extend(p))
        map.fitBounds(bounds, padding)
        // fitBounds 不能限制放多大，停下來再縮回去
        if (maxZoom) lib.event.addListenerOnce(map, 'idle', () => map.getZoom() > maxZoom && map.setZoom(maxZoom))
      },
      resize() {}, // 自己會量容器
      destroy() {
        listeners.forEach((l) => l.remove())
        info.close()
      },
    }
  },
}
