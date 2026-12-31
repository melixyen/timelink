<script setup>
/**
 * 第三版設計稿用的線條圖示（24×24、跟著文字顏色 currentColor）。
 * name：walk wait train bus more station line help filter edit back close globe chev chevu chevl chevr dblu dbld dbll dblr search clock swap sliders up share plus
 */
defineProps({
  name: { type: String, required: true },
  size: { type: [Number, String], default: 16 },
})
</script>

<template>
  <svg
    class="v3-icon"
    :width="size"
    :height="size"
    viewBox="0 0 24 24"
    aria-hidden="true"
    focusable="false"
    fill="none"
    stroke="currentColor"
    stroke-width="2.2"
    stroke-linecap="round"
    stroke-linejoin="round"
  >
    <template v-if="name === 'walk'">
      <circle cx="13" cy="4" r="2" fill="currentColor" stroke="none" />
      <path fill="currentColor" stroke="none" d="M10.5 8.5 8 21h2.2l1.6-7 2.2 2.2V21h2v-6.3l-2.3-2.3.7-3.2A6 6 0 0 0 19 12v-2a4 4 0 0 1-3.4-1.9l-1-1.6A2 2 0 0 0 12.9 6a2 2 0 0 0-.8.2L7 8.3V13h2V9.6z" />
    </template>
    <path v-else-if="name === 'plus'" d="M12 5v14M5 12h14" />
    <path v-else-if="name === 'wait'" d="M7 3h10M7 21h10M8 3c0 5 8 5 8 9s-8 4-8 9M16 3c0 5-8 5-8 9" />
    <template v-else-if="name === 'train'">
      <rect x="5" y="3" width="14" height="14" rx="3" />
      <path d="M5 10h14M8 21l2-4M16 21l-2-4" />
      <circle cx="9" cy="13.5" r=".8" fill="currentColor" />
      <circle cx="15" cy="13.5" r=".8" fill="currentColor" />
    </template>
    <template v-else-if="name === 'bus'">
      <rect x="4" y="3" width="16" height="15" rx="3" />
      <path d="M4 11h16M7 18v3M17 18v3" />
      <circle cx="8" cy="14.5" r=".8" fill="currentColor" />
      <circle cx="16" cy="14.5" r=".8" fill="currentColor" />
    </template>
    <g v-else-if="name === 'more'" fill="currentColor" stroke="none">
      <rect x="4" y="4" width="6.5" height="6.5" rx="1.8" />
      <rect x="13.5" y="4" width="6.5" height="6.5" rx="1.8" />
      <rect x="4" y="13.5" width="6.5" height="6.5" rx="1.8" />
      <circle cx="16.75" cy="16.75" r="3.3" />
    </g>
    <path v-else-if="name === 'station'" d="M3 10 12 4l9 6M5 10v10h14V10M9 20v-5h6v5" />
    <template v-else-if="name === 'line'">
      <circle cx="6" cy="6" r="2.4" />
      <circle cx="18" cy="18" r="2.4" />
      <path d="M8.4 6H14a4 4 0 0 1 0 8h-4a4 4 0 0 0 0 8h5.6" />
    </template>
    <template v-else-if="name === 'help'">
      <circle cx="12" cy="12" r="9" />
      <path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.7M12 17h.01" />
    </template>
    <path v-else-if="name === 'list'" stroke-width="2.4" d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01" />
    <path v-else-if="name === 'filter'" stroke-width="2.6" d="M4 6h16M7 12h10M10 18h4" />
    <path v-else-if="name === 'share'" stroke-width="2.4" d="M12 15V3M8 7l4-4 4 4M7 11H5v10h14V11h-2" />
    <path v-else-if="name === 'edit'" stroke-width="2.4" d="M4 20h4L19 9l-4-4L4 16z" />
    <path v-else-if="name === 'back' || name === 'chevl'" stroke-width="2.4" d="m15 5-7 7 7 7" />
    <path v-else-if="name === 'chevr'" stroke-width="2.4" d="m9 5 7 7-7 7" />
    <path v-else-if="name === 'close'" stroke-width="2.4" d="M6 6l12 12M18 6 6 18" />
    <template v-else-if="name === 'globe'">
      <circle cx="12" cy="12" r="9" />
      <path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18" />
    </template>
    <path v-else-if="name === 'chev'" stroke-width="2.4" d="m6 9 6 6 6-6" />
    <path v-else-if="name === 'chevu' || name === 'up'" stroke-width="2.4" d="m6 15 6-6 6 6" />
    <path v-else-if="name === 'dblu'" stroke-width="2.4" d="m6 12 6-6 6 6M6 19l6-6 6 6" />
    <path v-else-if="name === 'dbld'" stroke-width="2.4" d="m6 5 6 6 6-6M6 12l6 6 6-6" />
    <path v-else-if="name === 'dbll'" stroke-width="2.4" d="m12 6-6 6 6 6M19 6l-6 6 6 6" />
    <path v-else-if="name === 'dblr'" stroke-width="2.4" d="m5 6 6 6-6 6M12 6l6 6-6 6" />
    <template v-else-if="name === 'search'">
      <circle cx="11" cy="11" r="7" />
      <path stroke-width="2.4" d="m20 20-3.5-3.5" />
    </template>
    <template v-else-if="name === 'clock'">
      <circle cx="12" cy="12" r="9" />
      <path d="M12 7v5l3 2" />
    </template>
    <template v-else-if="name === 'chat'">
      <path d="M5 4.5h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-7l-4.5 3.5V17.5H5a2 2 0 0 1-2-2v-9a2 2 0 0 1 2-2z" />
      <path stroke-width="2.6" d="M8 11h.01M12 11h.01M16 11h.01" />
    </template>
    <path v-else-if="name === 'send'" stroke-width="2.4" d="M12 20V5M5.5 11.5 12 5l6.5 6.5" />
    <rect v-else-if="name === 'stop'" x="7" y="7" width="10" height="10" rx="1.5" fill="currentColor" />
    <path v-else-if="name === 'trash'" d="M4 7h16M9 7V4.5h6V7M6.5 7l1 13h9l1-13M10 11v5M14 11v5" />
    <template v-else-if="name === 'locate'">
      <circle cx="12" cy="12" r="6.5" />
      <circle cx="12" cy="12" r="2" fill="currentColor" stroke="none" />
      <path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3" />
    </template>
    <template v-else-if="name === 'map'">
      <path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z" />
      <circle cx="12" cy="9.5" r="2.5" />
    </template>
    <path v-else-if="name === 'min'" stroke-width="2.4" d="M5 18h14" />
    <path v-else-if="name === 'swap'" stroke-width="2.4" d="M7 4v16M3 8l4-4 4 4M17 20V4m4 12-4 4-4-4" />
    <path v-else-if="name === 'star' || name === 'starf'" :fill="name === 'starf' ? 'currentColor' : 'none'" stroke-width="2" d="m12 3.5 2.6 5.3 5.8.8-4.2 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.2-4.1 5.8-.8z" />
    <template v-else-if="name === 'sliders'">
      <path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12" />
      <circle cx="16" cy="6" r="2" />
      <circle cx="10" cy="12" r="2" />
      <circle cx="18" cy="18" r="2" />
    </template>
  </svg>
</template>

<style scoped>
.v3-icon {
  flex: none;
  vertical-align: middle;
}
</style>
