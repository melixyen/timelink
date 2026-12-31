<script setup>
/**
 * 路線班表（下方滑出面板）：一個方向、一天的起站發車時刻，日式時刻表排法（每小時一橫排，深夜跨日的排最後）。
 * - 日期：今天起 7 天（依星期與服務日的指定日期篩選，utils/busTimetable.js dayTable）
 * - 同方向多個子路線時每格加子路線記號（1610A → A），下方列出記號說明
 * - 班距發車的時段另列在時刻表上方
 * - 點一格發出 open（父元件開每班的詳細內容）；今天時標出下一班、打開時捲到目前這一小時
 * - 從站牌頁進來（atName 有值＝這條路線、方向算得出那站的時刻）時，日期上方加「起站發車｜本站」切換；
 *   本站時 table 是 atStopTable() 的結果（每班帶 at），格子、下一班、捲動位置都改看 at（預設起站發車）
 * 資料、網址狀態都在父元件（BusRouteView），這裡只畫
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Sheet from '@/components/V3Sheet.vue'
import { busName } from '@/stores/bus'
import { useTransportStore } from '@/stores/transports'
import { addDays, dayMin, hm, hourRows, shownMinute, tripKey, weekOf } from '@/utils/busTimetable'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  title: { type: String, default: '' },
  /** [{ dir, label }] */
  dirs: { type: Array, default: () => [] },
  dir: { type: Number, default: null },
  today: { type: String, required: true },
  date: { type: String, required: true },
  /** 現在的分鐘數（看今天時標下一班） */
  nowMinute: { type: Number, default: null },
  /** dayTable() 的結果；null＝還沒載入 */
  table: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
  /** 整條路線都沒有班表 */
  empty: { type: Boolean, default: false },
  /** 可以切到「本站」時刻時的站名；空字串＝不給切換 */
  atName: { type: String, default: '' },
  /** 目前是「本站」時刻 */
  at: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'update:date', 'update:dir', 'update:at', 'open', 'retry'])
const { t } = useI18n()
const transports = useTransportStore()

const days = computed(() =>
  Array.from({ length: 7 }, (_, i) => {
    const d = addDays(props.today, i)
    const [, m, dd] = d.split('-').map(Number)
    const wd = t(`v3.wdShort.${weekOf(d)}`)
    const top = i === 0 ? t('v3.form.today') : i === 1 ? t('v3.form.tomorrow') : t(`v3.wd.${weekOf(d)}`)
    const holiday = transports.holidayName(d)
    return { d, top, sub: `${m}/${dd}`, holiday, aria: [t('v3.band.date', { m, d: dd, wd }), holiday].filter(Boolean).join(' ') }
  }),
)

/** 選的那天是例假日：節日名稱 */
const holiday = computed(() => transports.holidayName(props.date))

const isToday = computed(() => props.date === props.today)
const rows = computed(() => (props.table ? hourRows(props.table.trips, props.table.start) : []))
/**
 * 現在在營運日順序裡的分鐘。營運日起點之前（dayMin 會 +1440）若已沒有前一營運日的末班車，
 * 就是今天首班之前：改用起點，下一班是第一班、目前小時停在表頭
 */
const nowDay = computed(() => {
  if (!isToday.value || props.nowMinute === null || !props.table) return null
  const start = props.table.start
  const now = dayMin(props.nowMinute, start)
  if (now < 1440) return now
  return props.table.trips.some((x) => dayMin(shownMinute(x), start) >= now) ? now : start
})
/** 今天的下一班（營運日順序裡，現在之後的第一班） */
const nextKey = computed(() => {
  const now = nowDay.value
  if (now === null) return ''
  const hit = props.table.trips.find((x) => dayMin(shownMinute(x), props.table.start) >= now)
  return hit ? tripKey(hit) : ''
})
const nowRow = computed(() => (nowDay.value === null ? null : Math.floor(nowDay.value / 60)))

function headway(f) {
  const a = f.MinHeadwayMins
  const b = f.MaxHeadwayMins
  if (a == null && b == null) return ''
  if (a == null || b == null || a === b) return t('bus.tt.headway1', { a: a ?? b })
  return t('bus.tt.headway', { a, b })
}
const subLine = (x) => {
  const st = x?.sub?.Stops || []
  return st.length ? `${busName(st[0].StopName)} → ${busName(st[st.length - 1].StopName)}` : ''
}

// 打開、換日期或方向時捲到目前這一小時（今天）或最上面
const box = ref(null)
watch(
  () => [props.modelValue, props.date, props.dir, props.at, !!props.table],
  async ([open]) => {
    if (!open) return
    await nextTick()
    const el = box.value?.querySelector('.is-now') || null
    if (el) requestAnimationFrame(() => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
  },
)
</script>

<template>
  <V3Sheet :model-value="modelValue" from="bottom" :title="title" @update:model-value="emit('update:modelValue', $event)">
    <div ref="box" class="btt">
      <!-- 方向 -->
      <div
        v-if="dirs.length > 1"
        class="v3-seg btt-dirs"
        role="radiogroup"
        :aria-label="t('bus.direction')"
        :style="{ gridTemplateColumns: `repeat(${dirs.length}, minmax(0, 1fr))` }"
      >
        <button
          v-for="g in dirs"
          :key="g.dir"
          type="button"
          role="radio"
          :class="{ 'is-on': g.dir === dir }"
          :aria-checked="g.dir === dir ? 'true' : 'false'"
          @click="emit('update:dir', g.dir)"
        >
          {{ g.label }}
        </button>
      </div>
      <p v-else-if="dirs.length === 1" class="btt-dir1">{{ dirs[0].label }}</p>

      <!-- 時刻基準：起站發車｜本站（只有算得出這站時刻的路線才有） -->
      <div v-if="atName" class="v3-seg btt-at" role="radiogroup" :aria-label="t('bus.tt.mode')">
        <button type="button" role="radio" :class="{ 'is-on': !at }" :aria-checked="!at ? 'true' : 'false'" @click="emit('update:at', false)">
          {{ t('bus.tt.modeOrigin') }}
        </button>
        <button
          type="button"
          role="radio"
          :class="{ 'is-on': at }"
          :aria-checked="at ? 'true' : 'false'"
          :aria-label="t('bus.tt.modeStopAria', { name: atName })"
          @click="emit('update:at', true)"
        >
          {{ t('bus.tt.modeStop') }}
        </button>
      </div>

      <!-- 日期 -->
      <div class="btt-days" role="radiogroup" :aria-label="t('bus.tt.days')">
        <button
          v-for="x in days"
          :key="x.d"
          type="button"
          role="radio"
          class="btt-day"
          :class="{ 'is-on': x.d === date, 'is-holiday': x.holiday }"
          :aria-checked="x.d === date ? 'true' : 'false'"
          :aria-label="x.aria"
          @click="emit('update:date', x.d)"
        >
          <b>{{ x.top }}</b>
          <small>{{ x.sub }}</small>
        </button>
      </div>
      <p v-if="holiday" class="btt-holiday">{{ t('holiday.on', { name: holiday }) }}</p>

      <train-spinner v-if="loading" block :text="t('common.loading')" />
      <p v-else-if="error" class="bus-msg is-error">
        {{ error }}
        <button type="button" class="bus-retry" @click="emit('retry')">{{ t('bus.retry') }}</button>
      </p>
      <p v-else-if="empty" class="bus-msg">{{ t('bus.tt.none') }}</p>
      <p v-else-if="table && !table.hasAny" class="bus-msg">{{ t('bus.tt.noneDir') }}</p>
      <p v-else-if="table && table.atStop && !table.trips.length && (table.missing || table.freqHidden)" class="bus-msg">
        {{ t('bus.tt.stopNoneDay') }}
      </p>
      <p v-else-if="table && !table.trips.length && !table.freqs.length" class="bus-msg">{{ t('bus.tt.noneDay') }}</p>
      <template v-else-if="table">
        <p class="btt-meta">
          <span v-if="table.trips.length">{{ t('bus.tt.count', { n: table.trips.length }) }}</span>
          <span v-if="table.first">{{ table.first }} – {{ table.last }}</span>
        </p>

        <!-- 班距發車 -->
        <section v-if="table.freqs.length" class="btt-freq">
          <h3 class="bus-sec">{{ t('bus.tt.freq') }}</h3>
          <ul>
            <li v-for="f in table.freqs" :key="tripKey(f)">
              <button type="button" class="btt-freq__row" @click="emit('open', f)">
                <span class="btt-freq__time">{{ hm(f.StartMinute) }} – {{ hm(f.EndMinute) }}</span>
                <span class="btt-freq__hw">{{ headway(f) }}</span>
                <span v-if="f.mark" class="btt-mark">{{ f.mark }}</span>
              </button>
            </li>
          </ul>
        </section>

        <!-- 每小時一橫排 -->
        <div v-if="rows.length" class="btt-tt" role="table" :aria-label="title">
          <div
            v-for="r in rows"
            :key="r.key"
            class="btt-row"
            :class="{ 'is-night': r.night, 'is-now': r.key === nowRow }"
            role="row"
          >
            <div class="btt-hour" role="rowheader">{{ r.hour }}</div>
            <div class="btt-cells" role="cell">
              <button
                v-for="x in r.list"
                :key="tripKey(x)"
                type="button"
                class="btt-cell"
                :class="{ 'is-next': tripKey(x) === nextKey }"
                :aria-label="`${hm(shownMinute(x))} ${busName(x.SubRouteName)}${x.IsLowFloor ? ' ' + t('bus.tt.lowFloor') : ''}`"
                @click="emit('open', x)"
              >
                <span class="btt-cell__min">{{ String((((shownMinute(x) % 1440) + 1440) % 1440) % 60).padStart(2, '0') }}</span>
                <span v-if="x.mark || x.IsLowFloor" class="btt-cell__marks">
                  <span v-if="x.mark" class="btt-mark">{{ x.mark }}</span>
                  <span v-if="x.IsLowFloor" class="btt-lf" :title="t('bus.tt.lowFloor')">♿</span>
                </span>
              </button>
            </div>
          </div>
        </div>
        <template v-if="table.atStop">
          <p class="btt-note">{{ t('bus.tt.stopNote', { name: atName }) }}</p>
          <p v-if="table.missing" class="btt-note">{{ t('bus.tt.stopMissing', { n: table.missing }) }}</p>
          <p v-if="table.freqHidden" class="btt-note">{{ t('bus.tt.stopFreq') }}</p>
        </template>
        <p v-else class="btt-note">{{ t('bus.tt.originNote') }}</p>

        <!-- 說明 -->
        <section v-if="table.legend.length || table.trips.some((x) => x.IsLowFloor)" class="btt-legend">
          <h3 class="bus-sec">{{ t('sta.legend') }}</h3>
          <ul>
            <li v-for="g in table.legend" :key="g.mark || '-'">
              <span class="btt-mark" :class="{ 'is-none': !g.mark }">{{ g.mark || t('bus.tt.noMark') }}</span>
              <span>
                <b>{{ busName(g.name) }}</b>
                <small v-if="subLine(g)">{{ subLine(g) }}</small>
              </span>
            </li>
            <li v-if="table.trips.some((x) => x.IsLowFloor)">
              <span class="btt-lf">♿</span>
              <span>{{ t('bus.tt.lowFloor') }}</span>
            </li>
          </ul>
        </section>
        <p v-if="table.unjudged" class="btt-note">{{ t('bus.tt.unjudged') }}</p>
      </template>
    </div>
  </V3Sheet>
</template>

<style scoped>
.btt {
  /* 桌機的下方面板是全寬：內容限寬置中，同路線頁 */
  width: 100%;
  max-width: 760px;
  margin: 0 auto;
  display: grid;
  gap: 10px;
  padding-bottom: 8px;
}
.btt-dirs button {
  padding: 8px 6px;
  font-size: 13.5px;
  overflow-wrap: anywhere;
}
.btt-at button {
  padding: 7px 6px;
  font-size: 13.5px;
}
.btt-dir1 {
  margin: 0;
  padding: 7px 12px;
  border-radius: 9px;
  background: var(--v3-blue-dk);
  color: #fff;
  font-weight: 700;
  font-size: 13.5px;
  text-align: center;
}
.btt-days {
  display: flex;
  gap: 6px;
  overflow-x: auto;
  padding-bottom: 2px;
}
.btt-day {
  flex: none;
  appearance: none;
  min-width: 54px;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 1px;
  border: 1.5px solid var(--v3-line);
  border-radius: 10px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  padding: 5px 8px;
  cursor: pointer;
}
.btt-day b {
  font-size: 13px;
  white-space: nowrap;
}
.btt-day.is-holiday b,
.btt-holiday {
  color: #c8201a;
}
.btt-holiday {
  margin: 6px 2px 0;
  font-size: 13px;
  font-weight: 700;
}
.btt-day small {
  font: 600 11.5px/1.2 var(--v3-num);
  color: var(--v3-text-3);
}
.btt-day.is-on {
  border-color: var(--v3-blue-dk);
  box-shadow: inset 0 0 0 1px var(--v3-blue-dk);
  background: #eef4fd;
}
.btt-day:focus-visible,
.btt-cell:focus-visible,
.btt-freq__row:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}
.btt-meta {
  margin: 0 2px;
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  font-size: 12.5px;
  color: var(--v3-text-3);
}
.btt-meta span:last-child {
  font-family: var(--v3-num);
  font-weight: 600;
}
.btt-freq ul,
.btt-legend ul {
  list-style: none;
  margin: 4px 0 0;
  padding: 0;
  display: grid;
  gap: 4px;
}
.btt-freq__row {
  appearance: none;
  width: 100%;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 10px;
  border: 1px solid var(--v3-line);
  border-radius: 9px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  text-align: left;
  padding: 7px 10px;
  cursor: pointer;
}
.btt-freq__time {
  font: 700 15px/1.2 var(--v3-num);
}
.btt-freq__hw {
  font-size: 13px;
  color: var(--v3-text-2);
}

/* 時刻表 */
.btt-tt {
  border: 1px solid var(--v3-line);
  border-radius: 10px;
  overflow: hidden;
  background: #fff;
}
.btt-row {
  display: grid;
  grid-template-columns: 40px 1fr;
  border-top: 1px solid var(--v3-line);
}
.btt-row:first-child {
  border-top: 0;
}
.btt-row:nth-child(even) .btt-cells {
  background: #f4f7fb;
}
.btt-hour {
  display: grid;
  place-items: center;
  background: var(--v3-blue-dk);
  color: #fff;
  font: 700 19px/1 var(--v3-num);
}
.btt-row.is-night .btt-hour {
  background: #2c5f86;
}
.btt-row.is-now .btt-hour {
  background: var(--v3-yellow);
  color: var(--v3-navy);
}
.btt-row.is-now .btt-cells {
  box-shadow: inset 3px 0 0 var(--v3-yellow);
}
.btt-cells {
  display: flex;
  flex-wrap: wrap;
  gap: 2px;
  padding: 3px 4px;
  min-width: 0;
}
.btt-cell {
  appearance: none;
  border: 0;
  margin: 0;
  font: inherit;
  color: var(--v3-text);
  background: transparent;
  border-radius: 6px;
  min-width: 44px;
  min-height: 40px;
  padding: 2px 4px;
  display: flex;
  align-items: center;
  gap: 2px;
  cursor: pointer;
}
.btt-cell:hover {
  background: rgba(23, 103, 209, 0.08);
}
.btt-cell__min {
  font: 700 22px/1 var(--v3-num);
}
.btt-cell__marks {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 1px;
}
.btt-cell.is-next {
  background: #fff3c4;
  box-shadow: inset 0 0 0 1.5px #e5c56a;
}
.btt-mark {
  display: inline-grid;
  place-items: center;
  min-width: 14px;
  height: 14px;
  padding: 0 3px;
  border-radius: 3px;
  background: #e6eefb;
  color: var(--v3-blue-dk);
  font: 700 10.5px/1 var(--v3-num);
  white-space: nowrap;
}
.btt-mark.is-none {
  background: var(--v3-bg);
  color: var(--v3-text-3);
  font-family: inherit;
}
.btt-lf {
  font-size: 11px;
  line-height: 1;
  color: var(--v3-blue-dk);
}
.btt-legend li {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  font-size: 13px;
}
.btt-legend li > span:last-child {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.btt-legend small {
  font-size: 12px;
  color: var(--v3-text-3);
  overflow-wrap: anywhere;
}
.btt-legend .btt-mark {
  margin-top: 2px;
}
.btt-note {
  margin: 0 2px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--v3-text-3);
}
</style>
