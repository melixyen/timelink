/**
 * 直接連聊天機器人服務（public_info/init 的 Ai.Direct）：解開金鑰、確認連得上。
 *
 * 金鑰怎麼來：init 帶兩段 16 進位字串，f＝瀏覽器特徵、t＝時間；後端用 SHA-256("f.t") 當金鑰做 AES-256-GCM 加密，
 * 這裡用同樣兩段字串解開（後端是 ai.php 的 aiSealKey）。目的只是混淆，讓每次 init 看到的字串都不同。
 * 解密用瀏覽器內建的 WebCrypto，只有 https 或 localhost 才有；沒有時當成連不上，不顯示圓球
 */

const hex = (bytes) => Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')

/** init 要帶的兩段字串 */
export function newSeal(now = Date.now()) {
  const n = globalThis.navigator || {}
  const s = globalThis.screen || {}
  const traits = [n.platform, n.language, n.hardwareConcurrency, n.maxTouchPoints, s.width, s.height, n.userAgent].map((x) => x ?? '').join('|')
  return { f: hex(new TextEncoder().encode(traits).slice(0, 256)), t: now.toString(16) }
}

/** 解開 init 給的金鑰（base64：IV 12 位元組＋密文＋驗證碼） */
export async function openKey(sealed, { f, t }) {
  const bytes = Uint8Array.from(atob(sealed), (c) => c.charCodeAt(0))
  const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(`${f}.${t}`))
  const key = await crypto.subtle.importKey('raw', hash, 'AES-GCM', false, ['decrypt'])
  return new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: bytes.slice(0, 12) }, key, bytes.slice(12)))
}

export const convertUrl = (url) => `${url}?action=convert_to_json`

const HELLO_TIMEOUT = 8000
/** 缺必填欄位時服務回的錯誤碼 */
const MISSING_PARAMS = 5010

/** 確認連得上而且金鑰有效，不行就丟錯誤：送一個缺必填欄位的請求，服務先驗金鑰、再檢查參數，不會用到 LLM */
export async function directHello(url, secret) {
  const res = await fetch(convertUrl(url), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${secret}` },
    body: JSON.stringify({ prompt_chat: '', prompt_json: '' }),
    signal: AbortSignal.timeout(HELLO_TIMEOUT),
  })
  const body = await res.json()
  if (res.status !== 200 || body?.errcode !== MISSING_PARAMS) throw new Error(`HTTP ${res.status} ${body?.errcode ?? body?.error_code ?? ''} ${body?.errmsg ?? body?.error ?? ''}`)
}
