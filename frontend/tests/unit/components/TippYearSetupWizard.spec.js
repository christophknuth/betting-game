import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: { admin: { createTippYear: vi.fn(), assignSuccessor: vi.fn() } }
}))

import TippYearSetupWizard from '@/components/TippYearSetupWizard.vue'
import api from '@/services/api'

/** B-10 and B-19: a new year is usually the one after the year that is running. */
describe('TippYearSetupWizard', () => {
  const RUNNING = {
    tippYearId: 1,
    name: 'Tippjahr 2025/26',
    startDate: '2025-12-01',
    endDate: '2026-11-30',
    status: 'running',
    successorId: null
  }

  const mountWizard = (running = RUNNING) => mount(TippYearSetupWizard, {
    props: { runningYear: running, years: running ? [running] : [] }
  })

  const toLastStep = async wizard => {
    await wizard.find('form').trigger('submit')
    await flushPromises()
    await wizard.findAll('button').find(b => b.text() === 'Später festlegen').trigger('click')
    await wizard.findAll('button').find(b => b.text() === 'Später festlegen').trigger('click')
  }
  const planButton = wizard => wizard.findAll('button').find(b => b.text().includes('Als Nachfolger'))

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-10-04T12:00:00Z') })
    setActivePinia(createPinia())
    vi.clearAllMocks()
    api.admin.createTippYear.mockResolvedValue({ data: { commandId: 'c-1', resourceId: 2 } })
    api.admin.assignSuccessor.mockResolvedValue({ data: { commandId: 'c-2', resourceId: 1 } })
  })

  afterEach(() => vi.useRealTimers())

  it('starts out with the December after the running year', () => {
    const wizard = mountWizard()

    expect(wizard.find('#wz-name').element.value).toBe('Tippjahr 2026/27')
    expect(wizard.find('#wz-start').element.value).toBe('2026-12-01')
    expect(wizard.find('#wz-end').element.value).toBe('2027-11-30')
    expect(wizard.text()).not.toContain('nicht im Dezember')
  })

  it('points out a year that does not begin in December, and lets it pass', async () => {
    const wizard = mountWizard()
    await wizard.find('#wz-start').setValue('2027-01-01')

    expect(wizard.text()).toContain('nicht im Dezember')
    expect(wizard.find('button[type="submit"]').element.disabled).toBe(false)
  })

  it('plans the new year as the successor of the running one', async () => {
    const wizard = mountWizard()
    await toLastStep(wizard)
    await planButton(wizard).trigger('click')
    await flushPromises()

    expect(api.admin.assignSuccessor).toHaveBeenCalledWith(1, { successorId: 2 }, expect.any(String))
    expect(wizard.emitted('finished')).toEqual([[2]])
  })

  it('does not offer that where the running year has a successor already', async () => {
    const wizard = mountWizard({ ...RUNNING, successorId: 9 })
    await toLastStep(wizard)

    expect(planButton(wizard)).toBeUndefined()
  })
})
