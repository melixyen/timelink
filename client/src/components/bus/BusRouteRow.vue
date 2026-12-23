<script setup>
/**
 * 公車路線列（搜尋結果、站牌經過路線共用）：大字路線名、起訖或往哪裡、所屬機關縣市標籤。
 * to：點下去要去的路線頁（router.push）；sub：第二行文字（起訖或「往 ○○」）
 */
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import V3Icon from '@/components/V3Icon.vue'
import { useBusStore } from '@/stores/bus'

const props = defineProps({
  name: { type: String, required: true },
  scope: { type: String, default: '' },
  sub: { type: String, default: '' },
  note: { type: String, default: '' },
  // 沒給 to（起訖選站清單外層已是按鈕）時不是連結
  to: { type: [String, Object], default: null },
  current: { type: Boolean, default: false },
  // 路線名下方的小字第二名稱（非中文介面的路線搜尋結果放中文名，日文介面放英文名）；altMark：要在 alt 裡標亮的字（搜尋字串）
  alt: { type: String, default: '' },
  altMark: { type: String, default: '' },
  // 右邊的公車動態（站牌頁：預估到站分鐘或狀態）；rtClass：is-min／is-soon／is-status
  rt: { type: String, default: '' },
  rtClass: { type: String, default: '' },
})
const bus = useBusStore()
const scopeText = computed(() => bus.scopeLabel(props.scope))
/** alt 拆成 [前, 相符, 後]，相符部分標亮 */
const altParts = computed(() => {
  const a = props.alt
  const q = (props.altMark || '').replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()
  const i = q ? a.replace(/臺/g, '台').toLowerCase().indexOf(q) : -1
  return i < 0 ? [a, '', ''] : [a.slice(0, i), a.slice(i, i + q.length), a.slice(i + q.length)]
})
</script>

<template>
  <component :is="to ? RouterLink : 'span'" :to="to || undefined" class="bus-row" :class="{ 'is-current': current }" :aria-current="current ? 'true' : undefined">
    <span class="bus-row__name" :class="{ 'is-long': name.length > 5 }">
      {{ name }}
      <span v-if="alt" class="bus-row__alt">{{ altParts[0] }}<mark v-if="altParts[1]">{{ altParts[1] }}</mark>{{ altParts[2] }}</span>
    </span>
    <span class="bus-row__body">
      <span v-if="sub" class="bus-row__sub">{{ sub }}</span>
      <span class="bus-row__meta">
        <span v-if="scopeText" class="bus-tag" :class="{ 'is-thb': scope === 'THB' }">{{ scopeText }}</span>
        <span v-if="note" class="bus-row__note">{{ note }}</span>
      </span>
    </span>
    <span v-if="rt" class="bus-row__rt" :class="rtClass">{{ rt }}</span>
    <V3Icon name="chevr" :size="16" class="bus-row__go" />
  </component>
</template>
