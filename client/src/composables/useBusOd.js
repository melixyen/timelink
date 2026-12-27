/**
 * 公車首頁「起訖」分頁的狀態（BusHome 建一份，傳給 BusOdForm、BusOdResults）：
 * - 欄位（from、to）和查的那一組（asked）分開：按「尋找」才查 public_bus_od/plan（store 快取）並寫進網址，改欄位不查、也不動畫面上的結果
 * - 網址 #/bus?m=od&from=<端點>&to=<端點>（端點寫法見 utils/busOd.js）是查的那一組；從外部換了網址（分享連結、上一頁、AI 助理）才蓋掉欄位，
 *   兩端都有就直接查。開關地圖、進出路線頁時網址的起訖沒變，選到一半的欄位留著
 * - 手機第一次按「尋找」多寫一筆瀏覽紀錄（同旅程、軌道運輸）：返回鍵回到填好的表單，下一頁再看到結果；之後改條件都只取代這一筆
 * - 轉乘先列 10 個，「看更多」改 limit=30 再查一次
 * - 路線頁「選站模式」點好的站放在 bus.odPick，回到首頁時接手
 */
import { computed, reactive, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { i18n } from '@/i18n'
import { busName, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { odKey, odParams, parseOdEnd } from '@/utils/busOd'
import { placeCode } from '@/utils/tripEnd'
import { pointName } from '@/stores/tripSearch'

export const OD_LIMIT = 10
export const OD_LIMIT_MORE = 30

export function useBusOd() {
  const route = useRoute()
  const router = useRouter()
  const bus = useBusStore()

  /** 欄位裡選好的端點；去別頁再回來時還在 */
  const from = ref(bus.home.od.from)
  const to = ref(bus.home.od.to)
  /** 按「尋找」時的那一組 { from, to }；還沒查過是 null */
  const asked = shallowRef(null)
  /** 查過以後又打開來改（手機收成一列用） */
  const editing = ref(false)
  /** 網址上的起訖（自己寫的，或已經接手的） */
  let inUrl = { from: '', to: '' }
  const limit = ref(OD_LIMIT)
  const data = shallowRef(null)
  /** data 是哪一組的：換一組查時，新的結果回來前 data 還是上一組的 */
  let dataOf = null
  const loading = ref(false)
  const error = ref('')
  /** 正在問站名的端點（askName） */
  const asking = reactive(new Set())
  let seq = 0

  const ready = computed(() => !!(from.value && to.value))

  /** 查 asked 那一組（「尋找」、「看更多」、重試） */
  async function run() {
    const q = asked.value
    if (!q) return
    const my = ++seq
    error.value = ''
    const key = odKey(q.from, q.to, limit.value)
    try {
      let d = bus.peekOdPlan(key)
      if (!d) {
        loading.value = true
        d = await bus.getOdPlan(key, odParams(q.from, q.to, limit.value))
        if (my !== seq) return
      }
      dataOf = q
      data.value = d
    } catch (e) {
      if (my !== seq) return
      data.value = null
      error.value = apiErrorText(e)
      askName(q.from)
      askName(q.to)
    }
    loading.value = false
  }

  function ask(f, t) {
    asked.value = { from: f, to: t }
    editing.value = false
    limit.value = OD_LIMIT
    return run()
  }

  /** 按「尋找」。step：表單和結果各是一筆瀏覽紀錄（手機） */
  function submit(step = false) {
    if (!ready.value) return
    const first = step && !(inUrl.from && inUrl.to)
    ask(from.value, to.value)
    inUrl = { from: from.value, to: to.value }
    router[first ? 'push' : 'replace']({ path: '/bus', query: { ...route.query, m: 'od', ...inUrl } })
  }

  /** 網址的起訖換了：兩端都有就查那一組；少了一端是還沒查的那一筆，收掉結果、欄位留著（網址寫的那一端和欄位不同時才照網址） */
  function adopt() {
    if (route.params.id || route.query.m !== 'od') return
    const end = (v) => (parseOdEnd(v) ? String(v) : '')
    const next = { from: end(route.query.from), to: end(route.query.to) }
    if (next.from === inUrl.from && next.to === inUrl.to) return
    inUrl = next
    const same = (!next.from || next.from === from.value) && (!next.to || next.to === to.value)
    if (!same || (next.from && next.to)) [from.value, to.value] = [next.from, next.to]
    if (next.from && next.to) {
      ask(next.from, next.to)
      return
    }
    seq++
    asked.value = null
    loading.value = false
    error.value = ''
    if (!same) askName(next.from || next.to)
  }

  /** 沒有查詢結果可以對照站名（只選了一端就重新整理、查詢失敗）：另外問 */
  async function askName(spec) {
    const e = parseOdEnd(spec)
    if (!e || e.kind === 'geo' || bus.odLabels[spec]) return
    asking.add(spec)
    const d = await (e.kind === 'station' ? bus.getStationBy(e.scope, e.station) : bus.getStation(e.stop)).catch(() => null)
    const s = d?.Stops?.find((x) => x.StopUID === e.stop) || d?.Stops?.[0]
    if (s) {
      bus.noteCity(placeCode(e), s.City)
      bus.odLabels[spec] = bus.odLabels[spec] || busName(s.StopName)
    }
    asking.delete(spec)
  }

  /** 在欄位裡選好、清掉（spec 是空字串） */
  function setEnd(side, spec, label) {
    if (label) bus.odLabels[spec] = label
    if (side === 'to') to.value = spec
    else from.value = spec
    editing.value = true
  }
  /** 結果上方的「‹」：回到填好的表單，同旅程、軌道運輸。前一筆紀錄就是表單時退回去（和返回鍵一樣），不是（分享連結直接打開的）才取代現在這一筆 */
  function back() {
    const at = window.history.state?.back
    const prev = at && router.resolve(at)
    if (prev?.path === '/bus' && prev.query.m === 'od' && !prev.query.map && !(prev.query.from && prev.query.to)) return router.back()
    const { from: _from, to: _to, ...query } = route.query
    return router.replace({ path: '/bus', query })
  }
  /** 「收起」：有一端還沒選好時回到查的那一組，下次打開才是完整的 */
  function fold() {
    if (!ready.value) [from.value, to.value] = [asked.value.from, asked.value.to]
    editing.value = false
  }
  function more() {
    limit.value = OD_LIMIT_MORE
    run()
  }

  /** 端點在查詢結果裡的站位（座標、不是這次結果的沒有） */
  function stationOf(spec) {
    const e = parseOdEnd(spec)
    if (!data.value || !e || e.kind === 'geo') return null
    const list = (spec === dataOf.from ? data.value.Origin : spec === dataOf.to ? data.value.Destination : null)?.Stations || []
    return list.find((s) => (e.kind === 'station' ? `${s.Scope}:${s.StationID}` === e.key : (s.StopUIDs || []).includes(e.stop))) || list[0] || null
  }
  // 選好的欄位要寫站牌所在的縣市：從網址打開的，查詢結果裡才有
  watch(data, () => {
    for (const spec of data.value ? [dataOf.from, dataOf.to] : []) {
      const s = stationOf(spec)
      if (s?.City) bus.noteCity(placeCode(parseOdEnd(spec)), s.City)
    }
  })

  /** 端點的顯示名稱：選站時記下的 → 查詢結果的站位名；還在查時是空字串，查不到時寫「站牌」 */
  function labelOf(spec) {
    const e = parseOdEnd(spec)
    if (!e) return null
    if (e.kind === 'geo') return bus.odLabels[spec] || pointName(spec)
    return bus.odLabels[spec] || busName(stationOf(spec)?.StationName) || (loading.value || asking.has(spec) ? '' : i18n.global.t('trip.plate.stop'))
  }
  /** 欄位裡的那一端叫什麼 */
  const nameOf = (side) => labelOf(side === 'to' ? to.value : from.value)
  /** 查的那一組叫什麼（結果的標題） */
  const askedName = (side) => labelOf(asked.value?.[side])
  /** 網址要寫的起訖（換分頁時由 BusHome 寫） */
  const urlEnd = (side) => inUrl[side]

  // 還沒查的不在網址上：記在 store，AI 助理也從這裡知道欄位裡選了什麼
  watch([from, to], () => (bus.home.od = { from: from.value, to: to.value }), { immediate: true })

  adopt()
  watch(() => [route.query.from, route.query.to, route.params.id, route.query.m], adopt)
  // 路線頁選站模式點好的站
  watch(
    () => [bus.odPick, route.params.id],
    ([p, id]) => {
      if (!p || id) return
      bus.odPick = null
      setEnd(p.side, p.spec, p.label)
    },
    { immediate: true },
  )
  return { from, to, asked, editing, limit, data, loading, error, ready, run, submit, setEnd, back, fold, more, nameOf, askedName, urlEnd }
}
