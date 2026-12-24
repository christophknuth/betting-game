import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: {
    getDraws: vi.fn(),
    admin: {
      getTippYears: vi.fn(),
      getDrawQuotes: vi.fn(),
      recordDrawWinnings: vi.fn()
    }
  }
}))

import AdminDrawsView from '@/views/AdminDrawsView.vue'
import api from '@/services/api'

/** B-32: the imported quotes reach the draw of their day, and wait there. */
describe('AdminDrawsView', () => {
  const draw = (drawId, drawDate) => ({
    drawId,
    drawDate,
    status: 'drawn',
    numbers: [8, 16, 33, 36, 37, 45],
    superzahl: 5,
    ticket: {
      ticketId: 2,
      rowCount: 1,
      superzahl: 5,
      lotteryReference: null,
      totalAmount: null,
      winningClasses: [{ winningClass: 7, rowCount: 1, amount: 0 }],
      rows: []
    }
  })

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    api.admin.getTippYears.mockResolvedValue({
      data: { tippYears: [{ tippYearId: 1, name: '2026/27', status: 'running' }] }
    })
    api.getDraws.mockResolvedValue({ data: { draws: [draw(4, '2026-12-23'), draw(3, '2026-12-19')] } })
    api.admin.getDrawQuotes.mockResolvedValue({
      data: {
        quotes: [{
          drawDate: '2026-12-23',
          fetchedAt: '2026-12-24T11:00:03+00:00',
          winningClasses: [{ winningClass: 7, amountPerRow: 20.7 }]
        }]
      }
    })
    api.admin.recordDrawWinnings.mockResolvedValue({ data: { status: 'accepted' } })
  })

  const mountWithYear = async () => {
    const view = mount(AdminDrawsView)
    await flushPromises()
    await view.find('#tippYear').setValue('1')
    await flushPromises()

    return view
  }

  const buttons = (view, label) => view.findAll('button').filter(button => button.text() === label)

  it('offers the quotes for confirmation at the draw they belong to, and only there', async () => {
    const view = await mountWithYear()

    expect(api.admin.getDrawQuotes).toHaveBeenCalledWith(1)
    expect(buttons(view, 'Gewinn bestätigen')).toHaveLength(1)
    expect(buttons(view, 'Gewinn eintragen')).toHaveLength(1)
    expect(api.admin.recordDrawWinnings).not.toHaveBeenCalled()
  })

  it('books them when the administrator confirms', async () => {
    const view = await mountWithYear()

    await buttons(view, 'Gewinn bestätigen')[0].trigger('submit')
    await flushPromises()

    expect(api.admin.recordDrawWinnings).toHaveBeenCalledWith(
      4,
      { winningClasses: [{ winningClass: 7, amountPerRow: 20.7 }] },
      expect.anything()
    )
  })

  it('still shows the draws when the quotes cannot be loaded', async () => {
    api.admin.getDrawQuotes.mockRejectedValue(new Error('kaputt'))

    const view = await mountWithYear()

    expect(view.text()).toContain('Quoten konnten nicht geladen werden')
    expect(buttons(view, 'Gewinn eintragen')).toHaveLength(2)
  })
})
