import { reactive, watch } from 'vue'
import { defineStore } from 'pinia'

/**
 * 使用者偏好（#/preference 偏好頁）：只存在這台裝置的瀏覽器（localStorage），不送到後端。
 *
 * localStorage 的 timelink.userPreference 存一個 JSON 字串，雙層結構：
 *   第一層＝分類（common 通用、railway 軌道運輸、bus 公車客運），第二層＝各設定項目的 key: value
 *   只存使用者改過（和預設值不同）的項目，例：{"bus":{"showPlates":true}}；改回預設值就把那個 key 拿掉，
 *   整組都是預設值時移除整個 localStorage 項目。所以沒做過任何設定也有完整的預設值
 * 啟動時以 DEFAULTS 為底，只有 localStorage 有值（而且型別正確）的 key 覆蓋記憶體裡的值，其他 key 用預設值；
 * 記憶體裡是 Pinia store（響應式），之後任何改動都連動寫回 localStorage；
 * 需要用的元件呼叫 useUserPreference() 取用，例如 useUserPreference().bus.showPlates。
 *
 * 新增設定項目：在 DEFAULTS 對應分類加 key 與預設值，偏好頁的 ITEMS 加一列。
 * 讀入時以 DEFAULTS 為底合併已存的值（型別不同的值丟掉、用預設值），舊資料缺的新項目自動補上預設值。
 */
export const PREF_STORAGE_KEY = 'timelink.userPreference'

export const PREF_DEFAULTS = Object.freeze({
  common: Object.freeze({}),
  railway: Object.freeze({}),
  bus: Object.freeze({
    /** 檢視車牌：路線站牌表另外打車輛到離站（RealTimeNearStop），顯示車輛實際位置與車牌 */
    showPlates: false,
  }),
})

/** 以 DEFAULTS 為底合併：只收 DEFAULTS 有的分類與項目，有值而且型別一致才覆蓋預設值 */
export function mergePreference(saved) {
  const out = {}
  for (const [cat, items] of Object.entries(PREF_DEFAULTS)) {
    const src = saved && typeof saved[cat] === 'object' && saved[cat] ? saved[cat] : {}
    out[cat] = {}
    for (const [key, def] of Object.entries(items)) {
      out[cat][key] = typeof src[key] === typeof def ? src[key] : def
    }
  }
  return out
}

function readStorage() {
  try {
    return mergePreference(JSON.parse(window.localStorage.getItem(PREF_STORAGE_KEY) || 'null'))
  } catch {
    return mergePreference(null) // localStorage 不可用或內容壞掉：用預設值
  }
}

/** 只留和預設值不同的項目（沒有項目的分類不寫）；全部是預設值時回傳 null */
export function diffPreference(value) {
  const out = {}
  for (const [cat, items] of Object.entries(PREF_DEFAULTS)) {
    for (const [key, def] of Object.entries(items)) {
      const v = value?.[cat]?.[key]
      if (v === undefined || v === def) continue
      if (!out[cat]) out[cat] = {}
      out[cat][key] = v
    }
  }
  return Object.keys(out).length ? out : null
}

function writeStorage(value) {
  try {
    const changed = diffPreference(value)
    if (changed) window.localStorage.setItem(PREF_STORAGE_KEY, JSON.stringify(changed))
    else window.localStorage.removeItem(PREF_STORAGE_KEY)
  } catch {
    /* localStorage 不可用（無痕模式額度等）時只留在記憶體 */
  }
}

export const useUserPreference = defineStore('userPreference', () => {
  const init = typeof window === 'undefined' ? mergePreference(null) : readStorage()
  const common = reactive(init.common)
  const railway = reactive(init.railway)
  const bus = reactive(init.bus)

  /** 目前整組的純物件（給偏好頁做草稿、或寫回 localStorage） */
  function snapshot() {
    return JSON.parse(JSON.stringify({ common, railway, bus }))
  }

  /** 一次套用整組（偏好頁按儲存）；未知的分類與項目忽略 */
  function apply(next) {
    const merged = mergePreference(next)
    Object.assign(common, merged.common)
    Object.assign(railway, merged.railway)
    Object.assign(bus, merged.bus)
  }

  // 任何改動連動寫回 localStorage
  watch(
    () => snapshot(),
    (v) => writeStorage(v),
    { deep: true },
  )

  return { common, railway, bus, snapshot, apply }
})

export default useUserPreference
