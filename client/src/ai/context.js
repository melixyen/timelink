/**
 * 直接連聊天機器人服務時，由前端組的內容：情境（時間、日期對照、畫面狀態、前面的對話、回話語言）與回應的整理。
 * 和後端 server/libs/txapi/ai/ai.php 的 aiContextText、aiLangText、aiLangOf、aiScriptOf、aiText、aiReply 一字不差，改一邊要改另一邊
 *（後端那一份給 AI_CHAT_DIRECT=false 由本站轉發時用）。純函式，不依賴瀏覽器。
 */

/** 目前畫面狀態只收這些欄位（值一律當文字） */
export const STATE_KEYS = ['page', 'rail_from', 'rail_to', 'rail_via', 'rail_date', 'rail_time', 'rail_end', 'rail_by', 'rail_mode',
  'rail_no_express', 'rail_no_hsr', 'rail_no_coach', 'rail_coach', 'bus_query', 'bus_from', 'bus_to', 'bus_route', 'position']
const STATE_TEXT_MAX = 60
const ROWS_MAX = 8 // 查詢結果、方案卡片最多帶幾列
const ROW_TEXT_MAX = 160
const HISTORY_TEXT_MAX = 400
export const STEPS_MAX = 4 // 一次回答最多幾個操作指令
/** 回話語言的參考值（判斷順序寫在後端 prompt/role.md「用哪種語言回話」） */
const LANG_KEYS = { lang: '介面語言（用戶在網站上選的，次要參考）', browser_lang: '瀏覽器語言（用戶作業系統的，只當輔助）' }
/** 常用的簡體字與對應的繁體字（一個字對一個字，兩串的順序相同）。後半是站牌與路線名稱會用到的字；繁體也會寫的字（台、里、后、制）不放 */
export const HANS = '这从发车点东么样时间国铁钟请问给应该们个为会对说话边过还进远运达转号线动态预计价钱费买卖换语设开关门网页询楼机场飞龙湾岛岗桥头内与业务两见现实际长马鸟鱼电处报书让认识谢听读写热闹较轻轨厅历张红绿蓝黄银标显无经区环岁单双义云医华兴团园圆图县旧总数则规码类级纪组细终结统继续节订记许试诉详误调课谁质购贵资赶载输迟适选递邮错随难题顺须频顾饭馆验惯愿虑戏护担择拥学宁宝寻导将层币帮广庆库归当录忆怀悬惊户执扩扫抢损摇敌断叠术权条来杂极构检欢气汇没济测浏满滨潜灯灵烦爱状独猫狮营获虽补观览觉誉轮软连离稳积称宫顶庙农丰阳复厂万荣凤树乐脚仑寿势圣岭镇军兰联卫冈丽体罗诚强艺围乡沟贤芦贸龟莲师监邻乌渔亚盐横汉峡风厦训员剑吴约专养块别综职协坜胜陆栅货莺爷锦温税临玛维窑办儿辅侨枫恒屿杨凯仓队产雾伦变劳琼传砖妈宪盘驻铭苏刘禄槟议陈静药视凉绕矿弹劲亲瑶纺尔创诊侧莱浓叶窝启财织郑践禅鸿齐练贡宾沪驾缆简麦鹏梦径妇驶闲众饶濑礼栖悦鸣垦弥疗笃纳坛吕备狱扬栈钢樱净鸡赖渊锡啬赛聪澜贞琏铜纸纬弯亿乔钮饰汤鹭剧萧欧暂壮锋驿纱挥卧辉鲁笼鲲镜涌峦声帅柜稣龄阁鲤战绣领储坝桧叙鹤冻猪钻晋刚阄腾销讯参炼湿种兽轩鳌贺灿润鸭'
export const HANT = '這從發車點東麼樣時間國鐵鐘請問給應該們個為會對說話邊過還進遠運達轉號線動態預計價錢費買賣換語設開關門網頁詢樓機場飛龍灣島崗橋頭內與業務兩見現實際長馬鳥魚電處報書讓認識謝聽讀寫熱鬧較輕軌廳歷張紅綠藍黃銀標顯無經區環歲單雙義雲醫華興團園圓圖縣舊總數則規碼類級紀組細終結統繼續節訂記許試訴詳誤調課誰質購貴資趕載輸遲適選遞郵錯隨難題順須頻顧飯館驗慣願慮戲護擔擇擁學寧寶尋導將層幣幫廣慶庫歸當錄憶懷懸驚戶執擴掃搶損搖敵斷疊術權條來雜極構檢歡氣匯沒濟測瀏滿濱潛燈靈煩愛狀獨貓獅營獲雖補觀覽覺譽輪軟連離穩積稱宮頂廟農豐陽復廠萬榮鳳樹樂腳崙壽勢聖嶺鎮軍蘭聯衛岡麗體羅誠強藝圍鄉溝賢蘆貿龜蓮師監鄰烏漁亞鹽橫漢峽風廈訓員劍吳約專養塊別綜職協壢勝陸柵貨鶯爺錦溫稅臨瑪維窯辦兒輔僑楓恆嶼楊凱倉隊產霧倫變勞瓊傳磚媽憲盤駐銘蘇劉祿檳議陳靜藥視涼繞礦彈勁親瑤紡爾創診側萊濃葉窩啟財織鄭踐禪鴻齊練貢賓滬駕纜簡麥鵬夢徑婦駛閒眾饒瀨禮棲悅鳴墾彌療篤納壇呂備獄揚棧鋼櫻淨雞賴淵錫嗇賽聰瀾貞璉銅紙緯彎億喬鈕飾湯鷺劇蕭歐暫壯鋒驛紗揮臥輝魯籠鯤鏡湧巒聲帥櫃穌齡閣鯉戰繡領儲壩檜敘鶴凍豬鑽晉剛鬮騰銷訊參煉濕種獸軒鰲賀燦潤鴨'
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
/** 日期對照也寫英文的星期：用外文問「Friday」「วันศุกร์」時 LLM 才不會對錯天 */
const WEEK_EN = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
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
    return `${['今天 ', '明天 ', '後天 '][i] || ''}${ymd(d)}（${WEEK[d.getUTCDay()]} ${WEEK_EN[d.getUTCDay()]}）`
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

/** 日文也這樣寫的字（国、会、来）：日文的回話不換 */
export const JA_SAME = '从点国个会号价网楼机湾内与听写黄无区双云医旧数随愿担学宝将广当断条来没潜灯状独猫誉称厂万脚寿体芦横峡厦温税儿恒禄静凉瑶莱叶践禅麦梦径礼栖悦弥渊弯欧壮涌声桧叙猪晋参湿'
/** 日文的寫法和繁體字不同的 */
export const JA_HANS = '说历绿岁录户乡实读转应关继续变对单经检验选图围团览观钱边营总传铁发样乐荣归权杂战软轻显满滨县两处药樱驿气'
export const JA_KANJI = '説歴緑歳録戸郷実読転応関継続変対単経検験選図囲団覧観銭辺営総伝鉄発様楽栄帰権雑戦軟軽顕満浜県両処薬桜駅気'
const toJa = new Map([...toHant].filter(([c]) => !JA_SAME.includes(c)))
;[...JA_HANS].forEach((c, i) => toJa.set(c, [...JA_KANJI][i]))

/** 簡體字換成繁體字（站名、地名：LLM 有時照用戶打的簡體字寫進指令，那樣找不到） */
export const traditional = (s) => [...s].map((c) => toHant.get(c) || c).join('')

/** convert_to_json 的回應 → { reply, needMore, data: { steps } }；lang：回話語言（langOf），繁體中文和日文把夾雜的簡體字換回來 */
export function replyOf(res, lang) {
  const steps = (Array.isArray(res.data?.steps) ? res.data.steps : []).filter((s) => s && typeof s === 'object')
  let reply = typeof res.reply_chat === 'string' ? res.reply_chat.trim() : ''
  if (lang === '日文') reply = [...reply].map((c) => toJa.get(c) || c).join('')
  // 票價都是新台幣：LLM 用日文、韓文回答時會寫成 487円、487원；站碼後面接站名的「R14円山」不是票價
  if (lang === '日文' || lang === '韓文') {
    // 不用 (?<!…)：舊的 Safari 不支援，整支程式會載入失敗
    reply = reply.replace(/(?:NT\$\s*)?(\d[\d,]*)\s*(?:円(?!山)|원)/g, (all, n, at, s) => (/[A-Za-z0-9]/.test(s.charAt(at - 1)) ? all : 'NT$' + n))
  }
  if (lang === '繁體中文') reply = traditional(reply).replace(/([哪這那])里(?!程)/g, '$1裡')
  return { reply, needMore: !!res.is_need_next_chat, data: { steps: steps.slice(0, STEPS_MAX) } }
}
