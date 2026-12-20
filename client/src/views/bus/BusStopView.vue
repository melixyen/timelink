<script setup>
/**
 * 站牌經過路線表（二層，開發指引 bus_d2 §7.2、§7.3）：#/bus/stop/<StopUID>[?r=<RouteUID>]
 * - 預設以 StationID 合併：public_bus_stop/station?stop=<StopUID> 回同一範圍、同一 StationID 的所有站牌與經過路線；
 *   沒有 StationID 的站（連江、金門部分站）後端只回單站
 * - 經過路線去重（同路線不同方向分列），依地理序＋路線名排序；r＝從哪條路線點過來，那條標出來
 * - 頁尾「同名站牌」：同範圍、同名但不同站位的站牌，不自動合併，讓使用者自己切換（public_bus_stop/search＋detail，畫好主表後才載入）
 * - 站牌實體縣市（City）可能和路線所屬機關不同（如臺北 284 的福德二路在新北），兩個都標
 */
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import BusQrPopup from '@/components/bus/BusQrPopup.vue'
import BusMapPopup from '@/components/bus/BusMapPopup.vue'
import { busName, geoIndex, naturalCmp, scopeOf, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { toTai } from '@/utils/tai'
import '@/assets/bus.css'

const props = defineProps({ stopUid: { type: String, required: true } })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bus = useBusStore()

const data = ref(bus.peekStation(props.stopUid) || null)
const loading = ref(!data.value)
const error = ref('')

async function load() {
  if (!data.value) {
    loading.value = true
    error.value = ''
    try {
      data.value = await bus.getStation(props.stopUid)
    } catch (e) {
      error.value = e?.payload?.errorCode === 40420 ? t('bus.notFound.stop', { id: props.stopUid }) : apiErrorText(e)
    } finally {
      loading.value = false
    }
  }
  if (data.value) loadSameName()
}
load()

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
const cities = computed(() => [...new Set(poles.value.map((p) => p.City).filter((c) => c && c !== scope.value))])

/** 合併後的經過路線：RouteUID＋方向＋往哪裡去重，第一個遇到的站牌當上車站牌 */
const routes = computed(() => {
  const seen = new Map()
  for (const p of poles.value) {
    for (const r of p.Routes || []) {
      const key = `${r.RouteUID}|${r.Direction}|${r.Headsign?.Zh_tw || ''}`
      if (!seen.has(key)) seen.set(key, { ...r, StopUID: p.StopUID })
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

const qrOpen = ref(false)
const mapOpen = ref(false)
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
    </header>

    <train-spinner v-if="loading" block :text="t('common.loading')" />
    <p v-else-if="error" class="bus-msg is-error">{{ error }}</p>
    <template v-else-if="data">
      <div class="bus-tools">
        <button type="button" class="bus-tool" @click="qrOpen = true"><BusIcon name="qr" :size="16" />{{ t('bus.tool.qr') }}</button>
        <button type="button" class="bus-tool" @click="mapOpen = true"><BusIcon name="map" :size="16" />{{ t('bus.tool.map') }}</button>
      </div>

      <h2 class="bus-sec">{{ t('bus.passing', { n: routes.length }) }}</h2>
      <p v-if="!routes.length" class="bus-msg">{{ t('bus.noRoutes') }}</p>
      <ul v-else class="bus-list">
        <li v-for="r in routes" :key="`${r.RouteUID}|${r.Direction}|${r.SubRouteUID}|${r.Variant}`">
          <BusRouteRow
            :name="busName(r.RouteName) || r.RouteUID"
            :scope="scopeOf(r.RouteUID)"
            :sub="routeSub(r)"
            :note="r.RouteUID === fromRoute ? t('bus.fromHere') : routeNote(r)"
            :to="routeTo(r)"
            :current="r.RouteUID === fromRoute"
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

      <BusQrPopup v-model="qrOpen" :title="title" />
      <BusMapPopup v-model="mapOpen" :title="t('bus.map.stopTitle', { name: title })" :points="mapPoints" />
    </template>
  </div>
</template>
