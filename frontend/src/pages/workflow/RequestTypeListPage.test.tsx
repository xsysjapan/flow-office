import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import * as requestTypesApi from '../../api/requestTypes'
import type { RequestType } from '../../api/types'
import { RequestTypeListPage } from './RequestTypeListPage'

const requestTypes: RequestType[] = [
  {
    id: '00000000-0000-4000-8000-000000000001',
    code: 'expense_reimbursement',
    name: '経費精算',
    description: null,
    form_schema: [],
    requires_attachment: false,
    attachment_max_size_kb: null,
    attachment_allowed_extensions: null,
    eligible_role_codes: null,
    requires_backoffice_task: true,
    backoffice_task_type: 'expense_reimbursement',
    backoffice_department: null,
    allowed_status_transitions: null,
    is_active: true,
  },
  {
    id: '00000000-0000-4000-8000-000000000002',
    code: 'address_change',
    name: '住所変更',
    description: null,
    form_schema: [],
    requires_attachment: false,
    attachment_max_size_kb: null,
    attachment_allowed_extensions: null,
    eligible_role_codes: null,
    requires_backoffice_task: false,
    backoffice_task_type: null,
    backoffice_department: null,
    allowed_status_transitions: null,
    is_active: false,
  },
]

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue(requestTypes)

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/admin/request-types']}>
        <RequestTypeListPage />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('RequestTypeListPage', () => {
  it('lists request types with an active/inactive badge', async () => {
    renderPage()

    expect(await screen.findByText('経費精算')).toBeInTheDocument()
    expect(screen.getByText('住所変更')).toBeInTheDocument()
    expect(screen.getByText('有効')).toBeInTheDocument()
    expect(screen.getByText('無効')).toBeInTheDocument()
  })

  it('links to the new-request-type page', async () => {
    renderPage()

    expect(await screen.findByRole('link', { name: '新規作成' })).toHaveAttribute(
      'href',
      '/admin/request-types/new',
    )
  })

  it('shows an empty state with a create action when there are no request types', async () => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([])

    render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={['/admin/request-types']}>
          <RequestTypeListPage />
        </MemoryRouter>
      </QueryClientProvider>,
    )

    expect(await screen.findByText('申請種別はまだありません。')).toBeInTheDocument()
    expect(screen.getAllByRole('link', { name: '新規作成' })).toHaveLength(2)
    for (const link of screen.getAllByRole('link', { name: '新規作成' })) expect(link).toHaveAttribute('href', '/admin/request-types/new')
  })
})
