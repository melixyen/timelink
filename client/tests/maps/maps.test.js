/**
 * 地圖共用層（src/maps/）：一層圖怎麼對到地圖上、圓的外框，以及 Google 那一家的載入（失敗可以再試、金鑰被拒會通知）與標記換算。
 * window、document 與 google.maps 換成假的
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { createLayer } from '../../src/maps/layer.js'
import { circleBox } from '../../src/maps/marks.js'
import { config } from '@/config'

config.googleMapsKey = 'test-key'
const { google } = await import('../../src/maps/google.js')

test('一層圖：新的加、變的改、沒了的拿掉，沒變的不動', () => {
  const log = []
  const layer = createLayer(
    (s) => {
      log.push(`加 ${s.id}`)
      return { update: (x) => log.push(`改 ${x.id}`), remove: () => log.push(`拿掉 ${s.id}`) }
    },
    ({ lat, mark }) => [lat, mark],
  )
  assert.equal(layer.sync([{ id: 'a', lat: 1, mark: 'tag' }, { id: 'b', lat: 2, mark: 'tag' }]), true)
  // 縮放時只換畫法：不算加減，小視窗才不會被關掉；頁面自己帶的欄位變了不用重畫
  log.length = 0
  assert.equal(layer.sync([{ id: 'a', lat: 1, mark: 'dot' }, { id: 'b', lat: 2, mark: 'tag', note: '換了' }]), false)
  assert.deepEqual(log, ['改 a'])
  log.length = 0
  assert.equal(layer.sync([{ id: 'b', lat: 2, mark: 'tag' }]), true)
  assert.deepEqual(log, ['拿掉 a'])
  assert.equal(layer.get('a'), undefined)
  assert.equal(layer.sync([]), true)
  assert.equal(layer.sync([]), false)
})

test('圓的外框：上下左右都剛好是半徑', () => {
  const at = { lat: 25.04, lng: 121.51 }
  const [a, b] = circleBox(at, 500)
  const m = (6378137 * Math.PI) / 180
  assert.ok(Math.abs((b.lat - at.lat) * m - 500) < 0.01)
  assert.ok(Math.abs((at.lng - a.lng) * m * Math.cos((at.lat * Math.PI) / 180) - 500) < 0.01)
})

test('Google：載入失敗可以再試；標記換算；金鑰被拒時通知，之後不再載入', async () => {
  const made = []
  class Shape {
    constructor(o) {
      this.o = o
      this.on = {}
      made.push(this)
    }
    addListener(name, fn) {
      this.on[name] = fn
      return { remove: () => delete this.on[name] }
    }
    setOptions(o) {
      Object.assign(this.o, o)
    }
    setMap(map) {
      this.o.map = map
    }
  }
  class Map extends Shape {
    constructor(el, o) {
      super(o)
    }
  }
  class InfoWindow extends Shape {
    close() {}
  }
  const classes = { Map, InfoWindow, Marker: class extends Shape {}, Polyline: class extends Shape {}, Circle: class extends Shape {}, LatLngBounds: class {} }
  const maps = { importLibrary: async () => classes, SymbolPath: { CIRCLE: 0 }, Point: class { constructor(x, y) { Object.assign(this, { x, y }) } }, event: {} }

  const scripts = []
  globalThis.window = globalThis
  globalThis.document = { createElement: () => ({}), head: { appendChild: (s) => scripts.push(s) } }

  const first = google.load('ja')
  assert.match(scripts[0].src, /language=ja/)
  scripts[0].onerror()
  await assert.rejects(first, /load/)

  const second = google.load('zh-TW')
  const again = google.load('zh-TW')
  assert.equal(scripts.length, 2) // 同時要兩次只下載一次
  window.google = { maps }
  window.__timelinkMapsReady()
  await Promise.all([second, again])

  const taps = []
  const map = google.create({}, { center: { lat: 1, lng: 2 }, zoom: 8, onTap: (p) => taps.push(p), onZoom() {}, onIdle() {} })
  made[0].on.click({ latLng: { lat: () => 3, lng: () => 4 } })
  const mark = { path: 'M0 0', fill: '#111', stroke: '#222', width: 1.5, label: { text: '台北', color: '#fff', y: -17 } }
  const m = map.marker({ lat: 25, lng: 121, title: '台北', z: 5, mark }, () => taps.push('標記'))
  made.at(-1).on.click()
  assert.deepEqual(taps, [{ lat: 3, lng: 4 }, '標記'])
  assert.deepEqual(m.native.o.position, { lat: 25, lng: 121 })
  assert.equal(m.native.o.label.text, '台北')
  assert.equal(m.native.o.icon.labelOrigin.y, -17)
  m.update({ lat: 25, lng: 121, z: 5, mark: { circle: 4.5, fill: '#fff', stroke: '#111', width: 3 } })
  assert.equal(m.native.o.icon.path, 0)
  assert.equal(m.native.o.label, null)
  m.remove()
  assert.equal(m.native.o.map, null)
  assert.equal(map.marker({ lat: 1, lng: 1, mark }).native.o.clickable, false)

  const why = []
  const off = google.onFail((x) => why.push(x))
  window.gm_authFailure()
  off()
  window.gm_authFailure()
  assert.deepEqual(why, ['auth'])
  await assert.rejects(google.load('zh-TW'), /auth/)
})
