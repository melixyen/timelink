<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicStationStore } from '@/stores/publicStation'
import { dayOffset, formatFare, formatMinute2HM, isChineseLocale, nameOf, buildRouteText } from '@/utils/format'
import TimeBox from '@/components/TimeBox.vue'
import StationBox from '@/components/StationBox.vue'
import TrainStopsModal from '@/components/TrainStopsModal.vue'
import walkerIcon from '@/assets/icons/walker.webp'

const props = defineProps({
  journey: { type: Object, required: true },
  index: { type: Number, default: 0 },
  /** 這班所屬營運日的星期（0～6，方案的 Week；前一天深夜的班次是前一天）：停靠站視窗查 app_train/stops 時帶入 */
  week: { type: [Number, String], default: null },
  /** 方案時刻所在的營運日比查詢那一天差幾天（serviceDays(meta)）：時刻跨到前一天、隔天時標「(-1 日)」「(+1 日)」 */
  dayBase: { type: Number, default: 0 },
  /** 時刻檢索的旅客模式（search_time）以抵達時刻為準（by=arr）時：Fastest 是「最晚出發」 */
  latestFirst: { type: Boolean, default: false },
})

const { t } = useI18n()
const lineStore = usePublicLineStore()
const infoStore = usePublicInfoStore()
const stationStore = usePublicStationStore()
infoStore.ensureLoaded().catch(() => {})

/** 標記（Fastest、ShortestTime…）改用本地語言 */
const tagLabels = computed(() =>
  (props.journey.Tags || []).map((tag) =>
    tag === 'Fastest' && props.latestFirst ? t('search.quickSort.latest') : t(`journey.tag.${tag}`),
  ),
)

const legs = computed(() => props.journey.Legs || [])

/**
 * 票價（後端的分段票價 Fare：全票合計 Total、各計費段 Segments；搭乘段的 FareSegment 是第幾個計費段）。
 * 合計：有一段查不到時 Total 是 null，顯示「部分區段沒有票價資料」
 */
const fareTotal = computed(() => {
  const fare = props.journey.Fare
  if (!fare?.Segments?.length) return ''
  return typeof fare.Total === 'number' ? formatFare(fare.Total) : t('journey.fareIncomplete')
})

/**
 * 搭乘段的票價說明：計費段的第一段寫這張票的價格，合併計費（捷運換線不出站、臺鐵區間車接續）時再寫「一張票搭到 X」；
 * 同一張票的後面幾段寫「與前段同一張票」。沒有 Fare 回 null
 */
function legFare(leg, i) {
  const seg = props.journey.Fare?.Segments?.[leg.FareSegment]
  if (leg.Type !== 'ride' || !seg) return null
  if (seg.Legs[0] !== i) return { joined: true, text: t('journey.fareJoined') }
  const price = typeof seg.Price === 'number' ? formatFare(seg.Price) : t('journey.fareNone')
  return {
    joined: false,
    text: `${t('journey.fare')}: ${price}`,
    through: seg.Legs.length > 1 ? t('journey.fareThrough', { station: nameOf(seg.To?.StationName) }) : '',
  }
}

/** 跨日標示：時刻不在查詢的那一天時回「(+1 日)」「(-1 日)」，同一天回空字串 */
function dayMark(minute) {
  const n = dayOffset(props.dayBase, minute)
  if (!n) return ''
  return n > 0 ? t('journey.dayNext', { n }) : t('journey.dayPrev', { n: -n })
}

const units = computed(() => ({
  minute: t('time.minuteShort'),
  hour: t('time.hourShort'),
}))

function formatDuration(minutes) {
  return formatMinute2HM(minutes, units.value)
}

function legColor(leg) {
  if (leg.Type !== 'ride') return '#999999'
  return lineStore.lineColor(leg.LineUID)
}

/** 鐵路系統（台鐵、高鐵）：線條中央加白色缺口，模仿地圖圖例的黑白相間軌道 */
function isRail(leg) {
  if (leg.Type !== 'ride') return false
  const sys = leg.System || String(leg.LineUID || '').split('-')[0]
  return sys === 'TRA' || sys === 'THSR'
}

function legLineName(leg) {
  if (leg.Type !== 'ride') return ''
  if (leg.LineName) return nameOf(leg.LineName)
  return lineStore.lineName(leg.LineUID)
}

/**
 * 這段搭乘經過的其他路線（主要路線 LineUID 以外、Path 裡依序不重複的路線）：路線資訊欄接在主要路線後面以小標籤列出，
 * 例如潮州→汐止的自強號主要是西部幹線，另列南迴線；經海線的列出西部幹線 (海線)
 */
function legOtherLines(leg) {
  if (leg.Type !== 'ride') return []
  const seen = new Set([leg.LineUID])
  const out = []
  for (const p of leg.Path || []) {
    if (!p.LineUID || seen.has(p.LineUID)) continue
    seen.add(p.LineUID)
    out.push({ uid: p.LineUID, name: p.LineName ? nameOf(p.LineName) : lineStore.lineName(p.LineUID), color: lineStore.lineColor(p.LineUID) })
  }
  return out
}

/**
 * 車次：只顯示真實車次（臺鐵、高鐵的 TrainNo）。
 * 捷運沒有車次（後端給 null；RunCode 是系統編的查詢代碼，不能當車次顯示），顯示「無車次資訊」
 */
function trainLabel(leg) {
  if (leg.Type !== 'ride') return ''
  return leg.TrainNo || t('journey.noTrainNo')
}

/** 鐵路系統（臺鐵、高鐵）：步行目的地只寫系統與站名；捷運、輕軌再加上路線 */
const RAIL_SYSTEMS = ['TRA', 'THSR']

/** 站名加上「站」（各語言的 journey.stationSuffix；站名本身已有就不加，例如台北車站、高鐵桃園站） */
function stationLabel(name) {
  const suffix = t('journey.stationSuffix')
  if (!suffix || name.endsWith(suffix) || name.endsWith('站')) return name
  return name + suffix
}

/**
 * 步行段要前往哪個系統的車站（列車資訊第二行），例如「前往臺鐵南港站」「前往臺北捷運板南線南港站」。
 * 捷運的路線：下一段在這一站上車的搭乘路線；沒有（走到終點）時用車站所屬的第一條路線
 */
function walkTarget(leg, i) {
  const uid = leg.To?.StationUID
  if (!uid) return ''
  const sys = String(uid).split('-')[0]
  const system = infoStore.systemName(sys)
  const station = stationLabel(nameOf(leg.To.StationName) || stationStore.stationName(uid) || uid)
  if (RAIL_SYSTEMS.includes(sys)) return t('journey.walkToRail', { system, station })
  const next = legs.value[i + 1]
  const lineUid =
    next && next.Type === 'ride' && next.From?.StationUID === uid
      ? next.LineUID
      : (stationStore.stationMap.get(uid)?.Lines || [])[0]
  const line = lineUid ? (next?.LineUID === lineUid && next.LineName ? nameOf(next.LineName) : lineStore.lineName(lineUid)) : ''
  return line ? t('journey.walkTo', { system, line, station }) : t('journey.walkToRail', { system, station })
}

/** 停靠站視窗：點「列車時刻」「列車資訊」欄開啟 */
const stopsOpen = ref(false)
const stopsLeg = ref(null)

function openStops(leg) {
  if (leg.Type !== 'ride') return
  stopsLeg.value = leg
  stopsOpen.value = true
}

/**
 * 車種名稱（例如「自強」）。
 * 後端的 TrainType.Name.Zh_tw 會帶很長的括號補充說明
 * （例如「自強(推拉式自強號且無自行車車廂)」），顯示時只取前半，完整內容放在 title。
 */
function trainTypeText(leg) {
  if (leg.Type !== 'ride') return ''
  const name = leg.TrainType ? nameOf(leg.TrainType.Name) : ''
  if (!name) return ''
  return name.replace(/[（(].*$/, '').trim() || name
}

/** 車種的完整名稱（含括號說明），給 title 提示用 */
function trainTypeFull(leg) {
  if (leg.Type !== 'ride') return ''
  return leg.TrainType ? nameOf(leg.TrainType.Name) : ''
}

/**
 * 列車等級（區間車／對號列車／各站停／直達車）：後端依車種代碼或停靠站分類後給的固定名稱。
 * 這個名稱只有中文，其他語系不顯示（改以車種名稱表示）。
 */
function classLabel(leg) {
  if (leg.Type !== 'ride') return ''
  if (!isChineseLocale()) return ''
  return leg.ClassLabel || ''
}

/** 車種欄位要顯示的文字：車種名稱為主，等級名稱不同時以括號補充 */
function trainClassText(leg) {
  const type = trainTypeText(leg)
  const cls = classLabel(leg)
  if (!type) return cls
  if (!cls || cls === type) return type
  if (cls.includes(type)) return cls
  return `${type}（${cls}）`
}

function headSign(leg) {
  if (leg.Type !== 'ride') return ''
  // HeadSign 只有中文，其他語系改用終點站名稱表示方向
  if (!isChineseLocale() && leg.Destination) {
    return `${t('journey.direction')} ${nameOf(leg.Destination.StationName)}`
  }
  if (leg.HeadSign) return leg.HeadSign
  if (leg.Destination) return `${t('journey.direction')} ${nameOf(leg.Destination.StationName)}`
  return ''
}

const columns = computed(() => [
  { key: 'sect', label: t('journey.col.leg'), class: 'sect' },
  { key: 'time', label: t('journey.col.time'), class: 'time' },
  { key: 'station', label: t('journey.col.station'), class: 'station' },
  { key: 'info', label: t('journey.col.info'), class: 'info' },
  { key: 'line', label: t('journey.col.line'), class: 'line' },
])

const routeText = computed(() =>
  buildRouteText(props.journey, {
    t,
    lineName: (uid) => lineStore.lineName(uid),
  }),
)
</script>

<template>
  <div class="journey-card">
    <div class="header">
      <div class="sub num">
        {{ t('journey.no') }} <span class="val">{{ index + 1 }}</span>
      </div>
      <div class="sub count">
        {{ t('journey.transferCount') }}: <span class="val">{{ journey.TransferCount }}</span>
      </div>
      <div class="sub totalTime">
        {{ t('journey.travelTime') }}: <span class="val">{{ formatDuration(journey.TravelMinutes) }}</span>
      </div>
      <div class="sub startTime">
        {{ t('journey.startTime') }}: <span class="val">{{ journey.DepartureTime }}<span v-if="dayMark(journey.DepartureMinute)" class="day-mark">{{ dayMark(journey.DepartureMinute) }}</span></span>
      </div>
      <div class="sub endTime">
        {{ t('journey.endTime') }}: <span class="val">{{ journey.ArrivalTime }}<span v-if="dayMark(journey.ArrivalMinute)" class="day-mark">{{ dayMark(journey.ArrivalMinute) }}</span></span>
      </div>
      <div v-if="fareTotal" class="sub fare">
        {{ t('journey.fare') }}: <span class="val">{{ fareTotal }}</span>
      </div>
      <div v-if="tagLabels.length" class="tags">
        <train-tag v-for="label in tagLabels" :key="label" effect="dark">{{ label }}</train-tag>
      </div>
    </div>

    <div class="route-text">{{ routeText }}</div>

    <train-table :columns="columns" :data="legs" table-class="journey-table">
      <template #cell-sect="{ index: i }">{{ i + 1 }}</template>

      <template #cell-time="{ row: leg }">
        <button
          v-if="leg.Type === 'ride'"
          type="button"
          class="stops-trigger"
          :title="t('journey.openStops')"
          @click="openStops(leg)"
        >
          <TimeBox
            type="ride"
            :departure-time="leg.DepartureTime"
            :arrival-time="leg.ArrivalTime"
            :departure-mark="dayMark(leg.DepartureMinute)"
            :arrival-mark="dayMark(leg.ArrivalMinute)"
            :duration="formatDuration(leg.TravelMinutes)"
          />
        </button>
        <TimeBox v-else type="walk" :walk-text="t('journey.walkShort', { min: leg.Minutes })" />
      </template>

      <template #cell-station="{ row: leg }">
        <StationBox
          :from-name="nameOf(leg.From?.StationName)"
          :to-name="nameOf(leg.To?.StationName)"
          :color="legColor(leg)"
          :rail="isRail(leg)"
          :walk="leg.Type !== 'ride'"
          :walk-icon="walkerIcon"
          :walk-title="leg.Type !== 'ride' ? t('journey.walkShort', { min: leg.Minutes }) : ''"
        />
      </template>

      <template #cell-info="{ row: leg, index: i }">
        <button
          v-if="leg.Type === 'ride'"
          type="button"
          class="info-box stops-trigger"
          :title="t('journey.openStops')"
          @click="openStops(leg)"
        >
          <div>
            {{ t('journey.trainNo') }}:
            <span :class="{ 'no-train': !leg.TrainNo }">{{ trainLabel(leg) }}</span>
          </div>
          <div v-if="trainClassText(leg)" :title="trainTypeFull(leg)">
            {{ t('journey.trainClass') }}: {{ trainClassText(leg) }}
          </div>
          <div v-if="headSign(leg)">{{ headSign(leg) }}</div>
          <div v-if="typeof leg.Stops === 'number'">{{ t('journey.stops') }}: {{ leg.Stops }}</div>
          <div v-if="leg.DataTier && leg.DataTier !== 'real'" class="derived">
            {{ t('journey.derived') }}
          </div>
          <div v-if="legFare(leg, i)" class="leg-fare" :class="{ joined: legFare(leg, i).joined }">
            {{ legFare(leg, i).text }}
            <span v-if="legFare(leg, i).through" class="leg-fare-through">{{ legFare(leg, i).through }}</span>
          </div>
        </button>
        <div v-else class="info-box">
          <div>{{ t('journey.walk', { min: leg.Minutes }) }}</div>
          <div v-if="walkTarget(leg, i)" class="walk-target">{{ walkTarget(leg, i) }}</div>
          <train-link
            v-for="v in leg.Videos || []"
            :key="v.ID"
            class="video"
            :href="v.Url"
            :title="v.Title || ''"
            target="_blank"
            >{{ t('journey.video') }}</train-link
          >
        </div>
      </template>

      <template #cell-line="{ row: leg }">
        <div v-if="leg.Type === 'ride'" class="line-tags">
          <train-tag :color="legColor(leg)">{{ legLineName(leg) }}</train-tag>
          <train-tag v-for="o in legOtherLines(leg)" :key="o.uid" size="small" effect="plain" :color="o.color">{{ o.name }}</train-tag>
        </div>
      </template>
    </train-table>

    <TrainStopsModal v-model="stopsOpen" :leg="stopsLeg" :week="week" />
  </div>
</template>
