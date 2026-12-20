import { act, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { StepWizard, type WizardStep } from './StepWizard'

const steps: WizardStep[] = [
  { title: '登録済みか確認', content: <p>本文1</p> },
  { title: 'AIで接続', content: <p>本文2</p> },
  { title: '許可して完了', content: <p>本文3</p> },
]

describe('StepWizard', () => {
  it('shows the step heading and the current step content', () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} />)

    expect(screen.getByRole('heading', { name: 'ステップ 1/3: 登録済みか確認' })).toBeInTheDocument()
    expect(screen.getByText('本文1')).toBeInTheDocument()
  })

  it('disables the back button on the first step', () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} />)

    expect(screen.getByRole('button', { name: '戻る' })).toBeDisabled()
  })

  it('moves to the next step and back', async () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: '次へ' }))
    expect(screen.getByRole('heading', { name: 'ステップ 2/3: AIで接続' })).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '戻る' }))
    expect(screen.getByRole('heading', { name: 'ステップ 1/3: 登録済みか確認' })).toBeInTheDocument()
  })

  it('marks the current step with aria-current in the progress list', async () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} />)

    expect(screen.getByText('登録済みか確認').closest('li')).toHaveAttribute('aria-current', 'step')
    expect(screen.getByText('AIで接続').closest('li')).not.toHaveAttribute('aria-current')

    await userEvent.click(screen.getByRole('button', { name: '次へ' }))
    expect(screen.getByText('AIで接続').closest('li')).toHaveAttribute('aria-current', 'step')
    expect(screen.getByText('登録済みか確認').closest('li')).not.toHaveAttribute('aria-current')
  })

  it('shows the finish label on the last step and calls onFinish', async () => {
    const onFinish = vi.fn()
    render(<StepWizard steps={steps} onFinish={onFinish} finishLabel="完了する" />)

    await userEvent.click(screen.getByRole('button', { name: '次へ' }))
    await userEvent.click(screen.getByRole('button', { name: '次へ' }))

    expect(screen.queryByRole('button', { name: '次へ' })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: '完了する' }))
    expect(onFinish).toHaveBeenCalledOnce()
  })

  it('uses 閉じる as the default finish label', async () => {
    render(<StepWizard steps={[steps[0]]} onFinish={vi.fn()} />)

    expect(screen.getByRole('button', { name: '閉じる' })).toBeInTheDocument()
  })

  it('disables the next button when canProceed returns false', () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} canProceed={() => false} />)

    expect(screen.getByRole('button', { name: '次へ' })).toBeDisabled()
  })

  it('advances when onBeforeNext returns true', async () => {
    const onBeforeNext = vi.fn(() => true)
    render(<StepWizard steps={steps} onFinish={vi.fn()} onBeforeNext={onBeforeNext} />)

    await userEvent.click(screen.getByRole('button', { name: '次へ' }))

    expect(onBeforeNext).toHaveBeenCalledWith(0)
    expect(screen.getByRole('heading', { name: 'ステップ 2/3: AIで接続' })).toBeInTheDocument()
  })

  it('stays on the step when onBeforeNext returns false', async () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} onBeforeNext={() => false} />)

    await userEvent.click(screen.getByRole('button', { name: '次へ' }))

    expect(screen.getByRole('heading', { name: 'ステップ 1/3: 登録済みか確認' })).toBeInTheDocument()
  })

  it('waits for an async onBeforeNext and disables the next button while it runs', async () => {
    let resolveCheck: (value: boolean) => void = () => {}
    const onBeforeNext = vi.fn(
      () =>
        new Promise<boolean>((resolve) => {
          resolveCheck = resolve
        }),
    )
    render(<StepWizard steps={steps} onFinish={vi.fn()} onBeforeNext={onBeforeNext} />)

    await userEvent.click(screen.getByRole('button', { name: '次へ' }))
    expect(screen.getByRole('button', { name: '次へ' })).toBeDisabled()
    expect(screen.getByRole('heading', { name: 'ステップ 1/3: 登録済みか確認' })).toBeInTheDocument()

    await act(async () => {
      resolveCheck(true)
    })
    expect(screen.getByRole('heading', { name: 'ステップ 2/3: AIで接続' })).toBeInTheDocument()
  })

  it('stays on the step when async onBeforeNext resolves to false', async () => {
    render(<StepWizard steps={steps} onFinish={vi.fn()} onBeforeNext={async () => false} />)

    await act(async () => {
      await userEvent.click(screen.getByRole('button', { name: '次へ' }))
    })

    expect(screen.getByRole('heading', { name: 'ステップ 1/3: 登録済みか確認' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '次へ' })).toBeEnabled()
  })

  it('does not advance and re-enables the button when onBeforeNext throws', async () => {
    render(
      <StepWizard
        steps={steps}
        onFinish={vi.fn()}
        onBeforeNext={async () => {
          throw new Error('failed')
        }}
      />,
    )

    await act(async () => {
      await userEvent.click(screen.getByRole('button', { name: '次へ' }))
    })

    expect(screen.getByRole('heading', { name: 'ステップ 1/3: 登録済みか確認' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '次へ' })).toBeEnabled()
  })
})
