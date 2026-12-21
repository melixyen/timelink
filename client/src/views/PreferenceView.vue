<script setup>
/**
 * 偏好設定（#/preference）：桌機在標題列「說明」右邊的「偏好」，手機在「其他」選單。
 *   - 分類與 stores/userPreference.js 的第一層對應：通用（common）、軌道運輸（railway）、公車客運（bus，公車沒開放時不顯示）
 *   - 桌機：左邊一排上下排放分類，右邊是該分類的設定項目；手機：分類改成上方一列分頁，設定項目在下面
 *   - 改的是草稿；按「儲存」才寫進 store（連動寫回 localStorage）並生效，然後回到前一個路由頁；「取消」不存直接回去
 *   - 網址 ?c=<分類> 記住目前分類（replace，不進 history）；沒帶時選第一個有設定項目的分類
 */
import { computed, reactive } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import V3Icon from '@/components/V3Icon.vue'
import { useUserPreference } from '@/stores/userPreference'
import { hasTransport } from '@/stores/transports'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const pref = useUserPreference()

/** 各分類的設定項目（key 對應 store 第二層；label／desc 是 i18n key） */
const CATEGORIES = [
  { id: 'common', icon: 'sliders', labelKey: 'pref.cat.common', items: [] },
  { id: 'railway', icon: 'train', labelKey: 'pref.cat.railway', items: [] },
  {
    id: 'bus',
    icon: 'bus',
    labelKey: 'pref.cat.bus',
    transport: 'bus',
    items: [{ key: 'showPlates', type: 'checkbox', labelKey: 'pref.bus.showPlates', descKey: 'pref.bus.showPlatesDesc' }],
  },
]
const cats = computed(() => CATEGORIES.filter((c) => !c.transport || hasTransport(c.transport)))
const cur = computed(() => {
  const want = String(route.query.c || '')
  return cats.value.find((c) => c.id === want) || cats.value.find((c) => c.items.length) || cats.value[0]
})
function pickCat(id) {
  router.replace({ path: route.path, query: { ...route.query, c: id } })
}

// 草稿：進頁面時複製目前的偏好，儲存才套用
const draft = reactive(pref.snapshot())

function goBack() {
  if (window.history.state?.back) router.back()
  else router.push('/')
}
function save() {
  pref.apply(draft)
  goBack()
}
</script>

<template>
  <div class="page pref-page">
    <header class="pref-head">
      <h1 class="pref-head__title">{{ t('pref.title') }}</h1>
      <p class="pref-head__desc">{{ t('pref.desc') }}</p>
    </header>

    <div class="pref-layout">
      <nav class="pref-cats" role="tablist" :aria-label="t('pref.title')">
        <button
          v-for="c in cats"
          :key="c.id"
          type="button"
          role="tab"
          class="pref-cat"
          :class="{ 'is-on': cur && c.id === cur.id }"
          :aria-selected="cur && c.id === cur.id ? 'true' : 'false'"
          @click="pickCat(c.id)"
        >
          <V3Icon :name="c.icon" :size="18" />
          <span>{{ t(c.labelKey) }}</span>
        </button>
      </nav>

      <section v-if="cur" class="pref-body" role="tabpanel">
        <h2 class="pref-body__title">{{ t(cur.labelKey) }}</h2>
        <p v-if="!cur.items.length" class="pref-empty">{{ t('pref.empty') }}</p>
        <ul v-else class="pref-items">
          <li v-for="it in cur.items" :key="it.key">
            <label v-if="it.type === 'checkbox'" class="pref-check">
              <input v-model="draft[cur.id][it.key]" type="checkbox" />
              <span class="pref-check__text">
                <b>{{ t(it.labelKey) }}</b>
                <small v-if="it.descKey">{{ t(it.descKey) }}</small>
              </span>
            </label>
          </li>
        </ul>

        <div class="pref-actions">
          <button type="button" class="pref-btn" @click="goBack">{{ t('pref.cancel') }}</button>
          <button type="button" class="pref-btn is-primary" @click="save">{{ t('pref.save') }}</button>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.pref-page {
  max-width: 880px;
  margin: 0 auto;
}
.pref-head__title {
  margin: 0;
  font-size: 22px;
  color: var(--v3-text);
}
.pref-head__desc {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--v3-text-3);
}
/* 桌機：左邊分類一排上下排放，右邊設定項目 */
.pref-layout {
  display: grid;
  grid-template-columns: 200px minmax(0, 1fr);
  gap: 18px;
  align-items: start;
}
.pref-cats {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 8px;
  background: #fff;
  border: 1px solid var(--v3-line-3);
  border-radius: 12px;
}
.pref-cat {
  appearance: none;
  border: 0;
  font: inherit;
  font-size: 15px;
  font-weight: 700;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 9px;
  background: transparent;
  color: var(--v3-text-2);
  text-align: left;
  cursor: pointer;
}
.pref-cat:hover {
  background: #f2f6fc;
}
.pref-cat.is-on {
  background: var(--v3-blue-dk);
  color: #fff;
}
.pref-cat:focus-visible,
.pref-btn:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.pref-body {
  display: grid;
  gap: 14px;
  padding: 18px 20px;
  background: #fff;
  border: 1px solid var(--v3-line-3);
  border-radius: 12px;
}
.pref-body__title {
  margin: 0;
  font-size: 17px;
  color: var(--v3-text);
}
.pref-empty {
  margin: 0;
  font-size: 14px;
  color: var(--v3-text-3);
}
.pref-items {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 10px;
}
.pref-check {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 12px 14px;
  border: 1.5px solid var(--v3-line);
  border-radius: 10px;
  cursor: pointer;
}
.pref-check:has(input:checked) {
  border-color: var(--v3-blue-dk);
  background: #eef4fd;
}
.pref-check input {
  flex: none;
  width: 20px;
  height: 20px;
  margin: 1px 0 0;
  accent-color: var(--v3-blue-dk);
}
.pref-check__text {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.pref-check__text b {
  font-size: 15px;
  color: var(--v3-text);
}
.pref-check__text small {
  font-size: 12.5px;
  line-height: 1.5;
  color: var(--v3-text-3);
}
.pref-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding-top: 4px;
}
.pref-btn {
  appearance: none;
  font: inherit;
  font-size: 15px;
  font-weight: 700;
  min-width: 96px;
  padding: 9px 18px;
  border-radius: 10px;
  border: 1.5px solid var(--v3-line);
  background: #fff;
  color: var(--v3-text-2);
  cursor: pointer;
}
.pref-btn.is-primary {
  border-color: var(--v3-blue-dk);
  background: var(--v3-blue-dk);
  color: #fff;
}

/* 手機：分類改成上方一列分頁（左右滑），設定項目在下面，按鈕撐滿 */
@media (max-width: 1023px) {
  .pref-layout {
    grid-template-columns: minmax(0, 1fr);
    gap: 10px;
  }
  .pref-cats {
    flex-direction: row;
    overflow-x: auto;
    padding: 4px;
  }
  .pref-cat {
    flex: 1 0 auto;
    justify-content: center;
    font-size: 14px;
    padding: 9px 12px;
    white-space: nowrap;
  }
  .pref-body {
    padding: 14px;
  }
  .pref-body__title {
    display: none; /* 上方分頁已標示分類 */
  }
  .pref-actions {
    display: grid;
    grid-template-columns: 1fr 2fr;
  }
  .pref-btn {
    min-height: 46px;
  }
}
</style>
