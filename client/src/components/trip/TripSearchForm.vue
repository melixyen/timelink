<script setup>
/**
 * 首頁的查詢表單：選用交通工具 → 起點、終點 → 日子與時刻（SearchBoard）→ 進階條件（SearchAdvanced）→「尋找」。
 * 日子、時刻、模式、排序、不搭的列車和軌道運輸的表單是同樣的元件；選站的方法與條件跟著選用的交通工具出現
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import SearchAdvanced from '@/components/SearchAdvanced.vue'
import SearchBoard from '@/components/SearchBoard.vue'
import TransportToggle from '@/components/trip/TransportToggle.vue'
import TripEndField from '@/components/trip/TripEndField.vue'
import TripMapPicker from '@/components/trip/TripMapPicker.vue'
import TripOptions from '@/components/trip/TripOptions.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useBackClose } from '@/composables/useBackClose'
import { busName } from '@/stores/bus'
import { hasTransport } from '@/stores/transports'
import { usesOf, useTripSearchStore } from '@/stores/tripSearch'
import { hasMapsKey } from '@/utils/googleMaps'
import { useText } from '@/utils/tripEnd'

defineProps({
  /** panel：桌機左欄；sheet：手機（第一層或滑下來的表單） */
  variant: { type: String, default: 'panel' },
  buttonLabel: { type: String, default: '' },
})
const emit = defineEmits(['submit'])

const { t } = useI18n()
const search = useTripSearchStore()
const form = search.form

const items = computed(() => [{ key: 'rail', label: t('nav.search') }, ...(hasTransport('bus') ? [{ key: 'bus', label: t('nav.bus') }] : [])])
const uses = computed({ get: () => usesOf(form), set: (v) => (form.use = useText(v)) })
const more = computed(() => [
  uses.value.bus && t('trip.radius.short', { r: form.r }),
  form.max !== '' && t('trip.max.short', { n: form.max }),
].filter(Boolean))

function exchange() {
  Object.assign(form, { from: form.to, to: form.from, fromText: form.toText, toText: form.fromText })
}

/** 只打了字的一端，上次查詢實際用的是哪裡；字改了就不寫 */
const asked = ref({ from: '', to: '' })
watch(() => search.data, () => (asked.value = { from: form.fromText, to: form.toText }), { immediate: true })
function usedName(side) {
  const x = search.data?.[side === 'from' ? 'From' : 'To']
  return !form[side] && x && asked.value[side] === form[`${side}Text`] ? busName(x.StationName) : ''
}

/* 地圖選站：起點、終點共用一個；手機按上一頁先關地圖 */
const mapSide = ref('from')
const mapOpen = ref(false)
useBackClose(mapOpen)
function openMap(side) {
  mapSide.value = side
  mapOpen.value = true
}
function pickMap({ code, text }) {
  form[mapSide.value] = code
  form[`${mapSide.value}Text`] = text
}
</script>

<template>
  <form class="v3-form tsf" :class="`is-${variant}`" @submit.prevent="emit('submit')">
    <TransportToggle v-if="items.length > 1" v-model="uses" :items="items" />
    <div class="tsf__ends">
      <TripEndField v-model:code="form.from" v-model:text="form.fromText" :label="t('trip.from')" :uses="uses" :used="usedName('from')" @map="openMap('from')" />
      <TripEndField v-model:code="form.to" v-model:text="form.toText" :label="t('trip.to')" :uses="uses" :used="usedName('to')" @map="openMap('to')" />
      <button type="button" class="tsf__swap" :aria-label="t('search.exchange')" :title="t('search.exchange')" @click="exchange"><V3Icon name="swap" :size="18" /></button>
    </div>
    <SearchBoard :search="search" short />
    <SearchAdvanced :search="search" :rail="uses.rail" :more="more">
      <TripOptions v-model:r="form.r" v-model:max="form.max" :bus="uses.bus" />
    </SearchAdvanced>
    <button type="submit" class="v3-go" :disabled="!search.canSearch || search.loading">
      <V3Icon name="search" :size="20" />
      {{ search.loading ? t('search.loading') : buttonLabel || t('search.button') }}
    </button>
    <div v-if="search.error" class="v3-form__error" role="alert">{{ search.error }}</div>
    <router-link v-if="variant === 'panel'" to="/about" class="v3-form__help">{{ t('hero.help') }}</router-link>
    <TripMapPicker v-if="hasMapsKey()" v-model="mapOpen" :title="t(`trip.map.title.${mapSide}`)" :uses="uses" :code="form[mapSide]" @pick="pickMap" />
  </form>
</template>

<style scoped>
.tsf__ends {
  position: relative;
  display: grid;
  gap: 12px;
}
/* 對調鈕放在起點站牌的右側（終點那塊也留著同樣的空間） */
.tsf__swap {
  position: absolute;
  top: 27px;
  right: 11px;
  z-index: 2;
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border: 3px solid #fff;
  border-radius: 50%;
  background: var(--v3-navy);
  color: var(--v3-yellow);
  box-shadow: 0 2px 6px rgba(11, 28, 54, 0.3);
  cursor: pointer;
}
.tsf__swap:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
</style>
