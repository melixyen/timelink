/**
 * 公車二層頁的 chunk（路線頁、站牌頁各自一個檔，第一次用到才下載）。
 * BusView 以 defineAsyncComponent 用同一個載入函式；router 換頁前先等它載完（preloadRoute／beforeResolve），
 * 下載期間停在原本的頁面（第一次下載時顯示載入遮罩，見 utils/lazyPage.js），載不到或取消等待就不換頁，不會切過去才發現空白
 */
import { lazyPage } from '@/utils/lazyPage'

export const loadBusRouteView = lazyPage(() => import('@/views/bus/BusRouteView.vue'))
export const loadBusStopView = lazyPage(() => import('@/views/bus/BusStopView.vue'))

/** 這個網址（name 為 bus 的路由）要用到的二層頁載入函式；首頁、其他頁回傳 null */
export function busPageLoader(to) {
  if (to?.name !== 'bus') return null
  if (to.params?.kind === 'route') return loadBusRouteView
  if (to.params?.kind === 'stop') return loadBusStopView
  return null
}
