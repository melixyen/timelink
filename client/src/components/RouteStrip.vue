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
 * 名稱、顏色由使用的地方提供（不提供就用代碼本身）：
 *   stationName(code) → 站名；lineColor(code) → 路線色；lineLabel(code) → 圓形標誌上的路線代號
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import walkerIcon from '@/assets/icons/walker.webp'
import { parseRouteCode, systemOfLine, lineIdOf } from '@/utils/routeCode'

const props = defineProps({
  /** 路由代碼，例如 TRA-0950.TRA.local.TRA-1000.TRA.express.TRA-3300 */
  code: { type: String, default: '' },
  stationName: { type: Function, default: null },
  lineColor: { type: Function, default: null },
  lineLabel: { type: Function, default: null },
})

const { t } = useI18n()

/** 版面尺寸（px）：欄寬比路由圖表（64）窄 */
const W = 56
const CX = W / 2
const BAR_W = 10
const BADGE = 24
/** 一段搭乘的高度：標誌＋上下各 9px 線條，只要看得出上下段 */
const RIDE_H = BADGE + 18
const WALK_H = 26
const FONT = 11
const LINE_H = 12
const LABEL_PAD = 5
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

/** 站名最多兩行：中日韓文逐字換行，其他語系在空白、連字號處換行；兩行還放不下就截斷 */
const CJK = /[\u2e80-\u9fff\uac00-\ud7af\uf900-\ufaff\uff00-\uffef]/
function wrap2(s, max = W - 4) {
  if (textWidth(s) <= max) return [s]
  const units = CJK.test(s) ? [...s] : s.match(/[^\s-]+-?|\s+/g) || [s]
  let first = ''
  let n = 0
  for (; n < units.length; n++) {
    if (textWidth((first + units[n]).trimEnd()) > max) break
    first += units[n]
  }
  if (!first.trim()) return [clip(s, max)]
  const rest = units.slice(n).join('').trim()
  return rest ? [first.trim(), clip(rest, max)] : [first.trim()]
}

const parsed = computed(() => parseRouteCode(props.code))

function nameOf(code) {
  return (props.stationName && props.stationName(code)) || code
}

function colorOf(line) {
  return (props.lineColor && props.lineColor(line)) || SYSTEM_COLOR[systemOfLine(line)] || FALLBACK_COLOR
}

/** 標誌文字：臺鐵依車種等級（區間／對號，沒指定寫臺鐵）、高鐵寫「高鐵」、其他寫路線代號 */
function badgeText(leg) {
  const sys = systemOfLine(leg.line)
  if (sys === 'THSR') return t('diagram.thsr')
  if (sys === 'TRA') return leg.cls ? t(`strip.${leg.cls}`) : t('strip.tra')
  return (props.lineLabel && props.lineLabel(leg.line)) || lineIdOf(leg.line) || leg.line
}

/** 方形標誌隨文字加寬，最寬到欄寬，再放不下就縮字；圓形標誌字多就縮小 */
function badgeSize(text, rail) {
  if (!rail) return { size: text.length > 3 ? 8 : text.length > 2 ? 9 : 10.5, w: BADGE }
  const max = W - 8
  const size = Math.max(7.5, Math.min(10.5, max / textWidth(text, 1, 0.68)))
  const shown = clip(text, max, size, 0.68)
  return { size, shown, w: Math.max(BADGE + 4, textWidth(shown, size, 0.68) + 10) }
}

/** 由上往下的元件（已定位）：station（站名）、ride（搭乘）、walk（步行） */
const layout = computed(() => {
  const r = parsed.value
  if (!r.ok) return null
  const items = []
  let y = 2
  const station = (code, edge) => {
    const name = nameOf(code)
    const lines = wrap2(name)
    const h = LABEL_PAD * 2 + FONT + (lines.length - 1) * LINE_H
    items.push({ kind: 'station', y, lines, full: name, edge, textY: y + LABEL_PAD + FONT - 1 })
    y += h
  }
  station(r.stations[0], 'start')
  r.legs.forEach((leg, i) => {
    if (leg.type === 'ride') {
      const text = badgeText(leg)
      const rail = RAIL.includes(systemOfLine(leg.line))
      items.push({
        kind: 'ride',
        y,
        h: RIDE_H,
        cy: y + RIDE_H / 2,
        color: colorOf(leg.line),
        rail,
        text,
        // 臺鐵對號（特快車）：標誌字用橘紅色
        express: leg.cls === 'express' && systemOfLine(leg.line) === 'TRA',
        ...badgeSize(text, rail),
        title: `${text}：${nameOf(leg.from)} → ${nameOf(leg.to)}`,
      })
      y += RIDE_H
    } else {
      const label = leg.minutes ? `${leg.minutes}${t('time.minuteShort')}` : ''
      items.push({
        kind: 'walk',
        y,
        h: WALK_H,
        label,
        pillW: 6 + 9 + (label ? 3 + textWidth(label, 10) : 0) + 6,
        title: leg.minutes ? t('journey.walkShort', { min: leg.minutes }) : t('strip.walk'),
      })
      y += WALK_H
    }
    station(leg.to, i === r.legs.length - 1 ? 'end' : '')
  })
  return { items, height: y + 2 }
})

/** 讀屏用的整段說明：起站、每段路線、轉乘站、迄站 */
const ariaText = computed(() => {
  const r = parsed.value
  if (!r.ok) return t('strip.invalid')
  return [nameOf(r.stations[0]), ...r.legs.map((leg) => (leg.type === 'ride' ? `${badgeText(leg)} ${nameOf(leg.to)}` : `${t('strip.walk')} ${nameOf(leg.to)}`))].join('，')
})

const errorText = computed(() => {
  const e = parsed.value.error
  if (!e) return ''
  return e.index ? `${t('strip.invalid')} #${e.index}${e.token ? ` ${e.token}` : ''}` : t('strip.invalid')
})
</script>

<template>
  <div class="route-strip" :class="{ 'is-invalid': !parsed.ok }" role="img" :aria-label="ariaText" :title="parsed.ok ? '' : `${errorText}\n${code}`">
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
          <rect :x="CX - BAR_W / 2" :y="it.y" :width="BAR_W" :height="it.h" :rx="BAR_W / 2" :fill="it.color" />
          <line v-if="it.rail" :x1="CX" :x2="CX" :y1="it.y + 3" :y2="it.y + it.h - 3" class="rs-rail" stroke-dasharray="5 4" />
          <rect
            v-if="it.rail"
            :x="CX - it.w / 2" :y="it.cy - BADGE / 2 + 1" :width="it.w" :height="BADGE - 2" rx="4"
            class="rs-badge" :stroke="it.color"
          />
          <circle v-else :cx="CX" :cy="it.cy" :r="BADGE / 2 - 1.5" class="rs-badge" :stroke="it.color" />
          <text :x="CX" :y="it.cy + it.size * 0.36" :font-size="it.size" class="rs-badge-text" :class="{ 'is-express': it.express }">{{ it.shown ?? it.text }}</text>
        </g>
        <g v-else>
          <title>{{ it.title }}</title>
          <line :x1="CX" :x2="CX" :y1="it.y + 2" :y2="it.y + it.h - 2" class="rs-walk" stroke-dasharray="2 4" />
          <rect :x="CX - it.pillW / 2" :y="it.y + it.h / 2 - 8" :width="it.pillW" height="16" rx="8" class="rs-walk-pill" />
          <image :href="walkerIcon" :x="CX - it.pillW / 2 + 6" :y="it.y + it.h / 2 - 6" width="9" height="12" />
          <text v-if="it.label" :x="CX - it.pillW / 2 + 18" :y="it.y + it.h / 2 + 3.5" font-size="10" class="rs-walk-text">{{ it.label }}</text>
        </g>
      </template>
    </svg>
    <span v-else class="rs-error">{{ errorText }}</span>
  </div>
</template>
