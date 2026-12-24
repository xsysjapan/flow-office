import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import { BULK_REJECTED_NOTICE } from '../../components/BulkActionDialog/BulkActionDialog'
import * as attachmentsApi from '../../api/attachments'
import type { User, WorkflowRequest, WorkflowRequestsToApproveResult } from '../../api/types'
import * as workflowRequestsApi from '../../api/workflowRequests'
import { notify } from '../../lib/notify'
import { ApprovalsPage } from './ApprovalsPage'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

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

const attendanceRow: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-2',
  title: '2026-07 月次勤怠',
  subject_type: 'attendance_month',
  subject_summary: { year_month: '2026-07', status: 'submitted' },
}

const attendanceDetail: WorkflowRequest = {
  ...attendanceRow,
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
    days: [],
  },
}

const expenseRow: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-3',
  title: '7月分の立替経費',
  subject_type: 'expense_claim',
  subject_summary: { title: '7月分の立替経費', status: 'in_review', total_amount: 3000 },
}

const specialLeaveRow: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-4',
  title: '特別休暇申請',
  subject_type: 'special_leave_request',
  subject_summary: {
    target_date: '2026-08-10',
    leave_type: 'full',
    leave_type_label: '全休',
    special_leave_type_name: '慶弔休暇(忌引)',
    hours: null,
    requested_days: 1,
    reason: null,
  },
}

const paidLeaveRow: WorkflowRequest = {
  ...genericRequest,
  id: 'workflow-request-5',
  title: '有給申請',
  subject_type: 'paid_leave_request',
  subject_summary: {
    target_date: '2026-08-12',
    leave_type: 'am_half',
    leave_type_label: '半休',
    hours: null,
    requested_days: 0.5,
    reason: null,
  },
}

const expenseDetail: WorkflowRequest = {
  ...expenseRow,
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
    items: [],
  },
}

const statusCounts = { submitted: 3, approved: 5, returned: 2, rejected: 1, cancelled: 1, all: 11 }

function LocationProbe() {
  const location = useLocation()
  return <div data-testid="location-search">{location.search}</div>
}

function renderPage(initialEntries?: string[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(attachmentsApi, 'fetchAttachments').mockResolvedValue([])
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={initialEntries}>
        <ApprovalsPage />
        <LocationProbe />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('ApprovalsPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
  })

  it('shows an empty state when there is nothing to approve', async () => {
    const empty: WorkflowRequestsToApproveResult = { data: [], meta: { current_page: 1, last_page: 1, total: 0, status_counts: statusCounts }, links: { next: null, prev: null } }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(empty)

    renderPage()

    expect(await screen.findByText('承認待ちの申請はありません。')).toBeInTheDocument()
  })

  it('lists requests of every subject_type with a type badge', async () => {
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest, attendanceRow, expenseRow],
      meta: { current_page: 1, last_page: 1, total: 3, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    expect(await screen.findByText('名刺作成申請')).toBeInTheDocument()
    expect(screen.getByText('2026-07 月次勤怠')).toBeInTheDocument()
    expect(screen.getByText('7月分の立替経費')).toBeInTheDocument()
    expect(screen.getByText('申請')).toBeInTheDocument()
    expect(screen.getByText('勤怠')).toBeInTheDocument()
    expect(screen.getByText('経費')).toBeInTheDocument()
  })

  it('opens the detail panel and approves an attendance month through the common workflow-request API', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [attendanceRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(attendanceDetail)
    const approveWorkflowRequest = vi.spyOn(workflowRequestsApi, 'approveWorkflowRequest').mockResolvedValue({} as never)

    renderPage()

    await user.click(await screen.findByText('2026-07 月次勤怠'))
    await user.click(await screen.findByRole('button', { name: '承認する' }))
    expect(approveWorkflowRequest).not.toHaveBeenCalled()
    expect(await screen.findByText('この申請を承認しますか?')).toBeInTheDocument()
    expect(screen.getByText('承認すると取り消せません。申請者に承認の通知が届きます。')).toBeInTheDocument()
    await user.click(within(screen.getByRole('dialog', { name: 'この申請を承認しますか?' })).getByRole('button', { name: '承認する' }))

    await waitFor(() => expect(approveWorkflowRequest).toHaveBeenCalledWith('workflow-request-2'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請を承認しました'))
  })

  it('opens the detail panel and returns an expense claim through the common workflow-request API', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [expenseRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(expenseDetail)
    const returnWorkflowRequest = vi.spyOn(workflowRequestsApi, 'returnWorkflowRequest').mockResolvedValue({} as never)

    renderPage()

    await user.click(await screen.findByText('7月分の立替経費'))
    await user.type(await screen.findByPlaceholderText('差戻しコメント'), '要修正')
    await user.click(screen.getByRole('button', { name: '差戻す' }))

    expect(returnWorkflowRequest).toHaveBeenCalledWith('workflow-request-3', '要修正')
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請を差し戻しました'))
  })

  it('opens the detail panel and rejects a generic request with the reason through the common workflow-request API', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(genericRequest)
    const rejectWorkflowRequest = vi.spyOn(workflowRequestsApi, 'rejectWorkflowRequest').mockResolvedValue({} as never)

    renderPage()

    await user.click(await screen.findByText('名刺作成申請'))
    await user.click(await screen.findByRole('button', { name: '却下' }))
    const dialog = await screen.findByRole('dialog', { name: '「名刺作成申請」を却下しますか?' })
    await user.type(within(dialog).getByPlaceholderText('却下理由'), '要件を満たしていません')
    await user.click(within(dialog).getByRole('button', { name: '却下する' }))

    await waitFor(() => expect(rejectWorkflowRequest).toHaveBeenCalledWith('workflow-request-1', '要件を満たしていません'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請を却下しました'))
  })

  it('approves a generic workflow request (subject_type=null) via the workflow-request API', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(genericRequest)
    const approveWorkflowRequest = vi.spyOn(workflowRequestsApi, 'approveWorkflowRequest').mockResolvedValue({} as never)

    renderPage()

    await user.click(await screen.findByText('名刺作成申請'))
    await user.click(await screen.findByRole('button', { name: '承認する' }))
    await user.click(within(screen.getByRole('dialog', { name: 'この申請を承認しますか?' })).getByRole('button', { name: '承認する' }))

    await waitFor(() => expect(approveWorkflowRequest).toHaveBeenCalledWith('workflow-request-1'))
  })

  it('sends status=submitted on initial load', async () => {
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    const fetchToApprove = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    await screen.findByText('名刺作成申請')

    expect(fetchToApprove).toHaveBeenCalledWith({ status: 'submitted', yearMonth: undefined, page: 1 })
  })

  it('changing the status tab refetches with the new status and resets to page 1', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    const fetchToApprove = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()
    await screen.findByText('名刺作成申請')

    await user.click(screen.getByRole('tab', { name: '承認済み 5件' }))

    expect(fetchToApprove).toHaveBeenLastCalledWith({ status: 'approved', yearMonth: undefined, page: 1 })
  })

  it('the "すべて" tab sends status=all', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    const fetchToApprove = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()
    await screen.findByText('名刺作成申請')

    await user.click(screen.getByRole('tab', { name: 'すべて 11件' }))

    expect(fetchToApprove).toHaveBeenLastCalledWith({ status: 'all', yearMonth: undefined, page: 1 })
  })

  it('pagination controls call onPageChange and refetch with the new page', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 2, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    const fetchToApprove = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()
    await screen.findByText('名刺作成申請')

    await user.click(screen.getByRole('button', { name: '次のページ' }))

    expect(fetchToApprove).toHaveBeenLastCalledWith({ status: 'submitted', yearMonth: undefined, page: 2 })
  })

  it('shows a subtitle line with the specific special-leave type name, distinguishing it from other special leaves', async () => {
    const withData: WorkflowRequestsToApproveResult = {
      data: [specialLeaveRow, paidLeaveRow],
      meta: { current_page: 1, last_page: 1, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    await screen.findByText('特別休暇申請')
    expect(screen.getByText('2026-08-10 慶弔休暇(忌引)')).toBeInTheDocument()
    expect(screen.getByText('2026-08-12 半休')).toBeInTheDocument()
  })

  it('labels a leave cancellation request as 取消の申請 with the period and kind of the original leave', async () => {
    const cancellationRow: WorkflowRequest = {
      ...paidLeaveRow,
      id: 'workflow-request-7',
      title: '8月の休暇の取消',
      subject_type: 'paid_leave_cancellation',
      subject_summary: {
        target_date: '2026-08-10',
        dates: ['2026-08-10', '2026-08-11'],
        leave_type: 'full',
        leave_type_label: '全休',
        hours: null,
        requested_days: 2,
        reason: null,
      },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue({
      data: [cancellationRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    })

    renderPage()

    await screen.findByText('8月の休暇の取消')
    expect(screen.getByText('有給休暇の取消の申請')).toBeInTheDocument()
    expect(screen.getByText('2026-08-10〜2026-08-11(2日) 全休')).toBeInTheDocument()
  })

  it('shows the period and days of a multi-day leave request in the subtitle', async () => {
    const multiDayRow: WorkflowRequest = {
      ...paidLeaveRow,
      id: 'workflow-request-6',
      subject_summary: {
        target_date: '2026-08-10',
        dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
        leave_type: 'full',
        leave_type_label: '全休',
        hours: null,
        requested_days: 3,
        reason: null,
      },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue({
      data: [multiDayRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    })

    renderPage()

    expect(await screen.findByText('2026-08-10〜2026-08-12(3日) 全休')).toBeInTheDocument()
  })

  it('shows the year_month subtitle for an attendance month row', async () => {
    const withData: WorkflowRequestsToApproveResult = {
      data: [attendanceRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    await screen.findByText('2026-07 月次勤怠')
    expect(screen.getAllByText('2026-07').length).toBeGreaterThan(0)
  })

  it('only shows a selection checkbox for actionable rows', async () => {
    const approvedAttendanceRow: WorkflowRequest = {
      ...attendanceRow,
      id: 'workflow-request-approved',
      title: '2026-06 月次勤怠(承認済み)',
      subject_summary: { year_month: '2026-06', status: 'approved' },
    }
    const withData: WorkflowRequestsToApproveResult = {
      data: [attendanceRow, approvedAttendanceRow],
      meta: { current_page: 1, last_page: 1, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    await screen.findByText('2026-07 月次勤怠')
    expect(screen.getByLabelText('2026-07 月次勤怠を選択')).toBeInTheDocument()
    expect(screen.queryByLabelText('2026-06 月次勤怠(承認済み)を選択')).not.toBeInTheDocument()
  })

  it('renders the selection column (header and cells) only when at least one row is actionable', async () => {
    const approvedAttendanceRow: WorkflowRequest = {
      ...attendanceRow,
      id: 'workflow-request-approved',
      title: '2026-06 月次勤怠(承認済み)',
      subject_summary: { year_month: '2026-06', status: 'approved' },
    }
    const fetchSpy = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove')
    fetchSpy.mockResolvedValue({
      data: [approvedAttendanceRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    })

    const { unmount } = renderPage()
    await screen.findByText('2026-06 月次勤怠(承認済み)')
    const columnsWithoutSelection = document.querySelectorAll('thead th').length
    expect(document.querySelectorAll('tbody tr:first-child td')).toHaveLength(columnsWithoutSelection)
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
    unmount()

    fetchSpy.mockResolvedValue({
      data: [attendanceRow, approvedAttendanceRow],
      meta: { current_page: 1, last_page: 1, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    })
    renderPage()
    await screen.findByText('2026-07 月次勤怠')
    expect(document.querySelectorAll('thead th')).toHaveLength(columnsWithoutSelection + 1)
    expect(document.querySelectorAll('tbody tr:first-child td')).toHaveLength(columnsWithoutSelection + 1)
    expect(screen.getByLabelText('2026-07 月次勤怠を選択')).toBeInTheDocument()
  })

  it('bulk-approves selected rows by calling the bulk approve API once with the workflow request ids and clears the selection', async () => {
    const user = userEvent.setup()
    const secondGenericRequest: WorkflowRequest = {
      ...genericRequest,
      id: 'workflow-request-generic-2',
      title: '交通費申請',
    }
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest, secondGenericRequest],
      meta: { current_page: 1, last_page: 1, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    // 件ごとの詳細取得・承認のAPIは呼ばない
    const fetchDetail = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest')
    const approveWorkflowRequest = vi.spyOn(workflowRequestsApi, 'approveWorkflowRequest')
    const bulkApprove = vi.spyOn(workflowRequestsApi, 'bulkApproveWorkflowRequests').mockResolvedValue({ data: [] })

    renderPage()

    await screen.findByText('名刺作成申請')

    await user.click(screen.getByLabelText('名刺作成申請を選択'))
    await user.click(screen.getByLabelText('交通費申請を選択'))
    expect(await screen.findByText('2件を選択中')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'まとめて承認する' }))
    expect(await screen.findByText('選択した2件を承認しますか?')).toBeInTheDocument()
    expect(screen.getByText('承認すると取り消せません。申請者に承認の通知が届きます。')).toBeInTheDocument()
    expect(bulkApprove).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: '2件を承認する' }))

    await waitFor(() => expect(bulkApprove).toHaveBeenCalledTimes(1))
    expect(bulkApprove).toHaveBeenCalledWith([genericRequest.id, secondGenericRequest.id])
    expect(approveWorkflowRequest).not.toHaveBeenCalled()
    expect(fetchDetail).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.queryByText(/件を選択中/)).not.toBeInTheDocument())
    expect(notify.success).toHaveBeenCalledWith('2件の申請を承認しました')
  })

  it('shows the rejected rows with the reasons, says nothing was approved and keeps the whole selection', async () => {
    const user = userEvent.setup()
    const secondGenericRequest: WorkflowRequest = {
      ...genericRequest,
      id: 'workflow-request-generic-2',
      title: '交通費申請',
    }
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest, secondGenericRequest],
      meta: { current_page: 1, last_page: 1, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    vi.spyOn(workflowRequestsApi, 'bulkApproveWorkflowRequests').mockRejectedValue(
      new ApiError(
        422,
        '選んだ対象のうち、処理できないものがあります。',
        { 'items.workflow-request-generic-2': ['提出済みの申請のみ承認できます。'] },
        'bulk_operation_rejected',
        // 応答に表示名が無い場合は、画面が持つ申請のタイトルで表示する
        [{ id: 'workflow-request-generic-2', message: '提出済みの申請のみ承認できます。' }],
      ),
    )

    renderPage()

    await screen.findByText('名刺作成申請')
    await user.click(screen.getByLabelText('名刺作成申請を選択'))
    await user.click(screen.getByLabelText('交通費申請を選択'))
    await user.click(screen.getByRole('button', { name: 'まとめて承認する' }))
    await user.click(await screen.findByRole('button', { name: '2件を承認する' }))

    expect(await screen.findByText('承認の結果')).toBeInTheDocument()
    expect(screen.getByText(BULK_REJECTED_NOTICE)).toBeInTheDocument()
    expect(screen.getByText('交通費申請: 提出済みの申請のみ承認できます。')).toBeInTheDocument()
    expect(notify.success).not.toHaveBeenCalled()
    expect(screen.getByText('2件を選択中')).toBeInTheDocument()
    expect(screen.getByLabelText('名刺作成申請を選択')).toBeChecked()
    expect(screen.getByLabelText('交通費申請を選択')).toBeChecked()
  })

  it('clears selection when the status tab changes', async () => {
    const user = userEvent.setup()
    const secondGenericRequest: WorkflowRequest = {
      ...genericRequest,
      id: 'workflow-request-generic-2',
      title: '交通費申請',
    }
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest, secondGenericRequest],
      meta: { current_page: 1, last_page: 1, total: 2, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    await screen.findByText('名刺作成申請')
    await user.click(screen.getByLabelText('名刺作成申請を選択'))
    expect(await screen.findByText('1件を選択中')).toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: '承認済み 5件' }))

    expect(screen.queryByText('1件を選択中')).not.toBeInTheDocument()
  })

  it('opens the detail panel automatically when the URL has a requestId query parameter', async () => {
    const withData: WorkflowRequestsToApproveResult = {
      data: [attendanceRow],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(attendanceDetail)

    renderPage([`/approvals?requestId=${attendanceRow.id}`])

    expect(await screen.findByRole('button', { name: '承認する' })).toBeInTheDocument()
  })

  it('clears selection when the year-month filter changes', async () => {
    const user = userEvent.setup()
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage()

    await screen.findByText('名刺作成申請')
    await user.click(screen.getByLabelText('名刺作成申請を選択'))
    expect(await screen.findByText('1件を選択中')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: '年月' }))
    await user.click(screen.getByRole('button', { name: '今月' }))

    await waitFor(() => expect(screen.queryByText('1件を選択中')).not.toBeInTheDocument())
  })
  it('ignores an invalid yearMonth query param and removes it from the URL', async () => {
    const withData: WorkflowRequestsToApproveResult = {
      data: [genericRequest],
      meta: { current_page: 1, last_page: 1, total: 1, status_counts: statusCounts },
      links: { next: null, prev: null },
    }
    const fetchToApprove = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(withData)

    renderPage(['/approvals?yearMonth=bad'])
    await screen.findByText('名刺作成申請')

    await waitFor(() => expect(screen.getByTestId('location-search').textContent).not.toContain('yearMonth'))
    expect(fetchToApprove).toHaveBeenCalled()
    for (const call of fetchToApprove.mock.calls) {
      expect(call[0]?.yearMonth).toBeUndefined()
    }
  })


  it('removes an invalid page from the URL', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, total: 0, status_counts: statusCounts },
      links: { next: null, prev: null },
    } as WorkflowRequestsToApproveResult)

    renderPage(['/approvals?page=0&status=approved'])

    await waitFor(() => expect(screen.getByTestId('location-search')).toHaveTextContent(/^\?status=approved$/))
  })

  function emptyResult(): WorkflowRequestsToApproveResult {
    return { data: [], meta: { current_page: 1, last_page: 1, total: 0, status_counts: statusCounts }, links: { next: null, prev: null } }
  }

  it('shows the count on each status tab', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(emptyResult())

    renderPage()

    expect(await screen.findByRole('tab', { name: '承認待ち 3件' })).toHaveAttribute('aria-selected', 'true')
    expect(screen.getByRole('tab', { name: '承認済み 5件' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: '差戻し済み 2件' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: '却下 1件' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: '取消 1件' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: 'すべて 11件' })).toBeInTheDocument()
  })

  it('shows the rejected requests when the 却下 tab is selected', async () => {
    const fetchToApprove = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(emptyResult())

    renderPage()
    const tab = await screen.findByRole('tab', { name: '却下 1件', hidden: true })
    fireEvent.mouseDown(tab, { button: 0 })

    await waitFor(() => expect(screen.getByTestId('location-search').textContent).toContain('status=rejected'))
    expect(fetchToApprove).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'rejected' }))
    expect(await screen.findByText('却下された申請はありません。')).toBeInTheDocument()
  })

  it('switching the tab changes status in the URL, drops page and keeps yearMonth and requestId', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(emptyResult())
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(attendanceDetail)

    renderPage(['/approvals?yearMonth=2026-07&page=2&requestId=workflow-request-2'])
    // 詳細パネル(モーダル)が開いている間もタブ操作でrequestIdが保たれることを確かめる
    const tab = await screen.findByRole('tab', { name: '承認済み 5件', hidden: true })
    fireEvent.mouseDown(tab, { button: 0 })

    await waitFor(() => expect(screen.getByTestId('location-search').textContent).toContain('status=approved'))
    const search = screen.getByTestId('location-search').textContent ?? ''
    expect(search).not.toContain('page=')
    expect(search).toContain('yearMonth=2026-07')
    expect(search).toContain('requestId=workflow-request-2')
  })

  it('clearing the search conditions removes yearMonth and keeps the status tab', async () => {
    const user = userEvent.setup()
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(emptyResult())

    renderPage(['/approvals?status=approved'])
    expect(screen.queryByRole('button', { name: '検索条件をクリア' })).not.toBeInTheDocument()
    await screen.findByRole('tab', { name: '承認済み 5件' })

    await user.click(screen.getByRole('button', { name: '年月' }))
    await user.click(screen.getByRole('button', { name: '今月' }))
    await waitFor(() => expect(screen.getByTestId('location-search').textContent).toContain('yearMonth='))

    await user.click(screen.getAllByRole('button', { name: '検索条件をクリア' })[0])

    await waitFor(() => expect(screen.getByTestId('location-search').textContent).not.toContain('yearMonth'))
    expect(screen.getByTestId('location-search').textContent).toContain('status=approved')
    expect(screen.getByRole('tab', { name: '承認済み 5件' })).toHaveAttribute('aria-selected', 'true')
  })

  it('shows the tab specific empty state when the approved tab has no rows', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(emptyResult())

    renderPage(['/approvals?status=approved'])

    expect(await screen.findByText('承認済みの申請はありません。')).toBeInTheDocument()
  })

  it('shows the filtered empty state when a year-month yields no rows', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue(emptyResult())

    renderPage(['/approvals?yearMonth=2026-07'])

    expect(await screen.findByText('条件に一致する申請はありません。')).toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: '検索条件をクリア' })).toHaveLength(2)
  })

  it('keeps the tabs and filter bar when a later fetch fails', async () => {
    const user = userEvent.setup()
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove')
      .mockResolvedValueOnce(emptyResult())
      .mockRejectedValue(new ApiError(500, '取得に失敗'))

    renderPage()
    await screen.findByRole('tab', { name: '承認済み 5件' })

    await user.click(screen.getByRole('tab', { name: '承認済み 5件' }))

    expect(await screen.findByText('取得に失敗')).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: '承認済み' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '年月' })).toBeInTheDocument()
  })
})
