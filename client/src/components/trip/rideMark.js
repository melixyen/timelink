/**
 * 完整動線一段搭乘的顏色與英文簡寫：方案的時間軸和上方 tab 的線段用同一套
 */
import { isRail, systemOf } from '@/composables/useJourneyView'
import { usePublicLineStore } from '@/stores/publicLine'
import { lineIdOf } from '@/utils/routeCode'

const BUS = '#13284a'
const HIGHWAY = '#8b1e1e'
const OTHER = '#6b7a90'

/** 鐵路、捷運是路線色；公車分公路客運和市區公車 */
export function rideColor(mode, leg) {
  if (mode === 'rail') return usePublicLineStore().lineColor(leg.LineUID) || OTHER
  return leg.Scope === 'THB' ? HIGHWAY : BUS
}

/** 臺鐵 TRA、高鐵 THSR；捷運、輕軌是路線代號（BL、R…）；公車 BUS */
export function rideCode(mode, leg) {
  if (mode !== 'rail') return 'BUS'
  if (isRail(leg)) return systemOf(leg)
  return usePublicLineStore().lineMap.get(leg.LineUID)?.LineID || lineIdOf(leg.LineUID) || systemOf(leg)
}
