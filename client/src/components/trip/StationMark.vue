<script setup>
/** 車站、站牌的記號（utils/stationMark.js）：捷運、輕軌用路線色，其他用固定的顏色 */
import { markColor, markShape } from '@/utils/stationMark'

defineProps({
  kind: { type: String, required: true },
  color: { type: String, default: '' },
  size: { type: Number, default: 18 },
})
</script>

<template>
  <svg class="station-mark" :width="size" :height="size" viewBox="-13 -13 26 26" aria-hidden="true">
    <path :d="markShape(kind)" :fill="color || markColor(kind)" stroke="#fff" stroke-width="1.5" stroke-linejoin="round" />
  </svg>
</template>

<style scoped>
.station-mark {
  flex: none;
  filter: drop-shadow(0 0 1px rgba(11, 28, 54, 0.5));
}
</style>
