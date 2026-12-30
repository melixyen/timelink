<script setup>
/**
 * 查詢表單的進階條件（軌道運輸與首頁的旅程共用）：查詢模式、排列順序、不搭的車；插槽放那一頁自己的條件
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { sortOptions } from '@/stores/search'
import { extraOn, extraOptions } from '@/utils/extra'
import { leaveDay } from '@/utils/serviceDay'

const props = defineProps({
  search: { type: Object, required: true },
  /** 選用的交通工具 { rail, bus }：決定「不搭的車」列哪幾項；軌道運輸頁不給 */
  uses: { type: Object, default: null },
  /** 收合時摘要後面多寫的幾項 */
  more: { type: Array, default: () => [] },
})
const { t } = useI18n()
const form = props.search.form
const isTraveler = computed(() => props.search.isTraveler)

/** 研究模式看的是時段，沒有首班、末班 */
function toResearch() {
  leaveDay(form)
  form.mode = 'research'
}

const options = computed(() => extraOptions(props.uses))

/** 進階條件：預設收合，收合時一行摘要（旅客模式・不限車種） */
const advOpen = ref(false)
const advSummary = computed(() => {
  const extras = extraOn(form.extra, props.uses).map((x) => t(x.key))
  return [t(isTraveler.value ? 'search.mode.traveler' : 'search.mode.research'), extras.length ? extras.join('、') : (!props.uses || props.uses.rail) && t('v3.form.anyTrain'), ...props.more].filter(Boolean).join('・')
})
const sortList = computed(() => sortOptions())
</script>

<template>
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
        <button type="button" role="radio" :class="{ 'is-on': !isTraveler }" :aria-checked="!isTraveler ? 'true' : 'false'" @click="toResearch">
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
      <div class="v3-adv__k">{{ t(uses?.bus ? 'search.extra.any' : 'search.extra') }}</div>
      <label v-for="x in options" :key="x.bit" class="v3-sw">
        <input type="checkbox" :checked="!!(form.extra & x.bit)" @change="form.extra ^= x.bit" />
        <span class="v3-sw__track" aria-hidden="true"></span>
        {{ t(x.key) }}
      </label>
      <slot />
    </div>
  </div>
</template>
