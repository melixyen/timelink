<script setup>
/**
 * 地圖選站（整頁滑出、不記 history，和路線地圖一樣）：參考 railtime busp.html 的找附近站牌流程。
 * - 取一個點：手機定位（打開時先試一次），或直接點地圖；定位被拒絕時就用點地圖
 * - 半徑 250／500／800 公尺，畫出圓圈；打 public_bus_stop/nearby（以站位為單位、由近到遠、最多 100 個）
 * - 每個站位一個標記（和路線地圖同樣的深色標籤，公路客運 THB 的站位用暗紅色）；站位多、或縮小到 16 級以下時改成小圓點
 * - 站位總數超過 100 時提示縮小半徑（後端只回最近的 100 個）
 * - 點標記：站名、距離、站牌數、經過的路線（打 station，有快取），「看這站經過的路線」進站牌頁
 * 點與半徑寫在網址（#/bus?m=stop&map=near&lat=&lng=&r=，用 replace，不多記瀏覽紀錄），從站牌頁按上一頁回來時照網址還原；
 * 縮放與中心點記在 store（bus.home.nearView），同一個點回來時也還原。上一次的點與半徑也留在 store，再打開時直接顯示
 *
 * 起訖查詢的選點（pick＝'from'｜'to'）：網址是 #/bus?m=od&map=od&side=&lat=&lng=&r=，半徑 200／300／500 公尺（預設 300），
 * 下方「用這個範圍」把圓內全部站位當上車點／下車點（emit pickArea）；點標記的「只用這個站位」只用那一個站位（emit pickStation）
 */
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import BusFullPanel from '@/components/bus/BusFullPanel.vue'
import { busDot, busTag, loadGoogleMaps, onAuthFailure } from '@/utils/googleMaps'
import { busName, naturalCmp, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'

const props = defineProps({
  /** 地圖存在（false 時銷毀） */
  alive: { type: Boolean, default: false },
  /** 顯示中；進站牌頁時 alive 但不 visible，地圖原封不動藏著，回上一頁直接顯示 */
  visible: { type: Boolean, default: false },
  /** 起訖查詢的選點：'from'｜'to'（空字串＝一般的地圖選站） */
  pick: { type: String, default: '' },
})
const emit = defineEmits(['close', 'stop', 'pickArea', 'pickStation'])
const { t, locale } = useI18n()
const bus = useBusStore()
const route = useRoute()
const router = useRouter()


const RADII_NEAR = [250, 500, 800]
const RADII_PICK = [200, 300, 500]
const RADII = props.pick ? RADII_PICK : RADII_NEAR
const MAP_KEY = props.pick ? 'od' : 'near'
const DEFAULT_CENTER = { lat: 25.0478, lng: 121.517 } // 台北車站
const TAG_ZOOM = 16
const TAG_MAX = 25 // 站位不多時一律顯示標籤

const state = ref('idle') // idle | loading | ready | failed
const failReason = ref('')
const radius = ref(500)
const point = ref(null)
/** 打開時從網址（沒有就從 store）取點與半徑 */
function readState() {
  const q = route.query
  const r = Number(q.r)
  const last = props.pick ? bus.home.odNear : bus.home.near
  radius.value = RADII.includes(r) ? r : RADII.includes(last?.radius) ? last.radius : props.pick ? 300 : 500
  const lat = Number(q.lat)
  const lng = Number(q.lng)
  if (Number.isFinite(lat) && Number.isFinite(lng) && q.lat !== undefined) point.value = { lat, lng }
  else point.value = last ? { lat: last.lat, lng: last.lng } : null
}
const viewKey = () => (point.value ? `${point.value.lat.toFixed(5)},${point.value.lng.toFixed(5)},${radius.value}` : '')
/** 點、半徑寫回網址（replace，不多一筆瀏覽紀錄） */
function writeState() {
  if (!point.value || !props.visible || route.query.map !== MAP_KEY) return
  const lat = point.value.lat.toFixed(5)
  const lng = point.value.lng.toFixed(5)
  const r = String(radius.value)
  if (route.query.lat === lat && route.query.lng === lng && route.query.r === r) return
  router.replace({ path: route.path, query: { ...route.query, lat, lng, r } })
}
const locating = ref(false)
const locateMsg = ref('')
const querying = ref(false)
const error = ref('')
const result = ref(null)

const mapEl = ref(null)
const G = shallowRef(null)
let map = null
let info = null
let listeners = []
let centerMarker = null
let circle = null
let markers = []
let seq = 0

const shown = computed(() => result.value?.Stations?.length || 0)
const statusText = computed(() => {
  if (locating.value) return t('bus.nearby.locating')
  if (querying.value) return t('common.loading')
  if (error.value) return error.value
  if (!point.value) return locateMsg.value || t('bus.nearby.tap')
  if (!result.value) return ''
  const total = result.value.Total || 0
  if (!total) return t('bus.nearby.none', { r: radius.value })
  if (total > shown.value) return t('bus.nearby.tooMany', { n: total, shown: shown.value })
  return t('bus.nearby.count', { n: total, r: radius.value })
})

function clearStations() {
  markers.forEach((m) => m.setMap(null))
  markers = []
  info?.close()
}

// 公路客運（範圍 THB）的站位用暗紅色，市區公車維持深藍（Melix 2026-12-20）
const COLOR_CITY = { fill: '#13284a', stroke: '#0b1c36' }
const COLOR_THB = { fill: '#8b1e1e', stroke: '#5c1010' }
function styleMarker(m) {
  const zoomed = (map.getZoom() || 0) >= TAG_ZOOM || markers.length <= TAG_MAX
  const c = m.__bus.station.Scope === 'THB' ? COLOR_THB : COLOR_CITY
  if (zoomed) {
    const { icon, label } = busTag(m.__bus.text, { fill: c.fill, stroke: c.stroke, color: '#ffffff' })
    m.setIcon(icon)
    m.setLabel(label)
  } else {
    m.setIcon(busDot(c.fill))
    m.setLabel(null)
  }
}
function restyle() {
  markers.forEach(styleMarker)
}

async function openInfo(m) {
  const s = m.__bus.station
  const box = document.createElement('div')
  box.className = 'bus-gm-info'
  const b = document.createElement('b')
  b.textContent = m.__bus.text
  const small = document.createElement('small')
  small.textContent = `${t('bus.nearby.distance', { m: s.Distance })} · ${t('bus.stopCount', { n: s.StopUIDs.length })}`
  const routes = document.createElement('small')
  routes.textContent = t('common.loading')
  const btn = document.createElement('button')
  btn.type = 'button'
  btn.textContent = props.pick ? t(`bus.od.mapOnly.${props.pick}`) : t('bus.map.stopRoutes')
  // 直接進站牌頁（push）；地圖這一筆留在瀏覽紀錄裡，上一頁會回到地圖。起訖選點時改成只用這個站位
  btn.addEventListener('click', () => (props.pick ? emit('pickStation', s) : emit('stop', s.StopUIDs[0])))
  box.append(b, small, routes, btn)
  info.setContent(box)
  info.open({ map, anchor: m })
  try {
    const st = await bus.getStation(s.StopUIDs[0])
    const names = new Set()
    for (const p of st?.Stops || []) for (const r of p.Routes || []) names.add(busName(r.RouteName))
    const list = [...names].filter(Boolean).sort(naturalCmp)
    routes.textContent = list.length ? list.slice(0, 12).join('、') + (list.length > 12 ? '…' : '') : t('bus.noRoutes')
  } catch {
    routes.textContent = ''
  }
}

function drawPoint(fit = true) {
  if (!map || !point.value) return
  const { Marker, Circle } = G.value
  if (!centerMarker) {
    centerMarker = new Marker({ map, zIndex: 2000, clickable: false, icon: { ...busDot('#d1342f', true), fillColor: '#d1342f' } })
  }
  centerMarker.setPosition(point.value)
  if (!circle) {
    circle = new Circle({ map, clickable: false, strokeColor: '#1767d1', strokeOpacity: 0.8, strokeWeight: 2, fillColor: '#1767d1', fillOpacity: 0.08 })
  }
  circle.setCenter(point.value)
  circle.setRadius(radius.value)
  if (fit) map.fitBounds(circle.getBounds(), 16)
}

async function query(fit = true) {
  if (!point.value) return
  const my = ++seq
  if (props.pick) bus.home.odNear = { ...point.value, radius: radius.value }
  else bus.home.near = { ...point.value, radius: radius.value }
  writeState()
  drawPoint(fit)
  querying.value = true
  error.value = ''
  try {
    const data = await bus.getNearby(point.value.lat, point.value.lng, radius.value)
    if (my !== seq) return
    result.value = data
    drawStations()
  } catch (e) {
    if (my !== seq) return
    result.value = null
    clearStations()
    error.value = apiErrorText(e)
  } finally {
    if (my === seq) querying.value = false
  }
}

function drawStations() {
  clearStations()
  if (!map || !result.value) return
  const { Marker } = G.value
  const list = (result.value.Stations || []).filter((s) => s.Position)
  list.forEach((s, i) => {
    const m = new Marker({
      map,
      position: { lat: s.Position.Lat, lng: s.Position.Lon },
      title: busName(s.StationName),
      zIndex: 1000 - i,
    })
    m.__bus = { station: s, text: busName(s.StationName) || s.StopUIDs[0] }
    m.addListener('click', () => openInfo(m))
    markers.push(m)
  })
  restyle()
}

function setPoint(p) {
  point.value = { lat: Number(p.lat), lng: Number(p.lng) }
  locateMsg.value = ''
  query()
}

function locate() {
  if (!navigator.geolocation) {
    locateMsg.value = t('bus.nearby.noGps')
    return
  }
  locating.value = true
  navigator.geolocation.getCurrentPosition(
    (pos) => {
      locating.value = false
      setPoint({ lat: pos.coords.latitude, lng: pos.coords.longitude })
    },
    () => {
      locating.value = false
      locateMsg.value = t('bus.nearby.denied')
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
  )
}

async function init() {
  state.value = 'loading'
  try {
    G.value = await loadGoogleMaps(locale.value)
    if (!props.alive) return
    await nextTick()
    if (!mapEl.value) return
    map = new G.value.Map(mapEl.value, {
      center: point.value || DEFAULT_CENTER,
      zoom: 16,
      gestureHandling: 'greedy',
      clickableIcons: false,
      mapTypeControl: false,
      streetViewControl: false,
      fullscreenControl: false,
    })
    info = new G.value.InfoWindow()
    listeners.push(map.addListener('zoom_changed', restyle))
    listeners.push(map.addListener('click', (e) => e.latLng && setPoint({ lat: e.latLng.lat(), lng: e.latLng.lng() })))
    // 記下縮放與中心點，從站牌頁回來時還原
    listeners.push(
      map.addListener('idle', () => {
        const c = map.getCenter()
        if (c && point.value) bus.home[props.pick ? 'odNearView' : 'nearView'] = { key: viewKey(), lat: c.lat(), lng: c.lng(), zoom: map.getZoom() }
      }),
    )
    state.value = 'ready'
    const v = bus.home[props.pick ? 'odNearView' : 'nearView']
    if (point.value && v && v.key === viewKey()) {
      map.setCenter({ lat: v.lat, lng: v.lng })
      map.setZoom(v.zoom)
      query(false)
    } else if (point.value) query()
    else locate()
  } catch (e) {
    console.error('[bus nearby map]', e)
    failReason.value = String(e?.message || e || 'error')
    state.value = 'failed'
  }
}

function teardown() {
  seq++
  clearStations()
  listeners.forEach((l) => l.remove())
  listeners = []
  centerMarker = null
  circle = null
  map = null
  info = null
  querying.value = false
  if (state.value !== 'failed') state.value = 'idle'
}

// 第一次顯示時建地圖；藏起來（進站牌頁）不動；alive 變 false 才銷毀
watch(
  () => [props.alive, props.visible],
  ([alive, visible]) => {
    if (!alive) {
      if (state.value !== 'idle' || map) teardown()
      return
    }
    if (visible && !map && state.value !== 'loading') {
      readState()
      nextTick(init)
    }
  },
  { immediate: true },
)
function setRadius(r) {
  if (radius.value === r) return
  radius.value = r
  if (point.value && map) query()
}
/** 起訖選點：圓內全部站位 */
function confirmArea() {
  if (!point.value || !result.value?.Total) return
  emit('pickArea', { lat: point.value.lat, lng: point.value.lng, r: radius.value, count: result.value.Total })
}
const offAuth = onAuthFailure(() => {
  failReason.value = 'auth'
  state.value = 'failed'
})
onBeforeUnmount(() => {
  offAuth()
  teardown()
})
</script>

<template>
  <BusFullPanel :alive="alive" :visible="visible" :title="pick ? t(`bus.od.mapTitle.${pick}`) : t('bus.nearby.title')" @close="emit('close')">
    <div class="bus-nb">
      <div class="bus-nb__bar">
        <div class="v3-seg bus-nb__radius" role="radiogroup" :aria-label="t('bus.nearby.radius')">
          <button
            v-for="r in RADII"
            :key="r"
            type="button"
            role="radio"
            :class="{ 'is-on': radius === r }"
            :aria-checked="radius === r ? 'true' : 'false'"
            @click="setRadius(r)"
          >
            {{ t('bus.nearby.meters', { r }) }}
          </button>
        </div>
        <button type="button" class="bus-tool bus-nb__gps" :disabled="locating || state !== 'ready'" @click="locate">
          <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <circle cx="12" cy="12" r="4" /><path d="M12 2v3M12 19v3M2 12h3M19 12h3" />
          </svg>
          {{ t('bus.nearby.myLocation') }}
        </button>
      </div>

      <div v-if="pick" class="bus-nb__pick">
        <button type="button" class="bus-nb__use" :disabled="!result || !result.Total || querying" @click="confirmArea">
          {{ result && result.Total ? t(`bus.od.mapUse.${pick}`, { n: result.Total, r: radius }) : t('bus.od.mapTap') }}
        </button>
      </div>

      <p v-if="state === 'failed'" class="bus-msg">
        {{ t('bus.nearby.failed') }}
        <small class="bus-nb__why">（{{ failReason }}）</small>
      </p>
      <div v-else class="bus-nb__wrap">
        <div ref="mapEl" class="bus-nb__map" role="application" :aria-label="t('bus.nearby.title')" />
        <train-spinner v-if="state === 'loading'" class="bus-nb__spin" :text="t('common.loading')" />
        <p v-if="statusText" class="bus-nb__status" :class="{ 'is-warn': result && result.Total > shown }" aria-live="polite">
          {{ statusText }}
        </p>
      </div>
    </div>
  </BusFullPanel>
</template>

<style scoped>
.bus-nb {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.bus-nb__bar {
  flex: none;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 0 12px 8px;
}
.bus-nb__radius {
  flex: 1;
  grid-template-columns: repeat(3, 1fr);
}
.bus-nb__gps {
  flex: none;
}
.bus-nb__gps:disabled {
  opacity: 0.5;
  cursor: default;
}
.bus-nb__wrap {
  position: relative;
  flex: 1;
  min-height: 300px;
}
.bus-nb__map {
  position: absolute;
  inset: 0;
  background: var(--v3-bg);
}
.bus-nb__spin {
  position: absolute;
  top: 40%;
  left: 50%;
  transform: translate(-50%, -50%);
}
.bus-nb__status {
  position: absolute;
  left: 10px;
  right: 10px;
  bottom: calc(14px + env(safe-area-inset-bottom, 0px));
  margin: 0 auto;
  max-width: 420px;
  padding: 8px 12px;
  border-radius: 10px;
  background: rgba(19, 40, 74, 0.9);
  color: #fff;
  font-size: 13px;
  line-height: 1.5;
  text-align: center;
  pointer-events: none;
}
.bus-nb__status.is-warn {
  background: rgba(138, 90, 0, 0.92);
}
.bus-nb__pick {
  flex: none;
  padding: 0 12px 8px;
}
.bus-nb__use {
  width: 100%;
  min-height: 44px;
  border: 0;
  border-radius: 10px;
  background: var(--v3-blue);
  color: #fff;
  font-size: 15px;
  font-weight: 700;
  cursor: pointer;
}
.bus-nb__use:disabled {
  background: var(--v3-line);
  color: var(--v3-text-2);
  cursor: default;
}
.bus-nb__use:focus-visible {
  outline: 2.5px solid var(--v3-navy);
  outline-offset: 2px;
}
.bus-nb__why {
  color: var(--v3-text-3);
  font-size: 11.5px;
}
</style>
