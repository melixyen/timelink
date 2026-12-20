<script setup>
/**
 * 路線地圖（整頁滑出、不記 history）：把這條路線的所有站牌用自己的標記畫在 Google 地圖上，站與站之間連線。
 * 參考 railtime 的 busp.html：標記是「站序. 站名」的深色標籤（下緣有尖角指向站牌位置），返程用另一個顏色。
 * - 預設只畫目前的方向（子路線／變體），可切換成去回程都畫
 * - 縮小到 15 級以下標籤會擠在一起，改成小圓點；起訖站與高亮站一律顯示標籤
 * - 高亮站（從站牌頁過來的 hl）放大、黃底，地圖先以它為中心；沒有時縮放到看得到全部站牌
 * - 點標記出現小視窗：站名、站序、看這站經過的路線（關掉地圖、進站牌頁）、在 Google 地圖開啟
 * - 載入失敗、金鑰無效或 referrer 不允許時，退回每站一個「在 Google 地圖開啟」的清單
 */
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBusStore } from '@/stores/bus'
import BusFullPanel from '@/components/bus/BusFullPanel.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import { gmapUrl, loadGoogleMaps, onAuthFailure } from '@/utils/googleMaps'

const props = defineProps({
  /** 地圖存在（false 時銷毀） */
  alive: { type: Boolean, default: false },
  /** 顯示中；進站牌頁時 alive 但不 visible，地圖原封不動藏著 */
  visible: { type: Boolean, default: false },
  /** 去回程都看（網址 mapAll=1，由路線頁管） */
  all: { type: Boolean, default: false },
  title: { type: String, default: '' },
  /** [{ dir, label, stops: [{ uid, name, seq, lat, lon }] }]；第一個是目前的方向 */
  groups: { type: Array, default: () => [] },
  hl: { type: String, default: '' },
  /** 這張地圖的識別（路線＋子路線＋變體）：從站牌頁回來時，同一張地圖還原縮放與中心點 */
  viewKey: { type: String, default: '' },
})
const emit = defineEmits(['close', 'stop', 'update:all'])
const { t, locale } = useI18n()

const bus = useBusStore()
const showAll = computed(() => props.all)
function setAll(v) {
  if (v !== showAll.value) emit('update:all', v)
}
const fullKey = () => `${props.viewKey}|${showAll.value ? 1 : 0}`
const state = ref('idle') // idle | loading | ready | failed
const failReason = ref('') // 失敗原因（畫面上小字顯示，方便回報）
const mapEl = ref(null)
const G = shallowRef(null)
let map = null
let overlays = []
let info = null
let zoomListener = null
let idleListener = null

const COLORS = ['#1767d1', '#c0392b']
const TAG_ZOOM = 15

const drawn = computed(() => (showAll.value ? props.groups : props.groups.slice(0, 1)))
const fallbackList = computed(() =>
  (props.groups[0]?.stops || []).filter((s) => Number.isFinite(s.lat) && Number.isFinite(s.lon)),
)

let measureCtx = null
function textWidth(text) {
  if (!measureCtx) measureCtx = document.createElement('canvas').getContext('2d')
  measureCtx.font = '700 12px system-ui, -apple-system, "Noto Sans TC", sans-serif'
  return measureCtx.measureText(text).width
}
/** 標籤形狀：圓角矩形＋下緣尖角，尖角尖端在 (0,0) 對準站牌 */
function tagIcon(text, fill, stroke) {
  const w = Math.ceil(textWidth(text) / 2) + 7
  const path = `M ${-w} -27 L ${w} -27 L ${w} -7 L 5 -7 L 0 0 L -5 -7 L ${-w} -7 Z`
  return {
    path,
    fillColor: fill,
    fillOpacity: 1,
    strokeColor: stroke,
    strokeWeight: 1.5,
    scale: 1,
    labelOrigin: new window.google.maps.Point(0, -17),
    anchor: new window.google.maps.Point(0, 0),
  }
}
function dotIcon(color, big) {
  return {
    path: G.value.SymbolPath.CIRCLE,
    scale: big ? 7 : 4.5,
    fillColor: '#fff',
    fillOpacity: 1,
    strokeColor: color,
    strokeWeight: big ? 4 : 3,
  }
}

function clear() {
  overlays.forEach((o) => o.setMap(null))
  overlays = []
  info?.close()
}

function styleMarker(m) {
  const d = m.__bus
  const zoomed = (map.getZoom() || 0) >= TAG_ZOOM
  const showTag = zoomed || d.isHl || d.isEnd
  if (showTag) {
    const fill = d.isHl ? '#ffd36b' : d.color
    const textColor = d.isHl ? '#13284a' : '#ffffff'
    m.setIcon(tagIcon(d.text, fill, d.isHl ? '#13284a' : '#0b1c36'))
    m.setLabel({ text: d.text, color: textColor, fontSize: '12px', fontWeight: '700' })
  } else {
    m.setIcon(dotIcon(d.color, false))
    m.setLabel(null)
  }
}

function openInfo(m) {
  const d = m.__bus
  const box = document.createElement('div')
  box.className = 'bus-gm-info'
  const b = document.createElement('b')
  b.textContent = d.name
  const small = document.createElement('small')
  small.textContent = `${d.label} · ${t('bus.map.seq', { n: d.seq })}`
  const btn = document.createElement('button')
  btn.type = 'button'
  btn.textContent = t('bus.map.stopRoutes')
  // 直接進站牌頁（push）；地圖這一筆留在瀏覽紀錄裡，上一頁會回到地圖
  btn.addEventListener('click', () => emit('stop', d.uid))
  const a = document.createElement('a')
  a.href = gmapUrl(d.lat, d.lon)
  a.target = '_blank'
  a.rel = 'noopener'
  a.textContent = t('bus.map.open')
  box.append(b, small, btn, a)
  info.setContent(box)
  info.open({ map, anchor: m })
}

function draw(restore = false) {
  if (!map || !G.value) return
  clear()
  const { Marker, Polyline, LatLngBounds } = G.value
  const bounds = new LatLngBounds()
  let hlPos = null
  drawn.value.forEach((g, gi) => {
    const color = COLORS[gi % COLORS.length]
    const pts = g.stops.filter((s) => Number.isFinite(s.lat) && Number.isFinite(s.lon))
    if (!pts.length) return
    overlays.push(
      new Polyline({
        map,
        path: pts.map((s) => ({ lat: s.lat, lng: s.lon })),
        strokeColor: color,
        strokeOpacity: 0.75,
        strokeWeight: 4,
        clickable: false,
      }),
    )
    pts.forEach((s, i) => {
      const isHl = gi === 0 && s.uid === props.hl
      const m = new Marker({
        map,
        position: { lat: s.lat, lng: s.lon },
        title: `${s.seq}. ${s.name}`,
        zIndex: isHl ? 1000 : i === 0 || i === pts.length - 1 ? 500 : 100 + (gi === 0 ? 50 : 0),
        optimized: true,
      })
      m.__bus = { ...s, text: `${s.seq}. ${s.name}`, color, isHl, isEnd: i === 0 || i === pts.length - 1, label: g.label }
      m.addListener('click', () => openInfo(m))
      styleMarker(m)
      overlays.push(m)
      bounds.extend({ lat: s.lat, lng: s.lon })
      if (isHl) hlPos = { lat: s.lat, lng: s.lon }
    })
  })
  const v = bus.home.routeView
  if (restore && v && v.key === fullKey()) {
    map.setCenter({ lat: v.lat, lng: v.lng })
    map.setZoom(v.zoom)
  } else if (hlPos) {
    map.setCenter(hlPos)
    map.setZoom(16)
  } else if (!bounds.isEmpty()) {
    map.fitBounds(bounds, 40)
  }
}
function restyle() {
  overlays.forEach((o) => o.__bus && styleMarker(o))
}

async function init() {
  state.value = 'loading'
  try {
    G.value = await loadGoogleMaps(locale.value)
    if (!props.alive) return
    await nextTick()
    if (!mapEl.value) return
    map = new G.value.Map(mapEl.value, {
      center: { lat: 23.7, lng: 121 },
      zoom: 8,
      gestureHandling: 'greedy',
      clickableIcons: false,
      mapTypeControl: false,
      streetViewControl: false,
      fullscreenControl: false,
    })
    info = new G.value.InfoWindow()
    zoomListener = map.addListener('zoom_changed', restyle)
    idleListener = map.addListener('idle', () => {
      const c = map?.getCenter()
      if (c) bus.home.routeView = { key: fullKey(), lat: c.lat(), lng: c.lng(), zoom: map.getZoom() }
    })
    state.value = 'ready'
    draw(true)
  } catch (e) {
    console.error('[bus map]', e)
    failReason.value = String(e?.message || e || 'error')
    state.value = 'failed'
  }
}

function teardown() {
  clear()
  zoomListener?.remove()
  zoomListener = null
  idleListener?.remove()
  idleListener = null
  map = null
  info = null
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
    if (visible && !map && state.value !== 'loading') nextTick(init)
  },
  { immediate: true },
)
watch([showAll, () => props.groups, () => props.hl], () => draw())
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
  <BusFullPanel :alive="alive" :visible="visible" :title="title || t('bus.map.title')" @close="emit('close')">
    <div class="bus-gm">
      <div v-if="groups.length > 1 && state !== 'failed'" class="bus-gm__bar">
        <div class="v3-seg" role="radiogroup" :aria-label="t('bus.direction')">
          <button type="button" role="radio" :class="{ 'is-on': !showAll }" :aria-checked="!showAll ? 'true' : 'false'" @click="setAll(false)">
            {{ groups[0].label }}
          </button>
          <button type="button" role="radio" :class="{ 'is-on': showAll }" :aria-checked="showAll ? 'true' : 'false'" @click="setAll(true)">
            {{ t('bus.map.both') }}
          </button>
        </div>
        <p v-if="showAll" class="bus-gm__legend">
          <span v-for="(g, i) in groups" :key="g.dir"><i :style="{ background: COLORS[i % COLORS.length] }" />{{ g.label }}</span>
        </p>
      </div>

      <template v-if="state === 'failed'">
        <div class="bus-gm__fail">
          <p class="bus-msg">
            {{ t('bus.map.failed') }}
            <small v-if="failReason" class="bus-gm__why">（{{ failReason }}）</small>
          </p>
          <ol class="bus-gm__list">
            <li v-for="s in fallbackList" :key="`${s.uid}-${s.seq}`" :class="{ 'is-current': s.uid === hl }">
              <a :href="gmapUrl(s.lat, s.lon)" target="_blank" rel="noopener">
                <BusIcon name="pin" :size="16" class="bus-gm__pin" />
                <span>{{ s.seq }}. {{ s.name }}</span>
                <BusIcon name="ext" :size="14" />
              </a>
            </li>
          </ol>
        </div>
      </template>
      <div v-else class="bus-gm__wrap">
        <div ref="mapEl" class="bus-gm__map" role="application" :aria-label="title" />
        <train-spinner v-if="state === 'loading'" class="bus-gm__spin" :text="t('common.loading')" />
      </div>
    </div>
  </BusFullPanel>
</template>

<style scoped>
.bus-gm {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.bus-gm__bar {
  flex: none;
  padding: 0 12px 8px;
  display: grid;
  gap: 6px;
}
.bus-gm__legend {
  margin: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  font-size: 12.5px;
  color: var(--v3-text-2);
}
.bus-gm__legend i {
  display: inline-block;
  width: 18px;
  height: 4px;
  border-radius: 2px;
  margin-right: 5px;
  vertical-align: middle;
}
.bus-gm__wrap {
  position: relative;
  flex: 1;
  min-height: 300px;
}
.bus-gm__map {
  position: absolute;
  inset: 0;
  background: var(--v3-bg);
}
.bus-gm__spin {
  position: absolute;
  top: 40%;
  left: 50%;
  transform: translate(-50%, -50%);
}
.bus-gm__fail {
  padding: 0 12px 16px;
  display: grid;
  gap: 10px;
  overflow-y: auto;
}
.bus-gm__list {
  list-style: none;
  margin: 0;
  padding: 0;
  border: 1px solid var(--v3-line-3);
  border-radius: 10px;
}
.bus-gm__list li + li {
  border-top: 1px solid var(--v3-line-3);
}
.bus-gm__list li.is-current {
  background: #fff7df;
}
.bus-gm__list a {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 12px;
  color: inherit;
  text-decoration: none;
  font-size: 14.5px;
}
.bus-gm__list a span {
  flex: 1;
}
.bus-gm__why {
  color: var(--v3-text-3);
  font-size: 11.5px;
}
.bus-gm__pin {
  color: #d1342f;
}
:global(.bus-gm-info) {
  display: grid;
  gap: 4px;
  min-width: 150px;
  font: 13px/1.4 system-ui, sans-serif;
  color: #1f2a3d;
}
:global(.bus-gm-info b) {
  font-size: 15px;
}
:global(.bus-gm-info small) {
  color: #6b7a90;
}
:global(.bus-gm-info button) {
  margin-top: 4px;
  appearance: none;
  border: 0;
  border-radius: 8px;
  background: #0f52ad;
  color: #fff;
  font: inherit;
  font-weight: 700;
  padding: 7px 10px;
  cursor: pointer;
}
:global(.bus-gm-info a) {
  color: #0f52ad;
  font-size: 12.5px;
}
</style>
