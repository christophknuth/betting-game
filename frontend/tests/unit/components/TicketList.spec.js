import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({ default: { admin: { correctTicket: vi.fn() } } }))

import NumberGrid from '@/components/NumberGrid.vue'
import TicketList from '@/components/TicketList.vue'
import api from '@/services/api'

/** B-31: a ticket that has been handed in can still be put right. */
describe('TicketList', () => {
  const YEAR = { tippYearId: 1, startDate: '2026-12-01', endDate: '2027-11-30', status: 'running' }
  const TICKET = {
    ticketId: 5,
    periodStart: '2026-12-01',
    periodEnd: '2026-12-28',
    durationWeeks: 4,
    drawDays: 'both',
    drawCount: 8,
    lotteryReference: null,
    superzahl: null,
    totalCost: 20.2,
    status: 'submitted',
    rows: [
      { betRowId: 11, participantId: 7, displayName: 'Anna', numbers: [3, 12, 19, 27, 33, 45] },
      { betRowId: 12, participantId: 8, displayName: 'Ben', numbers: [1, 2, 4, 5, 6, 7] }
    ]
  }

  const mountList = (year = {}, ticket = {}) => mount(TicketList, {
    props: { year: { ...YEAR, ...year }, tickets: [{ ...TICKET, ...ticket }] },
    global: { stubs: { RouterLink: RouterLinkStub } }
  })
  const answer = details => ({ data: { status: 'accepted', details: { changedFees: 0, drawsToCheck: [], ...details } } })

  beforeEach(() => {
    setActivePinia(createPinia())
    api.admin.correctTicket.mockReset()
    api.admin.correctTicket.mockResolvedValue(answer())
  })

  it('opens the correction with what was handed in and sends the whole ticket', async () => {
    const list = mountList()
    await list.find('button.correct').trigger('click')

    expect(list.find('#ticket-5-start').element.value).toBe('2026-12-01')
    expect(list.find('#ticket-5-weeks').element.value).toBe('4')

    await list.find('#ticket-5-sz').setValue('4')
    await list.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.correctTicket).toHaveBeenCalledWith(5, {
      periodStart: '2026-12-01',
      durationWeeks: 4,
      drawDays: 'both',
      superzahl: 4,
      rows: []
    }, expect.any(String))
    expect(list.emitted('corrected')).toHaveLength(1)
    expect(list.find('form').exists()).toBe(false)
  })

  it('sends the numbers of the rows that were changed, and only those', async () => {
    const list = mountList()
    await list.find('button.correct').trigger('click')
    await list.findAll('button.edit-row')[1].trigger('click')
    list.findComponent(NumberGrid).vm.$emit('update:modelValue', [1, 2, 4, 5, 6, 8])
    await list.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.correctTicket.mock.calls[0][1].rows).toEqual([
      { betRowId: 12, numbers: [1, 2, 4, 5, 6, 8] }
    ])
  })

  it('cannot be sent with a row of five numbers', async () => {
    const list = mountList()
    await list.find('button.correct').trigger('click')
    await list.findAll('button.edit-row')[0].trigger('click')
    list.findComponent(NumberGrid).vm.$emit('update:modelValue', [3, 12, 19, 27, 33])
    await flushPromises()

    expect(list.find('form button[type=submit]').attributes('disabled')).toBeDefined()
  })

  it('names the draws whose winnings have to be looked at, and the changed fees', async () => {
    api.admin.correctTicket.mockResolvedValue(
      answer({ changedFees: 2, drawsToCheck: [{ drawId: 3, drawDate: '2026-12-05' }] })
    )
    const list = mountList()
    await list.find('button.correct').trigger('click')
    await list.find('form').trigger('submit')
    await flushPromises()

    const text = list.find('.outcome').text().replace(/\s+/g, ' ')
    expect(text).toContain('05.12.2026')
    expect(text).toContain('2 Gebühren')
  })

  it('stays open where the API refuses', async () => {
    api.admin.correctTicket.mockRejectedValue({ response: { status: 409, data: { message: 'geht nicht' } } })
    const list = mountList()
    await list.find('button.correct').trigger('click')
    await list.find('form').trigger('submit')
    await flushPromises()

    expect(list.find('form').exists()).toBe(true)
    expect(list.emitted('corrected')).toBeUndefined()
  })

  it('offers nothing to correct once the year is distributed', () => {
    expect(mountList({ status: 'distributed' }).find('button.correct').exists()).toBe(false)
  })

  it('does not ask for a Laufzeit a ticket never had', async () => {
    const list = mountList({}, { durationWeeks: null, drawDays: null })
    await list.find('button.correct').trigger('click')

    expect(list.find('#ticket-5-weeks').exists()).toBe(false)

    await list.find('#ticket-5-sz').setValue('4')
    await list.find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.correctTicket.mock.calls[0][1]).toEqual({ periodStart: '2026-12-01', superzahl: 4, rows: [] })
  })
})
