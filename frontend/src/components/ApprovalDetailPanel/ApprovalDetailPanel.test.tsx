import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import * as attachmentsApi from '../../api/attachments'
import { ApiError } from '../../api/client'
import * as attendanceApi from '../../api/attendance'
import type {
  AttendanceMonthlyCalculationTotals,
  RequestFormFieldSchema,
  RequestType,
  User,
  WorkflowRequest,
} from '../../api/types'
import { ApprovalDetailPanel } from './ApprovalDetailPanel'

const currentUser: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
  effective_permissions: [],
}

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: currentUser }),
}))

const zeroMonthlyCalculationTotals: AttendanceMonthlyCalculationTotals = {
  work_minutes: 0,
  payroll_work_minutes: 0,
  prescribed_work_minutes: 0,
  statutory_within_overtime_minutes: 0,
  statutory_excess_overtime_minutes: 0,
  statutory_excess_overtime_within_60h_minutes: 0,
  statutory_excess_overtime_over_60h_minutes: 0,
  weekly_statutory_excess_overtime_minutes: 0,
  late_night_work_minutes: 0,
  late_night_prescribed_work_minutes: 0,
  late_night_statutory_within_overtime_minutes: 0,
  late_night_statutory_excess_overtime_minutes: 0,
  legal_holiday_work_minutes: 0,
  prescribed_holiday_work_minutes: 0,
  late_night_legal_holiday_work_minutes: 0,
  late_night_prescribed_holiday_work_minutes: 0,
}

const applicant = {
  id: 'applicant-1',
  name: '申請者太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const genericRequest: WorkflowRequest = {
  id: 'workflow-request-1',
  title: '名刺作成申請',
  status: 'submitted',
  form_data: { 部数: '100' },
  applicant,
  submitted_at: '2026-07-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: '2026-07-01T00:00:00+09:00',
  subject_type: null,
}

function requestTypeWith(form_schema: RequestFormFieldSchema[]): RequestType {
  return {
    id: '00000000-0000-4000-8000-000000000010',
    code: 'name_card',
    name: '名刺作成申請',
    description: null,
    form_schema,
    requires_attachment: false,
    attachment_max_size_kb: null,
    attachment_allowed_extensions: null,
    eligible_role_codes: null,
    requires_backoffice_task: false,
    backoffice_task_type: null,
    backoffice_department: null,
    allowed_status_transitions: null,
    is_active: true,
  }
}

const attendanceRequest: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-2',
  title: '2026-07 月次勤怠',
  subject_type: 'attendance_month',
  subject: {
    type: 'attendance_month',
    id: 'attendance-month-1',
    user_id: 'applicant-1',
    year_month: '2026-07',
    status: 'submitted',
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    returned_at: null,
    return_comment: null,
    days: [
      {
        id: 'day-1',
        work_date: '2026-07-01',
        status: 'clocked_out',
        actual_start_at: '2026-07-01T09:00:00+09:00',
        actual_end_at: '2026-07-01T18:00:00+09:00',
        breaks: [{ id: 1, break_start_at: '2026-07-01T12:00:00+09:00', break_end_at: '2026-07-01T13:00:00+09:00' }],
      },
    ],
  },
}

const expenseRequest: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-3',
  title: '7月分の立替経費',
  subject_type: 'expense_claim',
  subject: {
    type: 'expense_claim',
    id: 'expense-claim-1',
    employee_id: 'applicant-1',
    title: '7月分の立替経費',
    status: 'in_review',
    total_amount: 3000,
    period_from: '2026-07-01',
    period_to: '2026-07-31',
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    items: [
      {
        id: 'item-1',
        category_id: 1,
        category_name: 'タクシー代',
        usage_date: '2026-07-10',
        description: '来客対応',
        amount: 3000,
        commuting_deduction_amount: null,
        reimbursement_amount: 3000,
        payment_bearer: 'employee',
      },
    ],
  },
}

const shiftSwapRequest: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-4',
  title: '振替休日申請',
  subject_type: 'shift_swap_request',
  subject: {
    type: 'shift_swap_request',
    id: 'shift-swap-request-1',
    user_id: 'applicant-1',
    status: 'submitted',
    target_date: '2026-07-05',
    substitute_date: '2026-07-12',
    reason: '出張対応',
    return_comment: null,
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    returned_at: null,
    cancelled_at: null,
  },
}

const paidLeaveRequest: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-5',
  title: '2026-08-10 の有給申請',
  subject_type: 'paid_leave_request',
  subject: {
    type: 'paid_leave_request',
    id: 'paid-leave-request-1',
    user_id: 'applicant-1',
    status: 'submitted',
    target_date: '2026-08-10',
    dates: ['2026-08-10'],
    leave_type: 'full',
    leave_type_label: '全休',
    hours: null,
    requested_days: 1,
    reason: null,
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    returned_at: null,
    cancelled_at: null,
    request_group_dates: null,
    used_days_last_year: 4,
    pending_days_last_year: 4,
    approved_days_last_year: 0,
  },
}

const groupedPaidLeaveRequest: WorkflowRequest = {
  ...paidLeaveRequest,
  id: 'workflow-request-6',
  subject: {
    type: 'paid_leave_request',
    id: 'paid-leave-request-2',
    user_id: 'applicant-1',
    status: 'submitted',
    target_date: '2026-08-10',
    dates: ['2026-08-10'],
    leave_type: 'full',
    leave_type_label: '全休',
    hours: null,
    requested_days: 1,
    reason: null,
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    returned_at: null,
    cancelled_at: null,
    request_group_dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
    used_days_last_year: 4,
    pending_days_last_year: 4,
    approved_days_last_year: 0,
  },
}

function renderPanel(request: WorkflowRequest, overrides: Partial<Parameters<typeof ApprovalDetailPanel>[0]> = {}) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(attachmentsApi, 'fetchAttachments').mockResolvedValue([])

  const onApprove = vi.fn()
  const onReturn = vi.fn()
  const onReject = vi.fn().mockResolvedValue(undefined)

  render(
    <QueryClientProvider client={queryClient}>
      <ApprovalDetailPanel request={request} onApprove={onApprove} onReturn={onReturn} onReject={onReject} {...overrides} />
    </QueryClientProvider>,
  )

  return { onApprove, onReturn, onReject }
}

describe('ApprovalDetailPanel', () => {
  it('shows form_data by schema label and attachments for a generic workflow request (subject_type=null)', async () => {
    renderPanel({
      ...genericRequest,
      form_data: { quantity: '100', secret_key: 'hidden-value' },
      request_type: requestTypeWith([{ key: 'quantity', label: '部数', type: 'number' }]),
    })

    expect(await screen.findByText('申請内容')).toBeInTheDocument()
    expect(screen.getByText('部数')).toBeInTheDocument()
    expect(screen.getByText('100')).toBeInTheDocument()
    expect(screen.queryByText('quantity')).not.toBeInTheDocument()
    expect(screen.queryByText('secret_key')).not.toBeInTheDocument()
    expect(screen.queryByText('入力内容')).not.toBeInTheDocument()
    expect(await screen.findByLabelText('添付ファイル')).toBeInTheDocument()
  })

  it('shows 申請内容はありません when the generic request has no form schema', async () => {
    renderPanel(genericRequest)

    expect(await screen.findByText('申請内容はありません。')).toBeInTheDocument()
    expect(screen.queryByText('部数')).not.toBeInTheDocument()
    expect(screen.queryByText('入力内容')).not.toBeInTheDocument()
  })

  it('shows the monthly drilldown by default for an attendance month subject', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPanel(attendanceRequest)

    expect(screen.getAllByText('2026-07').length).toBeGreaterThan(0)
    expect(await screen.findByRole('heading', { name: '月次勤怠' })).toBeInTheDocument()
    expect(await screen.findByText('2026-07-01(水)')).toBeInTheDocument()
  })

  it('switches between 月次・週次・日次 for an attendance month subject', async () => {
    const user = userEvent.setup()
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])

    renderPanel(attendanceRequest)

    await screen.findByRole('heading', { name: '月次勤怠' })

    await user.click(screen.getByRole('button', { name: '週次' }))
    expect(await screen.findByRole('heading', { name: '週次勤怠' })).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: '日次' }))
    expect(await screen.findByRole('heading', { name: '日次勤怠' })).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: '月次' }))
    expect(await screen.findByRole('heading', { name: '月次勤怠' })).toBeInTheDocument()
  })

  it('restricts weekly navigation to weeks within the requested month', async () => {
    const user = userEvent.setup()
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([])

    renderPanel(attendanceRequest)

    await user.click(screen.getByRole('button', { name: '週次' }))
    await screen.findByRole('heading', { name: '週次勤怠' })

    // 2026-07は6/29(月)週から始まるので、対象月(2026-07)の範囲では前週へは移動できない。
    expect(screen.getByRole('button', { name: '前週' })).toBeDisabled()
    // 今週へジャンプするボタンは対象月の範囲を外れうるため表示しない。
    expect(screen.queryByRole('button', { name: '今週' })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: '次週' }))
    await user.click(screen.getByRole('button', { name: '次週' }))
    await user.click(screen.getByRole('button', { name: '次週' }))
    await user.click(screen.getByRole('button', { name: '次週' }))
    await user.click(screen.getByRole('button', { name: '次週' }))

    expect(screen.getByRole('button', { name: '次週' })).toBeDisabled()
  })

  it('drills into the daily view when a day row is selected from the monthly view', async () => {
    const user = userEvent.setup()
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [
        {
          id: 'day-1',
          user_id: 'applicant-1',
          work_date: '2026-07-01',
          status: 'clocked_out',
          actual_start_at: '2026-07-01T09:00:00+09:00',
          actual_end_at: '2026-07-01T18:00:00+09:00',
          work_type: null,
          note: null,
          is_locked: false,
          breaks: [],
          calculation: null,
        },
      ],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])

    renderPanel(attendanceRequest)

    await user.click(await screen.findByText('2026-07-01(水)'))

    expect(await screen.findByRole('heading', { name: '日次勤怠' })).toBeInTheDocument()
    await waitFor(() => expect(attendanceApi.fetchWeek).toHaveBeenCalled())
  })

  it('shows the expense items for an expense claim subject', () => {
    renderPanel(expenseRequest)

    expect(screen.getByText('タクシー代')).toBeInTheDocument()
    // 合計金額(dl)と明細1件分の金額(テーブル行)の両方に同じ表記が出る。
    expect(screen.getAllByText('3,000円')).toHaveLength(2)
    expect(screen.getByText('個人立替')).toBeInTheDocument()
  })

  it('shows the target date, substitute date, and status for a shift swap request subject', () => {
    renderPanel(shiftSwapRequest)

    expect(screen.getByText('2026-07-05')).toBeInTheDocument()
    expect(screen.getByText('2026-07-12')).toBeInTheDocument()
    expect(screen.getByText('出張対応')).toBeInTheDocument()
    expect(screen.getByText('申請中')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '承認する' })).toBeInTheDocument()
  })

  it('disables actions for a shift swap request subject that is not submitted', () => {
    const approvedShiftSwap: WorkflowRequest = {
      ...shiftSwapRequest,
      subject: { ...shiftSwapRequest.subject!, status: 'approved' } as WorkflowRequest['subject'],
    }
    renderPanel(approvedShiftSwap)

    expect(screen.getByText('この申請は現在操作できません。')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
  })

  it('calls onApprove when the approve button is clicked', async () => {
    const user = userEvent.setup()
    const { onApprove } = renderPanel(genericRequest)

    await user.click(screen.getByRole('button', { name: '承認する' }))

    expect(onApprove).toHaveBeenCalledTimes(1)
  })

  it('calls onReturn with the entered comment when returning', async () => {
    const user = userEvent.setup()
    const { onReturn } = renderPanel(genericRequest)

    await user.type(screen.getByPlaceholderText('差戻しコメント'), '要修正')
    await user.click(screen.getByRole('button', { name: '差戻す' }))

    expect(onReturn).toHaveBeenCalledWith('要修正')
  })

  it('shows the 422 comment error under the comment input and the rest in the summary', () => {
    const errors = { comment: ['差戻しコメントのエラー'], unknown_key: ['未知のキーのエラー'] }
    renderPanel(genericRequest, { actionError: new ApiError(422, '最初のエラーの文', errors) })

    expect(screen.getAllByText('差戻しコメントのエラー')).toHaveLength(1)
    expect(screen.getAllByText('未知のキーのエラー')).toHaveLength(1)
    expect(screen.getAllByText('入力内容を確認してください。')).toHaveLength(1)
    expect(screen.queryByText('最初のエラーの文')).not.toBeInTheDocument()
  })

  it('keeps the comment error in the summary when the comment input is not drawn', () => {
    const approvedExpense: WorkflowRequest = {
      ...expenseRequest,
      subject: { ...expenseRequest.subject!, status: 'approved' } as WorkflowRequest['subject'],
    }
    renderPanel(approvedExpense, {
      actionError: new ApiError(422, '最初のエラーの文', { comment: ['差戻しコメントのエラー'] }),
    })

    expect(screen.getAllByText('差戻しコメントのエラー')).toHaveLength(1)
    expect(screen.getAllByText('入力内容を確認してください。')).toHaveLength(1)
  })

  it('disables actions when the subject is not in an actionable state', () => {
    const approvedExpense: WorkflowRequest = {
      ...expenseRequest,
      subject: { ...expenseRequest.subject!, status: 'approved' } as WorkflowRequest['subject'],
    }
    renderPanel(approvedExpense)

    expect(screen.getByText('この申請は現在操作できません。')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
  })

  it('shows the applicant’s used days over the past year for a paid leave request', async () => {
    renderPanel(paidLeaveRequest)

    expect(await screen.findByText('直近1年間の取得日数')).toBeInTheDocument()
    expect(screen.getByText('4日')).toBeInTheDocument()
  })

  it('does not show a request-group notice for a single-day paid leave request', async () => {
    renderPanel(paidLeaveRequest)

    await screen.findByText('直近1年間の取得日数')
    expect(screen.queryByText(/期間指定で/)).not.toBeInTheDocument()
  })

  it('shows a request-group notice for a multi-day (period) paid leave request', async () => {
    renderPanel(groupedPaidLeaveRequest)

    expect(await screen.findByText(/期間指定で3日分\(2026-08-10 〜 2026-08-12\)まとめて申請されています。/)).toBeInTheDocument()
  })

  it('shows a 却下 button next to 差戻す for an actionable generic request', async () => {
    renderPanel(genericRequest)

    expect(await screen.findByRole('button', { name: '却下' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '差戻す' })).toBeInTheDocument()
  })

  it('does not show a 却下 button for an app trust request (mcp_client), which is rejected only by returning it', async () => {
    renderPanel({
      ...genericRequest,
      subject_type: 'mcp_client',
      subject: { type: 'mcp_client', client_id: 'client-1', client_name: 'Claude Desktop', redirect_host: 'claude.ai', purpose: null },
    })

    expect(await screen.findByRole('button', { name: '差戻す' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '却下' })).not.toBeInTheDocument()
  })

  it('does not show a 却下 button when the request is not actionable', () => {
    renderPanel({ ...genericRequest, status: 'rejected' })

    expect(screen.getByText('この申請は現在操作できません。')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '却下' })).not.toBeInTheDocument()
  })

  it('explains that rejection is final in the reject dialog and requires a reason', async () => {
    const user = userEvent.setup()
    const { onReject } = renderPanel(genericRequest)

    await user.click(await screen.findByRole('button', { name: '却下' }))

    const dialog = await screen.findByRole('dialog', { name: '「名刺作成申請」を却下しますか?' })
    expect(within(dialog).getByText('却下すると、この申請は終了します。申請者は、内容を直して、「申請し直す」から新しい申請を出せます。直してほしい場合は、差戻しを使ってください。')).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '却下する' }))

    expect(within(dialog).getByText('却下理由を入力してください。')).toBeInTheDocument()
    expect(onReject).not.toHaveBeenCalled()
  })

  it('calls onReject with the reason from the reject dialog', async () => {
    const user = userEvent.setup()
    const { onReject } = renderPanel(genericRequest)

    await user.click(await screen.findByRole('button', { name: '却下' }))
    const dialog = await screen.findByRole('dialog', { name: '「名刺作成申請」を却下しますか?' })
    await user.type(within(dialog).getByPlaceholderText('却下理由'), '要件を満たしていません')
    await user.click(within(dialog).getByRole('button', { name: '却下する' }))

    await waitFor(() => expect(onReject).toHaveBeenCalledWith('要件を満たしていません'))
  })

  it('keeps the reject dialog open and shows the error when rejecting fails', async () => {
    const user = userEvent.setup()
    const onReject = vi.fn().mockRejectedValue(new ApiError(422, '却下できません', { reason: ['却下できません。'] }))
    renderPanel(genericRequest, { onReject })

    await user.click(await screen.findByRole('button', { name: '却下' }))
    const dialog = await screen.findByRole('dialog', { name: '「名刺作成申請」を却下しますか?' })
    await user.type(within(dialog).getByPlaceholderText('却下理由'), '理由')
    await user.click(within(dialog).getByRole('button', { name: '却下する' }))

    expect(await within(dialog).findByText('却下できません。')).toBeInTheDocument()
    expect(screen.getByRole('dialog', { name: '「名刺作成申請」を却下しますか?' })).toBeInTheDocument()
  })
})
