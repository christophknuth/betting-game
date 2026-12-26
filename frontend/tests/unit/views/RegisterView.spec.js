import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/services/api', () => ({ default: { getMyRegistration: vi.fn(), register: vi.fn() } }))
vi.mock('@/services/keycloak', () => ({}))

import RegisterView from '@/views/RegisterView.vue'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'

/** B-33: whoever registers is told which address is stored before it is. */
describe('RegisterView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    api.getMyRegistration.mockResolvedValue({ data: { registered: false } })
  })

  const page = async emailVerified => {
    Object.assign(useAuthStore(), { username: 'erika', email: 'erika@example.org', emailVerified })
    const view = mount(RegisterView, { global: { stubs: { RouterLink: true } } })
    await flushPromises()

    return view.text()
  }

  it('names the address that will be stored', async () => {
    expect(await page(true)).toContain('erika@example.org wird für Benachrichtigungen')
  })

  it('announces nothing for an address the API will not take', async () => {
    const text = await page(false)

    expect(text).toContain('Anmeldung abschicken')
    expect(text).not.toContain('E-Mail-Adresse')
  })
})
