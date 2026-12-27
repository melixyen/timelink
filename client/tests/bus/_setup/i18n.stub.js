/** 測試用的 @/i18n：繁體中文，t() 直接回傳鍵 */
export const t = (key) => key
export const i18n = { global: { locale: { value: 'zh-TW' }, t } }
export default i18n
