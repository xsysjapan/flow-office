import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it } from 'vitest'
import { ResubmissionBanner } from './ResubmissionBanner'

function renderBanner(props: Parameters<typeof ResubmissionBanner>[0]) {
  return render(
    <MemoryRouter>
      <ResubmissionBanner {...props} />
    </MemoryRouter>,
  )
}

describe('ResubmissionBanner', () => {
  it('shows the notice and a link to the original request', () => {
    renderBanner({ originId: 'wf-1' })

    expect(screen.getByText('差し戻された申請を元にしています')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: '元の申請を開く' })).toHaveAttribute('href', '/requests/wf-1')
    expect(screen.queryByText('前回の差戻しの理由')).not.toBeInTheDocument()
  })

  it('shows the previous return reason when given', () => {
    renderBanner({ returned: { comment: '金額を確認してください', returnedByName: '承認者花子' } })

    expect(screen.getByText('前回の差戻しの理由')).toBeInTheDocument()
    expect(screen.getByText('金額を確認してください')).toBeInTheDocument()
    expect(screen.getByText('承認者花子')).toBeInTheDocument()
  })
})
