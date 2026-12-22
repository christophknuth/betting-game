import { describe, it, expect } from 'vitest'
import { suggestedTippYear } from '@/support/tippYearSuggestion'

/** B-10: the syndicate's year begins in December, and nobody should have to type that. */
describe('suggestedTippYear', () => {
  const ending = endDate => ({ endDate })

  it('follows on from the last year without a gap', () => {
    expect(suggestedTippYear([ending('2025-11-30'), ending('2026-11-30')], '2026-10-04')).toEqual({
      name: 'Tippjahr 2026/27',
      startDate: '2026-12-01',
      endDate: '2027-11-30'
    })
  })

  it('takes the next day where the last year ended within December', () => {
    expect(suggestedTippYear([ending('2026-12-04')], '2026-10-04').startDate).toBe('2026-12-05')
  })

  it('waits for December where the last year ended at another time', () => {
    expect(suggestedTippYear([ending('2026-12-31')], '2026-10-04')).toEqual({
      name: 'Tippjahr 2027/28',
      startDate: '2027-12-01',
      endDate: '2028-11-30'
    })
  })

  it('suggests the year today lies in where there is none yet', () => {
    expect(suggestedTippYear([], '2026-12-22').startDate).toBe('2026-12-01')
    expect(suggestedTippYear([], '2026-11-30').startDate).toBe('2025-12-01')
  })

  it('does not go back to a year that is over', () => {
    expect(suggestedTippYear([ending('2020-11-30')], '2026-12-22').startDate).toBe('2026-12-01')
  })

  it('names the turn of the century right', () => {
    expect(suggestedTippYear([ending('2099-11-30')], '2099-10-01').name).toBe('Tippjahr 2099/00')
  })
})
