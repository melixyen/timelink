<script setup>
/**
 * 選車站的視窗：先選一條路線，再從它的站裡點一個；鐵路還可以在路網圖上點。查詢頁（旅程、軌道運輸、公車客運的起訖）共用，選好的站要怎麼用由打開它的頁面決定。
 * 找哪幾種站由 uses 決定：
 *   鐵路：路線清單、路網圖。手機、平板用分頁切換，記住上次用的那一種（第一次是路線清單）；電腦夠寬，清單在左、路網圖在右
 *     兩邊接著看：清單選了路線，圖就移到那條線；圖上點了車站，清單就換到那條線、停在那一站
 *     清單點一下就選好；圖上點站後再按確定（容易點錯）。搜尋框共用，在路網圖分頁點搜尋結果是把圖移到那一站
 *   公車：公車站牌。打路線編號找路線，選了路線換成它的站牌，這時搜尋框改成篩選站名；電腦左邊路線、右邊兩個方向的站牌
 *     選了一站，同一個地方的同名站牌全部算進去，和在欄位裡打字選的一樣；再打開時停在上次選的路線和站牌
 *   兩種都找：手機、平板三個分頁自己一排；電腦在左欄上面切換鐵路、公車。只找公車時沒有分頁
 */
import { computed, ref, shallowRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import RailwayMap from '@/components/RailwayMap.vue'
import SegTabs from '@/components/SegTabs.vue'
import StationList from '@/components/StationList.vue'
import BusRouteList from '@/components/bus/BusRouteList.vue'
import BusRouteStops from '@/components/bus/BusRouteStops.vue'
import { busName, useBusStore } from '@/stores/bus'
import { usePublicStationStore } from '@/stores/publicStation'
import { placeOfStop } from '@/utils/busOd'
import { useMediaQuery } from '@/utils/media'
import { placeCode, tripCodes } from '@/utils/tripEnd'
import '@/assets/bus.css'

const open = defineModel({ type: Boolean, default: false })
const props = defineProps({
  title: { type: String, default: '' },
  /** { rail, bus }：找哪幾種站 */
  uses: { type: Object, default: () => ({ rail: true, bus: false }) },
  /** 選的是起點（from）還是終點（to） */
  side: { type: String, default: 'from' },
  /** 目前選定的地方（代碼），沒有選時是空字串 */
  code: { type: String, default: '' },
  /** 代碼的寫法，見 EndField */
  codes: { type: Object, default: () => tripCodes },
})
/** pick(代碼, 名稱)：選好了，車站不附名稱；空字串＝清除 */
const emit = defineEmits(['pick'])

const { t } = useI18n()
const stations = usePublicStationStore()
const bus = useBusStore()
const wide = useMediaQuery('(min-width: 1024px)')
const id = useId()

/* ---------- 看哪一種 ---------- */
const RAIL_TABS = [
  { view: 'line', icon: 'list', key: 'station.byLine' },
  { view: 'net', icon: 'line', key: 'station.map' },
]
const BUS_TAB = { view: 'bus', icon: 'bus', key: 'station.byBus' }
/** 手機、平板全部排成一排；電腦的路線清單和路網圖並排，只切換鐵路、公車 */
const tabs = computed(() => {
  const { rail, bus: stop } = props.uses
  if (!rail) return []
  if (wide.value) return stop ? [{ view: 'rail', icon: 'line', key: 'nav.search' }, BUS_TAB] : []
  return stop ? [...RAIL_TABS, BUS_TAB] : RAIL_TABS
})

/** 上次用的，只存在這台裝置：鐵路的分頁、最後看的是鐵路還是公車 */
const STORE_KEY = 'timelink.stationPicker'
const KIND_KEY = 'timelink.stationPicker.kind'
function recall(key) {
  try {
    return localStorage.getItem(key)
  } catch {
    return null
  }
}
function remember(key, v) {
  try {
    localStorage.setItem(key, v)
  } catch {
    /* localStorage 不可用時只在這次有效 */
  }
}
/** rail｜bus */
const kind = ref('rail')
/** 鐵路的分頁：line｜net */
const view = ref('line')
const onBus = computed(() => kind.value === 'bus')
const tab = computed(() => (onBus.value ? 'bus' : wide.value ? 'rail' : view.value))

const end = computed(() => props.codes.parse(props.code))
/** 目前選定的車站（StationUID），選的不是車站時是空字串 */
const selected = computed(() => (end.value?.kind === 'rail' ? props.code : ''))
const selectedStop = computed(() => !!end.value && !selected.value && end.value.kind !== 'geo')

/* ---------- 鐵路 ---------- */
const keyword = ref('')
const line = ref('')
/** 圖上點了、還沒按確定的車站 */
const tapped = ref('')
/** 圖要停在哪裡（見 RailwayMap） */
const focus = ref(null)
/** 清單、路網圖看到了才載入，之後切來切去都留著 */
const listReady = ref(false)
const netReady = ref(false)
const list = ref(null)
const net = ref(null)

const current = computed(() => tapped.value || selected.value)
const showNet = computed(() => !onBus.value && (wide.value || view.value === 'net'))
/** 在路網圖分頁搜尋：結果蓋在圖上 */
const finding = computed(() => !onBus.value && !wide.value && view.value === 'net' && !!keyword.value.trim())
const showList = computed(() => !onBus.value && (wide.value || view.value === 'line' || finding.value))

const linesOf = (uid) => stations.stationMap.get(uid)?.Lines || []

/* ---------- 公車 ---------- */
/** 選了哪條路線 { RouteUID, RouteName, Scope } */
const busRoute = shallowRef(null)
const busDir = ref(null)
/** 標示的站牌（StopUID） */
const busStop = ref('')
const routeWord = ref('')
const stopWord = ref('')
/** 手機、平板選了路線：換成它的站牌 */
const inRoute = computed(() => !wide.value && !!busRoute.value)

function chooseRoute(r) {
  busDir.value = null
  stopWord.value = ''
  busRoute.value = { RouteUID: r.RouteUID, RouteName: r.RouteName, Scope: r.Scope }
}
let seq = 0
async function chooseStop(s, dir) {
  const my = ++seq
  busStop.value = s.StopUID
  const name = busName(s.StopName)
  const q = String(s.StopName?.Zh_tw || '').replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()
  const d = await bus.searchStops(q, s.City).catch(() => null)
  if (my !== seq) return
  const code = props.codes.stop(placeOfStop(d?.Groups, s))
  bus.noteCity(placeCode(props.codes.parse(code)), s.City)
  bus.notePick(code, { route: busRoute.value, dir, stop: s.StopUID })
  done(code, name)
}

/* ---------- 打開、選好 ---------- */
watch(
  open,
  (v) => {
    seq += 1
    if (!v) return
    const { rail, bus: stop } = props.uses
    kind.value = !rail || (stop && (selectedStop.value || (!selected.value && recall(KIND_KEY) === 'bus'))) ? 'bus' : 'rail'
    view.value = recall(STORE_KEY) === 'net' ? 'net' : 'line'
    keyword.value = ''
    tapped.value = ''
    line.value = linesOf(selected.value)[0] || ''
    focus.value = { uids: [selected.value].filter(Boolean) }
    listReady.value = showList.value
    netReady.value = showNet.value
    const was = bus.picks[props.code]
    const last = was || bus.lastPick
    routeWord.value = ''
    stopWord.value = ''
    busRoute.value = last?.route || null
    busDir.value = last?.dir ?? null
    busStop.value = was?.stop || ''
  },
  { immediate: true },
)
watch(showList, (v) => v && (listReady.value = true))
watch(showNet, (v) => v && (netReady.value = true))

function done(code, name) {
  emit('pick', code, name)
  open.value = false
}
function clear() {
  tapped.value = ''
  busStop.value = ''
  emit('pick', '')
}

/** 清單選了路線：圖移到那條線；已經標示的車站在這條線上就停在那一站 */
function onLine(uid) {
  line.value = uid
  if (!uid) return
  const uids = (stations.stationsByLine.get(uid) || []).map((s) => s.StationUID)
  focus.value = { uids: uids.includes(current.value) ? [current.value] : uids }
}

/** 圖上點了車站：清單換到那條線 */
function onTap(uid) {
  tapped.value = uid
  if (!uid) return
  keyword.value = ''
  const lines = linesOf(uid)
  if (!lines.includes(line.value)) line.value = lines[0] || ''
}

/** 把圖移到這一站、打開小卡 */
function locate(uid) {
  onTap(uid)
  focus.value = { uids: [uid], card: true }
  document.activeElement?.blur()
}

function choose(s) {
  if (finding.value && net.value?.has(s.StationUID)) locate(s.StationUID)
  else done(s.StationUID)
}

/** 切換分頁；搜尋到一半切到路網圖：圖停在第一個結果 */
function show(v) {
  kind.value = v === 'bus' ? 'bus' : 'rail'
  if (props.uses.bus) remember(KIND_KEY, kind.value)
  if (v !== 'line' && v !== 'net') return
  const hit = v === 'net' && keyword.value.trim() ? list.value?.first() : null
  view.value = v
  if (hit) locate(hit.StationUID)
  remember(STORE_KEY, v)
}

/** 搜尋框共用，字各記各的：車站、公車路線、那條路線的站牌 */
const word = computed({
  get: () => (!onBus.value ? keyword : inRoute.value ? stopWord : routeWord).value,
  set: (v) => ((!onBus.value ? keyword : inRoute.value ? stopWord : routeWord).value = v),
})
const wordHint = computed(() => t(!onBus.value ? 'station.search' : inRoute.value ? 'bus.board.filter' : 'bus.od.ph.route'))
</script>

<template>
  <train-modal v-model="open" fullscreen :close-label="t('common.close')" body-class="spk-body">
    <template #header>
      <div class="spk__head">
        <b>{{ title }}</b>
        <SegTabs v-if="!wide && tabs.length === 2" :id="id" class="spk__tabs" :tabs="tabs" :model-value="tab" :aria-label="t('bus.od.method')" @update:model-value="show" />
      </div>
    </template>

    <div class="spk">
      <div class="spk__top">
        <SegTabs v-if="tabs.length && (wide || tabs.length > 2)" :id="id" class="spk__row" :tabs="tabs" :model-value="tab" :aria-label="t('bus.od.method')" @update:model-value="show" />
        <train-input v-model="word" class="spk__find" type="search" enterkeyhint="search" prefix-icon="search" clearable :placeholder="wordHint" :aria-label="wordHint" @enter="$event.isComposing || $event.target.blur()" />
      </div>
      <template v-if="uses.rail">
        <section
          :id="`${id}-${wide ? 'rail' : 'line'}-panel`"
          class="spk__list"
          :class="{ 'is-off': !showList, 'is-find': finding }"
          :role="wide ? 'region' : 'tabpanel'"
          :aria-label="t('station.byLine')"
        >
          <StationList v-if="listReady" ref="list" :line="finding ? '' : line" :keyword="keyword" :current="current" @update:line="onLine" @choose="choose" />
          <div v-if="selected && !finding" class="panel-foot">
            <train-link @click="clear">{{ t('station.clear') }}</train-link>
          </div>
        </section>
        <section :id="`${id}-net-panel`" class="spk__net" :class="{ 'is-off': !showNet }" :role="wide ? 'region' : 'tabpanel'" :aria-label="t('station.map')">
          <RailwayMap v-if="netReady" ref="net" :selected="selected" :focus="focus" @pick="onTap" @confirm="done($event)" />
        </section>
      </template>
      <template v-if="onBus">
        <section :id="`${id}-bus-panel`" class="spk__list" :role="tabs.length ? 'tabpanel' : 'region'" :aria-label="t('station.byBus')">
          <BusRouteStops v-if="inRoute" v-model:dir="busDir" :route="busRoute" :side="side" :current="busStop" :keyword="stopWord" @choose="chooseStop" @back="busRoute = null" />
          <BusRouteList v-else :keyword="routeWord" :current="busRoute?.RouteUID" @choose="chooseRoute" />
          <div v-if="selectedStop" class="panel-foot">
            <train-link @click="clear">{{ t('station.clear') }}</train-link>
          </div>
        </section>
        <section v-if="wide" class="spk__net spk__stops" role="region" :aria-label="t('bus.stopList')">
          <BusRouteStops v-if="busRoute" v-model:dir="busDir" both :route="busRoute" :side="side" :current="busStop" @choose="chooseStop" />
        </section>
      </template>
    </div>
  </train-modal>
</template>

<style scoped>
.spk__head {
  display: flex;
  align-items: center;
  gap: 10px;
}
.spk__head b {
  flex: none;
  font-size: 16px;
}
.spk__tabs {
  flex: 1;
  max-width: 280px;
  grid-auto-columns: auto;
  margin: 0 auto;
}
.spk__tabs :deep(button) {
  min-height: 34px;
  white-space: nowrap;
}
/* 自己一排：三個分頁，或電腦左欄的鐵路、公車 */
.spk__row {
  margin: 0 16px 10px;
}
.spk__row :deep(button) {
  min-height: 40px;
  padding: 2px 4px;
  font-size: 13px;
  line-height: 1.15;
}
/* 兩邊疊在同一格，沒在看的那一邊藏起來但留著捲動的位置 */
.spk {
  display: grid;
  grid-template: auto minmax(0, 1fr) / minmax(0, 1fr);
  height: 100%;
}
.spk__top {
  display: grid;
  min-width: 0;
}
.spk__find {
  margin: 0 16px 10px;
}
.spk__list,
.spk__net {
  grid-area: 2 / 1;
  min-width: 0;
  min-height: 0;
}
.spk__list {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 0 16px calc(10px + env(safe-area-inset-bottom));
  background: #fff;
}
.is-off {
  visibility: hidden;
}
.spk__net {
  isolation: isolate;
  border-top: 1px solid var(--v3-line-3);
}
.spk__stops {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px 20px;
}
/* 在路網圖分頁搜尋：只列結果 */
.is-find :deep(.line-switch) {
  display: none;
}
/* iPhone：字不小於 16px，點進去不會自動放大畫面 */
@media (pointer: coarse) {
  .spk__find :deep(input) {
    font-size: 16px;
  }
}
@media (min-width: 1024px) {
  .spk {
    grid-template-columns: 372px minmax(0, 1fr);
  }
  .spk__row {
    margin: 12px 14px 0;
  }
  .spk__find {
    margin: 12px 14px 10px;
  }
  .spk__list {
    padding: 0 14px 12px;
  }
  .spk__net {
    grid-area: 1 / 2 / 3;
    border-top: 0;
    border-left: 1px solid var(--v3-line-3);
  }
}
</style>
<style>
.spk-body {
  padding: 0 !important;
  overflow: hidden !important;
}
.train-modal__header:has(+ .spk-body) .train-modal__close:not(:hover) {
  background: #eef2f7;
}
/* 手機：標題和搜尋框連在一起，線畫在搜尋框下面 */
@media (max-width: 1023px) {
  .train-modal__header:has(+ .spk-body) {
    padding: 10px 12px 10px 16px;
    border-bottom: 0;
  }
}
</style>
