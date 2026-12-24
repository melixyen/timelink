/**
 * 後端說「等一下再試」（HTTP 429 附 retryAfter：前一個還沒算完、次數到上限）時，等得起就等完再試，等太久就把錯誤丟出去，由畫面告訴用戶。
 * 其他錯誤（算太久、查詢失敗）不自動重試：再打一次多半一樣，用戶可以自己按「重試」
 */
/** 一次最多等幾秒、總共最多等幾秒 */
const EACH = 5
const TOTAL = 15

/** stopped()：用戶按了停止就不再等 */
export async function waitTurn(fn, { stopped = () => false, sleep = (ms) => new Promise((r) => setTimeout(r, ms)) } = {}) {
  let waited = 0
  for (;;) {
    try {
      return await fn()
    } catch (e) {
      const sec = Number(e?.payload?.retryAfter)
      if (e?.status !== 429 || !(sec > 0) || sec > EACH || waited + sec > TOTAL || stopped()) throw e
      waited += sec
      await sleep(sec * 1000)
      if (stopped()) throw e
    }
  }
}
