import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router, { preloadRoute } from './router'
import i18n, { loadInitialLocale } from './i18n'
import { config } from './config'
import TrainUI from './train_ui_frame'
import { loadNameRules } from './i18n/nameRules'
import { useTransportStore } from './stores/transports'
import { api } from './api/txapi'
import './assets/fonts.css'
import './assets/main.css'
import './assets/v3.css'

// 選用的流量分析（VITE_GA_ID 有設定才載入）
if (config.gaId && typeof document !== 'undefined') {
  const script = document.createElement('script')
  script.async = true
  script.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(config.gaId)}`
  document.head.appendChild(script)
  window.dataLayer = window.dataLayer || []
  window.gtag = function gtag() {
    window.dataLayer.push(arguments)
  }
  window.gtag('js', new Date())
  window.gtag('config', config.gaId)
}

/** 掛載失敗：載入畫面改成錯誤訊息與重新整理按鈕（這時還沒有多語系，中英並列） */
function showBootError() {
  const mask = document.getElementById('boot-mask')
  if (!mask) return
  mask.removeAttribute('aria-hidden')
  mask.setAttribute('role', 'alert')
  mask.innerHTML = ''
  const box = document.createElement('div')
  box.style.cssText = 'text-align:center;padding:16px;font:15px/1.6 system-ui,sans-serif;color:#1f2a37'
  const p = document.createElement('p')
  p.style.margin = '0 0 12px'
  p.textContent = '無法載入，請重新整理。Failed to load. Please reload.'
  const btn = document.createElement('button')
  btn.type = 'button'
  btn.textContent = '重新整理 Reload'
  btn.style.cssText = 'padding:8px 18px;border-radius:10px;border:0;background:#0a59ae;color:#fff;font:inherit;cursor:pointer'
  btn.addEventListener('click', () => location.reload())
  box.append(p, btn)
  mask.append(box)
}

/** 解開 index.html 的載入畫面（淡出後移除） */
function hideBootMask() {
  const mask = document.getElementById('boot-mask')
  if (!mask) return
  mask.classList.add('is-done')
  setTimeout(() => mask.remove(), 300)
}

/**
 * 啟動：先取得可用的運具（public_info/init，上限 config.initTimeout），存進 store 後才掛載畫面並解開載入畫面
 * （路由守衛、導航都要依運具決定）。等不到或失敗時只顯示核心運具（軌道），背景再試一次，成功就補上其他運具。
 * 取得運具出錯時只用核心運具繼續；掛載出錯時載入畫面改成錯誤訊息與重新整理按鈕（不讓轉圈一直停著），錯誤留在主控台
 */
async function boot() {
  const pinia = createPinia()
  const transports = useTransportStore(pinia)
  // 語系包、首頁的頁面 chunk 與取得運具同時下載（見 i18n/index.js、router 的 preloadRoute）
  const locReady = loadInitialLocale()
  const pageReady = preloadRoute(router.resolve(window.location.hash.slice(1) || '/'))
  locReady.catch(() => {})
  pageReady.catch(() => {})
  try {
    const first = await transports.load(config.initTimeout)
    if (!first.ok) {
      // 背景重試一次：逾時時原本的請求還在跑（回來就套用），它失敗才再呼叫一次；失敗時直接再呼叫一次。之後維持只有核心運具
      const again = () => api.init().then(transports.apply).catch(() => {})
      if (first.pending) first.pending.catch(again)
      else again()
    }
  } catch (e) {
    console.error('boot: transports', e)   // 只用核心運具繼續
  }

  try {
    await locReady
    const app = createApp(App)
    app.use(pinia)
    app.use(TrainUI)
    app.use(i18n)
    app.use(router)
    await router.isReady()   // 第一頁的 chunk 載完才掛載，不會先出現空白頁
    app.mount('#app')
  } catch (e) {
    console.error('boot: mount', e)   // 也包含語系包或第一頁 chunk 載不到
    showBootError()
    return
  }
  hideBootMask()

  // 多語系名稱的取用規則（日文缺名稱先退回中文等）：不擋畫面，載入後用到名稱的地方自動更新
  loadNameRules()
}

boot()
