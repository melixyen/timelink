import { onBeforeUnmount } from 'vue'

/** 移動超過這個距離才算拖動，以內算點一下 */
const THRESHOLD = 6

/**
 * 拖動（滑鼠、觸控、筆共用 pointer events）。回傳綁在把手上的 onPointerdown。
 *   canStart(e)  這個位置能不能開始拖（例如標題列上的按鈕不行）
 *   start()      回傳開始時的位置 { x, y }
 *   move({x,y})  拖動中的新位置（還沒限制範圍）
 *   end(moved)   放開；moved＝false 表示只是點一下
 */
export function useDrag({ canStart, start, move, end }) {
  let from = null
  function onMove(e) {
    if (!from || e.pointerId !== from.id) return
    // 滑鼠在視窗外放開時收不到 pointerup：回到畫面時沒有按著，就當作已經放開
    if (e.pointerType === 'mouse' && !e.buttons) {
      onUp(e)
      return
    }
    const dx = e.clientX - from.cx
    const dy = e.clientY - from.cy
    if (!from.moved && Math.hypot(dx, dy) < THRESHOLD) return
    from.moved = true
    move({ x: from.x + dx, y: from.y + dy })
  }
  function onUp(e) {
    if (!from || e.pointerId !== from.id) return
    const moved = from.moved
    stop()
    end?.(moved)
  }
  /** 圓球移開後，原本蓋在底下的連結、圖片會被瀏覽器當成要拖放（dragstart），接著就送 pointercancel 把拖動打斷 */
  const noNative = (e) => e.preventDefault()
  function stop() {
    from = null
    window.removeEventListener('dragstart', noNative, true)
    window.removeEventListener('selectstart', noNative, true)
    window.removeEventListener('pointermove', onMove)
    window.removeEventListener('pointerup', onUp)
    window.removeEventListener('pointercancel', onUp)
  }
  function onPointerdown(e) {
    if (e.button || (from && from.id !== e.pointerId) || (canStart && !canStart(e))) return
    // 拖到畫面外也繼續收到事件（合成的事件沒有真的指標，會丟例外）
    try {
      e.currentTarget.setPointerCapture(e.pointerId)
    } catch {
      /* 沒有 capture 也能在畫面內拖 */
    }
    from = { id: e.pointerId, cx: e.clientX, cy: e.clientY, moved: false, ...start() }
    window.addEventListener('dragstart', noNative, true)
    window.addEventListener('selectstart', noNative, true)
    window.addEventListener('pointermove', onMove)
    window.addEventListener('pointerup', onUp)
    window.addEventListener('pointercancel', onUp)
  }
  onBeforeUnmount(stop)
  return onPointerdown
}
