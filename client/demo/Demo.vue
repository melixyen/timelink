<script setup>
/**
 * 直式路徑元件 demo：同一個 RouteColumns／RouteStrip，換不同的路由代碼看外型怎麼變。
 * 站名、路線色是 demo 用的小對照表（查詢頁是從查詢結果與路線資料取得）
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import RouteColumns from '@/components/RouteColumns.vue'
import { parseRouteCode } from '@/utils/routeCode'

const { locale } = useI18n()

const NAMES = {
  'TRA-0900': { zh: '基隆', en: 'Keelung', ja: '基隆' },
  'TRA-0950': { zh: '五堵', en: 'Wudu', ja: '五堵' },
  'TRA-1000': { zh: '臺北', en: 'Taipei', ja: '台北' },
  'TRA-3300': { zh: '臺中', en: 'Taichung', ja: '台中' },
  'THSR-1000': { zh: '高鐵臺北', en: 'THSR Taipei', ja: '高鉄台北' },
  'THSR-1040': { zh: '高鐵臺中', en: 'THSR Taichung', ja: '高鉄台中' },
  'TRTC-BL12': { zh: '台北車站', en: 'Taipei Main Station', ja: '台北駅' },
  'TRTC-BL15': { zh: '忠孝復興', en: 'Zhongxiao Fuxing', ja: '忠孝復興' },
  'TRTC-BR22': { zh: '東湖', en: 'Donghu', ja: '東湖' },
  'TRTC-BR24': { zh: '南港展覽館', en: 'Taipei Nangang Exhibition Center', ja: '南港展覧館' },
  'TRTC-R10': { zh: '台北車站', en: 'Taipei Main Station', ja: '台北駅' },
  'TRTC-R07': { zh: '東門', en: 'Dongmen', ja: '東門' },
  'TYMC-A1': { zh: '台北車站', en: 'Taipei Main Station', ja: '台北駅' },
  'TYMC-A12': { zh: '機場第一航廈', en: 'Airport Terminal 1', ja: '空港第一ターミナル' },
}
const COLORS = {
  'TRTC-BL': '#0070bd',
  'TRTC-BR': '#c48c31',
  'TRTC-R': '#e3002c',
  'TYMC-A': '#8246af',
}
const LINE_NAMES = {
  'TRTC-BL': { zh: '板南線', en: 'Bannan Line', ja: '板南線', ko: '반난선' },
  'TRTC-BR': { zh: '文湖線', en: 'Wenhu Line', ja: '文湖線', ko: '원후선' },
  'TRTC-R': { zh: '淡水信義線', en: 'Tamsui-Xinyi Line', ja: '淡水信義線', ko: '단수이신이선' },
  'TYMC-A': { zh: '桃園機場捷運', en: 'Taoyuan Airport MRT', ja: '桃園空港MRT', ko: '타오위안 공항 MRT' },
}

const lang = computed(() => (locale.value.startsWith('zh') ? 'zh' : locale.value === 'ja' ? 'ja' : locale.value === 'ko-KR' ? 'ko' : 'en'))
const stationName = (code) => NAMES[code]?.[lang.value] || NAMES[code]?.en || ''
const lineColor = (code) => COLORS[code] || ''
const lineName = (code) => LINE_NAMES[code]?.[lang.value] || ''

// 捷運路線的標法：badge（只有代號）、side（代號＋繞著線段轉的路線名稱）
const VARIANTS = [
  { value: 'side', label: '代號＋旋轉名稱' },
  { value: 'badge', label: '只有代號' },
]
const variant = ref('side')

const SAMPLES = [
  'TRA-0950.TRA.local.TRA-1000.TRA.express.TRA-3300',
  'TRA-1000.TRA.TRA-3300',
  'TRA-1000.walk-5.THSR-1000.THSR.THSR-1040',
  'TRA-0900.TRA-WL.TRA-1000.walk.TRTC-BL12.TRTC-BL.TRTC-BL15.TRTC-BR.TRTC-BR22',
  'TRTC-BL12.TRTC-BL.TRTC-BL15.TRTC-BR.TRTC-BR24',
  'TRA-0950.TRA.local.TRA-1000.walk-4.TRTC-R10.TRTC-R.TRTC-R07',
  'TRA-1000.walk-3.TYMC-A1.TYMC-A.TYMC-A12',
]
// 並排比較用：捷運名稱有長有短
const COMPARE = [SAMPLES[3], SAMPLES[5], SAMPLES[6]].map((code) => ({ key: code, code }))
const BAD = ['TRA-1000.TRA.express', 'TRA-1000..TRA-3300', '臺北.TRA.TRA-3300', 'TRA-1000.local.TRA-3300']

// 1. 查詢結果的路徑頁籤：勾選與「只看最快 n 條」（demo 依清單順序當作快慢）
const resultRoutes = SAMPLES.map((code) => ({ key: code, code }))
const hidden = ref(new Set())
function toggle(key) {
  const next = new Set(hidden.value)
  next.has(key) ? next.delete(key) : next.add(key)
  hidden.value = next
}
function fastest(n) {
  hidden.value = new Set(resultRoutes.slice(n).map((r) => r.key))
}

// 2. 自己輸入路由代碼：一行一條
const input = ref([SAMPLES[0], SAMPLES[3], BAD[0]].join('\n'))
const typed = computed(() =>
  input.value
    .split('\n')
    .map((s) => s.trim())
    .filter(Boolean)
    .map((code, i) => ({ key: `${i}:${code}`, code, parsed: parseRouteCode(code) })),
)
const noneHidden = new Set()

const badRoutes = BAD.map((code) => ({ key: code, code }))

const LOCALES = [
  { code: 'zh-TW', label: '中文' },
  { code: 'ja', label: '日本語' },
  { code: 'en', label: 'English' },
  { code: 'ko-KR', label: '한국어' },
]
</script>

<template>
  <main class="strip-demo">
    <header class="strip-demo__head">
      <h1>直式路徑元件 demo</h1>
      <div class="strip-demo__lang">
        <button
          v-for="l in LOCALES"
          :key="l.code"
          type="button"
          :class="{ 'is-on': locale === l.code }"
          @click="locale = l.code"
        >{{ l.label }}</button>
      </div>
      <div class="strip-demo__lang strip-demo__variant">
        <button
          v-for="v in VARIANTS"
          :key="v.value"
          type="button"
          :class="{ 'is-on': variant === v.value }"
          @click="variant = v.value"
        >{{ v.label }}</button>
      </div>
      <p>
        每欄只靠一條路由代碼畫出來，換代碼外型就跟著變。只有代號時欄寬 56px，加路線名稱時 64px（和路由圖表一樣）；超出畫面左右捲動。
        捷運路線名稱繞著路線線段轉，轉到背後看不見；名稱短就重複排滿一圈，外語長名稱先縮字（14→11px）再壓緊字距。
        只在捲到看得到、分頁在前景時才轉，滑鼠停在欄上也會暫停。系統設定「減少動態效果」時不轉，改成靜態文字。臺鐵、高鐵不受影響。
        站名與路線色在這頁用小對照表，正式頁面從查詢結果取得。
      </p>
    </header>

    <div class="strip-demo__grid">
      <section class="strip-demo__card">
        <h2>1. 查詢結果的「路徑」頁籤</h2>
        <p class="strip-demo__note">整欄都可以點來勾選或勾掉；路徑多於 4 條時上方有「只看最快 1～3 條」。</p>
        <div class="result-overview strip-demo__box">
          <RouteColumns
            :routes="resultRoutes"
            :hidden="hidden"
            :station-name="stationName"
            :line-color="lineColor"
            :line-name="lineName"
            :variant="variant"
            @toggle="toggle"
            @fastest="fastest"
          />
        </div>
      </section>

      <section class="strip-demo__card">
        <h2>2. 自己輸入路由代碼</h2>
        <p class="strip-demo__note">一行一條。沒在對照表裡的車站直接顯示代碼。</p>
        <textarea v-model="input" class="strip-demo__input" rows="4" spellcheck="false" />
        <div class="strip-demo__box">
          <RouteColumns
            :routes="typed"
            :hidden="noneHidden"
            :quick="false"
            :station-name="stationName"
            :line-color="lineColor"
            :line-name="lineName"
            :variant="variant"
          />
        </div>
        <ul class="strip-demo__codes">
          <li v-for="r in typed" :key="r.key" :class="{ bad: !r.parsed.ok }">
            <code>{{ r.code }}</code>
            <span v-if="r.parsed.ok">{{ r.parsed.legs.length }} 段</span>
            <span v-else>第 {{ r.parsed.error.index || '?' }} 個元素錯（{{ r.parsed.error.key }}）</span>
          </li>
        </ul>
      </section>

      <section class="strip-demo__card">
        <h2>3. 會轉的與靜態的</h2>
        <p class="strip-demo__note">同三條路徑。右邊是系統設定「減少動態效果」時看到的樣子。換語言看長名稱怎麼收。</p>
        <div class="strip-demo__pair">
          <div>
            <h3>會轉</h3>
            <RouteColumns :routes="COMPARE" :hidden="noneHidden" :quick="false" :station-name="stationName" :line-color="lineColor" :line-name="lineName" variant="side" />
          </div>
          <div>
            <h3>靜態</h3>
            <RouteColumns :routes="COMPARE" :hidden="noneHidden" :quick="false" :station-name="stationName" :line-color="lineColor" :line-name="lineName" variant="side" motion="static" />
          </div>
        </div>
      </section>

      <section class="strip-demo__card">
        <h2>4. 代碼錯誤時</h2>
        <p class="strip-demo__note">同寬的紅色虛線欄，滑鼠移上去看第幾個元素錯。</p>
        <div class="strip-demo__box">
          <RouteColumns :routes="badRoutes" :hidden="noneHidden" :quick="false" />
        </div>
        <ul class="strip-demo__codes">
          <li v-for="c in BAD" :key="c" class="bad"><code>{{ c }}</code></li>
        </ul>
      </section>
    </div>
  </main>
</template>

<style>
body {
  margin: 0;
  background: var(--train-ui-fill-color-light, #f4f6f9);
  font-family: var(--train-ui-font-family, system-ui, sans-serif);
  color: var(--train-ui-text-color-primary, #1f2d3d);
}
.strip-demo {
  max-width: 1200px;
  margin: 0 auto;
  padding: 12px 10px 32px;
}
.strip-demo__head h1 {
  margin: 4px 0 8px;
  font-size: 20px;
}
.strip-demo__head p {
  margin: 8px 0 12px;
  font-size: 14px;
  line-height: 1.6;
  color: var(--train-ui-text-color-regular, #4a5868);
}
.strip-demo__lang {
  display: flex;
  gap: 6px;
}
.strip-demo__lang button {
  padding: 4px 12px;
  border: 1px solid var(--train-ui-border-color, #ccd3dc);
  border-radius: 14px;
  background: #fff;
  font: inherit;
  font-size: 13px;
  cursor: pointer;
}
.strip-demo__lang button.is-on {
  border-color: var(--train-ui-color-primary, #1e88c7);
  background: var(--train-ui-color-primary, #1e88c7);
  color: #fff;
}
.strip-demo__variant {
  margin-top: 8px;
  flex-wrap: wrap;
}
.strip-demo__pair {
  display: grid;
  gap: 4px;
}
.strip-demo__pair h3 {
  margin: 4px 12px;
  font-size: 13px;
  color: var(--train-ui-text-color-secondary, #6b7a90);
}
.strip-demo__grid {
  display: grid;
  gap: 12px;
}
.strip-demo__card {
  min-width: 0;
  padding: 12px 0 8px;
  border-radius: 10px;
  background: #fff;
}
.strip-demo__card h2 {
  margin: 0 12px 4px;
  font-size: 16px;
}
.strip-demo__note {
  margin: 0 12px 10px;
  font-size: 13px;
  color: var(--train-ui-text-color-secondary, #6b7a90);
}
.strip-demo__box {
  min-width: 0;
}
.strip-demo__input {
  display: block;
  box-sizing: border-box;
  width: calc(100% - 24px);
  margin: 0 12px 10px;
  padding: 8px;
  border: 1px solid var(--train-ui-border-color, #ccd3dc);
  border-radius: 6px;
  font-family: var(--train-ui-font-family-mono, monospace);
  font-size: 13px;
}
.strip-demo__codes {
  margin: 4px 12px 0;
  padding: 0;
  list-style: none;
  font-size: 12px;
}
.strip-demo__codes li {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  padding: 3px 0;
  border-top: 1px dashed var(--train-ui-border-color-lighter, #e4e8ee);
}
.strip-demo__codes code {
  word-break: break-all;
}
.strip-demo__codes li.bad {
  color: var(--train-ui-color-danger, #d64545);
}
@media (min-width: 900px) {
  .strip-demo {
    padding: 20px 20px 40px;
  }
  .strip-demo__grid {
    grid-template-columns: 1fr 1fr;
  }
  .strip-demo__card:first-child {
    grid-column: 1 / -1;
  }
  .strip-demo__pair {
    grid-template-columns: 1fr 1fr;
  }
}
</style>
