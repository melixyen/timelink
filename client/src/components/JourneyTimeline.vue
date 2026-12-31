<script setup>
/**
 * 第三版：一個方案的直式時間軸（路由一律縱向：手機第二層與桌機卡片共用同一套軌道、步行｜候車比例條）。
 *   variant="mobile"：每段列車是一張直立的車頭卡（.tf）
 *   variant="desktop"：每段列車是一張橫躺的車頭卡（.hp），轉乘是一行
 * 點車次按鈕發出 open-stops（父元件開第三層的列車時刻表）
 * 公車段（首頁的旅程）用同一張卡：招牌是路線號碼，按鈕開站牌列表，下面多營運時段、可以搭的其他路線與路線頁的連結；時刻是推估的，前面標「約」
 * 搭乘段的上下車站名稱連到該站的車站路線表（#/station?s=&w=）；只連真實時刻的車站（臺鐵、高鐵；捷運的時刻來源是時刻表時）
 */
import { computed } from 'vue'
import V3Icon from '@/components/V3Icon.vue'
import { useJourneyView } from '@/composables/useJourneyView'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { useSearch } from '@/composables/useSearchPage'
import { useTransportStore } from '@/stores/transports'
import { distanceText } from '@/ai/cards'
import { busName } from '@/stores/bus'
import { odLegRoute, odServiceText } from '@/utils/busOd'
import { busLegColor, isBusLeg } from '@/utils/busLeg'
import { textOn } from '@/utils/format'

const props = defineProps({
  journey: { type: Object, required: true },
  variant: { type: String, default: 'mobile' },
  dayBase: { type: Number, default: 0 },
})
const emit = defineEmits(['open-stops'])

const v = useJourneyView()
const { t, nameOf } = v
const lineStore = usePublicLineStore()
const stationStore = usePublicStationStore()
const search = useSearch()
const transports = useTransportStore()

const items = computed(() => v.timelineItems(props.journey))
const isDesktop = computed(() => props.variant === 'desktop')

/** 步行起訖的車站（不是搭乘段的端點）用車站第一條路線的顏色畫圓點 */
function stationColor(uid) {
  if (/^(STOP|BUS)-/.test(uid || '')) return busLegColor({ Scope: /^\w+-THB/.test(uid) ? 'THB' : '' })
  const line = (stationStore.stationMap.get(uid)?.Lines || [])[0]
  return (line && lineStore.lineColor(line)) || '#9aa6b6'
}

function ride(item) {
  const leg = item.leg
  const color = v.legColor(leg)
  const bus = isBusLeg(leg)
  return {
    bus: bus ? busInfo(leg) : null,
    open: t(bus ? 'trip.stops' : 'journey.openStops'),
    leg,
    color,
    fg: textOn(color),
    rail: v.isRail(leg),
    dur: v.durText(leg.TravelMinutes),
    sign: v.frontSign(leg) || '—',
    line: v.legLineName(leg),
    others: v.legOtherLines(leg),
    plate: v.plateText(leg),
    stops: typeof leg.Stops === 'number' ? leg.Stops : '',
    fare: v.legFare(props.journey, leg, item.index),
    // 公車的時刻前面已經標「約」，不再多寫一行
    derived: !bus && leg.DataTier && leg.DataTier !== 'real',
    dep: leg.DepartureTime,
    arr: leg.ArrivalTime,
    depMark: v.dayMark(leg.DepartureMinute, props.dayBase),
    arrMark: v.dayMark(leg.ArrivalMinute, props.dayBase),
    from: nameOf(leg.From?.StationName),
    to: nameOf(leg.To?.StationName),
    fromTo: stationTo(leg, 'from'),
    toTo: stationTo(leg, 'to'),
  }
}

/** 公車段才有的：營運時段、同一段可以搭的其他路線、路線頁（動態、時刻、票價、地圖） */
function busInfo(leg) {
  const alts = leg.Alternatives || []
  return {
    service: odServiceText(leg.Service),
    limited: !!leg.Service?.Limited,
    alts: alts.map((a) => ({ key: a.RouteUID, name: busName(a.RouteName), to: odLegRoute(a), limited: !!a.Service?.Limited })),
    more: Math.max(0, (leg.AlternativesTotal || 0) - alts.length),
    to: odLegRoute(leg),
  }
}

/** 車站路線表的連結：臺鐵、高鐵都是真實時刻；捷運只有時刻來源是車站時刻表時才連 */
function stationTo(leg, end) {
  const st = end === 'from' ? leg.From : leg.To
  if (!st?.StationUID) return null
  if (isBusLeg(leg)) return { path: `/bus/stop/${st.StopUID}` }
  const sys = leg.System || String(leg.LineUID || '').split('-')[0]
  if (sys !== 'TRA' && sys !== 'THSR') {
    const src = end === 'from' ? leg.DepartureSource : leg.ArrivalSource
    if (src ? src !== 'timetable' : leg.DataTier !== 'real') return null
  }
  const w = props.journey?.Week ?? search.meta?.service_week ?? search.meta?.week
  return { path: '/station', query: { s: st.StationUID, ...transports.stationDay(w, search.meta) } }
}

const rows = computed(() => items.value.map((it) => (it.kind === 'ride' ? { ...it, r: ride(it) } : it)))

/** 轉乘的比例條：步行（斜紋）｜候車（黃；2 分鐘以內很趕是橘紅） */
function barParts(x) {
  const out = []
  if (x.far) return out
  if (x.walk) out.push({ kind: 'w', n: x.walk, flex: Math.max(x.walk, 3), label: t('v3.xfer.walk', { n: x.walk }) })
  if (x.wait) out.push({ kind: 'q', n: x.wait, flex: Math.max(x.wait, 4), tight: x.wait <= 2, label: t('v3.xfer.wait', { n: x.wait }) })
  return out
}

function barWidth(x) {
  return `${Math.min(300, 90 + (x.walk + x.wait) * 8)}px`
}

function xferTitle(x) {
  if (x.far) return t('trip.far', { dist: distanceText(x.meters), n: x.walk })
  return x.edge ? t('v3.xfer.walkOnly', { n: x.minutes }) : t('v3.xfer.title', { n: x.minutes })
}

function openStops(leg) {
  emit('open-stops', leg)
}
</script>

<template>
  <div class="v3-tl" :class="isDesktop ? 'is-desktop' : 'is-mobile'">
    <template v-for="(it, n) in rows" :key="n">
      <!-- 出發前先走到第一個車站：起點 -->
      <template v-if="it.kind === 'xfer' && it.edge === 'start' && it.startName">
        <div class="tm">{{ it.from }}</div>
        <div class="rail" :style="{ '--c': stationColor(it.startUid) }"><span class="dot"></span></div>
        <div class="sn">{{ it.startName }}</div>
      </template>

      <template v-if="it.kind === 'ride'">
        <div class="tm">{{ it.r.dep }}<small v-if="it.r.bus" class="est">{{ t('bus.od.about') }}</small><small v-if="it.r.depMark" class="day-mark">{{ it.r.depMark }}</small></div>
        <div class="rail" :style="{ '--c': it.r.color }"><span class="dot"></span></div>
        <div class="sn">
          <RouterLink v-if="it.r.fromTo" :to="it.r.fromTo" class="sn-link" :title="it.r.bus ? '' : t('sta.openRouteList', { station: it.r.from })" @click.stop>{{ it.r.from }}</RouterLink>
          <template v-else>{{ it.r.from }}</template>
        </div>

        <div class="du">{{ it.r.dur }}</div>
        <div class="rail is-line" :class="{ 'is-rail': it.r.rail }" :style="{ '--c': it.r.color }"></div>
        <div class="ride-body">
          <!-- 手機：直立的車頭卡 -->
          <div
            v-if="!isDesktop"
            class="tf is-tap"
            role="button"
            tabindex="0"
            :aria-label="`${it.r.bus ? it.r.line : it.r.plate}：${it.r.open}`"
            @click="openStops(it.leg)"
            @keydown.enter.prevent="openStops(it.leg)"
            @keydown.space.prevent="openStops(it.leg)"
          >
            <!-- 公車：路線編號是重點，左邊一塊路線色大號碼、右邊行先（「往」接在站名前，長的換行完整顯示） -->
            <div v-if="it.r.bus" class="bh">
              <span class="bh__no" :style="{ background: it.r.color, color: it.r.fg }">{{ it.r.line }}</span>
              <span class="bh__to">{{ it.r.sign }}</span>
            </div>
            <template v-else>
              <div class="np">{{ it.r.sign }}</div>
              <div class="st" :style="{ background: it.r.color, color: it.r.fg }">{{ it.r.line }}</div>
            </template>
            <div v-if="it.r.others.length" class="subs">
              <span v-for="o in it.r.others" :key="o.uid" class="sub">{{ o.name }}</span>
            </div>
            <div class="bd">
              <div>
                <div class="k">{{ t('train.stopsLabel') }}</div>
                <div class="v">{{ it.r.stops === '' ? '—' : it.r.stops }}</div>
              </div>
              <button type="button" class="no" :title="it.r.open" :aria-label="`${it.r.bus ? it.r.line : it.r.plate}：${it.r.open}`" tabindex="-1" @click.stop="openStops(it.leg)">
                {{ it.r.plate }}
              </button>
              <div class="fare">
                <div class="k">{{ t('journey.fare') }}</div>
                <div v-if="it.r.fare?.joined" class="v is-joined" :title="it.r.fare.title">==</div>
                <div v-else class="v" :title="it.r.fare?.title || ''">{{ it.r.fare?.fare || '—' }}</div>
              </div>
            </div>
          </div>
          <!-- 桌機：橫躺的車頭卡 -->
          <div
            v-else
            class="hp is-tap"
            role="button"
            tabindex="0"
            :title="it.r.open"
            :aria-label="`${it.r.bus ? it.r.line : it.r.plate}：${it.r.open}`"
            @click="openStops(it.leg)"
            @keydown.enter.prevent="openStops(it.leg)"
            @keydown.space.prevent="openStops(it.leg)"
          >
            <div v-if="it.r.bus" class="bh">
              <span class="bh__no" :style="{ background: it.r.color, color: it.r.fg }">{{ it.r.line }}</span>
              <span class="bh__to">{{ it.r.sign }}</span>
            </div>
            <div v-else class="np">{{ it.r.sign }}</div>
            <div class="mid">
              <div v-if="!it.r.bus" class="ls" :style="{ background: it.r.color, color: it.r.fg }">{{ it.r.line }}</div>
              <div class="row">
                <span><span class="k">{{ t('train.stopsLabel') }}</span><b class="v">{{ it.r.stops === '' ? '—' : it.r.stops }}</b></span>
                <button type="button" class="no" :title="it.r.open" :aria-label="`${it.r.bus ? it.r.line : it.r.plate}：${it.r.open}`" tabindex="-1" @click.stop="openStops(it.leg)">
                  {{ it.r.plate }}
                </button>
                <span v-if="it.r.fare">
                  <span class="k">{{ t('journey.fare') }}</span>
                  <template v-if="it.r.fare.joined"><b class="v is-joined">==</b><span class="joined-note">{{ t('journey.fareJoined') }}</span></template>
                  <b v-else class="v" :title="it.r.fare.title">{{ it.r.fare.fare }}</b>
                </span>
                <span v-for="o in it.r.others" :key="o.uid" class="sub">{{ o.name }}</span>
              </div>
            </div>
          </div>
          <div v-if="it.r.bus" class="tl-bus">
            <span v-if="it.r.bus.service">{{ t('bus.od.service', { time: it.r.bus.service }) }}</span>
            <em v-if="it.r.bus.limited">{{ t('bus.od.limited') }}</em>
            <span v-if="it.r.bus.alts.length" class="tl-bus__alt">
              {{ t('bus.od.also') }}
              <RouterLink v-for="a in it.r.bus.alts" :key="a.key" :to="a.to" :class="{ 'is-limited': a.limited }">{{ a.name }}</RouterLink>
              <template v-if="it.r.bus.more">{{ t('bus.od.alsoMore', { n: it.r.bus.more }) }}</template>
            </span>
            <RouterLink :to="it.r.bus.to" class="tl-bus__go"><V3Icon name="bus" :size="15" />{{ t('trip.busGo') }}<V3Icon name="chevr" :size="12" /></RouterLink>
          </div>
          <div v-if="it.r.derived" class="note is-derived">{{ t('journey.derived') }}</div>
          <div v-if="it.r.fare?.through" class="note is-through">{{ it.r.fare.through }}</div>
        </div>

        <div class="tm">{{ it.r.arr }}<small v-if="it.r.bus" class="est">{{ t('bus.od.about') }}</small><small v-if="it.r.arrMark" class="day-mark">{{ it.r.arrMark }}</small></div>
        <div class="rail" :style="{ '--c': it.r.color }"><span class="dot"></span></div>
        <div class="sn">
          <RouterLink v-if="it.r.toTo" :to="it.r.toTo" class="sn-link" :title="it.r.bus ? '' : t('sta.openRouteList', { station: it.r.to })" @click.stop>{{ it.r.to }}</RouterLink>
          <template v-else>{{ it.r.to }}</template>
        </div>
      </template>

      <template v-else-if="it.kind === 'xfer'">
        <div></div>
        <div class="rail is-dash"></div>
        <div :class="isDesktop ? 'vx' : 'xf'">
          <div class="xf-head">
            <b>{{ xferTitle(it) }}</b>
            <span class="xf-time">{{ it.from }} → {{ it.to }}</span>
          </div>
          <div v-if="barParts(it).length" class="xbar" :style="isDesktop ? { width: barWidth(it) } : null">
            <div
              v-for="p in barParts(it)"
              :key="p.kind"
              :class="[p.kind, { tight: p.tight }]"
              :style="{ flex: p.flex }"
            >
              <V3Icon :name="p.kind === 'w' ? 'walk' : 'wait'" :size="13" />{{ p.label }}
            </div>
          </div>
          <div v-if="it.where || it.via || it.videos.length" class="xf-where">
            <b v-if="it.via">{{ it.via }}</b>
            <span v-if="it.where">{{ it.where }}</span>
            <a
              v-for="vd in it.videos"
              :key="vd.ID"
              class="xf-video"
              :href="vd.Url"
              :title="vd.Title || ''"
              target="_blank"
              rel="noopener"
              >{{ t('journey.video') }} ▶</a
            >
          </div>
        </div>
      </template>

      <!-- 下車後走到目的地：終點 -->
      <template v-if="it.kind === 'xfer' && it.edge === 'end' && it.endName">
        <div class="tm">{{ it.to }}</div>
        <div class="rail" :style="{ '--c': stationColor(it.endUid) }"><span class="dot"></span></div>
        <div class="sn">{{ it.endName }}</div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.est {
  display: block;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.1;
  color: var(--v3-text-3);
}
.tl-bus {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 8px;
  max-width: 560px;
  margin-top: 7px;
  font-size: 12.5px;
  line-height: 1.5;
  color: var(--v3-text-2);
}
.tl-bus em {
  padding: 0 7px;
  border-radius: 999px;
  background: #ffe3d3;
  color: #a33a00;
  font-style: normal;
  font-weight: 700;
}
.tl-bus__alt {
  flex-basis: 100%;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 5px;
}
.tl-bus a {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-height: 30px;
  padding: 2px 9px;
  border-radius: 8px;
  background: #fff;
  box-shadow: inset 0 0 0 1px var(--v3-line);
  color: var(--v3-blue-dk);
  font-weight: 700;
  text-decoration: none;
}
.tl-bus a:hover {
  box-shadow: inset 0 0 0 1.5px var(--v3-blue);
}
.tl-bus a.is-limited {
  color: #a33a00;
}
@media (pointer: coarse) {
  .tl-bus a {
    min-height: 38px;
  }
}
</style>
