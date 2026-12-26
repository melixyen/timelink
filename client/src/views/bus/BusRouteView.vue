<script setup>
/**
 * 路線站牌表（二層，開發指引 bus_d2 §7.1）：#/bus/route/<RouteUID>?d=<方向>&sub=<SubRouteUID>&v=<變體>&hl=<StopUID>
 * - 資料只打一次 public_bus_route/detail（快取在 stores/bus.js）；切換去回程、子路線、變體只改網址參數（replace，不進 history）
 * - 同方向可能有多個子路線或共同經營的變體：不寫死兩組，同方向超過一組時多一排切換
 * - hl：從站牌頁點過來時高亮那一站並捲到那裡；沒帶 d 時自動選有那一站的方向
 * - 每站右邊動態欄：20 秒 polling 公車動態（stores/busRealtime.js，經 Proxy 不快取）。預設只打預估到站，
 *   車輛指標用預估秒數推算（inferBusStops）；偏好頁開了「檢視車牌」才另打車輛到離站，顯示實際位置與車牌（同 busp.html）
 * - BusView 用 KeepAlive 保留這頁（每條路線一份）：進站牌頁時只是暫停，地圖藏著不銷毀，回上一頁是同一張地圖。
 *   暫停時網址已經是站牌頁，所以這頁讀的是自己的網址參數 q（只在這頁顯示中時跟著網址更新），不會被站牌頁的參數改掉
 * - 班表（bus_d7）：public_bus_route/timetable 不帶日期一次拿整條路線（stores/bus.js 快取），依方向合併各子路線、前端依日期篩選。
 *   網址 tt=1 打開班表（push）、tday=YYYY-MM-DD 日期（replace，今天起 7 天）、trip=<班次鍵> 打開每班詳細內容（push）；
 *   從每班內容點站名進站牌頁，回上一頁是同一個班表、同一班。子路線沒有首末班欄位（臺北、新北以外）時，首末班改由今天的班表推算
 * - 各站票價：網址帶 hl（從站牌頁、地圖點進來的那站）且在目前這組站序上時，把 hl 當上車站，打一次 public_bus_fare/from
 *   拿後面每一站的全票（stores/bus.js 快取）：上車站標「上車」，後面各站名下方標價格（多種全票顯示範圍、-1＝不售票、算不出留白）。
 *   失敗或整條都算不出時不顯示，站牌清單照舊
 * - 段次緩衝區：public_bus_fare/zones（整條路線一次，stores/bus.js 快取）有這組站序的緩衝區時，清單左側用淺色側邊條標出
 *   （utils/busFareZones.js，起迄站序與站名都對得上才標）；失敗或沒有資料不標
 * - 班表的「起站發車｜本站」：帶 hl 且這個方向算得出那站的時刻才出現（網址 tta=1＝本站，預設起站發車）
 * - 選上車站（選用的附加功能，查法仍以輸入路線編號為主）：站牌清單上方一個小按鈕，打開面板用目前位置找這個方向最近的站
 *   （超過 1 公里會註明距離）或輸入站名篩選；選好寫進網址 hl（replace，同時固定 d、sub、v），票價與「本站」時刻就會出現。
 *   hl 在這組站序上時改顯示「上車：站名 ✕」，✕ 拿掉 hl（和 tta）。終點站、只下車的站不能選。點清單裡的站照舊進站牌頁
 * - to：從起訖查詢點進來時的下車站：標「下車」，上車（hl）到下車之間的站加底色
 * - 起訖查詢的選站模式（網址 odpick=from|to）：上方提示「點一站設為起點／終點」，點站不進站牌頁，
 *   記到 store（bus.odPick）後回上一頁的起訖分頁；起點不能選終點站、只下車的站，終點不能選起點站、只上車的站
 * - 收藏與最近看過（composables/useBusSaved.js，存在這台裝置）：標題列右邊星號切換收藏；載入成功、每次回到這頁時記入最近看過。
 *   路線找不到（資料更新後消失）且收藏或最近看過有它時，在「找不到」訊息旁提供移除
 */
import { computed, nextTick, onActivated, onBeforeUnmount, onDeactivated, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import BusQrPopup from '@/components/bus/BusQrPopup.vue'
import BusMapPopup from '@/components/bus/BusMapPopup.vue'
import BusRouteMap from '@/components/bus/BusRouteMap.vue'
import BusTimetableSheet from '@/components/bus/BusTimetableSheet.vue'
import BusTripSheet from '@/components/bus/BusTripSheet.vue'
import { zoneMarks } from '@/utils/busFareZones'
import { canBoard, distanceParts, filterStops, nearestStops } from '@/utils/busBoardPick'
import { addDays, atStopTable, dayTable, hasStopTimesAt, isDate, taipeiMinute, taipeiToday, tripKey } from '@/utils/busTimetable'
import { hasMapsKey } from '@/utils/googleMaps'
import { closeMapQuery } from '@/utils/busMapRoute'
import V3Sheet from '@/components/V3Sheet.vue'
import { busAltName, busName, useBusStore } from '@/stores/bus'
import { inferBusStops, loadEta } from '@/stores/busRealtime'
import { useUserPreference } from '@/stores/userPreference'
import { apiErrorText } from '@/utils/apiError'
import { formatFare } from '@/utils/format'
import { useBusSaved } from '@/composables/useBusSaved'
import '@/assets/bus.css'

defineOptions({ name: 'BusRouteView' })
const props = defineProps({ routeUid: { type: String, required: true } })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bus = useBusStore()
const pref = useUserPreference()

// 這頁自己的網址參數（KeepAlive 暫停時不跟著別頁的網址變）
const isMine = () => route.params.kind === 'route' && String(route.params.id || '').toUpperCase() === props.routeUid
const active = ref(true)
const q = ref({ ...route.query })
watch(
  () => route.fullPath,
  () => {
    if (active.value && isMine()) q.value = { ...route.query }
  },
)
onActivated(() => {
  active.value = true
  if (isMine()) q.value = { ...route.query }
})
onDeactivated(() => {
  active.value = false
})

const data = ref(bus.peekRoute(props.routeUid) || null)
const loading = ref(!data.value)
const error = ref('')
const notFound = ref(false) // 找不到路線時不給重試

async function load() {
  if (data.value) return
  loading.value = true
  error.value = ''
  try {
    data.value = await bus.getRoute(props.routeUid)
    loadTimetable()
    loadZones()
  } catch (e) {
    notFound.value = e?.payload?.errorCode === 40420
    error.value = e?.payload?.errorCode === 40420 ? t('bus.notFound.route', { id: props.routeUid }) : apiErrorText(e)
  } finally {
    loading.value = false
  }
}
load()

// 班表（整條路線一次；失敗只影響班表與推算的首末班）
const tt = ref(bus.peekTimetable(props.routeUid) || null)
const ttLoading = ref(false)
const ttError = ref('')
async function loadTimetable() {
  if (tt.value || ttLoading.value) return
  ttLoading.value = true
  ttError.value = ''
  try {
    tt.value = await bus.getTimetable(props.routeUid)
  } catch (e) {
    ttError.value = apiErrorText(e)
  } finally {
    ttLoading.value = false
  }
}
if (data.value) loadTimetable()

// 段次緩衝區（補充資訊：失敗就不標，不給重試）
const zonesData = ref(bus.peekFareZones(props.routeUid) || null)
async function loadZones() {
  if (zonesData.value) return
  try {
    zonesData.value = await bus.getFareZones(props.routeUid)
  } catch {
    // 不標
  }
}
if (data.value) loadZones()

const info = computed(() => data.value?.Route || null)
const routeName = computed(() => busName(info.value?.RouteName) || props.routeUid)
// 非中文介面：頁首路線名下方的小字第二名稱（中文名或英文名）
const routeAlt = computed(() => busAltName(info.value?.RouteName))
const scope = computed(() => info.value?.Scope || props.routeUid.slice(0, 3))
const operators = computed(() =>
  [...new Set((info.value?.Operators || []).map((o) => busName(o.OperatorName)).filter(Boolean))].join('、'),
)
// 收藏與最近看過
const saved = useBusSaved()
const savedItem = computed(() =>
  info.value
    ? {
        id: props.routeUid,
        scope: scope.value,
        name: info.value.RouteName || null,
        from: info.value.DepartureStopName || null,
        to: info.value.DestinationStopName || null,
      }
    : null,
)
const isFav = computed(() => saved.isFav('route', props.routeUid))
watch(
  [savedItem, active],
  ([item, on]) => {
    if (item && on) saved.addRecent('route', item)
  },
  { immediate: true },
)
const canRemoveSaved = computed(() => notFound.value && saved.has('route', (x) => x.id === props.routeUid))
const ends = computed(() => {
  const a = busName(info.value?.DepartureStopName)
  const b = busName(info.value?.DestinationStopName)
  return a && b ? `${a} ⇄ ${b}` : a || b
})

const subs = computed(() => data.value?.SubRoutes || [])
const entryKey = (s) => `${s.SubRouteUID}|${s.Variant}`
const lastName = (s) => busName(s.Stops?.[s.Stops.length - 1]?.StopName)
const firstName = (s) => busName(s.Stops?.[0]?.StopName)

/** 依方向分組（0 去程、1 返程；也可能只有一個方向） */
const dirs = computed(() => {
  const map = new Map()
  for (const s of subs.value) {
    if (!map.has(s.Direction)) map.set(s.Direction, [])
    map.get(s.Direction).push(s)
  }
  return [...map.entries()].sort((a, b) => a[0] - b[0]).map(([dir, list]) => ({ dir, list, main: mainOf(list) }))
})
/**
 * 一個方向裡的代表（沒指定子路線時先顯示）：子路線名和路線名相同的 → 子路線代碼以路線代碼開頭的 → 站數最多的。
 * 例：小16 有十組繞駛班次，先顯示 TPE112080；7500 先顯示 7500 而不是 7500D
 */
function mainOf(list) {
  const rn = info.value?.RouteName?.Zh_tw
  const named = list.find((s) => rn && s.SubRouteName?.Zh_tw === rn)
  if (named) return named
  const base = list.find((s) => String(s.SubRouteUID).startsWith(props.routeUid))
  if (base) return base
  return list.reduce((best, s) => ((s.Stops?.length || 0) > (best.Stops?.length || 0) ? s : best), list[0])
}

const hl = computed(() => String(q.value.hl || '').toUpperCase())
const hasStop = (s, uid) => (s.Stops || []).some((x) => x.StopUID === uid)

const curDir = computed(() => {
  const want = q.value.d !== undefined ? Number(q.value.d) : null
  const g = dirs.value.find((x) => x.dir === want)
  if (g) return g
  if (hl.value) {
    const h = dirs.value.find((x) => x.list.some((s) => hasStop(s, hl.value)))
    if (h) return h
  }
  return dirs.value[0] || null
})
const cur = computed(() => {
  const g = curDir.value
  if (!g) return null
  const sub = String(q.value.sub || '').toUpperCase()
  const v = q.value.v !== undefined ? Number(q.value.v) : null
  const hit = g.list.find((s) => s.SubRouteUID === sub && (v === null || s.Variant === v))
  if (hit) return hit
  if (hl.value) {
    const h = g.list.find((s) => hasStop(s, hl.value))
    if (h) return h
  }
  return g.main
})

/** 同方向多組時的切換標籤：子路線名（重複時加業者）＋起訖 */
function entryLabel(s, list) {
  const base = busName(s.SubRouteName) || routeName.value
  const dup = list.filter((x) => (busName(x.SubRouteName) || routeName.value) === base).length > 1
  const op = dup ? (s.Operators || []).map((o) => busName(o.OperatorName)).filter(Boolean).join('、') : ''
  return op ? `${base}（${op}）` : base
}

function pick(dir, s) {
  const query = { ...q.value, d: String(dir) }
  if (s) {
    query.sub = s.SubRouteUID
    query.v = String(s.Variant)
  } else {
    delete query.sub
    delete query.v
  }
  router.replace({ path: route.path, query })
}

const stops = computed(() => cur.value?.Stops || [])

// 各站票價：hl 當上車站（環狀路線取第一次出現的站序）
const fareIdx = computed(() => (hl.value ? stops.value.findIndex((s) => s.StopUID === hl.value) : -1))
const fareParams = computed(() => {
  if (!cur.value || fareIdx.value < 0 || fareIdx.value >= stops.value.length - 1) return null
  if (stops.value[fareIdx.value].StopBoarding === -1) return null // 只可下車的站不能當上車站
  return {
    subroute: cur.value.SubRouteUID,
    direction: cur.value.Direction,
    variant: cur.value.Variant,
    from: hl.value,
    seq: stops.value[fareIdx.value].StopSequence,
  }
})
const fareData = ref(null)
let fareSeq = 0
watch(
  fareParams,
  async (p) => {
    const my = ++fareSeq
    fareData.value = p ? bus.peekFareFrom(p) || null : null
    if (!p || fareData.value) return
    try {
      const d = await bus.getFareFrom(p)
      if (my === fareSeq) fareData.value = d
    } catch {
      // 票價只是補充資訊：失敗就不標，站牌清單照舊
    }
  },
  { immediate: true },
)
const fareOn = computed(() => fareData.value?.FareStatus === 'ok')
// 站序 → 價格文字
const fareBySeq = computed(() => {
  const m = new Map()
  if (!fareOn.value) return m
  for (const x of fareData.value.Stops || []) {
    const txt = fareLabel(x.Price)
    if (txt) m.set(x.StopSequence, txt)
  }
  return m
})
function fareLabel(p) {
  if (p === null || p === undefined) return ''
  const list = (Array.isArray(p) ? p : [p]).filter((x) => typeof x === 'number')
  if (!list.length) return ''
  if (list.every((x) => x < 0)) return t('bus.fare.noSale')
  const ok = list.filter((x) => x >= 0)
  const lo = Math.min(...ok)
  const hi = Math.max(...ok)
  return lo === hi ? formatFare(lo) : `${formatFare(lo)}–${formatFare(hi).replace(/^\D+/, '')}`
}
const bufZ = computed(() => zoneMarks(zonesData.value, cur.value))
const bufNames = computed(() =>
  bufZ.value.zones.map((z) => (z.from === z.to ? busName(z.fromName) : `${busName(z.fromName)}–${busName(z.toName)}`)).join('、'),
)
const fareText2 = (s, i) => (fareOn.value && i > fareIdx.value ? fareBySeq.value.get(s.StopSequence) || '' : '')

// 選上車站（選用；一般還是從站牌頁點進來帶 hl）：在這組站序裡用目前位置找最近的站或用站名篩選，選好寫進網址 hl（replace）
const boardOpen = ref(false)
const boardQ = ref('')
const myPos = ref(null)
const locating = ref(false)
const locMsg = ref('')
const hlOnList = computed(() => fareIdx.value >= 0)

// 起訖查詢點進來的下車站（to）：在上車站之後第一次出現的那一站；沒有上車站時取第一次出現的
const toUid = computed(() => String(q.value.to || '').toUpperCase())
const toIdx = computed(() => {
  if (!toUid.value) return -1
  const from = fareIdx.value >= 0 ? fareIdx.value + 1 : 0
  const i = stops.value.findIndex((s, k) => k >= from && s.StopUID === toUid.value)
  return i
})
const inRide = (i) => fareIdx.value >= 0 && toIdx.value > fareIdx.value && i > fareIdx.value && i < toIdx.value

// 起訖查詢的選站模式
const odPickSide = computed(() => (q.value.odpick === 'from' || q.value.odpick === 'to' ? q.value.odpick : ''))
function odPickOk(s, i) {
  if (odPickSide.value === 'from') return i < stops.value.length - 1 && s.StopBoarding !== -1
  if (odPickSide.value === 'to') return i > 0 && s.StopBoarding !== 1
  return false
}
function backToOd() {
  const back = typeof window !== 'undefined' ? window.history.state?.back : null
  if (back && router.resolve(back).path === '/bus') router.back()
  else router.push({ path: '/bus', query: { m: 'od' } })
}
function onOdPick(e, s, i) {
  if (!odPickSide.value) return
  e.preventDefault()
  e.stopPropagation()
  if (!odPickOk(s, i)) return
  bus.noteCity(`STOP-${s.StopUID}`, s.City)
  bus.odPick = { side: odPickSide.value, spec: `p:${s.StopUID}`, label: t('bus.od.stopOnRoute', { name: busName(s.StopName) || s.StopUID, route: routeName.value }) }
  backToOd()
}
function cancelOdPick() {
  const query = { ...q.value }
  delete query.odpick
  if (window.history.state?.back) backToOd()
  else router.replace({ path: route.path, query })
}
const boardNear = computed(() => (myPos.value ? nearestStops(stops.value, myPos.value.lat, myPos.value.lon, 3) : []))
const boardFar = computed(() => boardNear.value.length > 0 && boardNear.value[0].meters > 1000)
const boardList = computed(() => filterStops(stops.value, boardQ.value, (s) => busName(s.StopName)))
function distText(m) {
  const p = distanceParts(m)
  if (!p) return ''
  return p.unit === 'm' ? t('bus.board.m', { n: p.n }) : t('bus.board.km', { n: p.n })
}
function openBoard() {
  boardQ.value = ''
  locMsg.value = ''
  boardOpen.value = true
}
function locateBoard() {
  if (!navigator.geolocation) {
    locMsg.value = t('bus.board.noGps')
    return
  }
  locating.value = true
  locMsg.value = ''
  navigator.geolocation.getCurrentPosition(
    (pos) => {
      locating.value = false
      myPos.value = { lat: pos.coords.latitude, lon: pos.coords.longitude }
    },
    () => {
      locating.value = false
      locMsg.value = t('bus.board.denied')
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
  )
}
function chooseBoard(i) {
  const s = stops.value[i]
  if (!s || !cur.value || !canBoard(stops.value, i)) return
  const query = { ...q.value, d: String(cur.value.Direction), sub: cur.value.SubRouteUID, v: String(cur.value.Variant), hl: s.StopUID }
  delete query.trip
  boardOpen.value = false
  router.replace({ path: route.path, query })
}
function clearBoard() {
  const query = { ...q.value }
  delete query.hl
  delete query.tta
  delete query.trip
  router.replace({ path: route.path, query })
}

// 公車動態：20 秒 polling（同 busp.html），頁面暫停（KeepAlive）或分頁隱藏時不打
const eta = ref(new Map())
const etaPlates = ref(false) // 這份動態有車輛到離站（檢視車牌）：車輛位置看車牌，不推算
const showPlates = computed(() => !!pref.bus.showPlates)
const etaAt = ref('')
const etaErr = ref(false)
const etaLock = ref(0) // 限流倒數秒數（>0 顯示右下角提示、暫停 polling，同 busp.html apiQueue）
let etaTimer = 0
let etaLockTimer = 0
let etaStaleTimer = 0
let etaSeq = 0
let etaOkAt = 0 // 最後一次成功取得動態的時間（本機時間）
// 動態的識別鍵要含方向：臺北、新北等範圍去回程的 SubRouteUID 相同，只看子路線＋變體會認不出切換了方向
const etaKey = (s) => `${s.SubRouteUID}|${s.Direction}|${s.Variant}`
const ETA_MAX_AGE = 60000
/** 上一次成功超過一分鐘：把動態拿掉，避免把很久之前的動態當成現在的 */
function dropStaleEta() {
  if (eta.value.size && Date.now() - etaOkAt > ETA_MAX_AGE) {
    eta.value = new Map()
    etaPlates.value = false
    etaAt.value = ''
  }
}
async function refreshEta() {
  const sub = cur.value
  if (!sub || !active.value || document.hidden || etaLock.value > 0) return
  const seq = ++etaSeq
  try {
    const r = await loadEta(sub, { plates: showPlates.value })
    if (seq !== etaSeq) return // 已切換子路線（或改了檢視車牌），舊結果丟掉
    eta.value = r.eta
    etaPlates.value = r.plates
    etaAt.value = r.updatedAt ? r.updatedAt.slice(11, 19) : ''
    etaErr.value = false
    etaOkAt = Date.now()
  } catch (e) {
    if (seq !== etaSeq) return
    if (e?.status === 429) enterEtaLock(e.retrySec || 60)
    else etaErr.value = true // 保留上一份動態，只標示更新失敗
  }
}
function enterEtaLock(sec) {
  etaLock.value = sec
  clearInterval(etaLockTimer)
  etaLockTimer = setInterval(() => {
    etaLock.value--
    if (etaLock.value <= 0) {
      clearInterval(etaLockTimer)
      etaLock.value = 0
      refreshEta() // 倒數結束立刻進行下一次 polling
    }
  }, 1000)
}
function startEta() {
  stopEta()
  dropStaleEta()
  refreshEta()
  etaTimer = setInterval(refreshEta, 20000)
  etaStaleTimer = setInterval(dropStaleEta, 5000)
}
function stopEta() {
  if (etaTimer) clearInterval(etaTimer)
  etaTimer = 0
  clearInterval(etaStaleTimer)
  etaStaleTimer = 0
  clearInterval(etaLockTimer)
  etaLock.value = 0
  etaSeq++
}
// 換子路線／方向、或偏好頁改了檢視車牌：清掉舊動態，立刻重打
watch(
  () => (cur.value ? `${etaKey(cur.value)}|${showPlates.value ? 1 : 0}` : ''),
  () => {
    eta.value = new Map()
    etaPlates.value = false
    etaAt.value = ''
    etaErr.value = false
    if (active.value) startEta()
  },
  // 進頁面時路線資料可能已在快取（cur 一開始就有值），要立刻開始 polling
  { immediate: true },
)
watch(active, (on) => (on ? startEta() : stopEta()))
function onVisibility() {
  if (!document.hidden && active.value) {
    dropStaleEta()
    refreshEta()
  }
}
document.addEventListener('visibilitychange', onVisibility)
// KeepAlive 擠掉或離開公車頁時：移除監聽、停掉 polling
onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', onVisibility)
  stopEta()
})
/** 動態顯示（同 busp.html getStopDisplayInfo）：有預估顯示分鐘，否則顯示狀態 */
function etaText(uid) {
  const e = eta.value.get(uid)
  if (!e) return ''
  if (e.minutes !== null) return e.minutes > 0 ? t('bus.rt.minutes', { n: e.minutes }) : t('bus.rt.soon')
  return [t('bus.rt.normal'), t('bus.rt.notDeparted'), t('bus.rt.noStop'), t('bus.rt.lastPassed'), t('bus.rt.noService')][e.status] || ''
}
const etaClass = (uid) => {
  const e = eta.value.get(uid)
  if (!e) return ''
  if (e.minutes === 0) return 'is-soon'
  if (e.minutes !== null) return 'is-min'
  return 'is-status'
}
/** 沒有車牌資料時，用預估秒數推算車輛指標要標在哪些站（stops 的索引） */
const busAt = computed(() => (etaPlates.value ? new Set() : inferBusStops(stops.value, eta.value)))
const times = computed(() => {
  const s = cur.value
  if (!s) return []
  const out = []
  if (s.FirstBusTime || s.LastBusTime) out.push({ k: t('bus.weekday'), v: `${s.FirstBusTime || '—'} – ${s.LastBusTime || '—'}` })
  if (s.HolidayFirstBusTime || s.HolidayLastBusTime)
    out.push({ k: t('bus.holiday'), v: `${s.HolidayFirstBusTime || '—'} – ${s.HolidayLastBusTime || '—'}` })
  return out
})
/** 子路線沒有首末班欄位（臺北、新北以外）：由今天的班表推算這個方向（合併各子路線）的首末班 */
const today = ref(taipeiToday())
const nowMinute = ref(taipeiMinute())
function tick() {
  today.value = taipeiToday()
  nowMinute.value = taipeiMinute()
}
const ttRoute = computed(() => tt.value?.SubRoutes || [])
const ttEmpty = computed(() => !!tt.value && !ttRoute.value.some((s) => s.Trips.length || s.Frequencies.length))
const ttToday = computed(() => (tt.value && curDir.value ? dayTable(tt.value, data.value, curDir.value.dir, today.value) : null))
const ttRow = computed(() => {
  if (times.value.length || !ttToday.value?.hasAny) return null
  const x = ttToday.value
  return { k: t('bus.tt.firstLast'), v: x.first ? `${x.first} – ${x.last}` : t('bus.tt.noService'), text: !x.first }
})
const curOps = computed(() => (cur.value?.Operators || []).map((o) => busName(o.OperatorName)).filter(Boolean).join('、'))

function boardingText(b) {
  if (b === 1) return t('bus.boardOnly')
  if (b === -1) return t('bus.alightOnly')
  return ''
}
const stopTo = (s) => ({ path: `/bus/stop/${s.StopUID}`, query: { r: props.routeUid } })

// 高亮站：畫好後捲到畫面中間
const listEl = ref(null)
watch(
  [() => hl.value, () => cur.value && entryKey(cur.value), loading],
  async () => {
    if (!hl.value || loading.value) return
    await nextTick()
    const el = listEl.value?.querySelector('.is-hl')
    if (el) requestAnimationFrame(() => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
  },
  { immediate: true },
)

// 彈出視窗（不記 history）
const qrOpen = ref(false)
// 地圖開著時網址帶 map=1：打開是 push，點標記進站牌頁後按上一頁會回到地圖，關掉是上一頁
// 地圖存在（mapAlive）只在這頁顯示中時跟著網址變；進站牌頁時維持，地圖藏著，回來直接顯示同一張
const mapAlive = ref(q.value.map === '1')
watch(
  () => q.value.map,
  (m) => {
    mapAlive.value = m === '1'
  },
)
const mapVisible = computed(() => mapAlive.value && active.value)
function openMap() {
  router.push({ path: route.path, query: { ...q.value, map: '1' } })
}
function closeMap() {
  closeMapQuery(router, route, ['map', 'mapAll'])
}
function setMapAll(v) {
  const query = { ...q.value }
  if (v) query.mapAll = '1'
  else delete query.mapAll
  router.replace({ path: route.path, query })
}
// 沒有地圖金鑰時的外連清單（一般的滑出面板）
const mapPopupOpen = computed({
  get: () => mapVisible.value,
  set: (v) => (v ? openMap() : closeMap()),
})
const fareOpen = ref(false)
const fareText = computed(() => busName(data.value?.Fare?.TicketPriceDescription))
const bufferText = computed(() => busName(data.value?.Fare?.FareBufferZoneDescription))
const mapPoints = computed(() =>
  stops.value.map((s, i) => ({
    key: `${s.StopUID}-${i}`,
    name: busName(s.StopName),
    note: `${i + 1}`,
    lat: s.Position?.Lat,
    lon: s.Position?.Lon,
    current: s.StopUID === hl.value,
  })),
)

// Google 地圖（有金鑰時）：目前的方向排第一，其他方向用各自的代表子路線
const useGmap = hasMapsKey()
const toMapStops = (s) =>
  (s?.Stops || []).map((x, i) => ({
    uid: x.StopUID,
    name: busName(x.StopName) || x.StopUID,
    seq: i + 1,
    lat: x.Position?.Lat,
    lon: x.Position?.Lon,
  }))
const mapGroups = computed(() => {
  if (!cur.value) return []
  const out = [{ dir: curDir.value.dir, label: t('bus.toward', { name: lastName(cur.value) }), stops: toMapStops(cur.value) }]
  for (const g of dirs.value) {
    if (g.dir === curDir.value.dir) continue
    out.push({ dir: g.dir, label: t('bus.toward', { name: lastName(g.main) }), stops: toMapStops(g.main) })
  }
  return out
})
function onMapStop(uid) {
  router.push({ path: `/bus/stop/${uid}`, query: { r: props.routeUid } })
}

// 班表、每班詳細內容（網址 tt、tday、trip；頁面暫停時藏起來，回來再顯示）
const ttOpen = computed(() => q.value.tt === '1')
const ttVisible = computed(() => ttOpen.value && active.value)
const ttDate = computed(() => {
  const d = String(q.value.tday || '')
  return isDate(d) && d >= today.value && d <= addDays(today.value, 6) ? d : today.value
})
const ttDirs = computed(() => dirs.value.map((g) => ({ dir: g.dir, label: t('bus.toward', { name: lastName(g.main) }) })))
const ttBase = computed(() => (tt.value && curDir.value ? dayTable(tt.value, data.value, curDir.value.dir, ttDate.value) : null))
// 「起站發車｜本站」：從站牌頁進來（hl），且這個方向算得出那站的時刻（後端 HasStopTimes＋站間時間有那個站序）才給切換；
// 網址 tta=1＝本站，預設起站發車
const ttAtOk = computed(() => !!(hl.value && tt.value && curDir.value && hasStopTimesAt(tt.value, data.value, curDir.value.dir, hl.value)))
const ttAt = computed(() => ttAtOk.value && q.value.tta === '1')
const hlName = computed(() => {
  for (const s of subs.value) {
    const hit = (s.Stops || []).find((x) => x.StopUID === hl.value)
    if (hit) return busName(hit.StopName) || hit.StopUID
  }
  return hl.value
})
const ttTable = computed(() => (ttAt.value ? atStopTable(ttBase.value, tt.value?.OffsetPatterns || {}, hl.value) : ttBase.value))
const ttServices = computed(() => new Map((tt.value?.Services || []).map((s) => [s.ServiceID, s])))
const routeOps = computed(() => {
  const m = new Map()
  for (const o of info.value?.Operators || []) m.set(String(o.OperatorID), o.OperatorName)
  for (const s of subs.value) for (const o of s.Operators || []) if (!m.has(String(o.OperatorID))) m.set(String(o.OperatorID), o.OperatorName)
  return m
})
const tripList = computed(() => (ttTable.value ? [...ttTable.value.freqs, ...ttTable.value.trips] : []))
const tripIndex = computed(() => (q.value.trip ? tripList.value.findIndex((x) => tripKey(x) === q.value.trip) : -1))
const tripItem = computed(() => (tripIndex.value >= 0 ? tripList.value[tripIndex.value] : null))
const tripVisible = computed(() => ttVisible.value && !!tripItem.value)
let clock = 0
watch(
  ttVisible,
  (on) => {
    clearInterval(clock)
    clock = 0
    if (!on) return
    tick()
    loadTimetable()
    clock = setInterval(tick, 30000)
  },
  { immediate: true },
)
onActivated(tick)
onBeforeUnmount(() => clearInterval(clock))

function openTimetable() {
  if (!ttOpen.value) router.push({ path: route.path, query: { ...q.value, tt: '1' } })
}
/** 關掉網址參數：前一筆就是同一頁、只差這些參數的網址就 router.back()，否則 replace 拿掉（同 closeMapQuery） */
function closeKeys(keys) {
  const want = { ...q.value }
  keys.forEach((k) => delete want[k])
  const back = window.history.state?.back
  if (back) {
    const prev = router.resolve(back)
    const same = (a, b) => Object.keys(a).length === Object.keys(b).length && Object.keys(a).every((k) => String(a[k]) === String(b[k]))
    if (prev.path === route.path && same(prev.query, want)) {
      router.back()
      return
    }
  }
  router.replace({ path: route.path, query: want })
}
function closeTimetable() {
  closeKeys(['tt', 'tday', 'tta', 'trip'])
}
function setTtAt(on) {
  const query = { ...q.value }
  if (on) query.tta = '1'
  else delete query.tta
  delete query.trip
  router.replace({ path: route.path, query })
}
function setTtDate(d) {
  const query = { ...q.value }
  if (d === today.value) delete query.tday
  else query.tday = d
  delete query.trip
  router.replace({ path: route.path, query })
}
function openTrip(x) {
  router.push({ path: route.path, query: { ...q.value, trip: tripKey(x) } })
}
function closeTrip() {
  closeKeys(['trip'])
}
function moveTrip(n) {
  const x = tripList.value[tripIndex.value + n]
  if (x) router.replace({ path: route.path, query: { ...q.value, trip: tripKey(x) } })
}

function goBack() {
  if (window.history.state?.back) router.back()
  else router.push('/bus')
}
const qrTitle = computed(() => `${routeName.value}${curDir.value ? ' ' + t('bus.toward', { name: lastName(cur.value) }) : ''}`)
</script>

<template>
  <div class="bus-pg">
    <header class="bus-hd">
      <button type="button" class="bus-hd__back" :aria-label="t('bus.back')" :title="t('bus.back')" @click="goBack">
        <V3Icon name="back" :size="20" />
      </button>
      <div class="bus-hd__main">
        <h1 class="bus-hd__title">
          <span class="bus-hd__badge">
            {{ routeName }}
            <span v-if="routeAlt" class="bus-hd__alt">{{ routeAlt }}</span>
          </span>
          <span v-if="ends" class="bus-hd__ends">{{ ends }}</span>
        </h1>
        <div class="bus-hd__sub">
          <span class="bus-tag" :class="{ 'is-thb': scope === 'THB' }">{{ bus.scopeLabel(scope) }}</span>
          <span v-if="operators">{{ operators }}</span>
        </div>
      </div>
      <button
        v-if="savedItem"
        type="button"
        class="bus-hd__star"
        :class="{ 'is-on': isFav }"
        :aria-pressed="isFav ? 'true' : 'false'"
        :aria-label="t(isFav ? 'bus.saved.unstar' : 'bus.saved.star')"
        :title="t(isFav ? 'bus.saved.unstar' : 'bus.saved.star')"
        @click="saved.toggleFav('route', savedItem)"
      >
        <V3Icon :name="isFav ? 'starf' : 'star'" :size="22" />
      </button>
    </header>

    <train-spinner v-if="loading" block :text="t('common.loading')" />
    <p v-else-if="error" class="bus-msg is-error">
      {{ error }}
      <button v-if="!notFound" type="button" class="bus-retry" @click="load">{{ t('bus.retry') }}</button>
      <button v-if="canRemoveSaved" type="button" class="bus-retry" @click="saved.remove('route', (x) => x.id === routeUid)">
        {{ t('bus.saved.remove') }}
      </button>
    </p>
    <template v-else-if="data">
      <div class="bus-tools">
        <button type="button" class="bus-tool" @click="qrOpen = true"><BusIcon name="qr" :size="16" />{{ t('bus.tool.qr') }}</button>
        <button type="button" class="bus-tool" @click="openMap"><BusIcon name="map" :size="16" />{{ t('bus.tool.map') }}</button>
        <button type="button" class="bus-tool" @click="fareOpen = true"><BusIcon name="ticket" :size="16" />{{ t('bus.tool.fare') }}</button>
        <button type="button" class="bus-tool" @click="openTimetable"><BusIcon name="clock" :size="16" />{{ t('bus.tool.timetable') }}</button>
      </div>

      <p v-if="!dirs.length" class="bus-msg">{{ t('bus.noStops') }}</p>
      <template v-else>
        <!-- 去回程 -->
        <div
          v-if="dirs.length > 1"
          class="v3-seg bus-dirs"
          role="radiogroup"
          :aria-label="t('bus.direction')"
          :style="{ gridTemplateColumns: `repeat(${dirs.length}, minmax(0, 1fr))` }"
        >
          <button
            v-for="g in dirs"
            :key="g.dir"
            type="button"
            role="radio"
            :class="{ 'is-on': curDir && g.dir === curDir.dir }"
            :aria-checked="curDir && g.dir === curDir.dir ? 'true' : 'false'"
            @click="pick(g.dir)"
          >
            {{ t('bus.toward', { name: lastName(g.main) }) }}
          </button>
        </div>
        <p v-else class="bus-dir1">{{ t('bus.toward', { name: lastName(cur) }) }}</p>

        <!-- 同方向的子路線／共同經營變體 -->
        <div v-if="curDir && curDir.list.length > 1" class="bus-vars" role="radiogroup" :aria-label="t('bus.variant')">
          <button
            v-for="s in curDir.list"
            :key="entryKey(s)"
            type="button"
            role="radio"
            class="bus-var"
            :class="{ 'is-on': cur && entryKey(s) === entryKey(cur) }"
            :aria-checked="cur && entryKey(s) === entryKey(cur) ? 'true' : 'false'"
            @click="pick(curDir.dir, s)"
          >
            <b>{{ entryLabel(s, curDir.list) }}</b>
            <small>{{ firstName(s) }} → {{ lastName(s) }}（{{ t('bus.stopsN', { n: s.Stops?.length || 0 }) }}）</small>
          </button>
        </div>

        <div v-if="times.length || ttRow || (curOps && curOps !== operators)" class="bus-card">
          <dl class="bus-kv">
            <template v-for="x in times" :key="x.k">
              <dt>{{ x.k }}</dt>
              <dd>{{ x.v }}</dd>
            </template>
            <template v-if="ttRow">
              <dt>{{ ttRow.k }}</dt>
              <dd :class="{ 'is-text': ttRow.text }">
                {{ ttRow.v }}
                <button type="button" class="bus-tt-src" @click="openTimetable">{{ t('bus.tt.fromTt') }}</button>
              </dd>
            </template>
            <template v-if="curOps && curOps !== operators">
              <dt>{{ t('bus.operator') }}</dt>
              <dd class="is-text">{{ curOps }}</dd>
            </template>
          </dl>
        </div>

        <!-- 選上車站（選用）：沒有上車站時是一個小按鈕，有了改成「上車：站名 ✕」 -->
        <div class="bus-board">
          <template v-if="hlOnList">
            <span class="bus-board__chip">
              {{ t('bus.board.current', { name: busName(stops[fareIdx]?.StopName) || hl }) }}
              <button type="button" class="bus-board__x" :aria-label="t('bus.board.clear')" :title="t('bus.board.clear')" @click="clearBoard">
                <V3Icon name="close" :size="14" />
              </button>
            </span>
            <button type="button" class="bus-board__btn" @click="openBoard">{{ t('bus.board.change') }}</button>
          </template>
          <button v-else type="button" class="bus-board__btn" @click="openBoard">
            <BusIcon name="pin" :size="14" />{{ t('bus.board.pick') }}
          </button>
        </div>
        <p v-if="etaAt || (etaErr && eta.size)" class="bus-rt-note">
          <span v-if="etaAt">{{ t('bus.rt.updatedAt', { time: etaAt }) }}</span>
          <span v-if="etaErr && eta.size" class="is-err">{{ t('bus.rt.failed') }}</span>
        </p>
        <p v-if="fareOn" class="bus-fare-note">{{ t('bus.fare.fromNote', { name: busName(stops[fareIdx]?.StopName) }) }}</p>
        <p v-if="bufZ.zones.length" class="bus-fare-note bus-buf-note">
          <i aria-hidden="true" />{{ t('bus.fare.bufferNote', { names: bufNames }) }}
        </p>
        <div v-if="odPickSide" class="bus-odpick" role="status">
          <span>{{ t(`bus.od.pickHere.${odPickSide}`) }}</span>
          <button type="button" class="bus-odpick__x" @click="cancelOdPick">{{ t('bus.od.cancel') }}</button>
        </div>
        <ol ref="listEl" class="bus-stops" :class="{ 'is-picking': odPickSide }" :aria-label="t('bus.stopList')">
          <li
            v-for="(s, i) in stops"
            :key="`${s.StopUID}-${i}`"
            :class="{
              'is-hl': s.StopUID === hl,
              'is-alight': i === toIdx,
              'is-ride': inRide(i),
              'is-nopick': odPickSide && !odPickOk(s, i),
              'is-first': i === 0,
              'is-last': i === stops.length - 1,
              'is-buf': bufZ.marks.has(i),
              'is-buf-start': bufZ.marks.get(i)?.start,
              'is-buf-end': bufZ.marks.get(i)?.end,
            }"
          >
            <RouterLink :to="stopTo(s)" class="bus-stop" @click.capture="onOdPick($event, s, i)">
              <span class="bus-stop__rail" aria-hidden="true"><i /></span>
              <span class="bus-stop__body">
                <span class="bus-stop__name">{{ busName(s.StopName) || s.StopUID }}</span>
                <span v-if="fareText2(s, i)" class="bus-stop__fare">{{ fareText2(s, i) }}</span>
                <span v-if="bufZ.marks.has(i)" class="v3-sr">{{ t('bus.fare.buffer') }}</span>
                <span v-if="(fareOn && i === fareIdx) || i === toIdx || boardingText(s.StopBoarding) || (s.City && s.City !== scope)" class="bus-stop__tags">
                  <span v-if="fareOn && i === fareIdx" class="bus-tag is-board">{{ t('bus.fare.board') }}</span>
                  <span v-if="i === toIdx" class="bus-tag is-alight">{{ t('bus.od.alight') }}</span>
                  <span v-if="boardingText(s.StopBoarding)" class="bus-tag is-warn">{{ boardingText(s.StopBoarding) }}</span>
                  <span v-if="s.City && s.City !== scope" class="bus-tag is-city">{{ bus.scopeLabel(s.City) }}</span>
                </span>
              </span>
              <span class="bus-stop__rt" :class="etaClass(s.StopUID)">
                <b v-if="etaText(s.StopUID)">{{ etaText(s.StopUID) }}</b>
                <small v-for="plate in eta.get(s.StopUID)?.plates || []" :key="plate">{{ plate }}</small>
                <small v-if="busAt.has(i)" class="bus-stop__bus" :title="t('bus.rt.vehicle')" :aria-label="t('bus.rt.vehicle')">
                  <V3Icon name="bus" :size="13" />
                </small>
              </span>
              <V3Icon name="chevr" :size="14" class="bus-stop__go" />
            </RouterLink>
          </li>
        </ol>
      </template>

      <div v-if="etaLock > 0" class="bus-rt-toast" role="status">
        {{ t('bus.rt.rateLimited', { n: etaLock }) }}
      </div>
      <BusQrPopup v-model="qrOpen" :title="qrTitle" />
      <BusRouteMap
        v-if="useGmap"
        :alive="mapAlive"
        :visible="mapVisible"
        :all="q.mapAll === '1'"
        @close="closeMap"
        @update:all="setMapAll"
        :title="t('bus.map.routeTitle', { name: routeName })"
        :groups="mapGroups"
        :hl="hl"
        :view-key="cur ? `${routeUid}|${entryKey(cur)}` : routeUid"
        @stop="onMapStop"
      />
      <BusMapPopup v-else v-model="mapPopupOpen" :title="t('bus.map.routeTitle', { name: routeName })" :points="mapPoints" />
      <BusTimetableSheet
        :model-value="ttVisible"
        :title="t('bus.tt.title', { route: routeName })"
        :dirs="ttDirs"
        :dir="curDir ? curDir.dir : null"
        :today="today"
        :date="ttDate"
        :now-minute="nowMinute"
        :table="ttTable"
        :loading="ttLoading"
        :error="ttError"
        :empty="ttEmpty"
        :at-name="ttAtOk ? hlName : ''"
        :at="ttAt"
        @update:model-value="(v) => !v && closeTimetable()"
        @update:date="setTtDate"
        @update:at="setTtAt"
        @update:dir="(d) => pick(d)"
        @open="openTrip"
        @retry="loadTimetable"
      />
      <BusTripSheet
        :model-value="tripVisible"
        :item="tripItem"
        :services="ttServices"
        :offsets="tt?.OffsetPatterns || {}"
        :hl="hl"
        :operators="routeOps"
        :date="ttDate"
        :route-name="routeName"
        :has-prev="tripIndex > 0"
        :has-next="tripIndex >= 0 && tripIndex < tripList.length - 1"
        @update:model-value="(v) => !v && closeTrip()"
        @stop="onMapStop"
        @move="moveTrip"
      />
      <V3Sheet v-model="fareOpen" from="bottom" :title="t('bus.fare.title')">
        <div class="bus-pop">
          <p v-if="!fareText && !bufferText" class="bus-pop__text">{{ t('bus.fare.none') }}</p>
          <template v-else>
            <p v-if="fareText" class="bus-pop__text">{{ fareText }}</p>
            <template v-if="bufferText">
              <h3 class="bus-sec">{{ t('bus.fare.buffer') }}</h3>
              <p class="bus-pop__text">{{ bufferText }}</p>
            </template>
          </template>
        </div>
      </V3Sheet>
      <V3Sheet v-model="boardOpen" from="bottom" :title="t('bus.board.pick')">
        <div class="bus-pop bus-bp">
          <p class="bus-bp__hint">{{ t('bus.board.hint', { name: cur ? lastName(cur) : '' }) }}</p>
          <div class="bus-bp__loc">
            <button type="button" class="bus-tool" :disabled="locating" @click="locateBoard">
              <BusIcon name="pin" :size="16" />{{ locating ? t('bus.board.locating') : t('bus.board.locate') }}
            </button>
          </div>
          <p v-if="locMsg" class="bus-bp__msg" role="status">{{ locMsg }}</p>
          <template v-if="boardNear.length">
            <h3 class="bus-sec">{{ t('bus.board.nearest') }}</h3>
            <p v-if="boardFar" class="bus-bp__msg is-warn" role="status">{{ t('bus.board.far', { d: distText(boardNear[0].meters) }) }}</p>
            <ul class="bus-bp__list">
              <li v-for="x in boardNear" :key="`n${x.index}`">
                <button type="button" class="bus-bp__row" :class="{ 'is-on': x.stop.StopUID === hl }" @click="chooseBoard(x.index)">
                  <span class="bus-bp__no">{{ x.index + 1 }}</span>
                  <span class="bus-bp__name">{{ busName(x.stop.StopName) || x.stop.StopUID }}</span>
                  <span class="bus-bp__dist">{{ distText(x.meters) }}</span>
                </button>
              </li>
            </ul>
          </template>
          <label class="bus-search bus-bp__q">
            <V3Icon name="search" :size="18" class="bus-search__ic" />
            <input v-model="boardQ" type="search" class="bus-search__in" :placeholder="t('bus.board.filter')" :aria-label="t('bus.board.filter')" />
          </label>
          <p v-if="boardQ && !boardList.length" class="bus-bp__msg">{{ t('bus.board.none', { q: boardQ }) }}</p>
          <ul v-else class="bus-bp__list">
            <li v-for="x in boardList" :key="`a${x.index}`">
              <button
                type="button"
                class="bus-bp__row"
                :class="{ 'is-on': x.stop.StopUID === hl }"
                :disabled="!x.ok"
                @click="chooseBoard(x.index)"
              >
                <span class="bus-bp__no">{{ x.index + 1 }}</span>
                <span class="bus-bp__name">{{ busName(x.stop.StopName) || x.stop.StopUID }}</span>
                <span v-if="!x.ok" class="bus-bp__why">
                  {{ x.index === stops.length - 1 ? t('bus.board.last') : t('bus.alightOnly') }}
                </span>
              </button>
            </li>
          </ul>
        </div>
      </V3Sheet>
    </template>
  </div>
</template>

<style scoped>
.bus-hd__ends {
  font-size: 16px;
  font-weight: 700;
  color: var(--v3-text);
}
.bus-dirs button {
  padding: 9px 6px;
  font-size: 14px;
  overflow-wrap: anywhere;
}
.bus-dir1 {
  margin: 0;
  padding: 8px 12px;
  border-radius: 9px;
  background: var(--v3-blue-dk);
  color: #fff;
  font-weight: 700;
  font-size: 14px;
  text-align: center;
}
.bus-vars {
  display: flex;
  gap: 6px;
  overflow-x: auto;
  padding-bottom: 2px;
}
.bus-var {
  flex: none;
  max-width: 78%;
  appearance: none;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  border: 1.5px solid var(--v3-line);
  border-radius: 10px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  text-align: left;
  padding: 6px 10px;
  cursor: pointer;
}
.bus-var b {
  font-size: 13.5px;
}
.bus-var small {
  font-size: 11.5px;
  color: var(--v3-text-3);
}
.bus-var.is-on {
  border-color: var(--v3-blue-dk);
  box-shadow: inset 0 0 0 1px var(--v3-blue-dk);
  background: #eef4fd;
}
.bus-var:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.bus-kv dd.is-text {
  font-family: inherit;
  font-size: 13px;
}
.bus-tt-src {
  appearance: none;
  margin-left: 6px;
  border: 0;
  border-radius: 5px;
  background: #e6eefb;
  color: var(--v3-blue-dk);
  font-family: inherit;
  font-size: 11px;
  font-weight: 700;
  line-height: 1.6;
  padding: 0 6px;
  cursor: pointer;
  vertical-align: 1px;
}
.bus-tt-src:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}

.bus-stops {
  list-style: none;
  margin: 0;
  padding: 4px 0;
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 1px 0 var(--v3-line);
}
.bus-stop {
  display: flex;
  align-items: stretch;
  gap: 10px;
  min-height: 48px;
  padding: 0 12px 0 10px;
  color: inherit;
  text-decoration: none;
}
.bus-stop:hover {
  background: #f6f9fd;
}
.bus-stop:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -3px;
}
/* 段次緩衝區：左側淺色側邊條（同一個緩衝區連成一條，頭尾圓角；在高亮站的黃色內框右邊） */
.bus-stops > li {
  position: relative;
}
.bus-stops > li.is-buf::after {
  content: '';
  position: absolute;
  left: 5px;
  top: 0;
  bottom: 0;
  width: 5px;
  background: #f4c98a;
  pointer-events: none;
}
.bus-stops > li.is-buf-start::after {
  top: 6px;
  border-top-left-radius: 3px;
  border-top-right-radius: 3px;
}
.bus-stops > li.is-buf-end::after {
  bottom: 6px;
  border-bottom-left-radius: 3px;
  border-bottom-right-radius: 3px;
}
.bus-buf-note {
  display: flex;
  align-items: baseline;
  gap: 6px;
}
.bus-buf-note i {
  flex: none;
  width: 5px;
  height: 12px;
  border-radius: 3px;
  background: #f4c98a;
  transform: translateY(2px);
}
.is-hl > .bus-stop {
  background: #fff7df;
  box-shadow: inset 4px 0 0 var(--v3-yellow);
}
/* 直線＋站點：線用主藍，起訖站點實心 */
.bus-stop__rail {
  position: relative;
  flex: none;
  width: 18px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.bus-stop__rail::before {
  content: '';
  position: absolute;
  left: 50%;
  top: 0;
  bottom: 0;
  width: 4px;
  margin-left: -2px;
  background: var(--v3-blue);
}
.is-first .bus-stop__rail::before {
  top: 50%;
}
.is-last .bus-stop__rail::before {
  bottom: 50%;
}
.bus-stop__rail i {
  position: relative;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  background: #fff;
  border: 3px solid var(--v3-blue);
}
.is-first .bus-stop__rail i,
.is-last .bus-stop__rail i {
  background: var(--v3-blue);
}
.is-hl .bus-stop__rail i {
  width: 16px;
  height: 16px;
  background: var(--v3-yellow);
  border-color: var(--v3-navy);
}
.bus-stop__body {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 2px 8px;
  padding: 8px 0;
}
.bus-stop__name {
  font-size: 15.5px;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.is-hl .bus-stop__name {
  font-weight: 800;
}
.bus-stop__fare {
  display: block;
  margin-top: 1px;
  font-family: var(--v3-num);
  font-size: 12.5px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  color: var(--v3-text-2);
}
.bus-stop__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.bus-stop__rt {
  flex: none;
  width: 64px;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  justify-content: center;
  gap: 1px;
  text-align: right;
}
.bus-stop__rt b {
  font-size: 13px;
  font-weight: 800;
  color: var(--v3-text-2);
  white-space: nowrap;
}
.bus-stop__rt.is-min b {
  color: var(--v3-blue-dk);
  font-family: var(--v3-num);
  font-size: 15px;
}
.bus-stop__rt.is-soon b {
  color: #c0392b;
}
.bus-stop__rt small {
  font-size: 11px;
  font-weight: 700;
  color: #fff;
  background: var(--v3-navy);
  border-radius: 4px;
  padding: 0 4px;
  white-space: nowrap;
}
.bus-stop__rt small.bus-stop__bus {
  display: inline-flex;
  align-items: center;
  padding: 1px 6px;
  background: var(--v3-blue-dk);
}
.bus-stop__go {
  flex: none;
  align-self: center;
  color: var(--v3-text-3);
}
@media (max-width: 380px) {
  .bus-stop__rt {
    width: 54px;
  }
}

/* 選上車站（選用）：小字按鈕，不和路線編號搜尋搶注意力 */
.bus-board {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 6px 8px;
  margin: 0 2px;
  min-height: 28px;
}
.bus-board__btn {
  appearance: none;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-height: 28px;
  padding: 2px 10px;
  border: 1px dashed var(--v3-line);
  border-radius: 999px;
  background: transparent;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
}
.bus-board__btn:hover {
  border-color: var(--v3-blue);
}
.bus-board__chip {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  min-width: 0;
  max-width: 100%;
  padding: 2px 2px 2px 10px;
  border-radius: 999px;
  background: #fff7df;
  box-shadow: inset 0 0 0 1px var(--v3-yellow);
  color: var(--v3-text);
  font-size: 12.5px;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.bus-board__x {
  appearance: none;
  flex: none;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border: 0;
  border-radius: 50%;
  background: transparent;
  color: var(--v3-text-2);
  cursor: pointer;
}
.bus-board__btn:focus-visible,
.bus-board__x:focus-visible,
.bus-bp__row:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 1px;
}
.bus-bp {
  gap: 10px;
}
.bus-bp__hint,
.bus-bp__msg {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--v3-text-2);
}
.bus-bp__msg.is-warn {
  color: #9a5b00;
}
.bus-bp__loc .bus-tool:disabled {
  opacity: 0.6;
  cursor: default;
}
.bus-bp__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 2px;
}
.bus-bp__row {
  appearance: none;
  width: 100%;
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 44px;
  padding: 6px 10px;
  border: 0;
  border-radius: 9px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.bus-bp__row:hover:not(:disabled) {
  background: #f6f9fd;
}
.bus-bp__row.is-on {
  background: #fff7df;
  box-shadow: inset 4px 0 0 var(--v3-yellow);
}
.bus-bp__row:disabled {
  color: var(--v3-text-3);
  cursor: default;
}
.bus-bp__no {
  flex: none;
  min-width: 24px;
  font-family: var(--v3-num);
  font-size: 12px;
  font-variant-numeric: tabular-nums;
  color: var(--v3-text-3);
  text-align: right;
}
.bus-bp__name {
  flex: 1;
  min-width: 0;
  font-size: 15px;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.bus-bp__dist,
.bus-bp__why {
  flex: none;
  font-size: 12px;
  color: var(--v3-text-3);
  white-space: nowrap;
}
.bus-bp__dist {
  font-family: var(--v3-num);
  font-weight: 600;
  color: var(--v3-text-2);
}

/* 起訖查詢：下車站、乘車區段、選站模式 */
.bus-tag.is-alight {
  background: #d1342f;
  color: #fff;
}
.is-ride > .bus-stop {
  background: #fffbec;
}
.is-alight > .bus-stop {
  background: #fff1ef;
}
.bus-odpick {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 10px;
  background: var(--v3-navy);
  color: #fff;
  font-size: 14px;
  font-weight: 700;
  position: sticky;
  top: 8px;
  z-index: 5;
}
.bus-odpick__x {
  flex: none;
  min-height: 32px;
  padding: 4px 12px;
  border: 1.5px solid rgba(255, 255, 255, 0.6);
  border-radius: 8px;
  background: transparent;
  color: #fff;
  font-weight: 700;
  cursor: pointer;
}
.bus-stops.is-picking .is-nopick > .bus-stop {
  opacity: 0.45;
  cursor: not-allowed;
}
</style>
