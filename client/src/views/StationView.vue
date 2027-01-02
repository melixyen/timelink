<script setup>
/**
 * 車站路線表與日式車站時刻表（同一頁，網址參數決定顯示哪一個）：
 *   #/station?s=<StationUID>[&w=<0～6>]                       車站路線表：經過這站的路線與各方向，點方向進時刻表
 *   #/station?s=<StationUID>&l=<LineUID>&d=<方向>[&w=<0～6>]  這站這條路線這個方向的全日時刻表（日式：每小時一橫排）
 *   再加 &t=<RunCode>                                          打開那班車的列車時刻表（只有臺鐵、高鐵）
 * w（星期，0＝星期日）省略時用現在的營運日（凌晨 04:00 前算前一天）。
 * 只有每一班都是真實時刻（站別或列車時刻表）的方向可以打開；推算的方向在路線表上灰掉。
 * 連結循環：列車時刻表的車站 → 車站路線表 → 車站時刻表 → 列車時刻表 → …
 * 網址 w＝星期幾；on＝例假日的日期（從假日的方案點過來），看那一天的假日班表，自己選星期就拿掉
 * 資料：/txapi/app_station/timetable?station=&week=（整個營運日，不改後端），
 * 臺鐵依列車離開本站以後走的路線分組（utils/stationTimetable）
 * 轉乘站：車站屬於轉乘群組時（/txapi/public_station/detail 的 TransferGroups），路線表下面接著列出
 * 同一個轉乘站其他車站（不限營運單位）的路線與方向，例如臺北的台鐵下面接高鐵、板南線、淡水信義線
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import StationRouteList from '@/components/StationRouteList.vue'
import StationTimetable from '@/components/StationTimetable.vue'
import TrainStopsModal from '@/components/TrainStopsModal.vue'
import V3Icon from '@/components/V3Icon.vue'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { useStationTimetableStore } from '@/stores/stationTimetable'
import { useTransportStore } from '@/stores/transports'
import { apiErrorText } from '@/utils/apiError'
import { nameOf, textOn } from '@/utils/format'
import { useLayout } from '@/utils/media'
import { taipeiNow } from '@/utils/serviceDay'
import { api } from '@/api/txapi'
import { TRAIN_SYSTEMS, buildTraNet, groupStationDepartures, systemOfUid, traMainLine } from '@/utils/stationTimetable'

const route = useRoute()
const router = useRouter()
const { t, locale } = useI18n()
const lineStore = usePublicLineStore()
const stationStore = usePublicStationStore()
const infoStore = usePublicInfoStore()
const store = useStationTimetableStore()
const transports = useTransportStore()
const layout = useLayout()
const isMobile = computed(() => layout.value === 'mobile')

/* ================= 網址參數 ================= */
const stationUid = computed(() => String(route.query.s || ''))
const weekParam = computed(() => {
  const n = Number(route.query.w)
  return route.query.w !== undefined && route.query.w !== '' && Number.isInteger(n) && n >= 0 && n <= 6 ? n : null
})
/** 網址帶的例假日（YYYY-MM-DD；不是例假日就當沒帶） */
const onParam = computed(() => (transports.holidayName(route.query.on) ? String(route.query.on) : ''))
/** 拿去查的日子：例假日的日期、星期幾，都沒有＝今天 */
const dayParam = computed(() => onParam.value || weekParam.value)
const lineParam = computed(() => String(route.query.l || ''))
const dirParam = computed(() => (route.query.d === undefined ? '' : String(route.query.d)))
const trainParam = computed(() => String(route.query.t || ''))

/** 現在的營運日（凌晨 04:00 以前算前一天）與營運日分鐘數 */
function serviceNow() {
  const d = taipeiNow()
  let min = d.getHours() * 60 + d.getMinutes()
  let week = d.getDay()
  if (min < 240) {
    min += 1440
    week = (week + 6) % 7
  }
  return { week, min }
}
const now = ref(serviceNow())
let clock = null
onMounted(() => {
  clock = setInterval(() => (now.value = serviceNow()), 60000)
})
onBeforeUnmount(() => clearInterval(clock))

/* ================= 資料 ================= */
const loading = ref(false)
const error = ref('')
const result = ref(null)
let seq = 0

async function load() {
  const s = stationUid.value
  if (!s) {
    result.value = null
    return
  }
  const my = ++seq
  error.value = ''
  const hit = store.get(s, dayParam.value)
  if (hit) {
    result.value = hit
  } else {
    loading.value = true
  }
  try {
    const out = await store.load(s, dayParam.value)
    if (my === seq) result.value = out
  } catch (e) {
    if (my === seq) {
      result.value = null
      error.value = t('common.loadFailed', { msg: apiErrorText(e) })
    }
  } finally {
    if (my === seq) loading.value = false
  }
}
watch([stationUid, dayParam], load, { immediate: true })

const traIndex = ref(null)
onMounted(() => {
  infoStore.ensureLoaded().catch(() => {})
  lineStore.ensureLoaded().catch(() => {})
  stationStore.ensureLoaded().catch(() => {})
})
// 臺鐵分組要路線站序（路網）；其他系統不用
/* ---------- 同一個轉乘站的其他車站 ---------- */
/** 車站詳細資料（轉乘群組）依車站快取，切星期、進出時刻表都不重查 */
const detailCache = new Map()
const xferMembers = ref([])
let xferSeq = 0
watch(
  stationUid,
  async (uid) => {
    const my = ++xferSeq
    xferMembers.value = []
    if (!uid) return
    try {
      if (!detailCache.has(uid)) detailCache.set(uid, api.stationDetail(uid).then((r) => r.data || null))
      const d = await detailCache.get(uid)
      if (my !== xferSeq) return
      const seen = new Set([uid])
      const out = []
      ;(d?.TransferGroups || []).forEach((g) =>
        (g.Stations || []).forEach((x) => {
          if (!x?.StationUID || seen.has(x.StationUID)) return
          seen.add(x.StationUID)
          out.push({ uid: x.StationUID, system: x.System || systemOfUid(x.StationUID), name: x.StationName })
        }),
      )
      xferMembers.value = out
    } catch {
      detailCache.delete(uid)
    }
  },
  { immediate: true },
)
/** 轉乘站其他車站的全日發車：{ [StationUID]: { data } | { error } } */
const xferResults = ref({})
watch(
  [xferMembers, dayParam],
  ([members, w]) => {
    xferResults.value = {}
    members.forEach((m) => {
      const hit = store.get(m.uid, w)
      if (hit) {
        xferResults.value = { ...xferResults.value, [m.uid]: hit }
        return
      }
      store
        .load(m.uid, w)
        .then((out) => {
          if (xferMembers.value === members && dayParam.value === w) xferResults.value = { ...xferResults.value, [m.uid]: out }
        })
        .catch(() => {
          if (xferMembers.value === members && dayParam.value === w) xferResults.value = { ...xferResults.value, [m.uid]: { error: true } }
        })
    })
  },
  { immediate: true },
)

watch(
  () => systemOfUid(stationUid.value) === 'TRA' || xferMembers.value.some((m) => m.system === 'TRA'),
  (needTra) => {
    if (!needTra || traIndex.value) return
    lineStore
      .loadStationIndex()
      .then((idx) => (traIndex.value = idx || lineStore.stationIndex || {}))
      .catch(() => (traIndex.value = {}))
  },
  { immediate: true },
)
const traNet = computed(() => (traIndex.value ? buildTraNet(traIndex.value, lineStore.lineMeta || {}) : null))

const data = computed(() => result.value?.data || null)
const system = computed(() => data.value?.Station?.System || systemOfUid(stationUid.value))
/** 臺鐵的路網還沒載入時先不分組（避免分組跳動） */
const groupsReady = computed(() => !!data.value && (system.value !== 'TRA' || !!traNet.value))
const groups = computed(() =>
  groupsReady.value ? groupStationDepartures(data.value, { net: traNet.value, lineOrder: (u) => lineStore.lineOrder(u) }) : [],
)

/** 這次看的是星期幾（沒指定時是後端回的營運日） */
const week = computed(() => {
  if (weekParam.value !== null) return weekParam.value
  const w = Number(result.value?.meta?.week)
  return Number.isInteger(w) ? w : now.value.week
})
const isToday = computed(() => week.value === now.value.week)
/** 看的是例假日（網址帶的那天，或沒選星期而今天就是）：節日名稱，列的是例假日的時刻表 */
const holiday = computed(() => onParam.value ? transports.holidayName(onParam.value) : weekParam.value === null ? nameOf(result.value?.meta?.service_holiday?.name) : '')

const stationName = computed(() => {
  const st = data.value?.Station
  if (st?.StationName) return nameOf(st.StationName)
  const s = stationStore.stationMap?.get?.(stationUid.value)
  return s ? nameOf(s.StationName) : stationUid.value
})
const systemName = computed(() => (infoStore.systemName ? infoStore.systemName(system.value) : '') || '')

/* ================= 文字 ================= */
function listJoin(names) {
  const sep = /^(zh|ja)/.test(String(locale.value)) ? '、' : ', '
  return names.join(sep)
}
function dirLabel(g) {
  if (g.system === 'TRA') return t(`sta.dir.tra.${g.dir}`)
  if (g.system === 'THSR') return t(`sta.dir.thsr.${g.dir}`)
  return ''
}
function destText(g) {
  const names = g.dests.slice(0, 3).map((d) => nameOf(d.name)).filter(Boolean)
  const more = g.dests.length > 3 ? '…' : ''
  const base = names.length ? t('train.bound', { station: listJoin(names) + more }) : ''
  return g.via ? `${base}（${t('sta.next', { station: nameOf(g.via.name) })}）` : base
}
function lineChip(uid) {
  const color = lineStore.lineColor(uid)
  return { name: lineStore.lineName(uid), color, fg: textOn(color) }
}
function stationQuery(extra = {}, uid = stationUid.value) {
  const q = { s: uid }
  if (weekParam.value !== null) q.w = String(weekParam.value)
  if (onParam.value) q.on = onParam.value
  return { ...q, ...extra }
}

/* ================= 車站路線表 ================= */
function routeItemsOf(list, uid) {
  return list.map((g) => {
    const c = lineChip(g.line)
    return {
      key: g.key,
      line: g.line,
      lineName: c.name,
      color: c.color,
      fg: c.fg,
      dirLabel: dirLabel(g),
      destText: destText(g),
      count: g.rows.length,
      real: g.real,
      to: { path: '/station', query: stationQuery({ l: g.line, d: g.dir }, uid) },
    }
  })
}
const routeItems = computed(() => routeItemsOf(groups.value, stationUid.value))

/** 轉乘站其他車站的路線表（依轉乘群組裡的順序；臺鐵要等路網載入才分組） */
const xferSections = computed(() =>
  xferMembers.value.map((m) => {
    const r = xferResults.value[m.uid]
    const ready = !!r?.data && (m.system !== 'TRA' || !!traNet.value)
    const list = ready ? groupStationDepartures(r.data, { net: traNet.value, lineOrder: (u) => lineStore.lineOrder(u) }) : []
    return {
      uid: m.uid,
      name: nameOf(r?.data?.Station?.StationName) || nameOf(m.name) || m.uid,
      systemName: (infoStore.systemName ? infoStore.systemName(m.system) : '') || m.system,
      to: { path: '/station', query: stationQuery({}, m.uid) },
      loading: !r || (!!r.data && !ready),
      error: !!r?.error,
      items: routeItemsOf(list, m.uid),
    }
  }),
)

/* ================= 車站時刻表 ================= */
const mode = computed(() => (lineParam.value ? 'table' : 'list'))
const lineGroups = computed(() => groups.value.filter((g) => g.line === lineParam.value))
const group = computed(() => lineGroups.value.find((g) => g.dir === dirParam.value) || null)
const tableLine = computed(() => lineChip(lineParam.value))

/** 整組都走山線或都走海線時，在標題寫一次，格子裡不重複 */
const viaTag = computed(() => {
  const g = group.value
  if (!g || g.system !== 'TRA') return ''
  const set = new Set(g.rows.map((r) => String(r.TripLine || '')).filter((x) => x === '1' || x === '2'))
  return set.size === 1 ? Array.from(set)[0] : ''
})
const viaTagText = computed(() => (viaTag.value === '1' ? t('sta.via.mountainFull') : viaTag.value === '2' ? t('sta.via.coastFull') : ''))

/** 每班車的代表路線（臺鐵；經由只寫這一條，優先順序同查詢結果） */
const mainCache = new Map()
function mainOf(r) {
  return system.value === 'TRA' && traNet.value ? traMainLine(traNet.value, stationUid.value, r, mainCache) : ''
}

function switchDir(g) {
  if (g.dir === dirParam.value) return
  router.replace({ path: '/station', query: stationQuery({ l: g.line, d: g.dir }) })
}
function setWeek(w) {
  if (w === week.value && weekParam.value !== null && !onParam.value) return
  const q = { ...route.query, w: String(w) }
  delete q.t
  delete q.on
  router.replace({ path: '/station', query: q })
}

const tableEl = ref(null)

/* 時刻表模式：站名與方向頁籤捲動時黏在頂部 */
const hdEl = ref(null)
const thEl = ref(null)
const stickTop = ref(0)
const hdH = ref(0)
/** 黏住區塊上緣：桌機在固定的頂端列下面，手機頂端列不固定所以是 0 */
function measureSticky() {
  if (typeof document === 'undefined') return
  const bar = isMobile.value ? null : document.querySelector('.dh3')
  stickTop.value = bar ? Math.round(bar.getBoundingClientRect().height) : 0
  hdH.value = hdEl.value ? Math.round(hdEl.value.getBoundingClientRect().height) : 0
}
/** 頂端被黏住區塊占掉的高度，給捲到目前小時用 */
function stickyOffset() {
  if (mode.value !== 'table') return 0
  measureSticky()
  const th = thEl.value ? thEl.value.getBoundingClientRect().height : 0
  return stickTop.value + hdH.value + Math.round(th)
}
const stickyStyle = computed(() => ({ '--st-top': `${stickTop.value}px`, '--st-hd-h': `${hdH.value}px` }))
let stickyRO = null
onMounted(() => {
  measureSticky()
  if (typeof ResizeObserver !== 'undefined') {
    stickyRO = new ResizeObserver(measureSticky)
    if (hdEl.value) stickyRO.observe(hdEl.value)
    const bar = document.querySelector('.dh3')
    if (bar) stickyRO.observe(bar)
  }
})
onBeforeUnmount(() => stickyRO?.disconnect())
watch([isMobile, mode], () => nextTick(measureSticky))

let scrolledFor = ''
watch(
  () => [group.value?.key, week.value, isToday.value],
  () => {
    const g = group.value
    if (!g || !isToday.value) return
    const key = `${stationUid.value}|${g.key}|${dayParam.value ?? week.value}`
    if (key === scrolledFor) return
    scrolledFor = key
    nextTick(() => tableEl.value?.scrollToNow(stickyOffset))
  },
)

// 換車站、路線、方向時回到頂端（只開關列車時刻表時不動）
watch([stationUid, lineParam, dirParam], () => {
  if (typeof window !== 'undefined') window.scrollTo({ top: 0 })
})

/* ================= 列車時刻表（第三層） ================= */
const trainRow = computed(() => {
  const code = trainParam.value
  if (!code || !data.value) return null
  const rows = data.value.departures || []
  return rows.find((r) => (r.RunCode || r.Train) === code) || null
})
const leg = computed(() => {
  const r = trainRow.value
  if (!r) return null
  return {
    Type: 'ride',
    System: r.System,
    LineUID: group.value?.line || (r.LineUIDs || [])[0] || '',
    RunCode: r.RunCode,
    Train: r.Train,
    TrainNo: r.TrainNo,
    TrainType: r.TrainType,
    Class: r.Class,
    ClassLabel: r.ClassLabel,
    Destination: r.Destination,
    HeadSign: r.HeadSign,
    From: { StationUID: stationUid.value, StationName: data.value?.Station?.StationName },
    To: r.Destination,
    DepartureTime: r.DepartureTime,
    DepartureMinute: r.DepartureMinute,
  }
})
const lastLeg = ref(null)
watch(leg, (v) => {
  if (v) lastLeg.value = v
})
let pushedTrain = false
function openTrain(r) {
  const code = r.RunCode || r.Train
  if (!code || !TRAIN_SYSTEMS.includes(r.System)) return
  pushedTrain = true
  router.push({ path: '/station', query: { ...route.query, t: code } })
}
const trainOpen = computed({
  get: () => !!leg.value,
  set: (v) => {
    if (v) return
    const q = { ...route.query }
    delete q.t
    if (pushedTrain) {
      pushedTrain = false
      router.back()
    } else router.replace({ path: '/station', query: q })
  },
})
watch(trainParam, (v, old) => {
  if (old && !v) pushedTrain = false
})

/* ================= 上一頁 ================= */
const listTo = computed(() => ({ path: '/station', query: stationQuery() }))
/** 時刻表模式：返回鈕回到本站的車站路線表；路線表模式：回上一頁 */
function goBack() {
  const prev = typeof window !== 'undefined' ? window.history.state?.back : null
  if (mode.value === 'table') {
    if (prev && prev === router.resolve(listTo.value).fullPath) router.back()
    else router.push(listTo.value)
  } else if (prev) router.back()
  else router.push('/search')
}
const backLabel = computed(() => (mode.value === 'table' ? t('sta.routeList') : t('sta.back')))
const weeks = [0, 1, 2, 3, 4, 5, 6]
</script>

<template>
  <div class="st-page" :class="{ 'is-table': mode === 'table' }" :style="stickyStyle">
    <header ref="hdEl" class="st-hd">
      <button type="button" class="st-hd__back" :aria-label="backLabel" :title="backLabel" @click="goBack">
        <V3Icon name="back" :size="20" />
      </button>
      <div class="st-hd__name">
        <h1>{{ stationName || t('sta.title') }}</h1>
        <div v-if="systemName || (mode === 'table' && data)" class="st-hd__sub">
          <small v-if="systemName">{{ systemName }}</small>
          <!-- 時刻表模式：路線放在營運單位右邊，不另占一排 -->
          <template v-if="mode === 'table' && data">
            <span class="st-hd__chip" :style="{ background: tableLine.color, color: tableLine.fg }">{{ tableLine.name }}</span>
            <span v-if="viaTagText" class="st-hd__via">{{ viaTagText }}</span>
          </template>
        </div>
      </div>
    </header>

    <div class="st-wk" role="radiogroup" :aria-label="t('sta.week')">
      <button
        v-for="w in weeks"
        :key="w"
        type="button"
        role="radio"
        class="st-wk__b"
        :class="{ 'is-on': w === week, 'is-today': w === now.week, 'is-sun': w === 0, 'is-sat': w === 6 }"
        :aria-checked="w === week ? 'true' : 'false'"
        :aria-label="t(`week.${w}`)"
        :title="w === now.week ? t('sta.today') : t(`week.${w}`)"
        @click="setWeek(w)"
      >
        {{ t(`v3.wdShort.${w}`) }}
      </button>
    </div>

    <p v-if="holiday" class="st-holiday">{{ t('holiday.on', { name: holiday }) }}</p>

    <p v-if="!stationUid" class="st-msg">{{ t('sta.noStation') }}</p>
    <train-spinner v-else-if="loading || (data && !groupsReady)" block :text="t('common.loading')" />
    <train-alert v-else-if="error" type="error" simple>{{ error }}</train-alert>
    <template v-else-if="data">
      <!-- 車站路線表 -->
      <template v-if="mode === 'list'">
        <h2 class="st-sub">{{ t('sta.routeList') }}</h2>
        <p v-if="!groups.length" class="st-msg">{{ t('sta.empty') }}</p>
        <StationRouteList v-else :items="routeItems" />

        <!-- 同一個轉乘站的其他車站（不限營運單位） -->
        <template v-if="xferSections.length">
          <h2 class="st-sub st-sub--xfer">{{ t('sta.xfer') }}</h2>
          <section v-for="x in xferSections" :key="x.uid" class="st-xf">
            <h3 class="st-xf__hd">
              <RouterLink :to="x.to" class="st-xf__name">{{ x.name }}</RouterLink>
              <small>{{ x.systemName }}</small>
            </h3>
            <train-spinner v-if="x.loading" :text="t('common.loading')" />
            <p v-else-if="x.error || !x.items.length" class="st-msg">{{ t('sta.empty') }}</p>
            <StationRouteList v-else :items="x.items" />
          </section>
        </template>
      </template>

      <!-- 車站時刻表 -->
      <template v-else>
        <div ref="thEl" class="st-th">
          <div v-if="lineGroups.length > 1" class="v3-seg st-th__dirs" role="radiogroup" :aria-label="t('journey.direction')" :style="{ gridTemplateColumns: `repeat(${lineGroups.length}, 1fr)` }">
            <button
              v-for="g in lineGroups"
              :key="g.key"
              type="button"
              role="radio"
              :class="{ 'is-on': g.dir === dirParam }"
              :aria-checked="g.dir === dirParam ? 'true' : 'false'"
              @click="switchDir(g)"
            >
              <span v-if="dirLabel(g)">{{ dirLabel(g) }}</span>
              <span class="dst">{{ destText(g) }}</span>
            </button>
          </div>
          <p v-else-if="group" class="st-th__dest">
            <b v-if="dirLabel(group)">{{ dirLabel(group) }}</b> {{ destText(group) }}
          </p>
        </div>

        <p v-if="!group" class="st-msg">{{ t('sta.noGroup') }}</p>
        <p v-else-if="!group.real" class="st-msg">{{ t('sta.notReal') }}</p>
        <StationTimetable
          v-else
          ref="tableEl"
          :rows="group.rows"
          :station="stationUid"
          :line="group.line"
          :via-tag="viaTag"
          :now-minute="isToday ? now.min : null"
          :mobile="isMobile"
          :main-of="mainOf"
          @open-train="openTrain"
        />
      </template>
    </template>

    <TrainStopsModal v-model="trainOpen" v3 :page="isMobile" :leg="leg || lastLeg" :week="week" :on="onParam" />
  </div>
</template>

<style scoped>
.st-page {
  --st-px: 12px;
  max-width: 1180px;
  margin: 0 auto;
  padding: 10px 12px 120px;
}
@media (min-width: 1024px) {
  .st-page {
    padding: 18px 16px 48px;
    --st-px: 16px;
  }
}
.st-hd {
  display: flex;
  align-items: center;
  gap: 8px;
}
/* 時刻表模式：站名、方向頁籤黏在頂部（桌機在頂端列下面），星期列照常捲走 */
.st-page.is-table .st-hd,
.st-page.is-table .st-th {
  position: sticky;
  z-index: 30;
  background: var(--v3-bg, #eef2f7);
  margin-left: calc(-1 * var(--st-px));
  margin-right: calc(-1 * var(--st-px));
  padding-left: var(--st-px);
  padding-right: var(--st-px);
}
.st-page.is-table .st-hd {
  top: var(--st-top, 0px);
  margin-top: -6px;
  padding-top: 6px;
  padding-bottom: 6px;
  margin-bottom: -6px;
}
.st-page.is-table .st-th {
  top: calc(var(--st-top, 0px) + var(--st-hd-h, 0px));
  margin-top: -4px;
  padding-top: 4px;
  padding-bottom: 8px;
  margin-bottom: 2px;
  box-shadow: 0 6px 6px -6px rgba(19, 40, 74, 0.28);
}
.st-hd__back {
  flex: none;
  width: 40px;
  height: 40px;
  display: grid;
  place-items: center;
  border: 0;
  border-radius: 10px;
  background: var(--v3-navy, #13284a);
  color: #fff;
  cursor: pointer;
}
.st-hd__back:focus-visible {
  outline: 3px solid var(--v3-yellow, #ffd36b);
  outline-offset: 2px;
}
.st-hd__name {
  min-width: 0;
}
.st-hd__name h1 {
  margin: 0;
  font-size: 22px;
  line-height: 1.2;
  color: var(--v3-navy, #13284a);
  overflow-wrap: anywhere;
}
.st-hd__name small {
  font-size: 12px;
  color: var(--v3-text-3, #6b7a90);
}
/* 營運單位右邊接路線名稱；名稱長時縮小字、可換行 */
.st-hd__sub {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 3px 6px;
  margin-top: 1px;
}
.st-hd__chip {
  display: inline-block;
  max-width: 100%;
  padding: 1px 8px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  line-height: 1.35;
  overflow-wrap: anywhere;
}
.st-hd__via {
  font-size: 12px;
  font-weight: 700;
  color: var(--v3-text-2, #3c4a5e);
}
.st-wk {
  display: flex;
  gap: 4px;
  margin: 10px 0 12px;
}
.st-wk__b {
  flex: 1;
  min-width: 0;
  max-width: 56px;
  height: 34px;
  border: 1px solid var(--v3-line, #c9d6e8);
  border-radius: 8px;
  background: #fff;
  color: var(--v3-text, #1f2a3d);
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
  position: relative;
}
.st-holiday {
  margin: 0 0 10px;
  color: #c8201a;
  font-size: 13px;
  font-weight: 700;
}
.st-wk__b.is-sun {
  color: #c8201a;
}
.st-wk__b.is-sat {
  color: #1767d1;
}
.st-wk__b.is-today::after {
  content: '';
  position: absolute;
  left: 50%;
  bottom: 3px;
  width: 5px;
  height: 5px;
  margin-left: -2.5px;
  border-radius: 50%;
  background: var(--v3-yellow, #ffd36b);
  box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.25);
}
.st-wk__b.is-on {
  background: var(--v3-navy, #13284a);
  border-color: var(--v3-navy, #13284a);
  color: #fff;
}
.st-wk__b:focus-visible {
  outline: 3px solid var(--v3-yellow, #ffd36b);
  outline-offset: 1px;
}
.st-sub {
  margin: 0 0 8px;
  font-size: 15px;
  color: var(--v3-text-2, #3c4a5e);
}
.st-msg {
  margin: 16px 0;
  padding: 12px 14px;
  border-radius: 10px;
  background: var(--v3-bg, #eef2f7);
  color: var(--v3-text-2, #3c4a5e);
  font-size: 14px;
}
.st-th {
  display: grid;
  gap: 8px;
  margin-bottom: 10px;
}
.st-th__dirs {
  width: 100%;
}
.st-th__dirs button {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 1px;
  line-height: 1.25;
  min-width: 0;
}
.st-th__dirs .dst {
  font-size: 11.5px;
  font-weight: 400;
  overflow-wrap: anywhere;
}
.st-th__dest {
  margin: 0;
  font-size: 14px;
  color: var(--v3-text-2, #3c4a5e);
}
.st-sub--xfer {
  margin-top: 22px;
}
.st-xf {
  margin-top: 12px;
}
.st-xf__hd {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 4px 8px;
  margin: 0 0 6px;
  font-size: 17px;
  line-height: 1.25;
}
.st-xf__name {
  color: var(--v3-navy, #13284a);
  text-decoration: underline;
  text-decoration-color: rgba(23, 103, 209, 0.45);
  text-decoration-thickness: 1.5px;
  text-underline-offset: 3px;
}
.st-xf__name:hover {
  color: var(--v3-blue, #1767d1);
}
.st-xf__hd small {
  font-size: 12px;
  font-weight: 400;
  color: var(--v3-text-3, #6b7a90);
}
</style>
