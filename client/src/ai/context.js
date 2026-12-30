/**
 * 直接連聊天機器人服務時，由前端組的內容：情境（時間、日期對照、畫面狀態、前面的對話、回話語言）與回應的整理。
 * 和後端 server/libs/txapi/ai/ai.php 的 aiContextText、aiLangText、aiLangOf、aiScriptOf、aiText、aiReply 一字不差，改一邊要改另一邊
 *（後端那一份給 AI_CHAT_DIRECT=false 由本站轉發時用）。純函式，不依賴瀏覽器。
 */

/** 目前畫面狀態只收這些欄位（值一律當文字） */
export const STATE_KEYS = ['page', 'rail_from', 'rail_to', 'rail_date', 'rail_time', 'rail_end', 'rail_by', 'rail_mode',
  'rail_no_express', 'rail_no_hsr', 'rail_no_coach', 'rail_coach', 'bus_query', 'bus_from', 'bus_to', 'bus_route', 'position']
const STATE_TEXT_MAX = 60
const ROWS_MAX = 8 // 查詢結果、方案卡片最多帶幾列
const ROW_TEXT_MAX = 160
const HISTORY_TEXT_MAX = 400
export const STEPS_MAX = 4 // 一次回答最多幾個操作指令
/** 回話語言的參考值（判斷順序寫在後端 prompt/role.md「用哪種語言回話」） */
const LANG_KEYS = { lang: '介面語言（用戶在網站上選的，次要參考）', browser_lang: '瀏覽器語言（用戶作業系統的，只當輔助）' }
/** 常用的簡體字與對應的繁體字（一個字對一個字，兩串的順序相同） */
export const HANS = '这从发车点东么样时间国铁钟请问给应该们个为会对说话边过还进远运达转号线动态预计价钱费买卖换语设开关门网页询楼机场飞龙湾岛岗桥头内与业务两见现实际长马鸟鱼电处报书让认识谢听读写热闹较轻轨厅历张红绿蓝黄银标显无经区环岁单双义云医华兴团园圆图县旧总数则规码类级纪组细终结统继续节订记许试诉详误调课谁质购贵资赶载输迟适选递邮错随难题顺须频顾饭馆验惯愿虑戏护担择拥学宁宝寻导将层币帮广庆库归当录忆怀悬惊户执扩扫抢损摇敌断叠术权条来杂极构检欢气汇没济测浏满滨潜灯灵烦爱状独猫狮营获虽补观览觉誉轮软连离稳积称'
export const HANT = '這從發車點東麼樣時間國鐵鐘請問給應該們個為會對說話邊過還進遠運達轉號線動態預計價錢費買賣換語設開關門網頁詢樓機場飛龍灣島崗橋頭內與業務兩見現實際長馬鳥魚電處報書讓認識謝聽讀寫熱鬧較輕軌廳歷張紅綠藍黃銀標顯無經區環歲單雙義雲醫華興團園圓圖縣舊總數則規碼類級紀組細終結統繼續節訂記許試訴詳誤調課誰質購貴資趕載輸遲適選遞郵錯隨難題順須頻顧飯館驗慣願慮戲護擔擇擁學寧寶尋導將層幣幫廣慶庫歸當錄憶懷懸驚戶執擴掃搶損搖敵斷疊術權條來雜極構檢歡氣匯沒濟測瀏滿濱潛燈靈煩愛狀獨貓獅營獲雖補觀覽覺譽輪軟連離穩積稱'
const hansSet = new Set(HANS)
const hantSet = new Set(HANT)
const toHant = new Map([...HANS].map((c, i) => [c, [...HANT][i]]))

/** 文字清理：去掉控制字元與角括號（提示用 XML 標籤分段，不讓輸入內容假裝成標籤），截到 max 個字 */
export function cleanText(v, max) {
  if (!['string', 'number', 'boolean'].includes(typeof v)) return ''
  const s = String(v).replace(/[\x00-\x08\x0B-\x1F\x7F]+/g, ' ').replaceAll('<', '＜').replaceAll('>', '＞')
  return [...s].slice(0, max).join('').replace(/^[ \t\n]+|[ \t\n]+$/g, '')
}

const WEEK = ['日', '一', '二', '三', '四', '五', '六']
const pad = (n) => String(n).padStart(2, '0')
/** 台灣時間（固定 UTC+8）：平移後用 getUTC* 讀，和用戶裝置的時區無關 */
const taipei = (now, days = 0) => new Date(now.getTime() + 8 * 3600000 + days * 86400000)
const ymd = (d) => `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`

/** hasBus：公車客運有沒有開放；historyMax：最多帶前面幾則對話 */
export function contextText(message, state, history, { now = new Date(), hasBus = true, historyMax = 8 } = {}) {
  const t = taipei(now)
  const out = [`現在：${ymd(t)}（星期${WEEK[t.getUTCDay()]}）${pad(t.getUTCHours())}:${pad(t.getUTCMinutes())}（台灣時間）`]
  const days = Array.from({ length: 14 }, (_, i) => {
    const d = taipei(now, i)
    return `${['今天 ', '明天 ', '後天 '][i] || ''}${ymd(d)}（${WEEK[d.getUTCDay()]}）`
  })
  out.push(`日期對照（說「週X」「星期X」時選表裡最近的那一天；「下週X」選下一個星期一開始那週的）：${days.join('、')}`)
  if (!hasBus) out.push('注意：公車客運目前沒有開放，bus_ 開頭的指令都不能用，要如實告訴用戶。')
  const lines = STATE_KEYS.map((k) => [k, cleanText(state[k], STATE_TEXT_MAX)]).filter(([, v]) => v !== '').map(([k, v]) => `${k}＝${v}`)
  if (lines.length) out.push(`目前畫面：${lines.join('；')}`)
  const rows = (list, title) => {
    const r = (Array.isArray(list) ? list : []).filter((x) => typeof x === 'string').slice(0, ROWS_MAX)
    if (r.length) out.push(`${title}：\n${r.map((x) => `- ${cleanText(x, ROW_TEXT_MAX)}`).join('\n')}`)
  }
  rows(state.results, '目前畫面上的查詢結果（問哪一班最快、最便宜時依這裡回答）')
  rows(state.plans, '聊天室裡剛列給用戶的方案卡片（問這些方案時依這裡回答）')
  const past = historyMax > 0 ? history.slice(-historyMax) : []
  const talk = past.map((h) => [h?.role, cleanText(h?.text, HISTORY_TEXT_MAX)]).filter(([, x]) => x !== '').map(([role, x]) => (role === 'user' ? '用戶：' : '助理：') + x)
  if (talk.length) out.push(`前面的對話：\n${talk.join('\n')}`)
  if (state.auto) out.push('用戶這句話是他按了「取得所在位置」後由網頁代送的，不是他打的字。')
  out.push(langText(message, state, history))
  return out.join('\n')
}

/** 回話語言的判斷結果，放在情境的最後：以用戶這句話的文字為主，看不出來才看前面的話、介面語言、瀏覽器語言 */
function langText(message, state, history) {
  const refs = Object.entries(LANG_KEYS).map(([k, label]) => [label, cleanText(state[k], STATE_TEXT_MAX)]).filter(([, v]) => v !== '').map(([label, v]) => `${label}＝${v}`)
  const [lang, why] = langOf(message, state, history)
  return `回話語言（${why}）：${lang}。除非用戶在這句話裡指定別種語言，整段 reply_chat 都用這種語言（就算用戶這句話只有代號、站名，或情境與文件是中文，也一樣），不要夾雜其他語言或另一種中文字體。${refs.length ? `參考值：${refs.join('；')}。` : ''}`
}

/** [語言, 依據]：先看這句話，看不出來再從最近的往前看用戶說過的話；都看不出來時依介面語言、再依瀏覽器語言 */
export function langOf(message, state, history) {
  const ui = typeof state.lang === 'string' ? state.lang : ''
  // 網頁代用戶送出的句子（按了「取得所在位置」）用的是介面語言，不能當成用戶打的字
  const own = state.auto ? '' : scriptOf(message, ui)
  if (own) return [own, '用戶這句話的文字']
  for (const h of [...history].reverse()) {
    const lang = h?.role === 'user' ? scriptOf(cleanText(h.text, HISTORY_TEXT_MAX), ui) : ''
    // 拉丁字母的語言由 LLM 分辨，要讓它看那一句，不是看這一句（可能是網頁代送的）
    if (lang) return [lang.includes('拉丁') ? `和用戶前面說的「${cleanText(h.text, STATE_TEXT_MAX)}」同一種語言（不是中文）` : lang, '這句話看不出語言，或是網頁代用戶送出的，看用戶前面說的話']
  }
  return [langName(state.lang) || langName(state.browser_lang) || '繁體中文', '用戶的話看不出語言，依介面或瀏覽器語言']
}

const LANG_NAMES = { en: '英文', ja: '日文', ko: '韓文', th: '泰文', vi: '越南文', id: '印尼文', es: '西班牙文' }
/** 語言代碼（zh-TW、en-US、ja…，瀏覽器的清單取第一個）→ 語言名稱；不認得回空字串 */
function langName(code) {
  const c = (typeof code === 'string' ? code : '').split(',')[0].trim().toLowerCase()
  if (c.startsWith('zh')) return /cn|sg|hans/.test(c) ? '簡體中文' : '繁體中文'
  return LANG_NAMES[c.slice(0, 2)] || ''
}

/**
 * 中文句子的語法用字（站名、地名裡很少出現）：英文詞比漢字多，但有這些字時，句子主體還是中文（「明天 morning 從 Taoyuan 去 Hsinchu，要最快的」）；
 * 沒有時漢字只是夾在外文裡的站名（「How to get to 台中」）。和 ai.php 的 AI_CHINESE_BODY 相同
 */
export const CHINESE_BODY = /從|从|到|去|要|想|怎麼|怎么|嗎|吗|呢|的|我|你|幫|帮|請|请|搭|坐|哪|最|幾點|几点|明天|今天|後天|后天|早上|晚上|上午|下午|中午|可以|什麼|什么|現在|现在|出發|出发/

/** 一句話主要用哪種語言的文字寫；只有數字、站碼、OK 這類看不出來時回空字串 */
function scriptOf(text, ui) {
  if (/[\u3041-\u30fa]/.test(text)) return '日文'
  if (/[\uac00-\ud7a3]/.test(text)) return '韓文'
  if (/[\u0e01-\u0e5b]/.test(text)) return '泰文'
  const han = text.match(/\p{Script_Extensions=Han}/gu) || []
  const words = (text.match(/\p{Script_Extensions=Latin}{2,}/gu) || []).length
  if (words * 2 > han.length && !CHINESE_BODY.test(text)) {
    // 單獨一兩個字母的詞（OK、HI、BR）看不出是哪種語言
    const short = words === 1 && /^[^\p{L}\p{N}_]*\p{Script_Extensions=Latin}{1,3}(?:[^\p{L}\p{N}_]|\p{Nd})*$/u.test(text)
    return short ? '' : '用戶使用的那種拉丁字母語言（英文、西班牙文、越南文、印尼文等，由你依這句話分辨）'
  }
  if (!han.length) return ''
  const hans = han.filter((c) => hansSet.has(c)).length
  const hant = han.filter((c) => hantSet.has(c)).length
  if (hans === hant) return ui === 'zh-CN' ? '簡體中文' : '繁體中文'
  return hans > hant ? '簡體中文' : '繁體中文'
}

/** convert_to_json 的回應 → { reply, needMore, data: { steps } }；hant：回話要用繁體，把夾雜的簡體字換回來 */
export function replyOf(res, hant) {
  const steps = (Array.isArray(res.data?.steps) ? res.data.steps : []).filter((s) => s && typeof s === 'object')
  let reply = typeof res.reply_chat === 'string' ? res.reply_chat.trim() : ''
  if (hant) reply = [...reply].map((c) => toHant.get(c) || c).join('').replace(/([哪這那])里(?!程)/g, '$1裡')
  return { reply, needMore: !!res.is_need_next_chat, data: { steps: steps.slice(0, STEPS_MAX) } }
}
