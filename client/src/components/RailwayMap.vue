<script setup>
/**
 * 路網圖選站：canvasTaiwanRailwayMap＋下面一排操作列，填滿所在的容器（選站視窗 StationPicker）；卸載時釋放圖占的記憶體。
 *
 * - 圖是整個台灣，在 div 範圍內捲動：桌機用捲軸／滑鼠滾輪，手機用拖曳。
 * - 操作列：六個生活圈，點一下就跳過去，標著的是現在看到的那一個；右邊是「確定」，放得下時前面寫選到的車站。手機整排都是生活圈，「確定」在小卡上。
 * - 點了車站或站名：在那一站旁邊空白最多的一側顯示選站小卡（站名＋路線＋確定）。
 *   轉乘站（大圈圈起來的車站）可以在小卡上左右滑動切換，左右露出鄰站約 1/5 的殘影，兩側有雙箭頭按鈕；
 *   按小卡的確定就設定為出發站／到達站並關閉。站名不再「再點一次換下一站」（路網圖 library 2.1.0）。
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { resolveOperatorId } from '@/config'
import { nameOf, textOn } from '@/utils/format'
import { useReducedMotion } from '@/utils/media'
import { trainTextOn } from '@/train_ui_frame/utils'

const props = defineProps({
  /** 目前選定的車站：打開時就標示出來 */
  selected: { type: String, default: '' },
  /**
   * 圖要停在哪裡：{ uids, card }，uids 是一站、或一條線的車站；card＝順便打開那一站的小卡。
   * 每給一個新的就移過去；沒給（或圖上沒有）就從第一個生活圈開始
   */
  focus: { type: Object, default: null },
})

/** pick：點了哪一站（點空白是空字串）；confirm：按了確定 */
const emit = defineEmits(['pick', 'confirm'])

const { t, locale } = useI18n()
const stationStore = usePublicStationStore()
const infoStore = usePublicInfoStore()

/**
 * 生活圈，由北到南，東部在最後。按鈕的字是 station.map.<key>：繁中寫縣市簡稱，其他語言寫第一個主要車站的城市
 *   at       主要車站：跳過去時第一個一定在畫面裡，其他的依序盡量放進來
 *   regions  路網圖資料的生活圈代碼
 */
const CIRCLES = [
  { key: 'r1', at: ['TRA-1000', 'TRA-0900'], regions: ['taipei'] },
  { key: 'r2', at: ['TRA-1080', 'TRA-1210', 'TRA-3160'], regions: ['taoyuan', 'hsinchu', 'miaoli'] },
  { key: 'r3', at: ['TRA-3300', 'TRA-3360', 'TRA-3434'], regions: ['taichung', 'changhua'] },
  { key: 'r4', at: ['TRA-4220', 'TRA-4080', 'TRA-3470'], regions: ['yunlin', 'chiayi', 'tainan'] },
  { key: 'r5', at: ['TRA-4400', 'TRA-5000'], regions: ['kaohsiung', 'pingtung'] },
  { key: 'r6', at: ['TRA-7000', 'TRA-7190', 'TRA-6000'], regions: ['yilan', 'hualien', 'taitung'] },
]
/** 現在看到的生活圈 */
const place = ref(CIRCLES[0].key)
const picked = ref('')
const box = ref(null)
const loading = ref(true)
const failed = ref('')
/** 路網圖 library 載入了沒有：window 上的 library 不是 reactive，用到它的 computed 要靠這個在載入後重算 */
const libReady = ref(false)

/** 營運系統名稱（後端還沒載入時先用預設） */
const SYSTEM_NAMES = {
  TRA: '台鐵',
  THSR: '高鐵',
  TRTC: '台北捷運',
  NTMC: '新北捷運',
  TYMC: '桃園捷運',
  TMRT: '台中捷運',
  KRTC: '高雄捷運',
}

/** 選到的車站：營運系統名稱（台鐵／高鐵／台北捷運…）與該路線的代表色 */
const pickedInfo = computed(() => {
  if (!picked.value || !libReady.value) return null
  const lib = typeof window !== 'undefined' ? window.canvasTaiwanRailwayMap : null
  const raw = lib?.data?.stations?.[picked.value] || null
  const info = lib?.station(picked.value) || null
  const system = info?.System || raw?.s || ''
  // 系統代碼 → 營運單位（輕軌併到高雄捷運、淡海輕軌併到新北捷運…）
  const operatorId = resolveOperatorId({ System: system }) || system
  const fromStore = operatorId ? infoStore.systemName(operatorId) : ''
  const name =
    fromStore && fromStore !== operatorId
      ? fromStore
      : SYSTEM_NAMES[operatorId] || info?.SystemName || operatorId
  // 路線代表色：車站本身的顏色，沒有就用第一條線的顏色
  let color = raw?.c || ''
  if (!color) {
    const lines = info?.Lines || raw?.l || []
    const line = (lib?.data?.lines || []).find((l) => l.uid === lines[0])
    color = line?.color || ''
  }
  return { name: name || system, color, station: stationNameOf(picked.value, info) }
})

/** 站名：先找後端的資料（有多語系名稱），沒有再用路網圖裡的名稱 */
function stationNameOf(uid, info) {
  const fromStore = stationStore.stationName(uid)
  if (fromStore && fromStore !== uid) return fromStore
  return (info && nameOf(info.StationName)) || uid
}

// ---------------------------------------------------------------- 路網圖 library

let libPromise = null

/** 載入 public 下的路網圖 library（載入過就不再重複載入） */
function loadLibrary() {
  if (typeof window !== 'undefined' && window.canvasTaiwanRailwayMap) {
    return Promise.resolve(window.canvasTaiwanRailwayMap)
  }
  if (libPromise) return libPromise
  libPromise = new Promise((resolve, reject) => {
    const script = document.createElement('script')
    script.src = new URL('canvasTaiwanRailwayMap/canvasTaiwanRailwayMap.js', document.baseURI).href
    script.async = true
    script.onload = () => {
      if (window.canvasTaiwanRailwayMap) resolve(window.canvasTaiwanRailwayMap)
      else reject(new Error('canvasTaiwanRailwayMap is not defined'))
    }
    script.onerror = () => reject(new Error('canvasTaiwanRailwayMap.js'))
    document.head.appendChild(script)
  }).catch((err) => {
    libPromise = null
    throw err
  })
  return libPromise
}

let map = null
const calm = useReducedMotion()

/** 圖上有的車站 */
const onMap = (uids) => uids.filter((u) => window.canvasTaiwanRailwayMap.data.stations[u])

const circleOf = (uid) => CIRCLES.find((c) => c.regions.includes(window.canvasTaiwanRailwayMap.data.stations[uid].r))?.key

/**
 * 按了生活圈、選了車站或路線，正要移過去或已經移過去的地方：{ left, top, row, there }，row＝看的那一點在畫面裡的高度，there＝到了。
 * 到了以後，那個高度還在這個生活圈裡就一直標它：寬螢幕同時看得到東西兩岸，按了東部就是在看東岸。
 * 還沒到就動手捲圖時不算。null＝自己捲到這裡的
 */
let aim = null
function letGo() {
  if (!aim?.there) aim = null
}

/** 把圖上的 { x, y } 移到畫面中間，去看 uid 這一站；兩個畫面以內滑過去，更遠的直接到 */
function moveTo({ x, y }, uid, smooth) {
  const el = box.value
  const left = Math.max(0, Math.min(x - el.clientWidth / 2, el.scrollWidth - el.clientWidth))
  const top = Math.max(0, Math.min(y - el.clientHeight / 2, el.scrollHeight - el.clientHeight))
  const near = Math.abs(el.scrollLeft - left) < el.clientWidth * 2 && Math.abs(el.scrollTop - top) < el.clientHeight * 2
  aim = { left, top, row: y - top, there: false }
  place.value = circleOf(uid)
  el.scrollTo({ left, top, behavior: smooth && near && !calm.value ? 'smooth' : 'auto' })
  spot()
}

/** 移到 focus 的車站；一條線就停在中間的那一站，這條線經過正在看的生活圈時是那一段的中間 */
function goTo(smooth) {
  if (!map || !props.focus) return
  const all = onMap(props.focus.uids)
  const here = all.filter((u) => circleOf(u) === place.value)
  const uids = here.length ? here : all
  const uid = uids[(uids.length - 1) >> 1]
  if (!uid) return
  moveTo(map.locate(uid), uid, smooth && !props.focus.card)
  if (!props.focus.card) return
  picked.value = uid
  map.select(uid)
  openCard(window.canvasTaiwanRailwayMap.ring(uid), uid)
}
watch(() => props.focus, () => goTo(true))

/** 跳到生活圈 */
function jump(c, smooth) {
  closeCard()
  const el = box.value
  let view = null
  for (const uid of c.at) {
    const p = map.locate(uid)
    // 車站四周留位置給站名
    const b = [p.x - 90, p.y - 40, p.x + 90, p.y + 40]
    const both = view ? [Math.min(view[0], b[0]), Math.min(view[1], b[1]), Math.max(view[2], b[2]), Math.max(view[3], b[3])] : b
    if (!view || (both[2] - both[0] <= el.clientWidth && both[3] - both[1] <= el.clientHeight)) view = both
  }
  moveTo({ x: (view[0] + view[2]) / 2, y: (view[1] + view[3]) / 2 }, c.at[0], smooth)
}

/** 操作列標現在看到的生活圈：離畫面正中間越近的車站算越多，加起來最多的那一個 */
function spot() {
  if (!map) return
  const el = box.value
  if (aim && !aim.there) {
    if (Math.abs(el.scrollLeft - aim.left) > 2 || Math.abs(el.scrollTop - aim.top) > 2) return
    aim.there = true
  }
  const view = el.getBoundingClientRect()
  const at = map.canvas.getBoundingClientRect()
  const w = el.clientWidth / 2
  const h = el.clientHeight / 2
  const x = view.left + w - at.left
  const y = view.top + h - at.top
  const row = aim ? y - h + aim.row : 0
  const sum = {}
  let above = false
  let below = false
  for (const uid in window.canvasTaiwanRailwayMap.data.stations) {
    const p = map.locate(uid)
    const key = circleOf(uid)
    const dx = (p.x - x) / w
    const dy = (p.y - y) / h
    sum[key] = (sum[key] || 0) + Math.exp(-3 * (dx * dx + dy * dy))
    if (key !== place.value || Math.abs(dx) > 1) continue
    if (p.y <= row) above = true
    if (p.y >= row) below = true
  }
  if (aim && above && below) return
  aim = null
  place.value = Object.keys(sum).reduce((a, b) => (sum[b] > sum[a] ? b : a))
}

async function openMap() {
  loading.value = true
  failed.value = ''
  picked.value = props.selected || ''
  try {
    const lib = await loadLibrary()
    libReady.value = true
    await nextTick()
    if (!box.value) return
    map = lib.setup(box.value, {
      selected: props.selected || null,
      scrollToSelected: false,
      onClick: (e) => {
        picked.value = e.station ? e.station.StationUID : ''
        emit('pick', picked.value)
        if (e.station) openCard(e.ring && e.ring.length ? e.ring : [e.station.StationUID], e.station.StationUID)
        else closeCard()
      },
    })
    if (box.value) box.value.addEventListener('scroll', onBoxScroll, { passive: true })
    loading.value = false
    if (props.focus && onMap(props.focus.uids).length) goTo(false)
    else jump(CIRCLES[0], false)
  } catch (err) {
    failed.value = err?.message || String(err)
    loading.value = false
  }
}

function destroyMap() {
  closeCard()
  if (box.value) box.value.removeEventListener('scroll', onBoxScroll)
  if (map) {
    map.destroy()
    map = null
  }
}

function confirm() {
  if (picked.value) emit('confirm', picked.value)
}

// 外面把選定的車站清掉或換掉：圖上的標示跟著換
watch(
  () => props.selected,
  (uid) => {
    closeCard()
    picked.value = uid
    if (map) map.select(uid || null)
  },
)

onMounted(openMap)
onBeforeUnmount(destroyMap)

/** 這一站圖上有沒有（圖還沒載入時當作沒有） */
defineExpose({ has: (uid) => !!map && onMap([uid]).length > 0 })

// ---------------------------------------------------------------- 選站小卡

const wrapEl = ref(null)
const cardEl = ref(null)
const viewEl = ref(null)
/** 小卡：ring＝可以左右切換的車站（同一個大圈，依優先順序），index＝目前這一張 */
const card = ref({ show: false, ring: [], index: 0, left: 0, top: 0, fs: 26 })
let cardScrollTimer = null
let boxScrollFrame = 0

const cardIsGroup = computed(() => card.value.ring.length > 1)

/** 車站的路線（名稱與代表色）：路網圖資料裡的路線 */
function stationLines(uid) {
  const lib = typeof window !== 'undefined' ? window.canvasTaiwanRailwayMap : null
  const raw = lib?.data?.stations?.[uid]
  const all = lib?.data?.lines || []
  return (raw?.l || []).map((lu) => {
    const line = all.find((l) => l.uid === lu)
    const name = line ? (localeIsZh() ? line.name : line.nameEn || line.name) : lu
    const color = line?.color || ''
    return { uid: lu, name: String(name).replace(/臺/g, '台'), color, fg: color ? trainTextOn(color) : '' }
  })
}

/** 中文、日文用路線的中文名稱，其他語言用英文名稱 */
function localeIsZh() {
  return /^(zh|ja)/i.test(String(locale.value || ''))
}

/** 小卡每一張的內容：站名、營運系統、路線 */
const cardSlides = computed(() =>
  (libReady.value ? card.value.ring : []).map((uid) => {
    const lib = typeof window !== 'undefined' ? window.canvasTaiwanRailwayMap : null
    const info = lib?.station(uid) || null
    const st = stationStore.stationMap.get(uid)
    // 站名牌：大字一律中文、小字英文（不隨介面語言）
    const zh = String(st?.StationName?.Zh_tw || info?.name || stationNameOf(uid, info)).replace(/臺/g, '台')
    const en = st?.StationName?.En || info?.StationName?.En || ''
    return { uid, name: zh, en, system: systemNameOf(uid, info), lines: stationLines(uid) }
  }),
)

/** 營運系統名稱（與底部操作列同一套規則） */
function systemNameOf(uid, info) {
  const lib = typeof window !== 'undefined' ? window.canvasTaiwanRailwayMap : null
  const raw = lib?.data?.stations?.[uid] || null
  const system = info?.System || raw?.s || ''
  const operatorId = resolveOperatorId({ System: system }) || system
  const fromStore = operatorId ? infoStore.systemName(operatorId) : ''
  return fromStore && fromStore !== operatorId ? fromStore : SYSTEM_NAMES[operatorId] || info?.SystemName || operatorId
}

async function openCard(ring, uid) {
  const index = Math.max(0, ring.indexOf(uid))
  card.value = { ...card.value, show: true, ring, index, fs: map ? map.fontSize(0) : 26 }
  await nextTick()
  scrollCardTo(index, false)
  placeCard()
}

function closeCard() {
  clearTimeout(cardScrollTimer)
  card.value = { ...card.value, show: false, ring: [], index: 0 }
}

/**
 * 小卡放在車站（整個大圈）上下左右空白最多的一側：以目前看得到的路網圖範圍計算，
 * 放不下時往畫面內收，蓋住車站也不要超出畫面
 */
function placeCard() {
  if (!card.value.show || !map || !wrapEl.value || !cardEl.value) return
  const wrapRect = wrapEl.value.getBoundingClientRect()
  const canvasRect = map.canvas.getBoundingClientRect()
  let x1 = Infinity
  let y1 = Infinity
  let x2 = -Infinity
  let y2 = -Infinity
  for (const u of card.value.ring) {
    const p = map.locate(u)
    if (!p) continue
    const cx = canvasRect.left - wrapRect.left + p.x
    const cy = canvasRect.top - wrapRect.top + p.y
    x1 = Math.min(x1, cx - p.r - 6)
    x2 = Math.max(x2, cx + p.r + 6)
    y1 = Math.min(y1, cy - p.r - 6)
    y2 = Math.max(y2, cy + p.r + 6)
  }
  if (x1 === Infinity) return
  const W = wrapRect.width
  const H = wrapRect.height
  const cw = cardEl.value.offsetWidth
  const ch = cardEl.value.offsetHeight
  const M = 10
  const space = { left: x1, right: W - x2, top: y1, bottom: H - y2 }
  const fits = {
    left: space.left >= cw + M * 2,
    right: space.right >= cw + M * 2,
    top: space.top >= ch + M * 2,
    bottom: space.bottom >= ch + M * 2,
  }
  // 放得下的一側裡空白最多的；都放不下就取空白最多的
  const sides = Object.keys(space).sort((a, b) => space[b] - space[a])
  const side = sides.find((k) => fits[k]) || sides[0]
  const midX = (x1 + x2) / 2
  const midY = (y1 + y2) / 2
  let left
  let top
  if (side === 'left') {
    left = x1 - M - cw
    top = midY - ch / 2
  } else if (side === 'right') {
    left = x2 + M
    top = midY - ch / 2
  } else if (side === 'top') {
    left = midX - cw / 2
    top = y1 - M - ch
  } else {
    left = midX - cw / 2
    top = y2 + M
  }
  left = Math.min(Math.max(M, left), Math.max(M, W - cw - M))
  top = Math.min(Math.max(M, top), Math.max(M, H - ch - M))
  card.value = { ...card.value, left, top }
}

/** 捲動路網圖時小卡跟著車站移動、操作列標出看到的生活圈 */
function onBoxScroll() {
  if (boxScrollFrame) return
  boxScrollFrame = requestAnimationFrame(() => {
    boxScrollFrame = 0
    placeCard()
    spot()
  })
}

/** 捲到第 i 張（smooth＝滑動） */
function scrollCardTo(i, smooth = true) {
  const view = viewEl.value
  const slide = view?.querySelectorAll('.railway-map__slide')[i]
  if (!view || !slide) return
  const left = slide.offsetLeft - (view.clientWidth - slide.offsetWidth) / 2
  view.scrollTo({ left, behavior: smooth ? 'smooth' : 'auto' })
}

function setCardIndex(i) {
  if (i < 0 || i >= card.value.ring.length) return
  card.value = { ...card.value, index: i }
  picked.value = card.value.ring[i]
  emit('pick', picked.value)
  if (map) map.select(picked.value)
}

function goCard(i) {
  if (i < 0 || i >= card.value.ring.length) return
  setCardIndex(i)
  scrollCardTo(i, true)
}

/** 滑動停下來：看哪一張在中間 */
function onCardScroll() {
  clearTimeout(cardScrollTimer)
  cardScrollTimer = setTimeout(() => {
    const view = viewEl.value
    if (!view) return
    const center = view.scrollLeft + view.clientWidth / 2
    let best = 0
    let dist = Infinity
    view.querySelectorAll('.railway-map__slide').forEach((el, i) => {
      const d = Math.abs(el.offsetLeft + el.offsetWidth / 2 - center)
      if (d < dist) {
        dist = d
        best = i
      }
    })
    if (best !== card.value.index) setCardIndex(best)
  }, 90)
}

function confirmCard() {
  const uid = card.value.ring[card.value.index]
  if (!uid) return
  picked.value = uid
  confirm()
}

onBeforeUnmount(() => {
  clearTimeout(cardScrollTimer)
  if (boxScrollFrame) cancelAnimationFrame(boxScrollFrame)
})

// ---------------------------------------------------------------- 手機拖曳時不要誤觸

let touchStart = null
let dragged = false

function onTouchStart(e) {
  dragged = false
  const t = e.touches && e.touches[0]
  touchStart = t ? [t.clientX, t.clientY] : null
}

function onTouchMove(e) {
  if (!touchStart) return
  const t = e.touches && e.touches[0]
  if (!t) return
  if (Math.abs(t.clientX - touchStart[0]) > 6 || Math.abs(t.clientY - touchStart[1]) > 6) dragged = true
}

function onTouchEnd() {
  touchStart = null
}

/** 拖曳移動後的第一個 click 不要送到圖（避免拖曳完順手選到車站） */
function onClickCapture(e) {
  if (!dragged) return
  dragged = false
  e.stopPropagation()
  e.preventDefault()
}
</script>

<template>
  <div class="railway-map">
    <div ref="wrapEl" class="railway-map__wrap">
      <div
        ref="box"
        class="railway-map__box"
        @touchstart.passive="onTouchStart"
        @touchmove.passive="onTouchMove"
        @touchend.passive="onTouchEnd"
        @pointerdown.passive="letGo"
        @wheel.passive="letGo"
        @keydown="letGo"
        @click.capture="onClickCapture"
      ></div>
      <!-- 選站小卡：站名＋路線，轉乘站可以左右滑動切換；下面是確定 -->
      <div
        v-if="card.show && cardSlides.length"
        ref="cardEl"
        class="railway-map__card"
        :class="{ 'is-group': cardIsGroup }"
        :style="{ left: `${card.left}px`, top: `${card.top}px`, '--rm-fs': `${card.fs}px` }"
      >
        <div class="railway-map__card-box">
          <div ref="viewEl" class="railway-map__slides" @scroll.passive="onCardScroll">
            <span v-if="cardIsGroup" class="railway-map__spacer" aria-hidden="true"></span>
            <button
              v-for="(sl, i) in cardSlides"
              :key="sl.uid"
              type="button"
              class="railway-map__slide"
              :class="{ 'is-active': i === card.index }"
              :aria-current="i === card.index ? 'true' : null"
              @click="goCard(i)"
            >
              <!-- 站名牌：左上角營運單位（沒有 logo，用小字）、中文站名大字、英文小字、最下面是路線底色吃滿全寬的路線帶 -->
              <span class="railway-map__board">
                <span v-if="sl.system" class="railway-map__board-op">{{ sl.system }}</span>
                <span class="railway-map__board-name">{{ sl.name }}</span>
                <span v-if="sl.en" class="railway-map__board-en">{{ sl.en }}</span>
                <span class="railway-map__board-bands">
                  <span
                    v-for="ln in sl.lines"
                    :key="ln.uid"
                    class="railway-map__board-band"
                    :style="ln.color ? { background: ln.color, color: ln.fg } : null"
                    >{{ ln.name }}</span
                  >
                </span>
              </span>
            </button>
            <span v-if="cardIsGroup" class="railway-map__spacer" aria-hidden="true"></span>
          </div>
          <button
            v-if="cardIsGroup && card.index > 0"
            type="button"
            class="railway-map__arrow is-prev"
            :aria-label="t('station.map.prev')"
            @click="goCard(card.index - 1)"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M13 6l-6 6 6 6M19 6l-6 6 6 6" /></svg>
          </button>
          <button
            v-if="cardIsGroup && card.index < card.ring.length - 1"
            type="button"
            class="railway-map__arrow is-next"
            :aria-label="t('station.map.next')"
            @click="goCard(card.index + 1)"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M11 6l6 6-6 6M5 6l6 6-6 6" /></svg>
          </button>
        </div>
        <button type="button" class="railway-map__card-ok" @click="confirmCard">
          {{ t('station.map.confirm') }}
        </button>
      </div>

      <div v-if="loading" class="railway-map__overlay">
        <train-spinner :text="t('common.loading')" />
      </div>
      <div v-else-if="failed" class="railway-map__overlay">
        <div class="railway-map__error">{{ t('common.loadFailed', { msg: failed }) }}</div>
      </div>
    </div>

    <!-- 操作列：生活圈｜選到的車站｜確定 -->
    <div class="railway-map__bar">
      <div class="railway-map__lead">
        <nav class="v3-seg railway-map__circles" :aria-label="t('station.map.area')">
          <button
            v-for="c in CIRCLES"
            :key="c.key"
            type="button"
            :disabled="loading || !!failed"
            :class="{ 'is-on': place === c.key }"
            :aria-current="place === c.key ? 'true' : null"
            @click="jump(c, true)"
          >
            {{ t(`station.map.${c.key}`) }}
          </button>
        </nav>
        <div v-if="pickedInfo" class="railway-map__result">
          <span
            class="railway-map__system"
            :style="pickedInfo.color ? { background: pickedInfo.color, color: textOn(pickedInfo.color) } : null"
          >
            {{ pickedInfo.name }}
          </span>
          <span class="railway-map__station">{{ pickedInfo.station }}</span>
        </div>
      </div>
      <train-button class="railway-map__ok" type="primary" :disabled="!picked" @click="confirm">
        {{ t('station.map.confirm') }}
      </train-button>
    </div>
  </div>
</template>

<style>
/* 沒有 scoped：canvas 與標示是 library 建立的，放這張圖的視窗也要能調整操作列 */
.railway-map {
  height: 100%;
  display: flex;
  flex-direction: column;
}

.railway-map__wrap {
  position: relative;
  flex: 1 1 auto;
  min-height: 0;
  overflow: hidden;
  background: #fff;
}

/* 圖在這個 div 裡捲動：桌機用捲軸／滾輪，手機用拖曳 */
.railway-map__box {
  position: absolute;
  inset: 0;
  overflow: auto;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior: contain;
}

.railway-map__overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.9);
}

.railway-map__error {
  color: var(--train-ui-text-color-secondary);
}

.railway-map__bar {
  flex: none;
  display: flex;
  gap: 10px;
  padding: 0 20px env(safe-area-inset-bottom) 0;
  border-top: 1px solid var(--train-ui-border-color-lighter);
  background: var(--train-ui-fill-color-light);
}

/* 生活圈和選到的車站排得進一排才寫車站；排不進時車站會換到第二排、切掉看不見（小卡上有），「確定」不會被擠出畫面 */
.railway-map__lead {
  flex: 1 1 0;
  min-width: 0;
  height: 56px;
  display: flex;
  flex-wrap: wrap;
  column-gap: 12px;
  overflow: hidden;
}

.railway-map__ok {
  flex: none;
  align-self: center;
}

/* 生活圈：一排全部看得到，寬度不夠時一起縮 */
.railway-map__circles {
  flex: 0 1 540px;
  min-width: 0;
  height: calc(100% - 12px);
  margin: 6px 0 6px 16px;
  display: flex;
}

.railway-map__circles button {
  flex: 1 1 auto;
  padding: 0 2px;
  font-size: 14px;
  line-height: 1;
  white-space: nowrap;
}

.railway-map__result {
  flex: none;
  max-width: 100%;
  height: 100%;
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 10px;
}

/* 選到的營運系統：底色是該路線的代表色 */
.railway-map__system {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  border-radius: var(--train-ui-radius-round);
  background: var(--train-ui-color-primary);
  color: #fff;
  font-size: var(--train-ui-font-size-sm);
  white-space: nowrap;
}

/* 選到的站名 */
.railway-map__station {
  color: var(--train-ui-text-color-primary);
  font-size: var(--train-ui-font-size-base);
  font-weight: var(--train-ui-font-weight-bold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 34vw;
}

/* 選站小卡：字級跟路網圖的大站站名（台北、板橋）一樣（--rm-fs） */
.railway-map__card {
  position: absolute;
  z-index: 5;
  width: calc(var(--rm-fs) * 6.6);
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: calc(var(--rm-fs) * 0.3);
  padding: calc(var(--rm-fs) * 0.3);
  background: #fff;
  border: 1px solid #d3d8e0;
  border-radius: 10px;
  box-shadow: 0 6px 22px rgba(20, 30, 50, 0.22);
}

.railway-map__card.is-group {
  width: calc(var(--rm-fs) * 10.5);
}

.railway-map__card-box {
  position: relative;
}

/* 左右滑動：一張佔 60%，左右各露出約 1/5 的鄰站殘影 */
.railway-map__slides {
  display: flex;
  overflow-x: auto;
  scroll-snap-type: x mandatory;
  scrollbar-width: none;
  overscroll-behavior-x: contain;
}

.railway-map__slides::-webkit-scrollbar {
  display: none;
}

.railway-map__spacer {
  flex: 0 0 20%;
}

.railway-map__slide {
  flex: 0 0 100%;
  scroll-snap-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  margin: 0;
  padding: 0 3px;
  border: 0;
  background: none;
  font: inherit;
  color: #111;
  cursor: pointer;
  transition: opacity 0.25s;
}

.railway-map__card.is-group .railway-map__slide {
  flex-basis: 60%;
  opacity: 0.3;
}

.railway-map__card.is-group .railway-map__slide.is-active {
  opacity: 1;
}

/* 站名牌（類似車站的站名牌）：深色邊框、白底，最下面是路線帶 */
.railway-map__board {
  flex: 1 1 auto;
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  box-sizing: border-box;
  border: 3px solid #4a5160;
  border-radius: 6px;
  background: #fff;
  overflow: hidden;
  box-shadow: inset 0 0 0 1px #d7dbe2;
}

/* 左上角營運單位：沒有 logo，用小字做成標章 */
.railway-map__board-op {
  align-self: flex-start;
  margin: 4px 0 0 5px;
  padding: 0 4px;
  border: 1px solid #8a92a3;
  border-radius: 3px;
  color: #2f3645;
  font-size: max(10px, calc(var(--rm-fs) * 0.4));
  font-weight: 700;
  line-height: 1.35;
  white-space: nowrap;
}

.railway-map__board-name {
  padding: 0 4px;
  font-size: var(--rm-fs);
  font-weight: 800;
  line-height: 1.15;
  letter-spacing: 0.06em;
  text-align: center;
  overflow-wrap: anywhere;
}

.railway-map__board-en {
  padding: 0 4px;
  font-size: max(10px, calc(var(--rm-fs) * 0.45));
  font-weight: 700;
  line-height: 1.2;
  color: #222;
  text-align: center;
  overflow-wrap: anywhere;
}

/* 路線帶：路線底色吃滿左右全寬（好幾條路線就疊好幾條） */
.railway-map__board-bands {
  align-self: stretch;
  margin-top: auto;
  padding-top: calc(var(--rm-fs) * 0.3);
  display: flex;
  flex-direction: column;
}

.railway-map__board-band {
  display: block;
  padding: calc(var(--rm-fs) * 0.08) 6px;
  background: #6b7280;
  color: #fff;
  font-size: max(11px, calc(var(--rm-fs) * 0.5));
  font-weight: 700;
  line-height: 1.3;
  text-align: center;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* 左右的雙箭頭浮動按鈕 */
.railway-map__arrow {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  width: calc(var(--rm-fs) * 1.25);
  height: calc(var(--rm-fs) * 1.25);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: 1px solid #c9ced8;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.95);
  color: #334;
  cursor: pointer;
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.18);
}

.railway-map__arrow svg {
  width: 62%;
  height: 62%;
  fill: none;
  stroke: currentColor;
  stroke-width: 2.4;
  stroke-linecap: round;
  stroke-linejoin: round;
}

.railway-map__arrow.is-prev {
  left: -4px;
}

.railway-map__arrow.is-next {
  right: -4px;
}

/* 確定：翠綠底、黃字，字級比站名大 20% */
.railway-map__card-ok {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: calc(var(--rm-fs) * 0.15) 12px;
  border: 1px solid #046c4e;
  border-bottom-width: 3px;
  border-radius: 6px;
  background: linear-gradient(#12a173, #0b8a61);
  color: #ffd83d;
  font-family: inherit;
  font-size: calc(var(--rm-fs) * 1.2);
  font-weight: 700;
  line-height: 1.25;
  cursor: pointer;
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.28), 0 1px 2px rgba(0, 0, 0, 0.18);
}

.railway-map__card-ok:hover {
  filter: brightness(1.08);
}

.railway-map__card-ok:active {
  transform: translateY(1px);
  border-bottom-width: 2px;
}

@media (max-width: 768px) {
  .railway-map__bar {
    padding-right: 16px;
  }

  .railway-map__lead {
    column-gap: 8px;
  }
}

/* 手機：整排都給生活圈，確定在小卡上 */
@media (max-width: 640px) {
  .railway-map__bar {
    padding-right: 6px;
    padding-left: 6px;
  }

  .railway-map__circles {
    flex: 1 0 100%;
    margin: 6px 0;
  }

  /* 城市名稱比漢字寬 */
  .railway-map__circles button:not(:lang(zh)):not(:lang(ja)) {
    font-size: clamp(10px, 3.1vw, 13px);
    letter-spacing: -0.1px;
  }

  .railway-map__ok {
    display: none;
  }
}
</style>
