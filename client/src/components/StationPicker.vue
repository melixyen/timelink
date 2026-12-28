<script setup>
/**
 * 起訖選擇器：點表單上的起點或終點站牌就打開（旅程、軌道運輸用 EndPicker 放的這一個，公車客運的起訖在 BusOdForm 自己放一個）。
 *   最上面是共用的輸入框（EndField input 模式）：顯示目前選定的或打的字，打字時緊貼下方浮出快速選單，點一個就選好並關掉
 *   下面是各選擇器，一次看一個：手機在最下面的深色工具列切換，電腦在標題列切換（放不下時兩邊有小的左右鈕，按一次移一個分頁）
 *     路線清單、路網圖（找車站時）：手機各一個分頁；電腦並排在「軌道運輸」一個分頁裡，兩邊連動（所以電腦少一個分頁）
 *       清單點一下就選好；圖上點站後在小卡片按確定（RailwayMap 原本的小卡，不改）。清單選了路線，圖移到那條線；圖上點了車站，清單換到那條線
 *     公車站牌（找站牌時）：打路線編號（或用小鍵盤）找路線，選了路線換成它的站牌；電腦左邊路線、右邊兩個方向的站牌
 *       選了一站，同一個地方的同名站牌全部算進去，和打字選的一樣
 *     地圖（開放時）：這一頁的地圖選站嵌在分頁裡（slot map，流程不改）
 *     目前位置（開放時）：站牌範圍的滑桿（100～500 公尺，每格 10，預設跟著進階條件的站牌範圍、沒有時 300）和一個按鈕，按了才問定位的權限；
 *       範圍和進階條件的站牌範圍一樣時不寫進代碼（之後改進階條件會跟著變），不一樣時寫進這一端的代碼（只管這一端）
 *   沒有從這個選擇器選過時（第一次打開、上次沒選就關掉）停在固定的順序：路線清單 > 路網圖 > 公車站牌（有開放的第一個）。
 *     從這個選擇器選過（清單、路網圖、站牌、地圖、目前位置、上面的快速選單都算），再打開就回到選的時候的樣子：同一個分頁、捲動位置、
 *     找過的公車路線與站牌、路網圖的位置都留著（起點、終點各有一個選擇器，各記各的）；只有選定的站從別處換了時，清單和路網圖移到新的那一站
 *   手機的工具列：分頁平分寬度；每格要 76px 才放得下，不夠寬時格子裡的圖示和字一起等比例縮小（transform: scale），不左右捲
 *   選取狀態：選的是車站時，路線清單與路網圖標出那一站；選的是公車站位時，公車站牌裡屬於它的站牌都標出來，經過它的路線也標出來。地圖不標
 *   一定要選定的頁面（軌道運輸、公車客運）只打了字、沒有選定時關不掉（關閉鈕、Esc、上一頁都一樣），提示要選定；清空了可以關
 */
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import EndField from '@/components/EndField.vue'
import RailwayMap from '@/components/RailwayMap.vue'
import StationList from '@/components/StationList.vue'
import V3Icon from '@/components/V3Icon.vue'
import BusKeypad from '@/components/bus/BusKeypad.vue'
import BusRouteList from '@/components/bus/BusRouteList.vue'
import BusRouteStops from '@/components/bus/BusRouteStops.vue'
import { useBackClose } from '@/composables/useBackClose'
import { busName, useBusStore } from '@/stores/bus'
import { usePublicStationStore } from '@/stores/publicStation'
import { setHere } from '@/stores/tripSearch'
import { placeOfStop } from '@/utils/busOd'
import { canLocate, locateMe } from '@/utils/locate'
import { useMediaQuery } from '@/utils/media'
import { placeCode } from '@/utils/tripEnd'
import { OD_RADIUS_DEFAULT } from '@/utils/busOd'
import '@/assets/bus.css'

const open = defineModel({ type: Boolean, default: false })
const props = defineProps({
  /** 這一端的讀寫與設定（EndPair 的 endOf）：side、code、text、label、uses、ways、fuzzy、radius、used、codes、name、locked() */
  end: { type: Object, required: true },
  /** 有地圖分頁（slot map） */
  hasMap: { type: Boolean, default: false },
})

const { t } = useI18n()
const stations = usePublicStationStore()
const bus = useBusStore()
const wide = useMediaQuery('(min-width: 1024px)')
const id = useId()
const field = ref(null)

/* ---------- 分頁 ---------- */
const TAB = {
  line: { icon: 'list', key: 'station.byLine', rail: true },
  net: { icon: 'line', key: 'station.map', rail: true },
  rail: { icon: 'train', key: 'nav.search', rail: true },
  bus: { icon: 'bus', key: 'station.byBus' },
  map: { icon: 'map', key: 'trip.map.open' },
  here: { icon: 'locate', key: 'bus.od.here' },
}
const tabs = computed(() => {
  const { uses, ways } = props.end
  const out = []
  if (ways.includes('stations')) {
    if (uses.rail) out.push(...(wide.value ? ['rail'] : ['line', 'net']))
    if (uses.bus) out.push('bus')
  }
  if (ways.includes('map') && props.hasMap) out.push('map')
  if (ways.includes('here')) out.push('here')
  return out
})
/** 只有一個分頁時不放分頁列（標籤直接寫在內容上） */
const hasTabs = computed(() => tabs.value.length > 1)
const first = () => ['rail', 'line', 'net', 'bus'].find((x) => tabs.value.includes(x)) || tabs.value[0] || ''
const tab = ref('')
// 手機、電腦的分頁不一樣（電腦的路線清單、路網圖在同一個分頁）：寬度換了跟著換
watch(wide, (w) => {
  if (w && (tab.value === 'line' || tab.value === 'net')) tab.value = 'rail'
  else if (!w && tab.value === 'rail') tab.value = 'line'
})
const onRail = computed(() => ['line', 'net', 'rail'].includes(tab.value))
const showList = computed(() => tab.value === 'line' || tab.value === 'rail')
const showNet = computed(() => tab.value === 'net' || tab.value === 'rail')
/** 清單、路網圖看到了才載入，之後切來切去都留著 */
const listReady = ref(false)
const netReady = ref(false)
watch(showList, (v) => v && (listReady.value = true))
watch(showNet, (v) => v && (netReady.value = true))
/** 地圖分頁看到了才建，之後留著（切回來不重查） */
const mapAlive = ref(false)
watch(tab, (v) => v === 'map' && (mapAlive.value = true))

/** 目前選定的在哪個分頁：分頁上的小黃點 */
function holds(x) {
  if (!props.end.code) return false
  return TAB[x].rail ? !!selected.value : x === 'bus' && !!busMarks.value
}
function onTabKey(e) {
  const step = { ArrowLeft: -1, ArrowRight: 1 }[e.key]
  if (!step) return
  e.preventDefault()
  const list = tabs.value
  const next = list[(list.indexOf(tab.value) + step + list.length) % list.length]
  tab.value = next
  nextTick(() => e.currentTarget.querySelector(`[data-tab="${next}"]`)?.focus())
}

/* 電腦的分頁列：放不下時兩邊出現左右鈕，按一次移一個分頁的寬度 */
const scroller = ref(null)
const canL = ref(false)
const canR = ref(false)
function arrows() {
  const el = scroller.value
  if (!el) return
  canL.value = el.scrollLeft > 2
  canR.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 2
}
function step(dir) {
  const el = scroller.value
  const w = (el?.querySelector('button')?.offsetWidth || 112) + 3
  el?.scrollBy({ left: dir * w, behavior: 'smooth' })
}
let watcher = null
watch(scroller, (el) => {
  watcher?.disconnect()
  if (!el) return
  watcher = new ResizeObserver(arrows)
  watcher.observe(el)
  arrows()
})
onBeforeUnmount(() => watcher?.disconnect())
/** 選中的分頁捲進看得到的地方 */
function reveal() {
  nextTick(() => {
    for (const box of document.querySelectorAll(`[data-tabs="${id}"]`)) {
      const on = box.querySelector('[aria-selected="true"]')
      if (!on) continue
      const l = on.offsetLeft
      const r = l + on.offsetWidth
      if (l < box.scrollLeft) box.scrollLeft = l - 4
      else if (r > box.scrollLeft + box.clientWidth) box.scrollLeft = r - box.clientWidth + 4
    }
    arrows()
  })
}
watch(tab, reveal)

/* 手機的工具列：分頁平分寬度，每格要 BAR_MIN 才放得下；格子不夠寬（或字比較長）時，內容等比例縮小到放得下 */
const BAR_MIN = 76
const bar = ref(null)
const fits = ref({})
function fitBar() {
  const el = bar.value
  if (!el) return
  const out = {}
  for (const b of el.querySelectorAll('button[data-tab]')) {
    const inner = b.firstElementChild
    const room = b.clientWidth - 8
    const need = Math.max(BAR_MIN - 8, inner?.scrollWidth || 0)
    out[b.dataset.tab] = room > 0 ? Math.min(1, room / need) : 1
  }
  fits.value = out
}
let barWatch = null
watch(bar, (el) => {
  barWatch?.disconnect()
  if (!el) return
  barWatch = new ResizeObserver(fitBar)
  barWatch.observe(el)
  fitBar()
})
watch(() => tabs.value.join(), () => nextTick(fitBar))
onBeforeUnmount(() => barWatch?.disconnect())

/* ---------- 選定的是什麼 ---------- */
const parsed = computed(() => props.end.codes.parse(props.end.code))
/** 選定的車站（StationUID），選的不是車站時是空字串 */
const selected = computed(() => (parsed.value?.kind === 'rail' ? props.end.code : ''))
/** 選定的公車站位：{ keys: ['TPE|1234', …], stop: StopUID }；不是站位時 null */
const busMarks = computed(() => {
  const e = parsed.value
  if (e?.kind === 'stop') return { keys: [], stop: e.stop }
  if (e?.kind !== 'station') return null
  const more = (e.more || []).map((x) => (typeof x === 'string' ? x.split(':') : [x.scope, x.station]))
  return { keys: [[e.scope, e.station], ...more].map(([s, n]) => `${s}|${n}`), stop: '' }
})
/** 經過選定站位的路線（RouteUID）：公車路線清單上標出來 */
const passes = shallowRef(new Set())
let passSeq = 0
async function loadPasses() {
  const my = ++passSeq
  passes.value = new Set()
  const m = busMarks.value
  if (!m || !open.value) return
  const asks = m.stop ? [bus.getStation(m.stop)] : m.keys.map((k) => bus.getStationBy(...k.split('|')))
  const res = await Promise.all(asks.map((p) => p.catch(() => null)))
  if (my !== passSeq) return
  passes.value = new Set(res.flatMap((st) => (st?.Stops || []).flatMap((s) => (s.Routes || []).map((r) => r.RouteUID))))
}

/* ---------- 鐵路 ---------- */
const line = ref('')
/** 圖上點了、還沒按確定的車站 */
const tapped = ref('')
/** 圖要停在哪裡（見 RailwayMap） */
const focus = ref(null)
const current = computed(() => tapped.value || selected.value)
const linesOf = (uid) => stations.stationMap.get(uid)?.Lines || []

/** 清單選了路線：圖移到那條線；已經標示的車站在這條線上就停在那一站 */
function onLine(uid) {
  line.value = uid
  if (!uid) return
  const uids = (stations.stationsByLine.get(uid) || []).map((s) => s.StationUID)
  focus.value = { uids: uids.includes(current.value) ? [current.value] : uids }
}
/** 圖上點了車站：清單換到那條線 */
function onTap(uid) {
  tapped.value = uid
  if (!uid) return
  const lines = linesOf(uid)
  if (!lines.includes(line.value)) line.value = lines[0] || ''
}

/* ---------- 公車 ---------- */
/** 選了哪條路線 { RouteUID, RouteName, Scope } */
const busRoute = shallowRef(null)
const busDir = ref(null)
const routeWord = ref('')
/** 搜尋框的 X：字和右邊的路線站牌一起清掉，游標回到框裡 */
const findBox = ref(null)
function clearFind() {
  routeWord.value = ''
  busRoute.value = null
  busDir.value = null
  findBox.value?.focus()
}
/* 公車小鍵盤：規則和公車頁手機版一樣（顏色鍵換掉整串、其他鍵接在後面），預設打開，可收起來多看路線 */
const padOpen = ref(true)
const padPress = (k) => (routeWord.value += k)
const padSet = (k) => (routeWord.value = k)
const padBack = () => (routeWord.value = [...routeWord.value].slice(0, -1).join(''))
/* 框裡的字清空了，右邊上次的路線站牌也一起清掉 */
watch(routeWord, (w) => {
  if (!w) {
    busRoute.value = null
    busDir.value = null
  }
})
/** 手機、平板選了路線：換成它的站牌 */
const inRoute = computed(() => !wide.value && !!busRoute.value)

function chooseRoute(r) {
  busDir.value = null
  busRoute.value = { RouteUID: r.RouteUID, RouteName: r.RouteName, Scope: r.Scope }
}
let seq = 0
async function chooseStop(s, dir) {
  const my = ++seq
  const name = busName(s.StopName)
  const q = String(s.StopName?.Zh_tw || '').replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()
  const d = await bus.searchStops(q, s.City).catch(() => null)
  if (my !== seq) return
  const code = props.end.codes.stop(placeOfStop(d?.Groups, s))
  bus.noteCity(placeCode(props.end.codes.parse(code)), s.City)
  bus.notePick(code, { route: busRoute.value, dir, stop: s.StopUID })
  done(code, name)
}

/* ---------- 目前位置 ---------- */
const locating = ref(false)
const hereMsg = ref('')
/** 站牌範圍（公尺）：滑桿 100～500，每格 10 */
const HERE_MIN = 100
const HERE_MAX = 500
const baseR = () => {
  const r = Number(props.end.radius) || OD_RADIUS_DEFAULT
  return Math.min(HERE_MAX, Math.max(HERE_MIN, r))
}
const hereR = ref(baseR())
/** 定位要等一下：等的時候關掉、換了一端或又按一次，舊的結果不寫進來 */
let hereSeq = 0
async function useHere() {
  if (!canLocate()) {
    hereMsg.value = t('bus.board.noGps')
    return
  }
  const my = ++hereSeq
  const end = props.end
  const stale = () => my !== hereSeq || !open.value || props.end !== end
  locating.value = true
  hereMsg.value = ''
  try {
    const p = await locateMe()
    if (stale()) return
    // 取到小數 4 位（約 11 公尺）：找附近的站夠用，又不會把位置記得太細。不記名稱：之後打開時已經不是「目前位置」（setHere）
    const at = [p.lat.toFixed(4), p.lng.toFixed(4)]
    // 和進階條件的站牌範圍一樣時不寫半徑（之後改進階條件會跟著變）
    const r = hereR.value === (Number(props.end.radius) || OD_RADIUS_DEFAULT) ? undefined : hereR.value
    setHere(...at, r)
    done(props.end.codes.point(...at, r))
  } catch {
    if (!stale()) hereMsg.value = t('trip.denied')
  } finally {
    if (my === hereSeq) locating.value = false
  }
}

/* ---------- 打開、選好、關閉 ---------- */
/** 一定要選定、卻只打了字：不能關 */
const blocked = computed(() => !props.end.fuzzy && !props.end.code && !!String(props.end.text || '').trim())
const warn = ref(false)
const shake = ref(0)
watch(
  () => [props.end.code, props.end.text],
  () => {
    if (!blocked.value) warn.value = false
  },
)
/** 關掉時選定的是哪一站：再打開時換了，清單和路網圖才移過去 */
let lastSel = null
/** 從這個選擇器選過：再打開回到上次的樣子；沒選過（或上次沒選就關掉）照固定的順序 */
let picked = false
/** 關掉時捲到哪裡（視窗只是藏起來，回來時照原樣捲回去） */
let scrolls = []
const root = ref(null)
function saveScroll() {
  const box = root.value
  scrolls = box ? [box, ...box.querySelectorAll('*')].filter((el) => el.scrollTop || el.scrollLeft).map((el) => [el, el.scrollTop, el.scrollLeft]) : []
}
function restoreScroll() {
  for (const [el, top, left] of scrolls) {
    if (!el.isConnected) continue
    el.scrollTop = top
    el.scrollLeft = left
  }
  scrolls = []
}
function aimRail() {
  tapped.value = ''
  line.value = linesOf(selected.value)[0] || ''
  focus.value = { uids: [selected.value].filter(Boolean) }
}
watch(
  open,
  (v) => {
    seq += 1
    hereSeq += 1
    locating.value = false
    if (!v) {
      // 關閉鈕、Esc、上一頁都走這裡：只打了字、還沒選定時不關，提示要選定
      if (blocked.value) {
        warn.value = true
        shake.value += 1
        nextTick(() => {
          open.value = true
          field.value?.focus()
        })
        return
      }
      // 這時畫面還沒藏起來：記下捲動位置
      saveScroll()
      lastSel = selected.value
      return
    }
    if (warn.value) return
    hereMsg.value = ''
    if (!picked || !tabs.value.includes(tab.value)) {
      // 沒從這裡選過（或可以用的分頁變了）：照固定的順序停在第一個分頁，範圍回到進階條件的站牌範圍
      tab.value = first()
      aimRail()
      hereR.value = baseR()
      scrolls = []
    } else if (selected.value !== lastSel) aimRail()
    picked = false
    if (showList.value) listReady.value = true
    if (showNet.value) netReady.value = true
    if (tab.value === 'map') mapAlive.value = true
    loadPasses()
    reveal()
    nextTick(restoreScroll)
    // 電腦直接可以打字；手機不自動跳出鍵盤（會蓋住半個畫面）
    if (wide.value) nextTick(() => field.value?.focus())
  },
  { immediate: true },
)
watch(() => props.end.code, loadPasses)
useBackClose(open)

/** 選好了：寫進表單、關掉。車站不記文字（名稱跟著語言走） */
function done(code, name = '') {
  const { end } = props
  end.code = code
  end.text = end.codes.parse(code)?.kind === 'rail' ? '' : name
  end.locked?.(code, name)
  warn.value = false
  picked = true
  open.value = false
}
/** 快速選單選定了（EndField 已經寫好代碼與文字）：關掉 */
function onLocked(code, name) {
  props.end.locked?.(code, name)
  warn.value = false
  picked = true
  open.value = false
}
</script>

<template>
  <train-modal v-model="open" fullscreen keep-alive :close-label="t('common.close')" body-class="spk-body">
    <template #header>
      <div class="spk__head">
        <b>{{ end.label }}</b>
        <div v-if="wide && hasTabs" class="spk__tabs" :class="{ 'can-l': canL, 'can-r': canR }">
          <button type="button" class="spk__ar is-l" tabindex="-1" :aria-label="t('station.map.prev')" @click="step(-1)"><V3Icon name="chevl" :size="15" /></button>
          <div ref="scroller" class="spk__tabsc" role="tablist" :aria-label="t('bus.od.method')" :data-tabs="id" @scroll.passive="arrows" @keydown="onTabKey">
            <button
              v-for="x in tabs"
              :id="`${id}-${x}`"
              :key="x"
              type="button"
              role="tab"
              :data-tab="x"
              :aria-selected="tab === x ? 'true' : 'false'"
              :aria-controls="`${id}-panel`"
              :tabindex="tab === x ? 0 : -1"
              @click="tab = x"
            >
              <V3Icon :name="TAB[x].icon" :size="17" />{{ t(TAB[x].key) }}<i v-if="holds(x)" class="spk__dot" aria-hidden="true"></i>
            </button>
          </div>
          <button type="button" class="spk__ar is-r" tabindex="-1" :aria-label="t('station.map.next')" @click="step(1)"><V3Icon name="chevr" :size="15" /></button>
        </div>
      </div>
    </template>

    <div ref="root" class="spk">
      <div class="spk__in">
        <EndField
          :key="shake"
          ref="field"
          v-model:code="end.code"
          v-model:text="end.text"
          mode="input"
          :class="{ 'is-shake': shake && warn }"
          :label="end.label"
          :uses="end.uses"
          :fuzzy="end.fuzzy"
          :radius="end.radius"
          :used="end.used"
          :codes="end.codes"
          :name="end.name"
          @locked="onLocked"
        />
        <!-- 站牌的細條已經寫著要選定（紅底），這裡只給螢幕閱讀器念 -->
        <p v-if="warn" class="v3-sr" role="alert">{{ t(end.uses.rail ? 'trip.lock.must' : 'trip.lock.mustBus') }}</p>
      </div>

      <div
        :id="`${id}-panel`"
        class="spk__body"
        :class="[`is-${tab}`]"
        :role="hasTabs ? 'tabpanel' : undefined"
        :aria-labelledby="hasTabs ? `${id}-${tab}` : undefined"
        :aria-label="hasTabs || !tab ? undefined : t(TAB[tab].key)"
      >
        <!-- 路線清單、路網圖（電腦並排） -->
        <template v-if="end.uses.rail && onRail">
          <section class="spk__list" :class="{ 'is-off': !showList }" :aria-label="t('station.byLine')">
            <StationList v-if="listReady" :line="line" :current="current" @update:line="onLine" @choose="done($event.StationUID)" />
          </section>
          <section class="spk__net" :class="{ 'is-off': !showNet }" :aria-label="t('station.map')">
            <RailwayMap v-if="netReady" :selected="selected" :focus="focus" @pick="onTap" @confirm="done($event)" />
          </section>
        </template>

        <!-- 公車站牌 -->
        <template v-else-if="tab === 'bus'">
          <section class="spk__list spk__bus" :aria-label="t('station.byBus')">
            <template v-if="!inRoute">
              <train-input ref="findBox" v-model="routeWord" class="spk__find" type="search" enterkeyhint="search" prefix-icon="search" :placeholder="t('bus.od.ph.route')" :aria-label="t('bus.od.ph.route')" @enter="$event.isComposing || $event.target.blur()">
                <template v-if="routeWord || busRoute" #suffix>
                  <button type="button" class="spk__clear" :aria-label="t('bus.clear')" @click="clearFind"><train-icon name="close" /></button>
                </template>
              </train-input>
              <div class="spk__pad">
                <BusKeypad v-if="padOpen" dots @input="padPress" @set="padSet" @backspace="padBack" @clear="clearFind" />
                <button type="button" class="spk__padtog" :aria-expanded="padOpen ? 'true' : 'false'" :aria-label="padOpen ? t('bus.padHide') : t('bus.padShow')" :title="padOpen ? t('bus.padHide') : t('bus.padShow')" @click="padOpen = !padOpen">
                  <V3Icon :name="padOpen ? 'chevu' : 'chev'" :size="14" />
                </button>
              </div>
            </template>
            <BusRouteStops v-if="inRoute" v-model:dir="busDir" :route="busRoute" :side="end.side" :marks="busMarks" @choose="chooseStop" @back="busRoute = null" />
            <BusRouteList v-else :keyword="routeWord" :current="busRoute?.RouteUID" :passes="passes" @choose="chooseRoute" />
          </section>
          <section v-if="wide" class="spk__net spk__stops" :aria-label="t('bus.stopList')">
            <BusRouteStops v-if="busRoute" v-model:dir="busDir" both :route="busRoute" :side="end.side" :marks="busMarks" @choose="chooseStop" />
          </section>
        </template>

        <!-- 地圖：這一頁的地圖選站，嵌在這裡 -->
        <section v-if="mapAlive" v-show="tab === 'map'" class="spk__map" :aria-label="t('trip.map.open')">
          <!-- 建好之後一直留著（關掉選擇器、切到別的分頁只是藏起來），回來時是同一張地圖 -->
          <slot name="map" :alive="mapAlive" :shown="open && tab === 'map'" :done="done" />
        </section>

        <!-- 目前位置：只有一個按鈕，按了才問權限 -->
        <section v-if="tab === 'here'" class="spk__here" :aria-label="t('bus.od.here')">
          <V3Icon name="locate" :size="44" />
          <div v-if="end.uses.bus" class="spk__range">
            <label :for="`${id}-r`">{{ t('trip.radius') }}<b>{{ t('trip.radius.short', { r: hereR }) }}</b></label>
            <input :id="`${id}-r`" v-model.number="hereR" type="range" :min="HERE_MIN" :max="HERE_MAX" step="10" :aria-valuetext="t('trip.radius.short', { r: hereR })" />
            <div class="spk__rends" aria-hidden="true"><span>{{ t('bus.nearby.meters', { r: HERE_MIN }) }}</span><span>{{ t('bus.nearby.meters', { r: HERE_MAX }) }}</span></div>
          </div>
          <button type="button" class="spk__getloc" :disabled="locating" @click="useHere">{{ t(locating ? 'ai.loc.busy' : 'ai.loc.get') }}</button>
          <p v-if="hereMsg" class="spk__hmsg" role="alert">{{ hereMsg }}</p>
        </section>
      </div>

      <!-- 手機：最下面的深色工具列 -->
      <div v-if="!wide && hasTabs" ref="bar" class="spk__bar" role="tablist" :aria-label="t('bus.od.method')" :data-tabs="id" @keydown="onTabKey">
        <button
          v-for="x in tabs"
          :id="`${id}-${x}`"
          :key="x"
          type="button"
          role="tab"
          :data-tab="x"
          :aria-selected="tab === x ? 'true' : 'false'"
          :aria-controls="`${id}-panel`"
          :tabindex="tab === x ? 0 : -1"
          @click="tab = x"
        >
          <span class="spk__bi" :style="fits[x] < 1 ? { transform: `scale(${fits[x]})` } : null"><V3Icon :name="TAB[x].icon" :size="20" /><span>{{ t(TAB[x].key) }}</span><i v-if="holds(x)" class="spk__dot" aria-hidden="true"></i></span>
        </button>
      </div>
    </div>
  </train-modal>
</template>

<style scoped>
.spk__head {
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
}
.spk__head > b {
  flex: none;
  font-size: 17px;
}
/* 電腦：標題列上的分頁（v3-seg 的樣子），放不下時兩端淡出、出現小的左右鈕 */
.spk__tabs {
  position: relative;
  flex: 0 1 auto;
  min-width: 0;
  overflow: hidden;
}
.spk__tabsc {
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: max-content;
  gap: 3px;
  padding: 3px;
  overflow-x: auto;
  scroll-behavior: smooth;
  scrollbar-width: none;
  border-radius: 12px;
  background: #e7edf5;
}
.spk__tabsc::-webkit-scrollbar {
  display: none;
}
.spk__tabsc button {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  min-width: 112px;
  min-height: 40px;
  padding: 0 16px;
  border: 0;
  border-radius: 9px;
  background: none;
  color: var(--v3-text-2);
  font: inherit;
  font-size: 14px;
  font-weight: 700;
  white-space: nowrap;
  cursor: pointer;
}
.spk__tabsc button:hover {
  background: rgba(255, 255, 255, 0.6);
}
.spk__tabsc button[aria-selected='true'] {
  background: var(--v3-navy);
  color: #fff;
  box-shadow: 0 1px 3px rgba(11, 28, 54, 0.25);
}
.spk__tabsc button:focus-visible,
.spk__bar button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -2px;
}
.spk__ar {
  position: absolute;
  top: 50%;
  z-index: 2;
  display: none;
  place-items: center;
  width: 26px;
  height: 26px;
  margin-top: -13px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #fff;
  color: var(--v3-navy);
  box-shadow: 0 1px 5px rgba(11, 28, 54, 0.35);
  cursor: pointer;
}
.spk__ar.is-l {
  left: 2px;
}
.spk__ar.is-r {
  right: 2px;
}
.spk__tabs.can-l .spk__ar.is-l,
.spk__tabs.can-r .spk__ar.is-r {
  display: grid;
}
.spk__tabs.can-l .spk__tabsc {
  mask-image: linear-gradient(90deg, transparent 0, #000 34px);
}
.spk__tabs.can-r .spk__tabsc {
  mask-image: linear-gradient(90deg, #000 calc(100% - 34px), transparent);
}
.spk__tabs.can-l.can-r .spk__tabsc {
  mask-image: linear-gradient(90deg, transparent 0, #000 34px, #000 calc(100% - 34px), transparent);
}
/* 目前選定的在這個分頁 */
.spk__dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--v3-yellow);
  box-shadow: 0 0 0 1.5px var(--v3-navy);
}

/* 上：輸入框；中：分頁內容；下（手機）：工具列 */
.spk {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr) auto;
  height: 100%;
}
.spk__in {
  position: relative;
  z-index: 5;
  padding: 0 12px 10px;
  border-bottom: 1px solid var(--v3-line-3);
}
.is-shake :deep(.endf__plate) {
  animation: spk-shake 0.36s;
}
@keyframes spk-shake {
  25% { transform: translateX(-6px); }
  50% { transform: translateX(5px); }
  75% { transform: translateX(-3px); }
}
@media (prefers-reduced-motion: reduce) {
  .is-shake :deep(.endf__plate) {
    animation: none;
  }
}
/* 兩邊疊在同一格，沒在看的那一邊藏起來但留著捲動的位置 */
.spk__body {
  display: grid;
  grid-template: minmax(0, 1fr) / minmax(0, 1fr);
  min-height: 0;
}
.spk__list,
.spk__net,
.spk__map,
.spk__here {
  grid-area: 1 / 1;
  min-width: 0;
  min-height: 0;
}
.spk__list {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px 16px calc(10px + env(safe-area-inset-bottom));
  background: #fff;
}
.is-off {
  visibility: hidden;
}
.spk__net {
  isolation: isolate;
}
.spk__stops {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px 20px;
}
.spk__map {
  position: relative;
  z-index: 1;
  background: #fff;
}
.spk__here {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 14px;
  padding: 24px 16px;
  background: #f7f9fc;
  color: var(--v3-blue-dk);
  text-align: center;
}
.spk__range {
  display: grid;
  gap: 6px;
  width: min(100%, 320px);
  color: var(--v3-text-2, #3c4a5e);
  font-size: 14px;
  font-weight: 700;
  text-align: left;
}
.spk__range label {
  display: flex;
  justify-content: space-between;
  gap: 8px;
}
.spk__range label b {
  color: var(--v3-blue-dk);
  font-size: 16px;
}
.spk__range input {
  width: 100%;
  height: 32px;
  margin: 0;
  accent-color: var(--v3-blue-dk);
  cursor: pointer;
}
.spk__rends {
  display: flex;
  justify-content: space-between;
  color: var(--v3-text-3, #6b7a90);
  font-size: 12px;
  font-weight: 600;
}
.spk__getloc {
  min-width: 240px;
  min-height: 56px;
  padding: 8px 20px;
  border: 0;
  border-radius: 14px;
  background: var(--v3-blue-dk);
  color: #fff;
  font: inherit;
  font-size: 18px;
  font-weight: 800;
  cursor: pointer;
  box-shadow: 0 4px 12px rgba(15, 82, 173, 0.3);
}
.spk__getloc:disabled {
  opacity: 0.7;
  cursor: default;
}
.spk__getloc:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 3px;
}
.spk__hmsg {
  max-width: 360px;
  margin: 0;
  padding: 8px 12px;
  border-radius: 10px;
  background: #fdecea;
  color: #8f1d1d;
  font-size: 14px;
  font-weight: 700;
}
/* 手機：最下面的深色工具列，高度約導航列的八成，放不下時左右滑 */
.spk__bar {
  display: flex;
  background: var(--v3-navy-dk);
  padding-bottom: env(safe-area-inset-bottom);
}
.spk__bar button {
  position: relative;
  flex: 1 1 0;
  min-width: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  height: 46px;
  padding: 0 4px;
  border: 0;
  background: none;
  color: #b9c6da;
  font: inherit;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;
}
.spk__bi {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 1px;
  transform-origin: center;
}
.spk__bar button[aria-selected='true'] {
  color: var(--v3-yellow);
  font-weight: 800;
}
.spk__bar button[aria-selected='true']::before {
  content: '';
  position: absolute;
  top: 0;
  left: 22%;
  right: 22%;
  height: 3px;
  border-radius: 0 0 3px 3px;
  background: var(--v3-yellow);
}
.spk__bar .spk__dot {
  position: absolute;
  top: 0;
  right: calc(50% - 18px);
  box-shadow: 0 0 0 2px var(--v3-navy-dk);
}
.spk__find {
  flex: none;
}
/* iPhone：字不小於 16px，點進去不會自動放大畫面 */
@media (pointer: coarse) {
  .spk__find :deep(input) {
    font-size: 16px;
  }
}
.spk__pad {
  flex: none;
  display: grid;
  gap: 4px;
  min-width: 0;
}
.spk__padtog {
  justify-self: center;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 22px;
  padding: 0;
  border: 1px solid var(--v3-line, #c9d6e8);
  border-radius: 11px;
  background: #fff;
  color: var(--v3-text-2, #3c4a5e);
  cursor: pointer;
}
.spk__padtog:hover {
  background: var(--v3-bg, #eef2f7);
}
.spk__padtog:focus-visible {
  outline: 2px solid var(--v3-blue);
}
.spk__clear {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  margin-right: -4px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: none;
  color: var(--train-ui-text-color-secondary);
  cursor: pointer;
}
.spk__clear:hover {
  background: var(--train-ui-fill-color);
}
.spk__clear:focus-visible {
  outline: 2px solid var(--v3-blue);
}
@media (min-width: 1024px) {
  .spk__in {
    padding: 12px 20px;
  }
  .spk__in :deep(.endf) {
    max-width: 640px;
  }
  /* 電腦：清單（路線、公車路線）在左，路網圖（公車站牌）在右 */
  .spk__body.is-rail,
  .spk__body.is-bus {
    grid-template-columns: 372px minmax(0, 1fr);
  }
  .spk__list {
    padding: 12px 14px;
  }
  .spk__net {
    grid-area: 1 / 2;
    border-left: 1px solid var(--v3-line-3);
  }
  .spk__map,
  .spk__here {
    grid-column: 1 / -1;
  }
}
</style>
<style>
.spk-body {
  padding: 0 !important;
  overflow: hidden !important;
}
.train-modal__header:has(+ .spk-body) .train-modal__close:not(:hover) {
  background: #eef2f7;
}
/* 手機：標題和下面的輸入框連在一起，中間不畫線 */
@media (max-width: 1023px) {
  .train-modal__header:has(+ .spk-body) {
    padding: 10px 12px 10px 16px;
    border-bottom: 0;
  }
}
</style>
