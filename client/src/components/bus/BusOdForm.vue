<script setup>
/**
 * 公車首頁「起訖」分頁的表單（Melix 2026-12-23：起訖支援三種選站法，上車、下車各選一次）：
 *   上車、下車兩格＋交換；點一格打開選站面板，三種方式可以混用：
 *   1. 站名：輸入文字 → public_bus_stop/search（站位，同一個地方的同名站位併成一筆，mergeStops）→ 點一個，併進來的全部一起算
 *   2. 路線站牌：搜路線 → 進路線頁「選站模式」（網址 odpick=from|to）→ 點一站回來
 *   3. 地圖（有 Google 地圖金鑰時）：點地圖或定位，半徑 200／300／500 m，用整個範圍或只用一個站位；另有「目前位置」（不用地圖，300 m）
 * 地圖開著時網址是 #/bus?m=od&map=od&side=from|to&lat=&lng=&r=（push；關掉是上一頁）
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import V3Icon from '@/components/V3Icon.vue'
import V3Sheet from '@/components/V3Sheet.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import BusNearbyMap from '@/components/bus/BusNearbyMap.vue'
import { hasMapsKey } from '@/utils/googleMaps'
import { closeMapQuery } from '@/utils/busMapRoute'
import { busName, sortRoutes, sortStopGroups, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { stopKey, useStopRoutes } from '@/composables/useStopRoutes'
import { OD_RADIUS_DEFAULT, formatOdEnd, mergeStops, stopSpec } from '@/utils/busOd'

const props = defineProps({
  od: { type: Object, required: true },
  /** 首頁顯示中（進路線頁、站牌頁時 false） */
  active: { type: Boolean, default: true },
})
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bus = useBusStore()
const canMap = hasMapsKey()

const SIDES = ['from', 'to']
function endText(side) {
  const l = props.od.labelOf(side)
  if (!l) return ''
  if (l.kind === 'geo') {
    const base = l.label || t('bus.od.geoLabel')
    return l.count === null ? t('bus.od.geoR', { label: base, r: l.r }) : t('bus.od.geoN', { label: base, r: l.r, n: l.count })
  }
  return l.label || busName(l.name) || t('common.loading')
}

/* ---------- 選站面板 ---------- */
const sheetOpen = ref(false)
const side = ref('from')
const method = ref('name') // name | route
const q = ref('')
const inputEl = ref(null)
const list = ref([])
const listTotal = ref(0)
const listGot = ref(0) // 後端回了幾筆（併起來以前）
const { routesOf, load: loadRoutes, clear: clearRoutes } = useStopRoutes()
const listLoading = ref(false)
const listError = ref('')
const locating = ref(false)
const locMsg = ref('')

function openPick(s) {
  side.value = s
  q.value = ''
  list.value = []
  listError.value = ''
  locMsg.value = ''
  sheetOpen.value = true
  nextTick(() => inputEl.value?.focus({ preventScroll: true }))
}
function setMethod(m) {
  if (method.value === m) return
  method.value = m
  list.value = []
  listError.value = ''
  search(true)
  nextTick(() => inputEl.value?.focus({ preventScroll: true }))
}

let timer = null
let seq = 0
async function doSearch(text, m) {
  const my = ++seq
  clearRoutes()
  if (!text) {
    list.value = []
    listTotal.value = 0
    listLoading.value = false
    return
  }
  listLoading.value = true
  listError.value = ''
  try {
    const d = m === 'route' ? await bus.searchRoutes(text) : await bus.searchStops(text)
    if (my !== seq) return
    listTotal.value = d?.Total ?? 0
    listGot.value = (m === 'route' ? d?.Routes : d?.Groups)?.length ?? 0
    list.value = m === 'route' ? sortRoutes(d?.Routes || []) : mergeStops(sortStopGroups(d?.Groups || []))
    if (m === 'name') loadRoutes(list.value)
  } catch (e) {
    if (my !== seq) return
    list.value = []
    listError.value = apiErrorText(e)
  } finally {
    if (my === seq) listLoading.value = false
  }
}
function search(now = false) {
  clearTimeout(timer)
  const text = q.value.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()
  const m = method.value
  if (now) doSearch(text, m)
  else timer = setTimeout(() => doSearch(text, m), 250)
}
watch(q, () => search())
onBeforeUnmount(() => clearTimeout(timer))

function chooseStation(g) {
  props.od.setEnd(side.value, stopSpec(g), busName(g.StationName))
  sheetOpen.value = false
}
function chooseRoute(r) {
  sheetOpen.value = false
  router.push({ path: `/bus/route/${r.RouteUID}`, query: { odpick: side.value } })
}
function useHere() {
  if (!navigator.geolocation) {
    locMsg.value = t('bus.board.noGps')
    return
  }
  locating.value = true
  locMsg.value = ''
  navigator.geolocation.getCurrentPosition(
    (pos) => {
      locating.value = false
      const spec = formatOdEnd({ kind: 'geo', lat: pos.coords.latitude, lon: pos.coords.longitude, r: OD_RADIUS_DEFAULT })
      props.od.setEnd(side.value, spec, t('bus.od.here'))
      sheetOpen.value = false
    },
    () => {
      locating.value = false
      locMsg.value = t('bus.board.denied')
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
  )
}

/* ---------- 地圖選點 ---------- */
const mapAlive = ref(false)
const mapSide = computed(() => (route.query.side === 'to' ? 'to' : 'from'))
watch(
  () => [route.params.id, route.query.map, route.query.m],
  ([id, m, mode]) => {
    if (!id) mapAlive.value = m === 'od' && mode === 'od'
  },
  { immediate: true },
)
const mapVisible = computed(() => mapAlive.value && props.active && !route.params.id)
function openMap() {
  sheetOpen.value = false
  const query = { ...route.query, m: 'od', map: 'od', side: side.value }
  delete query.lat
  delete query.lng
  delete query.r
  router.push({ path: '/bus', query })
}
function closeMap() {
  closeMapQuery(router, route, ['map', 'side', 'lat', 'lng', 'r'])
}
function onPickArea(p) {
  const s = mapSide.value
  props.od.setEnd(s, formatOdEnd({ kind: 'geo', lat: p.lat, lon: p.lng, r: p.r }), t('bus.od.mapPoint'))
  closeMap()
}
function onPickStation(st) {
  const s = mapSide.value
  const spec = st.StationID ? formatOdEnd({ kind: 'station', scope: st.Scope, station: st.StationID }) : formatOdEnd({ kind: 'stop', stop: st.StopUIDs[0] })
  props.od.setEnd(s, spec, busName(st.StationName))
  closeMap()
}
</script>

<template>
  <div class="bod-form">
    <div class="bod-form__ends">
      <div v-for="s in SIDES" :key="s" class="bod-end" :class="`is-${s}`">
        <span class="bod-end__lab">{{ t(`bus.od.${s}`) }}</span>
        <button type="button" class="bod-end__btn" :class="{ 'is-empty': !od[s].value }" @click="openPick(s)">
          <span class="bod-end__text">{{ od[s].value ? endText(s) : t(`bus.od.pick.${s}`) }}</span>
          <V3Icon name="chevr" :size="14" class="bod-end__go" />
        </button>
        <button v-if="od[s].value" type="button" class="bod-end__x" :aria-label="t(`bus.od.clear.${s}`)" :title="t(`bus.od.clear.${s}`)" @click="od.clearEnd(s)">
          <V3Icon name="close" :size="14" />
        </button>
      </div>
      <button type="button" class="bod-form__swap" :aria-label="t('bus.od.swap')" :title="t('bus.od.swap')" :disabled="!od.from.value && !od.to.value" @click="od.swap()">
        <V3Icon name="swap" :size="18" />
      </button>
    </div>
    <p class="bod-form__hint">{{ t('bus.od.hint') }}</p>

    <V3Sheet v-model="sheetOpen" from="bottom" :title="t(`bus.od.pick.${side}`)">
      <div class="bod-pick">
        <div class="bod-pick__quick">
          <button type="button" class="bus-tool bod-pick__q" :disabled="locating" @click="useHere">
            <BusIcon name="pin" :size="16" />{{ locating ? t('bus.board.locating') : t('bus.od.useHere') }}
          </button>
          <button v-if="canMap" type="button" class="bus-tool bod-pick__q" @click="openMap">
            <BusIcon name="map" :size="16" />{{ t('bus.od.byMap') }}
          </button>
        </div>
        <p v-if="locMsg" class="bus-msg is-error">{{ locMsg }}</p>
        <div class="v3-seg bod-pick__tabs" role="radiogroup" :aria-label="t('bus.od.method')">
          <button
            v-for="m in ['name', 'route']"
            :key="m"
            type="button"
            role="radio"
            :class="{ 'is-on': method === m }"
            :aria-checked="method === m ? 'true' : 'false'"
            @click="setMethod(m)"
          >
            {{ t(`bus.od.by.${m}`) }}
          </button>
        </div>
        <div class="bus-search">
          <V3Icon name="search" :size="18" class="bus-search__ic" />
          <input
            ref="inputEl"
            v-model="q"
            type="search"
            class="bus-search__in"
            enterkeyhint="search"
            autocomplete="off"
            spellcheck="false"
            :placeholder="t(`bus.od.ph.${method}`)"
            :aria-label="t(`bus.od.ph.${method}`)"
          />
        </div>
        <p v-if="method === 'route'" class="bod-pick__note">{{ t(`bus.od.routeNote.${side}`) }}</p>
        <train-spinner v-if="listLoading" block :text="t('common.loading')" />
        <p v-else-if="listError" class="bus-msg is-error">{{ listError }}</p>
        <p v-else-if="q && !list.length" class="bus-msg">{{ t('bus.noResult', { q }) }}</p>
        <ul v-else-if="list.length" class="bus-list bod-pick__list">
          <template v-if="method === 'route'">
            <li v-for="r in list" :key="r.RouteUID">
              <button type="button" class="bod-pick__row" @click="chooseRoute(r)">
                <BusRouteRow :name="busName(r.RouteName)" :scope="r.Scope" :sub="`${busName(r.DepartureStopName)} ⇄ ${busName(r.DestinationStopName)}`" />
              </button>
            </li>
          </template>
          <template v-else>
            <li v-for="g in list" :key="stopKey(g)">
              <button type="button" class="bod-pick__row" @click="chooseStation(g)">
                <BusRouteRow class="is-stop" :name="busName(g.StationName)" :scope="g.Scope" :city="g.City" :note="routesOf[stopKey(g)] || ''" />
              </button>
            </li>
          </template>
        </ul>
        <p v-if="list.length && listTotal > listGot" class="bus-count">{{ t('bus.tooMany', { n: listTotal, limit: listGot }) }}</p>
      </div>
    </V3Sheet>

    <BusNearbyMap
      v-if="canMap"
      :alive="mapAlive"
      :visible="mapVisible"
      :pick="mapSide"
      :key="`od-${mapSide}`"
      @close="closeMap"
      @pick-area="onPickArea"
      @pick-station="onPickStation"
    />
  </div>
</template>

<style scoped>
.bod-form__ends {
  position: relative;
  display: grid;
  gap: 8px;
  padding-right: 46px;
}
.bod-end {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.bod-end__lab {
  flex: none;
  width: 3.2em;
  font-size: 13px;
  font-weight: 800;
  color: var(--v3-navy);
}
.bod-end.is-from .bod-end__lab::before,
.bod-end.is-to .bod-end__lab::before {
  content: '';
  display: inline-block;
  width: 9px;
  height: 9px;
  margin-right: 5px;
  border-radius: 50%;
  background: var(--v3-blue);
  vertical-align: 1px;
}
.bod-end.is-to .bod-end__lab::before {
  border-radius: 2px;
  background: #d1342f;
}
.bod-end__btn {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 6px;
  min-height: 46px;
  padding: 8px 10px;
  border: 2px solid var(--v3-blue);
  border-radius: 10px;
  background: #fff;
  color: var(--v3-text);
  font-size: 15px;
  font-weight: 700;
  text-align: left;
  cursor: pointer;
}
.bod-end__btn.is-empty {
  border-style: dashed;
  color: var(--v3-text-3);
  font-weight: 600;
}
.bod-end__btn:focus-visible {
  box-shadow: 0 0 0 3px rgba(23, 103, 209, 0.25);
  outline: none;
}
.bod-end__text {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}
.bod-end__go {
  flex: none;
  color: var(--v3-text-3);
}
.bod-end__x {
  flex: none;
  width: 32px;
  height: 32px;
  display: grid;
  place-items: center;
  border: 0;
  border-radius: 50%;
  background: var(--v3-bg);
  color: var(--v3-text-2);
  cursor: pointer;
}
.bod-form__swap {
  position: absolute;
  right: 0;
  top: 50%;
  transform: translateY(-50%);
  width: 38px;
  height: 38px;
  display: grid;
  place-items: center;
  border: 1.5px solid var(--v3-line);
  border-radius: 50%;
  background: #fff;
  color: var(--v3-blue-dk);
  cursor: pointer;
}
.bod-form__swap:disabled {
  opacity: 0.4;
  cursor: default;
}
.bod-form__hint {
  margin: 8px 2px 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--v3-text-3);
}
.bod-pick {
  display: grid;
  gap: 10px;
  padding: 0 12px 16px;
}
.bod-pick__quick {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: 8px;
}
.bod-pick__q {
  justify-content: center;
  gap: 6px;
  min-height: 42px;
}
.bod-pick__q:disabled {
  opacity: 0.5;
}
.bod-pick__note {
  margin: 0;
  font-size: 12px;
  color: var(--v3-text-3);
}
.bod-pick__list {
  max-height: 52vh;
  overflow: auto;
}
.bod-pick__row {
  display: block;
  width: 100%;
  padding: 0;
  border: 0;
  background: none;
  text-align: left;
  font: inherit;
  color: inherit;
  cursor: pointer;
}
.bod-pick__row:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -3px;
}
</style>
