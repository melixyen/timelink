/**
 * 常用路線與最近查詢：只存在這台裝置的瀏覽器（localStorage），不送到後端
 * 每筆是 { from, to }（車站 uid），首頁的旅程另外有 fromText、toText（名稱或自己打的字）；兩者都有經由站（utils/via.js，經由不同的是不同筆）。常用最多 12 筆，最近查詢最多 6 筆
 */
import { computed, ref } from 'vue'
import { VIAS, viasOf } from '@/utils/via'

const FAV_MAX = 12
const RECENT_MAX = 6

function load(key) {
  try {
    const list = JSON.parse(localStorage.getItem(key) || 'null')
    return Array.isArray(list) ? list.filter((r) => r && typeof r.from === 'string' && typeof r.to === 'string') : null
  } catch {
    return null
  }
}
function save(key, list) {
  try {
    localStorage.setItem(key, JSON.stringify(list))
  } catch {
    /* 無痕模式或存不下：只在這次開著時有效 */
  }
}

const FIELDS = ['from', 'to', ...VIAS]
/** 有代碼的端點只比代碼（名稱會跟著語言變），只有文字的才比文字 */
const same = (a, b) =>
  FIELDS.every((k) => (a[k] || '') === (b[k] || '') && (a[k] || (a[`${k}Text`] || '') === (b[`${k}Text`] || '')))
const filled = (r) => !!(r.from || r.fromText) && !!(r.to || r.toText)

/**
 * 一組常用與最近查詢，全站共用同一份（模組層級），不同元件看到的是同一份清單。
 * seed：第一次用、這台裝置還沒有清單時的內容（首頁從軌道運輸的常用路線帶過來）
 */
export function createSaved(favKey, recentKey, seed = {}) {
  const stored = typeof localStorage !== 'undefined'
  const favs = ref((stored && load(favKey)) || (stored && seed.favs && load(seed.favs)) || [])
  const recents = ref((stored && load(recentKey)) || (stored && seed.recents && load(seed.recents)) || [])
  /** 最近查詢裡已經是常用的不重複列 */
  const recentOnly = computed(() => recents.value.filter((r) => !favs.value.some((f) => same(f, r))))

  const isFav = (item) => filled(item) && favs.value.some((f) => same(f, item))
  function toggleFav(item) {
    if (!filled(item)) return
    favs.value = isFav(item) ? favs.value.filter((f) => !same(f, item)) : [item, ...favs.value].slice(0, FAV_MAX)
    save(favKey, favs.value)
  }
  /** 查詢完成後記下（同一組起訖站移到最前面） */
  function addRecent(item) {
    if (!filled(item) || (item.from && item.from === item.to && !viasOf(item).length)) return
    recents.value = [item, ...recents.value.filter((r) => !same(r, item))].slice(0, RECENT_MAX)
    save(recentKey, recents.value)
  }
  function clearRecent() {
    recents.value = []
    save(recentKey, [])
  }
  return { favs, recents, recentOnly, isFav, toggleFav, addRecent, clearRecent }
}

const rail = createSaved('timelink.favRoutes', 'timelink.recentRoutes')
export const useSavedRoutes = () => rail
