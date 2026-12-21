import { describe, expect, it } from 'vitest'
import { formatCompensatoryAmount, formatMinutesAsDuration } from './compensatoryLeaveAmount'

describe('formatMinutesAsDuration', () => {
  it('formats minutes under an hour, whole hours, and hours with minutes', () => {
    expect(formatMinutesAsDuration(45)).toBe('45分')
    expect(formatMinutesAsDuration(120)).toBe('2時間')
    expect(formatMinutesAsDuration(90)).toBe('1時間30分')
  })
})

describe('formatCompensatoryAmount', () => {
  it('shows only the days when minutes are 0', () => {
    expect(formatCompensatoryAmount(1, 0)).toBe('1日')
  })

  it('shows only the minutes when days are 0', () => {
    expect(formatCompensatoryAmount(0, 120)).toBe('2時間')
  })

  it('joins days and minutes with ・ when both are positive', () => {
    expect(formatCompensatoryAmount(1, 90)).toBe('1日・1時間30分')
  })

  it('shows 0日 when both are 0', () => {
    expect(formatCompensatoryAmount(0, 0)).toBe('0日')
  })
})
