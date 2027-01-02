#!/usr/bin/env node
/**
 * AI 助理的實測：每一題的回答用前端同一份程式解析指令、查站碼、算出網址與表單值，和 questions.mjs 的預期比對。
 * 回答從哪裡來有兩種，都會消耗 token，跑之前先問過開發者要用哪一種、跑哪些題：
 *   AI 代理作答：--list 印出題目與當時的畫面（不印標準答案）→ 只照 server/libs/txapi/ai/prompt/ 的文件作答，存成 JSON → --answers=檔案 核對，不連 LLM 服務
 *   問真的 LLM 服務：不加這兩個選項，用前端同一份連線程式（ai/client.js）
 *
 *   TDX_BASE=http://127.0.0.1:8098 [TDX_PAT=<後臺 PAT，不受次數限制>] node --import ./tests/bus/_setup/register.mjs tests/ai/ask_llm.mjs [選項]
 *   --only=r01,b0   只跑代號符合開頭的題目
 *   --jobs=4        同時幾題（預設 4）
 *   --repeat=1      每題問幾次（LLM 每次回答不一定相同）
 *   --save=檔案     把每題的原始回應與結果存成 JSON
 *   --list          只印題目：代號、問句、之前的對話、送給 LLM 的畫面。第二句（按了提供位置，或再打一句），代號是「題號.2」
 *   --answers=檔案  核對寫好的回答：{ "h01": { "reply": "回話", "steps": [指令…] } }，只核對檔案裡有的題目
 * 怎麼連看後端的設定 AI_CHAT_DIRECT，和網頁一樣：true＝每題換一張短效 token、直接呼叫聊天機器人服務；false＝經過 /txapi/app_ai/chat。
 * 要經過 HTTP 代理才能對外時，加上環境變數 NODE_USE_ENV_PROXY=1
 * 不放進 npm test。結束碼：有題目不符合時 1
 */
import { readFileSync, writeFileSync } from 'node:fs'
import { cardText } from '@/ai/cards'
import { createAiClient } from '@/ai/client'
import { fetchToken } from '@/ai/direct'
import { normalizeSteps } from '@/ai/steps'
import { edgeEstimates, splitTrip, WORTH } from '@/ai/journey'
import { askedRow, planHref, planStep } from '@/ai/plan'
import { distance, findStation, nameOf, positionInText, sameName, systemCodes } from '@/ai/resolve'
import { buildState } from '@/ai/state'
import { OD_RADIUS_DEFAULT } from '@/utils/busOd'
import { nextSlot } from '@/utils/nextSlot'
import { taipeiNow } from '@/utils/serviceDay'
import { isRailEnd } from '@/utils/tripEnd'
import { viasOf } from '@/utils/via'
import { QUESTIONS } from './questions.mjs'

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.replace(/^--/, '').split('=')))
const BASE = (process.env.TDX_BASE || '').replace(/\/+$/, '')
if (!BASE) {
  console.error('要設定 TDX_BASE')
  process.exit(2)
}
const ANSWERS = args.answers ? JSON.parse(readFileSync(args.answers, 'utf8')) : null
const HEAD = { Origin: process.env.AI_ORIGIN || 'http://localhost', ...(process.env.TDX_PAT ? { Authorization: `Bearer ${process.env.TDX_PAT}` } : {}) }

const cache = new Map()
function api(path, params) {
  const url = `${BASE}/txapi/${path}?${new URLSearchParams(params || {})}`
  if (!cache.has(url)) {
    cache.set(url, fetch(url, { headers: HEAD }).then(async (r) => {
      const j = await r.json()
      if (!j.ok) throw new Error(`${path}: ${j.errorMsg}`)
      return j.data
    }))
  }
  return cache.get(url)
}
const stations = (await api('public_station/list')).stations

/** 同時問好幾題：每題用自己的連線，提示文件共用一份 */
async function connect() {
  const res = await fetch(`${BASE}/txapi/public_info/init`, { headers: HEAD })
  const { Ai: info, transports } = (await res.json()).data
  if (!info) throw new Error('後端沒有啟用 AI 助理')
  const client = createAiClient(info, {
    hasBus: () => transports.some((x) => x.Transport === 'bus'),
    loadPrompt: async () => ({ data: await api(info.Direct.Prompt.split('/txapi/')[1]) }),
    loadToken: (signal) => fetchToken(`${BASE}${info.Direct.Token}`, { signal, headers: HEAD }),
    chatUrl: `${BASE}${info.Chat}`,
    headers: HEAD,
  })
  if (info.Direct && !(await client.hello())) throw new Error('聊天機器人服務連不上')
  return client
}

/** '@台鐵/台北' → StationUID（系統裡站名完全相同的那一站） */
function code(v) {
  if (typeof v !== 'string' || !v.startsWith('@')) return v
  const [sys, ...rest] = v.slice(1).split('/')
  const name = rest.join('/')
  const s = findStation(stations.filter((x) => systemCodes(sys).includes(x.System)), name)
  if (!s) throw new Error(`題目的站名找不到：${v}`)
  return s.StationUID
}
const matches = (want, got) => {
  if (want === null) return got === undefined || got === ''
  if (Array.isArray(want)) return want.some((w) => matches(w, got))
  // '@*/台北'：任一系統的同名車站
  if (typeof want === 'string' && want.startsWith('@*/')) return stations.some((s) => s.StationUID === got && sameName(s.StationName?.Zh_tw, want.slice(3)))
  if (want instanceof RegExp) return want.test(String(got ?? ''))
  return String(code(want)) === String(got ?? '')
}

/** 旅程的表單值 → 查詢參數，和 stores/tripSearch.js 的 look 送出去的一樣 */
function tripParams(v, scope) {
  const q = { use: v.use || 'rail,bus', week: v.week, ...(v.day ? { [v.day]: 1 } : { search_time: v.time, by: v.by }), extra: v.use === 'bus' ? v.extra & 4 : v.extra, limit: 10 }
  for (const k of ['from', 'to', ...viasOf(v)]) {
    if (v[k]) q[k] = v[k]
    if (!isRailEnd(v[k]) && v[`${k}Text`]) q[`${k}_text`] = v[`${k}Text`]
    if (scope[k]) q[`${k}_scope`] = scope[k]
  }
  if (v.use !== 'rail') q.r = v.r
  if (v.max !== '') q.max_transfers = v.max
  if (v.use !== 'rail' && !viasOf(v).length && v.trunk) Object.assign(q, { trunk: 'coach' }, v.trunk !== 'coach' && { trunk_route: v.trunk })
  return q
}

/** 題目的畫面 → 操作計畫要的資料，和 stores/assistant.js 的 env 同一形狀。trips：方案查詢打了幾次；一句話一次，地標查不到或接不上公車時才多查一次 */
function envOf(ctx = {}, trips = { n: 0 }) {
  const now = taipeiNow()
  const slot = nextSlot(now)
  const home = ctx.page === 'home'
  const form = { mode: 'traveler', from: 'TRA-1000', to: 'TRA-0960', week: slot.week, time: slot.time, start: '07:00', end: '09:00', by: 'dep', sort: 'arrival', extra: 0 }
  // 首頁的旅程才有的欄位（stores/tripSearch.js）
  if (home) Object.assign(form, { fromText: '', toText: '', use: '', r: OD_RADIUS_DEFAULT, max: '', trunk: '', day: '' })
  for (const [k, v] of Object.entries(ctx.form || {})) form[k] = code(v)
  return {
    now, form, home, searched: !!ctx.searched, fromChosen: !!ctx.form?.from, hasBus: true, maxRange: 180,
    stations: async () => stations,
    stationSearch: async (q) => (await api('public_station/search', { q, limit: 5 })).stations,
    busRoutes: async (q) => (await api('public_bus_route/search', { q, limit: 100 })).Routes || [],
    busStops: async (q, first) => (await api('public_bus_stop/search', { q, limit: 100, ...(first && { first }) })).Groups || [],
    busRoute: async (uid) => api('public_bus_route/detail', { route: uid }),
    planned: ctx.planned ? Object.fromEntries(Object.entries(ctx.planned).map(([k, v]) => [k, v?.code ? { ...v, code: code(v.code) } : v])) : null,
    position: ctx.position ? { lat: ctx.position[0], lon: ctx.position[1] } : null,
    nearestMax: 10000,
    trips: async (v, scope) => (trips.n++, { data: await api('app_trip/trips', tripParams(v, scope)) }),
  }
}
/** 送給 LLM 的目前畫面：和網頁用同一支 buildState，只有查詢結果直接寫成文字列 */
function stateOf(ctx, env) {
  const stationZh = (uid) => nameOf(stations.find((x) => x.StationUID === uid))
  const s = buildState({
    page: ctx.page || 'search',
    lang: ctx.noLang ? undefined : ctx.lang || 'zh-TW',
    browserLang: ctx.browser || 'zh-TW',
    form: env.form,
    searched: env.searched,
    // 表單上原本的站是預設站，題目有寫的才是用戶選的
    chosen: { from: !!ctx.form?.from, to: !!ctx.form?.to },
    journeys: [],
    stationZh,
    now: env.now,
    position: env.position,
    plans: env.planned ? [askedRow(env.planned, stationZh), ...ctx.plans] : ctx.plans,
    auto: ctx.auto,
  })
  return ctx.results ? { ...s, results: ctx.results } : s
}

/** 題目 → 服務的回答 */
const answered = new Map()

const here = (at) => `我現在的座標位置是 ${at.map((x) => x.toFixed(4)).join(', ')}`
let retried = 0
async function ask(item, tries = 0) {
  const ctx = { ...item.ctx }
  const given = positionInText(item.q)
  if (given) ctx.position = [given.lat, given.lon]
  const trips = { n: 0 }
  const env = { ...envOf(ctx, trips), text: item.q }
  const started = Date.now()
  let body
  try {
    const mine = ANSWERS?.[item.id]
    if (ANSWERS && !mine) throw new Error(`沒有 ${item.id} 的回答`)
    const res = mine ? { reply: mine.reply, data: { steps: mine.steps || [] } } : await (await connect()).send(item.q, stateOf(ctx, env), ctx.history || [])
    body = { success: true, reply_chat: res.reply, data: res.data }
  } catch (e) {
    body = { success: false, errorCode: e.code, errorMsg: e.message, wait: Number(e.vars?.retry) || 0 }
  }
  const ms = Date.now() - started
  // 聊天機器人服務本身暫時失敗（LLM 供應商限流）：不是答錯，停一下再問，最多兩次；次數最後會列出來
  if (!body.success && [50220, 42906].includes(body.errorCode) && tries < 2) {
    retried += 1
    await new Promise((r) => setTimeout(r, Math.max(8000 * (tries + 1), body.wait * 1000)))
    return ask(item, tries + 1)
  }
  if (!body.success) return { ms, bad: [`沒有回應：${body.errorCode} ${body.errorMsg || ''}`], body }
  answered.set(item, body)
  const steps = normalizeSteps(body.data)
  const effects = []
  let error = null
  let choices = []
  let need = null
  let cards = []
  let found = null
  let note = null
  let options = []
  let asked = null
  for (const s of steps) {
    const p = await planStep(s, env)
    effects.push(...p.effects)
    if (p.error) error = p.error
    if (p.choices) choices = p.choices
    if (p.ask?.key === 'locate') need = p.ask.step
    if (p.cards) cards = p.cards
    if (p.found) found = p.found.res.data
    if (p.asked) asked = p.asked
    if (p.note) note = p.note
    if (p.options) options = p.options
  }
  const out = { ms, body, trips: trips.n, steps, effects, error, choices, need, cards, found, note, options, href: planHref(effects) }
  out.bad = judge(item.expect, { q: item.q, ...out })
  if (item.then) {
    // 帶著剛才真的對話接著說：用戶按了按鈕（把座標代送出去），或自己再打一句
    const { at, q } = item.then
    const history = [...(ctx.history || []), { role: 'user', text: item.q }, { role: 'assistant', text: body.reply_chat || '' }]
    // 剛列過小卡的，和網頁一樣附上那次的條件，接著改的就是它
    const listed = asked && cards.length ? { planned: asked, plans: cards.map((c, i) => `${i + 1}. ${cardText(c)}`) } : {}
    out.next = await ask({ id: `${item.id}.2`, q: q || here(at), ctx: { ...item.ctx, ...listed, history, auto: !!at }, expect: item.then.expect })
    out.bad.push(...out.next.bad.map((b) => `第二句：${b}`))
  }
  return out
}

/** 有好幾種都算對的題目（expect 是陣列）：符合其中一種就好，都不符合時列出最接近的那一種差在哪裡 */
const judge = (expect, r) => [expect].flat().map((x) => check(x, r)).sort((a, b) => a.length - b.length)[0]

/** 卡片搭的火車捷運：a、b 是上車、下車的車站，w、time、by 是查詢的條件（題目用這些名稱核對） */
function railOf(c) {
  const trip = splitTrip(c)
  if (!trip.rail) return null
  const { w, time, by, noh, noe } = c.open.query
  const legs = trip.rides.filter((l) => l.Mode !== 'bus')
  return { a: legs[0].From.StationUID, b: legs.at(-1).To.StationUID, w, time, by, noh, noe, legs }
}

function check(x, r) {
  const bad = []
  const route = [...r.effects].reverse().find((e) => e.type === 'route')
  const reply = r.body.reply_chat || ''
  if (!reply) bad.push('沒有回話')
  // 用繁體中文問的，不能夾簡體字
  if (/[這從點樣們嗎麼會請車東灣]/.test(r.q) && /[这从发车点东么样时国铁钟请问给应该们个为会说话边过还进远运达转预计钱费买换语设开关网页询机场务两见现实际长电处报书让认识谢听读较轻轨]/.test(reply)) bad.push('回話夾雜簡體字')
  if (x.none && r.effects.length) bad.push('不該有動作')
  if (r.trips > 2) bad.push(`方案查了 ${r.trips} 次`)
  if (x.plan) {
    const p = r.steps.find((s) => s.method === 'trip_plan')?.params
    if (!p) bad.push('沒有用 trip_plan')
    else for (const [k, v] of Object.entries(x.plan)) if (!matches(v, p[k])) bad.push(`trip_plan ${k}=${p[k]}（應為 ${v}）`)
  }
  if (x.trip) {
    if (!r.cards.length) bad.push('沒有列小卡')
    else for (const [k, v] of Object.entries(x.trip)) if (!matches(v, r.cards[0].open.query[k])) bad.push(`小卡 ${k}=${r.cards[0].open.query[k]}（應為 ${v}）`)
    if (route) bad.push(`不該換頁 ${route.path}`)
  }
  for (const [k, [lat, lon]] of Object.entries(x.near || {})) {
    const at = r.found?.[k === 'from' ? 'From' : 'To']?.Position
    const meters = at ? Math.round(distance({ lat, lon }, { lat: at.Lat, lon: at.Lon })) : null
    if (meters === null || meters > 3000) bad.push(`${k} 找到的地方相差 ${meters} 公尺`)
  }
  // 說了要在哪裡轉車：小卡裡要有真的在每個經由站都下車換車的，不能全是坐過去；bus＝換的是公車
  if (x.change) {
    const real = r.cards.filter((c) => c.Vias?.length && !c.Vias.some((v) => v.Through))
    if (!real.length) bad.push('沒有真的在經由站換車的方案')
    else if (x.change === 'bus' && !real.some((c) => c.Legs.some((l) => l.Mode === 'bus' && l.DepartureMinute >= c.Vias.at(-1).ArrivalMinute))) bad.push('沒有在經由站轉公車的方案')
  }
  if (x.reply && !x.reply.test(reply)) bad.push(`回話不符 ${x.reply}`)
  if (x.notReply && x.notReply.test(reply)) bad.push(`回話不該有 ${x.notReply}`)
  if (x.ask !== undefined) {
    if (!!x.ask !== !!r.need) bad.push(x.ask ? '沒有請用戶提供位置' : '不該再要位置')
    else for (const [k, v] of Object.entries(x.ask || {})) if (!matches(v, r.need.params[k])) bad.push(`記住的目的地 ${k}=${r.need.params[k]}（應為 ${v}）`)
  } else if (r.need) bad.push('不該要位置')
  for (const k of ['rail', 'bus']) {
    const n = r.cards.filter((c) => splitTrip(c).rail === (k === 'rail')).length
    const want = x.cards?.[k]
    if (want === 0 ? n : want && n < want) bad.push(`${k} 卡片 ${n} 張（應為 ${want}）`)
  }
  const rails = r.cards.map(railOf).filter(Boolean)
  for (const [k, v] of Object.entries(x.cards?.first || {})) if (!matches(v, rails[0]?.[k])) bad.push(`第一張鐵路卡片 ${k}=${rails[0]?.[k]}（應為 ${v}）`)
  if (x.options && r.options.length < x.options) bad.push(`選項 ${r.options.length} 個（至少 ${x.options}）`)
  if (x.busOnly && !(r.cards.length && r.cards.every((c) => !splitTrip(c).rail))) bad.push('不是只有公車')
  if (x.goal !== undefined && !matches(x.goal, rails[0]?.b)) bad.push(`坐到 ${rails[0]?.b}（應為 ${x.goal}）`)
  if (x.by && r.cards.some((c) => c.by !== x.by)) bad.push(`卡片不是用 ${x.by} 查的`)
  const worth = WORTH[x.prefer]
  if (worth && (!r.cards.length || worth(r.cards[0]) > Math.min(...r.cards.map(worth)))) bad.push(`第一張不是 ${x.prefer}`)
  if (x.noHsr && (!rails.length || rails.some((c) => c.noh !== '1' || c.legs.some((l) => l.System === 'THSR')))) bad.push('沒有排除高鐵')
  if (x.noExpress && (!rails.length || rails.some((c) => c.noe !== '1'))) bad.push('沒有排除對號車')
  if (x.unsure && r.note?.key !== 'guess' && r.error?.key !== 'placeNotFound') bad.push('沒有說找不到，也沒有標明車站是推測的')
  if (x.none && r.cards.length) bad.push('不該有方案')
  if (!x.unsure && (Array.isArray(x.error) ? !x.error.includes(r.error?.key) : (x.error || null) !== (r.error?.key || null))) bad.push(`錯誤 ${r.error?.key || '無'}（應為 ${x.error || '無'}）`)
  if (x.path && !(x.path instanceof RegExp ? x.path.test(route?.path || '') : x.path === route?.path)) bad.push(`頁面 ${route?.path}（應為 ${x.path}）`)
  for (const [k, v] of Object.entries(x.query || {})) if (!matches(v, route?.query?.[k])) bad.push(`網址 ${k}=${route?.query?.[k]}（應為 ${v}）`)
  if (x.form) {
    const f = r.effects.find((e) => e.type === 'railForm')?.values || {}
    for (const [k, v] of Object.entries(x.form)) if (!matches(v, f[k])) bad.push(`表單 ${k}=${f[k]}（應為 ${v}）`)
  }
  if (x.sort && !matches(x.sort, r.effects.find((e) => e.type === 'railSort')?.value)) bad.push(`排序 ${r.effects.find((e) => e.type === 'railSort')?.value}（應為 ${x.sort}）`)
  if (x.locale && r.effects.find((e) => e.type === 'locale')?.lang !== x.locale) bad.push('沒有切換語言')
  if (x.pref !== undefined && r.effects.find((e) => e.type === 'pref')?.value !== x.pref) bad.push('沒有改偏好')
  if (x.choices && r.choices.length < x.choices) bad.push(`選項 ${r.choices.length} 個（至少 ${x.choices}）`)
  if (x.routeOrList && !(route?.path.startsWith('/bus/route/') || route?.query?.q === x.routeOrList)) bad.push(`不是路線 ${x.routeOrList}`)
  if (x.city && !(route?.query?.c?.startsWith(x.city) || route?.path.startsWith(`/bus/stop/${x.city}`))) bad.push(`不是先列 ${x.city} 的`)
  if (x.stopName && !(route?.path.startsWith('/bus/stop/') || (route?.query?.m === 'stop' && x.stopName.test(route.query.q)))) bad.push('不是那個站牌')
  return bad
}

const only = args.only ? args.only.split(',') : null
const list = QUESTIONS.filter((x) => (!only || only.some((o) => x.id.startsWith(o))) && (!ANSWERS || ANSWERS[x.id])).flatMap((x) => Array(Number(args.repeat) || 1).fill(x))
if ('list' in args) {
  for (const { id, q, ctx, then } of list) {
    console.log(JSON.stringify({ id, q, history: ctx?.history, state: stateOf(ctx || {}, envOf(ctx)) }))
    if (then) console.log(JSON.stringify({ id: `${id}.2`, q: then.q || here(then.at) }))
  }
  process.exit(0)
}
const out = new Array(list.length)
let next = 0
await Promise.all(Array.from({ length: Number(args.jobs) || 4 }, async () => {
  while (next < list.length) {
    const i = next++
    // 問過就算一題：後面查方案失敗時回答也要留著，用 --answers 再判斷一次，不必重問
    out[i] = await ask(list[i]).catch((e) => ({ bad: [`例外 ${e.message}`], body: answered.get(list[i]) }))
  }
}))
let fail = 0
out.forEach((r, i) => {
  const x = list[i]
  if (r.bad.length) fail += 1
  console.log(`${r.bad.length ? '✗' : '✓'} ${x.id} ${x.q}`)
  console.log(`    ${r.steps?.map((s) => `${s.method} ${JSON.stringify(s.params)}`).join(' ＋ ') || '（只回話）'}`)
  console.log(`    ${r.href ? `#${r.href}　` : ''}「${r.body?.reply_chat || ''}」`)
  for (let n = r; n; n = n.next) {
    if (n !== r) console.log(`    第二句 ${n.steps?.map((s) => `${s.method} ${JSON.stringify(s.params)}`).join(' ＋ ')}　「${n.body?.reply_chat || ''}」${n.error ? `　${n.error.key}` : ''}`)
    if (n.note?.key === 'guess') console.log(`      推測：${n.note.place} → ${n.note.station.StationName.Zh_tw} ${n.note.station.StationUID}`)
    for (const c of n.cards || []) {
      const est = edgeEstimates(c)
      const legText = (l) => {
        if (l.Type !== 'ride') return `${l.Far ? '自行前往' : '走'} ${Math.round(l.Meters || 0)}m`
        return l.Mode === 'bus' ? `公車 ${l.LineName?.Zh_tw} ${l.From.StationName?.Zh_tw}→${l.To.StationName?.Zh_tw}` : `${l.From.StationUID}→${l.To.StationUID}`
      }
      console.log(`      ・第 ${c.open.query.card} 筆 ${est.from ? '約' : ''}${c.DepartureTime}→${est.to ? '約' : ''}${c.ArrivalTime} 轉乘 ${c.TransferCount} $${c.Fare?.Total}　${c.Legs.map(legText).join('、')}`)
    }
  }
  for (const b of r.bad) console.log(`    → ${b}`)
})
const ms = out.map((r) => r.ms || 0).sort((a, b) => a - b)
console.log(`\n${list.length} 題，${list.length - fail} 題符合，${fail} 題不符合；回應時間中位數 ${ms[ms.length >> 1]} ms，最長 ${ms[ms.length - 1]} ms；服務暫時失敗重問 ${retried} 次`)
if (args.save) writeFileSync(args.save, JSON.stringify(out.map((r, i) => ({ id: list[i].id, q: list[i].q, ...r })), null, 1))
process.exit(fail ? 1 : 0)
