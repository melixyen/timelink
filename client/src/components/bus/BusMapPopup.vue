<script setup>
/**
 * 地圖（不記 history 的 popup，開發指引 bus_d2 §10）。
 * 目前沒有 Google Maps 金鑰：每個點都用「在 Google 地圖開啟」外連（https://www.google.com/maps?q=緯度,經度，免金鑰）。
 * 之後在 client/.env 設 VITE_GOOGLE_MAPS_KEY（限制 referrer）時，再在這裡延遲載入 Maps JavaScript API 畫折線與站點；
 * 開首頁不載入任何地圖程式
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Sheet from '@/components/V3Sheet.vue'
import BusIcon from '@/components/bus/BusIcon.vue'

// 預留：有金鑰時改成內嵌地圖（目前不使用）
// eslint-disable-next-line no-unused-vars
const MAPS_KEY = import.meta.env.VITE_GOOGLE_MAPS_KEY || ''

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  title: { type: String, default: '' },
  /** [{ key, name, note, lat, lon, current }] */
  points: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const open = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
})
const list = computed(() => props.points.filter((p) => Number.isFinite(p.lat) && Number.isFinite(p.lon)))
const gmap = (p) => `https://www.google.com/maps?q=${p.lat.toFixed(5)},${p.lon.toFixed(5)}`
</script>

<template>
  <V3Sheet v-model="open" from="bottom" :title="title || t('bus.map.title')">
    <div class="bus-pop">
      <p class="bus-map__hint">{{ t('bus.map.hint') }}</p>
      <p v-if="!list.length" class="bus-msg">{{ t('bus.map.none') }}</p>
      <ol v-else class="bus-map__list">
        <li v-for="p in list" :key="p.key" :class="{ 'is-current': p.current }">
          <a :href="gmap(p)" target="_blank" rel="noopener" class="bus-map__a">
            <BusIcon name="pin" :size="18" class="bus-map__pin" />
            <span class="bus-map__t">
              <b>{{ p.name }}</b>
              <small v-if="p.note">{{ p.note }}</small>
            </span>
            <BusIcon name="ext" :size="14" class="bus-map__ext" />
            <span class="sr-only">{{ t('bus.map.open') }}</span>
          </a>
        </li>
      </ol>
    </div>
  </V3Sheet>
</template>

<style scoped>
.bus-map__hint {
  margin: 0;
  font-size: 12.5px;
  color: var(--v3-text-3);
}
.bus-map__list {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: min(60vh, 520px);
  overflow-y: auto;
  border: 1px solid var(--v3-line-3);
  border-radius: 10px;
}
.bus-map__list li + li {
  border-top: 1px solid var(--v3-line-3);
}
.bus-map__list li.is-current {
  background: #fff7df;
}
.bus-map__a {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 9px 12px;
  color: inherit;
  text-decoration: none;
}
.bus-map__a:hover {
  background: #f6f9fd;
}
.bus-map__pin {
  flex: none;
  color: #d1342f;
}
.bus-map__t {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}
.bus-map__t b {
  font-size: 14.5px;
}
.bus-map__t small {
  font-size: 12px;
  color: var(--v3-text-3);
}
.bus-map__ext {
  flex: none;
  color: var(--v3-text-3);
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
</style>
