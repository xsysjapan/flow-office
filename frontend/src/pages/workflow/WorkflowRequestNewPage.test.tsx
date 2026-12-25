import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as attachmentsApi from '../../api/attachments'
import * as requestTypesApi from '../../api/requestTypes'
import * as usersApi from '../../api/users'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type { Attachment, RequestType, User, WorkflowRequest } from '../../api/types'
import { notify } from '../../lib/notify'
import { WorkflowRequestNewPage } from './WorkflowRequestNewPage'

vi.mock('../../lib/notify', () => ({
  notify: { success: vi.fn() },
}))

const applicantUser: User = { id: 'applicant-1', name: '申請者太郎', email: 'taro@example.com', department: null, job_title: null, employment_status: 'active', last_login_at: null }

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: { id: 'applicant-1' } }),
}))

const expenseType: RequestType = {
  id: '00000000-0000-4000-8000-000000000001',
  code: 'expense_reimbursement',
  name: '経費精算',
  description: null,
  form_schema: [{ key: 'amount', label: '金額', type: 'number', required: true }],
  requires_attachment: false,
  attachment_max_size_kb: null,
  attachment_allowed_extensions: null,
  eligible_role_codes: null,
  requires_backoffice_task: true,
  backoffice_task_type: 'expense_reimbursement',
  backoffice_department: null,
  allowed_status_transitions: null,
  is_active: true,
}

const revertType: RequestType = {
  id: '00000000-0000-4000-8000-000000000002',
  code: 'attendance_confirmation_revert',
  name: '勤怠確定取消依頼',
  description: null,
  form_schema: [
    { key: 'target_year_month', label: '対象年月', type: 'text', required: true },
    { key: 'reason', label: '取消理由', type: 'text', required: true },
  ],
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

const approver: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

function renderPage(initialEntries = ['/requests/new']) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={initialEntries}>
        <Routes>
          <Route path="/requests/new" element={<WorkflowRequestNewPage />} />
          <Route path="/requests/:id" element={<p>申請詳細ページ</p>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('WorkflowRequestNewPage', () => {
  it('shows dynamic fields for the selected request type', async () => {
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([expenseType])
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0 }, links: { next: null, prev: null } })

    renderPage()

    const select = await screen.findByLabelText('申請種別')
    await userEvent.selectOptions(select, '経費精算')

    expect(screen.getByLabelText('金額')).toBeInTheDocument()
  })

  it('creates and submits the request, then navigates to the detail page', async () => {
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([expenseType])
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({ data: [approver], meta: { current_page: 1, last_page: 1, total: 1 }, links: { next: null, prev: null } })

    const created: WorkflowRequest = {
      id: 'workflow-request-42',
      title: 'タクシー代',
      status: 'draft',
      form_data: { amount: '1200' },
      submitted_at: null,
      approved_at: null,
      returned_at: null,
      cancelled_at: null,
      created_at: null,
    }
    vi.spyOn(workflowRequestsApi, 'createWorkflowRequest').mockResolvedValue(created)
    vi.spyOn(workflowRequestsApi, 'submitWorkflowRequest').mockResolvedValue({ ...created, status: 'submitted' })

    renderPage()

    await userEvent.selectOptions(await screen.findByLabelText('申請種別'), '経費精算')
    await userEvent.type(screen.getByLabelText('タイトル'), 'タクシー代')
    await userEvent.type(screen.getByLabelText('金額'), '1200')
    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')

    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '提出する' }))

    await waitFor(() =>
      expect(workflowRequestsApi.createWorkflowRequest).toHaveBeenCalledWith({
        request_type_code: 'expense_reimbursement',
        title: 'タクシー代',
        form_data: { amount: '1200' },
        approver_user_id: 'approver-1',
      }),
    )
    await waitFor(() =>
      expect(workflowRequestsApi.submitWorkflowRequest).toHaveBeenCalledWith('workflow-request-42', 'approver-1'),
    )
    expect(await screen.findByText('申請詳細ページ')).toBeInTheDocument()
    expect(notify.success).toHaveBeenCalledWith('申請を提出しました')
  })

  it('fills the request type, title and form fields from the URL query', async () => {
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([revertType])

    renderPage([
      '/requests/new?type=attendance_confirmation_revert&target_year_month=2026-09&title=勤怠確定取消依頼（2026-09）',
    ])

    expect(await screen.findByLabelText('申請種別')).toHaveValue('attendance_confirmation_revert')
    expect(screen.getByLabelText('タイトル')).toHaveValue('勤怠確定取消依頼（2026-09）')
    expect(screen.getByLabelText('対象年月')).toHaveValue('2026-09')
    expect(screen.getByLabelText('取消理由')).toHaveValue('')
  })

  it('ignores an unknown request type in the URL query', async () => {
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([revertType])

    renderPage(['/requests/new?type=unknown_code&title=x'])

    expect(await screen.findByLabelText('申請種別')).toHaveValue('')
    expect(screen.getByLabelText('タイトル')).toHaveValue('x')
  })

  it('ignores query keys that are not in the form schema of the request type', async () => {
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([revertType])

    const { container } = renderPage([
      '/requests/new?type=attendance_confirmation_revert&foo=bar&target_year_month=2026-09',
    ])

    expect(await screen.findByLabelText('対象年月')).toHaveValue('2026-09')
    expect(container.querySelector('#field-foo')).toBeNull()
    expect(screen.queryByLabelText(/foo/)).not.toBeInTheDocument()
  })

  it('shows each 422 field error once under its field and the rest in the summary', async () => {
    const errors = {
      request_type_code: ['申請種別のエラー'],
      title: ['タイトルのエラー'],
      approver_user_id: ['承認者のエラー'],
      unknown_key: ['未知のキーのエラー'],
    }
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([expenseType])
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({ data: [approver], meta: { current_page: 1, last_page: 1, total: 1 }, links: { next: null, prev: null } })
    vi.spyOn(workflowRequestsApi, 'createWorkflowRequest').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

    renderPage()

    await userEvent.selectOptions(await screen.findByLabelText('申請種別'), '経費精算')
    await userEvent.type(screen.getByLabelText('タイトル'), 'タクシー代')
    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '提出する' }))

    expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
    for (const messages of Object.values(errors)) {
      expect(screen.getAllByText(messages[0])).toHaveLength(1)
    }
    expect(screen.queryByText('最初のエラーの文')).not.toBeInTheDocument()
  })

  describe('resubmission of a returned request', () => {
    const returned: WorkflowRequest = {
      id: 'workflow-request-1',
      title: 'タクシー代',
      status: 'returned',
      form_data: { amount: '1200', ignored: 'x' },
      request_type: expenseType,
      applicant: applicantUser,
      approver,
      submitted_at: null,
      approved_at: null,
      returned_at: '2026-07-02T00:00:00+09:00',
      cancelled_at: null,
      created_at: null,
    }
    const attachment: Attachment = {
      id: 'att-1',
      file_name: '領収書.pdf',
      mime_type: 'application/pdf',
      file_size: 10,
      uploaded_by: 'applicant-1',
      created_at: null,
    }

    function mockOrigin(request: WorkflowRequest, attachments: Attachment[] = [attachment]) {
      vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([expenseType])
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({ data: [approver], meta: { current_page: 1, last_page: 1, total: 1 }, links: { next: null, prev: null } })
      vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(request)
      vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestHistory').mockResolvedValue([
        { id: 1, action: 'returned', actor_user_id: 'approver-1', comment: '金額を確認してください', occurred_at: '2026-07-02T00:00:00+09:00' },
      ])
      vi.spyOn(attachmentsApi, 'fetchAttachments').mockResolvedValue(attachments)
    }

    it('fills the content, approver, previous return reason and inherited attachments, with the type locked', async () => {
      mockOrigin(returned)

      renderPage(['/requests/new?type=expense_reimbursement&resubmissionOf=workflow-request-1&approver=approver-1&amount=1200'])

      expect(await screen.findByText('差し戻された申請を元にしています')).toBeInTheDocument()
      expect(await screen.findByLabelText('申請種別')).toBeDisabled()
      expect(screen.getByLabelText('申請種別')).toHaveValue('expense_reimbursement')
      expect(screen.getByLabelText('タイトル')).toHaveValue('タクシー代')
      expect(screen.getByLabelText('金額')).toHaveValue(1200)
      expect(await screen.findByText('前回の差戻しの理由')).toBeInTheDocument()
      expect(screen.getByText('金額を確認してください')).toBeInTheDocument()
      expect(screen.getByText('元の申請の添付1件を引き継ぎます')).toBeInTheDocument()
      expect(screen.getByText('領収書.pdf')).toBeInTheDocument()
      expect(await screen.findByText('承認者花子(hanako@example.com)')).toBeInTheDocument()
    })

    it('fills the content and the previous rejection reason from a rejected origin, not the return reason', async () => {
      const rejected: WorkflowRequest = {
        ...returned,
        status: 'rejected',
        rejected_at: '2026-07-03T00:00:00+09:00',
        rejection_reason: '金額が規程を超えています',
      }
      mockOrigin(rejected)

      renderPage(['/requests/new?resubmissionOf=workflow-request-1'])

      expect(await screen.findByText('却下された申請を元にしています')).toBeInTheDocument()
      expect(screen.getByLabelText('タイトル')).toHaveValue('タクシー代')
      expect(screen.getByLabelText('金額')).toHaveValue(1200)
      expect(await screen.findByText('前回の却下理由')).toBeInTheDocument()
      expect(screen.getByText('金額が規程を超えています')).toBeInTheDocument()
      expect(screen.queryByText('前回の差戻しの理由')).not.toBeInTheDocument()
      expect(screen.getByText('領収書.pdf')).toBeInTheDocument()
    })

    it('sends resubmission_of when submitting', async () => {
      mockOrigin(returned)
      const created: WorkflowRequest = { ...returned, id: 'workflow-request-2', status: 'draft', resubmission_of: 'workflow-request-1' }
      vi.spyOn(workflowRequestsApi, 'createWorkflowRequest').mockResolvedValue(created)
      vi.spyOn(workflowRequestsApi, 'submitWorkflowRequest').mockResolvedValue({ ...created, status: 'submitted' })

      renderPage(['/requests/new?resubmissionOf=workflow-request-1'])

      await userEvent.click(await screen.findByRole('button', { name: '提出する' }))

      await waitFor(() =>
        expect(workflowRequestsApi.createWorkflowRequest).toHaveBeenCalledWith({
          request_type_code: 'expense_reimbursement',
          title: 'タクシー代',
          form_data: { amount: '1200' },
          approver_user_id: 'approver-1',
          resubmission_of: 'workflow-request-1',
        }),
      )
      await waitFor(() =>
        expect(workflowRequestsApi.submitWorkflowRequest).toHaveBeenCalledWith('workflow-request-2', 'approver-1'),
      )
    })

    it('shows the plain new request screen when the original is not returned', async () => {
      mockOrigin({ ...returned, status: 'submitted' })

      renderPage(['/requests/new?resubmissionOf=workflow-request-1'])

      expect(await screen.findByLabelText('申請種別')).toBeEnabled()
      expect(screen.getByLabelText('申請種別')).toHaveValue('')
      expect(screen.queryByText('差し戻された申請を元にしています')).not.toBeInTheDocument()
    })

    it('shows the plain new request screen when the original belongs to someone else', async () => {
      mockOrigin({ ...returned, applicant: { ...applicantUser, id: 'someone-else' } })
      vi.spyOn(workflowRequestsApi, 'createWorkflowRequest').mockResolvedValue({ ...returned, id: 'workflow-request-2', status: 'draft' })

      renderPage(['/requests/new?resubmissionOf=workflow-request-1&title=x'])

      expect(await screen.findByLabelText('申請種別')).toBeEnabled()
      expect(screen.queryByText('差し戻された申請を元にしています')).not.toBeInTheDocument()
      expect(screen.queryByText('前回の差戻しの理由')).not.toBeInTheDocument()
    })
  })
})
