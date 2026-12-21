import { createRouter, createWebHashHistory } from 'vue-router'
import { watch } from 'vue'
import { i18n, t } from '@/i18n'
import { config } from '@/config'
import SearchView from '@/views/SearchView.vue'
import { hasTransport } from '@/stores/transports'

// 首頁就是時刻檢索：/search 帶 alias '/'，一進網站就能查詢（網址保持乾淨，按「尋找」後才換成 #/search?…，可分享）。
// 同一個路由紀錄：從 / 查詢後換到 /search 不會重新載入頁面，導覽列的「時刻檢索」在 / 也標成目前頁面。
// 首頁直接打包進主程式（少一次載入），其他頁面延後載入
const routes = [
  {
    path: '/search',
    alias: '/',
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
    component: () => import('@/views/BusView.vue'),
    meta: { titleKey: 'nav.bus', transport: 'bus' },
  },
  {
    path: '/about',
    name: 'about',
    component: () => import('@/views/AboutView.vue'),
    meta: { titleKey: 'nav.home' },
  },
  {
    // 偏好設定（localStorage，stores/userPreference.js）：?c=<分類>
    path: '/preference',
    name: 'preference',
    component: () => import('@/views/PreferenceView.vue'),
    meta: { titleKey: 'nav.pref' },
  },
  {
    path: '/stations',
    name: 'stations',
    component: () => import('@/views/StationsView.vue'),
    meta: { titleKey: 'nav.stations' },
  },
  {
    path: '/lines',
    name: 'lines',
    component: () => import('@/views/LinesView.vue'),
    meta: { titleKey: 'nav.lines' },
  },
  {
    // 車站路線表與日式車站時刻表：#/station?s=<StationUID>[&w=星期][&l=<LineUID>&d=<方向>][&t=<RunCode>]
    path: '/station',
    name: 'station',
    component: () => import('@/views/StationView.vue'),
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
    return { top: 0 }
  },
})

// 運具守衛：路由標了 meta.transport 而該運具不可用時導回首頁（可用的運具在 main.js 啟動時載入）
router.beforeEach((to) => {
  const t = to.matched.find((r) => r.meta?.transport)?.meta.transport
  if (t && !hasTransport(t)) return { path: '/', replace: true }
  return true
})

router.afterEach((to) => applyTitle(to))

// 切換語言時同步更新網頁標題
watch(
  () => i18n.global.locale.value,
  () => applyTitle(router.currentRoute.value),
)

export default router
