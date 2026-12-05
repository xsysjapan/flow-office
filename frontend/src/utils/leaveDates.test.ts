import { describe, expect, it } from 'vitest'
import {
  LEAVE_REQUEST_MAX_DATES,
  enumerateDates,
  exceedsLeaveDateLimit,
  formatLeavePeriod,
  leaveDatesOf,
  workingDateCount,
} from './leaveDates'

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

describe('leave date limit', () => {
  const dates = (count: number) => Array.from({ length: count }, (_, i) => `2026-08-${String(i + 1).padStart(2, '0')}`)

  it('uses 40 days as the limit (same as the backend)', () => {
    expect(LEAVE_REQUEST_MAX_DATES).toBe(40)
  })

  it('does not exceed at exactly the limit and exceeds at one more', () => {
    expect(exceedsLeaveDateLimit(dates(40))).toBe(false)
    expect(exceedsLeaveDateLimit(dates(41))).toBe(true)
  })

  it('counts only working dates', () => {
    const all = dates(41)
    expect(workingDateCount(all, [all[0]])).toBe(40)
    expect(exceedsLeaveDateLimit(all, [all[0]])).toBe(false)
  })
})
