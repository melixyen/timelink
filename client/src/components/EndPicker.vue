<script setup>
/**
 * 起訖選擇器（StationPicker），起點終點共用：旅程、軌道運輸用這一個（公車客運的起訖在 BusOdForm 自己放一個）。
 * 表單用 inject('browseStations')(side, end) 打開，end 是那一端的讀寫與設定（見 EndPair）；地圖分頁放這一頁的地圖選站（page.mapPicker，嵌在分頁裡）。
 * 放在 SearchView、不放在表單裡：平板轉向時表單會換位置重建，視窗不能跟著關掉。按上一頁先關視窗（StationPicker 裡）
 */
import { computed, ref, shallowRef } from 'vue'
import StationPicker from '@/components/StationPicker.vue'
import { useSearchPage } from '@/composables/useSearchPage'

const page = useSearchPage()
const open = ref(false)
const end = shallowRef(null)
const hasMap = computed(() => !!page.mapPicker)

defineExpose({
  open(side, e) {
    end.value = e
    open.value = true
  },
})
</script>

<template>
  <StationPicker v-if="end" v-model="open" :end="end" :has-map="hasMap">
    <template #map="{ alive, done }">
      <component :is="page.mapPicker" embed :model-value="alive" :side="end.side" :code="end.code" @pick="done" />
    </template>
  </StationPicker>
</template>
