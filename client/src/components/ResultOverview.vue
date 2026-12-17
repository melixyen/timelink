<script setup>
/**
 * 查詢結果總覽：路由圖表（JourneyDiagram）與路徑勾選清單（RouteColumns）包在同一塊，
 * 上方頁籤切換兩者（目前頁籤存在 search.overviewTab），下方是兩者共用的快速排序（QuickSort）。
 * 圖表、清單、排序都作用在同一份結果：排序與勾選會同步到圖表的欄與下方的卡片
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import JourneyDiagram from '@/components/JourneyDiagram.vue'
import QuickSort from '@/components/QuickSort.vue'
import RouteColumns from '@/components/RouteColumns.vue'
import { useSearchStore } from '@/stores/search'
import { usePublicLineStore } from '@/stores/publicLine'
import { nameOf } from '@/utils/format'
import { parseRouteCode } from '@/utils/routeCode'

defineProps({
  /** 方案時刻所在的營運日比查詢那一天差幾天（傳給圖表標跨日） */
  dayBase: { type: Number, default: 0 },
  /** 圖表上目前選中的欄 */
  active: { type: Number, default: -1 },
})
const emit = defineEmits(['select'])

const { t } = useI18n()
const search = useSearchStore()
const lineStore = usePublicLineStore()

/** 路徑清單的欄：每條路徑的路由代碼（後端沒給代碼的舊資料畫成錯誤欄，不影響勾選） */
const routeColumns = computed(() => search.routeGroups.map((g) => ({ key: g.key, code: g.route || '' })))

/**
 * 路徑條用的名稱、顏色：從這次結果的班次對照（路由代碼裡是車站代碼、路線代碼）。
 * 站名：各段的 From／To（StationUID → 目前語系名稱）。
 * 路線色：路由代碼的第 n 個搭乘段對到班次的第 n 個搭乘段，取那段的路線色
 * （臺鐵、高鐵直達段在代碼裡只寫業者代碼，實際路線在班次裡）；對不上就用路線資料的顏色
 */
const lookup = computed(() => {
  const stations = new Map()
  const colors = new Map()
  search.routeGroups.forEach((g) => {
    const j = g.journeys[0]
    const legs = j?.Legs || []
    legs.forEach((leg) => {
      for (const end of [leg.From, leg.To]) {
        if (end?.StationUID && !stations.has(end.StationUID)) stations.set(end.StationUID, nameOf(end.StationName))
      }
    })
    const parsed = parseRouteCode(g.route)
    if (!parsed.ok) return
    const rides = legs.filter((leg) => leg.Type === 'ride')
    parsed.legs
      .filter((leg) => leg.type === 'ride')
      .forEach((leg, n) => {
        const uid = rides[n]?.LineUID
        if (!colors.has(leg.line) && uid && lineStore.lineMap.has(uid)) colors.set(leg.line, lineStore.lineColor(uid))
      })
  })
  return { stations, colors }
})

const stationName = (code) => lookup.value.stations.get(code) || ''
const lineColor = (code) => lookup.value.colors.get(code) || (lineStore.lineMap.has(code) ? lineStore.lineColor(code) : '')
const lineLabel = (code) => lineStore.lineMap.get(code)?.LineID || ''
const lineName = (code) => (lineStore.lineMap.has(code) ? lineStore.lineName(code) : '')

const tabs = computed(() => [
  { name: 'diagram', label: t('diagram.title') },
  // 路徑數用頁籤的計數圓圈（badge）表示，不寫進名稱
  { name: 'routes', label: t('route.title'), badge: search.routeGroups.length },
])
</script>

<template>
  <section class="result-overview">
    <div class="result-overview__head">
      <train-tabs v-model="search.overviewTab" :items="tabs" type="box" />
      <span v-if="search.overviewTab === 'diagram'" class="quick-hint">{{ t('diagram.hint') }}</span>
    </div>
    <div class="result-overview__body">
      <template v-if="search.overviewTab === 'diagram'">
        <JourneyDiagram
          v-if="!search.loading && search.visibleJourneys.length"
          :journeys="search.visibleJourneys"
          :day-base="dayBase"
          :active="active"
          :latest-first="!!search.meta?.search_time && search.meta?.by === 'arr'"
          @select="emit('select', $event)"
        />
      </template>
      <RouteColumns
        v-else
        :routes="routeColumns"
        :hidden="search.hiddenRoutes"
        :station-name="stationName"
        :line-color="lineColor"
        :line-label="lineLabel"
        :line-name="lineName"
        variant="side"
        @toggle="search.toggleRoute"
        @fastest="search.showFastestRoutes"
      />
    </div>
    <div class="result-overview__foot">
      <QuickSort v-model="search.quickSort" :disabled="search.loading" :by="search.meta?.by === 'arr' ? 'arr' : 'dep'" />
    </div>
  </section>
</template>
