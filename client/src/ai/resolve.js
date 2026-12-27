/**
 * AI 助理：名稱 → 站碼、公車路線、站位。純函式，資料由呼叫端給（瀏覽器用 store，測試用 node 直接打 API）。
 */
import { HANS } from '@/ai/context'

export const norm = (s) => String(s || '').toLowerCase().replace(/臺/g, '台').replace(/[\s()（）・/／-]/g, '')

/** 系統名稱（指令表的寫法與常見說法）→ 系統代碼；同名時依這個順序挑（跨系統轉乘查詢從台鐵站開始最通用） */
export const SYSTEMS = {
  TRA: ['台鐵', '火車', '台灣鐵路', 'tra'],
  THSR: ['高鐵', '台灣高鐵', 'thsr', 'hsr'],
  TRTC: ['台北捷運', '北捷', 'trtc'],
  NTMC: ['新北捷運', '環狀線', '三鶯線', 'ntmc'],
  TYMC: ['桃園捷運', '機場捷運', '機捷', 'tymc'],
  TMRT: ['台中捷運', '中捷', 'tmrt'],
  KRTC: ['高雄捷運', '高捷', 'krtc'],
  NTDLRT: ['淡海輕軌', 'ntdlrt'],
  NTALRT: ['安坑輕軌', 'ntalrt'],
  KLRT: ['高雄輕軌', 'klrt'],
}
const ORDER = Object.keys(SYSTEMS)
/** 同名車站相距超過幾公尺就不是同一個地方（高鐵站與市區的台鐵站最遠約 13 公里） */
const AMBIGUOUS_METERS = 20000

/** 系統名稱 → 代碼陣列；「捷運」「輕軌」是一群；不認得回空陣列（當作沒指定） */
export function systemCodes(name) {
  const q = norm(name)
  if (!q) return []
  for (const [code, names] of Object.entries(SYSTEMS)) if (names.includes(q)) return [code]
  if (/捷運|mrt|metro/.test(q)) return ['TRTC', 'NTMC', 'TYMC', 'TMRT', 'KRTC']
  if (/輕軌/.test(q)) return ['NTDLRT', 'NTALRT', 'KLRT']
  return []
}

/**
 * 用戶原句裡，站名正前方寫的系統名（「台中捷運市政府站」→ 台中捷運）；沒有就回空字串。
 * 同名的站在不同城市都有（市政府站：台北、台中），LLM 漏寫系統時靠這個補
 */
export function systemInText(text, name) {
  const t = norm(text)
  const n = bare(name)
  if (!t || !n) return ''
  const names = [...Object.values(SYSTEMS).flat(), '捷運', '輕軌'].sort((a, b) => b.length - a.length)
  return names.find((x) => t.includes(x + n)) || ''
}

/** 站名比對用：去掉「站」「車站」；名字本身就是「台北車站」的先用原字比 */
const bare = (s) => norm(s).replace(/(火車站|車站|站)$/, '')
/** 是不是同一個名稱（「台中」「臺中站」） */
export const sameName = (a, b) => !!bare(a) && bare(a) === bare(b)
/** 用戶的話裡有沒有說到 name 這一站（中文站名，或同名車站的英文站名）。簡體字、漢字與英文以外的文字比不準，當成有說 */
export function saidIn(text, name, stations) {
  const t = norm(text)
  if ([...t].some((c) => HANS.includes(c)) || (!/\p{Script=Han}/u.test(t) && /[^\x20-\x7e]/.test(t))) return true
  return t.includes(bare(name)) || stations.some((s) => s.StationName?.En && sameName(s.StationName.Zh_tw, name) && t.includes(norm(s.StationName.En)))
}

/**
 * 站名 → 最合適的車站；找不到回 null。
 * 先比完全相同，再比去掉「站」的，再比開頭、包含；同一級依指定的系統、再依 ORDER（只說「左營」時當高鐵）
 */
export function findStation(stations, name, system) {
  const q = norm(name)
  if (!q) return null
  const want = systemCodes(system)
  // 站名寫成「高鐵台中站」「捷運市政府」：前綴當系統
  if (!want.length) {
    const m = /^(高鐵|台鐵|台北捷運|台中捷運|高雄捷運|桃園捷運|機場捷運|捷運)(.+)$/.exec(q)
    if (m && !stations.some((s) => norm(s.StationName?.Zh_tw) === q || bare(s.StationName?.Zh_tw) === bare(q))) return findStation(stations, m[2], m[1])
  }
  const qb = bare(name)
  const rank = (s) => {
    const zh = norm(s.StationName?.Zh_tw)
    const en = norm(s.StationName?.En)
    if (zh === q || en === q || norm(s.StationUID) === q) return 0
    const zb = bare(s.StationName?.Zh_tw)
    if (zb === qb) return 1
    if (qb.length < 2) return -1
    if (zb.startsWith(qb) || (qb.startsWith(zb) && zb.length >= 2)) return 2
    if (zb.includes(qb)) return 3
    return -1
  }
  const prefer = qb === '左營' ? ['THSR', ...ORDER] : ORDER
  let best = null
  for (const s of stations) {
    const r = rank(s)
    if (r < 0) continue
    // 指定了系統：先在那個系統裡找，找不到才放寬
    const sys = want.length ? (want.includes(s.System) ? 0 : 1) : 0
    // 完全相同（0）與去掉「站」相同（1）之間看系統順序：「台北車站」在捷運叫台北車站、台鐵叫台北，沒指定時要選台鐵
    const key = [sys, r <= 1 ? 0 : r, prefer.indexOf(s.System), r, Math.abs(bare(s.StationName?.Zh_tw).length - qb.length)]
    if (!best || cmp(key, best.key) < 0) best = { s, key }
  }
  return best ? best.s : null
}
/** 同名的車站在不同城市都有（新莊：新北、新竹；市政府：台北、台中），只憑站名選不出來 */
export function isAmbiguous(stations, name) {
  const same = stations.filter((s) => s.Position && sameName(s.StationName?.Zh_tw, name)).map((s) => ({ lat: s.Position.Lat, lon: s.Position.Lon }))
  return same.some((p) => distance(p, same[0]) > AMBIGUOUS_METERS)
}
/** 「高鐵台中」→ { codes: ['THSR'], rest: '台中' }；前面沒有寫系統時 rest 是空字串 */
export function systemPrefix(name) {
  const q = norm(name)
  const names = [...Object.values(SYSTEMS).flat(), '捷運', '輕軌'].filter((x) => q.startsWith(x) && q.length > x.length)
  const hit = names.sort((a, b) => b.length - a.length)[0]
  return hit ? { codes: systemCodes(hit), rest: q.slice(hit.length) } : { codes: [], rest: '' }
}
function cmp(a, b) {
  for (let i = 0; i < a.length; i += 1) if (a[i] !== b[i]) return a[i] - b[i]
  return 0
}

const RAD = Math.PI / 180
/** 兩點距離（公尺） */
export function distance(a, b) {
  const x = (b.lon - a.lon) * RAD * Math.cos(((a.lat + b.lat) / 2) * RAD)
  const y = (b.lat - a.lat) * RAD
  return Math.sqrt(x * x + y * y) * 6371000
}

/** 座標取到小數 4 位（約 11 公尺）：找附近的站夠用，又不會把人的位置記得太細 */
export const formatPosition = (p) => `${Number(p.lat).toFixed(4)}, ${Number(p.lon).toFixed(4)}`

/** 一句話裡的座標「25.0136, 121.4628」→ { lat, lon }；先寫經度的也接受；沒有或超出範圍回 null */
export function positionInText(text) {
  const m = /(-?\d{1,3}\.\d+)\s*[,，、]\s*(-?\d{1,3}\.\d+)/.exec(String(text || ''))
  if (!m) return null
  const [a, b] = [Number(m[1]), Number(m[2])]
  if (Math.abs(a) <= 90 && Math.abs(b) <= 180) return { lat: a, lon: b }
  return Math.abs(b) <= 90 && Math.abs(a) <= 180 ? { lat: b, lon: a } : null
}

/** 離座標最近的車站：{ station, meters }；公尺差不多（200 公尺內）時依系統順序，免得站在台北車站卻選到地下的捷運站 */
export function nearestStation(stations, pos) {
  const list = stations
    .filter((s) => s.Position)
    .map((s) => ({ station: s, meters: distance(pos, { lat: s.Position.Lat, lon: s.Position.Lon }) }))
    .sort((a, b) => a.meters - b.meters)
  if (!list.length) return null
  const near = list.filter((x) => x.meters <= list[0].meters + 200)
  near.sort((a, b) => ORDER.indexOf(a.station.System) - ORDER.indexOf(b.station.System))
  return near[0]
}

/** 縣市名稱 → 公車範圍代碼（可能多個：新竹、嘉義有縣有市；雙北路線互通，只當優先不當限制） */
const CITY = {
  基隆: ['KEE'], 台北: ['TPE'], 新北: ['NWT'], 桃園: ['TAO'], 宜蘭: ['ILA'], 新竹: ['HSZ', 'HSQ'], 新竹市: ['HSZ'], 新竹縣: ['HSQ'],
  苗栗: ['MIA'], 台中: ['TXG'], 彰化: ['CHA'], 南投: ['NAN'], 雲林: ['YUN'], 嘉義: ['CYI', 'CYQ'], 嘉義市: ['CYI'], 嘉義縣: ['CYQ'],
  台南: ['TNN'], 高雄: ['KHH'], 屏東: ['PIF'], 花蓮: ['HUA'], 台東: ['TTT'], 連江: ['LIE'], 馬祖: ['LIE'], 金門: ['KIN'], 澎湖: ['PEN'],
  公路客運: ['THB'], 國道: ['THB'], 國道客運: ['THB'], 客運: ['THB'],
}
export function cityScopes(name) {
  const q = norm(name)
  if (!q) return []
  return CITY[q] || CITY[q.replace(/[縣市]$/, '')] || []
}

/** 縣市代碼：LLM 用來說「這個地點在哪個縣市的可能性」（prompt/commands.md 的縣市代碼表） */
export const COUNTIES = [...new Set(Object.values(CITY).flat())].filter((c) => c !== 'THB')
/** { TPE: 0.85, TNN: 0.1 } → 後端 *_scope 的寫法「TPE:0.85,TNN:0.1」；沒有時是空字串 */
export const areaScope = (area) => Object.entries(area || {}).map(([c, v]) => `${c}:${v}`).join(',')

/** 公車路線名稱比對的寫法：LLM 可能多寫「路」「公車」 */
export function routeNameVariants(name) {
  const raw = String(name || '').trim()
  const out = [raw, raw.replace(/(號)?(公車|客運|路線|線|路)$/, '')]
  return [...new Set(out.map((s) => s.trim()).filter(Boolean))]
}

/** 站牌名稱的寫法：去掉「站」「公車站」、加「捷運…站」 */
export function stopNameVariants(name) {
  const raw = String(name || '').trim()
  const b = raw.replace(/(公車站牌|公車站|站牌)$/, '')
  return [...new Set([raw, b, b.replace(/站$/, ''), /^捷運/.test(b) ? b.replace(/^捷運/, '') : `捷運${b.replace(/站$/, '')}站`].filter(Boolean))]
}

/** { StationName | RouteName } → 中文名（「臺」寫成「台」） */
export const nameOf = (o) => String((o?.StationName || o?.RouteName)?.Zh_tw || '').replace(/臺/g, '台')
