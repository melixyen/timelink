<script setup>
/**
 * 車頭資訊卡：一段搭乘畫成列車正面（銀灰車身），手機版查詢結果用（桌機維持表格）。
 *
 *   ┌────────────────────┐
 *   │     往 苗栗         │ ← 行先牌（深色底琥珀色字，長的換行）
 *   ●══ 西部幹線 ══●       ← 主要路線色帶（兩端頭燈）
 *     [南迴線][海線]        ← 經過的其他路線：較矮的小色帶，依字數排在同一列
 *   停靠        票價       ← 小標籤在上一行
 *   2  [區間車 1127次] $22 ← 左下站數、右下票價，中間名牌（按下開停靠站與時刻）
 *   └────────────────────┘
 *
 * 只負責排版，要顯示的文字都由外部算好傳入。
 */
const props = defineProps({
  /** 行先牌文字，例如「往 苗栗」 */
  sign: { type: String, default: '' },
  /** 主要路線名稱與代表色 */
  lineName: { type: String, default: '' },
  lineColor: { type: String, default: '#888888' },
  /** 經過的其他路線 [{ uid, name, color }] */
  otherLines: { type: Array, default: () => [] },
  /** 名牌文字：車種＋車次，沒有資料時是運輸類型（捷運、輕軌） */
  plate: { type: String, default: '' },
  /** 名牌按鈕的說明（查看停靠站與時刻） */
  plateTitle: { type: String, default: '' },
  stopsLabel: { type: String, default: '' },
  /** 停靠站數（數字），沒有時不顯示 */
  stops: { type: [Number, String], default: '' },
  fareLabel: { type: String, default: '' },
  /** 票價（已格式化），與前段同一張票時傳 joined */
  fare: { type: String, default: '' },
  fareJoined: { type: Boolean, default: false },
  fareTitle: { type: String, default: '' },
})

const emit = defineEmits(['open'])

/** 色帶上的字色：依路線色的亮度選深字或淺字 */
function textOn(hex) {
  const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim())
  if (!m) return '#fff'
  const n = parseInt(m[1], 16)
  const lin = (c) => {
    const v = c / 255
    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
  }
  const l = 0.2126 * lin((n >> 16) & 255) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255)
  return l > 0.4 ? '#1f1f1f' : '#ffffff'
}
</script>

<template>
  <div class="train-front">
    <div class="tf-sign">{{ props.sign || '—' }}</div>
    <div class="tf-band" :style="{ background: props.lineColor, color: textOn(props.lineColor) }">
      <span class="tf-light" aria-hidden="true"></span>
      <span class="tf-band__name">{{ props.lineName }}</span>
      <span class="tf-light" aria-hidden="true"></span>
    </div>
    <div v-if="props.otherLines.length" class="tf-sublines">
      <span
        v-for="o in props.otherLines"
        :key="o.uid"
        class="tf-subline"
        :style="{ background: o.color, color: textOn(o.color) }"
        >{{ o.name }}</span
      >
    </div>
    <div class="tf-bottom">
      <div class="tf-corner tf-corner--left">
        <template v-if="props.stops !== '' && props.stops != null">
          <span class="tf-label">{{ props.stopsLabel }}</span>
          <span class="tf-value">{{ props.stops }}</span>
        </template>
      </div>
      <button type="button" class="tf-plate" :title="props.plateTitle" :aria-label="`${props.plate}: ${props.plateTitle}`" @click="emit('open')">
        <span class="tf-plate__text">{{ props.plate }}</span>
      </button>
      <div class="tf-corner tf-corner--right" :title="props.fareTitle">
        <template v-if="props.fareJoined">
          <span class="tf-label">{{ props.fareLabel }}</span>
          <span class="tf-value is-joined" aria-hidden="true">==</span>
          <span v-if="props.fareTitle" class="sr-only">{{ props.fareTitle }}</span>
        </template>
        <template v-else-if="props.fare">
          <span class="tf-label">{{ props.fareLabel }}</span>
          <span class="tf-value">{{ props.fare }}</span>
        </template>
      </div>
    </div>
  </div>
</template>
