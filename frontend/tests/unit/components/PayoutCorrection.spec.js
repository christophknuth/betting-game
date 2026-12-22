import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: { admin: { correctPayout: vi.fn(), getFees: vi.fn() } }
}))

const CARAS_FEE = {
  feeId: 12,
  displayName: 'Cara',
  periodStart: '2025-01-01',
  periodEnd: '2025-01-28',
  amount: 9.6,
  paymentStatus: 'offset'
}

import PayoutCorrection from '@/components/PayoutCorrection.vue'
import api from '@/services/api'

/**
 * B-29 without new winnings: the shares are worked out again, for a reason.
 *
 * The reason is the whole input, so what matters is that nothing leaves
 * without one - and that a refusal ("dieselbe Ausschüttung wie bisher") leaves
 * the text where it is instead of having somebody type it again.
 */
describe('PayoutCorrection', () => {
  let pinia

  const mountCard = () => mount(PayoutCorrection, {
    props: { tippYearId: 3 },
    global: { plugins: [pinia], stubs: { RouterLink: RouterLinkStub } }
  })

  beforeEach(() => {
    pinia = createPinia()
    setActivePinia(pinia)
    vi.clearAllMocks()
    api.admin.getFees.mockResolvedValue({ data: { fees: [CARAS_FEE] } })
  })

  it('offers the settled fees of the year, in case one had been paid', async () => {
    const card = mountCard()
    await flushPromises()

    expect(api.admin.getFees).toHaveBeenCalledWith({ tippYearId: 3, paymentStatus: 'offset' })
    expect(card.text()).toContain('Cara')
    expect(card.text()).toContain('9,60')
  })

  it('has nothing to offer where no fee was settled', async () => {
    api.admin.getFees.mockResolvedValue({ data: { fees: [] } })

    const card = mountCard()
    await flushPromises()

    expect(card.find('fieldset').exists()).toBe(false)
  })

  it('sends a fee that had been paid, with the day it was', async () => {
    api.admin.correctPayout.mockResolvedValue({ data: { commandId: 'c-1' } })

    const card = mountCard()
    await flushPromises()
    await card.find('textarea').setValue('Bar bezahlt, nicht gebucht')
    await card.find('input[type="checkbox"]').setValue(true)

    // Ticked, it needs its day: that it was in time is the whole point
    expect(card.find('button').element.disabled).toBe(true)

    await card.find('input[type="date"]').setValue('2025-01-15')
    await card.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.correctPayout).toHaveBeenCalledWith(
      3,
      { reason: 'Bar bezahlt, nicht gebucht', payments: [{ feeId: 12, paidAt: '2025-01-15' }] },
      expect.any(String)
    )
    // Booked, it is no settled fee any more and has to leave the list
    expect(api.admin.getFees).toHaveBeenCalledTimes(2)
  })

  it('cannot be sent without a reason', async () => {
    const card = mountCard()
    expect(card.find('button').element.disabled).toBe(true)

    await card.find('textarea').setValue('  ')
    await card.find('form').trigger('submit')

    expect(card.find('button').element.disabled).toBe(true)
    expect(api.admin.correctPayout).not.toHaveBeenCalled()
  })

  it('sends the reason, then reports and empties the field', async () => {
    api.admin.correctPayout.mockResolvedValue({ data: { commandId: 'c-1' } })

    const card = mountCard()
    await card.find('textarea').setValue('Cara hat nachgezahlt')
    await card.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.correctPayout).toHaveBeenCalledWith(
      3,
      { reason: 'Cara hat nachgezahlt' },
      expect.any(String)
    )
    expect(card.emitted('corrected')).toHaveLength(1)
    expect(card.find('textarea').element.value).toBe('')
  })

  it('keeps the reason where the correction was refused', async () => {
    api.admin.correctPayout.mockRejectedValue(new Error('Die Neuberechnung ergibt dieselbe Ausschüttung'))

    const card = mountCard()
    await card.find('textarea').setValue('Cara hat nachgezahlt')
    await card.find('form').trigger('submit')
    await flushPromises()

    expect(card.emitted('corrected')).toBeUndefined()
    expect(card.find('textarea').element.value).toBe('Cara hat nachgezahlt')
  })
})
