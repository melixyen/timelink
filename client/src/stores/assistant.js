import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'
import { createAiClient } from '@/ai/client'
import { normalizeSteps, savedStep } from '@/ai/steps'
import { askedRow, planHref, planStep } from '@/ai/plan'
import { buildState } from '@/ai/state'
import { formatPosition, nameOf, positionInText } from '@/ai/resolve'
import { cardText, cardView, distanceText } from '@/ai/cards'
import { backToDraft, takeBatch } from '@/ai/queue'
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
import { endName, setHere, useTripSearchStore } from '@/stores/tripSearch'
import { VIAS, viasOf } from '@/utils/via'
import { taipeiNow } from '@/utils/serviceDay'
import { useUserPreference } from '@/stores/userPreference'

/**
 * AI 助理（右下可拖動的圓球＋一對一聊天室）。
 *   start(info)  info 是 public_info/init 的 Ai；先呼叫 hello，確認連得上才把 ready 設成 true（圓球才出現）
 *   send(text)   送出一句話 → LLM 回覆（ai/client.js） → 回話放進聊天室，操作指令（steps）轉成換頁、填表單、查詢
 *                等回覆時再說的話先放在 waiting，回覆完合併成一次送出（ai/queue.js）
 *   stop()       停止：不等回覆、不做後面的操作；waiting 裡的放回輸入框
 * 對話存在 sessionStorage（同一個分頁重新整理還在，關掉分頁就沒有），不送到別的地方
 */
const STORAGE_KEY = 'timelink.ai.chat'
const KEEP = 60
const LOCATE_TIMEOUT = 10000
const RESULT_TIMEOUT = 30000
/** 對話裡的座標多久之後就不算「現在的位置」，要再問一次 */
const POSITION_KEEP = 30 * 60000

/** 重新整理後的對話：進行到一半的定位可以再按；按鈕要做的指令可能是舊版網頁存的，換成現在的寫法，看不懂的就不留按鈕 */
function restored(m) {
  const out = { ...m }
  if (m.ask) {
    const step = savedStep(m.ask.step)
    out.ask = step ? { ...m.ask, step, state: m.ask.state === 'busy' ? '' : m.ask.state } : null
  }
  if (m.again?.then) out.again = { ...m.again, then: savedStep(m.again.then) }
  if (m.redo) out.redo = { ...m.redo, steps: normalizeSteps(m.redo.steps) }
  return out
}

function loadMessages() {
  try {
    const list = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]')
    return Array.isArray(list) ? list.filter((m) => m && typeof m.text === 'string' && ['user', 'assistant', 'error'].includes(m.role)).map(restored) : []
  } catch {
    return []
  }
}

export const useAssistantStore = defineStore('assistant', () => {
  const search = useSearchStore()
  const trip = useTripSearchStore()
  /** 用戶說「改成下午三點」時改的是哪一個查詢：首頁的旅程、軌道運輸各有自己的；在別的頁面時是最後看的那一個 */
  const queryOf = (name) => ({ home: trip, search })[name]
  let last = trip
  router.afterEach((to, from) => {
    last = queryOf(from.name) || last
  })
  const onScreen = () => queryOf(router.currentRoute.value.name) || last
  /** 表單的起點、終點是不是用戶或助理填過的：不是預設站，或在首頁打了字（還沒點清單） */
  const chosenOf = (form) => ({
    from: form.from ? form.from !== config.defaultFromStation : !!form.fromText,
    to: form.to ? form.to !== config.defaultToStation : !!form.toText,
  })
  const bus = useBusStore()
  const stationStore = usePublicStationStore()
  const pref = useUserPreference()

  const info = shallowRef(null)
  const ready = ref(false)
  const open = ref(false)
  const sending = ref(false)
  const messages = ref(loadMessages())
  const unread = ref(0)
  /** 等回覆時用戶又說的話：[{ id, text, auto, then }] */
  const waiting = ref([])
  /** 輸入框的內容（放在這裡，縮成圓球再打開還在） */
  const draft = ref('')
  /** 請用戶注意的地方（元件負責捲過去並閃一下）：{ target: 'railForm', n } */
  const highlight = ref(null)
  /** 這一則回覆動了網頁：手機的懸浮彈窗幾乎遮住整個網頁（四周只留 10px），元件看到它變了就縮回圓球讓用戶看結果；
   *  stay：用戶還在打字、或還有話等著送出，先不要縮 */
  const acted = ref({ n: 0, stay: false })
  const maxLength = computed(() => Number(info.value?.MessageMax) || 300)
  const lastReply = computed(() => [...messages.value].reverse().find((m) => m.role !== 'user') || null)
  let client = null
  /** 正在進行的那一次：{ stopped, id }，id 是那句用戶訊息。停止之後舊的流程還會跑完，看 stopped 就知道不能再動畫面 */
  let run = null
  let nextId = Date.now()

  async function start(x) {
    if (!x?.Hello || !x?.Chat || info.value) return
    info.value = x
    try {
      const c = createAiClient(x, { hasBus: () => hasTransport('bus') })
      if (!(await c.hello())) return
      client = c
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
  /** 最近列出方案卡片的那一則（n：往前看幾則） */
  const cardsIn = (n) => messages.value.slice(-n).reverse().find((m) => m.cards?.length)
  /**
   * 剛列出卡片的那次查詢的條件，用戶接著說「改成下午三點」時改它。
   * 之後點開了卡片、或在網頁上查了別的，要改的就是網頁上那個查詢，這裡拿掉
   */
  const planned = () => cardsIn(historyMax())?.asked || null
  function dropPlanned() {
    if (!messages.value.some((m) => m.asked)) return
    for (const m of messages.value) delete m.asked
    save()
  }
  watch([() => trip.asked, () => search.asked], dropPlanned)
  const historyMax = () => Number(info.value?.HistoryMax) || 8
  /** 給 LLM 看的方案卡片：還能接著改的附上查詢條件；只是用來回答「哪個便宜」的，又聊了別的就不帶 */
  function recentPlans() {
    const asked = planned()
    const rows = (cardsIn(asked ? historyMax() : 4)?.cards || []).map((c, i) => `${i + 1}. ${c.zh}`)
    return asked ? [askedRow(asked, stationZh), ...rows] : rows
  }

  // ---------------------------------------------------------------- 目前的畫面

  const stationZh = (uid) => nameOf(stationStore.stationMap.get(uid))

  /** 查詢的條件；有一端剛清掉、還沒選定時，用畫面上那次查詢的 */
  function formOf({ form, searched, asked }) {
    const out = { ...form }
    if (!searched || !asked) return out
    for (const [code, text] of ['from', 'to', ...VIAS].map((k) => [k, `${k}Text`])) if (!out[code] && !out[text]) Object.assign(out, { [code]: asked[code], [text]: asked[text] })
    return out
  }

  function currentState(auto) {
    const r = router.currentRoute.value
    const q = r.query
    const b = {}
    const now = onScreen()
    if (r.name === 'bus') {
      if (r.params.kind === 'route') b.route = nameOf(bus.peekRoute(String(r.params.id).toUpperCase())?.Route)
      else if (r.params.kind === 'stop') b.query = nameOf(bus.peekStation(String(r.params.id).toUpperCase()))
      else {
        b.query = q.q && String(q.q)
        // 起訖分頁：欄位裡選好的；有一端剛清掉時，用畫面上那次查詢的（網址上的）
        for (const k of ['from', 'to']) {
          const end = q.m === 'od' && (bus.home.od[k] || String(q[k] || ''))
          if (end) b[k] = bus.odLabels[end] || end
        }
      }
    }
    return buildState({
      page: r.name,
      lang: i18n.global.locale.value,
      browserLang: (navigator.languages?.length ? navigator.languages : [navigator.language]).slice(0, 3).join(', '),
      form: formOf(now),
      searched: now.searched,
      chosen: chosenOf(now.form),
      journeys: now.visibleJourneys,
      stationZh,
      bus: b,
      now: taipeiNow(),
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

  const env = (text, now, at = onScreen(), form = formOf(at)) => ({
    now: taipeiNow(),
    text,
    form,
    home: at === trip,
    searched: at.searched,
    planned: planned(),
    fromChosen: chosenOf(form).from,
    hasBus: hasTransport('bus'),
    maxRange: config.maxRangeMinutes,
    stations: async () => {
      await stationStore.ensureLoaded()
      return stationStore.stations
    },
    stationSearch: async (q) => (await api.stationSearch(q, 5)).data?.stations || [],
    busRoutes: async (q) => sortRoutes((await bus.searchRoutes(q))?.Routes || []),
    busStops: async (q, first) => sortStopGroups((await bus.searchStops(q, first))?.Groups || [], first),
    busRoute: (uid) => bus.getRoute(uid),
    routeUid: router.currentRoute.value.params.kind === 'route' ? String(router.currentRoute.value.params.id || '').toUpperCase() : '',
    position: lastPosition(),
    nearestMax: Number(info.value?.NearestMax) || 10000,
    trips: (values, scope) => trip.look(values, scope, { stopped: () => now.stopped }),
  })

  // ---------------------------------------------------------------- 執行

  /** 等這次查詢（at）的結果出來（before：動作之前的結果物件）；等不到就算了 */
  async function resultsAfter(before, at) {
    const until = Date.now() + RESULT_TIMEOUT
    while (Date.now() < until) {
      if (at.journeys !== before && !at.loading) return true
      await new Promise((r) => setTimeout(r, 100))
    }
    return false
  }

  async function perform(effects, now) {
    // 動的是哪一個查詢：會換頁時看要去的那一頁
    const at = { '/': trip, '/search': search }[effects.find((e) => e.type === 'route')?.path] || onScreen()
    let before = null
    for (const e of effects) {
      if (now.stopped) return
      if (e.type === 'railForm') Object.assign(at.form, e.values)
      else if (e.type === 'route') {
        const old = router.currentRoute.value
        before = at.journeys
        await router.push({ path: e.path, query: e.query })
        // 同一個網址：沒有重新查詢，後面的排序不必等
        if (router.currentRoute.value.fullPath === old.fullPath && at.searched) before = null
      } else if (e.type === 'railSort') {
        // 查詢會把排序重設，等結果出來才切；不擋住回話
        if (before) resultsAfter(before, at).then((ok) => ok && !now.stopped && (at.quickSort = e.value))
        else at.quickSort = e.value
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
      const time = v.day ? t(`ai.when.${v.day}`) : v.mode === 'research' ? `${v.start}–${v.end}` : v.time
      const by = v.day || v.mode === 'research' ? '' : ` ${t(v.by === 'arr' ? 'ai.by.arr' : 'ai.by.dep')}`
      return { key: did.key === 'railSearch' ? 'ai.did.search' : 'ai.did.fill', detail: `${['from', ...viasOf(v), 'to'].map((k) => endName(v, k)).filter(Boolean).join(' → ')}・${t(`week.${v.week}`)} ${time}${by}` }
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

  /** 查好的結果先交給旅程，打開同一個查詢時不必再查一次；從用戶的位置出發時，旅程的起點寫「目前位置」 */
  function keep({ values, res, here }) {
    trip.remember(values, res)
    if (here) setHere(here.lat, here.lon)
  }
  async function cardsOf(cards) {
    await Promise.all([usePublicInfoStore().ensureLoaded(), usePublicLineStore().ensureLoaded()]).catch(() => {})
    return cards.map((c) => ({ ...cardView(c), zh: cardText(c), open: c.open }))
  }

  /** 執行 steps，回傳要顯示在聊天室的內容；中途按了停止就不再往下做 */
  async function runSteps(steps, reply, input, now) {
    const out = { text: reply, done: [], choices: [], href: '', options: [], cards: [], asked: null, notes: [], ask: null }
    let failed = ''
    for (const step of steps) {
      const plan = await planStep(step, env(input, now))
      if (now.stopped) break
      if (plan.found) keep(plan.found)
      if (plan.effects.length) {
        await perform(plan.effects, now)
        if (now.stopped) break
        const done = doneOf(plan.effects, plan.did)
        if (done && !plan.error) out.done.push({ ...done, text: [t(done.key), done.detail].filter(Boolean).join('　'), href: planHref(plan.effects) })
        // 換語言、改排序不必離開聊天室
        if (plan.effects.some((e) => e.type === 'route')) acted.value = { n: acted.value.n + 1, stay: !!draft.value.trim() || waiting.value.length > 0 }
      }
      if (plan.error) failed = t(`ai.fail.${plan.error.key}`, { name: plan.error.name, km: plan.error.km })
      if (plan.ask?.key === 'locate') out.ask = { kind: 'locate', step: plan.ask.step, state: '' }
      else if (plan.ask) out.text = t(`ai.ask.${plan.ask.key}`, { name: plan.ask.name })
      // LLM 以為已經有位置、直接要整理方案：回話改成請用戶給位置
      if (plan.ask?.key === 'locate' && step.method !== 'ask_location') out.text = t('ai.ask.locate')
      if (plan.note) out.notes.push(t('ai.plan.guess', { place: plan.note.place, name: stationStore.stationName(plan.note.station.StationUID) }))
      if (plan.options) out.options = plan.options
      if (plan.cards) {
        out.cards = await cardsOf(plan.cards)
        out.asked = plan.asked
        if (plan.near?.Meters) out.notes.push(t(`ai.plan.near.${plan.near.Kind}`, { name: nameOfNear(plan.near), dist: distanceText(plan.near.Meters) }))
        if (plan.assumed) out.notes.push(t(`trip.day.assumed.${plan.assumed}`))
        if (plan.partial) out.notes.push(t('ai.plan.partial'))
      }
      if (plan.choices) out.choices = plan.choices.map(choiceOf)
    }
    // 做不到時 LLM 事先寫好的「我幫你查…」就不對了，改說原因
    if (failed) out.text = failed
    return out
  }

  const nameOfNear = (near) => (near.Kind === 'bus' ? busName(near.Stop.StationName) : stationStore.stationName(near.Station.StationUID))

  /**
   * 送出一句話；正在等回覆時先排著，回覆完合併成一次送出。
   * auto：網頁代用戶送出的（按了「取得所在位置」），then 是當時要做、只差位置的那個指令
   */
  async function send(input, { auto = false, then = null } = {}) {
    const text = String(input || '').trim()
    if (!text || text.length > maxLength.value || !client) return false
    waiting.value.push({ id: ++nextId, text, auto, then })
    if (sending.value) return true
    const now = { stopped: false, id: 0 }
    run = now
    sending.value = true
    for (;;) {
      const one = takeBatch(waiting.value, maxLength.value)
      if (!one) break
      const ok = await exchange(one, now)
      // 停止時 stop() 已經把狀態整理好，這時可能又開始了下一次，不能動
      if (now.stopped) return true
      if (!ok) {
        returnWaiting()
        break
      }
    }
    sending.value = false
    return true
  }

  /** 送一次、等回覆、做完指令。回傳有沒有成功 */
  async function exchange({ text, auto, then }, now) {
    const history = messages.value
      .filter((m) => m.role !== 'error' && !m.stopped)
      .slice(-historyMax())
      .map((m) => ({ role: m.role, text: m.text }))
    add({ role: 'user', text, again: { auto, then } })
    now.id = messages.value.at(-1).id
    try {
      const res = await client.send(text, currentState(auto), history)
      if (now.stopped) return false
      let steps = normalizeSteps(res.data)
      // 用戶已經給了位置，LLM 這次卻沒有要查：照剛才那個指令做，不讓用戶白按
      const p = then?.params
      if ((p?.to || p?.place) && !steps.some((s) => s.method === 'trip_plan')) steps = [then]
      return await act({ steps, reply: res.reply, text }, now)
    } catch (e) {
      if (!now.stopped) add({ role: 'error', text: apiErrorText(e), retry: text, again: { auto, then } })
      return false
    }
  }

  /** 做指令、把結果放進聊天室。查詢失敗時 LLM 已經回答過了，重試只重做指令（redo），不必再問它一次 */
  async function act(redo, now) {
    try {
      const out = await runSteps(redo.steps, redo.reply, redo.text, now)
      if (now.stopped) return false
      add({ role: 'assistant', text: out.text || t('ai.empty'), done: out.done, choices: out.choices, options: out.options, cards: out.cards, asked: out.asked, notes: out.notes, ask: out.ask })
      return true
    } catch (e) {
      if (!now.stopped) add({ role: 'error', text: apiErrorText(e), retry: redo.text, redo })
      return false
    }
  }

  /** 還沒送出去的話放回輸入框；座標沒送成的，「取得所在位置」要能再按 */
  function returnWaiting() {
    for (const x of waiting.value) {
      const m = x.auto && messages.value.find((y) => y.ask?.state === 'done' && y.ask.step === x.then)
      if (m) m.ask.state = ''
    }
    draft.value = backToDraft(waiting.value, draft.value)
    waiting.value = []
    save()
  }

  /** 停止：中斷連線，那句話標成已停止、之後不當成對話內容；還沒做的操作不做 */
  function stop() {
    if (!sending.value || !run) return
    run.stopped = true
    client.stop()
    const m = messages.value.find((x) => x.id === run.id)
    if (m) m.stopped = true
    sending.value = false
    returnWaiting()
  }

  /** 失敗或停止的那一句再送一次（把失敗訊息和那句話拿掉，免得重複） */
  function retry(m) {
    if (sending.value) return
    const i = messages.value.findIndex((x) => x.id === m.id)
    if (m.redo?.steps.length) {
      messages.value.splice(i, i >= 0 ? 1 : 0)
      redoSteps(m.redo, messages.value[i - 1]?.id || 0)
      return
    }
    const both = m.role === 'error' && messages.value[i - 1]?.role === 'user'
    if (i >= 0) messages.value.splice(both ? i - 1 : i, both ? 2 : 1)
    send(m.retry || m.text, m.again)
  }
  async function redoSteps(redo, id) {
    const now = { stopped: false, id }
    run = now
    sending.value = true
    await act(redo, now)
    if (now.stopped) return
    sending.value = false
    // 重做時用戶又說了別的
    const one = takeBatch(waiting.value, maxLength.value)
    if (one) send(one.text, one)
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
  async function go(target) {
    acted.value = { n: acted.value.n + 1, stay: false }
    // 方案卡片寫的是查到的第幾筆：畫面上正好是同一個查詢、又切過排序或收起路徑時，先還原順序才對得上
    if (target.query?.card) {
      Object.assign(trip, { quickSort: '', hiddenRoutes: new Set() })
      dropPlanned()
    }
    // 已經在那個網址（再按一次同一張卡片）：拿掉 card 再打開，才會捲回那個方案
    const at = router.currentRoute.value
    if (target.query?.card && router.resolve(target).fullPath === at.fullPath) await router.replace({ path: at.path, query: { ...at.query, card: undefined } })
    router.push(target)
  }

  return { info, ready, open, sending, messages, waiting, draft, unread, highlight, acted, maxLength, lastReply, start, send, stop, retry, shareLocation, show, hide, clear, go }
})
