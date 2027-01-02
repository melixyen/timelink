/**
 * AI 助理的方案卡片：plan.js 的 cards（首頁旅程的一個方案）→ 卡片上的文字（依目前的介面語言），以及給 LLM 看的中文一行。
 */
import { edgeEstimates, splitTrip } from '@/ai/journey'
import { doubtOf } from '@/ai/plan'
import { nameOf as zhName, SYSTEMS } from '@/ai/resolve'
import { t } from '@/i18n'
import { busName } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { hm } from '@/composables/useJourneyView'
import { formatFare, formatMinute2HM } from '@/utils/format'

/** 公尺 → 「420 公尺」「3.2 公里」 */
export function distanceText(m) {
  return m < 1000 ? t('ai.plan.m', { n: Math.max(10, Math.round(m / 10) * 10) }) : t('ai.plan.km', { n: (m / 1000).toFixed(1) })
}
/** 要自行前往的那一段（Far）：「約 3.2 公里，沒有接得上的公車…」；不知道距離時只寫分鐘 */
export const farText = (meters, minutes) => (meters ? t('trip.far', { dist: distanceText(meters), n: minutes }) : t('trip.farTime', { n: minutes }))
const duration = (min) => formatMinute2HM(min, { minute: t('time.minuteShort'), hour: t('time.hourShort') })

/** 搭法：直達寫車次或路線；轉一次寫在哪裡轉；轉兩次以上寫要轉幾次 */
function wayText(line, direct, changes) {
  if (!changes.length) return t('ai.plan.way.direct', { line: direct })
  if (changes.length === 1) return t('ai.plan.way.once', { line, station: changes[0] })
  return t('ai.plan.way.more', { line, n: changes.length })
}

/** 時刻：推估的前面加「約」 */
const clock = (minute, est) => (est ? t('ai.plan.about', { time: hm(minute) }) : hm(minute))
const board = (ride) => clock(ride.DepartureMinute, ride.DepartureSource !== 'timetable')

/** 跨過半夜 12 點，或那天已經沒車、列到隔天（前一天）的。分鐘從查詢那一天（首班、末班是那個營運日）0 時起算 */
const crossDay = (c) => [c.DepartureMinute, c.ArrivalMinute].some((m) => Math.floor(m / 1440) !== 0)

const stationName = (stop) => usePublicStationStore().stationName(stop.StationUID)
const routesText = (link) => link.routes.map((r) => busName(r)).join(' → ')

/** 車站和起點或終點之間走一段路：另一端也是車站的（台鐵台北和捷運台北車站）不寫 */
const nearby = (link, place) => !link || (place === null && !link.routes.length)

/** 目的地不是車站時：坐到哪一站、之後怎麼接 */
function onwardText({ rides, after }, place) {
  if (nearby(after, place)) return ''
  const name = stationName(rides.at(-1).To)
  if (after.routes.length) return t('ai.plan.on.bus', { name, route: routesText(after), n: after.minutes })
  return t('ai.plan.on.far', { name, place: place || t('trip.point'), dist: distanceText(after.meters) })
}

/** 起點不是車站時：怎麼到上車的車站。從用戶的位置走過去的不寫，卡片上另外有「離你約…」 */
function beforeText({ rides, before }, place, mine) {
  if (nearby(before, place) || (mine && !before.routes.length)) return ''
  const name = stationName(rides[0].From)
  if (before.routes.length) return t('ai.plan.pre.bus', { name, route: routesText(before), n: before.minutes })
  return t('ai.plan.pre.far', { name, place: place || t('trip.point'), dist: distanceText(before.meters) })
}

/** 公車的目的地是地標時：在哪個站牌下車（站名裡就有那個地標時不必再說在附近） */
function alightText(ride, place) {
  const name = place && busName(ride.To.StationName)
  if (!name) return ''
  return zhName(ride.To).includes(place.replace(/臺/g, '台')) ? t('ai.plan.on.at', { name }) : t('ai.plan.on.stop', { name, place })
}

export function cardView(c) {
  const trip = splitTrip(c)
  const est = edgeEstimates(c)
  const tags = c.Tags.filter((x) => x !== 'Direct').map((x) => t(x === 'Fastest' && c.by === 'arr' ? 'search.quickSort.latest' : `journey.tag.${x}`))
  return {
    main: `${clock(c.DepartureMinute, est.from)} → ${clock(c.ArrivalMinute, est.to)}`,
    facts: [duration(c.TravelMinutes), typeof c.Fare?.Total === 'number' ? formatFare(c.Fare.Total) : t('journey.fareIncomplete')],
    lead: trip.rail ? `${t('ai.plan.train')} ${board(trip.rides[0])}` : board(trip.rides[0]),
    crossDay: crossDay(c),
    ...doubtOf(c),
    ...(trip.rail ? railView(trip, c) : busView(trip, c)),
    tags: [...tags.slice(0, 2), ...(c.Limited ? [t('bus.od.limited')] : [])],
  }
}

function railView(trip, c) {
  const system = (x) => usePublicInfoStore().systemName(x)
  const first = trip.rides[0]
  // 高鐵只有一條線，寫系統就好
  const line = first.System === 'THSR' ? system('THSR') : [system(first.System), usePublicLineStore().lineName(first.LineUID)].join(' ')
  const direct = first.TrainNo ? `${system(first.System)} ${t('train.number', { no: first.TrainNo })}` : line
  return {
    kind: 'rail',
    badge: system(first.System),
    from: stationName(first.From),
    dist: c.mine && trip.before && !trip.before.routes.length ? distanceText(trip.before.meters) : '',
    way: wayText(line, direct, trip.rides.slice(0, -1).map((l) => busName(l.To.StationName))),
    before: beforeText(trip, c.place.from, c.mine),
    onward: onwardText(trip, c.place.to),
  }
}

function busView({ rides }, c) {
  const line = busName(rides[0].LineName)
  const walk = c.Legs[0]
  return {
    kind: 'bus',
    badge: t('ai.plan.bus'),
    from: busName(rides[0].From.StationName),
    dist: c.mine && walk.Type !== 'ride' ? distanceText(walk.Meters || 0) : '',
    way: wayText(line, line, rides.slice(0, -1).map((l) => busName(l.To.StationName))),
    before: '',
    onward: alightText(rides.at(-1), c.place.to),
  }
}

/** 給 LLM 看的一行中文；時刻、時間、票價都是整趟的 */
export function cardText(c) {
  const { rail, rides, before, after } = splitTrip(c)
  const edge = edgeEstimates(c)
  const est = edge.from || edge.to ? '（含推估時刻）' : ''
  const fare = typeof c.Fare?.Total === 'number' ? `，$${c.Fare.Total}` : ''
  const whole = `全程 ${hm(c.DepartureMinute)}→${hm(c.ArrivalMinute)}${est}，${c.TravelMinutes} 分，轉乘 ${c.TransferCount} 次${fare}${crossDay(c) ? '，跨日' : ''}`
  if (!rail) return `公車 ${rides.map((l) => l.LineName?.Zh_tw || '').join('→')}，${whole}，從${zhName(rides[0].From)}上車`
  const sys = rides.map((l) => SYSTEMS[l.System]?.[0]).join('→')
  const link = (x) => `公車 ${x.routes.map((r) => r?.Zh_tw).join('→')} 約 ${x.minutes} 分`
  const pre = before?.routes.length ? `先${c.place.from ? `從${c.place.from}` : ''}搭${link(before)}，` : ''
  const post = !nearby(after, c.place.to) ? `，坐到${zhName(rides.at(-1).To)}站${after.routes.length ? `再轉${link(after)}` : ''}` : ''
  const walk = c.mine && before && !before.routes.length ? `（離用戶約 ${Math.round(before.meters)} 公尺）` : ''
  return `${pre}${sys}，${whole}，從${zhName(rides[0].From)}站上車（建議班次 ${hm(rides[0].DepartureMinute)}）${walk}${post}`
}
