import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({ default: { getFees: vi.fn(), getMemberships: vi.fn() } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ participantId: 7 }) }))

import FeesView from '@/views/FeesView.vue'
import api from '@/services/api'

/** B-03: a participant reads how a fee was paid, not what the API calls it. */
describe('FeesView', () => {
  const fee = (feeId, paymentMethod) => ({
    feeId,
    paymentMethod,
    periodStart: '2026-12-01',
    periodEnd: '2027-01-04',
    amount: 12.34,
    dueDate: '2027-01-04',
    paymentStatus: paymentMethod === null ? 'open' : 'paid',
    paidAt: paymentMethod === null ? null : '2026-12-22T22:15:00'
  })

  beforeEach(() => {
    setActivePinia(createPinia())
    api.getMemberships.mockResolvedValue({ data: { memberships: [] } })
    api.getFees.mockResolvedValue({
      data: {
        fees: [fee(1, 'bank_transfer'), fee(2, 'paypal'), fee(3, 'cash'), fee(4, 'other'), fee(5, null)],
        summary: { totalCharged: 61.7, totalOpen: 12.34, openCount: 1 }
      }
    })
  })

  it('names the way a fee was paid in German', async () => {
    const view = mount(FeesView, {
      global: { stubs: { ParticipantScope: { template: '<div><slot /></div>' } } }
    })
    await flushPromises()

    const methods = view.findAll('tbody tr').map(row => row.findAll('td').at(-1).text())

    expect(methods).toEqual(['Überweisung', 'PayPal', 'bar', 'sonstiges', '–'])
  })
})
