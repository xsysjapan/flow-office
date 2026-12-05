import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { LeaveTargetDates } from './LeaveTargetDates'

const dayList = (count: number) => Array.from({ length: count }, (_, i) => `2026-08-${String(i + 1).padStart(2, '0')}`)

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

  it('shows the working-day count and the limit', () => {
    render(<LeaveTargetDates dates={['2026-08-10', '2026-08-11']} />)
    expect(screen.getByText('勤務日 2日 / 上限40日')).toBeInTheDocument()
    expect(screen.queryByText('一度に申請できるのは40日までです。日付を減らしてから送信してください。')).not.toBeInTheDocument()
  })

  it('does not count non-working dates toward the limit', () => {
    render(<LeaveTargetDates dates={dayList(41)} nonWorkingDates={['2026-08-01']} />)
    expect(screen.getByText('勤務日 40日 / 上限40日')).toBeInTheDocument()
    expect(screen.queryByText('一度に申請できるのは40日までです。日付を減らしてから送信してください。')).not.toBeInTheDocument()
  })

  it('shows that the request cannot be sent when working dates exceed the limit', () => {
    render(<LeaveTargetDates dates={dayList(41)} />)
    expect(screen.getByText('勤務日 41日 / 上限40日')).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent('一度に申請できるのは40日までです。日付を減らしてから送信してください。')
  })
})
