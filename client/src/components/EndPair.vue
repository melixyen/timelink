<script setup>
/**
 * 起訖兩塊站牌（EndField）與對調鈕，旅程、軌道運輸、公車客運（起訖）的表單共用。欄位名稱與選站的視窗由查詢頁提供（useSearchPage、EndPicker）；
 * 找哪幾種站、開放哪些選法、能不能只用文字比對由表單決定：沒有另外指定時只找車站、只開放車站選擇器、一定要選定一站
 */
import { inject, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import EndField from '@/components/EndField.vue'
import V3Icon from '@/components/V3Icon.vue'
import { useSearchPage } from '@/composables/useSearchPage'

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
})
/** locked('from'|'to', 代碼, 名稱)：在欄位裡選定了 */
const emit = defineEmits(['locked'])

const { t } = useI18n()
const page = useSearchPage()
/** browse('from'|'to', ways 的一種)，見 EndPicker */
const browse = inject('browseStations')

/** 打的字：一定要選定時不進表單，只留在畫面上 */
const words = props.fuzzy ? props.form : reactive({ fromText: '', toText: '' })

function exchange() {
  const { form } = props
  Object.assign(form, { from: form.to, to: form.from })
  Object.assign(words, { fromText: words.toText, toText: words.fromText })
}
</script>

<template>
  <div class="ends">
    <EndField
      v-for="side in ['from', 'to']"
      :key="side"
      v-model:code="form[side]"
      v-model:text="words[`${side}Text`]"
      :label="t(`${endKey || page.endKey}.${side}`)"
      :uses="uses"
      :ways="ways"
      :fuzzy="fuzzy"
      :radius="form.r"
      :used="used(side)"
      :codes="codes"
      :name="names(side)"
      @browse="(way) => browse(side, way)"
      @locked="(code, name) => emit('locked', side, code, name)"
    />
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
