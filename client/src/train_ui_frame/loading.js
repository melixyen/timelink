/**
 * 兩階段載入遮罩的控制（train-loading-mask 元件顯示這裡的狀態；整個網站同一時間只有一個遮罩）。
 *
 *   import { trainLoading, isTrainLoadingCanceled } from '@/train_ui_frame/loading'
 *   const data = await trainLoading((signal) => fetch(url, { signal }).then((r) => r.json()))
 *
 * - 第一階段：全透明遮罩，只擋住所有操作，不能取消；2 秒（TRAIN_LOADING_STAGE2_MS）內完成就直接關掉
 * - 第二階段：超過 2 秒變成半透明灰底加旋轉圖示；點遮罩出現確認框（遮罩上的 DOM，不是系統提示）問要不要取消等待。
 *   不能中途停止的工作（{ cancelable: false }，例如 import() 下載頁面、語言包）點遮罩只出現提示（網路有問題，請重新整理頁面），
 *   遮罩不能關；同時有不能取消的工作時整個遮罩都不能取消
 * - 確認框開著時工作完成了：直接關掉遮罩（確認框一起消失）
 * - 確定取消：signal 觸發 abort（task 自己把 signal 交給 fetch 等，背景工作跟著停止），
 *   trainLoading 回傳的 Promise 以 TrainLoadingCanceled reject，呼叫端據此把狀態留在切換之前
 * - 同時有好幾個工作時共用同一個遮罩：全部完成才關；取消時全部一起取消
 */
import { reactive } from 'vue'

export const TRAIN_LOADING_STAGE2_MS = 2000
/** 不能取消的工作最多等多久（毫秒）：逾時 reject TrainLoadingTimeout、關遮罩，免得下載卡住時整個網站不能操作 */
export const TRAIN_LOADING_TIMEOUT_MS = 30000

/**
 * 遮罩狀態（元件讀取用）：stage 0＝沒有遮罩、1＝透明擋操作、2＝灰底轉圈；confirm＝確認框開著；
 * notice＝不能取消時點遮罩出現的提示開著；cancelable＝進行中的工作都能取消
 */
export const trainLoadingState = reactive({ stage: 0, confirm: false, notice: false, cancelable: true })

export class TrainLoadingCanceled extends Error {
  constructor() {
    super('Loading canceled by user')
    this.name = 'TrainLoadingCanceled'
  }
}

/** 是不是使用者取消等待造成的 reject */
export const isTrainLoadingCanceled = (e) => e?.name === 'TrainLoadingCanceled'

export class TrainLoadingTimeout extends Error {
  constructor() {
    super('Loading timed out')
    this.name = 'TrainLoadingTimeout'
  }
}

/**
 * 下載失敗的提示（遮罩元件顯示在畫面下方，有「重試」與「關閉」）：show＝開著、retry＝重試要做的事（沒有就不顯示重試）。
 * 頁面 chunk、語言包載不到時由呼叫端 trainLoadingReportFail(retry) 打開
 */
export const trainLoadingFail = reactive({ show: false, retry: null })

export function trainLoadingReportFail(retry = null) {
  trainLoadingFail.show = true
  trainLoadingFail.retry = retry
}

export function trainLoadingDismissFail() {
  trainLoadingFail.show = false
  trainLoadingFail.retry = null
}

/** 提示上的「重試」：先關提示再重做 */
export function trainLoadingRetry() {
  const fn = trainLoadingFail.retry
  trainLoadingDismissFail()
  if (fn) fn()
}

const jobs = new Set()
let timer = null

/** 進行中的工作都能取消才能取消；有不能取消的工作加入時，已開著的確認框改成提示 */
function syncCancelable() {
  trainLoadingState.cancelable = [...jobs].every((j) => j.cancelable)
  if (trainLoadingState.cancelable) trainLoadingState.notice = false
  if (!trainLoadingState.cancelable && trainLoadingState.confirm) {
    trainLoadingState.confirm = false
    trainLoadingState.notice = true
  }
}

function open() {
  trainLoadingDismissFail()
  if (trainLoadingState.stage) return
  trainLoadingState.stage = 1
  trainLoadingState.confirm = false
  trainLoadingState.notice = false
  timer = setTimeout(() => {
    timer = null
    if (trainLoadingState.stage === 1) trainLoadingState.stage = 2
  }, TRAIN_LOADING_STAGE2_MS)
}

function close() {
  if (timer) clearTimeout(timer)
  timer = null
  trainLoadingState.stage = 0
  trainLoadingState.confirm = false
  trainLoadingState.notice = false
  trainLoadingState.cancelable = true
}

/** 工作結束：從清單移除，最後一個結束就關遮罩。已經結束（被取消）的回 false */
function finish(job) {
  if (job.done) return false
  job.done = true
  jobs.delete(job)
  if (!jobs.size) close()
  else syncCancelable()
  return true
}

/**
 * 顯示遮罩並執行 task(signal)；task 完成（成功或失敗）遮罩自動關閉，結果原樣傳回。
 * 使用者在第二階段確定取消時 reject TrainLoadingCanceled，並 abort signal。
 * cancelable: false＝工作沒辦法中途停止（例如 import()）：遮罩不能取消，第二階段點遮罩只出現提示
 * timeout：超過幾毫秒就放棄等待（reject TrainLoadingTimeout、abort signal）；0＝不逾時。
 * 不能取消的工作預設 TRAIN_LOADING_TIMEOUT_MS（使用者沒辦法自己關遮罩），能取消的預設不逾時
 * @template T
 * @param {(signal: AbortSignal) => (T | Promise<T>)} task
 * @param {{ cancelable?: boolean, timeout?: number }} [options]
 * @returns {Promise<T>}
 */
export function trainLoading(task, { cancelable = true, timeout = cancelable ? 0 : TRAIN_LOADING_TIMEOUT_MS } = {}) {
  const controller = new AbortController()
  return new Promise((resolve, reject) => {
    const job = { controller, reject, done: false, cancelable }
    jobs.add(job)
    open()
    syncCancelable()
    const limit = timeout > 0 ? setTimeout(() => {
      if (!finish(job)) return
      controller.abort()
      reject(new TrainLoadingTimeout())
    }, timeout) : null
    const stop = () => limit && clearTimeout(limit)
    Promise.resolve()
      .then(() => task(controller.signal))
      .then(
        (value) => (stop(), finish(job) && resolve(value)),
        (err) => (stop(), finish(job) && reject(err)),
      )
  })
}

/** 點第二階段的遮罩：能取消時打開確認框，不能取消時打開提示（第一階段沒有反應） */
export function trainLoadingAskCancel() {
  if (trainLoadingState.stage !== 2) return
  if (trainLoadingState.cancelable) trainLoadingState.confirm = true
  else trainLoadingState.notice = true
}

/** 確認框選「繼續等」：關掉確認框，遮罩留著 */
export function trainLoadingKeepWaiting() {
  trainLoadingState.confirm = false
}

/** 確認框選「取消等待」：所有進行中的工作 abort 並 reject，關掉遮罩（有不能取消的工作時不動） */
export function trainLoadingCancel() {
  if (!trainLoadingState.cancelable) return
  for (const job of [...jobs]) {
    job.done = true
    jobs.delete(job)
    job.controller.abort()
    job.reject(new TrainLoadingCanceled())
  }
  close()
}

// 顯示遮罩的元件只認第一個掛載的（同一時間只有一個遮罩）
let host = null
/** train-loading-mask 掛載時呼叫：沒有別的遮罩元件才取得顯示權 */
export function trainLoadingClaimHost(token) {
  if (host && host !== token) return false
  host = token
  return true
}
/** train-loading-mask 卸載時交還顯示權 */
export function trainLoadingReleaseHost(token) {
  if (host === token) host = null
}
