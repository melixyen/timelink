/**
 * 公車地圖（路線地圖、地圖選站）的網址狀態：地圖開著時網址帶 map=…，
 * 打開是一次 router.push（瀏覽紀錄多一筆「地圖」），從地圖點標記進站牌頁後按上一頁會回到地圖；
 * 關掉地圖時，前一筆就是同一頁沒開地圖的網址就 router.back()，否則（例如直接開分享的網址）用 replace 拿掉地圖參數
 */
export function closeMapQuery(router, route, keys) {
  const back = typeof window !== 'undefined' ? window.history.state?.back : null
  if (back) {
    const prev = router.resolve(back)
    if (prev.path === route.path && !prev.query.map) {
      router.back()
      return
    }
  }
  const query = { ...route.query }
  keys.forEach((k) => delete query[k])
  router.replace({ path: route.path, query })
}
