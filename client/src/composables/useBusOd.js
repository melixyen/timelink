/**
 * 公車首頁「起訖」分頁的狀態（BusHome 建一份，傳給 BusOdForm、BusOdResults）：
 * - 網址 #/bus?m=od&from=<端點>&to=<端點>（端點寫法見 utils/busOd.js），只在首頁顯示、起訖分頁時用 replace 同步
 * - 兩端都有才查 public_bus_od/plan（store 快取），轉乘先列 10 個，「看更多」改 limit=30 再查一次
 * - 路線頁「選站模式」點好的站放在 bus.odPick，回到首頁時接手
 */
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { odKey, odParams, parseOdEnd } from '@/utils/busOd'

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
  let seq = 0

  const ready = computed(() => !!(parseOdEnd(from.value) && parseOdEnd(to.value)))

  async function run() {
    const my = ++seq
    error.value = ''
    if (!ready.value) {
      data.value = null
      loading.value = false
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
    } finally {
      if (my === seq) loading.value = false
    }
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

  /** 端點的顯示名稱：選站時記下的 → 查詢結果的站位名（座標法顯示「地圖選點」與站位數） */
  function labelOf(side) {
    const spec = side === 'to' ? to.value : from.value
    const e = parseOdEnd(spec)
    if (!e) return null
    const end = side === 'to' ? data.value?.Destination : data.value?.Origin
    if (e.kind === 'geo') return { kind: 'geo', r: e.r, count: end?.Stations?.length ?? null, label: bus.odLabels[spec] || '' }
    if (bus.odLabels[spec]) return { kind: e.kind, label: bus.odLabels[spec] }
    let name = ''
    if (end?.Stations?.length) {
      const pick = e.kind === 'station'
        ? end.Stations.find((s) => `${s.Scope}:${s.StationID}` === e.key)
        : end.Stations.find((s) => (s.StopUIDs || []).includes(e.stop))
      name = (pick || end.Stations[0]).StationName
    }
    return { kind: e.kind, name, label: '' }
  }

  run()
  return { from, to, limit, data, loading, error, ready, run, setEnd, clearEnd, swap, more, labelOf, syncUrl }
}
