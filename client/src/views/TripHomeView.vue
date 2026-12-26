<script setup>
/**
 * 首頁：完整的旅程查詢（鐵路＋公車）。畫面、動作、三層跳轉和軌道運輸是同一個元件（SearchView），
 * 只換掉查詢條件與結果（stores/tripSearch.js）、表單（components/trip/TripSearchForm.vue）與網址（composables/tripPage.js）。
 * 選站的視窗（車站、地圖）放在這裡、起點終點共用：平板轉向時表單會換位置重建，視窗不能跟著關掉。按上一頁先關視窗
 */
import { computed, provide, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import StationPicker from '@/components/trip/StationPicker.vue'
import TripMapPicker from '@/components/trip/TripMapPicker.vue'
import SearchView from '@/views/SearchView.vue'
import { useBackClose } from '@/composables/useBackClose'
import { SEARCH_PAGE } from '@/composables/useSearchPage'
import { tripPage } from '@/composables/tripPage'
import { usesOf, useTripSearchStore } from '@/stores/tripSearch'
import { hasMapsKey } from '@/utils/googleMaps'
import { isRailEnd } from '@/utils/tripEnd'

provide(SEARCH_PAGE, tripPage)

const { t } = useI18n()
const { form } = useTripSearchStore()
const side = ref('from')
/** 開著哪一個視窗：stations｜map，空字串＝都沒開 */
const popup = ref('')
const popupOf = (kind) => computed({ get: () => popup.value === kind, set: (v) => (popup.value = v ? kind : '') })
const stationsOpen = popupOf('stations')
const mapOpen = popupOf('map')
useBackClose(computed({ get: () => !!popup.value, set: () => (popup.value = '') }))
provide('browseStations', (end, kind) => {
  side.value = end
  popup.value = kind
})

const code = computed(() => form[side.value])
function pick(to, text = '') {
  form[side.value] = to
  form[`${side.value}Text`] = text
}
</script>

<template>
  <SearchView />
  <StationPicker v-model="stationsOpen" :title="t(`trip.${side}`)" :selected="isRailEnd(code) ? code : ''" @pick="pick" />
  <TripMapPicker v-if="hasMapsKey()" v-model="mapOpen" :title="t(`trip.map.title.${side}`)" :uses="usesOf(form)" :code="code" @pick="pick($event.code, $event.text)" />
</template>
