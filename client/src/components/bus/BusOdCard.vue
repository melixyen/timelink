<script setup>
/**
 * 起訖查詢的一個方案（比照軌道的直式方案卡：上方大字時間與摘要，下面依序列出各段；Melix：路由一律縱向）。
 * - 乘車段畫成「車頭卡」：路線號、往哪裡、站數與估計分鐘、這段全票、營運時段（不到 4 小時標「限時段」）；點下去進路線頁（hl 上車、to 下車）
 * - 換車：同一站牌直接標「轉乘」；換到對向等不同站牌時中間是步行段
 * - 同一段可以搭的其他路線（Alternatives）列在車頭卡下面，各自連到路線頁
 * 時間都是依站間距離的估計值（不看時刻），標「約」與「推算」
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import V3Icon from '@/components/V3Icon.vue'
import { busName, useBusStore } from '@/stores/bus'
import { odFareTotal, odLegFare, odLegRoute, odServiceText } from '@/utils/busOd'
import { formatFare } from '@/utils/format'

const props = defineProps({
  journey: { type: Object, required: true },
  index: { type: Number, default: 0 },
  active: { type: Boolean, default: false },
})
const { t } = useI18n()
const bus = useBusStore()

const total = computed(() => odFareTotal(props.journey, formatFare))
const kindText = computed(() => (props.journey.Kind === 'direct' ? t('bus.od.direct') : t('bus.od.transferN', { n: props.journey.Transfers || 1 })))

/** 卡片的列：stop（站）、ride（乘車段）、walk（步行）；換車的站只出現一次 */
const rows = computed(() => {
  const out = []
  const legs = props.journey.Legs || []
  legs.forEach((l, i) => {
    if (l.Type === 'walk') {
      out.push({ type: 'walk', leg: l, key: `w${i}`, end: i === legs.length - 1, start: i === 0 })
      return
    }
    const prev = out[out.length - 1]
    if (prev && prev.type === 'stop' && prev.uid === l.From.StopUID) prev.transfer = true
    else out.push({ type: 'stop', uid: l.From.StopUID, name: busName(l.From.StopName), key: `s${i}`, transfer: out.some((r) => r.type === 'ride') })
    out.push({ type: 'ride', leg: l, key: `r${i}` })
    out.push({ type: 'stop', uid: l.To.StopUID, name: busName(l.To.StopName), key: `t${i}` })
  })
  return out
})

function fareText(leg) {
  const f = odLegFare(props.journey, leg)
  if (f.noSale) return t('bus.fare.noSale')
  if (f.price === null) return t('bus.fare.none')
  return f.prices ? f.prices.map((p) => formatFare(p)).join('／') : formatFare(f.price)
}
function altList(leg) {
  return leg.Alternatives || []
}
function altMore(leg) {
  return Math.max(0, (leg.AlternativesTotal || 0) - altList(leg).length)
}
</script>

<template>
  <article class="bod-card" :class="{ 'is-active': active, 'is-limited': journey.Limited }" :aria-label="t('bus.od.planN', { n: index + 1 })">
    <header class="bod-card__hd">
      <div class="bod-card__time">
        <span class="bod-card__about">{{ t('bus.od.about') }}</span>
        <b>{{ journey.EstMinutes }}</b>
        <span class="bod-card__unit">{{ t('bus.od.min') }}</span>
      </div>
      <div class="bod-card__sum">
        <span>{{ t('bus.stopsN', { n: journey.Stops }) }}</span>
        <span>{{ journey.Km }} km</span>
        <span v-if="total.text" class="bod-card__fare">{{ t('journey.fare') }} <b>{{ total.text }}</b></span>
        <span v-else-if="total.missing" class="bod-card__nofare">{{ t('journey.fareIncomplete') }}</span>
      </div>
      <div class="bod-card__tags">
        <span class="bus-tag" :class="journey.Kind === 'direct' ? 'is-direct' : 'is-xfer'">{{ kindText }}</span>
        <span v-for="tag in journey.Tags" :key="tag" class="bus-tag is-best">{{ t(`bus.od.tag.${tag}`) }}</span>
        <span v-if="journey.Limited" class="bus-tag is-warn">{{ t('bus.od.limited') }}</span>
      </div>
    </header>

    <ol class="bod-legs">
      <template v-for="r in rows" :key="r.key">
        <li v-if="r.type === 'stop'" class="bod-stop" :class="{ 'is-xfer': r.transfer }">
          <span class="bod-rail" aria-hidden="true"><i /></span>
          <RouterLink :to="`/bus/stop/${r.uid}`" class="bod-stop__name">{{ r.name }}</RouterLink>
          <span v-if="r.transfer" class="bus-tag is-xfer">{{ t('bus.od.transfer') }}</span>
        </li>
        <li v-else-if="r.type === 'walk'" class="bod-walk">
          <span class="bod-rail is-walk" aria-hidden="true"><i /></span>
          <span class="bod-walk__text">
            <V3Icon name="walk" :size="14" />
            {{ t('bus.od.walk', { m: r.leg.Meters, min: r.leg.Minutes }) }}
            <small v-if="r.start">{{ t('bus.od.walkTo', { name: busName(r.leg.To) }) }}</small>
          </span>
        </li>
        <li v-else class="bod-ride">
          <span class="bod-rail is-ride" :class="{ 'is-thb': r.leg.Scope === 'THB' }" aria-hidden="true"><i /></span>
          <div class="bod-ride__body">
            <RouterLink :to="odLegRoute(r.leg)" class="bod-front" :class="{ 'is-thb': r.leg.Scope === 'THB' }">
              <span class="bod-front__no" :class="{ 'is-long': busName(r.leg.RouteName).length > 5 }">{{ busName(r.leg.RouteName) }}</span>
              <span class="bod-front__main">
                <span class="bod-front__to">{{ t('bus.toward', { name: busName(r.leg.Headsign) }) }}</span>
                <span class="bod-front__meta">
                  {{ t('bus.stopsN', { n: r.leg.Stops }) }}・{{ t('bus.od.aboutMin', { n: r.leg.EstMinutes }) }}
                  <span class="bus-tag is-city">{{ bus.scopeLabel(r.leg.Scope) }}</span>
                </span>
                <span class="bod-front__svc" :class="{ 'is-limited': r.leg.Service?.Limited }">
                  <template v-if="odServiceText(r.leg.Service)">{{ t('bus.od.service', { time: odServiceText(r.leg.Service) }) }}</template>
                  <span v-if="r.leg.Service?.Limited" class="bus-tag is-warn">{{ t('bus.od.limited') }}</span>
                </span>
              </span>
              <span class="bod-front__fare">
                <small>{{ t('journey.fare') }}</small>
                <b>{{ fareText(r.leg) }}</b>
              </span>
              <V3Icon name="chevr" :size="14" class="bod-front__go" />
            </RouterLink>
            <p v-if="altList(r.leg).length" class="bod-alt">
              <span class="bod-alt__lab">{{ t('bus.od.also') }}</span>
              <RouterLink v-for="a in altList(r.leg)" :key="a.RouteUID" :to="odLegRoute(a)" class="bod-alt__no" :class="{ 'is-limited': a.Service?.Limited }">
                {{ busName(a.RouteName) }}
              </RouterLink>
              <span v-if="altMore(r.leg)" class="bod-alt__more">{{ t('bus.od.alsoMore', { n: altMore(r.leg) }) }}</span>
            </p>
          </div>
        </li>
      </template>
    </ol>
  </article>
</template>

<style scoped>
.bod-card {
  background: #fff;
  border-radius: 14px;
  padding: 12px 12px 8px;
  box-shadow: 0 1px 0 var(--v3-line), 0 4px 14px rgba(15, 40, 80, 0.06);
  scroll-margin-top: 72px;
}
.bod-card.is-active {
  box-shadow: 0 0 0 2.5px var(--v3-yellow), 0 4px 14px rgba(15, 40, 80, 0.08);
}
.bod-card__hd {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 4px 12px;
  padding-bottom: 8px;
  border-bottom: 1px solid var(--v3-line);
}
.bod-card__time {
  color: var(--v3-navy);
}
.bod-card__time b {
  font: 700 30px/1 var(--v3-num);
  margin: 0 2px;
}
.bod-card__about,
.bod-card__unit {
  font-size: 13px;
  font-weight: 700;
}
.bod-card__sum {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 10px;
  font-size: 13px;
  color: var(--v3-text-2);
}
.bod-card__fare b {
  font: 700 16px/1 var(--v3-num);
  color: var(--v3-text);
}
.bod-card__nofare {
  color: var(--v3-text-3);
}
.bod-card__tags {
  flex-basis: 100%;
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.bus-tag.is-direct {
  background: var(--v3-navy);
  color: #fff;
}
.bus-tag.is-xfer {
  background: #fff1cf;
  color: #8a5a00;
}
.bus-tag.is-best {
  background: var(--v3-yellow);
  color: var(--v3-navy);
}
.bod-legs {
  list-style: none;
  margin: 6px 0 0;
  padding: 0;
}
.bod-legs > li {
  position: relative;
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
/* 左側縱向路線條：站是圓點，乘車段是實線（公路客運暗紅），步行是虛線 */
.bod-rail {
  flex: none;
  align-self: stretch;
  position: relative;
  width: 18px;
}
.bod-rail i {
  position: absolute;
  left: 50%;
  top: 0;
  bottom: 0;
  transform: translateX(-50%);
}
.bod-stop .bod-rail i {
  top: 50%;
  width: 12px;
  height: 12px;
  margin-top: -6px;
  border: 3px solid var(--v3-navy);
  border-radius: 50%;
  background: #fff;
}
.bod-stop.is-xfer .bod-rail i {
  border-color: #c98a00;
}
.bod-rail.is-ride i {
  width: 5px;
  border-radius: 3px;
  background: var(--v3-navy);
}
.bod-rail.is-ride.is-thb i {
  background: #8b1e1e;
}
.bod-rail.is-walk i {
  width: 0;
  border-left: 3px dotted var(--v3-text-3);
}
.bod-stop {
  min-height: 34px;
}
.bod-stop__name {
  min-width: 0;
  font-size: 15px;
  font-weight: 700;
  color: var(--v3-text);
  text-decoration: none;
  overflow-wrap: anywhere;
}
.bod-stop__name:hover {
  text-decoration: underline;
}
.bod-walk {
  min-height: 30px;
}
.bod-walk__text {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 2px 6px;
  font-size: 13px;
  color: var(--v3-text-2);
}
.bod-walk__text small {
  color: var(--v3-text-3);
}
.bod-ride__body {
  flex: 1;
  min-width: 0;
  padding: 4px 0 6px;
}
.bod-front {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  border-radius: 10px;
  background: linear-gradient(180deg, #f7f9fc, #e9eef6);
  border: 1px solid var(--v3-line);
  border-left: 5px solid var(--v3-navy);
  color: inherit;
  text-decoration: none;
}
.bod-front.is-thb {
  border-left-color: #8b1e1e;
}
.bod-front:hover {
  background: #f1f5fb;
}
.bod-front:focus-visible {
  outline: 2.5px solid var(--v3-blue);
  outline-offset: 2px;
}
.bod-front__no {
  flex: none;
  min-width: 56px;
  max-width: 34%;
  padding: 4px 6px;
  border-radius: 8px;
  background: var(--v3-navy);
  color: #fff;
  font: 700 19px/1.1 var(--v3-num);
  text-align: center;
  overflow-wrap: anywhere;
}
.bod-front.is-thb .bod-front__no {
  background: #8b1e1e;
}
.bod-front__no.is-long {
  font-size: 15px;
}
.bod-front__main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.bod-front__to {
  font-size: 14px;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.bod-front__meta,
.bod-front__svc {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  font-size: 12.5px;
  color: var(--v3-text-2);
}
.bod-front__svc {
  color: var(--v3-text-3);
}
.bod-front__fare {
  flex: none;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  font-size: 11px;
  color: var(--v3-text-3);
}
.bod-front__fare b {
  font: 700 16px/1.2 var(--v3-num);
  color: var(--v3-text);
  white-space: nowrap;
}
.bod-front__go {
  flex: none;
  color: var(--v3-text-3);
}
.bod-alt {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 6px;
  margin: 6px 0 0;
  font-size: 12.5px;
  color: var(--v3-text-3);
}
.bod-alt__no {
  padding: 1px 7px;
  border-radius: 6px;
  background: #e6eefb;
  color: var(--v3-blue-dk);
  font: 700 13px/1.5 var(--v3-num);
  text-decoration: none;
}
.bod-alt__no.is-limited {
  background: var(--v3-bg);
  color: var(--v3-text-2);
}
.bod-alt__no:focus-visible {
  outline: 2px solid var(--v3-blue);
  outline-offset: 1px;
}
@media (max-width: 360px) {
  .bod-front {
    flex-wrap: wrap;
  }
  .bod-front__fare {
    flex-direction: row;
    gap: 4px;
    align-items: baseline;
  }
}
</style>
