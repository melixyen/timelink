<script setup>
/**
 * 起訖兩塊站牌（EndField）、中間的經由站（vias 開放時，按「＋ 經由」一次多一格，最多三格）與對調鈕，旅程、軌道運輸、公車客運（起訖）的表單共用。欄位名稱與起訖選擇器由查詢頁提供（useSearchPage、EndPicker）；
 * 找哪幾種站、開放哪些選法、能不能只用文字比對由表單決定：沒有另外指定時只找車站、只開放車站選擇器、一定要選定一站。
 * 站牌不能直接打字，點了打開起訖選擇器（browse(side, end)），end 是這一端的讀寫與設定，選擇器上方的輸入框直接改這裡的值
 */
import { computed, inject, nextTick, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import EndField from '@/components/EndField.vue'
import V3Icon from '@/components/V3Icon.vue'
import { sideLabel, useSearchPage } from '@/composables/useSearchPage'
import { tripCodes } from '@/utils/tripEnd'
import { dropVia, flipVias, noVias, VIA_MAX, VIAS, viaSlots } from '@/utils/via'

const props = defineProps({
  /** 查詢表單：from、to 是代碼；開放模糊比對時還有 fromText、toText */
  form: { type: Object, required: true },
  /** uses、ways、fuzzy 見 EndField */
  uses: { type: Object, default: () => ({ rail: true, bus: false }) },
  ways: { type: Array, default: () => ['stations'] },
  fuzzy: { type: Boolean, default: false },
  /** (side) => 只打了字的那一端，上次查詢實際用的地方 { code, name } */
  used: { type: Function, default: () => null },
  /** 欄位名稱：t(`${endKey}.from`)、t(`${endKey}.to`)；沒有給時照查詢頁的 */
  endKey: { type: String, default: '' },
  /** 代碼的寫法，見 EndField；沒有給時是旅程、軌道運輸的 */
  codes: { type: Object, default: undefined },
  /** (side) => 選定的地方叫什麼，見 EndField 的 name */
  names: { type: Function, default: () => null },
  /** 按了尋找、還有一端沒有輸入：沒輸入的那一端加紅框 */
  missing: { type: Boolean, default: false },
  /** 可以加經由站；form 要有 utils/via.js 的欄位 */
  vias: { type: Boolean, default: false },
})
/** locked('from'|'to', 代碼, 名稱)：在欄位裡選定了 */
const emit = defineEmits(['locked'])

const { t } = useI18n()
const page = useSearchPage()
/** browse('from'|'to'|'via1'…, end)：打開起訖選擇器，見 EndPicker */
const browse = inject('browseStations')

/** 打的字：一定要選定時不進表單，只留在畫面上 */
const words = props.fuzzy ? props.form : reactive({ fromText: '', toText: '', ...noVias() })

const label = (side) => sideLabel(t, props.endKey || page.endKey, side, props.form)
/** 一端給選擇器的東西：代碼與打的字可以讀寫，其他是這一端的設定 */
function endOf(side) {
  return reactive({
    side,
    code: computed({ get: () => props.form[side], set: (v) => (props.form[side] = v) }),
    text: computed({ get: () => words[`${side}Text`], set: (v) => (words[`${side}Text`] = v) }),
    label: computed(() => label(side)),
    uses: computed(() => props.uses),
    ways: computed(() => props.ways),
    fuzzy: computed(() => props.fuzzy),
    radius: computed(() => props.form.r || 0),
    used: computed(() => props.used(side)),
    codes: computed(() => props.codes || tripCodes),
    name: computed(() => props.names(side)),
    locked: (code, name) => emit('locked', side, code, name),
  })
}
const ends = Object.fromEntries(['from', 'to', ...(props.vias ? VIAS : [])].map((side) => [side, endOf(side)]))
const slots = computed(() => (props.vias ? viaSlots(props.form) : []))
const sides = computed(() => ['from', ...slots.value, 'to'])

/** 經由站的格子重排：代碼在表單裡；一定要選定時打的字只在畫面上，跟著排 */
function setVias(make) {
  const { form } = props
  const next = make({ ...form, ...Object.fromEntries(VIAS.map((k) => [`${k}Text`, words[`${k}Text`]])) })
  for (const k of VIAS) words[`${k}Text`] = next[`${k}Text`]
  for (const k of VIAS) form[k] = next[k]
  form.vias = next.vias
}
/** 多一格，直接打開它的選擇器 */
function addVia() {
  const side = VIAS[props.form.vias]
  props.form.vias += 1
  nextTick(() => browse(side, ends[side]))
}

function exchange() {
  const { form } = props
  Object.assign(form, { from: form.to, to: form.from })
  Object.assign(words, { fromText: words.toText, toText: words.fromText })
  if (props.vias) setVias(flipVias)
}
</script>

<template>
  <div class="ends">
    <template v-for="side in sides" :key="side">
      <div v-if="side === 'to' && vias && form.vias < VIA_MAX" class="ends__add">
        <button type="button" :aria-label="t('via.add')" :title="t('via.add')" @click="addVia"><V3Icon name="plus" :size="13" />{{ t('via.name') }}</button>
      </div>
      <EndField
        v-model:code="form[side]"
        v-model:text="words[`${side}Text`]"
        :label="label(side)"
        :uses="uses"
        :fuzzy="fuzzy"
        :radius="form.r"
        :used="used(side)"
        :codes="codes"
        :name="names(side)"
        :missing="missing && !slots.includes(side)"
        :removable="slots.includes(side)"
        @browse="browse(side, ends[side])"
        @locked="(code, name) => emit('locked', side, code, name)"
        @remove="setVias((f) => dropVia(f, side))"
      />
    </template>
    <button type="button" class="ends__swap" :aria-label="t('search.exchange')" :title="t('search.exchange')" @click="exchange"><V3Icon name="swap" :size="18" /></button>
  </div>
</template>

<style scoped>
.ends {
  position: relative;
  display: grid;
  gap: 12px;
}
/* 對調鈕壓在起點站牌的右下角，站名那排的右邊留給清除鈕；起點的細條讓出它的位置 */
.ends > :first-child :deep(.endf__strip) {
  padding-right: 52px;
}
/* 「＋ 經由」：最後一格和終點中間的小按鈕，兩塊站牌之間只多一點點高度；手指按得到的範圍比看到的大 */
.ends__add {
  display: grid;
  justify-items: center;
  height: 26px;
  margin: -5px 0;
}
.ends__add button {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 26px;
  padding: 0 12px 0 9px;
  border: 1px solid #9db8dc;
  border-radius: 13px;
  background: #fff;
  color: var(--v3-blue-dk);
  font: inherit;
  font-size: 12.5px;
  font-weight: 700;
  white-space: nowrap;
  cursor: pointer;
}
.ends__add button::after {
  content: '';
  position: absolute;
  inset: -9px -12px;
}
.ends__add button:hover {
  background: #eef4fc;
}
.ends__add button:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.ends__swap {
  position: absolute;
  top: 51px;
  right: 6px;
  z-index: 2;
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border: 3px solid #fff;
  border-radius: 50%;
  background: var(--v3-navy);
  color: var(--v3-yellow);
  box-shadow: 0 2px 6px rgba(11, 28, 54, 0.3);
  cursor: pointer;
}
.ends__swap:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
</style>
