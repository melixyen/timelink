<script setup>
/**
 * 手機第二層「乘車資訊」：整頁一張一張的方案卡片（照排序），深藍底。
 *   上方：返回（回到第一層，圖表框住目前這張）、標題、「2 / 4」與小圓點
 *   卡片：卡片頭固定，下面的時間軸在卡片裡自己捲；最下面露出下一張的一小截（點了也換下一張）
 *   換卡：時間軸捲到底後「再」往上滑才換下一張（捲到頂後再往下滑換上一張）：
 *     捲動途中碰到底只會像橡皮筋一樣多拉一點、放開彈回，並提示「放開，再往上滑一次換下一張」；
 *     從底部開始滑時卡片跟著手指走，拉超過卡片高度 35% 或快速甩動放開就換卡，不到就兩張彈回原位
 *   系統設定「減少動態效果」時，換卡不做位移動畫
 * v-model:index＝目前第幾張（SearchView 同步到網址 card 參數）；點車次 emit('open-stops', { leg, journey })；分享 emit('share', journey)
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import JourneyHead from '@/components/JourneyHead.vue'
import JourneyTimeline from '@/components/JourneyTimeline.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useJourneyView } from '@/composables/useJourneyView'
import { useReducedMotion } from '@/utils/media'

const props = defineProps({
  journeys: { type: Array, default: () => [] },
  index: { type: Number, default: 0 },
  dayBase: { type: Number, default: 0 },
  latestFirst: { type: Boolean, default: false },
  /** 標題下的小字：起訖・日期時刻 出發 */
  subtitle: { type: String, default: '' },
  /** (journey) => 卡片頭要寫的話 */
  notesOf: { type: Function, default: () => [] },
})
const emit = defineEmits(['update:index', 'close', 'open-stops', 'share'])
const { t } = useI18n()
const v = useJourneyView()
const reduced = useReducedMotion()

const total = computed(() => props.journeys.length)
const cur = computed(() => props.journeys[props.index] || null)
const next = computed(() => props.journeys[props.index + 1] || null)
const dir = ref('next')

function go(i) {
  if (i < 0 || i >= total.value || i === props.index) return
  dir.value = i > props.index ? 'next' : 'prev'
  emit('update:index', i)
}

/* ---------- 拖曳換卡 ---------- */
const drag = ref(0) // 目前卡片的位移（px，負＝往上）
const dragging = ref(false)
const hint = ref('') // '' | 'next' | 'prev'：碰到底／頂時的提示
const stage = ref(null)
let scroller = null
let y0 = 0
let t0 = 0
let lastY = 0
let lastT = 0
let mode = '' // 'free-next' | 'free-prev' | 'rubber' | ''
let reachY = null
let reachDir = ''
let leaveDrag = 0
function freeze(el) {
  el.style.setProperty('--drag', `${leaveDrag}px`)
  leaveDrag = 0
}

// 按在卡片頭、下一張的露出部分等不會捲動的地方：當作已在頂端也在底部，整張可以拉
const atBottom = (el) => !el || el.scrollTop + el.clientHeight >= el.scrollHeight - 2
const atTop = (el) => !el || el.scrollTop <= 1
const rubber = (d) => Math.sign(d) * Math.min(64, Math.abs(d) * 0.35)

let active = false
function onStart(e) {
  if (e.touches.length !== 1 || e.target.closest?.('.v3-deck__foot')) return
  active = true
  scroller = e.target.closest?.('.v3-deck__scroll') || null
  y0 = lastY = e.touches[0].clientY
  t0 = lastT = e.timeStamp
  reachY = null
  reachDir = ''
  hint.value = ''
  mode = ''
  // 從底部（或頂端）開始的手勢：卡片可以被整張拉走
  if (!scroller) mode = 'free'
  else if (atBottom(scroller) && next.value) mode = 'free-next'
  else if (atTop(scroller) && props.index > 0) mode = 'free-prev'
}
function onMove(e) {
  if (!active) return
  const y = e.touches[0].clientY
  const dy = y - y0
  lastY = y
  lastT = e.timeStamp
  if ((mode === 'free-next' || (mode === 'free' && next.value)) && dy < 0) {
    e.preventDefault()
    dragging.value = true
    drag.value = dy
    return
  }
  if ((mode === 'free-prev' || (mode === 'free' && props.index > 0)) && dy > 0) {
    e.preventDefault()
    dragging.value = true
    drag.value = dy
    return
  }
  if (mode === 'free') return
  // 捲動途中碰到底／頂：只多拉一點（橡皮筋）
  const up = dy < 0
  const edge = up ? atBottom(scroller) : atTop(scroller)
  const can = up ? !!next.value : props.index > 0
  if (edge && can) {
    if (reachY === null || reachDir !== (up ? 'next' : 'prev')) {
      reachY = y
      reachDir = up ? 'next' : 'prev'
    }
    const d = y - reachY
    if ((up && d < 0) || (!up && d > 0)) {
      e.preventDefault()
      dragging.value = true
      drag.value = rubber(d)
      hint.value = Math.abs(drag.value) > 24 ? reachDir : ''
    }
  }
}
function onEnd() {
  if (!active) return
  active = false
  const H = stage.value?.clientHeight || window.innerHeight
  const free = mode !== '' && mode !== 'rubber'
  const dt = Math.max(1, lastT - t0)
  const velocity = (lastY - y0) / dt // px/ms
  const d = drag.value
  scroller = null
  dragging.value = false
  if (free && d !== 0) {
    const fling = Math.abs(velocity) > 0.6 && Math.abs(d) > 30
    if (Math.abs(d) > H * 0.35 || fling) {
      // 離開的卡片從手指放開的位置接著動畫（before-leave 把位移固定在它自己身上），不跳回原位
      leaveDrag = d
      go(props.index + (d < 0 ? 1 : -1))
      drag.value = 0
      return
    }
  }
  drag.value = 0
  if (!free) setTimeout(() => (hint.value = ''), 900)
  else hint.value = ''
}

/** 觸控事件要能 preventDefault（被動監聽不能擋原生捲動）：掛在不會換掉的舞台上 */
const scrollEl = ref(null)
function setScrollEl(el) {
  if (el) scrollEl.value = el
}
watch(stage, (el, old) => {
  old?.removeEventListener('touchmove', onMove)
  el?.addEventListener('touchmove', onMove, { passive: false })
})
onBeforeUnmount(() => stage.value?.removeEventListener('touchmove', onMove))

/** 鍵盤：上下鍵在時間軸捲到底／頂時換卡；PageDown／PageUp 直接換 */
function onKey(e) {
  const el = e.currentTarget
  if (!el) return
  if (e.key === 'PageDown' || (e.key === 'ArrowDown' && atBottom(el))) {
    if (next.value) {
      e.preventDefault()
      go(props.index + 1)
    }
  } else if (e.key === 'PageUp' || (e.key === 'ArrowUp' && atTop(el))) {
    if (props.index > 0) {
      e.preventDefault()
      go(props.index - 1)
    }
  }
}

const cardStyle = computed(() => ({
  '--drag': `${drag.value}px`,
  '--pull': Math.min(1, Math.abs(drag.value) / ((stage.value?.clientHeight || 600) * 0.35)),
}))
const dots = computed(() => (total.value <= 12 ? total.value : 0))
const transitionName = computed(() => (reduced.value ? 'v3-fade' : `v3-deck-${dir.value}`))

function peekText(j) {
  const parts = [v.formatDuration(j.TravelMinutes)]
  const fare = v.fareTotal(j)
  if (fare) parts.push(fare)
  return parts.join('・')
}

/** 換卡後把焦點放到新卡片（螢幕閱讀器念出新卡片） */
watch(
  () => props.index,
  () => nextTick(() => scrollEl.value?.focus({ preventScroll: true })),
)
</script>

<template>
  <div class="v3-deck" role="dialog" aria-modal="true" :aria-label="t('v3.deck.title')">
    <header class="v3-deck__top">
      <button type="button" class="v3-deck__back" :aria-label="t('v3.deck.back')" @click="emit('close')">
        <V3Icon name="back" :size="18" />
      </button>
      <div class="v3-deck__title">
        <b>{{ t('v3.deck.title') }}</b>
        <small v-if="subtitle">{{ subtitle }}</small>
      </div>
      <div class="v3-deck__pos" aria-live="polite">
        <span class="bc">{{ index + 1 }} / {{ total }}</span>
        <span v-if="dots" class="v3-deck__dots" aria-hidden="true">
          <i v-for="n in dots" :key="n" :class="{ 'is-on': n - 1 === index }" />
        </span>
      </div>
    </header>

    <div
      ref="stage"
      class="v3-deck__stage"
      :class="{ 'is-dragging': dragging }"
      :style="cardStyle"
      @touchstart.passive="onStart"
      @touchend="onEnd"
      @touchcancel="onEnd"
    >
      <transition :name="transitionName" @before-leave="freeze">
        <article v-if="cur" :key="index" class="v3-deck__card">
          <JourneyHead :journey="cur" :index="index" variant="mobile" :day-base="dayBase" :latest-first="latestFirst" :notes="notesOf(cur)" @share="emit('share', cur)" />
          <div
            :ref="setScrollEl"
            class="v3-deck__scroll"
            tabindex="0"
            :aria-label="t('v3.deck.cardLabel', { n: index + 1, total })"
            @keydown="onKey"
          >
            <JourneyTimeline
              :journey="cur"
              variant="mobile"
              :day-base="dayBase"
              @open-stops="emit('open-stops', { leg: $event, journey: cur })"
            />
            <p class="v3-deck__end">{{ t('v3.deck.end') }}</p>
          </div>
        </article>
      </transition>

      <transition name="v3-fade">
        <div v-if="hint" class="v3-deck__hint" aria-hidden="true">
          {{ hint === 'next' ? t('v3.deck.releaseNext') : t('v3.deck.releasePrev') }}
        </div>
      </transition>

      <div class="v3-deck__foot">
        <button
          type="button"
          class="v3-deck__nav"
          :disabled="index <= 0"
          :aria-label="t('v3.deck.prev')"
          :title="t('v3.deck.prev')"
          @click="go(index - 1)"
        >
          <V3Icon name="dbll" :size="18" />
        </button>
        <button
          v-if="next"
          type="button"
          class="v3-deck__peek"
          :aria-label="`${t('v3.deck.next')}：${next.DepartureTime} → ${next.ArrivalTime}`"
          @click="go(index + 1)"
        >
          <span class="v3-deck__peekno bc">{{ index + 2 }}</span>
          <span class="v3-deck__peektime bc">{{ next.DepartureTime }} → {{ next.ArrivalTime }}</span>
          <span class="v3-deck__peekmeta">{{ peekText(next) }}</span>
        </button>
        <p v-else class="v3-deck__last">{{ t('v3.deck.last') }}</p>
        <button
          type="button"
          class="v3-deck__nav"
          :disabled="!next"
          :aria-label="t('v3.deck.next')"
          :title="t('v3.deck.next')"
          @click="go(index + 1)"
        >
          <V3Icon name="dblr" :size="18" />
        </button>
      </div>
    </div>
  </div>
</template>
