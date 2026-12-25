/**
 * 完整動線（#/trip）的查詢條件與結果。網址是唯一的來源：表單送出、AI 助理的卡片都只是換網址，頁面再照網址查（show）。
 * 起點、終點各是 { text, station, place, scope, lat, lon }：text 是輸入框裡的字，其他是選到的（車站、站牌或地點、座標），
 * 自己打字沒有選的，送出時才認（車站名字完全符合才當車站，其他當地點，由後端用站牌資料找）。
 */
import { reactive, ref } from 'vue'
import { defineStore } from 'pinia'
import { waitTurn } from '@/ai/wait'
import { exactStation } from '@/ai/resolve'
import { api } from '@/api/txapi'
import { t } from '@/i18n'
import { usePublicStationStore } from '@/stores/publicStation'
import { apiErrorText } from '@/utils/apiError'
import { nextSlot } from '@/utils/nextSlot'
import { isTripQuery, tripKey, tripLink, tripParams } from '@/utils/trip'

const KEEP = 8
const pad = (n) => String(n).padStart(2, '0')
export const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
export const emptyEnd = () => ({ text: '', station: '', place: '', scope: '', lat: '', lon: '' })

/** 現在之後最近的 5 分鐘刻度；過了 23:55 是隔天 */
export function nowSlot(now = new Date()) {
  const { time, week } = nextSlot(now)
  return { time, date: ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() + (week === now.getDay() ? 0 : 1))) }
}

export const useTripStore = defineStore('trip', () => {
  const stations = usePublicStationStore()
  /** when：dep 出發、arr 抵達、first 首班車、last 末班車 */
  const form = reactive({ from: emptyEnd(), to: emptyEnd(), ...nowSlot(), when: 'dep', only: '', prefer: '', noHsr: false, noExpress: false, max: '' })
  const params = ref(null)
  const data = ref(null)
  const meta = ref(null)
  const loading = ref(false)
  const error = ref('')
  /** 離開這一頁時的網址參數與捲動位置：回來時還是最後那次的結果 */
  const last = ref(null)
  const kept = new Map()
  let seq = 0

  /** 查過的結果留著：從 AI 助理的卡片點過來、按上一頁時不必再查一次 */
  function remember(p, result) {
    const key = tripKey(tripLink(p, result.data.At).query)
    kept.delete(key)
    kept.set(key, result)
    while (kept.size > KEEP) kept.delete(kept.keys().next().value)
  }

  /** 查詢條件 → 表單 */
  async function fill(p) {
    await stations.ensureLoaded().catch(() => {})
    for (const side of ['from', 'to']) {
      const get = (k) => p[side + k] || ''
      const end = { ...emptyEnd(), station: get(''), place: get('_place'), scope: get('_scope'), lat: get('_lat'), lon: get('_lon') }
      end.text = end.place || (end.station ? stations.stationName(end.station) : t('bus.od.here'))
      form[side] = end
    }
    const slot = nowSlot()
    form.date = p.date || slot.date
    form.time = /^\d/.test(p.time || '') ? p.time.padStart(5, '0') : slot.time
    form.when = ['first', 'last'].includes(p.time) ? p.time : p.by === 'arr' ? 'arr' : 'dep'
    Object.assign(form, { only: p.only || '', prefer: p.prefer || '', noHsr: p.no_hsr === '1', noExpress: p.no_express === '1', max: p.max_transfers || '' })
  }

  /** 表單 → 查詢條件；起點或終點沒填回 null */
  async function read() {
    const out = {}
    for (const side of ['from', 'to']) {
      const end = form[side]
      const text = end.text.trim()
      if (!text) return null
      if (!end.station && !end.place && !end.lat) {
        const s = exactStation(await stations.ensureLoaded(), text)
        if (s) end.station = s.StationUID
        else end.place = text
      }
      Object.assign(out, { [side]: end.station, [`${side}_place`]: end.place, [`${side}_scope`]: end.scope, [`${side}_lat`]: end.lat, [`${side}_lon`]: end.lon })
    }
    const edge = form.when === 'first' || form.when === 'last'
    return tripParams({
      ...out, date: form.date, time: edge ? form.when : form.time, by: form.when === 'arr' ? 'arr' : 'dep', only: form.only, prefer: form.prefer,
      no_hsr: form.noHsr && form.only !== 'hsr' ? '1' : '', no_express: form.noExpress ? '1' : '', max_transfers: form.max,
    })
  }

  /**
   * 照網址顯示：沒有起訖時是空白的頁面，有的話填好表單並查詢；畫面上已經是這個查詢的結果時沿用。again：同樣的條件也重查（按「尋找」）
   * @returns {Promise<boolean>} 這次有結果可以看（等的時候換了別的查詢、失敗時是 false）
   */
  async function show(query, again = false) {
    const p = tripParams(query)
    const my = ++seq
    error.value = ''
    if (!isTripQuery(p)) {
      params.value = data.value = null
      loading.value = false
      return false
    }
    const key = tripKey(p)
    if (!again && data.value && tripKey(params.value) === key) {
      loading.value = false
      await fill(p)
      return my === seq
    }
    params.value = p
    data.value = null
    loading.value = true
    await fill(p)
    if (my !== seq) return false
    try {
      let hit = again ? null : kept.get(key)
      if (!hit) {
        const res = await waitTurn(() => api.tripPlan(p), { stopped: () => my !== seq })
        hit = { data: res.data, meta: res.meta }
        kept.set(key, hit)
        remember(p, hit)
      }
      if (my !== seq) return false
      data.value = hit.data
      meta.value = hit.meta || null
      return true
    } catch (e) {
      if (my === seq) error.value = apiErrorText(e)
      return false
    } finally {
      if (my === seq) loading.value = false
    }
  }

  return { form, params, data, meta, loading, error, last, remember, read, show }
})
