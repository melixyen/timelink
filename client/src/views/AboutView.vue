<script setup>
/**
 * 使用說明（/about）：依主題分節，左側（手機在上方）目錄，上方可用關鍵字搜尋說明。
 *   - 每一項說明＝標題＋內文（i18n 的 about.* 字串），搜尋比對標題、內文與節名，符合的字會標出來
 *   - 目錄點了捲到那一節，網址帶 ?s=<節> 可直接分享到那一節（hash 路由，不能用 #錨點）
 *   - 數字（時段上限、可勾的路由數、車站與路線數、語言數）由設定與資料帶入，不寫死在文字裡
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { config } from '@/config'
import { SUPPORTED_LOCALES } from '@/i18n'
import { usePublicStationStore } from '@/stores/publicStation'
import { usePublicLineStore } from '@/stores/publicLine'
import { hasTransport, useTransportStore } from '@/stores/transports'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const stationStore = usePublicStationStore()
const lineStore = usePublicLineStore()
const transports = useTransportStore()

onMounted(() => {
  stationStore.ensureLoaded().catch(() => {})
  lineStore.ensureLoaded().catch(() => {})
})

const bus = hasTransport('bus')
/** 各節與說明項目（key 對應 i18n：節名 about.sec.<節>，項目 about.<節>.<項>.t／.b）；沒開放的功能（公車客運、AI 助理）不列 */
const SECTIONS = [
  { id: 'start', icon: 'search', items: ['s1', 's2', 's3'], steps: true },
  { id: 'form', icon: 'route', items: ['station', 'time', 'week', 'by', 'extra', ...(bus ? ['use'] : [])] },
  { id: 'mode', icon: 'clock', items: ['traveler', 'research'] },
  { id: 'result', icon: 'check', items: ['card', 'diagram', 'stops', 'day', 'sort', 'fare', 'filter', 'shift', 'base'] },
  { id: 'trip', icon: 'route', items: ['page', 'detail', ...(bus ? ['trunk'] : []), ...(transports.ai ? ['ai', 'plans'] : [])] },
  { id: 'advanced', icon: 'filter', items: ['picker', 'share', 'lang', 'pages'] },
  { id: 'data', icon: 'info', items: ['coverage', ...(bus ? ['bus'] : []), 'source', 'api'] },
]

/** 內文帶入的數字 */
const params = computed(() => ({
  hours: config.maxRangeHours,
  max: config.maxPickedRoutes,
  count: SUPPORTED_LOCALES.length,
  stations: stationStore.stations.length || '—',
  lines: lineStore.lines.length || '—',
  tdx: config.dataSourceName,
  license: config.licenseName,
}))

const apiPaths = ['/txapi/app_trip/journeys', '/txapi/public_station/list', '/txapi/public_line/list']

const sections = computed(() =>
  SECTIONS.map((sec) => ({
    ...sec,
    title: t(`about.sec.${sec.id}`),
    items: sec.items.map((k, i) => ({
      key: k,
      no: i + 1,
      title: t(`about.${sec.id}.${k}.t`),
      body: t(`about.${sec.id}.${k}.b`, params.value),
    })),
  })),
)

// ---- 關鍵字搜尋 ----
const keyword = ref('')
const q = computed(() => keyword.value.trim().toLowerCase())

const shown = computed(() => {
  if (!q.value) return sections.value
  return sections.value
    .map((sec) => {
      const secHit = sec.title.toLowerCase().includes(q.value)
      const items = sec.items.filter(
        (it) => secHit || it.title.toLowerCase().includes(q.value) || it.body.toLowerCase().includes(q.value),
      )
      return { ...sec, items }
    })
    .filter((sec) => sec.items.length)
})
const hitCount = computed(() => shown.value.reduce((n, sec) => n + sec.items.length, 0))

/** 文字切成一般／符合關鍵字的片段（不用 v-html） */
function parts(text) {
  if (!q.value) return [{ text, hit: false }]
  const out = []
  const lower = text.toLowerCase()
  let i = 0
  while (i < text.length) {
    const j = lower.indexOf(q.value, i)
    if (j < 0) {
      out.push({ text: text.slice(i), hit: false })
      break
    }
    if (j > i) out.push({ text: text.slice(i, j), hit: false })
    out.push({ text: text.slice(j, j + q.value.length), hit: true })
    i = j + q.value.length
  }
  return out
}

// ---- 目錄：點了捲到那一節；捲動時標出目前所在的節 ----
const active = ref(route.query.s ? String(route.query.s) : 'start')
const sectionEls = {}
let observer = null
function setSectionEl(id, el) {
  if (!el) {
    delete sectionEls[id]
    return
  }
  // 搜尋後清空關鍵字，各節重新建立：新的元素也要交給觀察器
  if (sectionEls[id] !== el) observer?.observe(el)
  sectionEls[id] = el
}

function goSection(id, smooth = true) {
  active.value = id
  router.replace({ query: { ...route.query, s: id } })
  sectionEls[id]?.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' })
}

onMounted(async () => {
  // 帶 ?s= 進來：等路由與畫面都就緒（App 換頁會先回到頂端）再捲到那一節
  await router.isReady()
  await nextTick()
  const s = route.query.s && String(route.query.s)
  if (s && sectionEls[s]) requestAnimationFrame(() => sectionEls[s]?.scrollIntoView({ block: 'start' }))
  if (typeof IntersectionObserver === 'undefined') return
  observer = new IntersectionObserver(
    (entries) => {
      const top = entries.filter((e) => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0]
      if (top) active.value = top.target.dataset.sec
    },
    { rootMargin: '-80px 0px -60% 0px' },
  )
  Object.values(sectionEls).forEach((el) => observer.observe(el))
})
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div class="page about-page">
    <header class="about-head">
      <div class="about-head__text">
        <h1>{{ t('about.title') }}</h1>
        <p>{{ t('about.lead') }}</p>
      </div>
      <div class="about-head__tools">
        <train-input
          v-model="keyword"
          type="search"
          prefix-icon="search"
          clearable
          class="about-search"
          :placeholder="t('about.search.placeholder')"
          :aria-label="t('about.search.placeholder')"
        />
        <train-button type="primary" round icon="search" to="/">{{ t('about.go') }}</train-button>
      </div>
      <p v-if="q" class="about-head__count" role="status">
        {{ hitCount ? t('about.search.result', { count: hitCount }) : t('about.search.empty', { q: keyword.trim() }) }}
      </p>
    </header>

    <div class="about-layout">
      <nav v-if="!q" class="about-toc" :aria-label="t('about.toc')">
        <div class="about-toc__title">{{ t('about.toc') }}</div>
        <button
          v-for="sec in sections"
          :key="sec.id"
          type="button"
          class="about-toc__item"
          :class="{ 'is-active': active === sec.id }"
          :aria-current="active === sec.id ? 'true' : undefined"
          @click="goSection(sec.id)"
        >
          <train-icon :name="sec.icon" size="16" />{{ sec.title }}
        </button>
      </nav>

      <div class="about-body">
        <section
          v-for="sec in shown"
          :key="sec.id"
          :ref="(el) => setSectionEl(sec.id, el)"
          :data-sec="sec.id"
          class="about-sec"
        >
          <h2 class="about-sec__title">
            <span class="about-sec__icon"><train-icon :name="sec.icon" size="18" /></span>
            <span><template v-for="(p, i) in parts(sec.title)" :key="i"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          </h2>

          <ol v-if="sec.steps" class="about-steps">
            <li v-for="it in sec.items" :key="it.key">
              <span class="about-steps__no" aria-hidden="true">{{ it.no }}</span>
              <div>
                <h3><template v-for="(p, i) in parts(it.title)" :key="i"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></h3>
                <p><template v-for="(p, i) in parts(it.body)" :key="i"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></p>
              </div>
            </li>
          </ol>

          <dl v-else class="about-items">
            <div v-for="it in sec.items" :key="it.key" class="about-item">
              <dt><template v-for="(p, i) in parts(it.title)" :key="i"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></dt>
              <dd>
                <p><template v-for="(p, i) in parts(it.body)" :key="i"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></p>
                <p v-if="it.key === 'source'" class="about-links">
                  <train-link :href="config.dataSourceUrl" target="_blank">{{ config.dataSourceName }}</train-link>
                  <train-link :href="config.licenseUrl" target="_blank">{{ config.licenseName }}</train-link>
                </p>
                <p v-if="it.key === 'api'" class="about-links">
                  <code v-for="path in apiPaths" :key="path">{{ config.apiBaseUrl }}{{ path }}</code>
                </p>
                <p v-if="it.key === 'page'" class="about-links">
                  <train-button size="small" round to="/">{{ t('nav.journey') }}</train-button>
                </p>
                <p v-if="it.key === 'pages'" class="about-links">
                  <train-button size="small" round to="/stations">{{ t('nav.stations') }}</train-button>
                  <train-button size="small" round to="/lines">{{ t('nav.lines') }}</train-button>
                </p>
              </dd>
            </div>
          </dl>
        </section>

        <train-empty v-if="q && !hitCount" icon="search" :description="t('about.search.empty', { q: keyword.trim() })" />
      </div>
    </div>
  </div>
</template>
