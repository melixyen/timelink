<script setup>
/**
 * 軌道運輸的查詢表單（第三版；桌機左欄、手機第一層與「改條件」滑下來的表單共用）：
 *   出發站、到達站（EndPair，和旅程同一個元件；這裡只找車站、只開放車站選擇器，一定要選定一站才能查）→ 深藍板子（SearchBoard）→ 進階條件（SearchAdvanced）→ 大的「尋找」鈕
 * 旅客模式的「今天／明天／週X」只是換算成同一個星期參數（w），後端仍以星期查詢
 */
import { useI18n } from 'vue-i18n'
import EndPair from '@/components/EndPair.vue'
import SearchBoard from '@/components/SearchBoard.vue'
import SearchAdvanced from '@/components/SearchAdvanced.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useSearchStore } from '@/stores/search'

defineProps({
  /** panel：桌機左欄；sheet：手機（第一層或滑下來的表單） */
  variant: { type: String, default: 'panel' },
  /** 按鈕文字（手機滑下來的表單寫「重新尋找」） */
  buttonLabel: { type: String, default: '' },
})
const emit = defineEmits(['submit'])

const { t } = useI18n()
const search = useSearchStore()
</script>

<template>
  <form class="v3-form" :class="`is-${variant}`" @submit.prevent="emit('submit')">
    <EndPair :form="search.form" vias :missing="!!search.error && !search.canSearch" />
    <SearchBoard :search="search" />
    <SearchAdvanced :search="search" />

    <button type="submit" class="v3-go" :disabled="search.loading">
      <V3Icon name="search" :size="20" />
      {{ search.loading ? t('search.loading') : buttonLabel || t('search.button') }}
    </button>
    <div v-if="search.error && !search.canSearch" class="v3-form__error" role="alert">{{ search.error }}</div>
    <router-link v-if="variant === 'panel'" to="/about" class="v3-form__help">{{ t('hero.help') }}</router-link>
  </form>
</template>
