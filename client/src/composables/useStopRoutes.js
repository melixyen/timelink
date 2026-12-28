/**
 * 站牌清單裡名稱、縣市都一樣的站位（在不同位置），補上經過的路線才分得出來：一次 stop/detail，最多問 100 個站牌。
 * load(清單, { all: true })：每一個站位都補（起訖選擇器的快速選單）
 */
import { ref } from 'vue'
import { busName, naturalCmp, useBusStore } from '@/stores/bus'

const MAX_POLES = 100
const MAX_NAMES = 6

export const stopKey = (g) => `${g.Scope}|${g.StationID || g.StopUIDs[0]}`
const looks = (g) => `${g.Scope === 'THB'}|${g.City || g.Scope}|${g.StationName?.Zh_tw}`

export function useStopRoutes() {
  const bus = useBusStore()
  /** 站位鍵 → 經過的路線文字 */
  const routesOf = ref({})
  let seq = 0

  async function load(items, { all = false } = {}) {
    const my = ++seq
    routesOf.value = {}
    const count = new Map()
    for (const g of items) count.set(looks(g), (count.get(looks(g)) || 0) + 1)
    const dup = all ? items : items.filter((g) => count.get(looks(g)) > 1)
    if (!dup.length) return
    // 每個站位輪流各取一個站牌，站牌多的才不會把額度用完、後面的沒有路線可寫
    const owner = new Map()
    for (let i = 0; owner.size < MAX_POLES && dup.some((g) => g.StopUIDs.length > i); i++) {
      for (const g of dup) if (g.StopUIDs[i] && owner.size < MAX_POLES) owner.set(g.StopUIDs[i], stopKey(g))
    }
    try {
      const det = await bus.getStopDetails([...owner.keys()])
      if (my !== seq) return
      const names = {}
      for (const s of det?.Stops || []) {
        const k = owner.get(s.StopUID)
        if (!k) continue
        names[k] = names[k] || new Set()
        for (const r of s.Routes || []) names[k].add(busName(r.RouteName))
      }
      const out = {}
      for (const [k, set] of Object.entries(names)) {
        const list = [...set].filter(Boolean).sort(naturalCmp)
        if (list.length) out[k] = list.slice(0, MAX_NAMES).join('、') + (list.length > MAX_NAMES ? '…' : '')
      }
      routesOf.value = out
    } catch {
      /* 補充資訊，失敗就不顯示 */
    }
  }
  const clear = () => load([])
  return { routesOf, load, clear }
}
