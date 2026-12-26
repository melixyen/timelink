<script setup>
/**
 * 選起點、終點的視窗：車站（StationPicker）與街道地圖（page.mapPicker，有的頁面才有），起點終點共用，選好寫進這一頁的表單。
 * 表單用 inject('browseStations') 打開。放在 SearchView、不放在表單裡：平板轉向時表單會換位置重建，視窗不能跟著關掉。
 * 按上一頁先關視窗
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import StationPicker from '@/components/StationPicker.vue'
import { useBackClose } from '@/composables/useBackClose'
import { useSearchPage } from '@/composables/useSearchPage'
import { isRailEnd } from '@/utils/tripEnd'

const { t } = useI18n()
const page = useSearchPage()
const { form } = page.store()
const side = ref('from')
/** 開著哪一個視窗：stations｜map，空字串＝都沒開 */
const popup = ref('')
const popupOf = (kind) => computed({ get: () => popup.value === kind, set: (v) => (popup.value = v ? kind : '') })
const stationsOpen = popupOf('stations')
const mapOpen = popupOf('map')
useBackClose(computed({ get: () => !!popup.value, set: () => (popup.value = '') }))

const code = computed(() => form[side.value])
const pick = (to, text) => page.setEnd(form, side.value, to, text)

defineExpose({
  open(end, kind) {
    side.value = end
    popup.value = kind
  },
})
</script>

<template>
  <StationPicker v-model="stationsOpen" :title="t(`${page.endKey}.${side}`)" :selected="isRailEnd(code) ? code : ''" @pick="pick" />
  <component :is="page.mapPicker" v-if="page.mapPicker" v-model="mapOpen" :side="side" :code="code" @pick="pick" />
</template>
