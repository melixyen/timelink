<script setup>
/**
 * 每班車的詳細內容（下方滑出面板，疊在班表上面）：
 * 發車時間、方向（往哪裡）、子路線與起訖、業者、低地板、行駛日（星期、國定假日、服務別、特定日期停駛／加開）、
 * 各站時刻（班表的站間時間推算；資料沒有時只有起站發車時間）。班距發車的時段顯示時段與班距。
 * 點站名發出 stop（父元件進站牌頁）；上一班、下一班發出 move
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Sheet from '@/components/V3Sheet.vue'
import V3Icon from '@/components/V3Icon.vue'
import { busName } from '@/stores/bus'
import { formatMinute2HM } from '@/utils/format'
import { hm, specialOn, tripStops, weekRuns } from '@/utils/busTimetable'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  /** dayTable() 裡的一班（kind 'trip'）或一個班距時段（kind 'freq'） */
  item: { type: Object, default: null },
  /** ServiceID → 服務日 */
  services: { type: Map, default: () => new Map() },
  offsets: { type: Object, default: () => ({}) },
  /** 路線頁高亮的站（從站牌頁進來時） */
  hl: { type: String, default: '' },
  /** 這條路線的業者（OperatorID → 名稱物件） */
  operators: { type: Map, default: () => new Map() },
  date: { type: String, default: '' },
  routeName: { type: String, default: '' },
  hasPrev: { type: Boolean, default: false },
  hasNext: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'stop', 'move'])
const { t } = useI18n()

const x = computed(() => props.item)
const isFreq = computed(() => x.value?.kind === 'freq')
const title = computed(() => {
  if (!x.value) return ''
  return isFreq.value
    ? t('bus.trip.freqTitle', { a: hm(x.value.StartMinute), b: hm(x.value.EndMinute) })
    : t('bus.trip.title', { time: hm(x.value.DepartureMinute) })
})

const subStops = computed(() => x.value?.sub?.Stops || [])
/** 各站時刻（有站間時間時） */
const times = computed(() => (x.value && !isFreq.value ? tripStops(x.value, props.offsets) : null))
const firstStop = computed(() => (times.value?.length ? times.value[0].stop : subStops.value[0]) || null)
const lastStop = computed(() => (times.value?.length ? times.value[times.value.length - 1].stop : subStops.value[subStops.value.length - 1]) || null)
const toward = computed(() => (lastStop.value ? t('bus.trip.to', { name: busName(lastStop.value.StopName) }) : ''))
const subName = computed(() => busName(x.value?.SubRouteName))
const duration = computed(() => {
  const ts = times.value
  if (!ts || ts.length < 2) return ''
  const d = ts[ts.length - 1].arr - ts[0].dep
  return d > 0 ? t('bus.trip.duration', { d: formatMinute2HM(d, { minute: t('time.minuteShort'), hour: t('time.hourShort') }) }) : ''
})

const operator = computed(() => {
  const id = x.value?.OperatorID
  if (id) return busName(props.operators.get(String(id))) || ''
  return (x.value?.sub?.Operators || []).map((o) => busName(o.OperatorName)).filter(Boolean).join('、')
})
const lowFloor = computed(() => {
  const v = x.value?.IsLowFloor
  return v === true ? t('bus.trip.yes') : v === false ? t('bus.trip.no') : t('bus.trip.unknown')
})

const svc = computed(() => props.services.get(x.value?.ServiceID) || null)
const weekText = computed(() => {
  const w = svc.value?.Weeks || []
  if (!w.length) return ''
  if (w.length === 7) return t('bus.trip.everyday')
  return weekRuns(w)
    .map(([a, b]) => (a === b ? t(`v3.wd.${a}`) : t('bus.trip.weekRange', { a: t(`v3.wd.${a}`), b: t(`v3.wd.${b}`) })))
    .join('、')
})
const holidayText = computed(() => {
  const v = svc.value?.NationalHolidays
  return v === 1 ? t('bus.trip.holidayOn') : v === 0 ? t('bus.trip.holidayOff') : ''
})
/** 特定日期：日期（或期間）＋停駛／加開＋說明；這一天適用的標出來 */
const specials = computed(() => {
  const hit = new Set(specialOn(svc.value, props.date))
  return (svc.value?.SpecialDays || []).map((sp, i) => {
    const p = sp.DatePeriod
    const dates = (sp.Dates || []).map((d) => d.slice(5).replace('-', '/'))
    if (p?.StartDate && p?.EndDate) dates.push(`${String(p.StartDate).slice(5, 10).replace('-', '/')}–${String(p.EndDate).slice(5, 10).replace('-', '/')}`)
    const st = Number(sp.ServiceStatus)
    const status = st === 0 ? t('bus.trip.specialOff') : st === 1 ? t('bus.trip.specialOn') : ''
    return { key: i, dates: dates.join('、'), status, desc: sp.Description || '', today: hit.has(sp) }
  })
})

function headway(f) {
  const a = f.MinHeadwayMins
  const b = f.MaxHeadwayMins
  if (a == null && b == null) return ''
  if (a == null || b == null || a === b) return t('bus.tt.headway1', { a: a ?? b })
  return t('bus.tt.headway', { a, b })
}
const dayTag = (m) => (m >= 1440 ? t('journey.dayNext', { n: Math.floor(m / 1440) }) : '')
</script>

<template>
  <V3Sheet :model-value="modelValue" from="bottom" :title="title" @update:model-value="emit('update:modelValue', $event)">
    <div v-if="x" class="btp">
      <div class="btp-head">
        <span class="btp-route">{{ routeName }}</span>
        <span v-if="subName && subName !== routeName" class="bus-tag">{{ subName }}</span>
        <b v-if="toward" class="btp-to">{{ toward }}</b>
      </div>

      <dl class="bus-kv btp-kv">
        <template v-if="isFreq">
          <dt>{{ t('bus.trip.period') }}</dt>
          <dd>{{ hm(x.StartMinute) }} – {{ hm(x.EndMinute) }}</dd>
          <template v-if="headway(x)">
            <dt>{{ t('bus.tt.freq') }}</dt>
            <dd class="is-text">{{ headway(x) }}</dd>
          </template>
        </template>
        <template v-if="firstStop && lastStop">
          <dt>{{ t('bus.trip.sub') }}</dt>
          <dd class="is-text">{{ busName(firstStop.StopName) }} → {{ busName(lastStop.StopName) }}</dd>
        </template>
        <template v-if="operator">
          <dt>{{ t('bus.operator') }}</dt>
          <dd class="is-text">{{ operator }}</dd>
        </template>
        <template v-if="!isFreq">
          <dt>{{ t('bus.trip.lowFloor') }}</dt>
          <dd class="is-text">{{ lowFloor }}</dd>
        </template>
        <template v-if="weekText">
          <dt>{{ t('bus.trip.days') }}</dt>
          <dd class="is-text">{{ weekText }}</dd>
        </template>
        <template v-if="holidayText">
          <dt />
          <dd class="is-text">{{ holidayText }}</dd>
        </template>
        <template v-if="svc?.ServiceTag">
          <dt>{{ t('bus.trip.tag') }}</dt>
          <dd class="is-text">{{ svc.ServiceTag }}</dd>
        </template>
        <template v-if="specials.length">
          <dt>{{ t('bus.trip.special') }}</dt>
          <dd class="is-text">
            <span v-for="sp in specials" :key="sp.key" class="btp-sp" :class="{ 'is-today': sp.today }">
              {{ sp.dates }} {{ sp.status }}<template v-if="sp.desc">（{{ sp.desc }}）</template>
              <b v-if="sp.today">{{ t('bus.trip.thisDay') }}</b>
            </span>
          </dd>
        </template>
      </dl>

      <template v-if="!isFreq">
        <h3 class="bus-sec">{{ t('bus.trip.stops') }}</h3>
        <p v-if="!times" class="bus-pop__text btp-none">{{ t('bus.trip.noStops') }}</p>
        <template v-else>
          <p v-if="duration" class="btp-dur">{{ duration }}</p>
          <ol class="btp-stops">
            <li v-for="(s, i) in times" :key="`${s.seq}-${i}`" :class="{ 'is-hl': s.stop && s.stop.StopUID === hl }">
              <span class="btp-time">
                {{ hm(i === 0 ? s.dep : s.arr) }}
                <small v-if="dayTag(i === 0 ? s.dep : s.arr)">{{ dayTag(i === 0 ? s.dep : s.arr) }}</small>
              </span>
              <button
                v-if="s.stop"
                type="button"
                class="btp-stop"
                :aria-label="t('bus.trip.openStop', { name: busName(s.stop.StopName) })"
                @click="emit('stop', s.stop.StopUID)"
              >
                <span>{{ busName(s.stop.StopName) || s.stop.StopUID }}</span>
                <V3Icon name="chevr" :size="12" />
              </button>
              <span v-else class="btp-stop is-plain">#{{ s.seq }}</span>
              <span v-if="i > 0 && i < times.length - 1 && s.dep !== s.arr" class="btp-dep">{{ t('stops.dep') }} {{ hm(s.dep) }}</span>
            </li>
          </ol>
        </template>
      </template>

      <div v-if="hasPrev || hasNext" class="btp-nav">
        <button type="button" class="bus-tool" :disabled="!hasPrev" @click="emit('move', -1)">
          <V3Icon name="back" :size="14" />{{ t('bus.trip.prev') }}
        </button>
        <button type="button" class="bus-tool" :disabled="!hasNext" @click="emit('move', 1)">
          {{ t('bus.trip.nextTrip') }}<V3Icon name="chevr" :size="14" />
        </button>
      </div>
    </div>
  </V3Sheet>
</template>

<style scoped>
.btp {
  /* 桌機的下方面板是全寬：內容限寬置中，同路線頁 */
  width: 100%;
  max-width: 760px;
  margin: 0 auto;
  display: grid;
  gap: 10px;
  padding-bottom: 8px;
}
.btp-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 8px;
}
.btp-route {
  display: inline-block;
  padding: 1px 8px;
  border-radius: 6px;
  background: var(--v3-blue-dk);
  color: #fff;
  font-weight: 800;
  font-size: 14px;
}
.btp-to {
  font-size: 15px;
  color: var(--v3-navy);
  overflow-wrap: anywhere;
}
.btp-kv dd.is-text {
  font-family: inherit;
  font-size: 13px;
  overflow-wrap: anywhere;
}
.btp-sp {
  display: block;
}
.btp-sp.is-today {
  color: #a1281f;
  font-weight: 700;
}
.btp-dur,
.btp-none {
  margin: 0;
  font-size: 13px;
  color: var(--v3-text-2);
}
.btp-stops {
  list-style: none;
  margin: 0;
  padding: 0;
  border: 1px solid var(--v3-line);
  border-radius: 10px;
  overflow: hidden;
}
.btp-stops li {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0 10px;
  min-height: 40px;
  padding: 0 10px;
  border-top: 1px solid var(--v3-line);
  background: #fff;
}
.btp-stops li:first-child {
  border-top: 0;
}
.btp-stops li.is-hl {
  background: #fff7df;
  box-shadow: inset 4px 0 0 var(--v3-yellow);
}
.btp-time {
  flex: none;
  min-width: 50px;
  font: 700 15px/1.2 var(--v3-num);
  color: var(--v3-blue-dk);
}
.btp-time small {
  display: block;
  font-size: 10.5px;
  color: var(--v3-text-3);
}
.btp-stop {
  flex: 1;
  min-width: 0;
  appearance: none;
  border: 0;
  background: none;
  font: inherit;
  color: var(--v3-text);
  text-align: left;
  padding: 8px 0;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  cursor: pointer;
  font-size: 14.5px;
  font-weight: 700;
}
.btp-stop span {
  overflow-wrap: anywhere;
}
.btp-stop.is-plain {
  cursor: default;
  color: var(--v3-text-3);
}
.btp-stop:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}
.btp-dep {
  flex-basis: 100%;
  margin: -6px 0 6px 60px;
  font: 600 12px/1.2 var(--v3-num);
  color: var(--v3-text-3);
}
.btp-nav {
  display: flex;
  justify-content: space-between;
  gap: 8px;
}
.btp-nav .bus-tool:disabled {
  opacity: 0.4;
  cursor: default;
}
</style>
