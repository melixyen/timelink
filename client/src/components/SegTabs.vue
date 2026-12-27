<script setup>
/** 一排分頁（v3-seg 的樣子，圖示＋字），左右鍵切換；分頁的內容是 id 為 `${id}-${view}-panel` 的區塊 */
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'

const props = defineProps({
  id: { type: String, required: true },
  /** [{ view, icon, key }]，key 是文字的鍵 */
  tabs: { type: Array, required: true },
  modelValue: { type: String, required: true },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

function onKey(e) {
  const step = { ArrowLeft: -1, ArrowRight: 1 }[e.key]
  if (!step) return
  e.preventDefault()
  const n = props.tabs.length
  const { view } = props.tabs[(props.tabs.findIndex((x) => x.view === props.modelValue) + step + n) % n]
  emit('update:modelValue', view)
  e.currentTarget.querySelector(`[data-view="${view}"]`)?.focus()
}
</script>

<template>
  <div class="v3-seg seg-tabs" role="tablist" @keydown="onKey">
    <button
      v-for="x in tabs"
      :id="`${id}-${x.view}`"
      :key="x.view"
      type="button"
      role="tab"
      :data-view="x.view"
      :class="{ 'is-on': modelValue === x.view }"
      :aria-selected="modelValue === x.view ? 'true' : 'false'"
      :aria-controls="`${id}-${x.view}-panel`"
      :tabindex="modelValue === x.view ? 0 : -1"
      @click="emit('update:modelValue', x.view)"
    >
      <V3Icon :name="x.icon" :size="15" />{{ t(x.key) }}
    </button>
  </div>
</template>

<style scoped>
.seg-tabs {
  grid-auto-flow: column;
  grid-auto-columns: minmax(0, 1fr);
}
.seg-tabs button {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
}
.seg-tabs button :deep(svg) {
  flex: none;
}
</style>
