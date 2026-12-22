import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({ default: { getMemberships: vi.fn(), getTickets: vi.fn() } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ participantId: 7 }) }))

import MembershipsView from '@/views/MembershipsView.vue'
import api from '@/services/api'

/** B-30: a participant can read what is on the ticket before it is drawn. */
describe('MembershipsView', () => {
  const ticket = (ticketId, periodStart) => ({
    ticketId,
    periodStart,
    periodEnd: '2026-12-28',
    durationWeeks: 4,
    drawDays: 'both',
    drawCount: 8,
    status: 'submitted',
    ownRowIncluded: true
  })

  const mountView = async () => {
    const view = mount(MembershipsView, { global: { stubs: { ParticipantScope: { template: '<div><slot /></div>' } } } })
    await flushPromises()

    return view
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    api.getTickets.mockReset()
    api.getMemberships.mockResolvedValue({
      data: {
        memberships: [{
          membershipId: 1,
          tippYearId: 3,
          tippYearName: 'Tippjahr 2026/27',
          status: 'active',
          joinedAt: '2026-12-01',
          leftAt: null,
          tickets: [ticket(5, '2026-12-01'), ticket(6, '2026-12-29')]
        }]
      }
    })
    api.getTickets.mockResolvedValue({
      data: {
        tickets: [{
          ...ticket(5, '2026-12-01'),
          lotteryReference: null,
          superzahl: null,
          rows: [{ betRowId: 11, participantId: 7, displayName: 'Anna', numbers: [3, 12, 19, 27, 33, 45] }]
        }]
      }
    })
  })

  it('shows the numbers of a ticket on request', async () => {
    const view = await mountView()
    expect(view.find('.ball').exists()).toBe(false)

    await view.findAll('button.show-ticket')[0].trigger('click')
    await flushPromises()

    expect(api.getTickets).toHaveBeenCalledWith(3)
    expect(view.findAll('.own .ball').map(ball => ball.text())).toEqual(['3', '12', '19', '27', '33', '45'])
    expect(view.text()).toContain('nicht erfasst')

    await view.findAll('button.show-ticket')[0].trigger('click')
    expect(view.find('.ball').exists()).toBe(false)
  })

  it('says so when they could not be loaded', async () => {
    api.getTickets.mockRejectedValue({ response: { status: 500, data: { message: 'kaputt' } } })
    const view = await mountView()

    await view.findAll('button.show-ticket')[0].trigger('click')
    await flushPromises()

    expect(view.find('.state.error').text()).toContain('kaputt')
  })
})
