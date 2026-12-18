/**
 * 常用路線與最近查詢：只存在這台裝置的瀏覽器（localStorage），不送到後端
 * 每筆是 { from, to }（車站 uid）；常用最多 12 筆，最近查詢最多 6 筆
 */
import { computed, ref } from 'vue'

const FAV_KEY = 'timelink.favRoutes'
const RECENT_KEY = 'timelink.recentRoutes'
const FAV_MAX = 12
const RECENT_MAX = 6

function load(key) {
  try {
    const list = JSON.parse(localStorage.getItem(key) || '[]')
    return Array.isArray(list) ? list.filter((r) => r && typeof r.from === 'string' && typeof r.to === 'string') : []
  } catch {
    return []
  }
}
function save(key, list) {
  try {
    localStorage.setItem(key, JSON.stringify(list))
  } catch {
    /* 無痕模式或存不下：只在這次開著時有效 */
  }
}

// 全站共用同一份（模組層級），不同元件看到的是同一份清單
const favs = ref(typeof localStorage === 'undefined' ? [] : load(FAV_KEY))
const recents = ref(typeof localStorage === 'undefined' ? [] : load(RECENT_KEY))
const same = (a, b) => a.from === b.from && a.to === b.to

export function useSavedRoutes() {
  /** 最近查詢裡已經是常用的不重複列 */
  const recentOnly = computed(() => recents.value.filter((r) => !favs.value.some((f) => same(f, r))))

  function isFav(from, to) {
    return !!from && !!to && favs.value.some((f) => same(f, { from, to }))
  }
  function toggleFav(from, to) {
    if (!from || !to) return
    const item = { from, to }
    favs.value = isFav(from, to) ? favs.value.filter((f) => !same(f, item)) : [item, ...favs.value].slice(0, FAV_MAX)
    save(FAV_KEY, favs.value)
  }
  /** 查詢完成後記下（同一組起訖站移到最前面） */
  function addRecent(from, to) {
    if (!from || !to || from === to) return
    const item = { from, to }
    recents.value = [item, ...recents.value.filter((r) => !same(r, item))].slice(0, RECENT_MAX)
    save(RECENT_KEY, recents.value)
  }
  function clearRecent() {
    recents.value = []
    save(RECENT_KEY, [])
  }

  return { favs, recents, recentOnly, isFav, toggleFav, addRecent, clearRecent }
}
