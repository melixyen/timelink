<script setup>
/**
 * 公車地圖用的整頁面板（樣式同 V3Sheet from="right"），多一個「暫停」狀態：
 *   alive：地圖存在（false 時整個銷毀）
 *   visible：顯示中；alive 但不 visible 時只是藏起來（進站牌頁時），回上一頁直接顯示同一張地圖，不重建、不重打 API
 * 顯示時才鎖住頁面捲動、回應 Esc、把焦點移進面板；藏起來或銷毀時放開
 */
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { trainLockScroll, trainModalStack, trainUnlockScroll } from '@/train_ui_frame/utils'

const props = defineProps({
  alive: { type: Boolean, default: false },
  visible: { type: Boolean, default: false },
  title: { type: String, default: '' },
})
const emit = defineEmits(['close'])
const { t } = useI18n()

const panel = ref(null)
const token = {}
let lastFocus = null
let held = false

function onKey(e) {
  if (e.key !== 'Escape' || trainModalStack[trainModalStack.length - 1] !== token) return
  e.stopPropagation()
  emit('close')
}
function hold() {
  if (held) return
  held = true
  lastFocus = document.activeElement
  trainModalStack.push(token)
  trainLockScroll()
  document.addEventListener('keydown', onKey)
  nextTick(() => panel.value?.focus({ preventScroll: true }))
}
function release(restoreFocus) {
  if (!held) return
  held = false
  const i = trainModalStack.indexOf(token)
  if (i >= 0) trainModalStack.splice(i, 1)
  trainUnlockScroll()
  document.removeEventListener('keydown', onKey)
  if (restoreFocus) lastFocus?.focus?.({ preventScroll: true })
}

watch(
  () => props.alive && props.visible,
  (v) => {
    if (v) hold()
    else release(props.alive === false)
  },
  { immediate: true },
)
onBeforeUnmount(() => release(false))
</script>

<template>
  <Teleport to="body">
    <transition name="v3-sheet-right">
      <div
        v-if="alive"
        v-show="visible"
        ref="panel"
        class="v3-sheet is-right"
        role="dialog"
        aria-modal="true"
        :aria-label="title"
        tabindex="-1"
      >
        <div v-if="title" class="v3-sheet__head">
          <b>{{ title }}</b>
          <button type="button" class="v3-x" :aria-label="t('common.close')" @click="emit('close')">
            <V3Icon name="close" :size="16" />
          </button>
        </div>
        <div class="v3-sheet__body">
          <slot />
        </div>
      </div>
    </transition>
  </Teleport>
</template>

<style scoped>
/* 面板貼齊螢幕邊，標題自己留白 */
.v3-sheet__head {
  margin: 0;
  padding: 8px 10px 8px 16px;
}
</style>
