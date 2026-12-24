/**
 * AI 助理：等回覆時用戶又說的話先排著，回覆完合併成一次送出。純函式。
 * 一句：{ text, auto, then }（auto、then 的意思見 stores/assistant.js 的 send）
 */

/** 從 list 前面拿走放得進 max 個字的幾句（至少一句），合併成一句；沒有就回 null。放不下的留到下一次 */
export function takeBatch(list, max) {
  if (!list.length) return null
  let n = 1
  let size = list[0].text.length
  while (n < list.length && size + 1 + list[n].text.length <= max) {
    size += 1 + list[n].text.length
    n += 1
  }
  const items = list.splice(0, n)
  return {
    text: items.map((x) => x.text).join('\n'),
    // 有一句是用戶自己打的就不算網頁代送
    auto: items.every((x) => x.auto),
    then: [...items].reverse().find((x) => x.then)?.then || null,
  }
}

/** 沒送出去的幾句放回輸入框，接在還沒打完的字前面。網頁代送的座標不放回去 */
export function backToDraft(list, draft) {
  return [...list.filter((x) => !x.auto).map((x) => x.text), draft].filter((x) => x.trim()).join('\n')
}
