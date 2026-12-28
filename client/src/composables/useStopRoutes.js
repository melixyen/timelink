/**
 * 站牌清單裡名稱、縣市都一樣的站位（在不同位置），補上經過的路線才分得出來：一次 stop/detail，最多問 100 個站牌。
 * load(清單, { all: true })：每一個站位都補（起訖選擇器的快速選單）
 *   打字時清單一直換：等字停下來（wait 毫秒，預設 0＝馬上）才問；問過的站牌記在這裡（整個網頁共用），只問還沒問過的；
 *   問到一半清單又換了，舊的結果不寫上去（同一支請求可能有別處在等，不中斷它）
 */
import { ref } from 'vue'
import { busName, naturalCmp, useBusStore } from '@/stores/bus'

const MAX_POLES = 100
const MAX_NAMES = 6
/** 記住多少個站牌的路線（超過時丟掉最早記的） */
const MAX_CACHE = 2000

export const stopKey = (g) => `${g.Scope}|${g.StationID || g.StopUIDs[0]}`
const looks = (g) => `${g.Scope === 'THB'}|${g.City || g.Scope}|${g.StationName?.Zh_tw}`

/** StopUID → 經過的路線名稱（陣列；問過、沒有路線的是空陣列） */
const known = new Map()
function remember(uid, names) {
  if (known.has(uid)) known.delete(uid)
  known.set(uid, names)
  while (known.size > MAX_CACHE) known.delete(known.keys().next().value)
}

export function useStopRoutes() {
  const bus = useBusStore()
  /** 站位鍵 → 經過的路線文字 */
  const routesOf = ref({})
  let seq = 0
  let timer = null

  /** 站位 → 要看哪些站牌：每個站位輪流各取一個，站牌多的才不會把額度用完、後面的沒有路線可寫 */
  function polesOf(dup) {
    const owner = new Map()
    for (let i = 0; owner.size < MAX_POLES && dup.some((g) => g.StopUIDs.length > i); i++) {
      for (const g of dup) if (g.StopUIDs[i] && owner.size < MAX_POLES) owner.set(g.StopUIDs[i], stopKey(g))
    }
    return owner
  }
  function write(owner) {
    const names = {}
    for (const [uid, k] of owner) {
      for (const n of known.get(uid) || []) (names[k] ||= new Set()).add(n)
    }
    const out = {}
    for (const [k, set] of Object.entries(names)) {
      const list = [...set].filter(Boolean).sort(naturalCmp)
      if (list.length) out[k] = list.slice(0, MAX_NAMES).join('、') + (list.length > MAX_NAMES ? '…' : '')
    }
    return out
  }

  async function run(my, owner) {
    const ask = [...owner.keys()].filter((uid) => !known.has(uid))
    if (ask.length) {
      try {
        const det = await bus.getStopDetails(ask)
        const got = new Map()
        for (const s of det?.Stops || []) {
          const list = got.get(s.StopUID) || []
          for (const r of s.Routes || []) list.push(busName(r.RouteName))
          got.set(s.StopUID, list)
        }
        // 問了沒有回來的站牌也記成沒有路線，不再問
        for (const uid of ask) remember(uid, got.get(uid) || [])
      } catch {
        /* 補充資訊，失敗就不顯示（沒有記下來，下次再問） */
      }
    }
    if (my !== seq) return
    routesOf.value = write(owner)
  }

  function load(items, { all = false, wait = 0 } = {}) {
    const my = ++seq
    clearTimeout(timer)
    const count = new Map()
    for (const g of items) count.set(looks(g), (count.get(looks(g)) || 0) + 1)
    const dup = all ? items : items.filter((g) => count.get(looks(g)) > 1)
    const owner = polesOf(dup)
    // 已經問過的先寫上去（打字回到剛剛的字時馬上有），其他的等問到
    routesOf.value = write(owner)
    if (!owner.size || [...owner.keys()].every((uid) => known.has(uid))) return Promise.resolve()
    if (!wait) return run(my, owner)
    return new Promise((resolve) => {
      timer = setTimeout(() => run(my, owner).then(resolve), wait)
    })
  }
  const clear = () => load([])
  return { routesOf, load, clear }
}

/** 測試用：清掉記住的站牌路線 */
export function forgetStopRoutes() {
  known.clear()
}
