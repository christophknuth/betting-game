import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'

import ShareDeduction from '@/components/ShareDeduction.vue'

/** B-04: a participant is told that open fees make their share smaller, and by how much. */
describe('ShareDeduction', () => {
  const plain = props => mount(ShareDeduction, { props }).text().replace(/\s+/g, ' ')

  it('explains the difference between what was won and what is paid out', () => {
    const text = plain({ grossAmount: 80, outstandingFees: 19.2, amount: 60.8 })

    expect(text).toContain('nicht alle Gebühren bezahlt')
    expect(text).toContain('19,20 €')
    expect(text).toContain('von 80,00 € auf 60,80 €')
  })

  it('says after the distribution that nothing is left to pay', () => {
    const text = plain({ grossAmount: 80, outstandingFees: 19.2, amount: 60.8, distributed: true })

    expect(text).toContain('19,20 € mit dem Anteil verrechnet')
    expect(text).toContain('von 80,00 € auf 60,80 €')
    expect(text).toContain('Nachzuzahlen ist nichts mehr')
    expect(text).not.toContain('Offen sind noch')
  })

  it('says what is added because it was paid too much', () => {
    const text = plain({ grossAmount: 50, outstandingFees: 0, creditedFees: 7.4, amount: 57.4 })

    expect(text).toContain('7,40 € zu viel bezahlt')
    expect(text).toContain('von 50,00 € auf 57,40 €')
    expect(text).not.toContain('nicht alle Gebühren')
  })

  it('names both where somebody owes and is owed', () => {
    const text = plain({ grossAmount: 50, outstandingFees: 10, creditedFees: 7.4, amount: 47.4 })

    expect(text).toContain('Offen sind noch 10,00 €')
    expect(text).toContain('7,40 € zu viel bezahlt')
    expect(text).toContain('von 50,00 € auf 47,40 €')
  })

  it('is silent where nothing is owed', () => {
    expect(plain({ grossAmount: 80, outstandingFees: 0, amount: 80 })).toBe('')
  })

  it('is silent where there is no share yet', () => {
    expect(plain({ grossAmount: null, outstandingFees: null, amount: null })).toBe('')
  })
})
