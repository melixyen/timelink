/**
 * 查詢頁的設定：軌道運輸（#/search）和首頁的旅程（#/）是同一套畫面（views/SearchView.vue 和它用的元件），
 * 不同的地方——查詢條件與結果（store）、網址、表單、選站、常用路線、起訖的名稱——由這裡提供。
 * 首頁用 provide(SEARCH_PAGE, …) 換成自己的（composables/tripPage.js）；沒有換的就是軌道運輸
 */
import { inject } from 'vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { useSearchStore } from '@/stores/search'
import { useSavedRoutes } from '@/composables/useSavedRoutes'

export const SEARCH_PAGE = Symbol('searchPage')

export const railPage = {
  path: '/search',
  name: 'search',
  titleKey: 'hero.title',
  leadKey: 'hero.lead',
  /** 「選擇路由」視窗的說明 */
  pickHintKey: 'picker.hint',
  store: useSearchStore,
  saved: useSavedRoutes,
  /** 查詢表單；null＝SearchForm */
  form: null,
  /** 起訖欄位的名稱：t(`${endKey}.from`)、t(`${endKey}.to`) */
  endKey: 'search',
  /** 選站視窗選好一端（EndPicker），寫進表單；空字串＝清除 */
  setEnd(form, side, code) {
    form[side] = code
  },
  /** (form) => { rail, bus }：選站視窗找哪幾種站 */
  uses: () => ({ rail: true, bus: false }),
  /** 在街道地圖上挑起訖的視窗；null＝沒有 */
  mapPicker: null,
  /** 起訖以外、只有這一頁才有的查詢條件 → 網址參數 */
  query: () => ({}),
  /** 網址 → 起訖與只有這一頁才有的條件（欄位同 store 的 form）；沒有起訖時回 null */
  read: (q) => (q.a && q.b ? { from: String(q.a), to: String(q.b) } : null),
  /** 記進常用、最近查詢的內容 */
  saveItem: (form) => ({ from: form.from, to: form.to }),
  /** 起訖顯示的名稱；item 是表單或常用的一筆，side 是 from｜to */
  endName(item, side) {
    const uid = item[side]
    return usePublicStationStore().stationName(uid) || uid
  },
  /** 沒有方案時的說明 */
  emptyText: (t) => t('search.result.empty'),
}

export const useSearchPage = () => inject(SEARCH_PAGE, railPage)
/** 這一頁的查詢條件與結果 */
export const useSearch = () => useSearchPage().store()
