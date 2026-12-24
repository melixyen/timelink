import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { api } from '@/api/txapi'

/**
 * 可用的運具（/txapi/public_info/init 的 transports：已對外開放且資料庫可用的運具；核心運具一律列出）。
 * 啟動時（main.js 的 boot）載入後才掛載畫面；等不到或失敗時只顯示核心運具，背景再試一次，成功就補上其他運具。
 * 導航、路由守衛與所有能跳到某運具的連結，一律用 hasTransport() 判斷要不要顯示
 */
export const CORE_TRANSPORTS = ['rail'] // 後端 TRANSPORTS 的 core（一律開放，不受 init 影響）

export const useTransportStore = defineStore('transports', () => {
  const list = ref(CORE_TRANSPORTS.map((t) => ({ Transport: t, Core: true })))
  const loaded = ref(false) // 已從 init 取得（false＝只有核心運具的後備清單）
  const ai = ref(null) // init 的 Ai：後端有設定 AI 助理才有（連線資訊，沒有金鑰），App.vue 依它載入聊天元件
  const codes = computed(() => new Set(list.value.map((x) => x.Transport)))

  function apply(res) {
    const items = res?.data?.transports
    if (!Array.isArray(items)) return false
    const missing = CORE_TRANSPORTS.filter((t) => !items.some((x) => x.Transport === t))
    list.value = [...missing.map((t) => ({ Transport: t, Core: true })), ...items]
    loaded.value = true
    ai.value = res.data.Ai || null
    return true
  }

  /** 載入一次；timeoutMs 內沒回來就先回 false（請求仍在背景繼續，回來時照樣套用） */
  async function load(timeoutMs) {
    const req = api.init().then(apply)
    let timer
    const timeout = new Promise((resolve) => {
      timer = setTimeout(() => resolve('timeout'), timeoutMs)
    })
    try {
      const r = await Promise.race([req, timeout])
      return r === 'timeout' ? { ok: false, pending: req } : { ok: r }
    } catch (e) {
      return { ok: false, error: e }
    } finally {
      clearTimeout(timer)
    }
  }

  function has(t) {
    return codes.value.has(t)
  }

  return { list, loaded, ai, codes, apply, load, has }
})

/** 運具是否可用（元件外也能用：路由守衛、導航清單） */
export function hasTransport(t) {
  return useTransportStore().has(t)
}
