import { test, expect } from '@playwright/test'

const MAILPIT_URL = 'http://localhost:8025'

/**
 * The way an address reaches the application (B-33): somebody creates an
 * account, Keycloak writes to them, and only the link in that mail lets them in.
 *
 * Everything this depends on is configuration of the realm - the mail server,
 * the verification, the language - which no other suite would miss. The
 * registration as a participant is not sent: a pending one would be left behind
 * for the specs that look at the roster.
 */
test('a new account confirms its address before it gets in', async ({ page, request }) => {
  const username = `neu${Date.now()}`
  const email = `${username}@example.org`

  await page.goto('/register')
  await page.getByRole('link', { name: 'Registrieren' }).click()
  await page.locator('#username').fill(username)
  await page.locator('#email').fill(email)
  await page.locator('#firstName').fill('Erika')
  await page.locator('#lastName').fill('Mustermann')
  await page.getByRole('button', { name: 'Registrieren' }).click()

  // Not let in yet
  await expect(page.getByRole('heading', { name: 'E-Mail verifizieren' })).toBeVisible()

  const mail = await mailTo(request, email)
  expect(mail.From.Name).toBe('Tippgemeinschaft')
  expect(mail.Subject).toBe('E-Mail verifizieren')
  expect(mail.Text).toContain('1 Tag gültig')

  await page.goto(mail.Text.match(/http:\/\/localhost:8090\S+/)[0])

  // Only whoever opened the link chooses the password
  await page.locator('#password-new').fill('geheim-123')
  await page.locator('#password-confirm').fill('geheim-123')
  await page.locator('#kc-form-buttons input, #kc-form-buttons button').first().click()

  // The form names the address only if the token calls it verified
  await expect(page.getByRole('heading', { name: 'Anmeldung abschicken' })).toBeVisible()
  await expect(page.getByText(email)).toBeVisible()
})

async function mailTo(request, address) {
  let found = []

  await expect(async () => {
    const answer = await request.get(`${MAILPIT_URL}/api/v1/search`, {
      params: { query: `to:${address}` }
    })
    found = (await answer.json()).messages
    expect(found).toHaveLength(1)
  }).toPass({ timeout: 15000 })

  return (await request.get(`${MAILPIT_URL}/api/v1/message/${found[0].ID}`)).json()
}
