import { describe, expect, it } from 'vitest'
import type {
  RequestType,
  WorkflowRequest,
  WorkflowRequestPaidLeaveCancellationSubject,
  WorkflowRequestShiftSwapRequestSubject,
} from '../api/types'
import { canResubmit, resubmissionPath } from './resubmission'

const base: WorkflowRequest = {
  id: 'wf-1',
  title: 't',
  status: 'returned',
  form_data: {},
  approver: { id: 'approver-1', name: '承認者', email: 'a@example.com', department: null, job_title: null, employment_status: 'active', last_login_at: null },
  submitted_at: null,
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: null,
}

function requestType(code: string): RequestType {
  return { id: '00000000-0000-4000-8000-000000000001', code, name: code, description: null, form_schema: [], requires_attachment: false, attachment_max_size_kb: null } as unknown as RequestType
}

const leaveSubject = {
  id: 'leave-1',
  user_id: 'u',
  status: 'approved',
  target_date: '2026-08-10',
  dates: ['2026-08-10'],
  leave_type: 'full',
  leave_type_label: '全休',
  hours: null,
  requested_days: 1,
  reason: '私用',
}

describe('resubmissionPath', () => {
  it('opens the new request screen with the original content for a generic request', () => {
    const path = resubmissionPath({
      ...base,
      subject_type: null,
      request_type: requestType('general'),
      form_data: { purpose: '出張', days: 3, title: 'ignored', note: null },
    })
    expect(path).toBe('/requests/new?type=general&resubmissionOf=wf-1&approver=approver-1&purpose=%E5%87%BA%E5%BC%B5&days=3')
  })

  it('returns null only for an asset loan (a duplicated draft is created instead)', () => {
    expect(resubmissionPath({ ...base, subject_type: null, request_type: requestType('asset_loan'), form_data: { asset_id: 'a' } })).toBeNull()
  })

  it('opens the attendance month with the origin workflow id', () => {
    const path = resubmissionPath({
      ...base,
      subject_type: 'attendance_month',
      subject: { type: 'attendance_month', id: '1', user_id: 'u', year_month: '2026-08', status: 'returned', submitted_at: null, approved_at: null, returned_at: null, return_comment: null, days: [] } as never,
    })
    expect(path).toBe('/attendance/months/2026-08?resubmissionOf=wf-1')
  })

  it('opens the paid leave screen prefilled with the original content', () => {
    const path = resubmissionPath({
      ...base,
      subject_type: 'paid_leave_request',
      subject: { type: 'paid_leave_request', target_date: '2026-08-10', leave_type: 'hourly', hours: 2, reason: '私用' } as never,
    })
    expect(path).toBe('/paid-leave?resubmissionOf=wf-1&date=2026-08-10&leaveType=hourly&hours=2&reason=%E7%A7%81%E7%94%A8&approver=approver-1')
  })

  it('passes every date of a multi-day leave as ?dates=', () => {
    const path = resubmissionPath({
      ...base,
      subject_type: 'paid_leave_request',
      subject: {
        type: 'paid_leave_request',
        target_date: '2026-08-10',
        dates: ['2026-08-10', '2026-08-11'],
        leave_type: 'full',
        hours: null,
        reason: null,
      } as never,
    })
    expect(path).toContain('dates=2026-08-10%2C2026-08-11')
    expect(path).not.toContain('&date=')
  })

  it('opens the shift swap dialog on the target day (backend response shape)', () => {
    const subject: WorkflowRequestShiftSwapRequestSubject = {
      type: 'shift_swap_request',
      id: 'swap-1',
      user_id: 'u',
      status: 'returned',
      target_date: '2026-08-16',
      substitute_date: '2026-08-12',
      reason: null,
      return_comment: '日付を直してください',
      submitted_at: null,
      approved_at: null,
      returned_at: null,
      cancelled_at: null,
    }
    const path = resubmissionPath({ ...base, subject_type: 'shift_swap_request', subject })
    expect(path).toBe('/attendance/days/2026-08-16?resubmissionOf=wf-1&shiftSwap=1&substitute=2026-08-12&approver=approver-1')
  })

  it.each([
    ['paid_leave_cancellation', '/paid-leave'],
    ['special_leave_cancellation', '/special-leave'],
    ['compensatory_leave_cancellation', '/compensatory-leave'],
  ] as const)('opens the %s target leave screen with the cancel dialog params (no resubmissionOf)', (type, screen) => {
    const subject = { ...leaveSubject, type, cancellation_reason: '予定変更' } as unknown as WorkflowRequestPaidLeaveCancellationSubject
    const path = resubmissionPath({ ...base, subject_type: type, subject })
    expect(path).toBe(`${screen}?cancelRequest=leave-1&reason=%E4%BA%88%E5%AE%9A%E5%A4%89%E6%9B%B4&approver=approver-1`)
    expect(path).not.toContain('resubmissionOf')
  })

  it.each([
    ['paid_leave_cancellation', '/paid-leave'],
    ['special_leave_cancellation', '/special-leave'],
    ['compensatory_leave_cancellation', '/compensatory-leave'],
  ] as const)('carries the previous cancellation reason, not the original leave reason, for %s', (type, screen) => {
    // 元の休暇の理由(reason=私用)ではなく、前回の取消の理由(cancellation_reason)を引き継ぐ。
    const subject = { ...leaveSubject, type, cancellation_reason: '予定変更' } as unknown as WorkflowRequestPaidLeaveCancellationSubject
    const path = resubmissionPath({ ...base, subject_type: type, subject })
    expect(path?.startsWith(`${screen}?`)).toBe(true)
    expect(new URLSearchParams(path?.split('?')[1]).get('reason')).toBe('予定変更')
  })

  it.each([
    ['paid_leave_cancellation', '/paid-leave'],
    ['special_leave_cancellation', '/special-leave'],
    ['compensatory_leave_cancellation', '/compensatory-leave'],
  ] as const)('leaves the reason empty for %s when no cancellation reason was given', (type, screen) => {
    const subject = { ...leaveSubject, type, cancellation_reason: null } as unknown as WorkflowRequestPaidLeaveCancellationSubject
    const path = resubmissionPath({ ...base, subject_type: type, subject })
    expect(path).toBe(`${screen}?cancelRequest=leave-1&approver=approver-1`)
  })

  it('fails loudly for an unknown subject type instead of falling back to the API', () => {
    expect(() =>
      resubmissionPath({ ...base, subject_type: 'future_kind' as never, subject: { type: 'future_kind' } as never }),
    ).toThrow(/future_kind/)
  })
})

describe('canResubmit', () => {
  it('is false for an app trust request (mcp_client)', () => {
    expect(
      canResubmit({
        ...base,
        subject_type: 'mcp_client',
        subject: { type: 'mcp_client', client_id: 'client-1', client_name: null, redirect_host: null, purpose: null },
      }),
    ).toBe(false)
  })

  it('is true for the other kinds (generic, paid leave, cancellation, no subject)', () => {
    expect(canResubmit(base)).toBe(true)
    expect(
      canResubmit({
        ...base,
        subject_type: 'paid_leave_cancellation',
        subject: { type: 'paid_leave_cancellation' } as WorkflowRequestPaidLeaveCancellationSubject,
      }),
    ).toBe(true)
  })

  it('is true for a rejected request (the rejection is final and is resubmitted as a new request)', () => {
    expect(canResubmit({ ...base, status: 'rejected', rejection_reason: '金額が規程を超えています' })).toBe(true)
  })

  it('is false for a rejected app trust request (mcp_client)', () => {
    expect(
      canResubmit({
        ...base,
        status: 'rejected',
        subject_type: 'mcp_client',
        subject: { type: 'mcp_client', client_id: 'client-1', client_name: null, redirect_host: null, purpose: null },
      }),
    ).toBe(false)
  })

  it.each(['draft', 'submitted', 'approved', 'cancelled'] as const)('is false for a %s request', (status) => {
    expect(canResubmit({ ...base, status })).toBe(false)
  })
})

describe('resubmissionPath for a rejected request', () => {
  it('opens the new request screen with the origin id for a rejected generic request', () => {
    const path = resubmissionPath({
      ...base,
      status: 'rejected',
      subject_type: null,
      request_type: requestType('general'),
      form_data: { purpose: '出張' },
    })
    expect(path).toBe('/requests/new?type=general&resubmissionOf=wf-1&approver=approver-1&purpose=%E5%87%BA%E5%BC%B5')
  })

  it('opens the paid leave screen with the origin id for a rejected paid leave request', () => {
    const path = resubmissionPath({
      ...base,
      status: 'rejected',
      subject_type: 'paid_leave_request',
      subject: { type: 'paid_leave_request', target_date: '2026-08-10', leave_type: 'full', hours: null, reason: null } as never,
    })
    expect(path).toBe('/paid-leave?resubmissionOf=wf-1&date=2026-08-10&leaveType=full&approver=approver-1')
  })
})
