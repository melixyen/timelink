<script setup>
/**
 * 首頁的選站視窗：按「車站」打開，依路線挑或在路網圖上點，兩種挑法在同一個視窗，起點、終點共用。
 *   手機、平板用上面的分頁切換，記住上次用的那一種（第一次是路線清單）；電腦夠寬，清單在左、路網圖在右
 *   兩邊接著看：清單選了路線，圖就移到那條線；圖上點了車站，清單就換到那條線、停在那一站
 *   清單點一下就選好；圖上點站後再按確定（容易點錯）。搜尋框共用，在路網圖分頁點搜尋結果是把圖移到那一站
 */
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import RailwayMap from '@/components/RailwayMap.vue'
import StationList from '@/components/StationList.vue'
import V3Icon from '@/components/V3Icon.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { useMediaQuery } from '@/utils/media'

const open = defineModel({ type: Boolean, default: false })
const props = defineProps({
  title: { type: String, default: '' },
  /** 目前選定的車站（StationUID），沒有選或選的是公車站牌時是空字串 */
  selected: { type: String, default: '' },
})
/** 選好的車站；空字串＝清除 */
const emit = defineEmits(['pick'])

const { t } = useI18n()
const stations = usePublicStationStore()
const wide = useMediaQuery('(min-width: 1024px)')
const id = useId()

const TABS = [
  { view: 'line', icon: 'list', key: 'trip.pick.line' },
  { view: 'net', icon: 'line', key: 'trip.net' },
]
/** 上次用的分頁，只存在這台裝置 */
const STORE_KEY = 'timelink.stationPicker'
function lastView() {
  try {
    return localStorage.getItem(STORE_KEY) === 'net' ? 'net' : 'line'
  } catch {
    return 'line'
  }
}

const view = ref('line')
const keyword = ref('')
const line = ref('')
/** 圖上點了、還沒按確定的車站 */
const tapped = ref('')
/** 圖要停在哪裡（見 RailwayMap） */
const focus = ref(null)
/** 路網圖看到了才載入，之後切來切去都留著 */
const netReady = ref(false)
const list = ref(null)
const net = ref(null)

const current = computed(() => tapped.value || props.selected)
const showNet = computed(() => wide.value || view.value === 'net')
/** 在路網圖分頁搜尋：結果蓋在圖上 */
const finding = computed(() => !wide.value && view.value === 'net' && !!keyword.value.trim())
const showList = computed(() => wide.value || view.value === 'line' || finding.value)

const linesOf = (uid) => stations.stationMap.get(uid)?.Lines || []

watch(
  open,
  (v) => {
    if (!v) return
    view.value = lastView()
    keyword.value = ''
    tapped.value = ''
    line.value = linesOf(props.selected)[0] || ''
    focus.value = { uids: [props.selected].filter(Boolean) }
    netReady.value = showNet.value
  },
  { immediate: true },
)
watch(showNet, (v) => v && (netReady.value = true))

function done(uid) {
  emit('pick', uid)
  open.value = false
}
function clear() {
  tapped.value = ''
  emit('pick', '')
}

/** 清單選了路線：圖移到那條線；已經標示的車站在這條線上就停在那一站 */
function onLine(uid) {
  line.value = uid
  if (!uid) return
  const uids = (stations.stationsByLine.get(uid) || []).map((s) => s.StationUID)
  focus.value = { uids: uids.includes(current.value) ? [current.value] : uids }
}

/** 圖上點了車站：清單換到那條線 */
function onTap(uid) {
  tapped.value = uid
  if (!uid) return
  keyword.value = ''
  const lines = linesOf(uid)
  if (!lines.includes(line.value)) line.value = lines[0] || ''
}

/** 把圖移到這一站、打開小卡 */
function locate(uid) {
  onTap(uid)
  focus.value = { uids: [uid], card: true }
  document.activeElement?.blur()
}

function choose(s) {
  if (finding.value && net.value?.has(s.StationUID)) locate(s.StationUID)
  else done(s.StationUID)
}

/** 切換分頁；搜尋到一半切到路網圖：圖停在第一個結果 */
function show(v) {
  const hit = v === 'net' && keyword.value.trim() ? list.value?.first() : null
  view.value = v
  if (hit) locate(hit.StationUID)
  try {
    localStorage.setItem(STORE_KEY, v)
  } catch {
    /* localStorage 不可用時只在這次有效 */
  }
}
function onKey(e) {
  if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return
  e.preventDefault()
  show(view.value === 'net' ? 'line' : 'net')
  e.currentTarget.querySelector(`[data-view="${view.value}"]`)?.focus()
}
</script>

<template>
  <train-modal v-model="open" fullscreen :close-label="t('common.close')" body-class="spk-body">
    <template #header>
      <div class="spk__head">
        <b>{{ title }}</b>
        <div v-if="!wide" class="v3-seg spk__tabs" role="tablist" :aria-label="t('bus.od.method')" @keydown="onKey">
          <button
            v-for="x in TABS"
            :id="`${id}-${x.view}`"
            :key="x.view"
            type="button"
            role="tab"
            :data-view="x.view"
            :class="{ 'is-on': view === x.view }"
            :aria-selected="view === x.view ? 'true' : 'false'"
            :aria-controls="`${id}-${x.view}-panel`"
            :tabindex="view === x.view ? 0 : -1"
            @click="show(x.view)"
          >
            <V3Icon :name="x.icon" :size="15" />{{ t(x.key) }}
          </button>
        </div>
      </div>
    </template>

    <div class="spk">
      <train-input v-model="keyword" class="spk__find" type="search" enterkeyhint="search" prefix-icon="search" clearable :placeholder="t('trip.pick.search')" :aria-label="t('trip.pick.search')" @enter="$event.isComposing || $event.target.blur()" />
      <section
        :id="`${id}-line-panel`"
        class="spk__list"
        :class="{ 'is-off': !showList, 'is-find': finding }"
        :role="wide ? 'region' : 'tabpanel'"
        :aria-label="t('trip.pick.line')"
      >
        <StationList ref="list" :line="finding ? '' : line" :keyword="keyword" :current="current" brief @update:line="onLine" @choose="choose" />
        <div v-if="selected && !finding" class="panel-foot">
          <train-link @click="clear">{{ t('station.clear') }}</train-link>
        </div>
      </section>
      <section :id="`${id}-net-panel`" class="spk__net" :class="{ 'is-off': !showNet }" :role="wide ? 'region' : 'tabpanel'" :aria-label="t('trip.net')">
        <RailwayMap v-if="netReady" ref="net" :selected="selected" :focus="focus" @pick="onTap" @confirm="done" />
      </section>
    </div>
  </train-modal>
</template>

<style scoped>
.spk__head {
  display: flex;
  align-items: center;
  gap: 10px;
}
.spk__head b {
  flex: none;
  font-size: 16px;
}
.spk__tabs {
  flex: 1;
  grid-template-columns: repeat(2, auto);
  max-width: 280px;
  margin: 0 auto;
}
.spk__tabs button {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  min-height: 34px;
  white-space: nowrap;
}
/* 兩邊疊在同一格，沒在看的那一邊藏起來但留著捲動的位置 */
.spk {
  display: grid;
  grid-template: auto minmax(0, 1fr) / minmax(0, 1fr);
  height: 100%;
}
.spk__find {
  margin: 0 16px 10px;
}
.spk__list,
.spk__net {
  grid-area: 2 / 1;
  min-width: 0;
  min-height: 0;
}
.spk__list {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 0 16px calc(10px + env(safe-area-inset-bottom));
  background: #fff;
}
.is-off {
  visibility: hidden;
}
.spk__net {
  isolation: isolate;
  border-top: 1px solid var(--v3-line-3);
}
.spk__list :deep(.line-switch) {
  padding-top: 0;
  border-top: 0;
}
.spk__list :deep(.line-switch-body) {
  max-height: min(30vh, 270px);
}
/* 在路網圖分頁搜尋：只列結果 */
.is-find :deep(.line-switch) {
  display: none;
}
/* 車站標示上的編號 */
.spk__list :deep(.is-sign) {
  font-weight: 700;
}
/* iPhone：字不小於 16px，點進去不會自動放大畫面 */
@media (pointer: coarse) {
  .spk__find :deep(input) {
    font-size: 16px;
  }
}
/* 手機的操作列只留切換地區和確定：點到的車站在小卡上 */
@media (max-width: 1023px) {
  .spk__net :deep(.railway-map__result) {
    display: none;
  }
  .spk__net :deep(.railway-map__area-btn) {
    max-width: none;
  }
}
@media (min-width: 1024px) {
  .spk {
    grid-template-columns: 372px minmax(0, 1fr);
  }
  .spk__find {
    margin: 12px 14px 10px;
  }
  .spk__list {
    padding: 0 14px 12px;
  }
  .spk__net {
    grid-area: 1 / 2 / 3;
    border-top: 0;
    border-left: 1px solid var(--v3-line-3);
  }
}
</style>
<style>
.spk-body {
  padding: 0 !important;
  overflow: hidden !important;
}
.train-modal__header:has(+ .spk-body) .train-modal__close:not(:hover) {
  background: #eef2f7;
}
/* 手機：標題和搜尋框連在一起，線畫在搜尋框下面 */
@media (max-width: 1023px) {
  .train-modal__header:has(+ .spk-body) {
    padding: 10px 12px 10px 16px;
    border-bottom: 0;
  }
}
</style>
