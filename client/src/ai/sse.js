/**
 * 讀 POST 回來的 SSE（EventSource 只能 GET，所以用 fetch 的串流自己拆）。不依賴瀏覽器以外的東西，node 也能用。
 */

/** SSE 文字拆成事件：push(文字) 回傳這次拆出的完整事件 [{ event, data }]；註解行（: ping）略過 */
export function createSseParser() {
  let buf = ''
  return function push(chunk) {
    buf += chunk
    const out = []
    for (;;) {
      const m = /\r?\n\r?\n/.exec(buf)
      if (!m) return out
      const block = buf.slice(0, m.index)
      buf = buf.slice(m.index + m[0].length)
      let event = 'message'
      const data = []
      for (const line of block.split(/\r?\n/)) {
        if (!line || line.startsWith(':')) continue
        const i = line.indexOf(':')
        const field = i < 0 ? line : line.slice(0, i)
        const value = i < 0 ? '' : line.slice(i + 1).replace(/^ /, '')
        if (field === 'event') event = value
        else if (field === 'data') data.push(value)
      }
      if (data.length) out.push({ event, data: data.join('\n') })
    }
  }
}

/**
 * 給 CHANG_JSON SDK 的 fetchImpl：SDK 只會讀一次完整的 JSON，這裡讀完 SSE、把 reply 或 error 事件包成一般的 Response 給它。
 * 沒有開始串流就失敗的（次數限制、參數錯誤）後端直接回 JSON，原樣交給 SDK。
 * onEvent(event, data)：每收到一個事件就通知（accepted＝伺服器收到了）
 */
export function sseFetch({ onEvent, fetchFn = (...a) => fetch(...a) } = {}) {
  return async (url, init) => {
    const res = await fetchFn(url, init)
    if (!/text\/event-stream/i.test(res.headers.get('Content-Type') || '') || !res.body) return res
    const parse = createSseParser()
    const reader = res.body.getReader()
    const dec = new TextDecoder()
    let result = null
    for (;;) {
      const { done, value } = await reader.read()
      const events = parse(done ? `${dec.decode()}\n\n` : dec.decode(value, { stream: true }))
      for (const ev of events) {
        let data = null
        try {
          data = JSON.parse(ev.data)
        } catch {
          continue
        }
        onEvent?.(ev.event, data)
        if (ev.event === 'reply') result = new Response(JSON.stringify(data), { status: 200 })
        else if (ev.event === 'error') result = new Response(JSON.stringify(data), { status: 502 })
      }
      if (done) break
    }
    // 連線中途斷掉，沒有收到結果
    return result || new Response(JSON.stringify({ ok: false, errorCode: 50220 }), { status: 502 })
  }
}
