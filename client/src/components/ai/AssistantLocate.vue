<script setup>
/** 聊天室裡的問答框：請用戶提供所在位置。按了才會出現瀏覽器的授權詢問，拿到座標後由 store 代為送出 */
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'

defineProps({
  /** { state: ''｜'busy'｜'done'｜'denied'｜'failed' } */
  ask: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})
defineEmits(['locate', 'type'])
const { t } = useI18n()
</script>

<template>
  <div class="ai-loc" role="group" :aria-label="t('ai.loc.title')">
    <p v-if="ask.state === 'done'" class="ai-loc__done"><span aria-hidden="true">✓</span> {{ t('ai.loc.done') }}</p>
    <template v-else>
      <p>{{ t('ai.loc.hint') }}</p>
      <p v-if="ask.state === 'denied' || ask.state === 'failed'" class="ai-loc__err" role="alert">{{ t(`ai.loc.${ask.state}`) }}</p>
      <div class="ai-loc__btns">
        <button type="button" class="is-main" :disabled="disabled || ask.state === 'busy'" @click="$emit('locate')">
          <V3Icon name="locate" :size="19" />{{ t(ask.state === 'busy' ? 'ai.loc.busy' : 'ai.loc.get') }}
        </button>
        <button type="button" @click="$emit('type')">{{ t('ai.loc.type') }}</button>
      </div>
    </template>
  </div>
</template>

<style scoped>
.ai-loc {
  width: 86%;
  box-sizing: border-box;
  padding: 12px;
  border: 1.5px solid var(--v3-blue);
  border-radius: 14px;
  background: #fff;
}
.ai-loc p {
  margin: 0 0 10px;
  color: var(--v3-text-2);
  font-size: 14px;
  line-height: 1.55;
}
.ai-loc p.ai-loc__err {
  color: #8f1d1d;
}
.ai-loc p.ai-loc__done {
  margin: 0;
  color: #17552a;
}
.ai-loc__btns {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.ai-loc button {
  min-height: 44px;
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 8px 14px;
  border: 1.5px solid var(--v3-line);
  border-radius: 12px;
  background: #fff;
  color: var(--v3-text);
  font: inherit;
  font-size: 15px;
  cursor: pointer;
}
.ai-loc button.is-main {
  border-color: var(--v3-blue);
  background: var(--v3-blue);
  color: #fff;
  font-weight: 600;
}
.ai-loc button:disabled {
  border-color: #a9b6c6;
  background: #a9b6c6;
  cursor: default;
}
.ai-loc button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
</style>
