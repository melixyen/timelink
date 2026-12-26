/**
 * 按瀏覽器的上一頁先關掉對話視窗，不離開這一頁。打開時用同一個網址多記一筆瀏覽紀錄，關掉時（不管怎麼關）退掉那一筆，網址都不變。
 * 退掉的那一筆還留在「下一頁」裡，視窗不會再打開：走到它時照原方向再走一步，後面沒有別的紀錄就退回來
 */
import { onBeforeUnmount, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

const MARK = 'popup'
/** 現在這一筆瀏覽紀錄是不是對話視窗多記的（視窗開著） */
export const popupOnTop = () => !!window.history.state?.[MARK]

/** open：可以寫入的 ref 或 computed（布林） */
export function useBackClose(open) {
  const route = useRoute()
  const router = useRouter()
  watch(open, (v) => {
    if (v === popupOnTop()) return
    if (v) router.push({ path: route.path, query: route.query, force: true, state: { [MARK]: true } })
    else router.back()
  })
  let off
  onMounted(() => {
    // 開著對話視窗時重新整理：視窗沒了，多記的那一筆也退掉
    if (popupOnTop()) router.back()
    off = router.options.history.listen((to, from, { direction }) => {
      if (open.value === popupOnTop()) return
      if (open.value) open.value = false
      else router.go(direction === 'forward' && window.history.state.forward ? 1 : -1)
    })
  })
  onBeforeUnmount(() => off?.())
}
