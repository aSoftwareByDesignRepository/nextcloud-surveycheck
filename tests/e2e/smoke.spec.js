// @ts-check
import { test, expect } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'

const GUEST_ROUTES = [
  // Uniform not-found surfaces — no fixture required; the guest shell,
  // typography, and focus states are what axe evaluates here.
  '/apps/surveycheck/s/AAAAAAAAAAAAAAAAAAAAAAAABBBBBBBBBBBBBBBBBBBBBBBB',
  '/apps/surveycheck/u/AAAAAAAAAAAAAAAAAAAAAAAABBBBBBBBBBBBBBBBBBBBBBBB',
]

async function login(page) {
  await page.goto('/login')
  await page.waitForSelector('input[name="user"], #user', { timeout: 15000 })
  await page.fill('input[name="user"], #user', process.env.E2E_USER || '')
  await page.fill('input[name="password"], #password', process.env.E2E_PASS || '')
  await page.click('button[type="submit"], input[type="submit"]')
  await page.waitForURL(/apps|dashboard/, { timeout: 20000 })
}

test.describe('guest surfaces (no auth, no fixtures)', () => {
  for (const route of GUEST_ROUTES) {
    test(`axe + responsive: ${route}`, async ({ page }) => {
      const res = await page.goto(route)
      expect(res?.status()).toBeLessThan(500)
      await page.waitForSelector('body', { timeout: 10000 })
      const scan = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
      expect(scan.violations).toEqual([])
      // Responsive: no horizontal overflow at 375px.
      await page.setViewportSize({ width: 375, height: 800 })
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      expect(overflow).toBeLessThanOrEqual(1)
    })
  }
})

test.describe('authenticated app surface', () => {
  test.skip(!process.env.E2E_USER, 'E2E_USER not configured')
  test('app index renders + axe + keyboard reach', async ({ page }) => {
    await login(page)
    await page.goto('/apps/surveycheck/')
    const app = page.locator('#app-content.svc-app, .svc-app').first()
    await expect(app).toBeVisible({ timeout: 15000 })
    const scan = await new AxeBuilder({ page })
      .withTags(['wcag2a', 'wcag2aa']).analyze()
    expect(scan.violations).toEqual([])
    // Keyboard: tab reaches an interactive element inside the app.
    await page.keyboard.press('Tab')
    let focused = ''
    for (let i = 0; i < 12; i++) {
      focused = await page.evaluate(() => {
        const el = document.activeElement
        return el ? `${el.tagName}.${el.className}` : ''
      })
      if (/^(A|BUTTON|INPUT|SELECT|TEXTAREA)/.test(focused)) break
      await page.keyboard.press('Tab')
    }
    expect(focused).toMatch(/^(A|BUTTON|INPUT|SELECT|TEXTAREA)/)
    // No horizontal scroll at mobile width.
    await page.setViewportSize({ width: 375, height: 800 })
    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect(overflow).toBeLessThanOrEqual(1)
  })
})
