<script setup>
/**
 * 第三版的排序切換（只在本次結果前端重排，不重新查詢；邏輯同 QuickSort）：
 * 預設／最早到（以抵達為準時是最晚走）／時間短／懶得轉／最便宜。
 * variant="band"：手機藍色帶子上的白框小膠囊；"desk"：桌機結果上方的白底膠囊，選中藍底；"select"：收合帶子裡的下拉選單
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
  modelValue: { type: String, default: '' },
  by: { type: String, default: 'dep' },
  variant: { type: String, default: 'band' },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const modes = computed(() => [
  { value: '', short: t('diagram.sort.default'), full: t('diagram.sort.default') },
  {
    value: 'Fastest',
    short: t(props.by === 'arr' ? 'diagram.sort.latest' : 'diagram.sort.Fastest'),
    full: t(props.by === 'arr' ? 'search.quickSort.latest' : 'journey.tag.Fastest'),
  },
  { value: 'ShortestTime', short: t('diagram.sort.ShortestTime'), full: t('journey.tag.ShortestTime') },
  { value: 'FewestTransfers', short: t('diagram.sort.FewestTransfers'), full: t('journey.tag.FewestTransfers') },
  { value: 'Cheapest', short: t('diagram.sort.Cheapest'), full: t('search.quickSort.cheapest') },
])
</script>

<template>
  <label v-if="variant === 'select'" class="v3-sortsel">
    <span class="v3-sr">{{ t('search.quickSort.title') }}</span>
    <select :value="modelValue" :disabled="disabled" @change="emit('update:modelValue', $event.target.value)">
      <option v-for="m in modes" :key="m.value" :value="m.value">{{ m.short }}</option>
    </select>
    <span aria-hidden="true" class="v3-sortsel__caret">▾</span>
  </label>
  <div v-else class="v3-sort" :class="`is-${variant}`" role="radiogroup" :aria-label="t('search.quickSort.title')">
    <button
      v-for="m in modes"
      :key="m.value"
      type="button"
      role="radio"
      :class="{ 'is-on': modelValue === m.value }"
      :aria-checked="modelValue === m.value ? 'true' : 'false'"
      :title="m.full"
      :disabled="disabled"
      @click="emit('update:modelValue', m.value)"
    >
      {{ m.short }}
    </button>
  </div>
</template>
