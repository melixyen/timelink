/**
 * 首頁的旅程（#/）：鐵路與公車一起查。條件、結果、排序、路徑勾選都和軌道運輸同一套（stores/search.js 的 setupSearch），多了：
 *   from、to 是起訖代碼（utils/tripEnd.js：車站、站牌、站位、座標），fromText、toText 是顯示的名稱（車站、座標不記，顯示時依語言寫）；沒有代碼時就是要比對的文字
 *   via1～via3 經由站，寫法同起訖（utils/via.js）；有經由站時沒有國道客運幹線可以切
 *   use      選用的交通工具：''（全部）、'rail'、'bus'
 *   r        車站、座標附近多少公尺內的站牌都算
 *   max      最多轉乘幾次（''＝不限）
 *   trunk    長途的國道客運幹線：''（照一般的找）、'coach'（只看國道客運當幹線的）、RouteUID（只看那一條），在結果上切換（components/trip/TrunkSwitch.vue）
 * AI 助理的方案卡片用 look 照同樣的條件查，查到的用 remember 記著：點卡片打開首頁時不必再查一次，列出來的方案也一樣
 * 查詢用 app_trip/trips；只選鐵路、兩端都是車站時和軌道運輸是同一個查詢，直接用 app_trip/journeys。
 * 首班、末班（day）一律用 trips：每種走法各列自己最早、最晚的一班；journeys 是整天的班次照早晚列下去，第一筆以外的不是首末班
 */
import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'
import { waitTurn } from '@/ai/wait'
import { config } from '@/config'
import { t } from '@/i18n'
import { useBusStore } from '@/stores/bus'
import { usePublicStationStore } from '@/stores/publicStation'
import { hasTransport } from '@/stores/transports'
import { setupSearch } from '@/stores/search'
import { OD_RADIUS_DEFAULT, odCodes } from '@/utils/busOd'
import { extraFor, NO_COACH } from '@/utils/extra'
import { viasOf } from '@/utils/via'
import { COACH, isRailEnd, parseEnd, parseUse, tripCodes, trunkAfter, useText } from '@/utils/tripEnd'

/** 這次打開網頁後按「目前位置」得到的座標代碼：只有它寫「目前位置」，重新打開、最近查詢裡的已經不是了 */
const hereCodes = ref([])
/** 記住目前位置：旅程（GEO-…）與公車客運起訖（g:…）兩種寫法是同一個地方；r 是選擇器「目前位置」分頁選的範圍（有沒有寫進代碼都算） */
export const setHere = (lat, lon, r) => (hereCodes.value = [tripCodes.point(lat, lon), tripCodes.point(lat, lon, r), odCodes.point(lat, lon), odCodes.point(lat, lon, r)])
export const pointName = (code) => t(hereCodes.value.includes(code) ? 'bus.od.here' : 'trip.point')

/** 起訖的名稱：車站用目前語言的站名，座標沒有名稱時寫「目前位置」（正在查的）或「選定的位置」，其他用選的時候記下的名稱 */
export function endName(item, side) {
  const code = item[side]
  if (isRailEnd(code)) return usePublicStationStore().stationName(code)
  return item[`${side}Text`] || (parseEnd(code)?.kind === 'geo' ? (item === useTripSearchStore().form ? pointName(code) : t('trip.point')) : code || '')
}

/** 這次查詢真的會用的交通工具（公車沒開放時只有鐵路） */
export function usesOf(form) {
  const use = parseUse(form.use)
  if (!hasTransport('bus')) return { rail: true, bus: false }
  return use
}

const railOnly = (form) => !form.day && !usesOf(form).bus && isRailEnd(form.from) && isRailEnd(form.to) && !viasOf(form).length && form.max === ''
/** 切換到國道客運幹線了沒有；沒選公車、不搭國道客運、有經由站時沒有這回事 */
const trunkOf = (form) => (usesOf(form).bus && !viasOf(form).length && !(form.extra & NO_COACH) && form.trunk) || ''

/** 記著幾次助理查到的結果 */
const KEEP = 8
/** 沒有值的參數不送出去，不算不同 */
const paramsKey = (params) => new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined)).toString()

export const useTripSearchStore = defineStore('tripSearch', () => {
  const kept = new Map()
  /** 送出查詢。options 給 waitTurn（助理按停止時不再等） */
  async function fetchTrips(params, form, options) {
    const query = { ...params, extra: extraFor(params.extra, usesOf(form)) }
    if (railOnly(form)) return api.journeys(query)
    const res = await waitTurn(() => api.trips(query), options)
    for (const e of [res?.data?.From, res?.data?.To, ...(res?.data?.Vias || [])]) if (e?.City) useBusStore().noteCity(e.StationUID, e.City)
    return res
  }
  const store = setupSearch({
    extra: { fromText: '', toText: '', use: '', r: OD_RADIUS_DEFAULT, max: '', trunk: '' },
    ready: (f) => !!(f.from || f.fromText.trim()) && !!(f.to || f.toText.trim()),
    ends(f) {
      if (railOnly(f)) return { from: f.from, to: f.to }
      const use = usesOf(f)
      const out = { use: useText(use) || 'rail,bus' }
      for (const side of ['from', 'to', ...viasOf(f)]) {
        if (f[side]) out[side] = f[side]
        // 車站的名稱後端自己有；座標、文字才要帶
        if (!isRailEnd(f[side])) out[`${side}_text`] = f[`${side}Text`].trim() || undefined
      }
      // 預設的範圍不帶：後端照各車站自己的設定（主要車站找得遠一點）
      if (use.bus && f.r !== OD_RADIUS_DEFAULT) out.r = f.r
      if (f.max !== '') out.max_transfers = f.max
      const trunk = trunkOf(f)
      if (trunk) out.trunk = COACH
      if (trunk && trunk !== COACH) out.trunk_route = trunk
      return out
    },
    journeys: async (params, form) => kept.get(paramsKey(params)) || fetchTrips(params, form),
    /** 兩端都是車站時有完整的鐵路路由清單；含公車的路由沒有清單，補上查出來的（listResults） */
    async routes(form) {
      const rail = usesOf(form).rail && isRailEnd(form.from) && isRailEnd(form.to)
      return rail ? (await api.routes({ from: form.from, to: form.to, extra: extraFor(form.extra, { rail: true }), limit: config.routeListLimit })).data?.routes || [] : []
    },
    listResults: true,
    noEnd: 'trip.error.noEnd',
  })
  const paramsOf = (values) => store.travelerParams({ limit: config.defaultResultLimit, ...values })
  /** 照 values（表單的欄位，旅客模式）查一次，不動畫面上的查詢。scope：打字的起訖、經由站在哪些縣市 { from, to, via1… } */
  const look = (values, scope = {}, options) => fetchTrips({ ...paramsOf(values), ...Object.fromEntries(Object.entries(scope).map(([k, v]) => [`${k}_scope`, v || undefined])) }, values, options)
  function remember(values, res) {
    // 有些資料這次沒查到：打開時再查一次
    if (res.data.Incomplete?.length) return
    const key = paramsKey(paramsOf(values))
    kept.delete(key)
    kept.set(key, res)
    while (kept.size > KEEP) kept.delete(kept.keys().next().value)
  }
  /** 用表單上的條件再查之前：換了起訖、沒選公車或不搭國道客運了，原來切換到的國道客運幹線不一定適用 */
  function settleTrunk() {
    store.form.trunk = trunkAfter(trunkOf(store.form), store.asked.value, store.form)
  }
  /** 結果上面的切換。表單上的起訖已經改了還沒查：清單上的路線是上一次查詢的，不能指定 */
  function setTrunk(value) {
    const { form, asked } = store
    form.trunk = value && trunkAfter(value, asked.value, form) !== value ? COACH : value
    if (value) form.extra &= ~NO_COACH
  }
  function reset() {
    store.reset()
    store.form.trunk = ''
  }
  return { ...store, reset, settleTrunk, setTrunk, uses: computed(() => usesOf(store.form)), look, remember }
})
