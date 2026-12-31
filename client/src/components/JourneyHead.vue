<script setup>
/**
 * 第三版：方案卡片的頭（編號、起訖、大字時刻、花費時間／轉乘次數／票價、標記，下面一條 4px 藍線）。
 * variant="mobile" 直排（手機第二層，固定在卡片上方）；"desktop" 一行（桌機卡片）。
 * 右上角是分享這個方案（emit share）；notes 是打開分享連結時要說明的話（日期過了、那一班查不到）
 * near（composables/useNearTrips.js 的 view）：時間兩旁的前一班、後一班，換過後寫「已換成…　回到 09:27」；null 沒有按鈕
 */
import { computed } from 'vue'
import V3Icon from '@/components/V3Icon.vue'
import { useJourneyView } from '@/composables/useJourneyView'
import { isBusLeg } from '@/utils/busLeg'

const props = defineProps({
  journey: { type: Object, required: true },
  index: { type: Number, default: 0 },
  variant: { type: String, default: 'mobile' },
  dayBase: { type: Number, default: 0 },
  latestFirst: { type: Boolean, default: false },
  notes: { type: Array, default: () => [] },
  near: { type: Object, default: null },
})
const emit = defineEmits(['share', 'near', 'home'])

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
  via: v.viaText(props.journey),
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
        <button type="button" class="v3-jh__share" @click="emit('share')"><V3Icon name="share" :size="14" />{{ t('bus.qr.share') }}</button>
      </div>
      <span v-else class="v3-jh__no bc">{{ index + 1 }}</span>
      <div class="v3-jh__when" :class="{ 'has-near': near }">
        <button v-if="near" type="button" class="v3-jh__near" :disabled="!!near.busy || near.ends.includes(-1)" @click="emit('near', -1)">
          <V3Icon name="chevl" :size="15" /><span>{{ t('near.earlier') }}</span>
        </button>
        <div class="v3-jh__time bc">
          <span class="v3-jh__t"><small v-if="info.estDep" class="v3-jh__est">{{ t('bus.od.about') }}</small><b>{{ info.dep }}</b></span><small v-if="info.depMark" class="day-mark">{{ info.depMark }}</small>
          <span class="v3-jh__arrow" aria-hidden="true">→</span>
          <span class="v3-jh__t"><small v-if="info.estArr" class="v3-jh__est">{{ t('bus.od.about') }}</small><b>{{ info.arr }}</b></span><small v-if="info.arrMark" class="day-mark">{{ info.arrMark }}</small>
        </div>
        <button v-if="near" type="button" class="v3-jh__near is-later" :disabled="!!near.busy || near.ends.includes(1)" @click="emit('near', 1)">
          <V3Icon name="chevr" :size="15" /><span>{{ t('near.later') }}</span>
        </button>
      </div>
      <div class="v3-jh__sum">
        <span>{{ t('journey.travelTime') }} <b>{{ info.dur }}</b></span>
        <span>{{ t('journey.transferCount') }} <b>{{ info.transfers }}</b></span>
        <span v-if="info.fare">{{ t('journey.fare') }} <b>{{ info.fare }}</b></span>
      </div>
      <p v-if="info.via" class="v3-jh__via">{{ info.via }}</p>
      <div v-if="info.tags.length" class="v3-jh__tags">
        <span v-for="it in info.tags" :key="it.tag" class="v3-tag" :class="`v3-tag--${it.tag}`">{{ it.label }}</span>
      </div>
      <p v-if="near?.moved" class="v3-jh__note">
        {{ t(near.moved > 0 ? 'near.movedLater' : 'near.movedEarlier') }}
        <button type="button" @click="emit('home')">{{ t('near.back', { time: near.home }) }}</button>
      </p>
      <p v-if="near?.note" class="v3-jh__note" role="status">{{ near.note }}</p>
      <p v-for="note in notes" :key="note" class="v3-jh__note">{{ note }}</p>
    </div>
    <button v-if="variant !== 'mobile'" type="button" class="v3-jh__share" @click="emit('share')"><V3Icon name="share" :size="14" />{{ t('bus.qr.share') }}</button>
    <div class="v3-jh__bar"></div>
  </div>
</template>
