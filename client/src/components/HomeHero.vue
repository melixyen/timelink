<script setup>
/**
 * 首頁（時刻檢索）最上方的主視覺：一進網站就看得出是查火車、捷運時刻表的地方。
 *   左：標題、說明、涵蓋的營運單位（路線代表色＋名稱，都來自後端資料）、使用說明連結
 *   右：車站發車看板風格的現在時刻與星期
 *   下：鐵軌與各營運單位代表色的路線條
 * 還沒查詢時才顯示（SearchView 控制）；文字由 i18n 提供，營運單位順序照 config/menu.js
 *
 * 手機（useIsMobile，≤640px）改用精簡版面（約 100px 高），讓查詢表單和「尋找」出現在第一屏：
 *   一行標題＋右側「?」（使用說明）、一顆現在時刻膠囊（點了＝把查詢時刻設成現在，emit('now')）、4px 路線色條；
 *   品牌小字、說明段落、營運單位色塊在手機不顯示（說明頁已有涵蓋範圍的說明）。桌機與平板維持原設計
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { config, menuConfig } from '@/config'
import { useIsMobile } from '@/utils/media'
import { taipeiNow } from '@/utils/serviceDay'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicLineStore } from '@/stores/publicLine'

const { t } = useI18n()
const emit = defineEmits(['now'])
const isMobile = useIsMobile()
const publicInfo = usePublicInfoStore()
const lineStore = usePublicLineStore()

// 台灣現在時刻（每 15 秒更新一次，換分鐘時不會慢超過 15 秒）
const now = ref(taipeiNow())
let timer = null
onMounted(() => {
  timer = setInterval(() => (now.value = taipeiNow()), 15000)
})
onBeforeUnmount(() => clearInterval(timer))

const pad = (n) => String(n).padStart(2, '0')
const digits = computed(() => {
  const d = now.value
  return [...pad(d.getHours()), ':', ...pad(d.getMinutes())]
})
const weekLabel = computed(() => t(`week.${now.value.getDay()}`))

/** 營運單位：名稱用後端的多語系名稱，顏色用該單位第一條路線的代表色；資料還沒載入時不顯示 */
const operators = computed(() => {
  if (!publicInfo.loaded) return []
  return menuConfig.operators.map((op) => ({
    id: op.id,
    name: publicInfo.systemName(op.id),
    color: (op.lines?.length && lineStore.lineColor(op.lines[0])) || '',
  }))
})
</script>

<template>
  <!-- 手機：精簡版面 -->
  <section v-if="isMobile" class="home-hero-m" :aria-label="t('hero.title')">
    <div class="home-hero-m__row">
      <h1 class="home-hero-m__title">{{ t('hero.title') }}</h1>
      <router-link to="/about" class="home-hero-m__help" :aria-label="t('hero.help')" :title="t('hero.help')">?</router-link>
    </div>
    <button
      type="button"
      class="home-hero-m__now"
      :aria-label="t('hero.now') + ' ' + digits.join('') + ' ' + weekLabel + t('hero.sep') + t('search.setNow')"
      :title="t('search.setNow')"
      @click="emit('now')"
    >
      <train-icon name="clock" size="14" />
      <span class="label">{{ t('hero.now') }}</span>
      <b class="time">{{ digits.join('') }}</b>
      <span class="week">{{ weekLabel }}</span>
    </button>
    <div class="home-hero-m__track" aria-hidden="true">
      <span v-for="op in operators" :key="op.id" :style="op.color ? { background: op.color } : null" />
    </div>
  </section>

  <section v-else class="home-hero" :aria-label="t('hero.title')">
    <div class="home-hero__inner">
      <div class="home-hero__text">
        <p class="home-hero__eyebrow">{{ config.appName }} · {{ config.appSubtitle }}</p>
        <h1 class="home-hero__title">{{ t('hero.title') }}</h1>
        <p class="home-hero__lead">{{ t('hero.lead') }}</p>
        <ul v-if="operators.length" class="home-hero__systems" :aria-label="t('hero.systems')">
          <li v-for="op in operators" :key="op.id">
            <span class="dot" :style="op.color ? { background: op.color } : null" aria-hidden="true" />{{ op.name }}
          </li>
        </ul>
        <router-link to="/about" class="home-hero__help">
          <train-icon name="info" size="16" />{{ t('hero.help') }}
        </router-link>
      </div>

      <div class="home-hero__board" role="timer" :aria-label="t('hero.now') + ' ' + digits.join('') + ' ' + weekLabel">
        <div class="board-label" aria-hidden="true">{{ t('hero.now') }}</div>
        <div class="board-time" aria-hidden="true">
          <span v-for="(c, i) in digits" :key="i" :class="c === ':' ? 'sep' : 'flap'">{{ c }}</span>
        </div>
        <div class="board-week" aria-hidden="true">{{ weekLabel }}</div>
      </div>
    </div>

    <!-- 鐵軌＋各營運單位代表色的路線條（裝飾） -->
    <div class="home-hero__track" aria-hidden="true">
      <span v-for="op in operators" :key="op.id" :style="op.color ? { background: op.color } : null" />
    </div>
  </section>
</template>
