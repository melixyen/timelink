/**
 * 公車路線鍵盤的鍵（bus_d6）。按鍵送出的一律是中文（伺服器用中文路線名比對），
 * 顯示文字依介面語言換成該語言路線名裡看得到的寫法（keyLabel）。
 *
 * 選字依據：離線資料 3,602 條路線，去掉括號說明後「名稱含這個字」的路線數（註解裡的數字）。
 * 找不到任何路線的字（例如「快速」）不放。字母只有 J、O 出現在高雄 JOY 系列，所以做成一個「JOY」鍵。
 */

// 第 1 頁（數字頁）：6 欄 × 4 排。w＝常用字、d＝數字、c＝顏色（按下去清空輸入改用該字開頭）
export const COLOR_KEYS = { 藍: 'blue', 紅: 'red', 綠: 'green', 橘: 'orange', 棕: 'brown', 黃: 'yellow' }
export const NUM_PAGE = [
  // 區 142、小 106、幹線 62、延 43、快 20（使用者指定的五個常用字）；線 238、- 178 補顏色區剩下的兩格
  ['區', '7', '8', '9', '藍', '紅'],
  ['小', '4', '5', '6', '綠', '橘'],
  ['幹線', '1', '2', '3', '棕', '黃'],
  ['延', '快', '0', '副', '線', '-'],
].flat()

// 第 2 頁：第 1 頁以外最常出現的字（依路線數由多到少，橫著排）
export const WORD_PAGE_1 = [
  '路', '往', '幸福', '繞', '小黃', '北', // 167 119 110 86 45 41
  '通勤', '專車', '區間', '南', '捷運', '號', // 38 30 29 28 25 25
  '內科', '東', '環', '市民', '經', '台灣好行', // 24 24 24 20 20 18
  '西', '直', '預', '左', '快捷', '快線', // 14 12 11 10 9 9
]

// 第 3 頁：英文字母（路線名裡出現過的）
export const LETTER_PAGE = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'L', 'N', 'R', 'S', 'T', 'W', 'Y', 'JOY']

// 第 4 頁：其餘的字（放不下再開第 5 頁）
export const WORD_PAGE_2 = [
  '右', '樂活', '觀光', '跳蛙', '假日', '先導', // 8 8 7 6 5 4
  '南軟', '平日', '懷恩', '縣府', '夜', '接駁', // 4 4 4 4 3 3
  '醫專', '世博', '兒樂', '末班', '甲', '直達', // 3 2 2 2 2 2
  '北士科', // 1
]

export const PAGE_SIZE = 24
function chunk(keys) {
  const out = []
  for (let i = 0; i < keys.length; i += PAGE_SIZE) out.push(keys.slice(i, i + PAGE_SIZE))
  return out
}
/** 全部頁面：第 1 頁數字頁，其後每頁最多 24 鍵 */
export const PAGES = [NUM_PAGE, ...chunk(WORD_PAGE_1), LETTER_PAGE, ...chunk(WORD_PAGE_2)]

// 英文：取路線英文名裡的寫法（台北 S1／BL5／R25、高雄 Main Line、Shuttle、Sub…）；
// 英文名沒有對應寫法的維持中文。同一個英文對到多個字時換用另一個常見說法，避免同名
const EN = {
  區: 'Shuttle', 小: 'S', 幹線: 'Main Line', 延: 'Ext', 快: 'Express', 副: 'Sub', 線: 'Line',
  路: 'Route', 往: 'Bound for', 繞: 'Via', 小黃: 'DRTS', 北: 'North', 通勤: 'Commuter', 專車: 'Special',
  區間: 'Interval', 南: 'South', 捷運: 'MRT', 號: 'No.', 內科: 'NH', 東: 'East', 環: 'Loop', 市民: 'M',
  經: 'Pass', 台灣好行: 'Tourist Shuttle', 西: 'West', 直: 'Direct', 預: 'Booking', 左: 'Left',
  快捷: 'Rapid', 快線: 'Exp. Line', 右: 'Right', 觀光: 'Sightseeing', 跳蛙: 'Frog Bus', 假日: 'Holiday',
  先導: 'Pilot', 南軟: 'NK', 平日: 'Weekday', 懷恩: "Huai'en", 夜: 'Night', 接駁: 'Feeder', 末班: 'Last',
  直達: 'Non-stop', 北士科: 'BS',
}
// 簡體
const ZH_CN = {
  藍: '蓝', 紅: '红', 綠: '绿', 黃: '黄',
  區: '区', 幹線: '干线', 線: '线', 繞: '绕', 小黃: '小黄', 專車: '专车', 區間: '区间', 捷運: '捷运',
  號: '号', 內科: '内科', 東: '东', 環: '环', 經: '经', 台灣好行: '台湾好行', 預: '预', 快線: '快线',
  樂活: '乐活', 觀光: '观光', 跳蛙: '跳蛙', 懷恩: '怀恩', 縣府: '县府', 接駁: '接驳', 醫專: '医专',
  兒樂: '儿乐', 直達: '直达',
}
// 日文漢字（新字體）
const JA = {
  區: '区', 小黃: '小黄', 專車: '専車', 區間: '区間', 號: '号', 內科: '内科', 經: '経', 台灣好行: '台湾好行',
  樂活: '楽活', 觀光: '観光', 假日: '仮日', 懷恩: '懐恩', 縣府: '県府', 醫專: '医専', 兒樂: '児楽', 直達: '直達',
}

/**
 * 鍵上顯示的字：中文（繁）原樣；簡體、日文換字體；其他語言用英文（台灣站牌只有中英文）。
 * 顏色鍵在非中文介面用 i18n 的顏色名（colorName 由呼叫端傳入 t）
 */
export function keyLabel(k, locale, colorName) {
  if (!locale || locale === 'zh-TW') return k
  if (locale === 'zh-CN') return ZH_CN[k] || k
  if (COLOR_KEYS[k]) return colorName(COLOR_KEYS[k])
  if (locale === 'ja') return JA[k] || k
  return EN[k] || k
}
