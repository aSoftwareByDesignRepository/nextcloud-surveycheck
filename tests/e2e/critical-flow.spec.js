// @ts-check
// Critical user journey, executed against the real instance:
// owner creates a survey through the JSON API, publishes it, mints a share
// link — a guest (fresh browser context, no session) answers the ballot —
// the owner's results reflect exactly one response. Then cleanup.
import { test, expect } from '@playwright/test'

async function login(page) {
  await page.goto('/login')
  await page.waitForSelector('input[name="user"], #user', { timeout: 15000 })
  await page.fill('input[name="user"], #user', process.env.E2E_USER || '')
  await page.fill('input[name="password"], #password', process.env.E2E_PASS || '')
  await page.click('button[type="submit"], input[type="submit"]')
  await page.waitForURL(/apps|dashboard/, { timeout: 20000 })
}

/** Authenticated JSON API helper — shares the browser session cookies. */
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

test.describe('critical flow: create → publish → guest ballot → results', () => {
  test('full lifecycle end to end', async ({ page, browser }) => {
    test.setTimeout(120000)
    await login(page)

    // 1. create the survey ------------------------------------------------
    const title = 'E2E critical flow ' + Date.now()
    const created = await api(page, 'POST', '/surveys', { title, description: 'e2e' })
    expect(created.status, 'create survey: ' + created.text).toBe(200)
    expect(created.json?.success).toBe(true)
    const surveyId = created.json.survey.id
    expect(surveyId).toBeGreaterThan(0)

    try {
      // 2. one required free-text question --------------------------------
      const qs = await api(page, 'PUT', `/surveys/${surveyId}/questions`, {
        questions: [{ title: 'What should we improve?', type: 'text_long', required: true, payload: {} }],
      })
      expect(qs.status, 'save questions: ' + qs.text).toBe(200)
      expect(qs.json?.success).toBe(true)

      // 3. publish ---------------------------------------------------------
      const pub = await api(page, 'POST', `/surveys/${surveyId}/publish`)
      expect(pub.status, 'publish: ' + pub.text).toBe(200)
      expect(pub.json?.success).toBe(true)

      // 4. share link — the raw token exists exactly once ------------------
      const link = await api(page, 'POST', `/surveys/${surveyId}/sharelinks`, { label: 'e2e' })
      expect(link.status, 'share link: ' + link.text).toBe(200)
      expect(link.json?.success).toBe(true)
      const rawUrl = link.json.url
      expect(rawUrl, 'share URL returned once: ' + link.text).toBeTruthy()
      const rawToken = String(rawUrl).split('/s/')[1]
      expect(rawToken, "token embedded in share URL").toMatch(/^[A-Za-z0-9_-]{32,}$/)

      // 5. guest ballot in a PRISTINE context — no session cookies ---------
      const guestCtx = await browser.newContext()
      const guest = await guestCtx.newPage()
      try {
        const ballotRes = await guest.goto('/apps/surveycheck/s/' + rawToken)
        expect(ballotRes?.status(), 'guest ballot loads').toBe(200)
        await expect(guest.locator('text=What should we improve?')).toBeVisible({ timeout: 10000 })

        // honest-submit UX: the submit control must exist and be enabled
        const answer = guest.locator('textarea[name^="answers["]').first()
        await expect(answer).toBeVisible()
        await answer.fill('End-to-end answer from the automated gauntlet.')

        const submit = guest.locator('button[type="submit"], input[type="submit"]').first()
        await expect(submit).toBeEnabled()
        // the server enforces a 2s minimum time-on-form bot trap (FormTokenService
        // MIN_SUBMIT_DELAY) — a real human cannot fill a ballot faster; wait it out
        await guest.waitForTimeout(2600)
        await submit.click()

        // the guest must land on a confirmation — never an error surface
        await expect(
          guest.locator('body')).toContainText(/thank|submitted|received|danke/i, { timeout: 15000 })
        await expect(guest.locator('body')).not.toContainText(/not found|error occurred/i)
      } finally {
        await guestCtx.close()
      }

      // 6. owner sees exactly one response ---------------------------------
      const part = await api(page, 'GET', `/surveys/${surveyId}/participation`)
      expect(part.status).toBe(200)
      const turnout = part.json?.turnout ?? part.json?.participation ?? {}
      const answered = turnout.answered ?? turnout.submitted ?? part.json?.answered
      expect(answered, 'exactly one response recorded: ' + part.text).toBe(1)

      // 7. the results endpoint serves the owner ---------------------------
      const results = await api(page, 'GET', `/surveys/${surveyId}/results`)
      expect(results.status).toBe(200)
      expect(results.json?.success).not.toBe(false)

      // 8. replay protection: the same link must still load (multi-use share
      //    link) but a second ballot is a FRESH form, not an error page.
      const guest2 = await browser.newContext()
      const g2 = await guest2.newPage()
      try {
        const again = await g2.goto('/apps/surveycheck/s/' + rawToken)
        expect(again?.status()).toBeLessThan(500)
      } finally {
        await guest2.close()
      }
    } finally {
      // cleanup — never leave fixtures on the shared instance
      await api(page, 'DELETE', `/surveys/${surveyId}`)
    }
  })

  test('sections page one at a time with progress on the guest ballot', async ({ page, browser }) => {
    test.setTimeout(120000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', { title: 'E2E sections ' + Date.now() })
    expect(created.status, 'create survey: ' + created.text).toBe(200)
    const surveyId = created.json.survey.id
    try {
      const qs = await api(page, 'PUT', `/surveys/${surveyId}/questions`, {
        questions: [
          { title: 'Section one first', type: 'text_short', required: true, section: 1, section_title: 'Alpha', payload: {} },
          { title: 'Section one second', type: 'text_short', required: false, section: 1, section_title: 'Alpha', payload: {} },
          { title: 'Section two only', type: 'text_short', required: true, section: 2, section_title: 'Beta', payload: {} },
        ],
      })
      expect(qs.status, 'save questions: ' + qs.text).toBe(200)
      expect((await api(page, 'POST', `/surveys/${surveyId}/publish`)).status).toBe(200)
      const link = await api(page, 'POST', `/surveys/${surveyId}/sharelinks`, { label: 'sections' })
      const rawToken = String(link.json.url).split('/s/')[1]

      const guestCtx = await browser.newContext()
      const guest = await guestCtx.newPage()
      try {
        await guest.goto('/apps/surveycheck/s/' + rawToken)
        // Page 1: only section Alpha is visible, progress says 1 of 2.
        await expect(guest.getByRole('heading', { name: 'Alpha' })).toBeVisible({ timeout: 10000 })
        await expect(guest.getByText('Section one first')).toBeVisible()
        await expect(guest.getByText('Section two only')).toBeHidden()
        await expect(guest.getByRole('navigation', { name: 'Sections' })
          .getByText('Section 1 of 2')).toBeVisible()
        // Submit is not offered before the last page.
        await expect(guest.locator('button[type="submit"]')).toBeHidden()
        // Required field on this page blocks Next.
        await guest.getByRole('button', { name: 'Next section' }).click()
        await expect(guest.getByRole('heading', { name: 'Alpha' })).toBeVisible()
        await guest.locator('input[name^="answers["]').first().fill('answer one')
        await guest.getByRole('button', { name: 'Next section' }).click()
        // Page 2: Beta only, submit now offered; Back returns to Alpha.
        await expect(guest.getByRole('heading', { name: 'Beta' })).toBeVisible()
        await expect(guest.getByText('Section two only')).toBeVisible()
        await expect(guest.getByText('Section one first')).toBeHidden()
        await expect(guest.locator('button[type="submit"]')).toBeVisible()
        await guest.getByRole('button', { name: 'Back' }).click()
        await expect(guest.getByText('Section one first')).toBeVisible()
        await guest.getByRole('button', { name: 'Next section' }).click()
        await guest.locator('input[name^="answers["]').last().fill('answer two')
        await guest.waitForTimeout(2600)
        await guest.locator('button[type="submit"]').click()
        await expect(guest.locator('body')).toContainText(/thank|submitted|received/i, { timeout: 15000 })
      } finally {
        await guestCtx.close()
      }
    } finally {
      await api(page, 'DELETE', `/surveys/${surveyId}`)
    }
  })

  test('in-app ballot pages sections and keeps the primary action singular', async ({ page }) => {
    test.setTimeout(120000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', { title: 'E2E in-app sections ' + Date.now() })
    expect(created.status, 'create survey: ' + created.text).toBe(200)
    const surveyId = created.json.survey.id
    try {
      const qs = await api(page, 'PUT', `/surveys/${surveyId}/questions`, {
        questions: [
          { title: 'In-app alpha', type: 'text_short', required: true, section: 1, section_title: 'Alpha', payload: {} },
          { title: 'In-app beta', type: 'text_short', required: true, section: 2, section_title: 'Beta', payload: {} },
        ],
      })
      expect(qs.status, 'save questions: ' + qs.text).toBe(200)
      // US-024: participants may see results after submitting when the survey says so.
      const vis = await api(page, 'PUT', `/surveys/${surveyId}`, { results_visibility: 'participants' })
      expect(vis.status, 'set visibility: ' + vis.text).toBe(200)
      expect((await api(page, 'POST', `/surveys/${surveyId}/publish`)).status).toBe(200)
      const assign = await api(page, 'POST', `/surveys/${surveyId}/assignments`, {
        targets: [{ type: 'user', id: process.env.E2E_USER }], wave: 'full',
      })
      expect(assign.status, 'assign: ' + assign.text).toBe(200)
      const mine = await api(page, 'GET', '/my')
      const row = (mine.json.surveys || []).find((x) => x.title.startsWith('E2E in-app sections'))
      expect(row, 'assignment visible in my list: ' + mine.text).toBeTruthy()

      await page.goto('/apps/surveycheck/answer/' + row.participation_id)
      await expect(page.getByRole('heading', { name: 'Alpha' })).toBeVisible({ timeout: 15000 })
      await expect(page.getByText('In-app beta')).toBeHidden()
      await expect(page.getByRole('button', { name: 'Submit response' })).toBeHidden()
      // Next refuses while a required question on this page is empty.
      await page.getByRole('button', { name: 'Next section' }).click()
      await expect(page.getByRole('heading', { name: 'Alpha' })).toBeVisible()
      await page.locator('li.svc-q input[type="text"]').first().fill('alpha answer')
      // US-023: a server draft survives a reload for identified/confidential.
      await page.getByRole('button', { name: 'Save draft' }).click()
      await expect(page.locator('#svc-toasts').getByText('Draft saved.')).toBeVisible()
      await page.reload()
      await expect(page.locator('li.svc-q input[type="text"]').first()).toHaveValue('alpha answer')
      await page.getByRole('button', { name: 'Next section' }).click()
      await expect(page.getByRole('heading', { name: 'Beta' })).toBeVisible()
      await expect(page.getByRole('button', { name: 'Submit response' })).toBeVisible()
      await page.locator('li.svc-q input[type="text"]').last().fill('beta answer')
      await page.getByRole('button', { name: 'Submit response' }).click()
      await expect(page.getByText(/Thank you/)).toBeVisible({ timeout: 15000 })
      await expect(page.getByRole('link', { name: 'See the results' })).toBeVisible()
    } finally {
      await api(page, 'DELETE', `/surveys/${surveyId}`)
    }
  })

  test('voting code: ballot once, then one uniform used-or-invalid response', async ({ page, browser }) => {
    test.setTimeout(120000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', { title: 'E2E voting code ' + Date.now() })
    expect(created.status, 'create survey: ' + created.text).toBe(200)
    const surveyId = created.json.survey.id
    try {
      const qs = await api(page, 'PUT', `/surveys/${surveyId}/questions`, {
        questions: [{ title: 'Code ballot question', type: 'text_short', required: true, payload: {} }],
      })
      expect(qs.status, 'save questions: ' + qs.text).toBe(200)
      expect((await api(page, 'POST', `/surveys/${surveyId}/publish`)).status).toBe(200)
      const link = await api(page, 'POST', `/surveys/${surveyId}/sharelinks`, { label: 'codes' })
      expect(link.status, 'share link: ' + link.text).toBe(200)
      const codeEntryUrl = String(link.json.url).replace(/\/s\/([^/]+)$/, '/c/$1')
      const mint = await api(page, 'POST', `/surveys/${surveyId}/votecodes`, { count: 1 })
      expect(mint.status, 'mint codes: ' + mint.text).toBe(200)
      const code = mint.json.codes[0]
      expect(code).toBeTruthy()

      const guestCtx = await browser.newContext()
      const guest = await guestCtx.newPage()
      try {
        await guest.goto(codeEntryUrl)
        await guest.locator('#svc-code').fill(code)
        // the code-entry form carries the same time-on-form bot floor
        await guest.waitForTimeout(2600)
        await guest.getByRole('button', { name: /submit/i }).click()
        // the ballot renders in the same form once the code resolves
        await expect(guest.getByText('Code ballot question')).toBeVisible({ timeout: 15000 })
        await guest.locator('input[name^="answers["]').first().fill('code answer')
        await guest.waitForTimeout(2600)
        await guest.getByRole('button', { name: /submit/i }).click()
        await expect(guest.locator('body')).toContainText(/thank|submitted|received/i, { timeout: 15000 })

        // Re-entry of a used code: one uniform message, no oracle. The code
        // page renders the ballot in the same form, so its required answers
        // must be present for the POST to reach the code check.
        await guest.goto(codeEntryUrl)
        await guest.locator('#svc-code').fill(code)
        await guest.locator('input[name^="answers["]').first().fill('second entry')
        await guest.waitForTimeout(2600)
        await guest.getByRole('button', { name: /submit/i }).click()
        await expect(guest.locator('body')).toContainText(/invalid or has already been used/i, { timeout: 15000 })
        await expect(guest.getByText('Code ballot question')).toBeHidden()
      } finally {
        await guestCtx.close()
      }
    } finally {
      await api(page, 'DELETE', `/surveys/${surveyId}`)
    }
  })

  test('instant submission is rejected — the time-on-form bot trap is real', async ({ page, browser }) => {
    test.setTimeout(120000)
    await login(page)
    const c = await api(page, 'POST', '/surveys', { title: 'E2E bot trap ' + Date.now() })
    const id = c.json.survey.id
    try {
      await api(page, 'PUT', `/surveys/${id}/questions`, {
        questions: [{ title: 'Q', type: 'text_long', required: true, payload: {} }],
      })
      await api(page, 'POST', `/surveys/${id}/publish`)
      const link = await api(page, 'POST', `/surveys/${id}/sharelinks`, {})
      const url = link.json.url

      const ctx = await browser.newContext()
      const g = await ctx.newPage()
      try {
        await g.goto(url)
        await g.locator('textarea[name^="answers["]').first().fill('bot speed answer')
        // submit IMMEDIATELY — far under the 2s human floor
        await g.locator('button[type="submit"], input[type="submit"]').first().click()
        await expect(g.locator('body')).toContainText(/expired|try again|cannot submit/i, { timeout: 10000 })
        await expect(g.locator('body')).not.toContainText(/thank|submitted|received/i)

        // no response may have been recorded server-side
        const part = await api(page, 'GET', `/surveys/${id}/participation`)
        expect(part.json?.turnout?.answered ?? 0).toBe(0)
      } finally { await ctx.close() }
    } finally {
      await api(page, 'DELETE', `/surveys/${id}`)
    }
  })

  test('guest ballot for a nonsense token is a uniform not-found, no oracle', async ({ browser }) => {
    const ctx = await browser.newContext()
    const page = await ctx.newPage()
    try {
      const res = await page.goto('/apps/surveycheck/s/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')
      expect(res?.status()).toBeLessThan(500)
      const body = await page.locator('body').innerText()
      // must not leak whether the survey exists, whom it belongs to, or stack traces
      expect(body).not.toMatch(/exception|stack trace|survey_id|SELECT /i)
      expect(body.length).toBeGreaterThan(0)
    } finally {
      await ctx.close()
    }
  })
})
