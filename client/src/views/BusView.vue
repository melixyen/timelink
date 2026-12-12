<script setup>
/**
 * 公車客運專區：預留給未來的公車、客運查詢，目前只顯示施工中。
 * 色系沿用 Train UI Frame（--train-ui-* 變數），和軌道運輸一致
 */
import { useI18n } from 'vue-i18n'

const { t } = useI18n()
</script>

<template>
  <div class="page">
    <train-card>
      <template #header>{{ t('nav.bus') }}</template>
      <train-empty icon="warning" :description="t('bus.wip')" />
    </train-card>
  </div>
</template>
