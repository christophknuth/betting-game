import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import { reactive } from 'vue'

import TicketFields from '@/components/TicketFields.vue'
import { emptyTicket, ticketPayload } from '@/support/ticket'

/** B-12 and B-31 ask for the same ticket, so they share the fields. */
describe('TicketFields', () => {
  const YEAR = {
    startDate: '2026-12-01',
    endDate: '2027-11-30',
    processingFeeSingleWeek: 0.6,
    processingFeeMultiWeek: 1
  }

  const mountFields = (over = {}) => {
    const ticket = reactive({ ...emptyTicket(), ...over })

    return { ticket, wrapper: mount(TicketFields, { props: { ticket, year: YEAR, idPrefix: 't' } }) }
  }

  it('reads the Superzahl off a Losnummer instead of asking for it', async () => {
    const { ticket, wrapper } = mountFields({ superzahl: 3 })

    await wrapper.find('#t-ref').setValue('1 234 567')

    expect(wrapper.find('#t-sz').element.value).toBe('7')
    expect(wrapper.find('#t-sz').attributes('disabled')).toBeDefined()
    expect(ticketPayload(ticket)).not.toHaveProperty('superzahl')
  })

  it('leaves the Superzahl to be typed under any other reference', async () => {
    const { ticket, wrapper } = mountFields()

    await wrapper.find('#t-ref').setValue('Kiosk Mai')
    await wrapper.find('#t-sz').setValue('0')

    expect(wrapper.find('#t-sz').attributes('disabled')).toBeUndefined()
    expect(ticketPayload(ticket)).toMatchObject({ lotteryReference: 'Kiosk Mai', superzahl: 0 })
  })

  it('says what the Laufzeit comes to, and when it does not fit the year', async () => {
    const { wrapper } = mountFields({ periodStart: '2027-11-10', durationWeeks: 2 })

    expect(wrapper.text()).toContain('23.11.2027')
    expect(wrapper.text()).not.toContain('nicht angenommen')

    await wrapper.find('#t-weeks').setValue('4')

    expect(wrapper.text()).toContain('nicht angenommen')
  })
})
