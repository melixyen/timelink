<script setup>
/**
 * 站牌頁地圖（整頁滑出，共用的 MapWindow；網址帶 map=1，由站牌頁管）。
 * Melix 2026-12-23：看站牌的地圖就是專注看這支站牌的位置，不要畫其他站位 —— 所以只畫這個站位自己的站牌，不打 nearby。
 * - 同一座標的站牌合成一個標記（utils/busStopMap.js groupStopPoles）；標籤是「往 X」，還有其他去向時加「+n」，只有終點時寫「終點站」
 * - 公路客運（THB）的標記用暗紅色，市區公車深藍（同地圖選站）；站位有好幾個位置時，點進來的那支站牌所在的位置黃底
 * - 點標記：這個位置有幾個站牌、依去向列出經過的路線、在地圖網站開啟
 * - 視野自動框住全部位置；只有一個位置時以它為中心放大。中心與縮放記在 store（bus.home.stopView），
 *   重新打開同一個站位的地圖（例如上一頁回到 map=1 的網址）時還原
 * - 地圖載不出來時，退回每個位置一個外部連結的清單
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import MapFallback from '@/components/map/MapFallback.vue'
import MapWindow from '@/components/map/MapWindow.vue'
import { mapUrl, provider } from '@/maps'
import { TAG, tagMark } from '@/maps/marks'
import { busName, useBusStore } from '@/stores/bus'
import { groupStopPoles, stopTagParts } from '@/utils/busStopMap'

const props = defineProps({
  /** 地圖存在、顯示中（站牌頁沒有 KeepAlive，兩者相同） */
  alive: { type: Boolean, default: false },
  title: { type: String, default: '' },
  /** public_bus_stop/station 的 Stops */
  poles: { type: Array, default: () => [] },
  /** 點進來的 StopUID */
  current: { type: String, default: '' },
  /** 站位所屬範圍（THB 用暗紅色） */
  scope: { type: String, default: '' },
  /** 這張地圖的識別（站位）：重新打開同一張時還原縮放與中心點 */
  viewKey: { type: String, default: '' },
})
const emit = defineEmits(['close'])
const { t } = useI18n()
const bus = useBusStore()

const groups = computed(() => groupStopPoles(props.poles, { nameOf: busName, current: props.current }))
const summary = computed(() => {
  const n = props.poles.length
  const m = groups.value.length
  if (n <= 1 || !m) return ''
  return m === 1 ? t('bus.map.stopOnePlace', { n }) : t('bus.map.stopPlaces', { n, m })
})

function tagText(g) {
  const p = stopTagParts(g)
  if (p.head) return t('bus.toward', { name: p.head }) + (p.more ? ` +${p.more}` : '')
  if (p.terminal) return t('bus.map.terminal')
  return busName(props.poles.find((x) => g.uids.includes(x.StopUID))?.StopName) || g.uids[0]
}
function headText(h) {
  return h.terminal ? t('bus.terminal') : h.name ? t('bus.toward', { name: h.name }) : t('bus.noRoutes')
}

const markers = computed(() =>
  groups.value.map((g, i) => {
    // 有好幾個位置時才標出點進來的那支（全部同一位置時標了也沒意義）
    const on = groups.value.length > 1 && g.current
    const text = tagText(g)
    return { ...g, id: g.key, lng: g.lon, title: text, z: on ? 1000 : 500 - i, on, mark: tagMark(text, on ? TAG.on : props.scope === 'THB' ? TAG.intercity : TAG.city) }
  }),
)
const focus = computed(() => {
  const points = groups.value.map((g) => ({ lat: g.lat, lng: g.lon }))
  if (points.length < 2) return points.length ? { ...points[0], zoom: 18 } : null
  // 站牌就在對街時會放到很大，限制在 19 級
  return { points, padding: 60, maxZoom: 19 }
})
const links = computed(() =>
  markers.value.map((m) => ({ id: m.id, name: m.title, note: m.uids.length > 1 ? t('bus.poles', { n: m.uids.length }) : '', lat: m.lat, lng: m.lng, current: m.on })),
)
</script>

<template>
  <MapWindow
    v-model:view="bus.home.stopView"
    :alive="alive"
    :title="title || t('bus.map.title')"
    :markers="markers"
    :focus="focus"
    :view-key="viewKey"
    @close="emit('close')"
  >
    <template #bar="{ state }">
      <p v-if="summary && state !== 'failed'" class="bus-sm__sum">{{ summary }}</p>
    </template>
    <template #popup="{ marker: g }">
      <div class="bus-sm__pop">
        <b>{{ title }}</b>
        <small v-if="g.uids.length > 1">{{ t('bus.poles', { n: g.uids.length }) }}</small>
        <ul v-if="g.heads.length">
          <li v-for="(h, i) in g.heads" :key="i">
            <b>{{ headText(h) }}</b>
            <span>{{ h.routes.join('、') }}</span>
          </li>
        </ul>
        <a :href="mapUrl(g.lat, g.lng)" target="_blank" rel="noopener">{{ t('bus.map.open', { map: t(provider.nameKey) }) }}</a>
      </div>
    </template>
    <template #failed="{ reason }"><MapFallback :reason="reason" :points="links" /></template>
  </MapWindow>
</template>

<style scoped>
.bus-sm__sum {
  margin: 0;
  font-size: 12.5px;
  color: var(--v3-text-2);
}
/* 小視窗：依去向列路線；站牌多時捲動 */
.bus-sm__pop {
  display: grid;
  gap: 4px;
  max-width: min(280px, 72vw);
}
.bus-sm__pop ul {
  list-style: none;
  margin: 2px 0;
  padding: 0;
  max-height: min(240px, 40vh);
  overflow-y: auto;
  display: grid;
  gap: 5px;
}
.bus-sm__pop li {
  display: grid;
  gap: 1px;
  overflow-wrap: anywhere;
}
.bus-sm__pop li b {
  font-size: inherit;
}
.bus-sm__pop span {
  color: #44536a;
  font-size: 12.5px;
}
</style>
