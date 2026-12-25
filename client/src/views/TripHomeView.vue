<script setup>
/**
 * 首頁：完整的旅程查詢（鐵路＋公車）。畫面、動作、三層跳轉和軌道運輸是同一個元件（SearchView），
 * 只換掉查詢條件與結果（stores/tripSearch.js）、表單（components/trip/TripSearchForm.vue）與網址（composables/tripPage.js）
 */
import { provide } from 'vue'
import SearchView from '@/views/SearchView.vue'
import { SEARCH_PAGE } from '@/composables/useSearchPage'
import { tripPage } from '@/composables/tripPage'

provide(SEARCH_PAGE, tripPage)
</script>

<template>
  <SearchView />
</template>
