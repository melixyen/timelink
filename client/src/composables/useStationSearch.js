/**
 * 車站的文字搜尋：先用本地的（站名、英文、站碼），一個都沒有才問後端模糊比對（拼音、簡體），避免過度消耗查詢額度。
 * 問到的結果各用各的，換了字、或別的輸入框也在找時不會混進來
 */
import { computed, onScopeDispose, ref, toValue, watch } from 'vue'
import { config } from '@/config'
import { usePublicStationStore } from '@/stores/publicStation'

/** keyword：ref 或 getter；max：本地最多幾筆。回傳符合的車站，沒有打字時是空的 */
export function useStationSearch(keyword, max) {
  const store = usePublicStationStore()
  const q = computed(() => toValue(keyword).trim())
  const far = ref([])
  let timer = null
  watch(
    q,
    (now, before) => {
      clearTimeout(timer)
      if (!now || store.searchLocal(now, 1).length) {
        far.value = []
        return
      }
      // 停下來才問，等的時候先留著上一次的結果，清單才不會閃一下「找不到」；一打開就有字的（關掉選單再打開）直接問
      timer = setTimeout(async () => {
        const list = await store.searchRemote(now, config.stationSearchLimit)
        if (now === q.value) far.value = list
      }, before === undefined ? 0 : 350)
    },
    { immediate: true },
  )
  onScopeDispose(() => clearTimeout(timer))
  return computed(() => {
    const near = q.value ? store.searchLocal(q.value, max) : []
    return near.length || !q.value ? near : far.value
  })
}
