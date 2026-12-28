<script setup>
/**
 * 選站視窗（StationPicker）裡一條公車路線的站牌，點一站就選好。車在這一站只能上車或只能下車時，不能當終點或起點的站變淡、點不了。
 *   手機、平板一次看一個方向，上面切換；電腦（both）兩個方向並排。同方向有好幾組站序（子路線）時多一排
 * 畫出來是幾個並排的元素，放進直向的 flex 容器用：站牌清單（.option-list）吃滿剩下的高度、自己捲動
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBusSaved } from '@/composables/useBusSaved'
import { busAltName, busName, useBusStore } from '@/stores/bus'
import { apiErrorText } from '@/utils/apiError'
import { canAlight, canBoard } from '@/utils/busBoardPick'
import { routeDirs, subKey, subLabel } from '@/utils/busDirs'

const props = defineProps({
  /** { RouteUID, RouteName, Scope } */
  route: { type: Object, required: true },
  /** 選的是起點（from）還是終點（to） */
  side: { type: String, default: 'from' },
  /** 標示出來的站牌（StopUID） */
  current: { type: String, default: '' },
  /** 選定的公車站位 { keys: ['TPE|1234', …], stop: StopUID }：屬於它的站牌都標出來（起訖選擇器的選取狀態） */
  marks: { type: Object, default: null },
  both: { type: Boolean, default: false },
})
/** 看哪個方向（Direction）；null＝有標示站牌的那一個，都沒有就是第一個 */
const dir = defineModel('dir', { type: Number, default: null })
/** choose(站牌, 方向)；back：回到全部路線 */
const emit = defineEmits(['choose', 'back'])

const { t } = useI18n()
const bus = useBusStore()
const saved = useBusSaved()

const detail = ref(null)
const error = ref('')
/** 每個方向看哪一組站序：{ 方向: subKey }，沒有的是代表的那一組 */
const subs = ref({})
async function load() {
  const uid = props.route.RouteUID
  detail.value = bus.peekRoute(uid) || null
  error.value = ''
  subs.value = {}
  try {
    const d = detail.value || (await bus.getRoute(uid))
    if (uid !== props.route.RouteUID) return
    detail.value = d
    const r = d.Route
    saved.addRecent('route', { id: uid, scope: r.Scope, name: r.RouteName || null, from: r.DepartureStopName || null, to: r.DestinationStopName || null })
  } catch (e) {
    if (uid === props.route.RouteUID) error.value = apiErrorText(e)
  }
}
watch(() => props.route.RouteUID, load, { immediate: true })

const dirs = computed(() => routeDirs(detail.value))
/** 這一支站牌要標出來：是標示的那一支，或屬於選定的站位（範圍取 StopUID 的前三碼） */
function isOn(stop) {
  if (props.current && stop.StopUID === props.current) return true
  const m = props.marks
  if (!m) return false
  return stop.StopUID === m.stop || (!!stop.StationID && m.keys.includes(`${stop.StopUID.slice(0, 3)}|${stop.StationID}`))
}
const has = (s) => s.Stops.some(isOn)
const subOf = (g) => g.list.find((s) => subKey(s) === subs.value[g.dir]) || (has(g.main) ? g.main : g.list.find(has)) || g.main
const at = computed(() => dirs.value.find((g) => g.dir === dir.value) || dirs.value.find((g) => g.list.some(has)) || dirs.value[0])
const cols = computed(() =>
  (props.both ? dirs.value : dirs.value.filter((g) => g === at.value)).map((g) => {
    const sub = subOf(g)
    const can = props.side === 'to' ? canAlight : canBoard
    return { ...g, sub, stops: sub.Stops.map((stop, index) => ({ index, stop, ok: can(sub.Stops, index) })) }
  }),
)
const toward = (s) => t('bus.toward', { name: busName(s.Stops[s.Stops.length - 1]?.StopName) })
const labelOf = (s, g) => subLabel(s, g.list, busName(props.route.RouteName), busName)

/* 換路線、換方向時停在標示的站牌，沒有就回到最上面 */
const lists = ref([])
async function settle() {
  await nextTick()
  for (const box of lists.value) {
    const row = box.querySelector('.option.active')
    box.scrollTop = row ? row.offsetTop - box.offsetTop - (box.clientHeight - row.offsetHeight) / 2 : 0
  }
}
watch(() => [detail.value, at.value?.dir, subs.value, props.both], settle, { immediate: true })
</script>

<template>
  <div class="brs__head">
    <b>{{ busName(route.RouteName) }}</b>
    <span class="bus-tag" :class="{ 'is-thb': route.Scope === 'THB' }">{{ bus.scopeLabel(route.Scope) }}</span>
    <train-link v-if="!both" @click="emit('back')">{{ t('station.allRoutes') }}</train-link>
  </div>
  <p v-if="error" class="bus-msg is-error">
    {{ error }}
    <button type="button" class="bus-retry" @click="load">{{ t('bus.retry') }}</button>
  </p>
  <train-spinner v-else-if="!detail" block :text="t('common.loading')" />
  <template v-else>
    <div v-if="!both && dirs.length > 1" class="v3-seg brs__dirs" role="radiogroup">
      <button v-for="g in dirs" :key="g.dir" type="button" role="radio" :aria-checked="g === at ? 'true' : 'false'" :class="{ 'is-on': g === at }" @click="dir = g.dir">{{ toward(subOf(g)) }}</button>
    </div>
    <div class="brs__cols">
      <section v-for="g in cols" :key="g.dir" :aria-label="toward(g.sub)">
        <h3 v-if="both" class="brs__to">{{ toward(g.sub) }}</h3>
        <div v-if="g.list.length > 1" class="brs__subs" role="radiogroup">
          <button v-for="s in g.list" :key="subKey(s)" type="button" role="radio" :aria-checked="s === g.sub ? 'true' : 'false'" :class="{ 'is-on': s === g.sub }" @click="subs = { ...subs, [g.dir]: subKey(s) }">{{ labelOf(s, g) }}</button>
        </div>
        <div ref="lists" class="option-list">
          <button v-for="x in g.stops" :key="x.index" type="button" class="option" :class="{ active: isOn(x.stop) }" :aria-current="isOn(x.stop) ? 'true' : undefined" :disabled="!x.ok" @click="emit('choose', x.stop, g.dir)">
            <span class="seq">{{ x.index + 1 }}</span>
            <span class="brs__name">
              <span class="name">{{ busName(x.stop.StopName) || x.stop.StopUID }}</span>
              <span v-if="busAltName(x.stop.StopName)" class="en">{{ busAltName(x.stop.StopName) }}</span>
            </span>
            <span v-if="x.stop.City && x.stop.City !== route.Scope" class="brs__city">{{ bus.scopeLabel(x.stop.City) }}</span>
          </button>
        </div>
      </section>
    </div>
  </template>
</template>

<style scoped>
.brs__head {
  display: flex;
  align-items: center;
  gap: 8px;
}
.brs__head b {
  color: var(--v3-navy);
  font-size: 20px;
}
.brs__dirs {
  flex: none;
  grid-auto-flow: column;
  grid-auto-columns: minmax(0, 1fr);
}
.brs__dirs button {
  min-height: 40px;
  padding: 4px 6px;
  font-size: 13px;
  line-height: 1.2;
}
.brs__cols {
  flex: 1;
  display: flex;
  gap: 20px;
  min-height: 0;
}
.brs__cols > section {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}
.brs__to {
  margin: 0;
  color: var(--v3-blue-dk);
  font-size: 15px;
}
.brs__subs {
  flex: none;
  display: flex;
  gap: 6px;
  overflow-x: auto;
}
.brs__subs button {
  flex: none;
  min-height: 32px;
  padding: 2px 12px;
  border: 1px solid var(--v3-line);
  border-radius: 16px;
  background: #fff;
  color: inherit;
  font: inherit;
  font-size: 13px;
  cursor: pointer;
}
.brs__subs .is-on {
  border-color: var(--v3-navy);
  background: var(--v3-navy);
  color: #fff;
}
.brs__subs button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: -3px;
}
.option {
  flex-wrap: nowrap;
  align-items: center;
  min-height: 40px;
}
.option:disabled {
  opacity: 0.4;
  background: none;
  cursor: default;
}
.brs__name {
  flex: 1;
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0 8px;
  min-width: 0;
}
.brs__city {
  flex: none;
  color: var(--muted);
  font-size: 12px;
}
</style>
