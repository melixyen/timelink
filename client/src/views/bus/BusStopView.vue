<script setup>
/**
 * 站牌經過路線表（二層，開發指引 bus_d2 §7.2、§7.3）：#/bus/stop/<StopUID>[?r=<RouteUID>]
 * - 預設以 StationID 合併：public_bus_stop/station?stop=<StopUID> 回同一範圍、同一 StationID 的所有站牌與經過路線；
 *   沒有 StationID 的站（連江、金門部分站）後端只回單站
 * - 經過路線去重（同路線不同方向分列），依地理序＋路線名排序；r＝從哪條路線點過來，那條標出來
 * - 頁尾「同名站牌」：同範圍、同名但不同站位的站牌，不自動合併，讓使用者自己切換（public_bus_stop/search＋detail，畫好主表後才載入）
 * - 站牌實體縣市（City）可能和路線所屬機關不同（如臺北 284 的福德二路在新北），兩個都標
 * - 每列經過路線右邊顯示預估到站，30 秒 polling（stores/busRealtime.js loadStationEta）：站牌依主管機關分組，
 *   每個機關打一個 EstimatedTimeOfArrival（$filter StopUID 一次查這組全部站牌），站位跨幾個機關就打幾個；
 *   分頁隱藏時不打，回到分頁立刻補一次；某機關失敗保留它上一份，超過 1 分鐘沒更新成功的機關清掉；429 暫停並倒數
 * - 收藏與最近看過（composables/useBusSaved.js，以站位為單位）：標題列右邊星號切換收藏，載入成功時記入最近看過；
 *   站牌找不到（資料更新後消失）且收藏或最近看過有它時，在「找不到」訊息旁提供移除
 * - 地圖：地圖能用時是內嵌地圖 BusStopMap（只畫這個站位自己的站牌），開著時網址帶 map=1：打開是 push、關掉是上一頁，
 *   重新整理或上一頁回到 map=1 的網址時地圖還在；不能用時（沒設金鑰）是外連清單 BusMapPopup（不記網址）
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import BusQrPopup from '@/components/bus/BusQrPopup.vue'
import BusMapPopup from '@/components/bus/BusMapPopup.vue'
import BusStopMap from '@/components/bus/BusStopMap.vue'
import { busAltName, busName, geoIndex, naturalCmp, scopeOf, useBusStore } from '@/stores/bus'
import { loadStationEta, pickRouteEta } from '@/stores/busRealtime'
import { apiErrorText } from '@/utils/apiError'
import { toTai } from '@/utils/tai'
import { busStationKey, useBusSaved } from '@/composables/useBusSaved'
import { hasMap } from '@/maps'
import { closeMapQuery } from '@/utils/busMapRoute'
import '@/assets/bus.css'

const props = defineProps({ stopUid: { type: String, required: true } })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bus = useBusStore()

const data = ref(bus.peekStation(props.stopUid) || null)
const loading = ref(!data.value)
const error = ref('')
const notFound = ref(false) // 找不到站牌時不給重試

async function load() {
  if (!data.value) {
    loading.value = true
    error.value = ''
    try {
      data.value = await bus.getStation(props.stopUid)
    } catch (e) {
      notFound.value = e?.payload?.errorCode === 40420
      error.value = e?.payload?.errorCode === 40420 ? t('bus.notFound.stop', { id: props.stopUid }) : apiErrorText(e)
    } finally {
      loading.value = false
    }
  }
  if (data.value) loadSameName()
}

const poles = computed(() => data.value?.Stops || [])
const scope = computed(() => data.value?.Scope || scopeOf(props.stopUid))
const fromRoute = computed(() => String(route.query.r || '').toUpperCase())

/** 站名：站牌裡最多的那個名字；其他名字另外列 */
const names = computed(() => {
  const count = new Map()
  for (const p of poles.value) {
    const n = busName(p.StopName)
    if (n) count.set(n, (count.get(n) || 0) + 1)
  }
  return [...count.entries()].sort((a, b) => b[1] - a[1]).map((x) => x[0])
})
const title = computed(() => names.value[0] || props.stopUid)
const nameZh = computed(() => {
  const p = poles.value.find((x) => busName(x.StopName) === title.value) || poles.value[0]
  return p?.StopName?.Zh_tw || ''
})
// 收藏與最近看過（站位）
const saved = useBusSaved()
const savedItem = computed(() => {
  if (!data.value || !poles.value.length) return null
  const p = poles.value.find((x) => busName(x.StopName) === title.value) || poles.value[0]
  return {
    id: busStationKey(scope.value, data.value.StationID, props.stopUid),
    stop: props.stopUid,
    scope: scope.value,
    city: p?.City || '',
    name: p?.StopName || null,
    n: poles.value.length,
  }
})
const isFav = computed(() => !!savedItem.value && saved.isFav('stop', savedItem.value.id))
watch(
  savedItem,
  (item) => {
    if (item) saved.addRecent('stop', item)
  },
  { immediate: true },
)
const matchThisStop = (x) => x.stop === props.stopUid
const canRemoveSaved = computed(() => notFound.value && saved.has('stop', matchThisStop))

const cities = computed(() => [...new Set(poles.value.map((p) => p.City).filter((c) => c && c !== scope.value))])

/**
 * 合併後的經過路線：RouteUID＋方向＋往哪裡去重，第一個遇到的站牌當上車站牌；
 * StopUIDs、SubRouteUIDs：這列在這個站位停的所有站牌與子路線（對動態用）
 */
const routes = computed(() => {
  const seen = new Map()
  for (const p of poles.value) {
    for (const r of p.Routes || []) {
      const key = `${r.RouteUID}|${r.Direction}|${r.Headsign?.Zh_tw || ''}`
      if (!seen.has(key)) seen.set(key, { ...r, StopUID: p.StopUID, StopUIDs: [], SubRouteUIDs: [] })
      const x = seen.get(key)
      if (!x.StopUIDs.includes(p.StopUID)) x.StopUIDs.push(p.StopUID)
      if (r.SubRouteUID && !x.SubRouteUIDs.includes(r.SubRouteUID)) x.SubRouteUIDs.push(r.SubRouteUID)
    }
  }
  return [...seen.values()].sort(
    (a, b) =>
      geoIndex(scopeOf(a.RouteUID)) - geoIndex(scopeOf(b.RouteUID)) ||
      naturalCmp(a.RouteName?.Zh_tw, b.RouteName?.Zh_tw) ||
      String(a.RouteUID).localeCompare(String(b.RouteUID)) ||
      a.Direction - b.Direction,
  )
})
function routeSub(r) {
  if (r.IsLastStop) return t('bus.terminal')
  const h = busName(r.Headsign)
  return h ? t('bus.toward', { name: h }) : ''
}
function routeNote(r) {
  return r.StopBoarding === 1 ? t('bus.boardOnly') : r.StopBoarding === -1 ? t('bus.alightOnly') : ''
}
const routeTo = (r) => ({
  path: `/bus/route/${r.RouteUID}`,
  query: { d: String(r.Direction), sub: r.SubRouteUID, v: String(r.Variant), hl: r.StopUID },
})

// ---------------- 公車動態：30 秒 polling ----------------
const ETA_INTERVAL = 30000
const ETA_MAX_AGE = 60000 // 超過 1 分鐘沒更新成功的資料不顯示（使用者規則 2026-12-21）
const etaRows = ref([]) // loadStationEta 的 rows（含 scope）
const etaAt = ref('')
const etaErr = ref(false)
const etaLock = ref(0)
const etaOkAt = new Map() // 機關 → 最後一次成功的本機時間
let etaTimer = 0
let etaLockTimer = 0
let etaStaleTimer = 0
let etaSeq = 0
let alive = true

/** 有經過路線的站牌（沒有路線的站牌不查） */
const etaStops = computed(() => poles.value.filter((p) => (p.Routes || []).length).map((p) => p.StopUID))

function dropStaleEta() {
  const now = Date.now()
  const stale = new Set([...etaOkAt].filter(([, at]) => now - at > ETA_MAX_AGE).map(([sc]) => sc))
  if (!stale.size) return
  for (const sc of stale) etaOkAt.delete(sc)
  etaRows.value = etaRows.value.filter((e) => !stale.has(e.scope))
  if (!etaRows.value.length) {
    etaAt.value = ''
    etaErr.value = false
  }
}
async function refreshEta() {
  if (!alive || document.hidden || etaLock.value > 0 || !etaStops.value.length) return
  const seq = ++etaSeq
  try {
    const r = await loadStationEta(etaStops.value)
    if (seq !== etaSeq) return
    const now = Date.now()
    for (const sc of r.ok) etaOkAt.set(sc, now)
    // 成功的機關換成新資料；失敗的機關保留上一份（之後超過 1 分鐘由 dropStaleEta 清掉）
    const okSet = new Set(r.ok)
    etaRows.value = [...etaRows.value.filter((e) => !okSet.has(e.scope)), ...r.rows]
    if (r.updatedAt) etaAt.value = r.updatedAt.slice(11, 19)
    etaErr.value = r.failed.length > 0
  } catch (e) {
    if (seq !== etaSeq) return
    if (e?.status === 429) enterEtaLock(e.retrySec || 60)
    else etaErr.value = true
  }
  dropStaleEta()
}
function enterEtaLock(sec) {
  etaLock.value = sec
  clearInterval(etaLockTimer)
  etaLockTimer = setInterval(() => {
    etaLock.value--
    if (etaLock.value <= 0) {
      clearInterval(etaLockTimer)
      etaLock.value = 0
      refreshEta()
    }
  }, 1000)
}
function startEta() {
  stopEta()
  refreshEta()
  etaTimer = setInterval(refreshEta, ETA_INTERVAL)
  etaStaleTimer = setInterval(dropStaleEta, 5000)
}
function stopEta() {
  clearInterval(etaTimer)
  clearInterval(etaStaleTimer)
  clearInterval(etaLockTimer)
  etaTimer = etaStaleTimer = etaLockTimer = 0
  etaLock.value = 0
  etaSeq++
}
watch(
  () => etaStops.value.join(','),
  (key) => (key ? startEta() : stopEta()),
  { immediate: true },
)
function onVisibility() {
  if (!document.hidden) {
    dropStaleEta()
    refreshEta()
  }
}
document.addEventListener('visibilitychange', onVisibility)
onBeforeUnmount(() => {
  alive = false
  document.removeEventListener('visibilitychange', onVisibility)
  stopEta()
})

/** 一列經過路線的動態文字與樣式（同路線站牌表 etaText／etaClass） */
function rowEta(r) {
  const e = pickRouteEta(etaRows.value, r)
  if (!e) return { text: '', cls: '' }
  if (e.minutes !== null) {
    return e.minutes > 0 ? { text: t('bus.rt.minutes', { n: e.minutes }), cls: 'is-min' } : { text: t('bus.rt.soon'), cls: 'is-soon' }
  }
  const text = [t('bus.rt.normal'), t('bus.rt.notDeparted'), t('bus.rt.noStop'), t('bus.rt.lastPassed'), t('bus.rt.noService')][e.status] || ''
  return { text, cls: text ? 'is-status' : '' }
}
const routeEta = computed(() => {
  const m = new Map()
  for (const r of routes.value) m.set(`${r.RouteUID}|${r.Direction}|${r.Headsign?.Zh_tw || ''}`, rowEta(r))
  return m
})
const etaOf = (r) => routeEta.value.get(`${r.RouteUID}|${r.Direction}|${r.Headsign?.Zh_tw || ''}`) || { text: '', cls: '' }

// 同名站牌（不同站位）：stop/search 的結果已經是站位，同範圍同名、但不是這個站位的列出來，各補上經過的路線
const same = ref([])
const sameLoading = ref(false)
async function loadSameName() {
  const q = nameZh.value
  if (!q) return
  sameLoading.value = true
  try {
    const res = await bus.getSameName(q, scope.value)
    const norm = (s) => toTai(String(s || '')).replace(/\s+/g, '')
    const mine = new Set(poles.value.map((p) => p.StopUID))
    const others = (res?.Groups || []).filter(
      (g) => g.Scope === scope.value && norm(g.StationName?.Zh_tw) === norm(q) && !(g.StopUIDs || []).some((u) => mine.has(u)),
    )
    if (!others.length) return
    const uids = []
    const owner = new Map()
    for (const g of others) {
      for (const u of g.StopUIDs || []) {
        if (uids.length >= 100) break
        uids.push(u)
        owner.set(u, g)
      }
    }
    const det = await bus.getStopDetails(uids)
    const routesBy = new Map()
    for (const s of det?.Stops || []) {
      const g = owner.get(s.StopUID)
      if (!g) continue
      if (!routesBy.has(g)) routesBy.set(g, new Set())
      for (const r of s.Routes || []) routesBy.get(g).add(busName(r.RouteName))
    }
    same.value = others.map((g) => {
      const list = [...(routesBy.get(g) || [])].filter(Boolean).sort(naturalCmp)
      return {
        key: `${g.Scope}|${g.StationID || g.StopUIDs[0]}`,
        stopUid: g.StopUIDs[0],
        city: g.City,
        poles: g.StopUIDs.length,
        routeText: list.slice(0, 8).join('、') + (list.length > 8 ? '…' : ''),
        routeCount: list.length,
      }
    })
  } catch {
    same.value = []
  } finally {
    sameLoading.value = false
  }
}
load() // 有快取時會直接做到 loadSameName，要在它用到的都宣告之後

const qrOpen = ref(false)
const mapOpen = ref(false) // 地圖不能用時的外連清單（不記網址）
// 內嵌地圖：網址帶 map=1（同路線頁）
const canMap = hasMap()
const mapInline = computed(() => canMap && route.query.map === '1')
function openMap() {
  if (!canMap) {
    mapOpen.value = true
    return
  }
  if (route.query.map !== '1') router.push({ path: route.path, query: { ...route.query, map: '1' } })
}
function closeMap() {
  closeMapQuery(router, route, ['map'])
}
const mapViewKey = computed(() => `${scope.value}|${data.value?.StationID || props.stopUid}`)
const mapPoints = computed(() =>
  poles.value.map((p, i) => ({
    key: p.StopUID,
    name: `${busName(p.StopName)}（${i + 1}）`,
    note: [...new Set((p.Routes || []).map((r) => busName(r.RouteName)))].slice(0, 8).join('、'),
    lat: p.Position?.Lat,
    lon: p.Position?.Lon,
    current: p.StopUID === props.stopUid,
  })),
)

function goBack() {
  if (window.history.state?.back) router.back()
  else router.push('/bus')
}
</script>

<template>
  <div class="bus-pg">
    <header class="bus-hd">
      <button type="button" class="bus-hd__back" :aria-label="t('bus.back')" :title="t('bus.back')" @click="goBack">
        <V3Icon name="back" :size="20" />
      </button>
      <div class="bus-hd__main">
        <h1 class="bus-hd__title">{{ title }}</h1>
        <div class="bus-hd__sub">
          <span class="bus-tag" :class="{ 'is-thb': scope === 'THB' }">{{ bus.scopeLabel(scope) }}</span>
          <span v-for="c in cities" :key="c" class="bus-tag is-city">{{ bus.scopeLabel(c) }}</span>
          <span v-if="poles.length > 1">{{ t('bus.poles', { n: poles.length }) }}</span>
          <span v-if="names.length > 1">{{ t('bus.alsoNamed', { names: names.slice(1).join('、') }) }}</span>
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
        @click="saved.toggleFav('stop', savedItem)"
      >
        <V3Icon :name="isFav ? 'starf' : 'star'" :size="22" />
      </button>
    </header>

    <train-spinner v-if="loading" block :text="t('common.loading')" />
    <p v-else-if="error" class="bus-msg is-error">
      {{ error }}
      <button v-if="!notFound" type="button" class="bus-retry" @click="load">{{ t('bus.retry') }}</button>
      <button v-if="canRemoveSaved" type="button" class="bus-retry" @click="saved.remove('stop', matchThisStop)">
        {{ t('bus.saved.remove') }}
      </button>
    </p>
    <template v-else-if="data">
      <div class="bus-tools">
        <button type="button" class="bus-tool" @click="qrOpen = true"><BusIcon name="qr" :size="16" />{{ t('bus.tool.qr') }}</button>
        <button type="button" class="bus-tool" @click="openMap"><BusIcon name="map" :size="16" />{{ t('bus.tool.map') }}</button>
      </div>

      <h2 class="bus-sec">{{ t('bus.passing', { n: routes.length }) }}</h2>
      <p v-if="etaAt || (etaErr && etaRows.length)" class="bus-rt-note">
        <span v-if="etaAt">{{ t('bus.rt.updatedAt', { time: etaAt }) }}</span>
        <span v-if="etaErr && etaRows.length" class="is-err">{{ t('bus.rt.failed') }}</span>
      </p>
      <p v-if="!routes.length" class="bus-msg">{{ t('bus.noRoutes') }}</p>
      <ul v-else class="bus-list">
        <li v-for="r in routes" :key="`${r.RouteUID}|${r.Direction}|${r.SubRouteUID}|${r.Variant}`">
          <BusRouteRow
            :name="busName(r.RouteName) || r.RouteUID"
            :scope="scopeOf(r.RouteUID)"
            :sub="routeSub(r)"
            :alt="busAltName(r.RouteName)"
            :note="r.RouteUID === fromRoute ? t('bus.fromHere') : routeNote(r)"
            :to="routeTo(r)"
            :current="r.RouteUID === fromRoute"
            :rt="etaOf(r).text"
            :rt-class="etaOf(r).cls"
          />
        </li>
      </ul>

      <template v-if="same.length">
        <h2 class="bus-sec">{{ t('bus.sameName') }}</h2>
        <ul class="bus-list">
          <li v-for="g in same" :key="g.key">
            <RouterLink :to="`/bus/stop/${g.stopUid}`" class="bus-row is-same">
              <span class="bus-row__body">
                <span class="bus-row__sub">{{ title }}</span>
                <span class="bus-row__note">{{ g.routeText || t('bus.noRoutes') }}</span>
              </span>
              <span v-if="g.city && g.city !== scope" class="bus-tag is-city">{{ bus.scopeLabel(g.city) }}</span>
              <V3Icon name="chevr" :size="16" class="bus-row__go" />
            </RouterLink>
          </li>
        </ul>
      </template>

      <div v-if="etaLock > 0" class="bus-rt-toast" role="status">
        {{ t('bus.rt.rateLimited', { n: etaLock }) }}
      </div>
      <BusQrPopup v-model="qrOpen" :title="title" />
      <BusStopMap
        v-if="canMap"
        :alive="mapInline"
        :title="t('bus.map.stopTitle', { name: title })"
        :poles="poles"
        :current="stopUid"
        :scope="scope"
        :view-key="mapViewKey"
        @close="closeMap"
      />
      <BusMapPopup v-else v-model="mapOpen" :title="t('bus.map.stopTitle', { name: title })" :points="mapPoints" />
    </template>
  </div>
</template>
