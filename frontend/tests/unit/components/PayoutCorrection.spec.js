import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: { admin: { correctPayout: vi.fn() } }
}))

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
