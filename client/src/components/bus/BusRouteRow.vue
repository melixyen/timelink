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
  to: { type: [String, Object], required: true },
  current: { type: Boolean, default: false },
})
const bus = useBusStore()
const scopeText = computed(() => bus.scopeLabel(props.scope))
</script>

<template>
  <RouterLink :to="to" class="bus-row" :class="{ 'is-current': current }" :aria-current="current ? 'true' : undefined">
    <span class="bus-row__name" :class="{ 'is-long': name.length > 5 }">{{ name }}</span>
    <span class="bus-row__body">
      <span v-if="sub" class="bus-row__sub">{{ sub }}</span>
      <span class="bus-row__meta">
        <span v-if="scopeText" class="bus-tag" :class="{ 'is-thb': scope === 'THB' }">{{ scopeText }}</span>
        <span v-if="note" class="bus-row__note">{{ note }}</span>
      </span>
    </span>
    <V3Icon name="chevr" :size="16" class="bus-row__go" />
  </RouterLink>
</template>
