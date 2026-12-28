<script setup>
/**
 * 地圖選站（整頁滑出，共用的 MapWindow）：參考 railtime busp.html 的找附近站牌流程。
 * - 取一個點：手機定位（打開時先試一次），或直接點地圖；定位被拒絕時就用點地圖
 * - 半徑 250／500／800 公尺，畫出圓圈；打 public_bus_stop/nearby（以站位為單位、由近到遠、最多 100 個）
 * - 每個站位一個標記（和路線地圖同樣的深色標籤，公路客運 THB 的站位用暗紅色）；站位多、又縮小到 16 級以下時改成小圓點
 * - 站位總數超過 100 時提示縮小半徑（後端只回最近的 100 個）
 * - 點標記：站名、距離、站牌數、經過的路線（打 station，有快取），「看這站經過的路線」進站牌頁
 * 點與半徑寫在網址（#/bus?m=stop&map=near&lat=&lng=&r=，用 replace，不多記瀏覽紀錄），從站牌頁按上一頁回來時照網址還原；
 * 縮放與中心點記在 store（bus.home.nearView），同一個點回來時也還原。上一次的點與半徑也留在 store，再打開時直接顯示
 *
 * 起訖查詢的選點（pick＝'from'｜'to'）：網址是 #/bus?m=od&map=od&side=&lat=&lng=&r=，半徑 200／300／500 公尺（預設 300），
 * 上方「用這個範圍」把圓內全部站位當起點／終點（emit pickArea）；點標記的「只用這個站位」只用那一個站位（emit pickStation）
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import MapWindow from '@/components/map/MapWindow.vue'
import { TAG, areaCircle, areaFocus, dotMark, pointMarker, tagMark } from '@/maps/marks'
import { busName, naturalCmp, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { canLocate, locateMe } from '@/utils/locate'

const props = defineProps({
  /** 地圖存在（false 時銷毀） */
  alive: { type: Boolean, default: false },
  /** 顯示中；進站牌頁時 alive 但不 visible，地圖原封不動藏著，回上一頁直接顯示 */
  visible: { type: Boolean, default: false },
  /** 起訖查詢的選點：'from'｜'to'（空字串＝一般的地圖選站） */
  pick: { type: String, default: '' },
  /** 嵌在起訖選擇器的「地圖」分頁裡（MapWindow 的 embed）：不寫網址 */
  embed: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'stop', 'pickArea', 'pickStation'])
const { t } = useI18n()
const bus = useBusStore()
const route = useRoute()
const router = useRouter()

/** 兩種用法的差別：半徑、網址的 map=、記在 store 的哪裡 */
const MODE = props.pick
  ? { radii: [200, 300, 500], radius: 300, map: 'od', last: 'odNear', view: 'odNearView' }
  : { radii: [250, 500, 800], radius: 500, map: 'near', last: 'near', view: 'nearView' }
const DEFAULT_CENTER = { lat: 25.0478, lng: 121.517 } // 台北車站
const TAG_ZOOM = 16
const TAG_MAX = 25 // 站位不多時一律顯示標籤

const ready = ref(false)
const near = ref(true)
const radius = ref(MODE.radius)
const point = ref(null)
const focus = ref(null)
const locating = ref(false)
const locateMsg = ref('')
const querying = ref(false)
const error = ref('')
const result = ref(null)
let seq = 0

const view = computed({ get: () => bus.home[MODE.view], set: (v) => (bus.home[MODE.view] = v) })
const viewKey = computed(() => (point.value ? `${point.value.lat.toFixed(5)},${point.value.lng.toFixed(5)},${radius.value}` : ''))

const circles = computed(() => (point.value ? [areaCircle(point.value, radius.value)] : []))
const stations = computed(() => (result.value?.Stations || []).filter((s) => s.Position))
const markers = computed(() => {
  const tags = near.value || stations.value.length <= TAG_MAX
  const out = stations.value.map((s, i) => {
    const name = busName(s.StationName) || s.StopUIDs[0]
    const c = s.Scope === 'THB' ? TAG.intercity : TAG.city
    return { id: s.StopUIDs[0], lat: s.Position.Lat, lng: s.Position.Lon, title: name, z: 1000 - i, mark: tags ? tagMark(name, c) : dotMark(c.fill), station: s }
  })
  return point.value ? [pointMarker(point.value), ...out] : out
})

const statusText = computed(() => {
  if (locating.value) return t('bus.nearby.locating')
  if (querying.value) return t('common.loading')
  if (error.value) return error.value
  if (!point.value) return locateMsg.value || t('bus.nearby.tap')
  if (!result.value) return ''
  const total = result.value.Total || 0
  if (!total) return t('bus.nearby.none', { r: radius.value })
  if (tooMany.value) return t('bus.nearby.tooMany', { n: total, shown: result.value.Stations.length })
  return t('bus.nearby.count', { n: total, r: radius.value })
})
const tooMany = computed(() => !!result.value && result.value.Total > (result.value.Stations?.length || 0))

/** 點、半徑寫回網址（replace，不多一筆瀏覽紀錄） */
function writeState() {
  if (props.embed || !props.visible || route.query.map !== MODE.map) return
  const lat = point.value.lat.toFixed(5)
  const lng = point.value.lng.toFixed(5)
  const r = String(radius.value)
  if (route.query.lat === lat && route.query.lng === lng && route.query.r === r) return
  router.replace({ path: route.path, query: { ...route.query, lat, lng, r } })
}
async function query() {
  const my = ++seq
  bus.home[MODE.last] = { ...point.value, radius: radius.value }
  writeState()
  querying.value = true
  error.value = ''
  try {
    const data = await bus.getNearby(point.value.lat, point.value.lng, radius.value)
    if (my === seq) result.value = data
  } catch (e) {
    if (my !== seq) return
    result.value = null
    error.value = apiErrorText(e)
  } finally {
    if (my === seq) querying.value = false
  }
}
/** 換一個點或半徑：地圖移到看得到整個圓，再查一次 */
function look() {
  focus.value = areaFocus(point.value, radius.value, 16)
  if (ready.value) query()
}
function setPoint(p) {
  point.value = p
  locateMsg.value = ''
  look()
}
function setRadius(r) {
  if (radius.value === r) return
  radius.value = r
  if (point.value) look()
}
async function locate() {
  if (!canLocate()) {
    locateMsg.value = t('bus.nearby.noGps')
    return
  }
  locating.value = true
  try {
    setPoint(await locateMe())
  } catch {
    locateMsg.value = t('bus.nearby.denied')
  } finally {
    locating.value = false
  }
}
function onReady() {
  ready.value = true
  if (point.value) query()
  else locate()
}

/** 打開時從網址（沒有就從 store）取點與半徑 */
function start() {
  const q = props.embed ? {} : route.query
  const r = Number(q.r)
  const last = bus.home[MODE.last]
  radius.value = MODE.radii.includes(r) ? r : MODE.radii.includes(last?.radius) ? last.radius : MODE.radius
  const lat = Number(q.lat)
  const lng = Number(q.lng)
  if (Number.isFinite(lat) && Number.isFinite(lng) && q.lat !== undefined) point.value = { lat, lng }
  else point.value = last ? { lat: last.lat, lng: last.lng } : null
  focus.value = point.value && areaFocus(point.value, radius.value, 16)
  result.value = null
  error.value = ''
}
function stop() {
  seq++
  ready.value = false
  querying.value = false
}
watch(() => props.alive, (v) => (v ? start() : stop()), { immediate: true })

/** 起訖選點：圓內全部站位 */
function confirmArea() {
  if (!result.value?.Total) return
  emit('pickArea', { lat: point.value.lat, lng: point.value.lng, r: radius.value, count: result.value.Total })
}

/** 小視窗：這個站位經過的路線 */
const routes = ref('')
let asked = ''
async function onPick({ id }) {
  asked = id
  routes.value = t('common.loading')
  let text = ''
  try {
    const st = await bus.getStation(id)
    const names = new Set((st?.Stops || []).flatMap((p) => (p.Routes || []).map((r) => busName(r.RouteName))))
    const list = [...names].filter(Boolean).sort(naturalCmp)
    text = list.length ? list.slice(0, 12).join('、') + (list.length > 12 ? '…' : '') : t('bus.noRoutes')
  } catch {
    // 查不到就不寫
  }
  if (asked === id) routes.value = text
}
</script>

<template>
  <MapWindow
    :embed="embed"
    v-model:view="view"
    :alive="alive"
    :visible="visible"
    :title="pick ? t(`bus.od.mapTitle.${pick}`) : t('bus.nearby.title')"
    :center="DEFAULT_CENTER"
    :zoom="16"
    :markers="markers"
    :circles="circles"
    :focus="focus"
    :view-key="viewKey"
    @ready="onReady"
    @tap="setPoint"
    @zoom="near = $event >= TAG_ZOOM"
    @pick="onPick"
    @close="emit('close')"
  >
    <template #bar="{ state }">
      <div class="bus-nb__bar">
        <div class="v3-seg bus-nb__radius" role="radiogroup" :aria-label="t('bus.nearby.radius')">
          <button
            v-for="r in MODE.radii"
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
      <button v-if="pick" type="button" class="bus-nb__use" :disabled="!result?.Total || querying" @click="confirmArea">
        {{ result?.Total ? t(`bus.od.mapUse.${pick}`, { n: result.Total, r: radius }) : t('bus.od.mapTap') }}
      </button>
    </template>
    <template #default="{ state }">
      <p v-if="statusText && state !== 'failed'" class="bus-nb__status" :class="{ 'is-warn': tooMany }" aria-live="polite">{{ statusText }}</p>
    </template>
    <template #popup="{ marker: { title, station: s } }">
      <b>{{ title }}</b>
      <small>{{ t('bus.nearby.distance', { m: s.Distance }) }} · {{ t('bus.stopCount', { n: s.StopUIDs.length }) }}</small>
      <small>{{ routes }}</small>
      <!-- 直接進站牌頁（push）；地圖這一筆留在瀏覽紀錄裡，上一頁會回到地圖。起訖選點時改成只用這個站位 -->
      <button type="button" @click="pick ? emit('pickStation', s) : emit('stop', s.StopUIDs[0])">
        {{ pick ? t(`bus.od.mapOnly.${pick}`) : t('bus.map.stopRoutes') }}
      </button>
    </template>
    <template #failed="{ reason }">
      <p class="bus-msg">{{ t('bus.nearby.failed') }} <small class="bus-nb__why">（{{ reason }}）</small></p>
    </template>
  </MapWindow>
</template>

<style scoped>
.bus-nb__bar {
  display: flex;
  align-items: center;
  gap: 8px;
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
