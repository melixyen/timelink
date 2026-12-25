<script setup>
/**
 * AI 助理的圓球與聊天室外框。
 *   圓球：可以拖到畫面任何地方（放開的位置記在這台裝置），點一下打開聊天室；有沒讀過的回覆時顯示紅色數字與內容預覽
 *   聊天室：懸浮彈窗，不是一頁，和網址、上一頁無關；用自己的收合鈕變回圓球，展開、收合時像從圓球裡長出來、縮回去。
 *           電腦貼著離圓球最近的螢幕角落，留出主畫面讓用戶邊聊邊看，也可以拖動（拖標題列）；手機四周留 10px 淺灰遮罩，點遮罩也會收合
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
/** 手機聊天室四周留的空隙 */
const GAP = 10
/** 電腦聊天室的大小：螢幕寬、高的幾成，限制在 min～max；margin 是和螢幕角落的距離 */
const WIN = { w: { rate: 0.3, min: 340, max: 384 }, h: { rate: 0.68, min: 360, max: 600 }, margin: 16 }
const POS_KEY = 'timelink.ai.ball'
const PREVIEW_MS = 8000
/** 手機往下捲時圓球縮到螢幕邊緣，停下多久後再出現 */
const REST_MS = 700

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

/** 手機往下捲時縮到邊緣，不擋正在看的內容；停下或往上捲再出現 */
const tucked = ref(false)
let lastY = window.scrollY
let restTimer = 0
function onScroll() {
  const d = window.scrollY - lastY
  if (Math.abs(d) < 4) return
  lastY = window.scrollY
  tucked.value = props.mobile && d > 0
  clearTimeout(restTimer)
  if (tucked.value) restTimer = setTimeout(() => (tucked.value = false), REST_MS)
}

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
const win = ref(null) // 電腦：用戶拖過的左上角；null＝沒拖過，貼著螢幕角落
const winSide = (screen, { rate, min, max }) => Math.round(Math.min(clamp(screen * rate, min, max), screen - WIN.margin * 2))
const winSize = computed(() => ({ w: winSide(vw.value, WIN.w), h: winSide(vh.value, WIN.h) }))
/** 離圓球最近的螢幕角落（左上、右上、左下、右下） */
const winCorner = computed(() => ({
  x: onLeft.value ? WIN.margin : vw.value - WIN.margin - winSize.value.w,
  y: ball.value.y + BALL / 2 < vh.value / 2 ? WIN.margin : vh.value - WIN.margin - winSize.value.h,
}))
const inBounds = ({ x, y }) => ({
  x: clamp(x, EDGE, vw.value - winSize.value.w - EDGE),
  y: clamp(y, EDGE, vh.value - winSize.value.h - EDGE),
})
const winBox = computed(() => {
  if (props.mobile) return { x: GAP, y: view.value.top + GAP, w: vw.value - GAP * 2, h: view.value.h - GAP * 2 }
  const p = win.value ? inBounds(win.value) : winCorner.value
  return { ...p, ...winSize.value }
})
/** 圓球中心在聊天室的上半還是下半：決定往下長還是往上長 */
const growDown = computed(() => ball.value.y + BALL / 2 < winBox.value.y + winBox.value.h / 2)
/** 位置大小，加上展開動畫要的變數：動畫第一格剛好和圓球重疊（位置、大小都一樣），再以圓球為中心長大 */
const winStyle = computed(() => {
  const { x, y, w, h } = winBox.value
  const ox = ball.value.x + BALL / 2 - x
  const oy = ball.value.y + BALL / 2 - y
  const sx = BALL / w
  const sy = BALL / h
  return {
    left: `${x}px`,
    top: `${y}px`,
    width: `${w}px`,
    height: `${h}px`,
    '--ox': `${ox}px`,
    '--oy': `${oy}px`,
    '--sx': sx,
    '--sy': sy,
    '--tx': `${(ox - w / 2) * sx}px`,
    '--ty': `${(oy - h / 2) * sy}px`,
    '--neck': `${clamp((ox / w) * 100, 14, 86)}%`,
    '--lean': `${(ox > w / 2) === growDown.value ? -9 : 9}deg`,
  }
})
const headDown = useDrag({
  canStart: (e) => !props.mobile && !e.target.closest('button'),
  start: () => ({ x: winBox.value.x, y: winBox.value.y }),
  move: (p) => (win.value = inBounds(p)),
})

function show() {
  win.value = null
  ai.show()
  nextTick(() => chat.value?.focus(!props.mobile))
}
function hide() {
  ai.hide()
  nextTick(() => ballEl.value?.focus({ preventScroll: true }))
}
// 手機：聊天室打開時不讓後面的頁面跟著捲；電腦可以一邊聊一邊操作網頁
watch(
  () => ai.open && props.mobile,
  (lock) => document.documentElement.classList.toggle('ai-lock', lock),
)
// 手機：回覆動了網頁（換頁、查詢）就縮回圓球讓用戶看結果；回話會變成未讀，圓球旁邊有預覽
watch(
  () => ai.acted,
  ({ stay }) => {
    if (props.mobile && !stay) ai.hide()
  },
)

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
  window.addEventListener('scroll', onScroll, { passive: true })
  window.visualViewport?.addEventListener('resize', measure)
  window.visualViewport?.addEventListener('scroll', measure)
  ai.start(props.info)
})
onBeforeUnmount(() => {
  window.removeEventListener('resize', measure)
  window.removeEventListener('scroll', onScroll)
  clearTimeout(restTimer)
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
      <div v-if="!ai.open" class="ai-ball" :class="{ 'is-drag': dragging, 'is-left': onLeft, 'is-tuck': tucked && !dragging && !preview, 'is-idle': !tucked && !dragging && !ai.unread && !ai.sending }" :style="{ transform: `translate(${ball.x}px, ${ball.y}px)`, '--tuck': `${onLeft ? -ball.x - BALL * 0.6 : vw - ball.x - BALL * 0.4}px` }">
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
    <transition name="ai-mask">
      <div v-if="ai.open && mobile" class="ai-mask" aria-hidden="true" @click="hide" />
    </transition>
    <transition name="ai-win">
      <section v-if="ai.open" class="ai-win" :class="{ 'is-mobile': mobile, 'is-down': growDown }" :style="winStyle" role="dialog" :aria-modal="mobile || undefined" :aria-label="t('ai.title')" @keydown.esc.stop="hide">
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
  transition: transform 0.2s ease, opacity 0.2s ease;
}
/* 停著沒事時 30% 透明，看得出底下還有內容；有未讀、回覆中、正在操作時不透明 */
.is-idle .ai-ball__btn:not(:focus-visible, :active) {
  opacity: 0.7;
}
@media (hover: hover) {
  .is-idle .ai-ball__btn:hover {
    opacity: 1;
  }
}
.is-tuck .ai-ball__btn {
  transform: translateX(var(--tuck));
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
.ai-win.is-mobile {
  z-index: 190;
}
.ai-mask {
  position: fixed;
  inset: 0;
  z-index: 189;
  background: rgba(196, 202, 210, 0.72);
  touch-action: none;
}
/* 展開時第一格是圓球的顏色，長大時退掉 */
.ai-win::after {
  content: '';
  position: absolute;
  inset: 0;
  background: var(--v3-blue);
  opacity: 0;
  pointer-events: none;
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
.is-mobile .ai-win__hd {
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
.ai-fade-enter-active,
.ai-fade-leave-active {
  transition: opacity 0.16s ease;
}
.ai-mask-enter-active,
.ai-mask-leave-active {
  transition: opacity 0.3s ease;
}
.ai-fade-enter-from,
.ai-fade-leave-to,
.ai-mask-enter-from,
.ai-mask-leave-to,
.ai-pop-enter-from {
  opacity: 0;
}
/* 圓球：展開時直接讓位給聊天室，收合時等聊天室縮回來才出現 */
.ai-pop-enter-active {
  transition: opacity 0.02s linear 0.28s;
}
/* 聊天室從圓球裡長出來：先拉長、靠圓球那端還是細的，再撐開。收合用同一段動畫倒著放 */
.ai-win-enter-active,
.ai-win-leave-active {
  animation: ai-genie-up 0.3s cubic-bezier(0.3, 0.2, 0.4, 1) both;
  transform-origin: var(--ox) var(--oy);
  will-change: transform, clip-path;
  pointer-events: none;
}
.ai-win-enter-active.is-down,
.ai-win-leave-active.is-down {
  animation-name: ai-genie-down;
}
.ai-win-enter-active::after,
.ai-win-leave-active::after {
  animation: ai-tint 0.3s linear both;
}
.ai-win-leave-active,
.ai-win-leave-active::after {
  animation-direction: reverse;
}
@keyframes ai-genie-up {
  0% {
    transform: translate(var(--tx), var(--ty)) scale(var(--sx), var(--sy));
    border-radius: 50%;
    clip-path: polygon(
      -60px -60px,
      calc(100% + 60px) -60px,
      calc(100% + 60px) 15%,
      calc(100% + 60px) 30%,
      calc(100% + 60px) 45%,
      calc(100% + 60px) 60%,
      calc(100% + 60px) 75%,
      calc(100% + 60px) 90%,
      calc(100% + 60px) calc(100% + 60px),
      -60px calc(100% + 60px),
      -60px 90%,
      -60px 75%,
      -60px 60%,
      -60px 45%,
      -60px 30%,
      -60px 15%
    );
  }
  45% {
    transform: translate(0, 0) scale(0.62, 0.84) skewX(var(--lean));
    border-radius: 40px;
    clip-path: polygon(
      -60px -60px,
      calc(100% + 60px) -60px,
      calc(var(--neck) + 104%) 15%,
      calc(var(--neck) + 88%) 30%,
      calc(var(--neck) + 64%) 45%,
      calc(var(--neck) + 41%) 60%,
      calc(var(--neck) + 24%) 75%,
      calc(var(--neck) + 15%) 90%,
      calc(var(--neck) + 12%) calc(100% + 60px),
      calc(var(--neck) - 12%) calc(100% + 60px),
      calc(var(--neck) - 15%) 90%,
      calc(var(--neck) - 24%) 75%,
      calc(var(--neck) - 41%) 60%,
      calc(var(--neck) - 64%) 45%,
      calc(var(--neck) - 88%) 30%,
      calc(var(--neck) - 104%) 15%
    );
  }
  78% {
    transform: translate(0, 0) scale(1.012, 1.008) skewX(calc(var(--lean) * -0.12));
    border-radius: 20px;
    clip-path: polygon(
      -60px -60px,
      calc(100% + 60px) -60px,
      calc(var(--neck) + 112%) 15%,
      calc(var(--neck) + 110%) 30%,
      calc(var(--neck) + 106%) 45%,
      calc(var(--neck) + 100%) 60%,
      calc(var(--neck) + 92%) 75%,
      calc(var(--neck) + 82%) 90%,
      calc(var(--neck) + 74%) calc(100% + 60px),
      calc(var(--neck) - 74%) calc(100% + 60px),
      calc(var(--neck) - 82%) 90%,
      calc(var(--neck) - 92%) 75%,
      calc(var(--neck) - 100%) 60%,
      calc(var(--neck) - 106%) 45%,
      calc(var(--neck) - 110%) 30%,
      calc(var(--neck) - 112%) 15%
    );
  }
  100% {
    transform: none;
    border-radius: 16px;
    clip-path: polygon(
      -60px -60px,
      calc(100% + 60px) -60px,
      calc(100% + 60px) 15%,
      calc(100% + 60px) 30%,
      calc(100% + 60px) 45%,
      calc(100% + 60px) 60%,
      calc(100% + 60px) 75%,
      calc(100% + 60px) 90%,
      calc(100% + 60px) calc(100% + 60px),
      -60px calc(100% + 60px),
      -60px 90%,
      -60px 75%,
      -60px 60%,
      -60px 45%,
      -60px 30%,
      -60px 15%
    );
  }
}
@keyframes ai-genie-down {
  0% {
    transform: translate(var(--tx), var(--ty)) scale(var(--sx), var(--sy));
    border-radius: 50%;
    clip-path: polygon(
      -60px calc(100% + 60px),
      calc(100% + 60px) calc(100% + 60px),
      calc(100% + 60px) 85%,
      calc(100% + 60px) 70%,
      calc(100% + 60px) 55%,
      calc(100% + 60px) 40%,
      calc(100% + 60px) 25%,
      calc(100% + 60px) 10%,
      calc(100% + 60px) -60px,
      -60px -60px,
      -60px 10%,
      -60px 25%,
      -60px 40%,
      -60px 55%,
      -60px 70%,
      -60px 85%
    );
  }
  45% {
    transform: translate(0, 0) scale(0.62, 0.84) skewX(var(--lean));
    border-radius: 40px;
    clip-path: polygon(
      -60px calc(100% + 60px),
      calc(100% + 60px) calc(100% + 60px),
      calc(var(--neck) + 104%) 85%,
      calc(var(--neck) + 88%) 70%,
      calc(var(--neck) + 64%) 55%,
      calc(var(--neck) + 41%) 40%,
      calc(var(--neck) + 24%) 25%,
      calc(var(--neck) + 15%) 10%,
      calc(var(--neck) + 12%) -60px,
      calc(var(--neck) - 12%) -60px,
      calc(var(--neck) - 15%) 10%,
      calc(var(--neck) - 24%) 25%,
      calc(var(--neck) - 41%) 40%,
      calc(var(--neck) - 64%) 55%,
      calc(var(--neck) - 88%) 70%,
      calc(var(--neck) - 104%) 85%
    );
  }
  78% {
    transform: translate(0, 0) scale(1.012, 1.008) skewX(calc(var(--lean) * -0.12));
    border-radius: 20px;
    clip-path: polygon(
      -60px calc(100% + 60px),
      calc(100% + 60px) calc(100% + 60px),
      calc(var(--neck) + 112%) 85%,
      calc(var(--neck) + 110%) 70%,
      calc(var(--neck) + 106%) 55%,
      calc(var(--neck) + 100%) 40%,
      calc(var(--neck) + 92%) 25%,
      calc(var(--neck) + 82%) 10%,
      calc(var(--neck) + 74%) -60px,
      calc(var(--neck) - 74%) -60px,
      calc(var(--neck) - 82%) 10%,
      calc(var(--neck) - 92%) 25%,
      calc(var(--neck) - 100%) 40%,
      calc(var(--neck) - 106%) 55%,
      calc(var(--neck) - 110%) 70%,
      calc(var(--neck) - 112%) 85%
    );
  }
  100% {
    transform: none;
    border-radius: 16px;
    clip-path: polygon(
      -60px calc(100% + 60px),
      calc(100% + 60px) calc(100% + 60px),
      calc(100% + 60px) 85%,
      calc(100% + 60px) 70%,
      calc(100% + 60px) 55%,
      calc(100% + 60px) 40%,
      calc(100% + 60px) 25%,
      calc(100% + 60px) 10%,
      calc(100% + 60px) -60px,
      -60px -60px,
      -60px 10%,
      -60px 25%,
      -60px 40%,
      -60px 55%,
      -60px 70%,
      -60px 85%
    );
  }
}
@keyframes ai-tint {
  0% {
    opacity: 1;
  }
  60%,
  100% {
    opacity: 0;
  }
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
  .ai-win-enter-active,
  .ai-win-leave-active,
  .ai-win-enter-active.is-down,
  .ai-win-leave-active.is-down {
    animation: ai-tint 0.16s linear reverse both;
  }
  .ai-win-leave-active,
  .ai-win-leave-active.is-down {
    animation-direction: normal;
  }
  .ai-win-enter-active::after,
  .ai-win-leave-active::after {
    animation: none;
  }
  .ai-pop-enter-active {
    transition-delay: 0.1s;
  }
}
@media print {
  .ai-ball,
  .ai-mask,
  .ai-win {
    display: none;
  }
}
</style>

<style>
/* 手機聊天室打開時，後面的頁面不捲動 */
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
