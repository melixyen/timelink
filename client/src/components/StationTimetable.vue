<script setup>
/**
 * 日式車站時刻表：一個車站、一條路線、一個方向的全日發車，由早到晚每小時一橫排（營運日的深夜 00～03 時排在最後）。
 * 格內：大字分鐘；上方小字車種（依車種上色，自強 3000 紅底）與車次；右邊經由（只寫一個主要代表路線或山線／海線）與行先（行先字比其他資訊大）；
 * 附註（特定日期才開等）與本站始發用小記號。
 *   - 桌機（滑鼠）：記號移上去有提示寫完整意思；表格下方列出整張表用到的記號
 *   - 手機：畫面底部浮動的說明列，只列出目前可視範圍內出現的記號與短字，捲動時跟著更新；
 *     平常一行（記號＋很短的說明），點了展開成完整說明
 * 臺鐵、高鐵的格子可以點，發出 open-train（父元件開列車時刻表）；捷運沒有列車時刻表，格子不能點
 *
 * Props:
 *   rows        這一組的發車（app_station/timetable 的 departures，已依時刻排序）
 *   station     車站 StationUID（判斷本站始發）
 *   line        這一組的路線 LineUID（經由不重複寫這條線）
 *   viaTag      這一組本身的山海線（'1'／'2'，整組都走山線或海線時不在每格重複）
 *   nowMinute   目前的營運日分鐘數（看今天的時刻表時標出目前這一小時；其他天傳 null）
 *   mobile      手機版面（浮動說明列）
 *   mainOf      (row) => 代表路線 LineUID（臺鐵：經由只寫這一條）
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicLineStore } from '@/stores/publicLine'
import V3Icon from '@/components/V3Icon.vue'
import { isChineseLocale, nameOf } from '@/utils/format'
import { TRAIN_SYSTEMS, hourRows, minuteOf, noteText, systemOfUid, typeTone } from '@/utils/stationTimetable'

const props = defineProps({
  rows: { type: Array, default: () => [] },
  station: { type: String, default: '' },
  line: { type: String, default: '' },
  viaTag: { type: String, default: '' },
  nowMinute: { type: Number, default: null },
  mobile: { type: Boolean, default: false },
  /** 一班車的代表路線 LineUID（臺鐵；沒有時只看山海線） */
  mainOf: { type: Function, default: null },
})
const emit = defineEmits(['open-train'])

const { t, locale } = useI18n()
const lineStore = usePublicLineStore()

const system = computed(() => props.rows[0]?.System || systemOfUid(props.station))
const clickable = computed(() => TRAIN_SYSTEMS.includes(system.value))

/* ---------- 每格的文字 ---------- */

/** 車種短名：中文「自強(3000)」→「自強3000」、「自強(普悠瑪)」→「普悠瑪」、「莒光(無身障座位)」→「莒光」；外文去掉括號與 Express 等字尾 */
function typeShort(r) {
  const full = nameOf(r.TrainType?.Name)
  if (!full) return ''
  if (isChineseLocale()) {
    const m = /^(.+?)\s*[（(](.+?)[)）]/.exec(full)
    if (!m) return full
    if (/^\d+$/.test(m[2])) return m[1] + m[2]
    if (/^(普悠瑪|太魯閣)/.test(m[2])) return m[2]
    return m[1]
  }
  const plain = full.replace(/\s*[(（][^)）]*[)）]\s*/g, ' ').trim()
  return plain.replace(/\s+(limited\s+)?(express|train)$/i, '').trim() || plain
}

/**
 * 經由：只寫一個主要代表路線（和查詢結果搭乘段的代表路線同樣的優先順序，utils traMainLine）。
 * 代表路線就是這一組的路線時，改寫山線／海線（TripLine；整組都一樣時標題已寫，不重複）
 */
function viaOf(r) {
  if (system.value !== 'TRA') return []
  const main = props.mainOf ? props.mainOf(r) : ''
  if (main && main !== props.line) {
    if (main === 'TRA-WL-C') {
      return [{ key: 'via1', text: t('sta.via.mountain'), full: t('sta.via.mountainFull') }]
    }
    const name = lineStore.lineName(main)
    const text = isChineseLocale() ? name : name.replace(/\s+line$/i, '')
    return [{ key: `line:${main}`, text, full: t('sta.via.line', { line: name }) }]
  }
  const tl = String(r.TripLine || '')
  if ((tl === '1' || tl === '2') && tl !== props.viaTag && !(tl === '1' && props.line === 'TRA-WL-C')) {
    return [{ key: `via${tl}`, text: t(tl === '1' ? 'sta.via.mountain' : 'sta.via.coast'), full: t(tl === '1' ? 'sta.via.mountainFull' : 'sta.via.coastFull') }]
  }
  return []
}

/** 第 n 個（從 0 起）附註記號：a…z、aa、ab…az、ba…，不會重複 */
function markOf(n) {
  let s = ''
  let k = n + 1
  while (k > 0) {
    k -= 1
    s = String.fromCharCode(97 + (k % 26)) + s
    k = Math.floor(k / 26)
  }
  return s
}

/** 附註記號：整張表依出現順序給 a、b、c… */
const noteMarks = computed(() => {
  const map = new Map()
  props.rows.forEach((r) => {
    const s = noteText(r)
    if (s && !map.has(s)) map.set(s, markOf(map.size))
  })
  return map
})

const cells = computed(() =>
  props.rows.map((r, i) => {
    const marks = []
    const note = noteText(r)
    if (note) marks.push({ key: `note:${note}`, sym: noteMarks.value.get(note), kind: 'note', full: note })
    if (r.Origin?.StationUID && r.Origin.StationUID === props.station) {
      marks.push({ key: 'origin', sym: '●', kind: 'origin', full: t('sta.mark.origin') })
    }
    const type = system.value === 'THSR' ? '' : system.value === 'TRA' || r.Class === 'express' ? typeShort(r) : ''
    const typeFull = nameOf(r.TrainType?.Name)
    const via = viaOf(r)
    const dest = nameOf(r.Destination?.StationName)
    const no = r.TrainNo || ''
    const legend = [...marks.map((m) => m.key), ...via.map((v) => v.key)]
    if (type && typeFull && type !== typeFull) legend.push(`type:${typeFull}`)
    const label = [
      `${r.DepartureTime}`,
      type || typeFull,
      no ? t('train.number', { no }) : '',
      dest ? t('train.bound', { station: dest }) : '',
      ...via.map((v) => v.full),
      ...marks.map((m) => m.full),
    ]
      .filter(Boolean)
      .join('，')
    return { key: `${i}-${r.DepartureMinute}-${no}`, r, min: minuteOf(r), type, typeFull, tone: typeTone(r), no, dest, via, marks, legend, label }
  }),
)

const hours = computed(() => {
  const byRow = new Map(props.rows.map((r, i) => [r, cells.value[i]]))
  return hourRows(props.rows).map((h) => ({ ...h, cells: h.items.map((r) => byRow.get(r)) }))
})

/** 說明的內容：記號 → 完整意思（附註、本站始發、經由、車種全名） */
const legendMap = computed(() => {
  const map = new Map()
  cells.value.forEach((c) => {
    c.marks.forEach((m) => map.set(m.key, { key: m.key, sym: m.sym, kind: m.kind, text: m.full }))
    c.via.forEach((v) => map.set(v.key, { key: v.key, sym: v.text, kind: 'via', text: v.full }))
    if (c.legend.some((k) => k === `type:${c.typeFull}`)) {
      map.set(`type:${c.typeFull}`, { key: `type:${c.typeFull}`, sym: c.type, kind: 'type', tone: c.tone, text: c.typeFull })
    }
  })
  return map
})
const KIND_ORDER = { note: 0, origin: 1, via: 2, type: 3 }
function sortLegend(list) {
  return list.sort((a, b) => KIND_ORDER[a.kind] - KIND_ORDER[b.kind] || String(a.sym).localeCompare(String(b.sym)))
}
const allLegend = computed(() => sortLegend(Array.from(legendMap.value.values())))

/* ---------- 手機：可視範圍內的記號 ---------- */
const root = ref(null)
const visible = ref(new Set())
let io = null
const seen = new Set()
function observe() {
  io?.disconnect()
  seen.clear()
  visible.value = new Set()
  if (!props.mobile || typeof IntersectionObserver === 'undefined' || !root.value) return
  io = new IntersectionObserver(
    (entries) => {
      entries.forEach((e) => (e.isIntersecting ? seen.add(e.target) : seen.delete(e.target)))
      const keys = new Set()
      seen.forEach((el) => (el.dataset.lg || '').split('\n').forEach((k) => k && keys.add(k)))
      visible.value = keys
    },
    // 底部導航與說明列蓋住的部分不算看得到
    { rootMargin: '-56px 0px -115px 0px' },
  )
  root.value.querySelectorAll('[data-lg]').forEach((el) => io.observe(el))
}
const visibleLegend = computed(() => sortLegend(Array.from(visible.value).map((k) => legendMap.value.get(k)).filter(Boolean)))

onMounted(() => nextTick(observe))
watch(
  () => [props.rows, props.mobile, locale.value],
  () => nextTick(observe),
)
onBeforeUnmount(() => io?.disconnect())

/** 手機說明列展開成完整說明 */
const floatOpen = ref(false)
/** 一行說明用的短字：附註取第一句（逗號、句號以前），太長截掉 */
function shortText(x) {
  let s = String(x.text || '')
  if (x.kind === 'note') s = s.split(/[，。,.;；]/)[0] || s
  return s.length > 10 ? `${s.slice(0, 9)}…` : s
}

/* ---------- 目前這一小時 ---------- */
const nowHourKey = computed(() => (props.nowMinute === null ? null : Math.floor(props.nowMinute / 60)))
/**
 * 捲到目前這一小時。getOffset 回傳頁面頂端黏住的高度（站名＋方向頁籤），
 * 有的話把這一列放在黏住區塊正下方，避免被蓋住；沒有就照舊置中。
 */
function scrollToNow(getOffset) {
  nextTick(() => {
    const el = root.value?.querySelector('.st-tt__row.is-now')
    if (!el) return
    const offset = typeof getOffset === 'function' ? getOffset() : 0
    if (offset > 0 && typeof window !== 'undefined') {
      const top = el.getBoundingClientRect().top + window.scrollY - offset - 8
      window.scrollTo({ top: Math.max(0, top) })
    } else if (typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ block: 'center' })
    }
  })
}
defineExpose({ scrollToNow })

function open(c) {
  if (clickable.value && (c.r.RunCode || c.r.Train)) emit('open-train', c.r)
}
</script>

<template>
  <div ref="root" class="st-tt" :class="[`sys-${system}`, { 'is-mobile': mobile, 'is-click': clickable }]">
    <div class="st-tt__head" aria-hidden="true">
      <span class="h">{{ t('sta.hour') }}</span>
      <span class="m">{{ t('sta.minute') }}</span>
    </div>
    <div v-for="h in hours" :key="h.key" class="st-tt__row" :class="{ 'is-now': h.key === nowHourKey, 'is-night': h.key >= 24 }">
      <div class="st-tt__hour bc">{{ h.hour }}</div>
      <div class="st-tt__cells">
        <component
          :is="clickable ? 'button' : 'div'"
          v-for="c in h.cells"
          :key="c.key"
          :type="clickable ? 'button' : undefined"
          class="st-cell"
          :class="[`tone-${c.tone}`]"
          :aria-label="c.label"
          :data-lg="c.legend.length ? c.legend.join('\n') : undefined"
          @click="open(c)"
        >
          <span class="st-cell__top">
            <span v-if="c.type" class="st-cell__type">{{ c.type }}</span>
            <span v-if="c.no" class="st-cell__no bc">{{ c.no }}</span>
            <span v-if="c.marks.length" class="st-cell__marks">
              <span v-for="m in c.marks" :key="m.key" class="st-mark" :class="`is-${m.kind}`" :data-tip="m.full">{{ m.sym }}</span>
            </span>
          </span>
          <span class="st-cell__main">
            <b class="st-cell__min bc">{{ c.min }}</b>
            <span class="st-cell__side">
              <span v-for="v in c.via" :key="v.key" class="st-cell__via" :data-tip="v.full">{{ v.text }}</span>
              <span v-if="c.dest" class="st-cell__dest">{{ c.dest }}</span>
            </span>
          </span>
        </component>
      </div>
    </div>

    <!-- 桌機：整張表用到的記號 -->
    <dl v-if="!mobile && allLegend.length" class="st-legend">
      <template v-for="x in allLegend" :key="x.key">
        <dt>
          <span v-if="x.kind === 'note' || x.kind === 'origin'" class="st-mark" :class="`is-${x.kind}`">{{ x.sym }}</span>
          <span v-else-if="x.kind === 'type'" class="st-legend__type" :class="`tone-${x.tone}`">{{ x.sym }}</span>
          <span v-else class="st-cell__via">{{ x.sym }}</span>
        </dt>
        <dd>{{ x.text }}</dd>
      </template>
    </dl>

    <!-- 手機：底部浮動說明列（目前看得到的記號）：平常一行短說明，點了展開完整說明 -->
    <transition name="st-fade">
      <div v-if="mobile && visibleLegend.length" class="st-float" :class="{ 'is-open': floatOpen }" role="note" :aria-label="t('sta.legend')">
        <button
          type="button"
          class="st-float__bar"
          :aria-expanded="floatOpen ? 'true' : 'false'"
          :aria-label="floatOpen ? t('sta.legendClose') : t('sta.legendOpen')"
          @click="floatOpen = !floatOpen"
        >
          <span v-if="!floatOpen" class="st-float__line">
            <span v-for="x in visibleLegend" :key="x.key" class="st-float__chip">
              <span v-if="x.kind === 'note' || x.kind === 'origin'" class="st-mark" :class="`is-${x.kind}`">{{ x.sym }}</span>
              <span v-else-if="x.kind === 'type'" class="st-legend__type" :class="`tone-${x.tone}`">{{ x.sym }}</span>
              <span v-else class="st-cell__via">{{ x.sym }}</span>
              <span class="t">{{ shortText(x) }}</span>
            </span>
          </span>
          <span v-else class="st-float__title">{{ t('sta.legend') }}</span>
          <V3Icon :name="floatOpen ? 'chev' : 'chevu'" :size="16" class="st-float__chev" />
        </button>
        <div v-if="floatOpen" class="st-float__list">
          <span v-for="x in visibleLegend" :key="x.key" class="st-float__item">
            <span v-if="x.kind === 'note' || x.kind === 'origin'" class="st-mark" :class="`is-${x.kind}`">{{ x.sym }}</span>
            <span v-else-if="x.kind === 'type'" class="st-legend__type" :class="`tone-${x.tone}`">{{ x.sym }}</span>
            <span v-else class="st-cell__via">{{ x.sym }}</span>
            <span class="t">{{ x.text }}</span>
          </span>
        </div>
      </div>
    </transition>
  </div>
</template>

<style scoped>
.st-tt {
  --st-hour: #1d9bd7;
  --st-ltd: #d7261e;
  --st-kuang: #e07b00;
  --st-fast: #11845b;
  --st-slow: #1767d1;
  --st-express: #d7261e;
  border: 1px solid var(--v3-line, #c9d6e8);
  border-radius: 10px;
  overflow: hidden;
  background: #fff;
}
.st-tt__head {
  display: grid;
  grid-template-columns: 44px 1fr;
  background: var(--v3-navy, #13284a);
  color: #fff;
  font-size: 12px;
}
.st-tt__head span {
  padding: 4px 8px;
}
.st-tt__head .h {
  background: var(--st-hour);
  text-align: center;
  padding: 4px 0;
}
.st-tt__row {
  display: grid;
  grid-template-columns: 44px 1fr;
  border-top: 1px solid var(--v3-line-2, #d5deea);
}
.st-tt__row:nth-child(even) .st-tt__cells {
  background: #f4f7fb;
}
.st-tt__hour {
  display: grid;
  place-items: center;
  background: var(--st-hour);
  color: #fff;
  font: 700 22px/1 var(--v3-num);
  border-bottom: 1px solid rgba(255, 255, 255, 0.35);
}
.st-tt__row.is-night .st-tt__hour {
  background: #2c5f86;
}
.st-tt__row.is-now .st-tt__hour {
  background: var(--v3-yellow, #ffd36b);
  color: var(--v3-navy, #13284a);
}
.st-tt__row.is-now .st-tt__cells {
  box-shadow: inset 3px 0 0 var(--v3-yellow, #ffd36b);
}
.st-tt__cells {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 2px;
  padding: 3px 4px;
  min-width: 0;
}

/* 一班車 */
.st-cell {
  appearance: none;
  border: 0;
  margin: 0;
  font: inherit;
  text-align: left;
  color: var(--v3-text, #1f2a3d);
  background: transparent;
  border-radius: 6px;
  padding: 2px 4px 2px 3px;
  min-width: 58px;
  display: flex;
  flex-direction: column;
  position: relative;
}
.is-click .st-cell {
  cursor: pointer;
}
.is-click .st-cell:hover {
  background: rgba(23, 103, 209, 0.08);
}
.st-cell:focus-visible {
  outline: 2px solid var(--v3-blue, #1767d1);
  outline-offset: 1px;
}
.st-cell__top {
  display: flex;
  gap: 4px;
  align-items: baseline;
  min-height: 13px;
  font-size: 11px;
  line-height: 1.15;
  color: var(--v3-text-3, #6b7a90);
  white-space: nowrap;
}
.st-cell__type {
  font-weight: 700;
}
.st-cell__no {
  font-size: 11px;
}
.st-cell__main {
  display: flex;
  align-items: center;
  gap: 3px;
}
.st-cell__min {
  font: 700 26px/1 var(--v3-num);
  letter-spacing: 0.01em;
  min-width: 1.15em;
}
.st-cell__side {
  display: flex;
  flex-direction: column;
  font-size: 11px;
  line-height: 1.2;
  color: var(--v3-text-2, #3c4a5e);
  max-width: 6.5em;
  min-width: 0;
}
.st-cell__dest {
  /* 行先太長時換行完整顯示，不截斷；一個字比欄寬還長時才在字中間斷 */
  white-space: normal;
  overflow-wrap: break-word;
  /* 行先：旅客最先看開往哪裡，字比車種、車次、經由大 */
  font-size: 14px;
  font-weight: 800;
  line-height: 1.15;
  color: var(--v3-navy, #13284a);
}
.st-cell__via {
  color: #6b4fa3;
  font-weight: 700;
  white-space: nowrap;
  position: relative;
}
/* 記號排在車種、車次後面，自己占位置，不蓋住車次；放不下時格子變寬 */
.st-cell__marks {
  display: flex;
  gap: 2px;
  flex: none;
  align-self: center;
  margin-left: auto;
  padding-left: 2px;
}
.st-mark {
  display: inline-grid;
  place-items: center;
  min-width: 13px;
  height: 13px;
  padding: 0 2px;
  border-radius: 3px;
  font: 700 11px/1 var(--v3-num);
  position: relative;
}
.st-mark.is-note {
  background: #fff3c4;
  color: #8a5a00;
  border: 1px solid #e5c56a;
}
.st-mark.is-origin {
  color: var(--v3-blue-dk, #0f52ad);
  font-size: 10px;
}

/* 車種的顏色 */
.tone-ltd .st-cell__type,
.tone-ltd .st-cell__min {
  color: var(--st-ltd);
}
.tone-kuang .st-cell__type,
.tone-kuang .st-cell__min {
  color: var(--st-kuang);
}
.tone-fast .st-cell__type,
.tone-fast .st-cell__min {
  color: var(--st-fast);
}
.tone-slow .st-cell__type,
.tone-slow .st-cell__min {
  color: var(--st-slow);
}
.tone-express .st-cell__type,
.tone-express .st-cell__min {
  color: var(--st-express);
}
.st-cell.tone-emu3000 .st-cell__min {
  background: var(--st-ltd);
  color: #fff;
  border-radius: 4px;
  padding: 1px 3px;
}
.tone-emu3000 .st-cell__type {
  color: var(--st-ltd);
}

/* 桌機：滑鼠移到記號、經由上的提示 */
@media (hover: hover) {
  [data-tip]:hover::after {
    content: attr(data-tip);
    position: absolute;
    left: 50%;
    bottom: calc(100% + 6px);
    transform: translateX(-50%);
    z-index: 20;
    width: max-content;
    max-width: 260px;
    white-space: normal;
    padding: 6px 9px;
    border-radius: 6px;
    background: var(--v3-navy, #13284a);
    color: #fff;
    font: 500 12px/1.45 system-ui, sans-serif;
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.2);
    pointer-events: none;
  }
}

/* 桌機：表格下方的記號說明 */
.st-legend {
  display: grid;
  grid-template-columns: auto 1fr;
  gap: 6px 10px;
  margin: 0;
  padding: 10px 14px 12px;
  border-top: 1px solid var(--v3-line-2, #d5deea);
  font-size: 12.5px;
  color: var(--v3-text-2, #3c4a5e);
}
.st-legend dt {
  text-align: right;
}
.st-legend dd {
  margin: 0;
}
.st-legend__type {
  font-weight: 700;
  font-size: 12px;
}
.st-legend__type.tone-ltd,
.st-legend__type.tone-emu3000,
.st-legend__type.tone-express {
  color: var(--st-ltd);
}
.st-legend__type.tone-kuang {
  color: var(--st-kuang);
}
.st-legend__type.tone-fast {
  color: var(--st-fast);
}
.st-legend__type.tone-slow {
  color: var(--st-slow);
}

/* 手機：底部浮動說明列（底部導航上方，右邊留給回到頂端圓鈕）。平常一行，點了展開 */
.st-float {
  position: fixed;
  left: 8px;
  right: 58px;
  bottom: calc(76px + env(safe-area-inset-bottom, 0px));
  z-index: 44;
  border-radius: 10px;
  background: rgba(19, 40, 74, 0.94);
  color: #fff;
  font-size: 12px;
  line-height: 1.4;
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25);
  overflow: hidden;
}
.st-float__bar {
  appearance: none;
  border: 0;
  margin: 0;
  width: 100%;
  min-height: 34px;
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 5px 8px 5px 10px;
  background: transparent;
  color: inherit;
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.st-float__bar:focus-visible {
  outline: 2px solid var(--v3-yellow, #ffd36b);
  outline-offset: -2px;
  border-radius: 10px;
}
.st-float__line {
  flex: 1;
  min-width: 0;
  display: flex;
  gap: 10px;
  white-space: nowrap;
  overflow: hidden;
  mask-image: linear-gradient(90deg, #000 85%, transparent);
  -webkit-mask-image: linear-gradient(90deg, #000 85%, transparent);
}
.st-float__chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  flex: none;
}
.st-float__title {
  flex: 1;
  font-weight: 700;
}
.st-float__chev {
  flex: none;
  opacity: 0.85;
}
.st-float__list {
  max-height: 34vh;
  overflow: auto;
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 0 10px 9px;
}
.st-float__item {
  display: flex;
  gap: 7px;
  align-items: baseline;
}
.st-float__item .t {
  min-width: 0;
}
.st-float .st-cell__via {
  color: #d9c8ff;
}
.st-float .st-mark.is-origin {
  color: #9cc6ff;
}
.st-float .st-legend__type {
  background: #fff;
  border-radius: 3px;
  padding: 0 3px;
}
.st-fade-enter-active,
.st-fade-leave-active {
  transition: opacity 0.18s;
}
.st-fade-enter-from,
.st-fade-leave-to {
  opacity: 0;
}

/* 手機：格子窄一點 */
.st-tt.is-mobile .st-tt__head,
.st-tt.is-mobile .st-tt__row {
  grid-template-columns: 34px 1fr;
}
.st-tt.is-mobile .st-tt__hour {
  font-size: 19px;
}
.st-tt.is-mobile .st-cell {
  min-width: 52px;
  padding: 2px 3px 2px 2px;
}
.st-tt.is-mobile .st-cell__min {
  font-size: 23px;
}
.st-tt.is-mobile .st-cell__side {
  max-width: 5.6em;
}
.st-tt.is-mobile .st-cell__dest {
  font-size: 13px;
}
/* 手機：班次之間上下左右留一點間距，不要擠成一團（排法和桌機一樣，一列一小時往右排） */
.st-tt.is-mobile .st-tt__cells {
  gap: 7px 8px;
  padding: 6px 6px 7px;
}
.st-tt.is-mobile {
  margin-bottom: 72px;
}

@media (min-width: 1024px) {
  .st-cell {
    min-width: 76px;
    padding: 3px 6px 3px 4px;
  }
  .st-cell__min {
    font-size: 30px;
  }
  .st-cell__top,
  .st-cell__side {
    font-size: 12px;
  }
  .st-cell__dest {
    font-size: 15px;
  }
  .st-tt__head,
  .st-tt__row {
    grid-template-columns: 56px 1fr;
  }
  .st-tt__hour {
    font-size: 26px;
  }
}
</style>
