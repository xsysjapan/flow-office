import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as paidLeaveApi from '../../api/paidLeave'
import type { PaidLeaveRequest } from '../../api/types'
import { LeaveCancelFromResubmission } from './LeaveCancelFromResubmission'

vi.mock('../ApproverPicker/ApproverPicker', () => ({ ApproverPicker: () => null }))

const approvedPaidRequest = {
  id: 'paid-1',
  status: 'approved',
  dates: ['2026-08-10'],
  target_date: '2026-08-10',
  leave_type: 'full',
  cancellation: null,
} as unknown as PaidLeaveRequest

function renderAt(search: string) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[`/paid-leave${search}`]}>
        <LeaveCancelFromResubmission kind="paid" leaveName="有給休暇" approvalRequired />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe('LeaveCancelFromResubmission', () => {
  it('opens the cancel dialog with the previous cancellation reason carried in the URL', async () => {
    const getOne = vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(approvedPaidRequest)

    renderAt('?cancelRequest=paid-1&reason=' + encodeURIComponent('予定変更') + '&approver=approver-1')

    await waitFor(() => expect(getOne).toHaveBeenCalledWith('paid-1'))
    expect(await screen.findByLabelText('理由(任意)')).toHaveValue('予定変更')
  })

  it('leaves the reason empty when the previous cancellation had no reason', async () => {
    vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(approvedPaidRequest)

    renderAt('?cancelRequest=paid-1&approver=approver-1')

    expect(await screen.findByLabelText('理由(任意)')).toHaveValue('')
  })

  it('tells the user when the original leave is not found (404 from the individual GET)', async () => {
    vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockRejectedValue(new ApiError(404, 'Not Found'))

    renderAt('?cancelRequest=other-1&reason=' + encodeURIComponent('予定変更'))

    expect(await screen.findByText('元の休暇の申請が見つかりません。')).toBeInTheDocument()
    expect(screen.queryByLabelText('理由(任意)')).not.toBeInTheDocument()
  })
})
