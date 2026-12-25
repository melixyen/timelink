<script setup>
/** 交通工具的彩色符號：rail 火車、bus 巴士 */
defineProps({ name: { type: String, required: true }, size: { type: Number, default: 34 } })
</script>

<template>
  <svg :width="size" :height="size" viewBox="0 0 40 40" aria-hidden="true" focusable="false">
    <template v-if="name === 'rail'">
      <path d="M12 31 7.5 37M28 31l4.5 6M10.5 34h19" stroke="#ffd36b" stroke-width="2.4" stroke-linecap="round" fill="none" />
      <path d="M20 3c8 0 11.5 3 11.5 9v13a6 6 0 0 1-6 6h-11a6 6 0 0 1-6-6V12c0-6 3.5-9 11.5-9z" fill="#f4f7fb" />
      <path d="M8.5 21h23v4a6 6 0 0 1-6 6h-11a6 6 0 0 1-6-6z" fill="#f0642d" />
      <path d="M11.5 11.5c0-2.5 1.5-3.5 3.5-3.5h10c2 0 3.5 1 3.5 3.5V18h-17z" fill="#16325c" />
      <path d="M13.5 12c0-1.3.7-2 2-2h3.3v6h-5.3z" fill="#7fc4f5" />
      <circle cx="13.5" cy="26" r="2" fill="#ffe08a" />
      <circle cx="26.5" cy="26" r="2" fill="#ffe08a" />
    </template>
    <template v-else>
      <rect x="4.5" y="13" width="3.5" height="8" rx="1.5" fill="#ffd36b" />
      <rect x="32" y="13" width="3.5" height="8" rx="1.5" fill="#ffd36b" />
      <rect x="10" y="31" width="5" height="5.5" rx="1.5" fill="#0b1c36" />
      <rect x="25" y="31" width="5" height="5.5" rx="1.5" fill="#0b1c36" />
      <rect x="7" y="4" width="26" height="29" rx="4.5" fill="#34b27b" />
      <rect x="12" y="6.5" width="16" height="4" rx="1.5" fill="#ffd36b" />
      <rect x="9.5" y="12.5" width="21" height="10" rx="2" fill="#16325c" />
      <path d="M11.5 14.5h7v6h-7z" fill="#7fc4f5" />
      <rect x="7" y="25" width="26" height="3" fill="#f4f7fb" />
      <circle cx="11.5" cy="29.8" r="1.6" fill="#ffe08a" />
      <circle cx="28.5" cy="29.8" r="1.6" fill="#ffe08a" />
    </template>
  </svg>
</template>
