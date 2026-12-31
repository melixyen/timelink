<script setup>
/**
 * 旅程結果上面的「長途」切換：全部走法｜國道客運。切到國道客運時，每一條可以當長途幹線的路線各列一種，再點一條就只看那一條。
 * 查到的回應有 Trunks（後端 app/coach.php：兩端生活圈不同又不相鄰，而且有國道客運）才出現；已經切過去、這個時刻卻沒有車時也留著，才切得回來。
 * 換了就重新查詢（@change），起訖、時刻等條件照舊
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useJourneyView } from '@/composables/useJourneyView'
import { useTripSearchStore } from '@/stores/tripSearch'
import { nameOf } from '@/utils/format'
import { COACH } from '@/utils/tripEnd'
import { viasOf } from '@/utils/via'

defineProps({ disabled: { type: Boolean, default: false } })
const emit = defineEmits(['change'])
const { t } = useI18n()
const search = useTripSearchStore()
const { durText } = useJourneyView()

const trunks = computed(() => search.data?.Trunks || [])
const on = computed(() => search.form.trunk)
/** 指定路由的查詢（研究模式）只看那幾條、有經由站，都沒有幹線可以切 */
const shown = computed(() => !search.pickedRoutes.length && !viasOf(search.form).length && (!!on.value || trunks.value.length > 0))
const kinds = computed(() => [
  { value: '', label: t('trip.trunk.all'), on: !on.value },
  { value: COACH, label: t('trip.trunk.coach'), on: !!on.value },
])
const routes = computed(() => [
  { value: COACH, label: t('trip.trunk.any') },
  ...trunks.value.map((x) => ({ value: x.RouteUID, label: nameOf(x.RouteName), time: durText(x.EstMinutes) })),
])
const note = computed(() => {
  const x = trunks.value.find((r) => r.RouteUID === on.value)
  return x ? t('trip.trunk.ride', { from: nameOf(x.From.StationName), to: nameOf(x.To.StationName), time: durText(x.RideMinutes) }) : t('trip.trunk.hint')
})

function pick(value) {
  if (value === on.value) return
  search.setTrunk(value)
  emit('change')
}
</script>

<template>
  <section v-if="shown" class="trunk">
    <div class="trunk__row">
      <span class="trunk__k">{{ t('trip.trunk') }}</span>
      <div class="v3-sort is-desk" role="radiogroup" :aria-label="t('trip.trunk')">
        <button v-for="x in kinds" :key="x.value" type="button" role="radio" :class="{ 'is-on': x.on }" :aria-checked="x.on ? 'true' : 'false'" :disabled="disabled" @click="x.on || pick(x.value)">
          {{ x.label }}
        </button>
      </div>
    </div>
    <template v-if="on">
      <div v-if="trunks.length" class="v3-sort is-desk trunk__routes" role="radiogroup" :aria-label="t('trip.trunk.coach')">
        <button v-for="x in routes" :key="x.value" type="button" role="radio" :class="{ 'is-on': x.value === on }" :aria-checked="x.value === on ? 'true' : 'false'" :disabled="disabled" @click="pick(x.value)">
          {{ x.label }}<small v-if="x.time">{{ x.time }}</small>
        </button>
      </div>
      <p v-if="trunks.length" class="trunk__note">{{ note }}</p>
    </template>
  </section>
</template>

<style scoped>
.trunk {
  display: grid;
  gap: 7px;
  min-width: 0;
}
.trunk__row {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}
.trunk__k {
  flex: none;
  font-size: 12.5px;
  color: var(--v3-text-3);
}
.trunk .v3-sort {
  min-width: 0;
  /* 焦點框、陰影不要被捲動區切掉 */
  padding: 2px 2px 3px;
}
.trunk .v3-sort button:disabled {
  opacity: 0.6;
  cursor: default;
}
.trunk__routes small {
  margin-left: 6px;
  font: 600 12.5px/1 var(--v3-num);
  opacity: 0.8;
}
.trunk__note {
  margin: 0;
  font-size: 12.5px;
  line-height: 1.5;
  color: var(--v3-text-3);
}
</style>
