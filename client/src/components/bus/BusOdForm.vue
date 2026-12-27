<script setup>
/**
 * 公車首頁「起訖」分頁的表單：起點、終點用和旅程、軌道運輸同一組欄位（EndPair），兩邊可以用不同的方式選，兩端都選好就查：
 *   1. 直接打站名（public_bus_stop/search，同一個地方的同名站位併成一筆，選了全部一起算），一定要從清單選定
 *   2. 路線站牌：搜路線 → 進路線頁「選站模式」（網址 odpick=from|to）→ 點一站回來
 *   3. 地圖（能用時）：點地圖或定位，半徑 200／300／500 m，用整個範圍或只用一個站位
 *   4. 目前位置（300 m）
 * 地圖開著時網址是 #/bus?m=od&map=od&side=from|to&lat=&lng=&r=（push；關掉是上一頁）
 * 手機（fold）：兩端都選好後收成一列（起點 ▶ 終點），結果才不會被欄位推到畫面外；按「改條件」展開，按「‹」回到填好的表單
 */
import { computed, nextTick, onBeforeUnmount, provide, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import EndPair from '@/components/EndPair.vue'
import V3Icon from '@/components/V3Icon.vue'
import V3Sheet from '@/components/V3Sheet.vue'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import BusNearbyMap from '@/components/bus/BusNearbyMap.vue'
import { hasMap } from '@/maps'
import { closeMapQuery } from '@/utils/busMapRoute'
import { busName, sortRoutes, useBusStore } from '@/stores/bus'
import { pointName } from '@/stores/tripSearch'
import { apiErrorText } from '@/utils/apiError'
import { formatOdEnd, odCodes } from '@/utils/busOd'

const props = defineProps({
  od: { type: Object, required: true },
  /** 首頁顯示中（進路線頁、站牌頁時 false） */
  active: { type: Boolean, default: true },
  /** 按「尋找」後收成一列 */
  fold: { type: Boolean, default: false },
})
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bus = useBusStore()
const canMap = hasMap()

const WAYS = ['routes', 'map', 'here']
/** 起訖欄位讀寫的是 useBusOd 的端點 */
const endOf = (side) => computed({ get: () => props.od[side].value, set: (v) => props.od.setEnd(side, v) })
const form = reactive({ from: endOf('from'), to: endOf('to') })
/** 站名搜尋的結果只有選的時候知道叫什麼 */
const onLocked = (side, spec, name) => (bus.odLabels[spec] = name || pointName(spec))
const side = ref('from')
provide('browseStations', (s, way) => {
  side.value = s
  if (way === 'map') openMap()
  else openRoutes()
})

/* ---------- 尋找、收成一列 ---------- */
// 換了一組結果、返回表單都從頭看起
watch(() => props.od.asked.value, () => props.active && window.scrollTo({ top: 0, behavior: 'instant' }))
const folded = computed(() => props.fold && !!props.od.asked.value && !props.od.editing.value)
const editBtn = ref(null)
const fields = ref(null)
// 按的那個按鈕收掉了：焦點接到換上來的那一塊
watch(folded, (on) => props.active && props.fold && nextTick(() => (on ? editBtn : fields).value?.focus({ preventScroll: true })))
const line = computed(() => {
  const d = props.od.data.value
  if (!d || props.od.loading.value) return '\u00a0'
  return d.Journeys.length ? t('bus.od.found', { d: d.Total.Direct, x: d.Total.Transfer }) : t('bus.od.matched', { a: d.Origin.Stations.length, b: d.Destination.Stations.length })
})

/* ---------- 路線站牌：先選路線 ---------- */
const sheetOpen = ref(false)
const q = ref('')
const inputEl = ref(null)
const list = ref([])
const listTotal = ref(0)
const listLoading = ref(false)
const listError = ref('')

function openRoutes() {
  q.value = ''
  list.value = []
  listError.value = ''
  sheetOpen.value = true
  nextTick(() => inputEl.value?.focus({ preventScroll: true }))
}

let timer = null
let seq = 0
async function search(text) {
  const my = ++seq
  if (!text) {
    list.value = []
    listLoading.value = false
    return
  }
  listLoading.value = true
  listError.value = ''
  try {
    const d = await bus.searchRoutes(text)
    if (my !== seq) return
    listTotal.value = d?.Total ?? 0
    list.value = sortRoutes(d?.Routes || [])
  } catch (e) {
    if (my !== seq) return
    list.value = []
    listError.value = apiErrorText(e)
  } finally {
    if (my === seq) listLoading.value = false
  }
}
watch(q, () => {
  clearTimeout(timer)
  const text = q.value.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()
  timer = setTimeout(() => search(text), 250)
})
onBeforeUnmount(() => clearTimeout(timer))

function chooseRoute(r) {
  sheetOpen.value = false
  router.push({ path: `/bus/route/${r.RouteUID}`, query: { odpick: side.value } })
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
  props.od.setEnd(s, formatOdEnd({ kind: 'geo', lat: p.lat, lon: p.lng, r: p.r }), t('trip.point'))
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
    <section v-if="folded" class="v3-band bod-band">
      <div class="v3-band__l1">
        <button type="button" class="v3-band__back" :aria-label="t('v3.band.back')" :title="t('v3.band.back')" @click="od.back()"><V3Icon name="back" :size="18" /></button>
        <b class="v3-band__od">
          <span>{{ od.askedName('from') || '…' }}</span><span class="arw" aria-hidden="true">▶</span><span>{{ od.askedName('to') || '…' }}</span>
        </b>
        <button ref="editBtn" type="button" class="v3-band__edit" @click="od.editing.value = true"><V3Icon name="edit" :size="14" />{{ t('v3.band.edit') }}</button>
      </div>
      <div class="v3-band__l2">{{ line }}</div>
    </section>
    <form v-show="!folded" ref="fields" class="bod-form__fields" tabindex="-1" @submit.prevent="od.submit(fold)">
      <EndPair :form="form" :uses="{ rail: false, bus: true }" :ways="WAYS" end-key="trip" :codes="odCodes" :names="od.nameOf" @locked="onLocked" />
      <button type="submit" class="v3-go" :disabled="!od.ready.value || od.loading.value">
        <V3Icon name="search" :size="20" />{{ t(od.loading.value ? 'search.loading' : fold && od.asked.value ? 'v3.form.again' : 'search.button') }}
      </button>
      <button v-if="fold && od.asked.value" type="button" class="bod-form__fold" @click="od.fold()"><V3Icon name="chevu" :size="13" />{{ t('bus.od.fold') }}</button>
    </form>

    <V3Sheet v-model="sheetOpen" from="bottom" :title="t('bus.od.routeTitle', { end: t(`trip.${side}`) })">
      <div class="bod-pick">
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
            :placeholder="t('bus.od.ph.route')"
            :aria-label="t('bus.od.ph.route')"
          />
        </div>
        <p class="bod-pick__note">{{ t(`bus.od.routeNote.${side}`) }}</p>
        <train-spinner v-if="listLoading" block :text="t('common.loading')" />
        <p v-else-if="listError" class="bus-msg is-error">{{ listError }}</p>
        <p v-else-if="q && !list.length" class="bus-msg">{{ t('bus.noResult', { q }) }}</p>
        <ul v-else-if="list.length" class="bus-list bod-pick__list">
          <li v-for="r in list" :key="r.RouteUID">
            <button type="button" class="bod-pick__row" @click="chooseRoute(r)">
              <BusRouteRow :name="busName(r.RouteName)" :scope="r.Scope" :sub="`${busName(r.DepartureStopName)} ⇄ ${busName(r.DestinationStopName)}`" />
            </button>
          </li>
        </ul>
        <p v-if="list.length && listTotal > list.length" class="bus-count">{{ t('bus.tooMany', { n: listTotal, limit: list.length }) }}</p>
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
.bod-form__fields {
  display: grid;
  gap: 12px;
  outline: none;
}
/* 旅程查詢結果上方的藍色帶子（v3.css 的 .v3-band），在這裡是一塊卡片 */
.bod-band {
  border-radius: 12px;
  padding: 6px 12px 10px;
}
.bod-band .v3-band__l2 {
  margin-bottom: 0;
}
.bod-form__fold {
  display: flex;
  align-items: center;
  gap: 5px;
  min-height: 36px;
  margin: -6px auto;
  padding: 4px 14px;
  border: 0;
  background: none;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.bod-form__fold:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -2px;
  border-radius: 8px;
}
.bod-pick {
  display: grid;
  gap: 10px;
  padding: 0 12px 16px;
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
