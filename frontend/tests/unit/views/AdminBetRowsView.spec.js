import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: {
    admin: {
      getTippYears: vi.fn(),
      getBetPeriods: vi.fn(),
      getParticipants: vi.fn(),
      getPeriodBetRows: vi.fn(),
      assignBetRow: vi.fn()
    }
  }
}))

import AdminBetRowsView from '@/views/AdminBetRowsView.vue'
import api from '@/services/api'

/** B-06: whoever enters a row sees first whether there already is one. */
describe('AdminBetRowsView', () => {
  const ANNAS = [3, 12, 19, 27, 33, 45]

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    api.admin.getTippYears.mockResolvedValue({ data: { tippYears: [{ tippYearId: 1, name: '2026/27' }] } })
    api.admin.getBetPeriods.mockResolvedValue({
      data: { betPeriods: [{ betPeriodId: 4, name: 'Dezember', startDate: '2026-12-01', endDate: '2026-12-31' }] }
    })
    api.admin.getParticipants.mockResolvedValue({
      data: { participants: [{ participantId: 7, displayName: 'Anna' }, { participantId: 8, displayName: 'Ben' }] }
    })
    api.admin.getPeriodBetRows.mockResolvedValue({
      data: {
        betRows: [
          { betRowId: 11, participantId: 7, displayName: 'Anna', numbers: ANNAS },
          { betRowId: 12, participantId: 9, displayName: 'Cara', numbers: [1, 2, 4, 5, 6, 7] }
        ]
      }
    })
    api.admin.assignBetRow.mockResolvedValue({ data: { status: 'accepted' } })
  })

  const mountWithPeriod = async () => {
    const view = mount(AdminBetRowsView)
    await flushPromises()
    await view.find('#tippYear').setValue('1')
    await flushPromises()
    await view.find('#betPeriod').setValue('4')
    await flushPromises()

    return view
  }

  it('lists who has a row for the period and who has none', async () => {
    const view = await mountWithPeriod()
    const [anna, ben, cara] = view.findAll('.assigned tbody tr')

    expect(api.admin.getPeriodBetRows).toHaveBeenCalledWith(4)
    expect(anna.text()).toContain('Anna')
    expect(anna.findAll('.ball').map(ball => ball.text())).toEqual(ANNAS.map(String))
    expect(ben.text()).toContain('noch keine Reihe')
    expect(cara.text()).toContain('Cara')
    expect(view.find('#participantId').text()).toContain('Anna (#7) – hat eine Reihe')
    expect(view.find('#participantId').text()).not.toContain('Ben (#8) – hat')
  })

  it('starts from the row somebody has and asks why it is replaced', async () => {
    const view = await mountWithPeriod()
    await view.find('#participantId').setValue(7)

    expect(view.find('form').text()).toContain('hat für diese Periode schon eine Reihe')
    expect(view.findAll('.pick.picked').map(pick => pick.text())).toEqual(ANNAS.map(String))
    expect(view.find('#replaceReason').attributes('required')).toBeDefined()
    expect(view.find('button[type=submit]').attributes('disabled')).toBeDefined()

    await view.findAll('.pick')[44].trigger('click')
    await view.findAll('.pick')[45].trigger('click')
    await view.find('#replaceReason').setValue('vertippt')
    await view.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.assignBetRow).toHaveBeenCalledWith(
      7,
      { betPeriodId: 4, numbers: [3, 12, 19, 27, 33, 46], replaceReason: 'vertippt' },
      expect.any(String)
    )
    expect(api.admin.getPeriodBetRows).toHaveBeenCalledTimes(2)
  })

  it('asks for no reason where there is nothing to replace', async () => {
    const view = await mountWithPeriod()
    await view.find('#participantId').setValue(7)
    await view.find('#participantId').setValue(8)

    expect(view.find('#replaceReason').exists()).toBe(false)
    expect(view.findAll('.pick.picked')).toHaveLength(0)
  })

  it('says so when the rows could not be loaded', async () => {
    api.admin.getPeriodBetRows.mockRejectedValue({ response: { status: 500, data: { message: 'kaputt' } } })
    const view = await mountWithPeriod()

    expect(view.text()).toContain('kaputt')
    expect(view.text()).not.toContain('noch keine Reihe')
    expect(view.find('#replaceReason').exists()).toBe(true)
  })
})
