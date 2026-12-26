/**
 * 起訖輸入框的候選：打的字 → 符合的車站與站牌。
 * 車站先列本地找到的（不必等），再補上後端模糊比對的（拼音、簡體、差一兩個字母）；站牌問後端。每次停下來才問，問過的不再問
 */
import { onBeforeUnmount, ref } from 'vue'
import { distance, systemPrefix } from '@/ai/resolve'
import { sortStopGroups, useBusStore } from '@/stores/bus'
import { usePublicStationStore } from '@/stores/publicStation'
import { searchable } from '@/utils/tripEnd'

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

/** uses()：{ rail, bus } 要找哪幾種；max：車站最多幾筆 */
export function useEndSearch(uses, max = 6) {
  const stations = usePublicStationStore()
  const bus = useBusStore()
  const rail = ref([])
  const stops = ref([])
  const searching = ref(false)
  /** 現在的候選是找哪個字；空字串＝字還不夠，不列清單 */
  const asked = ref('')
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
    asked.value = ''
  }
  function clear() {
    stop()
    rail.value = []
    stops.value = []
  }
  function search(text) {
    const q = searchable(text)
    if (!q) return clear()
    if (q === asked.value) return
    stop()
    asked.value = q
    const use = uses()
    const near = use.rail ? local(q) : []
    rail.value = near
    if (!use.bus) stops.value = []
    const my = seq
    searching.value = true
    timer = setTimeout(async () => {
      const [far, hit] = await Promise.all([
        use.rail && near.length < max ? stations.searchRemote(q, max) : [],
        use.bus ? bus.searchStops(q.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()).catch(() => null) : null,
        use.rail && stations.ensureLoaded().catch(() => {}),
      ])
      if (my !== seq) return
      // 已經列出來的位置不動，補的接在後面：不會在要點的那一刻換了順序。打字時車站資料還沒載入完的，這時再找一次
      const first = near.length || !use.rail ? near : local(q)
      rail.value = [...first, ...far.map((s) => stations.stationMap.get(s.StationUID)).filter((s) => s && !first.some((x) => x.StationUID === s.StationUID))].slice(0, max)
      stops.value = mergeNear(sortStopGroups(hit?.Groups || [])).slice(0, 40)
      searching.value = false
    }, 250)
  }
  onBeforeUnmount(stop)
  return { rail, stops, searching, asked, search, clear, stop }
}
