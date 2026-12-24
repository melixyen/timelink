/**
 * 直接連聊天機器人服務（public_info/init 的 Ai.Direct）：換對話 token、確認連得上。
 *
 * 金鑰只在本站後端。每次送出前向後端換一張短效 token（後端是 ai.php 的 appAiToken），服務只在請求開始時檢查它；
 * token 只能對話，過期就沒用
 */

const TOKEN_TIMEOUT = 10000

/** 向本站後端換一張短效的對話 token（app_ai/token）；signal：用戶按停止時中斷 */
export async function fetchToken(url, { signal, headers } = {}) {
  const ctl = new AbortController()
  const abort = () => ctl.abort()
  const timer = setTimeout(abort, TOKEN_TIMEOUT)
  signal?.addEventListener('abort', abort)
  try {
    const res = await fetch(url, { method: 'POST', headers, signal: ctl.signal })
    const body = await res.json()
    if (!body?.data?.Token) throw new Error(`token HTTP ${res.status} ${body?.errorCode ?? ''} ${body?.errorMsg ?? ''}`)
    return body.data.Token
  } finally {
    clearTimeout(timer)
    signal?.removeEventListener('abort', abort)
  }
}

export const convertUrl = (url) => `${url}?action=convert_to_json`

const HELLO_TIMEOUT = 8000
/** 缺必填欄位時服務回的錯誤碼 */
const MISSING_PARAMS = 5010

/** 確認連得上而且 token 有效，不行就丟錯誤：送一個缺必填欄位的請求，服務先驗 token、再檢查參數，不會用到 LLM */
export async function directHello(url, token) {
  const res = await fetch(convertUrl(url), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ prompt_chat: '', prompt_json: '' }),
    signal: AbortSignal.timeout(HELLO_TIMEOUT),
  })
  const body = await res.json()
  if (res.status !== 200 || body?.errcode !== MISSING_PARAMS) throw new Error(`HTTP ${res.status} ${body?.errcode ?? body?.error_code ?? ''} ${body?.errmsg ?? body?.error ?? ''}`)
}
