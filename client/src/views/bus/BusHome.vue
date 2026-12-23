<script setup>
/**
 * 公車查詢首頁（一層，開發指引 bus_d2 §5）：
 * - 兩個模式：找路線（public_bus_route/search）、找站牌（public_bus_stop/search）；全國一次找，不帶 scope，limit=100
 * - 輸入即查（250ms），網址同步成 #/bus?q=284（找站牌加 m=stop），重新整理或分享都能還原
 * - 結果在前端重排：完全相符絕對最前 → 開頭相符 → 包含；同級依地理序（stores/bus.js 的 GEO_ORDER），再依路線名
 * - 路線模式有數字／符號鍵盤：手機黏在底部導覽上面（可收起），桌機放左欄；輸入框預設不叫出手機鍵盤，按「手機鍵盤」才用系統鍵盤
 * - 第三個分頁「起訖」（Melix 2026-12-23）：#/bus?m=od&from=&to=，上車、下車各用站名、路線站牌或地圖選，
 *   查 public_bus_od/plan（直達與一次轉乘）；狀態在 composables/useBusOd.js，表單 BusOdForm、結果 BusOdResults
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import BusKeypad from '@/components/bus/BusKeypad.vue'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import BusNearbyMap from '@/components/bus/BusNearbyMap.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import { hasMapsKey } from '@/utils/googleMaps'
import { closeMapQuery } from '@/utils/busMapRoute'
import { busAltName, busName, naturalCmp, sortRoutes, sortStopGroups, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import BusSavedList from '@/components/bus/BusSavedList.vue'
import BusOdForm from '@/components/bus/BusOdForm.vue'
import BusOdResults from '@/components/bus/BusOdResults.vue'
import { useBusOd } from '@/composables/useBusOd'
import { useLayout } from '@/utils/media'
import '@/assets/bus.css'

const props = defineProps({ active: { type: Boolean, default: true } })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bus = useBusStore()
const layout = useLayout()
const isMobile = computed(() => layout.value === 'mobile')

const LIMIT = 100
const MODES = ['route', 'stop', 'od']
const modeOf = (m) => (m === 'stop' || m === 'od' ? m : 'route')
const mode = ref(modeOf(route.query.m))
const od = useBusOd()
const text = ref(String(route.query.q || bus.home.q || ''))
const sysKb = ref(false) // 路線模式用手機的系統鍵盤
const padOpen = ref(true)
const inputEl = ref(null)
const dockEl = ref(null)

// 手機鍵盤的高度給「回到頂端」圓鈕避開（bus.css 的 --bus-dock-h）
let dockRO = null
function setDockH() {
  const h = dockEl.value ? dockEl.value.offsetHeight : 0
  document.documentElement.style.setProperty('--bus-dock-h', `${h}px`)
}
onMounted(() => {
  if (typeof ResizeObserver !== 'undefined') {
    dockRO = new ResizeObserver(setDockH)
    watch(dockEl, (el, old) => {
      if (old) dockRO.unobserve(old)
      if (el) dockRO.observe(el)
      setDockH()
    }, { immediate: true })
  }
})
onBeforeUnmount(() => {
  dockRO?.disconnect()
  document.documentElement.style.removeProperty('--bus-dock-h')
})

const loading = ref(false)
const error = ref('')
const total = ref(0)
const items = ref([])
const searched = ref('') // 目前結果對應的字串

// 查詢字串：和後端一樣去空白、轉小寫、臺→台（快取共用；後端會再正規化一次）
const qNorm = computed(() => text.value.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase())

let timer = null
let seq = 0
async function run(q, m) {
  const my = ++seq
  if (!q) {
    items.value = []
    total.value = 0
    error.value = ''
    loading.value = false
    searched.value = ''
    return
  }
  const cached = bus.peekSearch(m, q)
  if (!cached) loading.value = true
  error.value = ''
  try {
    const data = cached || (m === 'stop' ? await bus.searchStops(q) : await bus.searchRoutes(q))
    if (my !== seq) return
    total.value = data?.Total ?? 0
    items.value = m === 'stop' ? sortStopGroups(data?.Groups || []) : sortRoutes(data?.Routes || [])
    searched.value = q
    if (m === 'stop') loadSameNameRoutes(my)
  } catch (e) {
    if (my !== seq) return
    items.value = []
    total.value = 0
    error.value = apiErrorText(e)
    searched.value = q
  } finally {
    if (my === seq) loading.value = false
  }
}

// 站名搜尋：同範圍同名的站位（不同位置）列出來會一模一樣，補上經過的路線讓人分得出來（一次 stop/detail，最多 100 個站牌）
const routesOf = ref({}) // 站位鍵 → 經過的路線文字
const stationKey = (g) => `${g.Scope}|${g.StationID || g.StopUIDs[0]}`
async function loadSameNameRoutes(my) {
  routesOf.value = {}
  const count = new Map()
  for (const g of items.value) {
    const k = `${g.Scope}|${g.StationName?.Zh_tw}`
    count.set(k, (count.get(k) || 0) + 1)
  }
  const dup = items.value.filter((g) => count.get(`${g.Scope}|${g.StationName?.Zh_tw}`) > 1)
  if (!dup.length) return
  const uids = []
  const owner = new Map()
  for (const g of dup) {
    for (const uid of g.StopUIDs) {
      if (uids.length >= 100) break
      uids.push(uid)
      owner.set(uid, stationKey(g))
    }
  }
  try {
    const det = await bus.getStopDetails(uids)
    if (my !== seq) return
    const names = {}
    for (const s of det?.Stops || []) {
      const k = owner.get(s.StopUID)
      if (!k) continue
      names[k] = names[k] || new Set()
      for (const r of s.Routes || []) names[k].add(busName(r.RouteName))
    }
    const out = {}
    for (const [k, set] of Object.entries(names)) {
      const list = [...set].filter(Boolean).sort(naturalCmp)
      if (list.length) out[k] = list.slice(0, 6).join('、') + (list.length > 6 ? '…' : '')
    }
    routesOf.value = out
  } catch {
    /* 補充資訊，失敗就不顯示 */
  }
}
function stopNote(g) {
  const n = t('bus.stopCount', { n: g.StopUIDs.length })
  const r = routesOf.value[stationKey(g)]
  return r ? `${n}・${r}` : n
}

function schedule(immediate = false) {
  clearTimeout(timer)
  const q = qNorm.value
  const m = mode.value
  if (m === 'od') return
  if (immediate) run(q, m)
  else timer = setTimeout(() => run(q, m), 250)
}
onBeforeUnmount(() => clearTimeout(timer))

// 網址同步：只在首頁顯示中時改網址（replace，不進 history）
let urlTimer = null
function syncUrl() {
  clearTimeout(urlTimer)
  urlTimer = setTimeout(() => {
    if (!props.active || route.params.id) return
    const query = { ...route.query } // 地圖選站的參數（map、lat、lng、r）留著
    const q = text.value.trim()
    if (q) query.q = q
    else delete query.q
    if (mode.value === 'route') delete query.m
    else query.m = mode.value
    // 起訖分頁的起訖點只在起訖分頁時留在網址
    for (const k of ['from', 'to']) {
      const v = mode.value === 'od' ? od[k].value : ''
      if (v) query[k] = v
      else delete query[k]
    }
    if (['q', 'm', 'from', 'to'].every((k) => (route.query[k] || '') === (query[k] || ''))) return
    router.replace({ path: '/bus', query })
  }, 400)
}

watch(text, () => {
  bus.home.q = text.value
  schedule()
  syncUrl()
})
watch(mode, () => {
  bus.home.mode = mode.value
  schedule(true)
  syncUrl()
})
// 從外部改網址（上一頁、分享連結）時跟著換
watch(
  () => [route.query.q, route.query.m, route.params.id],
  ([q, m, id]) => {
    if (id) return
    const nq = String(q || '')
    const nm = modeOf(m)
    if (nm !== mode.value) mode.value = nm
    if (nq !== text.value.trim()) text.value = nq
  },
)
schedule(true)

function press(k) {
  text.value += k
}
// 顏色鍵：不管輸入框原本有什麼，直接換成該顏色開頭
function setText(k) {
  text.value = k
}
function backspace() {
  text.value = [...text.value].slice(0, -1).join('')
}
function clear() {
  text.value = ''
  nextTick(() => inputEl.value?.focus({ preventScroll: true }))
}
function toggleSysKb() {
  sysKb.value = !sysKb.value
  if (sysKb.value) padOpen.value = false
  nextTick(() => {
    inputEl.value?.blur()
    inputEl.value?.focus({ preventScroll: true })
  })
}
function setMode(m) {
  mode.value = m
  nextTick(() => inputEl.value?.focus({ preventScroll: true }))
}

const showPad = computed(() => mode.value === 'route')

// 地圖選站（找站牌模式；有 Google 地圖金鑰時才有）。開著時網址是 #/bus?m=stop&map=near&lat=&lng=&r=：
// 打開是 push，點標記進站牌頁後按上一頁會回到地圖（點、半徑從網址還原），關掉是上一頁
const canNearby = hasMapsKey()
// 地圖存在（nearAlive）：在首頁時照網址；進站牌頁、路線頁（二層）時維持原狀，地圖藏著不銷毀，回來直接顯示同一張
const nearAlive = ref(false)
watch(
  () => [route.params.id, route.query.map],
  ([id, m]) => {
    if (!id) nearAlive.value = m === 'near'
  },
  { immediate: true },
)
const nearVisible = computed(() => nearAlive.value && !route.params.id)
function closeNearby() {
  closeMapQuery(router, route, ['map', 'lat', 'lng', 'r'])
}
function openNearby() {
  const query = { ...route.query, m: 'stop', map: 'near' }
  const n = bus.home.near
  if (n && !query.lat) {
    query.lat = Number(n.lat).toFixed(5)
    query.lng = Number(n.lng).toFixed(5)
    query.r = String(n.radius)
  }
  router.push({ path: '/bus', query })
}
function onNearbyStop(uid) {
  router.push(`/bus/stop/${uid}`)
}
const inputMode = computed(() => (mode.value === 'route' && !sysKb.value ? 'none' : 'search'))
const tooMany = computed(() => total.value > LIMIT)

function routeSub(r) {
  const a = busName(r.DepartureStopName)
  const b = busName(r.DestinationStopName)
  return a && b ? `${a} ⇄ ${b}` : a || b
}
</script>

<template>
  <div class="bus-home" :class="{ 'is-mobile': isMobile, 'has-pad': showPad && isMobile && padOpen }">
    <section class="bus-home__panel">
      <h1 class="bus-home__title">{{ t('nav.bus') }}</h1>
      <div class="v3-seg bus-home__tabs" role="radiogroup" :aria-label="t('bus.mode')">
        <button
          v-for="m in MODES"
          :key="m"
          type="button"
          role="radio"
          :class="{ 'is-on': mode === m }"
          :aria-checked="mode === m ? 'true' : 'false'"
          @click="setMode(m)"
        >
          {{ t(`bus.mode.${m}`) }}
        </button>
      </div>

      <BusOdForm v-if="mode === 'od'" :od="od" :active="active" />
      <div v-else class="bus-search">
        <V3Icon name="search" :size="18" class="bus-search__ic" />
        <input
          ref="inputEl"
          v-model="text"
          type="search"
          class="bus-search__in"
          :class="{ 'is-route': mode === 'route' }"
          :inputmode="inputMode"
          enterkeyhint="search"
          autocomplete="off"
          autocapitalize="characters"
          spellcheck="false"
          :placeholder="t(`bus.placeholder.${mode}`)"
          :aria-label="t(`bus.placeholder.${mode}`)"
        />
        <button
          v-if="mode === 'route' && isMobile"
          type="button"
          class="bus-search__kb"
          :class="{ 'is-on': sysKb }"
          :aria-pressed="sysKb ? 'true' : 'false'"
          @click="toggleSysKb"
        >
          {{ t('bus.sysKeyboard') }}
        </button>
      </div>

      <button v-if="mode === 'stop' && canNearby" type="button" class="bus-nearby-btn" @click="openNearby">
        <BusIcon name="map" :size="18" />
        <span>{{ t('bus.nearby.open') }}</span>
        <V3Icon name="chevr" :size="14" class="bus-nearby-btn__go" />
      </button>

      <!-- 桌機：鍵盤放左欄 -->
      <BusKeypad v-if="showPad && !isMobile" class="bus-home__pad" stacked @input="press" @set="setText" @backspace="backspace" @clear="clear" />
    </section>

    <section class="bus-home__result" aria-live="polite">
      <BusOdResults v-if="mode === 'od'" :od="od" />
      <train-spinner v-else-if="loading" block :text="t('common.loading')" />
      <p v-else-if="error" class="bus-msg is-error">
        {{ error }}
        <button type="button" class="bus-retry" @click="run(searched, mode)">{{ t('bus.retry') }}</button>
      </p>
      <template v-else-if="!searched">
        <p class="bus-msg">{{ t(`bus.hint.${mode}`) }}</p>
        <BusSavedList :kind="mode" />
      </template>
      <p v-else-if="!items.length" class="bus-msg">{{ t('bus.noResult', { q: searched }) }}</p>
      <template v-else>
        <p class="bus-count">
          <template v-if="tooMany">{{ t('bus.tooMany', { n: total, limit: LIMIT }) }}</template>
          <template v-else>{{ t('bus.count', { n: total }) }}</template>
        </p>
        <ul class="bus-list">
          <template v-if="mode === 'route'">
            <li v-for="r in items" :key="r.RouteUID">
              <BusRouteRow
                :name="busName(r.RouteName)"
                :scope="r.Scope"
                :sub="routeSub(r)"
                :alt="busAltName(r.RouteName)"
                :alt-mark="searched"
                :to="`/bus/route/${r.RouteUID}`"
              />
            </li>
          </template>
          <template v-else>
            <li v-for="g in items" :key="stationKey(g)">
              <BusRouteRow
                class="is-stop"
                :name="busName(g.StationName)"
                :scope="g.Scope"
                :note="stopNote(g)"
                :to="`/bus/stop/${g.StopUIDs[0]}`"
              />
            </li>
          </template>
        </ul>
      </template>
    </section>

    <BusNearbyMap v-if="canNearby" :alive="nearAlive" :visible="nearVisible" @close="closeNearby" @stop="onNearbyStop" />

    <!-- 手機：鍵盤黏在底部導覽上面，可收起 -->
    <div v-if="showPad && isMobile" ref="dockEl" class="bus-dock" :class="{ 'is-open': padOpen }">
      <button type="button" class="bus-dock__tog" :aria-expanded="padOpen ? 'true' : 'false'" @click="padOpen = !padOpen">
        <V3Icon :name="padOpen ? 'chev' : 'chevu'" :size="14" />
        <span>{{ padOpen ? t('bus.padHide') : t('bus.padShow') }}</span>
      </button>
      <BusKeypad v-if="padOpen" @input="press" @set="setText" @backspace="backspace" @clear="clear" />
    </div>
  </div>
</template>
