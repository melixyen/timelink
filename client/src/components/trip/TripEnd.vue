<script setup>
/**
 * 完整動線的起點或終點輸入框：打字後在下面列出符合的車站與站牌，也可以選目前位置；不選、直接打完也能查（stores/trip.js 送出時再認）。
 * 車站在本地找（找不到才問後端，支援拼音），站牌問後端
 */
import { computed, onBeforeUnmount, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { formatPosition, systemPrefix } from '@/ai/resolve'
import { busName, sortStopGroups, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicStationStore } from '@/stores/publicStation'
import { hasTransport } from '@/stores/transports'
import { emptyEnd } from '@/stores/trip'
import { nameOf } from '@/utils/format'

const props = defineProps({ label: { type: String, required: true } })
const end = defineModel({ type: Object, required: true })
const { t } = useI18n()
const info = usePublicInfoStore()
const stations = usePublicStationStore()
const bus = useBusStore()
const listId = useId()

const STATIONS = 6
const STOPS = 6
const open = ref(false)
const at = ref(-1)
/** 這次點進來以後打過字：還沒打字時清單只有「目前位置」 */
const typed = ref(false)
const rail = ref([])
const stops = ref([])
const message = ref('')
const locating = ref(false)
const input = ref(null)
let timer = null
let seq = 0

const options = computed(() => [
  ...(typed.value ? [] : [{ key: 'here', icon: 'locate', name: locating.value ? t('bus.board.locating') : t('bus.od.here'), pick: useHere }]),
  ...rail.value.map((s) => ({ key: s.StationUID, icon: 'train', name: nameOf(s.StationName), sub: info.systemName(s.System), pick: () => choose({ text: nameOf(s.StationName), station: s.StationUID }) })),
  ...stops.value.map((g) => ({ key: `${g.StationName.Zh_tw}|${g.Scope}`, icon: 'bus', name: busName(g.StationName), sub: bus.scopeLabel(g.City || g.Scope), pick: () => choose({ text: busName(g.StationName), place: g.StationName.Zh_tw, scope: g.City || g.Scope }) })),
])

function choose(x) {
  end.value = { ...emptyEnd(), ...x }
  close()
}
function close() {
  open.value = false
  at.value = -1
  clearTimeout(timer)
  seq += 1
}
function clear() {
  end.value = emptyEnd()
  input.value?.focus()
  restart()
}
function restart() {
  clearTimeout(timer)
  seq += 1
  typed.value = false
  rail.value = []
  stops.value = []
  open.value = true
}
function onFocus(e) {
  restart()
  // 已經有字時整段選起來，直接打就是換一個
  e.target.select()
}
function onInput(e) {
  typed.value = !!e.target.value.trim()
  end.value = { ...emptyEnd(), text: e.target.value }
  message.value = ''
  open.value = true
  at.value = -1
  clearTimeout(timer)
  const q = e.target.value.trim()
  rail.value = findStations(q)
  if (!q) stops.value = []
  const my = ++seq
  if (q) timer = setTimeout(() => find(q, my), 250)
}
/** 前面寫了系統的（「高鐵台中」）先列那個系統的站，再列站名就是這樣寫的 */
function findStations(q) {
  const { codes, rest } = systemPrefix(q)
  const said = rest ? stations.searchLocal(rest, 40).filter((s) => codes.includes(s.System)) : []
  return [...said, ...stations.searchLocal(q, STATIONS).filter((s) => !said.some((x) => x.StationUID === s.StationUID))].slice(0, STATIONS)
}
async function find(q, my) {
  const [far, near] = await Promise.all([
    rail.value.length ? null : stations.searchRemote(q, STATIONS),
    hasTransport('bus') ? bus.searchStops(q.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()).catch(() => null) : null,
  ])
  if (my !== seq) return
  if (far) rail.value = far.map((s) => stations.stationMap.get(s.StationUID)).filter(Boolean)
  // 同一個縣市的同名站牌只列一個：後端會把附近同名的一起算
  const seen = new Set()
  stops.value = sortStopGroups(near?.Groups || []).filter((g) => {
    const key = `${g.StationName?.Zh_tw}|${g.City || g.Scope}`
    return g.StationName?.Zh_tw && !seen.has(key) && seen.add(key)
  }).slice(0, STOPS)
}
function useHere() {
  if (!navigator.geolocation) {
    message.value = t('bus.board.noGps')
    return
  }
  locating.value = true
  message.value = ''
  navigator.geolocation.getCurrentPosition(
    ({ coords }) => {
      locating.value = false
      const [lat, lon] = formatPosition({ lat: coords.latitude, lon: coords.longitude }).split(', ')
      choose({ text: t('bus.od.here'), lat, lon })
    },
    () => {
      locating.value = false
      message.value = t('trip.denied')
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
  )
}
function onKey(e) {
  if (e.isComposing) return
  const n = options.value.length
  if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && n) {
    e.preventDefault()
    open.value = true
    at.value = (at.value + (e.key === 'ArrowDown' ? 1 : -1) + n) % n
  } else if (e.key === 'Enter' && open.value && at.value >= 0) {
    e.preventDefault()
    options.value[at.value].pick()
  } else if (e.key === 'Escape' && open.value) close()
}
onBeforeUnmount(close)
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <div class="trip-end">
    <label class="trip-end__k" :for="`${listId}-in`">{{ props.label }}</label>
    <input
      :id="`${listId}-in`"
      ref="input"
      type="text"
      role="combobox"
      autocomplete="off"
      spellcheck="false"
      enterkeyhint="search"
      :value="end.text"
      :placeholder="t('trip.ph')"
      :aria-expanded="open && options.length ? 'true' : 'false'"
      :aria-controls="`${listId}-list`"
      :aria-activedescendant="at >= 0 ? `${listId}-${at}` : undefined"
      @input="onInput"
      @focus="onFocus"
      @blur="close"
      @keydown="onKey"
    />
    <button v-if="end.text" type="button" class="trip-end__x" :aria-label="t('trip.clear', { name: props.label })" @click="clear"><V3Icon name="close" :size="14" /></button>
    <ul v-show="open && options.length" :id="`${listId}-list`" class="trip-end__list" role="listbox" :aria-label="props.label" @mousedown.prevent>
      <li v-for="(o, i) in options" :id="`${listId}-${i}`" :key="o.key" role="option" :aria-selected="i === at ? 'true' : 'false'" :class="{ 'is-on': i === at }" @click="o.pick()">
        <V3Icon :name="o.icon" :size="17" /><b>{{ o.name }}</b><small v-if="o.sub">{{ o.sub }}</small>
      </li>
    </ul>
    <p v-if="message" class="trip-end__msg" role="alert">{{ message }}</p>
  </div>
</template>

<style scoped>
.trip-end {
  position: relative;
}
.trip-end__k {
  position: absolute;
  top: 8px;
  left: 14px;
  font-size: 11px;
  color: var(--v3-text-3);
  pointer-events: none;
}
.trip-end input {
  width: 100%;
  box-sizing: border-box;
  padding: 25px 100px 10px 14px;
  border: 0;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 2px 0 var(--v3-line), 0 6px 14px rgba(15, 82, 173, 0.08);
  color: var(--v3-text);
  font: inherit;
  font-size: 19px;
  font-weight: 800;
}
.trip-end input::placeholder {
  color: #7b889b;
  font-size: 16px;
  font-weight: 500;
}
.trip-end input:focus {
  outline: 2.5px solid var(--v3-blue);
}
.trip-end__x {
  position: absolute;
  top: 18px;
  right: 58px;
  width: 32px;
  height: 32px;
  display: grid;
  place-items: center;
  border: 0;
  border-radius: 50%;
  background: none;
  color: var(--v3-text-3);
  cursor: pointer;
}
.trip-end__x:hover {
  background: var(--v3-bg);
}
.trip-end__list {
  position: absolute;
  z-index: 20;
  top: calc(100% + 4px);
  left: 0;
  right: 0;
  max-height: 320px;
  margin: 0;
  padding: 5px;
  overflow-y: auto;
  overscroll-behavior: contain;
  list-style: none;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 0 0 1px var(--v3-line), 0 12px 30px rgba(11, 28, 54, 0.22);
}
.trip-end__list li {
  display: flex;
  align-items: center;
  gap: 9px;
  min-height: 42px;
  padding: 5px 10px;
  border-radius: 8px;
  color: var(--v3-blue-dk);
  cursor: pointer;
}
.trip-end__list li:hover,
.trip-end__list li.is-on {
  background: #e6eefb;
}
.trip-end__list b {
  min-width: 0;
  font-size: 15px;
  color: var(--v3-text);
  overflow-wrap: anywhere;
}
.trip-end__list small {
  flex: none;
  margin-left: auto;
  font-size: 12px;
  color: var(--v3-text-3);
}
.trip-end__msg {
  margin: 6px 4px 0;
  font-size: 13px;
  color: #a33a0c;
}
</style>
