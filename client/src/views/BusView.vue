<script setup>
/**
 * 公車客運的外殼（開發指引 bus_d2 §4）：
 *   #/bus?q=284[&m=stop]          一層：查詢首頁（鍵盤＋全國搜尋）
 *   #/bus/route/<RouteUID>?d&sub&v&hl  二層：路線站牌表
 *   #/bus/stop/<StopUID>[?r=<RouteUID>] 二層：站牌（站位合併）經過路線表
 * 路線 ↔ 站牌無限互點都是 router.push，上一頁逐層退回；首頁用 v-show 保留，回來時輸入與結果都還在。
 * 三種畫面是同一個路由紀錄，換頁的捲動由這裡處理：往前（push）回到頂端，上一頁／下一頁還原離開時的位置
 */
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, watch } from 'vue'
import { onBeforeRouteUpdate, useRoute } from 'vue-router'
import BusHome from '@/views/bus/BusHome.vue'
import { loadBusRouteView, loadBusStopView } from '@/views/bus/busPages'
import { useBusStore } from '@/stores/bus'

// 路線頁、站牌頁各自一個 chunk：router 換頁前已等它載完（busPages.js），這裡只是取用。
// KeepAlive 不用 include：非同步元件第一次 render 時還沒解析出名稱，include 比對不到會直接卸載；裡面只放路線頁，用 :key 區分
const BusRouteView = defineAsyncComponent(loadBusRouteView)
const BusStopView = defineAsyncComponent(loadBusStopView)

const route = useRoute()
const bus = useBusStore()
bus.ensureScopes()

const kind = computed(() => (route.params.id ? route.params.kind : ''))
const id = computed(() => String(route.params.id || '').toUpperCase())
const pageKey = computed(() => (kind.value ? `${kind.value}/${id.value}` : 'home'))

// 捲動位置：以 vue-router 存在 history.state 的 position 當鍵
const scrollAt = new Map()
let popped = false
const onPop = () => {
  popped = true
}
onMounted(() => window.addEventListener('popstate', onPop))
onBeforeUnmount(() => window.removeEventListener('popstate', onPop))

onBeforeRouteUpdate(() => {
  const pos = window.history.state?.position
  if (pos !== undefined) scrollAt.set(pos, window.scrollY)
})

watch(pageKey, async (key, old) => {
  if (key === old) return
  const wasPop = popped
  popped = false
  await nextTick()
  const pos = window.history.state?.position
  if (wasPop && scrollAt.has(pos)) {
    const y = scrollAt.get(pos)
    // 內容（快取的資料）畫好再捲
    requestAnimationFrame(() => requestAnimationFrame(() => window.scrollTo({ top: y, behavior: 'instant' })))
  } else if (!route.query.hl) {
    window.scrollTo({ top: 0, behavior: 'instant' })
  }
})
// 只改網址參數（輸入、切換方向）不算換頁，不動捲動
watch(
  () => route.fullPath,
  () => {
    popped = false
  },
  { flush: 'post' },
)
</script>

<template>
  <div class="bus-shell">
    <BusHome v-show="!kind" :active="!kind" />
    <!-- 路線頁用 KeepAlive 保留（每條路線一份，最多 5 條）：進站牌頁時暫停，回上一頁是同一頁、同一張地圖 -->
    <KeepAlive :max="5">
      <BusRouteView v-if="kind === 'route'" :key="id" :route-uid="id" />
    </KeepAlive>
    <BusStopView v-if="kind === 'stop'" :key="id" :stop-uid="id" />
  </div>
</template>
