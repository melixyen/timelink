<script setup>
/**
 * 選用交通工具：水滴形的藍色外框（左下角小圓角，其他三角全圓），左邊是短標籤（完整名稱當提示），右邊每種交通工具一個凹槽，裡面是滑動開關（其實是核取方塊）。
 * 用的時候藍底、彩色符號在左；不用的時候整個灰階，符號滑到右邊、字換到左邊。至少留一種
 */
import { onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import TransportIcon from '@/components/trip/TransportIcon.vue'

const props = defineProps({
  /** 可以選的：[{ key, label }] */
  items: { type: Array, required: true },
})
/** { rail: true, bus: false } */
const uses = defineModel({ type: Object, required: true })
const { t } = useI18n()

/** 框下面浮出的小字：trip.use 完整名稱（滑過或點標籤）、trip.use.one 不能全關；過幾秒自己收起來 */
const note = ref('')
let timer = 0
function show(key) {
  note.value = key
  clearTimeout(timer)
  timer = setTimeout(() => (note.value = ''), 3000)
}
/** 手機點一下時手指離開也算 leave，只看滑鼠的 */
const hover = (e, key) => e.pointerType === 'mouse' && show(key)
onBeforeUnmount(() => clearTimeout(timer))

function toggle(key, input) {
  const next = { ...uses.value, [key]: input.checked }
  if (props.items.some((x) => next[x.key])) {
    note.value = ''
    uses.value = next
  } else {
    input.checked = true
    show('trip.use.one')
  }
}
</script>

<template>
  <div class="tpt" role="group" :aria-label="t('trip.use')">
    <span class="tpt__k" aria-hidden="true" @pointerenter="hover($event, 'trip.use')" @pointerleave="hover($event, '')" @click="show('trip.use')">{{ t('trip.use.short') }}</span>
    <label v-for="x in items" :key="x.key" class="tpt__s">
      <input type="checkbox" :checked="uses[x.key]" @change="toggle(x.key, $event.target)" />
      <span class="tpt__b">
        <span class="tpt__o"><TransportIcon :name="x.key" /></span>
        <span class="tpt__t">{{ x.label }}</span>
      </span>
    </label>
    <p v-if="note" class="tpt__note" :role="note === 'trip.use' ? 'tooltip' : 'alert'">{{ t(note) }}</p>
  </div>
</template>

<style scoped>
.tpt {
  position: relative;
  z-index: 3;
  display: flex;
  gap: 9px;
  height: 44px;
  padding-right: 5px;
  border-radius: 22px 22px 22px 5px;
  background: linear-gradient(#1a69d2, #0d4a9f);
  font-weight: 800;
  line-height: 34px;
  white-space: nowrap;
  box-shadow: 0 2px 0 var(--v3-line), 0 6px 14px rgba(15, 82, 173, 0.18);
}
.tpt__k {
  flex: none;
  padding: 5px 3px 5px 16px;
  font-size: 14px;
  color: #fff;
  cursor: help;
}
/* 凹槽：整格都可以點 */
.tpt__s {
  flex: 1 1 auto;
  min-width: 0;
  padding: 5px 0;
  cursor: pointer;
  -webkit-tap-highlight-color: transparent;
}
.tpt__s input {
  position: absolute;
  opacity: 0;
  width: 1px;
  height: 1px;
}
.tpt__b {
  position: relative;
  display: block;
  height: 34px;
  padding: 0 22.5px;
  border-radius: 17px;
  background: linear-gradient(rgba(4, 24, 60, 0.12), rgba(255, 255, 255, 0.1)) #c3cad2;
  color: #454d57;
  font-size: 13px;
  text-align: center;
  box-shadow: inset 0 2px 4px rgba(4, 24, 60, 0.36), 0 0 0 2px #072a5c, 0 3px 0 rgba(255, 255, 255, 0.3);
  transition: background-color 0.25s, color 0.25s;
}
/* 圓圈：比底色深，亮面在左上 */
.tpt__o {
  position: absolute;
  z-index: 1;
  top: 2px;
  left: calc(100% - 32px);
  display: grid;
  place-items: center;
  width: 30px;
  height: 30px;
  border-radius: 50%;
  background: radial-gradient(circle at 34% 26%, rgba(255, 255, 255, 0.42), transparent 46%, rgba(0, 0, 0, 0.3)) #717984;
  box-shadow: 0 2px 4px rgba(4, 16, 38, 0.5), inset 0 1px 1px rgba(255, 255, 255, 0.5), inset 0 -2px 4px rgba(0, 0, 0, 0.3);
  transition: left 0.25s var(--v3-ease), background-color 0.25s;
}
.tpt__o svg {
  filter: grayscale(1);
  transition: filter 0.25s;
}
.tpt__t {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  transform: translateX(-12.5px);
  transition: transform 0.25s var(--v3-ease);
}
.tpt__s input:checked + .tpt__b {
  background-color: #1a69d3;
  color: #fff;
}
.tpt__s input:checked + .tpt__b .tpt__o {
  left: 2px;
  background-color: #103f86;
}
.tpt__s input:checked + .tpt__b svg {
  filter: none;
}
.tpt__s input:checked + .tpt__b .tpt__t {
  transform: translateX(12.5px);
}
.tpt__s input:focus-visible + .tpt__b {
  outline: 2.5px solid var(--v3-yellow);
  outline-offset: 1px;
}
.tpt__note {
  position: absolute;
  top: calc(100% + 6px);
  left: 14px;
  margin: 0;
  padding: 5px 11px;
  border-radius: 9px;
  background: var(--v3-navy);
  color: #fff;
  font-size: 12.5px;
  font-weight: 700;
  line-height: 1.5;
  pointer-events: none;
}
@media (prefers-reduced-motion: reduce) {
  .tpt__b,
  .tpt__b * {
    transition: none;
  }
}
</style>
