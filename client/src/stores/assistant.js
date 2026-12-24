import { computed, nextTick, ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'
import { createAiClient } from '@/ai/client'
import { normalizeSteps } from '@/ai/steps'
import { planHref, planStep } from '@/ai/plan'
import { buildState } from '@/ai/state'
import { formatPosition, nameOf, positionInText } from '@/ai/resolve'
import { cardText, cardView, distanceText, onwardText } from '@/ai/cards'
import { config } from '@/config'
import { i18n, setLocale, t } from '@/i18n'
import router from '@/router'
import { apiErrorText } from '@/utils/apiError'
import { busName, sortRoutes, sortStopGroups, useBusStore } from '@/stores/bus'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { usePublicStationStore } from '@/stores/publicStation'
import { useSearchStore } from '@/stores/search'
import { hasTransport } from '@/stores/transports'
import { useUserPreference } from '@/stores/userPreference'

/**
 * AI 助理（右下可拖動的圓球＋一對一聊天室）。
 *   start(info)  info 是 public_info/init 的 Ai；先呼叫 hello，後端確認連得上才把 ready 設成 true（圓球才出現）
 *   send(text)   送出一句話 → 後端 SSE 回覆 → 回話放進聊天室，操作指令（steps）轉成換頁、填表單、查詢
 * 對話存在 sessionStorage（同一個分頁重新整理還在，關掉分頁就沒有），不送到別的地方
 */
const STORAGE_KEY = 'timelink.ai.chat'
const KEEP = 60
const LOCATE_TIMEOUT = 10000
const RESULT_TIMEOUT = 30000
/** 對話裡的座標多久之後就不算「現在的位置」，要再問一次 */
const POSITION_KEEP = 30 * 60000
/** 方案卡片：每個車站查幾班來挑、最近的站牌要幾個 */
const PLAN_JOURNEYS = 10
const PLAN_STOPS = 3

function loadMessages() {
  try {
    const list = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]')
    return Array.isArray(list) ? list.filter((m) => m && typeof m.text === 'string' && ['user', 'assistant', 'error'].includes(m.role)).map((m) => (m.ask?.state === 'busy' ? { ...m, ask: { ...m.ask, state: '' } } : m)) : []
  } catch {
    return []
  }
}

export const useAssistantStore = defineStore('assistant', () => {
  const search = useSearchStore()
  const bus = useBusStore()
  const stationStore = usePublicStationStore()
  const pref = useUserPreference()

  const info = shallowRef(null)
  const ready = ref(false)
  const open = ref(false)
  const sending = ref(false)
  const messages = ref(loadMessages())
  const unread = ref(0)
  /** 請用戶注意的地方（元件負責捲過去並閃一下）：{ target: 'railForm', n } */
  const highlight = ref(null)
  /** 這一則回覆動了網頁：手機的聊天室蓋住整個畫面，元件看到 n 變了就縮回圓球讓用戶看結果 */
  const acted = ref(0)
  const maxLength = computed(() => Number(info.value?.MessageMax) || 300)
  const lastReply = computed(() => [...messages.value].reverse().find((m) => m.role !== 'user') || null)
  let client = null
  let nextId = Date.now()

  async function start(x) {
    if (!x?.Hello || !x?.Chat || info.value) return
    info.value = x
    try {
      const res = await api.aiHello(x.Hello)
      if (!res?.data?.Ready) return
      client = createAiClient(x)
      ready.value = true
    } catch {
      // 連不上聊天機器人：整個功能不顯示，網站其他部分照常
    }
  }

  function save() {
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(messages.value.slice(-KEEP)))
    } catch {
      /* 存不下就算了 */
    }
  }
  function add(m) {
    messages.value.push({ id: ++nextId, at: Date.now(), ...m })
    if (messages.value.length > KEEP) messages.value.splice(0, messages.value.length - KEEP)
    if (m.role !== 'user' && !open.value) unread.value += 1
    save()
  }
  function show() {
    open.value = true
    unread.value = 0
  }
  function hide() {
    open.value = false
  }
  function clear() {
    messages.value = []
    unread.value = 0
    save()
  }

  /** 用戶最近給的座標（按「取得所在位置」或自己打的） */
  function lastPosition() {
    const since = Date.now() - POSITION_KEEP
    for (const m of [...messages.value].reverse()) {
      if (m.role !== 'user' || m.at < since) continue
      const pos = positionInText(m.text)
      if (pos) return pos
    }
    return null
  }
  /** 剛列出的方案卡片，給 LLM 回答「哪個便宜」用；之後又聊了別的就不帶 */
  const recentPlans = () => (messages.value.slice(-4).reverse().find((m) => m.cards?.length)?.cards || []).map((c, i) => `${i + 1}. ${c.zh}`)

  // ---------------------------------------------------------------- 目前的畫面

  const stationZh = (uid) => nameOf(stationStore.stationMap.get(uid))

  function currentState(auto) {
    const r = router.currentRoute.value
    const q = r.query
    const b = {}
    if (r.name === 'bus') {
      if (r.params.kind === 'route') b.route = nameOf(bus.peekRoute(String(r.params.id).toUpperCase())?.Route)
      else if (r.params.kind === 'stop') b.query = nameOf(bus.peekStation(String(r.params.id).toUpperCase()))
      else {
        b.query = q.q && String(q.q)
        b.from = q.from && (bus.odLabels[q.from] || String(q.from))
        b.to = q.to && (bus.odLabels[q.to] || String(q.to))
      }
    }
    return buildState({
      page: r.name,
      lang: i18n.global.locale.value,
      browserLang: (navigator.languages?.length ? navigator.languages : [navigator.language]).slice(0, 3).join(', '),
      form: search.form,
      searched: search.searched,
      chosen: search.form.from !== config.defaultFromStation || search.form.to !== config.defaultToStation,
      journeys: search.visibleJourneys,
      stationZh,
      bus: b,
      now: new Date(),
      position: lastPosition(),
      plans: recentPlans(),
      auto,
    })
  }

  function locate() {
    return new Promise((resolve, reject) => {
      if (!navigator.geolocation) {
        reject(new Error('no geolocation'))
        return
      }
      navigator.geolocation.getCurrentPosition((p) => resolve({ lat: p.coords.latitude, lon: p.coords.longitude }), reject, {
        timeout: LOCATE_TIMEOUT,
        maximumAge: 60000,
      })
    })
  }

  const env = (text) => ({
    now: new Date(),
    text,
    form: { ...search.form },
    searched: search.searched,
    hasBus: hasTransport('bus'),
    maxRange: config.maxRangeMinutes,
    stations: async () => {
      await stationStore.ensureLoaded()
      return stationStore.stations
    },
    stationSearch: async (q) => (await api.stationSearch(q, 5)).data?.stations || [],
    busRoutes: async (q) => sortRoutes((await bus.searchRoutes(q))?.Routes || []),
    busStops: async (q) => sortStopGroups((await bus.searchStops(q))?.Groups || []),
    busRoute: (uid) => bus.getRoute(uid),
    routeUid: router.currentRoute.value.params.kind === 'route' ? String(router.currentRoute.value.params.id || '').toUpperCase() : '',
    position: lastPosition(),
    nearestMax: Number(info.value?.NearestMax) || 10000,
    journeys: async (v) => (await api.journeys({ from: v.from, to: v.to, week: v.week, search_time: v.time, by: v.by, extra: v.extra, limit: PLAN_JOURNEYS })).data?.journeys || [],
    busNearest: async (pos) => (await api.busStopNearest(pos.lat, pos.lon, PLAN_STOPS)).data?.Stations || [],
    busPlan: async (params) => (await api.busOdPlan({ ...params, limit: PLAN_JOURNEYS })).data?.Journeys || [],
  })

  // ---------------------------------------------------------------- 執行

  /** 等這次查詢的結果出來（before：動作之前的結果物件）；等不到就算了 */
  async function resultsAfter(before) {
    const until = Date.now() + RESULT_TIMEOUT
    while (Date.now() < until) {
      if (search.journeys !== before && !search.loading) return true
      await new Promise((r) => setTimeout(r, 100))
    }
    return false
  }

  async function perform(effects) {
    let before = null
    for (const e of effects) {
      if (e.type === 'railForm') Object.assign(search.form, e.values)
      else if (e.type === 'busLabel') bus.odLabels[e.spec] = e.label ? busName(e.label) : t('bus.od.here')
      else if (e.type === 'route') {
        const old = router.currentRoute.value
        before = search.journeys
        await router.push({ path: e.path, query: e.query })
        // 同一個網址：沒有重新查詢，後面的排序不必等
        if (router.currentRoute.value.fullPath === old.fullPath && search.searched) before = null
      } else if (e.type === 'railSort') {
        // 查詢會把排序重設，等結果出來才切；不擋住回話
        if (before) resultsAfter(before).then((ok) => ok && (search.quickSort = e.value))
        else search.quickSort = e.value
      } else if (e.type === 'locale') await setLocale(e.lang)
      else if (e.type === 'pref') pref[e.cat][e.key] = e.value
      else if (e.type === 'highlight') {
        await nextTick()
        highlight.value = { target: e.target, n: Date.now() }
      }
    }
  }

  /** 做完之後在回話下面列一行「做了什麼」，點了可以再回到那個畫面 */
  function doneOf(effects, did) {
    const has = (type) => effects.find((e) => e.type === type)
    if (did?.key === 'railSearch' || did?.key === 'railFill') {
      const v = did.values
      const name = (uid) => stationStore.stationName(uid) || uid
      const time = did.when ? t(`ai.when.${did.when}`) : v.mode === 'research' ? `${v.start}–${v.end}` : v.time
      // 末班車查的是隔天凌晨抵達，顯示的星期是用戶說的那一天
      const week = did.when === 'last' ? (Number(v.week) + 6) % 7 : v.week
      const by = did.when || v.mode === 'research' ? '' : ` ${t(v.by === 'arr' ? 'ai.by.arr' : 'ai.by.dep')}`
      return { key: did.key === 'railSearch' ? 'ai.did.search' : 'ai.did.fill', detail: `${name(v.from)} → ${name(v.to)}・${t(`week.${week}`)} ${time}${by}` }
    }
    if (has('locale')) return { key: 'ai.did.locale' }
    if (has('pref')) return { key: 'ai.did.pref' }
    if (has('route')) return { key: 'ai.did.open' }
    if (has('railSort')) return { key: 'ai.did.sort' }
    return null
  }

  function choiceOf(c) {
    const r = c.item
    const ends = [busName(r.DepartureStopName), busName(r.DestinationStopName)].filter(Boolean).join(' ⇄ ')
    return { label: `${bus.scopeLabel(r.Scope)} ${busName(r.RouteName)}`, detail: ends, open: c.open }
  }

  /** 方案卡片：先把公車起訖的名稱記下來，點卡片過去時頁面才有名字可以顯示 */
  async function cardsOf(cards) {
    await Promise.all([usePublicInfoStore().ensureLoaded(), usePublicLineStore().ensureLoaded()]).catch(() => {})
    return cards.map((c) => {
      if (c.kind === 'bus') {
        if (!bus.odLabels[c.from]) bus.odLabels[c.from] = c.here ? t('bus.od.here') : busName(c.near.StationName)
        bus.odLabels[c.to] = busName(c.target.label)
      }
      return { ...cardView(c), zh: cardText(c), open: c.open }
    })
  }

  /** 執行 steps，回傳要顯示在聊天室的內容 */
  async function runSteps(steps, reply, input) {
    const out = { text: reply, done: [], choices: [], href: '', options: [], cards: [], notes: [], ask: null }
    let failed = ''
    for (const step of steps) {
      const plan = await planStep(step, env(input))
      if (plan.effects.length) {
        await perform(plan.effects)
        const done = doneOf(plan.effects, plan.did)
        if (done && !plan.error) out.done.push({ ...done, text: [t(done.key), done.detail].filter(Boolean).join('　'), href: planHref(plan.effects) })
        // 換語言、改排序不必離開聊天室
        if (plan.effects.some((e) => e.type === 'route')) acted.value += 1
      }
      if (plan.error) failed = t(`ai.fail.${plan.error.key}`, { name: plan.error.name, km: plan.error.km })
      if (plan.ask?.key === 'locate') out.ask = { kind: 'locate', step: plan.ask.step, state: '' }
      else if (plan.ask) out.text = t(`ai.ask.${plan.ask.key}`, { name: plan.ask.name })
      // LLM 以為已經有位置、直接要整理方案：回話改成請用戶給位置
      if (plan.ask?.key === 'locate' && step.method !== 'ask_location') out.text = t('ai.ask.locate')
      if (plan.note) {
        const said = plan.note.key === 'goal' ? onwardText(plan.note.goal) : t('ai.plan.guess', { place: plan.note.place, name: stationStore.stationName(plan.note.station.StationUID) })
        // LLM 說的車站不對、已經換掉：它寫的「幫你查到某站」就不能留
        if (plan.moved) out.text = said
        else out.notes.push(said)
      }
      if (plan.options) out.options = plan.options
      if (plan.cards) {
        out.cards = await cardsOf(plan.cards)
        if (plan.near?.meters) out.notes.push(t(`ai.plan.near.${plan.near.kind}`, { name: nameOfNear(plan.near), dist: distanceText(plan.near.meters) }))
      }
      if (plan.choices) out.choices = plan.choices.map(choiceOf)
    }
    // 做不到時 LLM 事先寫好的「我幫你查…」就不對了，改說原因
    if (failed) out.text = failed
    return out
  }

  const nameOfNear = (near) => (near.kind === 'bus' ? busName(near.stop.StationName) : stationStore.stationName(near.station.StationUID))

  /** auto：網頁代用戶送出的（按了「取得所在位置」），then 是當時要做、只差位置的那個指令 */
  async function send(input, { auto = false, then = null } = {}) {
    const text = String(input || '').trim().slice(0, maxLength.value)
    if (!text || sending.value || !client) return false
    const history = messages.value
      .filter((m) => m.role !== 'error')
      .slice(-(Number(info.value.HistoryMax) || 8))
      .map((m) => ({ role: m.role, text: m.text }))
    add({ role: 'user', text })
    sending.value = true
    try {
      const res = await client.send(text, currentState(auto), history)
      let steps = normalizeSteps(res.data)
      // 用戶已經給了位置，LLM 這次卻沒有要查：照剛才那個指令做，不讓用戶白按
      const p = then?.params
      if ((p?.to || p?.place) && !steps.some((s) => ['plans', 'rail_search', 'bus_od'].includes(s.method))) steps = [then]
      const out = await runSteps(steps, res.reply, text)
      add({ role: 'assistant', text: out.text || t('ai.empty'), done: out.done, choices: out.choices, options: out.options, cards: out.cards, notes: out.notes, ask: out.ask })
    } catch (e) {
      add({ role: 'error', text: apiErrorText(e), retry: text, again: { auto, then } })
    } finally {
      sending.value = false
    }
    return true
  }
  /** 失敗的那一句再送一次（把失敗訊息和那句話拿掉，免得重複） */
  function retry(m) {
    if (sending.value) return
    const i = messages.value.findIndex((x) => x.id === m.id)
    if (i >= 0) messages.value.splice(messages.value[i - 1]?.role === 'user' ? i - 1 : i, messages.value[i - 1]?.role === 'user' ? 2 : 1)
    send(m.retry, m.again)
  }
  /** 按了「取得所在位置」：瀏覽器問過用戶、拿到座標後，替用戶把座標送出去 */
  async function shareLocation(m) {
    const ask = m.ask
    if (!ask || sending.value || ask.state === 'busy' || ask.state === 'done') return
    ask.state = 'busy'
    try {
      const pos = await locate()
      ask.state = 'done'
      save()
      await send(t('ai.loc.sent', { pos: formatPosition(pos) }), { auto: true, then: ask.step })
    } catch (e) {
      // 1＝用戶或瀏覽器不允許；其他是定位逾時、收不到訊號
      ask.state = e?.code === 1 ? 'denied' : 'failed'
      save()
    }
  }
  function go(target) {
    acted.value += 1
    router.push(target)
  }

  return { info, ready, open, sending, messages, unread, highlight, acted, maxLength, lastReply, start, send, retry, shareLocation, show, hide, clear, go }
})
