<script setup>
/**
 * 頁籤。items：[{ name, label, badge?, disabled? }]；v-model 是目前的 name。
 * badge：計數（例如筆數），畫成名稱右邊的實心小圓圈＋反白數字，和名稱分開，不會被看成名稱的一部分；0 也會顯示，不要時不給。
 * 各頁內容放在與 name 同名的 slot（#<name>），或用 default slot（slot props：{ active }）自己切換。
 * type：line（底線，預設）、card（膠囊）、box（方框：未選有線框、選中實心反白）
 */
defineProps({
  modelValue: { type: [String, Number], default: '' },
  items: { type: Array, default: () => [] },
  type: { type: String, default: 'line' },
})

const emit = defineEmits(['update:modelValue', 'change'])

function pick(item) {
  if (item.disabled) return
  emit('update:modelValue', item.name)
  emit('change', item.name)
}
</script>

<template>
  <div class="train-tabs" :class="`train-tabs--${type}`">
    <div class="train-tabs__nav" role="tablist">
      <button
        v-for="item in items"
        :key="item.name"
        type="button"
        role="tab"
        class="train-tabs__item"
        :class="{ 'is-active': item.name === modelValue, 'is-disabled': item.disabled }"
        :aria-selected="item.name === modelValue"
        :disabled="item.disabled"
        @click="pick(item)"
      >
        {{ item.label }}
        <span v-if="item.badge != null" class="train-tabs__badge">{{ item.badge }}</span>
      </button>
    </div>
    <div class="train-tabs__content">
      <slot :name="String(modelValue)" />
      <slot :active="modelValue" />
    </div>
  </div>
</template>
