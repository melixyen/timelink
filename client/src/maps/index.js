/**
 * 街道地圖的共用層。整站只用一家地圖，由 client/.env 的 VITE_MAP_PROVIDER 決定；頁面只用這裡和 components/map/，不直接碰任何一家的 API。
 * 要換一家：寫一個同樣介面的檔案、登記在 PROVIDERS，再改 .env（各家的差別見 client/README.md「地圖」）。
 *
 * 座標一律 { lat, lng }，縮放級數以 256px 圖磚為準（Google、Leaflet 相同；MapLibre 要減 1），長度是 px、半徑是公尺。
 *
 * @typedef {object} Provider 一家地圖
 * @property {string} nameKey 地圖的名稱（語系檔的 key），「在○○開啟」用
 * @property {() => boolean} usable 能不能在頁面裡顯示（例如金鑰設了沒）；不能時各頁改用外部連結
 * @property {(lat: number, lng: number) => string} link 在那一家的網站開啟一個點
 * @property {(locale: string) => Promise<void>} load 下載地圖程式；重複呼叫只載一次，失敗後可以再試
 * @property {(fn: (reason: string) => void) => () => void} onFail 載入之後才知道不能用（例如金鑰被拒）時通知；回傳取消的函式
 * @property {(el: HTMLElement, options: MapOptions) => MapHandle} create load 完成後，在 el 裡建一張地圖
 *
 * @typedef {object} MapOptions
 * @property {{ lat: number, lng: number }} center
 * @property {number} zoom
 * @property {(point: { lat: number, lng: number }) => void} onTap 點地圖空白的地方；點標記不算
 * @property {(zoom: number) => void} onZoom
 * @property {(view: { lat: number, lng: number, zoom: number }) => void} onIdle 移動、縮放停下來
 *
 * @typedef {object} MapHandle 一張地圖。marker、line、circle 回傳 { update(spec), remove() }
 * @property {(spec: object, onTap?: () => void) => object} marker spec：{ lat, lng, title, z, mark }，mark 見 marks.js；沒有 onTap 就不能點
 * @property {(spec: object) => object} line spec：{ points, color, width, opacity }，不擋點擊
 * @property {(spec: object) => object} circle spec：{ lat, lng, r, color }，不擋點擊
 * @property {(el: HTMLElement, marker: object) => void} popup 在標記上打開小視窗，內容是 el；同時只有一個
 * @property {() => void} closePopup
 * @property {(view: { lat: number, lng: number, zoom: number }) => void} setView
 * @property {(points: { lat: number, lng: number }[], options?: { padding?: number, maxZoom?: number }) => void} fit 看得到全部的點
 * @property {() => void} resize 容器的大小變了、藏起來又顯示
 * @property {() => void} destroy
 */
import { config } from '@/config'
import { google } from './google'

const PROVIDERS = { google }

/** @type {Provider} */
export const provider = PROVIDERS[config.mapProvider] || google
export const hasMap = () => provider.usable()
export const mapUrl = (lat, lng) => provider.link(lat, lng)
