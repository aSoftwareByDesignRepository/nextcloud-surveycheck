// @ts-check
// SETTINGS-PAGES-STANDARD proof: one topic per URL, chip bar + sidebar from one
// catalog, per-page save scoping, and axe on every section.
//
// Requires an app-admin E2E user (group `surveycheck_appadmin`). Without it the
// test skips instead of failing: the member-facing contract is covered in
// remaining-acs.spec.js.
import { test, expect } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'

async function login(page) {
  await page.goto('/login')
  await page.waitForSelector('input[name="user"], #user', { timeout: 15000 })
  await page.fill('input[name="user"], #user', process.env.E2E_USER || '')
  await page.fill('input[name="password"], #password', process.env.E2E_PASS || '')
  await page.click('button[type="submit"], input[type="submit"]')
  await page.waitForURL(/apps|dashboard/, { timeout: 45000, waitUntil: 'domcontentloaded' })
}

const SECTIONS = [
  ['access', '[data-svc-access-fields]', true],
  ['features', '[data-svc-flag-fields]', true],
  ['retention', '[data-svc-retention-fields]', true],
  ['admins', '[data-svc-admin-fields]', true],
  ['license', '[data-svc-license]', false],
  ['themes', '[data-svc-themes]', false],
  ['surfaces', '[data-svc-surfaces-list]', false],
  ['privacy', '[data-svc-optout-form]', false],
  ['transfer', '#svc-transfer-export-card', false],
  ['support', '#svc-support-us', false],
]

test.describe('settings pages (app admin)', () => {
  test('one topic per URL: chip bar, sidebar, scoped save, axe per section', async ({ page }) => {
    test.setTimeout(300000)
    await login(page)
    await page.goto('/apps/surveycheck/settings/access')
    if (await page.locator('[data-svc-settings-locked]').count()) {
      test.skip(true, 'E2E user is not a SurveyCheck app admin')
    }
    await expect(page.locator('.svc-settings-nav')).toBeVisible()
    // Sidebar sub-list and chip bar come from the same catalog.
    expect(await page.locator('.svc-settings-nav__link').count()).toBe(SECTIONS.length)
    expect(await page.locator('#app-navigation .svc-nav__list').last().locator('a').count())
      .toBeGreaterThanOrEqual(SECTIONS.length)

    const markers = SECTIONS.map(([, marker]) => marker)
    for (const [section, marker, hasSave] of SECTIONS) {
      await page.goto('/apps/surveycheck/settings/' + section)
      await expect(page.locator('.svc-settings-nav__link.is-active'))
        .toHaveAttribute('aria-current', 'page')
      await expect(page.locator('.svc-settings-nav__link.is-active'))
        .toHaveAttribute('href', new RegExp('/settings/' + section + '$'))
      await expect(page.locator(marker)).toBeAttached()
      // The dispatcher renders exactly one topic.
      for (const other of markers) {
        if (other !== marker) { await expect(page.locator(other)).toHaveCount(0) }
      }
      // Save is scoped to the pages that own savable fields.
      await expect(page.locator('[data-svc-page-actions] button')).toHaveCount(hasSave ? 1 : 0)
      // Only the chip bar may scroll sideways.
      const bodyOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      expect(bodyOverflow, section + ' body must not scroll sideways').toBeLessThanOrEqual(1)

      const scan = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
      const appViolations = []
      for (const v of scan.violations) {
        for (const n of v.nodes) {
          const inCoreHeader = await page.evaluate((sel) => {
            try {
              const el = document.querySelector(sel)
              return !!(el && el.closest('#header'))
            } catch { return false }
          }, n.target[0])
          if (!inCoreHeader) appViolations.push(`${section}: ${v.id} ${n.target.join(' ')}`)
        }
      }
      expect(appViolations, appViolations.join('\n')).toEqual([])
    }
  })
})
