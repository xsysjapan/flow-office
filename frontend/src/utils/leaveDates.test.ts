import { describe, expect, it } from 'vitest'
import { enumerateDates, formatLeavePeriod, leaveDatesOf } from './leaveDates'

describe('leaveDatesOf', () => {
  it('prefers dates and falls back to target_date', () => {
    expect(leaveDatesOf({ dates: ['2026-08-10', '2026-08-11'], target_date: '2026-08-10' })).toEqual([
      '2026-08-10',
      '2026-08-11',
    ])
    expect(leaveDatesOf({ target_date: '2026-08-10' })).toEqual(['2026-08-10'])
    expect(leaveDatesOf({ dates: [], target_date: null })).toEqual([])
  })
})

describe('enumerateDates', () => {
  it('lists every calendar day inclusive', () => {
    expect(enumerateDates('2026-08-30', '2026-09-01')).toEqual(['2026-08-30', '2026-08-31', '2026-09-01'])
  })
})

describe('formatLeavePeriod', () => {
  it('formats single, contiguous and scattered dates', () => {
    expect(formatLeavePeriod([])).toBe('')
    expect(formatLeavePeriod(['2026-08-10'])).toBe('2026-08-10')
    expect(formatLeavePeriod(['2026-08-10', '2026-08-11', '2026-08-12'])).toBe('2026-08-10〜2026-08-12(3日)')
    expect(formatLeavePeriod(['2026-08-10', '2026-08-12'])).toBe('2026-08-10、2026-08-12(2日)')
  })
})
