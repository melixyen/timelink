/**
 * 兩階段載入遮罩的控制（train_ui_frame/loading.js）與延後載入頁面（utils/lazyPage.js）。
 * 不需要瀏覽器：只測狀態與 Promise，畫面由 train-loading-mask 元件照狀態顯示
 */
import { test, mock, beforeEach } from 'node:test'
import assert from 'node:assert/strict'
import {
  TRAIN_LOADING_STAGE2_MS,
  TRAIN_LOADING_TIMEOUT_MS,
  isTrainLoadingCanceled,
  trainLoading,
  trainLoadingAskCancel,
  trainLoadingCancel,
  trainLoadingClaimHost,
  trainLoadingDismissFail,
  trainLoadingFail as fail,
  trainLoadingReportFail,
  trainLoadingRetry,
  trainLoadingKeepWaiting,
  trainLoadingReleaseHost,
  trainLoadingState as state,
} from '../../src/train_ui_frame/loading.js'
import { lazyPage } from '../../src/utils/lazyPage.js'

const tick = () => new Promise((r) => setImmediate(r))
function deferred() {
  let resolve, reject
  const promise = new Promise((a, b) => ((resolve = a), (reject = b)))
  return { promise, resolve, reject }
}

beforeEach(() => {
  mock.timers.reset()
  mock.timers.enable({ apis: ['setTimeout'] })
  trainLoadingCancel() // 清掉上一個測試留下的工作
})

test('兩秒內完成：只有第一階段，完成就關，結果原樣傳回', async () => {
  const d = deferred()
  const p = trainLoading(() => d.promise)
  assert.equal(state.stage, 1)
  trainLoadingAskCancel() // 第一階段不能取消
  assert.equal(state.confirm, false)
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS - 1)
  assert.equal(state.stage, 1)
  d.resolve('ok')
  assert.equal(await p, 'ok')
  assert.equal(state.stage, 0)
  mock.timers.tick(10)
  assert.equal(state.stage, 0) // 計時器已清掉，不會再變第二階段
})

test('超過兩秒進第二階段；確認框開著時完成就直接關掉', async () => {
  const d = deferred()
  const p = trainLoading(() => d.promise)
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS)
  assert.equal(state.stage, 2)
  trainLoadingAskCancel()
  assert.equal(state.confirm, true)
  d.resolve(42)
  assert.equal(await p, 42)
  assert.equal(state.stage, 0)
  assert.equal(state.confirm, false)
})

test('確認框選繼續等：關掉確認框，遮罩留著', async () => {
  const d = deferred()
  const p = trainLoading(() => d.promise)
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS)
  trainLoadingAskCancel()
  trainLoadingKeepWaiting()
  assert.equal(state.confirm, false)
  assert.equal(state.stage, 2)
  d.resolve(1)
  await p
  assert.equal(state.stage, 0)
})

test('確定取消：abort signal、reject TrainLoadingCanceled、關遮罩；之後工作完成也不影響', async () => {
  const d = deferred()
  let signal
  const p = trainLoading((s) => ((signal = s), d.promise))
  await tick()
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS)
  trainLoadingAskCancel()
  trainLoadingCancel()
  await assert.rejects(p, (e) => isTrainLoadingCanceled(e))
  assert.equal(signal.aborted, true)
  assert.equal(state.stage, 0)
  d.resolve('late')
  await tick()
  assert.equal(state.stage, 0)
})

test('工作失敗：錯誤原樣傳回並關遮罩', async () => {
  const p = trainLoading(() => Promise.reject(new Error('net')))
  await assert.rejects(p, /net/)
  assert.equal(state.stage, 0)
})

test('同時兩個工作共用一個遮罩：全部完成才關，取消時一起取消', async () => {
  const a = deferred()
  const b = deferred()
  const pa = trainLoading(() => a.promise)
  const pb = trainLoading(() => b.promise)
  a.resolve('a')
  assert.equal(await pa, 'a')
  assert.equal(state.stage, 1)
  b.resolve('b')
  assert.equal(await pb, 'b')
  assert.equal(state.stage, 0)

  const c = deferred()
  const e = deferred()
  const pc = trainLoading(() => c.promise)
  const pe = trainLoading(() => e.promise)
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS)
  trainLoadingAskCancel()
  trainLoadingCancel()
  await assert.rejects(pc, (x) => isTrainLoadingCanceled(x))
  await assert.rejects(pe, (x) => isTrainLoadingCanceled(x))
})

test('遮罩元件只認第一個掛載的', () => {
  const one = Symbol('one')
  const two = Symbol('two')
  assert.equal(trainLoadingClaimHost(one), true)
  assert.equal(trainLoadingClaimHost(two), false)
  trainLoadingReleaseHost(one)
  assert.equal(trainLoadingClaimHost(two), true)
  trainLoadingReleaseHost(two)
})

test('不能取消的工作：第二階段點遮罩只出現提示，取消沒有作用，完成才關', async () => {
  const d = deferred()
  const p = trainLoading(() => d.promise, { cancelable: false })
  assert.equal(state.cancelable, false)
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS)
  trainLoadingAskCancel()
  assert.equal(state.confirm, false)
  assert.equal(state.notice, true)
  trainLoadingCancel()
  assert.equal(state.stage, 2)
  d.resolve('done')
  assert.equal(await p, 'done')
  assert.equal(state.stage, 0)
  assert.equal(state.notice, false)
})

test('能取消的確認框開著時加入不能取消的工作：改成提示；它完成後恢復能取消', async () => {
  const a = deferred()
  const b = deferred()
  const pa = trainLoading(() => a.promise)
  mock.timers.tick(TRAIN_LOADING_STAGE2_MS)
  trainLoadingAskCancel()
  assert.equal(state.confirm, true)
  const pb = trainLoading(() => b.promise, { cancelable: false })
  assert.equal(state.confirm, false)
  assert.equal(state.notice, true)
  b.resolve('b')
  assert.equal(await pb, 'b')
  assert.equal(state.cancelable, true)
  trainLoadingAskCancel()
  assert.equal(state.confirm, true)
  trainLoadingCancel()
  await assert.rejects(pa, (e) => isTrainLoadingCanceled(e))
  a.resolve('late')
})

test('lazyPage：第一次下載有不能取消的遮罩，載過的不再顯示；載不到時 reject、下次可重新下載', async () => {
  let calls = 0
  let d = deferred()
  const load = lazyPage(() => (calls++, d.promise))
  const p1 = load()
  await tick()
  assert.equal(state.stage, 1)
  assert.equal(state.cancelable, false)
  d.reject(new Error('chunk'))
  await assert.rejects(p1, /chunk/)
  assert.equal(state.stage, 0)

  d = deferred()
  const p2 = load()
  await tick()
  d.resolve({ default: 'Page' })
  assert.deepEqual(await p2, { default: 'Page' })
  assert.equal(state.stage, 0)
  assert.deepEqual(await load(), { default: 'Page' })
  assert.equal(state.stage, 0)
  assert.deepEqual(await load.raw(), { default: 'Page' })
  assert.equal(calls, 2)
})

test('不能取消的工作逾時：reject TrainLoadingTimeout、abort、關遮罩；之後完成也不影響', async () => {
  const d = deferred()
  let signal
  const p = trainLoading((s) => ((signal = s), d.promise), { cancelable: false })
  await tick()
  mock.timers.tick(TRAIN_LOADING_TIMEOUT_MS - 1)
  assert.equal(state.stage, 2)
  mock.timers.tick(1)
  await assert.rejects(p, (e) => e.name === 'TrainLoadingTimeout')
  assert.equal(signal.aborted, true)
  assert.equal(state.stage, 0)
  d.resolve('late')
  await tick()
  assert.equal(state.stage, 0)
})

test('能取消的工作預設不逾時；完成時清掉逾時計時器', async () => {
  const d = deferred()
  const p = trainLoading(() => d.promise)
  mock.timers.tick(TRAIN_LOADING_TIMEOUT_MS * 2)
  assert.equal(state.stage, 2)
  d.resolve(1)
  assert.equal(await p, 1)
  const e = deferred()
  const q = trainLoading(() => e.promise, { cancelable: false })
  e.resolve(2)
  assert.equal(await q, 2)
  mock.timers.tick(TRAIN_LOADING_TIMEOUT_MS)
  assert.equal(state.stage, 0)
})

test('下載失敗提示：重試先關提示再執行；開始新的載入時自動關掉', async () => {
  let n = 0
  trainLoadingReportFail(() => n++)
  assert.equal(fail.show, true)
  trainLoadingRetry()
  assert.equal(fail.show, false)
  assert.equal(n, 1)
  trainLoadingReportFail(null)
  const d = deferred()
  const p = trainLoading(() => d.promise)
  assert.equal(fail.show, false)
  d.resolve(0)
  await p
  trainLoadingReportFail()
  trainLoadingDismissFail()
  assert.equal(fail.show, false)
})
