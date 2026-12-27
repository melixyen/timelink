<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'
import { useStationSearch } from '@/composables/useStationSearch'
import { nameOf } from '@/utils/format'
import { TRAIN_SYSTEMS } from '@/utils/stationTimetable'

const { t } = useI18n()
const stationStore = usePublicStationStore()
const infoStore = usePublicInfoStore()
const lineStore = usePublicLineStore()
const keyword = ref('')

const matches = useStationSearch(keyword, 500)
const rows = computed(() => (keyword.value.trim() ? matches.value : stationStore.stations))

const columns = computed(() => [
  { key: 'name', label: t('stations.col.name'), class: 'strong' },
  { key: 'en', label: t('stations.col.en'), class: 'muted' },
  { key: 'system', label: t('stations.col.system') },
  { key: 'code', label: t('stations.col.code'), class: 'mono' },
  { key: 'lines', label: t('stations.col.lines') },
])

/**
 * 車站名稱連到該站的車站路線表（#/station?s=…），再從那裡選方向看時刻表。
 * 只連有真實時刻的系統：臺鐵、高鐵（列車時刻表），以及有 TDX 站別時刻表的捷運、輕軌
 * （public_info/systems 的 TimetableKind＝train／station_timetable）；只有模擬時刻的系統不連。
 * 系統清單還沒載入時，只連臺鐵、高鐵。
 */
function stationLink(row) {
  const kind = infoStore.systemMap.get(row.System)?.TimetableKind
  const ok = kind ? kind === 'train' || kind === 'station_timetable' : TRAIN_SYSTEMS.includes(row.System)
  return ok && row.StationUID ? { path: '/station', query: { s: row.StationUID } } : null
}

const lineUid = (line) => (typeof line === 'string' ? line : line.LineUID)

onMounted(() => {
  stationStore.ensureLoaded().catch(() => {})
  infoStore.ensureLoaded().catch(() => {})
  lineStore.ensureLoaded().catch(() => {})
})
</script>

<template>
  <div class="page">
    <train-card>
      <template #header>
        {{ t('stations.title') }}
        <span class="result-count">{{ t('stations.count', { count: rows.length }) }}</span>
      </template>

      <div class="control-row first">
        <train-input
          v-model="keyword"
          class="search-input"
          type="search"
          prefix-icon="search"
          clearable
          :placeholder="t('stations.search')"
        />
        <train-spinner v-if="stationStore.loading" :text="t('common.loading')" />
        <train-alert v-else-if="stationStore.error" type="error" simple>{{ stationStore.error }}</train-alert>
      </div>

      <train-table :columns="columns" :data="rows" row-key="StationUID" table-class="data-table">
        <template #cell-name="{ row }">
          <RouterLink v-if="stationLink(row)" :to="stationLink(row)" class="v3-stp__link">{{ nameOf(row.StationName) }}</RouterLink>
          <template v-else>{{ nameOf(row.StationName) }}</template>
        </template>
        <template #cell-en="{ row }">{{ row.StationName?.En }}</template>
        <template #cell-system="{ row }">
          <train-tag>{{ infoStore.systemName(row.System) }}</train-tag>
        </template>
        <template #cell-code="{ row }">{{ row.StationID }}</template>
        <template #cell-lines="{ row }">
          <span class="tag-list">
            <train-tag v-for="line in row.Lines || []" :key="lineUid(line)" :color="lineStore.lineColor(lineUid(line))">
              {{ lineStore.lineName(lineUid(line)) }}
            </train-tag>
          </span>
        </template>
      </train-table>
    </train-card>
  </div>
</template>
