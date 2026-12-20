/**
 * 公車動態（預估到站）— 本版只保留介面，不呼叫任何 API（開發指引 bus_d2 §9）。
 *
 * 下一版要接時：
 * - 資料來源是 public_bus_route/detail 每個子路線的 RealTime 網址（經本站 /api/ 轉 TDX），不要前端直打 TDX
 * - 臺北、新北的預估到站以 RouteUID 查，會回同一路線其他子路線的站：要用 StopUID 對回這個子路線的站序取交集
 * - TDX 額度每分鐘 3 次：同一子路線一次取整條、快取並節流，不要每一站打一次
 *
 * @typedef {object} BusEta
 * @property {string} StopUID
 * @property {number|null} minutes  預估幾分鐘到站；null＝沒有資料
 * @property {string} [status]      未發車、末班駛離、交管不停靠等狀態
 */

/**
 * 某子路線各站的預估到站（目前一律回空的 Map，畫面上的動態欄留白）。
 * @param {object} _subRoute detail 的 SubRoutes[] 項目
 * @returns {Promise<Map<string, BusEta>>}
 */
export async function loadEta(_subRoute) {
  return new Map()
}

export default { loadEta }
