<script setup>
/**
 * 第三版查詢表單（桌機左欄、手機第一層與「改條件」滑下來的表單共用）：
 *   站牌（出發站／到達站＋深藍圓形對調鈕）→ 深藍板子（旅客：一週內的日子＋時刻；研究：星期幾＋時段）→
 *   進階條件（查詢模式、排列順序、不搭的列車）→ 大的「尋找」鈕
 * 旅客模式的「今天／明天／週X」只是換算成同一個星期參數（w），後端仍以星期查詢
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import StationSelect from '@/components/StationSelect.vue'
import FlipTime from '@/components/FlipTime.vue'
import V3Icon from '@/components/V3Icon.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { sortOptions, useSearchStore } from '@/stores/search'
import { nextSlot } from '@/utils/nextSlot'
import { textOn } from '@/utils/format'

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

const isTraveler = computed(() => search.isTraveler)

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

/** 旅客模式：從今天起的七天（今天、明天、週X＋月/日），選中的是星期和 form.week 一樣的那天 */
const days = computed(() => {
  const now = new Date()
  return Array.from({ length: 7 }, (_, i) => {
    const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i)
    const week = d.getDay()
    return {
      i,
      week,
      label: i === 0 ? t('v3.form.today') : i === 1 ? t('v3.form.tomorrow') : t(`v3.wd.${week}`),
      date: `${d.getMonth() + 1}/${d.getDate()}`,
      full: `${t(`week.${week}`)} ${d.getMonth() + 1}/${d.getDate()}`,
    }
  })
})
const weeks = computed(() => Array.from({ length: 7 }, (_, w) => ({ w, label: t(`v3.wdShort.${w}`), full: t(`week.${w}`) })))

function setNow() {
  // 和預設時刻同一套：現在之後最近的 5 分鐘刻度（過了 23:55 進位到隔天 00:00）
  const { time, week } = nextSlot()
  const [h, m] = time.split(':')
  const pad = (n) => String(n).padStart(2, '0')
  form.time = time
  form.start = time
  form.end = `${pad((Number(h) + 2) % 24)}:${m}`
  form.week = week
}

const isNoExpress = computed({
  get: () => (form.extra & 1) === 1,
  set: (v) => {
    form.extra = v ? form.extra | 1 : form.extra & ~1
  },
})
const isNoHighSpeed = computed({
  get: () => (form.extra & 2) === 2,
  set: (v) => {
    form.extra = v ? form.extra | 2 : form.extra & ~2
  },
})

/** 進階條件：預設收合，收合時一行摘要（旅客模式・不限車種） */
const advOpen = ref(false)
const advSummary = computed(() => {
  const extras = [isNoExpress.value && t('search.extra.noExpress'), isNoHighSpeed.value && t('search.extra.noHighSpeed')].filter(Boolean)
  return [t(isTraveler.value ? 'search.mode.traveler' : 'search.mode.research'), extras.length ? extras.join('、') : t('v3.form.anyTrain')].join('・')
})
const sortList = computed(() => sortOptions())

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

    <!-- 深藍板子：日子／星期＋時刻 -->
    <div class="v3-board">
      <template v-if="isTraveler">
        <div class="v3-board__k">{{ t('v3.form.day') }}<span class="v3-board__hint">{{ t('v3.form.dayHint') }}</span></div>
        <div class="v3-chips7" role="radiogroup" :aria-label="t('v3.form.day')">
          <button
            v-for="d in days"
            :key="d.i"
            type="button"
            role="radio"
            class="v3-daychip"
            :class="{ 'is-on': d.week === Number(form.week) }"
            :aria-checked="d.week === Number(form.week) ? 'true' : 'false'"
            :aria-label="d.full"
            @click="form.week = d.week"
          >
            <b>{{ d.label }}</b><small class="bc">{{ d.date }}</small>
          </button>
        </div>
        <div class="v3-board__k">{{ t('search.time') }}</div>
        <div class="v3-board__row">
          <FlipTime v-model="form.time" :label="t('search.time')" />
          <button type="button" class="v3-now" @click="setNow">{{ t('search.setNow') }}</button>
        </div>
      </template>
      <template v-else>
        <div class="v3-board__k">{{ t('search.week') }}<span class="v3-board__tag">{{ t('search.mode.research') }}</span></div>
        <div class="v3-chips7" role="radiogroup" :aria-label="t('search.week')">
          <button
            v-for="w in weeks"
            :key="w.w"
            type="button"
            role="radio"
            class="v3-daychip is-week"
            :class="{ 'is-on': w.w === Number(form.week) }"
            :aria-checked="w.w === Number(form.week) ? 'true' : 'false'"
            :aria-label="w.full"
            @click="form.week = w.w"
          >
            <b>{{ w.label }}</b>
          </button>
        </div>
        <div class="v3-board__k">{{ t('search.startFrom') }}〜{{ t('search.endAt') }}</div>
        <div class="v3-board__row is-range">
          <FlipTime v-model="form.start" :label="t('search.startFrom')" />
          <span class="v3-range-sep" aria-hidden="true">〜</span>
          <FlipTime v-model="form.end" :label="t('search.endAt')" />
        </div>
        <div class="v3-board__row">
          <button type="button" class="v3-now" @click="setNow">{{ t('search.setNow') }}</button>
        </div>
      </template>
      <div class="v3-board__k">{{ t('search.by') }}</div>
      <div class="v3-dseg" role="radiogroup" :aria-label="t('search.by')">
        <button type="button" role="radio" :class="{ 'is-on': form.by === 'dep' }" :aria-checked="form.by === 'dep' ? 'true' : 'false'" @click="form.by = 'dep'">
          {{ t('by.dep') }}
        </button>
        <button type="button" role="radio" :class="{ 'is-on': form.by === 'arr' }" :aria-checked="form.by === 'arr' ? 'true' : 'false'" @click="form.by = 'arr'">
          {{ t('by.arr') }}
        </button>
      </div>
    </div>

    <!-- 進階條件 -->
    <div class="v3-adv" :class="{ 'is-open': advOpen }">
      <button type="button" class="v3-adv__head" :aria-expanded="advOpen ? 'true' : 'false'" @click="advOpen = !advOpen">
        <V3Icon name="sliders" :size="18" />
        <b>{{ t('v3.form.advanced') }}</b>
        <span v-if="!advOpen" class="v3-adv__sum">{{ advSummary }}</span>
        <V3Icon :name="advOpen ? 'chevu' : 'chev'" :size="16" class="v3-adv__chev" />
      </button>
      <div v-show="advOpen" class="v3-adv__body">
        <div class="v3-adv__k">{{ t('search.mode') }}</div>
        <div class="v3-seg" role="radiogroup" :aria-label="t('search.mode')">
          <button type="button" role="radio" :class="{ 'is-on': isTraveler }" :aria-checked="isTraveler ? 'true' : 'false'" @click="form.mode = 'traveler'">
            {{ t('search.mode.traveler') }}
          </button>
          <button type="button" role="radio" :class="{ 'is-on': !isTraveler }" :aria-checked="!isTraveler ? 'true' : 'false'" @click="form.mode = 'research'">
            {{ t('search.mode.research') }}
          </button>
        </div>
        <p class="v3-adv__hint">{{ isTraveler ? t('search.mode.travelerHint') : t('search.mode.researchHint') }}</p>
        <template v-if="!isTraveler">
          <label class="v3-adv__k" for="v3-sort">{{ t('search.sort') }}</label>
          <select id="v3-sort" v-model="form.sort" class="v3-select">
            <option v-for="o in sortList" :key="o.value" :value="o.value">{{ o.label }}</option>
          </select>
        </template>
        <div class="v3-adv__k">{{ t('search.extra') }}</div>
        <label class="v3-sw">
          <input v-model="isNoExpress" type="checkbox" />
          <span class="v3-sw__track" aria-hidden="true"></span>
          {{ t('search.extra.noExpress') }}
        </label>
        <label class="v3-sw">
          <input v-model="isNoHighSpeed" type="checkbox" />
          <span class="v3-sw__track" aria-hidden="true"></span>
          {{ t('search.extra.noHighSpeed') }}
        </label>
      </div>
    </div>

    <button type="submit" class="v3-go" :disabled="!search.canSearch || search.loading">
      <V3Icon name="search" :size="20" />
      {{ search.loading ? t('search.loading') : buttonLabel || t('search.button') }}
    </button>
    <div v-if="search.error" class="v3-form__error" role="alert">{{ search.error }}</div>
    <router-link v-if="variant === 'panel'" to="/about" class="v3-form__help">{{ t('hero.help') }}</router-link>
  </form>
</template>
