<script setup>
/**
 * 選用交通工具：一排相連的開關，每格一種交通工具。用的時候藍底＋彩色符號，不用的時候整格灰階；至少留一種
 */
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import TransportIcon from '@/components/trip/TransportIcon.vue'

const props = defineProps({
  /** 可以選的：[{ key, label }] */
  items: { type: Array, required: true },
})
/** { rail: true, bus: false } */
const uses = defineModel({ type: Object, required: true })
const { t } = useI18n()
const last = ref(false)

function toggle(key) {
  const next = { ...uses.value, [key]: !uses.value[key] }
  last.value = !props.items.some((x) => next[x.key])
  if (!last.value) uses.value = next
}
</script>

<template>
  <div class="tpt" role="group" :aria-label="t('trip.use')">
    <span class="tpt__k">{{ t('trip.use') }}</span>
    <div class="tpt__row">
      <button v-for="x in items" :key="x.key" type="button" class="tpt__b" :class="{ 'is-on': uses[x.key] }" :aria-pressed="uses[x.key] ? 'true' : 'false'" @click="toggle(x.key)">
        <TransportIcon :name="x.key" /><span>{{ x.label }}</span>
      </button>
    </div>
    <p v-if="last" class="tpt__msg" role="alert">{{ t('trip.use.one') }}</p>
  </div>
</template>

<style scoped>
.tpt__k {
  display: block;
  margin: 0 2px 6px;
  font-size: 13px;
  font-weight: 800;
  color: var(--v3-text-2);
}
.tpt__row {
  display: flex;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 2px 0 var(--v3-line), 0 6px 14px rgba(15, 82, 173, 0.08);
}
.tpt__b {
  flex: 1 1 0;
  min-width: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  min-height: 54px;
  padding: 6px 8px;
  border: 0;
  background: #e8ecf1;
  color: #6b7480;
  font: inherit;
  font-size: 14px;
  font-weight: 800;
  line-height: 1.2;
  cursor: pointer;
  filter: grayscale(1);
  transition: background 0.2s, color 0.2s, filter 0.2s;
}
.tpt__b + .tpt__b {
  border-left: 1px solid #fff;
}
.tpt__b svg {
  flex: none;
  opacity: 0.55;
}
.tpt__b.is-on {
  background: var(--v3-blue);
  color: #fff;
  filter: none;
}
.tpt__b.is-on svg {
  opacity: 1;
}
.tpt__b:focus-visible {
  outline: 3px solid var(--v3-yellow);
  outline-offset: -3px;
}
.tpt__msg {
  margin: 6px 2px 0;
  font-size: 13px;
  color: #b3261e;
}
</style>
