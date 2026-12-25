<script setup>
/**
 * 完整動線的表單：平常只有起點、終點兩個輸入框，其他條件收在一行摘要裡，點開才調整
 * （日子、時刻、出發／抵達／首末班車同軌道表單；交通工具、優先順序、轉乘次數同 app_trip/plan 的參數）
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FlipTime from '@/components/FlipTime.vue'
import V3Icon from '@/components/V3Icon.vue'
import TripEnd from '@/components/trip/TripEnd.vue'
import { hasTransport } from '@/stores/transports'
import { nowSlot, useTripStore, ymd } from '@/stores/trip'

const emit = defineEmits(['submit'])
const { t } = useI18n()
const trip = useTripStore()
const form = trip.form
const open = ref(false)

const MAX_TRANSFERS = [0, 1, 2, 3]
const WHEN = { dep: 'ai.by.dep', arr: 'ai.by.arr', first: 'ai.when.first', last: 'ai.when.last' }
const ONLY = { '': 'trip.any', rail: 'trip.only.rail', bus: 'ai.plan.bus', hsr: 'diagram.thsr' }
const PREFER = { '': 'trip.prefer.fastest', cheapest: 'journey.tag.Cheapest', transfers: 'journey.tag.FewestTransfers', shortest: 'journey.tag.ShortestTime' }
const onlyList = computed(() => Object.keys(ONLY).filter((k) => k !== 'bus' || hasTransport('bus')))
const timed = computed(() => form.when === 'dep' || form.when === 'arr')

const dayOf = (s) => new Date(`${s}T00:00:00`)
function dayInfo(d, i) {
  const week = d.getDay()
  return { value: ymd(d), label: i === 0 ? t('v3.form.today') : i === 1 ? t('v3.form.tomorrow') : t(`v3.wd.${week}`), date: `${d.getMonth() + 1}/${d.getDate()}`, full: `${t(`week.${week}`)} ${d.getMonth() + 1}/${d.getDate()}` }
}
/** 從今天起的七天；網址帶的日子不在裡面時多列一個 */
const days = computed(() => {
  const now = new Date()
  const list = Array.from({ length: 7 }, (_, i) => dayInfo(new Date(now.getFullYear(), now.getMonth(), now.getDate() + i), i))
  return list.some((d) => d.value === form.date) ? list : [...list, dayInfo(dayOf(form.date), -1)]
})
const day = computed(() => days.value.find((d) => d.value === form.date))
const summary = computed(() => [
  `${day.value.label} ${day.value.date} ${timed.value ? `${form.time} ` : ''}${t(WHEN[form.when])}`,
  form.only && t(ONLY[form.only]), form.prefer && t(PREFER[form.prefer]), form.noExpress && t('search.extra.noExpress'), form.noHsr && form.only !== 'hsr' && t('search.extra.noHighSpeed'),
  form.max !== '' && t('trip.max.short', { n: form.max }),
].filter(Boolean).join('・'))

const setNow = () => Object.assign(form, nowSlot(), timed.value ? {} : { when: 'dep' })
function swap() {
  ;[form.from, form.to] = [form.to, form.from]
}
</script>

<template>
  <form class="v3-form trip-form" @submit.prevent="emit('submit')">
    <div class="trip-form__ends">
      <TripEnd v-model="form.from" :label="t('trip.from')" />
      <TripEnd v-model="form.to" :label="t('trip.to')" />
      <button type="button" class="v3-swap" :aria-label="t('search.exchange')" :title="t('search.exchange')" @click="swap"><V3Icon name="swap" :size="18" /></button>
    </div>

    <div class="v3-adv" :class="{ 'is-open': open }">
      <button type="button" class="v3-adv__head" :aria-expanded="open ? 'true' : 'false'" @click="open = !open">
        <V3Icon name="sliders" :size="18" />
        <b>{{ t('trip.options') }}</b>
        <span class="v3-adv__sum">{{ summary }}</span>
        <V3Icon :name="open ? 'chevu' : 'chev'" :size="16" class="v3-adv__chev" />
      </button>
      <div v-show="open" class="v3-adv__body">
        <div class="v3-board">
          <div class="v3-chips7" role="radiogroup" :aria-label="t('v3.form.day')">
            <button v-for="d in days" :key="d.value" type="button" role="radio" class="v3-daychip" :class="{ 'is-on': d.value === form.date }" :aria-checked="d.value === form.date ? 'true' : 'false'" :aria-label="d.full" @click="form.date = d.value">
              <b>{{ d.label }}</b><small class="bc">{{ d.date }}</small>
            </button>
          </div>
          <div class="v3-dseg trip-form__when" role="radiogroup" :aria-label="t('search.by')">
            <button v-for="(key, k) in WHEN" :key="k" type="button" role="radio" :class="{ 'is-on': form.when === k }" :aria-checked="form.when === k ? 'true' : 'false'" @click="form.when = k">{{ t(key) }}</button>
          </div>
          <div class="v3-board__row">
            <FlipTime v-if="timed" v-model="form.time" :label="t('search.time')" />
            <button type="button" class="v3-now" @click="setNow">{{ t('search.setNow') }}</button>
          </div>
        </div>
        <div class="v3-adv__k">{{ t('trip.only') }}</div>
        <div class="v3-seg trip-form__seg" role="radiogroup" :aria-label="t('trip.only')">
          <button v-for="k in onlyList" :key="k" type="button" role="radio" :class="{ 'is-on': form.only === k }" :aria-checked="form.only === k ? 'true' : 'false'" @click="form.only = k">{{ t(ONLY[k]) }}</button>
        </div>
        <div class="trip-form__pair">
          <label class="v3-adv__k">{{ t('trip.prefer') }}
            <select v-model="form.prefer" class="v3-select">
              <option v-for="(key, k) in PREFER" :key="k" :value="k">{{ t(key) }}</option>
            </select>
          </label>
          <label class="v3-adv__k">{{ t('trip.max') }}
            <select v-model="form.max" class="v3-select">
              <option value="">{{ t('trip.any') }}</option>
              <option v-for="n in MAX_TRANSFERS" :key="n" :value="String(n)">{{ t('trip.max.n', { n }) }}</option>
            </select>
          </label>
        </div>
        <label v-if="form.only !== 'bus'" class="v3-sw"><input v-model="form.noExpress" type="checkbox" /><span class="v3-sw__track" aria-hidden="true"></span>{{ t('search.extra.noExpress') }}</label>
        <label v-if="form.only !== 'bus' && form.only !== 'hsr'" class="v3-sw"><input v-model="form.noHsr" type="checkbox" /><span class="v3-sw__track" aria-hidden="true"></span>{{ t('search.extra.noHighSpeed') }}</label>
      </div>
    </div>

    <button type="submit" class="v3-go" :disabled="trip.loading"><V3Icon name="search" :size="20" />{{ trip.loading ? t('search.loading') : t('search.button') }}</button>
  </form>
</template>

<style scoped>
.trip-form__ends {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.trip-form__when {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}
.trip-form__seg {
  display: flex;
}
.trip-form__seg button {
  flex: 1 1 auto;
}
.trip-form__pair {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
.trip-form__pair label {
  display: flex;
  flex-direction: column;
  gap: 5px;
  min-width: 0;
}
.trip-form__pair select {
  width: 100%;
  min-width: 0;
  font-weight: 400;
}
</style>
