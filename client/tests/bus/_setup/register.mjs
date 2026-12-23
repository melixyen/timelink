/**
 * 公車回歸測試的載入設定（node --import ./tests/bus/_setup/register.mjs --test …）：
 * 註冊 alias.mjs，讓 node 看得懂前端程式裡的 @/ 路徑。只給測試用，建置不會用到
 */
import { register } from 'node:module'

register('./alias.mjs', import.meta.url)
