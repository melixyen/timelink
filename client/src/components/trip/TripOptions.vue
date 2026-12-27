<script setup>
/** 旅程多出來的條件：站牌範圍（有用公車才有）、最多轉乘。查詢表單的進階條件與手機的「篩選」共用 */
import { useI18n } from 'vue-i18n'
import { OD_RADIUS_DEFAULT } from '../../utils/busOd'

defineProps({ bus: { type: Boolean, default: true } })
const r = defineModel('r', { type: Number, required: true })
const max = defineModel('max', { type: String, required: true })
const { t } = useI18n()
const RADII = [200, 300, 400, 500]
const MAX = ['', '0', '1', '2', '3']
</script>

<template>
  <div class="trip-opt">
    <template v-if="bus">
      <div class="trip-opt__k">{{ t('trip.radius') }}</div>
      <div class="v3-seg" role="radiogroup" :aria-label="t('trip.radius')">
        <button v-for="x in RADII" :key="x" type="button" role="radio" :class="{ 'is-on': r === x }" :aria-checked="r === x ? 'true' : 'false'" @click="r = x">{{ x }} m</button>
      </div>
      <p class="trip-opt__hint">{{ t('trip.radius.hint', { r: OD_RADIUS_DEFAULT }) }}</p>
    </template>
    <div class="trip-opt__k">{{ t('trip.max') }}</div>
    <div class="v3-seg" role="radiogroup" :aria-label="t('trip.max')">
      <button v-for="n in MAX" :key="n" type="button" role="radio" :class="{ 'is-on': max === n }" :aria-checked="max === n ? 'true' : 'false'" @click="max = n">{{ n === '' ? t('trip.any') : n }}</button>
    </div>
  </div>
</template>

<style scoped>
.trip-opt {
  display: grid;
  gap: 8px;
}
.trip-opt__k {
  color: var(--v3-text-2);
  font-size: 12px;
  font-weight: 700;
}
.trip-opt__hint {
  margin: 0;
  color: var(--v3-text-3);
  font-size: 11.5px;
}
/* 選項一排排完，不折成兩行 */
.trip-opt .v3-seg {
  display: flex;
}
.trip-opt .v3-seg button {
  flex: 1 1 0;
  min-width: 0;
}
</style>
