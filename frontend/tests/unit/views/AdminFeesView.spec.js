import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: { admin: { getFees: vi.fn(), getTippYears: vi.fn(), getParticipants: vi.fn() } }
}))

import AdminFeesView from '@/views/AdminFeesView.vue'
import api from '@/services/api'

/**
 * B-07 after B-13: a fee the distribution settled is not asked for again.
 *
 * The API refuses the payment. The list must not offer it in the first place.
 */
describe('AdminFeesView', () => {
  const fee = (feeId, paymentStatus) => ({
    feeId,
    paymentStatus,
    participantId: 7,
    displayName: 'Anna',
    ticketId: 1,
    periodStart: '2025-01-01',
    periodEnd: '2025-01-28',
    amount: 9.6,
    dueDate: '2025-01-28',
    bookedBy: null
  })

  beforeEach(() => {
    setActivePinia(createPinia())
    api.admin.getTippYears.mockResolvedValue({ data: { tippYears: [] } })
    api.admin.getParticipants.mockResolvedValue({ data: { participants: [] } })
    api.admin.getFees.mockResolvedValue({ data: { fees: [fee(1, 'open'), fee(2, 'offset')] } })
  })

  it('marks a settled fee and offers no payment for it', async () => {
    const view = mount(AdminFeesView)
    await flushPromises()
    const [open, settled] = view.findAll('tbody tr')

    expect(open.find('button').exists()).toBe(true)
    expect(settled.text()).toContain('mit Ausschüttung verrechnet')
    expect(settled.find('button').exists()).toBe(false)
  })

  it('offers the ways to pay by their German names and keeps the values of the API', async () => {
    const view = mount(AdminFeesView)
    await flushPromises()
    await view.find('tbody button').trigger('click')

    const options = view.findAll('#method option').map(option => [option.element.value, option.text()])

    expect(options).toEqual([
      ['', '–'],
      ['bank_transfer', 'Überweisung'],
      ['paypal', 'PayPal'],
      ['cash', 'bar'],
      ['other', 'sonstiges']
    ])
  })

  it('can be filtered for them', async () => {
    const view = mount(AdminFeesView)
    await flushPromises()
    await view.find('#paymentStatus').setValue('offset')
    await flushPromises()

    expect(api.admin.getFees).toHaveBeenLastCalledWith(expect.objectContaining({ paymentStatus: 'offset' }))
  })
})
