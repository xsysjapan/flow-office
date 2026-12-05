/**
 * 休暇の取消の操作の種類。
 * - withdraw: 申請中の休暇の取り下げ(申請全体を取り消す。承認の依頼も取り消される)
 * - cancel: 承認済みの休暇の直接の取消(承認不要の設定。消化した残数が戻る)
 * - request: 承認済みの休暇の取消の申請(承認が必要な設定。承認者を選んで申請する)
 */
export type LeaveCancelMode = 'withdraw' | 'cancel' | 'request'

/** 休暇の状態と、その種類の承認の設定から、取消の操作の種類を決める。 */
export function leaveCancelMode(status: 'submitted' | 'approved', approvalRequired: boolean): LeaveCancelMode {
  if (status === 'submitted') return 'withdraw'
  return approvalRequired ? 'request' : 'cancel'
}
