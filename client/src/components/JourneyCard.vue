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
import TrainFront from '@/components/TrainFront.vue'
import walkerIcon from '@/assets/icons/walker.webp'
import { useIsMobile } from '@/utils/media'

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
/** 手機（≤640px）：每個方案是一張直式卡片（大字時間列＋摘要＋分段列表，每段一張車頭卡），所有文字換行不切字；桌機維持原本的表格（含路線欄），欄位夠寬可以上下比對 */
const isMobile = useIsMobile()
const lineStore = usePublicLineStore()
const infoStore = usePublicInfoStore()
const stationStore = usePublicStationStore()
infoStore.ensureLoaded().catch(() => {})

/** 標記（Fastest、ShortestTime…）改用本地語言；四個代表方案的底色和路由圖表欄底的標籤同色（jc-best--*） */
const tagLabels = computed(() =>
  (props.journey.Tags || []).map((tag) => ({
    tag,
    label: tag === 'Fastest' && props.latestFirst ? t('search.quickSort.latest') : t(`journey.tag.${tag}`),
  })),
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

/**
 * 列車等級（區間車／對號列車／各站停／直達車）：後端依車種代碼或停靠站分類後給的固定名稱。
 * 這個名稱只有中文，其他語系不顯示（改以車種名稱表示）。
 */
function classLabel(leg) {
  if (leg.Type !== 'ride') return ''
  if (!isChineseLocale()) return ''
  return leg.ClassLabel || ''
}

/** 搭乘段所屬系統（TRA、THSR、TRTC、NTDLRT…） */
function systemOf(leg) {
  return leg.System || String(leg.LineUID || '').split('-')[0]
}

/**
 * 車頭行先牌：「往 苗栗」（各語系 train.bound，用終點站名）。
 * 沒有終點站資料時，中文用後端的 HeadSign，其他語系留空（行先牌顯示「—」）
 */
function frontSign(leg) {
  if (leg.Type !== 'ride') return ''
  const dest = nameOf(leg.Destination?.StationName)
  if (dest) return t('train.bound', { station: dest })
  return isChineseLocale() ? leg.HeadSign || '' : ''
}

/** 左欄的行車時間：數字和單位黏在一起（1 小時 45 分 只會在「小時」後換行，不會把「分」單獨擠到下一行） */
function durText(min) {
  return formatDuration(min).replace(/(\d+)\s+/g, '$1\u00a0')
}

/** 臺鐵車種的短名：中文用等級名稱（區間車）或車種（自強、莒光、區間快）；其他語系去掉 Express／Train 字尾（Tze-Chiang、Local） */
function traTypeShort(leg) {
  const type = trainTypeText(leg)
  const cls = classLabel(leg)
  if (isChineseLocale()) {
    if (cls && (!type || cls.includes(type))) return cls
    return type || cls
  }
  const short = type.replace(/\s*[(（][^)）]*[)）]\s*/g, ' ').trim()
  // 英文車種名稱尾端的「Limited Express／Train」和車型編號（Tze-Chiang 3000 的 3000）拿掉，免得跟車次數字連在一起看錯
  const brief = short.replace(/\s+(limited\s+)?(express|train)$/i, '').replace(/\s+\d{3,4}$/, '').trim()
  return brief || short || type
}

/**
 * 車頭名牌：車種＋車次（車次照各語系 train.number 加字尾，中文「1127次」）。
 * 高鐵只寫車次：後端的直達車／各站停是依停靠站推算的，不顯示以免誤會。
 * 捷運、輕軌沒有車次：寫運輸類型（捷運、輕軌），名牌照樣佔位
 */
function plateText(leg) {
  if (leg.Type !== 'ride') return ''
  const sys = systemOf(leg)
  const no = leg.TrainNo ? t('train.number', { no: leg.TrainNo }) : ''
  if (sys === 'THSR') return no || t('diagram.thsr')
  // 英文車種的連字號換成不斷行連字號，名牌太窄時在車種和車次之間換行，不會拆成 Tze- / Chiang
  if (sys === 'TRA') return [traTypeShort(leg).replace(/-/g, '\u2011'), no].filter(Boolean).join(' ') || t('train.tra')
  if (no) return no
  return /LRT$/.test(sys) ? t('train.lrt') : t('train.metro')
}

/** 車頭右下角的票價：與前段同一張票時是淺灰「==」；票價查不到時寫「—」；沒有票價資料時不顯示 */
function frontFare(leg, i) {
  const seg = props.journey.Fare?.Segments?.[leg.FareSegment]
  if (leg.Type !== 'ride' || !seg) return { fare: '', joined: false, title: '', through: '' }
  if (seg.Legs[0] !== i) return { fare: '', joined: true, title: t('journey.fareJoined'), through: '' }
  const price = typeof seg.Price === 'number' ? formatFare(seg.Price) : ''
  return {
    fare: price || '—',
    joined: false,
    title: price ? '' : t('journey.fareNone'),
    through: seg.Legs.length > 1 ? t('journey.fareThrough', { station: nameOf(seg.To?.StationName) }) : '',
  }
}

function frontProps(leg, i) {
  const f = frontFare(leg, i)
  return {
    sign: frontSign(leg),
    lineName: legLineName(leg),
    lineColor: legColor(leg),
    otherLines: legOtherLines(leg),
    plate: plateText(leg),
    plateTitle: t('journey.openStops'),
    stopsLabel: t('train.stopsLabel'),
    stops: typeof leg.Stops === 'number' ? leg.Stops : '',
    fareLabel: t('journey.fare'),
    fare: f.fare,
    fareJoined: f.joined,
    fareTitle: f.title,
  }
}

/**
 * 桌機表格：搭乘段的票價說明。計費段的第一段寫這張票的價格，合併計費（捷運換線不出站、臺鐵區間車接續）時再寫「一張票搭到 X」；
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

/**
 * 桌機表格的車次：只顯示真實車次（臺鐵、高鐵的 TrainNo）。
 * 捷運沒有車次（後端給 null；RunCode 是系統編的查詢代碼，不能當車次顯示），顯示「無車次資訊」
 */
function trainLabel(leg) {
  if (leg.Type !== 'ride') return ''
  return leg.TrainNo || t('journey.noTrainNo')
}

/** 車種的完整名稱（含括號說明），給 title 提示用 */
function trainTypeFull(leg) {
  if (leg.Type !== 'ride') return ''
  return leg.TrainType ? nameOf(leg.TrainType.Name) : ''
}

/**
 * 桌機表格的車種欄位：車種名稱為主，等級名稱不同時以括號補充。
 * 高鐵不寫等級：後端的直達車／各站停是依停靠站推算的，不顯示以免誤會
 */
function trainClassText(leg) {
  const type = trainTypeText(leg)
  const cls = systemOf(leg) === 'THSR' ? '' : classLabel(leg)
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

/** 手機卡片：整個方案的起訖站（第一段的上車站、最後一段的下車站） */
const odText = computed(() => {
  const first = legs.value[0]
  const last = legs.value.at(-1)
  const from = nameOf(first?.From?.StationName)
  const to = nameOf(last?.To?.StationName)
  return from && to ? `${from} → ${to}` : ''
})

const routeText = computed(() =>
  buildRouteText(props.journey, {
    t,
    lineName: (uid) => lineStore.lineName(uid),
  }),
)
</script>

<template>
  <div class="journey-card" :class="{ 'is-compact': isMobile }">
    <!-- 手機：直式卡片。標頭（起訖、大字時間、摘要、標籤）＋分段列表（路線色直條串起來），內容一律換行不截斷 -->
    <template v-if="isMobile">
      <div class="jc-head">
        <div class="jc-od">
          <span class="jc-no">{{ index + 1 }}</span>
          <span v-if="odText" class="jc-od__text">{{ odText }}</span>
        </div>
        <div class="jc-time">
          <b>{{ journey.DepartureTime }}</b><span v-if="dayMark(journey.DepartureMinute)" class="day-mark">{{ dayMark(journey.DepartureMinute) }}</span>
          <span class="jc-arrow" aria-hidden="true">→</span>
          <b>{{ journey.ArrivalTime }}</b><span v-if="dayMark(journey.ArrivalMinute)" class="day-mark">{{ dayMark(journey.ArrivalMinute) }}</span>
        </div>
        <div class="jc-summary">
          <span>{{ t('journey.travelTime') }} <b>{{ formatDuration(journey.TravelMinutes) }}</b></span>
          <span>{{ t('journey.transferCount') }} <b>{{ journey.TransferCount }}</b></span>
          <span v-if="fareTotal">{{ t('journey.fare') }} <b>{{ fareTotal }}</b></span>
        </div>
        <div v-if="tagLabels.length" class="jc-tags">
          <train-tag v-for="it in tagLabels" :key="it.tag" effect="dark" :class="`jc-best--${it.tag}`">{{ it.label }}</train-tag>
        </div>
      </div>

      <ol class="jc-legs">
        <li
          v-for="(leg, i) in legs"
          :key="i"
          class="jc-leg"
          :class="[leg.Type === 'ride' ? 'is-ride' : 'is-walk', { 'is-rail': isRail(leg) }]"
          :style="{ '--leg-color': legColor(leg) || 'var(--train-ui-text-color-secondary)' }"
        >
          <template v-if="leg.Type === 'ride'">
            <div class="jc-stop">
              <span class="jc-stop__time">{{ leg.DepartureTime }}<span v-if="dayMark(leg.DepartureMinute)" class="day-mark">{{ dayMark(leg.DepartureMinute) }}</span></span>
              <span class="jc-stop__name">{{ nameOf(leg.From?.StationName) }}</span>
            </div>
            <div class="jc-ride">
              <span class="jc-ride__dur">{{ durText(leg.TravelMinutes) }}</span>
              <TrainFront v-bind="frontProps(leg, i)" @open="openStops(leg)" />
              <div v-if="leg.DataTier && leg.DataTier !== 'real'" class="derived">{{ t('journey.derived') }}</div>
              <div v-if="frontFare(leg, i).through" class="leg-fare-through">{{ frontFare(leg, i).through }}</div>
            </div>
            <div class="jc-stop">
              <span class="jc-stop__time">{{ leg.ArrivalTime }}<span v-if="dayMark(leg.ArrivalMinute)" class="day-mark">{{ dayMark(leg.ArrivalMinute) }}</span></span>
              <span class="jc-stop__name">{{ nameOf(leg.To?.StationName) }}</span>
            </div>
          </template>
          <div v-else class="jc-walk">
            <img :src="walkerIcon" alt="" class="jc-walk__icon" />
            <div>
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
          </div>
        </li>
      </ol>
    </template>

    <template v-else>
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
        <train-tag v-for="it in tagLabels" :key="it.tag" effect="dark" :class="`jc-best--${it.tag}`">{{ it.label }}</train-tag>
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
    </template>

    <TrainStopsModal v-model="stopsOpen" :leg="stopsLeg" :week="week" />
  </div>
</template>
