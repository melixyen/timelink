<script setup>
/**
 * 站牌頁地圖（有地圖金鑰時；整頁滑出，網址帶 map=1，由站牌頁管）。
 * Melix 2026-12-23：看站牌的地圖就是專注看這支站牌的位置，不要畫其他站位 —— 所以只畫這個站位自己的站牌，不打 nearby。
 * - 同一座標的站牌合成一個標記（utils/busStopMap.js groupStopPoles）；標籤是「往 X」，還有其他去向時加「+n」，只有終點時寫「終點站」
 * - 公路客運（THB）的標記用暗紅色，市區公車深藍（同地圖選站）；站位有好幾個位置時，點進來的那支站牌所在的位置黃底
 * - 點標記：這個位置有幾個站牌、依去向列出經過的路線、在 Google 地圖開啟
 * - 視野自動框住全部位置；只有一個位置時以它為中心放大。中心與縮放記在 store（bus.home.stopView），
 *   重新打開同一個站位的地圖（例如上一頁回到 map=1 的網址）時還原
 * - 載入失敗、金鑰無效或 referrer 不允許時，退回每個位置一個「在 Google 地圖開啟」的清單
 */
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { busName, useBusStore } from '@/stores/bus'
import BusFullPanel from '@/components/bus/BusFullPanel.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import { busTag, gmapUrl, loadGoogleMaps, onAuthFailure } from '@/utils/googleMaps'
import { groupStopPoles, stopTagParts } from '@/utils/busStopMap'

const props = defineProps({
  /** 地圖存在、顯示中（站牌頁沒有 KeepAlive，兩者相同） */
  alive: { type: Boolean, default: false },
  title: { type: String, default: '' },
  /** public_bus_stop/station 的 Stops */
  poles: { type: Array, default: () => [] },
  /** 點進來的 StopUID */
  current: { type: String, default: '' },
  /** 站位所屬範圍（THB 用暗紅色） */
  scope: { type: String, default: '' },
  /** 這張地圖的識別（站位）：重新打開同一張時還原縮放與中心點 */
  viewKey: { type: String, default: '' },
})
const emit = defineEmits(['close'])
const { t, locale } = useI18n()
const bus = useBusStore()

const COLOR_CITY = { fill: '#13284a', stroke: '#0b1c36', color: '#ffffff' }
const COLOR_THB = { fill: '#8b1e1e', stroke: '#5c1010', color: '#ffffff' }
const COLOR_CUR = { fill: '#ffd36b', stroke: '#13284a', color: '#13284a' }

const state = ref('idle') // idle | loading | ready | failed
const failReason = ref('')
const mapEl = ref(null)
const G = shallowRef(null)
let map = null
let markers = []
let info = null
let idleListener = null

const groups = computed(() => groupStopPoles(props.poles, { nameOf: busName, current: props.current }))
/** 有好幾個位置時才標出點進來的那支（全部同一位置時標了也沒意義） */
const markCurrent = computed(() => groups.value.length > 1)
const summary = computed(() => {
  const n = props.poles.length
  const m = groups.value.length
  if (n <= 1 || !m) return ''
  return m === 1 ? t('bus.map.stopOnePlace', { n }) : t('bus.map.stopPlaces', { n, m })
})

function tagText(g) {
  const p = stopTagParts(g)
  if (p.head) return t('bus.toward', { name: p.head }) + (p.more ? ` +${p.more}` : '')
  if (p.terminal) return t('bus.map.terminal')
  return busName(props.poles.find((x) => g.uids.includes(x.StopUID))?.StopName) || g.uids[0]
}
function headText(h) {
  return h.terminal ? t('bus.terminal') : h.name ? t('bus.toward', { name: h.name }) : t('bus.noRoutes')
}

function clear() {
  markers.forEach((m) => m.setMap(null))
  markers = []
  info?.close()
}

function openInfo(m) {
  const g = m.__bus
  const box = document.createElement('div')
  box.className = 'bus-gm-info bus-sm-info'
  const b = document.createElement('b')
  b.textContent = props.title
  box.append(b)
  if (g.uids.length > 1) {
    const small = document.createElement('small')
    small.textContent = t('bus.poles', { n: g.uids.length })
    box.append(small)
  }
  const ul = document.createElement('ul')
  for (const h of g.heads) {
    const li = document.createElement('li')
    const head = document.createElement('span')
    head.className = 'bus-sm-info__head'
    head.textContent = headText(h)
    const routes = document.createElement('span')
    routes.className = 'bus-sm-info__routes'
    routes.textContent = h.routes.join('、')
    li.append(head, routes)
    ul.append(li)
  }
  if (g.heads.length) box.append(ul)
  const a = document.createElement('a')
  a.href = gmapUrl(g.lat, g.lon)
  a.target = '_blank'
  a.rel = 'noopener'
  a.textContent = t('bus.map.open')
  box.append(a)
  info.setContent(box)
  info.open({ map, anchor: m })
}

function draw(restore = false) {
  if (!map || !G.value) return
  clear()
  const { Marker, LatLngBounds } = G.value
  const bounds = new LatLngBounds()
  const base = props.scope === 'THB' ? COLOR_THB : COLOR_CITY
  groups.value.forEach((g, i) => {
    const isCur = markCurrent.value && g.current
    const text = tagText(g)
    const m = new Marker({
      map,
      position: { lat: g.lat, lng: g.lon },
      title: text,
      zIndex: isCur ? 1000 : 500 - i,
    })
    m.__bus = g
    const { icon, label } = busTag(text, isCur ? COLOR_CUR : base)
    m.setIcon(icon)
    m.setLabel(label)
    m.addListener('click', () => openInfo(m))
    markers.push(m)
    bounds.extend({ lat: g.lat, lng: g.lon })
  })
  const v = bus.home.stopView
  if (restore && v && v.key === props.viewKey) {
    map.setCenter({ lat: v.lat, lng: v.lng })
    map.setZoom(v.zoom)
  } else if (groups.value.length === 1) {
    map.setCenter({ lat: groups.value[0].lat, lng: groups.value[0].lon })
    map.setZoom(18)
  } else if (!bounds.isEmpty()) {
    map.fitBounds(bounds, 60)
    // 站牌就在對街時 fitBounds 會放到很大，限制在 19 級
    G.value.event?.addListenerOnce(map, 'idle', () => {
      if ((map?.getZoom() || 0) > 19) map.setZoom(19)
    })
  }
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
    idleListener = map.addListener('idle', () => {
      const c = map?.getCenter()
      if (c) bus.home.stopView = { key: props.viewKey, lat: c.lat(), lng: c.lng(), zoom: map.getZoom() }
    })
    state.value = 'ready'
    draw(true)
  } catch (e) {
    console.error('[bus stop map]', e)
    failReason.value = String(e?.message || e || 'error')
    state.value = 'failed'
  }
}

function teardown() {
  clear()
  idleListener?.remove()
  idleListener = null
  map = null
  info = null
  if (state.value !== 'failed') state.value = 'idle'
}

watch(
  () => props.alive,
  (alive) => {
    if (!alive) {
      if (state.value !== 'idle' || map) teardown()
      return
    }
    if (!map && state.value !== 'loading') nextTick(init)
  },
  { immediate: true },
)
watch(groups, () => draw())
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
  <BusFullPanel :alive="alive" :visible="alive" :title="title || t('bus.map.title')" @close="emit('close')">
    <div class="bus-gm">
      <p v-if="summary && state !== 'failed'" class="bus-sm__sum">{{ summary }}</p>
      <template v-if="state === 'failed'">
        <div class="bus-gm__fail">
          <p class="bus-msg">
            {{ t('bus.map.failed') }}
            <small v-if="failReason" class="bus-gm__why">（{{ failReason }}）</small>
          </p>
          <p v-if="!groups.length" class="bus-msg">{{ t('bus.map.none') }}</p>
          <ol v-else class="bus-gm__list">
            <li v-for="g in groups" :key="g.key" :class="{ 'is-current': markCurrent && g.current }">
              <a :href="gmapUrl(g.lat, g.lon)" target="_blank" rel="noopener">
                <BusIcon name="pin" :size="16" class="bus-gm__pin" />
                <span>{{ tagText(g) }}<small v-if="g.uids.length > 1">{{ t('bus.poles', { n: g.uids.length }) }}</small></span>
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
.bus-sm__sum {
  flex: none;
  margin: 0;
  padding: 0 12px 8px;
  font-size: 12.5px;
  color: var(--v3-text-2);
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
  min-width: 0;
  overflow-wrap: anywhere;
}
.bus-gm__list small {
  margin-left: 6px;
  color: var(--v3-text-3);
  font-size: 12px;
}
.bus-gm__why {
  color: var(--v3-text-3);
  font-size: 11.5px;
}
.bus-gm__pin {
  color: #d1342f;
  flex: none;
}
/* 標記小視窗（BusRouteMap 的 .bus-gm-info 之外，多一個依去向列路線的清單；站牌多時捲動） */
:global(.bus-sm-info) {
  max-width: min(280px, 72vw);
}
:global(.bus-sm-info ul) {
  list-style: none;
  margin: 2px 0;
  padding: 0;
  max-height: min(240px, 40vh);
  overflow-y: auto;
  display: grid;
  gap: 5px;
}
:global(.bus-sm-info li) {
  display: grid;
  gap: 1px;
}
:global(.bus-sm-info__head) {
  font-weight: 700;
  overflow-wrap: anywhere;
}
:global(.bus-sm-info__routes) {
  color: #44536a;
  font-size: 12.5px;
  overflow-wrap: anywhere;
}
</style>
