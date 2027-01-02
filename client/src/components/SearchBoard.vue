<script setup>
/**
 * 查詢表單的深藍板子（軌道運輸與首頁的旅程共用）：旅客模式是一週內的日子＋時刻，研究模式是星期幾＋時段；以出發或抵達為準。
 * 首頁列首班、末班時（form.day，由 AI 助理打開）「時刻」旁邊標明，時鐘是空的、出發到達都沒選；選了時刻、出發、到達或「設成現在」就回到照時刻查，換日子則留著
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FlipTime from '@/components/FlipTime.vue'
import { nextSlot } from '@/utils/nextSlot'
import { leaveDay, serviceNow, taipeiNow, ymdOf } from '@/utils/serviceDay'
import { useTransportStore } from '@/stores/transports'

const props = defineProps({
  search: { type: Object, required: true },
  /** 以哪個時刻為準只寫「出發」「到達」（不只查列車的頁面） */
  short: { type: Boolean, default: false },
})
const { t } = useI18n()
const transports = useTransportStore()
const form = props.search.form
const isTraveler = computed(() => props.search.isTraveler)
/** 旅客模式選中的出發或到達；列首班、末班時都沒選 */
const by = computed(() => (form.day ? '' : form.by))

/** 旅客模式：從今天起的七天（半夜列首末班時從前一天起；週X＋月/日；今天的月/日和「今天」輪流轉），選中的是星期和 form.week 一樣的那天 */
const days = computed(() => {
  const today = taipeiNow().getDay()
  const now = form.day ? serviceNow() : taipeiNow()
  return Array.from({ length: 7 }, (_, i) => {
    const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i)
    const week = d.getDay()
    const holiday = transports.holidayName(ymdOf(d))
    return {
      holiday,
      i,
      week,
      today: i < 2 && week === today,
      // 系統依星期設計參數，所以每一格上排一律寫星期；今天在下排輪播日期與「今天」
      label: t(`v3.wd.${week}`),
      date: `${d.getMonth() + 1}/${d.getDate()}`,
      full: `${i < 2 && week === today ? `${t('v3.form.today')} ` : ''}${t(`week.${week}`)} ${d.getMonth() + 1}/${d.getDate()}${holiday ? ` ${holiday}` : ''}`,
    }
  })
})
/** 選中的那天是例假日：節日名稱（標題旁寫出來，提醒是照假日班表） */
const holiday = computed(() => days.value.find((d) => d.week === Number(form.week))?.holiday || '')
const weeks = computed(() => Array.from({ length: 7 }, (_, w) => ({ w, label: t(`v3.wdShort.${w}`), full: t(`week.${w}`) })))

function pickTime(v) {
  leaveDay(form)
  form.time = v
}
function pickBy(v) {
  leaveDay(form)
  form.by = v
}
function setNow() {
  form.day = ''
  // 和預設時刻同一套：現在之後最近的 5 分鐘刻度（過了 23:55 進位到隔天 00:00）
  const { time, week } = nextSlot()
  const [h, m] = time.split(':')
  const pad = (n) => String(n).padStart(2, '0')
  form.time = time
  form.start = time
  form.end = `${pad((Number(h) + 2) % 24)}:${m}`
  form.week = week
}
</script>

<template>
  <div class="v3-board">
    <template v-if="isTraveler">
      <div class="v3-board__k">{{ t('v3.form.day') }}<span v-if="holiday" class="v3-board__hint is-holiday">{{ t('holiday.on', { name: holiday }) }}</span><span v-else class="v3-board__hint">{{ t('v3.form.dayHint') }}</span></div>
      <div class="v3-chips7" role="radiogroup" :aria-label="t('v3.form.day')">
        <button
          v-for="d in days"
          :key="d.i"
          type="button"
          role="radio"
          class="v3-daychip"
          :class="{ 'is-on': d.week === Number(form.week), 'is-holiday': d.holiday }"
          :aria-checked="d.week === Number(form.week) ? 'true' : 'false'"
          :aria-label="d.full"
          @click="form.week = d.week"
        >
          <b>{{ d.label }}</b>
          <small v-if="d.today" class="bc v3-roll" aria-hidden="true">
            <span class="v3-roll__box">
              <span v-for="f in 4" :key="f" class="v3-roll__face">{{ f % 2 ? d.date : t('v3.form.today') }}</span>
            </span>
          </small>
          <small v-else class="bc">{{ d.date }}</small>
        </button>
      </div>
      <!-- 時刻預設就是現在，「設成現在」退成標籤旁的黃字；出發／到達切換器接在時鐘右邊，填滿剩下的寬度 -->
      <div class="v3-board__k">{{ t('search.time') }}<span v-if="form.day" class="v3-board__tag">{{ t(`trip.day.${form.day}`) }}</span><button type="button" class="v3-now" @click="setNow">{{ t('search.setNow') }}</button></div>
      <div class="v3-board__row is-time">
        <FlipTime :model-value="form.time" :blank="!!form.day" @update:model-value="pickTime" :label="t('search.time')" />
        <div class="v3-dseg" :class="{ 'is-arr': by === 'arr', 'is-none': !by }" role="radiogroup" :aria-label="t('search.by')">
          <button type="button" role="radio" :class="{ 'is-on': by === 'dep' }" :aria-checked="by === 'dep' ? 'true' : 'false'" @click="pickBy('dep')">
            {{ t(short ? 'search.result.byDepShort' : 'by.dep') }}
          </button>
          <button type="button" role="radio" :class="{ 'is-on': by === 'arr' }" :aria-checked="by === 'arr' ? 'true' : 'false'" @click="pickBy('arr')">
            {{ t(short ? 'search.result.byArrShort' : 'by.arr') }}
          </button>
        </div>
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
      <div class="v3-board__k">{{ t('search.startFrom') }}〜{{ t('search.endAt') }}<button type="button" class="v3-now" @click="setNow">{{ t('search.setNow') }}</button></div>
      <div class="v3-board__row is-range">
        <FlipTime v-model="form.start" :label="t('search.startFrom')" />
        <span class="v3-range-sep" aria-hidden="true">〜</span>
        <FlipTime v-model="form.end" :label="t('search.endAt')" />
      </div>
      <div class="v3-board__k">{{ t('search.by') }}</div>
      <div class="v3-dseg" :class="{ 'is-arr': form.by === 'arr' }" role="radiogroup" :aria-label="t('search.by')">
        <button type="button" role="radio" :class="{ 'is-on': form.by === 'dep' }" :aria-checked="form.by === 'dep' ? 'true' : 'false'" @click="form.by = 'dep'">
          {{ t(short ? 'search.result.byDepShort' : 'by.dep') }}
        </button>
        <button type="button" role="radio" :class="{ 'is-on': form.by === 'arr' }" :aria-checked="form.by === 'arr' ? 'true' : 'false'" @click="form.by = 'arr'">
          {{ t(short ? 'search.result.byArrShort' : 'by.arr') }}
        </button>
      </div>
    </template>

  </div>
</template>
