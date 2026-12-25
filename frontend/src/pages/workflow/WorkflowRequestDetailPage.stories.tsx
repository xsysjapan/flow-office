import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { fn } from 'storybook/test'
import type { Attachment, User, WorkflowRequest, WorkflowRequestHistoryEntry } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { WorkflowRequestDetailPage } from './WorkflowRequestDetailPage'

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

const submittedRequest: WorkflowRequest = {
  id: 'workflow-request-1',
  title: 'タクシー代',
  status: 'submitted',
  form_data: { amount: '1200', purpose: '客先訪問' },
  applicant,
  approver,
  request_type: { id: '00000000-0000-4000-8000-000000000001', code: 'expense_reimbursement', name: '経費精算', description: null, form_schema: [], requires_attachment: false, attachment_max_size_kb: null, attachment_allowed_extensions: null, eligible_role_codes: null, requires_backoffice_task: true, backoffice_task_type: 'expense_reimbursement', backoffice_department: null, allowed_status_transitions: null, is_active: true },
  submitted_at: '2026-07-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: '2026-07-01T00:00:00+09:00',
}

const sampleAttachments: Attachment[] = [
  { id: 'attachment-1', file_name: 'receipt.pdf', mime_type: 'application/pdf', file_size: 20480, uploaded_by: 'applicant-1', created_at: null },
]

const sampleHistory: WorkflowRequestHistoryEntry[] = [
  {
    id: 1,
    action: 'drafted',
    actor_user_id: 'applicant-1',
    comment: null,
    occurred_at: '2026-07-01T00:00:00+09:00',
  },
  {
    id: 2,
    action: 'submitted',
    actor_user_id: 'applicant-1',
    comment: null,
    occurred_at: '2026-07-01T01:00:00+09:00',
  },
]

function withSeeded(request: WorkflowRequest, viewer: User) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['workflow-requests', request.id], request)
  queryClient.setQueryData(['attachments', 'workflow_request', request.id], sampleAttachments)
  queryClient.setQueryData(['workflow-requests', request.id, 'history'], sampleHistory)

  const authValue: AuthContextValue = {
    user: viewer,
    status: 'authenticated',
    login: fn(),
    completeLogin: fn(),
    applySession: fn(),
    logout: fn(),
  }

  return function Decorator() {
    return (
      <AuthContext.Provider value={authValue}>
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[`/requests/${request.id}`]}>
            <Routes>
              <Route path="/requests/:id" element={<WorkflowRequestDetailPage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      </AuthContext.Provider>
    )
  }
}

const meta = {
  title: 'Pages/Workflow/WorkflowRequestDetailPage',
  component: WorkflowRequestDetailPage,
} satisfies Meta<typeof WorkflowRequestDetailPage>

export default meta
type Story = StoryObj<typeof meta>

export const AsApprover: Story = {
  render: withSeeded(submittedRequest, approver),
}

export const AsApplicant: Story = {
  render: withSeeded(submittedRequest, applicant),
}

export const Draft: Story = {
  render: withSeeded({ ...submittedRequest, status: 'draft', submitted_at: null }, applicant),
}

/** 却下された申請。申請者は「申請し直す」で新しい申請として出し直せる。 */
export const RejectedAsApplicant: Story = {
  render: withSeeded(
    { ...submittedRequest, status: 'rejected', rejected_at: '2026-07-02T00:00:00+09:00', rejection_reason: '金額が規程を超えています' },
    applicant,
  ),
}

/** 新しい申請(再申請)。前の申請の却下理由と前の申請へのリンクを出す。 */
export const ResubmittedAfterRejection: Story = {
  render: withSeeded(
    {
      ...submittedRequest,
      id: 'workflow-request-2',
      resubmission_of: 'workflow-request-1',
      is_resubmission_of_rejected: true,
      resubmission_rejected: {
        reason: '金額が規程を超えています',
        rejected_by: { id: approver.id, name: approver.name },
        rejected_at: '2026-07-02T00:00:00+09:00',
      },
    },
    applicant,
  ),
}
