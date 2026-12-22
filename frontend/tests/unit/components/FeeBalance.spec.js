import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'

import FeeBalance from '@/components/FeeBalance.vue'

/** B-31: after a correction a payment can fall short of a fee, or go beyond it. */
describe('FeeBalance', () => {
  const plain = fee => mount(FeeBalance, { props: { fee } }).text().replace(/\s+/g, ' ')

  it('is silent where the status already says it all', () => {
    expect(plain({ amount: 10.1, paidAmount: 0, openAmount: 10.1, creditAmount: 0 })).toBe('')
    expect(plain({ amount: 10.1, paidAmount: 10.1, openAmount: 0, creditAmount: 0 })).toBe('')
  })

  it('names what is still missing', () => {
    const text = plain({ amount: 12.5, paidAmount: 10.1, openAmount: 2.4, creditAmount: 0 })

    expect(text).toContain('10,10 € bezahlt')
    expect(text).toContain('2,40 € offen')
  })

  it('names what was paid too much, and where it goes', () => {
    const text = plain({ amount: 2.7, paidAmount: 10.1, openAmount: 0, creditAmount: 7.4 })

    expect(text).toContain('7,40 € zu viel bezahlt')
    expect(text).toContain('Ausschüttung')
  })
})
