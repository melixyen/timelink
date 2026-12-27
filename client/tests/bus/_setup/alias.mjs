/**
 * node 的 module resolve hook（只給 client/tests/ 用）：
 * - @/config → tests/bus/_setup/config.stub.js（src/config/env.js 讀 Vite 的 import.meta.env，node 沒有）
 * - @/i18n → tests/bus/_setup/i18n.stub.js（src/i18n/index.js 用 Vite 的 import.meta.glob 載語系檔）
 * - 其他 @/xxx → src/xxx，沒寫副檔名時依序試 .js、/index.js（同 vite.config.js 的 alias）
 */
import { statSync } from 'node:fs'
import { fileURLToPath, pathToFileURL } from 'node:url'

const SRC = fileURLToPath(new URL('../../../src/', import.meta.url))
const STUBS = { '@/config': new URL('./config.stub.js', import.meta.url).href, '@/i18n': new URL('./i18n.stub.js', import.meta.url).href }

const isFile = (p) => {
  try {
    return statSync(p).isFile()
  } catch {
    return false
  }
}

export async function resolve(specifier, context, next) {
  if (STUBS[specifier]) return { url: STUBS[specifier], shortCircuit: true }
  if (specifier.startsWith('@/')) {
    const base = SRC + specifier.slice(2)
    const hit = [base, `${base}.js`, `${base}/index.js`].find(isFile)
    if (hit) return { url: pathToFileURL(hit).href, shortCircuit: true }
  }
  return next(specifier, context)
}
