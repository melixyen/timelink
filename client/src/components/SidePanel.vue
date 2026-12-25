<script setup>
/**
 * 桌機中寬版面（1024–1599）的右側面板：右上方兩個直立頁籤「路由圖表」「路徑」，點了從右邊滑出面板並切到那個分頁。
 *   面板打開時主畫面蓋半透明遮罩：點遮罩只收起；點圖表的一欄＝收起＋平滑捲到那張卡片（emit select）；Esc 收起
 *   兩個頁籤貼在面板左緣，跟著面板一起滑；收起時貼在畫面右緣
 *   查詢出結果時預設打開路由圖表（SearchView 控制 v-model）
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ResultViews from '@/components/ResultViews.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useSearch } from '@/composables/useSearchPage'
import { trainModalStack } from '@/train_ui_frame/utils'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  dayBase: { type: Number, default: 0 },
  active: { type: Number, default: -1 },
  /** 面板標題下的小字：日期時刻・方案數 */
  info: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue', 'select', 'pick'])
const { t } = useI18n()
const search = useSearch()

const open = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) })
const panelEl = ref(null)
const views = ref(null)

/** 面板寬度量出來給頁籤跟著位移（面板寬度依圖表欄數而定） */
const width = ref(0)
let ro = null
watch(panelEl, (el) => {
  ro?.disconnect()
  if (!el || typeof ResizeObserver === 'undefined') return
  ro = new ResizeObserver(([e]) => {
    width.value = Math.round(e.borderBoxSize?.[0]?.inlineSize ?? el.offsetWidth)
  })
  ro.observe(el)
})

function openTab(tab) {
  if (open.value && search.overviewTab === tab) {
    open.value = false
    return
  }
  search.overviewTab = tab
  open.value = true
}

function onKey(e) {
  if (e.key !== 'Escape' || !open.value) return
  // 上面還有別的視窗（例如列車時刻表）時讓它先收
  if (trainModalStack.length) return
  open.value = false
}
watch(
  open,
  (v) => {
    if (v) {
      document.addEventListener('keydown', onKey)
      nextTick(() => views.value?.centerActive(false))
    } else document.removeEventListener('keydown', onKey)
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  ro?.disconnect()
  document.removeEventListener('keydown', onKey)
})

function select(i) {
  open.value = false
  emit('select', i)
}
const title = computed(() => (search.overviewTab === 'routes' ? t('route.title') : t('diagram.title')))
</script>

<template>
  <transition name="v3-mask">
    <div v-if="open" class="v3-lp-mask" @click="open = false" />
  </transition>
  <transition name="v3-lp">
    <aside v-if="open" ref="panelEl" class="v3-lp" :aria-label="title">
      <header class="v3-lp__head">
        <b>{{ title }}</b>
        <span class="v3-lp__info">{{ info }}</span>
        <button type="button" class="v3-x" :aria-label="t('common.close')" @click="open = false">
          <V3Icon name="close" :size="16" />
        </button>
      </header>
      <ResultViews
        ref="views"
        :tabs="false"
        :day-base="dayBase"
        :active="active"
        :hint="t('v3.panel.hintMid')"
        @select="select"
        @pick="emit('pick')"
      />
    </aside>
  </transition>
  <div class="v3-lt" :style="{ '--lp-w': open ? `${width}px` : '0px' }" role="tablist" :aria-label="t('search.result.title')">
    <button
      type="button"
      role="tab"
      :class="{ 'is-on': open && search.overviewTab === 'diagram' }"
      :aria-selected="open && search.overviewTab === 'diagram' ? 'true' : 'false'"
      @click="openTab('diagram')"
    >
      {{ t('diagram.title') }}
    </button>
    <button
      type="button"
      role="tab"
      :class="{ 'is-on': open && search.overviewTab === 'routes' }"
      :aria-selected="open && search.overviewTab === 'routes' ? 'true' : 'false'"
      @click="openTab('routes')"
    >
      {{ t('route.title') }}<em class="bc">{{ search.routeGroups.length }}</em>
    </button>
  </div>
</template>
