import { leaveDatesOf } from './leaveDates'
import type { WorkflowRequest } from '../api/types'

/** 「申請し直す」で業務の画面へ渡す、元の(差戻しされた)ワークフローIDのクエリ名。 */
export const RESUBMISSION_OF_PARAM = 'resubmissionOf'

/** 休暇の取消の申請の「申請し直す」で、休暇の画面へ渡す元の休暇の申請IDのクエリ名。 */
export const CANCEL_REQUEST_PARAM = 'cancelRequest'

/** 汎用の新規申請画面(/requests/new)が、クエリ名として予約している項目(form_dataの同名keyで上書きしない)。 */
const GENERIC_RESERVED_PARAMS = ['type', 'title', RESUBMISSION_OF_PARAM, 'approver'] as const

/** 備品の貸出(専用の新規申請画面を持たず、複製した下書きを作るAPIで申し直す)の申請種別コード。 */
const ASSET_LOAN_REQUEST_TYPE = 'asset_loan'

/** 想定外の`subject.type`を黙って別の経路(API)に落とさないための網羅チェック。 */
function assertNever(value: never): never {
  throw new Error(`resubmissionPath: 未対応の subject.type です: ${String((value as { type?: unknown }).type)}`)
}

/**
 * 「申請し直す」を出せる元の申請の状態。差戻しと却下はどちらも最終状態で、同じ申請は提出し直せない。
 * 差戻しも却下も、新しい申請ID(`resubmission_of`に元のIDを保持)で出し直す。
 */
const RESUBMITTABLE_STATUSES: readonly WorkflowRequest['status'][] = ['returned', 'rejected']

/**
 * 「申請し直す」の元の申請が却下されたものなら、再申請の画面に出す前回の却下理由を返す。
 * 差戻しの申請・取得できていない場合は`undefined`(差戻しの表示は変えない)。
 */
export function rejectedOriginOf(origin: WorkflowRequest | undefined):
  | { reason: string | null; rejectedByName: string | null; rejectedAt: string | null }
  | undefined {
  if (origin?.status !== 'rejected') return undefined
  return {
    reason: origin.rejection_reason ?? null,
    rejectedByName: origin.approver?.name ?? null,
    rejectedAt: origin.rejected_at ?? null,
  }
}

/**
 * 「申請し直す」を出せるかどうか。差戻し・却下された申請で、アプリ利用の依頼(mcp_client)以外。
 * mcp_clientは出さない(再依頼はAI連携の許可画面から接続をやり直す。署名付きのrequestが必要なため
 * 詳細画面からは作れない)。
 */
export function canResubmit(request: WorkflowRequest): boolean {
  return RESUBMITTABLE_STATUSES.includes(request.status) && request.subject?.type !== 'mcp_client'
}

/**
 * 差し戻し・却下された申請の「申請し直す」の移動先(元の内容を入れた新規申請の画面)。
 * 差戻し・却下は最終の結果で同じ申請は提出し直せないため、全ての種類で新しい申請を作る画面へ移る。
 * `null`を返すのは備品の貸出(`subject_type`なし・専用の画面なし)のみで、呼び出し側が
 * 複製した新しい下書きを作るAPI(resubmit-draft)を使う。
 */
export function resubmissionPath(request: WorkflowRequest): string | null {
  const params = new URLSearchParams()
  const approver = request.approver?.id

  if (request.subject_type == null) {
    const code = request.request_type?.code
    if (!code || code === ASSET_LOAN_REQUEST_TYPE) return null
    params.set('type', code)
    params.set(RESUBMISSION_OF_PARAM, request.id)
    if (approver) params.set('approver', approver)
    for (const [key, value] of Object.entries(request.form_data ?? {})) {
      if ((GENERIC_RESERVED_PARAMS as readonly string[]).includes(key)) continue
      if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
        params.set(key, String(value))
      }
    }
    return `/requests/new?${params}`
  }

  const subject = request.subject
  if (!subject) return null

  switch (subject.type) {
    case 'paid_leave_cancellation':
    case 'special_leave_cancellation':
    case 'compensatory_leave_cancellation': {
      // 取消の申請は新しいワークフロー(resubmission_ofを持たない)。対象の休暇の画面で取消のダイアログを開く。
      params.set(CANCEL_REQUEST_PARAM, subject.id)
      // 前回の取消の理由を引き継ぐ(元の休暇の理由 subject.reason は入れない)。取消の理由が無ければ空欄。
      if (subject.cancellation_reason) params.set('reason', subject.cancellation_reason)
      if (approver) params.set('approver', approver)
      const base =
        subject.type === 'paid_leave_cancellation'
          ? '/paid-leave'
          : subject.type === 'compensatory_leave_cancellation'
            ? '/compensatory-leave'
            : '/special-leave'
      return `${base}?${params}`
    }
    case 'mcp_client':
      // 到達しない: アプリ利用の依頼は canResubmit が false のため「申請し直す」を出さない。
      // 黙って別の経路に落とさないため、未対応として失敗させる(assertNeverと同じ扱い)。
      throw new Error(`resubmissionPath: 未対応の subject.type です: ${subject.type}`)
    case 'attendance_month':
      params.set(RESUBMISSION_OF_PARAM, request.id)
      return `/attendance/months/${subject.year_month}?${params}`
    case 'expense_claim':
      params.set(RESUBMISSION_OF_PARAM, request.id)
      return `/expenses/${subject.id}?${params}`
    case 'paid_leave_request':
    case 'compensatory_leave_request':
    case 'special_leave_request': {
      params.set(RESUBMISSION_OF_PARAM, request.id)
      const dates = leaveDatesOf(subject)
      if (dates.length > 1) params.set('dates', dates.join(','))
      else if (dates.length === 1) params.set('date', dates[0])
      params.set('leaveType', subject.leave_type)
      if (subject.hours != null) params.set('hours', String(subject.hours))
      if (subject.reason) params.set('reason', subject.reason)
      if (approver) params.set('approver', approver)
      if (subject.type === 'special_leave_request') params.set('typeId', subject.special_leave_type_id)
      const base =
        subject.type === 'paid_leave_request'
          ? '/paid-leave'
          : subject.type === 'compensatory_leave_request'
            ? '/compensatory-leave'
            : '/special-leave'
      return `${base}?${params}`
    }
    case 'shift_swap_request':
      params.set(RESUBMISSION_OF_PARAM, request.id)
      params.set('shiftSwap', '1')
      params.set('substitute', subject.substitute_date)
      if (subject.reason) params.set('reason', subject.reason)
      if (approver) params.set('approver', approver)
      return `/attendance/days/${subject.target_date}?${params}`
    default:
      return assertNever(subject)
  }
}
