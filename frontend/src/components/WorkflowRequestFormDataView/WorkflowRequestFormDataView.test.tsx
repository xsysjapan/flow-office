import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import type { RequestFormFieldSchema, RequestType, WorkflowRequest } from '../../api/types'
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

const schema: RequestFormFieldSchema[] = [
  { key: 'quantity', label: '部数', type: 'number', required: true },
  { key: 'department', label: '部署', type: 'text' },
  { key: 'due_date', label: '希望納期', type: 'date' },
]

const baseRequest: WorkflowRequest = {
  id: 'workflow-request-1',
  title: '名刺作成申請',
  status: 'submitted',
  form_data: { quantity: 100, department: '営業部', due_date: '2026-08-10', secret_key: 'hidden-value' },
  applicant,
  submitted_at: '2026-07-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: '2026-07-01T00:00:00+09:00',
  request_type: requestTypeWith(schema),
}

function termTexts(container: HTMLElement): string[] {
  return Array.from(container.querySelectorAll('dt')).map((el) => el.textContent ?? '')
}

describe('WorkflowRequestFormDataView', () => {
  it('shows the schema labels in schema order with the form values', () => {
    const { container } = render(<WorkflowRequestFormDataView request={baseRequest} />)

    expect(screen.getByText('申請内容')).toBeInTheDocument()
    expect(termTexts(container)).toEqual(['部数', '部署', '希望納期'])
    expect(screen.getByText('100')).toBeInTheDocument()
    expect(screen.getByText('営業部')).toBeInTheDocument()
    expect(screen.getByText('2026-08-10')).toBeInTheDocument()
  })

  it('shows "-" for a missing, null, or empty value', () => {
    const request: WorkflowRequest = {
      ...baseRequest,
      form_data: { quantity: 100, department: '', due_date: null },
    }
    const { container } = render(<WorkflowRequestFormDataView request={request} />)

    const values = Array.from(container.querySelectorAll('dd')).map((el) => el.textContent)
    expect(values).toEqual(['100', '-', '-'])
  })

  it('shows "-" when the key is absent from form_data', () => {
    const request: WorkflowRequest = { ...baseRequest, form_data: { quantity: 3 } }
    const { container } = render(<WorkflowRequestFormDataView request={request} />)

    const values = Array.from(container.querySelectorAll('dd')).map((el) => el.textContent)
    expect(values).toEqual(['3', '-', '-'])
  })

  it('never shows form_data keys that are not in the schema, nor raw schema keys', () => {
    render(<WorkflowRequestFormDataView request={baseRequest} />)

    expect(screen.queryByText('secret_key')).not.toBeInTheDocument()
    expect(screen.queryByText('hidden-value')).not.toBeInTheDocument()
    expect(screen.queryByText('quantity')).not.toBeInTheDocument()
    expect(screen.queryByText('department')).not.toBeInTheDocument()
    expect(screen.queryByText('due_date')).not.toBeInTheDocument()
  })

  it('renders nothing when request_type is missing', () => {
    const request: WorkflowRequest = { ...baseRequest, request_type: undefined }
    const { container } = render(<WorkflowRequestFormDataView request={request} />)

    expect(container).toBeEmptyDOMElement()
  })

  it('renders nothing when form_schema is empty', () => {
    const request: WorkflowRequest = { ...baseRequest, request_type: requestTypeWith([]) }
    const { container } = render(<WorkflowRequestFormDataView request={request} />)

    expect(container).toBeEmptyDOMElement()
  })

  it('omits the heading when showHeading is false', () => {
    render(<WorkflowRequestFormDataView request={baseRequest} showHeading={false} />)

    expect(screen.queryByText('申請内容')).not.toBeInTheDocument()
    expect(screen.getByText('部数')).toBeInTheDocument()
  })
})
