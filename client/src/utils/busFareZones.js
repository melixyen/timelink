/**
 * 路線頁站牌清單的段次緩衝區（public_bus_fare/zones）：對到目前顯示的這組站序（子路線＋方向＋變體）。
 * 緩衝區的起迄站序要都在這組站序上、站名也要對得上（後端站名是中文）才標，對不上的整個緩衝區不標
 * （共同經營的變體站序可能不同；寧可不標也不要標錯）。
 */

/**
 * @param {object} data  public_bus_fare/zones 的 data
 * @param {object} sub   public_bus_route/detail 的一個子路線（SubRouteUID、Direction、Stops）
 * @returns {{ zones: Array<{ from, to, fromName, toName }>, marks: Map<number, { start: boolean, end: boolean }> }}
 *   marks：站在清單裡的索引 → 在緩衝區裡（start／end＝緩衝區的第一、最後一站）
 */
export function zoneMarks(data, sub) {
  const marks = new Map()
  const zones = []
  if (!data || !sub) return { zones, marks }
  const hit = (data.SubRoutes || []).find((s) => s.SubRouteUID === sub.SubRouteUID && s.Direction === sub.Direction)
  const stops = sub.Stops || []
  const idxOf = (seq) => stops.findIndex((x) => x.StopSequence === seq)
  for (const z of hit?.BufferZones || []) {
    const a = idxOf(z.FromStopSequence)
    const b = idxOf(z.ToStopSequence)
    if (a < 0 || b < 0 || b < a) continue
    const nameOk = (i, name) => !name || stops[i].StopName?.Zh_tw === name
    if (!nameOk(a, z.FromStopName) || !nameOk(b, z.ToStopName)) continue
    zones.push({ from: a, to: b, fromName: stops[a].StopName, toName: stops[b].StopName })
    for (let i = a; i <= b; i++) {
      const m = marks.get(i) || { start: false, end: false }
      if (i === a) m.start = true
      if (i === b) m.end = true
      marks.set(i, m)
    }
  }
  return { zones, marks }
}
