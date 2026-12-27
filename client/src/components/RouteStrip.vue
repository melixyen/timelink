<script setup>
/**
 * 直式路徑條：只靠一條路由代碼（route string，語法見 utils/routeCode.js）畫出「站 → 路線 → 站…」的直向路線圖，
 * 不看時刻、不打 API，換一條代碼外型就跟著變，可單獨拿來驗證代碼（代碼錯了畫成錯誤欄並標出第幾個元素）。
 *
 * 畫法沿用路由圖表（JourneyDiagram）：
 * - 搭乘段：路線色線條＋路線標誌（捷運、輕軌圓形寫路線代號；臺鐵方形寫區間／對號／臺鐵，對號是橘紅色字代表特快車；高鐵方形寫「高鐵」），
 *   線條長度固定、只留得下標誌和上下各一小段線（沒有時刻，不依分鐘數）
 * - 站名寫在兩段之間；步行是灰色虛線＋走路小人（有分鐘數才寫分鐘）
 *
 * 捷運、輕軌的路線名稱（variant，臺鐵、高鐵不受影響，一律寫車種等級）：
 * - badge：只有圓形代號標誌（欄寬 56px）
 * - side：代號標誌下方，完整路線名稱繞著路線線段轉的 3D 跑馬燈（欄寬 64px，同路由圖表）。
 *   旋轉軸就是那段直的路線線段，字排成一圈繞著它轉，轉到背後看不見（backface-visibility），
 *   轉到前面放大、清楚；名稱短就重複幾次排滿一圈（字距不拉開，多的空白留在名稱之間），名稱長（外語）先縮字（14→11px），再長就把字距壓緊塞進一圈。
 *   只在元件出現在畫面可視範圍、且分頁在前景時才轉（IntersectionObserver＋visibilitychange），其他時候停住。
 *   使用者設定「減少動態效果」（prefers-reduced-motion）或 motion="static" 時不轉，改成靜態文字
 *  （一行放不下縮字、再換兩行，兩行還放不下才加「…」），字有底色描邊，不再用白色橫條。
 * 完整名稱一律放在 <title>（滑鼠移上去）與讀屏文字裡。沒有名稱時退回代號標誌。
 *
 * 名稱、顏色由使用的地方提供（不提供就用代碼本身）：
 *   stationName(code) → 站名；lineColor(code) → 路線色；lineLabel(code) → 圓形標誌上的路線代號；lineName(code) → 完整路線名稱
 */
import { computed, ref, onMounted, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import walkerIcon from '@/assets/icons/walker.webp'
import { busLineColor } from '@/utils/busLeg'
import { busLine, parseRouteCode, systemOfLine, lineIdOf } from '@/utils/routeCode'

const props = defineProps({
  /** 路由代碼，例如 TRA-0950.TRA.local.TRA-1000.TRA.express.TRA-3300 */
  code: { type: String, default: '' },
  stationName: { type: Function, default: null },
  lineColor: { type: Function, default: null },
  lineLabel: { type: Function, default: null },
  lineName: { type: Function, default: null },
  /** 捷運、輕軌路線怎麼標：badge（代號）、side（代號＋旋轉的完整路線名稱） */
  variant: { type: String, default: 'badge' },
  /** side 的名稱：auto（會轉；系統設定減少動態效果時自動變靜態）、static（一律靜態） */
  motion: { type: String, default: 'auto' },
})

const { t } = useI18n()

/** 版面尺寸（px）：只有代號時欄寬 56；要寫路線名稱時 64（同路由圖表，不能再寬） */
const W = computed(() => (props.variant === 'badge' ? 56 : 64))
const CX = computed(() => W.value / 2)
const BAR_W = 10
const BADGE = 24
/** 標誌上下各留一小段線，只要看得出上下段 */
const STUB = 9
const RIDE_H = BADGE + STUB * 2
const WALK_H = 26
const FONT = 11
const LINE_H = 12
const LABEL_PAD = 5
/** 跑馬燈：繞線段一圈的半徑、字級（先試大的）、整條帶子的高度、每秒轉過的弧長 */
const RING_R = 24
const RING_SIZES = [14, 13, 12, 11]
const RING_BAND = 30
const RING_SPEED = 28
/** 跑馬燈往下偏一點的軌道線（襯在字下方，看得出是一圈） */
const RING_TILT = 10
const TRACK_DY = 8
/** 靜態名稱的字級（減少動態效果時） */
const STATIC_SIZES = [14, 13, 12, 11, 10]
const SEP = ' · '
const RAIL = ['TRA', 'THSR']
/** 沒有路線色時的預設色：臺鐵、高鐵直達段（業者代碼）沒有自己的路線色 */
const SYSTEM_COLOR = { TRA: '#2d5a9e', THSR: '#e0702a' }
const FALLBACK_COLOR = '#6b7a90'

/** 估計文字寬度：全形字約一個字高，半形約 0.58 倍 */
function textWidth(s, size = FONT, latin = 0.58) {
  let w = 0
  for (const ch of s) w += ch.charCodeAt(0) > 0x2e80 ? size : size * latin
  return w
}

function clip(s, max, size = FONT, latin = 0.58) {
  if (textWidth(s, size, latin) <= max) return s
  let out = ''
  for (const ch of s) {
    if (textWidth(out + ch + '…', size, latin) > max) break
    out += ch
  }
  return out + '…'
}

/**
 * 換成最多兩行：中日韓文逐字換行，其他語系在空白、連字號處換行。
 * 回傳 { lines, cut }：cut＝兩行還放不下、第二行被截斷
 */
const CJK = /[\u2e80-\u9fff\uac00-\ud7af\uf900-\ufaff\uff00-\uffef]/
function wrap2(s, max, size = FONT, latin = 0.58) {
  if (textWidth(s, size, latin) <= max) return { lines: [s], cut: false }
  const units = CJK.test(s) ? [...s] : s.match(/[^\s-]+-?|\s+/g) || [s]
  let first = ''
  let n = 0
  for (; n < units.length; n++) {
    if (textWidth((first + units[n]).trimEnd(), size, latin) > max) break
    first += units[n]
  }
  if (!first.trim()) return { lines: [clip(s, max, size, latin)], cut: true }
  const rest = units.slice(n).join('').trim()
  if (!rest) return { lines: [first.trim()], cut: false }
  const second = clip(rest, max, size, latin)
  return { lines: [first.trim(), second], cut: second !== rest }
}

/** 路線名稱：依序試字級，一行放得下或兩行不必截斷就用；都不行用最小字級的兩行（截斷） */
function fitName(name, max, sizes) {
  for (const size of sizes) {
    if (textWidth(name, size) <= max) return { size, lines: [name] }
  }
  for (const size of sizes) {
    const r = wrap2(name, max, size)
    if (!r.cut) return { size, lines: r.lines }
  }
  const size = sizes[sizes.length - 1]
  return { size, lines: wrap2(name, max, size).lines }
}

const parsed = computed(() => parseRouteCode(props.code))

function nameOf(code) {
  return (props.stationName && props.stationName(code)) || code
}

function colorOf(line) {
  return busLineColor(line) || (props.lineColor && props.lineColor(line)) || SYSTEM_COLOR[systemOfLine(line)] || FALLBACK_COLOR
}

/** 標誌文字：公車寫路線號碼；臺鐵依車種等級（區間／對號，沒指定寫臺鐵）、高鐵寫「高鐵」、其他寫路線代號 */
function badgeText(leg) {
  if (busLine(leg.line)) return (props.lineLabel && props.lineLabel(leg.line)) || t('nav.busShort')
  const sys = systemOfLine(leg.line)
  if (sys === 'THSR') return t('diagram.thsr')
  if (sys === 'TRA') return leg.cls ? t(`strip.${leg.cls}`) : t('strip.tra')
  return (props.lineLabel && props.lineLabel(leg.line)) || lineIdOf(leg.line) || leg.line
}

/** 方形標誌隨文字加寬，最寬到欄寬，再放不下就縮字；圓形標誌字多就縮小 */
function badgeSize(text, rail) {
  if (!rail) return { size: text.length > 3 ? 8 : text.length > 2 ? 9 : 10.5, w: BADGE }
  const max = W.value - 8
  const size = Math.max(7.5, Math.min(10.5, max / textWidth(text, 1, 0.68)))
  const shown = clip(text, max, size, 0.68)
  return { size, shown, w: Math.max(BADGE + 4, textWidth(shown, size, 0.68) + 10) }
}

/** 單一字的寬度估計（跑馬燈逐字排列用） */
const NARROW = new Set("iljI.,:;'|!·-()[]")
function glyphW(ch, size) {
  if (ch.charCodeAt(0) > 0x2e80) return size
  if (ch === ' ') return size * 0.3
  if (NARROW.has(ch)) return size * 0.32
  if (/[MW]/.test(ch)) return size * 0.9
  if (/[mw]/.test(ch)) return size * 0.84
  if (/[A-Z]/.test(ch)) return size * 0.68
  return size * 0.56
}

/**
 * 跑馬燈的一圈字：每個字放在圓周上的角度（度），名稱短就重複排滿一圈，名稱長就縮字或壓緊字距。
 * 第一次出現的名稱置中在正前方。
 */
function ringGlyphs(name) {
  const circ = 2 * Math.PI * RING_R
  const widthOf = (s, size) => [...s].reduce((w, ch) => w + glyphW(ch, size), 0)
  let size = RING_SIZES[RING_SIZES.length - 1]
  for (const sz of RING_SIZES) {
    if (widthOf(name + SEP, sz) <= circ) {
      size = sz
      break
    }
  }
  const unitW = widthOf(name + SEP, size)
  const copies = Math.max(1, Math.floor(circ / unitW))
  // 太長塞不下一圈就壓緊字距；放得下就保持原字距，多出來的空白放在每次名稱之後
  const scale = Math.min(1, circ / (unitW * copies))
  const gap = Math.max(0, circ - unitW * copies) / copies
  const glyphs = []
  let pos = 0
  for (let c = 0; c < copies; c++) {
    for (const ch of name + SEP) {
      const w = glyphW(ch, size) * scale
      if (ch !== ' ') glyphs.push({ ch, w: glyphW(ch, size), at: pos + w / 2 })
      pos += w
    }
    pos += gap
  }
  const nameW = widthOf(name, size) * scale
  const deg = 180 / Math.PI / RING_R
  return {
    size,
    glyphs: glyphs.map((g) => ({ ch: g.ch, w: g.w, a: Math.round((g.at - nameW / 2) * deg * 100) / 100 })),
    dur: Math.round((circ / RING_SPEED) * 10) / 10,
  }
}

/** 一段搭乘：rail（臺鐵、高鐵）與沒有名稱時用標誌；side 在標誌下加繞著線段轉的路線名稱 */
function rideItem(leg, y) {
  const rail = RAIL.includes(systemOfLine(leg.line))
  const square = rail || !!busLine(leg.line)
  const text = badgeText(leg)
  const full = (!square && props.lineName && props.lineName(leg.line)) || ''
  const base = {
    kind: 'ride',
    y,
    color: colorOf(leg.line),
    rail,
    square,
    text,
    // 臺鐵對號（特快車）：標誌字用橘紅色
    express: leg.cls === 'express' && systemOfLine(leg.line) === 'TRA',
    title: `${full || text}：${nameOf(leg.from)} → ${nameOf(leg.to)}`,
  }
  const mode = full && props.variant === 'side' ? 'side' : 'badge'
  const badge = { ...badgeSize(text, square) }
  if (mode === 'side') {
    const still = fitName(full, W.value - 4, STATIC_SIZES)
    const lh = still.size * 1.15
    const band = Math.max(RING_BAND, Math.round(still.lines.length * lh + 6))
    const top = y + STUB + BADGE + 3
    const mid = top + band / 2
    return {
      ...base,
      ...badge,
      mode,
      h: STUB + BADGE + 3 + band + STUB - 2,
      cy: y + STUB + BADGE / 2,
      ring: { top, band, mid, trackY: mid + TRACK_DY, ry: RING_R * Math.sin((RING_TILT * Math.PI) / 180), ...ringGlyphs(full) },
      still,
      stillY: mid - ((still.lines.length - 1) * lh) / 2 + still.size * 0.36,
      lh,
    }
  }
  return { ...base, ...badge, mode, h: RIDE_H, cy: y + RIDE_H / 2 }
}

/** 由上往下的元件（已定位）：station（站名）、ride（搭乘）、walk（步行） */
const layout = computed(() => {
  const r = parsed.value
  if (!r.ok) return null
  const items = []
  let y = 2
  const station = (code, edge) => {
    const name = nameOf(code)
    const { lines } = wrap2(name, W.value - 4)
    const h = LABEL_PAD * 2 + FONT + (lines.length - 1) * LINE_H
    items.push({ kind: 'station', y, lines, full: name, edge, textY: y + LABEL_PAD + FONT - 1 })
    y += h
  }
  station(r.stations[0], 'start')
  r.legs.forEach((leg, i) => {
    if (leg.type === 'ride') {
      const it = rideItem(leg, y)
      items.push(it)
      y += it.h
    } else {
      const label = leg.minutes ? `${leg.minutes}${t('time.minuteShort')}` : ''
      items.push({
        kind: 'walk',
        y,
        h: WALK_H,
        label,
        pillW: 6 + 9 + (label ? 3 + textWidth(label, 11) : 0) + 6,
        title: leg.minutes ? t('journey.walkShort', { min: leg.minutes }) : t('strip.walk'),
      })
      y += WALK_H
    }
    station(leg.to, i === r.legs.length - 1 ? 'end' : '')
  })
  return { items, height: y + 2 }
})

/** 有跑馬燈的搭乘段 */
const rings = computed(() => (layout.value ? layout.value.items.filter((it) => it.mode === 'side') : []))

/**
 * 跑馬燈只在看得到時轉：元件在可視範圍內（捲走、所在頁籤沒顯示都算看不到）且分頁在前景。
 * 不支援 IntersectionObserver 的環境就一直轉。
 */
const root = ref(null)
const inView = ref(typeof IntersectionObserver === 'undefined')
const pageVisible = ref(typeof document === 'undefined' || document.visibilityState !== 'hidden')
const running = computed(() => inView.value && pageVisible.value && props.motion !== 'static')
let observer = null
const onVisibility = () => {
  pageVisible.value = document.visibilityState !== 'hidden'
}
onMounted(() => {
  document.addEventListener('visibilitychange', onVisibility)
  if (typeof IntersectionObserver === 'undefined' || !root.value) return
  observer = new IntersectionObserver((entries) => {
    inView.value = entries.some((e) => e.isIntersecting)
  })
  observer.observe(root.value)
})
onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', onVisibility)
  observer?.disconnect()
})

/** 讀屏用的整段說明：起站、每段路線（有名稱用名稱）、轉乘站、迄站 */
const ariaText = computed(() => {
  const r = parsed.value
  if (!r.ok) return t('strip.invalid')
  const lineText = (leg) => (!RAIL.includes(systemOfLine(leg.line)) && props.lineName && props.lineName(leg.line)) || badgeText(leg)
  return [
    nameOf(r.stations[0]),
    ...r.legs.map((leg) => `${leg.type === 'ride' ? lineText(leg) : t('strip.walk')} ${nameOf(leg.to)}`),
  ].join('，')
})

const errorText = computed(() => {
  const e = parsed.value.error
  if (!e) return ''
  return e.index ? `${t('strip.invalid')} #${e.index}${e.token ? ` ${e.token}` : ''}` : t('strip.invalid')
})
</script>

<template>
  <div ref="root" class="route-strip" :class="{ 'is-invalid': !parsed.ok, 'is-static': motion === 'static', 'is-running': running }" role="img" :aria-label="ariaText" :title="parsed.ok ? '' : `${errorText}\n${code}`">
    <svg v-if="layout" :width="W" :height="layout.height" :viewBox="`0 0 ${W} ${layout.height}`" aria-hidden="true">
      <template v-for="(it, n) in layout.items" :key="n">
        <g v-if="it.kind === 'station'">
          <title>{{ it.full }}</title>
          <text :x="CX" :y="it.textY" :font-size="FONT" class="rs-station" :class="it.edge && `is-${it.edge}`">
            <tspan v-for="(ln, m) in it.lines" :key="m" :x="CX" :y="it.textY + m * LINE_H">{{ ln }}</tspan>
          </text>
        </g>
        <g v-else-if="it.kind === 'ride'">
          <title>{{ it.title }}</title>
          <!-- side：跑馬燈軌道的後半圈（在線條後面） -->
          <path
            v-if="it.mode === 'side'"
            :d="`M ${CX - RING_R} ${it.ring.trackY} A ${RING_R} ${it.ring.ry} 0 0 1 ${CX + RING_R} ${it.ring.trackY}`"
            class="rs-ring-track" :stroke="it.color"
          />
          <rect :x="CX - BAR_W / 2" :y="it.y" :width="BAR_W" :height="it.h" :rx="BAR_W / 2" :fill="it.color" />
          <line v-if="it.rail" :x1="CX" :x2="CX" :y1="it.y + 3" :y2="it.y + it.h - 3" class="rs-rail" stroke-dasharray="5 4" />
          <rect
            v-if="it.square"
            :x="CX - it.w / 2" :y="it.cy - BADGE / 2 + 1" :width="it.w" :height="BADGE - 2" rx="4"
            class="rs-badge" :stroke="it.color"
          />
          <circle v-else :cx="CX" :cy="it.cy" :r="BADGE / 2 - 1.5" class="rs-badge" :stroke="it.color" />
          <text :x="CX" :y="it.cy + it.size * 0.36" :font-size="it.size" class="rs-badge-text" :class="{ 'is-express': it.express }">{{ it.shown ?? it.text }}</text>
          <!-- side：軌道的前半圈，與減少動態效果時的靜態名稱（底色描邊，不用白色橫條） -->
          <template v-if="it.mode === 'side'">
            <path
              :d="`M ${CX - RING_R} ${it.ring.trackY} A ${RING_R} ${it.ring.ry} 0 0 0 ${CX + RING_R} ${it.ring.trackY}`"
              class="rs-ring-track" :stroke="it.color"
            />
            <text :x="CX" :font-size="it.still.size" class="rs-ring-static">
              <tspan v-for="(ln, m) in it.still.lines" :key="m" :x="CX" :y="it.stillY + m * it.lh">{{ ln }}</tspan>
            </text>
          </template>
        </g>
        <g v-else>
          <title>{{ it.title }}</title>
          <line :x1="CX" :x2="CX" :y1="it.y + 2" :y2="it.y + it.h - 2" class="rs-walk" stroke-dasharray="2 4" />
          <rect :x="CX - it.pillW / 2" :y="it.y + it.h / 2 - 8" :width="it.pillW" height="16" rx="8" class="rs-walk-pill" />
          <image :href="walkerIcon" :x="CX - it.pillW / 2 + 6" :y="it.y + it.h / 2 - 6" width="9" height="12" />
          <text v-if="it.label" :x="CX - it.pillW / 2 + 18" :y="it.y + it.h / 2 + 3.5" font-size="11" class="rs-walk-text">{{ it.label }}</text>
        </g>
      </template>
    </svg>
    <span v-else class="rs-error">{{ errorText }}</span>
    <!-- side：繞著路線線段轉的路線名稱（HTML 疊在 SVG 上，用 CSS 3D：轉到背面的字隱藏） -->
    <template v-if="layout">
      <div
        v-for="(it, n) in rings"
        :key="n"
        class="rs-ring"
        aria-hidden="true"
        :style="{ top: `${it.ring.top}px`, width: `${W}px`, height: `${it.ring.band}px` }"
      >
        <div class="rs-ring__tilt" :style="{ transform: `rotateX(${-RING_TILT}deg)` }">
          <div class="rs-ring__spin" :style="{ animationDuration: `${it.ring.dur}s` }">
            <span
              v-for="(g, m) in it.ring.glyphs"
              :key="m"
              class="rs-ring__glyph"
              :style="{
                width: `${g.w}px`,
                marginLeft: `${-g.w / 2}px`,
                fontSize: `${it.ring.size}px`,
                transform: `rotateY(${g.a}deg) translateZ(${RING_R}px)`,
              }"
            >{{ g.ch }}</span>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
