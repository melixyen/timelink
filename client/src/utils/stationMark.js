/**
 * 車站、站牌的記號：用形狀和顏色分辨是哪一種站（地圖選站的標記、圖例與起訖的候選清單共用）。
 * 形狀以 (0,0) 為中心、半徑約 10，地圖標記（maps/marks.js）與 SVG 都用同一條路徑
 */
const SHAPES = {
  tra: 'M-9-9H9V9H-9Z',
  thsr: 'M0-12L12 0L0 12L-12 0Z',
  metro: 'M-10 0A10 10 0 1 0 10 0A10 10 0 1 0-10 0Z',
  lrt: 'M-5.5-9.5H5.5L11 0L5.5 9.5H-5.5L-11 0Z',
  city: 'M0-11L11.5 8.5H-11.5Z',
  intercity: 'M0-11.5L11-3.5L6.8 9.5H-6.8L-11-3.5Z',
}
const COLORS = { tra: '#2d5a9e', thsr: '#e0702a', metro: '#008659', lrt: '#6d8e1f', city: '#13284a', intercity: '#8b1e1e' }
/** 圖例的順序與名稱（語系檔的 key） */
export const MARK_KINDS = [
  { kind: 'tra', use: 'rail', key: 'train.tra' },
  { kind: 'thsr', use: 'rail', key: 'diagram.thsr' },
  { kind: 'metro', use: 'rail', key: 'train.metro' },
  { kind: 'lrt', use: 'rail', key: 'train.lrt' },
  { kind: 'city', use: 'bus', key: 'trip.kind.city' },
  { kind: 'intercity', use: 'bus', key: 'trip.kind.intercity' },
]
/** 起訖站牌左邊短框的字（語系檔的 key）；捷運、輕軌寫車站編號，不在這裡 */
export const MARK_WORDS = { tra: 'trip.tag.tra', thsr: 'diagram.thsr', city: 'trip.tag.city', intercity: 'trip.tag.intercity' }

export const markShape = (kind) => SHAPES[kind] || SHAPES.metro
export const markColor = (kind) => COLORS[kind] || COLORS.metro
/** 短框的顏色：公車、客運用同一個代表色，靠字分辨；地圖上選的位置（point）用站牌的藍 */
export const tagColor = (kind) => (kind === 'point' ? '#0f52ad' : markColor(kind === 'intercity' ? 'city' : kind))

/** 車站的系統代碼 → 種類 */
export function railKind(system) {
  if (system === 'TRA') return 'tra'
  if (system === 'THSR') return 'thsr'
  return /LRT$/.test(system || '') ? 'lrt' : 'metro'
}
export const busKind = (scope) => (scope === 'THB' ? 'intercity' : 'city')

/** 短框的字多大（px）：全形三個字、半形四個字以內最大；最長的 12px，排兩排。泰文的音標不占寬度，不算 */
export function tagSize(word) {
  const n = word.replace(/\p{M}/gu, '').length
  const [big, mid] = /[\u3040-\u9fff\uac00-\ud7af]/.test(word) ? [3, 4] : [4, 6]
  return n <= big ? 16 : n <= mid ? 14 : 12
}

/** 台鐵、高鐵看是哪一家；捷運、輕軌看路線與編號 */
export const byOperator = (s) => ['tra', 'thsr'].includes(railKind(s.System))
/** 車站標示上看得到的編號：捷運、輕軌才有；台鐵、高鐵的車站代碼（1000、TPE）旅客用不到，不寫 */
export const signCode = (s) => (byOperator(s) ? '' : s.StationID || '')
/** 對照車站標示用的另一種寫法：站名（main）寫英文時是中文，其他是英文；兩個一樣時不寫 */
export function otherName(name, main) {
  const other = main === name?.En ? name?.Zh_tw?.replace(/臺/g, '台') : name?.En
  return other && other !== main ? other : ''
}

/** 台鐵、高鐵的名稱：全名沒有比短框的字長（資料只有「台鐵」）就用短框的字，日文、簡體的寫法才會前後一致 */
export const railFull = (system, word) => (system.length > word.length ? system : word)

/**
 * 選定的車站：左邊短框（word）與下方細條（strips）寫什麼。
 *   短框：捷運、輕軌寫車站標示上的編號（BL12）；台鐵、高鐵的車站代碼（1000、TPE）旅客用不到，寫是哪一家（台鐵、高鐵、TRA、THSR）
 *   細條：營運單位與路線（台北捷運・板南線），放不下時營運單位改寫代碼（TRTC・Bannan Line）；短框已經寫的（台鐵）不重複。
 *     各種寫法從最完整的排起，畫面上用第一個放得下的
 * @param {{ kind: string, word: string, system: string, code: string, lines: string[], id: string }} s
 *   word 台鐵、高鐵的短字；system、code 營運單位的名稱與代碼；lines 路線名稱（還沒載入時是空的）
 */
export function railTag({ kind, word, system, code, lines, id }) {
  const own = kind === 'tra' || kind === 'thsr'
  const full = own ? railFull(system, word) : system
  const all = lines.join(/[^\u0000-\u024f]/.test(lines[0]) ? '、' : ', ')
  const [name, short] = full === all || (own && full === word) ? [] : [full, code]
  const strips = all ? [[name, all], [short, all], [all], [short, lines[0]]].map((x) => x.filter(Boolean).join('・')) : [full]
  return { word: own ? word : id, strips: [...new Set(strips)] }
}

const segmenter = globalThis.Intl?.Segmenter ? new Intl.Segmenter('zh-TW', { granularity: 'word' }) : null
/**
 * 站名可以換行的地方插進 \u200b；和原本一樣時回 null。
 *   中文、日文只在詞與詞之間換行（台北車站／(忠孝)，不會斷成台北車／站(忠孝)），配合 word-break: keep-all；舊瀏覽器不會斷詞時照一般規則
 *   英文的括號前面沒有空白時補上（Wanzihnei／(Dashun Dingshan)）
 */
export function phrase(name) {
  if (!/[\u3040-\u30ff\u3400-\u9fff]/.test(name)) return /\S\(/.test(name) ? name.replace(/(\S)\(/g, '$1\u200b(') : null
  if (!segmenter) return null
  let out = ''
  for (const { segment } of segmenter.segment(name)) out += (out && !/[(（「]$/.test(out) && !/^[)）」/／、・ー]/.test(segment) ? '\u200b' : '') + segment
  return out
}
