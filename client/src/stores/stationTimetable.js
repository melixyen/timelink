import { ref } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'

/**
 * 車站的全日發車（/txapi/app_station/timetable?station=&week=，不帶時段＝整個營運日）。
 * 車站路線表與車站時刻表共用同一份：依「車站｜星期」快取，從路線表點進時刻表、再回來都不重查。
 * week 省略時後端用現在的營運日（回應的 meta.week 是哪一天）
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
      if (week !== null && week !== undefined && week !== '') params.week = week
      const res = await api.stationTimetable(params)
      const out = { data: res.data || null, meta: res.meta || {} }
      // 不帶星期查到的結果也記在那一天底下，之後切到同一天不重查
      const w = out.meta.week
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
