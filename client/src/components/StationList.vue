<script setup>
/**
 * 車站清單：路線切換器＋車站。軌道運輸的車站選單（StationSelect）與首頁的選站視窗（trip/StationPicker）共用。
 *   有搜尋字：先在選定的路線內找，找不到才列全站搜尋結果；選了路線：該路線的車站（依站序，附可轉乘的路線）；否則：全部車站（依業者分組）
 * 畫出來是幾個並排的元素，放進直向的 flex 容器用：車站清單（.option-list）吃滿剩下的高度、自己捲動
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { useStationSearch } from '@/composables/useStationSearch'
import { groupByOperator } from '@/config'
import { nameOf } from '@/utils/format'
import { otherName, signCode } from '@/utils/stationMark'
import { trainTextOn } from '@/train_ui_frame/utils'

const props = defineProps({
  /** 搜尋框裡的字 */
  keyword: { type: String, default: '' },
  /** 標示出來的車站 */
  current: { type: String, default: '' },
  /**
   * 首頁的寫法：分頁已經寫了「路線清單」，不再有「依路線選擇」那一列；代碼只寫車站標示上看得到的；
   * 換路線或換標示的車站時，清單停在那一站
   */
  brief: { type: Boolean, default: false },
})
/** 選定的路線（LineUID），空字串＝全部 */
const line = defineModel('line', { type: String, default: '' })
const emit = defineEmits(['choose'])

const { t } = useI18n()
const stationStore = usePublicStationStore()
const infoStore = usePublicInfoStore()
const lineStore = usePublicLineStore()

const kw = computed(() => props.keyword.trim())

/**
 * 路線切換器：依設定（src/config/menu.js）的業者順序與路線順序顯示。
 * 新北捷運的三個系統合併成一組、高雄捷運的兩個系統合併成一組。
 */
const lineGroups = computed(() =>
  lineStore.operatorGroups.map((group) => ({
    id: group.id,
    name: group.name,
    lines: group.lines.map((l) => ({ uid: l.LineUID, name: nameOf(l.LineName), color: l.LineColor })),
  })),
)

/**
 * 路線按鈕的顏色：有路線顏色（#RRGGBB）的用路線顏色當底色，深色底配白字、淺色底配按鈕原本的深灰字；
 * 沒有路線顏色的維持按鈕預設樣式（回 null）
 */
const CHIP_DARK_TEXT = '#3c4a5e' // 按鈕原本的深灰字（--train-ui-text-color-regular）

function chipStyle(color) {
  if (!/^#[0-9a-f]{6}$/i.test(color || '')) return null
  // 白字與深灰字取對比度高的：深色底白字、淺色底深灰字
  const fg = trainTextOn(color, CHIP_DARK_TEXT) === '#fff' ? '#fff' : 'var(--train-ui-text-color-regular)'
  return {
    '--tb-bg': color,
    '--tb-border': color,
    '--tb-hover-bg': color,
    '--tb-hover-border': color,
    '--tb-color': fg,
    '--tb-hover-color': fg,
  }
}

const norm = (s) => String(s || '').toLowerCase().replace(/\s+/g, '').replace(/臺/g, '台') // 臺、台視為同一字

function matchStation(station, q) {
  const key = norm(q)
  if (!key) return true
  return (
    norm(station.StationName?.Zh_tw).includes(key) ||
    norm(station.StationName?.En).includes(key) ||
    norm(station.StationUID).includes(key)
  )
}

/** 首頁：站名後面對照用的另一種寫法 */
const second = (s) => otherName(s.StationName, nameOf(s.StationName))

/** 依業者分組（順序與合併規則由 src/config/menu.js 決定） */
function groupItems(list) {
  return groupByOperator(list, (id) => infoStore.systemName(id))
}

/** 全站搜尋結果 */
const matches = useStationSearch(kw, 200)

/** 指定路線時的車站（由車站清單的 Lines 欄位取得，不需額外請求） */
const lineStations = computed(() => {
  if (!line.value) return []
  return stationStore.stationsByLine.get(line.value) || []
})

/** 站序：路線明細載入後依站序排序並附上可轉乘的路線 */
const orderedStations = computed(() => {
  if (!line.value) return []
  const detail = lineStore.details[line.value]
  const list = lineStations.value
  if (!detail?.Stations?.length) {
    return list.map((s, i) => ({ ...s, Sequence: i + 1, TransferLines: [] }))
  }
  const byUid = new Map(list.map((s) => [s.StationUID, s]))
  return detail.Stations.map((st) => {
    const base = byUid.get(st.StationUID)
    return {
      ...(base || {}),
      ...st,
      Sequence: st.Sequence,
      TransferLines: st.TransferLines || [],
      StationName: st.StationName || base?.StationName,
    }
  })
})

const currentLine = computed(() => (line.value ? lineStore.lineMap.get(line.value) : null))

/**
 * 目前要顯示的清單：
 * - 有搜尋字：先在選定的路線內找，找不到才顯示全站搜尋結果
 * - 選了路線：顯示該路線的車站（依站序）
 * - 否則：顯示全部車站（依業者分組）
 */
const view = computed(() => {
  if (kw.value) {
    if (line.value) {
      const scoped = orderedStations.value.filter((s) => matchStation(s, kw.value))
      if (scoped.length) {
        return {
          mode: 'line',
          line: line.value,
          groups: [{ id: line.value, name: lineStore.lineName(line.value), items: scoped }],
        }
      }
    }
    return { mode: 'all', searching: true, groups: groupItems(matches.value) }
  }
  if (line.value) {
    return {
      mode: 'line',
      line: line.value,
      groups: [
        {
          id: line.value,
          name: lineStore.lineName(line.value),
          items: orderedStations.value,
        },
      ],
    }
  }
  return { mode: 'all', searching: false, groups: groupItems(stationStore.stations) }
})

const totalCount = computed(() => view.value.groups.reduce((sum, g) => sum + g.items.length, 0))

// 切換路線時載入該線的站序與轉乘資訊（結果會快取，重複選擇不再打 API）
watch(
  line,
  (uid) => {
    if (!uid) return
    if (lineStore.details[uid]) return
    lineStore.loadDetail(uid).catch(() => {})
  },
  { immediate: true },
)

/* 首頁：換路線、換標示的車站時，清單停在那一站（沒有就回到最上面），路線按鈕也捲到看得見的地方 */
const chipsEl = ref(null)
const listEl = ref(null)
/** 把 el 捲到 box 中間；只動 box，不會帶著外層一起捲 */
function center(box, el) {
  const a = box.getBoundingClientRect()
  const b = el.getBoundingClientRect()
  box.scrollTop += b.top - a.top - (a.height - b.height) / 2
}
async function settle() {
  await nextTick()
  const chip = chipsEl.value?.querySelector('.line-chip.active')
  if (chip) {
    const a = chipsEl.value.getBoundingClientRect()
    const b = chip.getBoundingClientRect()
    if (b.top < a.top || b.bottom > a.bottom) center(chipsEl.value, chip)
  }
  if (!listEl.value) return
  const row = view.value.mode === 'line' && listEl.value.querySelector('.option.active')
  if (row) center(listEl.value, row)
  else listEl.value.scrollTop = 0
}
if (props.brief) {
  onMounted(settle)
  watch([line, kw, () => lineStore.details[line.value], () => stationStore.loaded], settle)
  watch(() => props.current, (uid) => uid && settle())
}

defineExpose({
  /** 清單上的第一站（搜尋時就是第一個結果） */
  first: () => view.value.groups[0]?.items[0] || null,
})
</script>

<template>
  <!-- 路線切換器：全部 / 指定路線 -->
  <div class="line-switch">
    <div v-if="!brief" class="line-switch-head">
      <span class="line-switch-title">{{ t('station.byLine') }}</span>
      <train-button size="small" round :type="line ? 'default' : 'primary'" @click="line = ''">
        {{ t('station.allLines') }}
      </train-button>
    </div>
    <div ref="chipsEl" class="line-switch-body">
      <div v-for="group in lineGroups" :key="group.id" class="line-switch-group">
        <div class="line-switch-label">{{ group.name }}</div>
        <div class="line-switch-chips">
          <train-button
            v-for="l in group.lines"
            :key="l.uid"
            size="small"
            round
            class="line-chip"
            :class="{ active: line === l.uid, colored: !!chipStyle(l.color) }"
            :style="chipStyle(l.color)"
            @click="line = line === l.uid ? '' : l.uid"
          >
            <span v-if="!chipStyle(l.color)" class="bar" :style="{ background: l.color }"></span>
            {{ l.name }}
          </train-button>
        </div>
      </div>
    </div>
  </div>

  <train-spinner v-if="stationStore.loading" :text="t('station.loading')" />
  <div v-else-if="totalCount === 0" class="hint">{{ t('station.notFound') }}</div>

  <div v-else ref="listEl" class="option-list">
    <div v-if="view.mode === 'line'" class="group-title">
      <train-tag :color="lineStore.lineColor(view.line)">
        {{ currentLine ? nameOf(currentLine.LineName) : view.line }}
      </train-tag>
      <span class="count">{{ totalCount }}</span>
      <train-link @click="line = ''">{{ t('station.backToAll') }}</train-link>
    </div>
    <div v-else-if="view.searching" class="group-title">
      <train-tag>{{ t('station.searchResult') }}</train-tag>
      <span class="count">{{ totalCount }}</span>
    </div>

    <div v-for="group in view.groups" :key="group.id" class="option-group">
      <div v-if="view.mode !== 'line'" class="group-title">
        <train-tag>{{ group.name }}</train-tag>
        <span class="count">{{ group.items.length }}</span>
      </div>
      <button
        v-for="s in group.items"
        :key="s.StationUID"
        type="button"
        class="option"
        :class="{ active: s.StationUID === current }"
        @click="emit('choose', s)"
      >
        <span v-if="view.mode === 'line'" class="seq">{{ s.Sequence }}</span>
        <span class="name">{{ nameOf(s.StationName) || s.StationUID }}</span>
        <template v-if="brief">
          <span v-if="second(s)" class="en">{{ second(s) }}</span>
          <span class="uid is-sign">{{ signCode(s) }}</span>
        </template>
        <template v-else>
          <span v-if="s.StationName?.En" class="en">{{ s.StationName.En }}</span>
          <span class="uid">{{ s.StationUID }}</span>
        </template>
        <train-tag v-for="l in s.TransferLines || []" :key="l" :color="lineStore.lineColor(l)" size="small">
          {{ lineStore.lineName(l) }}
        </train-tag>
      </button>
    </div>
  </div>
</template>
