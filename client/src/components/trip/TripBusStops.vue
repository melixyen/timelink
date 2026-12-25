<script setup>
/**
 * 完整動線：點公車段跳出的路線站牌列表（對話視窗，不換頁）。樣式同列車時刻表（TrainStopsModal），搭乘範圍以底色標出，打開時捲到上車站。
 * 站序來自 public_bus_route/detail（stores/bus.js 快取）；公車沒有各站時刻，只在上下車的站寫推估的時刻
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import V3Sheet from '@/components/V3Sheet.vue'
import { busName, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { busStopRows } from '@/utils/trip'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  /** public_bus_od/plan 的搭乘段 */
  leg: { type: Object, default: null },
  /** 這一段的 { color, fg, from, to }：from、to 是上下車的時刻 HH:MM */
  view: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()
const bus = useBusStore()

const open = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) })
const detail = ref(null)
const loading = ref(false)
const error = ref('')
const scope = ref('all')
const listEl = ref(null)
let seq = 0

const rows = computed(() => (props.leg ? busStopRows(detail.value, props.leg) : []))
const shown = computed(() => (scope.value === 'ride' ? rows.value.filter((r) => r.inRide) : rows.value))
const hasOutside = computed(() => rows.value.some((r) => !r.inRide))
const time = (r) => (r.board ? { label: t('stops.dep'), value: props.view.from } : r.alight ? { label: t('stops.arr'), value: props.view.to } : null)

async function load() {
  const my = ++seq
  detail.value = null
  error.value = ''
  loading.value = true
  try {
    const d = await bus.getRoute(props.leg.RouteUID)
    if (my === seq) detail.value = d
  } catch (e) {
    if (my === seq) error.value = apiErrorText(e)
  }
  if (my !== seq) return
  loading.value = false
  toBoard()
}
async function toBoard() {
  await nextTick()
  listEl.value?.querySelector('.is-board')?.scrollIntoView({ block: 'center' })
}
watch(
  () => props.modelValue,
  (v) => {
    if (!v) return
    scope.value = 'all'
    load()
  },
  { immediate: true },
)
watch(scope, toBoard)
</script>

<template>
  <V3Sheet v-model="open" from="center" :head="false" :label="t('bus.stopList')">
    <div class="v3-ts is-modal">
      <header class="v3-ts__top">
        <b>{{ t('bus.stopList') }}</b>
        <button type="button" class="v3-x" :aria-label="t('common.close')" @click="open = false"><V3Icon name="close" :size="18" /></button>
      </header>
      <div v-if="leg" class="v3-ts__head">
        <div class="v3-ts__name">
          <span class="v3-lchip" :style="{ background: view.color, color: view.fg }">{{ bus.scopeLabel(leg.Scope) }}</span>
          <b>{{ busName(leg.RouteName) }}</b>
          <span v-if="leg.Headsign" class="v3-ts__dir">{{ t('bus.toward', { name: busName(leg.Headsign) }) }}</span>
        </div>
        <div class="v3-ts__chips">
          <span class="v3-ts__chip bc-mix">{{ busName(leg.From.StopName) }} {{ view.from }} → {{ busName(leg.To.StopName) }} {{ view.to }}</span>
          <span class="v3-ts__chip">{{ t('bus.stopsN', { n: leg.Stops }) }}</span>
        </div>
        <div v-if="hasOutside" class="v3-seg v3-ts__seg" role="radiogroup" :aria-label="t('bus.stopList')">
          <button v-for="x in ['ride', 'all']" :key="x" type="button" role="radio" :class="{ 'is-on': scope === x }" :aria-checked="scope === x ? 'true' : 'false'" @click="scope = x">
            {{ t(`v3.stops.${x}`) }}
          </button>
        </div>
      </div>

      <div ref="listEl" class="v3-ts__body">
        <train-spinner v-if="loading" block :text="t('search.loading')" />
        <p v-else-if="error" class="v3-ts__note is-warn" role="alert">{{ error }} <button type="button" class="trip-stops__retry" @click="load">{{ t('bus.retry') }}</button></p>
        <p v-else-if="!rows.length" class="v3-ts__note is-warn">{{ t('bus.noStops') }}</p>
        <template v-else>
          <ol class="v3-stp" :style="{ '--rc': view.color }">
            <li
              v-for="(r, i) in shown"
              :key="r.stop.StopSequence"
              :class="{ 'is-ride': r.inRide, 'is-out': !r.inRide, 'is-board': r.board, 'is-alight': r.alight, 'is-first': i === 0, 'is-last': i === shown.length - 1, 'rail-ride': r.inRide && !r.alight }"
            >
              <span class="v3-stp__mark" aria-hidden="true"><i class="r" /><i class="d" /></span>
              <span class="v3-stp__n">
                {{ busName(r.stop.StopName) }}
                <em v-if="r.board" class="on-tag">{{ t('stops.board') }}</em>
                <em v-if="r.alight" class="on-tag">{{ t('stops.alight') }}</em>
              </span>
              <span class="v3-stp__t">
                <span v-if="time(r)" class="v3-stp__time estimate"><small>{{ time(r).label }}</small><b class="bc">{{ time(r).value }}</b></span>
              </span>
            </li>
          </ol>
          <p class="v3-ts__legend"><span>{{ t('stops.estimate') }}</span></p>
        </template>
      </div>
    </div>
  </V3Sheet>
</template>

<style scoped>
.trip-stops__retry {
  border: 0;
  background: none;
  color: var(--v3-blue);
  font: inherit;
  font-weight: 700;
  text-decoration: underline;
  cursor: pointer;
}
</style>
