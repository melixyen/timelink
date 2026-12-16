<script setup>
/**
 * 「最佳」標籤的小圖示（白色線條，畫在有底色的小方塊裡）。中文、日文的標籤用一個字就看得懂，
 * 其他語系三個字母的縮寫（Ely／Fst…）看不懂，改畫圖示：
 * Fastest 終點旗、latest（抵達時刻模式的最晚出發）月亮、ShortestTime 碼錶、FewestTransfers 直線箭頭、Cheapest 硬幣。
 * 快速排序按鈕也畫同樣的圖示當圖例。顏色用 currentColor，由外層決定。
 */
defineProps({
  name: { type: String, required: true },
  size: { type: Number, default: 12 },
})
</script>

<template>
  <svg
    class="badge-icon"
    :width="size"
    :height="size"
    viewBox="0 0 12 12"
    fill="none"
    stroke="currentColor"
    stroke-width="1.5"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
    focusable="false"
  >
    <template v-if="name === 'Fastest'">
      <path d="M2.5 1.2v9.6" />
      <path d="M2.5 1.8h7l-1.6 2.2 1.6 2.2h-7z" fill="currentColor" />
    </template>
    <template v-else-if="name === 'latest'">
      <path d="M7.2 1.3a4.7 4.7 0 1 0 3.5 7.4 3.8 3.8 0 0 1-3.5-7.4z" fill="currentColor" stroke-width="1" />
    </template>
    <template v-else-if="name === 'ShortestTime'">
      <circle cx="6" cy="7" r="3.9" />
      <path d="M4.6 1.2h2.8M6 1.2v1.9M6 7l1.6-1.6" />
    </template>
    <template v-else-if="name === 'FewestTransfers'">
      <path d="M1.2 6h8.6M7 3.2 9.8 6 7 8.8" />
    </template>
    <template v-else-if="name === 'Cheapest'">
      <circle cx="6" cy="6" r="4.8" />
      <path d="M7.4 4.3c-.3-.5-.8-.8-1.4-.8-.8 0-1.4.4-1.4 1.1 0 1.5 2.9.8 2.9 2.3 0 .7-.6 1.1-1.5 1.1-.6 0-1.1-.3-1.5-.8M6 2.6v.9M6 8v.9" stroke-width="1.1" />
    </template>
  </svg>
</template>
