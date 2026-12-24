<script setup>
/**
 * AI 助理的圓球與聊天室外框。
 *   圓球：可以拖到畫面任何地方（放開的位置記在這台裝置），點一下打開聊天室；有沒讀過的回覆時顯示紅色數字與內容預覽
 *   聊天室：電腦是可以拖動的視窗（拖標題列），手機占滿整個畫面；縮小就變回圓球
 * 後端確認連得上聊天機器人（store 的 ready）之前什麼都不顯示
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import AssistantChat from '@/components/ai/AssistantChat.vue'
import { useDrag } from '@/components/ai/useDrag'
import { useAssistantStore } from '@/stores/assistant'

const props = defineProps({ info: { type: Object, required: true }, mobile: { type: Boolean, default: false } })
const { t } = useI18n()
const ai = useAssistantStore()

const BALL = 56
const EDGE = 8
const WIN = { w: 384, h: 580 }
const POS_KEY = 'timelink.ai.ball'
const PREVIEW_MS = 8000

/** 畫面大小：手機鍵盤打開時 visualViewport 會變矮，聊天室跟著縮，輸入框才不會被鍵盤蓋住 */
const vw = ref(window.innerWidth)
const vh = ref(window.innerHeight)
const view = ref({ h: window.innerHeight, top: 0 })
function measure() {
  vw.value = document.documentElement.clientWidth
  vh.value = window.innerHeight
  const v = window.visualViewport
  view.value = v ? { h: v.height, top: v.offsetTop } : { h: vh.value, top: 0 }
}
const clamp = (n, lo, hi) => Math.min(Math.max(n, lo), Math.max(lo, hi))

// ---------------------------------------------------------------- 圓球
/** 位置存成可移動範圍的比例（0～1），換視窗大小、轉向之後還在畫面裡 */
function loadPos() {
  try {
    const p = JSON.parse(localStorage.getItem(POS_KEY) || 'null')
    if (p && p.x >= 0 && p.x <= 1 && p.y >= 0 && p.y <= 1) return p
  } catch {
    /* 用預設位置 */
  }
  return null
}
const pos = ref(loadPos())
const dragging = ref(false)
const range = computed(() => ({ w: Math.max(1, vw.value - BALL - EDGE * 2), h: Math.max(1, vh.value - BALL - EDGE * 2) }))
const ball = computed(() => {
  if (pos.value) return { x: EDGE + pos.value.x * range.value.w, y: EDGE + pos.value.y * range.value.h }
  // 預設：右下，在「回到頂端」（手機還有底部導航）的上方
  return { x: vw.value - BALL - 12, y: vh.value - BALL - (props.mobile ? 128 : 84) }
})
function moveBall({ x, y }) {
  dragging.value = true
  pos.value = { x: clamp((x - EDGE) / range.value.w, 0, 1), y: clamp((y - EDGE) / range.value.h, 0, 1) }
}
function savePos() {
  try {
    localStorage.setItem(POS_KEY, JSON.stringify(pos.value))
  } catch {
    /* localStorage 不可用時只在這次有效 */
  }
}
let justDragged = false
const ballDown = useDrag({
  start: () => ({ ...ball.value }),
  move: moveBall,
  end: (moved) => {
    if (dragging.value) savePos()
    dragging.value = false
    justDragged = moved
    // 拖完放開時瀏覽器還會送一個 click，略過那一次
    setTimeout(() => (justDragged = false), 0)
  },
})
function onBallClick() {
  if (!justDragged) show()
}
/** 鍵盤：方向鍵移動圓球 */
function onBallKey(e) {
  const d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key]
  if (!d) return
  e.preventDefault()
  moveBall({ x: ball.value.x + d[0] * 24, y: ball.value.y + d[1] * 24 })
  dragging.value = false
  savePos()
}
const onLeft = computed(() => ball.value.x + BALL / 2 < vw.value / 2)

/** 沒打開聊天室時收到回覆：圓球旁邊顯示幾秒內容預覽 */
const preview = ref('')
let previewTimer = 0
watch(
  () => ai.unread,
  (n) => {
    clearTimeout(previewTimer)
    preview.value = n > 0 ? ai.lastReply?.text || '' : ''
    if (preview.value) previewTimer = setTimeout(() => (preview.value = ''), PREVIEW_MS)
  },
)

// ---------------------------------------------------------------- 聊天室
const ballEl = ref(null)
const chat = ref(null)
const win = ref(null) // 電腦：視窗左上角；null＝還沒打開過，貼著圓球
const winSize = computed(() => ({ w: Math.min(WIN.w, vw.value - EDGE * 2), h: Math.min(WIN.h, vh.value - EDGE * 2) }))
const inBounds = ({ x, y }) => ({
  x: clamp(x, EDGE, vw.value - winSize.value.w - EDGE),
  y: clamp(y, EDGE, vh.value - winSize.value.h - EDGE),
})
const winStyle = computed(() => {
  if (props.mobile) return { left: 0, top: `${view.value.top}px`, width: '100%', height: `${view.value.h}px` }
  const p = inBounds(win.value || { x: onLeft.value ? ball.value.x : ball.value.x + BALL - winSize.value.w, y: ball.value.y + BALL - winSize.value.h })
  return { left: `${p.x}px`, top: `${p.y}px`, width: `${winSize.value.w}px`, height: `${winSize.value.h}px` }
})
const headDown = useDrag({
  canStart: (e) => !props.mobile && !e.target.closest('button'),
  start: () => ({ x: parseFloat(winStyle.value.left), y: parseFloat(winStyle.value.top) }),
  move: (p) => (win.value = inBounds(p)),
})

function show() {
  win.value = null
  ai.show()
  pushEntry()
  nextTick(() => chat.value?.focus(!props.mobile))
}
function hide() {
  ai.hide()
  if (pushed) window.history.back()
  nextTick(() => ballEl.value?.focus({ preventScroll: true }))
}
// 手機：聊天室蓋住畫面時不讓後面的頁面跟著捲；電腦可以一邊聊一邊操作網頁
watch(
  () => ai.open && props.mobile,
  (lock) => document.documentElement.classList.toggle('ai-lock', lock),
)
// 手機：回覆動了網頁（換頁、查詢）就縮回圓球讓用戶看結果；回話會變成未讀，圓球旁邊有預覽
watch(
  () => ai.acted,
  ({ stay }) => {
    if (!props.mobile) return
    pushed = false // 已經換到新的頁面，返回鍵照平常回到上一頁
    if (!stay) ai.hide()
    else if (ai.open) pushEntry() // 聊天室還開著：返回鍵先關掉它
  },
)

// 手機的返回鍵／上一頁：聊天室占滿畫面，用戶會預期返回＝關掉它。打開時多寫一筆同網址的瀏覽紀錄，返回時用掉那一筆；
// 用按鈕縮小時也退回去。這一筆的網址和狀態都和目前頁面相同，不交給 vue-router 處理（capture：比它的監聽早執行）
let pushed = false
function pushEntry() {
  if (!props.mobile || pushed) return
  window.history.pushState({ ...window.history.state }, '')
  pushed = true
}
function onPop(e) {
  if (!pushed) return
  pushed = false
  e.stopImmediatePropagation()
  ai.hide()
}

/** 表單填好、等用戶自己按「尋找」：捲到按鈕並閃一下 */
let glowTimer = 0
watch(
  () => ai.highlight,
  async (h) => {
    if (h?.target !== 'railForm') return
    await new Promise((r) => setTimeout(r, 350)) // 等換頁與手機聊天室收起
    const btn = document.querySelector('.v3-form .v3-go')
    if (!btn) return
    btn.scrollIntoView({ block: 'center', behavior: 'smooth' })
    btn.classList.add('ai-glow')
    clearTimeout(glowTimer)
    glowTimer = setTimeout(() => btn.classList.remove('ai-glow'), 5000)
  },
)

onMounted(() => {
  measure()
  window.addEventListener('resize', measure)
  window.addEventListener('popstate', onPop, { capture: true })
  window.visualViewport?.addEventListener('resize', measure)
  window.visualViewport?.addEventListener('scroll', measure)
  ai.start(props.info)
})
onBeforeUnmount(() => {
  window.removeEventListener('resize', measure)
  window.removeEventListener('popstate', onPop, { capture: true })
  window.visualViewport?.removeEventListener('resize', measure)
  window.visualViewport?.removeEventListener('scroll', measure)
  document.documentElement.classList.remove('ai-lock')
  clearTimeout(previewTimer)
  clearTimeout(glowTimer)
})
</script>

<template>
  <template v-if="ai.ready">
    <transition name="ai-pop">
      <div v-if="!ai.open" class="ai-ball" :class="{ 'is-drag': dragging, 'is-left': onLeft }" :style="{ transform: `translate(${ball.x}px, ${ball.y}px)` }">
        <button
          ref="ballEl"
          type="button"
          class="ai-ball__btn"
          :aria-label="ai.unread ? t('ai.openUnread', { count: ai.unread }) : t('ai.open')"
          :title="t('ai.open')"
          @pointerdown="ballDown"
          @click="onBallClick"
          @keydown="onBallKey"
        >
          <V3Icon name="chat" :size="28" />
          <span v-if="ai.sending" class="ai-ball__busy" aria-hidden="true" />
          <span v-if="ai.unread" class="ai-ball__badge" aria-hidden="true">{{ ai.unread > 9 ? '9+' : ai.unread }}</span>
        </button>
        <transition name="ai-fade">
          <button v-if="preview && !dragging" type="button" class="ai-ball__tip" @click="show">{{ preview }}</button>
        </transition>
      </div>
    </transition>
    <transition name="ai-win">
      <section v-if="ai.open" class="ai-win" :class="{ 'is-full': mobile }" :style="winStyle" role="dialog" :aria-label="t('ai.title')" @keydown.esc.stop="hide">
        <header class="ai-win__hd" @pointerdown="headDown">
          <span class="ai-win__logo"><V3Icon name="chat" :size="20" /></span>
          <b>{{ t('ai.title') }}</b>
          <button v-if="ai.messages.length" type="button" :aria-label="t('ai.clear')" :title="t('ai.clear')" :disabled="ai.sending" @click="ai.clear()">
            <V3Icon name="trash" :size="19" />
          </button>
          <button type="button" class="ai-win__min" :aria-label="t('ai.minimize')" :title="t('ai.minimize')" @click="hide">
            <V3Icon name="chev" :size="22" />
          </button>
        </header>
        <AssistantChat ref="chat" />
      </section>
    </transition>
    <span class="ai-sr" aria-live="polite">{{ !ai.open && preview ? preview : '' }}</span>
  </template>
</template>

<style scoped>
.ai-ball {
  position: fixed;
  left: 0;
  top: 0;
  z-index: 160; /* 在底部導航、手機的卡片層之上，在滑出面板（200）與視窗之下 */
  width: 56px;
  height: 56px;
}
.ai-ball__btn {
  position: relative;
  width: 100%;
  height: 100%;
  border: 3px solid #fff;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background: var(--v3-blue);
  color: #fff;
  cursor: grab;
  touch-action: none; /* 拖動圓球時頁面不跟著捲 */
  user-select: none;
  -webkit-user-select: none;
  -webkit-tap-highlight-color: transparent;
  box-shadow: 0 6px 18px rgba(15, 40, 80, 0.35);
}
.is-drag .ai-ball__btn {
  cursor: grabbing;
  box-shadow: 0 12px 26px rgba(15, 40, 80, 0.45);
}
.ai-ball__btn:focus-visible {
  outline: 3px solid var(--v3-yellow);
  outline-offset: 2px;
}
.ai-ball__badge {
  position: absolute;
  top: -7px;
  right: -7px;
  min-width: 24px;
  height: 24px;
  padding: 0 6px;
  box-sizing: border-box;
  border: 2px solid #fff;
  border-radius: 12px;
  background: #d92626;
  color: #fff;
  font: 700 13px/20px system-ui, sans-serif;
  text-align: center;
}
.is-left .ai-ball__badge {
  right: auto;
  left: -7px;
}
.ai-ball__busy {
  position: absolute;
  inset: -6px;
  border: 3px solid transparent;
  border-top-color: var(--v3-yellow);
  border-radius: 50%;
  animation: ai-spin 0.9s linear infinite;
}
.ai-ball__tip {
  position: absolute;
  right: 66px;
  bottom: 4px;
  width: max-content;
  max-width: min(260px, calc(100vw - 100px));
  max-height: 88px;
  overflow: hidden;
  padding: 10px 14px;
  border: 1px solid var(--v3-line);
  border-radius: 16px 16px 4px 16px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  font-size: 14px;
  line-height: 1.5;
  text-align: left;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 3;
  box-shadow: 0 6px 18px rgba(15, 40, 80, 0.22);
  cursor: pointer;
}
.is-left .ai-ball__tip {
  right: auto;
  left: 66px;
  border-radius: 16px 16px 16px 4px;
}
.ai-win {
  position: fixed;
  z-index: 170;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border-radius: 16px;
  background: #fff;
  box-shadow: 0 14px 44px rgba(15, 40, 80, 0.34);
}
.ai-win.is-full {
  z-index: 190;
  border-radius: 0;
  box-shadow: none;
}
.ai-win__hd {
  flex: none;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 8px 8px 14px;
  background: var(--v3-blue);
  border-bottom: 4px solid var(--v3-yellow);
  color: #fff;
  cursor: move;
  touch-action: none;
  user-select: none;
  -webkit-user-select: none;
}
.is-full .ai-win__hd {
  padding-top: calc(8px + env(safe-area-inset-top, 0px));
  cursor: default;
}
.ai-win__hd b {
  flex: 1;
  min-width: 0;
  font-size: 17px;
}
.ai-win__logo {
  display: grid;
}
.ai-win__hd button {
  width: 44px;
  height: 44px;
  border: 0;
  border-radius: 10px;
  display: grid;
  place-items: center;
  background: transparent;
  color: #fff;
  cursor: pointer;
}
.ai-win__hd button:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.18);
}
.ai-win__hd button:disabled {
  opacity: 0.45;
}
.ai-win__hd button:focus-visible {
  outline: 2.5px solid var(--v3-yellow);
  outline-offset: -2px;
}
.ai-sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}
.ai-pop-enter-active,
.ai-pop-leave-active,
.ai-fade-enter-active,
.ai-fade-leave-active,
.ai-win-enter-active,
.ai-win-leave-active {
  transition: opacity 0.16s ease;
}
.ai-pop-enter-from,
.ai-pop-leave-to,
.ai-fade-enter-from,
.ai-fade-leave-to,
.ai-win-enter-from,
.ai-win-leave-to {
  opacity: 0;
}
@keyframes ai-spin {
  to {
    transform: rotate(360deg);
  }
}
@media (prefers-reduced-motion: reduce) {
  .ai-ball__busy {
    animation-duration: 3s;
  }
}
@media print {
  .ai-ball,
  .ai-win {
    display: none;
  }
}
</style>

<style>
/* 手機聊天室占滿畫面時，後面的頁面不捲動 */
.ai-lock,
.ai-lock body {
  overflow: hidden;
}
/* 表單填好後提醒用戶按「尋找」 */
.ai-glow {
  animation: ai-glow 1s ease-in-out 5;
}
@keyframes ai-glow {
  50% {
    box-shadow: 0 0 0 7px var(--v3-yellow);
  }
}
@media (prefers-reduced-motion: reduce) {
  .ai-glow {
    animation: none;
    box-shadow: 0 0 0 5px var(--v3-yellow);
  }
}
</style>
