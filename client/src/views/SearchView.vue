<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { i18n, setLocale } from '@/i18n'
import StationSelect from '@/components/StationSelect.vue'
import JourneyCard from '@/components/JourneyCard.vue'
import RoutePicker from '@/components/RoutePicker.vue'
import ResultOverview from '@/components/ResultOverview.vue'
import HomeHero from '@/components/HomeHero.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { byOptions, sortOptions, useSearchStore, weekNames } from '@/stores/search'
import { serviceDays } from '@/utils/format'
import { useIsMobile } from '@/utils/media'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const stationStore = usePublicStationStore()
const lineStore = usePublicLineStore()
const search = useSearchStore()

const form = search.form
const pickerOpen = ref(false)

/**
 * 首頁主視覺：還沒查詢時才顯示（查出結果後讓位給結果）。
 * 帶起訖站的分享網址一進來就會查詢，也不顯示，免得閃一下就消失
 */
const showHero = computed(() => !search.searched && !(route.query.a && route.query.b))

/**
 * 手機模式：查詢結果出來後，查詢面板收成一行（起訖站）＋左上角的展開鈕；
 * 點展開鈕才把整塊面板滑出來。
 */
const isMobile = useIsMobile()
const panelOpen = ref(true)
// 查詢失敗時不收合：錯誤訊息在查詢面板裡，收起來就看不到了
const panelCollapsed = computed(
  () => isMobile.value && search.searched && !panelOpen.value && !search.error,
)
/**
 * 展開收合的查詢面板。往下捲後面板是吸頂的，展開時面板回到頁面最上面的原位，
 * 捲動位置卻沒變，畫面上會像面板消失了；所以展開的同時把捲動區捲回頂端，讓展開的表單整塊出現在眼前
 */
const panelRef = ref(null)
async function expandPanel() {
  panelOpen.value = true
  const el = panelRef.value
  if (!el) return
  const scroller = scrollParentOf(el)
  if (scroller.scrollTop <= 0) return
  await nextTick()
  scroller.scrollTo({ top: 0, behavior: 'smooth' })
}
const fromName = computed(() => stationStore.stationName(form.from) || form.from)
const toName = computed(() => stationStore.stationName(form.to) || form.to)

const isNoExpress = computed({
  get: () => (form.extra & 1) === 1,
  set: (v) => {
    form.extra = v ? form.extra | 1 : form.extra & ~1
  },
})

const isNoHighSpeed = computed({
  get: () => (form.extra & 2) === 2,
  set: (v) => {
    form.extra = v ? form.extra | 2 : form.extra & ~2
  },
})

function setNow() {
  const now = new Date()
  const h = now.getHours()
  const m = Math.min(55, Math.ceil(now.getMinutes() / 5) * 5)
  const pad = (n) => String(n).padStart(2, '0')
  form.time = `${pad(h)}:${pad(m)}`
  form.start = `${pad(h)}:${pad(m)}`
  form.end = `${pad((h + 2) % 24)}:${pad(m)}`
  form.week = now.getDay()
}

/** 旅客模式（預設，只給一個時刻）／研究模式（給時段） */
const modeList = computed(() => [
  { value: 'traveler', label: t('search.mode.traveler') },
  { value: 'research', label: t('search.mode.research') },
])
const isTraveler = computed(() => search.isTraveler)

// 查詢框裡的條件（含不搭的列車 extra）調整好後按「尋找」才查詢，勾選時不自動重新查詢（使用者規則 2026-11）；
// 結果上方切換排序（最早到達、最少轉乘、最短行車時間）只在前端重排，不必重新查詢

function exchange() {
  const tmp = form.from
  form.from = form.to
  form.to = tmp
}

/** 表單目前狀態對應的網址 query（和 syncUrl 寫入的同一形狀）：用來判斷網址變化是自己寫的還是外面改的 */
function formQuery() {
  const traveler = isTraveler.value
  return {
    m: traveler ? undefined : 'research',
    a: form.from,
    b: form.to,
    w: String(form.week),
    time: traveler ? form.time : undefined,
    by: form.by !== 'dep' ? form.by : undefined,
    startTime: traveler ? undefined : form.start,
    endTime: traveler ? undefined : form.end,
    r: !traveler && search.pickedRoutes.length ? search.pickedRoutes.join(',') : undefined,
    // 不搭的列車（extra 位元）：noe＝不搭對號列車、noh＝不搭高鐵，有勾才寫 =1，沒勾省略
    noe: form.extra & 1 ? '1' : undefined,
    noh: form.extra & 2 ? '1' : undefined,
  }
}

function queriesEqual(a, b) {
  const keys = new Set([...Object.keys(a || {}), ...Object.keys(b || {})])
  for (const k of keys) {
    if (k === 'lang') continue
    if (String(a?.[k] ?? '') !== String(b?.[k] ?? '')) return false
  }
  return true
}

function syncUrl() {
  router.replace({
    path: '/search',
    query: formQuery(),
  })
}

async function doSearch() {
  await search.run()
  syncUrl()
  collapsePanelOnMobile()
}

/** 以「選擇路由」視窗勾選的路由重新查詢（空陣列＝回到全部路由） */
async function searchRoutes(codes) {
  await search.searchWithRoutes(codes)
  syncUrl()
  collapsePanelOnMobile()
}

/** 手機模式：查出結果後把查詢面板收起來，只留一行起訖站（查詢失敗時保持展開以顯示錯誤） */
function collapsePanelOnMobile() {
  if (isMobile.value && !search.error) panelOpen.value = false
}

/**
 * 快速重新查詢（比照 ekitan、jorudan）：把時刻往前或往後移 N 分鐘，直接重新查詢。
 * 旅客模式移查詢時刻；研究模式把時段的頭尾一起移。時刻是標準時間：跨過午夜時繞回 00～23 時，星期跟著換到前一天或後一天
 * （查詢時刻、研究模式以時段起點為準）。哪個營運日的班次由後端換算
 */
const shiftSteps = [10, 30, 60]
/**
 * 換時間連結的順序：‹60分前 ‹30分前 ‹10分前　10分後› 30分後› 60分後›。
 * 分成「前」「後」兩個並排的 div，中間只留空白分開
 */
const shiftHalves = [[...shiftSteps].reverse().map((n) => -n), [...shiftSteps]]

/**
 * 六個換時間連結排成一行六個等寬（中層限最大寬度，桌機置中；手機用滿整條）。放不下時把 letter-spacing 一點一點收窄，
 * 還是放不下就改正負號短寫、縮字級（量每格連結的寬度判斷）。桌機夠寬，通常不會觸發
 */
const shiftRef = ref(null)
/** 英、西等字長的語系，連字距收到底都放不下時，改用正負號短寫（−60 min、+10 min） */
const shiftShort = ref(false)
const shiftSpacings = [-0.25, -0.5, -0.75, -1, -1.25, -1.5, -1.75, -2]
const shiftFontSizes = [12, 11]
function shiftLabel(d) {
  const min = Math.abs(d)
  if (shiftShort.value) return d < 0 ? t('search.shift.shortBefore', { min }) : t('search.shift.shortAfter', { min })
  return d < 0 ? t('search.shift.before', { min }) : t('search.shift.after', { min })
}
function shiftFullLabel(d) {
  return d < 0 ? t('search.shift.before', { min: -d }) : t('search.shift.after', { min: d })
}
function tryFitShift(el) {
  // 六格等寬，只要有一格的連結（箭頭加字）比格子扣掉左右留白還寬就算放不下。
  // 格子內容置中，超出時會同時往兩邊溢出，scrollWidth 量不到左邊那一半，所以直接比連結本身的寬度
  const items = el.querySelectorAll('.time-shift-item')
  const itemFits = (it) => {
    const link = it.firstElementChild
    if (!link) return true
    const cs = getComputedStyle(it)
    const room = it.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight)
    // 字型的側邊空白、箭頭的線寬會讓實際畫出來的比量到的寬一點，多留 2px 才不會看起來黏在下一格
    const w = Math.max(link.getBoundingClientRect().width, link.scrollWidth)
    return w <= room - 2
  }
  const fits = () => el.scrollWidth <= el.clientWidth + 0.5 && [...items].every(itemFits)
  el.style.removeProperty('--shift-ls')
  if (fits()) return true
  // 中日韓方塊字收到 -2px 還看得清楚；拼音文字收太多字母會黏在一起，最多 -0.75px
  const cjk = /^(zh|ja|ko)/.test(i18n.global.locale.value)
  for (const ls of shiftSpacings) {
    if (!cjk && ls < -0.75) break
    el.style.setProperty('--shift-ls', ls + 'px')
    if (fits()) return true
  }
  return false
}
let shiftFitting = false
async function fitShift() {
  const el = shiftRef.value
  if (!el || shiftFitting) return
  shiftFitting = true
  try {
    el.style.removeProperty('--shift-fs')
    el.classList.remove('is-tight')
    if (shiftShort.value) {
      shiftShort.value = false
      await nextTick()
    }
    if (tryFitShift(el)) return
    // 仍放不下：換正負號短寫再收一次，真的還是太窄就讓這一行左右滑
    shiftShort.value = true
    await nextTick()
    if (tryFitShift(el)) return
    // 短寫還是放不下（例如泰文）：最後把字級縮小一點再試
    for (const fs of shiftFontSizes) {
      el.style.setProperty('--shift-fs', fs + 'px')
      if (tryFitShift(el)) return
    }
    // 還是不行（例如越南文）：格子左右留白、箭頭與字的間距收到最小，從原字級再試一次
    el.classList.add('is-tight')
    for (const fs of [null, ...shiftFontSizes]) {
      if (fs) el.style.setProperty('--shift-fs', fs + 'px')
      else el.style.removeProperty('--shift-fs')
      if (tryFitShift(el)) return
    }
  } finally {
    shiftFitting = false
  }
}
let shiftObserver = null
let shiftWidth = 0
watch(shiftRef, (el) => {
  shiftObserver?.disconnect()
  shiftObserver = null
  shiftWidth = 0
  if (!el) return
  fitShift()
  if (typeof ResizeObserver !== 'undefined') {
    // 只在寬度變動時重排，避免換字後高度改變又觸發自己
    shiftObserver = new ResizeObserver(([e]) => {
      const w = Math.round(e.contentRect.width)
      if (w === shiftWidth) return
      shiftWidth = w
      fitShift()
    })
    shiftObserver.observe(el)
  }
  document.fonts?.ready?.then(fitShift)
})
watch(
  () => i18n.global.locale.value,
  () => nextTick(fitShift),
)
onBeforeUnmount(() => shiftObserver?.disconnect())
function shiftHM(hm, delta) {
  const [h, m] = String(hm || '00:00').split(':').map(Number)
  const raw = h * 60 + m + delta
  const v = ((raw % 1440) + 1440) % 1440
  const pad = (n) => String(n).padStart(2, '0')
  return { hm: `${pad(Math.floor(v / 60))}:${pad(v % 60)}`, days: Math.floor(raw / 1440) }
}
function shiftTime(delta) {
  if (search.loading) return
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
  if (!m?.base || !m.base_time) return ''
  const other = m.base_week !== undefined && m.base_week !== null && Number(m.base_week) !== Number(m.week ?? form.week)
  return t(m.base === 'last' ? 'search.result.baseLast' : 'search.result.baseFirst', {
    time: m.search_time,
    base: other ? `${weekList.value[m.base_week]} ${m.base_time}` : m.base_time,
  })
})

/** 查詢結果的時刻所在營運日比查詢那一天差幾天（各時刻再依 *Minute 判斷是否跨到前一天、隔天） */
const dayBase = computed(() => serviceDays(search.meta))

/**
 * 路由圖表總覽點了某一欄：捲到下方同一個組合的詳細時刻，卡片短暫亮框提示。
 * 圖表與卡片都用 search.visibleJourneys，索引一致
 */
const activeJourney = ref(-1)
// 重新查詢、換排序或勾掉路徑後索引對不上，取消選中，也不再提供回到圖表
watch(
  () => search.visibleJourneys,
  () => {
    activeJourney.value = -1
    backPos.value = null
  },
)

/**
 * 回到路由圖表：點圖表的欄跳到卡片前，記下當時的捲動位置；之後出現回上一頁的箭頭（桌面版在左下角浮動區、手機版在底部列「回到頂端」旁），
 * 按了捲回原位置（圖表就在畫面上，方便連續來回查）。圖表大半還在畫面上時不顯示（只有必要時才出現）。
 * 捲動的容器：桌面版是整頁、手機版是 .app-scroll，從卡片往上找第一個會捲動的父層
 */
const overviewRef = ref(null)
const backPos = ref(null)
const overviewInView = ref(true)
const showBack = computed(() => !!backPos.value && !overviewInView.value)

function scrollParentOf(el) {
  for (let p = el.parentElement; p; p = p.parentElement) {
    const oy = getComputedStyle(p).overflowY
    if ((oy === 'auto' || oy === 'scroll') && p.scrollHeight > p.clientHeight) return p
  }
  return document.scrollingElement || document.documentElement
}

function backToDiagram() {
  const pos = backPos.value
  backPos.value = null
  pos?.el.scrollTo({ top: pos.top, behavior: 'smooth' })
}

// 圖表（結果總覽）在畫面上的部分有它本身或畫面高度（取小的）的一半以上，就算「看得到」
let overviewObserver = null
watch(
  () => overviewRef.value?.$el,
  (el) => {
    overviewObserver?.disconnect()
    overviewObserver = null
    overviewInView.value = true
    if (!el || typeof IntersectionObserver === 'undefined') return
    overviewObserver = new IntersectionObserver(
      ([e]) => {
        const view = e.rootBounds?.height || window.innerHeight
        overviewInView.value = e.intersectionRect.height >= Math.min(e.boundingClientRect.height, view) / 2
      },
      { threshold: Array.from({ length: 11 }, (_, n) => n / 10) },
    )
    overviewObserver.observe(el)
  },
)
onBeforeUnmount(() => overviewObserver?.disconnect())

let flashTimer = null
function goJourney(i) {
  activeJourney.value = i
  const el = document.getElementById(`journey-${i}`)
  if (!el) return
  const scroller = scrollParentOf(el)
  backPos.value = { el: scroller, top: scroller.scrollTop }
  el.scrollIntoView({ behavior: 'smooth', block: 'start' })
  document.querySelectorAll('.journey-card.is-flash').forEach((c) => c.classList.remove('is-flash'))
  el.classList.add('is-flash')
  clearTimeout(flashTimer)
  flashTimer = setTimeout(() => el.classList.remove('is-flash'), 1800)
}
const resultCount = computed(() => search.visibleJourneys.length)
const weekList = computed(() => weekNames())
const weekOptions = computed(() => weekList.value.map((label, value) => ({ label, value })))
const byList = computed(() => byOptions())
const sortList = computed(() => sortOptions())
const resultRoutes = computed(() => search.routeGroups.map((g) => g.key))

/** 視窗上方的條件摘要：讓使用者知道重新查詢會沿用哪些條件 */
const pickerCond = computed(() => {
  const extras = [isNoExpress.value && t('search.extra.noExpress'), isNoHighSpeed.value && t('search.extra.noHighSpeed')]
  return t('picker.cond', {
    from: stationStore.stationName(form.from) || form.from,
    to: stationStore.stationName(form.to) || form.to,
    week: weekList.value[form.week],
    start: form.start,
    end: form.end,
    by: form.by === 'dep' ? t('search.result.byDep') : t('search.result.byArr'),
    extra: extras.filter(Boolean).join('、') || t('picker.noExtra'),
  })
})

/**
 * 把網址 query 套用到表單並查詢（初次進入與之後手改網址列共用）：
 * 條件相同時沿用既有結果，不重複查詢
 */
async function applyQuery() {
  const q = route.query
  // 語言參數：網址列改了就跟著切（初次進入由 i18n 初始化處理，這裡只是沒動過時不動）
  if (q.lang && q.lang !== i18n.global.locale.value) setLocale(String(q.lang))
  // 舊網址只有 startTime／endTime（時段）：當研究模式開
  const mode = q.m === 'research' || (!q.time && (q.startTime || q.endTime)) ? 'research' : 'traveler'
  const from = q.a ? String(q.a) : ''
  const to = q.b ? String(q.b) : ''
  const week = q.w !== undefined ? Number(q.w) : null
  const time = q.time ? String(q.time) : ''
  const by = q.by === 'arr' ? 'arr' : 'dep'
  const start = q.startTime ? String(q.startTime) : ''
  const end = q.endTime ? String(q.endTime) : ''
  const routes = mode === 'research' && q.r ? String(q.r).split(',').filter(Boolean) : []
  // 不搭的列車：noe=1 不搭對號列車、noh=1 不搭高鐵；網址沒帶就是都搭（不沿用表單上次的勾選，同一個網址查出同樣結果）
  const extra = (q.noe === '1' ? 1 : 0) | (q.noh === '1' ? 2 : 0)

  // 條件有變才重設表單；條件相同時沿用既有結果，不重複查詢
  const same =
    form.extra === extra &&
    form.mode === mode &&
    form.from === from &&
    form.to === to &&
    form.week === week &&
    form.by === by &&
    (mode === 'traveler' ? form.time === time : form.start === start && form.end === end) &&
    search.pickedRoutes.join(',') === routes.join(',')
  if (!from || !to) return
  if (same && search.journeys.length) return
  form.mode = mode
  form.from = from
  form.to = to
  form.by = by
  // extra 要在套用指定路由之前設好：指定路由是依起訖站與 extra 選的（routeKey），extra 不同會被清掉
  form.extra = extra
  if (week !== null) form.week = week
  if (time) form.time = time
  if (start) form.start = start
  if (end) form.end = end
  if (routes.length) searchRoutes(routes)
  else doSearch()
}

onMounted(async () => {
  // 公共資料只載入一次，之後切路由不再重新請求
  await stationStore.ensureLoaded().catch(() => {})
  lineStore.ensureLoaded().catch(() => {})
  await applyQuery()
})

// 直接改網址列（hash 參數）也會重新查詢：自己 syncUrl 寫入的不算，外面改的才動；
// 同一頁內換查詢條件不重建元件所以這裡不能只靠 onMounted
watch(
  () => route.query,
  () => {
    if (queriesEqual(route.query, formQuery())) return
    applyQuery()
  },
)
</script>

<template>
  <div class="page search-page" :class="{ 'has-hero': showHero && !isMobile, 'has-hero-m': showHero && isMobile }">
    <HomeHero v-if="showHero" @now="setNow" />

    <!-- 手機模式：查出結果後查詢面板收成一列（起訖站）＋左上角展開鈕 -->
    <div ref="panelRef" class="query-panel" :class="{ 'is-collapsed': panelCollapsed }">
      <transition name="panel-slide">
        <train-card v-if="!panelCollapsed" class="control">
          <!-- 手機：標題最左邊只放箭頭鈕收合（不顯示文字，說明放在 aria-label／title） -->
          <template #header>
            <train-button
              v-if="isMobile"
              size="small"
              circle
              icon="caret-up"
              class="panel-toggle"
              :aria-label="t('search.collapse')"
              :title="t('search.collapse')"
              @click="panelOpen = false"
            />
            {{ t('search.title') }}
          </template>
          <!-- 起訖站：交換鈕只留圖示，放在兩站中間（桌面左中右、手機上中下） -->
          <div class="station-pair">
            <StationSelect v-model="form.from" label-key="search.from" />
            <train-button
              circle
              icon="swap"
              class="swap-btn"
              :aria-label="t('search.exchange')"
              :title="t('search.exchange')"
              @click="exchange"
            />
            <StationSelect v-model="form.to" label-key="search.to" />
          </div>

          <!-- 旅客模式（預設）只給一個時刻；研究模式給時段 -->
          <train-form-item :label="t('search.mode')" class="mode-item">
            <train-radio-group v-model="form.mode" :options="modeList" button size="small" />
            <span class="mode-hint">{{ isTraveler ? t('search.mode.travelerHint') : t('search.mode.researchHint') }}</span>
          </train-form-item>

          <div class="control-grid time-grid">
            <train-form-item v-if="isTraveler" :label="t('search.time')">
              <train-time-select v-model="form.time" />
              <train-button size="small" round icon="clock" @click="setNow">{{ t('search.setNow') }}</train-button>
            </train-form-item>

            <template v-else>
              <train-form-item :label="t('search.startFrom')">
                <train-time-select v-model="form.start" />
                <train-button size="small" round icon="clock" @click="setNow">{{ t('search.setNow') }}</train-button>
              </train-form-item>

              <train-form-item :label="t('search.endAt')">
                <train-time-select v-model="form.end" />
              </train-form-item>
            </template>

            <train-form-item :label="t('search.week')">
              <train-select v-model="form.week" :options="weekOptions" />
            </train-form-item>

            <train-form-item :label="t('search.by')">
              <train-radio-group v-model="form.by" :options="byList" />
            </train-form-item>

            <train-form-item v-if="!isTraveler" :label="t('search.sort')">
              <train-select v-model="form.sort" :options="sortList" />
            </train-form-item>

            <train-form-item :label="t('search.extra')">
              <train-checkbox v-model="isNoExpress">{{ t('search.extra.noExpress') }}</train-checkbox>
              <train-checkbox v-model="isNoHighSpeed">{{ t('search.extra.noHighSpeed') }}</train-checkbox>
            </train-form-item>
          </div>

          <div class="control-row">
            <train-button
              type="primary"
              size="large"
              round
              icon="search"
              :loading="search.loading"
              :disabled="!search.canSearch"
              @click="doSearch"
            >
              {{ search.loading ? t('search.loading') : t('search.button') }}
            </train-button>
            <train-alert v-if="search.error" type="error" simple>{{ search.error }}</train-alert>
          </div>
        </train-card>
      </transition>

      <!-- 收合狀態：左上角展開鈕＋一行起訖站；點整條（不只箭頭）都會展開 -->
      <div
        v-if="panelCollapsed"
        class="query-collapsed"
        role="button"
        tabindex="0"
        :aria-label="t('search.expand')"
        :title="t('search.expand')"
        @click="expandPanel"
        @keydown.enter.prevent="expandPanel"
        @keydown.space.prevent="expandPanel"
      >
        <train-button
          size="small"
          circle
          icon="caret-down"
          class="collapsed-toggle"
          tabindex="-1"
          aria-hidden="true"
        />
        <span class="collapsed-route">{{ fromName }} → {{ toName }}</span>
      </div>
    </div>

    <train-card v-if="search.searched" class="result">
      <template #header>
        {{ t('search.result.title') }}
        <span class="result-count">{{ t('search.result.count', { count: resultCount }) }}</span>
      </template>
      <!-- 指定路由查詢屬於研究模式（旅客模式只給一個時刻） -->
      <template v-if="!isTraveler" #extra>
        <train-button type="primary" plain round icon="route" :disabled="search.loading" @click="pickerOpen = true">
          {{ t('picker.open') }}
        </train-button>
      </template>

      <!-- 查詢條件：只寫星期、時刻、出發或到達（不印「查詢條件」標籤和資料更新時間） -->
      <p v-if="search.meta" class="meta-line">
        {{
          search.meta.search_time
            ? t('search.result.condAt', {
                week: weekList[form.week],
                time: search.meta.search_time,
                by: search.meta.by === 'arr' ? t('search.result.byArrShort') : t('search.result.byDepShort'),
              })
            : t('search.result.cond', {
                week: weekList[form.week],
                start: form.start,
                end: form.end,
                by: form.by === 'dep' ? t('search.result.byDepShort') : t('search.result.byArrShort'),
              })
        }}
      </p>

      <!-- 換時間條分三層：外層是整條淡色底、兩端箭頭形；中層限最大寬度置中，桌機不會把六格拉滿整寬；
           內層是左右並排的兩個 div，左邊「‹60分前 ‹30分前 ‹10分前」、右邊「10分後› 30分後› 60分後›」，
           兩個 div 中間只留一點空白分開，不放分隔線 -->
      <nav ref="shiftRef" class="time-shift" :aria-label="t('search.shift.title')" :title="t('search.shift.title')">
        <div class="time-shift-inner">
          <div v-for="(half, h) in shiftHalves" :key="h" class="time-shift-half" :class="h ? 'is-after' : 'is-before'">
            <span v-for="d in half" :key="d" class="time-shift-item">
              <train-link
                type="primary"
                :disabled="search.loading"
                :aria-label="shiftShort ? shiftFullLabel(d) : undefined"
                :title="shiftShort ? shiftFullLabel(d) : undefined"
                @click="shiftTime(d)"
              >
                <svg v-if="d < 0" class="time-shift-arrow" viewBox="0 0 6 10" aria-hidden="true"><path d="M5 1 1 5l4 4" /></svg>{{ shiftLabel(d) }}<svg v-if="d > 0" class="time-shift-arrow" viewBox="0 0 6 10" aria-hidden="true"><path d="M1 1l4 4-4 4" /></svg>
              </train-link>
            </span>
          </div>
        </div>
      </nav>

      <train-alert v-if="baseNote" type="warning" simple class="base-note">{{ baseNote }}</train-alert>

      <train-alert v-if="!isTraveler && search.pickedRoutes.length" type="info" class="picked-banner">
        <span>{{ t('search.picked.banner', { count: search.pickedRoutes.length }) }}</span>
        <span class="picked-actions">
          <train-button size="small" type="primary" plain @click="pickerOpen = true">
            {{ t('search.picked.change') }}
          </train-button>
          <train-button size="small" :disabled="search.loading" @click="searchRoutes([])">
            {{ t('picker.showAll') }}
          </train-button>
        </span>
      </train-alert>

      <!-- 路由圖表／路徑（頁籤切換）＋共用的快速排序 -->
      <ResultOverview
        v-if="search.journeys.length"
        ref="overviewRef"
        :day-base="dayBase"
        :active="activeJourney"
        @select="goJourney"
      />

      <train-spinner v-if="search.loading" block :text="t('search.loading')" />
      <!-- 查詢失敗（後端回錯誤、連不上）：錯誤提示「出現異常，請稍後再試」，下面是原因；不再同時出現「找不到這個時間內的列車」 -->
      <train-alert v-else-if="search.failure" type="error" class="search-failure" :title="t('search.result.failed')">
        {{ search.failure }}
      </train-alert>
      <train-empty
        v-else-if="search.visibleJourneys.length === 0"
        icon="clock"
        :description="t('search.result.empty')"
      />

      <JourneyCard
        v-for="(journey, i) in search.visibleJourneys"
        :id="`journey-${i}`"
        :key="journey.route + '-' + journey.DepartureMinute + '-' + i"
        :journey="journey"
        :index="i"
        :week="journey.Week ?? search.meta?.service_week ?? search.meta?.week ?? search.form.week"
        :day-base="dayBase"
        :latest-first="!!search.meta?.search_time && search.meta?.by === 'arr'"
      />
    </train-card>

    <RoutePicker
      v-model="pickerOpen"
      :picked="search.pickedRoutes"
      :result-routes="resultRoutes"
      :cond="pickerCond"
      @confirm="searchRoutes"
      @clear="searchRoutes([])"
    />

    <!-- 從路由圖表跳到卡片後，回到圖表原位置的箭頭：桌面版在左下角浮動區、手機版在底部列「回到頂端」旁 -->
    <Teleport defer :to="isMobile ? '#bottom-dock' : '#float-dock'">
      <transition name="float-pop">
        <button
          v-if="showBack"
          type="button"
          class="float-btn"
          :aria-label="t('diagram.back')"
          :data-tip="t('diagram.back')"
          @click="backToDiagram"
        >
          <train-icon name="arrow-left" :size="18" />
        </button>
      </transition>
    </Teleport>
  </div>
</template>
