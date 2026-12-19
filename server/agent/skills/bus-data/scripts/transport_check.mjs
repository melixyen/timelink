#!/usr/bin/env node
/**
 * 運具開放與關閉的驗收（DEV_SPEC_BUS_INITIAL.md 12.6 節的 API 部分；前端的畫面另用瀏覽器看）。Node.js，不用套件。
 *
 * 用法：
 *   TDX_BASE=https://<本站> TDX_PAT=<後臺 PAT> node server/agent/skills/bus-data/scripts/transport_check.mjs [--toggle]
 *
 *   TDX_BASE  本站網址（本機開發伺服器也可以，例如 http://127.0.0.1:8098）；不寫進任何檔案
 *   TDX_PAT   後臺 PAT（要有 admin_transport 讀取權限；--toggle 要寫入權限）
 *   --toggle  實際關閉、開放公車各一次，檢查 init 與 public_bus_* 跟著變，最後還原成原本的狀態
 *             （會寫入主機的開關紀錄；開放前檢查沒過時只檢查關閉的部分）
 *
 * 不帶 --toggle 時只讀：init 不快取、只列已開放且可用的運具；公車未開放時 public_bus_* 回 50321；disable rail 被拒（409，不會改任何東西）。
 * 結束碼：全部通過 0，有失敗 1。
 */

const base = (process.env.TDX_BASE || '').replace(/\/+$/, '');
const pat = process.env.TDX_PAT || '';
const toggle = process.argv.includes('--toggle');
if (!base || !pat) {
  console.error('請設定 TDX_BASE、TDX_PAT');
  process.exit(2);
}

let failed = 0;
let passed = 0;
const ok = (cond, msg) => {
  if (cond) {
    passed++;
    console.log('  ✔ ' + msg);
  } else {
    failed++;
    console.log('  ✘ ' + msg);
  }
};

async function call(path, { admin = false, method = 'GET' } = {}) {
  const res = await fetch(base + '/txapi/' + path, {
    method,
    headers: admin ? { Authorization: 'Bearer ' + pat } : {},
  })
  let body = null
  try {
    body = await res.json()
  } catch {
    body = null
  }
  return { status: res.status, cache: res.headers.get('cache-control') || '', etag: res.headers.get('etag'), body }
}

const initList = async () => {
  const r = await call('public_info/init')
  return { r, codes: (r.body?.data?.transports || []).map((x) => x.Transport) }
}

async function checkState(label, st) {
  const { r, codes } = await initList()
  ok(r.status === 200 && /no-store/.test(r.cache) && !r.etag, label + 'init 200、Cache-Control: no-store、沒有 ETag')
  for (const t of st.transports) {
    if (!t.implemented) continue
    ok(codes.includes(t.transport) === (t.core || (t.open && t.usable)),
      label + 'init ' + (codes.includes(t.transport) ? '有' : '沒有') + ' ' + t.transport + '（core ' + t.core + '、open ' + t.open + '、usable ' + t.usable + '）')
  }
  const bus = st.transports.find((x) => x.transport === 'bus')
  if (bus) {
    const g = await call('public_bus_route/scopes')
    if (bus.open) ok(g.status === 200, label + '公車已開放：public_bus_route/scopes 200')
    else ok(g.status === 503 && g.body?.errorCode === 50321 && /no-store/.test(g.cache), label + '公車未開放：public_bus_route/scopes 503（50321）、不快取')
    const a = await call('public_bus_route/scopes', { admin: true })
    ok(a.status === 200 && (bus.open || /no-store/.test(a.cache)), label + '後臺身分照常可查' + (bus.open ? '' : '（不快取）'))
  }
}

async function main() {
  const s = await call('admin_transport/status', { admin: true })
  if (s.status !== 200) {
    console.error('admin_transport/status 回 ' + s.status + '：' + JSON.stringify(s.body))
    process.exit(2)
  }
  const st = s.body
  console.log('目前狀態：' + st.transports.map((t) => t.transport + (t.core ? '（核心）' : t.open ? '（開放）' : '（未開放）')).join('、'))

  console.log('\n開關狀態與 init')
  await checkState('', st)

  console.log('\n核心運具不能關閉')
  for (const t of st.transports.filter((x) => x.core)) {
    const r = await call('admin_transport/disable?transport=' + t.transport, { admin: true, method: 'POST' })
    ok(r.status === 409, 'disable ' + t.transport + ' 回 409')
  }

  const bus = st.transports.find((x) => x.transport === 'bus')
  if (toggle && bus) {
    const wasOpen = bus.open
    console.log('\n關閉、開放公車（最後還原成' + (wasOpen ? '開放' : '關閉') + '）')
    try {
      const d = await call('admin_transport/disable?transport=bus', { admin: true, method: 'POST' })
      ok(d.status === 200 && d.body?.state?.open === false, 'disable bus 200')
      await checkState('關閉後：', d.body)
      const e = await call('admin_transport/enable?transport=bus', { admin: true, method: 'POST' })
      if (e.status === 409) {
        console.log('  開放前檢查沒過：' + (e.body?.problems || []).join('；'))
        ok(Array.isArray(e.body?.problems) && e.body.problems.length > 0, 'enable 被拒時列出原因')
      } else {
        ok(e.status === 200 && e.body?.state?.open === true, 'enable bus 200（開放前檢查通過）')
        await checkState('開放後：', e.body)
      }
    } finally {
      const now = (await call('admin_transport/status', { admin: true })).body.transports.find((x) => x.transport === 'bus')
      if (now.open !== wasOpen) {
        const r = await call('admin_transport/' + (wasOpen ? 'enable' : 'disable') + '?transport=bus', { admin: true, method: 'POST' })
        ok(r.status === 200, '還原成' + (wasOpen ? '開放' : '關閉'))
      }
    }
  }

  console.log('\n通過 ' + passed + '，失敗 ' + failed)
  process.exit(failed ? 1 : 0)
}

main().catch((e) => {
  console.error(e)
  process.exit(1)
})
