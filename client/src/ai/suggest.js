/**
 * AI 助理：從一個座標到目的地，整理出可以搭的方案（聊天室的方案卡片）。純函式，查詢由 env 提供（說明見 plan.js）。
 *
 * 鐵路：離座標最近的幾個車站（直線距離 env.nearestMax 公尺內）各查一次時刻，挑最早到、最便宜、轉乘最少的搭法，
 *       每種搭法只帶最快的一班當「建議班次」
 * 公車：離座標最近的站牌附近到目的地附近，有直達或轉乘一次的才列
 * 鐵路排前面，公車在後面；都沒有就回空的 cards 和原因
 */
import { distance, nearestStation } from '@/ai/resolve'
import { formatOdEnd, odParams } from '@/utils/busOd'

/** 走路：公尺／分；直線距離換成實際走的路 */
const WALK_MPM = 75
const WALK_DETOUR = 1.3
/** 直線距離在這以內當成用走的，再遠就當成搭車或騎車過去（公尺／分，另加等車的分鐘） */
const WALK_MAX = 1500
const RIDE_MPM = 330
const RIDE_WAIT = 5
/** 這個距離內的車站當成同一個地方（台北車站的台鐵、高鐵、捷運） */
const SAME_PLACE = 300
/** 最近的幾個地方各查一次；都不是台鐵、高鐵時再加一個最近的台鐵或高鐵站 */
const RAIL_PLACES = 2
const RAIL_CARDS = 4
const BUS_CARDS = 2
/** 站牌在這個距離內：直接用座標查公車；再遠就用最近的那個站牌附近 */
const BUS_HERE_RADIUS = 500
const BUS_STOP_RADIUS = 300
/** 目的地不是車站時：另外考慮幾個最近的高鐵站（長途搭高鐵再轉公車常常比最近的小站快）；每轉一次公車多算幾分鐘等車 */
const GOAL_THSR = 2
const BUS_WAIT = 10

/** 到車站要幾分鐘（估計） */
export function accessMinutes(meters) {
  return meters <= WALK_MAX ? Math.ceil((meters * WALK_DETOUR) / WALK_MPM) : RIDE_WAIT + Math.ceil((meters * WALK_DETOUR) / RIDE_MPM)
}

const posOf = (s) => ({ lat: s.Position.Lat, lon: s.Position.Lon })

/** 離座標最近、可以上車的幾個車站：[{ station, meters }]，由近到遠；比目的地還遠的不列 */
export function railOrigins(stations, pos, dest, max) {
  const list = stations.filter((s) => s.Position).map((s) => ({ station: s, meters: distance(pos, posOf(s)) }))
  const limit = Math.min(max, distance(pos, posOf(dest)))
  let rest = list.filter((x) => x.meters <= limit && x.station.StationUID !== dest.StationUID && distance(posOf(x.station), posOf(dest)) > SAME_PLACE)
  const places = []
  const take = () => {
    const near = nearestStation(rest.map((x) => x.station), pos)
    if (!near) return false
    places.push(near)
    rest = rest.filter((x) => distance(posOf(x.station), posOf(near.station)) > SAME_PLACE)
    return true
  }
  while (places.length < RAIL_PLACES && take());
  const main = (x) => ['TRA', 'THSR'].includes(x.station.System)
  if (places.length && !places.some(main)) {
    rest = rest.filter(main)
    take()
  }
  return places
}

export const ridesOf = (j) => (j.Legs || []).filter((l) => l.Type === 'ride')
const fareOf = (j) => (typeof j.Fare?.Total === 'number' ? j.Fare.Total : Infinity)
const changes = (j) => ridesOf(j).length - 1

/** 搭法：在哪裡上車、依序搭哪些線、在哪裡轉車（同一種搭法的不同班次算同一個） */
const wayOf = (j) => ridesOf(j).map((l) => `${l.From?.StationUID}>${l.LineUID}`).join('|')

/** 到目的地的時間：班次抵達時刻加上從那一站到目的地還要的時間；以抵達為準時比誰最晚出發 */
export const doneAt = (j, goal, by) => (by === 'arr' ? -j.DepartureMinute : j.ArrivalMinute + goal.minutes)

/** 用戶明說的偏好 → 排序值，越小越前面；沒說就是最早到 */
export function rankOf(j, goal, by, prefer) {
  const at = doneAt(j, goal, by)
  if (prefer === 'cheapest') return [fareOf(j), at]
  if (prefer === 'transfers') return [changes(j) + (goal.bus?.routes.length || 0), at]
  if (prefer === 'shortest') return [j.ArrivalMinute - j.DepartureMinute + goal.minutes, at]
  return [at]
}
export const compareRank = (a, b) => a.reduce((r, x, i) => r || (x === b[i] ? 0 : x - b[i]), 0)

/**
 * 一個車站查到的班次 → 要列的搭法，每種搭法只留最符合偏好的一班當「建議班次」（沒說偏好就是最快的）。
 * 第一個是最符合偏好的，再加最快、最便宜、轉乘最少的那種搭法
 */
function pickJourneys(list, goal, by, prefer) {
  const seen = new Set()
  const rank = (j) => rankOf(j, goal, by, prefer)
  const ways = list
    .filter((j) => ridesOf(j).length)
    .sort((a, b) => compareRank(rank(a), rank(b)))
    .filter((j) => !seen.has(wayOf(j)) && seen.add(wayOf(j)))
  if (!ways.length) return []
  const out = [ways[0]]
  for (const f of [(j) => doneAt(j, goal, by), fareOf, changes]) {
    const best = ways.reduce((a, b) => (f(b) < f(a) ? b : a))
    if (f(best) < f(ways[0]) && !out.includes(best)) out.push(best)
  }
  return out
}

/** 有沒有別的方案時間、票價、轉乘都不輸它 */
function beaten(c, all) {
  const key = (x) => [doneAt(x.journey, x.goal, x.values.by), x.journey.ArrivalMinute - x.journey.DepartureMinute + x.goal.minutes, fareOf(x.journey), changes(x.journey), x.meters]
  const k = key(c)
  return all.some((o) => {
    if (o === c) return false
    const q = key(o)
    return q.every((v, i) => v <= k[i]) && q.some((v, i) => v < k[i])
  })
}

/** runs：[{ from: { station, meters }, goal }]，每一組起站、下車站查一次 */
async function railCards(runs, origin, stations, env, valuesFor, { prefer, hsr }) {
  const done = await Promise.allSettled(
    runs.map(async ({ from: o, goal }) => {
      const v = valuesFor(o.station, goal, accessMinutes(o.meters))
      const all = await env.journeys(v)
      // 指名搭高鐵：只列有搭高鐵的
      const list = hsr ? all.filter((j) => ridesOf(j).some((l) => l.System === 'THSR')) : all
      return pickJourneys(list, goal, v.by, prefer).map((journey) => {
        // 第一段可能是走到旁邊的另一個車站（捷運板橋 → 高鐵板橋）：卡片寫真的上車的那一站，時間也算到那一站
        const uid = ridesOf(journey)[0].From?.StationUID
        const board = (uid !== o.station.StationUID && stations.find((x) => x.StationUID === uid && x.Position)) || o.station
        const lead = board === o.station ? 0 : (journey.Legs || []).slice(0, journey.Legs.findIndex((l) => l.Type === 'ride')).reduce((n, l) => n + (l.Minutes || 0), 0)
        const meters = origin.station ? 0 : distance(origin.pos, posOf(board))
        return { kind: 'rail', origin: o.station, goal, station: board, meters, access: !o.meters ? '' : o.meters <= WALK_MAX ? 'walk' : 'ride', values: valuesFor(board, goal, accessMinutes(o.meters) + lead), journey }
      })
    }),
  )
  const seen = new Set()
  const id = (c) => `${c.goal.station.StationUID}|${wayOf(c.journey)}`
  const cards = done.flatMap((r) => (r.status === 'fulfilled' ? r.value : [])).filter((c) => !seen.has(id(c)) && seen.add(id(c)))
  const failed = done.find((r) => r.status === 'rejected')
  if (!cards.length && failed) throw failed.reason
  // 沒說偏好：最早到目的地的先列（以抵達為準時是最晚出發的）；一樣時離得近的先
  const rank = (c) => [...rankOf(c.journey, c.goal, c.values.by, prefer), c.meters]
  return tagged(cards.filter((c) => !beaten(c, cards)).sort((a, b) => compareRank(rank(a), rank(b))).slice(0, RAIL_CARDS))
}

/** 後端的標籤是同一次查詢裡比的；這裡列的是好幾個車站，重新在列出來的卡片之間比 */
function tagged(cards) {
  const best = { Fastest: (c) => c.journey.ArrivalMinute + c.goal.minutes, Cheapest: (c) => fareOf(c.journey), FewestTransfers: (c) => changes(c.journey) }
  if (cards.length < 2) return cards.map((c) => ({ ...c, tags: [] }))
  const min = Object.fromEntries(Object.entries(best).map(([k, f]) => [k, Math.min(...cards.map(f))]))
  const max = Object.fromEntries(Object.entries(best).map(([k, f]) => [k, Math.max(...cards.map(f))]))
  // 大家都一樣的不標，標了沒有意義
  return cards.map((c) => ({ ...c, tags: Object.keys(best).filter((k) => min[k] < max[k] && best[k](c) === min[k]) }))
}

/**
 * LLM 說的車站離地標太遠時換成真正最近的車站：LLM 是憑印象挑的，會把同名的地方、別的縣市弄錯。
 * 附近沒有車站的地方（墾丁、阿里山）「最近」未必好搭，放寬到三倍才換
 */
function nearestGoal(said, pos, stations, max) {
  const best = nearestStation(stations, pos)
  if (!said) return best
  const meters = distance(pos, posOf(said))
  const ok = best.meters > max ? meters <= best.meters * 3 : meters <= best.meters * 1.5 + 300
  return ok ? { station: said, meters } : best
}

/** 從車站到目的地：{ station, meters, minutes（含等車的估計）, bus: { routes, minutes } | null } */
async function onward({ station, meters }, pos, env) {
  const list = await env.busPlan(odParams(formatOdEnd({ kind: 'geo', ...posOf(station), r: BUS_HERE_RADIUS }), formatOdEnd({ kind: 'geo', ...pos, r: BUS_HERE_RADIUS }))).catch(() => [])
  const cost = (j) => j.EstMinutes + BUS_WAIT * (j.Transfers + 1)
  const j = list.length ? list.reduce((a, b) => (cost(b) < cost(a) ? b : a)) : null
  return { station, meters, minutes: j ? cost(j) : accessMinutes(meters), bus: j && { routes: ridesOf(j).map((l) => l.RouteName), minutes: j.EstMinutes } }
}

/**
 * 目的地不是車站時，坐到哪一站：[{ station, meters, minutes, bus }]，最多兩個（高鐵站、其他車站各一個，班次查了才知道哪個快）。
 * 走得到的車站直接用；否則比「有沒有公車接得到、要多久」。最近的車站不一定最好：佛光山最近的六塊厝沒有公車，左營有直達的
 */
export async function placeGoals({ pos, said, origin, noHsr, hsr }, env) {
  const all = (await env.stations()).filter((s) => s.Position)
  const stations = noHsr ? all.filter((s) => s.System !== 'THSR') : all
  if (noHsr && said?.System === 'THSR') said = null
  const best = nearestGoal(said, pos, stations, env.nearestMax)
  if (best.meters <= WALK_MAX) return [{ ...best, minutes: accessMinutes(best.meters), bus: null }]
  const list = [best, nearestStation(stations, pos)]
  if (said) list.push({ station: said, meters: distance(pos, posOf(said)) })
  const thsr = stations.filter((s) => s.System === 'THSR').map((s) => ({ station: s, meters: distance(pos, posOf(s)) }))
  list.push(...thsr.sort((a, b) => a.meters - b.meters).slice(0, GOAL_THSR))
  // 坐到那一站反而離目的地更遠的不要
  const far = origin ? distance(origin, pos) : Infinity
  const uniq = list.filter((x, i) => list.findIndex((y) => y.station === x.station) === i && (x.meters < far || x === best))
  const reach = await Promise.all(uniq.map((x) => onward(x, pos, env)))
  const linked = reach.filter((x) => x.bus)
  // 都沒有公車：LLM 說的車站已經核對過才用（best），再加最近的高鐵站
  const pool = linked.length ? linked : reach.filter((x) => x.station === best.station || x.station === thsr[0]?.station)
  const pick = (ok) => pool.filter(ok).sort((a, b) => a.minutes - b.minutes)[0]
  const other = pick((x) => x.station.System !== 'THSR')
  const fast = pick((x) => x.station.System === 'THSR')
  if (hsr && fast) return [fast]
  const out = [other, fast].filter(Boolean)
  return out.length === 2 && distance(posOf(other.station), posOf(fast.station)) <= SAME_PLACE ? [other] : out
}

async function busCards(pos, target, env, prefer) {
  const near = (await env.busNearest(pos)).filter((g) => g.Position)[0]
  if (!near) return { near: null, cards: [] }
  const here = near.Distance <= BUS_HERE_RADIUS
  const from = formatOdEnd({ kind: 'geo', ...(here ? pos : posOf(near)), r: here ? BUS_HERE_RADIUS : BUS_STOP_RADIUS })
  const to = formatOdEnd({ kind: 'geo', ...target.pos, r: BUS_HERE_RADIUS })
  if (from === to) return { near, cards: [] }
  const list = await env.busPlan(odParams(from, to))
  // 直達優先，其次才是轉乘；不是整天都開的排後面。用戶說要最便宜、最快時先照那個排
  const want = { cheapest: fareOf, fastest: (j) => j.EstMinutes, shortest: (j) => j.EstMinutes }[prefer] || (() => 0)
  const picked = [...list].sort((a, b) => (a.Limited ? 1 : 0) - (b.Limited ? 1 : 0) || compareRank([want(a)], [want(b)]) || a.Transfers - b.Transfers || a.EstMinutes - b.EstMinutes).slice(0, BUS_CARDS)
  return { near, cards: picked.map((journey) => ({ kind: 'bus', near, here, meters: near.Distance, from, to, target, journey })) }
}

/**
 * origin：{ pos, station? }（station：起點本身就是車站）；goals：坐到哪一站（placeGoals 的形狀，目的地就是車站時 minutes 是 0）
 * target：目的地 { pos, label }
 * valuesFor(station, goal, 到車站要幾分鐘) → 查詢條件（stores/search.js 的 form 形狀）
 * only：'rail'｜'bus'｜'hsr'（指名高鐵），用戶指定只搭哪一種；沒有就兩種都列。prefer：用戶明說的偏好；noHsr：不搭高鐵
 * 回傳 { cards, near: { kind, station|stop, meters } | null, reason: '' | 'nearDest' | 'tooFar' | 'noPlan' }
 */
export async function suggestPlans({ origin, goals, target, only, prefer, noHsr, valuesFor }, env) {
  const every = await env.stations()
  const stations = noHsr ? every.filter((x) => x.System !== 'THSR') : every
  if (distance(origin.pos, target.pos) <= SAME_PLACE) return { cards: [], near: null, reason: 'nearDest' }
  const fromsOf = (g) => (origin.station ? [{ station: origin.station, meters: 0 }] : railOrigins(stations, origin.pos, g.station, env.nearestMax))
  const runs = only === 'bus' ? [] : goals.flatMap((goal) => fromsOf(goal).map((from) => ({ from, goal }))).sort((a, b) => a.from.meters - b.from.meters)
  const [rail, bus] = await Promise.allSettled([
    runs.length ? railCards(runs, origin, stations, env, valuesFor, { prefer, hsr: only === 'hsr' }) : [],
    env.hasBus && !['rail', 'hsr'].includes(only) ? busCards(origin.pos, target, env, prefer) : { near: null, cards: [] },
  ])
  const railList = rail.status === 'fulfilled' ? rail.value : []
  const busList = bus.status === 'fulfilled' ? bus.value : { near: null, cards: [] }
  // 公車比較便宜時，鐵路卡片不能標「最便宜」
  const busFare = Math.min(...busList.cards.map((c) => fareOf(c.journey)))
  const cards = [...railList.map((c) => (busFare < fareOf(c.journey) ? { ...c, tags: c.tags.filter((x) => x !== 'Cheapest') } : c)), ...busList.cards]
  // 查詢失敗和「沒有方案」是兩回事：一個都沒查到而且有失敗的，當成失敗
  if (!cards.length) for (const r of [rail, bus]) if (r.status === 'rejected') throw r.reason
  const first = runs[0]?.from
  const near = first ? { kind: 'rail', station: first.station, meters: first.meters } : busList.near ? { kind: 'bus', stop: busList.near, meters: busList.near.Distance } : null
  if (cards.length) return { cards, near, reason: '' }
  if (near) return { cards, near, reason: 'noPlan' }
  // 十公里內只有目的地那一站：已經在目的地附近，不是「離車站很遠」
  return { cards, near, reason: distance(origin.pos, target.pos) <= env.nearestMax ? 'nearDest' : 'tooFar' }
}
