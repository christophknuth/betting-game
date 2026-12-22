import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'

import PayoutOverview from '@/components/PayoutOverview.vue'

/**
 * B-13: what a distribution comes to, before the button is pressed.
 *
 * Two things have to be on the screen by then: who gets less because they
 * still owe something, and what the year is waiting for. Neither may be left
 * to be worked out from a column of figures.
 */
describe('PayoutOverview', () => {
  const ANNA = {
    participantId: 7,
    displayName: 'Anna',
    isActive: true,
    grossAmount: 80,
    outstandingFees: 0,
    withheld: 0,
    amount: 80
  }
  const BEN = { ...ANNA, participantId: 8, displayName: 'Ben', outstandingFees: 19.2, withheld: 19.2, amount: 60.8 }
  const CARA = {
    participantId: 9,
    displayName: 'Cara',
    isActive: false,
    grossAmount: 3,
    outstandingFees: 9.6,
    withheld: 3,
    amount: 0
  }

  const payout = (over = {}) => ({
    distributed: false,
    ready: true,
    lastDrawDay: '2025-12-31',
    lastDrawIsOver: true,
    missingDraws: [],
    totalWinnings: 163,
    totalWithheld: 22.2,
    totalPayout: 140.8,
    shares: [ANNA, BEN, CARA],
    ...over
  })

  const mountOverview = over => mount(PayoutOverview, { props: { payout: payout(over) } })
  const plain = wrapper => wrapper.text().replace(/\s+/g, ' ')

  it('names who has not paid everything, and that they get less for it', () => {
    const hint = plain(mountOverview().find('.state.warning'))

    expect(hint).toContain('Ben')
    expect(hint).toContain('Cara')
    expect(hint).not.toContain('Anna')
    expect(hint).toContain('nicht alle Gebühren bezahlt')
    expect(hint).toContain('22,20 €')
  })

  it('has a column for credits only where there is one', () => {
    expect(mountOverview().text()).not.toContain('Gutschrift')

    const table = mountOverview({ shares: [{ ...ANNA, creditedFees: 7.4, amount: 87.4 }, BEN] }).find('table')

    expect(table.text()).toContain('Gutschrift')
    expect(table.findAll('tbody tr')[0].text()).toContain('7,40')
  })

  it('shows share, open fees and payout of everybody', () => {
    const rows = mountOverview().findAll('tbody tr').map(plain)

    expect(rows[0]).toMatch(/Anna.*80,00 €.*80,00 €/)
    expect(rows[1]).toMatch(/Ben.*80,00 €.*19,20 €.*60,80 €/)
    expect(rows[2]).toMatch(/Cara.*inaktiv.*3,00 €.*9,60 €.*0,00 €/)
  })

  it('says that the distribution settles what was open', () => {
    expect(plain(mountOverview().find('.state.warning'))).toContain('gelten mit der Ausschüttung als beglichen')
    expect(plain(mountOverview({ distributed: true }).find('.state.warning')))
      .toContain('gelten seit der Ausschüttung als beglichen')
  })

  it('says nothing about debts where there are none', () => {
    expect(mountOverview({ shares: [ANNA], totalWithheld: 0 }).find('.state.warning').exists()).toBe(false)
  })

  it('names the draws that are still missing, the first few of them', () => {
    const missing = ['2025-03-01', '2025-03-08', '2025-03-15', '2025-03-22', '2025-03-29', '2025-04-05', '2025-04-12']
    const text = plain(mountOverview({ ready: false, missingDraws: missing }))

    expect(text).toContain('Bei 7 Ziehungen fehlt noch der Gewinn')
    expect(text).toContain('01.03.2025')
    expect(text).not.toContain('12.04.2025')
    expect(text).toContain('und 2 weitere')
  })

  it('says when the last draw is as long as it has not taken place', () => {
    const text = plain(mountOverview({ ready: false, lastDrawIsOver: false, missingDraws: ['2025-12-31'] }))

    expect(text).toContain('Die letzte Ziehung dieses Tippjahres ist am 31.12.2025')
    expect(text, 'one reason to wait is enough').not.toContain('fehlt noch der Gewinn')
  })
})
