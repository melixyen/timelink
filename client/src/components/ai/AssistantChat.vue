<script setup>
/**
 * AI 助理的對話：最新的在最下面、有新訊息自動捲到底，輸入框固定在底部。
 * 等回覆時也能送出（排著，回覆完一起送），旁邊有停止鈕。
 * Enter 送出、Shift＋Enter 換行；注音、拼音選字時按的 Enter 不送出
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import AssistantCards from '@/components/ai/AssistantCards.vue'
import AssistantLocate from '@/components/ai/AssistantLocate.vue'
import { hasTransport } from '@/stores/transports'
import { useAssistantStore } from '@/stores/assistant'

const { t } = useI18n()
const ai = useAssistantStore()
const list = ref(null)
const input = ref(null)

const examples = computed(() => [t('ai.ex.rail'), ...(hasTransport('bus') ? [t('ai.ex.mix'), t('ai.ex.bus')] : []), t('ai.ex.last'), t('ai.ex.help')])

/** 選項只有最後一則能按：後面又聊了別的，再按舊的選項會接錯話 */
const lastId = computed(() => ai.messages.at(-1)?.id)

function toEnd(smooth = true) {
  nextTick(() => {
    const el = list.value
    if (el) el.scrollTo({ top: el.scrollHeight, behavior: smooth ? 'smooth' : 'instant' })
  })
}
watch(() => [ai.messages.length, ai.waiting.length, ai.sending, ai.messages.at(-1)?.ask?.state], () => toEnd())
onMounted(() => {
  toEnd(false)
  grow()
})

/** 輸入框高度跟著內容，每一行都完整露出來；最多幾行由 CSS 的 max-height 決定，超過才在框裡捲動 */
function grow() {
  const el = input.value
  if (!el) return
  const box = list.value
  const atEnd = box && box.scrollHeight - box.scrollTop - box.clientHeight < 4
  el.style.height = 'auto'
  // scrollHeight 不含上下框線，要補回來，不然字會被切掉
  const need = el.scrollHeight + el.offsetHeight - el.clientHeight
  el.style.height = `${need}px`
  el.style.overflowY = need > el.offsetHeight ? 'auto' : 'hidden'
  // 輸入框長高會蓋到最後一則，原本就在最底下時跟著捲
  if (atEnd) box.scrollTop = box.scrollHeight
}
// 輸入框變窄（停止鈕出現、視窗縮小）時字會多換一行，也要重算
let inputWidth = 0
const inputSize = new ResizeObserver(() => {
  const w = input.value?.offsetWidth || 0
  if (w === inputWidth) return
  inputWidth = w
  grow()
})
onMounted(() => inputSize.observe(input.value))
onBeforeUnmount(() => inputSize.disconnect())
/** 停止後放回來的字可能超過上限，刪短了才能送 */
const tooLong = computed(() => ai.draft.trim().length > ai.maxLength)
watch(() => ai.draft, () => nextTick(grow))
function submit() {
  const v = ai.draft.trim()
  if (!v || tooLong.value) return
  ai.draft = ''
  ai.send(v)
}
function stop() {
  ai.stop()
  // 停止鈕不見了，焦點放回輸入框；手機不放，免得跳出鍵盤
  if (window.matchMedia('(hover: hover)').matches) input.value?.focus({ preventScroll: true })
}
function onEnter(e) {
  if (e.shiftKey || e.isComposing || e.keyCode === 229) return
  e.preventDefault()
  submit()
}
const time = (at) => {
  const d = new Date(at)
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
}

defineExpose({
  focus(withInput) {
    toEnd(false)
    if (withInput) input.value?.focus({ preventScroll: true })
  },
})
</script>

<template>
  <div ref="list" class="ai-list" role="log" aria-live="polite" tabindex="0" :aria-label="t('ai.log')">
    <div class="ai-msg is-assistant">
      <p class="ai-bub">{{ t('ai.hello') }}</p>
      <div v-if="!ai.messages.length" class="ai-chips">
        <button v-for="x in examples" :key="x" type="button" @click="ai.send(x)">{{ x }}</button>
      </div>
    </div>
    <div v-for="m in ai.messages" :key="m.id" class="ai-msg" :class="`is-${m.role}`">
      <p class="ai-bub">{{ m.text }}</p>
      <button v-for="(d, i) in m.done || []" :key="i" type="button" class="ai-done" :disabled="!d.href" @click="ai.go(d.href)">
        <span class="ai-done__ok" aria-hidden="true">✓</span><span>{{ d.text }}</span><V3Icon v-if="d.href" name="chevr" :size="14" />
      </button>
      <div v-if="m.choices?.length" class="ai-chips is-col">
        <button v-for="(c, i) in m.choices" :key="i" type="button" @click="ai.go(c.open)">
          <b>{{ c.label }}</b><small v-if="c.detail">{{ c.detail }}</small>
        </button>
      </div>
      <AssistantLocate v-if="m.ask?.kind === 'locate'" :ask="m.ask" :disabled="ai.sending" @locate="ai.shareLocation(m)" @type="input?.focus()" />
      <p v-for="x in m.notes || []" :key="x" class="ai-near">{{ x }}</p>
      <AssistantCards v-if="m.cards?.length" :cards="m.cards" @open="ai.go" />
      <div v-if="m.options?.length" class="ai-chips">
        <button v-for="x in m.options" :key="x" type="button" :disabled="ai.sending || m.id !== lastId" @click="ai.send(x)">{{ x }}</button>
      </div>
      <button v-if="m.role === 'error' && m.retry" type="button" class="ai-retry" :disabled="ai.sending" @click="ai.retry(m)">{{ t('bus.retry') }}</button>
      <p v-if="m.stopped" class="ai-state">{{ t('ai.stopped') }}<button type="button" :disabled="ai.sending" @click="ai.retry(m)">{{ t('bus.retry') }}</button></p>
      <time>{{ time(m.at) }}</time>
    </div>
    <div v-if="ai.sending" class="ai-msg is-assistant">
      <p class="ai-bub ai-typing" :aria-label="t('ai.thinking')"><i /><i /><i /></p>
    </div>
    <div v-if="ai.waiting.length" class="ai-msg is-user is-waiting">
      <p v-for="x in ai.waiting" :key="x.id" class="ai-bub">{{ x.text }}</p>
      <p class="ai-state">{{ t('ai.waiting') }}</p>
    </div>
  </div>
  <form class="ai-in" :class="{ 'is-busy': ai.sending }" @submit.prevent="submit">
    <textarea
      ref="input"
      v-model="ai.draft"
      rows="1"
      :maxlength="ai.maxLength"
      :placeholder="t('ai.placeholder')"
      :aria-label="t('ai.placeholder')"
      enterkeyhint="send"
      @keydown.enter="onEnter"
    />
    <button v-if="ai.sending" type="button" class="is-stop" :aria-label="t('ai.stop')" :title="t('ai.stop')" @click="stop">
      <V3Icon name="stop" :size="22" />
    </button>
    <button type="submit" :disabled="!ai.draft.trim() || tooLong" :aria-label="t('ai.send')" :title="t('ai.send')">
      <V3Icon name="send" :size="22" />
    </button>
    <p class="ai-in__note"><b v-if="tooLong">{{ ai.draft.trim().length }}/{{ ai.maxLength }}</b> {{ t('ai.notice') }}</p>
  </form>
</template>

<style scoped>
.ai-list {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 14px 12px 8px;
  background: var(--v3-bg);
  outline: none;
}
.ai-list:focus-visible {
  box-shadow: inset 0 0 0 2px var(--v3-blue);
}
.ai-msg {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
  margin-bottom: 14px;
}
.ai-msg.is-user {
  align-items: flex-end;
}
.ai-bub {
  max-width: 86%;
  margin: 0;
  padding: 10px 13px;
  border: 1px solid var(--v3-line);
  border-radius: 4px 16px 16px 16px;
  background: #fff;
  color: var(--v3-text);
  font-size: 15.5px;
  line-height: 1.6;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.is-user .ai-bub {
  border-color: transparent;
  border-radius: 16px 4px 16px 16px;
  background: var(--v3-blue);
  color: #fff;
}
.is-waiting .ai-bub {
  border: 1.5px dashed var(--v3-blue);
  background: #eaf2fb;
  color: var(--v3-blue-dk);
}
.ai-state {
  display: flex;
  align-items: center;
  gap: 4px;
  margin: 0;
  color: var(--v3-text-2);
  font-size: 13px;
}
.ai-state button {
  min-height: 36px;
  padding: 0 8px;
  border: 0;
  background: none;
  color: var(--v3-blue-dk);
  font: inherit;
  font-weight: 600;
  cursor: pointer;
}
.ai-state button:disabled {
  color: var(--v3-text-3);
  cursor: default;
}
.is-error .ai-bub {
  border-color: #e5a3a3;
  background: #fff3f2;
  color: #8f1d1d;
}
.ai-msg time {
  color: var(--v3-text-3);
  font-size: 12px;
}
.ai-done {
  max-width: 100%;
  min-height: 36px;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  border: 0;
  border-radius: 10px;
  background: #e3f1e6;
  color: #17552a;
  font: inherit;
  font-size: 13.5px;
  line-height: 1.4;
  text-align: left;
  cursor: pointer;
}
.ai-done:disabled {
  cursor: default;
}
.ai-done__ok {
  font-weight: 700;
}
.ai-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.ai-chips button,
.ai-retry {
  min-height: 40px;
  padding: 7px 14px;
  border: 1.5px solid var(--v3-blue);
  border-radius: 20px;
  background: #fff;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 14.5px;
  text-align: left;
  cursor: pointer;
}
.ai-chips button:hover,
.ai-retry:hover {
  background: #eaf2fb;
}
.ai-chips button:disabled {
  border-color: var(--v3-line);
  color: var(--v3-text-3);
  background: transparent;
  cursor: default;
}
.ai-near {
  margin: 0;
  color: var(--v3-text-2);
  font-size: 14px;
  line-height: 1.5;
}
.ai-chips.is-col {
  flex-direction: column;
  align-items: stretch;
  width: 86%;
}
.ai-chips.is-col button {
  border-radius: 12px;
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 2px 10px;
}
.ai-chips small {
  color: var(--v3-text-2);
  font-size: 13px;
}
.ai-chips button:focus-visible,
.ai-done:focus-visible,
.ai-retry:focus-visible,
.ai-state button:focus-visible,
.ai-in button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.ai-typing {
  display: flex;
  gap: 5px;
  padding: 15px 14px;
}
.ai-typing i {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--v3-text-3);
  animation: ai-dot 1.1s ease-in-out infinite;
}
.ai-typing i:nth-child(2) {
  animation-delay: 0.16s;
}
.ai-typing i:nth-child(3) {
  animation-delay: 0.32s;
}
@keyframes ai-dot {
  50% {
    transform: translateY(-4px);
    opacity: 0.45;
  }
}
@media (prefers-reduced-motion: reduce) {
  .ai-typing i {
    animation-name: none;
  }
}
.ai-in {
  flex: none;
  display: grid;
  grid-template-columns: 1fr auto;
  align-items: end;
  gap: 6px 8px;
  padding: 10px 12px calc(8px + env(safe-area-inset-bottom, 0px));
  border-top: 1px solid var(--v3-line);
  background: #fff;
}
.ai-in.is-busy {
  grid-template-columns: 1fr auto auto;
}
.ai-in textarea {
  width: 100%;
  min-height: 44px;
  max-height: calc(22px * 4 + 21px); /* 四行＋上下內距與框線 */
  box-sizing: border-box;
  resize: none;
  padding: 9px 13px;
  border: 1.5px solid var(--v3-line);
  border-radius: 14px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  font-size: 16px; /* 小於 16px 時 iOS 點輸入框會放大畫面 */
  line-height: 22px;
}
.ai-in textarea:focus {
  border-color: var(--v3-blue);
  outline: none;
  box-shadow: 0 0 0 3px rgba(10, 89, 174, 0.18);
}
.ai-in button {
  width: 44px;
  height: 44px;
  border: 0;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background: var(--v3-blue);
  color: #fff;
  cursor: pointer;
}
.ai-in button.is-stop {
  border: 2px solid var(--v3-text);
  background: #fff;
  color: var(--v3-text);
}
.ai-in button:disabled {
  background: #a9b6c6;
  cursor: default;
}
.ai-in__note b {
  color: #8f1d1d;
}
.ai-in__note {
  grid-column: 1 / -1;
  margin: 0;
  color: var(--v3-text-3);
  font-size: 12px;
  line-height: 1.4;
}
</style>
