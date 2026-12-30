/**
 * 第三版結果頁上方的條件文字（手機藍色帶子、桌機結果標題、1280 面板標題共用）：
 *   旅客模式：「12/17（四）08:00 出發」——日期是從今天起七天內星期和查詢相同的那一天
 *   列首班、末班：「12/17（四）末班車」——日期是營運日，半夜查前一天的就寫前一天
 *   研究模式：「星期四 07:00～10:00 出發」
 * 時刻以後端回的 search_time 為準（首末班車改起點時仍寫使用者查的時刻）
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSearch } from '@/composables/useSearchPage'
import { serviceNow } from '@/utils/serviceDay'

/** 從今天起七天內，星期是 week 的那一天（今天就是今天） */
export function dateOfWeek(week, now = new Date()) {
  const w = Number(week)
  const diff = (((w - now.getDay()) % 7) + 7) % 7
  return { date: new Date(now.getFullYear(), now.getMonth(), now.getDate() + diff), diff }
}

export function useSearchText() {
  const { t } = useI18n()
  const search = useSearch()

  const byText = computed(() =>
    search.day ? '' : (search.meta?.by || search.form.by) === 'arr' ? t('search.result.byArrShort') : t('search.result.byDepShort'),
  )

  /** 日期（旅客）或星期（研究）＋時刻 */
  const when = computed(() => {
    const form = search.form
    const week = search.meta?.week ?? form.week
    if (search.day || search.meta?.search_time || (search.isTraveler && !search.meta)) {
      const { date } = dateOfWeek(week, search.day ? serviceNow() : undefined)
      const time = search.day ? t(`trip.day.${search.day}`) : search.meta?.search_time || form.time
      return {
        date: t('v3.band.date', { m: date.getMonth() + 1, d: date.getDate(), wd: t(`v3.wdShort.${date.getDay()}`) }),
        time,
      }
    }
    return { date: t(`week.${week}`), time: `${form.start}～${form.end}` }
  })

  const count = computed(() => search.visibleJourneys.length)

  /** 一整行：12/17（四）08:00 出發・研究模式・4 種方案（旅客模式不寫模式） */
  const line = computed(() => {
    const parts = [[when.value.date, when.value.time, byText.value].filter(Boolean).join(' ')]
    if (!search.isTraveler) parts.push(t('search.mode.research'))
    if (search.searched && !search.loading) parts.push(t('v3.band.count', { n: count.value }))
    return parts.join('・')
  })

  return { when, byText, count, line }
}
