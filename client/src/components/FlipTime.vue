<script setup>
/**
 * 第三版的時刻選擇：翻牌樣式的「時 ▾ : 分 ▾」，各是一個原生下拉選單（手機會叫出系統的滾輪，好選）。
 * 分鐘 5 分一格；目前的值不是 5 的倍數時（例如網址帶 08:03）也列進選項
 */
import { computed } from 'vue'

const props = defineProps({
  modelValue: { type: String, default: '08:00' },
  label: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])

const pad = (n) => String(n).padStart(2, '0')
const parts = computed(() => {
  const [h, m] = String(props.modelValue || '00:00').split(':')
  return { h: pad(Number(h) || 0), m: pad(Number(m) || 0) }
})
const hours = Array.from({ length: 24 }, (_, i) => pad(i))
const minutes = computed(() => {
  const list = Array.from({ length: 12 }, (_, i) => pad(i * 5))
  if (!list.includes(parts.value.m)) list.push(parts.value.m)
  return list.sort()
})

function setH(e) {
  emit('update:modelValue', `${e.target.value}:${parts.value.m}`)
}
function setM(e) {
  emit('update:modelValue', `${parts.value.h}:${e.target.value}`)
}
</script>

<template>
  <span class="v3-flip" role="group" :aria-label="label || undefined">
    <label class="v3-flip__cell">
      <select :value="parts.h" :aria-label="label ? `${label}（時）` : undefined" @change="setH">
        <option v-for="h in hours" :key="h" :value="h">{{ h }}</option>
      </select>
      <span class="v3-flip__face bc" aria-hidden="true">{{ parts.h }}</span>
      <span class="v3-flip__caret" aria-hidden="true">▾</span>
    </label>
    <span class="v3-flip__colon bc" aria-hidden="true">:</span>
    <label class="v3-flip__cell">
      <select :value="parts.m" :aria-label="label ? `${label}（分）` : undefined" @change="setM">
        <option v-for="m in minutes" :key="m" :value="m">{{ m }}</option>
      </select>
      <span class="v3-flip__face bc" aria-hidden="true">{{ parts.m }}</span>
      <span class="v3-flip__caret" aria-hidden="true">▾</span>
    </label>
  </span>
</template>
