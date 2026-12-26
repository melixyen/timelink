<script setup>
/** 路網圖選站的整頁視窗（軌道運輸的車站選單用）：圖與操作都在 RailwayMap；右上角的 X 是關閉，不選任何車站 */
import { useI18n } from 'vue-i18n'
import RailwayMap from '@/components/RailwayMap.vue'

const open = defineModel({ type: Boolean, default: false })
defineProps({ selected: { type: String, default: '' } })
const emit = defineEmits(['confirm'])

const { t } = useI18n()

function confirm(uid) {
  emit('confirm', uid)
  open.value = false
}
</script>

<template>
  <train-modal v-model="open" fullscreen :title="t('station.map')" :close-label="t('common.close')" body-class="railway-map__body">
    <RailwayMap :selected="selected" @confirm="confirm" />
  </train-modal>
</template>

<style>
.railway-map__body {
  padding: 0 !important;
  overflow: hidden !important;
}
</style>
