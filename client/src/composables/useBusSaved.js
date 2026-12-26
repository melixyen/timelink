/**
 * 公車收藏與最近看過（比照鐵路的 useSavedRoutes）：只存在這台裝置的瀏覽器（localStorage），不送到後端。
 * 路線與站位分開存；每筆存名稱與起訖（或站牌數），首頁列出來時不用再打 API。
 *   路線 { id: RouteUID, scope, name: {Zh_tw, En}, from: {Zh_tw, En}|null, to: {Zh_tw, En}|null }
 *   站位 { id: 範圍|StationID（沒有 StationID 時 範圍|StopUID）, stop: 進站牌頁用的 StopUID, scope, city: 所在縣市（以前存的沒有）, name: {Zh_tw, En}, n: 站牌數 }
 * 收藏每種最多 20 筆、最近看過每種最多 8 筆（看過的移到最前面）
 */
import { computed, ref } from 'vue'

const KEYS = {
  route: { fav: 'timelink.bus.favRoutes', recent: 'timelink.bus.recentRoutes' },
  stop: { fav: 'timelink.bus.favStops', recent: 'timelink.bus.recentStops' },
}
export const BUS_FAV_MAX = 20
export const BUS_RECENT_MAX = 8

function load(key) {
  if (typeof localStorage === 'undefined') return []
  try {
    const list = JSON.parse(localStorage.getItem(key) || '[]')
    return Array.isArray(list) ? list.filter((x) => x && typeof x.id === 'string' && x.id) : []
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

// 全站共用同一份（模組層級）
const lists = {
  route: { fav: ref(load(KEYS.route.fav)), recent: ref(load(KEYS.route.recent)) },
  stop: { fav: ref(load(KEYS.stop.fav)), recent: ref(load(KEYS.stop.recent)) },
}

/** 站位鍵：範圍＋StationID；沒有 StationID 的站牌用 StopUID */
export function busStationKey(scope, stationId, stopUid) {
  return `${scope}|${stationId || stopUid}`
}

export function useBusSaved() {
  const favs = (kind) => lists[kind].fav.value
  /** 最近看過裡已經收藏的不重複列 */
  const recentOnly = (kind) => lists[kind].recent.value.filter((r) => !lists[kind].fav.value.some((f) => f.id === r.id))
  const counts = computed(() => ({
    route: lists.route.fav.value.length + lists.route.recent.value.length,
    stop: lists.stop.fav.value.length + lists.stop.recent.value.length,
  }))

  function isFav(kind, id) {
    return !!id && lists[kind].fav.value.some((f) => f.id === id)
  }
  function toggleFav(kind, item) {
    if (!item?.id) return
    const l = lists[kind].fav
    l.value = isFav(kind, item.id) ? l.value.filter((f) => f.id !== item.id) : [item, ...l.value].slice(0, BUS_FAV_MAX)
    save(KEYS[kind].fav, l.value)
  }
  /** 看過一次：移到最前面；已收藏的同時更新收藏裡的名稱與起訖（資料更新後名字可能變） */
  function addRecent(kind, item) {
    if (!item?.id) return
    const r = lists[kind].recent
    r.value = [item, ...r.value.filter((x) => x.id !== item.id)].slice(0, BUS_RECENT_MAX)
    save(KEYS[kind].recent, r.value)
    const f = lists[kind].fav
    const i = f.value.findIndex((x) => x.id === item.id)
    if (i >= 0 && JSON.stringify(f.value[i]) !== JSON.stringify(item)) {
      f.value = f.value.map((x, j) => (j === i ? item : x))
      save(KEYS[kind].fav, f.value)
    }
  }
  /** 移除（收藏與最近看過都拿掉）：路線或站牌已經找不到時用；match(x) 為真的都移除 */
  function remove(kind, match) {
    for (const which of ['fav', 'recent']) {
      const l = lists[kind][which]
      const next = l.value.filter((x) => !match(x))
      if (next.length !== l.value.length) {
        l.value = next
        save(KEYS[kind][which], next)
      }
    }
  }
  function has(kind, match) {
    return lists[kind].fav.value.some(match) || lists[kind].recent.value.some(match)
  }
  function clearRecent(kind) {
    lists[kind].recent.value = []
    save(KEYS[kind].recent, [])
  }

  return { favs, recentOnly, counts, isFav, toggleFav, addRecent, remove, has, clearRecent }
}
