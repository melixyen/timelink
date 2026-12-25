<script setup>
/**
 * 完整動線：#/trip?<app_trip/plan 的參數>[&n=第幾個方案]。沒有參數時只有表單；有的話直接在下面列出完整的方案，
 * 一次看一個，用上方的 tab 或左右滑切換（TripPlans）；看到第幾個記在網址的 n。
 * 手動送出和 AI 助理的卡片都是換網址進來，查詢只看網址（stores/trip.js）。
 * 每一段可以到軌道、公車的查詢頁看詳細，回來時（上一頁，或導航的「完整動線」）還是最後的結果，捲在離開時的位置。
 * 有結果時表單收成一行（起訖、日期、時刻），按「改條件」才展開。
 * 點一段搭乘跳出列車時刻表或公車的路線站牌列表，標出搭乘範圍；只是對話視窗，不換網址，按上一頁先關視窗
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import TrainStopsModal from '@/components/TrainStopsModal.vue'
import TripBusStops from '@/components/trip/TripBusStops.vue'
import TripForm from '@/components/trip/TripForm.vue'
import TripPlans from '@/components/trip/TripPlans.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { useTripStore } from '@/stores/trip'
import { busName } from '@/stores/bus'
import V3Icon from '@/components/V3Icon.vue'
import { useBackClose } from '@/composables/useBackClose'
import { useReducedMotion } from '@/utils/media'
import { isTripQuery, tripKey, tripParams } from '@/utils/trip'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const trip = useTripStore()
const stations = usePublicStationStore()
const reduced = useReducedMotion()
const hint = ref('')
const results = ref(null)
/** 有結果時表單收成一行，按「改條件」才展開；沒有方案、查詢失敗時直接展開 */
const editing = ref(false)

const plans = computed(() => trip.data?.Cards || [])
/** 目前看的方案（0 起算）：切換時只換網址的 n，不進瀏覽紀錄 */
const picked = computed({
  get: () => (plans.value[Number(route.query.n) - 1] ? Number(route.query.n) - 1 : 0),
  set: (i) => router.replace({ path: '/trip', query: { ...route.query, n: String(i + 1) } }),
})

/** 起點或終點顯示的名稱：地點、車站、目前位置 */
function endName(side) {
  const p = trip.params || {}
  const end = trip.data?.[side === 'from' ? 'Origin' : 'Destination']
  if (p[`${side}_place`]) return p[`${side}_place`]
  if (p[side]) return stations.stationName(p[side])
  return busName(end?.Name) || t('bus.od.here')
}
const names = computed(() => ({ from: endName('from'), to: endName('to') }))
const condition = computed(() => {
  const at = trip.data?.At
  if (!at) return ''
  const [, m, d] = at.Date.split('-').map(Number)
  const day = `${m}/${d} ${t(`week.${new Date(`${at.Date}T00:00:00`).getDay()}`)}`
  return /^\d/.test(at.Time) ? `${day} ${at.Time} ${t(at.By === 'arr' ? 'ai.by.arr' : 'ai.by.dep')}` : `${day} ${t(`ai.when.${at.Time}`)}`
})
const none = computed(() => {
  const d = trip.data
  if (!d || plans.value.length) return ''
  return t(`trip.none.${d.Reason || 'noPlan'}`, { name: names.value[d.Missing || 'to'], km: Math.round((trip.meta?.max_meters || 0) / 1000) })
})
const folds = computed(() => !!trip.params && !trip.error && !none.value)
const guess = computed(() => {
  const end = plans.value.some((c) => c.Kind === 'rail') && [trip.data.Destination, trip.data.Origin].find((x) => x?.Guess)
  return end ? t('ai.plan.guess', { place: end.Place, name: stations.stationName(end.Station.StationUID) }) : ''
})

/** 點開的那一段；關掉時內容留著，讓收起的動畫有東西可以畫 */
const railStops = ref({})
const busStops = ref({})
const railOpen = ref(false)
const busOpen = ref(false)
function openStops(x) {
  if (x.mode === 'rail') {
    railStops.value = x
    railOpen.value = true
  } else {
    busStops.value = x
    busOpen.value = true
  }
}
const popup = computed({
  get: () => railOpen.value || busOpen.value,
  set: () => (railOpen.value = busOpen.value = false),
})
watch(() => route.fullPath, () => (popup.value = false))
useBackClose(popup)

async function submit() {
  const p = await trip.read()
  hint.value = p ? '' : t('trip.needEnds')
  if (!p) return
  if (tripKey(p) === tripKey(tripParams(route.query))) {
    await router.replace({ path: '/trip', query: p }) // 重查時從第一個方案看起
    view(true)
  } else router.push({ path: '/trip', query: p })
}

/** 結果出來時捲到結果；已經看得到開頭時不動 */
async function focus() {
  await nextTick()
  const top = results.value?.getBoundingClientRect().top
  if (top >= 0 && top < window.innerHeight * 0.6) return
  results.value?.scrollIntoView({ block: 'start', behavior: reduced.value ? 'auto' : 'smooth' })
}
async function view(again = false) {
  editing.value = false
  if (await trip.show(route.query, again)) focus()
}

const viewKey = (q) => tripKey(tripParams(q))
let back = null
watch(() => viewKey(route.query), () => route.name === 'trip' && !back && view())
// 在這一頁從 AI 助理點同一次查詢的另一張卡片：只換方案，結果還在下面看不到時捲過去
watch(() => route.query.n, async () => {
  await nextTick()
  if (!back) focus()
})
onMounted(async () => {
  back = trip.last
  // 從導航回來時網址沒有條件：換成最後那次查詢的，停在離開時的那個方案
  if (back && !isTripQuery(route.query)) await router.replace({ path: '/trip', query: back.query })
  if (back && viewKey(back.query) === viewKey(route.query) && back.query.n === route.query.n) {
    editing.value = back.editing
    if (await trip.show(route.query)) {
      await nextTick()
      window.scrollTo({ top: back.top, behavior: 'instant' })
    }
  } else {
    window.scrollTo({ top: 0, behavior: 'instant' })
    view()
  }
  back = null
})
onBeforeRouteLeave(() => {
  trip.last = isTripQuery(route.query) ? { query: { ...route.query }, top: window.scrollY, editing: editing.value } : null
})
</script>

<template>
  <div class="trip">
    <h1 class="trip__title">{{ t('nav.trip') }}</h1>
    <header v-if="trip.params" class="trip__bar">
      <div>
        <h2>{{ names.from }} → {{ names.to }}</h2>
        <p v-if="condition">{{ condition }}<template v-if="plans.length">・{{ t('trip.count', { count: plans.length }) }}</template></p>
      </div>
      <button v-if="folds" type="button" :aria-expanded="editing ? 'true' : 'false'" @click="editing = !editing"><V3Icon name="sliders" :size="16" />{{ t(editing ? 'nav.close' : 'v3.band.edit') }}</button>
    </header>
    <TripForm v-if="!folds || editing" @submit="submit" />
    <p v-if="hint && (!folds || editing)" class="v3-form__error" role="alert">{{ hint }}</p>

    <train-spinner v-if="trip.loading" block :text="t('search.loading')" />
    <p v-else-if="trip.error" class="v3-form__error" role="alert">{{ trip.error }}</p>
    <section v-else-if="trip.data" ref="results" class="trip__results" aria-live="polite">
      <p v-if="none" class="trip__none">{{ none }}</p>
      <p v-if="guess" class="v3-form__error">{{ guess }}</p>
      <p v-if="trip.data.Incomplete.length" class="v3-form__error">{{ t('trip.partial') }}</p>
      <TripPlans v-if="plans.length" :key="viewKey(trip.params)" v-model="picked" :cards="plans" :at="trip.data.At" :names="names" @stops="openStops" />
      <p v-if="plans.length" class="trip__note">{{ t('trip.note') }}</p>
    </section>

    <TrainStopsModal v-model="railOpen" v3 :leg="railStops.leg" :week="railStops.week" :station-links="false" />
    <TripBusStops v-model="busOpen" :leg="busStops.leg" :view="busStops.view" />
  </div>
</template>

<style scoped>
.trip {
  display: flex;
  flex-direction: column;
  gap: 14px;
  max-width: 640px;
  margin: 0 auto;
  color: var(--v3-text);
}
.trip__title {
  margin: 0;
  font-size: 21px;
}
.trip__results {
  display: flex;
  flex-direction: column;
  gap: 14px;
  scroll-margin-top: 66px;
}
.trip__bar {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px 10px 14px;
  border-radius: 14px;
  background: #fff;
  box-shadow: 0 1px 0 var(--v3-line), 0 4px 14px rgba(15, 40, 80, 0.06);
}
.trip__bar div {
  flex: 1;
  min-width: 0;
}
.trip__bar h2 {
  margin: 0;
  font-size: 17px;
  line-height: 1.35;
  overflow-wrap: anywhere;
}
.trip__bar button {
  flex: none;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  max-width: 40%;
  min-height: 44px;
  padding: 5px 11px;
  border: 1px solid var(--v3-blue);
  border-radius: 10px;
  background: #fff;
  color: var(--v3-blue);
  font: inherit;
  font-size: 14px;
  font-weight: 700;
  line-height: 1.25;
  cursor: pointer;
}
.trip__bar button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.trip__bar p,
.trip__note {
  margin: 2px 0 0;
  font-size: 13px;
  color: var(--v3-text-2);
}
.trip p.v3-form__error {
  margin: 0;
}
.trip__none {
  margin: 0;
  padding: 26px 16px;
  border-radius: 14px;
  background: #fff;
  text-align: center;
}
</style>
