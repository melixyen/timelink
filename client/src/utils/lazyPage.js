/**
 * 延後載入的頁面（路由元件、公車二層頁）：第一次下載時顯示載入遮罩（trainLoading），載過的直接回傳。
 * import() 的下載沒辦法中途停止，所以遮罩不能取消（cancelable: false）：卡住時第二階段點遮罩只提示網路有問題、請重新整理頁面，
 * 超過 TRAIN_LOADING_TIMEOUT_MS 就放棄等待。
 * 載不到或逾時時 reject（router 取消這次換頁、留在原本的頁面，畫面下方出現可重試的提示）。
 * raw()：不顯示遮罩直接下載（啟動時 main.js 預先下載第一頁用，畫面這時還沒掛載）
 */
import { trainLoading } from '@/train_ui_frame/loading'

export function lazyPage(loader) {
  let mod = null
  const raw = () => (mod ? Promise.resolve(mod) : loader().then((m) => (mod = m)))
  const load = () => (mod ? Promise.resolve(mod) : trainLoading(() => raw(), { cancelable: false }))
  load.raw = raw
  return load
}
