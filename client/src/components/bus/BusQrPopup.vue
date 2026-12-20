<script setup>
/**
 * QR Code／分享（不記 history 的 popup，開發指引 bus_d2 §4.2）：QR 內容就是目前頁面的完整網址，
 * 掃描後直接進同一個路線或站牌頁（冷啟動）。QR 在前端產生（npm qrcode），不用 Google Chart API
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

import V3Sheet from '@/components/V3Sheet.vue'
import BusIcon from '@/components/bus/BusIcon.vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  title: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const open = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
})
const url = ref('')
const svg = ref('')
const copied = ref(false)
const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function'

watch(
  () => props.modelValue,
  async (v) => {
    if (!v) return
    copied.value = false
    url.value = window.location.href
    try {
      const QRCode = (await import('qrcode')).default
      svg.value = await QRCode.toString(url.value, { type: 'svg', margin: 1, errorCorrectionLevel: 'M', color: { dark: '#13284a', light: '#ffffff' } })
    } catch {
      svg.value = ''
    }
  },
  { immediate: true },
)

async function copy() {
  try {
    await navigator.clipboard.writeText(url.value)
    copied.value = true
  } catch {
    copied.value = false
    window.prompt(t('bus.qr.copyManual'), url.value)
  }
}
async function share() {
  try {
    await navigator.share({ title: props.title || document.title, url: url.value })
  } catch {
    /* 使用者取消 */
  }
}
</script>

<template>
  <V3Sheet v-model="open" from="bottom" :title="t('bus.qr.title')">
    <div class="bus-pop bus-qr">
      <p v-if="title" class="bus-qr__name">{{ title }}</p>
      <!-- eslint-disable-next-line vue/no-v-html -->
      <div v-if="svg" class="bus-qr__img" role="img" :aria-label="t('bus.qr.alt', { name: title })" v-html="svg" />
      <p class="bus-qr__url">{{ url }}</p>
      <div class="bus-pop__btns">
        <button type="button" class="bus-btn" @click="copy">
          <BusIcon name="copy" :size="16" />{{ copied ? t('bus.qr.copied') : t('bus.qr.copy') }}
        </button>
        <button v-if="canShare" type="button" class="bus-btn is-light" @click="share">
          <BusIcon name="share" :size="16" />{{ t('bus.qr.share') }}
        </button>
      </div>
    </div>
  </V3Sheet>
</template>

<style scoped>
.bus-qr {
  justify-items: center;
  text-align: center;
}
.bus-qr__name {
  margin: 0;
  font-weight: 800;
  font-size: 16px;
  color: var(--v3-navy);
}
.bus-qr__img {
  width: min(240px, 70vw);
  aspect-ratio: 1;
  background: #fff;
  border: 1px solid var(--v3-line);
  border-radius: 10px;
  padding: 8px;
}
.bus-qr__img :deep(svg) {
  display: block;
  width: 100%;
  height: 100%;
}
.bus-qr__url {
  margin: 0;
  max-width: 100%;
  font-size: 12px;
  color: var(--v3-text-3);
  overflow-wrap: anywhere;
}
</style>
