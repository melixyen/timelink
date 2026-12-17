// 直式路徑元件（RouteColumns／RouteStrip）的獨立 demo：不接 API、不用 store，只靠路由代碼畫
// 開發：npm run demo；打包：npm run build:demo（輸出到 demo-dist/）
import { createApp } from 'vue'
import i18n from '@/i18n'
import TrainUI from '@/train_ui_frame'
import '@/assets/main.css'
import Demo from './Demo.vue'

// demo 預設中文，網址帶 ?lang=en 等可換語言
if (!new URLSearchParams(window.location.search).get('lang')) i18n.global.locale.value = 'zh-TW'
document.documentElement.setAttribute('lang', i18n.global.locale.value)

createApp(Demo).use(TrainUI).use(i18n).mount('#app')
