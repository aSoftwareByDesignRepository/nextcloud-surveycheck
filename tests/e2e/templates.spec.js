// @ts-check
// Template gallery end-to-end (US-019 AC-2): every seeded template must
// produce a working instrument, not just a row in a picker. The suggestion
// box template additionally proves the standing-box flow (US-067): internal
// respondent proposes an idea, it lands in the pool, gets voted, and the
// owner sees it in the pool summary with no pending moderation row.
import { test, expect } from '@playwright/test'

async function login(page) {
  await page.goto('/login')
  await page.waitForSelector('input[name="user"], #user', { timeout: 15000 })
  await page.fill('input[name="user"], #user', process.env.E2E_USER || '')
  await page.fill('input[name="password"], #password', process.env.E2E_PASS || '')
  await page.click('button[type="submit"], input[type="submit"]')
  await page.waitForURL(/apps|dashboard/, { timeout: 20000 })
}

async function api(page, method, path, body) {
  const token = await page.evaluate(() => window.OC?.requestToken || '')
  const res = await page.request.fetch('/apps/surveycheck/api' + path, {
    method,
    data: body,
    headers: {
      requesttoken: token,
      'Content-Type': 'application/json',
      Accept: 'application/json',
    },
  })
  const text = await res.text()
  let json = null
  try { json = JSON.parse(text) } catch { /* non-JSON */ }
  return { status: res.status(), json, text }
}

test.describe('template gallery', () => {
  test('every seeded template publishes and renders a guest ballot', async ({ page, browser }) => {
    test.setTimeout(180000)
    await login(page)
    const listed = await api(page, 'GET', '/templates')
    expect(listed.status, listed.text).toBe(200)
    const templates = listed.json.templates || []
    expect(templates.length, 'seeded template count').toBeGreaterThanOrEqual(8)

    for (const tpl of templates) {
      const created = await api(page, 'POST', '/surveys', {
        title: `E2E template ${tpl.key} ` + Date.now(), template_key: tpl.key,
      })
      expect(created.status, `create ${tpl.key}: ${created.text}`).toBe(200)
      const id = created.json.survey.id
      try {
        const detail = await api(page, 'GET', `/surveys/${id}`)
        const qs = (detail.json.survey.questions || [])
        expect(qs.length, `${tpl.key} seeds questions`).toBeGreaterThanOrEqual(1)
        expect((await api(page, 'POST', `/surveys/${id}/publish`)).status,
          `${tpl.key} publishes`).toBe(200)
        const link = await api(page, 'POST', `/surveys/${id}/sharelinks`, { label: 'tpl' })
        expect(link.status, `${tpl.key} link: ${link.text}`).toBe(200)
        const token = String(link.json.url).split('/s/')[1]

        const guestCtx = await browser.newContext()
        const guest = await guestCtx.newPage()
        try {
          const res = await guest.goto('/apps/surveycheck/s/' + token)
          expect(res?.status(), `${tpl.key} guest page`).toBe(200)
          await expect(guest.locator('.svc-q').first()).toBeVisible({ timeout: 10000 })
          await expect(guest.locator('body')).not.toContainText(/not available|error/i)
        } finally {
          await guestCtx.close()
        }
      } finally {
        await api(page, 'DELETE', `/surveys/${id}`)
      }
    }
  })

  test('suggestion box: propose, vote, submit, owner sees the idea', async ({ page }) => {
    test.setTimeout(180000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', {
      title: 'E2E Ideenbox ' + Date.now(), template_key: 'suggestion-box',
    })
    expect(created.status, created.text).toBe(200)
    const id = created.json.survey.id
    try {
      expect((await api(page, 'POST', `/surveys/${id}/publish`)).status).toBe(200)
      expect((await api(page, 'POST', `/surveys/${id}/assignments`, {
        targets: [{ type: 'user', id: process.env.E2E_USER }], wave: 'full',
      })).status).toBe(200)
      const mine = await api(page, 'GET', '/my')
      const row = (mine.json.surveys || []).find((x) => x.title.startsWith('E2E Ideenbox'))
      expect(row, 'assignment visible: ' + mine.text).toBeTruthy()

      await page.goto('/apps/surveycheck/answer/' + row.participation_id)
      await page.waitForSelector('section.svc-suggest', { timeout: 15000 })
      const text = page.locator('input[id^="svc-suggest-text-"]')
      await text.fill('Better coffee in the kitchen')
      await page.getByRole('button', { name: 'Send suggestion' }).click()
      // post-moderation default for internal respondents ⇒ immediately votable
      await expect(page.getByText('Suggestion added. You can now vote on it.')).toBeVisible()
      const vote = page.locator('label.svc-choice', { hasText: 'Better coffee in the kitchen' })
        .locator('input')
      await vote.check()
      await page.getByRole('button', { name: 'Submit response' }).click()
      await expect(page.getByText(/Thank you/)).toBeVisible({ timeout: 15000 })

      const pool = await api(page, 'GET', `/surveys/${id}/pool`)
      expect(pool.status, pool.text).toBe(200)
      const options = ((pool.json.pool || {}).questions || [])
        .flatMap((q) => q.options || [])
        .filter((o) => o.text === 'Better coffee in the kitchen')
      expect(options.length, 'suggestion in the owner pool: ' + pool.text).toBe(1)
      expect(options[0].source).toBe('suggested')
      expect(options[0].status).toBe('approved')

      const queue = await api(page, 'GET', `/surveys/${id}/moderation`)
      expect(((queue.json || {}).queue || []).length, 'post-moderation leaves nothing pending').toBe(0)
    } finally {
      await api(page, 'DELETE', `/surveys/${id}`)
    }
  })
})
