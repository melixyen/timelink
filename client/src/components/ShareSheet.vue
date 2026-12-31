<script setup>
/**
 * 分享一個方案的視窗（不能用系統分享、在電腦、或要先提醒連結裡有位置時）：文字、QR Code、複製。
 * QR 在前端產生（npm qrcode），內容只有連結；複製的是文字加連結
 */
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Sheet from '@/components/V3Sheet.vue'
import V3Icon from '@/components/V3Icon.vue'

/** data：{ open, name, text, url, note }（composables/useShareTrip.js） */
const props = defineProps({ data: { type: Object, required: true } })
const { t } = useI18n()

const svg = ref('')
const copied = ref(false)
const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function'

watch(
  () => props.data.open,
  async (v) => {
    if (!v) return
    copied.value = false
    svg.value = ''
    const url = props.data.url
    try {
      const QRCode = (await import('qrcode')).default
      const out = await QRCode.toString(url, { type: 'svg', margin: 1, errorCorrectionLevel: 'L', color: { dark: '#13284a', light: '#ffffff' } })
      if (url === props.data.url) svg.value = out
    } catch {
      /* 沒有 QR Code 還是可以複製 */
    }
  },
)

const all = () => `${props.data.text}\n${props.data.url}`
async function copy() {
  try {
    await navigator.clipboard.writeText(all())
    copied.value = true
  } catch {
    window.prompt(t('bus.qr.copyManual'), props.data.url)
  }
}
async function share() {
  try {
    await navigator.share({ title: props.data.name, text: props.data.text, url: props.data.url })
  } catch {
    /* 使用者取消 */
  }
}
</script>

<template>
  <V3Sheet :model-value="data.open" from="bottom" :title="t('share.title')" @update:model-value="data.open = $event">
    <div class="v3-share">
      <p class="v3-share__text">{{ data.text }}</p>
      <!-- eslint-disable-next-line vue/no-v-html -->
      <div v-if="svg" class="v3-share__qr" role="img" :aria-label="t('bus.qr.alt', { name: data.name })" v-html="svg" />
      <p v-if="data.note" class="v3-share__note">{{ data.note }}</p>
      <div class="v3-share__btns">
        <button type="button" @click="copy">{{ copied ? t('bus.qr.copied') : t('share.copy') }}</button>
        <button v-if="canShare" type="button" class="is-light" @click="share"><V3Icon name="share" :size="16" />{{ t('bus.qr.share') }}</button>
      </div>
    </div>
  </V3Sheet>
</template>

<style scoped>
.v3-share {
  display: grid;
  gap: 12px;
  width: 100%;
  max-width: 460px;
  margin: 0 auto;
}
.v3-share__text,
.v3-share__note {
  margin: 0;
  overflow-wrap: anywhere;
}
.v3-share__text {
  white-space: pre-line;
  font-size: 13.5px;
  line-height: 1.65;
  color: var(--v3-text);
  background: var(--v3-bg);
  border-radius: 10px;
  padding: 11px 13px;
}
.v3-share__qr {
  justify-self: center;
  width: 148px;
  aspect-ratio: 1;
  border: 1px solid var(--v3-line);
  border-radius: 10px;
  padding: 6px;
  background: #fff;
}
.v3-share__qr :deep(svg) {
  display: block;
  width: 100%;
  height: 100%;
}
.v3-share__note {
  font-size: 12.5px;
  line-height: 1.5;
  color: #7a5200;
  background: #fff3cf;
  border-radius: 8px;
  padding: 8px 10px;
}
/* 文字長、螢幕矮時內容捲動，按鈕留在底下 */
.v3-share__btns {
  position: sticky;
  bottom: 0;
  padding: 4px 0;
  background: #fff;
  display: flex;
  gap: 10px;
}
.v3-share__btns button {
  appearance: none;
  font: inherit;
  font-size: 15px;
  font-weight: 700;
  cursor: pointer;
  flex: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  min-height: 46px;
  border: 0;
  border-radius: 10px;
  background: var(--v3-blue);
  color: #fff;
}
.v3-share__btns .is-light {
  background: #e3ecf8;
  color: var(--v3-blue-dk);
}
.v3-share__btns button:focus-visible {
  outline: 2.5px solid var(--v3-navy);
  outline-offset: 2px;
}
</style>
