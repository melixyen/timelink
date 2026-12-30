<script setup>
/**
 * 手機結果頁的「篩選」（從下方滑出）：不搭的車（utils/extra.js，照選用的交通工具列）；研究模式多「選擇路由」。
 * 首頁的旅程多站牌範圍與最多轉乘（TripOptions）。
 * 不搭的車改了要重新查詢，所以按「套用」才查（同查詢表單：調整好再按，不自動查詢）
 */
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Sheet from '@/components/V3Sheet.vue'
import V3Icon from '@/components/V3Icon.vue'
import TripOptions from '@/components/trip/TripOptions.vue'
import { useSearch } from '@/composables/useSearchPage'
import { extraOptions } from '@/utils/extra'

const props = defineProps({ modelValue: { type: Boolean, default: false } })
const emit = defineEmits(['update:modelValue', 'apply', 'pick'])
const { t } = useI18n()
const search = useSearch()
/** 選用的交通工具；軌道運輸頁沒有這個設定 */
const uses = computed(() => search.uses || null)

const open = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) })
const extra = ref(0)
const trip = reactive({ r: 0, max: '' })
watch(
  () => props.modelValue,
  (v) => {
    if (!v) return
    extra.value = search.form.extra
    if (uses.value) Object.assign(trip, { r: search.form.r, max: search.form.max })
  },
  { immediate: true },
)
const options = computed(() => extraOptions(uses.value))
const changed = computed(() => extra.value !== search.form.extra || (!!uses.value && (trip.r !== search.form.r || trip.max !== search.form.max)))

function apply() {
  open.value = false
  if (!changed.value) return
  search.form.extra = extra.value
  if (uses.value) Object.assign(search.form, trip)
  emit('apply')
}
function pick() {
  open.value = false
  emit('pick')
}
</script>

<template>
  <V3Sheet v-model="open" from="bottom" :title="t('v3.band.filter')">
    <div class="v3-filter">
      <div class="v3-filter__k">{{ t(uses?.bus ? 'search.extra.any' : 'search.extra') }}</div>
      <label v-for="x in options" :key="x.bit" class="v3-sw">
        <input type="checkbox" :checked="!!(extra & x.bit)" @change="extra ^= x.bit" />
        <span class="v3-sw__track" aria-hidden="true"></span>
        {{ t(x.key) }}
      </label>
      <TripOptions v-if="uses" v-model:r="trip.r" v-model:max="trip.max" :bus="uses.bus" />
      <button v-if="!search.isTraveler" type="button" class="v3-filter__pick" @click="pick">
        <V3Icon name="line" :size="18" />
        <span>{{ t('picker.open') }}</span>
        <em v-if="search.pickedRoutes.length" class="bc">{{ search.pickedRoutes.length }}</em>
        <V3Icon name="chevr" :size="16" />
      </button>
      <button type="button" class="v3-go" :disabled="search.loading" @click="apply">
        {{ changed ? t('v3.filter.apply') : t('common.close') }}
      </button>
    </div>
  </V3Sheet>
</template>
