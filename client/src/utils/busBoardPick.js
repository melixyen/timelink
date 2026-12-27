/**
 * 路線頁「選上車站」（bus_d7，選用功能；一般查法仍是輸入路線編號）：在目前顯示的這組站序（子路線＋方向＋變體）裡
 * 用目前位置找最近的站、或用站名篩選。選好的站寫進網址 hl，路線頁就會標票價與「本站」時刻。
 * 只算目前這組站序，不跨方向、不找其他路線。
 */

/** 站名比對用：去空白、小寫、臺＝台（同 stores/publicStation.js） */
export const normName = (s) => String(s || '').toLowerCase().replace(/\s+/g, '').replace(/臺/g, '台')

/** 兩點距離（公尺，球面近似） */
export function distanceM(lat1, lon1, lat2, lon2) {
  const R = 6371000
  const rad = Math.PI / 180
  const dLat = (lat2 - lat1) * rad
  const dLon = (lon2 - lon1) * rad
  const a = Math.sin(dLat / 2) ** 2 + Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.sin(dLon / 2) ** 2
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(a)))
}

/**
 * 這一站能不能當上車站：終點站（最後一站）、只下車的站不行（後面沒有站可以算票價）
 * @param {Array} stops 站序（public_bus_route/detail 子路線的 Stops）
 * @param {number} i    索引
 */
export function canBoard(stops, i) {
  if (!stops || i < 0 || i >= stops.length - 1) return false
  return stops[i].StopBoarding !== -1
}

/** 第 i 站能不能當下車站：起點站與只上車（StopBoarding = 1）的站不行 */
export function canAlight(stops, i) {
  if (!stops || i < 1 || i >= stops.length) return false
  return stops[i].StopBoarding !== 1
}

/**
 * 依距離排出最近的幾站（只取能上車、有座標的站；同一個 StopUID 在環狀路線出現兩次時只取第一次）
 * @returns {Array<{ index: number, stop: object, meters: number }>}
 */
export function nearestStops(stops, lat, lon, n = 3) {
  if (!Number.isFinite(lat) || !Number.isFinite(lon)) return []
  const seen = new Set()
  const out = []
  ;(stops || []).forEach((s, i) => {
    const p = s.Position
    if (seen.has(s.StopUID) || !canBoard(stops, i) || !p || !Number.isFinite(p.Lat) || !Number.isFinite(p.Lon)) return
    seen.add(s.StopUID)
    out.push({ index: i, stop: s, meters: distanceM(lat, lon, p.Lat, p.Lon) })
  })
  return out.sort((a, b) => a.meters - b.meters || a.index - b.index).slice(0, n)
}

/**
 * 站名篩選：中文名、英文名、目前語系顯示的名稱任一個含有關鍵字就留下（空字串＝全部）。不能上車的站也列出（畫面上停用），
 * 讓使用者看得到為什麼選不了
 * @param {(s: object) => string} [shown] 目前語系顯示的站名
 * @param {(stops: object[], i: number) => boolean} [can] 哪些站選得了（ok），預設是能上車的
 * @returns {Array<{ index: number, stop: object, ok: boolean }>}
 */
export function filterStops(stops, query, shown, can = canBoard) {
  const q = normName(query)
  const out = []
  ;(stops || []).forEach((s, i) => {
    if (q) {
      const names = [s.StopName?.Zh_tw, s.StopName?.En, shown ? shown(s) : ''].map(normName)
      if (!names.some((x) => x && x.includes(q))) return
    }
    out.push({ index: i, stop: s, ok: can(stops, i) })
  })
  return out
}

/** 距離顯示：1 公里以內用公尺（取整 10），以上用公里（一位小數） */
export function distanceParts(m) {
  if (!Number.isFinite(m)) return null
  if (m < 1000) return { unit: 'm', n: Math.max(10, Math.round(m / 10) * 10) }
  return { unit: 'km', n: Math.round(m / 100) / 10 }
}
