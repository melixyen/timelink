import { ref } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'
import { isDate } from '@/utils/busTimetable'

/**
 * 車站的全日發車（/txapi/app_station/timetable?station=&week=，不帶時段＝整個營運日）。
 * 車站路線表與車站時刻表共用同一份：依「車站｜星期」快取，從路線表點進時刻表、再回來都不重查。
 * week 也可以是日期 YYYY-MM-DD（例假日：查那一天的假日班表）；省略時後端用現在的營運日（回應的 meta.week 是哪一天）
 */
export const useStationTimetableStore = defineStore('stationTimetable', () => {
  const cache = ref({})
  const pending = new Map()

  function keyOf(station, week) {
    return `${station}|${week === null || week === undefined || week === '' ? 'now' : week}`
  }

  function get(station, week) {
    return cache.value[keyOf(station, week)] || null
  }

  async function load(station, week) {
    const key = keyOf(station, week)
    if (cache.value[key]) return cache.value[key]
    if (pending.has(key)) return pending.get(key)
    const p = (async () => {
      const params = { station }
      if (week !== null && week !== undefined && week !== '') params[isDate(week) ? 'date' : 'week'] = week
      const res = await api.stationTimetable(params)
      const out = { data: res.data || null, meta: res.meta || {} }
      // 不帶星期查到的結果也記在那一天底下，之後切到同一天不重查；今天是例假日時不記（選星期幾看的是平常的時刻表）
      const w = out.meta.service_holiday ? null : out.meta.week
      cache.value = { ...cache.value, [key]: out, ...(Number.isInteger(w) ? { [keyOf(station, w)]: out } : {}) }
      return out
    })()
    pending.set(key, p)
    try {
      return await p
    } finally {
      pending.delete(key)
    }
  }

  return { cache, get, load }
})
