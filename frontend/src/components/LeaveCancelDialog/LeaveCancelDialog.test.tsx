import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as paidLeaveApi from '../../api/paidLeave'
import * as usersApi from '../../api/users'
import type { PaidLeaveRequest } from '../../api/types'
import { leaveCancelMode } from '../../utils/leaveCancel'
import { LeaveCancelDialog, type LeaveCancelDialogProps } from './LeaveCancelDialog'

function renderDialog(props: Partial<LeaveCancelDialogProps> = {}) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const onOpenChange = vi.fn()
  const onDone = vi.fn()
  render(
    <QueryClientProvider client={queryClient}>
      <LeaveCancelDialog
        kind="paid"
        requestId="request-1"
        mode="cancel"
        leaveName="有給休暇(午前半休)"
        open
        onOpenChange={onOpenChange}
        onDone={onDone}
        {...props}
      />
    </QueryClientProvider>,
  )
  return { onOpenChange, onDone }
}

describe('leaveCancelMode', () => {
  it('withdraws a submitted leave regardless of the approval setting', () => {
    expect(leaveCancelMode('submitted', true)).toBe('withdraw')
    expect(leaveCancelMode('submitted', false)).toBe('withdraw')
  })

  it('cancels an approved leave directly when approval is not required, otherwise requests the cancellation', () => {
    expect(leaveCancelMode('approved', false)).toBe('cancel')
    expect(leaveCancelMode('approved', true)).toBe('request')
  })
})

describe('LeaveCancelDialog', () => {
  it('shows the confirmation text for a direct cancel without a period', () => {
    renderDialog()

    expect(screen.getByText('有給休暇(午前半休)を取り消しますか?')).toBeInTheDocument()
    expect(screen.getByText('取り消すと、消化した残数が戻ります。')).toBeInTheDocument()
  })

  it('starts the request mode with the given initial approver and reason', async () => {
    vi.spyOn(paidLeaveApi, 'requestPaidLeaveCancellation').mockResolvedValue({ id: 'request-1' } as PaidLeaveRequest)
    renderDialog({ mode: 'request', initialApproverUserId: 'approver-1', initialReason: '私用' })

    expect(screen.getByLabelText('理由(任意)')).toHaveValue('私用')
    const confirm = screen.getByRole('button', { name: '取消を申請する' })
    expect(confirm).toBeEnabled()

    await userEvent.click(confirm)

    await waitFor(() =>
      expect(paidLeaveApi.requestPaidLeaveCancellation).toHaveBeenCalledWith('request-1', { approver_user_id: 'approver-1', reason: '私用' }),
    )
  })

  it('shows the withdraw text that also cancels the approval request', () => {
    renderDialog({ mode: 'withdraw' })

    expect(screen.getByText('取り消すと、承認の依頼も取り消されます。')).toBeInTheDocument()
  })

  it('shows the request text with the period and an approver field', () => {
    renderDialog({ mode: 'request', periodLabel: '2026-08-10〜2026-08-12(3日)' })

    expect(screen.getByText('2026-08-10〜2026-08-12(3日)の有給休暇(午前半休)の取消を申請します。')).toBeInTheDocument()
    expect(screen.getByText('承認されると休暇が取り消され、消化した残数が戻ります。')).toBeInTheDocument()
    expect(screen.getByLabelText('承認者')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '取消を申請する' })).toBeDisabled()
  })

  it('shows the 422 message of the direct cancel and does not call onDone', async () => {
    vi.spyOn(paidLeaveApi, 'cancelPaidLeaveRequest').mockRejectedValue(
      new ApiError(422, '承認が必要な休暇の取消は、取消の申請から承認者を指定して申請してください。', {}),
    )
    const { onDone } = renderDialog()

    await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

    expect(await screen.findByText(/承認が必要な休暇の取消は、取消の申請から/)).toBeInTheDocument()
    expect(onDone).not.toHaveBeenCalled()
  })

  it('shows the approver_user_id 422 once under the approver field, and keeps other messages in the dialog', async () => {
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({
      data: [{ id: 'approver-1', name: '承認者花子', email: 'hanako@example.com', department: null, job_title: null }],
      meta: { current_page: 1, last_page: 1, total: 1 },
      links: { next: null, prev: null },
    })
    vi.spyOn(paidLeaveApi, 'requestPaidLeaveCancellation').mockRejectedValue(
      new ApiError(422, '最初のエラーの文です。', {
        approver_user_id: ['自分自身を承認者にするには、承認を実行する権限が必要です。'],
        unknown_key: ['その他のエラー'],
      }),
    )
    const { onDone } = renderDialog({ mode: 'request' })

    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))

    expect(await screen.findAllByText('自分自身を承認者にするには、承認を実行する権限が必要です。')).toHaveLength(1)
    expect(screen.getAllByText('その他のエラー')).toHaveLength(1)
    expect(screen.getByLabelText('承認者')).toHaveAttribute('aria-invalid', 'true')
    expect(onDone).not.toHaveBeenCalled()
  })

  it('calls onDone after a successful direct cancel', async () => {
    vi.spyOn(paidLeaveApi, 'cancelPaidLeaveRequest').mockResolvedValue({} as PaidLeaveRequest)
    const { onDone } = renderDialog()

    await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

    await waitFor(() => expect(onDone).toHaveBeenCalledTimes(1))
  })
})
