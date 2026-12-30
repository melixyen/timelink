<script setup>
/**
 * 第三版的換時間列（深藍底黃字）：‹60分前 ‹30分前 ‹10分前 ｜ 10分後› 30分後› 60分後›，點了直接重新查詢。
 * 列首班、末班時只有一邊有車：only 指定能按的那一邊。
 * 放不下時改用正負號短寫（各語系的 search.shift.shortBefore／shortAfter）
 */
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'

defineProps({
  disabled: { type: Boolean, default: false },
  /** 只有這一邊能按：before｜after；空的是兩邊都可以 */
  only: { type: String, default: '' },
})
const emit = defineEmits(['shift'])
const { t, locale } = useI18n()

const before = [-60, -30, -10]
const after = [10, 30, 60]
const short = ref(false)
const el = ref(null)

function label(d) {
  const min = Math.abs(d)
  if (short.value) return d < 0 ? t('search.shift.shortBefore', { min }) : t('search.shift.shortAfter', { min })
  return d < 0 ? t('search.shift.before', { min }) : t('search.shift.after', { min })
}
function full(d) {
  return d < 0 ? t('search.shift.before', { min: -d }) : t('search.shift.after', { min: d })
}

async function fit() {
  const box = el.value
  if (!box) return
  short.value = false
  await nextTick()
  if (box.scrollWidth > box.clientWidth + 1) short.value = true
}

let ro = null
let lastW = 0
watch(el, (box) => {
  ro?.disconnect()
  if (!box) return
  fit()
  if (typeof ResizeObserver !== 'undefined') {
    ro = new ResizeObserver(([e]) => {
      const w = Math.round(e.contentRect.width)
      if (w === lastW) return
      lastW = w
      fit()
    })
    ro.observe(box)
  }
})
watch(locale, () => nextTick(fit))
onBeforeUnmount(() => ro?.disconnect())
</script>

<template>
  <nav ref="el" class="v3-shift" :aria-label="t('search.shift.title')">
    <button v-for="d in before" :key="d" type="button" :disabled="disabled || only === 'after'" :aria-label="full(d)" @click="emit('shift', d)">
      <V3Icon name="chevl" :size="11" />{{ label(d) }}
    </button>
    <i aria-hidden="true"></i>
    <button v-for="d in after" :key="d" type="button" :disabled="disabled || only === 'before'" :aria-label="full(d)" @click="emit('shift', d)">
      {{ label(d) }}<V3Icon name="chevr" :size="11" />
    </button>
  </nav>
</template>
