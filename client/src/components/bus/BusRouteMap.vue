<script setup>
/**
 * 路線地圖（整頁滑出，共用的 MapWindow）：把這條路線的所有站牌畫在地圖上，站與站之間連線。
 * 參考 railtime 的 busp.html：標記是「站序. 站名」的深色標籤（下緣有尖角指向站牌位置），返程用另一個顏色。
 * - 預設只畫目前的方向（子路線／變體），可切換成去回程都畫
 * - 縮小到 15 級以下標籤會擠在一起，改成小圓點；起訖站與高亮站一律顯示標籤
 * - 高亮站（從站牌頁過來的 hl）放大、黃底，地圖先以它為中心；沒有時縮放到看得到全部站牌
 * - 點標記出現小視窗：站名、站序、看這站經過的路線（關掉地圖、進站牌頁）、在地圖網站開啟
 * - 地圖載不出來時，退回每站一個外部連結的清單
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import MapFallback from '@/components/map/MapFallback.vue'
import MapWindow from '@/components/map/MapWindow.vue'
import { mapUrl, provider } from '@/maps'
import { TAG, dotMark, tagMark } from '@/maps/marks'
import { useBusStore } from '@/stores/bus'

const props = defineProps({
  /** 地圖存在（false 時銷毀） */
  alive: { type: Boolean, default: false },
  /** 顯示中；進站牌頁時 alive 但不 visible，地圖原封不動藏著 */
  visible: { type: Boolean, default: false },
  /** 去回程都看（網址 mapAll=1，由路線頁管） */
  all: { type: Boolean, default: false },
  title: { type: String, default: '' },
  /** [{ dir, label, stops: [{ uid, name, seq, lat, lon }] }]；第一個是目前的方向 */
  groups: { type: Array, default: () => [] },
  hl: { type: String, default: '' },
  /** 這張地圖的識別（路線＋子路線＋變體）：從站牌頁回來時，同一張地圖還原縮放與中心點 */
  viewKey: { type: String, default: '' },
})
const emit = defineEmits(['close', 'stop', 'update:all'])
const { t } = useI18n()
const bus = useBusStore()

function setAll(v) {
  if (v !== props.all) emit('update:all', v)
}

const COLORS = ['#1767d1', '#c0392b']
const TAG_ZOOM = 15
const near = ref(false)

const drawn = computed(() =>
  (props.all ? props.groups : props.groups.slice(0, 1)).map((g, gi) => ({
    ...g,
    color: COLORS[gi % COLORS.length],
    stops: g.stops.filter((s) => Number.isFinite(s.lat) && Number.isFinite(s.lon)),
  })),
)
const stops = computed(() =>
  drawn.value.flatMap((g, gi) =>
    g.stops.map((s, i) => ({
      ...s,
      id: `${g.dir}-${s.seq}-${s.uid}`,
      lng: s.lon,
      label: g.label,
      color: g.color,
      isHl: gi === 0 && s.uid === props.hl,
      isEnd: i === 0 || i === g.stops.length - 1,
      z: gi === 0 ? 150 : 100,
    })),
  ),
)
const markers = computed(() =>
  stops.value.map((s) => {
    const text = `${s.seq}. ${s.name}`
    const tag = s.isHl ? TAG.on : { ...TAG.city, fill: s.color }
    return { ...s, title: text, z: s.isHl ? 1000 : s.isEnd ? 500 : s.z, mark: near.value || s.isHl || s.isEnd ? tagMark(text, tag) : dotMark(s.color) }
  }),
)
const lines = computed(() =>
  drawn.value
    .filter((g) => g.stops.length)
    .map((g) => ({ id: g.dir, points: g.stops.map((s) => ({ lat: s.lat, lng: s.lon })), color: g.color, width: 4, opacity: 0.75 })),
)
const focus = computed(() => {
  const hl = stops.value.filter((s) => s.isHl).pop()
  if (hl) return { lat: hl.lat, lng: hl.lng, zoom: 16 }
  return stops.value.length ? { points: stops.value.map(({ lat, lng }) => ({ lat, lng })), padding: 40 } : null
})
const links = computed(() =>
  (drawn.value[0]?.stops || []).map((s) => ({ id: `${s.uid}-${s.seq}`, name: `${s.seq}. ${s.name}`, lat: s.lat, lng: s.lon, current: s.uid === props.hl })),
)
</script>

<template>
  <MapWindow
    v-model:view="bus.home.routeView"
    :alive="alive"
    :visible="visible"
    :title="title || t('bus.map.title')"
    :markers="markers"
    :lines="lines"
    :focus="focus"
    :view-key="`${viewKey}|${all ? 1 : 0}`"
    @zoom="near = $event >= TAG_ZOOM"
    @close="emit('close')"
  >
    <template #bar="{ state }">
      <template v-if="groups.length > 1 && state !== 'failed'">
        <div class="v3-seg" role="radiogroup" :aria-label="t('bus.direction')">
          <button type="button" role="radio" :class="{ 'is-on': !all }" :aria-checked="!all ? 'true' : 'false'" @click="setAll(false)">
            {{ groups[0].label }}
          </button>
          <button type="button" role="radio" :class="{ 'is-on': all }" :aria-checked="all ? 'true' : 'false'" @click="setAll(true)">
            {{ t('bus.map.both') }}
          </button>
        </div>
        <p v-if="all" class="bus-rm__legend">
          <span v-for="g in drawn" :key="g.dir"><i :style="{ background: g.color }" />{{ g.label }}</span>
        </p>
      </template>
    </template>
    <template #popup="{ marker: s }">
      <b>{{ s.name }}</b>
      <small>{{ s.label }} · {{ t('bus.map.seq', { n: s.seq }) }}</small>
      <!-- 直接進站牌頁（push）；地圖這一筆留在瀏覽紀錄裡，上一頁會回到地圖 -->
      <button type="button" @click="emit('stop', s.uid)">{{ t('bus.map.stopRoutes') }}</button>
      <a :href="mapUrl(s.lat, s.lng)" target="_blank" rel="noopener">{{ t('bus.map.open', { map: t(provider.nameKey) }) }}</a>
    </template>
    <template #failed="{ reason }"><MapFallback :reason="reason" :points="links" /></template>
  </MapWindow>
</template>

<style scoped>
.bus-rm__legend {
  margin: -2px 0 0;
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  font-size: 12.5px;
  color: var(--v3-text-2);
}
.bus-rm__legend i {
  display: inline-block;
  width: 18px;
  height: 4px;
  border-radius: 2px;
  margin-right: 5px;
  vertical-align: middle;
}
</style>
