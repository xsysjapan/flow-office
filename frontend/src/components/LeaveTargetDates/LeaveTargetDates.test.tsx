import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { LeaveTargetDates } from './LeaveTargetDates'

describe('LeaveTargetDates', () => {
  it('renders nothing without dates', () => {
    const { container } = render(<LeaveTargetDates dates={[]} />)
    expect(container).toBeEmptyDOMElement()
  })

  it('lists the selected dates and notes that they are sent as one request', () => {
    render(<LeaveTargetDates dates={['2026-08-10', '2026-08-11']} />)
    expect(screen.getByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getByText('2026-08-11')).toBeInTheDocument()
    expect(screen.getByText('2日分を1つの申請として送信します。')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('shows a message for each non-working date', () => {
    render(<LeaveTargetDates dates={['2026-08-08', '2026-08-10']} nonWorkingDates={['2026-08-08']} />)
    expect(screen.getByRole('alert')).toHaveTextContent('2026-08-08は勤務予定日ではないため申請できません。')
  })

  it('removes a date when onRemove is given', async () => {
    const onRemove = vi.fn()
    render(<LeaveTargetDates dates={['2026-08-10']} onRemove={onRemove} />)
    await userEvent.click(screen.getByRole('button', { name: '2026-08-10を削除' }))
    expect(onRemove).toHaveBeenCalledWith('2026-08-10')
  })
})
