import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it } from 'vitest'
import { LeaveReturnedNotice } from './LeaveReturnedNotice'

function renderNotice(workflowRequestId: string | null, isRejection?: boolean) {
  return render(
    <MemoryRouter>
      <LeaveReturnedNotice workflowRequestId={workflowRequestId} isRejection={isRejection} />
    </MemoryRouter>,
  )
}

describe('LeaveReturnedNotice', () => {
  it('explains that the request was returned and can be resubmitted from the request detail', () => {
    renderNotice('workflow-request-1')

    expect(screen.getByText('差し戻されました。申請詳細の「申請し直す」で新しい申請を作れます。')).toBeInTheDocument()
  })

  it('links directly to the request detail of the workflow request', () => {
    renderNotice('workflow-request-1')

    expect(screen.getByRole('link', { name: '申請詳細を開く' })).toHaveAttribute('href', '/requests/workflow-request-1')
  })

  it('does not show the link when there is no workflow request', () => {
    renderNotice(null)

    expect(screen.getByText('差し戻されました。申請詳細の「申請し直す」で新しい申請を作れます。')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: '申請詳細を開く' })).not.toBeInTheDocument()
  })

  it('says 却下されました for a rejection, and keeps 差し戻されました when the flag is not set', () => {
    renderNotice('workflow-request-1', true)

    expect(screen.getByText('却下されました。申請詳細の「申請し直す」で新しい申請を作れます。')).toBeInTheDocument()
    expect(screen.queryByText(/差し戻されました/)).not.toBeInTheDocument()
  })

  it('keeps 差し戻されました when the return is not a rejection (is_rejection false)', () => {
    renderNotice('workflow-request-1', false)

    expect(screen.getByText('差し戻されました。申請詳細の「申請し直す」で新しい申請を作れます。')).toBeInTheDocument()
  })
})
