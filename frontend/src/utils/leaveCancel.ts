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

/**
 * 元の休暇に、新しく取消を申請できない理由(日本語)。申請できるなら null。
 * 締め済みの日を含むかはここでは分からないため、そのときは Dialog 上の422の表示になる。
 */
export function cancelRequestUnavailableReason(request: { status: string; cancellation?: { status: string } | null }, approvalRequired: boolean): string | null {
  if (request.status === 'cancelled') return '元の休暇は既に取り消されているため、取消を申請できません。'
  if (request.status !== 'approved') return '元の休暇は承認済みではないため、取消を申請できません。'
  if (request.cancellation?.status === 'submitted') {
    return 'この休暇には取消を申請中のものがあるため、新しく取消を申請できません。'
  }
  if (!approvalRequired) {
    return '現在の設定では、この休暇の取消に承認は不要です。休暇の一覧の「取り消す」から直接取り消してください。'
  }
  return null
}
