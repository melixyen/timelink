<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicStationStore } from '@/stores/publicStation'
import RailwayMapPicker from '@/components/RailwayMapPicker.vue'
import StationList from '@/components/StationList.vue'
import { useIsMobile } from '@/utils/media'
import { trainLockScroll, trainUnlockScroll } from '@/train_ui_frame/utils'

const props = defineProps({
  modelValue: { type: String, default: '' },
  label: { type: String, default: '' },
  labelKey: { type: String, default: '' },
  placeholderKey: { type: String, default: 'station.placeholder' },
})

const emit = defineEmits(['update:modelValue'])

const { t } = useI18n()
const stationStore = usePublicStationStore()
const open = ref(false)
const keyword = ref('')
const selectedLine = ref('')
const mapOpen = ref(false)

const selected = computed(() => (props.modelValue ? stationStore.stationName(props.modelValue) : ''))
const fieldLabel = computed(() => (props.labelKey ? t(props.labelKey) : props.label))
const kw = computed(() => keyword.value.trim())

function choose(station) {
  emit('update:modelValue', station.StationUID)
  open.value = false
  keyword.value = ''
}

function clear() {
  emit('update:modelValue', '')
}

/** 開出路網圖選站（先把下拉面板收起來） */
function openMap() {
  open.value = false
  mapOpen.value = true
}

/** 路網圖選好車站：回填給上層（出發站／到達站） */
function chooseFromMap(uid) {
  emit('update:modelValue', uid)
  keyword.value = ''
}

/**
 * 下拉面板的位置與高度（桌面版）：面板要能完整看到搜尋列、路線區與車站清單。
 * 1. 下拉位置到畫面底部放得下（最多 PANEL_MAX 高）：照常往下開
 * 2. 放不下：先縮短高度，最短到「搜尋列＋路線區＋車站清單最少 MIN_LIST_HEIGHT」的最小高度
 * 3. 縮到最小高度還放不下：往上移，讓面板底部貼齊畫面底部
 * 4. 畫面高度連最小高度都不夠：放在畫面頂端（top＝0），不再調整
 * 手機版（useIsMobile）直接全螢幕，不用計算
 */
const PANEL_MAX = 580
const PANEL_GAP = 6
const VIEW_MARGIN = 8
const MIN_LIST_HEIGHT = 150

const isMobile = useIsMobile()
const rootEl = ref(null)
const panelEl = ref(null)
const panelTop = ref(null)
const panelMaxHeight = ref(null)

function measureMinHeight(panel) {
  const cs = getComputedStyle(panel)
  const pad = parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom)
  const gap = parseFloat(cs.rowGap) || 0
  const kids = [...panel.children]
  let h = pad + gap * Math.max(0, kids.length - 1)
  for (const el of kids) {
    h += el.classList.contains('option-list') ? MIN_LIST_HEIGHT : el.offsetHeight
  }
  return Math.ceil(h)
}

function measureNaturalHeight(panel) {
  const cs = getComputedStyle(panel)
  const pad = parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom)
  const gap = parseFloat(cs.rowGap) || 0
  const kids = [...panel.children]
  let h = pad + gap * Math.max(0, kids.length - 1)
  for (const el of kids) {
    h += el.classList.contains('option-list') ? Math.max(el.scrollHeight, MIN_LIST_HEIGHT) : el.offsetHeight
  }
  return Math.ceil(h)
}

function placePanel() {
  if (!open.value || isMobile.value || !rootEl.value || !panelEl.value) return
  // 面板以下拉元件（train-dropdown，不含上方的欄位標題）為定位基準
  const anchor = rootEl.value.querySelector('.train-dropdown') || rootEl.value
  const rect = anchor.getBoundingClientRect()
  const vh = window.innerHeight
  const minH = measureMinHeight(panelEl.value)
  const want = Math.min(PANEL_MAX, measureNaturalHeight(panelEl.value))
  const below = vh - rect.bottom - PANEL_GAP - VIEW_MARGIN
  let top = rect.height + PANEL_GAP // 相對下拉元件頂端
  let height = want
  if (below < want) {
    if (below >= minH) {
      height = below
    } else if (vh - VIEW_MARGIN * 2 >= minH) {
      height = minH
      top = vh - VIEW_MARGIN - minH - rect.top
    } else {
      height = minH
      top = -rect.top
    }
  }
  panelTop.value = top
  panelMaxHeight.value = height
}

function resetPanel() {
  panelTop.value = null
  panelMaxHeight.value = null
}

const panelStyle = computed(() =>
  isMobile.value || panelMaxHeight.value === null ? null : { maxHeight: `${panelMaxHeight.value}px` },
)

function onViewportChange() {
  placePanel()
}

watch(open, async (v) => {
  if (v) {
    if (isMobile.value) trainLockScroll()
    resetPanel()
    await nextTick()
    placePanel()
    window.addEventListener('resize', onViewportChange)
    window.addEventListener('scroll', onViewportChange, true)
  } else {
    window.removeEventListener('resize', onViewportChange)
    window.removeEventListener('scroll', onViewportChange, true)
    trainUnlockScroll()
  }
})

// 清單內容變了（切換路線、搜尋）：重新計算高度與位置
watch([selectedLine, kw, () => stationStore.loading], async () => {
  if (!open.value) return
  await nextTick()
  placePanel()
})

watch(isMobile, () => {
  if (open.value) placePanel()
})

onBeforeUnmount(() => {
  window.removeEventListener('resize', onViewportChange)
  window.removeEventListener('scroll', onViewportChange, true)
  if (open.value) trainUnlockScroll()
})
</script>

<template>
  <div
    ref="rootEl"
    class="station-select"
    :class="{ 'is-mobile': isMobile }"
    :style="!isMobile && panelTop !== null ? { '--station-panel-top': `${panelTop}px` } : null"
  >
    <div v-if="fieldLabel" class="field-label">{{ fieldLabel }}</div>
    <train-dropdown v-model="open">
      <template #trigger="{ toggle }">
        <!-- 第三版的站牌樣式由外面傳 #trigger 插槽換掉按鈕外觀；沒傳時照原本的按鈕 -->
        <slot name="trigger" :toggle="toggle" :open="open" :selected="selected">
          <button type="button" class="trigger" :class="{ open }" @click="toggle">
            <span :class="{ placeholder: !selected }">{{ selected || t(placeholderKey) }}</span>
            <span v-if="selected" class="uid">{{ modelValue }}</span>
            <train-icon :name="open ? 'caret-up' : 'caret-down'" class="caret" />
          </button>
        </slot>
      </template>

      <div ref="panelEl" class="station-panel" :style="panelStyle">
        <!-- 手機版全螢幕：上方標題列＋關閉鈕 -->
        <div v-if="isMobile" class="panel-head">
          <span class="panel-title">{{ fieldLabel }}</span>
          <train-button
            size="small"
            circle
            icon="close"
            :aria-label="t('common.close')"
            :title="t('common.close')"
            @click="open = false"
          />
        </div>

        <!-- 搜尋列：搜尋框＋路網圖按鈕（同一排，按鈕在最右邊） -->
        <div class="search-row">
          <train-input
            v-model="keyword"
            class="search"
            type="search"
            prefix-icon="search"
            clearable
            :placeholder="t('station.search', { count: stationStore.stations.length })"
          />
          <button type="button" class="map-btn" :title="t('station.map')" @click="openMap">
            <train-icon name="route" />
            <span>{{ t('station.mapShort') }}</span>
          </button>
        </div>

        <StationList v-model:line="selectedLine" :keyword="keyword" :current="modelValue" @choose="choose" />

        <div class="panel-foot">
          <train-link @click="clear">{{ t('station.clear') }}</train-link>
        </div>
      </div>
    </train-dropdown>

    <railway-map-picker v-model="mapOpen" :selected="modelValue" @confirm="chooseFromMap" />
  </div>
</template>
