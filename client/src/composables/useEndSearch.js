/**
 * 起訖輸入框的候選：打的字 → 符合的車站與站牌。車站在本地找（找不到才問後端，支援拼音），站牌問後端
 */
import { onBeforeUnmount, ref } from 'vue'
import { distance, systemPrefix } from '@/ai/resolve'
import { sortStopGroups, useBusStore } from '@/stores/bus'
import { usePublicStationStore } from '@/stores/publicStation'

/** 同名、彼此很近的站位（馬路兩側、不同業者）只留第一個：選了它，後端會把附近的站牌一起算 */
const SAME_PLACE = 300
function mergeNear(groups) {
  const at = (g) => ({ lat: g.Position.Lat, lon: g.Position.Lon })
  const out = []
  for (const g of groups) {
    const dup = g.Position && out.some((x) => x.Position && x.StationName?.Zh_tw === g.StationName?.Zh_tw && (x.Scope === 'THB') === (g.Scope === 'THB') && distance(at(x), at(g)) <= SAME_PLACE)
    if (!dup) out.push(g)
  }
  return out
}

/** uses()：{ rail, bus } 要找哪幾種；max：各最多幾筆 */
export function useEndSearch(uses, max = 6) {
  const stations = usePublicStationStore()
  const bus = useBusStore()
  const rail = ref([])
  const stops = ref([])
  const searching = ref(false)
  let timer = null
  let seq = 0

  /** 前面寫了系統的（「高鐵台中」）先列那個系統的站，再列站名就是這樣寫的 */
  function local(q) {
    const { codes, rest } = systemPrefix(q)
    const said = rest ? stations.searchLocal(rest, 40).filter((s) => codes.includes(s.System)) : []
    return [...said, ...stations.searchLocal(q, max).filter((s) => !said.some((x) => x.StationUID === s.StationUID))].slice(0, max)
  }
  function stop() {
    clearTimeout(timer)
    seq += 1
    searching.value = false
  }
  function clear() {
    stop()
    rail.value = []
    stops.value = []
  }
  function search(text) {
    stop()
    const q = text.trim()
    const use = uses()
    rail.value = use.rail ? local(q) : []
    if (!q || !use.bus) stops.value = []
    if (!q) return
    const my = seq
    searching.value = true
    timer = setTimeout(async () => {
      const [far, near] = await Promise.all([
        !use.rail || rail.value.length ? null : stations.searchRemote(q, max),
        use.bus ? bus.searchStops(q.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()).catch(() => null) : null,
      ])
      if (my !== seq) return
      if (far) rail.value = far.map((s) => stations.stationMap.get(s.StationUID)).filter(Boolean)
      stops.value = mergeNear(sortStopGroups(near?.Groups || [])).slice(0, 40)
      searching.value = false
    }, 250)
  }
  onBeforeUnmount(stop)
  return { rail, stops, searching, search, clear, stop }
}
