/**
 * AI 助理的操作指令（LLM 回的 data.steps）：檢查與整理。指令表的說明在後端 server/libs/txapi/ai/prompt/commands.md，
 * 兩邊要一起改。LLM 的輸出不可信：不認得的 method、參數、值一律丟掉，不會原樣拿去組網址。
 */

import { COUNTIES } from '@/ai/resolve'
import { VIA_MAX } from '@/utils/via'

export const MAX_STEPS = 4
export const HERE = '@here'

const LANGS = ['zh-TW', 'zh-CN', 'en', 'ja', 'th-TH', 'vi-VN', 'id-ID', 'es-ES', 'ko-KR']

const text = (v) => {
  if (typeof v !== 'string' && typeof v !== 'number') return undefined
  const s = String(v).trim().slice(0, 40)
  return s && !/^(null|undefined|none|n\/a)$/i.test(s) ? s : undefined
}
const bool = (v) => (v === true || v === 'true' ? true : v === false || v === 'false' ? false : undefined)
const oneOf = (...list) => (v) => (list.includes(v) ? v : undefined)
const hm = (v) => {
  const m = /^(\d{1,2}):(\d{2})$/.exec(String(v ?? '').trim())
  if (!m) return undefined
  const h = Number(m[1])
  const min = Number(m[2])
  if (h > 24 || min > 59) return undefined
  return `${String(h % 24).padStart(2, '0')}:${m[2]}`
}
const time = (v) => (['now', 'first', 'last'].includes(v) ? v : hm(v))
/** YYYY-MM-DD 而且是真的有這一天 */
const date = (v) => {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(v ?? '').trim())
  if (!m) return undefined
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]))
  return d.getMonth() === Number(m[2]) - 1 && d.getDate() === Number(m[3]) ? m[0] : undefined
}

/** 給用戶點的選項：2～6 個不重複的短句 */
const options = (v) => {
  if (!Array.isArray(v)) return undefined
  const list = [...new Set(v.map(text).filter(Boolean))].slice(0, 6)
  return list.length >= 2 ? list : undefined
}
const PREFER = oneOf('fastest', 'shortest', 'transfers', 'cheapest')
/** 最多轉幾次（範圍同後端 app_trip/trips） */
const changes = (v) => (/^[0-5]$/.test(String(v ?? '').trim()) ? Number(v) : undefined)
/** 在哪個縣市的可能性 { TPE: 0.85, TNN: 0.1 }：由大到小最多五個，太小的、不認得的代碼不收 */
const area = (v) => {
  if (!v || typeof v !== 'object' || Array.isArray(v)) return undefined
  const list = Object.entries(v).map(([c, n]) => [c.trim().toUpperCase(), Math.round(Number(n) * 100) / 100]).filter(([c, n]) => COUNTIES.includes(c) && n >= 0.05 && n <= 1)
  return list.length ? Object.fromEntries(list.sort((a, b) => b[1] - a[1]).slice(0, 5)) : undefined
}
/** 經由站：照順序最多三個 { name, system, place, area }，名稱和起訖一樣分車站、地點；[] 是不要經由了 */
const vias = (v) => {
  if (v === undefined || v === null) return undefined
  const list = (Array.isArray(v) ? v : [v]).map((x) => {
    const { name, system, place, area: at } = x && typeof x === 'object' ? x : { name: x }
    return Object.fromEntries(Object.entries({ name: text(name), system: text(system), place: text(place), area: area(at) }).filter(([, y]) => y !== undefined))
  }).filter((x) => x.name || x.place)
  return list.length || (Array.isArray(v) && !v.length) ? list.slice(0, VIA_MAX) : undefined
}
/** trip_plan 和 ask_location 共用：目的地、經由站、什麼時候、用戶明說的條件 */
const TRIP = {
  to: text, to_system: text, place: text, to_area: area, via: vias, date, time, by: oneOf('dep', 'arr'), only: oneOf('rail', 'bus', 'hsr', 'coach', 'all'),
  prefer: PREFER, no_hsr: bool, no_express: bool, no_coach: bool, max_transfers: changes,
}

/** method → 參數的檢查函式；required：至少要有其中一個；some：至少要有一個參數，不限哪一個 */
const SPEC = {
  // 起訖查詢只有這一個：新的查詢、改剛才那一次的條件都用它（怎麼分見 plan.js 的 planTrip）
  trip_plan: { params: { from: text, from_system: text, from_place: text, from_area: area, ...TRIP, end: hm, mode: oneOf('traveler', 'research'), submit: bool }, some: true },
  rail_sort: { params: { by: oneOf('default', 'fastest', 'shortest', 'transfers', 'cheapest') }, required: ['by'] },
  station: { params: { name: text, system: text, date }, required: ['name'] },
  bus_route: { params: { name: text, city: text, view: oneOf('timetable'), board: text }, required: ['name'] },
  bus_stop: { params: { name: text, area }, required: ['name'] },
  ask_location: { params: TRIP },
  ask_options: { params: { options }, required: ['options'] },
  open_page: {
    params: {
      page: oneOf('home', 'search', 'bus', 'stations', 'lines', 'about', 'preference'),
      section: oneOf('start', 'form', 'mode', 'result', 'trip', 'advanced', 'data'),
      tab: oneOf('route', 'stop', 'od'),
    },
    required: ['page'],
  },
  set_language: { params: { lang: oneOf(...LANGS) }, required: ['lang'] },
  set_preference: { params: { key: oneOf('show_plates'), value: bool }, required: ['key'] },
}
export const METHODS = Object.keys(SPEC)

/** 存在瀏覽器裡的指令（位置按鈕、重試要做的事）可能是舊版網頁存的：指令改過名字時當成 trip_plan（rail_search、bus_od 已經併進來），看不懂的回 null */
export function savedStep(step) {
  if (!step) return null
  return normalizeSteps([step])[0] || normalizeSteps([{ ...step, method: 'trip_plan' }])[0] || null
}

/** data（LLM 的輸出）→ 乾淨的 [{ method, params }]。也接受直接給陣列或單一個指令 */
export function normalizeSteps(data) {
  const raw = Array.isArray(data) ? data : Array.isArray(data?.steps) ? data.steps : data?.method ? [data] : []
  const out = []
  for (const s of raw) {
    const spec = Object.hasOwn(SPEC, s?.method) ? SPEC[s.method] : null
    if (!spec) continue
    const params = {}
    for (const [k, check] of Object.entries(spec.params)) {
      const v = check(s.params?.[k])
      if (v !== undefined) params[k] = v
    }
    if (spec.required && !spec.required.some((k) => params[k] !== undefined)) continue
    if (spec.some && !Object.keys(params).length) continue
    out.push({ method: s.method, params })
    if (out.length === MAX_STEPS) break
  }
  return out
}
