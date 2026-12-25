import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as attachmentsApi from '../../api/attachments'
import * as attendanceApi from '../../api/attendance'
import { ApiError } from '../../api/client'
import * as expenseClaimsApi from '../../api/expenseClaims'
import type { AttendanceDay, ExpenseClaim, ExpenseClaimHistoryEntry, User, WorkflowRequest } from '../../api/types'
import * as workflowRequestsApi from '../../api/workflowRequests'
import { notify } from '../../lib/notify'
import { ExpenseClaimDetailPage } from './ExpenseClaimDetailPage'

vi.mock('../../lib/notify', () => ({
  notify: { success: vi.fn() },
}))

const applicant: User = {
  id: 'applicant-1',
  name: '申請者太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const approver: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

let currentUser: User = applicant

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: currentUser }),
}))

const claimItem = {
  id: 'item-1',
  claim_id: 'claim-1',
  category_id: 1,
  category: { id: 1, code: 'transportation', name: '交通費', evidence_type_default: 'fact_reference_available' as const },
  usage_date: '2026-07-04',
  description: '自宅 → 本社(電車)',
  amount: 420,
  project_id: null,
  evidence_type: 'fact_reference_available' as const,
  fact_reference_type: 'attendance_day' as const,
  fact_reference_id: 'attendance-day-1',
  commuting_deduction_amount: null,
}

const inReviewClaim: ExpenseClaim = {
  id: 'claim-1',
  employee_id: 'applicant-1',
  employee: applicant,
  period_from: '2026-07-01',
  period_to: '2026-07-31',
  status: 'in_review',
  workflow_request_id: 'workflow-request-claim-1',
  approver_user_id: 'approver-1',
  approver,
  total_amount: 420,
  submitted_at: '2026-07-05T00:00:00+09:00',
  approved_at: null,
  items: [claimItem],
}

const historyEntry: ExpenseClaimHistoryEntry = {
  id: 1,
  action: 'submitted',
  actor_user_id: 'applicant-1',
  comment: null,
  occurred_at: '2026-07-05T00:00:00+09:00',
}

const attendanceDay: AttendanceDay = {
  id: 'attendance-day-1',
  user_id: 'applicant-1',
  work_date: '2026-07-04',
  status: 'clocked_out',
  actual_start_at: '2026-07-04T09:00:00+09:00',
  actual_end_at: '2026-07-04T18:00:00+09:00',
  work_type: null,
  work_location_type: 'client_site',
  note: null,
  is_locked: false,
  breaks: [],
  calculation: null,
}

function renderPage(claim: ExpenseClaim, state?: unknown, search = '', history: ExpenseClaimHistoryEntry[] = [historyEntry]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(claim)
  vi.spyOn(expenseClaimsApi, 'fetchExpenseClaimHistory').mockResolvedValue(history)
  vi.spyOn(attachmentsApi, 'fetchAttachments').mockResolvedValue([])
  vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([attendanceDay])

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[{ pathname: `/expenses/${claim.id}`, search, state }]}>
        <Routes>
          <Route path="/expenses/:id" element={<ExpenseClaimDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

/** 「申請し直す」の元の経費の申請。状態(差戻し・却下)で、再申請の画面の案内が変わる。 */
const originWorkflowRequest: WorkflowRequest = {
  id: 'wf-1',
  title: '経費精算',
  status: 'rejected',
  form_data: {},
  approver,
  submitted_at: null,
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  rejected_at: '2026-08-02T00:00:00+09:00',
  rejection_reason: '金額が規程を超えています',
  created_at: null,
}

describe('ExpenseClaimDetailPage', () => {
  beforeEach(() => {
    currentUser = applicant
  })

  it('says the origin was rejected and shows the previous rejection reason when resubmitting a rejected claim', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(originWorkflowRequest)

    renderPage(inReviewClaim, undefined, '?resubmissionOf=wf-1')

    expect(await screen.findByText('却下された申請を元にしています')).toBeInTheDocument()
    expect(screen.getByText('前回の却下理由')).toBeInTheDocument()
    expect(screen.getByText('金額が規程を超えています')).toBeInTheDocument()
  })

  it('shows no rejection notice when the origin was returned', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue({
      ...originWorkflowRequest,
      status: 'returned',
      returned_at: '2026-08-02T00:00:00+09:00',
      rejected_at: null,
      rejection_reason: null,
    })

    renderPage(inReviewClaim, undefined, '?resubmissionOf=wf-1')

    expect(await screen.findByText('経費精算(2026-07-01 〜 2026-07-31)')).toBeInTheDocument()
    expect(screen.queryByText('却下された申請を元にしています')).not.toBeInTheDocument()
    expect(screen.queryByText('前回の却下理由')).not.toBeInTheDocument()
  })

  it('shows approve and return actions for the approver on an in_review claim', async () => {
    currentUser = approver
    renderPage(inReviewClaim)

    expect(await screen.findByRole('button', { name: '承認する' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '差戻す' })).toBeInTheDocument()
  })

  it('shows the reconciliation reference for the applicant approver to compare', async () => {
    currentUser = approver
    renderPage(inReviewClaim)

    expect(await screen.findByText('2026-07-04 客先と記録あり')).toBeInTheDocument()
  })

  it('approves through the common workflow-request API, then refetches the claim detail, and shows a toast', async () => {
    currentUser = approver
    vi.mocked(notify.success).mockClear()
    const approveWorkflowRequest = vi
      .spyOn(workflowRequestsApi, 'approveWorkflowRequest')
      .mockResolvedValue({} as never)

    renderPage(inReviewClaim)
    await userEvent.click(await screen.findByRole('button', { name: '承認する' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('この経費精算を承認しますか?')).toBeInTheDocument()
    expect(approveWorkflowRequest).not.toHaveBeenCalled()

    const fetchCountBeforeApprove = vi.mocked(expenseClaimsApi.fetchExpenseClaim).mock.calls.length
    await userEvent.click(within(dialog).getByRole('button', { name: '承認する' }))

    await waitFor(() => expect(approveWorkflowRequest).toHaveBeenCalledWith('workflow-request-claim-1'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('経費精算を承認しました'))
    await waitFor(() =>
      expect(vi.mocked(expenseClaimsApi.fetchExpenseClaim).mock.calls.length).toBeGreaterThan(fetchCountBeforeApprove),
    )
  })

  it('shows a toast and refetches the claim detail when the claim is returned', async () => {
    currentUser = approver
    vi.mocked(notify.success).mockClear()
    vi.spyOn(workflowRequestsApi, 'returnWorkflowRequest').mockResolvedValue({} as never)

    renderPage(inReviewClaim)
    await userEvent.type(await screen.findByPlaceholderText('差戻しコメント'), '不備があります')
    const fetchCountBeforeReturn = vi.mocked(expenseClaimsApi.fetchExpenseClaim).mock.calls.length
    await userEvent.click(screen.getByRole('button', { name: '差戻す' }))

    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('経費精算を差し戻しました'))
    await waitFor(() =>
      expect(vi.mocked(expenseClaimsApi.fetchExpenseClaim).mock.calls.length).toBeGreaterThan(fetchCountBeforeReturn),
    )
  })

  it('returns the claim with a comment through the common workflow-request API when the approver clicks return', async () => {
    currentUser = approver
    const returnWorkflowRequest = vi
      .spyOn(workflowRequestsApi, 'returnWorkflowRequest')
      .mockResolvedValue({} as never)

    renderPage(inReviewClaim)
    await userEvent.type(await screen.findByPlaceholderText('差戻しコメント'), '領収書を確認してください')
    await userEvent.click(screen.getByRole('button', { name: '差戻す' }))

    await waitFor(() =>
      expect(returnWorkflowRequest).toHaveBeenCalledWith('workflow-request-claim-1', '領収書を確認してください'),
    )
  })

  it('hides the approve and return actions when the claim has no workflow_request_id', async () => {
    currentUser = approver
    renderPage({ ...inReviewClaim, workflow_request_id: null })

    expect(await screen.findByText('承認者')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '差戻す' })).not.toBeInTheDocument()
  })

  it('hides the approve and return actions for a non-approver even when a workflow_request_id exists', async () => {
    renderPage(inReviewClaim)

    expect(await screen.findByText('承認者')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '差戻す' })).not.toBeInTheDocument()
  })

  it('shows a cancel trigger for the applicant', async () => {
    renderPage(inReviewClaim)

    expect(await screen.findByRole('button', { name: '取り消す' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
  })

  it('links back to the expense claim list', async () => {
    renderPage(inReviewClaim)

    expect(await screen.findByRole('link', { name: '経費精算に戻る' })).toHaveAttribute('href', '/expenses')
  })

  it('returns to the originating list when opened with a back state', async () => {
    renderPage(inReviewClaim, { backTo: { pathname: '/expenses', search: '?page=2', hash: '' } })

    expect(await screen.findByRole('link', { name: '経費精算に戻る' })).toHaveAttribute('href', '/expenses?page=2')
  })

  it('cancels the claim with a reason after confirming in the dialog', async () => {
    vi.spyOn(expenseClaimsApi, 'cancelExpenseClaim').mockResolvedValue({ ...inReviewClaim, status: 'cancelled' })

    renderPage(inReviewClaim)
    await userEvent.click(await screen.findByRole('button', { name: '取り消す' }))
    await userEvent.type(await screen.findByLabelText('取消理由'), '出張が中止になったため')
    await userEvent.click(screen.getByRole('button', { name: '取り消しを確定する' }))

    await waitFor(() =>
      expect(expenseClaimsApi.cancelExpenseClaim).toHaveBeenCalledWith('claim-1', '出張が中止になったため'),
    )
  })

  it('shows a validation error and does not cancel when no reason is entered', async () => {
    const cancelSpy = vi.spyOn(expenseClaimsApi, 'cancelExpenseClaim')
    cancelSpy.mockClear()

    renderPage(inReviewClaim)
    await userEvent.click(await screen.findByRole('button', { name: '取り消す' }))
    await userEvent.click(screen.getByRole('button', { name: '取り消しを確定する' }))

    const message = await screen.findByText('取消理由を入力してください')
    expect(message).toBeInTheDocument()
    // 取消理由の入力の下に出る(ダイアログ上部のまとめての表示ではない)。
    expect(screen.getByLabelText('取消理由')).toHaveAccessibleDescription('取消理由を入力してください')
    expect(screen.queryByText('入力内容を確認してください。')).not.toBeInTheDocument()
    expect(cancelSpy).not.toHaveBeenCalled()
  })

  it('shows the event history', async () => {
    renderPage(inReviewClaim)

    expect(await screen.findByText('提出')).toBeInTheDocument()
  })

  it('shows 却下 for a rejected claim and 却下 in the history for the rejected action', async () => {
    renderPage(
      { ...inReviewClaim, status: 'returned', is_rejection: true, workflow_request_id: null, approver: undefined },
      undefined,
      '',
      [{ ...historyEntry, id: 2, action: 'rejected', comment: '金額を確認してください' }],
    )

    const history = await screen.findByRole('list', { name: '履歴' })
    expect(within(history).getByText('却下: 金額を確認してください')).toBeInTheDocument()
    expect(screen.getByText('却下')).toBeInTheDocument()
  })

  it('shows 差戻し for a returned claim without the rejection flag', async () => {
    renderPage({ ...inReviewClaim, status: 'returned', workflow_request_id: null, approver: undefined })

    expect(await screen.findByText('差戻し')).toBeInTheDocument()
    expect(screen.queryByText('却下')).not.toBeInTheDocument()
  })

  it('shows a placeholder title when the period has not been calculated yet', async () => {
    renderPage({ ...inReviewClaim, period_from: null, period_to: null })

    expect(await screen.findByText('経費精算(対象期間未確定)')).toBeInTheDocument()
  })

  it('shows the claim title instead of the generic label when one has been set', async () => {
    renderPage({ ...inReviewClaim, title: '大阪出張分' })

    expect(await screen.findByText(`大阪出張分(${inReviewClaim.period_from} 〜 ${inReviewClaim.period_to})`)).toBeInTheDocument()
  })

  describe('422の項目エラー', () => {
    function expectEachOnce(errors: Record<string, string[]>) {
      for (const messages of Object.values(errors)) {
        expect(screen.getAllByText(messages[0])).toHaveLength(1)
      }
      expect(screen.getAllByText('入力内容を確認してください。')).toHaveLength(1)
      expect(screen.queryByText('最初のエラーの文')).not.toBeInTheDocument()
    }

    it('shows the cancel reason error under the reason field in the dialog', async () => {
      const errors = { reason: ['取消理由のエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'cancelExpenseClaim').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage(inReviewClaim)
      await userEvent.click(await screen.findByRole('button', { name: '取り消す' }))
      await userEvent.type(await screen.findByLabelText('取消理由'), '理由')
      await userEvent.click(screen.getByRole('button', { name: '取り消しを確定する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
      expect(screen.getByLabelText('取消理由')).toHaveAccessibleDescription('取消理由のエラー')
    })

    it('shows the return comment error under the comment input', async () => {
      currentUser = approver
      const errors = { comment: ['差戻しコメントのエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(workflowRequestsApi, 'returnWorkflowRequest').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage(inReviewClaim)
      await userEvent.type(await screen.findByPlaceholderText('差戻しコメント'), '不備')
      await userEvent.click(screen.getByRole('button', { name: '差戻す' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('shows the approver error next to the approver picker when submitting a draft', async () => {
      const errors = { approver_user_id: ['承認者のエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'submitExpenseClaim').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage({ ...inReviewClaim, status: 'draft' })
      await userEvent.click(await screen.findByRole('button', { name: '申請する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })
  })
})
