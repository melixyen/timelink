<script setup>
/**
 * 完整動線的所有方案：一次看一個。上方一排黏住的 tab（方案編號、起訖時刻、票價，下面一條橫的彩色線段依序是搭什麼車）點了切換，手機可以左右滑，鍵盤用左右鍵。
 * 每個方案是橫向捲動容器裡的一頁（scroll-snap），容器的高度跟著目前這一頁，短的方案下面不留空白。
 * modelValue：目前是第幾個（0 起算）
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { tripFare } from '@/ai/cards'
import { rideCode, rideColor } from '@/components/trip/rideMark'
import TripPlan from '@/components/trip/TripPlan.vue'
import { hm } from '@/composables/useJourneyView'
import { useReducedMotion } from '@/utils/media'
import { tripRows, tripSummary } from '@/utils/trip'

const props = defineProps({
  /** app_trip/plan 的 Cards、At */
  cards: { type: Array, required: true },
  at: { type: Object, default: null },
  /** 起點、終點的名稱 */
  names: { type: Object, required: true },
  modelValue: { type: Number, default: 0 },
})
const emit = defineEmits(['update:modelValue', 'stops'])
const { t } = useI18n()
const reduced = useReducedMotion()

const tabs = computed(() => props.cards.map((card) => {
  const rows = tripRows(card, props.at)
  const s = tripSummary(card, rows)
  const way = rows.filter((r) => r.kind === 'ride').map((r) => ({ code: rideCode(r.mode, r.leg), color: rideColor(r.mode, r.leg), minutes: r.minutes }))
  return { time: `${hm(s.from)} → ${hm(s.to)}`, fare: tripFare(s), way }
}))

const bar = ref(null)
const track = ref(null)
const height = ref(0)
/** 點 tab、按鍵盤造成的捲動要去的那一頁：途中經過的頁不算換頁 */
let going = null

const pageAt = () => Math.round(track.value.scrollLeft / (track.value.clientWidth || 1))
function slide(i, smooth) {
  going = i
  track.value.scrollTo({ left: i * track.value.clientWidth, behavior: smooth && !reduced.value ? 'smooth' : 'instant' })
}
function onScroll() {
  const i = pageAt()
  if (going !== null) {
    if (Math.abs(track.value.scrollLeft - going * track.value.clientWidth) < 2) going = null
  } else if (i !== props.modelValue && props.cards[i]) emit('update:modelValue', i)
}
/** 手指或觸控板接手：不再等原本要去的那一頁 */
function release() {
  going = null
}

/** 把目前的 tab 捲進那一排裡（只捲那一排，不動頁面） */
function showTab() {
  const el = bar.value?.children[props.modelValue]
  if (el) bar.value.scrollTo({ left: el.offsetLeft - (bar.value.clientWidth - el.offsetWidth) / 2, behavior: reduced.value ? 'auto' : 'smooth' })
}
function measure() {
  const el = track.value?.children[props.modelValue]
  if (el) height.value = el.offsetHeight
}
watch(() => props.modelValue, async (i) => {
  measure()
  showTab()
  if (pageAt() !== i) slide(i, true)
  // 看到上一個方案的下面才切換時，回到新方案的開頭
  await nextTick()
  const top = track.value.getBoundingClientRect().top - (bar.value?.getBoundingClientRect().bottom ?? 0)
  if (top < -4) window.scrollBy({ top, behavior: 'instant' })
})

let watcher = null
onMounted(() => {
  let width = 0
  watcher = new ResizeObserver(() => {
    measure()
    if (track.value.clientWidth === width) return
    width = track.value.clientWidth
    slide(props.modelValue, false)
    showTab()
  })
  watcher.observe(track.value)
  for (const el of track.value.children) watcher.observe(el)
})
onBeforeUnmount(() => watcher?.disconnect())

function onKey(e) {
  const n = props.cards.length
  const i = { ArrowRight: props.modelValue + 1, ArrowLeft: props.modelValue - 1, Home: 0, End: n - 1 }[e.key]
  if (i === undefined) return
  e.preventDefault()
  const to = Math.min(n - 1, Math.max(0, i))
  emit('update:modelValue', to)
  bar.value.children[to].focus({ preventScroll: true })
}
</script>

<template>
  <div class="trip-plans">
    <div v-if="cards.length > 1" ref="bar" class="trip-tabs" role="tablist" @keydown="onKey">
      <button
        v-for="(x, i) in tabs"
        :id="`trip-tab-${i}`"
        :key="i"
        type="button"
        role="tab"
        class="trip-tab"
        :class="{ 'is-on': i === modelValue }"
        :aria-selected="i === modelValue ? 'true' : 'false'"
        :aria-controls="`trip-pane-${i}`"
        :tabindex="i === modelValue ? 0 : -1"
        @click="emit('update:modelValue', i)"
      >
        <span class="trip-tab__no bc">{{ i + 1 }}</span>
        <span class="trip-tab__txt"><b class="bc">{{ x.time }}</b><small v-if="x.fare">{{ x.fare }}</small></span>
        <span class="trip-tab__way"><i v-for="(w, k) in x.way" :key="k" :style="{ '--c': w.color, flexGrow: w.minutes }">{{ w.code }}</i></span>
      </button>
    </div>
    <div ref="track" class="trip-track" :style="height ? { height: `${height}px` } : null" @scroll.passive="onScroll" @touchstart.passive="release" @wheel.passive="release">
      <div v-for="(c, i) in cards" :id="`trip-pane-${i}`" :key="i" class="trip-pane" :role="cards.length > 1 ? 'tabpanel' : null" :aria-labelledby="cards.length > 1 ? `trip-tab-${i}` : null" :inert="i !== modelValue">
        <TripPlan :card="c" :at="at" :index="i" :names="names" @stops="emit('stops', $event)" />
      </div>
    </div>
  </div>
</template>

<style scoped>
/* 左右各多留 10px：卡片的陰影和滑動時的邊緣不會被切掉 */
.trip-plans {
  margin: 0 -10px;
}
.trip-tabs {
  position: sticky;
  top: 0;
  z-index: 20;
  display: flex;
  gap: 7px;
  padding: calc(8px + env(safe-area-inset-top, 0px)) 10px 8px;
  overflow-x: auto;
  scrollbar-width: none;
  background: var(--v3-bg);
}
.trip-tabs::-webkit-scrollbar,
.trip-track::-webkit-scrollbar {
  display: none;
}
.trip-tab {
  flex: none;
  display: grid;
  grid-template-columns: auto 1fr;
  align-items: center;
  gap: 4px 8px;
  min-height: 48px;
  padding: 5px 11px 5px 8px;
  border: 1.5px solid var(--v3-line);
  border-radius: 11px;
  background: #fff;
  color: var(--v3-text-2);
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.trip-tab__no {
  width: 22px;
  height: 22px;
  display: grid;
  place-items: center;
  border-radius: 6px;
  background: var(--v3-bg);
  font-size: 14px;
  font-weight: 700;
}
.trip-tab__txt b {
  display: block;
  font-size: 15px;
  line-height: 1.2;
  white-space: nowrap;
}
.trip-tab__txt small {
  font-size: 12px;
}
/* 線段的長短照搭乘時間；一律白底，選到時深色的路線也看得清楚 */
.trip-tab__way {
  grid-column: 1 / -1;
  display: flex;
  gap: 2px;
  margin: 0 -4px 0 -1px;
  padding: 3px 4px 1px;
  border-radius: 6px;
  background: #fff;
}
.trip-tab__way i {
  flex: 1 0 auto;
  padding: 0 2px;
  border-top: 4px solid var(--c);
  color: var(--v3-text);
  font: 700 10px/1.4 system-ui, sans-serif;
  text-align: center;
}
.trip-tab.is-on {
  border-color: var(--v3-navy);
  background: var(--v3-navy);
  color: #fff;
}
.trip-tab.is-on .trip-tab__no {
  background: var(--v3-yellow);
  color: var(--v3-navy);
}
.trip-tab:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}
.trip-track {
  display: flex;
  align-items: flex-start;
  overflow-x: auto;
  overflow-y: hidden;
  overscroll-behavior-x: contain;
  scroll-snap-type: x mandatory;
  scrollbar-width: none;
}
.trip-pane {
  flex: 0 0 100%;
  min-width: 0;
  box-sizing: border-box;
  padding: 4px 10px 16px;
  scroll-snap-align: start;
  scroll-snap-stop: always;
}
/* 桌機：接在黏住的標題列下面；滑鼠不方便橫向捲，放不下的換行 */
@media (min-width: 1024px) {
  .trip-tabs {
    top: 60px;
    flex-wrap: wrap;
  }
}
</style>
