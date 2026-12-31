/**
 * AI 助理：把目前的畫面整理成 LLM 看得懂的幾行字（欄位名稱要和 ai/context.js、後端 ai.php 的一致）。
 * 站名、頁名一律給中文（指令表的站名也是中文），和介面語言無關。
 */
import { formatPosition, nameOf, SYSTEMS } from '@/ai/resolve'
import { serviceNow } from '@/utils/serviceDay'
import { parseEnd } from '@/utils/tripEnd'
import { viasOf } from '@/utils/via'

/** 頁面的名稱，和畫面上導航的字相同；參考文件（prompt/site.md、commands.md）寫的也是這些 */
export const PAGES = { home: '旅程（首頁）', search: '軌道運輸', bus: '公車客運', stations: '車站', lines: '路線', about: '說明', preference: '偏好', station: '車站時刻表' }
/** 帶幾列查詢結果：前幾列之外，最早到、最快、轉乘最少、最便宜的一定帶 */
const RESULTS = 8
const TAG = { Fastest: '最早到', ShortestTime: '車程最短', FewestTransfers: '轉乘最少', Cheapest: '最便宜' }

const pad = (n) => String(n).padStart(2, '0')
/** 星期幾 → 從今天起最近的那一天 YYYY-MM-DD */
export function dateOf(week, now) {
  const d = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  d.setDate(d.getDate() + ((((Number(week) - d.getDay()) % 7) + 7) % 7))
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/**
 * 表單的一端給 LLM 看的名稱：車站寫站名；首頁的站牌、打字的地點寫選的時候記下的字；座標（地圖上點的、目前位置）沒有名稱，用固定的說法。
 * LLM 照這個名稱說回來時（「那回程呢」），ai/plan.js 認得出是畫面上的哪一端
 */
export const endZh = (form, side, stationZh) => stationZh(form[side]) || form[`${side}Text`] || (parseEnd(form[side])?.kind === 'geo' ? '選定的位置' : '')

/** 查詢結果 → 給 LLM 的文字列 */
export function resultRows(journeys) {
  const picked = journeys.map((j, i) => ({ j, i })).filter(({ j, i }) => i < 5 || (j.Tags || []).some((t) => TAG[t]))
  return picked.slice(0, RESULTS).map(({ j, i }) => {
    const rides = (j.Legs || []).filter((l) => l.Type === 'ride')
    const path = rides.map((l) => `${nameOf(l.From)}─${l.Mode === 'bus' ? `公車 ${l.LineName?.Zh_tw || ''}` : SYSTEMS[l.System]?.[0] || ''}${l.TrainNo ? ` ${l.TrainNo} 次` : ''}→${nameOf(l.To)}`).join('、')
    const tags = (j.Tags || []).map((t) => TAG[t]).filter(Boolean)
    const fare = typeof j.Fare?.Total === 'number' ? `，$${j.Fare.Total}` : ''
    return `${i + 1}. ${j.DepartureTime}→${j.ArrivalTime}，${j.TravelMinutes} 分，轉乘 ${j.TransferCount} 次${fare}${tags.length ? `（${tags.join('、')}）` : ''}，${path}`
  })
}

/**
 * page：路由名稱；form、searched、journeys：畫面上的查詢（首頁的旅程或軌道運輸）；chosen：{ from, to } 表單的起站、到站是不是用戶或助理填過的，沒填過的是預設站，不送（LLM 會以為用戶說過要從那裡出發）；
 * bus：{ query, from, to, route }；lang、browserLang；position：用戶給過的座標；plans：剛列出的方案卡片（文字）；auto：這句是網頁代送的
 */
export function buildState({ page, lang, browserLang, form, searched, chosen, journeys, stationZh, bus, now, position, plans, auto }) {
  const s = { page: PAGES[page] || '', lang, browser_lang: browserLang }
  if (searched || chosen?.from || chosen?.to) {
    const research = form.mode === 'research'
    Object.assign(s, {
      rail_from: ((searched || chosen.from) && endZh(form, 'from', stationZh)) || undefined,
      rail_to: ((searched || chosen.to) && endZh(form, 'to', stationZh)) || undefined,
      rail_via: viasOf(form).map((k) => endZh(form, k, stationZh)).filter(Boolean).join('、') || undefined,
      rail_date: dateOf(form.week, form.day ? serviceNow(now) : now),
      rail_time: { first: '首班車', last: '末班車' }[form.day] || (research ? form.start : form.time),
      rail_end: research ? form.end : undefined,
      rail_by: form.by === 'arr' && !form.day ? '以抵達時刻為準' : undefined,
      rail_mode: research ? '研究模式' : undefined,
      rail_no_express: form.extra & 1 ? '是' : undefined,
      rail_no_hsr: form.extra & 2 ? '是' : undefined,
      rail_no_coach: form.extra & 4 ? '是' : undefined,
      rail_coach: form.trunk ? '是' : undefined,
    })
  }
  if (searched && (page === 'search' || page === 'home')) s.results = resultRows(journeys || [])
  if (position) s.position = `已取得（${formatPosition(position)}）`
  if (plans?.length) s.plans = plans
  if (auto) s.auto = true
  for (const k of ['query', 'from', 'to', 'route']) if (bus?.[k]) s[`bus_${k}`] = bus[k]
  return s
}
