<script setup>
/**
 * 軌道運輸的時刻檢索（第三版），首頁的旅程（TripView）也用這一頁，不同的地方見 composables/useSearchPage.js。三種版面（utils/media useLayout）：
 *   mobile ≤1023：
 *     第一層：還沒查詢時是查詢表單；查出結果後上方藍色帶子（起訖、條件、排序、篩選）＋「路由圖表／路徑」＋換時間列＋圖表。
 *       點圖表一欄 → 第二層；藍框＝目前那張卡（剛查詢是第 1 張，從第二層返回時框住最後看的那張並橫向置中）
 *       「改條件」：查詢表單從上方滑下來（蓋住變暗的結果），按「重新尋找」才查；點遮罩或往上推收起不查
 *     第二層（CardDeck）：整頁一張一張的方案卡，上下滑換卡；網址帶 card=N
 *     第三層（TrainStopsModal page）：點車次從右邊滑進列車時刻表；網址帶 train=車次（公車段是 leg＋段號，開站牌列表 TripBusStops）
 *   mid 1024–1599：左邊查詢表單（黏住）＋中間單欄卡片；右上兩個直立頁籤滑出路由圖表／路徑面板（查出結果時預設打開）
 *   wide ≥1600：左邊查詢表單＋中間單欄卡片＋右邊常駐的路由圖表
 *   桌機的藍框跟著捲動走：捲到哪一張，圖表就框哪一欄並橫向置中；點一欄平滑捲到那張卡片
 * 網址：查詢條件同第二版（m a b w time by startTime endTime r noe noh，首頁多 noc；首頁列首班、末班時是 day，不寫 time、by）；card、train 是畫面狀態，j、on 是分享連結指定的方案與日期（useShareTrip.js），不觸發重新查詢
 */
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { i18n, setLocale } from '@/i18n'
import SearchForm from '@/components/SearchForm.vue'
import EndPicker from '@/components/EndPicker.vue'
import ResultBand from '@/components/ResultBand.vue'
import ResultViews from '@/components/ResultViews.vue'
import TimeShift from '@/components/TimeShift.vue'
import SortChips from '@/components/SortChips.vue'
import FilterSheet from '@/components/FilterSheet.vue'
import CardDeck from '@/components/CardDeck.vue'
import SidePanel from '@/components/SidePanel.vue'
import JourneyVCard from '@/components/JourneyVCard.vue'
import TrainStopsModal from '@/components/TrainStopsModal.vue'
import TripBusStops from '@/components/trip/TripBusStops.vue'
import RoutePicker from '@/components/RoutePicker.vue'
import V3Sheet from '@/components/V3Sheet.vue'
import SavedRoutes from '@/components/SavedRoutes.vue'
import ShareSheet from '@/components/ShareSheet.vue'
import V3Icon from '@/components/V3Icon.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { journeyKeys, weekNames } from '@/stores/search'
import { useTransportStore } from '@/stores/transports'
import { busLegColor, isBusLeg } from '@/utils/busLeg'
import { extraOn, extraQuery, readExtra } from '@/utils/extra'
import { serviceDays, textOn } from '@/utils/format'
import { shiftFromDay } from '@/utils/serviceDay'
import { useLayout, useReducedMotion } from '@/utils/media'
import { useSearchText } from '@/composables/useSearchText'
import { useShareTrip } from '@/composables/useShareTrip'
import { useNearTrips } from '@/composables/useNearTrips'
import { popupOnTop } from '@/composables/useBackClose'
import { useSearchPage, viaText } from '@/composables/useSearchPage'
import { trainLockScroll, trainUnlockScroll } from '@/train_ui_frame/utils'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const stationStore = usePublicStationStore()
const lineStore = usePublicLineStore()
const page = useSearchPage()
const search = page.store()
const transports = useTransportStore()
/** 不能再查：查詢中，或表單有一端還沒選好 */
const blocked = computed(() => search.loading || !search.canSearch)
const layout = useLayout()
const reduced = useReducedMotion()
const isMobile = computed(() => layout.value === 'mobile')
const { line: condLine, count: resultCount } = useSearchText()

const form = search.form
const isTraveler = computed(() => search.isTraveler)
const weekList = computed(() => weekNames())
const pickerOpen = ref(false)
const formOpen = ref(false) // 手機「改條件」
const filterOpen = ref(false) // 手機「篩選」
const panelOpen = ref(false) // 1280 右側面板
const endPicker = ref(null)
/** 表單打開選站的視窗：browse('from'|'to'|'via1'…, end) */
provide('browseStations', (side, end) => endPicker.value.open(side, end))

/** 畫面狀態的網址參數（不是查詢條件，變了不重新查詢） */
const VIEW_KEYS = new Set(['card', 'train', 'j', 'on'])

/** 表單目前狀態對應的網址 query（和 syncUrl 寫入的同一形狀）：用來判斷網址變化是自己寫的還是外面改的 */
function formQuery() {
  const traveler = isTraveler.value
  return {
    m: traveler ? undefined : 'research',
    a: form.from || undefined,
    b: form.to || undefined,
    w: String(form.week),
    time: traveler && !form.day ? form.time : undefined,
    by: form.by !== 'dep' && !form.day ? form.by : undefined,
    day: form.day || undefined,
    startTime: traveler ? undefined : form.start,
    endTime: traveler ? undefined : form.end,
    r: !traveler && search.pickedRoutes.length ? search.pickedRoutes.join(',') : undefined,
    // 不搭的車（extra 位元）：noe＝不搭對號列車、noh＝不搭高鐵、noc＝不搭國道客運（只有旅程），有勾才寫 =1，沒勾省略
    ...extraQuery(form.extra, page.path === '/'),
    ...page.query(form),
  }
}

function queriesEqual(a, b) {
  const keys = new Set([...Object.keys(a || {}), ...Object.keys(b || {})])
  for (const k of keys) {
    if (k === 'lang' || VIEW_KEYS.has(k)) continue
    if (String(a?.[k] ?? '') !== String(b?.[k] ?? '')) return false
  }
  return true
}


const showResults = computed(() => search.searched || search.loading)

/** 自己剛寫進網址的條件：網址變成這個時，不用再套回表單 */
let wrote = null

/**
 * 網址改成這次查詢的條件。keepView：從網址進來的查詢（分享連結）保留 card、train，查完直接打開那張卡片／時刻表；
 * 分享的方案（j）找到後改寫成 card，查詢失敗時留著，重新整理可以再找一次
 */
function syncUrl(query, keepView = false, push = false) {
  wrote = query
  if (keepView) {
    for (const k of VIEW_KEYS) if (route.query[k]) query[k] = route.query[k]
    if (query.j && !search.failure) sharedToCard(query)
  }
  if (push) router.push({ path: page.path, query })
  else router.replace({ path: page.path, query })
}

/** 網址的 j（分享的方案）換成 card：查到的第幾張，找不到就不打開 */
function sharedToCard(query) {
  const i = sharing.take()
  for (const k of ['j', 'on', 'card', 'train']) delete query[k]
  if (i >= 0) query.card = String(i + 1)
}

/**
 * 前一筆瀏覽紀錄的網址條件（不是這一頁時是 null）。畫面上的返回、關閉看它決定：前一筆就是要回去的那一層就退回去，
 * 跟按返回鍵一樣；不是（分享連結直接打開的）才取代現在這一筆
 */
function prevQuery() {
  const back = window.history.state?.back
  const prev = back && router.resolve(back)
  return prev?.name === page.name ? prev.query : null
}

/**
 * 查詢要等後端，等的時候用戶可能已經換頁：離開後不能再改網址，否則會被拉回這一頁。
 * leaving：正在換到別頁（新頁面的 chunk 可能還在下載，這一頁還在畫面上），這時改網址會取消那次換頁；
 * 換頁沒成功、留在這一頁時（載不到、取消）再補做 onStay。
 * 開著選站的視窗時也一樣：網址會疊在視窗那一筆瀏覽紀錄上面，等視窗關掉再改
 */
let gone = false
let leaving = false
let onStay = null
function settleLeave() {
  leaving = false
  const fn = onStay
  onStay = null
  if (fn && !gone && router.currentRoute.value.name === page.name) fn()
}
onBeforeRouteLeave(() => {
  leaving = true
})
const offLeave = [router.afterEach(settleLeave), router.onError(settleLeave)]
onBeforeUnmount(() => {
  gone = true
  offLeave.forEach((off) => off())
})
/** 查完要改網址、捲動畫面的事：還在這一頁才做 */
function ifHere(fn) {
  if (gone || router.currentRoute.value.name !== page.name) return
  if (leaving || popupOnTop()) onStay = fn
  else fn()
}

/** 等結果，回傳送出的條件（formQuery）：等的時候表單可能又改了，網址要寫查的那一個。被新的查詢取代、起訖還沒選好（沒有查）時是 null */
async function ask(run) {
  if (!search.canSearch) return null
  const query = formQuery()
  return (await run) === false ? null : query
}

/** 「改條件」收起時有一端還沒選好：回到打開時的，結果頁的起訖才是完整的 */
let kept = null
watch(formOpen, (v) => {
  if (v) kept = page.saveItem(form)
  else if (!search.canSearch) Object.assign(form, kept)
})

/** 查詢（表單的「尋找」、篩選的「套用」、換時間列、結果上面的切換共用）。switched：從結果上面的切換來的，照它選的查 */
async function doSearch(keepView = false, switched = false) {
  if (keepView !== true && switched !== true) page.settle?.()
  sharing.clear()
  // 少了起訖站時留著表單，錯誤訊息在表單裡
  if (search.canSearch) formOpen.value = false
  // 手機從查詢表單查詢時，結果多寫一筆瀏覽紀錄，返回鍵／上一頁就能回到表單，跟打開卡片、時刻表一樣。之後在結果頁改條件、
  // 換時間、篩選都只取代這一筆，不會越疊越多。桌機不寫（結果與表單在同一頁）
  const fromStart = isMobile.value && keepView !== true && !page.read(route.query)
  const query = await ask(search.run())
  if (!query) return
  rememberSearch()
  ifHere(() => {
    syncUrl(query, keepView === true, fromStart && search.searched)
    afterSearch(keepView === true)
  })
}

/* ---------- 常用路線、最近查詢（只存在這台裝置） ---------- */
const saved = page.saved()
/** 查詢成功（有結果或查無方案，不含失敗）才記進最近查詢 */
function rememberSearch() {
  if (search.searched && !search.failure) saved.addRecent(page.saveItem(search.asked))
}
/** 點常用／最近的一列：填好起訖站，用表單上其他條件查詢 */
function pickSaved(r) {
  Object.assign(form, page.saveItem(r))
  doSearch()
}
/** 星號是表單的那組起訖；有一端還沒選好時，是畫面上查到的那一組 */
const favItem = computed(() => page.saveItem(!search.canSearch && search.searched && !search.failure ? search.asked : form))
const isFav = computed(() => saved.isFav(favItem.value))
const toggleFav = () => saved.toggleFav(favItem.value)

/** 清掉結果、收起滑出的表單／篩選／右側面板，回到搜尋首頁（表單上填好的條件留著） */
function clearResults() {
  formOpen.value = false
  filterOpen.value = false
  panelOpen.value = false
  search.reset()
  window.scrollTo({ top: 0, behavior: 'instant' })
}

/** 手機結果頁左上角返回：清掉結果回到搜尋首頁，表單上填好的條件留著 */
function backToForm() {
  clearResults()
  const prev = prevQuery()
  if (prev && !page.read(prev)) {
    router.back()
    return
  }
  const query = route.query.lang ? { lang: route.query.lang } : {}
  router.replace({ path: page.path, query })
}

/** 以「選擇路由」視窗勾選的路由重新查詢（空陣列＝回到全部路由） */
async function searchRoutes(codes, keepView = false) {
  sharing.clear()
  formOpen.value = false
  const query = await ask(search.searchWithRoutes(codes))
  if (!query) return
  ifHere(() => {
    syncUrl(query, keepView === true)
    afterSearch(keepView === true)
  })
}

/** 查出結果後：選中第 1 張（分享連結帶 card 時選那張）；1280 版面預設打開右側的路由圖表 */
function afterSearch(keepView) {
  current.value = 0
  const toCard = keepView && !!(route.query.card || sharing.found.value)
  if (keepView) showCard()
  if (layout.value === 'mid' && search.visibleJourneys.length && !toCard) {
    search.overviewTab = 'diagram'
    panelOpen.value = true
  }
  if (!toCard) window.scrollTo({ top: 0, behavior: 'instant' })
}

/**
 * 快速重新查詢（比照 ekitan、jorudan）：把時刻往前或往後移 N 分鐘，直接重新查詢。
 * 旅客模式移查詢時刻；研究模式把時段的頭尾一起移。跨過午夜時星期跟著換到前一天或後一天
 */
function shiftHM(hm, delta) {
  const [h, m] = String(hm || '00:00').split(':').map(Number)
  const raw = h * 60 + m + delta
  const v = ((raw % 1440) + 1440) % 1440
  const pad = (n) => String(n).padStart(2, '0')
  return { hm: `${pad(Math.floor(v / 60))}:${pad(v % 60)}`, days: Math.floor(raw / 1440) }
}
/** 列首班、末班時換時間：首班只能往後、末班只能往前，從列出來的那一班算起，回到照時刻查 */
const shiftOnly = computed(() => (!isTraveler.value ? '' : { first: 'after', last: 'before' }[form.day] || ''))
/** 還沒列出方案時沒有起算的時刻 */
const shiftBlocked = computed(() => blocked.value || (!!shiftOnly.value && !(search.day === form.day && search.journeys.length)))
function shiftTime(delta) {
  if (search.loading) return
  if (shiftOnly.value) {
    const next = shiftFromDay(form, search.journeys[0], delta)
    if (!next) return
    Object.assign(form, next, { day: '' })
    doSearch()
    return
  }
  let days
  if (isTraveler.value) {
    ;({ hm: form.time, days } = shiftHM(form.time, delta))
  } else {
    ;({ hm: form.start, days } = shiftHM(form.start, delta))
    form.end = shiftHM(form.end, delta).hm
  }
  if (days) form.week = (((Number(form.week) + days) % 7) + 7) % 7
  if (!isTraveler.value && search.pickedRoutes.length) searchRoutes(search.pickedRoutes)
  else doSearch()
}

/**
 * 查詢時刻沒有可搭的班次時，後端往後找到首班車（出發時刻模式）或往前找到末班車（抵達時刻模式）為起點；
 * 首末班車不在查詢的那一天（例如星期三 02:00 抵達＝星期二深夜的末班車）時，時刻前面加星期
 */
const baseNote = computed(() => {
  const m = search.meta
  // 首班、末班只找得到沒有班次資料的公車：時刻是假設的
  if (m?.no_schedule) return t(`trip.day.assumed.${search.day}`)
  if (!m?.base || !m.base_time) return ''
  const other = m.base_week !== undefined && m.base_week !== null && Number(m.base_week) !== Number(m.week ?? form.week)
  return t(m.base === 'last' ? 'search.result.baseLast' : 'search.result.baseFirst', {
    time: m.search_time,
    base: other ? `${weekList.value[m.base_week]} ${m.base_time}` : m.base_time,
  })
})


/** 視窗上方的條件摘要：讓使用者知道重新查詢會沿用哪些條件 */
const via = computed(() => viaText(t, page, form))
const pickerCond = computed(() => {
  const extras = extraOn(form.extra, page.uses?.(form)).map((x) => t(x.key))
  const cond = t('picker.cond', {
    from: page.endName(form, 'from'),
    to: page.endName(form, 'to'),
    week: weekList.value[form.week],
    start: form.start,
    end: form.end,
    by: form.by === 'dep' ? t('search.result.byDep') : t('search.result.byArr'),
    extra: extras.join('、') || t('picker.noExtra'),
  })
  return [cond, via.value].filter(Boolean).join('・')
})


/** 查詢結果的時刻所在營運日比查詢那一天差幾天（各時刻再依 *Minute 判斷是否跨到前一天、隔天） */
const dayBase = computed(() => serviceDays(search.meta))
const near = useNearTrips({ search, dayBase })
const sharing = useShareTrip({ page, search, dayBase, isMobile, near, onMoved: followShared })
/** 分享的那一班在另一張卡片上：還停在原本選的那張時才換過去，用戶已經換到別張、關掉就不動 */
function followShared(from, to) {
  if (!gone && !leaving && !route.query.train && search.visibleJourneys[cardParam.value] === from) setDeckIndex(search.visibleJourneys.indexOf(to))
}
const resultRoutes = computed(() => search.routeGroups.map((g) => g.key))
/** 列車時刻表要帶的星期：方案所屬營運日 */
function weekOf(journey) {
  return journey?.Week ?? search.meta?.service_week ?? search.meta?.week ?? form.week
}

/* ================= 目前那張卡片 ================= */
/** 圖表的藍框：手機＝第二層最後看的那張；桌機＝捲到的那張 */
const current = ref(0)
watch(
  () => search.visibleJourneys,
  () => {
    if (current.value >= search.visibleJourneys.length) current.value = 0
  },
)

/* ---------- 網址的 card、train ---------- */
const cardParam = computed(() => {
  const n = Number(route.query.card)
  const len = search.visibleJourneys.length
  return Number.isInteger(n) && n >= 1 && n <= len ? n - 1 : -1
})
/** 列車時刻表：card 那張方案裡，車次（沒有車次時是 leg 加段號）相符的搭乘段 */
function legKey(leg, i) {
  return leg.TrainNo ? String(leg.TrainNo) : `leg${i}`
}
const stopsTarget = computed(() => {
  const key = route.query.train
  if (!key || cardParam.value < 0) return null
  const journey = near.shown(search.visibleJourneys[cardParam.value])
  const legs = journey?.Legs || []
  const i = legs.findIndex((leg, n) => leg.Type === 'ride' && legKey(leg, n) === String(key))
  return i >= 0 ? { leg: legs[i], journey } : null
})

function viewQuery(extra) {
  const q = { ...route.query, ...extra }
  for (const k of Object.keys(q)) if (q[k] === undefined || q[k] === null) delete q[k]
  return q
}
/** 打開一層（卡片、時刻表）多寫一筆瀏覽紀錄，手機的返回鍵也能關 */
function pushView(extra) {
  router.push({ path: page.path, query: viewQuery(extra) })
}
/** 關掉 key（card｜train）那一層 */
function popView(key, extra) {
  if (!route.query[key]) return
  const prev = prevQuery()
  if (prev && !prev[key] && queriesEqual(prev, route.query)) router.back()
  else router.replace({ path: page.path, query: viewQuery(extra) })
}

/* ---------- 手機第二層 ---------- */
const deckOpen = computed(() => isMobile.value && cardParam.value >= 0)
function openDeck(i) {
  current.value = i
  pushView({ card: String(i + 1), train: undefined })
}
function setDeckIndex(i) {
  current.value = i
  router.replace({ path: page.path, query: viewQuery({ card: String(i + 1) }) })
}
function closeDeck() {
  if (cardParam.value >= 0) current.value = cardParam.value
  popView('card', { card: undefined, train: undefined })
}
watch(deckOpen, (v, old) => {
  if (v) trainLockScroll()
  else if (old) trainUnlockScroll()
})
onBeforeUnmount(() => {
  if (deckOpen.value) trainUnlockScroll()
})
const deckSubtitle = computed(() => [`${page.endName(form, 'from')} ▶ ${page.endName(form, 'to')}`, condLine.value.split('・')[0], via.value].filter(Boolean).join('・'))

/* ---------- 第三層：列車時刻表 ---------- */
function openStops({ leg, journey }) {
  const j = search.visibleJourneys.findIndex((x) => near.shown(x) === journey)
  const n = (journey?.Legs || []).indexOf(leg)
  if (j < 0 || n < 0) return
  current.value = j
  pushView({ card: String(j + 1), train: legKey(leg, n) })
}
function closeStops(v) {
  if (!v) popView('train', { train: undefined, card: isMobile.value ? route.query.card : undefined })
}
const stopsOpen = computed({ get: () => !!stopsTarget.value && !isBusLeg(stopsTarget.value.leg), set: closeStops })
/** 公車段的第三層是這條路線的站牌列表 */
const busOpen = computed({ get: () => !!stopsTarget.value && isBusLeg(stopsTarget.value.leg), set: closeStops })
/** 關閉動畫期間還要畫著原本的內容 */
const lastStops = ref(null)
watch(stopsTarget, (v) => {
  if (v) lastStops.value = v
}, { flush: 'sync' })
const stopsNow = computed(() => stopsTarget.value || lastStops.value)
const railStops = computed(() => (stopsNow.value && !isBusLeg(stopsNow.value.leg) ? stopsNow.value : null))
const busStops = computed(() => {
  const leg = stopsNow.value?.leg
  if (!isBusLeg(leg)) return { leg: null, view: {} }
  const color = busLegColor(leg)
  return { leg, view: { color, fg: textOn(color), from: leg.DepartureTime, to: leg.ArrivalTime } }
})

/* ---------- 桌機：藍框跟著捲動 ---------- */
const cardsEl = ref(null)
let lockUntil = 0
let raf = 0
function cardEls() {
  return cardsEl.value ? Array.from(cardsEl.value.querySelectorAll('.v3-vc')) : []
}
function onScroll() {
  if (isMobile.value || raf) return
  raf = requestAnimationFrame(() => {
    raf = 0
    if (performance.now() < lockUntil) return
    const els = cardEls()
    if (!els.length) return
    // 視窗上方 35% 那條線碰到的卡片；捲到最底時是最後一張
    const lineY = window.innerHeight * 0.35
    let pick = 0
    els.forEach((el, i) => {
      if (el.getBoundingClientRect().top <= lineY) pick = i
    })
    if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4) pick = els.length - 1
    current.value = pick
  })
}
/* ---------- 桌機左側表單：比視窗高時跟著捲動方向走（往下捲露出搜尋按鈕，往上捲露出車站） ---------- */
const FORM_TOP = 76
const FORM_BOTTOM = 16
const formEl = ref(null)
const formTop = ref(FORM_TOP)
let formH = 0
let lastY = 0
let formRO = null
function formMinTop() {
  return Math.min(FORM_TOP, window.innerHeight - formH - FORM_BOTTOM)
}
function onFormScroll() {
  const y = window.scrollY
  const dy = y - lastY
  lastY = y
  if (!formEl.value) return
  formTop.value = Math.max(formMinTop(), Math.min(FORM_TOP, formTop.value - dy))
}
function measureForm() {
  formH = formEl.value ? formEl.value.offsetHeight : 0
  formTop.value = Math.max(formMinTop(), Math.min(FORM_TOP, formTop.value))
}
watch(formEl, (el) => {
  formRO?.disconnect()
  formRO = null
  if (el && typeof ResizeObserver !== 'undefined') {
    formRO = new ResizeObserver(measureForm)
    formRO.observe(el)
  }
  measureForm()
})
onMounted(() => {
  lastY = window.scrollY
  window.addEventListener('scroll', onFormScroll, { passive: true })
  window.addEventListener('resize', measureForm)
})
onBeforeUnmount(() => {
  formRO?.disconnect()
  window.removeEventListener('scroll', onFormScroll)
  window.removeEventListener('resize', measureForm)
})

onMounted(() => window.addEventListener('scroll', onScroll, { passive: true }))
onBeforeUnmount(() => {
  window.removeEventListener('scroll', onScroll)
  cancelAnimationFrame(raf)
})

/** 點圖表一欄：平滑捲到那張卡片（捲動期間藍框不跟著跳） */
function scrollToCard(i) {
  current.value = i
  const el = cardEls()[i]
  if (!el) return
  lockUntil = performance.now() + 900
  el.scrollIntoView({ behavior: reduced.value ? 'auto' : 'smooth', block: 'start' })
}

/** 網址帶 card（分享的網址、AI 助理的方案卡片）：選中那張，桌機捲過去 */
function showCard() {
  const i = cardParam.value
  if (i < 0) return
  current.value = i
  if (isMobile.value) return
  // 換成另一次查詢的結果時，舊卡片要再過兩格畫面才拿掉（TransitionGroup），拿掉後位置才對
  lockUntil = performance.now() + 900
  setTimeout(() => i === cardParam.value && scrollToCard(i), 60)
}
watch(() => [cardParam.value, layout.value], showCard)

/**
 * 把網址 query 套用到表單並查詢（初次進入與之後手改網址列共用）：
 * 條件相同時沿用既有結果，不重複查詢
 */
// 上次套用過的網址語言參數：初次進入由 i18n 初始化處理，所以從目前網址開始記
let appliedLang = route.query.lang ? String(route.query.lang) : ''
async function applyQuery() {
  const q = route.query
  // 語言參數：只有網址列的 lang 本身改了才跟著切；網址沒變時不動，免得蓋掉使用者在頁首手動選的語言
  const lang = q.lang ? String(q.lang) : ''
  if (lang !== appliedLang) {
    appliedLang = lang
    if (lang && lang !== i18n.global.locale.value) setLocale(lang)
  }
  // 舊網址只有 startTime／endTime（時段）：當研究模式開
  const mode = q.m === 'research' || (!q.time && (q.startTime || q.endTime)) ? 'research' : 'traveler'
  const ends = page.read(q)
  const week = q.w !== undefined ? Number(q.w) : null
  const time = q.time ? String(q.time) : ''
  const by = q.by === 'arr' ? 'arr' : 'dep'
  const start = q.startTime ? String(q.startTime) : ''
  const end = q.endTime ? String(q.endTime) : ''
  const routes = mode === 'research' && q.r ? String(q.r).split(',').filter(Boolean) : []
  // 不搭的車：noe=1 不搭對號列車、noh=1 不搭高鐵、noc=1 不搭國道客運；網址沒帶就是都搭（不沿用表單上次的勾選，同一個網址查出同樣結果）
  const extra = readExtra(q, page.path === '/')

  // 條件有變才重設表單；條件相同時沿用既有結果，不重複查詢
  const same =
    form.extra === extra &&
    form.mode === mode &&
    ends &&
    Object.keys(ends).every((k) => form[k] === ends[k]) &&
    form.week === week &&
    form.by === by &&
    (mode === 'traveler' ? form.day || form.time === time : form.start === start && form.end === end) &&
    search.pickedRoutes.join(',') === routes.join(',')
  // 網址沒帶起訖站（改回 #/、點 logo、點選單的「軌道運輸」）：回到搜尋首頁，清掉結果，表單上填好的條件留著
  if (!ends) {
    if (search.searched || search.loading || search.journeys.length) clearResults()
    return
  }
  if (same && search.journeys.length) {
    if (!q.j) return showCard()
    // 同一個查詢已經在畫面上，又打開分享連結
    const query = { ...q }
    sharedToCard(query)
    return router.replace({ path: page.path, query })
  }
  form.mode = mode
  Object.assign(form, ends)
  form.by = by
  // extra 要在套用指定路由之前設好：指定路由是依起訖站與 extra 選的（routeKey），extra 不同會被清掉
  form.extra = extra
  if (week !== null) form.week = week
  if (time) form.time = time
  if (start) form.start = start
  if (end) form.end = end
  if (routes.length) searchRoutes(routes, true)
  else doSearch(true)
}

onMounted(async () => {
  // 公共資料只載入一次，之後切路由不再重新請求
  await stationStore.ensureLoaded().catch(() => {})
  if (gone) return
  lineStore.ensureLoaded().catch(() => {})
  await applyQuery()
})

// 直接改網址列（hash 參數）也會重新查詢：自己 syncUrl 寫入的不算、card／train 不算，外面改的才動
watch(
  () => route.query,
  (q, old) => {
    // 網址一字不差：是對話視窗多記、退掉的那一筆（useBackClose），表單上改了還沒查的條件不能被蓋掉
    if (JSON.stringify(q) === JSON.stringify(old)) return
    const own = wrote && queriesEqual(q, wrote)
    wrote = null
    // 和表單一樣、結果也還在畫面上才不必查：回到表單時結果清掉了，再按下一頁（或 AI 助理打開同一個查詢）要查出來
    if (own || (!q.j && showResults.value && queriesEqual(q, formQuery()))) return
    applyQuery()
  },
)

/** 卡片的固定 key（換排序時同一個方案不重建，才有移動動畫） */
const cardKeys = computed(() => journeyKeys(search.visibleJourneys))
const byKey = computed(() => (search.meta?.by === 'arr' ? 'arr' : 'dep'))
</script>

<template>
  <div class="v3-sv" :class="`is-${layout}`">
    <!-- ================= 手機 ================= -->
    <template v-if="isMobile">
      <!-- 第一層（還沒查詢）：查詢表單 -->
      <section v-if="!showResults" class="v3-m-start">
        <h1 class="v3-m-start__title">{{ t(page.titleKey) }}</h1>
        <component :is="page.form || SearchForm" variant="sheet" @submit="doSearch" />
        <SavedRoutes variant="sheet" @pick="pickSaved" />
        <router-link to="/about" class="v3-m-start__help">{{ t('hero.help') }}</router-link>
      </section>

      <!-- 第一層（查出結果）：藍色帶子＋圖表／路徑 -->
      <template v-else>
        <ResultBand :fav="isFav" @fav="toggleFav" @edit="formOpen = true" @filter="filterOpen = true" @back="backToForm" />
        <div class="v3-m-body">
          <p v-if="baseNote" class="v3-note is-warn">{{ baseNote }}</p>
          <p v-if="sharing.lost.value" class="v3-note is-warn">{{ sharing.lost.value }}</p>
          <div v-if="!isTraveler && search.pickedRoutes.length" class="v3-picked">
            <span>{{ t('search.picked.banner', { count: search.pickedRoutes.length }) }}</span>
            <button type="button" :disabled="blocked" @click="pickerOpen = true">{{ t('search.picked.change') }}</button>
            <button type="button" :disabled="blocked" @click="searchRoutes([])">{{ t('picker.showAll') }}</button>
          </div>
          <ResultViews
            v-if="search.journeys.length"
            :class="{ 'is-stale': search.loading }"
            :day-base="dayBase"
            :active="current"
            :hint="t('v3.panel.hintMobile')"
            @select="openDeck"
            @pick="pickerOpen = true"
          >
            <template #below-tabs>
              <TimeShift :disabled="shiftBlocked" :only="shiftOnly" @shift="shiftTime" />
              <component :is="page.resultSwitch" v-if="page.resultSwitch" :disabled="blocked" @change="doSearch(false, true)" />
            </template>
          </ResultViews>
          <template v-else-if="search.searched && !search.loading">
            <TimeShift :disabled="shiftBlocked" :only="shiftOnly" @shift="shiftTime" />
            <component :is="page.resultSwitch" v-if="page.resultSwitch" :disabled="blocked" @change="doSearch(false, true)" />
          </template>
          <train-spinner v-if="search.loading" block :text="t('search.loading')" />
          <div v-else-if="search.failure" class="v3-note is-error">
            <b>{{ t('search.result.failed') }}</b>
            <span>{{ search.failure }}</span>
          </div>
          <p v-else-if="search.searched && !search.visibleJourneys.length" class="v3-empty">{{ page.emptyText(t) }}</p>
        </div>
      </template>

      <!-- 改條件：查詢表單從上方滑下來 -->
      <V3Sheet v-model="formOpen" from="top" :head="false" :label="t('search.title')">
        <component :is="page.form || SearchForm" variant="sheet" :button-label="t('v3.form.again')" @submit="doSearch" />
      </V3Sheet>
      <FilterSheet v-model="filterOpen" @apply="doSearch" @pick="pickerOpen = true" />

      <!-- 第二層：一張一張的卡片 -->
      <transition :name="reduced ? 'v3-fade' : 'v3-page'">
        <CardDeck
          v-if="deckOpen"
          :journeys="search.visibleJourneys"
          :index="cardParam"
          :day-base="dayBase"
          :latest-first="search.latestFirst"
          :subtitle="deckSubtitle"
          @update:index="setDeckIndex"
          :notes-of="sharing.notesOf"
          :near="near"
          @close="closeDeck"
          @open-stops="openStops"
          @share="sharing.share"
        />
      </transition>
    </template>

    <!-- ================= 桌機 ================= -->
    <div v-else class="v3-desk">
      <aside ref="formEl" class="v3-desk__form" :style="{ top: `${formTop}px` }">
        <component :is="page.form || SearchForm" variant="panel" @submit="doSearch" />
      </aside>

      <section class="v3-desk__mid">
        <template v-if="showResults">
          <div class="v3-desk__head">
            <div class="v3-desk__title">
              <h1>{{ t('search.result.title') }}</h1>
              <button
                type="button"
                class="v3-favbtn"
                :class="{ 'is-on': isFav }"
                :aria-pressed="isFav"
                :aria-label="t(isFav ? 'v3.saved.unstar' : 'v3.saved.star')"
                :title="t(isFav ? 'v3.saved.unstar' : 'v3.saved.star')"
                @click="toggleFav"
              >
                <V3Icon :name="isFav ? 'starf' : 'star'" :size="18" />
              </button>
              <span v-if="!search.loading" class="v3-desk__count">{{ t('search.result.count', { count: resultCount }) }}</span>
              <p class="v3-desk__cond">{{ condLine }}</p>
            </div>
            <TimeShift class="v3-desk__shift" :disabled="shiftBlocked" :only="shiftOnly" @shift="shiftTime" />
          </div>
          <p v-if="baseNote" class="v3-note is-warn">{{ baseNote }}</p>
          <p v-if="sharing.lost.value" class="v3-note is-warn">{{ sharing.lost.value }}</p>
          <div v-if="!isTraveler && search.pickedRoutes.length" class="v3-picked">
            <span>{{ t('search.picked.banner', { count: search.pickedRoutes.length }) }}</span>
            <button type="button" :disabled="blocked" @click="pickerOpen = true">{{ t('search.picked.change') }}</button>
            <button type="button" :disabled="blocked" @click="searchRoutes([])">{{ t('picker.showAll') }}</button>
          </div>
          <div v-if="search.journeys.length" class="v3-desk__sort">
            <span>{{ t('search.quickSort.title') }}</span>
            <SortChips v-model="search.quickSort" :by="byKey" variant="desk" :disabled="search.loading" />
          </div>
          <component :is="page.resultSwitch" v-if="page.resultSwitch" :disabled="blocked" @change="doSearch(false, true)" />

          <train-spinner v-if="search.loading" block :text="t('search.loading')" />
          <div v-else-if="search.failure" class="v3-note is-error">
            <b>{{ t('search.result.failed') }}</b>
            <span>{{ search.failure }}</span>
          </div>
          <p v-else-if="search.searched && !search.visibleJourneys.length" class="v3-empty">{{ page.emptyText(t) }}</p>

          <div ref="cardsEl" class="v3-desk__cards" :class="{ 'is-stale': search.loading }">
            <!-- 換排序時卡片平移到新位置（FLIP 移動動畫）；查詢中舊結果淡掉、不能點 -->
            <TransitionGroup name="v3-move">
            <JourneyVCard
              v-for="(journey, i) in search.visibleJourneys"
              :id="`journey-${i}`"
              :key="cardKeys[i]"
              :journey="near.shown(journey)"
              :index="i"
              :selected="i === current"
              :day-base="dayBase"
              :latest-first="search.latestFirst"
              :notes="sharing.notesOf(journey)"
              :near="near.view(journey)"
              @open-stops="openStops({ leg: $event, journey: near.shown(journey) })"
              @share="sharing.share(near.shown(journey))"
              @near="near.move(journey, $event)"
              @home="near.home(journey)"
            />
            </TransitionGroup>
          </div>
        </template>
        <div v-else class="v3-desk__intro">
          <h1>{{ t(page.titleKey) }}</h1>
          <p>{{ t(page.leadKey) }}</p>
          <SavedRoutes variant="desk" @pick="pickSaved" />
        </div>
      </section>

      <!-- 寬版：右邊常駐的路由圖表 -->
      <aside v-if="layout === 'wide' && search.journeys.length" class="v3-desk__chart" :class="{ 'is-stale': search.loading }">
        <div class="v3-desk__panel">
          <ResultViews
            :day-base="dayBase"
            :active="current"
            :hint="t('v3.panel.hintWide')"
            @select="scrollToCard"
            @pick="pickerOpen = true"
          />
        </div>
      </aside>

      <!-- 中寬版：右上直立頁籤＋滑出面板 -->
      <SidePanel
        v-if="layout === 'mid' && search.journeys.length"
        v-model="panelOpen"
        :day-base="dayBase"
        :active="current"
        :info="condLine"
        @select="scrollToCard"
        @pick="pickerOpen = true"
      />
    </div>

    <!-- 第三層：列車時刻表（手機從右邊滑進的整頁、桌機 600 寬的對話視窗） -->
    <TrainStopsModal
      v-model="stopsOpen"
      v3
      :page="isMobile"
      :leg="railStops?.leg || null"
      :week="weekOf(railStops?.journey)"
      :on="transports.stationDay(weekOf(railStops?.journey), search.meta).on"
    />
    <TripBusStops v-model="busOpen" :leg="busStops.leg" :view="busStops.view" />

    <RoutePicker
      v-model="pickerOpen"
      :picked="search.pickedRoutes"
      :result-routes="resultRoutes"
      :cond="pickerCond"
      @confirm="searchRoutes"
      @clear="searchRoutes([])"
    />
    <EndPicker ref="endPicker" />
    <ShareSheet :data="sharing.sheet" />
  </div>
</template>
