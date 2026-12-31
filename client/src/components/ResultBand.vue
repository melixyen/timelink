<script setup>
/**
 * 手機結果頁上方的藍色帶子（第三版 B 色）：
 *   第一行：出發站 ▶ 到達站，右邊「改條件」（打開滑下來的查詢表單）
 *     有經由站時下面多一行「經由 …」
 *   第二行：日期時刻・出發或抵達・方案數
 *   第三行：排序膠囊（可左右滑）＋右邊「篩選」
 * 往下捲到帶子離開畫面時，頂端出現縮成一行的帶子：起訖站、方案數、目前排序（下拉切換）、篩選
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import SortChips from '@/components/SortChips.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useSearchPage, viaText } from '@/composables/useSearchPage'
import { useSearchText } from '@/composables/useSearchText'
import { extraOn } from '@/utils/extra'

defineProps({ fav: { type: Boolean, default: false } })
const emit = defineEmits(['edit', 'filter', 'back', 'fav'])
const { t } = useI18n()
const page = useSearchPage()
const search = page.store()
const { line, count } = useSearchText()

const od = computed(() => ({ from: page.endName(search.form, 'from'), to: page.endName(search.form, 'to') }))
const via = computed(() => viaText(t, page, search.form))
const by = computed(() => (search.meta?.by === 'arr' ? 'arr' : 'dep'))

/** 篩選的數字：不搭的車勾了幾項＋指定路由 */
const filterCount = computed(() => extraOn(search.form.extra, search.uses).length + (!search.isTraveler && search.pickedRoutes.length ? 1 : 0))

const bandEl = ref(null)
const compact = ref(false)
let io = null
watch(bandEl, (el) => {
  io?.disconnect()
  io = null
  compact.value = false
  if (!el || typeof IntersectionObserver === 'undefined') return
  io = new IntersectionObserver(([e]) => {
    compact.value = !e.isIntersecting && e.boundingClientRect.top < 0
  })
  io.observe(el)
})
onBeforeUnmount(() => io?.disconnect())
</script>

<template>
  <section ref="bandEl" class="v3-band" :aria-label="t('search.result.title')">
    <div class="v3-band__l1">
      <button type="button" class="v3-band__back" :aria-label="t('v3.band.back')" :title="t('v3.band.back')" @click="emit('back')">
        <V3Icon name="back" :size="18" />
      </button>
      <b class="v3-band__od">
        <span>{{ od.from }}</span><span class="arw" aria-hidden="true">▶</span><span>{{ od.to }}</span>
      </b>
      <button
        type="button"
        class="v3-favbtn is-band"
        :class="{ 'is-on': fav }"
        :aria-pressed="fav"
        :aria-label="t(fav ? 'v3.saved.unstar' : 'v3.saved.star')"
        :title="t(fav ? 'v3.saved.unstar' : 'v3.saved.star')"
        @click="emit('fav')"
      >
        <V3Icon :name="fav ? 'starf' : 'star'" :size="18" />
      </button>
      <button type="button" class="v3-band__edit" @click="emit('edit')">
        <V3Icon name="edit" :size="14" />{{ t('v3.band.edit') }}
      </button>
    </div>
    <div v-if="via" class="v3-band__via">{{ via }}</div>
    <div class="v3-band__l2">{{ line }}</div>
    <div class="v3-band__row">
      <SortChips v-model="search.quickSort" :by="by" variant="band" :disabled="search.loading" />
      <button type="button" class="v3-flt" @click="emit('filter')">
        <V3Icon name="filter" :size="14" />{{ t('v3.band.filter') }}<em v-if="filterCount" class="bc">{{ filterCount }}</em>
      </button>
    </div>
  </section>

  <transition name="v3-drop">
    <div v-if="compact" class="v3-band-c">
      <button type="button" class="v3-band__back is-small" :aria-label="t('v3.band.back')" :title="t('v3.band.back')" @click="emit('back')">
        <V3Icon name="back" :size="16" />
      </button>
      <button type="button" class="v3-band-c__od" :aria-label="t('v3.band.edit')" @click="emit('edit')">
        <b>{{ od.from }} ▶ {{ od.to }}</b>
        <span>{{ t('v3.band.count', { n: count }) }}</span>
      </button>
      <SortChips v-model="search.quickSort" :by="by" variant="select" :disabled="search.loading" />
      <button type="button" class="v3-flt is-small" :aria-label="t('v3.band.filter')" @click="emit('filter')">
        <V3Icon name="filter" :size="14" /><em v-if="filterCount" class="bc">{{ filterCount }}</em>
      </button>
    </div>
  </transition>
</template>
