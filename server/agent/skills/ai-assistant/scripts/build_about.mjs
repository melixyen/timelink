#!/usr/bin/env node
/**
 * 產生 AI 助理讀的網站說明 server/libs/txapi/ai/prompt/about.md：
 * 內容就是前端「說明」頁（client/language/zh-TW.json 的 about.*），避免同一份說明維護兩次；
 * 最後附上按鈕與分頁名稱在各語言介面上的字（BUTTONS），外文問操作時 LLM 才說得出畫面上真正的字。
 *   node server/agent/skills/ai-assistant/scripts/build_about.mjs          寫入
 *   node server/agent/skills/ai-assistant/scripts/build_about.mjs --check  只比對，不同時結束碼 1（client 的 npm test 也會比對）
 */
import { readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const ROOT = new URL('../../../../../', import.meta.url)
const SRC = new URL('client/language/zh-TW.json', ROOT)
export const OUT = new URL('server/libs/txapi/ai/prompt/about.md', ROOT)

/** 會教用戶按的按鈕、分頁、欄位（語言檔的 key） */
const BUTTONS = [
  'nav.journey', 'nav.search', 'nav.bus', 'nav.stations', 'nav.lines', 'nav.home', 'nav.pref', 'v3.nav.more',
  'trip.from', 'trip.to', 'search.button', 'v3.form.again', 'v3.band.edit', 'v3.band.filter', 'v3.form.advanced', 'search.setNow',
  'diagram.sort.default', 'diagram.sort.Fastest', 'diagram.sort.ShortestTime', 'diagram.sort.FewestTransfers', 'diagram.sort.Cheapest',
  'diagram.title', 'route.title', 'v3.saved.fav', 'v3.saved.recent', 'trip.trunk', 'search.extra.noHighSpeed', 'search.extra.noExpress', 'search.extra.noCoach',
  'trip.radius', 'trip.max', 'search.mode.research', 'lines.title', 'station.map', 'station.byBus', 'bus.tool.map', 'bus.od.here',
  'bus.mode.route', 'bus.mode.stop', 'bus.mode.od', 'bus.tool.fare', 'bus.tool.timetable', 'pref.save', 'ai.plan.open', 'ai.loc.get',
]
const BUTTON_LANGS = ['en', 'ja', 'ko', 'es', 'vi', 'id', 'th']

function buttonNames(zh) {
  const langs = BUTTON_LANGS.map((l) => [l, JSON.parse(readFileSync(new URL(`client/language/${l}.json`, ROOT), 'utf8'))])
  const rows = BUTTONS.map((k) => {
    if (!zh[k] || langs.some(([, m]) => !m[k])) throw new Error(`語言檔沒有 ${k}`)
    return `- ${zh[k]}：${langs.map(([l, m]) => `${l} ${m[k]}`).join('｜')}`
  })
  return ['# 按鈕名稱對照（各語言介面上實際顯示的字）', ...rows]
}

/** 由說明頁的字串組出 about.md；{數字} 這類由畫面帶入的值不寫死，改成不含數值的說法 */
export function buildAbout() {
  const msg = JSON.parse(readFileSync(SRC, 'utf8'))
  const out = ['# 使用說明頁的內容（說明 → 各節；section 代號寫在括號裡）', msg['about.lead'], '']
  for (const key of Object.keys(msg)) {
    const sec = /^about\.sec\.(\w+)$/.exec(key)
    if (!sec) continue
    out.push(`## ${msg[key]}（${sec[1]}）`)
    for (const k of Object.keys(msg)) {
      const item = new RegExp(`^about\\.${sec[1]}\\.(\\w+)\\.t$`).exec(k)
      // API 說明是給開發者看的，助理不必知道
      if (!item || item[1] === 'api') continue
      out.push(`- ${msg[k]}：${plain(msg[`about.${sec[1]}.${item[1]}.b`])}`)
    }
    out.push('')
  }
  out.push(...buttonNames(msg))
  return `${out.join('\n').trim()}\n`
}
const FILL = {
  '最長 {hours} 小時': '有長度上限',
  '最多勾選 {max} 條': '可以勾選多條',
  '，共 {count} 種': '',
  '，共 {stations} 個車站、{lines} 條路線': '',
  '{tdx}': 'TDX 運輸資料流通服務平台',
  '{license}': '政府資料開放授權條款',
}
function plain(text) {
  let s = text
  for (const [a, b] of Object.entries(FILL)) s = s.replaceAll(a, b)
  if (/\{\w+\}/.test(s)) throw new Error(`about 的字串有沒處理的變數：${s}`)
  return s
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const text = buildAbout()
  if (process.argv.includes('--check')) {
    const same = readFileSync(OUT, 'utf8') === text
    console.log(same ? 'about.md 是最新的' : 'about.md 和說明頁不同，請重新產生')
    process.exit(same ? 0 : 1)
  }
  writeFileSync(OUT, text)
  console.log(`已寫入 ${fileURLToPath(OUT)}（${[...text].length} 字）`)
}
