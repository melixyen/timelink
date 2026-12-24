/**
 * 直接連聊天機器人服務（public_info/init 的 Ai.Direct）：換對話 token。
 *
 * 金鑰只在本站後端。每次送出前向後端換一張短效 token（後端是 ai.php 的 appAiToken），服務只在請求開始時檢查它；
 * token 只能對話，過期就沒用
 */

import { TxApiError } from '@/api/txapi'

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
    if (!body?.data?.Token) {
      const err = new TxApiError(`token: ${body?.errorMsg ?? ''}`, body?.errorCode || 50220, body)
      err.status = res.status
      throw err
    }
    return body.data.Token
  } finally {
    clearTimeout(timer)
    signal?.removeEventListener('abort', abort)
  }
}
