import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as assetApi from '../../api/asset'
import * as attachmentsApi from '../../api/attachments'
import { ApiError } from '../../api/client'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type {
  Asset,
  Attachment,
  RequestFormFieldSchema,
  RequestType,
  User,
  WorkflowRequest,
  WorkflowRequestHistoryEntry,
} from '../../api/types'
import { notify } from '../../lib/notify'
import { WorkflowRequestDetailPage } from './WorkflowRequestDetailPage'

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

const submittedRequest: WorkflowRequest = {
  id: 'workflow-request-1',
  title: 'タクシー代',
  status: 'submitted',
  form_data: { amount: '1200' },
  applicant,
  approver,
  submitted_at: '2026-07-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: '2026-07-01T00:00:00+09:00',
}

const historyEntry: WorkflowRequestHistoryEntry = {
  id: 1,
  action: 'drafted',
  actor_user_id: 'applicant-1',
  comment: null,
  occurred_at: '2026-07-01T00:00:00+09:00',
}

function requestTypeWith(code: string, form_schema: RequestFormFieldSchema[]): RequestType {
  return {
    id: '00000000-0000-4000-8000-000000000001',
    code,
    name: '申請種別',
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

function renderPage(
  request: WorkflowRequest,
  attachments: Attachment[] = [],
  entry: string | { pathname: string; state: unknown } = `/requests/${request.id}`,
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(request)
  vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestHistory').mockResolvedValue([historyEntry])
  vi.spyOn(attachmentsApi, 'fetchAttachments').mockResolvedValue(attachments)

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <Routes>
          <Route path="/requests/:id" element={<WorkflowRequestDetailPage />} />
          <Route path="/requests/new" element={<LocationProbe testId="new-request-location" />} />
          <Route path="/paid-leave" element={<LocationProbe testId="paid-leave-location" />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

function LocationProbe({ testId }: { testId: string }) {
  const location = useLocation()
  return <div data-testid={testId}>{`${location.pathname}${location.search}`}</div>
}

describe('WorkflowRequestDetailPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    currentUser = applicant
  })

  it('shows a back link to the request list when opened directly', async () => {
    renderPage(submittedRequest)

    expect(await screen.findByRole('link', { name: '申請一覧に戻る' })).toHaveAttribute('href', '/requests')
  })

  it('returns to the origin screen with its query when opened from the request list', async () => {
    renderPage(submittedRequest, [], {
      pathname: `/requests/${submittedRequest.id}`,
      state: { backTo: { pathname: '/requests', search: '?status=pending&page=2', hash: '' } },
    })

    expect(await screen.findByRole('link', { name: '申請一覧に戻る' })).toHaveAttribute(
      'href',
      '/requests?status=pending&page=2',
    )
  })

  it('returns to the paid leave screen when opened from it', async () => {
    renderPage(submittedRequest, [], {
      pathname: `/requests/${submittedRequest.id}`,
      state: { backTo: { pathname: '/paid-leave', search: '', hash: '' } },
    })

    expect(await screen.findByRole('link', { name: '有給に戻る' })).toHaveAttribute('href', '/paid-leave')
  })

  it('shows a permission denied state instead of a generic error on 403', async () => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockRejectedValue(new ApiError(403, 'Forbidden'))

    render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={['/requests/workflow-request-1']}>
          <Routes>
            <Route path="/requests/:id" element={<WorkflowRequestDetailPage />} />
          </Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    )

    expect(await screen.findByText(/権限がありません/)).toBeInTheDocument()
  })

  it('shows submit and cancel actions for the applicant on a draft request', async () => {
    renderPage({ ...submittedRequest, status: 'draft', submitted_at: null })

    expect(await screen.findByRole('button', { name: '提出する' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '取消' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
  })

  it('hides the cancel button for an attendance_month request when the applicant lacks attendance.submission_revoke', async () => {
    currentUser = applicant
    renderPage({ ...submittedRequest, status: 'draft', submitted_at: null, subject_type: 'attendance_month' })

    await screen.findByRole('button', { name: '提出する' })
    expect(screen.queryByRole('button', { name: '取消' })).not.toBeInTheDocument()
  })

  it('shows the cancel button for an attendance_month request when the applicant has attendance.submission_revoke', async () => {
    currentUser = { ...applicant, effective_permissions: ['attendance.submission_revoke'] }
    renderPage({ ...submittedRequest, status: 'draft', submitted_at: null, subject_type: 'attendance_month' })

    expect(await screen.findByRole('button', { name: '取消' })).toBeInTheDocument()
  })

  it('shows approve and return actions for the approver on a submitted request', async () => {
    currentUser = approver
    renderPage(submittedRequest)

    expect(await screen.findByRole('button', { name: '承認する' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '差戻す' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '提出する' })).not.toBeInTheDocument()
  })

  it('approves the request after confirming in the dialog and shows a toast', async () => {
    currentUser = approver
    vi.mocked(notify.success).mockClear()
    vi.spyOn(workflowRequestsApi, 'approveWorkflowRequest').mockResolvedValue({
      ...submittedRequest,
      status: 'approved',
    })

    renderPage(submittedRequest)
    await userEvent.click(await screen.findByRole('button', { name: '承認する' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('この申請を承認しますか?')).toBeInTheDocument()
    expect(
      within(dialog).getByText('承認すると取り消せません。申請者に承認の通知が届きます。'),
    ).toBeInTheDocument()
    expect(workflowRequestsApi.approveWorkflowRequest).not.toHaveBeenCalled()

    await userEvent.click(within(dialog).getByRole('button', { name: '承認する' }))

    await waitFor(() =>
      expect(workflowRequestsApi.approveWorkflowRequest).toHaveBeenCalledWith('workflow-request-1'),
    )
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請を承認しました'))
  })

  it('does not approve when the approval dialog is cancelled', async () => {
    currentUser = approver
    vi.spyOn(workflowRequestsApi, 'approveWorkflowRequest').mockResolvedValue({
      ...submittedRequest,
      status: 'approved',
    })

    renderPage(submittedRequest)
    await userEvent.click(await screen.findByRole('button', { name: '承認する' }))
    const dialog = await screen.findByRole('dialog')
    await userEvent.click(within(dialog).getByRole('button', { name: 'キャンセル' }))

    expect(workflowRequestsApi.approveWorkflowRequest).not.toHaveBeenCalled()
  })

  it('returns the request with a comment when the approver clicks return', async () => {
    currentUser = approver
    vi.spyOn(workflowRequestsApi, 'returnWorkflowRequest').mockResolvedValue({
      ...submittedRequest,
      status: 'returned',
    })

    renderPage(submittedRequest)
    await userEvent.type(await screen.findByPlaceholderText('差戻しコメント'), '不備があります')
    await userEvent.click(screen.getByRole('button', { name: '差戻す' }))

    await waitFor(() =>
      expect(workflowRequestsApi.returnWorkflowRequest).toHaveBeenCalledWith('workflow-request-1', '不備があります'),
    )
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請を差し戻しました'))
  })

  it('disables the return button until a comment is entered', async () => {
    currentUser = approver
    renderPage(submittedRequest)

    expect(await screen.findByRole('button', { name: '差戻す' })).toBeDisabled()
  })

  describe('returned request is final', () => {
    const returnedRequest: WorkflowRequest = { ...submittedRequest, status: 'returned', returned_at: '2026-07-02T00:00:00+09:00' }

    it('shows "申請し直す" but neither submit nor cancel for the applicant', async () => {
      renderPage(returnedRequest)

      expect(await screen.findByRole('button', { name: '申請し直す' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '提出する' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消' })).not.toBeInTheDocument()
    })

    it('hides "申請し直す" for a returned app trust request (mcp_client) and guides to the AI connect screen', async () => {
      renderPage({
        ...returnedRequest,
        subject_type: 'mcp_client',
        subject: { type: 'mcp_client', client_id: 'client-1', client_name: 'Claude Desktop', redirect_host: 'claude.ai', purpose: null },
      })

      expect(await screen.findByText('再度依頼するには、AI連携の許可画面から接続をやり直してください。')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '申請し直す' })).not.toBeInTheDocument()
    })

    it('still shows "申請し直す" for a returned paid leave request', async () => {
      renderPage({ ...returnedRequest, subject_type: 'paid_leave_request', subject: undefined })

      expect(await screen.findByRole('button', { name: '申請し直す' })).toBeInTheDocument()
      expect(screen.queryByText('再度依頼するには、AI連携の許可画面から接続をやり直してください。')).not.toBeInTheDocument()
    })

    it('shows submit only for a draft', async () => {
      renderPage({ ...submittedRequest, status: 'draft' })

      expect(await screen.findByRole('button', { name: '提出する' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '申請し直す' })).not.toBeInTheDocument()
    })

    it('opens the new request screen with the original content for a generic request (no draft is created)', async () => {
      const resubmitDraft = vi.spyOn(workflowRequestsApi, 'resubmitDraftWorkflowRequest')

      renderPage({
        ...returnedRequest,
        subject_type: null,
        request_type: requestTypeWith('general', [{ key: 'amount', label: '金額', type: 'number', required: true }]),
      })
      await userEvent.click(await screen.findByRole('button', { name: '申請し直す' }))

      expect(await screen.findByTestId('new-request-location')).toHaveTextContent(
        '/requests/new?type=general&resubmissionOf=workflow-request-1&approver=approver-1&amount=1200',
      )
      expect(resubmitDraft).not.toHaveBeenCalled()
    })

    it('creates a duplicated draft and opens it for an asset loan (the only API route)', async () => {
      vi.spyOn(workflowRequestsApi, 'resubmitDraftWorkflowRequest').mockResolvedValue({
        ...submittedRequest,
        id: 'workflow-request-2',
        status: 'draft',
        resubmission_of: 'workflow-request-1',
      })

      vi.spyOn(assetApi, 'getAsset').mockRejectedValue(new Error('unused'))
      renderPage({
        ...returnedRequest,
        subject_type: null,
        request_type: requestTypeWith('asset_loan', []),
        form_data: { asset_id: 'asset-1' },
      })
      await userEvent.click(await screen.findByRole('button', { name: '申請し直す' }))

      await waitFor(() => expect(workflowRequestsApi.resubmitDraftWorkflowRequest).toHaveBeenCalledWith('workflow-request-1'))
      await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請し直すための下書きを作成しました'))
    })

    it('opens the paid leave screen with the cancel dialog params for a returned cancellation request', async () => {
      renderPage({
        ...returnedRequest,
        subject_type: 'paid_leave_cancellation',
        subject: {
          type: 'paid_leave_cancellation',
          // 前回の取消の理由(引き継ぐのはこちら。元の休暇の理由 reason=私用 は引き継がない)。
          cancellation_reason: '予定変更',
          id: 'leave-1',
          reason: '私用',
          dates: ['2026-08-10'],
          target_date: '2026-08-10',
          leave_type: 'full',
          hours: null,
        } as never,
      })
      await userEvent.click(await screen.findByRole('button', { name: '申請し直す' }))

      expect(await screen.findByTestId('paid-leave-location')).toHaveTextContent(
        '/paid-leave?cancelRequest=leave-1&reason=%E4%BA%88%E5%AE%9A%E5%A4%89%E6%9B%B4&approver=approver-1',
      )
    })

    it('shows the previous return reason on the new request', async () => {
      renderPage({
        ...submittedRequest,
        resubmission_of: 'workflow-request-0',
        resubmission_returned: {
          comment: '金額を確認してください',
          returned_by: { id: 'approver-1', name: '承認者花子' },
          returned_at: '2026-06-30T00:00:00+09:00',
        },
      })

      expect(await screen.findByText('前回の差戻しの理由')).toBeInTheDocument()
      expect(screen.getByText('金額を確認してください')).toBeInTheDocument()
      expect(screen.getByRole('link', { name: '前回の申請を開く' })).toHaveAttribute('href', '/requests/workflow-request-0')
    })
  })

  describe('rejected request is final', () => {
    const rejectedRequest: WorkflowRequest = {
      ...submittedRequest,
      status: 'rejected',
      rejected_at: '2026-07-02T00:00:00+09:00',
      rejection_reason: '金額が規程を超えています',
    }

    it('shows "申請し直す" but neither submit nor cancel for the applicant, and says it can be resubmitted as a new request', async () => {
      renderPage(rejectedRequest)

      expect(await screen.findByRole('button', { name: '申請し直す' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '提出する' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消' })).not.toBeInTheDocument()
      expect(screen.getByText('この申請は終了しています。「申請し直す」から、新しい申請を作成できます。')).toBeInTheDocument()
    })

    it('tells the approver only that the request was rejected and is closed, without the resubmission guidance', async () => {
      currentUser = approver
      renderPage(rejectedRequest)

      expect(await screen.findByText('この申請は却下され、終了しています。')).toBeInTheDocument()
      expect(screen.queryByText('この申請は終了しています。「申請し直す」から、新しい申請を作成できます。')).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '申請し直す' })).not.toBeInTheDocument()
    })

    it('hides "申請し直す" for a rejected app trust request (mcp_client)', async () => {
      renderPage({
        ...rejectedRequest,
        subject_type: 'mcp_client',
        subject: { type: 'mcp_client', client_id: 'client-1', client_name: 'Claude Desktop', redirect_host: 'claude.ai', purpose: null },
      })

      expect(await screen.findByText('却下理由: 金額が規程を超えています')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '申請し直す' })).not.toBeInTheDocument()
    })

    it('does not show "申請し直す" to someone other than the applicant', async () => {
      currentUser = approver
      renderPage(rejectedRequest)

      await screen.findByText('却下理由: 金額が規程を超えています')
      expect(screen.queryByRole('button', { name: '申請し直す' })).not.toBeInTheDocument()
    })

    it('opens the new request screen with the original content for a rejected generic request, keeping the origin id', async () => {
      const resubmitDraft = vi.spyOn(workflowRequestsApi, 'resubmitDraftWorkflowRequest')

      renderPage({
        ...rejectedRequest,
        subject_type: null,
        request_type: requestTypeWith('general', [{ key: 'amount', label: '金額', type: 'number', required: true }]),
      })
      await userEvent.click(await screen.findByRole('button', { name: '申請し直す' }))

      expect(await screen.findByTestId('new-request-location')).toHaveTextContent(
        '/requests/new?type=general&resubmissionOf=workflow-request-1&approver=approver-1&amount=1200',
      )
      expect(resubmitDraft).not.toHaveBeenCalled()
    })

    it('shows the previous rejection reason with a link to the previous request on the new request', async () => {
      renderPage({
        ...submittedRequest,
        resubmission_of: 'workflow-request-0',
        is_resubmission_of_rejected: true,
        resubmission_rejected: {
          reason: '金額が規程を超えています',
          rejected_by: { id: 'approver-1', name: '承認者花子' },
          rejected_at: '2026-06-30T00:00:00+09:00',
        },
      })

      expect(await screen.findByText('前の申請の却下理由')).toBeInTheDocument()
      expect(screen.getByText('金額が規程を超えています')).toBeInTheDocument()
      expect(screen.getByText(/^承認者花子・/)).toBeInTheDocument()
      expect(screen.getByRole('link', { name: '前回の申請を開く' })).toHaveAttribute('href', '/requests/workflow-request-0')
      expect(screen.queryByText('前回の差戻しの理由')).not.toBeInTheDocument()
    })

    it('shows the previous return reason (not the rejection) when the origin was returned', async () => {
      renderPage({
        ...submittedRequest,
        resubmission_of: 'workflow-request-0',
        resubmission_returned: { comment: '金額を確認してください', returned_by: { id: 'approver-1', name: '承認者花子' }, returned_at: null },
        resubmission_rejected: null,
      })

      expect(await screen.findByText('前回の差戻しの理由')).toBeInTheDocument()
      expect(screen.queryByText('前の申請の却下理由')).not.toBeInTheDocument()
    })
  })

  it('cancels the request with a reason via the confirmation dialog', async () => {
    vi.spyOn(workflowRequestsApi, 'cancelWorkflowRequest').mockResolvedValue({
      ...submittedRequest,
      status: 'cancelled',
    })

    renderPage(submittedRequest)

    await userEvent.click(await screen.findByRole('button', { name: '取消' }))
    expect(screen.getByText('この操作は元に戻せません。申請は取消状態になります。')).toBeInTheDocument()

    await userEvent.type(screen.getByPlaceholderText('取消理由'), '出張が中止になったため')
    await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

    await waitFor(() =>
      expect(workflowRequestsApi.cancelWorkflowRequest).toHaveBeenCalledWith('workflow-request-1', '出張が中止になったため'),
    )
  })

  it('keeps the cancel confirmation dialog open and shows a message when no reason is entered', async () => {
    const cancelSpy = vi.spyOn(workflowRequestsApi, 'cancelWorkflowRequest').mockResolvedValue({
      ...submittedRequest,
      status: 'cancelled',
    })

    renderPage(submittedRequest)

    await userEvent.click(await screen.findByRole('button', { name: '取消' }))
    await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

    expect(await screen.findByText('取消理由を入力してください。')).toBeInTheDocument()
    // 取消理由の入力の下に出る(ダイアログ上部のまとめての表示ではない)。
    expect(screen.getByPlaceholderText('取消理由')).toHaveAccessibleDescription('取消理由を入力してください。')
    expect(cancelSpy).not.toHaveBeenCalled()
  })

  it('shows the event history', async () => {
    renderPage(submittedRequest)

    expect(await screen.findByText('下書き作成')).toBeInTheDocument()
  })

  it('uploads a selected file as an attachment', async () => {
    vi.spyOn(attachmentsApi, 'uploadAttachment').mockResolvedValue({
      id: 'attachment-1',
      file_name: 'receipt.pdf',
      mime_type: 'application/pdf',
      file_size: 100,
      uploaded_by: 'applicant-1',
      created_at: null,
    })

    renderPage(submittedRequest)
    await screen.findByText('タクシー代')

    const file = new File(['dummy'], 'receipt.pdf', { type: 'application/pdf' })
    const input = document.querySelector('input[type="file"]') as HTMLInputElement
    await userEvent.upload(input, file)

    await waitFor(() =>
      expect(attachmentsApi.uploadAttachment).toHaveBeenCalledWith('workflow_request', 'workflow-request-1', file),
    )
  })

  it('shows existing attachments and downloads them on click', async () => {
    vi.spyOn(attachmentsApi, 'downloadAttachment').mockResolvedValue(undefined)

    renderPage(submittedRequest, [
      { id: 'attachment-9', file_name: 'receipt.pdf', mime_type: 'application/pdf', file_size: 2048, uploaded_by: 'applicant-1', created_at: null },
    ])

    await userEvent.click(await screen.findByRole('button', { name: 'ダウンロード' }))

    await waitFor(() => expect(attachmentsApi.downloadAttachment).toHaveBeenCalledWith('attachment-9', 'receipt.pdf'))
  })

  it('shows the paid leave subject detail (approval-style, read only) for a paid_leave_request', async () => {
    const paidLeaveRequest: WorkflowRequest = {
      ...submittedRequest,
      id: 'workflow-request-paid-leave',
      title: '有給休暇申請',
      subject_type: 'paid_leave_request',
      subject: {
        type: 'paid_leave_request',
        id: 'paid-leave-1',
        user_id: 'applicant-1',
        status: 'submitted',
        target_date: '2026-08-10',
        dates: ['2026-08-10'],
        leave_type: 'full',
        leave_type_label: '全休',
        hours: null,
        requested_days: 1,
        reason: '私用のため',
        submitted_at: '2026-08-01T00:00:00+09:00',
        approved_at: null,
        returned_at: null,
        cancelled_at: null,
        request_group_dates: null,
        used_days_last_year: 3,
        pending_days_last_year: 1,
        approved_days_last_year: 2,
      },
    }

    renderPage(paidLeaveRequest)

    expect(await screen.findByText('申請内容')).toBeInTheDocument()
    expect(screen.getByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getByText('全休')).toBeInTheDocument()
    expect(screen.getByText('1日')).toBeInTheDocument()
    expect(screen.getByText('私用のため')).toBeInTheDocument()
    // 添付資料としての読み取り専用表示であり、承認・却下のアクションは持たない。
    expect(screen.queryByRole('button', { name: '承認する' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '差戻す' })).not.toBeInTheDocument()
  })

  it('shows the expense claim subject detail (approval-style) for an expense_claim', async () => {
    const expenseRequest: WorkflowRequest = {
      ...submittedRequest,
      id: 'workflow-request-expense',
      title: '経費精算申請',
      subject_type: 'expense_claim',
      subject: {
        type: 'expense_claim',
        id: 'expense-claim-1',
        employee_id: 'applicant-1',
        title: '交通費',
        status: 'in_review',
        total_amount: 3400,
        period_from: '2026-07-01',
        period_to: '2026-07-31',
        submitted_at: '2026-08-01T00:00:00+09:00',
        approved_at: null,
        items: [
          {
            id: 'item-1',
            category_id: 1,
            category_name: '交通費',
            usage_date: '2026-07-10',
            description: 'タクシー',
            amount: 1200,
            commuting_deduction_amount: null,
            reimbursement_amount: 1200,
            payment_bearer: 'employee',
          },
        ],
      },
    }

    renderPage(expenseRequest)

    expect(await screen.findByText('申請内容')).toBeInTheDocument()
    expect(screen.getByText('3,400円')).toBeInTheDocument()
    expect(screen.getByText('タクシー')).toBeInTheDocument()
  })

  it('does not show a subject detail section for a general request without subject_type', async () => {
    renderPage(submittedRequest)

    await screen.findByText('タクシー代')
    expect(screen.queryByText('申請内容')).not.toBeInTheDocument()
  })

  const asset: Asset = {
    id: 'asset-1',
    asset_no: 'EQ-00121',
    name: 'タブレット',
    category: 'PC',
    serial_number: null,
    management_type: 'lending',
    lending_status: 'available',
    installation_status: null,
    lending_method: 'approval',
    default_location_text: null,
    qr_token: 'qr-token-1',
    qr_url: 'https://example.com/assets/qr/qr-token-1',
    current_loan_id: null,
    notes: null,
    created_at: '2026-08-01T00:00:00+09:00',
    updated_at: '2026-08-01T00:00:00+09:00',
  }

  const assetLoanRequest: WorkflowRequest = {
    ...submittedRequest,
    id: 'workflow-request-asset-loan',
    title: 'タブレット貸出申請',
    request_type: { id: '00000000-0000-4000-8000-000000000001', code: 'asset_loan', name: '備品貸出申請', description: null, form_schema: [], requires_attachment: false, attachment_max_size_kb: null, attachment_allowed_extensions: null, eligible_role_codes: null, requires_backoffice_task: false, backoffice_task_type: null, backoffice_department: null, allowed_status_transitions: null, is_active: true },
    form_data: { asset_id: 'asset-1', purpose: 'リモート会議用' },
  }

  it('resolves and shows the target asset name for an asset_loan request', async () => {
    vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
    renderPage(assetLoanRequest)

    expect(await screen.findByText('申請内容')).toBeInTheDocument()
    expect(await screen.findByRole('link', { name: 'タブレット(EQ-00121)' })).toHaveAttribute('href', '/assets/asset-1')
  })

  it('shows a generic request form by schema label and does not show 入力内容 or raw keys', async () => {
    renderPage({
      ...submittedRequest,
      form_data: { amount: '1200', secret_key: 'hidden-value' },
      request_type: requestTypeWith('taxi', [{ key: 'amount', label: '金額', type: 'number' }]),
    })

    expect(await screen.findByText('申請内容')).toBeInTheDocument()
    expect(screen.getByText('金額')).toBeInTheDocument()
    expect(screen.getByText('1200')).toBeInTheDocument()
    expect(screen.queryByText('入力内容')).not.toBeInTheDocument()
    expect(screen.queryByText('amount')).not.toBeInTheDocument()
    expect(screen.queryByText('secret_key')).not.toBeInTheDocument()
  })

  it('does not show 入力内容 for a request with subject_type even when it has a form schema', async () => {
    renderPage({
      ...submittedRequest,
      subject_type: 'compensatory_leave_request',
      form_data: { amount: '1200' },
      request_type: requestTypeWith('taxi', [{ key: 'amount', label: '金額', type: 'number' }]),
    })

    await screen.findByText('タクシー代')
    expect(screen.getByText('申請内容')).toBeInTheDocument()
    expect(screen.queryByText('入力内容')).not.toBeInTheDocument()
    expect(screen.queryByText('金額')).not.toBeInTheDocument()
  })

  it('shows the asset_loan form fields under the single 申請内容 heading', async () => {
    vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
    renderPage({
      ...assetLoanRequest,
      request_type: requestTypeWith('asset_loan', [{ key: 'purpose', label: '利用目的', type: 'text' }]),
    })

    expect(await screen.findByRole('link', { name: 'タブレット(EQ-00121)' })).toHaveAttribute('href', '/assets/asset-1')
    expect(screen.getByText('利用目的')).toBeInTheDocument()
    expect(screen.getByText('リモート会議用')).toBeInTheDocument()
    expect(screen.getAllByText('申請内容')).toHaveLength(1)
    expect(screen.queryByText('入力内容')).not.toBeInTheDocument()
    expect(screen.queryByText('purpose')).not.toBeInTheDocument()
  })

  it('shows a reject button (with reason dialog) for the approver on an asset_loan request', async () => {
    currentUser = approver
    vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
    renderPage(assetLoanRequest)

    expect(await screen.findByRole('button', { name: '却下' })).toBeInTheDocument()
  })

  it('shows a reject button for the approver on a generic request', async () => {
    currentUser = approver
    renderPage(submittedRequest)

    await screen.findByRole('button', { name: '承認する' })
    expect(screen.getByRole('button', { name: '却下' })).toBeInTheDocument()
  })

  it('shows a reject button for the approver on a request that has a business subject (paid leave)', async () => {
    currentUser = approver
    renderPage({ ...submittedRequest, subject_type: 'paid_leave_request', subject: undefined })

    await screen.findByRole('button', { name: '承認する' })
    expect(screen.getByRole('button', { name: '却下' })).toBeInTheDocument()
  })

  it('does not show a reject button for an app trust request (mcp_client), which is rejected only by returning it', async () => {
    currentUser = approver
    renderPage({
      ...submittedRequest,
      subject_type: 'mcp_client',
      subject: { type: 'mcp_client', client_id: 'client-1', client_name: 'Claude Desktop', redirect_host: 'claude.ai', purpose: null },
    })

    await screen.findByRole('button', { name: '承認する' })
    expect(screen.queryByRole('button', { name: '却下' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: '差戻す' })).toBeInTheDocument()
  })

  it('does not show a reject button for the applicant', async () => {
    renderPage(submittedRequest)

    await screen.findByRole('button', { name: '取消' })
    expect(screen.queryByRole('button', { name: '却下' })).not.toBeInTheDocument()
  })

  it('explains that rejection is final and the applicant can resubmit as a new request in the reject dialog', async () => {
    currentUser = approver
    renderPage(submittedRequest)

    await userEvent.click(await screen.findByRole('button', { name: '却下' }))

    const dialog = await screen.findByRole('dialog', { name: '「タクシー代」を却下しますか?' })
    expect(within(dialog).getByText('却下すると、この申請は終了します。申請者は、内容を直して、「申請し直す」から新しい申請を出せます。直してほしい場合は、差戻しを使ってください。')).toBeInTheDocument()
  })

  it('rejects a request that has a business subject with the reason (the business side gets the same result as returning)', async () => {
    currentUser = approver
    const rejectSpy = vi
      .spyOn(workflowRequestsApi, 'rejectWorkflowRequest')
      .mockResolvedValue({ ...submittedRequest, status: 'rejected' })
    renderPage({ ...submittedRequest, subject_type: 'paid_leave_request', subject: undefined })

    await userEvent.click(await screen.findByRole('button', { name: '却下' }))
    await userEvent.type(screen.getByPlaceholderText('却下理由'), '日程が重なるため')
    await userEvent.click(screen.getByRole('button', { name: '却下する' }))

    await waitFor(() => expect(rejectSpy).toHaveBeenCalledWith('workflow-request-1', '日程が重なるため'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('申請を却下しました'))
  })

  it('rejects an asset_loan request with a reason via the confirmation dialog', async () => {
    currentUser = approver
    vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
    vi.spyOn(workflowRequestsApi, 'rejectWorkflowRequest').mockResolvedValue({ ...assetLoanRequest, status: 'rejected' })

    renderPage(assetLoanRequest)

    await userEvent.click(await screen.findByRole('button', { name: '却下' }))
    await userEvent.type(screen.getByPlaceholderText('却下理由'), '在庫不足のため')
    await userEvent.click(screen.getByRole('button', { name: '却下する' }))

    await waitFor(() =>
      expect(workflowRequestsApi.rejectWorkflowRequest).toHaveBeenCalledWith('workflow-request-asset-loan', '在庫不足のため'),
    )
  })

  it('shows the rejection reason for a rejected request', async () => {
    vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
    renderPage({ ...assetLoanRequest, status: 'rejected', rejected_at: '2026-08-05T00:00:00+09:00', rejection_reason: '在庫不足のため' })

    expect(await screen.findByText('却下理由: 在庫不足のため')).toBeInTheDocument()
  })

  it('shows a message under the reason field and does not reject when no reject reason is entered', async () => {
    currentUser = approver
    vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
    const rejectSpy = vi.spyOn(workflowRequestsApi, 'rejectWorkflowRequest')

    renderPage(assetLoanRequest)
    await userEvent.click(await screen.findByRole('button', { name: '却下' }))
    await userEvent.click(screen.getByRole('button', { name: '却下する' }))

    expect(await screen.findByText('却下理由を入力してください。')).toBeInTheDocument()
    expect(screen.getByPlaceholderText('却下理由')).toHaveAccessibleDescription('却下理由を入力してください。')
    expect(rejectSpy).not.toHaveBeenCalled()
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
      vi.spyOn(workflowRequestsApi, 'cancelWorkflowRequest').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage(submittedRequest)
      await userEvent.click(await screen.findByRole('button', { name: '取消' }))
      await userEvent.type(screen.getByPlaceholderText('取消理由'), '理由')
      await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
      expect(screen.getByPlaceholderText('取消理由')).toHaveAccessibleDescription('取消理由のエラー')
    })

    it('shows the reject reason error under the reason field in the dialog', async () => {
      currentUser = approver
      const errors = { reason: ['却下理由のエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(assetApi, 'getAsset').mockResolvedValue(asset)
      vi.spyOn(workflowRequestsApi, 'rejectWorkflowRequest').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage(assetLoanRequest)
      await userEvent.click(await screen.findByRole('button', { name: '却下' }))
      await userEvent.type(screen.getByPlaceholderText('却下理由'), '理由')
      await userEvent.click(screen.getByRole('button', { name: '却下する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
      expect(screen.getByPlaceholderText('却下理由')).toHaveAccessibleDescription('却下理由のエラー')
    })

    it('shows the return comment error under the comment input', async () => {
      currentUser = approver
      const errors = { comment: ['差戻しコメントのエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(workflowRequestsApi, 'returnWorkflowRequest').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage(submittedRequest)
      await userEvent.type(await screen.findByPlaceholderText('差戻しコメント'), '不備')
      await userEvent.click(screen.getByRole('button', { name: '差戻す' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('keeps submit errors (no field on this screen) in the summary under the submit button', async () => {
      const errors = { approver_user_id: ['承認者のエラー'] }
      vi.spyOn(workflowRequestsApi, 'submitWorkflowRequest').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage({ ...submittedRequest, status: 'draft' })
      await userEvent.click(await screen.findByRole('button', { name: '提出する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })
  })
})
