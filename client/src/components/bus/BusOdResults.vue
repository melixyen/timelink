<script setup>
/**
 * 起訖查詢的結果（首頁「起訖」分頁的結果欄）：
 * - 摘要：查的是哪一組、各比對了幾個站位、幾個方案（手機收成一列時寫在那一列，brief；欄位改了還沒按「尋找」時，結果仍是查的那一組）；最快的要 2 小時以上、兩端都靠近軌道車站時建議改搭軌道並連到時刻檢索
 * - 方案清單｜路由圖表 兩個頁籤（同軌道）；快速排序：預設（直達在前）、最快（估）、最少站數、最便宜
 * - 轉乘方案先列 10 個，「看更多」最多 30 個
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import BusOdCard from '@/components/bus/BusOdCard.vue'
import BusOdChart from '@/components/bus/BusOdChart.vue'
import { OD_LIMIT_MORE } from '@/composables/useBusOd'
import { sortOdJourneys } from '@/utils/busOd'

const props = defineProps({ od: { type: Object, required: true }, brief: { type: Boolean, default: false } })
const { t } = useI18n()

const view = ref('list') // list | chart
const sort = ref('default')
const active = ref(-1)
const listEl = ref(null)
const SORTS = ['default', 'fastest', 'stops', 'cheapest']

const data = computed(() => props.od.data.value)
const journeys = computed(() => sortOdJourneys(data.value?.Journeys || [], sort.value))
const canMore = computed(() => !!data.value && props.od.limit.value < OD_LIMIT_MORE && (data.value.Total?.Transfer || 0) > journeys.value.filter((j) => j.Kind === 'transfer').length)
const railTo = computed(() => {
  const r = data.value?.Rail
  return r ? { path: '/search', query: { a: r.From.StationUID, b: r.To.StationUID } } : '/'
})
watch(data, () => {
  active.value = -1
})

async function pickCol(i) {
  active.value = i
  view.value = 'list'
  await nextTick()
  listEl.value?.querySelectorAll('.bod-card')?.[i]?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
</script>

<template>
  <div class="bod-res">
    <p v-if="!od.asked.value" class="bus-msg">{{ t('bus.hint.od') }}</p>
    <train-spinner v-else-if="od.loading.value" block :text="t('common.loading')" />
    <p v-else-if="od.error.value" class="bus-msg is-error">
      {{ od.error.value }}
      <button type="button" class="bus-retry" @click="od.run()">{{ t('bus.retry') }}</button>
    </p>
    <template v-else-if="data">
      <p v-if="!brief" class="bus-count">
        <b class="bod-res__od">{{ od.askedName('from') }} <span aria-hidden="true">▶</span> {{ od.askedName('to') }}</b>
        {{ t('bus.od.matched', { a: data.Origin.Stations.length, b: data.Destination.Stations.length }) }}
        <template v-if="journeys.length">・{{ t('bus.od.found', { d: data.Total.Direct, x: data.Total.Transfer }) }}</template>
      </p>
      <p v-if="data.SuggestRail" class="bod-rail-hint">
        {{ t('bus.od.rail') }}
        <RouterLink :to="railTo" class="bod-rail-hint__go">{{ t('bus.od.railGo') }}</RouterLink>
      </p>
      <p v-if="!journeys.length" class="bus-msg">{{ t('bus.od.none') }}</p>
      <template v-else>
        <div class="bod-res__bar">
          <div class="v3-seg bod-res__view" role="tablist" :aria-label="t('bus.od.view')">
            <button v-for="v in ['list', 'chart']" :key="v" type="button" role="tab" :class="{ 'is-on': view === v }" :aria-selected="view === v ? 'true' : 'false'" @click="view = v">
              {{ t(`bus.od.views.${v}`) }}
            </button>
          </div>
          <div class="bod-res__sort" role="radiogroup" :aria-label="t('bus.od.sort')">
            <button v-for="s in SORTS" :key="s" type="button" role="radio" class="bod-chip" :class="{ 'is-on': sort === s }" :aria-checked="sort === s ? 'true' : 'false'" @click="sort = s">
              {{ t(`bus.od.sorts.${s}`) }}
            </button>
          </div>
        </div>
        <p class="bod-res__note">{{ t('bus.od.estNote') }}</p>
        <BusOdChart v-if="view === 'chart'" :journeys="journeys" :active="active" @pick="pickCol" />
        <div v-else ref="listEl" class="bod-res__list">
          <BusOdCard v-for="(j, i) in journeys" :key="i" :journey="j" :index="i" :active="i === active" />
        </div>
        <button v-if="canMore" type="button" class="bus-retry bod-res__more" @click="od.more()">{{ t('bus.od.more') }}</button>
      </template>
    </template>
  </div>
</template>

<style scoped>
.bod-res {
  display: grid;
  gap: 10px;
}
.bod-res__od {
  display: block;
  color: var(--v3-navy);
  font-size: 16px;
}
.bod-res__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
}
.bod-res__view {
  flex: none;
  min-width: 200px;
}
.bod-res__sort {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.bod-chip {
  min-height: 32px;
  padding: 4px 12px;
  border: 1.5px solid var(--v3-line);
  border-radius: 999px;
  background: #fff;
  color: var(--v3-text-2);
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.bod-chip.is-on {
  border-color: var(--v3-navy);
  background: var(--v3-navy);
  color: #fff;
}
.bod-chip:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.bod-res__note {
  margin: 0 2px;
  font-size: 12px;
  color: var(--v3-text-3);
}
.bod-res__list {
  display: grid;
  gap: 10px;
}
@media (min-width: 1280px) {
  .bod-res__list {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
  }
}
.bod-rail-hint {
  margin: 0;
  padding: 8px 12px;
  border-radius: 10px;
  background: #fff7df;
  color: #6b4a00;
  font-size: 13.5px;
  line-height: 1.5;
}
.bod-rail-hint__go {
  margin-left: 6px;
  font-weight: 700;
  color: var(--v3-blue-dk);
}
.bod-res__more {
  justify-self: center;
}
</style>
