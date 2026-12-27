<script setup>
/**
 * 第三版的結果總覽：上面兩個頁籤「路由圖表」「路徑（數量）」，下面是圖表或路徑直欄。
 *   路由圖表：JourneyDiagram 第三版（白底站牌、每段至少 48px、步行｜候車拆開的轉乘膠囊），
 *             藍框＝目前那張卡片，選中的欄橫向平滑捲到置中；點一欄 emit('select', i)
 *   路徑：開發版的直欄（RouteColumns），勾掉的路由下面就不列；研究模式多「選擇路由」
 * 排序不放在這裡（手機在藍色帶子、桌機在結果上方）
 * tabs＝false：不畫頁籤（1280 版面的直立頁籤在面板外面）
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import JourneyDiagram from '@/components/JourneyDiagram.vue'
import RouteColumns from '@/components/RouteColumns.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useSearch } from '@/composables/useSearchPage'
import { usePublicLineStore } from '@/stores/publicLine'
import { useJourneyView } from '@/composables/useJourneyView'
import { nameOf } from '@/utils/format'
import { parseRouteCode } from '@/utils/routeCode'

const props = defineProps({
  dayBase: { type: Number, default: 0 },
  active: { type: Number, default: -1 },
  tabs: { type: Boolean, default: true },
  /** 圖表上方的說明（各版面不同：點一欄是開卡片還是捲過去） */
  hint: { type: String, default: '' },
})
const emit = defineEmits(['select', 'pick'])

const { t } = useI18n()
const search = useSearch()
const v = useJourneyView()
const lineStore = usePublicLineStore()

/** 路徑清單的欄：每條路徑的路由代碼（後端沒給代碼的舊資料畫成錯誤欄，不影響勾選） */
const routeColumns = computed(() => search.routeGroups.map((g) => ({ key: g.key, code: g.route || '' })))

/**
 * 路徑條用的名稱、顏色：從這次結果的班次對照（路由代碼裡是車站代碼、路線代碼）。
 * 站名：各段的 From／To（StationUID → 目前語系名稱）。
 * 路線色：路由代碼的第 n 個搭乘段對到班次的第 n 個搭乘段，取那段的路線色
 * 公車段的代碼是路線編號，標誌要寫的路線號碼也從班次來。
 * （臺鐵、高鐵直達段在代碼裡只寫業者代碼，實際路線在班次裡）；對不上就用路線資料的顏色
 */
const lookup = computed(() => {
  const stations = new Map()
  const colors = new Map()
  const buses = new Map()
  search.routeGroups.forEach((g) => {
    const j = g.journeys[0]
    const legs = j?.Legs || []
    legs.forEach((leg) => {
      for (const end of [leg.From, leg.To]) {
        if (end?.StationUID && !stations.has(end.StationUID)) stations.set(end.StationUID, v.placeName(end))
      }
    })
    const parsed = parseRouteCode(g.route)
    if (!parsed.ok) return
    const rides = legs.filter((leg) => leg.Type === 'ride')
    parsed.legs
      .filter((leg) => leg.type === 'ride')
      .forEach((leg, n) => {
        const uid = rides[n]?.LineUID
        if (leg.bus && rides[n]) buses.set(leg.line, nameOf(rides[n].LineName))
        if (!colors.has(leg.line) && uid && lineStore.lineMap.has(uid)) colors.set(leg.line, lineStore.lineColor(uid))
      })
  })
  return { stations, colors, buses }
})

const stationName = (code) => lookup.value.stations.get(code) || ''
const lineColor = (code) => lookup.value.colors.get(code) || (lineStore.lineMap.has(code) ? lineStore.lineColor(code) : '')
const lineLabel = (code) => lookup.value.buses.get(code) || lineStore.lineMap.get(code)?.LineID || ''
const lineName = (code) => (lineStore.lineMap.has(code) ? lineStore.lineName(code) : '')


const latestFirst = computed(() => !!search.meta?.search_time && search.meta?.by === 'arr')

const diagram = ref(null)
defineExpose({ centerActive: (smooth) => diagram.value?.centerActive(smooth) })
</script>

<template>
  <section class="v3-ov">
    <div v-if="tabs" class="v3-vt" role="tablist">
      <button
        type="button"
        role="tab"
        :class="{ 'is-on': search.overviewTab === 'diagram' }"
        :aria-selected="search.overviewTab === 'diagram' ? 'true' : 'false'"
        @click="search.overviewTab = 'diagram'"
      >
        {{ t('diagram.title') }}
      </button>
      <button
        type="button"
        role="tab"
        :class="{ 'is-on': search.overviewTab === 'routes' }"
        :aria-selected="search.overviewTab === 'routes' ? 'true' : 'false'"
        @click="search.overviewTab = 'routes'"
      >
        {{ t('route.title') }}<em class="bc">{{ search.routeGroups.length }}</em>
      </button>
    </div>
    <slot name="below-tabs" />

    <template v-if="search.overviewTab === 'diagram'">
      <p v-if="hint" class="v3-ov__hint">{{ hint }}</p>
      <div class="v3-ov__chart">
        <JourneyDiagram
          v-if="search.visibleJourneys.length"
          ref="diagram"
          v3
          :compress="false"
          :journeys="search.visibleJourneys"
          :day-base="dayBase"
          :active="active"
          :latest-first="latestFirst"
          @select="emit('select', $event)"
        />
      </div>
    </template>
    <template v-else>
      <div class="v3-ov__routes-head">
        <p class="v3-ov__hint">{{ t('v3.routes.hint') }}</p>
        <button v-if="!search.isTraveler" type="button" class="v3-pickbtn" :disabled="search.loading || !search.canSearch" @click="emit('pick')">
          <V3Icon name="line" :size="15" />{{ t('picker.open') }}
        </button>
      </div>
      <RouteColumns
        :routes="routeColumns"
        :hidden="search.hiddenRoutes"
        :station-name="stationName"
        :line-color="lineColor"
        :line-label="lineLabel"
        :line-name="lineName"
        variant="side"
        class="v3-ov__routes"
        @toggle="search.toggleRoute"
        @fastest="search.showFastestRoutes"
      />
    </template>
  </section>
</template>
