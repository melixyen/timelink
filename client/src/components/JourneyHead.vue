<script setup>
/**
 * 第三版：方案卡片的頭（編號、起訖、大字時刻、花費時間／轉乘次數／票價、標記，下面一條 4px 藍線）。
 * variant="mobile" 直排（手機第二層，固定在卡片上方）；"desktop" 一行（桌機卡片）
 */
import { computed } from 'vue'
import { useJourneyView } from '@/composables/useJourneyView'
import { isBusLeg } from '@/utils/busLeg'

const props = defineProps({
  journey: { type: Object, required: true },
  index: { type: Number, default: 0 },
  variant: { type: String, default: 'mobile' },
  dayBase: { type: Number, default: 0 },
  latestFirst: { type: Boolean, default: false },
})

const v = useJourneyView()
const { t } = v

const info = computed(() => ({
  od: v.odText(props.journey),
  dep: props.journey.DepartureTime,
  arr: props.journey.ArrivalTime,
  depMark: v.dayMark(props.journey.DepartureMinute, props.dayBase),
  arrMark: v.dayMark(props.journey.ArrivalMinute, props.dayBase),
  dur: v.formatDuration(props.journey.TravelMinutes),
  transfers: props.journey.TransferCount,
  fare: v.fareTotal(props.journey),
  /** 第一段、最後一段搭公車（或走路接公車）時，出發、抵達是推估的 */
  estDep: isBusLeg(v.legsOf(props.journey).find((l) => l.Type === 'ride')),
  estArr: isBusLeg(v.legsOf(props.journey).findLast((l) => l.Type === 'ride')),
  tags: v.tagLabels(props.journey, props.latestFirst),
}))
</script>

<template>
  <div class="v3-jh" :class="`is-${variant}`">
    <div class="v3-jh__in">
      <div v-if="variant === 'mobile'" class="v3-jh__od">
        <span class="v3-jh__no bc">{{ index + 1 }}</span>
        <span>{{ info.od }}</span>
      </div>
      <span v-else class="v3-jh__no bc">{{ index + 1 }}</span>
      <div class="v3-jh__time bc">
        <small v-if="info.estDep" class="v3-jh__est">{{ t('bus.od.about') }}</small><b>{{ info.dep }}</b><small v-if="info.depMark" class="day-mark">{{ info.depMark }}</small>
        <span class="v3-jh__arrow" aria-hidden="true">→</span>
        <small v-if="info.estArr" class="v3-jh__est">{{ t('bus.od.about') }}</small><b>{{ info.arr }}</b><small v-if="info.arrMark" class="day-mark">{{ info.arrMark }}</small>
      </div>
      <div class="v3-jh__sum">
        <span>{{ t('journey.travelTime') }} <b>{{ info.dur }}</b></span>
        <span>{{ t('journey.transferCount') }} <b>{{ info.transfers }}</b></span>
        <span v-if="info.fare">{{ t('journey.fare') }} <b>{{ info.fare }}</b></span>
      </div>
      <div v-if="info.tags.length" class="v3-jh__tags">
        <span v-for="it in info.tags" :key="it.tag" class="v3-tag" :class="`v3-tag--${it.tag}`">{{ it.label }}</span>
      </div>
    </div>
    <div class="v3-jh__bar"></div>
  </div>
</template>
