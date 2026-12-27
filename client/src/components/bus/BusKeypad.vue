<script setup>
/**
 * 公車路線鍵盤（bus_d6）：整組換頁。
 * - 第 1 頁數字頁：左欄常用字、中間數字、右邊兩欄顏色；之後是常用字頁、字母頁、其他字頁（busKeys.js）
 * - 手機（預設）：整組左右滑換頁；進場時從最後一頁用 400ms 滑回數字頁，右邊露出半透明的下一頁按鈕提示可以滑；
 *   在其他頁按完鍵自動回數字頁
 * - 桌機（stacked）：各頁由上往下排，不用滑
 * - dots：一次只顯示一組（不露出下一頁），下方圓點可切換；手指滑、滑鼠拖曳都能左右換組（車站選擇器的公車站牌用）
 * - 顏色鍵：不管輸入框有什麼，直接換成該顏色開頭（emit set）；其他鍵接在後面（emit input）
 * - 鍵上的字依介面語言顯示（keyLabel），送出的一律是中文；字太長換行並縮小到塞得進按鈕
 * - 非繁中介面：顯示的字和中文不同時，下方加一行小字中文（輸入框顯示的就是這個字），讓外國使用者對得起來
 */
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { COLOR_KEYS, PAGES, keyLabel } from './busKeys.js'

const props = defineProps({
  stacked: { type: Boolean, default: false },
  dots: { type: Boolean, default: false },
})
const emit = defineEmits(['input', 'set', 'backspace', 'clear'])
const { t, locale } = useI18n()

const root = ref(null)
const pager = ref(null)
const page = ref(0)
const atEnd = ref(false)

const isDigit = (k) => /^\d$/.test(k)
const isLatin = (k) => /^[A-Za-z]+$/.test(k)

function kind(k) {
  if (isDigit(k)) return 'is-digit'
  if (COLOR_KEYS[k]) return `is-color is-${COLOR_KEYS[k]}`
  return 'is-sym'
}
/** 顯示文字：四個字以上的中文分兩行（台灣／好行），英文讓它在空白處自己換行 */
function label(k) {
  const s = keyLabel(k, locale.value, (c) => t(`bus.color.${c}`))
  if (s.length >= 4 && !/[A-Za-z\s.]/.test(s)) {
    const h = Math.ceil(s.length / 2)
    return `${s.slice(0, h)}\n${s.slice(h)}`
  }
  return s
}
/** 非繁中介面且鍵名和中文不同：鍵上多一行小字中文 */
function showZh(k) {
  return locale.value !== 'zh-TW' && keyLabel(k, locale.value, (c) => t(`bus.color.${c}`)) !== k
}
function aria(k) {
  return COLOR_KEYS[k] ? t(`bus.color.${COLOR_KEYS[k]}`) : k
}

function press(k) {
  if (COLOR_KEYS[k]) emit('set', k)
  else emit('input', k)
  if (!props.stacked && page.value > 0) goPage(0)
}

// ---- 字縮放：從各類鍵的最大字級往下縮到寬高都塞得進按鈕 ----
const MAX_FS = { 'is-digit': 23, 'is-color': 17, 'is-sym': 17 }
function fitAll() {
  const el = root.value
  if (!el) return
  for (const s of el.querySelectorAll('.bkp__lbl')) {
    const b = s.parentElement
    const w = b.clientWidth - 6
    const h = b.clientHeight - 6 - (b.classList.contains('is-bi') ? 13 : 0)
    if (w <= 0 || h <= 0) continue
    const max = MAX_FS[b.dataset.kind] || 17
    s.classList.remove('is-break')
    // 先照單字換行縮到最小字級；還塞不下（英文長單字）才允許字中斷行（加連字號），並從最大字級重新縮
    if (!shrink(s, w, h, max)) {
      s.classList.add('is-break')
      shrink(s, w, h, max)
    }
  }
}
/** 從 max 每次縮 1px 到塞得進 w×h，最小 9px；回傳是否塞得下 */
function shrink(s, w, h, max) {
  let fs = max
  s.style.fontSize = `${fs}px`
  const over = () => s.scrollWidth > w || s.scrollHeight > h
  while (fs > 9 && over()) {
    fs -= 1
    s.style.fontSize = `${fs}px`
  }
  return !over()
}

// ---- 換頁 ----
function pageLeft(i) {
  const p = pager.value?.children[i]
  return p ? p.offsetLeft - pager.value.offsetLeft : 0
}
function goPage(i) {
  pager.value?.scrollTo({ left: pageLeft(i), behavior: 'smooth' })
}
let scrollT = null
function onScroll() {
  const el = pager.value
  if (!el) return
  atEnd.value = el.scrollLeft + el.clientWidth >= el.scrollWidth - 4
  clearTimeout(scrollT)
  scrollT = setTimeout(() => {
    let best = 0
    let d = Infinity
    ;[...el.children].forEach((p, i) => {
      const x = Math.abs(p.offsetLeft - el.offsetLeft - el.scrollLeft)
      if (x < d) {
        d = x
        best = i
      }
    })
    page.value = best
  }, 60)
}

/** 進場：從最右邊（最後一頁）用 400ms 滑到數字頁 */
let raf = 0
function enterAnim() {
  const el = pager.value
  if (!el || props.stacked) return
  const from = el.scrollWidth - el.clientWidth
  if (from <= 0) return
  if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
    el.scrollLeft = 0
    return
  }
  el.classList.add('is-anim')
  el.scrollLeft = from
  const t0 = performance.now()
  const step = (now) => {
    const p = Math.min(1, (now - t0) / 400)
    const e = p < 0.5 ? 2 * p * p : 1 - (-2 * p + 2) ** 2 / 2 // easeInOutQuad
    el.scrollLeft = from * (1 - e)
    if (p < 1) raf = requestAnimationFrame(step)
    else {
      el.classList.remove('is-anim')
      page.value = 0
      onScroll()
    }
  }
  raf = requestAnimationFrame(step)
}

// ---- 滑鼠拖曳換組（dots 模式；手指滑是捲動本身就會）----
let drag = null
let dragged = false
function onDown(e) {
  if (!props.dots || e.pointerType !== 'mouse' || e.button !== 0) return
  const el = pager.value
  drag = { x: e.clientX, left: el.scrollLeft, id: e.pointerId }
  dragged = false
}
function onMove(e) {
  if (!drag || e.pointerId !== drag.id) return
  const dx = e.clientX - drag.x
  if (!dragged && Math.abs(dx) < 6) return
  const el = pager.value
  if (!dragged) {
    dragged = true
    el.classList.add('is-drag')
    el.setPointerCapture?.(drag.id)
  }
  el.scrollLeft = drag.left - dx
}
function onUp(e) {
  if (!drag || e.pointerId !== drag.id) return
  const el = pager.value
  const dx = e.clientX - drag.x
  drag = null
  if (!dragged) return
  el.classList.remove('is-drag')
  // 拖超過 1/5 寬就換到那一邊的下一組，否則回原組
  const w = el.clientWidth || 1
  let i = page.value
  if (dx < -w / 5) i = Math.min(PAGES.length - 1, i + 1)
  else if (dx > w / 5) i = Math.max(0, i - 1)
  goPage(i)
}
/** 拖曳放開時不要當成按了鍵 */
function onClickCapture(e) {
  if (dragged) {
    e.stopPropagation()
    e.preventDefault()
    dragged = false
  }
}

let ro = null
onMounted(() => {
  nextTick(() => {
    fitAll()
    enterAnim()
  })
  if (typeof ResizeObserver !== 'undefined') {
    ro = new ResizeObserver(() => fitAll())
    ro.observe(root.value)
  }
})
onBeforeUnmount(() => {
  ro?.disconnect()
  cancelAnimationFrame(raf)
  clearTimeout(scrollT)
})
watch(locale, () => nextTick(fitAll))
watch(
  () => props.stacked,
  () => nextTick(() => {
    fitAll()
    if (!props.stacked && pager.value) pager.value.scrollLeft = 0
  }),
)
</script>

<template>
  <div ref="root" class="bkp" :class="{ 'is-stacked': stacked, 'is-dots': dots }" role="group" :aria-label="t('bus.keypad')">
    <div class="bkp__act">
      <button type="button" class="bkp__k is-act" :aria-label="t('bus.backspace')" :title="t('bus.backspace')" @click="emit('backspace')">
        <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round">
          <path d="M21 5H9l-6 7 6 7h12z" /><path d="m12 9 6 6M18 9l-6 6" />
        </svg>
      </button>
      <button type="button" class="bkp__k is-act is-clear" @click="emit('clear')">
        <V3Icon name="close" :size="14" /><span>{{ t('bus.clear') }}</span>
      </button>
    </div>
    <div class="bkp__vp">
      <div
        ref="pager"
        class="bkp__pager"
        @scroll.passive="onScroll"
        @pointerdown="onDown"
        @pointermove="onMove"
        @pointerup="onUp"
        @pointercancel="onUp"
        @click.capture="onClickCapture"
      >
        <div v-for="(keys, i) in PAGES" :key="i" class="bkp__page" :class="{ 'is-num': i === 0 }">
          <button
            v-for="k in keys"
            :key="k"
            type="button"
            class="bkp__k"
            :class="[kind(k), { 'is-bi': showZh(k) }]"
            :data-kind="kind(k).split(' ')[0]"
            :aria-label="aria(k)"
            :lang="isLatin(k) ? 'en' : undefined"
            @click="press(k)"
          >
            <span class="bkp__lbl" :lang="/[A-Za-z]/.test(label(k)) ? 'en' : undefined">{{ label(k) }}</span>
            <span v-if="showZh(k)" class="bkp__zh" lang="zh-Hant">{{ k }}</span>
          </button>
        </div>
      </div>
      <div v-if="!stacked && !dots && !atEnd" class="bkp__fade" aria-hidden="true" />
    </div>
    <div v-if="dots" class="bkp__dots">
      <button
        v-for="(keys, i) in PAGES"
        :key="i"
        type="button"
        class="bkp__dot"
        :class="{ 'is-on': page === i }"
        :aria-label="`${i + 1} / ${PAGES.length}`"
        :aria-current="page === i ? 'true' : undefined"
        @click="goPage(i)"
      />
    </div>
  </div>
</template>

<style scoped>
.bkp {
  --bkp-row: 44px;
  --bkp-peek: 26px;
  display: grid;
  gap: 6px;
  user-select: none;
  -webkit-user-select: none;
}
.bkp__act {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 5px;
}
.bkp__vp {
  position: relative;
}
.bkp__pager {
  display: flex;
  gap: 5px;
  overflow-x: auto;
  scroll-snap-type: x mandatory;
  scrollbar-width: none;
  overscroll-behavior-x: contain;
}
.bkp__pager::-webkit-scrollbar {
  display: none;
}
.bkp__pager.is-anim {
  scroll-snap-type: none;
}
.bkp__page {
  flex: 0 0 calc(100% - var(--bkp-peek));
  scroll-snap-align: start;
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  grid-auto-rows: var(--bkp-row);
  grid-template-rows: repeat(4, var(--bkp-row));
  gap: 5px;
}
/* 右邊漸層：露出的下一頁按鈕變半透明，提示可以往左滑 */
.bkp__fade {
  position: absolute;
  top: 0;
  right: 0;
  bottom: 0;
  width: calc(var(--bkp-peek) + 14px);
  pointer-events: none;
  background: linear-gradient(to right, transparent, var(--bkp-fade, var(--v3-bg, #eef2f7)) 85%);
  opacity: 0.85;
}
/* dots：一次一整組，不露出下一頁 */
.bkp.is-dots {
  --bkp-peek: 0px;
}
.bkp.is-dots .bkp__pager {
  gap: 0;
}
.bkp.is-dots .bkp__page {
  flex-basis: 100%;
}
.bkp__pager.is-drag {
  scroll-snap-type: none;
  cursor: grabbing;
}
.bkp__dots {
  display: flex;
  justify-content: center;
  gap: 2px;
}
.bkp__dot {
  appearance: none;
  border: 0;
  background: none;
  width: 22px;
  height: 22px;
  padding: 0;
  cursor: pointer;
  display: grid;
  place-items: center;
}
.bkp__dot::before {
  content: '';
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--v3-line, #c9d6e8);
  transition: background 0.18s, transform 0.18s;
}
.bkp__dot.is-on::before {
  background: var(--v3-blue, #1767d1);
  transform: scale(1.2);
}
.bkp__dot:focus-visible {
  outline: 2px solid var(--v3-blue, #1767d1);
  border-radius: 50%;
}
/* 桌機：各頁由上往下排 */
.bkp.is-stacked .bkp__pager {
  flex-direction: column;
  overflow: visible;
  scroll-snap-type: none;
  gap: 10px;
}
.bkp.is-stacked .bkp__page {
  flex: none;
  grid-template-rows: none;
}
.bkp.is-stacked .bkp__page + .bkp__page {
  padding-top: 10px;
  border-top: 1px dashed var(--v3-line, #c9d6e8);
}

.bkp__k {
  appearance: none;
  border: 1px solid var(--v3-line, #c9d6e8);
  border-bottom-width: 3px;
  border-radius: 9px;
  background: #fff;
  color: var(--v3-text, #1f2a3d);
  font: inherit;
  font-weight: 700;
  line-height: 1;
  cursor: pointer;
  touch-action: manipulation;
  padding: 0;
  min-width: 0;
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
}
.bkp__lbl {
  display: block;
  max-width: 100%;
  white-space: pre-line;
  text-align: center;
  line-height: 1.08;
  overflow-wrap: normal;
}
/* 縮到最小還塞不下：英文單字中斷行，能加連字號就加（lang=en 才有字典） */
.bkp__lbl.is-break {
  overflow-wrap: anywhere;
  -webkit-hyphens: auto;
  hyphens: auto;
}
.bkp__k.is-bi {
  flex-direction: column;
  gap: 1px;
}
.bkp__zh {
  display: block;
  font-size: 11px;
  font-weight: 500;
  line-height: 1;
  opacity: 0.75;
}
.bkp__k.is-color .bkp__zh {
  opacity: 0.9;
}
.bkp__k:active {
  transform: translateY(1px);
  border-bottom-width: 2px;
  background: var(--v3-line-3, #e3e9f1);
}
.bkp__k:focus-visible {
  outline: 2.5px solid var(--v3-blue, #1767d1);
  outline-offset: 1px;
}
.bkp__k.is-color {
  color: #fff;
  border-color: rgba(0, 0, 0, 0.18);
}
.bkp__k.is-blue { background: #1f5fbf; }
.bkp__k.is-red { background: #d1342f; }
.bkp__k.is-green { background: #1f8a4c; }
.bkp__k.is-orange { background: #e8811a; }
.bkp__k.is-brown { background: #8a5a2b; }
.bkp__k.is-yellow { background: #e0b100; color: #2a2200; }
.bkp__k.is-sym {
  background: var(--v3-bg, #eef2f7);
}
.bkp__k.is-act {
  height: 38px;
  gap: 4px;
  font-size: 14px;
  background: var(--v3-navy, #13284a);
  color: #fff;
  border-color: var(--v3-navy-dk, #0b1c36);
}
.bkp__k.is-clear {
  background: #fff;
  color: var(--v3-text-2, #3c4a5e);
  border-color: var(--v3-line, #c9d6e8);
}
@media (max-width: 359px) {
  .bkp {
    --bkp-row: 40px;
  }
}
@media (prefers-reduced-motion: reduce) {
  .bkp__pager {
    scroll-behavior: auto;
  }
}
</style>
