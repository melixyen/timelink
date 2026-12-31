<script setup>
/**
 * 列車停靠站與時刻的對話視窗（查詢結果的「列車時刻」「列車資訊」欄點下去開啟）。
 *
 * 資料來源（依序）：
 *   1. 搭乘段本身的 StopTimes（journeys 一起回傳：上車站到下車站，含通過站 Pass＝true）
 *   2. 臺鐵、高鐵：GET /txapi/app_train/stops?train=<RunCode>&week=&pass=1 取整班車的全程時刻表，開啟時才查
 * 捷運、輕軌沒有整列車時刻表：只列搭乘區間，不查 app_train/stops；開頭標明只有上下車站是車站時刻表的時刻，
 * 中間各站是依站間行駛時間比例推算（上車站的時刻表本身也是推算時另外說明）
 * 有整班車時刻表時全部列出：搭乘區間醒目顯示，區間以外的車站降低不透明度；
 * 搭乘區間優先用 StopTimes（與查詢結果的時刻一致）。查不到時只列搭乘區間；
 * 兩者都沒有（舊版後端）時只列上下車站。
 * 有到站、離站兩個時刻時分開顯示，只有一個時只顯示那一個；通過站顯示「通過」。
 *
 * Props:
 *   modelValue  開關（v-model）
 *   leg         查詢結果的搭乘段（Legs 裡 Type＝ride 的那一段）
 *   week        這班所屬營運日的星期（0～6，方案的 Week），帶給 app_train/stops
 *   v3          第三版樣式：page＝手機第三層（從右邊滑進的整頁），否則是桌機 600 寬的對話視窗；
 *               上方「只看這段／全線」切換，打開時自動捲到上車站
 *   stationLinks 車站名稱連到該站的車站路線表（#/station?s=&w=）；只連有真實時刻的車站（臺鐵、高鐵全部；捷運只有上下車站）
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/txapi'
import { usePublicLineStore } from '@/stores/publicLine'
import { isChineseLocale, nameOf, textOn } from '@/utils/format'
import V3Sheet from '@/components/V3Sheet.vue'
import V3Icon from '@/components/V3Icon.vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  leg: { type: Object, default: null },
  week: { type: [Number, String], default: null },
  on: { type: String, default: '' }, // 這一天是例假日時的日期（YYYY-MM-DD），站名連到那天的車站時刻表
  v3: { type: Boolean, default: false },
  page: { type: Boolean, default: false },
  stationLinks: { type: Boolean, default: true },
})
const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()
const lineStore = usePublicLineStore()

const open = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
})

const loading = ref(false)
const train = ref(null) // app_train/stops 的結果
const failed = ref(false)
let loadedKey = null // 已查過的代碼與營運日：重開同一班車不再查

/** 查 app_train/stops 用的代碼：新版後端是 RunCode；舊版後端的 Train 也是同一個代碼 */
const runCode = computed(() => props.leg?.RunCode || props.leg?.Train || '')

/** 同一個車次在不同的星期可能停不同的站，換了營運日要重查 */
const runKey = computed(() => `${runCode.value}|${props.week ?? ''}`)

/** 捷運、輕軌（臺鐵、高鐵以外）：沒有整列車時刻表，中間站是推算的 */
const isMetro = computed(() => {
  const leg = props.leg
  if (!leg) return false
  const sys = leg.System || String(leg.LineUID || '').split('-')[0]
  return sys !== 'TRA' && sys !== 'THSR'
})

/** 上車站的時刻也是推算的（文湖線、臺中捷運等只有模擬站別時刻表的路線） */
const boardEstimated = computed(() => {
  const first = segmentRows.value[0]
  return isMetro.value && !!first && ESTIMATE_SOURCES.has(first.Source)
})

async function load() {
  train.value = null
  failed.value = false
  const key = runKey.value
  loadedKey = key
  if (isMetro.value) {
    scrollToRide()
    return
  }
  if (!runCode.value) {
    failed.value = true
    return
  }
  loading.value = true
  try {
    const params = { train: runCode.value, pass: 1 }
    if (props.week !== null && props.week !== '') params.week = props.week
    const res = await api.trainStops(params)
    if (key !== loadedKey) return // 等的時候換成別班車了
    train.value = res.data || null
    if (!train.value || !Array.isArray(train.value.Stops) || !train.value.Stops.length) failed.value = true
  } catch {
    if (key === loadedKey) failed.value = true
  } finally {
    if (key === loadedKey) loading.value = false
  }
  scrollToRide()
}

/** 整班車的時刻表很長時（臺鐵），捲到上車站 */
const listEl = ref(null)
function scrollToRide() {
  nextTick(() => {
    const row = listEl.value?.querySelector('.is-board')
    if (row && typeof row.scrollIntoView === 'function') row.scrollIntoView({ block: 'center' })
  })
}

watch(
  () => [props.modelValue, runKey.value],
  ([v, key]) => {
    if (!v) return
    if (key !== loadedKey) load()
    else scrollToRide()
  },
  { immediate: true },
)

/** 車站名稱的連結（車站路線表）：臺鐵、高鐵每一站都有站別時刻表；捷運推算時刻的中間站不連 */
function stationTo(r) {
  if (!props.stationLinks || !r.uid) return null
  if (isMetro.value && (r.estimate || !r.inRide)) return null
  const query = { s: r.uid }
  if (props.week !== null && props.week !== undefined && props.week !== '') query.w = String(props.week)
  if (props.on) query.on = props.on
  return { path: '/station', query }
}

/** 推算的時刻來源（timetable、terminal 等其他來源都是時刻表上的時刻） */
const ESTIMATE_SOURCES = new Set(['estimate', 'interpolated', 'simulated', 'derived'])

const fromUid = computed(() => props.leg?.From?.StationUID || '')
const toUid = computed(() => props.leg?.To?.StationUID || '')

/** 搭乘區間（上車站到下車站）：StopTimes，沒有時用上下車站兩列 */
const segmentRows = computed(() => {
  const leg = props.leg
  if (!leg) return []
  if (Array.isArray(leg.StopTimes) && leg.StopTimes.length) return leg.StopTimes
  return [
    { StationUID: fromUid.value, StationName: leg.From?.StationName, ArrivalTime: null, DepartureTime: leg.DepartureTime, Source: leg.DepartureSource },
    { StationUID: toUid.value, StationName: leg.To?.StationName, ArrivalTime: leg.ArrivalTime, DepartureTime: null, Source: leg.ArrivalSource },
  ]
})
const segmentIsFallback = computed(() => !(Array.isArray(props.leg?.StopTimes) && props.leg.StopTimes.length))

/**
 * 顯示的列：{ key, uid, name, arr, dep, pass, inRide, board, alight, estimate }
 * 有整班車時刻表時：上車站以前、下車站以後取整班車時刻表，中間用搭乘區間
 */
const rows = computed(() => {
  const seg = segmentRows.value
  const full = train.value?.Stops || []
  let before = []
  let after = []
  let middle = seg
  if (full.length) {
    const i0 = full.findIndex((s) => !s.Pass && s.StationUID === fromUid.value)
    const i1 = i0 < 0 ? -1 : full.findIndex((s, i) => i > i0 && !s.Pass && s.StationUID === toUid.value)
    if (i0 >= 0 && i1 > i0) {
      before = full.slice(0, i0)
      after = full.slice(i1 + 1)
      // 只有上下車站兩列（舊版後端沒有 StopTimes）時，搭乘區間改用整班車時刻表的那一段
      if (segmentIsFallback.value) middle = full.slice(i0, i1 + 1)
    }
  }
  const out = []
  const leg = props.leg || {}
  const push = (s, inRide, idx, len) => {
    const pass = !!s.Pass
    const board = inRide && idx === 0
    const alight = inRide && idx === len - 1
    // 上車站一定有出發時刻、下車站一定有到達時刻（整班車時刻表只有離站時刻時，用查詢結果的時刻補）
    out.push({
      key: `${out.length}-${s.StationUID}`,
      uid: s.StationUID,
      name: nameOf(s.StationName) || s.StationUID,
      arr: pass ? null : s.ArrivalTime || (alight ? leg.ArrivalTime : null) || null,
      dep: pass ? null : s.DepartureTime || (board ? leg.DepartureTime : null) || null,
      pass,
      inRide,
      board,
      alight,
      estimate: !pass && ESTIMATE_SOURCES.has(s.Source),
    })
  }
  before.forEach((s) => push(s, false))
  middle.forEach((s, i) => push(s, true, i, middle.length))
  after.forEach((s) => push(s, false))
  return out
})

/** 第三版：只看這段（搭乘區間）／全線 */
const scope = ref('all')
watch(
  () => props.modelValue,
  (v) => {
    if (v) scope.value = 'all'
  },
)
watch(scope, () => scrollToRide())
const shownRows = computed(() => (scope.value === 'ride' ? rows.value.filter((r) => r.inRide) : rows.value))
const stopCount = computed(() => {
  if (props.leg?.Stops) return props.leg.Stops
  const n = rows.value.filter((r) => r.inRide && !r.pass).length
  return n > 1 ? n - 1 : 0
})
const lineFg = computed(() => textOn(lineColor.value))

const hasOutside = computed(() => rows.value.some((r) => !r.inRide))
const hasPass = computed(() => rows.value.some((r) => r.pass))
const hasEstimate = computed(() => rows.value.some((r) => r.estimate))

/**
 * 時刻：到站、離站都有且不同時分開顯示；只有一個時只顯示那一個。
 * kind＝arr／dep：寬度夠時到站固定在左欄、離站固定在右欄（同一欄上下對齊），寬度不足才上下換行
 */
function times(r) {
  if (r.pass) return []
  const arr = { kind: 'arr', label: t('stops.arr'), value: r.arr }
  const dep = { kind: 'dep', label: t('stops.dep'), value: r.dep }
  if (r.arr && r.dep && r.arr !== r.dep) return [arr, dep]
  if (r.alight && r.arr) return [arr]
  if (r.dep) return [dep]
  if (r.arr) return [arr]
  return []
}

const lineColor = computed(() => (props.leg ? lineStore.lineColor(props.leg.LineUID) : '#999999'))
const lineName = computed(() => {
  const leg = props.leg
  if (!leg) return ''
  if (leg.LineName) return nameOf(leg.LineName)
  return lineStore.lineName(leg.LineUID)
})

/** 車次：只顯示真實車次（TrainNo），捷運等沒有車次時顯示「無車次資訊」 */
const trainNoText = computed(() => props.leg?.TrainNo || train.value?.TrainNo || t('journey.noTrainNo'))

const trainTypeText = computed(() => {
  const leg = props.leg
  const name = leg?.TrainType ? nameOf(leg.TrainType.Name) : ''
  const short = name ? name.replace(/[（(].*$/, '').trim() || name : ''
  const cls = isChineseLocale() ? leg?.ClassLabel || '' : ''
  if (!short) return cls
  if (!cls || cls === short || cls.includes(short)) return cls || short
  return `${short}（${cls}）`
})

const directionText = computed(() => {
  const leg = props.leg
  if (!leg) return ''
  const dest = leg.Destination || train.value?.Destination
  if (dest) return `${t('journey.direction')} ${nameOf(dest.StationName)}`
  return leg.HeadSign || ''
})

const rideText = computed(() => {
  const leg = props.leg
  if (!leg) return ''
  return `${nameOf(leg.From?.StationName)} ${leg.DepartureTime || ''} → ${nameOf(leg.To?.StationName)} ${leg.ArrivalTime || ''}`
})
</script>

<template>
  <V3Sheet v-if="v3" v-model="open" :from="page ? 'right' : 'center'" :head="false" :label="t('stops.title')">
    <div class="v3-ts" :class="page ? 'is-page' : 'is-modal'">
      <header class="v3-ts__top">
        <b>{{ t('stops.title') }}</b>
        <button type="button" class="v3-x" :aria-label="t('common.close')" @click="open = false">
          <V3Icon name="close" :size="18" />
        </button>
      </header>
      <div v-if="leg" class="v3-ts__head">
        <div class="v3-ts__name">
          <span class="v3-lchip" :style="{ background: lineColor, color: lineFg }">{{ lineName }}</span>
          <b>{{ trainTypeText || lineName }} <span class="bc">{{ leg.TrainNo || train?.TrainNo || '' }}</span></b>
          <span v-if="directionText" class="v3-ts__dir">{{ directionText }}</span>
        </div>
        <div class="v3-ts__chips">
          <span v-if="!leg.TrainNo && !train?.TrainNo" class="v3-ts__chip">{{ trainNoText }}</span>
          <span class="v3-ts__chip bc-mix">{{ rideText }}</span>
          <span v-if="stopCount" class="v3-ts__chip">{{ t('train.stopsLabel') }} {{ stopCount }}</span>
        </div>
        <div v-if="hasOutside && !loading" class="v3-seg v3-ts__seg" role="radiogroup" :aria-label="t('stops.title')">
          <button
            type="button"
            role="radio"
            :class="{ 'is-on': scope === 'ride' }"
            :aria-checked="scope === 'ride' ? 'true' : 'false'"
            @click="scope = 'ride'"
          >
            {{ t('v3.stops.ride') }}
          </button>
          <button
            type="button"
            role="radio"
            :class="{ 'is-on': scope === 'all' }"
            :aria-checked="scope === 'all' ? 'true' : 'false'"
            @click="scope = 'all'"
          >
            {{ t('v3.stops.all') }}
          </button>
        </div>
      </div>

      <div ref="listEl" class="v3-ts__body">
        <div v-if="isMetro" class="v3-ts__note is-warn">
          <div>{{ t('stops.metroEstimated') }}</div>
          <div v-if="boardEstimated">{{ t('stops.metroSimulated') }}</div>
        </div>
        <train-spinner v-if="loading" block :text="t('stops.loading')" />
        <template v-else>
          <p v-if="failed" class="v3-ts__note">{{ t('stops.segmentOnly') }}</p>
          <p v-else-if="hasOutside && scope === 'all'" class="v3-ts__note">{{ t('stops.fullLine') }}</p>
          <ol class="v3-stp" :style="{ '--rc': lineColor }">
            <li
              v-for="(r, i) in shownRows"
              :key="r.key"
              :class="{
                'is-ride': r.inRide,
                'is-out': !r.inRide,
                'is-pass': r.pass,
                'is-board': r.board,
                'is-alight': r.alight,
                'is-first': i === 0,
                'is-last': i === shownRows.length - 1,
                'rail-ride': r.inRide && !r.alight,
              }"
            >
              <span class="v3-stp__mark" aria-hidden="true"><i class="r" /><i :class="r.pass ? 'p' : 'd'" /></span>
              <span class="v3-stp__n">
                <RouterLink v-if="stationTo(r)" :to="stationTo(r)" class="v3-stp__link" :title="t('sta.openRouteList', { station: r.name })">{{ r.name }}</RouterLink>
                <template v-else>{{ r.name }}</template>
                <em v-if="r.board" class="on-tag">{{ t('stops.board') }}</em>
                <em v-if="r.alight" class="on-tag">{{ t('stops.alight') }}</em>
              </span>
              <span class="v3-stp__t">
                <span v-if="r.pass" class="v3-stp__pass">{{ t('stops.pass') }}</span>
                <span v-for="x in times(r)" :key="x.kind" class="v3-stp__time" :class="[`is-${x.kind}`, { estimate: r.estimate }]">
                  <small>{{ x.label }}</small><b class="bc">{{ x.value }}</b>
                </span>
              </span>
            </li>
          </ol>
          <p v-if="hasPass || hasEstimate" class="v3-ts__legend">
            <span v-if="hasPass">{{ t('stops.passNote') }}</span>
            <span v-if="hasEstimate">{{ t('stops.estimate') }}</span>
          </p>
        </template>
      </div>
    </div>
  </V3Sheet>
  <train-modal
    v-else v-model="open" :close-label="t('common.close')" body-class="train-stops-body" inset="8% 20%">
    <template #header>
      <div class="train-stops-head">
        <train-tag :color="lineColor">{{ lineName }}</train-tag>
        <span class="title">{{ t('stops.title') }}</span>
      </div>
    </template>

    <div v-if="leg" class="train-stops">
      <div class="train-stops-info">
        <div>
          <span class="label">{{ t('journey.trainNo') }}: </span
          ><span :class="{ muted: !leg.TrainNo && !train?.TrainNo }">{{ trainNoText }}</span>
        </div>
        <div v-if="trainTypeText"><span class="label">{{ t('journey.trainClass') }}: </span>{{ trainTypeText }}</div>
        <div v-if="directionText">{{ directionText }}</div>
        <div class="ride">{{ rideText }}</div>
      </div>

      <train-alert v-if="isMetro" type="warning" show-icon class="train-stops-metro">
        <div>{{ t('stops.metroEstimated') }}</div>
        <div v-if="boardEstimated">{{ t('stops.metroSimulated') }}</div>
      </train-alert>

      <train-spinner v-if="loading" block :text="t('stops.loading')" />
      <template v-else>
        <train-alert v-if="failed" type="info" simple show-icon :title="t('stops.segmentOnly')" />
        <div v-else-if="hasOutside" class="train-stops-hint">{{ t('stops.fullLine') }}</div>

        <ol ref="listEl" class="train-stops-list" :style="{ '--line-color': lineColor }">
          <li
            v-for="r in rows"
            :key="r.key"
            class="train-stops-row"
            :class="{
              'is-ride': r.inRide,
              'is-outside': !r.inRide,
              'is-pass': r.pass,
              'is-board': r.board,
              'is-alight': r.alight,
            }"
          >
            <span class="mark" aria-hidden="true"><span class="dot" /></span>
            <span class="name">
              <RouterLink v-if="stationTo(r)" :to="stationTo(r)" class="v3-stp__link" :title="t('sta.openRouteList', { station: r.name })">{{ r.name }}</RouterLink>
              <template v-else>{{ r.name }}</template>
              <train-tag v-if="r.board" size="small" effect="dark">{{ t('stops.board') }}</train-tag>
              <train-tag v-if="r.alight" size="small" effect="dark">{{ t('stops.alight') }}</train-tag>
            </span>
            <span class="times">
              <span v-if="r.pass" class="pass">{{ t('stops.pass') }}</span>
              <span
                v-for="x in times(r)"
                :key="x.kind"
                class="time"
                :class="[`is-${x.kind}`, { estimate: r.estimate }]"
              >
                <span class="time-label">{{ x.label }}</span>
                <span class="time-value">{{ x.value }}</span>
              </span>
            </span>
          </li>
        </ol>

        <div v-if="hasPass || hasEstimate" class="train-stops-legend">
          <span v-if="hasPass">{{ t('stops.passNote') }}</span>
          <span v-if="hasEstimate">{{ t('stops.estimate') }}</span>
        </div>
      </template>
    </div>
  </train-modal>
</template>
