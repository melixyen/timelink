<script setup>
/**
 * 首頁的地圖選站：點地圖一個位置（或目前位置），把方圓 400 公尺內的車站與公車站位畫出來，用形狀和顏色分辨是哪一種站（utils/stationMark.js）。
 * 下方（桌機在右邊）是同樣內容的清單，近的在前；點標記是在清單裡標出那一站，按「用這一站」或直接點清單就選定。
 * 也可以不選站、直接用這個位置。車站在本地算距離，站位來自 public_bus_stop/nearby
 */
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BusFullPanel from '@/components/bus/BusFullPanel.vue'
import StationMark from '@/components/trip/StationMark.vue'
import V3Icon from '@/components/V3Icon.vue'
import { busName, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { usesOf, useTripSearchStore } from '@/stores/tripSearch'
import { apiErrorText } from '@/utils/apiError'
import { nameOf } from '@/utils/format'
import { busDot, loadGoogleMaps, onAuthFailure } from '@/utils/googleMaps'
import { MARK_KINDS, busKind, markColor, markShape, railKind } from '@/utils/stationMark'
import { busStationCode, geoCode, parseEnd, stationsNear } from '@/utils/tripEnd'

const open = defineModel({ type: Boolean, default: false })
const props = defineProps({
  /** 選哪一端：from｜to */
  side: { type: String, required: true },
  /** 那一端目前的代碼：打開時地圖停在那裡 */
  code: { type: String, default: '' },
})
/** 選定：代碼、名稱 */
const emit = defineEmits(['pick'])

const RADIUS = 400
const DEFAULT_CENTER = { lat: 25.0478, lng: 121.517 } // 台北車站

const { t, locale } = useI18n()
const info = usePublicInfoStore()
const lines = usePublicLineStore()
const stations = usePublicStationStore()
const bus = useBusStore()
const { form } = useTripSearchStore()
const uses = computed(() => usesOf(form))
const title = computed(() => t(`trip.map.title.${props.side}`))

const state = ref('idle') // idle | loading | ready | failed
const point = ref(null)
const busList = ref([])
const loading = ref(false)
const error = ref('')
const locating = ref(false)
const picked = ref('')
const mapEl = ref(null)
const listEl = ref(null)
const G = shallowRef(null)
let map = null
let circle = null
let center = null
let markers = []
let seq = 0

const rail = computed(() => {
  if (!uses.value.rail || !point.value) return []
  return stationsNear(stations.stations, point.value.lat, point.value.lng, RADIUS).map(({ station: s, meters }) => {
    const kind = railKind(s.System)
    return {
      code: s.StationUID, kind, name: nameOf(s.StationName), meters, pos: s.Position,
      color: kind === 'tra' || kind === 'thsr' ? markColor(kind) : lines.lineColor((s.Lines || [])[0]),
      sub: [info.systemName(s.System), (s.Lines || []).map((uid) => lines.lineName(uid)).join('、')].filter(Boolean).join('・'),
    }
  })
})
const stops = computed(() => (uses.value.bus ? busList.value : []).filter((g) => g.Position).map((g) => {
  const kind = busKind(g.Scope)
  return {
    code: busStationCode(g), kind, name: busName(g.StationName), meters: g.Distance, pos: g.Position, color: markColor(kind),
    sub: [bus.scopeLabel(g.City || g.Scope), t(`trip.kind.${kind}`), t('bus.stopCount', { n: g.StopUIDs.length })].join('・'),
  }
}))
const list = computed(() => [...rail.value, ...stops.value].sort((a, b) => a.meters - b.meters))
const legend = computed(() => MARK_KINDS.filter((k) => uses.value[k.use]))
const status = computed(() => {
  if (locating.value) return t('bus.board.locating')
  if (error.value) return error.value
  if (!point.value) return t('trip.map.tap', { r: RADIUS })
  if (loading.value) return t('common.loading')
  return list.value.length ? t('trip.map.count', { n: list.value.length, r: RADIUS }) : t('trip.map.none', { r: RADIUS })
})

function clearMarks() {
  markers.forEach((m) => m.setMap(null))
  markers = []
}
/** 站牌一多，名字會疊在一起：超過這個數量時只寫車站和標出來的那一站 */
const NAMES_MAX = 12
function draw() {
  clearMarks()
  if (!map) return
  const all = list.value.length <= NAMES_MAX
  const named = new Set()
  const { Marker } = G.value
  const g = window.google.maps
  list.value.forEach((x, i) => {
    const on = x.code === picked.value
    // 同名的（台鐵、高鐵、捷運的台北車站）只寫一次
    const label = on || ((all || !['city', 'intercity'].includes(x.kind)) && !named.has(x.name))
    if (label) named.add(x.name)
    const m = new Marker({
      map,
      position: { lat: x.pos.Lat, lng: x.pos.Lon },
      title: `${x.name}（${x.sub}）`,
      zIndex: on ? 3000 : 1000 - i,
      icon: { path: markShape(x.kind), fillColor: x.color, fillOpacity: 1, strokeColor: on ? '#ffd36b' : '#ffffff', strokeWeight: on ? 4 : 2, scale: on ? 1.35 : 1, labelOrigin: new g.Point(0, 20) },
      label: label ? { text: x.name, color: '#13284a', fontSize: '12px', fontWeight: '700', className: 'trip-map-name' } : undefined,
    })
    m.addListener('click', () => choose(x.code))
    markers.push(m)
  })
}
watch([list, picked], draw)

/** 標出一站：地圖上變大、清單捲到它 */
async function choose(code) {
  picked.value = code
  await nextTick()
  listEl.value?.querySelector('.is-on')?.scrollIntoView({ block: 'nearest' })
}
function use(x) {
  emit('pick', x.code, x.name)
  open.value = false
}
function usePoint() {
  emit('pick', geoCode(point.value.lat, point.value.lng))
  open.value = false
}

async function setPoint(p, fit = true) {
  point.value = p
  picked.value = ''
  error.value = ''
  busList.value = []
  const my = ++seq
  if (map) {
    const { Marker, Circle } = G.value
    center = center || new Marker({ map, zIndex: 2000, clickable: false, icon: { ...busDot('#d1342f', true), fillColor: '#d1342f' } })
    center.setPosition(p)
    circle = circle || new Circle({ map, clickable: false, strokeColor: '#1767d1', strokeOpacity: 0.8, strokeWeight: 2, fillColor: '#1767d1', fillOpacity: 0.08, radius: RADIUS })
    circle.setCenter(p)
    if (fit) map.fitBounds(circle.getBounds(), 8)
  }
  if (!uses.value.bus) return
  loading.value = true
  try {
    const d = await bus.getNearby(p.lat, p.lng, RADIUS)
    if (my === seq) busList.value = d?.Stations || []
  } catch (e) {
    if (my === seq) error.value = apiErrorText(e)
  } finally {
    if (my === seq) loading.value = false
  }
}
function locate() {
  if (!navigator.geolocation) {
    error.value = t('bus.board.noGps')
    return
  }
  locating.value = true
  error.value = ''
  const was = point.value
  navigator.geolocation.getCurrentPosition(
    ({ coords }) => {
      locating.value = false
      // 等定位時已經在地圖上點了別的位置：不拉走
      if (open.value && point.value === was) setPoint({ lat: coords.latitude, lng: coords.longitude })
    },
    () => {
      locating.value = false
      if (open.value && !point.value) error.value = t('bus.nearby.denied')
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
  )
}

/** 打開時停在哪裡：目前選的那一站，沒有的話用目前位置 */
function startAt() {
  const e = parseEnd(props.code)
  if (e?.kind === 'geo') return { lat: e.lat, lng: e.lon }
  const pos = e?.kind === 'rail' && stations.stationMap.get(e.uid)?.Position
  return pos ? { lat: pos.Lat, lng: pos.Lon } : point.value
}
async function init() {
  state.value = 'loading'
  const p = startAt()
  if (p) setPoint(p)
  else locate()
  try {
    G.value = await loadGoogleMaps(locale.value)
    await nextTick()
    if (!open.value || !mapEl.value) return
    map = new G.value.Map(mapEl.value, {
      center: point.value || DEFAULT_CENTER, zoom: 16, gestureHandling: 'greedy', clickableIcons: false, mapTypeControl: false, streetViewControl: false, fullscreenControl: false,
    })
    map.addListener('click', (e) => e.latLng && setPoint({ lat: e.latLng.lat(), lng: e.latLng.lng() }, false))
    state.value = 'ready'
    if (point.value) setPoint(point.value)
  } catch (e) {
    console.error('[trip map]', e)
    if (open.value) state.value = 'failed'
  }
}
function teardown() {
  seq += 1
  clearMarks()
  map = circle = center = null
  busList.value = []
  loading.value = false
  error.value = ''
  state.value = 'idle'
}
watch(open, (v) => (v ? nextTick(init) : teardown()))
const offAuth = onAuthFailure(() => {
  if (open.value) state.value = 'failed'
})
onBeforeUnmount(() => {
  offAuth()
  teardown()
})
</script>

<template>
  <BusFullPanel :alive="open" :visible="open" :title="title" @close="open = false">
    <div class="tmp">
      <div class="tmp__map">
        <p v-if="state === 'failed'" class="tmp__msg">{{ t('bus.nearby.failed') }}</p>
        <div v-show="state !== 'failed'" ref="mapEl" class="tmp__gm" role="application" :aria-label="title" />
        <train-spinner v-if="state === 'loading'" class="tmp__spin" :text="t('common.loading')" />
        <button type="button" class="tmp__gps" :disabled="locating" @click="locate"><V3Icon name="locate" :size="16" />{{ t('bus.nearby.myLocation') }}</button>
      </div>
      <section class="tmp__side">
        <ul class="tmp__legend" :aria-label="t('trip.map.legend')">
          <li v-for="k in legend" :key="k.kind"><StationMark :kind="k.kind" :size="16" />{{ t(k.key) }}</li>
        </ul>
        <div class="tmp__bar">
          <p aria-live="polite">{{ status }}</p>
          <button v-if="point" type="button" class="tmp__point" @click="usePoint">{{ t('trip.map.usePoint') }}</button>
        </div>
        <ul ref="listEl" class="tmp__list">
          <li v-for="x in list" :key="x.code" :class="{ 'is-on': x.code === picked }">
            <button type="button" @click="use(x)">
              <StationMark :kind="x.kind" :color="x.color" :size="22" />
              <span class="tmp__n"><b>{{ x.name }}</b><small>{{ x.sub }}</small></span>
              <span class="tmp__m bc">{{ x.meters }} m</span>
              <span v-if="x.code === picked" class="tmp__use">{{ t('trip.map.use') }}</span>
            </button>
          </li>
        </ul>
      </section>
    </div>
  </BusFullPanel>
</template>

<style scoped>
.tmp {
  display: grid;
  grid-template-rows: minmax(200px, 1fr) minmax(0, 46%);
  height: 100%;
  min-height: 0;
}
.tmp__map {
  position: relative;
  min-height: 0;
  background: #e6ebf2;
}
.tmp__gm {
  position: absolute;
  inset: 0;
}
.tmp__msg {
  margin: 0;
  padding: 60px 16px 16px;
  font-size: 14px;
  text-align: center;
  color: var(--v3-text-2);
}
.tmp__spin {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
}
.tmp__gps {
  position: absolute;
  left: 10px;
  top: 10px;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-height: 40px;
  padding: 6px 12px;
  border: 0;
  border-radius: 999px;
  background: #fff;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 13px;
  font-weight: 700;
  box-shadow: 0 2px 8px rgba(11, 28, 54, 0.28);
  cursor: pointer;
}
.tmp__side {
  display: flex;
  flex-direction: column;
  min-height: 0;
  background: #fff;
  box-shadow: 0 -4px 14px rgba(11, 28, 54, 0.12);
}
.tmp__legend {
  display: flex;
  flex-wrap: wrap;
  gap: 3px 10px;
  margin: 0;
  padding: 8px 12px 6px;
  list-style: none;
  font-size: 12px;
  color: var(--v3-text-2);
}
.tmp__legend li {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}
.tmp__bar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0 12px 8px;
  border-bottom: 1px solid var(--v3-line-3);
}
.tmp__bar p {
  flex: 1;
  margin: 0;
  font-size: 13px;
  font-weight: 700;
}
.tmp__point {
  flex: none;
  min-height: 38px;
  padding: 5px 12px;
  border: 1px solid var(--v3-blue);
  border-radius: 10px;
  background: #fff;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.tmp__list {
  flex: 1;
  min-height: 0;
  margin: 0;
  padding: 4px 6px calc(8px + env(safe-area-inset-bottom));
  overflow: auto;
  list-style: none;
}
.tmp__list button {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  min-height: 48px;
  padding: 5px 8px;
  border: 0;
  border-radius: 10px;
  background: none;
  color: var(--v3-text);
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.tmp__list button:hover {
  background: var(--v3-bg);
}
.tmp__list .is-on button {
  background: #ffefb8;
}
.tmp__n {
  flex: 1;
  min-width: 0;
}
.tmp__n b,
.tmp__n small {
  display: block;
  line-height: 1.35;
  overflow-wrap: anywhere;
}
.tmp__n small {
  font-size: 12px;
  color: var(--v3-text-3);
}
.tmp__m {
  flex: none;
  font-size: 14px;
  color: var(--v3-text-2);
}
.tmp__use {
  flex: none;
  padding: 5px 9px;
  border-radius: 8px;
  background: var(--v3-blue);
  color: #fff;
  font-size: 12px;
  font-weight: 700;
}
.tmp button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -2px;
}
@media (min-width: 1024px) {
  .tmp {
    grid-template-columns: minmax(0, 1fr) 380px;
    grid-template-rows: minmax(0, 1fr);
  }
}
</style>

<style>
/* 面板的標題列：整頁面板本身沒有留邊 */
.v3-sheet.is-right:has(.tmp) .v3-sheet__head {
  margin: 0;
  padding: 8px 10px 8px 16px;
}
/* 地圖標記下方的站名（Google 地圖自己畫的元素，scoped 選不到）：白色描邊，壓在地圖上也看得清楚 */
.trip-map-name {
  text-shadow: 0 0 2px #fff, 0 0 2px #fff, 0 0 3px #fff, 0 0 4px #fff;
}
</style>
