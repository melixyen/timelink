<script setup>
/**
 * 完整動線的一個方案：上方是整趟的時刻、花費時間、轉乘、票價，下面一條直的時間軸，從起點到終點把步行、候車、火車捷運、公車接在一起。
 * 每一段的內容照 API 給的原始資料全部列出（鐵路段同 app_trip/journeys，公車段同 public_bus_od/plan），不必再點進別的畫面。
 * 點一段搭乘發出 stops，父元件跳出列車時刻表或路線站牌列表（對話視窗，不換頁）。
 * 鐵路段、公車段的最後各有一個連結，用同樣的條件開軌道、公車的查詢頁看詳細。
 * 推估的時刻（公車、步行、捷運推算的到站）前面標「約」
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { distanceText } from '@/ai/cards'
import { doubtOf, railQuery } from '@/ai/plan'
import { useJourneyView } from '@/composables/useJourneyView'
import { busName, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { odLegFare, odPartRoute, odServiceText } from '@/utils/busOd'
import { formatFare, textOn } from '@/utils/format'
import { tripRows, tripSummary } from '@/utils/trip'

const props = defineProps({
  /** app_trip/plan 的 Cards 之一 */
  card: { type: Object, required: true },
  /** app_trip/plan 的 At（實際查的日期、時刻） */
  at: { type: Object, default: null },
  index: { type: Number, required: true },
  /** 起點、終點的名稱 */
  names: { type: Object, required: true },
  active: { type: Boolean, default: false },
})
const emit = defineEmits(['stops'])
const { t } = useI18n()
const v = useJourneyView()
const bus = useBusStore()
const info = usePublicInfoStore()
const BUS = '#13284a'
const HIGHWAY = '#8b1e1e'

const steps = computed(() => tripRows(props.card, props.at))
const sum = computed(() => {
  const s = tripSummary(props.card, steps.value)
  return { ...s, from: clock(s.from, s.estFrom), to: clock(s.to, s.estTo), duration: v.formatDuration(s.minutes), fare: s.total === null ? t('journey.fareIncomplete') : `${formatFare(s.total)}${s.varies ? '+' : ''}` }
})
const doubt = computed(() => doubtOf(props.card))
const tags = computed(() => v.tagLabels({ Tags: props.card.Tags }, props.at?.By === 'arr'))

function clock(minute, est) {
  return { time: v.hm(minute), mark: v.dayMark(minute), est }
}
const colorOf = (mode, leg) => (mode === 'rail' ? v.legColor(leg) : leg.Scope === 'THB' ? HIGHWAY : BUS)

function railRide(r) {
  const { leg, journey, index } = r
  return {
    plate: v.plateText(leg), to: v.frontSign(leg), line: [info.systemName(v.systemOf(leg)), v.legLineName(leg)].filter((x, i, a) => x && a.indexOf(x) === i).join(' '),
    others: v.legOtherLines(leg).map((o) => o.name), stops: typeof leg.Stops === 'number' ? `${t('train.stopsLabel')} ${leg.Stops}` : '',
    ...railFare(v.legFare(journey, leg, index)), derived: leg.DataTier && leg.DataTier !== 'real',
  }
}
function railFare(f) {
  if (!f) return { fare: t('journey.fareNone'), note: '' }
  return { fare: f.joined ? t('journey.fareJoined') : f.fare === '—' ? t('journey.fareNone') : f.fare, note: f.through }
}
function busRide(r) {
  const { leg, journey } = r
  const f = odLegFare(journey, leg)
  const service = odServiceText(leg.Service)
  return {
    plate: busName(leg.RouteName), to: leg.Headsign ? t('bus.toward', { name: busName(leg.Headsign) }) : '', line: bus.scopeLabel(leg.Scope), others: [], stops: t('bus.stopsN', { n: leg.Stops }),
    fare: f.noSale ? t('bus.fare.noSale') : f.price === null ? t('journey.fareNone') : (f.prices || [f.price]).map((p) => formatFare(p)).join('／'),
    service: service && t('bus.od.service', { time: service }), limited: !!leg.Service?.Limited,
    also: (leg.Alternatives || []).map((a) => busName(a.RouteName)), more: Math.max(0, (leg.AlternativesTotal || 0) - (leg.Alternatives || []).length),
  }
}

/** 這一段是鐵路段或公車段的最後一段搭乘時：到查詢頁的連結。中間轉乘過的寫出整段的起訖 */
function moreLink(r, i) {
  if (steps.value.slice(i + 1).find((x) => x.kind === 'ride')?.journey === r.journey) return null
  const rides = r.journey.Legs.filter((l) => l.Type === 'ride')
  const rail = r.mode === 'rail'
  const name = (p) => (rail ? v.nameOf(p.StationName) : busName(p.StopName))
  return {
    to: rail ? { path: '/search', query: railQuery(props.card.Query) } : odPartRoute(r.journey),
    text: t('trip.more', { page: t(rail ? 'nav.search' : 'nav.bus') }),
    part: rides.length > 1 ? `${name(rides[0].From)} → ${name(rides.at(-1).To)}` : '',
  }
}

const rows = computed(() => steps.value.map((r, i) => {
  const next = steps.value[i + 1]
  const prev = steps.value[i - 1]
  if (r.kind === 'end') return { ...r, key: i, at: clock(r.minute, r.est), name: props.names[r.side], color: '#9aa6b6' }
  if (r.kind === 'stop') return { ...r, key: i, at: clock(r.minute, r.est), name: r.mode === 'rail' ? v.nameOf(r.point.StationName) : busName(r.point.StopName), color: colorOf(r.mode, r.leg), line: next?.kind === 'ride' }
  if (r.kind === 'ride') {
    const color = colorOf(r.mode, r.leg)
    return { ...r, key: i, color, fg: textOn(color), track: r.mode === 'rail' && v.isRail(r.leg), dur: v.durText(r.minutes), r: r.mode === 'rail' ? railRide(r) : busRide(r), more: moreLink(r, i) }
  }
  const leg = r.legs.at(-1)
  const videos = r.legs.flatMap((s) => s.leg.Videos || [])
  const parts = []
  if (r.far) parts.push({ icon: 'walk', text: t('trip.far', { dist: distanceText(r.meters), n: r.walk }), warn: true })
  else if (r.walk) parts.push({ icon: 'walk', text: [t('v3.xfer.walk', { n: r.walk }), r.meters !== null && distanceText(r.meters)].filter(Boolean).join('・') })
  if (r.wait) parts.push({ icon: 'wait', text: t('v3.xfer.wait', { n: r.wait }) })
  // 同一個車站接著搭：寫明不用出站；要走到另一個車站的寫要去哪裡
  const where = leg ? v.walkTarget(props.card.Journey, leg.leg, leg.index) : r.same && prev?.mode === 'rail' && next?.mode === 'rail' && prev.point.StationUID === next.point.StationUID ? t('v3.xfer.same') : ''
  return { ...r, key: i, parts, where, videos }
}))

function openStops(r) {
  emit('stops', { mode: r.mode, leg: r.leg, week: r.journey.Week, view: { color: r.color, fg: r.fg, from: v.hm(r.from), to: v.hm(r.to) } })
}
</script>

<template>
  <article class="trip-plan" :class="{ 'is-active': active }" :aria-label="t('bus.od.planN', { n: index + 1 })">
    <header class="trip-plan__hd">
      <span class="trip-plan__no bc">{{ index + 1 }}</span>
      <div class="trip-plan__time">
        <template v-for="(x, i) in [sum.from, sum.to]" :key="i">
          <span v-if="i" aria-hidden="true">→</span>
          <span><small v-if="x.est">{{ t('bus.od.about') }}</small><b>{{ x.time }}</b><small v-if="x.mark" class="day-mark">{{ x.mark }}</small></span>
        </template>
      </div>
      <p class="trip-plan__sum">
        <span>{{ t('journey.travelTime') }} <b>{{ sum.duration }}</b></span>
        <span>{{ t('journey.transferCount') }} <b>{{ sum.transfers }}</b></span>
        <span>{{ t('journey.fare') }} <b>{{ sum.fare }}</b></span>
      </p>
      <p v-if="tags.length || card.CrossDay || doubt.unsure || doubt.estimate" class="trip-plan__tags">
        <i v-for="x in tags" :key="x.tag">{{ x.label }}</i>
        <i v-if="card.CrossDay" class="is-day">{{ t('ai.plan.crossDay') }}</i>
        <span v-if="doubt.unsure" class="is-unsure">{{ t('ai.plan.unsure') }}</span>
        <span v-else-if="doubt.estimate">{{ t('ai.plan.estimate') }}</span>
      </p>
    </header>

    <div class="v3-tl trip-plan__tl">
      <template v-for="r in rows" :key="r.key">
        <template v-if="r.kind === 'end' || r.kind === 'stop'">
          <div class="tm">{{ r.at.time }}<small v-if="r.at.est" class="est">{{ t('bus.od.about') }}</small><small v-if="r.at.mark" class="day-mark">{{ r.at.mark }}</small></div>
          <div class="rail" :style="{ '--c': r.color }"><span class="dot"></span></div>
          <div class="sn"><V3Icon v-if="r.kind === 'stop'" :name="r.mode === 'rail' ? 'train' : 'bus'" :size="15" />{{ r.name }}</div>
        </template>

        <template v-else-if="r.kind === 'ride'">
          <div class="du">{{ r.dur }}</div>
          <div class="rail is-line" :class="{ 'is-rail': r.track }" :style="{ '--c': r.color }"></div>
          <div class="ride-body">
            <button type="button" class="trip-ride" aria-haspopup="dialog" :title="t(r.mode === 'rail' ? 'stops.title' : 'bus.stopList')" :style="{ '--c': r.color, '--fg': r.fg }" @click="openStops(r)">
              <span class="trip-ride__top"><span class="trip-ride__no">{{ r.r.plate }}</span><b>{{ r.r.to }}</b><span class="trip-ride__fare">{{ r.r.fare }}</span></span>
              <span class="trip-ride__p is-go">{{ [r.r.line, ...r.r.others, r.r.stops].filter(Boolean).join('・') }}<V3Icon name="chevr" :size="14" /></span>
              <span v-if="r.r.service" class="trip-ride__p">{{ r.r.service }}<em v-if="r.r.limited">{{ t('bus.od.limited') }}</em></span>
              <span v-if="r.r.also?.length" class="trip-ride__p">{{ t('bus.od.also') }} {{ r.r.also.join('、') }}<template v-if="r.r.more"> {{ t('bus.od.alsoMore', { n: r.r.more }) }}</template></span>
              <span v-if="r.r.note" class="trip-ride__p">{{ r.r.note }}</span>
              <span v-if="r.r.derived" class="trip-ride__p">{{ t('journey.derived') }}</span>
            </button>
            <RouterLink v-if="r.more" :to="r.more.to" class="trip-more"><V3Icon :name="r.mode === 'rail' ? 'train' : 'bus'" :size="15" /><span>{{ r.more.text }}<small v-if="r.more.part">{{ r.more.part }}</small></span><V3Icon name="chevr" :size="13" /></RouterLink>
          </div>
        </template>

        <template v-else>
          <div></div>
          <div class="rail is-dash"></div>
          <div class="trip-move">
            <span v-for="p in r.parts" :key="p.icon" :class="{ 'is-warn': p.warn }"><V3Icon :name="p.icon" :size="14" />{{ p.text }}</span>
            <small v-if="r.where">{{ r.where }}</small>
            <a v-for="x in r.videos" :key="x.ID" :href="x.Url" :title="x.Title || ''" target="_blank" rel="noopener">{{ t('journey.video') }} ▶</a>
          </div>
        </template>
      </template>
    </div>
  </article>
</template>

<style scoped>
.trip-plan {
  background: #fff;
  border-radius: 14px;
  box-shadow: 0 1px 0 var(--v3-line), 0 4px 14px rgba(15, 40, 80, 0.06);
  scroll-margin-top: 72px;
}
.trip-plan.is-active {
  box-shadow: 0 0 0 2.5px var(--v3-yellow), 0 4px 14px rgba(15, 40, 80, 0.08);
}
.trip-plan__hd {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: 5px 10px;
  padding: 12px 14px 10px;
  border-bottom: 4px solid var(--v3-blue);
}
.trip-plan__no {
  width: 28px;
  height: 28px;
  display: grid;
  place-items: center;
  border-radius: 7px;
  background: var(--v3-navy);
  color: var(--v3-yellow);
  font-size: 17px;
  font-weight: 700;
}
.trip-plan__time {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0 8px;
  color: var(--v3-navy);
}
.trip-plan__time b {
  font: 700 27px/1.1 var(--v3-num);
  font-variant-numeric: tabular-nums;
}
.trip-plan__time small {
  margin-right: 3px;
  font-size: 12px;
  font-weight: 700;
}
.trip-plan__time .day-mark {
  margin: 0 0 0 3px;
  color: #96590a;
}
.trip-plan__sum,
.trip-plan__tags {
  grid-column: 1 / -1;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 3px 14px;
  margin: 0;
  font-size: 13px;
  color: var(--v3-text-2);
}
.trip-plan__sum b {
  color: var(--v3-text);
  font-size: 15px;
}
.trip-plan__tags {
  gap: 4px 7px;
  font-size: 12px;
}
.trip-plan__tags i {
  padding: 1px 7px;
  border-radius: 5px;
  background: var(--v3-yellow);
  color: var(--v3-navy);
  font-style: normal;
  font-weight: 700;
}
.trip-plan__tags i.is-day {
  background: #fdebd3;
  color: #8a4b00;
}
.trip-plan__tags .is-unsure {
  color: #b3261e;
  font-weight: 700;
}
.trip-plan__tl {
  padding: 12px 14px 14px 8px;
}
.trip-plan__tl .est {
  display: block;
  font: 600 10px/1 system-ui, sans-serif;
  color: var(--v3-text-3);
}
.trip-plan__tl .sn {
  align-self: start;
  display: flex;
  align-items: center;
  gap: 5px;
}
.trip-plan__tl .sn .v3-icon {
  color: var(--v3-text-3);
}
.trip-ride {
  display: block;
  width: 100%;
  font: inherit;
  color: inherit;
  text-align: left;
  cursor: pointer;
  padding: 9px 11px;
  border: 1px solid var(--v3-line);
  border-left: 5px solid var(--c);
  border-radius: 10px;
  background: #f7f9fc;
}
.trip-ride:hover {
  background: #edf4fd;
}
.trip-ride:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.trip-ride__top {
  display: flex;
  align-items: center;
  gap: 4px 9px;
}
.trip-ride__top b {
  flex: 1;
  min-width: 0;
  font-size: 14px;
  overflow-wrap: anywhere;
}
.trip-ride__no {
  max-width: 48%;
  padding: 3px 8px;
  border-radius: 7px;
  background: var(--c);
  color: var(--fg);
  font-size: 14px;
  font-weight: 700;
  line-height: 1.3;
  overflow-wrap: anywhere;
}
.trip-ride__fare {
  max-width: 34%;
  font-size: 14px;
  font-weight: 700;
  text-align: right;
}
.trip-ride__p {
  display: block;
  margin-top: 4px;
  font-size: 12.5px;
  line-height: 1.45;
  color: var(--v3-text-2);
  overflow-wrap: anywhere;
}
.trip-ride__p.is-go {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.trip-ride__p .v3-icon {
  flex: none;
  color: var(--v3-blue);
}
.trip-ride em {
  margin-left: 6px;
  padding: 0 6px;
  border-radius: 5px;
  background: #fdebd3;
  color: #8a4b00;
  font-style: normal;
  font-weight: 700;
}
.trip-more {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 36px;
  margin-top: 7px;
  padding: 5px 11px;
  border: 1px solid var(--v3-blue);
  border-radius: 9px;
  background: #fff;
  color: var(--v3-blue);
  font-size: 13px;
  font-weight: 700;
  line-height: 1.3;
  text-decoration: none;
}
.trip-more:hover {
  background: #edf4fd;
}
.trip-more:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.trip-more .v3-icon {
  flex: none;
}
.trip-more small {
  display: block;
  font-size: 12px;
  font-weight: 500;
  color: var(--v3-text-2);
}
.trip-move {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 3px 12px;
  min-height: 34px;
  padding: 5px 0;
  font-size: 13px;
  color: var(--v3-text-2);
}
.trip-move span {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}
.trip-move .is-warn {
  color: #b3261e;
  font-weight: 700;
}
.trip-move small {
  flex-basis: 100%;
  font-size: 12px;
  color: var(--v3-text-3);
}
.trip-move a {
  font-size: 12px;
  color: var(--v3-blue);
}
</style>
