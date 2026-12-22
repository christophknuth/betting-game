import { test, expect } from '@playwright/test'
import { enterAdmin, loginAs, navigateTo } from './fixtures'

/**
 * Where things stand on the page.
 *
 * Here and not among the unit tests, because it takes a browser that lays the
 * page out - jsdom reports every box as empty.
 */
test.describe('the admin pages line up', () => {
  test.beforeEach(async ({ page }) => {
    await loginAs(page, 'admin', 'admin123')
    await enterAdmin(page)
  })

  const middle = async locator => {
    const box = await locator.boundingBox()

    return box.y + box.height / 2
  }

  const expectOneLine = async (control, button) => {
    await expect(control).toBeVisible()
    await expect(button).toBeVisible()

    expect(Math.abs(await middle(control) - await middle(button))).toBeLessThanOrEqual(2)
  }

  test('a button stands level with the field it belongs to', async ({ page }) => {
    await navigateTo(page, 'Ziehungen', '/admin/draws')
    await expectOneLine(page.locator('#tippYear'), page.getByRole('button', { name: 'Aktualisieren' }))

    await navigateTo(page, 'Teilnehmer', '/admin/participants')
    await expectOneLine(page.locator('#displayName'), page.getByRole('button', { name: 'Anlegen' }))

    await navigateTo(page, 'Betrieb', '/admin/operations')
    await expectOneLine(page.locator('#commandId'), page.getByRole('button', { name: 'Nachsehen' }))
    await expectOneLine(page.locator('#aggregateId'), page.getByRole('button', { name: 'Anzeigen' }))
  })

  test('the date of a draw is as wide as a date', async ({ page }) => {
    await navigateTo(page, 'Ziehungen', '/admin/draws')

    const date = await page.locator('#new-date').boundingBox()
    const form = await page.locator('form', { has: page.locator('#new-date') }).boundingBox()

    expect(date.width).toBeLessThan(form.width / 3)
    // and still shows all of it
    expect(date.width).toBeGreaterThan(110)
  })
})
