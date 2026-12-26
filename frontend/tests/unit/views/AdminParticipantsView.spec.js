import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({
  default: { admin: { getParticipants: vi.fn(), setParticipantEmail: vi.fn() } }
}))

import AdminParticipantsView from '@/views/AdminParticipantsView.vue'
import api from '@/services/api'
import { useNotificationStore } from '@/stores/notifications'

/** B-33: the administrator enters, changes and removes an address. */
describe('AdminParticipantsView', () => {
  const participant = (participantId, displayName, email) => ({
    participantId,
    displayName,
    email,
    status: 'active',
    isActive: true,
    selfRegistered: false,
    registeredAt: '2026-01-01T00:00:00+00:00'
  })

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    api.admin.setParticipantEmail.mockResolvedValue({ data: { status: 'accepted' } })
    api.admin.getParticipants.mockResolvedValue({
      data: { participants: [participant(7, 'Anna', 'anna@example.org'), participant(8, 'Bernd', null)] }
    })
  })

  const open = async name => {
    const view = mount(AdminParticipantsView)
    await flushPromises()

    const row = () => view.findAll('tbody tr').find(tr => tr.text().includes(name))
    await row().find(`button[aria-label^="E-Mail-Adresse von ${name}"]`).trigger('click')

    return { row, field: () => row().find('input[type="email"]') }
  }

  const messages = () => JSON.stringify(useNotificationStore().$state)

  it('saves the address of the row it was typed into', async () => {
    const { row, field } = await open('Bernd')

    await field().setValue(' bernd@example.org ')
    await row().find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.setParticipantEmail)
      .toHaveBeenCalledExactlyOnceWith(8, { email: 'bernd@example.org' }, expect.any(String))
    expect(messages()).toContain('E-Mail-Adresse von Bernd gespeichert.')
    expect(field().exists()).toBe(false)
  })

  it('takes an emptied field as removing the address', async () => {
    const { row, field } = await open('Anna')
    expect(field().element.value).toBe('anna@example.org')

    await field().setValue('')
    await row().find('form').trigger('submit')
    await flushPromises()

    expect(api.admin.setParticipantEmail)
      .toHaveBeenCalledExactlyOnceWith(7, { email: null }, expect.any(String))
    expect(messages()).toContain('E-Mail-Adresse von Anna gelöscht.')
  })

  it('sends nothing while nothing has changed', async () => {
    const { row } = await open('Anna')

    expect(row().find('form button[type="submit"]').element.disabled).toBe(true)
    await row().find('form').trigger('submit')

    expect(api.admin.setParticipantEmail).not.toHaveBeenCalled()
  })

  it('keeps what was typed when it is refused', async () => {
    api.admin.setParticipantEmail.mockRejectedValue({
      response: { status: 400, data: { message: 'Ungültige E-Mail-Adresse' } }
    })
    const { row, field } = await open('Bernd')

    await field().setValue('bernd@example')
    await row().find('form').trigger('submit')
    await flushPromises()

    expect(field().element.value).toBe('bernd@example')
    expect(messages()).toContain('Ungültige E-Mail-Adresse')
  })
})
