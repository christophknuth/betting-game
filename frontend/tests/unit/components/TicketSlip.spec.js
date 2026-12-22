import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'

import TicketSlip from '@/components/TicketSlip.vue'

/** B-30: what is printed on the slip, for comparing it with the one in hand. */
describe('TicketSlip', () => {
  const TICKET = {
    ticketId: 1,
    lotteryReference: '1234567',
    superzahl: 7,
    rows: [
      { betRowId: 11, participantId: 7, displayName: 'Anna', numbers: [3, 12, 19, 27, 33, 45] },
      { betRowId: 12, participantId: 8, displayName: 'Ben', numbers: [1, 2, 4, 5, 6, 7] }
    ]
  }
  const mountSlip = (ticket = {}, props = {}) =>
    mount(TicketSlip, { props: { ticket: { ...TICKET, ...ticket }, ...props } })

  it('shows every row with its name and numbers, and the figures of the slip', () => {
    const slip = mountSlip()
    const rows = slip.findAll('li')

    expect(slip.text()).toContain('1234567')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Anna')
    expect(rows[0].findAll('.ball').map(ball => ball.text())).toEqual(['3', '12', '19', '27', '33', '45'])
  })

  it('says that a Superzahl is missing, and what that means', () => {
    expect(mountSlip({ superzahl: null }).text()).toContain('nicht erfasst')
    expect(mountSlip({ superzahl: 0 }).text()).not.toContain('nicht erfasst')
  })

  it('marks the row of whoever is looking', () => {
    const own = mountSlip({}, { participantId: 8 }).findAll('li.own')

    expect(own).toHaveLength(1)
    expect(own[0].text()).toContain('Ben')
    expect(mountSlip().findAll('li.own')).toHaveLength(0)
  })
})
