/**
 * 公車首頁「起訖」分頁的狀態（BusHome 建一份，傳給 BusOdForm、BusOdResults）：
 * - 網址 #/bus?m=od&from=<端點>&to=<端點>（端點寫法見 utils/busOd.js），只在首頁顯示、起訖分頁時用 replace 同步
 * - 兩端都有才查 public_bus_od/plan（store 快取），轉乘先列 10 個，「看更多」改 limit=30 再查一次
 * - 路線頁「選站模式」點好的站放在 bus.odPick，回到首頁時接手
 */
import { computed, reactive, ref, watch } from 'vue'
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

  const from = ref(parseOdEnd(route.query.from) ? String(route.query.from) : '')
  const to = ref(parseOdEnd(route.query.to) ? String(route.query.to) : '')
  const limit = ref(OD_LIMIT)
  const data = ref(null)
  const loading = ref(false)
  const error = ref('')
  /** 正在問站名的端點（askName） */
  const asking = reactive(new Set())
  let seq = 0

  const ready = computed(() => !!(parseOdEnd(from.value) && parseOdEnd(to.value)))

  async function run() {
    const my = ++seq
    error.value = ''
    if (!ready.value) {
      data.value = null
      loading.value = false
      askName(from.value || to.value)
      return
    }
    const key = odKey(from.value, to.value, limit.value)
    const cached = bus.peekOdPlan(key)
    if (cached) {
      data.value = cached
      loading.value = false
      return
    }
    loading.value = true
    try {
      const d = await bus.getOdPlan(key, odParams(from.value, to.value, limit.value))
      if (my !== seq) return
      data.value = d
    } catch (e) {
      if (my !== seq) return
      data.value = null
      error.value = apiErrorText(e)
      askName(from.value)
      askName(to.value)
    } finally {
      if (my === seq) loading.value = false
    }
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

  function syncUrl() {
    // 只看網址：從路線頁回來的那一刻 isActive（首頁顯示中）可能還沒更新
    if (route.params.id || route.query.m !== 'od') return
    const query = { ...route.query }
    for (const [k, v] of [['from', from.value], ['to', to.value]]) {
      if (v) query[k] = v
      else delete query[k]
    }
    if ((route.query.from || '') === (query.from || '') && (route.query.to || '') === (query.to || '')) return
    router.replace({ path: '/bus', query })
  }

  watch([from, to], () => {
    limit.value = OD_LIMIT
    syncUrl()
    run()
  })
  // 從外部改網址（上一頁、分享連結）
  watch(
    () => [route.query.from, route.query.to, route.params.id, route.query.m],
    ([f, t, id, m]) => {
      if (id || m !== 'od') return
      const nf = parseOdEnd(f) ? String(f) : ''
      const nt = parseOdEnd(t) ? String(t) : ''
      if (nf !== from.value) from.value = nf
      if (nt !== to.value) to.value = nt
    },
  )
  // 路線頁選站模式點好的站
  watch(
    () => [bus.odPick, route.params.id],
    ([p, id]) => {
      if (!p || id) return
      bus.odPick = null
      if (p.label) bus.odLabels[p.spec] = p.label
      if (p.side === 'to') to.value = p.spec
      else from.value = p.spec
    },
    { immediate: true },
  )

  function setEnd(side, spec, label) {
    if (label) bus.odLabels[spec] = label
    if (side === 'to') to.value = spec
    else from.value = spec
  }
  function clearEnd(side) {
    if (side === 'to') to.value = ''
    else from.value = ''
  }
  function swap() {
    const a = from.value
    from.value = to.value
    to.value = a
  }
  function more() {
    limit.value = OD_LIMIT_MORE
    run()
  }

  /** 端點在查詢結果裡的站位（座標沒有） */
  function stationOf(side) {
    const e = parseOdEnd(side === 'to' ? to.value : from.value)
    const list = (side === 'to' ? data.value?.Destination : data.value?.Origin)?.Stations || []
    if (!e || e.kind === 'geo') return null
    return list.find((s) => (e.kind === 'station' ? `${s.Scope}:${s.StationID}` === e.key : (s.StopUIDs || []).includes(e.stop))) || list[0] || null
  }
  // 選好的欄位要寫站牌所在的縣市：從網址打開的，查詢結果裡才有
  watch(data, () => {
    for (const side of ['from', 'to']) {
      const s = stationOf(side)
      if (s?.City) bus.noteCity(placeCode(parseOdEnd(side === 'to' ? to.value : from.value)), s.City)
    }
  })

  /** 端點的顯示名稱：選站時記下的 → 查詢結果的站位名；還在查時是空字串，查不到時寫「站牌」 */
  function nameOf(side) {
    const spec = side === 'to' ? to.value : from.value
    const e = parseOdEnd(spec)
    if (!e) return null
    if (e.kind === 'geo') return bus.odLabels[spec] || pointName(spec)
    return bus.odLabels[spec] || busName(stationOf(side)?.StationName) || (loading.value || asking.has(spec) ? '' : i18n.global.t('trip.plate.stop'))
  }

  run()
  return { from, to, limit, data, loading, error, ready, run, setEnd, clearEnd, swap, more, nameOf, syncUrl }
}
