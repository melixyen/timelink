/**
 * AI 助理的連線：用 changbot 的 CHANG_JSON SDK（src/vendor/chang_json_sdk.js）送出對話。兩種連法，看 public_info/init 的 Ai 有沒有 Direct
 *（後端設定 AI_CHAT_DIRECT），用起來一樣：hello() 連得上才顯示圓球、send() 送一句話、stop() 停止。
 *   直接連：先向本站後端換一張短效 token（app_ai/token），自己組提示，呼叫聊天機器人服務的 convert_to_json（ai/direct.js、ai/context.js）
 *   本站轉發：送到 /txapi/app_ai/chat，提示與金鑰都在後端；回應是 SSE（ai/sse.js）
 */
import { CHANG_JSON } from '@/vendor/chang_json_sdk'
import { API_BASE, api, TxApiError } from '@/api/txapi'
import { cleanText, contextText, langOf, replyOf } from '@/ai/context'
import { convertUrl, directHello, fetchToken } from '@/ai/direct'
import { sseFetch } from '@/ai/sse'

const SDK_OPTIONS = { authMode: 'header', errorMode: 'throw', concurrency: 'queue', dedupeWindow: 0, autoNextChat: false }
/** 聊天機器人服務說 LLM 供應商呼叫失敗（瞬間限流或故障，很快就回）：停幾秒再試一次，用戶不必自己重送 */
const LLM_FAILED = 5008
const RETRY_MS = 3000

export function createAiClient(info, options = {}) {
  return info.Direct ? directClient(info, options) : proxyClient(info, options)
}

/** hasBus()：公車客運有沒有開放；loadPrompt()：取得提示文件；loadToken(signal)：換一張對話 token */
function directClient(info, {
  hasBus = () => true,
  loadPrompt = () => api.aiPrompt(info.Direct.Prompt),
  loadToken = (signal) => fetchToken(`${API_BASE}${info.Direct.Token}`, { signal }),
} = {}) {
  const { Url } = info.Direct
  const total = (Number(info.TimeoutSeconds) || 60) * 1000
  let sdk = null
  let body = null
  let docs = null
  let turn = 0
  let wake = null
  let asking = null

  /** 提示文件一個分頁只抓一次；失敗的下次再抓 */
  function prompt() {
    docs ||= loadPrompt().then((r) => r.data).catch((e) => {
      docs = null
      throw e
    })
    return docs
  }
  const failed = () => new TxApiError('', 50220, null, 'api')
  /** 失敗的原因寫在主控台（畫面上只說暫時沒有回應）；不含 token 與內容 */
  const log = (what, e) => console.warn(`[ai] ${what}:`, e?.type || e?.name || '', e?.httpStatus ?? '', e?.errcode ?? e?.code ?? '', String(e?.message || e).slice(0, 200))

  return {
    async hello() {
      try {
        await directHello(Url, await loadToken())
      } catch (e) {
        log('hello', e)
        return false
      }
      // 紀錄簿不留：每一筆都有整份提示文件
      sdk = new CHANG_JSON({ ...SDK_OPTIONS, url: Url, recordsMax: 0, onRequest: () => ({ url: convertUrl(Url), body }) })
      return true
    },
    async send(message, state, history) {
      const mine = ++turn
      const text = cleanText(message, 100000)
      const { Role, Document, Schema } = await prompt()
      const until = Date.now() + total
      const req = {
        prompt_chat: text,
        prompt_json: Schema,
        role: Role,
        document: Document,
        prompt_next_chat: contextText(text, state, history, { hasBus: hasBus(), historyMax: Number(info.HistoryMax) || 0 }),
        // 不用 bot 自己的資料與記憶（不同用戶的對話不能互相看到），也不讓它改自己的檔案；只跑一次 LLM
        bypass_bot_data: true,
        disable_memory: true,
        readonly: true,
      }
      for (let retry = true; ; retry = false) {
        if (mine !== turn) throw failed() // 用戶按了停止
        try {
          // token 只有幾十秒，每次送出（包含再試的那次）都換新的
          asking = new AbortController()
          const token = await loadToken(asking.signal)
          if (mine !== turn) throw failed()
          sdk.config.secret = token
          body = req
          return replyOf(await sdk.send(text, { timeout: Math.max(5000, until - Date.now()) }), langOf(text, state, history)[0] === '繁體中文')
        } catch (e) {
          if (mine === turn) log('chat', e)
          // 前後加起來不超過 TimeoutSeconds
          if (!retry || e?.errcode !== LLM_FAILED || until - Date.now() < (total * 2) / 3) throw failed()
        }
        await new Promise((r) => {
          wake = r
          setTimeout(r, RETRY_MS)
        })
      }
    },
    stop() {
      turn += 1
      wake?.()
      asking?.abort()
      sdk?.abortAll('user')
    },
  }
}

/** onAccepted：後端收到了（SSE 的第一個事件）；chatUrl、headers：測試腳本用 */
function proxyClient(info, { onAccepted, chatUrl, headers } = {}) {
  const url = chatUrl || `${API_BASE}${info.Chat}`
  let body = null
  const sdk = new CHANG_JSON({
    ...SDK_OPTIONS,
    url,
    secret: '-', // SDK 的必填欄位；實際的金鑰在後端，這個值不會送出（見 onRequest）
    // 後端等 LLM 最多 TimeoutSeconds 秒，這裡多留一點讓後端先回錯誤原因
    timeout: (Number(info.TimeoutSeconds) || 60) * 1000 + 5000,
    onRequest: (req) => ({ url, headers: { 'Content-Type': 'application/json', ...headers }, body: { ...body, message: req.body.prompt_chat } }),
    fetchImpl: sseFetch({ onEvent: (ev) => ev === 'accepted' && onAccepted?.() }),
  })

  return {
    hello: async () => !!(await api.aiHello(info.Hello))?.data?.Ready,
    /** 送出一句話 → { reply, needMore, data }；失敗丟 TxApiError（和其他 API 一樣用 apiErrorText 顯示） */
    async send(message, state, history) {
      body = { state, history }
      try {
        const res = await sdk.send(message)
        return { reply: res.reply_chat || '', needMore: !!res.is_need_next_chat, data: res.data }
      } catch (e) {
        const payload = e?.response
        if (payload?.errorCode) {
          const err = new TxApiError(payload.errorMsg || '', payload.errorCode, payload, 'api')
          err.status = e.httpStatus
          throw err
        }
        throw new TxApiError(String(e?.message || e), 0, null, e?.type === 'server' ? 'http' : 'network')
      }
    },
    stop: () => sdk.abortAll('user'),
  }
}
