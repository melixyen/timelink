/**
 * 旅程的一個方案（app_trip/trips 的 journeys 之一）拆成三段：怎麼到上車的車站、搭哪些火車捷運、下車後怎麼接。
 * AI 助理的小卡、挑方案、給 LLM 看的文字用。不依賴 Vue，node:test 直接測（client/tests/ai/journey.test.js）
 */
export const ridesOf = (j) => (j.Legs || []).filter((l) => l.Type === 'ride')
const isBus = (l) => l.Mode === 'bus'

/** 起點或終點和車站之間：routes 是搭的公車（沒有就是走路），minutes 是走路加搭車（不含等車），far＝走不到也沒有公車、要自行前往；就在車站時是 null */
function link(legs) {
  if (!legs.length) return null
  const walks = legs.filter((l) => l.Type !== 'ride')
  return {
    routes: legs.filter((l) => l.Type === 'ride').map((l) => l.LineName),
    minutes: legs.reduce((n, l) => n + (Number(l.Type === 'ride' ? l.TravelMinutes : l.Minutes) || 0), 0),
    meters: walks.reduce((n, l) => n + (l.Meters || 0), 0),
    far: walks.some((l) => l.Far),
  }
}

/** { rides：主要的搭乘段（有鐵路時是第一段到最後一段鐵路，全程公車時是全部）, before, after：前後的接駁, rail：有沒有搭鐵路 } */
export function splitTrip(j) {
  const legs = j.Legs || []
  const rails = ridesOf(j).filter((l) => !isBus(l))
  if (!rails.length) return { rail: false, rides: ridesOf(j), before: null, after: null }
  const [a, b] = [legs.indexOf(rails[0]), legs.indexOf(rails.at(-1))]
  return { rail: true, rides: legs.slice(a, b + 1).filter((l) => l.Type === 'ride'), before: link(legs.slice(0, a)), after: link(legs.slice(b + 1)) }
}

/** 整趟頭尾的時刻是不是推估的：走路過去的、公車的，或沒有時刻表的車 */
export function edgeEstimates(j) {
  const est = (leg, source) => leg?.Type !== 'ride' || leg[source] !== 'timetable'
  return { from: est(j.Legs?.[0], 'DepartureSource'), to: est(j.Legs?.at(-1), 'ArrivalSource') }
}

/** 挑方案的準則：值小的好（最快用查到的順序，不必比） */
export const WORTH = {
  cheapest: (j) => (typeof j.Fare?.Total === 'number' ? j.Fare.Total : Infinity),
  transfers: (j) => j.TransferCount,
  shortest: (j) => j.TravelMinutes,
}
