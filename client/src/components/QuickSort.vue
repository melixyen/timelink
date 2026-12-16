<script setup>
/**
 * 查詢結果的快速排序切換：只在本次查詢結果前端重新排序，不再打 API。放在 ResultOverview 底下，路由圖表與路徑共用。
 *
 * 排序小圖示代替標題；「預設」回到原本的順序，其餘依後端給的三個代表方案（Fastest／ShortestTime／FewestTransfers）
 * 與票價（Cheapest：分段票價合計 Fare.Total 由低到高；後端標 Cheapest 的是代表方案）切換，
 * 再按同一個按鈕也會取消排序。按鈕用簡短輕鬆的字（diagram.sort.*，預設／最早到／時間短／懶得轉／最便宜），避免多語系撐寬；
 * 滑鼠移上去（title）顯示完整名稱。
 * 中文、日文以外的語系，路由圖表欄底的標籤是圖示（BadgeIcon），按鈕字前面也畫同樣的色塊圖示，當圖例。
 * 抵達時刻模式（by=arr）的 Fastest 是「最晚出發」（後端的代表方案也是最晚出發的那班）。
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import BadgeIcon from '@/components/BadgeIcon.vue'

const props = defineProps({
  modelValue: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
  by: { type: String, default: 'dep' },
})

const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const modes = computed(() => [
  {
    value: 'Fastest',
    labelKey: props.by === 'arr' ? 'search.quickSort.latest' : 'journey.tag.Fastest',
    shortKey: props.by === 'arr' ? 'diagram.sort.latest' : 'diagram.sort.Fastest',
    icon: props.by === 'arr' ? 'latest' : 'Fastest',
  },
  { value: 'ShortestTime', labelKey: 'journey.tag.ShortestTime', shortKey: 'diagram.sort.ShortestTime' },
  { value: 'FewestTransfers', labelKey: 'journey.tag.FewestTransfers', shortKey: 'diagram.sort.FewestTransfers' },
  { value: 'Cheapest', labelKey: 'search.quickSort.cheapest', shortKey: 'diagram.sort.Cheapest' },
])

/** 路由圖表的標籤用圖示（縮寫是英文字母）時，按鈕也畫圖示 */
const useIcons = computed(() => /^[\x00-\x7f]+$/.test(t('diagram.badge.Fastest')))

function pick(value) {
  emit('update:modelValue', props.modelValue === value ? '' : value)
}
</script>

<template>
  <div class="quick-sort" :class="{ 'has-icons': useIcons }" role="group" :aria-label="t('search.quickSort.title')">
    <span class="quick-sort-icon" :title="t('search.quickSort.title')">
      <train-icon name="sort" :size="16" />
    </span>
    <div class="quick-sort-scroll">
      <train-button-group>
        <train-button
          size="small"
          :type="!props.modelValue ? 'primary' : 'default'"
          :active="!props.modelValue"
          :disabled="props.disabled"
          @click="emit('update:modelValue', '')"
        >
          {{ t('diagram.sort.default') }}
        </train-button>
        <train-button
          v-for="m in modes"
          :key="m.value"
          size="small"
          :type="props.modelValue === m.value ? 'primary' : 'default'"
          :active="props.modelValue === m.value"
          :disabled="props.disabled"
          :title="t(m.labelKey)"
          @click="pick(m.value)"
        >
          <span v-if="useIcons" class="quick-sort-badge" :class="`quick-sort-badge--${m.value}`"
            ><BadgeIcon :name="m.icon || m.value" :size="9"
          /></span>{{ t(m.shortKey) }}
        </train-button>
      </train-button-group>
    </div>
  </div>
</template>
