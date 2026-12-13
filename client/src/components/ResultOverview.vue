<script setup>
/**
 * 查詢結果總覽：路由圖表（JourneyDiagram）與路徑勾選清單（RouteFilter）包在同一塊，
 * 上方頁籤切換兩者（目前頁籤存在 search.overviewTab），下方是兩者共用的快速排序（QuickSort）。
 * 圖表、清單、排序都作用在同一份結果：排序與勾選會同步到圖表的欄與下方的卡片
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import JourneyDiagram from '@/components/JourneyDiagram.vue'
import QuickSort from '@/components/QuickSort.vue'
import RouteFilter from '@/components/RouteFilter.vue'
import { useSearchStore } from '@/stores/search'

defineProps({
  /** 方案時刻所在的營運日比查詢那一天差幾天（傳給圖表標跨日） */
  dayBase: { type: Number, default: 0 },
  /** 圖表上目前選中的欄 */
  active: { type: Number, default: -1 },
})
const emit = defineEmits(['select'])

const { t } = useI18n()
const search = useSearchStore()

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
      <RouteFilter
        v-else
        :groups="search.routeGroups"
        :hidden="search.hiddenRoutes"
        @toggle="search.toggleRoute"
        @fastest="search.showFastestRoutes"
      />
    </div>
    <div class="result-overview__foot">
      <QuickSort v-model="search.quickSort" :disabled="search.loading" :by="search.meta?.by === 'arr' ? 'arr' : 'dep'" />
    </div>
  </section>
</template>
