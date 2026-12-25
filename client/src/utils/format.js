import { i18n } from '@/i18n'
import { nameRules } from '@/i18n/nameRules'
import { trainTextOn } from '@/train_ui_frame/utils'

/**
 * 資料名稱（名稱物件 Zh_tw／En／Ja／Ko）的取用順序由後端 /txapi/public_info/names 提供
 * （server/libs/txapi/names.php：預設「選取的語系 → 英文 → 中文」，日文等特定語言另有規則）。
 * 下面是規則還沒載入時的預設值：泰、越、印尼、西文沒有對應欄位，一律從英文開始。
 * 後端缺的語言已依補充名稱（server/libs/txapi/data/name_supplements.json）補過。
 */
const DEFAULT_FIELDS = { zh: 'Zh_tw', ja: 'Ja', ko: 'Ko' }
const DEFAULT_FALLBACK = ['En', 'Zh_tw', 'Ja', 'Ko']

/** 目前語言的名稱欄位取用順序 */
function nameOrder() {
  const lang = String(i18n.global.locale.value || 'en').slice(0, 2).toLowerCase()
  const rules = nameRules.value
  if (rules) {
    const order = rules.Orders?.[lang] || rules.Default
    if (Array.isArray(order) && order.length) return order
  }
  return [...new Set([DEFAULT_FIELDS[lang] || 'En', ...DEFAULT_FALLBACK])]
}

/** 目前的語言代碼前兩碼（zh／ja／ko／其餘） */
function localeGroup() {
  const locale = String(i18n.global.locale.value || 'en').toLowerCase()
  if (locale.startsWith('zh')) return 'zh'
  if (locale.startsWith('ja')) return 'ja'
  if (locale.startsWith('ko')) return 'ko'
  return 'other'
}

/**
 * 目前語言是否為中文語系（zh-TW／zh-CN）。
 * 後端有些欄位只有中文（列車等級中文名、行車方向的中文 HeadSign），
 * 只有中文語系才顯示，其他語系改用可翻譯的說明。
 */
export function isChineseLocale() {
  return localeGroup() === 'zh'
}

/**
 * 多語系名稱：依目前語言的取用順序（nameOrder）取第一個有值的欄位。
 * @param {object|string} obj StationName、LineName、OperatorNames、TrainType.Name 等多語系物件
 */
export function nameOf(obj) {
  if (!obj) return ''
  if (typeof obj === 'string') return obj
  for (const field of nameOrder()) {
    if (obj[field]) return obj[field]
  }
  return ''
}

/**
 * 票價（新臺幣，整數元）；不是數字回空字串。
 * 幣別寫法固定（Melix 2026-12，不用 Intl 的貨幣格式：各語系慣例不一，西文會寫 TWD、越南文把符號放後面）：
 *   中文（繁體、簡體）「$67」；其他語系「NT$67」（外國旅客在台灣的票價、標價看到的都是 NT$）；
 *   narrow＝true 時各語系都寫「$67」（路由圖表的欄寬窄，滑鼠移上去的提示仍用一般寫法）。
 * 數字照語系分位（en「1,524」、vi「1.524」）
 * @param {number|null} price 後端 Fare.Total、Fare.Segments[].Price
 * @param {{ narrow?: boolean }} [opt]
 */
export function formatFare(price, { narrow = false } = {}) {
  if (typeof price !== 'number') return ''
  const prefix = narrow || isChineseLocale() ? '$' : 'NT$'
  let num = String(Math.round(price))
  try {
    num = new Intl.NumberFormat(i18n.global.locale.value || 'zh-TW', { maximumFractionDigits: 0 }).format(price)
  } catch {
    // 語系代碼 Intl 不認得時用沒有分位的數字
  }
  return prefix + num
}

/**
 * 分鐘數轉為「1 小時 30 分」形式
 * @param {number} minutes
 * @param {{ minute?: string, hour?: string }} units 由語言包提供的單位字串
 */
export function formatMinute2HM(minutes, units = {}) {
  const minuteUnit = units.minute || '分'
  const hourUnit = units.hour || '小時'
  const m = Math.max(0, Math.round(Number(minutes) || 0))
  if (m < 60) return `${m} ${minuteUnit}`
  const h = Math.floor(m / 60)
  const rest = m % 60
  return rest === 0 ? `${h} ${hourUnit}` : `${h} ${hourUnit} ${rest} ${minuteUnit}`
}

/**
 * 依各區段組出可讀的路徑說明（使用目前語言的名稱）。
 * @param {object} journey /txapi/app_trip/journeys 的單一方案
 * @param {{ t?: Function, lineName?: (uid: string) => string }} helpers
 */
export function buildRouteText(journey, helpers = {}) {
  const legs = (journey && journey.Legs) || []
  if (!legs.length) return (journey && journey.RouteText) || ''
  const t = helpers.t || ((key) => key)
  const lineName = helpers.lineName || ((uid) => uid)

  const place = (e) => nameOf(e?.StationName) || (String(e?.StationUID || '').startsWith('GEO-') ? t('trip.point') : '')

  const parts = legs.map((leg) => {
    const from = place(leg.From)
    const to = place(leg.To)
    let label = ''
    if (leg.Type === 'walk') {
      label = t('journey.walkShort', { min: leg.Minutes })
    } else {
      // 主要路線（LineUID：這段搭乘的代表路線）的名稱，Path 裡有就用 Path 的
      const main = (leg.Path || []).find((p) => p.LineUID === leg.LineUID && p.LineName)
      const raw = (leg.LineName && nameOf(leg.LineName)) || (main && nameOf(main.LineName)) || lineName(leg.LineUID)
      label = raw
    }
    return `${from} ─${label}→ ${to}`
  })

  return parts.join(' ')
}

/** 依背景色決定文字色：白字與深色字取對比度高的（與 train-tag 相同的判斷，trainTextOn） */
export function textOn(hex) {
  return trainTextOn(hex)
}

/**
 * 查詢結果的時刻相對於查詢那一天差幾天（跨日標示 +1／-1 日用）。
 * 後端的 *Minute 是 meta.service_week 那個營運日的分鐘數（00:00～03:59 的深夜是 1440 以後；
 * 合併前一天深夜的班次時可能是負的），meta.week 是使用者查詢的那一天。
 * 差幾天＝兩個營運日相差的天數＋floor(分鐘 / 1440)。以後改用日期查詢時只要換掉 serviceDays 的算法
 */
export function serviceDays(meta) {
  const w = Number(meta?.week)
  const sw = Number(meta?.service_week)
  if (!Number.isInteger(w) || !Number.isInteger(sw)) return 0
  return ((((sw - w) % 7) + 10) % 7) - 3
}
export function dayOffset(base, minute) {
  if (typeof minute !== 'number') return 0
  return base + Math.floor(minute / 1440)
}
