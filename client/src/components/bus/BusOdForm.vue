<script setup>
/**
 * 公車首頁「起訖」分頁的表單：起點、終點用和旅程、軌道運輸同一組欄位（EndPair），點了打開同一個起訖選擇器（StationPicker），這裡只找公車，兩端都選好就查：
 *   1. 在選擇器上方打站名（public_bus_stop/search，同一個地方的同名站位併成一筆，選了全部一起算），一定要從快速選單選定
 *   2. 公車站牌分頁：先選路線，再點一站
 *   3. 地圖分頁（能用時）：點地圖或定位，半徑 200／300／500 m，用整個範圍或只用一個站位（BusNearbyMap 嵌在分頁裡）
 *   4. 目前位置分頁（300 m）
 * 還有一端沒有輸入就按尋找：不查，表單上提示，沒輸入的那一端加紅框
 * 網址是 #/bus?m=od&map=od&side=from|to&lat=&lng=&r=（舊的連結）時照樣打開整頁的地圖選點（push；關掉是上一頁）
 * 手機（fold）：兩端都選好後收成一列（起點 ▶ 終點），結果才不會被欄位推到畫面外；按「改條件」展開，按「‹」回到填好的表單
 */
import { computed, nextTick, provide, reactive, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import EndPair from '@/components/EndPair.vue'
import StationPicker from '@/components/StationPicker.vue'
import V3Icon from '@/components/V3Icon.vue'
import BusNearbyMap from '@/components/bus/BusNearbyMap.vue'
import { hasMap } from '@/maps'
import { closeMapQuery } from '@/utils/busMapRoute'
import { busName, useBusStore } from '@/stores/bus'
import { pointName } from '@/stores/tripSearch'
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

const USES = { rail: false, bus: true }
const WAYS = ['stations', 'map', 'here']
/** 起訖選擇器：起點、終點各一個（打開過才建立），各自留著上次的分頁與找過的路線；pickEnd 是各端 EndPair 給的讀寫與設定 */
const SIDES = ['from', 'to']
const pickEnd = shallowRef({})
/** 現在打開的是哪一端 */
const opened = ref('')
function setOpen(s, v) {
  if (v) opened.value = s
  else if (opened.value === s) opened.value = ''
}
/** 起訖欄位讀寫的是 useBusOd 的端點 */
const endOf = (side) => computed({ get: () => props.od[side].value, set: (v) => props.od.setEnd(side, v) })
const form = reactive({ from: endOf('from'), to: endOf('to') })
/** 站名搜尋的結果只有選的時候知道叫什麼 */
const onLocked = (side, spec, name) => (bus.odLabels[spec] = name || pointName(spec))
provide('browseStations', (s, end) => {
  pickEnd.value = { ...pickEnd.value, [s]: end }
  opened.value = s
})
/** 按了尋找、還有一端沒有輸入：提示，沒輸入的加紅框（填好就收掉） */
const missing = ref(false)
watch(() => props.od.ready.value, (v) => v && (missing.value = false))
function onSubmit() {
  if (!props.od.ready.value) {
    missing.value = true
    return
  }
  props.od.submit(props.fold)
}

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

/* ---------- 起訖選擇器 ---------- */
/** 地圖分頁：圓內全部站位，或只用一個站位 */
const areaSpec = (p) => formatOdEnd({ kind: 'geo', lat: p.lat, lon: p.lng, r: p.r })
const stationSpec = (st) => (st.StationID ? formatOdEnd({ kind: 'station', scope: st.Scope, station: st.StationID }) : formatOdEnd({ kind: 'stop', stop: st.StopUIDs[0] }))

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
    <form v-show="!folded" ref="fields" class="bod-form__fields" tabindex="-1" @submit.prevent="onSubmit">
      <EndPair :form="form" :uses="USES" :ways="WAYS" end-key="trip" :codes="odCodes" :names="od.nameOf" :missing="missing" @locked="onLocked" />
      <div v-if="missing" class="v3-form__error" role="alert">{{ t('trip.error.noEnd') }}</div>
      <button type="submit" class="v3-go" :disabled="od.loading.value">
        <V3Icon name="search" :size="20" />{{ t(od.loading.value ? 'search.loading' : fold && od.asked.value ? 'v3.form.again' : 'search.button') }}
      </button>
      <button v-if="fold && od.asked.value" type="button" class="bod-form__fold" @click="od.fold()"><V3Icon name="chevu" :size="13" />{{ t('bus.od.fold') }}</button>
    </form>

    <template v-for="s in SIDES" :key="s">
      <StationPicker v-if="pickEnd[s]" :model-value="opened === s" :end="pickEnd[s]" :has-map="canMap" @update:model-value="setOpen(s, $event)">
        <template #map="{ alive, shown, done }">
          <BusNearbyMap embed :alive="alive" :visible="shown" :pick="s" @pick-area="(p) => done(areaSpec(p), t('trip.point'))" @pick-station="(st) => done(stationSpec(st), busName(st.StationName))" />
        </template>
      </StationPicker>
    </template>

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
</style>
