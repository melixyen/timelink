/**
 * AI 助理的方案卡片：app_trip/plan 的方案 → 卡片上的文字（依目前的介面語言），以及給 LLM 看的中文一行。
 */
import { doubtOf } from '@/ai/plan'
import { nameOf as zhName, SYSTEMS } from '@/ai/resolve'
import { t } from '@/i18n'
import { busName } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { formatMinute2HM } from '@/utils/format'

const ridesOf = (j) => (j.Legs || []).filter((l) => l.Type === 'ride')

/** 公尺 → 「420 公尺」「3.2 公里」 */
export function distanceText(m) {
  return m < 1000 ? t('ai.plan.m', { n: Math.max(10, Math.round(m / 10) * 10) }) : t('ai.plan.km', { n: (m / 1000).toFixed(1) })
}
const duration = (min) => formatMinute2HM(min, { minute: t('time.minuteShort'), hour: t('time.hourShort') })
const money = (fare) => (typeof fare?.Total === 'number' ? `$${fare.Total}` : '')

/** 搭法：直達寫車次或路線；轉一次寫在哪裡轉；轉兩次以上寫要轉幾次 */
function wayText(line, direct, changes) {
  if (!changes.length) return t('ai.plan.way.direct', { line: direct })
  if (changes.length === 1) return t('ai.plan.way.once', { line, station: changes[0] })
  return t('ai.plan.way.more', { line, n: changes.length })
}

/** 建議班次的時刻：捷運、輕軌的時刻有些是推算的，推算的加「約」，並說明哪一個是推算的 */
function trainOf(j) {
  const rides = ridesOf(j)
  const [a, b] = [rides[0], rides.at(-1)]
  const est = { dep: a.DepartureSource !== 'timetable', arr: b.ArrivalSource !== 'timetable' }
  return { from: a.DepartureTime, to: b.ArrivalTime, minutes: b.ArrivalMinute - a.DepartureMinute, est }
}

const routesText = (bus) => bus.Routes.map((r) => busName(r)).join(' → ')

/** 目的地不是車站時：坐到哪一站、之後怎麼接 */
export function onwardText(goal) {
  if (!goal.Place) return ''
  const name = usePublicStationStore().stationName(goal.Station.StationUID)
  if (goal.Bus) return t('ai.plan.on.bus', { name, route: routesText(goal.Bus), n: goal.Bus.Minutes })
  return t('ai.plan.on.far', { name, place: goal.Place, dist: distanceText(goal.Meters) })
}

/** 公車的目的地是地標時：在哪個站牌下車（站名裡就有那個地標時不必再說在附近） */
function alightText(ride, place) {
  const name = place && busName(ride?.To?.StopName)
  if (!name) return ''
  return zhName({ StationName: ride.To.StopName }).includes(place.replace(/臺/g, '台')) ? t('ai.plan.on.at', { name }) : t('ai.plan.on.stop', { name, place })
}

/** 起點是地標時：怎麼到上車的車站 */
function beforeText(start) {
  if (!start.Place) return ''
  const name = usePublicStationStore().stationName(start.Station.StationUID)
  if (start.Bus) return t('ai.plan.pre.bus', { name, route: routesText(start.Bus), n: start.Bus.Minutes })
  return t('ai.plan.pre.far', { name, place: start.Place, dist: distanceText(start.Meters) })
}

/** 查詢用的時刻：從用戶的位置走到車站的時間（推估）；以抵達為準時是要在幾點前到 */
function readyText(c) {
  if (!c.Timed) return ''
  const v = c.Query
  const time = Number(v.week) === new Date().getDay() ? v.time : `${t(`week.${v.week}`)} ${v.time}`
  if (v.by === 'arr') return t('ai.plan.ready.by', { time })
  return t(`ai.plan.ready.${{ walk: 'walk', ride: 'ride', bus: 'ride' }[c.Access] || 'at'}`, { time })
}

export function cardView(c) {
  return c.Kind === 'rail' ? railView(c) : busView(c)
}

function railView(c) {
  const system = (x) => usePublicInfoStore().systemName(x)
  const rides = ridesOf(c.Journey)
  const first = rides[0]
  // 高鐵只有一條線，寫系統就好
  const line = first.System === 'THSR' ? system('THSR') : [system(first.System), usePublicLineStore().lineName(first.LineUID)].join(' ')
  const direct = first.TrainNo ? `${system(first.System)} ${t('train.number', { no: first.TrainNo })}` : line
  const train = trainOf(c.Journey)
  const at = (time, est) => (est ? t('ai.plan.about', { time }) : time)
  return {
    kind: 'rail',
    badge: system(first.System),
    from: usePublicStationStore().stationName(c.Station.StationUID),
    dist: c.mine && c.Meters ? distanceText(c.Meters) : '',
    way: wayText(line, direct, rides.slice(0, -1).map((l) => busName(l.To?.StationName))),
    before: beforeText(c.Start),
    onward: onwardText(c.Goal),
    lead: [readyText(c), t('ai.plan.train')].filter(Boolean).join('・'),
    main: `${at(train.from, train.est.dep)} → ${at(train.to, train.est.arr)}`,
    facts: [duration(train.minutes), money(c.Journey.Fare), train.est.dep ? t('ai.plan.est.both') : train.est.arr ? t('ai.plan.est.arr') : ''].filter(Boolean),
    tags: c.Tags.slice(0, 2).map((x) => t(`journey.tag.${x}`)),
    crossDay: !!c.CrossDay,
    ...doubtOf(c),
  }
}

function busView(c) {
  const j = c.Journey
  const rides = ridesOf(j)
  const line = busName(rides[0]?.RouteName)
  const walk = j.Legs?.[0]?.Type === 'walk' && c.Here ? j.Legs[0].Meters : c.Meters
  return {
    kind: 'bus',
    badge: t('ai.plan.bus'),
    from: busName(rides[0]?.From?.StopName),
    dist: c.mine ? distanceText(walk) : '',
    way: wayText(line, line, rides.slice(0, -1).map((l) => busName(l.To?.StopName))),
    before: '',
    onward: alightText(rides.at(-1), c.toPlace),
    lead: t('ai.plan.est.bus'),
    main: t('bus.od.aboutMin', { n: j.EstMinutes }),
    facts: [money(j.Fare)].filter(Boolean),
    tags: j.Limited ? [t('bus.od.limited')] : [],
    crossDay: !!c.CrossDay,
    ...doubtOf(c),
  }
}

/** 給 LLM 看的一行中文 */
export function cardText(c) {
  const j = c.Journey
  const fare = money(j.Fare)
  const rides = ridesOf(j)
  const cross = c.CrossDay ? '，跨日' : ''
  if (c.Kind === 'bus') {
    return `公車 ${rides.map((l) => zhName(l)).join('→')}，車程推估約 ${j.EstMinutes} 分（不含等車），轉乘 ${j.Transfers} 次${fare && `，${fare}`}${cross}，從${zhName({ StationName: rides[0]?.From?.StopName })}上車`
  }
  const sys = rides.map((l) => SYSTEMS[l.System]?.[0]).join('→')
  const train = trainOf(j)
  const est = train.est.dep || train.est.arr ? '（含推估時刻）' : ''
  const link = (x) => `公車 ${x.Bus.Routes.map((r) => r?.Zh_tw).join('→')} 約 ${x.Bus.Minutes} 分`
  const before = c.Start.Place && c.Start.Bus ? `先從${c.Start.Place}搭${link(c.Start)}，` : ''
  const after = c.Goal.Place ? `，坐到${zhName(c.Goal.Station)}站${c.Goal.Bus ? `再轉${link(c.Goal)}` : ''}` : ''
  return `${before}${sys} 建議班次 ${train.from}→${train.to}${est}，${train.minutes} 分，轉乘 ${rides.length - 1} 次${fare && `，${fare}`}${cross}，從${zhName(c.Station)}站上車${c.mine && c.Meters ? `（離用戶直線約 ${Math.round(c.Meters)} 公尺）` : ''}${after}`
}
