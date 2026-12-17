import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// 直式路徑元件 demo（client/demo/）：npm run demo 開發、npm run build:demo 打包到 demo-dist/
export default defineConfig({
  root: fileURLToPath(new URL('./demo', import.meta.url)),
  base: './',
  plugins: [vue()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  build: {
    outDir: fileURLToPath(new URL('./demo-dist', import.meta.url)),
    emptyOutDir: true,
    // demo 打包成一個 JS、一個 CSS，圖片全部內嵌，方便整頁單獨分享
    assetsInlineLimit: () => true,
    cssCodeSplit: false,
  },
})
