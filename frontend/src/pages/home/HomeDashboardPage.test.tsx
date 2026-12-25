import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as attendanceApi from '../../api/attendance'
import * as backOfficeTasksApi from '../../api/backOfficeTasks'
import * as expenseClaimsApi from '../../api/expenseClaims'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type {
  AttendanceDay,
  BackOfficeTask,
  BackOfficeTaskSearchResult,
  ExpenseClaim,
  User,
  WorkflowRequest,
} from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { HomeDashboardPage } from './HomeDashboardPage'

const mockUser: User = {
  id: 'user-1',
  name: '山田 太郎',
  email: 'yamada@example.com',
  department: '開発部',
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
  effective_features: [
    'attendance.entry',
    'workflow.requests',
    'backoffice.expenses',
    'backoffice.tasks',
  ],
  effective_permissions: ['approval.execute'],
}

const todayAttendance: AttendanceDay = {
  work_date: '2026-08-22',
  status: 'working',
  planned_start_at: null,
  planned_end_at: null,
  actual_start_at: '2026-08-22T09:00:00+09:00',
  actual_end_at: null,
  breaks: [],
  calculation: null,
  monthly_overtime: null,
} as unknown as AttendanceDay

function paginated<T>(data: T[]) {
  return { data, meta: { current_page: 1, last_page: 1, total: data.length, per_page: 20 }, links: { next: null, prev: null } }
}

/** 件数はmeta.totalで表す(一覧のdataは1件だけ返す想定) */
function searchResult(data: BackOfficeTask[], total: number): BackOfficeTaskSearchResult {
  return {
    data,
    meta: {
      current_page: 1,
      last_page: 1,
      total,
      per_page: 1,
      assignee_counts: { unassigned: 0, me: total, others: 0, all: total },
    },
    links: { next: null, prev: null },
  }
}

function LocationStateProbe() {
  const location = useLocation()
  return <div data-testid="location-state">{`${location.pathname}|${location.state ? 'with-state' : 'no-state'}`}</div>
}

function renderPage(user: User = mockUser) {
  const authValue: AuthContextValue = {
    user,
    status: 'authenticated',
    login: vi.fn(),
    completeLogin: vi.fn(),
    applySession: vi.fn(),
    logout: vi.fn(),
  }
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })

  return render(
    <QueryClientProvider client={queryClient}>
      <AuthContext.Provider value={authValue}>
        <MemoryRouter>
          <HomeDashboardPage />
          <LocationStateProbe />
        </MemoryRouter>
      </AuthContext.Provider>
    </QueryClientProvider>,
  )
}

describe('HomeDashboardPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(attendanceApi, 'fetchToday').mockResolvedValue(todayAttendance)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
    } as unknown as Awaited<ReturnType<typeof attendanceApi.fetchMonth>>)
    vi.spyOn(workflowRequestsApi, 'fetchMyWorkflowRequests').mockResolvedValue(
      paginated([{ id: 'r1', status: 'submitted' } as WorkflowRequest]),
    )
    vi.spyOn(expenseClaimsApi, 'fetchMyExpenseClaims').mockResolvedValue(
      paginated([{ id: 'e1', status: 'in_review' } as ExpenseClaim]),
    )
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue({
      ...paginated([{ id: 'a1' } as WorkflowRequest]),
      meta: { ...paginated([]).meta, status_counts: { submitted: 1, approved: 0, returned: 0, cancelled: 0, rejected: 0, all: 1 } },
    })
    vi.spyOn(backOfficeTasksApi, 'fetchBackOfficeTasks').mockResolvedValue(
      searchResult([{ id: 't1', status: 'not_started' } as BackOfficeTask], 25),
    )
  })

  it('shows today’s attendance panel', async () => {
    renderPage()

    expect(await screen.findByText('今日の勤怠')).toBeInTheDocument()
    expect(await screen.findByText('勤務中')).toBeInTheDocument()
  })

  it('shows the pending request count summing workflow requests and expense claims', async () => {
    renderPage()

    expect(await screen.findByText('自分の申請ステータス')).toBeInTheDocument()
    expect(
      await screen.findByText((_, element) => element?.tagName.toLowerCase() === 'p' && element.textContent === '2件 対応中'),
    ).toBeInTheDocument()
  })

  it('shows the approvals-pending count', async () => {
    renderPage()

    expect(await screen.findByText('承認待ち')).toBeInTheDocument()
    expect(workflowRequestsApi.fetchWorkflowRequestsToApprove).toHaveBeenCalled()
  })

  it('shows the approvals-pending count from the total when the user has approval.execute', async () => {
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequestsToApprove').mockResolvedValue({
      ...paginated([{ id: 'a1' } as WorkflowRequest]),
      meta: { ...paginated([]).meta, total: 3, status_counts: { submitted: 3, approved: 0, returned: 0, cancelled: 0, rejected: 0, all: 3 } },
    })
    renderPage()

    expect(
      await screen.findByText((_, element) => element?.tagName.toLowerCase() === 'p' && element.textContent === '3件 承認待ち'),
    ).toBeInTheDocument()
  })

  it('hides the approvals card and skips the to-approve request without approval.execute', async () => {
    renderPage({ ...mockUser, effective_permissions: [] })

    expect(await screen.findByText('今日の勤怠')).toBeInTheDocument()
    expect(await screen.findByText('自分の申請ステータス')).toBeInTheDocument()
    expect(screen.queryByText('承認待ち')).not.toBeInTheDocument()
    expect(workflowRequestsApi.fetchWorkflowRequestsToApprove).not.toHaveBeenCalled()
  })

  it('shows the approvals card while effective_permissions is not loaded yet', async () => {
    renderPage({ ...mockUser, effective_permissions: undefined })

    expect(await screen.findByText('承認待ち')).toBeInTheDocument()
    expect(workflowRequestsApi.fetchWorkflowRequestsToApprove).toHaveBeenCalled()
  })

  it('shows the open back-office task count from the total, not the first page', async () => {
    renderPage()

    expect(await screen.findByText('バックオフィスタスク')).toBeInTheDocument()
    expect(
      await screen.findByText((_, element) => element?.tagName.toLowerCase() === 'p' && element.textContent === '25件 未完了'),
    ).toBeInTheDocument()
    expect(backOfficeTasksApi.fetchBackOfficeTasks).toHaveBeenCalledWith({ assignee: 'me', status: 'open', perPage: 1 })
  })

  it('opens the menu screen from a summary card without passing the back state', async () => {
    renderPage()

    const links = await screen.findAllByRole('link', { name: '詳しく見る' })
    const requestsLink = links.find((link) => link.getAttribute('href') === '/requests')
    expect(requestsLink).toBeDefined()
    await userEvent.click(requestsLink!)

    await waitFor(() => expect(screen.getByTestId('location-state')).toHaveTextContent(/^\/requests\|no-state$/))
  })

  it('hides cards for features the user does not have', async () => {
    renderPage({ ...mockUser, effective_features: ['attendance.entry'] })

    expect(await screen.findByText('今日の勤怠')).toBeInTheDocument()
    expect(screen.queryByText('自分の申請ステータス')).not.toBeInTheDocument()
    expect(screen.queryByText('承認待ち')).not.toBeInTheDocument()
    expect(screen.queryByText('バックオフィスタスク')).not.toBeInTheDocument()
  })
})
