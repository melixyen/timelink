<script setup>
/**
 * 公車首頁還沒搜尋時、提示文字下方的「收藏」與「最近看過」（useBusSaved，存在這台裝置）。
 * kind＝route（路線分頁）或 stop（站牌分頁）；星號切換收藏，最近看過可清除；兩個清單都空時整塊不顯示
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import BusRouteRow from '@/components/bus/BusRouteRow.vue'
import { busAltName, busName } from '@/stores/bus'
import { useBusSaved } from '@/composables/useBusSaved'

const props = defineProps({ kind: { type: String, default: 'route' } })
const { t } = useI18n()
const saved = useBusSaved()

const groups = computed(() =>
  [
    { key: 'fav', list: saved.favs(props.kind) },
    { key: 'recent', list: saved.recentOnly(props.kind) },
  ].filter((g) => g.list.length),
)

function ends(x) {
  const a = busName(x.from)
  const b = busName(x.to)
  return a && b ? `${a} ⇄ ${b}` : a || b || ''
}
const to = (x) => (props.kind === 'route' ? `/bus/route/${x.id}` : `/bus/stop/${x.stop}`)
</script>

<template>
  <section v-if="groups.length" class="bus-saved">
    <div v-for="g in groups" :key="g.key" class="bus-saved__group">
      <div class="bus-saved__head">
        <h2>{{ t(`bus.saved.${g.key}`) }}</h2>
        <button v-if="g.key === 'recent'" type="button" class="bus-saved__clear" @click="saved.clearRecent(kind)">
          {{ t('bus.saved.clear') }}
        </button>
      </div>
      <ul class="bus-list">
        <li v-for="x in g.list" :key="x.id" class="bus-saved__item">
          <BusRouteRow
            v-if="kind === 'route'"
            :name="busName(x.name) || x.id"
            :scope="x.scope"
            :sub="ends(x)"
            :alt="busAltName(x.name)"
            :to="to(x)"
          />
          <BusRouteRow
            v-else
            class="is-stop"
            :name="busName(x.name) || x.stop"
            :scope="x.scope"
            :city="x.city"
            :note="x.n ? t('bus.stopCount', { n: x.n }) : ''"
            :to="to(x)"
          />
          <button
            type="button"
            class="bus-saved__star"
            :class="{ 'is-on': g.key === 'fav' }"
            :aria-pressed="g.key === 'fav' ? 'true' : 'false'"
            :aria-label="t(g.key === 'fav' ? 'bus.saved.unstar' : 'bus.saved.star')"
            :title="t(g.key === 'fav' ? 'bus.saved.unstar' : 'bus.saved.star')"
            @click="saved.toggleFav(kind, x)"
          >
            <V3Icon :name="g.key === 'fav' ? 'starf' : 'star'" :size="18" />
          </button>
        </li>
      </ul>
    </div>
  </section>
</template>
