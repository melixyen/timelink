<script setup>
/**
 * 公車路線鍵盤（開發指引 bus_d2 §5.2）：左邊數字區 4×4（顏色鍵在每排最前面），右邊符號區（多的往右滑）。
 * 按鍵只送出文字（emit input），清除、退格在上面一排；不做範例鈕
 */
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'

const emit = defineEmits(['input', 'backspace', 'clear'])
const { t } = useI18n()

// 數字區：每排最前面是顏色鍵（台北、新北路線名的一部分）
const NUM_ROWS = [
  [{ k: '藍', c: 'blue' }, { k: '7' }, { k: '8' }, { k: '9' }],
  [{ k: '紅', c: 'red' }, { k: '4' }, { k: '5' }, { k: '6' }],
  [{ k: '綠', c: 'green' }, { k: '1' }, { k: '2' }, { k: '3' }],
  [{ k: '橘', c: 'orange' }, { k: '棕', c: 'brown' }, { k: '0' }, { k: '副' }],
]
// 符號區：直排 4 個一欄，從左到右
const SYMBOLS = [
  'F', '幹線', '快速', '黃',
  'A', '通勤', '市民', '區',
  'B', '專車', '懷恩', '跳蛙',
  'C', '快', '接駁', '直達',
  '經',
]
</script>

<template>
  <div class="bkp" role="group" :aria-label="t('bus.keypad')">
    <div class="bkp__num">
      <template v-for="(row, i) in NUM_ROWS" :key="i">
        <button
          v-for="b in row"
          :key="b.k"
          type="button"
          class="bkp__k"
          :class="b.c ? `is-color is-${b.c}` : 'bc'"
          :aria-label="b.c ? t(`bus.color.${b.c}`) : b.k"
          @click="emit('input', b.k)"
        >
          {{ b.k }}
        </button>
      </template>
    </div>
    <div class="bkp__sym">
      <button v-for="s in SYMBOLS" :key="s" type="button" class="bkp__k is-sym" @click="emit('input', s)">{{ s }}</button>
    </div>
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
  </div>
</template>

<style scoped>
.bkp {
  display: grid;
  grid-template-columns: minmax(0, 4fr) minmax(0, 3fr);
  grid-template-rows: auto auto;
  gap: 6px;
  user-select: none;
  -webkit-user-select: none;
}
.bkp__num {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  grid-auto-rows: 44px;
  gap: 5px;
}
.bkp__sym {
  display: grid;
  grid-template-rows: repeat(4, 44px);
  grid-auto-flow: column;
  grid-auto-columns: calc((100% - 10px) / 3);
  gap: 5px;
  overflow-x: auto;
  scroll-snap-type: x mandatory;
  scrollbar-width: thin;
  padding-bottom: 2px;
}
.bkp__sym .bkp__k {
  scroll-snap-align: start;
}
.bkp__act {
  grid-column: 1 / -1;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 5px;
  order: -1;
}
.bkp__k {
  appearance: none;
  border: 1px solid var(--v3-line, #c9d6e8);
  border-bottom-width: 3px;
  border-radius: 9px;
  background: #fff;
  color: var(--v3-text, #1f2a3d);
  font: inherit;
  font-size: 20px;
  font-weight: 700;
  line-height: 1;
  cursor: pointer;
  touch-action: manipulation;
  padding: 0;
  min-width: 0;
}
.bkp__k.bc {
  font-size: 23px;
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
  font-size: 16px;
  color: #fff;
  border-color: rgba(0, 0, 0, 0.18);
}
.bkp__k.is-blue { background: #1f5fbf; }
.bkp__k.is-red { background: #d1342f; }
.bkp__k.is-green { background: #1f8a4c; }
.bkp__k.is-orange { background: #e8811a; }
.bkp__k.is-brown { background: #8a5a2b; }
.bkp__k.is-sym {
  font-size: 15px;
  background: var(--v3-bg, #eef2f7);
  white-space: nowrap;
}
.bkp__k.is-act {
  height: 38px;
  display: flex;
  align-items: center;
  justify-content: center;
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
  .bkp__num,
  .bkp__sym {
    grid-auto-rows: 40px;
  }
  .bkp__sym {
    grid-template-rows: repeat(4, 40px);
  }
}
</style>
