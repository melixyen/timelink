/**
 * 首頁的旅程（#/）給查詢頁的設定（見 useSearchPage.js）。
 * 網址和軌道運輸同一套（m a b w time by startTime endTime r noe noh card train），原本的首頁網址照樣能用；多了：
 *   a、b     起訖代碼（utils/tripEnd.js），車站寫法和原本一樣
 *   ta、tb   起訖的文字：沒有 a、b 時是要比對的字，有的話是站牌、座標顯示的名稱
 *   v1～v3、tv1～tv3  經由站的代碼、文字（utils/via.js），規則同起訖；軌道運輸只有 v1～v3
 *   use      rail｜bus：只用其中一種交通工具時才寫
 *   rad、mt  站牌範圍（公尺）、最多轉乘，不是預設值時才寫
 *   tk       切換到國道客運幹線時才寫：coach（每一條都看）或那一條的 RouteUID
 *   noc      1：不搭國道客運（這時沒有 tk）
 *   j、on    分享連結指定的方案與日期（utils/shareTrip.js），打開後換成 card；軌道運輸也有
 *   day      first｜last：列 w 那個營運日（04:00 起算）的首班、末班，不寫 time、by。表單上沒有選的地方，由 AI 助理打開
 */
import TripMapPicker from '@/components/trip/TripMapPicker.vue'
import TripSearchForm from '@/components/trip/TripSearchForm.vue'
import TrunkSwitch from '@/components/trip/TrunkSwitch.vue'
import { createSaved } from '@/composables/useSavedRoutes'
import { endName, useTripSearchStore, usesOf } from '@/stores/tripSearch'
import { OD_RADIUS_DEFAULT } from '@/utils/busOd'
import { hasMap } from '@/maps'
import { parseDay } from '@/utils/serviceDay'
import { packVias, readVias, viaQuery } from '@/utils/via'
import { endQuery, isRailEnd, parseEnd, parseTrunk, parseUse, useText } from '@/utils/tripEnd'

const saved = createSaved('timelink.favTrips', 'timelink.recentTrips', { favs: 'timelink.favRoutes', recents: 'timelink.recentRoutes' })
const str = (v) => (v === undefined || v === null ? '' : String(Array.isArray(v) ? v[0] : v))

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
  /** 結果上面的切換；換了條件再查時先整理（換了起訖就不留著原來的幹線） */
  resultSwitch: TrunkSwitch,
  settle: () => useTripSearchStore().settleTrunk(),
  uses: usesOf,
  mapPicker: hasMap() ? TripMapPicker : null,
  query: (form) => ({ ...endQuery(form), ...viaQuery(form, true) }),
  read(q) {
    const place = (code, text) => ({ code: parseEnd(code) ? code : '', text: isRailEnd(code) ? '' : text })
    const [a, b] = [place(str(q.a), str(q.ta)), place(str(q.b), str(q.tb))]
    if (!(a.code || a.text) || !(b.code || b.text)) return null
    const out = { from: a.code, fromText: a.text, to: b.code, toText: b.text, ...readVias(q, place) }
    const r = Number(str(q.rad))
    const use = parseUse(str(q.use))
    return { ...out, day: str(q.m) === 'research' ? '' : parseDay(str(q.day)), use: useText(use), trunk: use.bus && q.noc !== '1' ? parseTrunk(str(q.tk)) : '', r: r >= 1 && r <= 1000 ? Math.round(r) : OD_RADIUS_DEFAULT, max: /^\d$/.test(str(q.mt)) ? str(q.mt) : '' }
  },
  saveItem: (f) => ({ from: f.from || '', to: f.to || '', fromText: isRailEnd(f.from) ? '' : f.fromText || '', toText: isRailEnd(f.to) ? '' : f.toText || '', ...packVias(f) }),
  endName,
  emptyText(t) {
    const { data, form } = useTripSearchStore()
    const why = data?.Reason && data.Reason !== 'noPlan' ? data.Reason : form.trunk ? 'coach' : 'noPlan'
    return t(`trip.none.${why}`, { name: endName(form, data?.Missing || 'to') })
  },
}
