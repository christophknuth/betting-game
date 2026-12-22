import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('vue-router', async original => ({ ...await original(), useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/services/api', () => ({
  default: { admin: { getTippYears: vi.fn(), getParticipants: vi.fn(), createTippYear: vi.fn() } }
}))

import AdminTippYearsView from '@/views/AdminTippYearsView.vue'
import api from '@/services/api'

/**
 * B-11 in the wizard: "there are no participants yet" is a statement about the
 * syndicate, and only the API's answer makes it true. A list that failed to
 * load, or was still loading, used to be reported the same way.
 */
describe('AdminTippYearsView, the participants in the wizard', () => {
  const NONE_YET = 'Es gibt noch keine Teilnehmer'
  const ANNA = { participantId: 7, displayName: 'Anna', status: 'active' }

  const button = (view, text) => view.findAll('button').find(b => b.text() === text)

  const openAtParticipants = async () => {
    const view = mount(AdminTippYearsView, { global: { stubs: { RouterLink: RouterLinkStub } } })
    await flushPromises()
    await button(view, 'Neues Tippjahr').trigger('click')
    await view.find('.wizard form').trigger('submit')
    await flushPromises()
    await button(view, 'Später festlegen').trigger('click')

    return view
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    api.admin.getTippYears.mockResolvedValue({ data: { tippYears: [] } })
    api.admin.createTippYear.mockResolvedValue({ data: { commandId: 'c-1', resourceId: 2 } })
  })

  it('says so where there really are none', async () => {
    api.admin.getParticipants.mockResolvedValue({ data: { participants: [] } })
    const view = await openAtParticipants()

    expect(view.find('.wizard').text()).toContain(NONE_YET)
  })

  it('reports a list that could not be loaded, and loads it again', async () => {
    api.admin.getParticipants.mockRejectedValueOnce({
      response: { status: 500, data: { message: 'Interner Serverfehler' } }
    })
    const view = await openAtParticipants()
    const wizard = view.find('.wizard')

    expect(wizard.text()).not.toContain(NONE_YET)
    expect(wizard.find('.state.error').text()).toContain('Die Teilnehmer konnten nicht geladen werden')

    api.admin.getParticipants.mockResolvedValue({ data: { participants: [ANNA] } })
    await button(view, 'Erneut laden').trigger('click')
    await flushPromises()

    expect(wizard.find('.state.error').exists()).toBe(false)
    expect(wizard.find('.person').text()).toContain('Anna')
  })

  it('claims nothing while the list is still loading', async () => {
    api.admin.getParticipants.mockReturnValue(new Promise(() => {}))
    const view = await openAtParticipants()

    expect(view.find('.wizard').text()).not.toContain(NONE_YET)
    expect(view.find('.wizard .state.loading').exists()).toBe(true)
  })
})
