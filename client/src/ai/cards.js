/**
 * AI 助理的方案卡片：suggest.js 的方案 → 卡片上的文字（依目前的介面語言），以及給 LLM 看的中文一行。
 */
import { nameOf as zhName, SYSTEMS } from '@/ai/resolve'
import { ridesOf } from '@/ai/suggest'
import { t } from '@/i18n'
import { busName } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { formatMinute2HM } from '@/utils/format'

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

/** 目的地不是車站時：坐到哪一站、之後怎麼接 */
export function onwardText(goal) {
  if (!goal.place) return ''
  const name = usePublicStationStore().stationName(goal.station.StationUID)
  if (goal.bus) return t('ai.plan.on.bus', { name, route: goal.bus.routes.map((r) => busName(r)).join(' → '), n: goal.bus.minutes })
  return t('ai.plan.on.far', { name, place: goal.place, dist: distanceText(goal.meters) })
}

/** 查詢用的時刻：從用戶的位置走到車站的時間（推估）；以抵達為準時是要在幾點前到 */
function readyText(c) {
  if (!c.timed) return ''
  const v = c.values
  const time = Number(v.week) === new Date().getDay() ? v.time : `${t(`week.${v.week}`)} ${v.time}`
  if (v.by === 'arr') return t('ai.plan.ready.by', { time })
  return t(`ai.plan.ready.${c.access || 'at'}`, { time })
}

export function cardView(c) {
  return c.kind === 'rail' ? railView(c) : busView(c)
}

function railView(c) {
  const system = (x) => usePublicInfoStore().systemName(x)
  const rides = ridesOf(c.journey)
  const first = rides[0]
  // 高鐵只有一條線，寫系統就好
  const line = first.System === 'THSR' ? system('THSR') : [system(first.System), usePublicLineStore().lineName(first.LineUID)].join(' ')
  const direct = first.TrainNo ? `${system(first.System)} ${t('train.number', { no: first.TrainNo })}` : line
  const train = trainOf(c.journey)
  const at = (time, est) => (est ? t('ai.plan.about', { time }) : time)
  return {
    kind: 'rail',
    badge: system(first.System),
    from: usePublicStationStore().stationName(c.station.StationUID),
    dist: c.meters ? distanceText(c.meters) : '',
    way: wayText(line, direct, rides.slice(0, -1).map((l) => busName(l.To?.StationName))),
    onward: onwardText(c.goal),
    lead: [readyText(c), t('ai.plan.train')].filter(Boolean).join('・'),
    main: `${at(train.from, train.est.dep)} → ${at(train.to, train.est.arr)}`,
    facts: [duration(train.minutes), money(c.journey.Fare), train.est.dep ? t('ai.plan.est.both') : train.est.arr ? t('ai.plan.est.arr') : ''].filter(Boolean),
    tags: c.tags.slice(0, 2).map((x) => t(`journey.tag.${x}`)),
  }
}

function busView(c) {
  const j = c.journey
  const rides = ridesOf(j)
  const line = busName(rides[0]?.RouteName)
  const walk = j.Legs?.[0]?.Type === 'walk' && c.here ? j.Legs[0].Meters : c.meters
  return {
    kind: 'bus',
    badge: t('ai.plan.bus'),
    from: busName(rides[0]?.From?.StopName),
    dist: distanceText(walk),
    way: wayText(line, line, rides.slice(0, -1).map((l) => busName(l.To?.StopName))),
    onward: '',
    lead: t('ai.plan.est.bus'),
    main: t('bus.od.aboutMin', { n: j.EstMinutes }),
    facts: [money(j.Fare)].filter(Boolean),
    tags: j.Limited ? [t('bus.od.limited')] : [],
  }
}

/** 給 LLM 看的一行中文 */
export function cardText(c) {
  const j = c.journey
  const fare = money(j.Fare)
  const rides = ridesOf(j)
  if (c.kind === 'bus') {
    return `公車 ${rides.map((l) => zhName(l)).join('→')}，車程推估約 ${j.EstMinutes} 分（不含等車），轉乘 ${j.Transfers} 次${fare && `，${fare}`}，從${zhName({ StationName: rides[0]?.From?.StopName })}上車`
  }
  const sys = rides.map((l) => SYSTEMS[l.System]?.[0]).join('→')
  const train = trainOf(j)
  const est = train.est.dep || train.est.arr ? '（含推估時刻）' : ''
  return `${sys} 建議班次 ${train.from}→${train.to}${est}，${train.minutes} 分，轉乘 ${rides.length - 1} 次${fare && `，${fare}`}，從${zhName(c.station)}站上車${c.meters ? `（離用戶直線約 ${Math.round(c.meters)} 公尺）` : ''}${c.goal.place ? `，坐到${zhName(c.goal.station)}站${c.goal.bus ? `再轉公車 ${c.goal.bus.routes.map((r) => r?.Zh_tw).join('→')} 約 ${c.goal.bus.minutes} 分` : ''}` : ''}`
}
