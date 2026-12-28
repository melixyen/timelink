<script setup>
/**
 * 整頁滑出的地圖視窗（樣式同 V3Sheet from="right"）：標題列、地圖上方的一排、地圖、清單。各功能的地圖都用這一個，
 * 要畫什麼、要聽什麼事件直接寫在這裡，原樣交給 MapView（markers、lines、circles、focus、v-model:view、@tap、@pick…）
 *
 * 插槽
 *   bar        地圖上方（按鈕、說明），參數 state；沒有內容時不占位置
 *   side       清單：手機在下方，桌機在右邊
 *   預設、popup、failed  見 MapView.vue
 *
 * 顯示時才鎖住頁面捲動、回應 Esc、把焦點移進面板；藏起來或銷毀時放開
 * embed：不滑出、不要標題列，直接畫在放它的地方（起訖選擇器的「地圖」分頁）；捲動、Esc、焦點都歸外面的視窗管
 */
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import MapView from '@/components/map/MapView.vue'
import V3Icon from '@/components/V3Icon.vue'
import { trainLockScroll, trainModalStack, trainUnlockScroll } from '@/train_ui_frame/utils'

defineOptions({ inheritAttrs: false })
const props = defineProps({
  /** 地圖存在；false 時整個銷毀 */
  alive: { type: Boolean, default: false },
  /** 顯示中。存在但不顯示時只是藏起來（進站牌頁時），回上一頁直接顯示同一張地圖，不重建、不重打 API */
  visible: { type: Boolean, default: true },
  title: { type: String, default: '' },
  /** 嵌在別的視窗裡（見上） */
  embed: { type: Boolean, default: false },
})
const emit = defineEmits(['close'])
const { t } = useI18n()

const state = ref('loading')
const panel = ref(null)
const token = {}
let lastFocus = null
let held = false

function onKey(e) {
  if (e.key !== 'Escape' || trainModalStack[trainModalStack.length - 1] !== token) return
  e.stopPropagation()
  emit('close')
}
function hold() {
  if (held || props.embed) return
  held = true
  lastFocus = document.activeElement
  trainModalStack.push(token)
  trainLockScroll()
  document.addEventListener('keydown', onKey)
  nextTick(() => panel.value?.focus({ preventScroll: true }))
}
function release(restoreFocus) {
  if (!held) return
  held = false
  const i = trainModalStack.indexOf(token)
  if (i >= 0) trainModalStack.splice(i, 1)
  trainUnlockScroll()
  document.removeEventListener('keydown', onKey)
  if (restoreFocus) lastFocus?.focus?.({ preventScroll: true })
}

watch(
  () => props.alive && props.visible,
  (v) => {
    if (v) hold()
    else release(props.alive === false)
  },
  { immediate: true },
)
onBeforeUnmount(() => release(false))
</script>

<template>
  <div v-if="embed && alive" v-show="visible" class="map-win-emb">
    <div v-if="$slots.bar" class="map-win__bar"><slot name="bar" :state="state" /></div>
    <div class="map-win" :class="{ 'has-side': $slots.side }">
      <MapView v-bind="$attrs" v-model:state="state" :visible="visible" :label="title">
        <template v-for="name in ['default', 'popup', 'failed'].filter((x) => $slots[x])" #[name]="p">
          <slot :name="name" v-bind="p" />
        </template>
      </MapView>
      <section v-if="$slots.side" class="map-win__side"><slot name="side" :state="state" /></section>
    </div>
  </div>
  <Teleport v-else-if="!embed" to="body">
    <transition name="v3-sheet-right">
      <div
        v-if="alive"
        v-show="visible"
        ref="panel"
        class="v3-sheet is-right"
        role="dialog"
        aria-modal="true"
        :aria-label="title"
        tabindex="-1"
      >
        <div v-if="title" class="v3-sheet__head">
          <b>{{ title }}</b>
          <button type="button" class="v3-x" :aria-label="t('common.close')" @click="emit('close')">
            <V3Icon name="close" :size="16" />
          </button>
        </div>
        <div class="v3-sheet__body">
          <div v-if="$slots.bar" class="map-win__bar"><slot name="bar" :state="state" /></div>
          <div class="map-win" :class="{ 'has-side': $slots.side }">
            <MapView v-bind="$attrs" v-model:state="state" :visible="visible" :label="title">
              <template v-for="name in ['default', 'popup', 'failed'].filter((x) => $slots[x])" #[name]="p">
                <slot :name="name" v-bind="p" />
              </template>
            </MapView>
            <section v-if="$slots.side" class="map-win__side"><slot name="side" :state="state" /></section>
          </div>
        </div>
      </div>
    </transition>
  </Teleport>
</template>

<style scoped>
.map-win-emb {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  padding-top: 8px;
}
.map-win-emb .map-win {
  min-height: 0;
}
/* 面板貼齊螢幕邊，標題自己留白 */
.v3-sheet__head {
  margin: 0;
  padding: 8px 10px 8px 16px;
}
.map-win__bar {
  flex: none;
  display: grid;
  gap: 8px;
  padding: 0 12px 8px;
}
.map-win__bar:empty {
  display: none;
}
.map-win {
  flex: 1;
  display: grid;
  grid-template-rows: minmax(300px, 1fr);
}
.map-win.has-side {
  min-height: 0;
  grid-template-rows: minmax(200px, 1fr) minmax(0, 46%);
}
.map-win__side {
  display: flex;
  flex-direction: column;
  min-height: 0;
  background: #fff;
  box-shadow: 0 -4px 14px rgba(11, 28, 54, 0.12);
}
@media (min-width: 1024px) {
  .map-win.has-side {
    grid-template-columns: minmax(0, 1fr) 380px;
    grid-template-rows: minmax(0, 1fr);
  }
}
</style>
