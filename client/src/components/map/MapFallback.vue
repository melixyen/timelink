<script setup>
/** 地圖載不出來時（MapView 的 failed 插槽）：每個地點一個「在○○地圖開啟」的外部連結 */
import { useI18n } from 'vue-i18n'
import BusIcon from '@/components/bus/BusIcon.vue'
import { mapUrl, provider } from '@/maps'

defineProps({
  reason: { type: String, default: '' },
  /** [{ id, name, note, lat, lng, current }] */
  points: { type: Array, default: () => [] },
})
const { t } = useI18n()
</script>

<template>
  <div class="map-fail">
    <p class="bus-msg">
      {{ t('bus.map.failed', { map: t(provider.nameKey) }) }}
      <small class="map-fail__why">（{{ reason }}）</small>
    </p>
    <p v-if="!points.length" class="bus-msg">{{ t('bus.map.none') }}</p>
    <ol v-else class="map-fail__list">
      <li v-for="p in points" :key="p.id" :class="{ 'is-current': p.current }">
        <a :href="mapUrl(p.lat, p.lng)" target="_blank" rel="noopener">
          <BusIcon name="pin" :size="16" class="map-fail__pin" />
          <span>{{ p.name }}<small v-if="p.note">{{ p.note }}</small></span>
          <BusIcon name="ext" :size="14" />
        </a>
      </li>
    </ol>
  </div>
</template>

<style scoped>
.map-fail {
  padding: 0 12px 16px;
  display: grid;
  gap: 10px;
}
.map-fail__list {
  list-style: none;
  margin: 0;
  padding: 0;
  border: 1px solid var(--v3-line-3);
  border-radius: 10px;
}
.map-fail__list li + li {
  border-top: 1px solid var(--v3-line-3);
}
.map-fail__list li.is-current {
  background: #fff7df;
}
.map-fail__list a {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 12px;
  color: inherit;
  text-decoration: none;
  font-size: 14.5px;
}
.map-fail__list a span {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}
.map-fail__list small {
  margin-left: 6px;
  color: var(--v3-text-3);
  font-size: 12px;
}
.map-fail__why {
  color: var(--v3-text-3);
  font-size: 11.5px;
}
.map-fail__pin {
  flex: none;
  color: #d1342f;
}
</style>
