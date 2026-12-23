import { ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { trainLoading, trainLoadingReportFail } from '@/train_ui_frame/loading'

export const SUPPORTED_LOCALES = [
  { code: 'zh-TW', labelKey: 'app.lang.zh-TW' },
  { code: 'zh-CN', labelKey: 'app.lang.zh-CN' },
  { code: 'en', labelKey: 'app.lang.en' },
  { code: 'ja', labelKey: 'app.lang.ja' },
  { code: 'th-TH', labelKey: 'app.lang.th-TH' },
  { code: 'vi-VN', labelKey: 'app.lang.vi-VN' },
  { code: 'id-ID', labelKey: 'app.lang.id-ID' },
  { code: 'es-ES', labelKey: 'app.lang.es-ES' },
  { code: 'ko-KR', labelKey: 'app.lang.ko-KR' },
]

const STORAGE_KEY = 'timelink.locale'

// 語系包延後載入：每個語系各自一個檔（language/*.json → 各自的 chunk），啟動時只載目前語系與備援的英文，
// 切換語言時才下載新語系（下載完才切換，見 setLocale）。語系代碼 → 檔名
const FILE = { 'zh-TW': 'zh-TW', 'zh-CN': 'zh-CN', en: 'en', ja: 'ja', 'th-TH': 'th', 'vi-VN': 'vi', 'id-ID': 'id', 'es-ES': 'es', 'ko-KR': 'ko' }
const loaders = import.meta.glob('../../language/*.json', { import: 'default' })
/** 支援的語系（判斷網址參數、localStorage 的值能不能用） */
const messages = FILE
export const FALLBACK_LOCALE = 'en'

/** 瀏覽器標頭（語言部分）→ 系統語言代碼；找不到對應語言時回傳 null */
const BROWSER_LANGUAGE_MAP = [
  { prefix: 'zh', locale: 'zh-TW' },
  { prefix: 'ja', locale: 'ja' },
  { prefix: 'en', locale: 'en' },
  { prefix: 'th', locale: 'th-TH' },
  { prefix: 'vi', locale: 'vi-VN' },
  { prefix: 'id', locale: 'id-ID' },
  { prefix: 'in', locale: 'id-ID' }, // 舊版印尼語代碼
  { prefix: 'es', locale: 'es-ES' },
  { prefix: 'ko', locale: 'ko-KR' },
]

/** 依瀏覽器標頭（navigator.languages / navigator.language）判斷語言 */
export function detectLocale() {
  if (typeof window === 'undefined') return 'en'

  try {
    // 網址參數優先（?lang=ja），方便測試與分享；hash 模式也一併檢查
    const hashQuery = window.location.hash.includes('?')
      ? window.location.hash.slice(window.location.hash.indexOf('?') + 1)
      : ''
    const forced =
      new URLSearchParams(window.location.search).get('lang') ||
      new URLSearchParams(hashQuery).get('lang')
    if (forced && messages[forced]) return forced
  } catch {
    /* 無法解析網址參數時忽略 */
  }

  try {
    const saved = window.localStorage.getItem(STORAGE_KEY)
    if (saved && messages[saved]) return saved
  } catch {
    /* localStorage 不可用時忽略 */
  }

  const list = navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language]
  for (const raw of list) {
    const tag = String(raw || '').toLowerCase().replace(/_/g, '-')
    if (!tag) continue
    if (tag.startsWith('zh')) {
      if (/-(hant|tw|hk|mo)\b/.test(tag) || /\b(hant)\b/.test(tag)) return 'zh-TW'
      if (/-(hans|cn|sg)\b/.test(tag) || /\b(hans)\b/.test(tag)) return 'zh-CN'
      return 'zh-TW'
    }
    const hit = BROWSER_LANGUAGE_MAP.find((item) => item.prefix !== 'zh' && tag.startsWith(item.prefix))
    if (hit) return hit.locale
  }

  // 判斷不到時預設英文
  return 'en'
}

const i18n = createI18n({
  legacy: false,
  globalInjection: true,
  locale: detectLocale(),
  fallbackLocale: FALLBACK_LOCALE,
  messages: {},
})

const pending = new Map()
/** 下載語系包並放進 i18n（已載入的直接回傳；同一個語系同時只下載一次；失敗時丟出錯誤，下次可再試） */
export function loadLocaleMessages(locale) {
  if (!FILE[locale]) return Promise.reject(new Error(`unknown locale ${locale}`))
  if (i18n.global.availableLocales.includes(locale)) return Promise.resolve()
  if (!pending.has(locale)) {
    const p = loaders[`../../language/${FILE[locale]}.json`]()
      .then((msg) => i18n.global.setLocaleMessage(locale, msg))
      .finally(() => pending.delete(locale))
    pending.set(locale, p)
  }
  return pending.get(locale)
}

/**
 * 啟動時載入目前語系與備援英文（在 main.js 掛載畫面前等它）。目前語系載不到時改用英文；
 * 英文也載不到時丟出錯誤（main.js 顯示無法載入）
 */
export async function loadInitialLocale() {
  const cur = i18n.global.locale.value
  const [own, fb] = await Promise.allSettled([loadLocaleMessages(cur), loadLocaleMessages(FALLBACK_LOCALE)])
  if (own.status === 'fulfilled') return
  if (fb.status !== 'fulfilled') throw own.reason
  console.error('i18n: locale', cur, own.reason)
  i18n.global.locale.value = FALLBACK_LOCALE
  if (typeof document !== 'undefined') document.documentElement.setAttribute('lang', FALLBACK_LOCALE)
}

/**
 * 語言選單的 key：切換失敗時加一，讓 <select :key> 重新建立、顯示回目前的語言
 * （下拉選單選了新語言但語系包下載失敗時，語言值沒有變，畫面不會自己重畫）
 */
export const localeResetKey = ref(0)
let switchSeq = 0


if (typeof document !== 'undefined') {
  document.documentElement.lang = i18n.global.locale.value
  i18n.global.locale.value && document.documentElement.setAttribute('lang', i18n.global.locale.value)
}

/**
 * 切換語言（並記住使用者的選擇）：先下載語系包（顯示不能取消的載入遮罩 trainLoading），下載期間語言值不變；
 * 下載完放進記憶體才切換、畫面跟著更新。下載失敗時維持原本的語言（選單顯示回原本的值）。連續切換時只採用最後一次。
 * 下載不能中途停止：卡住時遮罩只提示網路有問題、請重新整理頁面
 */
export async function setLocale(locale) {
  if (!messages[locale]) return i18n.global.locale.value
  const seq = ++switchSeq
  try {
    if (!i18n.global.availableLocales.includes(locale)) {
      await trainLoading(() => loadLocaleMessages(locale), { cancelable: false })
    }
  } catch (e) {
    console.error('i18n: locale', locale, e)
    if (seq === switchSeq) {
      localeResetKey.value++
      trainLoadingReportFail(() => setLocale(locale))
    }
    return i18n.global.locale.value
  }
  if (seq !== switchSeq) return i18n.global.locale.value
  i18n.global.locale.value = locale
  if (typeof document !== 'undefined') document.documentElement.setAttribute('lang', locale)
  try {
    window.localStorage.setItem(STORAGE_KEY, locale)
  } catch {
    /* localStorage 不可用時忽略 */
  }
  return locale
}

/** 讓 Pinia store 也能取用翻譯字串 */
export function t(key, params) {
  return i18n.global.t(key, params || {})
}

export { i18n }
export default i18n
