/**
 * 起訖輸入框的候選：打的字 → 符合的車站與站牌。
 * 車站先列本地找到的（不必等），再補上後端模糊比對的（拼音、簡體、差一兩個字母）；站牌問後端。每次停下來才問，問過的不再問
 */
import { onBeforeUnmount, ref } from 'vue'
import { systemPrefix } from '@/ai/resolve'
import { sortStopGroups, useBusStore } from '@/stores/bus'
import { usePublicStationStore } from '@/stores/publicStation'
import { mergeStops } from '@/utils/busOd'
import { searchable, tooShortForStops } from '@/utils/tripEnd'

/** uses()：{ rail, bus } 要找哪幾種；max：車站最多幾筆 */
export function useEndSearch(uses, max = 6) {
  const stations = usePublicStationStore()
  const bus = useBusStore()
  const rail = ref([])
  const stops = ref([])
  const searching = ref(false)
  /** 站牌太多、後端只回前面幾筆時：{ n: 全部, limit: 回了幾筆 }；沒有就是 null */
  const tooMany = ref(null)
  /** 現在的候選是找哪個字；空字串＝字還不夠，不列清單 */
  const asked = ref('')
  /** 打的字還不夠找站牌（車站照找）：清單上寫一句提示 */
  const few = ref(false)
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
    few.value = false
  }
  function clear() {
    stop()
    rail.value = []
    stops.value = []
    tooMany.value = null
  }
  function search(text) {
    const q = searchable(text)
    const use = uses()
    const short = use.bus && tooShortForStops(text)
    // 只找站牌、字又不夠：沒有要查的，只寫提示
    if (!q || (short && !use.rail)) {
      clear()
      few.value = short && !use.rail
      return
    }
    if (q === asked.value) return
    stop()
    asked.value = q
    few.value = short
    const near = use.rail ? local(q) : []
    rail.value = near
    if (!use.bus || short) stops.value = []
    const my = seq
    searching.value = true
    timer = setTimeout(async () => {
      const [far, hit] = await Promise.all([
        use.rail && near.length < max ? stations.searchRemote(q, max) : [],
        use.bus && !short ? bus.searchStops(q.replace(/\s+/g, '').replace(/臺/g, '台').toLowerCase()).catch(() => null) : null,
        use.rail && stations.ensureLoaded().catch(() => {}),
      ])
      if (my !== seq) return
      // 已經列出來的位置不動，補的接在後面：不會在要點的那一刻換了順序。打字時車站資料還沒載入完的，這時再找一次
      const first = near.length || !use.rail ? near : local(q)
      rail.value = [...first, ...far.map((s) => stations.stationMap.get(s.StationUID)).filter((s) => s && !first.some((x) => x.StationUID === s.StationUID))].slice(0, max)
      stops.value = mergeStops(sortStopGroups(hit?.Groups || []))
      tooMany.value = hit?.Total > hit?.Groups?.length ? { n: hit.Total, limit: hit.Groups.length } : null
      searching.value = false
    }, 250)
  }
  onBeforeUnmount(stop)
  return { rail, stops, tooMany, searching, asked, few, search, clear, stop }
}
