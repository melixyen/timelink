/**
 * 分享一個方案（結果頁的卡片，旅程與軌道運輸共用）：組出看得懂的文字與連結，以及打開連結時找回那個方案。
 *   share(journey)  手機支援系統分享時直接打開；不支援、在電腦、或連結裡有座標要先提醒時，開 ShareSheet（sheet 是它的內容）
 *   take()          網址帶 j 時從查到的方案找出來，回傳第幾個（沒有是 -1）；notes、lost 是要寫給打開的人看的話。
 *                   分享的那一班後來在另一張卡片找到時（前後班次），叫 onMoved(原本那張, 找到的那張)
 */
import { computed, reactive, shallowRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { farText } from '@/ai/cards'
import { useJourneyView } from '@/composables/useJourneyView'
import { usePublicInfoStore } from '@/stores/publicInfo'
import { isBusLeg } from '@/utils/busLeg'
import { dayOffset } from '@/utils/format'
import { dateOfWeek, serviceNow } from '@/utils/serviceDay'
import { nearRoute } from '@/utils/nearTrip'
import { addDays, findShared, isoDate, parseDate, shareKey, shareSeeds } from '@/utils/shareTrip'

const isPoint = (end) => String(end?.StationUID || '').startsWith('GEO-')

export function useShareTrip({ page, search, dayBase, isMobile, near, onMoved }) {
  const route = useRoute()
  const router = useRouter()
  const v = useJourneyView()
  const { t } = v
  const infoStore = usePublicInfoStore()

  const dateText = (d) => t('v3.band.date', { m: d.getMonth() + 1, d: d.getDate(), wd: t(`v3.wdShort.${d.getDay()}`) })
  /** 查詢的那一天（從今天起七天內），和結果上方寫的同一天 */
  const queryDate = () => dateOfWeek(search.meta?.week ?? search.form.week, search.day ? serviceNow() : undefined).date
  const offsetOf = (journey) => (journey ? dayOffset(dayBase.value, journey.DepartureMinute) : 0)

  /* ---------- 分享出去 ---------- */
  /** 沒有名稱的座標（目前位置、地圖上的一點）對收到的人沒有意義：改寫上下車的車站、站牌 */
  const nameless = (end) => isPoint(end) && !v.nameOf(end.StationName)

  function rideText(leg) {
    const bus = isBusLeg(leg)
    const system = infoStore.systemName(v.systemOf(leg))
    const rail = v.isRail(leg)
    const label = bus ? v.legLineName(leg) : rail ? [v.systemOf(leg) === 'THSR' && system, v.plateText(leg)].filter(Boolean).join(' ') : [system, v.legLineName(leg)].filter(Boolean).join(' ')
    const about = bus ? `${t('bus.od.about')} ` : ''
    return `${label}　${v.placeName(leg.From)} ${about}${leg.DepartureTime} → ${v.placeName(leg.To)} ${about}${leg.ArrivalTime}`
  }

  function textOf(journey) {
    const legs = v.legsOf(journey)
    const rides = legs.filter((l) => l.Type === 'ride')
    const [a, b] = [legs[0]?.From, legs.at(-1)?.To]
    const from = v.placeName(nameless(a) ? rides[0]?.From : a)
    const to = v.placeName(nameless(b) ? rides.at(-1)?.To : b)
    const date = search.isTraveler ? dateText(addDays(queryDate(), offsetOf(journey))) : t(`week.${(Number(search.meta?.week ?? search.form.week) + offsetOf(journey) + 7) % 7}`)
    const about = (leg) => (isBusLeg(leg) ? `${t('bus.od.about')} ` : '')
    const days = Math.floor(journey.ArrivalMinute / 1440) - Math.floor(journey.DepartureMinute / 1440)
    const arr = `${about(rides.at(-1))}${journey.ArrivalTime}${days > 0 ? ` ${t('journey.dayNext', { n: days })}` : ''}`
    const sum = [`${about(rides[0])}${journey.DepartureTime} → ${arr}`, v.formatDuration(journey.TravelMinutes), v.fareTotal(journey)].filter(Boolean).join('・')
    return [`${from} → ${to}　${date}`, v.viaText(journey), sum, ...legs.flatMap((l) => (l.Type === 'ride' ? rideText(l) : l.Far ? farText(l.Meters, l.Minutes) : []))].filter(Boolean).join('\n')
  }

  /** 連結：查詢條件照網址上的（表單可能改了還沒查），語言讓打開的人用自己的 */
  function urlOf(journey) {
    const { lang: _lang, card: _card, train: _train, ...query } = route.query
    query.j = shareKey(journey)
    if (search.isTraveler) query.on = isoDate(queryDate())
    else delete query.on
    return new URL(router.resolve({ path: page.path, query }).href, window.location.href).href
  }

  const sheet = reactive({ open: false, name: '', text: '', url: '', note: '' })
  async function share(journey) {
    const legs = v.legsOf(journey)
    const points = [legs[0]?.From, legs.at(-1)?.To].filter(nameless).map((e) => v.placeName(e))
    const text = textOf(journey)
    Object.assign(sheet, { name: text.split('\n')[0], text, url: urlOf(journey), note: points.length ? t('share.point', { name: [...new Set(points)].join('、') }) : '' })
    if (isMobile.value && !sheet.note && typeof navigator.share === 'function') {
      try {
        await navigator.share({ title: sheet.name, text, url: sheet.url })
        return
      } catch (e) {
        if (e?.name === 'AbortError') return // 使用者取消
      }
    }
    sheet.open = true
  }

  /* ---------- 打開連結 ---------- */
  const got = shallowRef(null)
  function take() {
    const hit = search.failure ? null : findShared(search.visibleJourneys, route.query.j)
    const list = search.visibleJourneys
    got.value = hit && { ...hit, journey: list[hit.index] || null, on: search.isTraveler ? parseDate(route.query.on) : null }
    // 分享的是換過的前後班次，或這次排在別班後面：同一種走法的卡片（對號車、區間車各一張）再找一次那一班
    if (hit && !hit.exact && hit.index >= 0) seek(got.value, String(route.query.j), shareSeeds(list, route.query.j, nearRoute).map((i) => list[i]))
    return hit ? hit.index : -1
  }
  async function seek(now, key, seeds) {
    for (const journey of seeds) {
      const ok = await near.seek(journey, key)
      if (got.value !== now) return
      if (!ok) continue
      got.value = { ...now, journey, exact: true, sought: true }
      if (journey !== now.journey) onMoved(now.journey, journey)
      return
    }
    got.value = { ...now, sought: true }
  }
  const found = computed(() => !!got.value?.journey)
  const clear = () => (got.value = null)

  const past = computed(() => {
    const on = got.value?.on
    const now = queryDate()
    if (!on || on >= now) return ''
    const n = offsetOf(got.value.journey)
    return t('share.past', { old: dateText(addDays(on, n)), now: dateText(addDays(now, n)) })
  })
  /** 那張卡片上要寫的話 */
  const notes = computed(() => (got.value?.journey ? [got.value.exact || !got.value.sought ? '' : t('share.near', { time: got.value.time }), past.value].filter(Boolean) : []))
  const notesOf = (journey) => (journey && got.value?.journey === journey ? notes.value : [])
  /** 走法也找不到了：寫在結果上方 */
  const lost = computed(() => (got.value && !got.value.journey && search.searched && !search.loading ? [t('share.gone'), past.value].filter(Boolean).join(' ') : ''))

  return { share, sheet, take, clear, found, notesOf, lost }
}
