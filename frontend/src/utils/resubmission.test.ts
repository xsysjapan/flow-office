import { describe, expect, it } from 'vitest'
import type { WorkflowRequest } from '../api/types'
import { resubmissionPath } from './resubmission'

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

describe('resubmissionPath', () => {
  it('returns null for a generic request (a duplicated draft is created instead)', () => {
    expect(resubmissionPath(base)).toBeNull()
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

  it('opens the shift swap dialog on the target day', () => {
    const path = resubmissionPath({
      ...base,
      subject_type: 'shift_swap_request',
      subject: { type: 'shift_swap_request', target_date: '2026-08-16', substitute_date: '2026-08-12', reason: null } as never,
    })
    expect(path).toBe('/attendance/days/2026-08-16?resubmissionOf=wf-1&shiftSwap=1&substitute=2026-08-12&approver=approver-1')
  })
})
