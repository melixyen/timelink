<script setup>
/**
 * 第三版桌機：一個方案的直式卡片（卡片頭一行＋直式時間軸）。selected：路由圖表目前框起來的那一張（藍框）
 */
import JourneyHead from '@/components/JourneyHead.vue'
import JourneyTimeline from '@/components/JourneyTimeline.vue'

defineProps({
  journey: { type: Object, required: true },
  index: { type: Number, default: 0 },
  selected: { type: Boolean, default: false },
  dayBase: { type: Number, default: 0 },
  latestFirst: { type: Boolean, default: false },
  notes: { type: Array, default: () => [] },
})
defineEmits(['open-stops', 'share'])
</script>

<template>
  <article class="v3-vc" :class="{ 'is-sel': selected }">
    <JourneyHead :journey="journey" :index="index" variant="desktop" :day-base="dayBase" :latest-first="latestFirst" :notes="notes" @share="$emit('share')" />
    <JourneyTimeline class="v3-vc__tl" :journey="journey" variant="desktop" :day-base="dayBase" @open-stops="$emit('open-stops', $event)" />
  </article>
</template>
