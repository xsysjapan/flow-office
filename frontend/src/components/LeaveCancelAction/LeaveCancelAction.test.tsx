import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as compensatoryLeaveApi from '../../api/compensatoryLeave'
import * as paidLeaveApi from '../../api/paidLeave'
import * as specialLeaveApi from '../../api/specialLeave'
import * as usersApi from '../../api/users'
import type { Paginated, User } from '../../api/types'
import { LeaveCancelAction, type LeaveCancelActionProps } from './LeaveCancelAction'

const approver: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const approverSearchResult: Paginated<User> = {
  data: [approver],
  meta: { current_page: 1, last_page: 1, total: 1 },
  links: { next: null, prev: null },
}

function renderAction(props: Partial<LeaveCancelActionProps> = {}) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <LeaveCancelAction
          kind="paid"
          requestId="request-1"
          periodLabel="2026-08-10"
          leaveName="有給休暇"
          approvalRequired={false}
          cancellation={null}
          {...props}
        />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

/** 3種の api モジュールの関数を名前で差し替える(戻り値の型は見ない)。 */
function spyApi(api: object, name: string) {
  return vi.spyOn(api as Record<string, (...args: unknown[]) => Promise<unknown>>, name)
}

describe('LeaveCancelAction', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(approverSearchResult)
  })

  it.each([
    ['paid', paidLeaveApi, 'cancelPaidLeaveRequest', 'requestPaidLeaveCancellation'],
    ['special', specialLeaveApi, 'cancelSpecialLeaveRequest', 'requestSpecialLeaveCancellation'],
    ['compensatory', compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest', 'requestCompensatoryLeaveCancellation'],
  ] as const)('calls only the direct cancel for %s when approval is not required', async (kind, api, cancelFn, requestFn) => {
    const cancel = spyApi(api, cancelFn).mockResolvedValue({})
    const request = spyApi(api, requestFn)
    renderAction({ kind })

    await userEvent.click(screen.getByRole('button', { name: '取り消す' }))
    expect(await screen.findByText('2026-08-10の有給休暇を取り消しますか?')).toBeInTheDocument()
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: '取り消す' }))

    await waitFor(() => expect(cancel).toHaveBeenCalledTimes(1))
    expect(cancel).toHaveBeenCalledWith('request-1')
    expect(request).not.toHaveBeenCalled()
  })

  it.each([
    ['paid', paidLeaveApi, 'cancelPaidLeaveRequest', 'requestPaidLeaveCancellation'],
    ['special', specialLeaveApi, 'cancelSpecialLeaveRequest', 'requestSpecialLeaveCancellation'],
    ['compensatory', compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest', 'requestCompensatoryLeaveCancellation'],
  ] as const)('calls only the cancellation request for %s with the approver and reason when approval is required', async (kind, api, cancelFn, requestFn) => {
    const cancel = spyApi(api, cancelFn)
    const request = spyApi(api, requestFn).mockResolvedValue({})
    renderAction({ kind, approvalRequired: true })

    await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByRole('button', { name: '取消を申請する' })).toBeDisabled()

    await userEvent.click(within(dialog).getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.type(within(dialog).getByLabelText('理由(任意)'), '日程の変更')
    await userEvent.click(within(dialog).getByRole('button', { name: '取消を申請する' }))

    await waitFor(() => expect(request).toHaveBeenCalledTimes(1))
    expect(request).toHaveBeenCalledWith('request-1', { approver_user_id: 'approver-1', reason: '日程の変更' })
    expect(cancel).not.toHaveBeenCalled()
  })

  it('shows 取消を申請中 with the request detail link and no operation while the cancellation is pending', () => {
    renderAction({ approvalRequired: true, cancellation: { workflow_request_id: 'cancel-wf-1', status: 'submitted' } })

    expect(screen.getByText('取消を申請中')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: '申請詳細を開く' })).toHaveAttribute('href', '/requests/cancel-wf-1')
    expect(screen.queryByRole('button', { name: '取り消す' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '取消を申請する' })).not.toBeInTheDocument()
  })

  it('offers the operation again after the cancellation request was returned', () => {
    renderAction({ approvalRequired: true, cancellation: { workflow_request_id: 'cancel-wf-1', status: 'returned' } })

    expect(screen.getByRole('button', { name: '取消を申請する' })).toBeInTheDocument()
    expect(screen.queryByText('取消を申請中')).not.toBeInTheDocument()
  })
})
