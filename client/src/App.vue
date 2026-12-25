<script setup>
/**
 * 第三版的外框（B 色：月台站名牌的藍、深藍、黃）：
 *   手機（≤1023px）：藍色標題列（品牌＋右上角語言）、底部固定導航（旅程、軌道運輸、公車客運、其他；公車沒開放時少一顆），
 *     「其他」從下方滑出：車站、路線、說明、偏好；回到頂端改成右下浮動圓鈕
 *   桌機：藍色標題列（品牌＋導航＋語言），深藍頁尾
 * 整頁捲動（不再用中間的獨立捲動區），查詢頁的黏住、捲動跟隨都以視窗為準
 */
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import V3Sheet from '@/components/V3Sheet.vue'
import { config } from '@/config'
import { SUPPORTED_LOCALES, localeResetKey, setLocale } from '@/i18n'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { hasTransport, useTransportStore } from '@/stores/transports'
import { useLayout, useReducedMotion } from '@/utils/media'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const publicInfo = usePublicInfoStore()
const publicStation = usePublicStationStore()
const publicLine = usePublicLineStore()
const layout = useLayout()
const reduced = useReducedMotion()
const isMobile = computed(() => layout.value === 'mobile')

// 桌機導航（首頁 / 是旅程查詢；說明在 /about）。transport：運具沒開放時不顯示（hasTransport）
const navAll = [
  { to: '/', name: 'home', labelKey: 'nav.journey' },
  { to: '/search', name: 'search', labelKey: 'nav.search' },
  { to: '/bus', name: 'bus', labelKey: 'nav.bus', transport: 'bus' },
  { to: '/stations', name: 'stations', labelKey: 'nav.stations' },
  { to: '/lines', name: 'lines', labelKey: 'nav.lines' },
  { to: '/about', name: 'about', labelKey: 'nav.home' },
  { to: '/preference', name: 'preference', labelKey: 'nav.pref' },
]
const navItems = computed(() => navAll.filter((item) => !item.transport || hasTransport(item.transport)))
// 手機「其他」裡的選單列：圖示底色照設計（車站藍、路線深藍黃字、說明黃、偏好淺藍）
const moreItems = [
  { to: '/stations', name: 'stations', labelKey: 'nav.stations', en: 'STATIONS', icon: 'station', cls: 'is-station' },
  { to: '/lines', name: 'lines', labelKey: 'nav.lines', en: 'LINES', icon: 'line', cls: 'is-line' },
  { to: '/about', name: 'about', labelKey: 'nav.home', en: 'HELP', icon: 'help', cls: 'is-help' },
  { to: '/preference', name: 'preference', labelKey: 'nav.pref', en: 'SETTINGS', icon: 'sliders', cls: 'is-pref' },
]
const moreOpen = ref(false)
const isMoreRoute = computed(() => moreItems.some((m) => m.name === route.name))
function goMore(to) {
  moreOpen.value = false
  router.push(to)
}

const localeValue = computed({
  get: () => locale.value,
  set: (v) => setLocale(v),
})
const localeOptions = computed(() => SUPPORTED_LOCALES.map((item) => ({ value: item.code, label: t(item.labelKey) })))
const localeShort = computed(() => {
  const code = locale.value
  return { 'zh-TW': '繁中', 'zh-CN': '简中', en: 'EN', ja: '日本語', 'th-TH': 'ไทย', 'vi-VN': 'VI', 'id-ID': 'ID', 'es-ES': 'ES', 'ko-KR': '한국어' }[code] || code
})

// 換頁時收起「其他」並回到頂端（不要動畫）
watch(
  () => route.name,
  () => {
    moreOpen.value = false
    window.scrollTo({ top: 0, behavior: 'instant' })
  },
)

/** 回到頂端（右下浮動圓鈕）：整頁往下捲超過半個視窗高才出現 */
const scrolled = ref(false)
function onScroll() {
  scrolled.value = window.scrollY > window.innerHeight / 2
}
function toTop() {
  window.scrollTo({ top: 0, behavior: reduced.value ? 'auto' : 'smooth' })
}
onMounted(() => {
  window.addEventListener('scroll', onScroll, { passive: true })
  onScroll()
  // 公共資料只載入一次，之後切路由不再重新請求
  publicInfo.ensureLoaded().catch(() => {})
  publicStation.ensureLoaded().catch(() => {})
  publicLine.ensureLoaded().catch(() => {})
})
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll))

/** 查詢頁（旅程、軌道運輸）：版面自己管邊距、黏住的帶子 */
const isSearch = computed(() => route.name === 'search' || route.name === 'home')

// AI 助理：init 帶 Ai（後端有設定）才下載聊天元件；元件再向後端確認連得上，成功才出現圓球
const transports = useTransportStore()
const AssistantDock = defineAsyncComponent(() => import('@/components/ai/AssistantDock.vue'))
</script>

<template>
  <div class="app3" :class="[`is-${layout}`, { 'is-search': isSearch }]">
    <!-- 手機標題列：品牌＋右上角語言 -->
    <header v-if="isMobile" class="hd3">
      <RouterLink to="/" class="hd3__brand">
        <b>{{ config.appName }}</b><span class="en bc">{{ config.appSubtitle.toUpperCase() }}</span>
      </RouterLink>
      <label class="hd3__lang">
        <V3Icon name="globe" :size="15" />
        <span>{{ localeShort }}</span>
        <select :key="localeResetKey" v-model="localeValue" :aria-label="t('app.lang')">
          <option v-for="o in localeOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </label>
    </header>

    <!-- 桌機標題列：品牌＋導航（目前頁黃色底線）＋語言 -->
    <header v-else class="dh3">
      <div class="dh3__in">
        <RouterLink to="/" class="dh3__brand">
          <b>{{ config.appName }}</b><span class="en bc">{{ config.appSubtitle.toUpperCase() }}</span>
        </RouterLink>
        <nav class="dh3__nav" :aria-label="t('nav.menu')">
          <RouterLink
            v-for="item in navItems"
            :key="item.to"
            :to="item.to"
            :class="{ 'is-on': route.name === item.name }"
            :aria-current="route.name === item.name ? 'page' : undefined"
          >
            {{ t(item.labelKey) }}
          </RouterLink>
        </nav>
        <label class="dh3__lang">
          <V3Icon name="globe" :size="18" />
          <select :key="localeResetKey" v-model="localeValue" :aria-label="t('app.lang')">
            <option v-for="o in localeOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
          </select>
          <V3Icon name="chev" :size="12" class="dh3__caret" />
        </label>
      </div>
    </header>

    <main class="app3-main" :class="isSearch ? 'is-search' : 'app-main'">
      <RouterView />
    </main>

    <footer class="ft3">
      <div class="ft3__in">
        <p class="ft3__brand">
          <b>{{ config.appName }}</b>
          <span class="bc">{{ config.appSubtitle.toUpperCase() }} v{{ config.appVersion }}</span>
          <span v-if="config.orgName">・{{ t('v3.footer.by', { org: config.orgName }) }}</span>
        </p>
        <i18n-t keypath="footer.notice" tag="p" class="ft3__notice">
          <template #tdx>
            <a :href="config.dataSourceUrl" target="_blank" rel="noopener">{{ config.dataSourceName }}</a>
          </template>
          <template #license>
            <a :href="config.licenseUrl" target="_blank" rel="noopener">{{ config.licenseName }}</a>
          </template>
        </i18n-t>
        <p v-if="config.homepageUrl || config.contactEmail" class="ft3__links">
          <a v-if="config.homepageUrl" :href="config.homepageUrl" target="_blank" rel="noopener">{{ config.appName }}</a>
          <a v-if="config.contactEmail" :href="`mailto:${config.contactEmail}`">{{ config.contactEmail }}</a>
        </p>
      </div>
    </footer>

    <!-- 回到頂端：右下浮動圓鈕（手機在底部導航上方） -->
    <transition name="v3-pop">
      <button v-if="scrolled" type="button" class="v3-fab" :aria-label="t('footer.backToTop')" :title="t('footer.backToTop')" @click="toTop">
        <V3Icon name="chevu" :size="20" />
      </button>
    </transition>

    <!-- 手機底部導航：旅程（首頁）、軌道運輸、公車客運（hasTransport('bus')）、其他 -->
    <nav v-if="isMobile" class="nav3" :aria-label="t('nav.menu')">
      <RouterLink to="/" class="nav3__tb" :class="{ 'is-on': route.name === 'home' && !moreOpen }">
        <V3Icon name="swap" :size="24" /><span>{{ t('nav.journey') }}</span>
      </RouterLink>
      <RouterLink to="/search" class="nav3__tb" :class="{ 'is-on': route.name === 'search' && !moreOpen }">
        <V3Icon name="train" :size="24" /><span>{{ t('nav.search') }}</span>
      </RouterLink>
      <RouterLink v-if="hasTransport('bus')" to="/bus" class="nav3__tb" :class="{ 'is-on': route.name === 'bus' && !moreOpen }">
        <V3Icon name="bus" :size="24" /><span>{{ t('nav.bus') }}</span>
      </RouterLink>
      <button
        type="button"
        class="nav3__tb"
        :class="{ 'is-on': moreOpen || isMoreRoute }"
        :aria-expanded="moreOpen ? 'true' : 'false'"
        @click="moreOpen = !moreOpen"
      >
        <V3Icon name="more" :size="24" /><span>{{ t('v3.nav.more') }}</span>
      </button>
    </nav>

    <V3Sheet v-if="isMobile" v-model="moreOpen" from="bottom" :title="t('v3.nav.more')">
      <div class="v3-more">
        <button
          v-for="m in moreItems"
          :key="m.to"
          type="button"
          class="v3-mi"
          :class="{ 'is-current': route.name === m.name }"
          @click="goMore(m.to)"
        >
          <span class="v3-mi__ic" :class="m.cls"><V3Icon :name="m.icon" :size="20" /></span>
          <span class="v3-mi__t"><b>{{ t(m.labelKey) }}</b><small class="bc">{{ m.en }}</small></span>
          <V3Icon name="chevr" :size="16" class="v3-mi__go" />
        </button>
        <p class="v3-more__foot">
          <b>{{ config.appName }}</b> <span class="bc">{{ config.appSubtitle.toUpperCase() }} v{{ config.appVersion }}</span>
          <template v-if="config.orgName">・{{ t('v3.footer.by', { org: config.orgName }) }}</template>
        </p>
      </div>
    </V3Sheet>

    <!-- AI 助理：可拖動的圓球與聊天室 -->
    <AssistantDock v-if="transports.ai" :info="transports.ai" :mobile="isMobile" />

    <!-- 載入遮罩（下載頁面 chunk、語言包時；train_ui_frame/loading.js 的 trainLoading 控制），整個網站只有這一個 -->
    <train-loading-mask
      :text="t('common.loading')"
      :question="t('common.loadCancelAsk')"
      :ok-label="t('common.confirm')"
      :cancel-label="t('common.cancel')"
      :notice="t('common.loadNetworkHint')"
      :fail-text="t('common.chunkFailed')"
      :retry-label="t('bus.retry')"
      :close-label="t('common.close')"
    />
  </div>
</template>
