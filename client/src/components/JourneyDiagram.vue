<script setup>
/**
 * 路由圖表總覽：每個組合畫成一欄直向路線圖（SVG），一眼比較出發、抵達時刻與經過的路線、轉乘站。
 * - 欄頂：花費時間、出發時刻；欄底：轉乘次數、抵達時刻
 * - 搭乘區段：路線標誌（捷運圓形寫路線代號；臺鐵方形寫車種簡稱、高鐵方形寫該語系的「高鐵」）＋路線色線條，長度大致依搭乘分鐘數（有最短長度，短區段也看得清楚）
 * - 路線標誌同 JR 東日本：第一段在線條最上面、最後一段在最下面、中間的段與直達在線條中間
 * - 換車處同 JR 東日本：不畫線、留白寫站名，留白長度依步行＋等車分鐘數；有步行分鐘數、前後車站代碼不同時加步行膠囊（走路的小人＋分鐘數）
 * - 時間軸：各欄共用同一個每分鐘幾 px 的比例；出發越晚欄頂越低、抵達越晚欄底越低（同 JR 東日本的轉乘案內），
 *   一眼看出早出發／晚出發、早到／晚到；轉乘組合差太多撐出假長度時自動拉高比例尺（見 scale），詳見 timeAxis()
 * - 欄由左到右的順序就是 journeys 的順序（查詢頁傳 visibleJourneys：依排序方式、快速排序與路徑勾選），和下方卡片一致
 * - 點一欄 emit('select', index)，由查詢頁捲到下方同一個組合的詳細時刻
 * - 只畫欄本身；外框、頁籤（和路徑清單切換）、快速排序在 ResultOverview
 * - 欄寬約手機一屏 4～5 欄（同 JR 東日本）；高度盡量短，見 scale
 * 顏色：路線色來自後端資料，其餘用 --train-ui-* 變數（main.css 的 .journey-diagram）；
 *   欄是無邊框的灰底（同 JR 東日本），轉乘次數、步行膠囊用白底襯在灰底上
 */
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicLineStore } from '@/stores/publicLine'
import { journeyKeys } from '@/stores/search'
import { dayOffset, formatFare, nameOf } from '@/utils/format'
import walkerIcon from '@/assets/icons/walker.webp'
import BadgeIcon from '@/components/BadgeIcon.vue'
import { busLegColor, isBusLeg } from '@/utils/busLeg'

const props = defineProps({
  journeys: { type: Array, required: true },
  /** 方案時刻所在的營運日比查詢那一天差幾天：跨日時標「(+1 日)」 */
  dayBase: { type: Number, default: 0 },
  /** 目前選中的欄（剛點過的） */
  active: { type: Number, default: -1 },
  /** 旅客模式（search_time）以抵達時刻為準（by=arr）時：Fastest 是「最晚出發」（同卡片的 latestFirst） */
  latestFirst: { type: Boolean, default: false },
  /**
   * 第三版畫法：白色欄底板、搭乘線條最短 48px、路線標誌一律在線條中間、
   * 換車空白畫灰色虛線＋步行｜候車分段膠囊；選中的欄改變時橫向平滑捲到中間
   */
  v3: { type: Boolean, default: false },
  /** 太高時壓縮（手機第三版整頁捲動，不壓縮） */
  compress: { type: Boolean, default: true },
})
const emit = defineEmits(['select'])
const uid = useId()

const { t } = useI18n()
const lineStore = usePublicLineStore()

/** 版面尺寸（px） */
const COL_W = 64
const CX = COL_W / 2
const BADGE = 26
const BAR_W = 10
const MIN_BAR = 26
/** 第三版：搭乘線條最短 48px（標誌在中間，上下都看得到線） */
const V3_MIN_BAR = 48
/** 第三版的步行｜候車分段膠囊：每一格寬、高 */
const SPLIT_W = 29
const SPLIT_H = 17
const LABEL_H = 22
/** 步行膠囊（含上下間距）的高度 */
const PILL_H = 20
/** 走路小人圖示的寬、高 */
const WALK_ICON_W = 9
const WALK_ICON_H = 12
const FONT = 11
/** SVG 上下留白 */
const PAD = 4
/** 出發（或抵達）時刻不同的兩欄，欄頂（或欄底）至少差幾 px */
const MIN_GAP = 5
/** 走到目的地時欄底結束點佔的高度 */
const END_H = 12
/**
 * 每分鐘幾 px 的上下限：BASE_CAP 是現狀基線（短區段不被壓扁、高度盡量短），
 * MAX_K 是拉高找真實比例時的上限（見 scale 的 FAKE_TARGET）
 */
const MIN_K = 0.15
const BASE_CAP = 2.4
const MAX_K = 8

const RAIL_SYSTEMS = ['TRA', 'THSR']

/** 欄頂的花費時間：欄窄，一小時以上用緊湊寫法（「1時27分」，各語系見 diagram.duration） */
function shortDuration(minutes) {
  const m = Math.max(0, Math.round(Number(minutes) || 0))
  if (m < 60) return `${m} ${t('time.minuteShort')}`
  return t('diagram.duration', { h: Math.floor(m / 60), m: m % 60 })
}

function systemOf(leg) {
  return leg.System || String(leg.LineUID || '').split('-')[0]
}

/** 估計文字寬度：全形字約一個字高，半形約 0.58 倍（標誌的特粗字約 0.68 倍，傳 latin） */
function textWidth(s, size = FONT, latin = 0.58) {
  let w = 0
  for (const ch of s) w += ch.charCodeAt(0) > 0x2e80 ? size : size * latin
  return w
}

/**
 * 站名換成最多兩行（欄寬放不下時）：英文等有空白、連字號的在詞間換行，中日韓文逐字換；
 * 兩行還放不下才把第二行截斷加「…」（完整名稱仍在 <title>）。手機點不到 title，所以盡量用兩行顯示完整名稱
 */
const CJK = /[\u2e80-\u9fff\uac00-\ud7af\uf900-\ufaff\uff00-\uffef]/
function wrap2(s, max = COL_W - 4, size = FONT, latin = 0.58) {
  if (!s) return []
  if (textWidth(s, size, latin) <= max) return [s]
  // 中日韓逐字；其他語系（英文等）以單字為單位，單字放不下才拆字
  const units = CJK.test(s) ? [...s] : s.match(/[^\s-]+-?|\s+/g)
  let first = ''
  let n = 0
  for (; n < units.length; n++) {
    const next = first + units[n]
    if (textWidth(next.trimEnd(), size, latin) > max) break
    first = next
  }
  if (first.trim()) {
    const rest = units.slice(n).join('').trim()
    return rest ? [first.trim(), clip(rest, max, size, latin)] : [first.trim()]
  }
  // 第一個單字就放不下：拆這個字。拉丁字母在斷點補「-」，第二行至少留 3 個字母，避免 Hongshuli / n 這種斷法
  const chars = [...units[0]]
  const latinWord = /^[A-Za-z\u00c0-\u024f'’.]+-?$/.test(units[0])
  const hy = latinWord && !units[0].endsWith('-') ? '-' : ''
  let k = 0
  for (; k < chars.length; k++) {
    if (textWidth(first + chars[k] + hy, size, latin) > max) break
    first += chars[k]
  }
  if (latinWord) while (k > 3 && chars.length - k < 3) k--
  k = Math.max(1, k)
  const rest = (chars.slice(k).join('') + units.slice(1).join('')).trim()
  return [chars.slice(0, k).join('') + hy, clip(rest, max, size, latin)]
}

/** 站名標籤佔的高度：一行 LABEL_H，兩行多一行 */
const LINE_H = 12
function labelH(lines) {
  if (!lines?.length) return 0
  return LABEL_H + (lines.length - 1) * LINE_H
}

/** 超過寬度就截斷加「…」（完整名稱放在 <title>） */
function clip(s, max = COL_W - 6, size = FONT, latin = 0.58) {
  if (textWidth(s, size, latin) <= max) return s
  let out = ''
  for (const ch of s) {
    if (textWidth(out + ch + '…', size, latin) > max) break
    out += ch
  }
  return out + '…'
}

/**
 * 臺鐵車種簡稱：目前語系的車種名稱去掉括號說明（「自強(推拉式…)」→「自強」，和結果卡片一致），
 * 英文等名稱再去掉字尾的 Express／Train（「Tze-Chiang Express」→「Tze-Chiang」）
 */
function trainTypeShort(leg) {
  const name = leg.TrainType ? nameOf(leg.TrainType.Name) : ''
  if (!name) return ''
  const short = name.replace(/[（(].*$/, '').trim() || name
  return short.replace(/\s+(limited\s+)?(express|train)$/i, '').trim() || short
}

/** 路線標誌文字：公車是路線號碼；捷運、輕軌用路線代號（BL、R…）；臺鐵用車種簡稱（區間、自強…，沒有車種時寫 TRA）；高鐵用該語系的「高鐵」（中、日漢字，其他語系 THSR，見 diagram.thsr） */
function badgeText(leg) {
  if (isBusLeg(leg)) return nameOf(leg.LineName)
  const sys = systemOf(leg)
  if (sys === 'TRA') return trainTypeShort(leg) || sys
  if (sys === 'THSR') return t('diagram.thsr')
  const line = lineStore.lineMap.get(leg.LineUID)
  return line?.LineID || String(leg.LineUID || '').split('-').pop()
}

function dayMark(minute) {
  const n = dayOffset(props.dayBase, minute)
  if (!n) return ''
  return n > 0 ? t('journey.dayNext', { n }) : t('journey.dayPrev', { n: -n })
}

/**
 * 標誌字級與寬度：捷運圓形標誌固定大小，字多就縮小；
 * 臺鐵、高鐵方形標誌隨文字加寬（車種名稱長短不一），最寬到欄寬，再放不下就縮字
 */
function badgeSize(text, rail) {
  if (!rail) return { textSize: text.length > 3 ? 8.5 : text.length > 2 ? 9.5 : 11, badgeW: BADGE }
  const maxText = COL_W - 14
  const textSize = Math.max(7.5, Math.min(10.5, maxText / textWidth(text, 1, 0.68)))
  // 縮到最小字還放不下（英文車種名較長，例如 Tze-Chiang、Fast Local）：在詞間換成兩行；兩行還放不下才截斷加「…」
  if (textWidth(text, textSize, 0.68) > maxText && /[\s-]/.test(text)) {
    const lines = wrap2(text, maxText, 8, 0.68)
    const size2 = Math.max(7, Math.min(9, maxText / Math.max(...lines.map((l) => textWidth(l, 1, 0.68)))))
    const shownLines = lines.map((l) => clip(l, maxText, size2, 0.68))
    const w = Math.max(...shownLines.map((l) => textWidth(l, size2, 0.68)))
    return { textSize: size2, lines: shownLines, badgeW: Math.max(BADGE + 4, w + 10) }
  }
  const shown = clip(text, maxText, textSize, 0.68)
  return { textSize, shown, badgeW: Math.max(BADGE + 4, textWidth(shown, textSize, 0.68) + 10) }
}

/**
 * 每分鐘幾 px（各欄共用同一個比例，時間軸才有相對性）：先用目前列出的組合算出「夠用的最小值」
 * （每欄最精簡高度 ÷ 全程分鐘數的最小值：短區段不被壓扁、高度盡量短），
 * 再由矮到高試：轉乘少的欄被硬撐的比例（假拉伸＝對齊補的高度 ÷ 整欄高度）降到 FAKE_TARGET 以下就停。
 * 轉乘組合差太多時只靠最小值會把單純的欄撐得很長（等車空白被拉長、看起來無視比例），
 * 拉高比例尺讓短搭乘段解開最短長度的限制、長度回到分鐘數，假拉伸就跟著掉；已經夠真的查詢維持原高度
 */
const FAKE_TARGET = 0.35
const K_CANDIDATES = [2.4, 3, 3.5, 4, 5, 6, 7, 8]
const scale = computed(() => {
  if (!props.journeys.length) return BASE_CAP
  // 現狀基線（短區段不被壓扁、高度盡量短）：夠真就直接用，不動乾淨的查詢
  let base = BASE_CAP
  for (const j of props.journeys) {
    const minutes = (j.ArrivalMinute ?? 0) - (j.DepartureMinute ?? 0) || j.TravelMinutes || 0
    if (minutes > 0) base = Math.min(base, buildParts(j, 0).natural / minutes)
  }
  base = Math.max(MIN_K, base)
  let best = MAX_K
  for (const k of [base, ...K_CANDIDATES]) {
    if (k < base - 1e-9 || k > MAX_K) continue
    best = k
    const builds = props.journeys.map((j) => buildParts(j, k))
    if (worstFake(builds, timeAxis(builds, k)) <= FAKE_TARGET) break
  }
  return best
})

/** 各欄被硬撐的比例取最大（0～1）：對齊補的高度佔整欄高度多少 */
function worstFake(builds, axis) {
  let worst = 0
  builds.forEach((b, i) => {
    const body = axis[i].body
    if (body > 0) worst = Math.max(worst, Math.max(0, body - b.natural) / body)
  })
  return worst
}

function rideMinutes(leg) {
  return leg.TravelMinutes ?? Math.max(0, (leg.ArrivalMinute || 0) - (leg.DepartureMinute || 0))
}

/**
 * 步行膠囊：有步行分鐘數、前後不是同一個車站代碼（StationUID）才顯示。
 * 不寫「步行」二字，畫走路的灰色小人（assets/icons/walker.webp）＋分鐘數；完整文字放在 <title>
 */
function walkPill(leg) {
  const min = leg.Minutes || 0
  if (min <= 0 || !leg.From?.StationUID || leg.From.StationUID === leg.To?.StationUID) return null
  const text = `${min} ${t('time.minuteShort')}`
  const w = WALK_ICON_W + 3 + textWidth(text, 11) + 12
  return { text, title: t('journey.walkShort', { min }), w, min }
}

/** 換車空白的最小高度：站名、步行膠囊要放得下 */
function gapMinSize(g) {
  return labelH(g.fromLines) + labelH(g.toLines) + (g.end ? END_H : 0) + (g.pills.length ? g.pills.length * PILL_H + 8 : 0)
}

/**
 * 一個組合由上往下的元件（還沒定位）：
 * - ride：路線標誌＋線條，線條長度只依搭乘分鐘數（有最短長度）
 * - gap：換車（同 JR 東日本，不畫線、只留白寫站名），長度依「步行＋等車」分鐘數；
 *   出發前（先走到第一段的車站）、抵達後（最後一段下車再走到目的地）也是 gap
 * 回傳 parts 與自然高度 natural
 */
function buildParts(journey, k = scale.value) {
  const legs = journey.Legs || []
  const parts = []
  let gap = null
  let lastTime = journey.DepartureMinute || 0
  let lastName = nameOf(legs[0]?.From?.StationName)
  let seenRide = false
  // 收尾一段換車空白：下一段上車站和上方站名（出發前則是出發站）不同名時，寫在空白下緣
  const closeGap = (untilMinute, toName, between = false) => {
    if (!gap) return
    if (toName && toName !== (gap.fromFull || lastName)) {
      gap.to = toName
      gap.toLines = wrap2(toName)
      gap.toFull = toName
    }
    gap.minutes = Math.max(0, untilMinute - lastTime)
    if (props.v3) {
      // 第三版：步行（白）｜候車（黃，2 分鐘以內很趕是橘紅）合成一顆膠囊；候車＝兩段搭乘之間的空檔扣掉步行
      const walk = gap.pills.reduce((sum, p) => sum + (p.min || 0), 0)
      const wait = between ? Math.max(0, gap.minutes - walk) : 0
      const parts = []
      if (walk) parts.push({ kind: 'w', n: walk })
      if (wait) parts.push({ kind: 'q', n: wait, tight: wait <= 2 })
      const title = [walk ? t('v3.xfer.walk', { n: walk }) : '', wait ? t('v3.xfer.wait', { n: wait }) : ''].filter(Boolean).join('・')
      gap.pills = parts.length ? [{ split: true, parts, w: parts.length * SPLIT_W, title }] : []
    }
    if (gap.from || gap.to || gap.pills.length || gap.minutes) parts.push(gap)
    gap = null
  }
  legs.forEach((leg) => {
    if (leg.Type === 'ride') {
      const from = nameOf(leg.From?.StationName)
      const to = nameOf(leg.To?.StationName)
      // 換車：前一段下車站名在上、這一段上車站名（不同名時）在下
      if (seenRide && !gap) gap = { kind: 'gap', from: lastName, fromLines: wrap2(lastName), fromFull: lastName, to: '', pills: [] }
      closeGap(leg.DepartureMinute ?? lastTime, from, seenRide)
      const minutes = rideMinutes(leg)
      const text = badgeText(leg)
      const bus = isBusLeg(leg)
      const rail = RAIL_SYSTEMS.includes(systemOf(leg))
      parts.push({
        kind: 'ride',
        minutes,
        bar: Math.max(props.v3 ? V3_MIN_BAR : MIN_BAR, minutes * k),
        color: bus ? busLegColor(leg) : lineStore.lineColor(leg.LineUID) || 'var(--train-ui-text-color-secondary)',
        rail,
        square: rail || bus,
        text,
        ...badgeSize(text, rail || bus),
        title: `${text} ${leg.DepartureTime}–${leg.ArrivalTime} ${from} → ${to}`,
      })
      seenRide = true
      lastTime = leg.ArrivalMinute ?? lastTime + minutes
      lastName = to
    } else {
      if (!gap) gap = { kind: 'gap', from: seenRide ? lastName : '', fromLines: seenRide ? wrap2(lastName) : [], fromFull: seenRide ? lastName : '', to: '', pills: [] }
      const pill = walkPill(leg)
      if (pill) gap.pills.push(pill)
    }
  })
  // 最後一段下車後還要走到目的地
  if (gap) closeGap(journey.ArrivalMinute ?? lastTime, '')
  // 最後是走到目的地的空白：欄底要留結束點的位置
  if (parts.at(-1)?.kind === 'gap') parts.at(-1).end = true
  // 路線標誌的位置（同 JR 東日本）：第一段在線條最上面、最後一段在最下面、中間的段與直達在線條中間
  const rides = parts.filter((p) => p.kind === 'ride')
  rides.forEach((p, n) => {
    p.badgePos = props.v3 || rides.length === 1 ? 'middle' : n === 0 ? 'top' : n === rides.length - 1 ? 'bottom' : 'middle'
  })
  for (const p of parts) {
    if (p.kind === 'gap') p.size = Math.max(gapMinSize(p), p.minutes * k)
  }
  const natural = parts.reduce((sum, p) => sum + (p.kind === 'ride' ? BADGE + p.bar : p.size), 0)
  return { parts, natural }
}

/**
 * 時間軸（出發、抵達模式共用同一套：兩端都對齊時間網格）：
 * - 欄頂依出發時刻往下錯開：同一個比例換算，出發越晚越低；出發不同時刻至少差 MIN_GAP，
 *   所以同樣時刻出發的欄頂一定一樣高、早出發的一定更高
 * - 欄底依抵達時刻排序：抵達越晚越低，間距依抵達時刻差換算（至少差 MIN_GAP）、同時刻抵達的欄底對齊；
 *   標誌、站名佔固定高度，欄底不夠低時把差額加到換車的空白（等車），見 place()；
 *   轉乘組合差太多時硬撐會失真，由 scale 拉高比例尺把假拉伸壓到 FAKE_TARGET 以下
 * 回傳每欄的 top（欄頂下移多少）與 body（SVG 內容高度）
 */
function timeAxis(builds, k) {
  const js = props.journeys
  const n = js.length
  const top = new Array(n).fill(0)
  const bottom = new Array(n).fill(0)
  const byDep = [...js.keys()].sort((a, b) => (js[a].DepartureMinute || 0) - (js[b].DepartureMinute || 0))
  const minDep = js[byDep[0]]?.DepartureMinute || 0
  let prev = null
  for (const i of byDep) {
    const dep = js[i].DepartureMinute || 0
    let y = (dep - minDep) * k
    if (prev) y = dep === prev.dep ? prev.y : Math.max(y, prev.y + MIN_GAP)
    top[i] = y
    prev = { dep, y }
  }
  const byArr = [...js.keys()].sort((a, b) => (js[a].ArrivalMinute || 0) - (js[b].ArrivalMinute || 0))
  let last = null
  for (let g = 0; g < byArr.length; ) {
    // 同時刻抵達的一組：欄底對齊在組內最低的位置
    const arr = js[byArr[g]].ArrivalMinute || 0
    let h = g
    while (h < byArr.length && (js[byArr[h]].ArrivalMinute || 0) === arr) h++
    const group = byArr.slice(g, h)
    // 和前一組的距離依抵達時刻差換算（至少 MIN_GAP）：前面的欄被撐低時，後面的欄一起往下，間距仍反映時間差
    const floor = last ? last.y + Math.max(MIN_GAP, (arr - last.arr) * k) : -Infinity
    const y = Math.max(floor, ...group.map((i) => top[i] + builds[i].natural))
    group.forEach((i) => (bottom[i] = y))
    last = { arr, y }
    g = h
  }
  return builds.map((b, i) => ({ top: top[i], body: bottom[i] - top[i] }))
}

/**
 * 把時間軸對齊多出來的長度加到換車的空白（依等車分鐘數分配，搭乘線條維持只代表搭乘時間；
 * 搭乘線條各欄共用同一比例才有可比性，不能拉長，換車空白被撐長已是對齊的代價，見 timeAxis）；
 * 沒有換車的直達組合才加到搭乘線條。再算出每個元件的 y
 */
function place(build, body) {
  const extra = Math.max(0, body - build.natural)
  const gaps = build.parts.filter((p) => p.kind === 'gap')
  const targets = gaps.length ? gaps : build.parts.filter((p) => p.kind === 'ride')
  const weight = targets.reduce((sum, p) => sum + (p.minutes || 1), 0) || 1
  const more = (p) => (targets.includes(p) ? (extra * (p.minutes || 1)) / weight : 0)
  const items = []
  let y = PAD
  for (const p of build.parts) {
    if (p.kind === 'ride') {
      const h = BADGE + p.bar + more(p)
      // 標誌中心：最上面、最下面或中間；線條在標誌那一端從標誌中心開始，另一端畫滿
      const cy = p.badgePos === 'top' ? y + BADGE / 2 : p.badgePos === 'bottom' ? y + h - BADGE / 2 : y + h / 2
      const barY1 = p.badgePos === 'top' ? cy : y
      const barY2 = p.badgePos === 'bottom' ? cy : y + h
      items.push({ ...p, y, h, cy, barY1, barY2 })
      y += h
    } else {
      const h = p.size + more(p)
      const top = y + labelH(p.fromLines)
      const bottom = y + h - labelH(p.toLines) - (p.end ? END_H : 0)
      const mid = (top + bottom) / 2
      items.push({
        ...p,
        y,
        h,
        fromY: y + LABEL_H / 2 + FONT / 2 - 1,
        toY: y + h - labelH(p.toLines) + LABEL_H / 2 + FONT / 2 - 1,
        lineY1: top + 2,
        lineY2: bottom - 2,
        pillYs: p.pills.map((_, n) => mid - (p.pills.length * PILL_H) / 2 + n * PILL_H + 2),
      })
      y += h
    }
  }
  // 終點：最後一段下車後還要走到目的地時，在欄底畫結束點（最後一段是搭乘時，標誌就在線條最下面）
  if (build.parts.at(-1)?.end) items.push({ kind: 'end', y: y - END_H / 2 })
  return { items, height: PAD + body + PAD }
}

/**
 * 欄由左到右照 journeys 的順序（排序方式、快速排序、路徑勾選都已套用），和下方卡片同順序；
 * 時間軸（欄頂、欄底的高低）只看時刻，和欄的左右順序無關。col.i 是索引，點了跳到對應的卡片
 */
/**
 * 壓縮模式（時間軸過長時）：照比例畫出來最高的欄超過 H_LIMIT 時，不再等比例，
 * 改用較小的比例尺把整張圖壓到約 H_LIMIT 高（短區段仍有最短長度，標誌、站名看得清楚）；
 * 欄頂、欄底改用 sweepAxis 依時刻先後一起排：出發比某班抵達晚的欄，欄頂一定在那班欄底下方。
 * 沒超過 H_LIMIT 的查詢維持原本的畫法
 */
const H_LIMIT = 560
const layout = computed(() => {
  const k = scale.value
  const builds = props.journeys.map((j) => buildParts(j, k))
  const axis = timeAxis(builds, k)
  if (!props.compress || Math.max(0, ...axis.map((a) => a.top + a.body)) <= H_LIMIT) return { builds, axis, compressed: false }
  const fit = (kc) => {
    const b = props.journeys.map((j) => buildParts(j, kc))
    const a = sweepAxis(b, kc)
    return { builds: b, axis: a, h: Math.max(0, ...a.map((x) => x.top + x.body)) }
  }
  // 二分找「放得進 H_LIMIT 的最大比例尺」；最短長度撐出來還是超過時就用最小的
  let lo = 0.02
  let hi = k
  let best = fit(lo)
  if (best.h <= H_LIMIT) {
    for (let n = 0; n < 18; n++) {
      const mid = (lo + hi) / 2
      const r = fit(mid)
      if (r.h <= H_LIMIT) {
        best = r
        lo = mid
      } else hi = mid
    }
  }
  return { builds: best.builds, axis: best.axis, compressed: true }
})

/**
 * 壓縮模式的時間軸：所有欄的出發、抵達時刻排成一條，依時刻先後由上往下放；
 * 相鄰兩個時刻的間距依時間差換算（不同時刻至少差 MIN_GAP），同時刻同高；
 * 抵達時刻還要放得下那一欄的內容（欄頂＋最精簡高度），放不下就往下推，後面的時刻一起往下，先後次序不變
 */
function sweepAxis(builds, k) {
  const js = props.journeys
  const events = []
  js.forEach((j, i) => {
    events.push({ t: j.DepartureMinute || 0, i, arr: false })
    events.push({ t: j.ArrivalMinute || 0, i, arr: true })
  })
  events.sort((a, b) => a.t - b.t)
  const top = new Array(js.length).fill(0)
  const bottom = new Array(js.length).fill(0)
  let prev = null
  for (let g = 0; g < events.length; ) {
    let h = g
    while (h < events.length && events[h].t === events[g].t) h++
    const group = events.slice(g, h)
    let y = prev ? prev.y + Math.max(MIN_GAP, (group[0].t - prev.t) * k) : 0
    for (const e of group) if (e.arr) y = Math.max(y, top[e.i] + builds[e.i].natural)
    for (const e of group) (e.arr ? bottom : top)[e.i] = y
    prev = { t: group[0].t, y }
    g = h
  }
  return builds.map((b, i) => ({ top: top[i], body: bottom[i] - top[i] }))
}

const columns = computed(() => {
  const { builds, axis } = layout.value
  const keys = journeyKeys(props.journeys)
  return props.journeys.map((j, i) => {
    const { items, height } = place(builds[i], axis[i].body)
    return {
      i,
      key: keys[i],
      items,
      height,
      top: axis[i].top,
      duration: shortDuration(j.TravelMinutes),
      // 花費時間比欄寬（例如韓文「5시간51분」）時縮小字級，不超出圓角欄頂
      durationLong: textWidth(shortDuration(j.TravelMinutes), 12) > COL_W - 10,
      dep: j.DepartureTime,
      depMark: dayMark(j.DepartureMinute),
      arr: j.ArrivalTime,
      arrMark: dayMark(j.ArrivalMinute),
      // 票價合計（全票；欄寬窄，各語系都只寫「$」，title 寫完整的 NT$；有一段查不到時不顯示金額，只在 title 說明）
      fare: formatFare(j.Fare?.Total, { narrow: true }),
      fareTitle: j.Fare?.Segments?.length
        ? `${t('journey.fare')}: ${typeof j.Fare.Total === 'number' ? formatFare(j.Fare.Total) : t('journey.fareIncomplete')}`
        : '',
      // 轉乘次數分兩行（「轉乘」／「2 次」），各語系的寬度才收得進欄裡；直達只有一行
      transferLabel: j.TransferCount ? t('diagram.transferLabel') : t('diagram.direct'),
      transferCount: j.TransferCount ? t('diagram.transferCount', { n: j.TransferCount }) : '',
      tags: (j.Tags || []).map((tag) => t(`journey.tag.${tag}`)),
      badges: badgesOf(j),
    }
  })
})

/**
 * 欄底的排序標籤（同 JR 東日本 app 的「早／楽／安」）：後端的 Tags（並列最佳的也都標），一個字（中文、日文）或圖示（其他語系，BadgeIcon）＋顏色，
 * 順序同快速排序；滑鼠移上去（title）顯示完整名稱。文字在 diagram.badge.*，顏色在 main.css 的 .jd-badge-tag--<標籤>
 */
const BADGE_TAGS = ['Fastest', 'ShortestTime', 'FewestTransfers', 'Cheapest']
function badgesOf(j) {
  const tags = j.Tags || []
  return BADGE_TAGS.filter((tag) => tags.includes(tag)).map((tag) => {
    const latest = tag === 'Fastest' && props.latestFirst
    const text = t(latest ? 'diagram.badge.latest' : `diagram.badge.${tag}`)
    return {
      tag,
      text,
      title: latest ? t('search.quickSort.latest') : t(`journey.tag.${tag}`),
      // 中文、日文用一個字；其他語系的縮寫（Ely／Fst…）看不懂，改畫圖示（BadgeIcon），方塊大小不變
      icon: /^[\x00-\x7f]+$/.test(text) ? (latest ? 'latest' : tag) : '',
    }
  })
}

/** 有任何一欄跨日時，所有欄都保留標示的那一行，欄頂、欄底的文字高度才一致（時間軸不被文字行數打亂） */
const anyDepMark = computed(() => columns.value.some((c) => c.depMark))
const anyArrMark = computed(() => columns.value.some((c) => c.arrMark))
/** 排序標籤一列最多幾個（欄寬 64px）；所有欄保留同樣的列數，欄底的文字高度才一致 */
const BADGES_PER_ROW = 3
const badgeRows = computed(() => Math.ceil(Math.max(0, ...columns.value.map((c) => c.badges.length)) / BADGES_PER_ROW))
/** 有任何一欄有票價時，所有欄都保留票價那一行（查不到的欄留白），欄底才對得齊 */
const anyFare = computed(() => columns.value.some((c) => c.fareTitle))

/** 換了排序或勾選（欄的順序變了）時捲回最左邊，從第一欄看起 */
const scroller = ref(null)
watch(
  () => props.journeys,
  () => {
    if (scroller.value) scroller.value.scrollLeft = 0
    if (props.v3) nextTick(() => centerActive(false))
  },
)

/**
 * 第三版：選中的欄（目前捲到／看到的那張卡片）改變時，圖表橫向平滑捲動把它放到中間。
 * 使用者要求減少動態效果時直接跳過去
 */
function centerActive(smooth = true) {
  const box = scroller.value
  if (!box || props.active < 0) return
  const col = box.querySelectorAll('.journey-diagram__col')[props.active]
  if (!col) return
  const left = col.offsetLeft + col.offsetWidth / 2 - box.clientWidth / 2
  const reduce = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  box.scrollTo({ left: Math.max(0, left), behavior: smooth && !reduce ? 'smooth' : 'auto' })
}
watch(
  () => props.active,
  () => {
    if (props.v3) nextTick(() => centerActive(true))
  },
)
defineExpose({ centerActive })
</script>

<template>
  <section class="journey-diagram" :class="{ 'is-v3': v3 }" :aria-label="t('diagram.title')">
    <div ref="scroller" class="journey-diagram__scroll">
      <!-- 換排序時同一個方案的欄平移到新位置（FLIP 移動動畫；減少動態效果時直接換） -->
      <TransitionGroup name="v3-move">
      <button
        v-for="col in columns"
        :key="col.key"
        type="button"
        class="journey-diagram__col"
        :class="{ 'is-active': col.i === active }"
        :aria-pressed="v3 ? (col.i === active ? 'true' : 'false') : undefined"
        :title="col.tags.join('、')"
        :style="{ marginTop: `${col.top}px` }"
        @click="emit('select', col.i)"
      >
        <span class="jd-duration" :class="{ 'is-long': col.durationLong }">{{ col.duration }}</span>
        <span class="jd-time">{{ col.dep }}<small v-if="anyDepMark">{{ col.depMark || '\u00a0' }}</small></span>
        <svg :width="COL_W" :height="col.height" :viewBox="`0 0 ${COL_W} ${col.height}`" aria-hidden="true">
          <template v-for="(it, n) in col.items" :key="n">
            <!-- 搭乘：路線色線條＋路線標誌 -->
            <g v-if="it.kind === 'ride'">
              <title>{{ it.title }}</title>
              <rect :x="CX - BAR_W / 2" :y="it.barY1" :width="BAR_W" :height="it.barY2 - it.barY1" :rx="BAR_W / 2" :fill="it.color" />
              <line
                v-if="it.rail"
                :x1="CX" :x2="CX" :y1="it.barY1 + 3" :y2="it.barY2 - 3"
                class="jd-rail" stroke-dasharray="6 5"
              />
              <rect
                v-if="it.square"
                :x="CX - it.badgeW / 2" :y="it.cy - BADGE / 2 + 1" :width="it.badgeW" :height="BADGE - 2" rx="4"
                class="jd-badge" :stroke="it.color"
              />
              <circle v-else :cx="CX" :cy="it.cy" :r="BADGE / 2 - 1.5" class="jd-badge" :stroke="it.color" />
              <text v-if="it.lines" :x="CX" :font-size="it.textSize" class="jd-badge-text">
                <tspan
                  v-for="(ln, m) in it.lines"
                  :key="m"
                  :x="CX"
                  :y="it.cy + it.textSize * 0.36 + (m - (it.lines.length - 1) / 2) * it.textSize * 1.1"
                >{{ ln }}</tspan>
              </text>
              <text v-else :x="CX" :y="it.cy + it.textSize * 0.36" :font-size="it.textSize" class="jd-badge-text">{{ it.shown ?? it.text }}</text>
            </g>
            <!-- 換車：不畫線、留白寫站名（同 JR 東日本）；有步行時中間是灰色虛線＋分鐘數 -->
            <g v-else-if="it.kind === 'gap'">
              <text v-if="it.from" :x="CX" :y="it.fromY" :font-size="FONT" class="jd-station">
                <title>{{ it.fromFull }}</title>
                <tspan v-for="(ln, m) in it.fromLines" :key="m" :x="CX" :y="it.fromY + m * LINE_H">{{ ln }}</tspan>
              </text>
              <line
                v-if="v3 && it.lineY2 > it.lineY1"
                :x1="CX" :x2="CX" :y1="it.lineY1" :y2="it.lineY2"
                class="jd-xfer-line" stroke-dasharray="2 3"
              />
              <template v-if="v3">
                <g v-for="(pill, m) in it.pills" :key="m" class="jd-split">
                  <title>{{ pill.title }}</title>
                  <clipPath :id="`${uid}-c${col.i}-${n}-${m}`">
                    <rect :x="CX - pill.w / 2" :y="it.pillYs[m]" :width="pill.w" :height="SPLIT_H" :rx="SPLIT_H / 2" />
                  </clipPath>
                  <g :clip-path="`url(#${uid}-c${col.i}-${n}-${m})`">
                    <g v-for="(part, q) in pill.parts" :key="q">
                      <rect
                        :x="CX - pill.w / 2 + q * SPLIT_W" :y="it.pillYs[m]" :width="SPLIT_W" :height="SPLIT_H"
                        :class="['jd-split-part', `is-${part.kind}`, { 'is-tight': part.tight }]"
                      />
                      <g
                        :transform="`translate(${CX - pill.w / 2 + q * SPLIT_W + 3} ${it.pillYs[m] + 3}) scale(.46)`"
                        :class="['jd-split-icon', `is-${part.kind}`, { 'is-tight': part.tight }]"
                      >
                        <template v-if="part.kind === 'w'">
                          <circle cx="13" cy="4" r="2" />
                          <path d="M10.5 8.5 8 21h2.2l1.6-7 2.2 2.2V21h2v-6.3l-2.3-2.3.7-3.2A6 6 0 0 0 19 12v-2a4 4 0 0 1-3.4-1.9l-1-1.6A2 2 0 0 0 12.9 6a2 2 0 0 0-.8.2L7 8.3V13h2V9.6z" />
                        </template>
                        <path v-else d="M7 3h10M7 21h10M8 3c0 5 8 5 8 9s-8 4-8 9M16 3c0 5-8 5-8 9" fill="none" stroke="currentColor" stroke-width="2.4" />
                      </g>
                      <text
                        :x="CX - pill.w / 2 + q * SPLIT_W + 20.5" :y="it.pillYs[m] + 12.5"
                        :class="['jd-split-text', `is-${part.kind}`, { 'is-tight': part.tight }]"
                      >{{ part.n }}</text>
                    </g>
                  </g>
                  <line
                    v-if="pill.parts.length === 2"
                    :x1="CX - pill.w / 2 + SPLIT_W" :x2="CX - pill.w / 2 + SPLIT_W"
                    :y1="it.pillYs[m]" :y2="it.pillYs[m] + SPLIT_H" class="jd-split-sep"
                  />
                  <rect :x="CX - pill.w / 2" :y="it.pillYs[m]" :width="pill.w" :height="SPLIT_H" :rx="SPLIT_H / 2" class="jd-split-frame" />
                </g>
              </template>
              <template v-else-if="it.pills.length">
                <line :x1="CX" :x2="CX" :y1="it.lineY1" :y2="it.lineY2" class="jd-walk" stroke-dasharray="2 4" />
                <g v-for="(pill, m) in it.pills" :key="m">
                  <title>{{ pill.title }}</title>
                  <rect :x="CX - pill.w / 2" :y="it.pillYs[m]" :width="pill.w" height="16" rx="8" class="jd-walk-pill" />
                  <!-- 走路的灰色小人：assets/icons/walker.webp（打包時內嵌成 base64，換圖直接換檔） -->
                  <image
                    :href="walkerIcon"
                    :x="CX - pill.w / 2 + 6"
                    :y="it.pillYs[m] + (16 - WALK_ICON_H) / 2"
                    :width="WALK_ICON_W"
                    :height="WALK_ICON_H"
                  />
                  <text :x="CX - pill.w / 2 + 6 + WALK_ICON_W + 3" :y="it.pillYs[m] + 11.5" font-size="11" class="jd-walk-text">{{ pill.text }}</text>
                </g>
              </template>
              <text v-if="it.to" :x="CX" :y="it.toY" :font-size="FONT" class="jd-station">
                <title>{{ it.toFull }}</title>
                <tspan v-for="(ln, m) in it.toLines" :key="m" :x="CX" :y="it.toY + m * LINE_H">{{ ln }}</tspan>
              </text>
            </g>
            <circle v-else-if="it.kind === 'end'" :cx="CX" :cy="it.y" r="4.5" class="jd-end" />
          </template>
        </svg>
        <span class="jd-transfer">
          <span :class="col.transferCount ? 'jd-transfer-label' : 'jd-transfer-count'">{{ col.transferLabel }}</span>
          <b v-if="col.transferCount" class="jd-transfer-count">{{ col.transferCount }}</b>
        </span>
        <span class="jd-time">{{ col.arr }}<small v-if="anyArrMark">{{ col.arrMark || '\u00a0' }}</small></span>
        <span v-if="anyFare" class="jd-fare" :title="col.fareTitle">{{ col.fare || '\u2014' }}</span>
        <span v-if="badgeRows" class="jd-badge-tags" :style="{ minHeight: `${badgeRows * 20 - 2}px` }">
          <span
            v-for="b in col.badges"
            :key="b.tag"
            class="jd-badge-tag"
            :class="`jd-badge-tag--${b.tag}`"
            :title="b.title"
            :aria-label="b.title"
            ><BadgeIcon v-if="b.icon" :name="b.icon" :size="12" /><span v-else class="jd-badge-tag__text">{{ b.text }}</span></span
          >
        </span>
      </button>
      </TransitionGroup>
    </div>
  </section>
</template>
