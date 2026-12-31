import { computed, reactive, ref } from 'vue'
import { apiErrorText } from '@/utils/apiError'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'
import { t } from '@/i18n'
import { config } from '@/config'
import { buildRouteText } from '@/utils/format'
import { nextSlot } from '@/utils/nextSlot'
import { queryDateOf } from '@/utils/serviceDay'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { noVias, packVias, viasOf } from '@/utils/via'

/** 星期幾（依目前語言） */
export function weekNames() {
  return Array.from({ length: 7 }, (_, i) => t(`week.${i}`))
}

/**
 * 每個方案一個固定的 key（路由＋出發／到達分鐘，重複時加序號），排序換位時同一個方案的 key 不變，
 * 卡片和路由圖表的欄才能用移動動畫換到新位置
 */
export function journeyKeys(list) {
  const seen = new Map()
  return list.map((j) => {
    const base = `${j.route || j.RouteText || ''}|${j.DepartureMinute}|${j.ArrivalMinute}`
    const n = seen.get(base) || 0
    seen.set(base, n + 1)
    return n ? `${base}#${n}` : base
  })
}

/** 排列順序選項（依目前語言） */
export function sortOptions() {
  return [
    { value: 'arrival', label: t('sort.arrival') },
    { value: 'transfers', label: t('sort.transfers') },
    { value: 'duration', label: t('sort.duration') },
    { value: 'fare', label: t('sort.fare') },
  ]
}

/** 出發／到達列車選項（依目前語言） */
export function byOptions() {
  return [
    { value: 'dep', label: t('by.dep') },
    { value: 'arr', label: t('by.arr') },
  ]
}

/**
 * 時刻檢索（轉乘查詢）。
 * 資料來源：/txapi/app_trip/journeys（路由與時刻表組合由後端計算，前端只負責呈現）；有經由站時用 app_trip/trips（只選鐵路，格式一樣）；
 * 旅客模式帶 search_time，研究模式帶 start、end。
 * 起訖一定要是選定的車站：車站資料載入後，查不到的代碼（舊網址、寫錯的）不能查
 */
export const useSearchStore = defineStore('search', () => {
  const stations = usePublicStationStore()
  const chosen = (uid) => !!uid && (!stations.loaded || stations.stationMap.has(uid))
  return setupSearch({ ready: (f) => [f.from, f.to, ...viasOf(f).map((k) => f[k])].every(chosen) })
})

/**
 * 查詢條件與結果。首頁的旅程（stores/tripSearch.js）用同一套，不同的地方由參數換掉：
 *   extra       表單多出來的欄位
 *   ready       (form) => 起訖都填了沒有
 *   ends        (form) => 起訖、經由站與其他只有它才有的查詢參數
 *   journeys    (params, form) => 查詢，回應格式同 app_trip/journeys
 *   routes      (form) => 可以勾選的路由清單，格式同 app_trip/routes 的 routes
 *   listResults 路由清單要不要補上查詢結果裡的路由（含公車的路由後端沒有清單）
 *   noEnd       起訖沒填好就按尋找時的提示（語系檔的 key）
 */
export function setupSearch({
  extra = {},
  ready = (f) => !!f.from && !!f.to,
  ends = (f) => ({ from: f.from, to: f.to, ...Object.fromEntries(viasOf(f).map((k) => [k, f[k]])) }),
  journeys: fetchJourneys = (params, f) => (viasOf(f).length ? api.trips({ ...params, use: 'rail' }) : api.journeys(params)),
  routes: fetchRoutes = async (f) => (await api.routes({ from: f.from, to: f.to, extra: f.extra, limit: config.routeListLimit })).data?.routes || [],
  listResults = false,
  noEnd = 'search.error.noStation',
} = {}) {
  const publicLine = usePublicLineStore()
  /**
   * mode：traveler（旅客模式，預設）只給一個時刻 time，後端 search_time 列出各種走法最接近的那幾班
   * （by=dep 最早到達、by=arr 最晚出發；最早到達／最少轉乘／最短行車時間的第一名都在結果裡，切換排序不必重新查詢）；
   * day 有值時（只有首頁）不看 time、by，列 week 那個營運日的首班（first）或末班（last）；
   * research（研究模式）給 start～end 時段，列出時段內所有班次
   */
  const form = reactive({
    mode: 'traveler',
    from: config.defaultFromStation,
    to: config.defaultToStation,
    // 旅客模式預設：現在之後最近的時刻（不是固定 07:00，免得中午打開查到早上已開走的車）；
    // 星期設定成固定值（VITE_DEFAULT_WEEK 不是 auto）時沿用設定的星期
    week: config.defaultWeekAuto ? nextSlot().week : config.defaultWeek,
    time: nextSlot().time,
    start: config.defaultStartTime,
    end: config.defaultEndTime,
    by: 'dep',
    day: '',
    sort: 'arrival',
    extra: 0,
    limit: config.defaultResultLimit,
    ...noVias(),
    ...extra,
  })
  const isTraveler = computed(() => form.mode !== 'research')

  const journeys = ref([])
  const picks = ref({})
  const tags = ref({})
  const meta = ref(null)
  /** 後端回的 data（起訖實際用的是哪裡、沒有方案的原因…） */
  const data = ref(null)
  /** data 是用哪些條件查出來的（送出當時的 form）；之後改了表單也不變 */
  const asked = ref(null)
  const loading = ref(false)
  /** 結果（還沒查完時看表單）列的是首班、末班：first｜last；照時刻查的是空字串 */
  const day = computed(() => {
    if (!meta.value) return isTraveler.value ? form.day : ''
    return meta.value.first ? 'first' : meta.value.last ? 'last' : ''
  })
  /** 旅客模式的結果：每一班都是某種走法或條件的代表 */
  const isPicked = computed(() => !!(meta.value?.search_time || meta.value?.first || meta.value?.last))
  /** 以抵達時刻為準、列末班時，Fastest 是「最晚出發」 */
  const latestFirst = computed(() => isPicked.value && meta.value.by === 'arr')
  /** 第幾次查詢。查到一半又查別的、或清掉結果（reset）時加一，先前那次晚到的結果就不用 */
  let runSeq = 0
  const error = ref('')
  /** 查詢失敗（後端回錯誤、連不上）的原因（各語言，apiErrorText）：結果區顯示「出現異常，請稍後再試」＋原因，不再同時顯示「找不到列車」 */
  const failure = ref('')
  const searched = ref(false)
  const hiddenRoutes = ref(new Set())
  /**
   * 快速切換排序（只作用於本次查詢結果，前端重新排序，不再打 API）：
   * ''（不排序）／Fastest（最早到達）／ShortestTime（最短行車時間）／FewestTransfers（最少轉乘）／Cheapest（最便宜）
   */
  const quickSort = ref('')
  /** 結果總覽（ResultOverview）目前的頁籤：diagram 路由圖表、routes 路徑；重新查詢不重設 */
  const overviewTab = ref('diagram')
  /** 指定路由查詢：目前結果是只用這幾條路由查出來的（空陣列＝一般查詢） */
  const pickedRoutes = ref([])
  /** 路由清單快取：routeKey() → app_trip/routes 的 routes */
  const routeOptionCache = new Map()
  /** pickedRoutes 是在哪一組起訖站與 extra 下選的 */
  let pickedFor = ''
  const routeKey = (f = form) => JSON.stringify([ends(f), f.extra])

  const canSearch = computed(() => ready(form))

  /**
   * 慢方案的門檻（與後端 journey.php 的 _slow 相同，逐一方案判斷、不是整條路由）：
   * 以行車時間最短的方案（同分取轉乘少的）為準，超過它的 1.5 倍再多 30 分就算慢。
   * 用全部方案計算（不受路由勾選影響），與後端一致。
   */
  const slowOver = computed(() => {
    // 旅客模式：每一班都是某種走法或條件的代表，後端不把慢的往後排，前端也不排
    if (isPicked.value) return Infinity
    let short = null
    journeys.value.forEach((j) => {
      if (typeof j.TravelMinutes !== 'number') return
      if (
        !short ||
        j.TravelMinutes < short.TravelMinutes ||
        (j.TravelMinutes === short.TravelMinutes && j.TransferCount < short.TransferCount)
      ) {
        short = j
      }
    })
    return short ? short.TravelMinutes * 1.5 + 30 : Infinity
  })

  /**
   * 快速排序的比較器（與後端 journey.php 的排序一致）：
   * Fastest         → [_slow, ArrivalMinute, TransferCount, -DepartureMinute]
   * ShortestTime    → [_slow, TravelMinutes, TransferCount, DepartureMinute]
   * FewestTransfers → [TransferCount, ArrivalMinute]
   *   不看慢不慢：轉乘最少的常常正是慢的那個（例如高鐵為主時的臺鐵直達），不能因為慢被排到後面
   * Cheapest        → [Fare.Total（查不到的排最後）, ArrivalMinute, TransferCount, -DepartureMinute]（同後端 sort=fare）
   *   一樣不看慢不慢：便宜的常常正是慢的（區間車接力）
   */
  function quickCompare(mode, over) {
    const slow = (j) => (j.TravelMinutes > over ? 1 : 0)
    // 抵達時刻模式（by=arr）的第一個排序是「最晚出發」：同後端代表方案的挑法
    if (mode === 'Fastest' && meta.value?.by === 'arr') {
      return (a, b) =>
        slow(a) - slow(b) ||
        b.DepartureMinute - a.DepartureMinute ||
        a.TransferCount - b.TransferCount ||
        a.ArrivalMinute - b.ArrivalMinute
    }
    if (mode === 'Fastest') {
      return (a, b) =>
        slow(a) - slow(b) ||
        a.ArrivalMinute - b.ArrivalMinute ||
        a.TransferCount - b.TransferCount ||
        b.DepartureMinute - a.DepartureMinute
    }
    if (mode === 'ShortestTime') {
      return (a, b) =>
        slow(a) - slow(b) ||
        a.TravelMinutes - b.TravelMinutes ||
        a.TransferCount - b.TransferCount ||
        a.DepartureMinute - b.DepartureMinute
    }
    if (mode === 'FewestTransfers') {
      return (a, b) => a.TransferCount - b.TransferCount || a.ArrivalMinute - b.ArrivalMinute
    }
    if (mode === 'Cheapest') return journeyCompare.fare
    return null
  }

  /** 依「路由」分組，同一條走法的多班車集合在一起（保持後端傳回的順序，不自己重排：
   * by=arr 時後端是「最晚出發在前」，照到達時刻重排會和圖表／卡片相反） */
  const routeGroups = computed(() => {
    const map = new Map()
    journeys.value.forEach((j, idx) => {
      const key = j.route || j.RouteText
      if (!map.has(key)) {
        map.set(key, {
          key,
          route: j.route,
          RouteText: j.RouteText,
          journeys: [],
          firstIdx: idx,
          minTravelMinutes: Infinity,
          minArrivalMinute: Infinity,
          minTransferCount: Infinity,
        })
      }
      const g = map.get(key)
      g.journeys.push(j)
      if (typeof j.TravelMinutes === 'number') {
        g.minTravelMinutes = Math.min(g.minTravelMinutes, j.TravelMinutes)
      }
      if (typeof j.ArrivalMinute === 'number') {
        g.minArrivalMinute = Math.min(g.minArrivalMinute, j.ArrivalMinute)
      }
      if (typeof j.TransferCount === 'number') {
        g.minTransferCount = Math.min(g.minTransferCount, j.TransferCount)
      }
    })
    const groups = Array.from(map.values())
    // 慢的路由（與後端相同：最短行車時間超過全部最短的 1.5 倍再多 30 分，例如高鐵為主時的臺鐵直達）排在後面
    const shortest = Math.min(...groups.map((g) => g.minTravelMinutes))
    groups.forEach((g) => {
      g.slow = g.minTravelMinutes > shortest * 1.5 + 30
      // 以目前語言重組路徑說明
      g.text = buildRouteText(g.journeys[0], {
        t,
        lineName: (uid) => publicLine.lineName(uid),
      })
    })
    groups.sort((a, b) => a.slow - b.slow || a.firstIdx - b.firstIdx)
    return groups
  })

  /**
   * 依路由勾選過濾後要顯示的方案。
   * quickSort 有值時再依該準則前端重新排序（不重新查詢、只作用於本次結果）。
   */
  const visibleJourneys = computed(() => {
    const list = journeys.value.filter((j) => !hiddenRoutes.value.has(j.route || j.RouteText))
    const mode = quickSort.value
    if (!mode) return list
    const cmp = quickCompare(mode, slowOver.value)
    if (!cmp) return list
    // 一律只排序、不過濾：主要準則都一樣時（例如全部直達）仍依次要準則排；
    // 完全並列時，有該準則標籤的方案排在最前面（後端並列最佳的也都標）
    const tagRank = (j) => ((j.Tags || []).includes(mode) ? 0 : 1)
    return list.slice().sort((a, b) => cmp(a, b) || tagRank(a) - tagRank(b))
  })

  /** 只看最快的前 N 條路由（對應接軌時刻的 1 / 2 / 3 快速切換） */
  function showFastestRoutes(n) {
    const top = routeGroups.value.slice(0, n).map((g) => g.key)
    const next = new Set()
    routeGroups.value.forEach((g) => {
      if (!top.includes(g.key)) next.add(g.key)
    })
    hiddenRoutes.value = next
  }

  function toggleRoute(key) {
    const next = new Set(hiddenRoutes.value)
    if (next.has(key)) next.delete(key)
    else next.add(key)
    hiddenRoutes.value = next
  }

  function reset() {
    runSeq += 1
    loading.value = false
    journeys.value = []
    picks.value = {}
    tags.value = {}
    meta.value = null
    data.value = null
    error.value = ''
    failure.value = ''
    searched.value = false
    hiddenRoutes.value = new Set()
    pickedRoutes.value = []
    quickSort.value = ''
  }

  /**
   * 起訖站間所有路由（不看時刻，供「選擇路由」視窗勾選）。同一組起訖站與 extra 只查一次；
   * listResults：每次打開都補上目前結果裡的路由，先前補過的留著（換時段後已勾的還在）。有經由站時沒有清單，只有結果裡的
   */
  async function loadRouteOptions() {
    const key = routeKey()
    if (!routeOptionCache.has(key)) routeOptionCache.set(key, viasOf(form).length ? [] : await fetchRoutes(form))
    const list = routeOptionCache.get(key)
    if ((!listResults && !viasOf(form).length) || !asked.value || routeKey(asked.value) !== key) return list
    const more = new Map(journeys.value.map((j) => [j.route, { route: j.route, Legs: j.Legs, TransferCount: j.TransferCount, EstimatedMinutes: j.TravelMinutes }]))
    list.forEach((r) => more.delete(r.route))
    routeOptionCache.set(key, [...list, ...more.values()])
    return routeOptionCache.get(key)
  }

  /** 票價排序用的值：方案的分段票價合計（Fare.Total）；有一段查不到（null）的排最後 */
  const fareKey = (j) => (typeof j.Fare?.Total === 'number' ? j.Fare.Total : Infinity)

  /** 與後端 journeys 相同的排序 */
  const journeyCompare = {
    arrival: (a, b) =>
      a.ArrivalMinute - b.ArrivalMinute || a.TransferCount - b.TransferCount || b.DepartureMinute - a.DepartureMinute,
    transfers: (a, b) => a.TransferCount - b.TransferCount || a.ArrivalMinute - b.ArrivalMinute,
    duration: (a, b) =>
      a.TravelMinutes - b.TravelMinutes || a.TransferCount - b.TransferCount || a.DepartureMinute - b.DepartureMinute,
    fare: (a, b) =>
      fareKey(a) - fareKey(b) ||
      a.ArrivalMinute - b.ArrivalMinute ||
      a.TransferCount - b.TransferCount ||
      b.DepartureMinute - a.DepartureMinute,
  }

  /**
   * 後端還不支援 journeys 的 routes 參數時（meta 沒有 fixed）：每條路由各查 route_trains 再合併排序
   */
  async function fetchByRouteTrains(params) {
    // route_trains 的時段也是標準時間（後端換算營運日，與 journeys 相同）
    const list = await Promise.all(
      pickedRoutes.value.map((route) =>
        api.routeTrains({
          route,
          week: params.week,
          start: params.start,
          end: params.end,
          by: params.by,
          extra: params.extra,
        }),
      ),
    )
    const merged = list.flatMap((res) => res.data?.journeys || [])
    merged.sort(journeyCompare[params.sort] || journeyCompare.arrival)
    return {
      data: { journeys: merged.slice(0, params.limit).map((j) => ({ ...j, Tags: [] })), picks: {}, tags: {} },
      // meta 的 week＝查詢的那一天、service_week＝時刻所在的營運日（跨日標示用，route_trains 與 journeys 相同）
      meta: { ...(list[0]?.meta || {}), fixed: true },
    }
  }

  /** 旅客模式：表單 → 查詢參數。帶日期：那天是例假日時後端改用例假日的班次（研究模式只說星期幾，不帶） */
  const travelerParams = (f) => ({ ...ends(f), week: f.week, date: queryDateOf(f), ...(f.day ? { [f.day]: 1 } : { search_time: f.time, by: f.by }), extra: f.extra, limit: f.limit })

  /** 回傳方案；失敗是 null；查到一半被新的查詢或 reset 取代是 false（呼叫的地方不要再動畫面與網址） */
  async function run() {
    if (!canSearch.value) {
      error.value = t(noEnd)
      return null
    }
    // 經由站沒有選的格子收掉
    Object.assign(form, packVias(form))
    // 起訖站或不搭的列車改了，原本指定的路由就不適用，回到一般查詢
    if (pickedRoutes.value.length && pickedFor !== routeKey()) pickedRoutes.value = []
    const seq = ++runSeq
    const sent = { ...form }
    loading.value = true
    error.value = ''
    failure.value = ''
    hiddenRoutes.value = new Set()
    quickSort.value = ''
    // 旅客模式只給一個時刻（search_time），不指定路由（指定路由屬於研究模式）
    if (isTraveler.value) pickedRoutes.value = []
    const routed = pickedRoutes.value.length > 0
    const params = isTraveler.value
      ? travelerParams(form)
      : {
          ...ends(form),
          week: form.week,
          // 研究模式的時段是標準時間（00～23 時）：end 早於 start＝跨過午夜；00:00～03:59 屬於前一天營運日的深夜，由後端換算
          start: form.start,
          end: form.end,
          by: form.by,
          sort: form.sort,
          extra: form.extra,
          limit: routed ? config.pickedResultLimit : form.limit,
          routes: routed ? pickedRoutes.value.join(',') : undefined,
        }
    try {
      let res = await fetchJourneys(params, form)
      if (routed && !res.meta?.fixed) res = await fetchByRouteTrains(params)
      if (seq !== runSeq) return false
      journeys.value = res.data?.journeys || []
      picks.value = res.data?.picks || {}
      tags.value = res.data?.tags || {}
      meta.value = res.meta || null
      data.value = res.data || null
      asked.value = sent
      searched.value = true
      return journeys.value
    } catch (e) {
      if (seq !== runSeq) return false
      failure.value = apiErrorText(e)
      journeys.value = []
      meta.value = null
      data.value = null
      searched.value = true
      return null
    } finally {
      if (seq === runSeq) loading.value = false
    }
  }

  /** 畫面上這次查詢的起訖，只走 route 這一種搭法，在 win（week、start、end、by、limit）裡的班次；不動畫面上的結果 */
  function runsOf(route, win) {
    const f = { ...asked.value }
    // 起訖是打字比對出來的：用後端實際找到的那一個
    for (const [side, key] of [['from', 'From'], ['to', 'To']]) if (!f[side]) f[side] = data.value?.[key]?.StationUID || ''
    viasOf(f).forEach((k, i) => (f[k] = f[k] || data.value?.Vias?.[i]?.StationUID || ''))
    return fetchJourneys({ ...ends(f), ...win, extra: f.extra, routes: route }, f)
  }

  /** 以指定的路由重新查詢（時段、星期、起訖站、不搭的列車沿用目前條件）；空陣列＝回到一般查詢 */
  function searchWithRoutes(codes) {
    pickedRoutes.value = [...codes]
    pickedFor = routeKey()
    return run()
  }

  return {
    form,
    isTraveler,
    journeys,
    picks,
    tags,
    meta,
    data,
    day,
    latestFirst,
    asked,
    loading,
    error,
    failure,
    searched,
    hiddenRoutes,
    pickedRoutes,
    quickSort,
    overviewTab,
    canSearch,
    routeGroups,
    visibleJourneys,
    showFastestRoutes,
    toggleRoute,
    reset,
    run,
    loadRouteOptions,
    searchWithRoutes,
    runsOf,
    travelerParams,
  }
}
