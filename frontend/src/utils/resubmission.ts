import { leaveDatesOf } from './leaveDates'
import type { WorkflowRequest } from '../api/types'

/** 「申請し直す」で業務の画面へ渡す、元の(差戻しされた)ワークフローIDのクエリ名。 */
export const RESUBMISSION_OF_PARAM = 'resubmissionOf'

/**
 * 差し戻された申請の「申請し直す」の移動先(業務の画面。元の内容を入れて開く)。
 * 差戻しは最終の結果で同じ申請は提出し直せないため、新しい申請を作る画面へ移る。
 * 汎用の申請種別・備品の貸出(`subject_type`なし)は業務の画面を持たないため`null`
 * (呼び出し側が複製した新しい下書きを作るAPIを使う)。
 */
export function resubmissionPath(request: WorkflowRequest): string | null {
  const subject = request.subject
  if (!subject || request.subject_type == null) return null

  const params = new URLSearchParams({ [RESUBMISSION_OF_PARAM]: request.id })
  const approver = request.approver?.id

  switch (subject.type) {
    case 'attendance_month':
      return `/attendance/months/${subject.year_month}?${params}`
    case 'expense_claim':
      return `/expenses/${subject.id}?${params}`
    case 'paid_leave_request':
    case 'compensatory_leave_request':
    case 'special_leave_request': {
      const dates = leaveDatesOf(subject)
      if (dates.length > 1) params.set('dates', dates.join(','))
      else if (dates.length === 1) params.set('date', dates[0])
      params.set('leaveType', subject.leave_type)
      if (subject.hours != null) params.set('hours', String(subject.hours))
      if (subject.reason) params.set('reason', subject.reason)
      if (approver) params.set('approver', approver)
      if (subject.type === 'special_leave_request') params.set('typeId', String(subject.special_leave_type_id))
      const base =
        subject.type === 'paid_leave_request'
          ? '/paid-leave'
          : subject.type === 'compensatory_leave_request'
            ? '/compensatory-leave'
            : '/special-leave'
      return `${base}?${params}`
    }
    case 'shift_swap_request':
      params.set('shiftSwap', '1')
      params.set('substitute', subject.substitute_date)
      if (subject.reason) params.set('reason', subject.reason)
      if (approver) params.set('approver', approver)
      return `/attendance/days/${subject.target_date}?${params}`
    default:
      return null
  }
}
