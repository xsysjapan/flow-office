import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { InputSourceBadge } from './InputSourceBadge'

describe('InputSourceBadge', () => {
  it('renders the given label as text', () => {
    render(<InputSourceBadge label="AI連携" />)
    expect(screen.getByText('AI連携')).toBeInTheDocument()
  })

  it('uses the outline variant', () => {
    render(<InputSourceBadge label="Web" />)
    expect(screen.getByText('Web')).toHaveClass('bg-transparent')
  })
})
