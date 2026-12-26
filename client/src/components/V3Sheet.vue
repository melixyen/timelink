<script setup>
/**
 * 第三版的滑出面板：
 *   from="bottom"：從下方滑出（「其他」選單、篩選），上緣有把手
 *   from="top"：從上方滑下（手機「改條件」的查詢表單），下緣有把手，往上推或點遮罩收起
 *   from="right"：從右邊滑進的整頁（手機第三層列車時刻表）
 * 半透明遮罩：點遮罩收起；Esc 收起（只有最上面的一層回應）；開著時鎖住頁面捲動；
 * 打開時把焦點移進面板（用的人已經把游標放進面板裡的輸入框就不動），收起時還給原本的按鈕
 */
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { trainLockScroll, trainModalStack, trainUnlockScroll } from '@/train_ui_frame/utils'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  from: { type: String, default: 'bottom' },
  title: { type: String, default: '' },
  /** 標題列要不要顯示（top／right 自己畫標題時關掉） */
  head: { type: Boolean, default: true },
  label: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue', 'closed'])
const { t } = useI18n()

const panel = ref(null)
let lastFocus = null
const token = {}

function close() {
  emit('update:modelValue', false)
}
function onKey(e) {
  if (e.key !== 'Escape' || trainModalStack[trainModalStack.length - 1] !== token) return
  e.stopPropagation()
  close()
}

watch(
  () => props.modelValue,
  (v, old) => {
    if (v) {
      lastFocus = document.activeElement
      trainModalStack.push(token)
      trainLockScroll()
      document.addEventListener('keydown', onKey)
      nextTick(() => panel.value?.contains(document.activeElement) || panel.value?.focus({ preventScroll: true }))
    } else if (old) {
      release()
      lastFocus?.focus?.({ preventScroll: true })
    }
  },
  { immediate: true },
)
function release() {
  const i = trainModalStack.indexOf(token)
  if (i < 0) return
  trainModalStack.splice(i, 1)
  trainUnlockScroll()
  document.removeEventListener('keydown', onKey)
}
onBeforeUnmount(release)

/** 把手往外推（下方面板往下、上方面板往上）超過 60px 就收起 */
let startY = null
function onGrabStart(e) {
  startY = e.touches?.[0]?.clientY ?? e.clientY
}
function onGrabEnd(e) {
  if (startY === null) return
  const y = e.changedTouches?.[0]?.clientY ?? e.clientY
  const d = y - startY
  startY = null
  if ((props.from === 'bottom' && d > 60) || (props.from === 'top' && d < -60)) close()
}
</script>

<template>
  <Teleport to="body">
    <transition name="v3-mask">
      <div v-if="modelValue" class="v3-mask" :class="`is-${from}`" @click="close" />
    </transition>
    <transition :name="`v3-sheet-${from}`" @after-leave="emit('closed')">
      <div
        v-if="modelValue"
        ref="panel"
        class="v3-sheet"
        :class="`is-${from}`"
        role="dialog"
        aria-modal="true"
        :aria-label="label || title"
        tabindex="-1"
      >
        <div
          v-if="from === 'bottom'"
          class="v3-sheet__grab"
          aria-hidden="true"
          @touchstart.passive="onGrabStart"
          @touchend="onGrabEnd"
        />
        <div v-if="head && title" class="v3-sheet__head">
          <b>{{ title }}</b>
          <button type="button" class="v3-x" :aria-label="t('common.close')" @click="close">
            <V3Icon name="close" :size="16" />
          </button>
        </div>
        <div class="v3-sheet__body">
          <slot :close="close" />
        </div>
        <div
          v-if="from === 'top'"
          class="v3-sheet__grab is-bottom"
          role="button"
          tabindex="0"
          :aria-label="t('common.close')"
          @click="close"
          @keydown.enter.prevent="close"
          @touchstart.passive="onGrabStart"
          @touchend="onGrabEnd"
        />
      </div>
    </transition>
  </Teleport>
</template>
