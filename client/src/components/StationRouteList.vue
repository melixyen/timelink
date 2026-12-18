<script setup>
/**
 * 車站路線表：經過這個車站的路線，每條路線列出各方向（臺鐵順行／逆行、高鐵南下／北上、捷運依終點站），
 * 點一個方向進該站該路線該方向的車站時刻表。
 * 只有真實時刻（每班都是站別或列車時刻表上的時刻）的方向可以點；推算的方向灰掉並寫原因
 *
 * Props:
 *   items  [{ key, line, lineName, color, fg, dirLabel, destText, count, real, to }]（to：車站時刻表的路由位置）
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
})

const { t } = useI18n()

/** 依路線分段 */
const sections = computed(() => {
  const out = []
  const map = new Map()
  props.items.forEach((it) => {
    if (!map.has(it.line)) {
      const s = { line: it.line, name: it.lineName, color: it.color, fg: it.fg, dirs: [] }
      map.set(it.line, s)
      out.push(s)
    }
    map.get(it.line).dirs.push(it)
  })
  return out
})
</script>

<template>
  <div class="st-rl">
    <section v-for="s in sections" :key="s.line" class="st-rl__line" :style="{ '--lc': s.color }">
      <h3 class="st-rl__name">
        <span class="chip" :style="{ background: s.color, color: s.fg }">{{ s.name }}</span>
      </h3>
      <ul class="st-rl__dirs">
        <li v-for="d in s.dirs" :key="d.key">
          <RouterLink v-if="d.real" :to="d.to" class="st-rl__dir">
            <span v-if="d.dirLabel" class="dl">{{ d.dirLabel }}</span>
            <span class="dt">{{ d.destText }}</span>
            <span class="n bc">{{ t('sta.trips', { n: d.count }) }}</span>
            <V3Icon name="chevr" :size="16" class="go" />
          </RouterLink>
          <div v-else class="st-rl__dir is-off" :title="t('sta.notReal')">
            <span v-if="d.dirLabel" class="dl">{{ d.dirLabel }}</span>
            <span class="dt">{{ d.destText }}</span>
            <span class="off">{{ t('sta.notRealShort') }}</span>
          </div>
        </li>
      </ul>
    </section>
  </div>
</template>

<style scoped>
.st-rl {
  display: grid;
  gap: 12px;
}
@media (min-width: 1024px) {
  .st-rl {
    grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
    align-items: start;
  }
}
.st-rl__line {
  background: #fff;
  border: 1px solid var(--v3-line-2, #d5deea);
  border-left: 6px solid var(--lc);
  border-radius: 10px;
  padding: 10px 12px 8px;
}
.st-rl__name {
  margin: 0 0 6px;
  font-size: 15px;
}
.st-rl__name .chip {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 999px;
  font-weight: 700;
}
.st-rl__dirs {
  list-style: none;
  margin: 0;
  padding: 0;
}
.st-rl__dirs li + li {
  border-top: 1px solid var(--v3-line-3, #e3e9f1);
}
.st-rl__dir {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 46px;
  padding: 6px 2px;
  color: var(--v3-text, #1f2a3d);
  text-decoration: none;
}
a.st-rl__dir:hover .dt {
  color: var(--v3-blue-dk, #0f52ad);
  text-decoration: underline;
}
.st-rl__dir .dl {
  flex: none;
  font-size: 12px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
  background: var(--v3-navy, #13284a);
  color: #fff;
}
.st-rl__dir .dt {
  flex: 1;
  min-width: 0;
  font-weight: 700;
}
.st-rl__dir .n {
  flex: none;
  font-size: 13px;
  color: var(--v3-text-3, #6b7a90);
}
.st-rl__dir .go {
  flex: none;
  color: var(--v3-blue, #1767d1);
}
.st-rl__dir.is-off {
  color: var(--v3-text-3, #6b7a90);
}
.st-rl__dir.is-off .dl {
  background: #9aa6b6;
}
.st-rl__dir .off {
  flex: none;
  font-size: 12px;
}
</style>
