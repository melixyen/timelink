/** 手機定位一次：{ lat, lng }；拒絕、逾時、不支援時丟出錯誤 */
export const canLocate = () => !!navigator.geolocation
export const locateMe = () =>
  new Promise((resolve, reject) =>
    navigator.geolocation.getCurrentPosition(
      ({ coords }) => resolve({ lat: coords.latitude, lng: coords.longitude }),
      reject,
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
    ),
  )
