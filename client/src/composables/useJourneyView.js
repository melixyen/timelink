/**
 * 第三版：查詢結果卡片（手機第二層、桌機直式卡片）共用的顯示用函式。
 * 原本寫在 JourneyCard.vue 裡（JourneyCard 保留不動），這裡整理成可重用的形式：
 * 每個函式都把方案 journey 當參數傳入，同一個元件可以畫很多張卡片。
 */
import { useI18n } from 'vue-i18n'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicStationStore } from '@/stores/publicStation'
import { pointName } from '@/stores/tripSearch'
import { busLegColor, isBusLeg } from '@/utils/busLeg'
import { dayOffset, formatFare, formatMinute2HM, isChineseLocale, nameOf } from '@/utils/format'

/** 鐵路系統（臺鐵、高鐵）：線條是白色虛線缺口的軌道；步行目的地只寫系統與站名 */
export const RAIL_SYSTEMS = ['TRA', 'THSR']

/** 分鐘數（可超過 1440、可為負）轉成 hh:mm */
export function hm(minute) {
  if (typeof minute !== 'number' || Number.isNaN(minute)) return ''
  const m = ((Math.round(minute) % 1440) + 1440) % 1440
  return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`
}

export function systemOf(leg) {
  return leg?.System || String(leg?.LineUID || '').split('-')[0]
}

export function isRail(leg) {
  return leg?.Type === 'ride' && RAIL_SYSTEMS.includes(systemOf(leg))
}

export function useJourneyView() {
  const { t } = useI18n()
  const lineStore = usePublicLineStore()
  const infoStore = usePublicInfoStore()
  const stationStore = usePublicStationStore()
  infoStore.ensureLoaded().catch(() => {})

  function legsOf(journey) {
    return journey?.Legs || []
  }

  /** 標記（Fastest…）的本地語言名稱；以抵達時刻為準時 Fastest 是「最晚出發」 */
  function tagLabels(journey, latestFirst = false) {
    return (journey?.Tags || []).map((tag) => ({
      tag,
      label: tag === 'Fastest' && latestFirst ? t('search.quickSort.latest') : t(`journey.tag.${tag}`),
    }))
  }

  /** 票價合計；有一段查不到時寫「部分區段沒有票價資料」；沒有票價資料回空字串 */
  function fareTotal(journey) {
    const fare = journey?.Fare
    if (!fare?.Segments?.length) return ''
    return typeof fare.Total === 'number' ? formatFare(fare.Total) : t('journey.fareIncomplete')
  }

  /** 跨日標示「(+1 日)」「(-1 日)」 */
  function dayMark(minute, dayBase = 0) {
    const n = dayOffset(dayBase, minute)
    if (!n) return ''
    return n > 0 ? t('journey.dayNext', { n }) : t('journey.dayPrev', { n: -n })
  }

  function formatDuration(minutes) {
    return formatMinute2HM(minutes, { minute: t('time.minuteShort'), hour: t('time.hourShort') })
  }

  /** 數字和單位黏在一起，不會把「分」單獨擠到下一行 */
  function durText(min) {
    return formatDuration(min).replace(/(\d+)\s+/g, '$1\u00a0')
  }

  function legColor(leg) {
    if (leg?.Type !== 'ride') return '#9aa6b6'
    if (isBusLeg(leg)) return busLegColor(leg)
    return lineStore.lineColor(leg.LineUID) || '#6b7a90'
  }

  function legLineName(leg) {
    if (leg?.Type !== 'ride') return ''
    if (leg.LineName) return nameOf(leg.LineName)
    return lineStore.lineName(leg.LineUID)
  }

  /** 這段搭乘經過的其他路線（Path 裡主要路線以外、依序不重複） */
  function legOtherLines(leg) {
    if (leg?.Type !== 'ride') return []
    const seen = new Set([leg.LineUID])
    const out = []
    for (const p of leg.Path || []) {
      if (!p.LineUID || seen.has(p.LineUID)) continue
      seen.add(p.LineUID)
      out.push({ uid: p.LineUID, name: p.LineName ? nameOf(p.LineName) : lineStore.lineName(p.LineUID), color: lineStore.lineColor(p.LineUID) })
    }
    return out
  }

  function stationLabel(name) {
    const suffix = t('journey.stationSuffix')
    if (!suffix || name.endsWith(suffix) || name.endsWith('站')) return name
    return name + suffix
  }

  /** 起訖、上下車的地方叫什麼：車站、站牌的名稱；選的座標沒有名稱 */
  function placeName(end) {
    return nameOf(end?.StationName) || (String(end?.StationUID || '').startsWith('GEO-') ? pointName(end.StationUID) : '')
  }

  /** 步行段要前往哪個系統的車站（站牌、座標只寫名稱），例如「前往臺鐵南港站」「前往臺北捷運板南線南港站」 */
  function walkTarget(journey, leg, i) {
    const uid = leg?.To?.StationUID
    if (!uid) return ''
    const legs = legsOf(journey)
    const sys = String(uid).split('-')[0]
    if (['STOP', 'BUS', 'GEO'].includes(sys)) return t('trip.goto', { name: placeName(leg.To) })
    const system = infoStore.systemName(sys)
    const station = stationLabel(nameOf(leg.To.StationName) || stationStore.stationName(uid) || uid)
    if (RAIL_SYSTEMS.includes(sys)) return t('journey.walkToRail', { system, station })
    const next = legs[i + 1]
    const lineUid =
      next && next.Type === 'ride' && next.From?.StationUID === uid
        ? next.LineUID
        : (stationStore.stationMap.get(uid)?.Lines || [])[0]
    const line = lineUid ? (next?.LineUID === lineUid && next.LineName ? nameOf(next.LineName) : lineStore.lineName(lineUid)) : ''
    return line ? t('journey.walkTo', { system, line, station }) : t('journey.walkToRail', { system, station })
  }

  function trainTypeText(leg) {
    if (leg?.Type !== 'ride') return ''
    const name = leg.TrainType ? nameOf(leg.TrainType.Name) : ''
    if (!name) return ''
    return name.replace(/[（(].*$/, '').trim() || name
  }

  function classLabel(leg) {
    if (leg?.Type !== 'ride' || !isChineseLocale()) return ''
    return leg.ClassLabel || ''
  }

  /** 行先牌「往 苗栗」 */
  function frontSign(leg) {
    if (leg?.Type !== 'ride') return ''
    const dest = nameOf(leg.Destination?.StationName)
    if (dest) return t('train.bound', { station: dest })
    return isChineseLocale() ? leg.HeadSign || '' : ''
  }

  function traTypeShort(leg) {
    const type = trainTypeText(leg)
    const cls = classLabel(leg)
    if (isChineseLocale()) {
      if (cls && (!type || cls.includes(type))) return cls
      return type || cls
    }
    const short = type.replace(/\s*[(（][^)）]*[)）]\s*/g, ' ').trim()
    const brief = short.replace(/\s+(limited\s+)?(express|train)$/i, '').replace(/\s+\d{3,4}$/, '').trim()
    return brief || short || type
  }

  /** 車次名牌：臺鐵「自強 1127次」、高鐵「803次」、捷運／輕軌寫運輸類型 */
  function plateText(leg) {
    if (leg?.Type !== 'ride') return ''
    if (isBusLeg(leg)) return t('trip.stops')
    const sys = systemOf(leg)
    const no = leg.TrainNo ? t('train.number', { no: leg.TrainNo }) : ''
    if (sys === 'THSR') return no || t('diagram.thsr')
    if (sys === 'TRA') return [traTypeShort(leg).replace(/-/g, '\u2011'), no].filter(Boolean).join(' ') || t('train.tra')
    if (no) return no
    return /LRT$/.test(sys) ? t('train.lrt') : t('train.metro')
  }

  /** 這段的票價：與前段同一張票時 joined；一張票搭到後面幾段時 through 寫「一張票搭到 X」 */
  function legFare(journey, leg, i) {
    const seg = journey?.Fare?.Segments?.[leg.FareSegment]
    if (leg?.Type !== 'ride' || !seg) return null
    if (seg.Legs[0] !== i) return { fare: '', joined: true, title: t('journey.fareJoined'), through: '' }
    // 公車有的班次票價不同（Prices 由低到高），有的區間不能只搭這一段（NoSale）
    const price = seg.NoSale ? t('bus.fare.noSale') : seg.Prices ? seg.Prices.map((p) => formatFare(p)).join('／') : typeof seg.Price === 'number' ? formatFare(seg.Price) : ''
    return {
      fare: price || '—',
      joined: false,
      title: price ? '' : t('journey.fareNone'),
      through: seg.Legs.length > 1 ? t('journey.fareThrough', { station: nameOf(seg.To?.StationName) }) : '',
    }
  }

  /** 起訖站「板橋 → 台南」 */
  function odText(journey) {
    const legs = legsOf(journey)
    const from = placeName(legs[0]?.From)
    const to = placeName(legs.at(-1)?.To)
    return from && to ? `${from} → ${to}` : ''
  }

  /** 「經由 苗栗 10:57・大慶 11:36」：照順序經過的經由站與到的時刻；沒有經由站是空字串 */
  function viaText(journey, withTime = true) {
    const list = (journey?.Vias || []).map((x) => [placeName(x), withTime && x.ArrivalTime].filter(Boolean).join(' '))
    return list.length ? t('via.text', { names: list.join('・') }) : ''
  }

  /**
   * 時間軸的項目（直式卡片用）：
   *   { kind: 'ride', leg, index }
   *   { kind: 'xfer', walk, wait, from, to, where, via, videos, edge }：兩段搭乘之間的轉乘（步行＋等車），
   *     出發前、抵達後的步行也用這個（edge: 'start' | 'end'，只有步行）。via：走到經由站再走出去時，經由站的名稱
   */
  function timelineItems(journey) {
    const legs = legsOf(journey)
    const items = []
    let pending = null // 還沒接上下一段搭乘的步行
    let lastRide = null
    legs.forEach((leg, i) => {
      if (leg.Type === 'ride') {
        if (lastRide || pending) {
          const walk = pending ? pending.walk : 0
          const fromMinute = lastRide ? lastRide.ArrivalMinute : leg.DepartureMinute - walk
          const gap = lastRide ? Math.max(0, (leg.DepartureMinute ?? 0) - (lastRide.ArrivalMinute ?? 0)) : walk
          const sameStation = lastRide && !pending && lastRide.To?.StationUID === leg.From?.StationUID
          items.push({
            kind: 'xfer',
            edge: lastRide ? '' : 'start',
            walk,
            wait: lastRide ? Math.max(0, gap - walk) : 0,
            minutes: gap,
            from: hm(fromMinute),
            to: hm(leg.DepartureMinute),
            where: pending?.where || (sameStation ? t(isBusLeg(leg) ? 'trip.sameStop' : 'v3.xfer.same') : ''),
            via: pending?.via || '',
            videos: pending?.videos || [],
            far: !!pending?.far,
            meters: pending?.meters || 0,
            startName: lastRide ? '' : pending?.fromName || '',
            startUid: lastRide ? '' : pending?.fromUid || '',
          })
        }
        pending = null
        items.push({ kind: 'ride', leg, index: i })
        lastRide = leg
      } else {
        if (!pending) pending = { walk: 0, meters: 0, far: false, where: '', via: '', videos: [], fromName: placeName(leg.From), fromUid: leg.From?.StationUID }
        pending.toName = placeName(leg.To)
        if (leg.Via) pending.via = t('via.text', { names: pending.toName })
        // 太遠、沒有接得上的車，要自行前往（後端標 Far）：分鐘數是整段路，不是走路
        pending.far = pending.far || !!leg.Far
        pending.meters += Number(leg.Meters) || 0
        pending.toUid = leg.To?.StationUID
        pending.walk += Number(leg.Minutes) || 0
        pending.where = walkTarget(journey, leg, i) || pending.where
        pending.videos.push(...(leg.Videos || []))
      }
    })
    if (pending && lastRide) {
      items.push({
        kind: 'xfer',
        edge: 'end',
        walk: pending.walk,
        wait: 0,
        minutes: pending.walk,
        from: hm(lastRide.ArrivalMinute),
        to: hm((lastRide.ArrivalMinute ?? 0) + pending.walk),
        where: pending.where,
        via: pending.via,
        videos: pending.videos,
        far: pending.far,
        meters: pending.meters,
        endName: pending.toName || '',
        endUid: pending.toUid || '',
      })
    }
    return items
  }

  return {
    t,
    nameOf,
    legsOf,
    tagLabels,
    fareTotal,
    dayMark,
    formatDuration,
    durText,
    legColor,
    legLineName,
    legOtherLines,
    walkTarget,
    trainTypeText,
    frontSign,
    plateText,
    legFare,
    odText,
    viaText,
    placeName,
    timelineItems,
    isRail,
    systemOf,
    hm,
  }
}
