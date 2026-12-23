<script setup>
/**
 * 起訖查詢的路由圖表（比照軌道的路由圖表：每個方案一欄、由左到右，欄身縱向；超出畫面時左右捲動）。
 * 公車沒有班次時刻，縱軸是估計分鐘：乘車段實色（公路客運暗紅、限時段淡色），步行段虛線，換車處是圓點。
 * 點一欄 emit pick(index)（結果頁切到方案清單並捲到那張卡）
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { busName } from '@/stores/bus'
import { odChartBlocks, odFareTotal } from '@/utils/busOd'
import { formatFare } from '@/utils/format'

const props = defineProps({
  journeys: { type: Array, default: () => [] },
  active: { type: Number, default: -1 },
})
const emit = defineEmits(['pick'])
const { t } = useI18n()

const MAX_H = 360
const MIN_BLOCK = 22
const cols = computed(() => {
  const list = props.journeys.map((j) => ({ j, blocks: odChartBlocks(j, busName) }))
  const maxMin = Math.max(1, ...list.map((c) => c.blocks.reduce((a, b) => a + b.minutes, 0)))
  const scale = MAX_H / maxMin
  return list.map((c) => ({
    ...c,
    fare: odFareTotal(c.j, (n) => formatFare(n, { narrow: true })),
    blocks: c.blocks.map((b) => ({ ...b, h: Math.max(MIN_BLOCK, Math.round(b.minutes * scale)) })),
  }))
})
</script>

<template>
  <div class="bod-chart" role="list" :aria-label="t('bus.od.chart')">
    <button
      v-for="(c, i) in cols"
      :key="i"
      type="button"
      role="listitem"
      class="bod-col"
      :class="{ 'is-active': i === active, 'is-direct': c.j.Kind === 'direct' }"
      @click="emit('pick', i)"
    >
      <span class="bod-col__hd">
        <b>{{ c.j.EstMinutes }}</b><small>{{ t('bus.od.min') }}</small>
        <span v-if="c.fare.text" class="bod-col__fare">{{ c.fare.text }}</span>
      </span>
      <span class="bod-col__kind">{{ c.j.Kind === 'direct' ? t('bus.od.direct') : t('bus.od.transfer') }}</span>
      <span class="bod-col__body">
        <template v-for="(b, k) in c.blocks" :key="k">
          <span v-if="k > 0 && b.kind === 'ride' && c.blocks[k - 1].kind === 'ride'" class="bod-col__dot" aria-hidden="true" />
          <span
            class="bod-blk"
            :class="[`is-${b.kind}`, { 'is-thb': b.scope === 'THB', 'is-limited': b.limited }]"
            :style="{ height: `${b.h}px` }"
          >
            <span class="bod-blk__t">{{ b.label }}</span>
          </span>
        </template>
      </span>
    </button>
  </div>
</template>

<style scoped>
.bod-chart {
  display: flex;
  gap: 6px;
  overflow-x: auto;
  padding: 4px 2px 10px;
  -webkit-overflow-scrolling: touch;
}
.bod-col {
  flex: none;
  width: 64px;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 4px;
  padding: 6px 4px;
  border: 1.5px solid var(--v3-line);
  border-radius: 10px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  cursor: pointer;
}
.bod-col.is-active {
  border-color: var(--v3-yellow);
  box-shadow: 0 0 0 2px var(--v3-yellow);
}
.bod-col:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.bod-col__hd {
  display: flex;
  flex-direction: column;
  align-items: center;
  line-height: 1.1;
}
.bod-col__hd b {
  font: 700 20px/1 var(--v3-num);
  color: var(--v3-navy);
}
.bod-col__hd small {
  font-size: 10.5px;
  color: var(--v3-text-3);
}
.bod-col__fare {
  font: 600 12px/1.3 var(--v3-num);
  color: var(--v3-text-2);
}
.bod-col__kind {
  font-size: 10.5px;
  font-weight: 700;
  text-align: center;
  color: #8a5a00;
}
.bod-col.is-direct .bod-col__kind {
  color: var(--v3-navy);
}
.bod-col__body {
  display: flex;
  flex-direction: column;
  align-items: stretch;
}
.bod-blk {
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 6px;
  overflow: hidden;
}
.bod-blk.is-ride {
  background: var(--v3-navy);
  color: #fff;
}
.bod-blk.is-ride.is-thb {
  background: #8b1e1e;
}
.bod-blk.is-ride.is-limited {
  opacity: 0.6;
}
.bod-blk.is-walk {
  margin: 0 18px;
  border: 2px dashed var(--v3-text-3);
  border-radius: 4px;
  color: var(--v3-text-3);
}
.bod-blk__t {
  padding: 2px;
  font: 700 12px/1.1 var(--v3-num);
  text-align: center;
  overflow-wrap: anywhere;
}
.bod-blk.is-walk .bod-blk__t {
  font-size: 10px;
}
.bod-col__dot {
  align-self: center;
  width: 10px;
  height: 10px;
  margin: -3px 0;
  border: 2.5px solid #c98a00;
  border-radius: 50%;
  background: #fff;
  position: relative;
  z-index: 1;
}
</style>
