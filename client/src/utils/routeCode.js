/**
 * 路由代碼（route string）解析：和後端 server/libs/txapi/app/route.php 的 appRouteParse 同一套語法，
 * 只檢查語法，不查資料（車站、路線存不存在由後端 appRouteValidate 檢查）。
 *
 * 語法：車站.連接.車站.連接.車站…
 * - 車站：車站代碼（StationUID），例如 TRA-1000、TRTC-BL12
 * - 搭車：路線代碼，可再接 local（區間）或 express（對號），例如 TRTC-BL、TRA-WL.local、TRA.express
 *   （TRA、THSR 這種只有系統代碼的寫法是「該系統直達」）
 * - 步行：walk 或 walk-<分鐘>（1～99）
 * 例：TRA-0950.TRA.local.TRA-1000.TRA.express.TRA-3300
 */

export const ROUTE_MAX_LEGS = 12
export const ROUTE_WALK_MAX = 99

/** 關鍵字：第一個 - 之前完全等於 walk、local、express（小寫，同後端）才算，回傳 [名稱, 參數陣列]；不是關鍵字回傳 null */
function keyword(tok) {
  const parts = String(tok).split('-')
  if (!['walk', 'local', 'express'].includes(parts[0])) return null
  return [parts[0], parts.slice(1)]
}

/**
 * 解析路由代碼。
 * 成功：{ ok: true, code, stations: [車站代碼…], legs: [{ type: 'ride', from, to, line, cls } | { type: 'walk', from, to, minutes }] }
 * 失敗：{ ok: false, code, error: { key, index, token } }（key 對應語系檔的 strip.error.<key>，index 從 1 起算）
 */
export function parseRouteCode(input) {
  const code = String(input ?? '').trim()
  const fail = (key, index = 0, token = '') => ({ ok: false, code, error: { key, index, token } })
  if (!code) return fail('empty')
  if (!/^[A-Za-z0-9.-]+$/.test(code)) return fail('chars')
  const toks = code.split('.')
  const stations = []
  const legs = []
  let i = 0
  // 回傳錯誤物件或車站代碼
  const station = (at) => {
    const tok = toks[at]
    if (tok === undefined || tok === '') return fail(tok === '' ? 'blank' : 'station', at + 1, tok)
    if (keyword(tok)) return fail('station', at + 1, tok)
    return tok
  }
  const first = station(i++)
  if (typeof first !== 'string') return first
  stations.push(first)
  while (i < toks.length) {
    const from = stations[stations.length - 1]
    const tok = toks[i]
    if (tok === '') return fail('blank', i + 1)
    const kw = keyword(tok)
    if (kw && kw[0] !== 'walk') return fail('class', i + 1, tok)
    let leg
    if (kw) {
      let minutes = null
      if (kw[1].length) {
        const n = Number(kw[1][0])
        if (kw[1].length !== 1 || !/^\d{1,2}$/.test(kw[1][0]) || n < 1 || n > ROUTE_WALK_MAX) return fail('walk', i + 1, tok)
        minutes = n
      }
      i++
      const to = station(i++)
      if (typeof to !== 'string') return to
      leg = { type: 'walk', from, to, minutes }
    } else {
      const line = tok
      let cls = null
      i++
      const kw2 = toks[i] !== undefined ? keyword(toks[i]) : null
      if (kw2 && (kw2[0] === 'local' || kw2[0] === 'express')) {
        if (kw2[1].length) return fail('classArg', i + 1, toks[i])
        cls = kw2[0]
        i++
      }
      const to = station(i++)
      if (typeof to !== 'string') return to
      leg = { type: 'ride', from, to, line, cls }
    }
    legs.push(leg)
    stations.push(leg.to)
    if (legs.length > ROUTE_MAX_LEGS) return fail('tooLong')
  }
  if (!legs.length) return fail('noLeg')
  return { ok: true, code, stations, legs }
}

/** 路線代碼的系統：TRTC-BL → TRTC；只有系統代碼（TRA、THSR）就是它自己 */
export function systemOfLine(line) {
  return String(line || '').split('-')[0].toUpperCase()
}

/** 路線代碼的路線代號：TRTC-BL → BL、KRTC-O → O；只有系統代碼時回傳空字串 */
export function lineIdOf(line) {
  const s = String(line || '')
  const at = s.indexOf('-')
  return at < 0 ? '' : s.slice(at + 1)
}
