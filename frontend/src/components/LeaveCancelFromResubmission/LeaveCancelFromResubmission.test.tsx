import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as paidLeaveApi from '../../api/paidLeave'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type { PaidLeaveRequest, WorkflowRequest } from '../../api/types'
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

  describe('when the previous cancellation request is the origin of the resubmission', () => {
    function leaveWithCancellation(cancellation: PaidLeaveRequest['cancellation']) {
      return { ...approvedPaidRequest, cancellation } as PaidLeaveRequest
    }

    it('says the cancellation was rejected and shows the rejection reason, rejecter and time', async () => {
      vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(
        leaveWithCancellation({ workflow_request_id: 'cancel-wf-1', status: 'returned', is_rejection: true }),
      )
      const getCancellation = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue({
        id: 'cancel-wf-1',
        status: 'rejected',
        rejection_reason: '日程を見直してください',
        rejected_at: '2026-08-02T10:00:00+09:00',
        approver: { id: 'approver-1', name: '承認者花子' },
      } as unknown as WorkflowRequest)

      renderAt('?cancelRequest=paid-1&reason=' + encodeURIComponent('予定変更') + '&approver=approver-1')

      expect(await screen.findByText('却下された申請を元にしています')).toBeInTheDocument()
      expect(screen.queryByText('差し戻された申請を元にしています')).not.toBeInTheDocument()
      expect(screen.getByText('前回の却下理由')).toBeInTheDocument()
      expect(screen.getByText('日程を見直してください')).toBeInTheDocument()
      expect(screen.getByText(/承認者花子/)).toBeInTheDocument()
      expect(getCancellation).toHaveBeenCalledWith('cancel-wf-1')
    })

    it('keeps the returned notice when the cancellation was returned (not rejected)', async () => {
      vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(
        leaveWithCancellation({ workflow_request_id: 'cancel-wf-2', status: 'returned', is_rejection: false }),
      )
      const getCancellation = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest')

      renderAt('?cancelRequest=paid-1&approver=approver-1')

      expect(await screen.findByText('差し戻された申請を元にしています')).toBeInTheDocument()
      expect(screen.queryByText('却下された申請を元にしています')).not.toBeInTheDocument()
      expect(screen.queryByText('前回の却下理由')).not.toBeInTheDocument()
      expect(getCancellation).not.toHaveBeenCalled()
    })

    it('keeps the returned notice and does not fetch a cancellation when there is none', async () => {
      vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(leaveWithCancellation(null))
      const getCancellation = vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest')

      renderAt('?cancelRequest=paid-1&approver=approver-1')

      expect(await screen.findByText('差し戻された申請を元にしています')).toBeInTheDocument()
      expect(screen.queryByText('前回の却下理由')).not.toBeInTheDocument()
      expect(getCancellation).not.toHaveBeenCalled()
    })
  })
})
