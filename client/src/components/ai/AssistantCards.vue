<script setup>
/** 聊天室裡的方案卡片：左右滑動看，點一張就到那個查詢頁。手機用手指滑，有滑鼠的裝置另外有左右按鈕 */
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'

defineProps({
  /** ai/cards.js 的 cardView */
  cards: { type: Array, required: true },
})
defineEmits(['open'])
const { t } = useI18n()
const strip = ref(null)
const more = ref({ prev: false, next: false })
let watcher = null

function update() {
  const el = strip.value
  if (el) more.value = { prev: el.scrollLeft > 4, next: el.scrollLeft + el.clientWidth < el.scrollWidth - 4 }
}
function move(dir) {
  const el = strip.value
  const step = (el.firstElementChild?.offsetWidth || el.clientWidth) + 10
  const smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches
  el.scrollBy({ left: dir * step, behavior: smooth ? 'smooth' : 'instant' })
}
onMounted(() => {
  nextTick(update)
  watcher = new ResizeObserver(update)
  watcher.observe(strip.value)
})
onBeforeUnmount(() => watcher?.disconnect())
</script>

<template>
  <div class="ai-cards">
    <ul ref="strip" :aria-label="t('ai.plan.list', { count: cards.length })" @scroll.passive="update">
      <li v-for="(c, i) in cards" :key="i">
        <button type="button" class="ai-card" :class="`is-${c.kind}`" @click="$emit('open', c.open)">
          <span class="ai-card__top">
            <b><V3Icon :name="c.kind === 'bus' ? 'bus' : 'train'" :size="17" />{{ c.badge }}</b>
            <small>{{ i + 1 }}/{{ cards.length }}</small>
          </span>
          <span class="ai-card__from"><b>{{ t('ai.plan.from', { name: c.from }) }}</b><small v-if="c.dist">{{ t('ai.plan.away', { dist: c.dist }) }}</small></span>
          <small>{{ c.lead }}</small>
          <span class="ai-card__main"><strong>{{ c.main }}</strong><em v-if="c.crossDay">{{ t('ai.plan.crossDay') }}</em></span>
          <span>{{ c.facts.join('・') }}</span>
          <span class="ai-card__way"><template v-if="c.before">{{ c.before }}<br /></template>{{ c.way }}<template v-if="c.onward"><br />{{ c.onward }}</template></span>
          <span v-if="c.unsure" class="ai-card__unsure">
            <svg viewBox="0 0 20 18" width="17" height="15" aria-hidden="true"><path d="M10 1.2 19 16.8H1Z" fill="currentColor" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" /><path d="M10 6.2v5" stroke="#fff" stroke-width="2" stroke-linecap="round" /><circle cx="10" cy="14.2" r="1.15" fill="#fff" /></svg>
            {{ t('ai.plan.unsure') }}
          </span>
          <span v-else-if="c.estimate" class="ai-card__estimate">{{ t('ai.plan.estimate') }}</span>
          <span class="ai-card__foot">
            <span v-if="c.tags.length" class="ai-card__tags"><i v-for="x in c.tags" :key="x">{{ x }}</i></span>
            <span class="ai-card__go">{{ t('ai.plan.open') }}<V3Icon name="chevr" :size="16" /></span>
          </span>
        </button>
      </li>
    </ul>
    <div v-if="cards.length > 1" class="ai-cards__navs">
      <button type="button" class="ai-cards__nav is-prev" :disabled="!more.prev" :aria-label="t('ai.plan.prev')" @click="move(-1)"><V3Icon name="chevl" :size="18" /></button>
      <button type="button" class="ai-cards__nav is-next" :disabled="!more.next" :aria-label="t('ai.plan.next')" @click="move(1)"><V3Icon name="chevr" :size="18" /></button>
    </div>
  </div>
</template>

<style scoped>
.ai-cards {
  position: relative;
  align-self: stretch;
  /* 左右貼到對話框的邊，下一張露出一點，看得出來可以滑 */
  margin: 0 -12px;
}
.ai-cards ul {
  display: flex;
  gap: 10px;
  margin: 0;
  padding: 3px 12px 6px;
  overflow-x: auto;
  overscroll-behavior-x: contain;
  scroll-snap-type: x mandatory;
  scroll-padding: 0 12px;
  list-style: none;
  scrollbar-width: none;
}
.ai-cards ul::-webkit-scrollbar {
  display: none;
}
.ai-cards li {
  flex: 0 0 min(76%, 268px);
  scroll-snap-align: start;
  display: flex;
}
.ai-card {
  --c: var(--v3-blue);
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 5px;
  padding: 11px 13px 10px;
  border: 1.5px solid var(--v3-line);
  border-top: 4px solid var(--c);
  border-radius: 14px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  font-size: 14px;
  line-height: 1.45;
  text-align: left;
  cursor: pointer;
}
.ai-card.is-bus {
  --c: #1c7a43;
}
.ai-card:hover {
  border-color: var(--c);
}
.ai-card:focus-visible,
.ai-cards__nav:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.ai-card__top {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.ai-card__top b {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  color: var(--c);
}
.ai-card small {
  color: var(--v3-text-2);
  font-size: 13px;
}
.ai-card__from {
  display: flex;
  flex-wrap: wrap;
  gap: 0 8px;
  align-items: baseline;
}
.ai-card strong {
  font-size: 20px;
  line-height: 1.3;
  font-variant-numeric: tabular-nums;
}
.ai-card__main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 2px 8px;
}
.ai-card__main em {
  padding: 1px 8px;
  border-radius: 6px;
  background: var(--v3-yellow);
  color: var(--v3-navy);
  font-size: 13px;
  font-style: normal;
  font-weight: 600;
}
.ai-card__way {
  color: var(--v3-text-2);
}
.ai-card__unsure {
  display: flex;
  align-items: flex-start;
  gap: 5px;
  color: #c62828;
  font-size: 13px;
}
.ai-card__unsure svg {
  flex: none;
  margin-top: 2px;
}
.ai-card__estimate {
  color: var(--v3-text-2);
  font-size: 12px;
}
.ai-card__foot {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-top: auto;
  padding-top: 4px;
}
.ai-card__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.ai-card__tags i {
  padding: 1px 7px;
  border-radius: 6px;
  background: #e3f1e6;
  color: #17552a;
  font-size: 12.5px;
  font-style: normal;
}
.ai-card__go {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  min-height: 44px;
  padding: 4px 10px;
  border-radius: 10px;
  background: var(--c);
  color: #fff;
  font-size: 15.5px;
  font-weight: 700;
  text-align: center;
}
.ai-card:hover .ai-card__go {
  filter: brightness(0.9);
}
.ai-cards__navs {
  display: none;
  justify-content: flex-end;
  gap: 8px;
  padding: 2px 12px 0;
}
.ai-cards__nav {
  width: 36px;
  height: 36px;
  display: grid;
  place-items: center;
  padding: 0;
  border: 1px solid var(--v3-line);
  border-radius: 50%;
  background: #fff;
  color: var(--v3-text);
  cursor: pointer;
}
.ai-cards__nav:disabled {
  opacity: 0.4;
  cursor: default;
}
@media (hover: hover) {
  .ai-cards__navs {
    display: flex;
  }
}
</style>
