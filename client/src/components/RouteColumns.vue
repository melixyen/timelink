<script setup>
/**
 * 路徑清單（直式）：每條路徑一欄，由左到右排，欄頂是勾選框；欄身是 RouteStrip，只靠路由代碼畫。
 * 不依賴查詢狀態（store），可以單獨使用：
 *
 * Props:
 *   routes       [{ key, code }]：key 是勾選用的識別（查詢頁用路由代碼），code 是路由代碼
 *   hidden       Set：被勾掉（不顯示）的 key
 *   stationName、lineColor、lineLabel、lineName：傳給 RouteStrip 的名稱、顏色查詢（不給就顯示代碼本身）
 *   variant      捷運路線怎麼標：badge（代號）、side（代號＋繞著線段轉的完整路線名稱）
 *   motion       side 的名稱要不要轉：auto（會轉，系統設定減少動態效果時靜態）、static（一律靜態）
 *   quick        路徑多於 4 條時顯示「只看最快 1～3 條」快速切換（查詢頁用；demo 可關掉）
 * Emits:
 *   toggle(key)  勾選或勾掉一條
 *   fastest(n)   只看最快 n 條
 *
 * 欄寬固定（RouteStrip：只有代號 56px；有路線名稱 64px，同路由圖表），超出畫面時左右捲動（手機、桌機相同，同路由圖表）
 */
import { useI18n } from 'vue-i18n'
import RouteStrip from '@/components/RouteStrip.vue'

defineProps({
  routes: { type: Array, default: () => [] },
  hidden: { type: Object, default: () => new Set() },
  stationName: { type: Function, default: null },
  lineColor: { type: Function, default: null },
  lineLabel: { type: Function, default: null },
  lineName: { type: Function, default: null },
  /** 捷運路線怎麼標（見 RouteStrip）：badge、side */
  variant: { type: String, default: 'badge' },
  motion: { type: String, default: 'auto' },
  quick: { type: Boolean, default: true },
})

const emit = defineEmits(['toggle', 'fastest'])
const { t } = useI18n()
</script>

<template>
  <div class="route-columns">
    <div v-if="quick && routes.length > 4" class="route-columns__head">
      <train-button-group>
        <train-button v-for="n in 3" :key="n" size="small" @click="emit('fastest', n)">{{ n }}</train-button>
      </train-button-group>
      <span class="quick-hint">{{ t('route.quickHint') }}</span>
    </div>
    <div class="route-columns__scroll">
      <train-checkbox
        v-for="r in routes"
        :key="r.key"
        class="route-columns__col"
        :class="{ 'is-off': hidden.has(r.key) }"
        :model-value="!hidden.has(r.key)"
        @update:model-value="emit('toggle', r.key)"
      >
        <RouteStrip
          :code="r.code"
          :station-name="stationName"
          :line-color="lineColor"
          :line-label="lineLabel"
          :line-name="lineName"
          :variant="variant"
          :motion="motion"
        />
      </train-checkbox>
    </div>
  </div>
</template>
