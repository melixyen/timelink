/**
 * 一層圖（標記、線、圓）：把清單對到地圖上，新的加、變的改、沒了的拿掉。
 * 清單的每一項有 id；add(spec) 畫一個，回傳 { update(spec), remove() }；只比 look(spec) 選的欄位，其他是頁面自己帶的資料
 */
export function createLayer(add, look = (spec) => spec) {
  const live = new Map()
  return {
    get: (id) => live.get(id)?.shape,
    /** 回傳有沒有加或拿掉（只改樣子不算） */
    sync(list) {
      const old = new Set(live.keys())
      let changed = false
      for (const spec of list) {
        const sig = JSON.stringify(look(spec))
        const cur = live.get(spec.id)
        old.delete(spec.id)
        if (!cur) {
          live.set(spec.id, { shape: add(spec), sig })
          changed = true
        } else if (cur.sig !== sig) {
          cur.shape.update(spec)
          cur.sig = sig
        }
      }
      for (const id of old) {
        live.get(id).shape.remove()
        live.delete(id)
      }
      return changed || old.size > 0
    },
  }
}
