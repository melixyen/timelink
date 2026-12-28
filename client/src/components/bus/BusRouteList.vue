<script setup>
/**
 * 選站視窗（StationPicker）找公車路線：打路線編號就列出符合的，還沒打字時列收藏與最近看過的。
 * 畫出來放進直向的 flex 容器用：清單（.option-list）吃滿剩下的高度、自己捲動
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import { useBusSaved } from '@/composables/useBusSaved'
import { busAltName, busName, sortRoutes, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'

const props = defineProps({
  /** 搜尋框裡的字 */
  keyword: { type: String, default: '' },
  /** 選了哪一條（RouteUID） */
  current: { type: String, default: '' },
  /** 經過選定站位的路線（RouteUID 的 Set）：標出來 */
  passes: { type: Object, default: null },
})
/** choose({ RouteUID, RouteName, Scope }) */
const emit = defineEmits(['choose'])

const { t } = useI18n()
const bus = useBusStore()
const saved = useBusSaved()

const q = computed(() => props.keyword.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase())
const list = ref([])
const total = ref(0)
/** 清單是找哪個字的 */
const asked = ref('')
const error = ref('')
let timer = null
let seq = 0
async function search(text) {
  const my = ++seq
  error.value = ''
  try {
    const d = await bus.searchRoutes(text)
    if (my !== seq) return
    list.value = sortRoutes(d?.Routes || [])
    total.value = d?.Total ?? 0
  } catch (e) {
    if (my !== seq) return
    list.value = []
    error.value = apiErrorText(e)
  }
  asked.value = text
}
watch(
  q,
  (text) => {
    clearTimeout(timer)
    seq += 1
    if (text) timer = setTimeout(() => search(text), bus.peekSearch('route', text) ? 0 : 250)
    else asked.value = ''
  },
  { immediate: true },
)
onBeforeUnmount(() => clearTimeout(timer))

const ofSaved = (x) => ({ RouteUID: x.id, RouteName: x.name, Scope: x.scope, DepartureStopName: x.from, DestinationStopName: x.to })
const groups = computed(() =>
  q.value
    ? [{ id: 'found', items: list.value }]
    : [
        { id: 'fav', title: t('bus.saved.fav'), items: saved.favs('route').map(ofSaved) },
        { id: 'recent', title: t('bus.saved.recent'), items: saved.recentOnly('route').map(ofSaved) },
      ].filter((g) => g.items.length),
)
const between = (r) => [r.DepartureStopName, r.DestinationStopName].map(busName).filter(Boolean).join(' ⇄ ')
</script>

<template>
  <div class="option-list">
    <train-spinner v-if="q && !asked" block :text="t('common.loading')" />
    <p v-else-if="q && error" class="bus-msg is-error">
      {{ error }}
      <button type="button" class="bus-retry" @click="search(q)">{{ t('bus.retry') }}</button>
    </p>
    <p v-else-if="q && !list.length" class="bus-msg">{{ t('bus.noResult', { q: asked }) }}</p>
    <p v-else-if="!groups.length" class="bus-msg">{{ t('station.byBus.hint') }}</p>
    <template v-else>
      <section v-for="g in groups" :key="g.id">
        <h3 v-if="g.title" class="brl__title">{{ g.title }}</h3>
        <button
          v-for="r in g.items"
          :key="r.RouteUID"
          type="button"
          class="brl__row"
          :class="{ 'is-on': r.RouteUID === current }"
          :aria-current="r.RouteUID === current ? 'true' : undefined"
          @click="emit('choose', r)"
        >
          <BusRouteRow :name="busName(r.RouteName)" :scope="r.Scope" :sub="between(r)" :alt="busAltName(r.RouteName)" :alt-mark="asked" />
          <span v-if="passes?.has(r.RouteUID)" class="brl__pass">{{ t('bus.passSelected') }}</span>
        </button>
      </section>
      <p v-if="q && total > list.length" class="bus-count">{{ t('bus.tooMany', { n: total, limit: list.length }) }}</p>
    </template>
  </div>
</template>

<style scoped>
.brl__pass {
  position: absolute;
  top: 6px;
  right: 8px;
  padding: 1px 8px;
  border-radius: 999px;
  background: #ffefb8;
  color: #6d5200;
  font-size: 11px;
  font-weight: 800;
  white-space: nowrap;
}
.brl__title {
  margin: 0;
  padding: 8px 4px 4px;
  color: var(--muted);
  font-size: 13px;
  font-weight: 400;
}
.brl__row {
  position: relative;
  display: block;
  width: 100%;
  padding: 0;
  border: 0;
  border-bottom: 1px solid var(--v3-line-3);
  background: none;
  color: inherit;
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.brl__row.is-on,
.brl__row.is-on :deep(.bus-row) {
  background: var(--primary-soft);
}
.brl__row:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -3px;
}
</style>
