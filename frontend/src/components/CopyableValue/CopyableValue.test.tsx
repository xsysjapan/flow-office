import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { CopyableValue } from './CopyableValue'

const VALUE = 'https://example.com/flow-office/mcp'

function setClipboard(writeText: (text: string) => Promise<void>) {
  Object.defineProperty(navigator, 'clipboard', {
    configurable: true,
    value: { writeText },
  })
}

async function clickCopy() {
  await act(async () => {
    fireEvent.click(screen.getByRole('button', { name: 'コピー' }))
  })
}

describe('CopyableValue', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
    Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('shows the value and an aria-labelled group', () => {
    setClipboard(vi.fn(async () => {}))
    render(<CopyableValue label="接続用URL" value={VALUE} />)

    expect(screen.getByRole('group', { name: '接続用URL' })).toBeInTheDocument()
    expect(screen.getByText(VALUE)).toBeInTheDocument()
  })

  it('copies the value and shows the copied message for 2 seconds', async () => {
    const writeText = vi.fn(async () => {})
    setClipboard(writeText)
    render(<CopyableValue label="接続用URL" value={VALUE} />)

    await clickCopy()

    expect(writeText).toHaveBeenCalledWith(VALUE)
    expect(screen.getByText('コピーしました')).toBeInTheDocument()

    act(() => {
      vi.advanceTimersByTime(1999)
    })
    expect(screen.getByText('コピーしました')).toBeInTheDocument()

    act(() => {
      vi.advanceTimersByTime(1)
    })
    expect(screen.queryByText('コピーしました')).not.toBeInTheDocument()
  })

  it('shows a failure message when the clipboard write is rejected', async () => {
    setClipboard(vi.fn(() => Promise.reject(new Error('denied'))))
    render(<CopyableValue label="接続用URL" value={VALUE} />)

    await clickCopy()

    expect(screen.getByText('コピーできませんでした。値を選択してコピーしてください')).toBeInTheDocument()
    expect(screen.queryByText('コピーしました')).not.toBeInTheDocument()
  })

  it('shows the failure message when the clipboard API is unavailable', async () => {
    Reflect.deleteProperty(navigator, 'clipboard')
    render(<CopyableValue label="接続用URL" value={VALUE} />)

    await clickCopy()

    expect(screen.getByText('コピーできませんでした。値を選択してコピーしてください')).toBeInTheDocument()
  })
})
