import type { Meta, StoryObj } from '@storybook/react-vite'
import type { RequestType, WorkflowRequest } from '../../api/types'
import { WorkflowRequestFormDataView } from './WorkflowRequestFormDataView'

const applicant = {
  id: 'applicant-1',
  name: '申請者太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const requestType: RequestType = {
  id: '00000000-0000-4000-8000-000000000010',
  code: 'name_card',
  name: '名刺作成申請',
  description: null,
  form_schema: [
    { key: 'quantity', label: '部数', type: 'number', required: true },
    { key: 'department', label: '部署', type: 'text' },
    { key: 'due_date', label: '希望納期', type: 'date' },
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

const baseRequest: WorkflowRequest = {
  id: 'workflow-request-1',
  title: '名刺作成申請',
  status: 'submitted',
  form_data: { quantity: 100, department: '営業部', due_date: '2026-08-10', secret_key: 'hidden' },
  applicant,
  submitted_at: '2026-07-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: '2026-07-01T00:00:00+09:00',
  request_type: requestType,
}

const meta = {
  title: 'Components/WorkflowRequestFormDataView',
  component: WorkflowRequestFormDataView,
  tags: ['autodocs'],
  args: {
    request: baseRequest,
  },
} satisfies Meta<typeof WorkflowRequestFormDataView>

export default meta
type Story = StoryObj<typeof meta>

export const Default: Story = {}

export const WithEmptyValues: Story = {
  args: {
    request: { ...baseRequest, form_data: { quantity: 100, department: '', due_date: null } },
  },
}

export const WithoutHeading: Story = {
  args: {
    showHeading: false,
  },
}

export const NoFormSchema: Story = {
  args: {
    request: { ...baseRequest, request_type: { ...requestType, form_schema: [] } },
  },
}
