<script setup>
/**
 * 手機結果頁的「篩選」（從下方滑出）：不搭的列車（不搭對號列車、不搭高鐵）；研究模式多「選擇路由」。
 * 不搭的列車改了要重新查詢，所以按「套用」才查（同查詢表單：調整好再按，不自動查詢）
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Sheet from '@/components/V3Sheet.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useSearchStore } from '@/stores/search'

const props = defineProps({ modelValue: { type: Boolean, default: false } })
const emit = defineEmits(['update:modelValue', 'apply', 'pick'])
const { t } = useI18n()
const search = useSearchStore()

const open = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) })
const extra = ref(0)
watch(
  () => props.modelValue,
  (v) => {
    if (v) extra.value = search.form.extra
  },
  { immediate: true },
)
const bit = (b) =>
  computed({
    get: () => (extra.value & b) === b,
    set: (v) => {
      extra.value = v ? extra.value | b : extra.value & ~b
    },
  })
const noExpress = bit(1)
const noHigh = bit(2)
const changed = computed(() => extra.value !== search.form.extra)

function apply() {
  open.value = false
  if (!changed.value) return
  search.form.extra = extra.value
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
      <div class="v3-filter__k">{{ t('search.extra') }}</div>
      <label class="v3-sw">
        <input v-model="noExpress" type="checkbox" />
        <span class="v3-sw__track" aria-hidden="true"></span>
        {{ t('search.extra.noExpress') }}
      </label>
      <label class="v3-sw">
        <input v-model="noHigh" type="checkbox" />
        <span class="v3-sw__track" aria-hidden="true"></span>
        {{ t('search.extra.noHighSpeed') }}
      </label>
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
