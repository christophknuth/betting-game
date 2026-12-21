import { test, expect } from '@playwright/test'
import { enterAdmin, loginAs, navigateTo, readFixture } from './fixtures'

// The API answers in the browser's language, and the refusal below is read
test.use({ locale: 'de-DE' })

/**
 * B-13 and B-29 through the interface: distribute the seeded year, correct the
 * winnings of its one draw, and see the new share as the participant.
 *
 * It changes the seeded year for good, so it has to run after the specs that
 * read it - which it does, files run in alphabetical order.
 */
test('a distribution is booked, and corrected with a reason (B-13, B-29)', async ({ page, browser }) => {
  const { tippYearId, drawId } = readFixture()

  await loginAs(page, 'admin', 'admin123')
  await enterAdmin(page)
  await page.goto(`/admin/tipp-years/${tippYearId}`)

  await page.getByRole('checkbox', { name: /Ja, ausschütten/ }).check()
  await page.getByRole('button', { name: 'Ausschüttung buchen' }).click()

  // Distributed, the page offers the correction in place of the booking
  await expect(page.getByRole('heading', { name: 'Ausschüttung korrigieren' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Jahresausschüttung buchen' })).toHaveCount(0)

  // Nothing has changed since, so there is nothing to correct
  await page.getByLabel('Begründung').fill('Nur zur Probe')
  await page.getByRole('button', { name: 'Anteile neu berechnen' }).click()
  await expect(page.getByText('dieselbe Ausschüttung wie bisher')).toBeVisible()

  // The winnings were 50.00 - 25.00 each - and should have been 80.00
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
  // Unasked, the page shows the year running today - on a stack seeded before
  // that is an earlier one
  await participant.getByLabel('Tippjahr').selectOption(String(tippYearId))
  await expect(participant.locator('.figure')).toHaveText(/40,00/)
})
