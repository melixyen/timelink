/**
 * 一條公車路線（public_bus_route/detail）的站序怎麼分：先分方向，同方向可能有好幾組（子路線、共同經營的變體）。
 * 路線頁（BusRouteView）和選站視窗（BusRouteStops）共用。不依賴 Vue，node:test 直接測（client/tests/bus/busDirs.test.js）
 */

/** 一組站序的鍵 */
export const subKey = (s) => `${s.SubRouteUID}|${s.Variant}`

/** 依方向分組（0 去程、1 返程；也可能只有一個方向）：[{ dir, list, main }] */
export function routeDirs(detail) {
  const map = new Map()
  for (const s of detail?.SubRoutes || []) {
    if (!map.has(s.Direction)) map.set(s.Direction, [])
    map.get(s.Direction).push(s)
  }
  return [...map.entries()].sort((a, b) => a[0] - b[0]).map(([dir, list]) => ({ dir, list, main: mainOf(list, detail.Route) }))
}

/**
 * 一個方向裡的代表（沒指定子路線時先顯示）：子路線名和路線名相同的 → 子路線代碼以路線代碼開頭的 → 站數最多的。
 * 例：小16 有十組繞駛班次，先顯示 TPE112080；7500 先顯示 7500 而不是 7500D
 */
function mainOf(list, route) {
  const rn = route?.RouteName?.Zh_tw
  const named = list.find((s) => rn && s.SubRouteName?.Zh_tw === rn)
  if (named) return named
  const base = list.find((s) => route?.RouteUID && String(s.SubRouteUID).startsWith(route.RouteUID))
  if (base) return base
  return list.reduce((best, s) => ((s.Stops?.length || 0) > (best.Stops?.length || 0) ? s : best), list[0])
}

/** 同方向多組時的名稱：子路線名（重複時加業者）；name：名稱物件 → 目前語言的字 */
export function subLabel(s, list, routeName, name) {
  const of = (x) => name(x.SubRouteName) || routeName
  const base = of(s)
  const op = list.filter((x) => of(x) === base).length > 1 ? (s.Operators || []).map((o) => name(o.OperatorName)).filter(Boolean).join('、') : ''
  return op ? `${base}（${op}）` : base
}
