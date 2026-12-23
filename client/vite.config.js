import { fileURLToPath, URL } from 'node:url'
import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

/**
 * 打包時在 index.html 預先載入數字字型（Barlow Semi Condensed，src/assets/fonts.css 的每個粗細）。
 * 檔名打包後帶雜湊，所以從打包結果找出實際檔名再寫進 <link rel="preload">；
 * 字型一律用 CORS 模式抓，preload 要加 crossorigin 才會和 CSS 的請求共用同一份。
 */
function preloadNumFont() {
  return {
    name: 'preload-num-font',
    apply: 'build',
    transformIndexHtml: {
      order: 'post',
      handler(html, ctx) {
        const files = Object.keys(ctx.bundle || {})
          .filter((f) => /barlow-semi-condensed-latin-\d+-normal.*\.woff2$/.test(f))
          .sort()
        return files.map((f) => ({
          tag: 'link',
          attrs: { rel: 'preload', as: 'font', type: 'font/woff2', href: `./${f}`, crossorigin: '' },
          injectTo: 'head',
        }))
      },
    },
  }
}

// 前端專案根目錄：client/
// 開發時以 proxy 把 /txapi 轉到後端服務，避免瀏覽器跨網域問題；
// 埠號與轉發目標都可在 .env 調整（VITE_DEV_PORT、VITE_DEV_PROXY_TARGET）。
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, fileURLToPath(new URL('./', import.meta.url)), '')
  const devPort = Number(env.VITE_DEV_PORT) || 5173
  const proxyTarget = env.VITE_DEV_PROXY_TARGET || 'https://tdx.jiapi.net'

  return {
    // 相對路徑：打包後的檔案引用都是 ./assets/...，
    // 可以放在靜態主機的任意目錄（例如 https://example.com/app/）下直接使用
    base: './',
    plugins: [vue(), preloadNumFont()],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      },
    },
    server: {
      port: devPort,
      proxy: {
        '/txapi': {
          target: proxyTarget,
          changeOrigin: true,
          secure: true,
        },
      },
    },
    build: {
      outDir: 'dist',
      emptyOutDir: true,
      // Vue、Vue Router、Pinia、vue-i18n 另外打包成 vendor（各頁共用；改版時這個檔通常不變，瀏覽器快取可以繼續用）
      rollupOptions: { output: { manualChunks: (id) => (/node_modules[\\/](@vue|vue|vue-router|pinia|vue-i18n|@intlify)[\\/]/.test(id) ? 'vendor' : undefined) } },
      // src/assets/icons/ 的小圖示一律內嵌成 base64（換圖時檔案變大也不會變成另外一個檔案）；其他資源照 Vite 預設
      assetsInlineLimit: (file) => (/[\\/]src[\\/]assets[\\/]icons[\\/]/.test(file) ? true : undefined),
    },
  }
})
