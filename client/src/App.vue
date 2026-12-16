<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import LocaleSwitcher from '@/components/LocaleSwitcher.vue'
import { config } from '@/config'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { useIsMobile } from '@/utils/media'

const { t } = useI18n()
const route = useRoute()
const publicInfo = usePublicInfoStore()
const publicStation = usePublicStationStore()
const publicLine = usePublicLineStore()

// 首頁（/）就是軌道運輸的時刻檢索；公車客運是預留的專區；說明在 /about
const navItems = [
  { to: '/search', labelKey: 'nav.search' },
  { to: '/bus', labelKey: 'nav.bus' },
  { to: '/stations', labelKey: 'nav.stations' },
  { to: '/lines', labelKey: 'nav.lines' },
  // tile：手機版選單磚的底色（說明用淡黃色，其他是淡藍色）
  { to: '/about', labelKey: 'nav.home', tile: 'help' },
]

// 手機模式：導覽列與語言切換預設收合，點了才展開（切換路由、按 Esc、點選單外面都會收合）
const navOpen = ref(false)
const headerEl = ref(null)
const navToggleEl = ref(null)

/**
 * 手機模式：標題列與底部列固定，只有中間 .app-scroll 捲動（桌面版仍是整頁捲動）。
 * 捲動容器設了 CSS scroll-behavior: smooth，回到頂端不指定 behavior，交給 CSS 滑順捲動。
 */
const scrollEl = ref(null)

function scrollToTop() {
  scrollEl.value?.scrollTo({ top: 0 })
}

// 用路由名稱判斷換頁：首頁 / 是 /search 的別名，查詢後網址變成 /search?… 不算換頁
watch(
  () => route.name,
  () => {
    navOpen.value = false
    // 換頁直接回到頂端（不要滑動動畫）；桌面版由 router 的 scrollBehavior 處理整頁捲動
    scrollEl.value?.scrollTo({ top: 0, behavior: 'instant' })
  },
)

function onKeydown(e) {
  if (e.key !== 'Escape' || !navOpen.value) return
  navOpen.value = false
  navToggleEl.value?.$el?.focus?.()
}

function onPointerDown(e) {
  if (navOpen.value && headerEl.value && !headerEl.value.contains(e.target)) navOpen.value = false
}

/**
 * 桌面版的回到頂端：左下角浮動區最上面的白底方形按鈕（手機版用底部列的「回到頂端」）。
 * 只有必要時才顯示：整頁往下捲超過半個視窗高
 */
const isMobile = useIsMobile()
const pageScrolled = ref(false)
const showPageTop = computed(() => !isMobile.value && pageScrolled.value)

function onWindowScroll() {
  pageScrolled.value = window.scrollY > window.innerHeight / 2
}

function scrollPageTop() {
  window.scrollTo({ top: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
}

onMounted(() => {
  document.addEventListener('keydown', onKeydown)
  document.addEventListener('pointerdown', onPointerDown)
  window.addEventListener('scroll', onWindowScroll, { passive: true })
  onWindowScroll()
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  document.removeEventListener('pointerdown', onPointerDown)
  window.removeEventListener('scroll', onWindowScroll)
})

// 公共資料只載入一次，之後切路由不再重新請求
onMounted(() => {
  publicInfo.ensureLoaded().catch(() => {})
  publicStation.ensureLoaded().catch(() => {})
  publicLine.ensureLoaded().catch(() => {})
})
</script>

<template>
  <div class="app">
    <header ref="headerEl" class="app-header" :class="{ 'is-open': navOpen }">
      <div class="brand">
        <router-link to="/" class="brand-link">
          {{ config.appName }} <span class="sub">{{ config.appSubtitle }}</span>
        </router-link>
      </div>
      <train-button
        ref="navToggleEl"
        class="nav-toggle"
        size="small"
        round
        icon="menu"
        aria-controls="app-nav app-header-right"
        :aria-expanded="navOpen ? 'true' : 'false'"
        @click="navOpen = !navOpen"
      >
        {{ navOpen ? t('nav.close') : t('nav.menu') }}
      </train-button>
      <!--
        桌面版 .nav-panel 是 display: contents，選單與語言切換照舊直接排在標題列裡；
        手機版展開時它是墨綠底的選單區塊，選單項目排成一排兩個的磚，語言切換在最下面
      -->
      <div class="nav-panel">
        <train-menu id="app-nav" class="app-nav">
          <train-menu-item
            v-for="item in navItems"
            :key="item.to"
            :to="item.to"
            :class="item.tile ? `nav-tile--${item.tile}` : null"
          >
            {{ t(item.labelKey) }}
          </train-menu-item>
        </train-menu>
        <div id="app-header-right" class="header-right">
          <LocaleSwitcher />
        </div>
      </div>
    </header>

    <div ref="scrollEl" class="app-scroll">
      <main class="app-main">
        <RouterView />
      </main>

      <footer class="app-footer">
        <i18n-t keypath="footer.notice" tag="p">
          <template #tdx>
            <train-link :href="config.dataSourceUrl" target="_blank">{{ config.dataSourceName }}</train-link>
          </template>
          <template #license>
            <train-link :href="config.licenseUrl" target="_blank">{{ config.licenseName }}</train-link>
          </template>
        </i18n-t>
        <p class="meta">
          <train-link v-if="config.homepageUrl" :href="config.homepageUrl" target="_blank">{{ config.appName }}</train-link>
          <span v-else>{{ config.appName }}</span>
          <span v-if="config.orgName">・{{ config.orgName }}</span>
          <span>・{{ config.appSubtitle }}</span>
          <span>・v{{ config.appVersion }}</span>
          <span v-if="config.contactEmail">
            ・<train-link :href="`mailto:${config.contactEmail}`">{{ config.contactEmail }}</train-link>
          </span>
        </p>
      </footer>
    </div>

    <!--
      必要時才出現的小按鈕（例如查詢頁的回到路由圖表）放的位置，各頁用 <Teleport defer> 放進來：
      桌面版是左下角浮動區 #float-dock（最上面是桌面版的回到頂端；按鈕用 data-tip 顯示右側提示）；
      手機版不浮動，放在底部列「回到頂端」左邊的 #bottom-dock
    -->
    <div id="float-dock" class="float-dock">
      <!-- 桌面版回到頂端：排在最上面，頁面放進來的按鈕接在下面 -->
      <transition name="float-pop">
        <button
          v-if="showPageTop"
          type="button"
          class="float-btn float-btn--light"
          :aria-label="t('footer.backToTop')"
          :data-tip="t('footer.backToTop')"
          @click="scrollPageTop"
        >
          <train-icon name="caret-up" :size="18" />
        </button>
      </transition>
    </div>

    <!-- 手機模式才顯示：固定在最下方的底部列，回到頂端 -->
    <div class="app-bottom-bar">
      <span class="back-to-top-wrap">
        <span id="bottom-dock" class="bottom-dock"></span>
        <train-button size="small" round icon="caret-up" class="back-to-top" @click="scrollToTop">
          {{ t('footer.backToTop') }}
        </train-button>
      </span>
    </div>
  </div>
</template>
