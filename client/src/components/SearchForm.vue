<script setup>
/**
 * 第三版查詢表單（桌機左欄、手機第一層與「改條件」滑下來的表單共用）：
 *   站牌（出發站／到達站＋深藍圓形對調鈕）→ 深藍板子（SearchBoard）→ 進階條件（SearchAdvanced）→ 大的「尋找」鈕
 * 旅客模式的「今天／明天／週X」只是換算成同一個星期參數（w），後端仍以星期查詢
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import StationSelect from '@/components/StationSelect.vue'
import SearchBoard from '@/components/SearchBoard.vue'
import SearchAdvanced from '@/components/SearchAdvanced.vue'
import V3Icon from '@/components/V3Icon.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { useSearchStore } from '@/stores/search'

const props = defineProps({
  /** panel：桌機左欄；sheet：手機（第一層或滑下來的表單） */
  variant: { type: String, default: 'panel' },
  /** 按鈕文字（手機滑下來的表單寫「重新尋找」） */
  buttonLabel: { type: String, default: '' },
})
const emit = defineEmits(['submit'])

const { t } = useI18n()
const search = useSearchStore()
const stationStore = usePublicStationStore()
const lineStore = usePublicLineStore()
const form = search.form

/** 站牌：站碼徽章（框線是第一條路線的顏色）、站名、下方藍色細條寫英文站名・路線 */
function plateOf(uid) {
  const s = uid ? stationStore.stationMap.get(uid) : null
  if (!s) return null
  const line = (s.Lines || [])[0]
  const color = (line && lineStore.lineColor(line)) || '#9aa6b6'
  const en = s.StationName?.En || ''
  return {
    code: s.StationID || String(uid).split('-').pop(),
    color,
    name: stationStore.stationName(uid),
    strip: [en, line ? lineStore.lineName(line) : ''].filter(Boolean).join(' · '),
  }
}
const fromPlate = computed(() => plateOf(form.from))
const toPlate = computed(() => plateOf(form.to))
/** 車站資料還沒載入、但已經有預設／網址帶進來的站：先放同樣高度的站牌骨架，不閃「選擇車站」、載入後版面也不跳 */
const fromWait = computed(() => !fromPlate.value && !!form.from && !stationStore.loaded && !stationStore.error)
const toWait = computed(() => !toPlate.value && !!form.to && !stationStore.loaded && !stationStore.error)

function exchange() {
  const tmp = form.from
  form.from = form.to
  form.to = tmp
}

function submit() {
  emit('submit')
}
</script>

<template>
  <form class="v3-form" :class="`is-${variant}`" @submit.prevent="submit">
    <!-- 站牌：出發站、到達站，中間深藍圓鈕對調 -->
    <div class="v3-plates">
      <StationSelect v-model="form.from" label-key="search.from" class="v3-plate-select">
        <template #trigger="{ toggle, open }">
          <button type="button" class="v3-plate" :class="{ 'is-open': open }" :aria-label="`${t('search.from')}：${fromPlate?.name || (fromWait ? '…' : t('station.placeholder'))}`" @click="toggle">
            <span class="v3-plate__k">{{ t('search.from') }}</span>
            <span class="v3-plate__main">
              <template v-if="fromWait">
                <span class="v3-nb is-skel" aria-hidden="true"></span>
                <b class="v3-plate__name is-skel" aria-hidden="true">&nbsp;</b>
              </template>
              <template v-else>
                <span v-if="fromPlate" class="v3-nb bc" :style="{ borderColor: fromPlate.color }">{{ fromPlate.code }}</span>
                <b class="v3-plate__name" :class="{ 'is-empty': !fromPlate }">{{ fromPlate?.name || t('station.placeholder') }}</b>
              </template>
            </span>
            <span v-if="fromWait" class="v3-plate__strip is-skel" aria-hidden="true">&nbsp;</span>
            <span v-else-if="fromPlate?.strip" class="v3-plate__strip">{{ fromPlate.strip }}</span>
          </button>
        </template>
      </StationSelect>
      <button type="button" class="v3-swap" :aria-label="t('search.exchange')" :title="t('search.exchange')" @click="exchange">
        <V3Icon name="swap" :size="18" />
      </button>
      <StationSelect v-model="form.to" label-key="search.to" class="v3-plate-select">
        <template #trigger="{ toggle, open }">
          <button type="button" class="v3-plate" :class="{ 'is-open': open }" :aria-label="`${t('search.to')}：${toPlate?.name || (toWait ? '…' : t('station.placeholder'))}`" @click="toggle">
            <span class="v3-plate__k">{{ t('search.to') }}</span>
            <span class="v3-plate__main">
              <template v-if="toWait">
                <span class="v3-nb is-skel" aria-hidden="true"></span>
                <b class="v3-plate__name is-skel" aria-hidden="true">&nbsp;</b>
              </template>
              <template v-else>
                <span v-if="toPlate" class="v3-nb bc" :style="{ borderColor: toPlate.color }">{{ toPlate.code }}</span>
                <b class="v3-plate__name" :class="{ 'is-empty': !toPlate }">{{ toPlate?.name || t('station.placeholder') }}</b>
              </template>
            </span>
            <span v-if="toWait" class="v3-plate__strip is-skel" aria-hidden="true">&nbsp;</span>
            <span v-else-if="toPlate?.strip" class="v3-plate__strip">{{ toPlate.strip }}</span>
          </button>
        </template>
      </StationSelect>
    </div>

    <SearchBoard :search="search" />
    <SearchAdvanced :search="search" />

    <button type="submit" class="v3-go" :disabled="!search.canSearch || search.loading">
      <V3Icon name="search" :size="20" />
      {{ search.loading ? t('search.loading') : buttonLabel || t('search.button') }}
    </button>
    <div v-if="search.error" class="v3-form__error" role="alert">{{ search.error }}</div>
    <router-link v-if="variant === 'panel'" to="/about" class="v3-form__help">{{ t('hero.help') }}</router-link>
  </form>
</template>
