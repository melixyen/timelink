<script setup>
/**
 * 旅程的地圖選站（整頁滑出，共用的 MapWindow）：點地圖一個位置（或目前位置），把方圓 400 公尺內的車站與公車站位畫出來，用形狀和顏色分辨是哪一種站（utils/stationMark.js）。
 * 下方（桌機在右邊）是同樣內容的清單，近的在前；點標記是在清單裡標出那一站，按「用這一站」或直接點清單就選定。
 * 也可以不選站、直接用這個位置。車站在本地算距離，站位來自 public_bus_stop/nearby
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import StationMark from '@/components/StationMark.vue'
import V3Icon from '@/components/V3Icon.vue'
import MapWindow from '@/components/map/MapWindow.vue'
import { areaCircle, areaFocus, pointMarker } from '@/maps/marks'
import { busName, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { usesOf, useTripSearchStore } from '@/stores/tripSearch'
import { apiErrorText } from '@/utils/apiError'
import { nameOf } from '@/utils/format'
import { canLocate, locateMe } from '@/utils/locate'
import { MARK_KINDS, busKind, markColor, markShape, railKind } from '@/utils/stationMark'
import { busStationCode, geoCode, parseEnd, stationsNear } from '@/utils/tripEnd'

const open = defineModel({ type: Boolean, default: false })
const props = defineProps({
  /** 選哪一端：from｜to｜via */
  side: { type: String, required: true },
  /** 那一端目前的代碼：打開時地圖停在那裡 */
  code: { type: String, default: '' },
  /** 嵌在起訖選擇器的「地圖」分頁裡（MapWindow 的 embed） */
  embed: { type: Boolean, default: false },
  /** 建好但藏起來（起訖選擇器關掉或切到別的分頁）：地圖原封不動留著，回來直接顯示 */
  visible: { type: Boolean, default: true },
})
/** 選定：代碼、名稱 */
const emit = defineEmits(['pick'])

const RADIUS = 400
const DEFAULT_CENTER = { lat: 25.0478, lng: 121.517 } // 台北車站

const { t } = useI18n()
const info = usePublicInfoStore()
const lines = usePublicLineStore()
const stations = usePublicStationStore()
const bus = useBusStore()
const { form } = useTripSearchStore()
const uses = computed(() => usesOf(form))
const title = computed(() => t(`trip.map.title.${props.side}`))

const point = ref(null)
const focus = ref(null)
const busList = ref([])
const loading = ref(false)
const error = ref('')
const locating = ref(false)
const picked = ref('')
const listEl = ref(null)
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

/** 站牌一多，名字會疊在一起：超過這個數量時只寫車站和標出來的那一站 */
const NAMES_MAX = 12
const circles = computed(() => (point.value ? [areaCircle(point.value, RADIUS)] : []))
const markers = computed(() => {
  const all = list.value.length <= NAMES_MAX
  const named = new Set()
  const out = list.value.map((x, i) => {
    const on = x.code === picked.value
    // 同名的（台鐵、高鐵、捷運的台北車站）只寫一次
    const label = on || ((all || !['city', 'intercity'].includes(x.kind)) && !named.has(x.name))
    if (label) named.add(x.name)
    return {
      id: x.code,
      lat: x.pos.Lat,
      lng: x.pos.Lon,
      title: `${x.name}（${x.sub}）`,
      z: on ? 3000 : 1000 - i,
      mark: {
        path: markShape(x.kind), scale: on ? 1.35 : 1, fill: x.color, stroke: on ? '#ffd36b' : '#ffffff', width: on ? 4 : 2,
        label: label && { text: x.name, color: '#13284a', y: 20, halo: true },
      },
    }
  })
  return point.value ? [pointMarker(point.value), ...out] : out
})

/** 標出一站：地圖上變大、清單捲到它 */
async function choose({ id }) {
  picked.value = id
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

async function setPoint(p) {
  point.value = p
  picked.value = ''
  error.value = ''
  busList.value = []
  const my = ++seq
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
/** 不是在地圖上點的：地圖移過去 */
function goTo(p) {
  focus.value = areaFocus(p, RADIUS, 8)
  setPoint(p)
}
async function locate() {
  if (!canLocate()) {
    error.value = t('bus.board.noGps')
    return
  }
  locating.value = true
  error.value = ''
  const was = point.value
  try {
    const p = await locateMe()
    // 等定位時已經在地圖上點了別的位置：不拉走
    if (open.value && point.value === was) goTo(p)
  } catch {
    if (open.value && !point.value) error.value = t('bus.nearby.denied')
  } finally {
    locating.value = false
  }
}

/** 打開時停在哪裡：目前選的那一站，沒有的話用目前位置 */
function startAt() {
  const e = parseEnd(props.code)
  if (e?.kind === 'geo') return { lat: e.lat, lng: e.lon }
  const pos = e?.kind === 'rail' && stations.stationMap.get(e.uid)?.Position
  return pos ? { lat: pos.Lat, lng: pos.Lon } : point.value
}
function start() {
  const p = startAt()
  if (p) goTo(p)
  else locate()
}
function stop() {
  seq += 1
  busList.value = []
  loading.value = false
  error.value = ''
}
watch(open, (v) => (v ? start() : stop()), { immediate: true })
</script>

<template>
  <MapWindow
    :embed="embed"
    :alive="open"
    :visible="visible"
    :title="title"
    :center="DEFAULT_CENTER"
    :zoom="16"
    :markers="markers"
    :circles="circles"
    :focus="focus"
    @tap="setPoint"
    @pick="choose"
    @close="open = false"
  >
    <button type="button" class="tmp__gps" :disabled="locating" @click="locate"><V3Icon name="locate" :size="16" />{{ t('bus.nearby.myLocation') }}</button>
    <template #failed>
      <p class="tmp__msg">{{ t('bus.nearby.failed') }}</p>
    </template>
    <template #side>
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
    </template>
  </MapWindow>
</template>

<style scoped>
.tmp__msg {
  box-sizing: border-box;
  min-height: 100%;
  margin: 0;
  padding: 60px 16px 16px;
  background: #e6ebf2;
  font-size: 14px;
  text-align: center;
  color: var(--v3-text-2);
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
.tmp__gps:focus-visible,
.tmp__point:focus-visible,
.tmp__list button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -2px;
}
</style>
