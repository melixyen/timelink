/**
 * 首頁的旅程（#/）給查詢頁的設定（見 useSearchPage.js）。
 * 網址和軌道運輸同一套（m a b w time by startTime endTime r noe noh card train），原本的首頁網址照樣能用；多了：
 *   a、b     起訖代碼（utils/tripEnd.js），車站寫法和原本一樣
 *   ta、tb   起訖的文字：沒有 a、b 時是要比對的字，有的話是站牌、座標顯示的名稱
 *   use      rail｜bus：只用其中一種交通工具時才寫
 *   rad、mt  站牌範圍（公尺）、最多轉乘，不是預設值時才寫
 */
import TripMapPicker from '@/components/trip/TripMapPicker.vue'
import TripSearchForm from '@/components/trip/TripSearchForm.vue'
import { t } from '@/i18n'
import { createSaved } from '@/composables/useSavedRoutes'
import { usePublicStationStore } from '@/stores/publicStation'
import { useTripSearchStore } from '@/stores/tripSearch'
import { OD_RADIUS_DEFAULT } from '@/utils/busOd'
import { hasMapsKey } from '@/utils/googleMaps'
import { isRailEnd, parseEnd, parseUse, useText } from '@/utils/tripEnd'

const saved = createSaved('timelink.favTrips', 'timelink.recentTrips', { favs: 'timelink.favRoutes', recents: 'timelink.recentRoutes' })
const str = (v) => (v === undefined || v === null ? '' : String(Array.isArray(v) ? v[0] : v))

/** 起訖的名稱：車站用目前語言的站名，座標沒有名稱時寫「選定的位置」，其他用選的時候記下的名稱 */
export function endName(item, side) {
  const code = item[side]
  if (isRailEnd(code)) return usePublicStationStore().stationName(code)
  return item[`${side}Text`] || (parseEnd(code)?.kind === 'geo' ? t('trip.point') : code || '')
}

export const tripPage = {
  path: '/',
  name: 'home',
  titleKey: 'trip.home.title',
  leadKey: 'trip.home.lead',
  pickHintKey: 'trip.pickHint',
  store: useTripSearchStore,
  saved: () => saved,
  form: TripSearchForm,
  endKey: 'trip',
  setEnd(form, side, code, text = '') {
    form[side] = code
    form[`${side}Text`] = text
  },
  mapPicker: hasMapsKey() ? TripMapPicker : null,
  query: (form) => ({
    ta: isRailEnd(form.from) ? undefined : form.fromText || undefined,
    tb: isRailEnd(form.to) ? undefined : form.toText || undefined,
    use: form.use || undefined,
    rad: form.r !== OD_RADIUS_DEFAULT ? String(form.r) : undefined,
    mt: form.max !== '' ? form.max : undefined,
  }),
  read(q) {
    const out = {}
    for (const [side, code, text] of [['from', 'a', 'ta'], ['to', 'b', 'tb']]) {
      out[side] = parseEnd(str(q[code])) ? str(q[code]) : ''
      out[`${side}Text`] = isRailEnd(out[side]) ? '' : str(q[text])
      if (!out[side] && !out[`${side}Text`]) return null
    }
    const r = Number(str(q.rad))
    return { ...out, use: useText(parseUse(str(q.use))), r: r >= 1 && r <= 1000 ? Math.round(r) : OD_RADIUS_DEFAULT, max: /^\d$/.test(str(q.mt)) ? str(q.mt) : '' }
  },
  saveItem: (f) => ({ from: f.from || '', to: f.to || '', fromText: isRailEnd(f.from) ? '' : f.fromText || '', toText: isRailEnd(f.to) ? '' : f.toText || '' }),
  endName,
  emptyText(t) {
    const { data, form } = useTripSearchStore()
    const why = data?.Reason && data.Reason !== 'noPlan' ? data.Reason : 'noPlan'
    return t(`trip.none.${why}`, { name: endName(form, data?.Missing || 'to') })
  },
}
