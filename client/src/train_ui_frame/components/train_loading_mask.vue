<script setup>
/**
 * 兩階段載入遮罩：狀態由 loading.js 的 trainLoading() 控制，這個元件只負責顯示。
 * 整個網站只放一個（App.vue）；多放的不會顯示（同一時間只有一個遮罩）。
 * 第一階段全透明、擋住操作；第二階段半透明灰底＋旋轉圖示，點一下出現確認框（遮罩上的 DOM）；
 * 不能取消的工作（trainLoading 的 cancelable: false）點一下只出現提示，遮罩不能關。
 * 文字由 props 傳入（元件庫不依賴 i18n）：text＝轉圈旁的文字、question＝確認框問題、okLabel＝確定取消等待、cancelLabel＝繼續等、
 * notice＝不能取消時的提示、failText／retryLabel／closeLabel＝下載失敗提示（trainLoadingReportFail 打開，畫面下方，不擋操作）
 */
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import TrainIcon from './train_icon.vue'
import TrainButton from './train_button.vue'
import {
  trainLoadingAskCancel,
  trainLoadingCancel,
  trainLoadingClaimHost,
  trainLoadingDismissFail,
  trainLoadingFail as fail,
  trainLoadingKeepWaiting,
  trainLoadingReleaseHost,
  trainLoadingRetry,
  trainLoadingState as state,
} from '../loading'
import { trainUid } from '../utils'

defineProps({
  text: { type: String, default: '' },
  question: { type: String, default: 'Cancel loading?' },
  okLabel: { type: String, default: 'OK' },
  cancelLabel: { type: String, default: 'Cancel' },
  notice: { type: String, default: 'Network problem. If this keeps happening, please refresh the page.' },
  failText: { type: String, default: 'Could not load. Check your connection and try again.' },
  retryLabel: { type: String, default: 'Retry' },
  closeLabel: { type: String, default: 'Close' },
})

const owner = ref(false)
const okBtn = ref(null)
const box = ref(null)
const qId = trainUid('train-loading-q')

// 遮罩開著時擋住鍵盤操作（確認框裡的按鍵除外）；Esc 在確認框裡＝繼續等
function onKey(e) {
  if (!state.stage) return
  if (state.confirm && box.value?.contains(e.target)) {
    if (e.key === 'Escape') {
      e.preventDefault()
      trainLoadingKeepWaiting()
    }
    return
  }
  e.preventDefault()
  e.stopPropagation()
}

watch(
  () => state.stage > 0,
  (on) => {
    if (on && owner.value && typeof document !== 'undefined') document.activeElement?.blur?.()
  },
)

watch(
  () => state.confirm,
  (on) => on && nextTick(() => okBtn.value?.$el?.focus?.()),
)

const token = Symbol('train-loading-mask')
onMounted(() => {
  if (!trainLoadingClaimHost(token)) return
  owner.value = true
  window.addEventListener('keydown', onKey, true)
})

onBeforeUnmount(() => {
  if (!owner.value) return
  trainLoadingReleaseHost(token)
  window.removeEventListener('keydown', onKey, true)
})
</script>

<template>
  <Teleport v-if="owner" to="body">
    <div
      v-if="state.stage"
      class="train-loading-mask"
      :class="{ 'is-stage-2': state.stage === 2 }"
      aria-busy="true"
      @click.self="trainLoadingAskCancel"
    >
      <span v-if="state.stage === 2 && !state.confirm" class="train-loading-mask__spin" role="status">
        <TrainIcon name="loading" size="36px" />
        <span v-if="text" class="train-loading-mask__text">{{ text }}</span>
        <span v-if="state.notice" class="train-loading-mask__notice" role="alert">{{ notice }}</span>
      </span>
      <div
        v-if="state.confirm"
        ref="box"
        class="train-loading-mask__confirm"
        role="alertdialog"
        aria-modal="true"
        :aria-labelledby="qId"
      >
        <p :id="qId" class="train-loading-mask__question">{{ question }}</p>
        <div class="train-loading-mask__actions">
          <TrainButton @click="trainLoadingKeepWaiting">{{ cancelLabel }}</TrainButton>
          <TrainButton ref="okBtn" type="primary" @click="trainLoadingCancel">{{ okLabel }}</TrainButton>
        </div>
      </div>
    </div>
    <div v-if="fail.show && !state.stage" class="train-loading-fail" role="alert">
      <span class="train-loading-fail__text">{{ failText }}</span>
      <TrainButton v-if="fail.retry" type="primary" size="small" @click="trainLoadingRetry">{{ retryLabel }}</TrainButton>
      <TrainButton size="small" @click="trainLoadingDismissFail">{{ closeLabel }}</TrainButton>
    </div>
  </Teleport>
</template>
