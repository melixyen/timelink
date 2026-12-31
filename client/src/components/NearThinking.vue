<script setup>
/** 正在找前一班、後一班：蓋在卡片上的轉圈圈 */
</script>

<template>
  <div class="v3-think" role="status"><i aria-hidden="true" /><span>thinking</span></div>
</template>

<style scoped>
.v3-think {
  position: absolute;
  inset: 0;
  z-index: 2;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  background: rgba(255, 255, 255, 0.86);
  color: var(--v3-blue-dk);
  font-size: 15px;
  font-weight: 700;
}
.v3-think i {
  width: 38px;
  height: 38px;
  border: 4px solid #d3e0f2;
  border-top-color: var(--v3-blue);
  border-radius: 50%;
  animation: v3-think 0.8s linear infinite;
}
@keyframes v3-think {
  to {
    transform: rotate(360deg);
  }
}
</style>
