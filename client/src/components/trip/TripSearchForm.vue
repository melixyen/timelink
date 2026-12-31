<script setup>
/**
 * 首頁的查詢表單：選用交通工具 → 起點、終點 → 日子與時刻（SearchBoard）→ 進階條件（SearchAdvanced）→「尋找」。
 * 日子、時刻、模式、排序、不搭的車和軌道運輸的表單是同樣的元件；選站的方法與條件跟著選用的交通工具出現
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import EndPair from '@/components/EndPair.vue'
import SearchAdvanced from '@/components/SearchAdvanced.vue'
import SearchBoard from '@/components/SearchBoard.vue'
import TransportToggle from '@/components/trip/TransportToggle.vue'
import TripOptions from '@/components/trip/TripOptions.vue'
import V3Icon from '@/components/V3Icon.vue'
import { busName } from '@/stores/bus'
import { hasTransport } from '@/stores/transports'
import { usesOf, useTripSearchStore } from '@/stores/tripSearch'
import { useText } from '@/utils/tripEnd'
import { VIAS } from '@/utils/via'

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

/** 只打了字的一端，上次查詢實際用的是哪裡；字改了就不寫 */
function usedEnd(side) {
  const { data } = search
  const x = side === 'from' ? data?.From : side === 'to' ? data?.To : data?.Vias?.[VIAS.indexOf(side)]
  return !form[side] && x && search.asked?.[`${side}Text`] === form[`${side}Text`] ? { code: x.StationUID, name: busName(x.StationName) } : null
}
</script>

<template>
  <form class="v3-form" :class="`is-${variant}`" @submit.prevent="emit('submit')">
    <TransportToggle v-if="items.length > 1" v-model="uses" :items="items" />
    <EndPair :form="form" :uses="uses" :ways="['stations', 'map', 'here']" :used="usedEnd" fuzzy vias :missing="!!search.error && !search.canSearch" />
    <SearchBoard :search="search" short />
    <SearchAdvanced :search="search" :uses="uses" :more="more">
      <TripOptions v-model:r="form.r" v-model:max="form.max" :bus="uses.bus" />
    </SearchAdvanced>
    <button type="submit" class="v3-go" :disabled="search.loading">
      <V3Icon name="search" :size="20" />
      {{ search.loading ? t('search.loading') : buttonLabel || t('search.button') }}
    </button>
    <div v-if="search.error && !search.canSearch" class="v3-form__error" role="alert">{{ search.error }}</div>
    <router-link v-if="variant === 'panel'" to="/about" class="v3-form__help">{{ t('hero.help') }}</router-link>
  </form>
</template>
