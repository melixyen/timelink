<script setup>
/**
 * 街道地圖（全站共用）：載入、畫圖、點選、小視窗、失敗時的退路都在這裡，要畫什麼由各功能用 props 給；底下是哪一家地圖見 maps/index.js。
 * 整頁滑出的地圖用 MapWindow.vue（裡面就是這個元件）；要放在頁面中間就直接用這個，外層給高度
 *
 * 插槽
 *   預設            壓在地圖上的東西（按鈕、狀態列），自己定位
 *   popup           點標記後小視窗的內容，參數 marker＝點的那一項；沒有給就不開小視窗
 *   failed          地圖載不出來時取代地圖，參數 reason
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useSlots, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { provider } from '@/maps'
import { createLayer } from '@/maps/layer'

const props = defineProps({
  /** 報讀軟體唸的名稱 */
  label: { type: String, default: '' },
  /** 顯示中。藏起來時地圖原封不動留著；第一次顯示才建 */
  visible: { type: Boolean, default: true },
  /** 一開始停在哪裡（還沒有 focus 時） */
  center: { type: Object, default: () => ({ lat: 23.7, lng: 121 }) },
  zoom: { type: Number, default: 8 },
  /** [{ id, lat, lng, title, z, mark, fixed }]：mark 見 maps/marks.js，fixed＝不能點；多帶的欄位會原樣交給 pick 與 popup */
  markers: { type: Array, default: () => [] },
  /** [{ id, points, color, width, opacity }] */
  lines: { type: Array, default: () => [] },
  /** [{ id, lat, lng, r, color }] */
  circles: { type: Array, default: () => [] },
  /** 要看的地方：{ lat, lng, zoom } 或 { points, padding, maxZoom }。給一個新的就移過去 */
  focus: { type: Object, default: null },
  /** 這張地圖的識別；和 view.key 一樣時，打開就還原上次的位置與縮放、不看 focus。空字串＝不記 */
  viewKey: { type: String, default: '' },
  /** v-model:view：上次的位置與縮放 { key, lat, lng, zoom } */
  view: { type: Object, default: null },
})
const emit = defineEmits([
  'ready', // 地圖好了
  'tap', // 點地圖空白的地方：{ lat, lng }
  'pick', // 點標記：markers 的那一項
  'zoom', // 縮放級數變了
  'update:view',
])
/** v-model:state：loading｜ready｜failed */
const state = defineModel('state', { type: String, default: 'loading' })
const slots = useSlots()
const { t, locale } = useI18n()

const el = ref(null)
const reason = ref('')
let map = null
let layers = null
let built = false

// 小視窗：內容用 Vue 畫在 box 裡，再把 box 交給地圖
const box = document.createElement('div')
box.className = 'map-pop'
const opened = ref(null) // { id, n }，n 每點一次加一：同一個標記再點一次也重畫
const openedMarker = computed(() => opened.value && props.markers.find((m) => m.id === opened.value.id))
let taps = 0

async function onMarker(id) {
  emit('pick', props.markers.find((m) => m.id === id))
  if (!slots.popup) return
  const n = ++taps
  opened.value = { id, n }
  await nextTick()
  if (map && opened.value?.n === n) map.popup(box, layers.markers.get(id))
}
function closePopup() {
  opened.value = null
  map?.closePopup()
}

function draw() {
  if (!map) return
  layers.lines.sync(props.lines)
  layers.circles.sync(props.circles)
  if (layers.markers.sync(props.markers)) closePopup()
}
function move() {
  const f = props.focus
  if (!map || !f) return
  if (f.points) map.fit(f.points, f)
  else map.setView(f)
}

function fail(why) {
  reason.value = why
  state.value = 'failed'
  destroy()
}
function destroy() {
  map?.destroy()
  map = layers = null
}
async function build() {
  built = true
  try {
    await provider.load(locale.value)
    // 載入時已經關掉，或金鑰被拒
    if (!el.value) return
    map = provider.create(el.value, {
      center: props.center,
      zoom: props.zoom,
      onTap: (p) => emit('tap', p),
      onZoom: (z) => emit('zoom', z),
      onIdle: (v) => props.viewKey && emit('update:view', { key: props.viewKey, ...v }),
    })
    layers = {
      lines: createLayer((x) => map.line(x)),
      circles: createLayer((x) => map.circle(x)),
      markers: createLayer(
        (m) => map.marker(m, m.fixed ? undefined : () => onMarker(m.id)),
        ({ lat, lng, title, z, mark }) => [lat, lng, title, z, mark],
      ),
    }
    state.value = 'ready'
    emit('zoom', props.zoom)
    draw()
    if (props.viewKey && props.view?.key === props.viewKey) map.setView(props.view)
    else move()
    emit('ready')
  } catch (e) {
    console.error('[map]', e)
    fail(String(e?.message || e || 'error'))
  }
}

watch(() => [props.markers, props.lines, props.circles], draw)
watch(() => props.focus, move)
watch(
  () => props.visible,
  (v) => {
    if (!v) return
    if (built) nextTick(() => map?.resize())
    else build()
  },
)
state.value = 'loading'
onMounted(() => props.visible && build())
const offFail = provider.onFail(fail)
onBeforeUnmount(() => {
  offFail()
  destroy()
})
</script>

<template>
  <div class="map-view" :class="{ 'is-failed': state === 'failed' }">
    <slot v-if="state === 'failed'" name="failed" :reason="reason" />
    <template v-else>
      <div ref="el" class="map-view__el" role="application" :aria-label="label" />
      <train-spinner v-if="state === 'loading'" class="map-view__spin" :text="t('common.loading')" />
    </template>
    <slot :state="state" />
    <Teleport :to="box">
      <slot v-if="openedMarker" :key="opened.n" name="popup" :marker="openedMarker" />
    </Teleport>
  </div>
</template>

<style scoped>
.map-view {
  position: relative;
  min-width: 0;
}
.map-view.is-failed {
  overflow-y: auto;
}
.map-view__el {
  position: absolute;
  inset: 0;
  isolation: isolate; /* 地圖自己的按鈕疊放順序很高，不能蓋過壓在地圖上的插槽 */
  background: var(--v3-bg);
}
.map-view__spin {
  position: absolute;
  top: 40%;
  left: 50%;
  transform: translate(-50%, -50%);
}
</style>

<style>
/* 地圖自己畫的元素，scoped 選不到。小視窗的底是地圖的（白色），字與按鈕在這裡統一 */
.map-pop {
  display: grid;
  gap: 4px;
  min-width: 150px;
  font: 13px/1.4 system-ui, sans-serif;
  color: #1f2a3d;
}
.map-pop b {
  font-size: 15px;
}
.map-pop small {
  color: #6b7a90;
}
.map-pop button {
  margin-top: 4px;
  appearance: none;
  border: 0;
  border-radius: 8px;
  background: #0f52ad;
  color: #fff;
  font: inherit;
  font-weight: 700;
  padding: 7px 10px;
  cursor: pointer;
}
.map-pop a {
  color: #0f52ad;
  font-size: 12.5px;
}
/* 直接壓在地圖上的站名：白色描邊 */
.map-halo {
  text-shadow: 0 0 2px #fff, 0 0 2px #fff, 0 0 3px #fff, 0 0 4px #fff;
}
</style>
