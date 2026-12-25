<script setup>
/**
 * 首頁的起點或終點：一塊站牌，直接在上面打字。
 *   打字 → 下面列出符合的車站與站牌（名稱＋公司、路線或縣市），點一個就「鎖定」：站牌變黃底，查詢用的是它的代碼
 *   沒有點、只打字 → 白底，查詢時由後端用文字比對；查完寫出實際用的是哪裡
 * 下排是其他選法，依選用的交通工具出現：車站清單、路網圖（鐵路）、地圖、目前位置
 */
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import RailwayMapPicker from '@/components/RailwayMapPicker.vue'
import StationSelect from '@/components/StationSelect.vue'
import StationMark from '@/components/trip/StationMark.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useEndSearch } from '@/composables/useEndSearch'
import { busName, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { hasMapsKey } from '@/utils/googleMaps'
import { nameOf, textOn } from '@/utils/format'
import { busKind, markColor, railKind } from '@/utils/stationMark'
import { busStationCode, geoCode, parseEnd } from '@/utils/tripEnd'

const props = defineProps({
  label: { type: String, required: true },
  /** { rail, bus }：選用的交通工具 */
  uses: { type: Object, required: true },
  /** 只有文字時，上次查詢實際用的地方：{ code, name } */
  used: { type: Object, default: null },
})
/** 代碼（空字串＝沒有鎖定）與名稱或打的字 */
const code = defineModel('code', { type: String, default: '' })
const text = defineModel('text', { type: String, default: '' })
const emit = defineEmits(['map'])

const { t } = useI18n()
const info = usePublicInfoStore()
const stations = usePublicStationStore()
const lines = usePublicLineStore()
const bus = useBusStore()
const listId = useId()
const canMap = hasMapsKey()

const found = useEndSearch(() => props.uses)
const input = ref(null)
const open = ref(false)
const at = ref(-1)
/** 正在打的字；沒有在打時顯示鎖定的名稱 */
const typing = ref(null)
const locating = ref(false)
const message = ref('')
const netOpen = ref(false)

const end = computed(() => parseEnd(code.value))
const station = computed(() => (end.value?.kind === 'rail' ? stations.stationMap.get(end.value.uid) : null))
/** 車站資料還沒載入、但已經有網址帶進來的車站：先放骨架，不閃代碼 */
const waiting = computed(() => end.value?.kind === 'rail' && !station.value && !stations.loaded && !stations.error)
const name = computed(() => (end.value?.kind === 'rail' ? (waiting.value ? '' : stations.stationName(end.value.uid)) : text.value || (code.value ? t('trip.point') : '')))
const shown = computed(() => typing.value ?? name.value)

const railSub = (s) => [info.systemName(s.System), (s.Lines || []).map((uid) => lines.lineName(uid)).join('、')].filter(Boolean).join('・')
const railColor = (s) => (['tra', 'thsr'].includes(railKind(s.System)) ? markColor(railKind(s.System)) : lines.lineColor((s.Lines || [])[0]))
const busSub = (g) => [bus.scopeLabel(g.City || g.Scope), t(`trip.kind.${busKind(g.Scope)}`)].join('・')

/** 站牌：徽章、下方細條的說明 */
const plate = computed(() => {
  const e = end.value
  if (e?.kind === 'rail' && station.value) return { badge: station.value.StationID, color: railColor(station.value), strip: railSub(station.value) }
  if (e?.kind === 'stop' || e?.kind === 'station') {
    const scope = e.scope || e.stop.slice(0, 3)
    const kind = busKind(scope)
    return { kind, strip: [t('trip.plate.stop'), scope === 'THB' ? t('trip.kind.intercity') : bus.scopeLabel(scope)].join('・') }
  }
  if (e?.kind === 'geo') return { icon: 'locate', strip: `${e.lat.toFixed(5)}, ${e.lon.toFixed(5)}` }
  return null
})
const strip = computed(() => {
  if (plate.value) return plate.value.strip
  if (!text.value.trim()) return ''
  return props.used ? t('trip.lock.used', { name: props.used.name }) : t('trip.lock.text')
})
/** 查完可以直接鎖定實際用的那個地方 */
const canFix = computed(() => !code.value && !!props.used && !!parseEnd(props.used.code))

const options = computed(() => {
  const q = (typing.value || '').trim()
  if (!q) return []
  return [
    ...found.rail.value.map((s) => ({ key: s.StationUID, kind: railKind(s.System), color: railColor(s), name: nameOf(s.StationName), sub: railSub(s), code: s.StationUID })),
    ...found.stops.value.slice(0, 8).map((g) => ({ key: busStationCode(g), kind: busKind(g.Scope), name: busName(g.StationName), sub: `${busSub(g)}・${t('bus.stopCount', { n: g.StopUIDs.length })}`, code: busStationCode(g) })),
  ]
})

/** 鎖定：代碼＋名稱（車站的名稱跟著語言走，不必記） */
function lock(c, label = '') {
  code.value = c
  text.value = parseEnd(c)?.kind === 'rail' ? '' : label
  message.value = ''
  close()
}
function close() {
  open.value = false
  at.value = -1
  typing.value = null
  found.stop()
}
function clear() {
  code.value = ''
  text.value = ''
  found.clear()
  close()
  input.value?.focus()
}
function onFocus(e) {
  // 整段選起來，直接打就是換一個
  e.target.select()
}
function onInput(e) {
  const v = e.target.value
  typing.value = v
  // 改了字就不再是原本鎖定的那一站
  code.value = ''
  text.value = v
  message.value = ''
  open.value = true
  at.value = -1
  if (v.trim()) found.search(v)
  else found.clear()
}
function onKey(e) {
  if (e.isComposing) return
  const n = options.value.length
  if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && n) {
    e.preventDefault()
    open.value = true
    at.value = at.value < 0 && e.key === 'ArrowUp' ? n - 1 : (at.value + (e.key === 'ArrowDown' ? 1 : -1) + n) % n
  } else if (e.key === 'Enter' && open.value && at.value >= 0) {
    e.preventDefault()
    pick(options.value[at.value])
  } else if (e.key === 'Escape' && open.value) close()
}
const pick = (o) => lock(o.code, o.name)

function useHere() {
  if (!navigator.geolocation) {
    message.value = t('bus.board.noGps')
    return
  }
  locating.value = true
  message.value = ''
  const was = code.value + text.value
  navigator.geolocation.getCurrentPosition(
    ({ coords }) => {
      locating.value = false
      // 等定位時已經改選別的地方：不蓋掉
      if (code.value + text.value !== was) return
      // 取到小數 4 位（約 11 公尺）：找附近的站夠用，又不會把位置記得太細。不記名稱：之後打開時已經不是「目前位置」
      lock(geoCode(coords.latitude.toFixed(4), coords.longitude.toFixed(4)))
    },
    () => {
      locating.value = false
      message.value = t('trip.denied')
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
  )
}
const locked = computed(() => !!code.value)
</script>

<template>
  <div class="tef" :class="{ 'is-locked': locked, 'is-open': open }">
    <div class="tef__plate">
      <label class="tef__k" :for="`${listId}-in`">{{ label }}<span v-if="locked" class="tef__lock">{{ t('trip.lock.on') }}</span></label>
      <div class="tef__main">
        <span v-if="waiting" class="v3-nb is-skel" aria-hidden="true"></span>
        <span v-else-if="plate?.badge" class="v3-nb bc" :style="{ borderColor: plate.color }">{{ plate.badge }}</span>
        <StationMark v-else-if="plate?.kind" :kind="plate.kind" :size="26" />
        <V3Icon v-else-if="plate?.icon" :name="plate.icon" :size="22" class="tef__ic" />
        <input
          :id="`${listId}-in`"
          ref="input"
          type="text"
          role="combobox"
          autocomplete="off"
          spellcheck="false"
          enterkeyhint="search"
          :value="shown"
          :placeholder="waiting ? '…' : t(uses.bus ? 'trip.ph' : 'station.placeholder')"
          :aria-expanded="open && options.length ? 'true' : 'false'"
          :aria-controls="`${listId}-list`"
          :aria-activedescendant="at >= 0 ? `${listId}-${at}` : undefined"
          :aria-describedby="strip ? `${listId}-strip` : undefined"
          @input="onInput"
          @focus="onFocus"
          @blur="close"
          @keydown="onKey"
        />
        <button v-if="shown" type="button" class="tef__x" :aria-label="t('trip.clear', { name: label })" :title="t('trip.clear', { name: label })" @click="clear"><V3Icon name="close" :size="14" /></button>
      </div>
      <button v-if="canFix" :id="`${listId}-strip`" type="button" class="tef__strip is-text is-fix" @click="lock(used.code, used.name)"><span>{{ strip }}</span><b>{{ t('trip.lock.fix') }}</b></button>
      <div v-else :id="`${listId}-strip`" class="tef__strip" :class="{ 'is-text': !locked }">{{ strip || '\u00a0' }}</div>
    </div>
    <div class="tef__drop">
      <ul v-show="open && (typing || '').trim()" :id="`${listId}-list`" class="tef__list" role="listbox" :aria-label="label" @mousedown.prevent>
        <li v-for="(o, i) in options" :id="`${listId}-${i}`" :key="o.key" role="option" :aria-selected="i === at ? 'true' : 'false'" :class="{ 'is-on': i === at }" @click="pick(o)">
          <StationMark :kind="o.kind" :color="o.color" /><b>{{ o.name }}</b><small>{{ o.sub }}</small>
        </li>
        <li v-if="found.searching.value" class="tef__more" role="presentation">{{ t('common.loading') }}</li>
        <li v-else-if="!options.length" class="tef__more" role="presentation">{{ t('trip.lock.none') }}</li>
      </ul>
    </div>

    <div class="tef__by">
      <template v-if="uses.rail">
        <StationSelect :model-value="end?.kind === 'rail' ? code : ''" class="tef__pick" @update:model-value="lock($event)">
          <template #trigger="{ toggle, open: on }">
            <button type="button" class="tef__btn" :class="{ 'is-on': on }" @click="toggle"><V3Icon name="station" :size="15" />{{ t('nav.stations') }}</button>
          </template>
        </StationSelect>
        <button type="button" class="tef__btn" @click="netOpen = true"><V3Icon name="line" :size="15" />{{ t('trip.net') }}</button>
      </template>
      <button v-if="canMap" type="button" class="tef__btn" @click="emit('map')"><V3Icon name="map" :size="15" />{{ t('trip.map.open') }}</button>
      <button type="button" class="tef__btn" :disabled="locating" @click="useHere"><V3Icon name="locate" :size="15" />{{ locating ? t('bus.board.locating') : t('bus.od.here') }}</button>
    </div>
    <p v-if="message" class="tef__msg" role="alert">{{ message }}</p>
    <RailwayMapPicker v-if="uses.rail" v-model="netOpen" :selected="end?.kind === 'rail' ? code : ''" @confirm="lock($event)" />
  </div>
</template>

<style scoped>
.tef {
  position: relative;
  min-width: 0;
}
.tef__plate {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 2px 0 var(--v3-line), 0 6px 14px rgba(15, 82, 173, 0.08);
  transition: background 0.2s, box-shadow 0.2s;
}
.tef.is-locked .tef__plate {
  background: #ffefb8;
}
.tef__plate:hover,
.tef__plate:focus-within {
  box-shadow: 0 0 0 2px var(--v3-blue), 0 6px 14px rgba(15, 82, 173, 0.12);
}
.tef__k {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 56px 0 14px;
  font-size: 11px;
  color: var(--v3-text-3);
}
.tef.is-locked .tef__k {
  color: #6d5200;
}
.tef__lock {
  padding: 0 6px;
  border-radius: 999px;
  background: var(--v3-yellow);
  color: var(--v3-navy);
  font-size: 10px;
  font-weight: 800;
  line-height: 1.6;
}
.tef__main {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 0 60px 4px 14px;
}
.tef__ic {
  flex: none;
  color: var(--v3-blue-dk);
}
.tef__main input {
  flex: 1;
  min-width: 0;
  height: 40px;
  padding: 0;
  border: 0;
  outline: 0;
  background: none;
  color: var(--v3-text);
  font: inherit;
  font-size: 21px;
  font-weight: 900;
  letter-spacing: 0.03em;
  text-overflow: ellipsis;
}
.tef__main input::placeholder {
  color: #7b889a;
  font-size: 16px;
  font-weight: 600;
  letter-spacing: 0;
}
.tef__x {
  flex: none;
  display: grid;
  place-items: center;
  width: 32px;
  height: 32px;
  border: 0;
  border-radius: 50%;
  background: rgba(19, 40, 74, 0.08);
  color: var(--v3-text-2);
  cursor: pointer;
}
.tef__strip {
  padding: 3px 14px;
  background: var(--v3-blue-dk);
  color: #fff;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.tef__strip.is-text {
  background: #dfe6f0;
  color: var(--v3-text-2);
}
/* 整條可以點，右邊的「選定」只是提示 */
.tef__strip.is-fix {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  width: 100%;
  min-height: 32px;
  border: 0;
  font-family: inherit;
  text-align: left;
  cursor: pointer;
}
.tef__strip.is-fix span {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
}
.tef__strip.is-fix b {
  flex: none;
  padding: 1px 9px;
  border-radius: 999px;
  background: var(--v3-yellow);
  color: var(--v3-navy);
  font-size: 11px;
}
.tef__drop {
  position: relative;
}
.tef__list {
  position: absolute;
  z-index: 30;
  top: 4px;
  left: 0;
  right: 0;
  max-height: min(380px, 52vh);
  margin: 0;
  padding: 4px;
  overflow: auto;
  list-style: none;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 0 0 1px var(--v3-line), 0 12px 30px rgba(11, 28, 54, 0.24);
}
.tef__list li {
  display: grid;
  grid-template-columns: 22px minmax(0, 1fr);
  align-items: center;
  column-gap: 8px;
  min-height: 46px;
  padding: 5px 8px;
  border-radius: 8px;
  cursor: pointer;
}
.tef__list li b {
  font-size: 16px;
  line-height: 1.3;
  overflow-wrap: anywhere;
}
.tef__list li small {
  grid-column: 2;
  font-size: 12px;
  line-height: 1.35;
  color: var(--v3-text-3);
}
.tef__list li.is-on,
.tef__list li[role='option']:hover {
  background: #ffefb8;
}
.tef__list li.tef__more {
  display: block;
  min-height: 0;
  padding: 10px;
  font-size: 13px;
  color: var(--v3-text-3);
  cursor: default;
}
.tef__by {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  margin-top: 7px;
}
.tef__pick {
  width: auto;
}
.tef__btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  justify-content: center;
  flex: 0 1 auto;
  min-height: 34px;
  padding: 4px 9px;
  border: 1px solid var(--v3-line);
  border-radius: 999px;
  background: #fff;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.tef__btn:hover,
.tef__btn.is-on {
  border-color: var(--v3-blue);
}
.tef__btn:disabled {
  opacity: 0.55;
  cursor: default;
}
.tef__btn:focus-visible,
.tef__x:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}
.tef__msg {
  margin: 6px 2px 0;
  font-size: 13px;
  color: #b3261e;
}
/* 桌機左欄窄：四個選法排得進一行 */
@media (min-width: 1024px) {
  .tef__btn {
    padding: 4px 7px;
    gap: 3px;
    font-size: 12px;
  }
}
@media (pointer: coarse) {
  .tef__btn {
    min-height: 40px;
  }
}
</style>
