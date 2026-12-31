<script setup>
/**
 * 搜尋首頁的「常用路線」與「最近查詢」：點一列就填好起訖站並查詢
 * 星號切換常用；兩個清單都空時整塊不顯示
 */
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { usePublicStationStore } from '@/stores/publicStation'
import { useSearchPage, viaText } from '@/composables/useSearchPage'

defineProps({ variant: { type: String, default: 'sheet' } })
const emit = defineEmits(['pick'])
const { t } = useI18n()
const stationStore = usePublicStationStore()
const page = useSearchPage()
const { favs, recentOnly, toggleFav, clearRecent } = page.saved()
const name = (r, side) => (stationStore.loaded ? page.endName(r, side) : '…')
const via = (r) => (stationStore.loaded ? viaText(t, page, r) : '')
const keyOf = (r) => JSON.stringify(page.saveItem(r))
</script>

<template>
  <section v-if="favs.length || recentOnly.length" class="v3-saved" :class="`is-${variant}`">
    <template v-for="group in [{ key: 'fav', list: favs }, { key: 'recent', list: recentOnly }]" :key="group.key">
      <div v-if="group.list.length" class="v3-saved__group">
        <div class="v3-saved__head">
          <h2>{{ t(`v3.saved.${group.key}`) }}</h2>
          <button v-if="group.key === 'recent'" type="button" class="v3-saved__clear" @click="clearRecent">{{ t('v3.saved.clear') }}</button>
        </div>
        <ul>
          <li v-for="r in group.list" :key="keyOf(r)">
            <button type="button" class="v3-saved__go" @click="emit('pick', r)">
              <span>{{ name(r, 'from') }}</span><span class="arw" aria-hidden="true">▶</span><span>{{ name(r, 'to') }}</span>
              <small v-if="via(r)">{{ via(r) }}</small>
            </button>
            <button
              type="button"
              class="v3-saved__star"
              :class="{ 'is-on': group.key === 'fav' }"
              :aria-pressed="group.key === 'fav'"
              :aria-label="t(group.key === 'fav' ? 'v3.saved.unstar' : 'v3.saved.star')"
              :title="t(group.key === 'fav' ? 'v3.saved.unstar' : 'v3.saved.star')"
              @click="toggleFav(r)"
            >
              <V3Icon :name="group.key === 'fav' ? 'starf' : 'star'" :size="16" />
            </button>
          </li>
        </ul>
      </div>
    </template>
  </section>
</template>
