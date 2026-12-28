<script setup>
/**
 * 起訖選擇器（StationPicker）：旅程、軌道運輸用這裡的（公車客運的起訖在 BusOdForm 自己放）。
 * 起點、終點各一個，各自留著上次的分頁、捲動位置與找過的資料（第一次打開才建立）。
 * 表單用 inject('browseStations')(side, end) 打開，end 是那一端的讀寫與設定（見 EndPair）；地圖分頁放這一頁的地圖選站（page.mapPicker，嵌在分頁裡）。
 * 放在 SearchView、不放在表單裡：平板轉向時表單會換位置重建，視窗不能跟著關掉。按上一頁先關視窗（StationPicker 裡）
 */
import { computed, ref, shallowRef } from 'vue'
import StationPicker from '@/components/StationPicker.vue'
import { useSearchPage } from '@/composables/useSearchPage'

const page = useSearchPage()
const SIDES = ['from', 'to']
/** 現在打開的是哪一端 */
const opened = ref('')
/** 各端的讀寫與設定（打開過才有） */
const ends = shallowRef({})
const hasMap = computed(() => !!page.mapPicker)
const isOpen = (side) => opened.value === side
function setOpen(side, v) {
  if (v) opened.value = side
  else if (opened.value === side) opened.value = ''
}

defineExpose({
  open(side, e) {
    ends.value = { ...ends.value, [side]: e }
    opened.value = side
  },
})
</script>

<template>
  <template v-for="side in SIDES" :key="side">
    <StationPicker v-if="ends[side]" :model-value="isOpen(side)" :end="ends[side]" :has-map="hasMap" @update:model-value="setOpen(side, $event)">
      <template #map="{ alive, shown, done }">
        <component :is="page.mapPicker" embed :model-value="alive" :visible="shown" :side="side" :code="ends[side].code" @pick="done" />
      </template>
    </StationPicker>
  </template>
</template>
