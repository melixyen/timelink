/** 測試用的 @/config：公車動態用到的 apiBaseUrl（fetch 由各測試換成假的）；業者分組用原本的 */
export { groupByOperator, groupLinesByOperator, resolveOperatorId } from '../../../src/config/menu.js'
export const config = { apiBaseUrl: 'https://example.test' }
export default config
