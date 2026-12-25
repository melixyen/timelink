<script setup>
/**
 * 完整動線：#/trip?<app_trip/plan 的參數>[&n=第幾個方案]。沒有參數時只有表單；有的話直接在下面列出完整的方案。
 * 手動送出和 AI 助理的卡片都是換網址進來，查詢只看網址（stores/trip.js）。
 * 每一段可以到軌道、公車的查詢頁看詳細，回來時（上一頁，或導航的「完整動線」）還是最後的結果，捲在離開時的位置。
 * 點一段搭乘跳出列車時刻表或公車的路線站牌列表，標出搭乘範圍；只是對話視窗，不換網址
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import TrainStopsModal from '@/components/TrainStopsModal.vue'
import TripBusStops from '@/components/trip/TripBusStops.vue'
import TripForm from '@/components/trip/TripForm.vue'
import TripPlan from '@/components/trip/TripPlan.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { useTripStore } from '@/stores/trip'
import { busName } from '@/stores/bus'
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

const picked = computed(() => Number(route.query.n) || 0)
const plans = computed(() => trip.data?.Cards || [])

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
watch(() => route.fullPath, () => {
  railOpen.value = false
  busOpen.value = false
})

async function submit() {
  const p = await trip.read()
  hint.value = p ? '' : t('trip.needEnds')
  if (!p) return
  if (tripKey(p) === tripKey(tripParams(route.query))) view(true)
  else router.push({ path: '/trip', query: p })
}

/** 結果出來時捲到結果；從卡片點過來的捲到那一個方案 */
async function focus() {
  await nextTick()
  const el = plans.value[picked.value - 1] ? results.value?.querySelector('.trip-plan.is-active') : results.value
  el?.scrollIntoView({ block: 'start', behavior: reduced.value ? 'auto' : 'smooth' })
}
async function view(again = false) {
  if (await trip.show(route.query, again)) focus()
}

const viewKey = (q) => `${tripKey(tripParams(q))}|${q.n || ''}`
let back = null
watch(() => viewKey(route.query), () => route.name === 'trip' && !back && view())
onMounted(async () => {
  back = trip.last
  // 從導航回來時網址沒有條件：換成最後那次查詢的
  if (back && !isTripQuery(route.query)) await router.replace({ path: '/trip', query: back.query })
  if (back && viewKey(back.query) === viewKey(route.query)) {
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
  trip.last = isTripQuery(route.query) ? { query: { ...route.query }, top: window.scrollY } : null
})
</script>

<template>
  <div class="trip">
    <h1 class="trip__title">{{ t('nav.trip') }}</h1>
    <TripForm @submit="submit" />
    <p v-if="hint" class="v3-form__error" role="alert">{{ hint }}</p>

    <train-spinner v-if="trip.loading" block :text="t('search.loading')" />
    <p v-else-if="trip.error" class="v3-form__error" role="alert">{{ trip.error }}</p>
    <section v-else-if="trip.data" ref="results" class="trip__results" aria-live="polite">
      <header>
        <h2>{{ names.from }} → {{ names.to }}</h2>
        <p>{{ condition }}<template v-if="plans.length">・{{ t('trip.count', { count: plans.length }) }}</template></p>
      </header>
      <p v-if="none" class="trip__none">{{ none }}</p>
      <p v-if="guess" class="v3-form__error">{{ guess }}</p>
      <p v-if="trip.data.Incomplete.length" class="v3-form__error">{{ t('trip.partial') }}</p>
      <TripPlan v-for="(c, i) in plans" :key="i" :card="c" :at="trip.data.At" :index="i" :names="names" :active="i === picked - 1" @stops="openStops" />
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
.trip__results h2 {
  margin: 0;
  font-size: 18px;
  overflow-wrap: anywhere;
}
.trip__results header p,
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
