import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: { admin: { assignSuccessor: vi.fn() } }
}))

import TippYearSuccessor from '@/components/TippYearSuccessor.vue'
import api from '@/services/api'

/**
 * B-19: which year comes next, and what will happen by itself (B-20).
 *
 * The change is made by a machine, at a moment nobody is looking. So the page
 * has to say beforehand what it will do - and what it will not, while a
 * successor or its periods are missing.
 */
describe('TippYearSuccessor', () => {
  const year = (tippYearId, over = {}) => ({
    tippYearId,
    name: `Jahr ${tippYearId}`,
    startDate: '2025-12-01',
    endDate: '2026-11-30',
    status: 'planned',
    successorId: null,
    betPeriodCount: 12,
    ...over
  })

  const RUNNING = year(1, { status: 'running' })
  const NEXT = year(2, { startDate: '2026-12-01', endDate: '2027-11-30' })

  const mountCard = (current, others) => mount(TippYearSuccessor, {
    props: { year: current, years: [current, ...others] }
  })
  const plain = wrapper => wrapper.text().replace(/\s+/g, ' ')

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('offers only planned years that begin after this one and follow no other', () => {
    const card = mountCard(RUNNING, [
      NEXT,
      year(3, { startDate: '2024-12-01', endDate: '2025-11-30' }),
      year(4, { startDate: '2026-12-01', status: 'closed' }),
      year(5, { startDate: '2027-12-01' }),
      year(6, { status: 'closed', successorId: 5 })
    ])

    expect(card.findAll('option').map(option => option.text())).toEqual(['keiner', 'Jahr 2'])
  })

  it('assigns the chosen one', async () => {
    api.admin.assignSuccessor.mockResolvedValue({ data: { commandId: 'c-1' } })

    const card = mountCard(RUNNING, [NEXT])
    expect(card.find('button').element.disabled, 'nothing has changed yet').toBe(true)

    await card.find('select').setValue('2')
    await card.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.assignSuccessor).toHaveBeenCalledWith(1, { successorId: 2 }, expect.any(String))
    expect(card.emitted('changed')).toHaveLength(1)
  })

  it('takes it away again', async () => {
    api.admin.assignSuccessor.mockResolvedValue({ data: { commandId: 'c-1' } })

    const card = mountCard({ ...RUNNING, successorId: 2 }, [NEXT])
    expect(card.find('select').element.value).toBe('2')

    await card.find('select').setValue('')
    await card.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.assignSuccessor).toHaveBeenCalledWith(1, { successorId: null }, expect.any(String))
  })

  it('says what will happen, and when', () => {
    const text = plain(mountCard({ ...RUNNING, successorId: 2 }, [NEXT]))

    expect(text).toContain('Ab dem 01.12.2026')
    expect(text).toContain('Jahr 1 automatisch abgeschlossen und Jahr 2 gestartet')
  })

  it('warns that nothing will run without a successor', () => {
    const warning = plain(mountCard(RUNNING, [NEXT]).find('.state.warning'))

    expect(warning).toContain('Ab dem 01.12.2026')
    expect(warning).toContain('läuft kein Tippjahr')
  })

  it('warns that a successor without periods will not start', () => {
    const card = mountCard({ ...RUNNING, successorId: 2 }, [{ ...NEXT, betPeriodCount: 0 }])

    expect(plain(card.find('.state.warning'))).toContain('Jahr 2 hat noch keine Tippperioden')
  })

  it('has nothing left to choose once the change has happened', () => {
    const card = mountCard(
      { ...RUNNING, status: 'closed', successorId: 2 },
      [{ ...NEXT, status: 'running' }]
    )

    expect(card.find('form').exists()).toBe(false)
    expect(plain(card)).toContain('Jahr 2 ist gefolgt')
  })
})
