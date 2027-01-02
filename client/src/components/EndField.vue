<script setup>
/**
 * 起點或終點：一塊站牌（旅程、軌道運輸、公車客運的起訖共用，兩端與對調鈕見 EndPair）。左邊是欄位名稱與短框，中間到右邊整塊是站名（最多兩行，高度固定）。
 * 兩種用法（mode）：
 *   button：表單上的那一塊，不能打字，點整塊就打開起訖選擇器（StationPicker，emit browse）
 *   input：選擇器最上面共用的輸入框，在上面打字
 *     打字 → 下面浮出快速選單：最接近的 10 筆車站與站位，每個 StationUID／站位一列；左邊站名（大字）與另一種語言（小字），
 *       右邊是路線或營運公司（代表色底），公車站位多一行經過的路線。點一個就「鎖定」：站牌變黃底、左邊出現短框，查詢用的是它的代碼
 *     沒有點、只打字 → 看 fuzzy：
 *       開放模糊比對（旅程）：白底，查詢時由後端用文字比對；查完寫出實際用的是哪裡
 *       一定要選定（軌道運輸、公車客運）：紅底白字，打的字只用來找站，不能拿去查（選擇器也關不掉，見 StationPicker）
 *     選定後改了任何一個字就不算選定，打的字都留著
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { useEndSearch } from '@/composables/useEndSearch'
import { busAltName, busName, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { pointName } from '@/stores/tripSearch'
import { nameOf, textOn } from '@/utils/format'
import { busKind, byOperator, MARK_WORDS, markColor, otherName, phrase, railFull, railKind, railTag, signCode, tagColor, tagSize } from '@/utils/stationMark'
import { useStopRoutes, stopKey } from '@/composables/useStopRoutes'
import { placeCode, STOP_QUERY_MIN, tripCodes } from '@/utils/tripEnd'

const props = defineProps({
  label: { type: String, required: true },
  /** { rail, bus }：找哪幾種站 */
  uses: { type: Object, required: true },
  /** button：表單上點了打開選擇器；input：選擇器上方的輸入框 */
  mode: { type: String, default: 'button' },
  /** 按了尋找、這一端卻沒有輸入：紅框 */
  missing: { type: Boolean, default: false },
  /** 整格可以拿掉（經由站）：右邊的 × 不是清除，是拿掉這一格（emit remove） */
  removable: { type: Boolean, default: false },
  /** 開放模糊比對：只打字、沒有選定也能查。不開放＝一定要選定一站 */
  fuzzy: { type: Boolean, default: false },
  /** 位置附近多少公尺內的站牌都算 */
  radius: { type: Number, default: 0 },
  /** 只有文字時，上次查詢實際用的地方：{ code, name } */
  used: { type: Object, default: null },
  /** 代碼的寫法：tripCodes（utils/tripEnd.js）或 odCodes（utils/busOd.js） */
  codes: { type: Object, default: () => tripCodes },
  /** 選定的地方叫什麼，由頁面提供；空字串＝還在查。沒有給（null）時用選的時候記下的文字 */
  name: { type: String, default: null },
})
/** 代碼（空字串＝沒有鎖定）與名稱或打的字；一定要選定時，打的字不要拿去查 */
const code = defineModel('code', { type: String, default: '' })
const text = defineModel('text', { type: String, default: '' })
/** browse：打開起訖選擇器（起點、終點共用，見 EndPicker）；locked(代碼, 名稱)：選定了 */
const emit = defineEmits(['browse', 'locked', 'remove'])

const { t, locale } = useI18n()
const info = usePublicInfoStore()
const stations = usePublicStationStore()
const lines = usePublicLineStore()
const bus = useBusStore()
const listId = useId()
const typable = computed(() => props.mode === 'input')

/** 快速選單最多幾筆（車站與站位合起來） */
const MENU_MAX = 10
const found = useEndSearch(() => props.uses, MENU_MAX)
const busOnly = computed(() => !props.uses.rail)
const { routesOf, load: loadRoutes } = useStopRoutes()
const input = ref(null)
const open = ref(false)
const at = ref(-1)
/** 正在打的字；沒有在打時顯示鎖定的名稱 */
const typing = ref(null)
/** 剛用鍵盤選好，還停在輸入框上：照選定的樣子顯示 */
const settled = ref(false)

const end = computed(() => props.codes.parse(code.value))
const station = computed(() => (end.value?.kind === 'rail' ? stations.stationMap.get(end.value.uid) : null))
/** 網址帶進來的地方，名稱還沒有查到：先放骨架，不閃代碼 */
const waiting = computed(() => (end.value?.kind === 'rail' ? !station.value && !stations.loaded && !stations.error : !!end.value && props.name === ''))
/** 選定了。一定要選定時，查不到的代碼（舊網址、寫錯的）不算 */
const locked = computed(() => {
  if (props.fuzzy || !code.value) return !!code.value
  return end.value?.kind === 'rail' ? !!station.value || !stations.loaded : !!end.value && props.uses.bus
})
const title = computed(() => {
  if (waiting.value) return ''
  if (end.value?.kind === 'rail') return stations.stationName(end.value.uid)
  if (code.value && !locked.value) return code.value
  return (code.value && props.name) || text.value || (code.value ? pointName(code.value) : '')
})
const shown = computed(() => typing.value ?? title.value)
/** 一定要選定、卻只有文字 */
const bad = computed(() => !props.fuzzy && !locked.value && !!shown.value.trim())

const word = (kind) => t(MARK_WORDS[kind])
const railColor = (s) => (byOperator(s) ? markColor(railKind(s.System)) : lines.lineColor((s.Lines || [])[0]))
/** 候選的第二行：公司、路線、捷運與輕軌的編號；公司和路線同名（台灣高鐵）只寫一次 */
function railSub(s) {
  const system = info.systemName(s.System)
  const line = (s.Lines || []).map((uid) => lines.lineName(uid)).join('、')
  const parts = [byOperator(s) ? railFull(system, word(railKind(s.System))) : system, line, signCode(s)]
  return [...new Set(parts)].filter(Boolean).join('・')
}
const busSub = (g) => [...new Set([bus.scopeLabel(g.City || g.Scope), t(`trip.kind.${busKind(g.Scope)}`)])].join('・')
/** 快速選單右邊：台鐵、高鐵寫公司，捷運、輕軌寫路線 */
function railPill(s) {
  if (byOperator(s)) return railFull(info.systemName(s.System), word(railKind(s.System)))
  return (s.Lines || []).map((uid) => lines.lineName(uid)).filter(Boolean).join('・') || info.systemName(s.System)
}
/** 站名下面的小字：另一種語言（中文介面是英文）；捷運、輕軌接著寫車站編號 */
const railAlt = (s) => [otherName(s.StationName, nameOf(s.StationName)), signCode(s)].filter(Boolean).join(' ・ ')
const busAlt = (g) => (String(locale.value).startsWith('zh') ? g.StationName?.En || '' : busAltName(g.StationName))
const fold = (x) => String(x || '').toLowerCase().replace(/\s+/g, '').replace(/臺/g, '台')
/** 相符程度：完全相同 0、開頭 1、包含 2、後端模糊比對才找到的 3（公車站位用後端給的 Match） */
function railRank(s, q) {
  const names = [s.StationName?.Zh_tw, s.StationName?.En].map(fold)
  if (names.includes(q)) return 0
  if (names.some((n) => n.startsWith(q))) return 1
  return names.some((n) => n.includes(q)) ? 2 : 3
}
const MATCH_RANK = { exact: 0, prefix: 1, contains: 2 }

function railPlate(s) {
  const kind = railKind(s.System)
  const names = (s.Lines || []).map((uid) => nameOf(lines.lineMap.get(uid)?.LineName)).filter(Boolean)
  const operator = { system: info.systemName(s.System), code: info.systemMap.get(s.System)?.Operator }
  return { ...railTag({ kind, word: byOperator(s) ? word(kind) : '', ...operator, lines: names, id: s.StationID }), color: railColor(s) }
}
/** 鎖定的地方：左邊的短框（字或圖示）、下方細條的說明 */
const plate = computed(() => {
  const e = locked.value ? end.value : null
  if (e?.kind === 'rail' && station.value) return railPlate(station.value)
  if (e?.kind === 'stop' || e?.kind === 'station') {
    const scope = e.scope || e.stop.slice(0, 3)
    const kind = busKind(scope)
    return { word: word(kind), color: tagColor(kind), strips: [[t('trip.plate.stop'), bus.scopeLabel(bus.cityOf(placeCode(e)))].filter(Boolean).join('・')] }
  }
  if (e?.kind === 'geo') return { icon: 'locate', color: tagColor('point'), strips: [props.uses.bus && (e.r || props.radius) ? t('trip.radius.short', { r: e.r || props.radius }) : ''] }
  return null
})
/** 細條的字：有幾種寫法時從最完整的排起，用第一個放得下的（strip，由 fitStrip 決定） */
const strips = computed(() => {
  if (plate.value) return plate.value.strips
  if (bad.value) return [t(busOnly.value ? 'trip.lock.mustBus' : 'trip.lock.must')]
  if (!text.value.trim()) return ['']
  return [props.used ? t('trip.lock.used', { name: props.used.name }) : t('trip.lock.text')]
})
const strip = ref('')
/** 查完可以直接鎖定實際用的那個地方 */
const canFix = computed(() => !code.value && !!props.used && !!props.codes.parse(props.used.code))

/** 快速選單：車站（本地）與公車站位（後端）合起來照相符程度排，同分時車站在前，取前 10 筆 */
const picked = computed(() => {
  if (!found.asked.value) return []
  const q = fold(found.asked.value)
  const all = [
    ...found.rail.value.map((s, i) => ({ rank: railRank(s, q), order: i, rail: s })),
    ...found.stops.value.map((g, i) => ({ rank: MATCH_RANK[g.Match] ?? 2, order: 1000 + i, stop: g })),
  ]
  return all.sort((a, b) => a.rank - b.rank || a.order - b.order).slice(0, MENU_MAX)
})
const shownStops = computed(() => picked.value.filter((x) => x.stop).map((x) => x.stop))
// 每一筆公車站位都寫經過的路線（public_bus_stop/detail，多一次查詢）
// 打字時等字停下來 250 毫秒才問；問過的站牌不再問
watch(shownStops, (list) => loadRoutes(list, { all: true, wait: 250 }))
const options = computed(() =>
  picked.value.map(({ rail: s, stop: g }) =>
    s
      ? { key: s.StationUID, name: nameOf(s.StationName), alt: railAlt(s), pill: railPill(s), color: railColor(s), sub: railSub(s), code: s.StationUID }
      : { key: stopKey(g), name: busName(g.StationName), alt: busAlt(g), pill: busSub(g), color: tagColor(busKind(g.Scope)), routes: routesOf.value[stopKey(g)] || '', code: props.codes.stop(g) },
  ),
)

// 候選換了（字改了、後端結果回來變少）：鍵盤游標回到沒有選的狀態，Enter 不會指到不存在的那一筆
watch(
  () => options.value.map((o) => o.key).join('\n'),
  () => (at.value = -1),
)

/** 鎖定：代碼＋名稱（車站的名稱跟著語言走，不必記） */
function lock(c, label = '') {
  code.value = c
  text.value = props.codes.parse(c)?.kind === 'rail' ? '' : label
  close()
  emit('locked', c, label)
}
function close() {
  open.value = false
  at.value = -1
  typing.value = null
  settled.value = false
  found.stop()
}
function clear() {
  code.value = ''
  text.value = ''
  found.clear()
  close()
  input.value?.focus()
}
/** 整段選起來，直接打就是換一個；還沒選定的字再列一次候選 */
function onFocus(e) {
  if (!typable.value) return
  e.target.select()
  if (locked.value || !shown.value) return
  open.value = true
  found.search(shown.value)
}
function onInput(e) {
  const v = e.target.value
  typing.value = v
  settled.value = false
  // 改了字就不再是原本鎖定的那一站
  code.value = ''
  text.value = v
  open.value = true
  at.value = -1
  found.search(v)
}
function onKey(e) {
  if (e.isComposing) return
  const n = options.value.length
  if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && n) {
    e.preventDefault()
    open.value = true
    at.value = at.value < 0 && e.key === 'ArrowUp' ? n - 1 : (at.value + (e.key === 'ArrowDown' ? 1 : -1) + n) % n
  } else if (e.key === 'Enter' && open.value && options.value[at.value]) {
    e.preventDefault()
    pick(options.value[at.value])
    settled.value = true
    nextTick(() => input.value?.select())
  } else if (e.key === 'Escape' && open.value) close()
}
const pick = (o) => lock(o.code, o.name)
/** 用點的：選完就收起手機鍵盤 */
function tap(o) {
  pick(o)
  input.value?.blur()
}

// 從別處換了（用選擇器選好、按了對調）：打到一半的字收掉
watch([code, text], () => {
  if (typing.value !== null && (code.value || text.value !== typing.value)) close()
  if (code.value && !props.fuzzy) text.value = ''
})

/** 站名的排法：一行放得下就一行，不然兩行，字從大試到小（[最大, 最小] px）；三行以上只留給窄欄裡特別長的英文站名，高度都一樣 */
const ROWS = [[21, 17], [17, 12.5], [12.5, 11.5], [11.5, 11]]
const ruler = ref(null)
const face = ref(null)
const words = computed(() => phrase(shown.value))
const bar = ref(null)
const pen = document.createElement('canvas').getContext('2d')
function fitStrip() {
  const all = strips.value
  if (all.length < 2 || !bar.value) return (strip.value = all[0])
  const css = getComputedStyle(bar.value)
  pen.font = `${css.fontWeight} ${css.fontSize} ${css.fontFamily}`
  const room = bar.value.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight)
  strip.value = all.find((x) => pen.measureText(x).width <= room) || all.at(-1)
}
/** 一行放不放得下，用看不見的那一份（ruler，單行、最大的字）的寬度算；兩行以上直接排排看 */
function fit() {
  fitStrip()
  const el = face.value
  const width = el?.clientWidth
  if (!width) return
  const box = el.parentElement
  const set = (rows, px) => {
    box.style.setProperty('--rows', rows)
    box.style.setProperty('--fs', `${px}px`)
    el.classList.toggle('is-small', rows > 1)
    return rows === 1 || (el.scrollHeight <= el.clientHeight + 1 && el.scrollWidth <= width)
  }
  const one = Math.min(ROWS[0][0], (ROWS[0][0] * width) / ruler.value.offsetWidth)
  if (one >= ROWS[0][1]) return set(1, one)
  for (const rows of [2, 3, 4]) for (let px = ROWS[rows - 1][0]; px >= ROWS[rows - 1][1]; px -= 0.5) if (set(rows, px)) return
}
watch([shown, strips], fit, { flush: 'post' })
let watcher = null
onMounted(() => {
  watcher = new ResizeObserver(fit)
  watcher.observe(ruler.value)
  watcher.observe(face.value.parentElement)
})
onBeforeUnmount(() => watcher.disconnect())

const placeholder = computed(() => (waiting.value ? '…' : t(busOnly.value ? 'trip.phBus' : props.uses.bus ? 'trip.phAll' : 'trip.phRail')))
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <div class="endf" :class="{ 'is-locked': locked, 'is-bad': bad, 'is-open': open, 'is-settled': settled, 'is-button': !typable, 'is-missing': missing && !code && !shown.trim() }">
    <div class="endf__plate">
      <!-- 表單上：整塊是一個按鈕，點了打開起訖選擇器 -->
      <button v-if="!typable" type="button" class="endf__open" :aria-label="`${label}：${shown || placeholder}`" :aria-describedby="strip ? `${listId}-strip` : undefined" @click="emit('browse')"></button>
      <div class="endf__top">
        <label class="endf__k" :for="typable ? `${listId}-in` : undefined">
          {{ label }}<span v-if="locked" class="v3-sr">{{ t('trip.lock.on') }}</span>
          <span v-if="waiting" class="endf__tag is-skel" aria-hidden="true"></span>
          <b v-else-if="plate" class="endf__tag" :style="{ background: plate.color, color: textOn(plate.color), fontSize: `${tagSize(plate.word || '')}px` }"><V3Icon v-if="plate.icon" :name="plate.icon" :size="19" /><template v-else>{{ plate.word }}</template></b>
        </label>
        <span class="endf__in">
          <span ref="ruler" class="endf__ruler" aria-hidden="true">{{ shown }}</span>
          <span ref="face" class="endf__name" :class="{ 'is-words': words, 'is-ph': !typable && !shown }" aria-hidden="true">{{ words || shown || (typable ? '' : placeholder) }}</span>
          <input
            v-if="typable"
            :id="`${listId}-in`"
            ref="input"
            type="text"
            role="combobox"
            autocomplete="off"
            spellcheck="false"
            enterkeyhint="search"
            :value="shown"
            :placeholder="placeholder"
            :aria-expanded="open && options.length ? 'true' : 'false'"
            :aria-controls="`${listId}-list`"
            :aria-activedescendant="at >= 0 ? `${listId}-${at}` : undefined"
            :aria-describedby="strip ? `${listId}-strip` : undefined"
            :aria-invalid="bad ? 'true' : undefined"
            @input="onInput"
            @focus="onFocus"
            @blur="close"
            @keydown="onKey"
          />
        </span>
        <button v-if="removable" type="button" class="endf__x" :aria-label="t('via.remove', { name: label })" :title="t('via.remove', { name: label })" @click="emit('remove')"><V3Icon name="close" :size="14" /></button>
        <button v-else-if="shown" type="button" class="endf__x" :aria-label="t('trip.clear', { name: label })" :title="t('trip.clear', { name: label })" @click="clear"><V3Icon name="close" :size="14" /></button>
      </div>
      <button v-if="canFix" :id="`${listId}-strip`" type="button" class="endf__strip is-text is-fix" @click="lock(used.code, used.name)"><span>{{ strip }}</span><b>{{ t('trip.lock.fix') }}</b></button>
      <div v-else :id="`${listId}-strip`" ref="bar" class="endf__strip" :class="{ 'is-text': !locked }" @click="locked || input?.focus()">{{ strip || '\u00a0' }}</div>
    </div>
    <div v-if="typable" class="endf__drop">
      <ul v-show="open && (found.asked.value || found.few.value)" :id="`${listId}-list`" class="endf__list" role="listbox" :aria-label="label" @mousedown.prevent>
        <li v-for="(o, i) in options" :id="`${listId}-${i}`" :key="o.key" role="option" :aria-selected="i === at ? 'true' : 'false'" :class="{ 'is-on': i === at }" :title="o.sub" @click="tap(o)">
          <span class="endf__nm"><b>{{ o.name }}</b><small v-if="o.alt">{{ o.alt }}</small></span>
          <span class="endf__rt">
            <span class="endf__pill" :style="{ background: o.color, color: textOn(o.color) }">{{ o.pill }}</span>
            <small v-if="o.routes">{{ o.routes }}</small>
          </span>
        </li>
        <li v-if="found.searching.value" class="endf__more" role="presentation">{{ t('common.loading') }}</li>
        <li v-else-if="found.few.value" class="endf__more" role="presentation">{{ t('bus.hint.stopShort', { n: STOP_QUERY_MIN }) }}</li>
        <li v-else-if="!options.length" class="endf__more" role="presentation">{{ t(busOnly ? 'trip.lock.noneBus' : uses.bus ? 'trip.lock.none' : 'station.notFound') }}</li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.endf {
  position: relative;
  min-width: 0;
}
.endf__plate {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 2px 0 var(--v3-line), 0 6px 14px rgba(15, 82, 173, 0.08);
  transition: background 0.2s, box-shadow 0.2s;
}
.endf.is-locked .endf__plate {
  background: #ffefb8;
}
/* 一定要選定、卻只打了字 */
.endf.is-bad .endf__plate {
  background: #c62828;
}
.endf.is-bad .endf__k,
.endf.is-bad .endf__name,
.endf.is-bad .endf__in input,
.endf.is-bad .endf__x {
  color: #fff;
}
.endf__plate:hover,
.endf__plate:focus-within {
  box-shadow: 0 0 0 2px var(--v3-blue), 0 6px 14px rgba(15, 82, 173, 0.12);
}
/* 左欄同寬：起點、終點兩塊的站名對齊在同一條線上 */
.endf__top {
  --tag: 60px;
  display: grid;
  grid-template-columns: minmax(var(--tag), auto) minmax(0, 1fr) auto;
  align-items: center;
  column-gap: 8px;
  height: 64px;
  padding: 0 6px 0 12px;
}
.endf__top:lang(ja) {
  --tag: 66px;
}
.endf__top:lang(ko) {
  --tag: 62px;
}
.endf__k {
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 3px;
  align-self: stretch;
  color: var(--v3-text-2);
  font-size: 14px;
  font-weight: 700;
  line-height: 1.25;
  white-space: nowrap;
}
.endf.is-locked .endf__k {
  color: #6d5200;
  font-size: 11px;
}
/* 短框：路線或代表色的底；長的字排成兩排 */
.endf__tag {
  display: grid;
  place-items: center;
  width: min-content;
  min-width: var(--tag);
  height: 30px;
  padding: 0 3px;
  border-radius: 7px;
  box-shadow: 0 0 0 1px rgba(19, 40, 74, 0.22);
  font-weight: 800;
  line-height: 1.12;
  text-align: center;
  white-space: normal;
  word-break: keep-all;
}
.endf__tag.is-skel {
  background: #f3e3ad;
  animation: endf-skel 1.2s ease-in-out infinite alternate;
}
@keyframes endf-skel {
  to { opacity: 0.55; }
}
@media (prefers-reduced-motion: reduce) {
  .endf__tag.is-skel {
    animation: none;
  }
}
.endf__in {
  position: relative;
  display: grid;
  align-items: center;
  align-self: stretch;
  margin: 0 -2px;
  padding: 0 2px;
  overflow: hidden;
  container-type: inline-size;
  font-size: 21px;
  font-weight: 900;
  letter-spacing: 0.02em;
}
.endf__ruler {
  position: absolute;
  width: max-content;
  padding-right: 2px;
  white-space: pre;
  visibility: hidden;
}
.endf__name {
  width: 100%;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: var(--rows, 1);
  overflow: hidden;
  font-size: var(--fs, 21px);
  letter-spacing: 0;
  line-height: 1.2;
  text-wrap: balance;
}
.endf__name.is-small {
  font-weight: 800;
}
.endf__name.is-words {
  word-break: keep-all;
}
/* 平常看到的是上面那一份（輸入框不能換行）；點進去、還沒填時才看到輸入框自己的字。字不小於 16px：iPhone 點進去不會自動放大畫面 */
.endf__in input {
  position: absolute;
  inset: 0;
  width: 100%;
  padding: 0 2px;
  border: 0;
  outline: 0;
  background: none;
  color: var(--v3-text);
  font: inherit;
  font-size: max(16px, var(--fs, 21px));
  letter-spacing: 0;
  text-overflow: ellipsis;
}
.endf__in input:not(:focus):not(:placeholder-shown),
.endf.is-settled .endf__in input {
  opacity: 0;
}
.endf:not(.is-settled) .endf__in:focus-within .endf__name {
  visibility: hidden;
}
.endf__in input::placeholder {
  color: #7b889a;
  font-size: 14px;
  font-size: clamp(12px, 8.5cqw, 16px);
  font-weight: 600;
}
.endf__in:lang(zh) input::placeholder,
.endf__in:lang(ja) input::placeholder,
.endf__in:lang(ko) input::placeholder {
  font-size: 16px;
}
.endf.is-bad .endf__x {
  background: rgba(255, 255, 255, 0.24);
}
.endf__x {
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
.endf__strip {
  padding: 3px 12px;
  background: var(--v3-blue-dk);
  color: #fff;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.endf__strip.is-text {
  background: #dfe6f0;
  color: var(--v3-text-2);
}
.endf.is-bad .endf__strip {
  background: #8f1d1d;
  color: #fff;
}
/* 整條可以點，右邊的「選定」只是提示 */
.endf__strip.is-fix {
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
.endf__strip.is-fix span {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
}
.endf__strip.is-fix b {
  flex: none;
  padding: 1px 9px;
  border-radius: 999px;
  background: var(--v3-yellow);
  color: var(--v3-navy);
  font-size: 11px;
}
.endf__drop {
  position: relative;
}
.endf__list {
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
.endf__list li {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  column-gap: 10px;
  min-height: 52px;
  padding: 5px 8px;
  border-radius: 8px;
  cursor: pointer;
}
/* 左：站名大字，下面另一種語言小字 */
.endf__nm {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.endf__nm b {
  font-size: 17px;
  line-height: 1.25;
  overflow-wrap: anywhere;
}
.endf__nm small {
  font-size: 12px;
  line-height: 1.3;
  color: var(--v3-text-3);
  overflow-wrap: anywhere;
}
/* 右：路線或營運公司（代表色底），公車站位下面是經過的路線 */
.endf__rt {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
  max-width: 11em;
  min-width: 0;
}
.endf__pill {
  max-width: 100%;
  padding: 3px 9px;
  border-radius: 6px;
  box-shadow: inset 0 0 0 1px rgba(0, 0, 0, 0.08);
  font-size: 12.5px;
  font-weight: 800;
  line-height: 1.35;
  text-align: center;
}
.endf__rt small {
  max-width: 100%;
  overflow: hidden;
  font-size: 12px;
  color: var(--v3-text-3);
  white-space: nowrap;
  text-overflow: ellipsis;
}
.endf__list li.is-on,
.endf__list li[role='option']:hover {
  background: #ffefb8;
}
.endf__list li.endf__more {
  display: block;
  min-height: 0;
  padding: 10px;
  font-size: 13px;
  color: var(--v3-text-3);
  cursor: default;
}
/* 表單上的站牌：整塊是按鈕，清除鈕與「選定」在它上面 */
.endf.is-button .endf__plate {
  position: relative;
  cursor: pointer;
}
.endf__open {
  position: absolute;
  inset: 0;
  z-index: 1;
  width: 100%;
  margin: 0;
  padding: 0;
  border: 0;
  border-radius: inherit;
  background: none;
  cursor: pointer;
}
.endf__open:focus-visible {
  outline: none;
}
.endf.is-button .endf__x,
.endf.is-button .endf__strip.is-fix {
  position: relative;
  z-index: 2;
}
.endf__name.is-ph {
  color: #6b788b;
  font-size: 16px;
  font-weight: 600;
}
/* 按了尋找、這一端卻沒有輸入 */
.endf.is-missing .endf__plate {
  box-shadow: 0 0 0 2.5px #c62828, 0 6px 14px rgba(198, 40, 40, 0.15);
}
.endf__x:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}
</style>
