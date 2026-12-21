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
 */
import { computed, nextTick, onActivated, onBeforeUnmount, onDeactivated, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import BusIcon from '@/components/bus/BusIcon.vue'
import BusQrPopup from '@/components/bus/BusQrPopup.vue'
import BusMapPopup from '@/components/bus/BusMapPopup.vue'
import BusRouteMap from '@/components/bus/BusRouteMap.vue'
import { hasMapsKey } from '@/utils/googleMaps'
import { closeMapQuery } from '@/utils/busMapRoute'
import V3Sheet from '@/components/V3Sheet.vue'
import { busName, useBusStore } from '@/stores/bus'
import { inferBusStops, loadEta } from '@/stores/busRealtime'
import { useUserPreference } from '@/stores/userPreference'
import { apiErrorText } from '@/utils/apiError'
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

async function load() {
  if (data.value) return
  loading.value = true
  error.value = ''
  try {
    data.value = await bus.getRoute(props.routeUid)
  } catch (e) {
    error.value = e?.payload?.errorCode === 40420 ? t('bus.notFound.route', { id: props.routeUid }) : apiErrorText(e)
  } finally {
    loading.value = false
  }
}
load()

const info = computed(() => data.value?.Route || null)
const routeName = computed(() => busName(info.value?.RouteName) || props.routeUid)
const scope = computed(() => info.value?.Scope || props.routeUid.slice(0, 3))
const operators = computed(() =>
  [...new Set((info.value?.Operators || []).map((o) => busName(o.OperatorName)).filter(Boolean))].join('、'),
)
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
          <span class="bus-hd__badge">{{ routeName }}</span>
          <span v-if="ends" class="bus-hd__ends">{{ ends }}</span>
        </h1>
        <div class="bus-hd__sub">
          <span class="bus-tag" :class="{ 'is-thb': scope === 'THB' }">{{ bus.scopeLabel(scope) }}</span>
          <span v-if="operators">{{ operators }}</span>
        </div>
      </div>
    </header>

    <train-spinner v-if="loading" block :text="t('common.loading')" />
    <p v-else-if="error" class="bus-msg is-error">{{ error }}</p>
    <template v-else-if="data">
      <div class="bus-tools">
        <button type="button" class="bus-tool" @click="qrOpen = true"><BusIcon name="qr" :size="16" />{{ t('bus.tool.qr') }}</button>
        <button type="button" class="bus-tool" @click="openMap"><BusIcon name="map" :size="16" />{{ t('bus.tool.map') }}</button>
        <button type="button" class="bus-tool" @click="fareOpen = true"><BusIcon name="ticket" :size="16" />{{ t('bus.tool.fare') }}</button>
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

        <div v-if="times.length || (curOps && curOps !== operators)" class="bus-card">
          <dl class="bus-kv">
            <template v-for="x in times" :key="x.k">
              <dt>{{ x.k }}</dt>
              <dd>{{ x.v }}</dd>
            </template>
            <template v-if="curOps && curOps !== operators">
              <dt>{{ t('bus.operator') }}</dt>
              <dd class="is-text">{{ curOps }}</dd>
            </template>
          </dl>
        </div>

        <p v-if="etaAt || (etaErr && eta.size)" class="bus-rt-note">
          <span v-if="etaAt">{{ t('bus.rt.updatedAt', { time: etaAt }) }}</span>
          <span v-if="etaErr && eta.size" class="is-err">{{ t('bus.rt.failed') }}</span>
        </p>
        <ol ref="listEl" class="bus-stops" :aria-label="t('bus.stopList')">
          <li
            v-for="(s, i) in stops"
            :key="`${s.StopUID}-${i}`"
            :class="{ 'is-hl': s.StopUID === hl, 'is-first': i === 0, 'is-last': i === stops.length - 1 }"
          >
            <RouterLink :to="stopTo(s)" class="bus-stop">
              <span class="bus-stop__rail" aria-hidden="true"><i /></span>
              <span class="bus-stop__body">
                <span class="bus-stop__name">{{ busName(s.StopName) || s.StopUID }}</span>
                <span v-if="boardingText(s.StopBoarding) || (s.City && s.City !== scope)" class="bus-stop__tags">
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
.bus-rt-note {
  margin: 0 2px;
  font-size: 11.5px;
  color: var(--v3-text-3);
  display: flex;
  gap: 8px;
}
.bus-rt-note .is-err {
  color: #c0392b;
}
/* 限流提示：右下角小訊息，不蓋住畫面（同 busp.html 的鎖定提示，改小） */
.bus-rt-toast {
  position: fixed;
  right: 14px;
  bottom: calc(14px + env(safe-area-inset-bottom, 0px));
  z-index: 60;
  max-width: min(78vw, 320px);
  background: var(--v3-navy);
  color: #fff;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.5;
  border-radius: 10px;
  padding: 10px 12px;
  box-shadow: 0 6px 20px rgb(0 0 0 / 0.25);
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
</style>
