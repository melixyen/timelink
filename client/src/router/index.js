import { createRouter, createWebHashHistory } from 'vue-router'
import { watch } from 'vue'
import { i18n, t } from '@/i18n'
import { config } from '@/config'
import { busPageLoader } from '@/views/bus/busPages'
import { hasTransport } from '@/stores/transports'
import { lazyPage } from '@/utils/lazyPage'
import { isTrainLoadingCanceled, trainLoadingReportFail } from '@/train_ui_frame/loading'

const SearchView = lazyPage(() => import('@/views/SearchView.vue'))

// 首頁是旅程查詢（鐵路＋公車），按「尋找」後條件寫進網址（#/?…，可分享）；只查鐵路的 /search、只查公車的 /bus 排在後面。
// 舊的首頁網址（#/?a=…&b=…）是軌道運輸的條件，寫法相同，照樣查得出來
// 每個頁面（含首頁）各自一個 chunk，進到該頁才下載：只進軌道或只進公車時不用下載另一邊。
// 換頁時 router 會等新頁面的 chunk 載完才切換，下載期間停在原本的頁面並顯示載入遮罩（utils/lazyPage.js）；
// 載不到或使用者取消等待就不換頁（見下方 onError）
const routes = [
  {
    path: '/',
    name: 'home',
    component: lazyPage(() => import('@/views/TripHomeView.vue')),
    meta: { titleKey: 'nav.journey' },
  },
  {
    path: '/search',
    name: 'search',
    component: SearchView,
    meta: { titleKey: 'nav.search' },
  },
  {
    // 公車客運：一層查詢首頁 #/bus?q=284（m=stop 找站牌）；二層 #/bus/route/<RouteUID>?d=&sub=&v=&hl=、#/bus/stop/<StopUID>?r=
    // 三種畫面同一個路由紀錄（name 一律是 bus）：導覽列的「公車客運」在二層也亮著；換頁的捲動位置由 BusView 自己處理。
    // meta.transport：運具沒開放（不在 public_info/init 的 transports）時擋下、導回首頁
    path: '/bus/:kind(route|stop)?/:id?',
    name: 'bus',
    component: lazyPage(() => import('@/views/BusView.vue')),
    meta: { titleKey: 'nav.bus', transport: 'bus' },
  },
  {
    // 完整動線：AI 助理的方案卡片點開的全覽，參數同 app_trip/plan（utils/trip.js）。沒帶條件的（選單、舊書籤）到首頁查
    path: '/trip',
    name: 'trip',
    component: lazyPage(() => import('@/views/TripView.vue')),
    beforeEnter: (to) => (Object.keys(to.query).some((k) => k !== 'lang') ? true : { path: '/', query: to.query, replace: true }),
    meta: { titleKey: 'nav.trip' },
  },
  {
    path: '/about',
    name: 'about',
    component: lazyPage(() => import('@/views/AboutView.vue')),
    meta: { titleKey: 'nav.home' },
  },
  {
    // 偏好設定（localStorage，stores/userPreference.js）：?c=<分類>
    path: '/preference',
    name: 'preference',
    component: lazyPage(() => import('@/views/PreferenceView.vue')),
    meta: { titleKey: 'nav.pref' },
  },
  {
    path: '/stations',
    name: 'stations',
    component: lazyPage(() => import('@/views/StationsView.vue')),
    meta: { titleKey: 'nav.stations' },
  },
  {
    path: '/lines',
    name: 'lines',
    component: lazyPage(() => import('@/views/LinesView.vue')),
    meta: { titleKey: 'nav.lines' },
  },
  {
    // 車站路線表與日式車站時刻表：#/station?s=<StationUID>[&w=星期][&l=<LineUID>&d=<方向>][&t=<RunCode>]
    path: '/station',
    name: 'station',
    component: lazyPage(() => import('@/views/StationView.vue')),
    meta: { titleKey: 'sta.title' },
  },
  { path: '/:pathMatch(.*)*', redirect: '/' },
]

function applyTitle(route) {
  if (typeof document === 'undefined') return
  const key = route.meta?.titleKey
  const label = key ? t(key) : ''
  document.title = label ? `${label} - ${config.appName}` : config.appName
}

const router = createRouter({
  // 佈署在靜態主機（沒有 rewrite 規則）時使用 hash 模式，
  // 進入頁面只載入一次，之後只切換 #hash 路由
  history: createWebHashHistory(),
  routes,
  // 換頁回到頂端；說明頁帶 ?s=（目錄跳到某一節）時由頁面自己捲動，這裡不要拉回頂端
  // 同一頁只換網址參數（查詢條件、查詢頁的 card／train 畫面狀態）時不動捲動位置，由各頁自己處理
  scrollBehavior: (to, from) => {
    if (to.name === 'about' && to.query.s) return false
    if (from.name && to.name === from.name) return false
    // 完整動線：回來時要捲回離開時的位置，由頁面自己捲
    if (to.name === 'trip') return false
    return { top: 0 }
  },
})

// 運具守衛：路由標了 meta.transport 而該運具不可用時導回首頁（可用的運具在 main.js 啟動時載入）
router.beforeEach((to) => {
  const need = to.matched.find((r) => r.meta?.transport)?.meta.transport
  if (need && !hasTransport(need)) return { path: '/', replace: true }
  return true
})

/**
 * 預先下載某個網址要用的頁面 chunk（路由元件與公車二層頁）。main.js 啟動時用它讓第一頁的 chunk 與取得運具同時下載
 * @returns {Promise<void>} 都載完才 resolve；任一個載不到就 reject
 */
export function preloadRoute(to) {
  const jobs = []
  for (const rec of to?.matched || []) {
    const c = rec.components?.default
    if (typeof c === 'function') jobs.push(c.raw ? c.raw() : c())
  }
  const sub = busPageLoader(to)
  if (sub) jobs.push(sub.raw())
  return Promise.all(jobs).then(() => {})
}

// 公車路線頁、站牌頁是同一個路由紀錄裡的非同步元件：換頁前先等它的 chunk 載完；載不到就取消這次換頁，留在原本的頁面
router.beforeResolve(async (to) => {
  const sub = busPageLoader(to)
  if (!sub) return true
  try {
    await sub()
    return true
  } catch (e) {
    if (!isTrainLoadingCanceled(e)) {
      console.error('router: page chunk', e)
      trainLoadingReportFail(() => router.push(to.fullPath))
    }
    return false
  }
})

// 頁面 chunk 載不到（網路斷線、下載逾時等）或使用者在載入遮罩上取消等待：這次換頁取消、留在原本的頁面（網址也還原）；
// 載不到時畫面下方出現提示，可以重試同一個網址
router.onError((e, to) => {
  if (isTrainLoadingCanceled(e)) return
  console.error('router: navigation', e)
  trainLoadingReportFail(to ? () => router.push(to.fullPath) : null)
})

router.afterEach((to) => applyTitle(to))

// 切換語言時同步更新網頁標題
watch(
  () => i18n.global.locale.value,
  () => applyTitle(router.currentRoute.value),
)

export default router
