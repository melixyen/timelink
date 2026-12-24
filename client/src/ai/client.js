/**
 * AI 助理的連線：用 changbot 的 CHANG_JSON SDK（src/vendor/chang_json_sdk.js）送出對話。
 *
 * SDK 指到我們自己的 PHP（/txapi/app_ai/chat），不直接連聊天機器人服務，金鑰也不在瀏覽器：
 *   - onRequest 把 SDK 的內容換成後端要的 { message, state, history }（角色、文件、輸出格式由後端組）
 *   - fetchImpl 讀後端的 SSE，收到 reply 或 error 再轉成 SDK 看得懂的 JSON（ai/sse.js）
 */
import { CHANG_JSON } from '@/vendor/chang_json_sdk'
import { API_BASE, TxApiError } from '@/api/txapi'
import { sseFetch } from '@/ai/sse'

/** info：public_info/init 的 Ai。onAccepted：後端收到了（SSE 的第一個事件） */
export function createAiClient(info, { onAccepted } = {}) {
  let body = null
  const read = sseFetch({ onEvent: (ev) => ev === 'accepted' && onAccepted?.() })
  const sdk = new CHANG_JSON({
    url: `${API_BASE}${info.Chat}`,
    secret: '-', // SDK 的必填欄位；實際的金鑰在後端，這個值不會送出（見 onRequest）
    authMode: 'header',
    errorMode: 'throw',
    concurrency: 'queue',
    dedupeWindow: 0,
    autoNextChat: false,
    // 後端等 LLM 最多 TimeoutSeconds 秒，這裡多留一點讓後端先回錯誤原因
    timeout: (Number(info.TimeoutSeconds) || 60) * 1000 + 5000,
    onRequest: (req) => ({ url: `${API_BASE}${info.Chat}`, headers: { 'Content-Type': 'application/json' }, body: { ...body, message: req.body.prompt_chat } }),
    fetchImpl: read,
  })

  return {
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
