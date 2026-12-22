import { test, expect } from '@playwright/test'
import { enterAdmin, loginAs, navigateTo } from './fixtures'
import { command, previousFreeYear, seedTippYear, token } from './global-setup'

// The API answers in the browser's language, and the refusal below is read
test.use({ locale: 'de-DE' })

/**
 * B-13 and B-29 through the interface: see who owes something, distribute the
 * year, correct the winnings of its one draw, and find the new share - and the
 * reason it is smaller - as the participant.
 *
 * It seeds a year of its own. The one from the global setup is this year or a
 * later one, and a year is only distributed after its last draw.
 */
test('a distribution is booked, and corrected with a reason (B-13, B-29)', async ({ page, browser }) => {
  const adminToken = await token('admin', 'admin123')
  const { tippYearId, drawId } = await seedTippYear(
    command(adminToken),
    await previousFreeYear(adminToken)
  )

  await loginAs(page, 'admin', 'admin123')
  await enterAdmin(page)
  await page.goto(`/admin/tipp-years/${tippYearId}`)

  // 50.00 won, 25.00 each - and nobody has paid the 1.20 for the ticket
  await expect(page.locator('.state.warning')).toContainText('nicht alle Gebühren bezahlt')
  await expect(page.locator('tr', { hasText: 'Test User' })).toContainText('23,80')

  await page.getByRole('checkbox', { name: /Ja, ausschütten/ }).check()
  await page.getByRole('button', { name: 'Ausschüttung buchen' }).click()

  // Distributed, the page offers the correction in place of the booking
  await expect(page.getByRole('heading', { name: 'Ausschüttung korrigieren' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Jahresausschüttung buchen' })).toHaveCount(0)

  // Nothing has changed since, so there is nothing to correct
  await page.getByLabel('Begründung').fill('Nur zur Probe')
  await page.getByRole('button', { name: 'Anteile neu berechnen' }).click()
  await expect(page.getByText('dieselbe Ausschüttung wie bisher')).toBeVisible()

  // The winnings should have been 80.00
  // through the link in the card, which says that this is the way
  await page.getByRole('main').getByRole('link', { name: 'Ziehungen' }).click()
  await page.locator('#tippYear').selectOption(String(tippYearId))
  await page.locator(`#amount-${drawId}`).fill('80')
  await expect(page.getByRole('button', { name: 'Gewinn eintragen' })).toBeDisabled()
  await page.locator(`#reason-${drawId}`).fill('Quote falsch abgelesen')
  await page.getByRole('button', { name: 'Gewinn eintragen' }).click()
  await expect(page.locator('dl.facts dd').filter({ hasText: /^80,00/ })).toBeVisible()

  const participant = await (await browser.newContext()).newPage()
  await loginAs(participant, 'testuser', 'test123')
  await navigateTo(participant, 'Gewinnanteil', '/payout-share')
  // Unasked, the page shows the year running today
  await participant.getByLabel('Tippjahr').selectOption(String(tippYearId))
  await expect(participant.locator('.figure')).toHaveText(/38,80/)
  await expect(participant.locator('.state.warning')).toContainText('von 40,00 € auf 38,80 €')
})
