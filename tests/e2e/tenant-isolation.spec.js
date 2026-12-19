// @ts-check
// Tenant isolation: a second authenticated user must not be able to read,
// mutate, or even detect the existence of another user's survey — uniform
// 404 everywhere, never 403-with-information.
import { test, expect } from '@playwright/test'

async function loginAs(page, user, pass) {
  await page.goto('/login')
  await page.waitForSelector('input[name="user"], #user', { timeout: 15000 })
  await page.fill('input[name="user"], #user', user)
  await page.fill('input[name="password"], #password', pass)
  await page.click('button[type="submit"], input[type="submit"]')
  await page.waitForURL(/apps|dashboard/, { timeout: 20000 })
}

async function api(page, method, path, body) {
  const token = await page.evaluate(() => window.OC?.requestToken || '')
  const res = await page.request.fetch('/apps/surveycheck/api' + path, {
    method,
    data: body,
    headers: { requesttoken: token, 'Content-Type': 'application/json', Accept: 'application/json' },
  })
  const text = await res.text()
  let json = null
  try { json = JSON.parse(text) } catch { /* non-JSON */ }
  return { status: res.status(), json, text }
}

test.describe('tenant isolation', () => {
  test('outsider gets uniform 404 on every owner-survey operation', async ({ browser }) => {
    test.setTimeout(120000)
    const ownerCtx = await browser.newContext()
    const owner = await ownerCtx.newPage()
    await loginAs(owner, process.env.E2E_USER || '', process.env.E2E_PASS || '')

    // owner creates + publishes a survey
    const c = await api(owner, 'POST', '/surveys', { title: 'E2E isolation ' + Date.now() })
    expect(c.status).toBe(200)
    const id = c.json.survey.id
    await api(owner, 'PUT', `/surveys/${id}/questions`, {
      questions: [{ title: 'Q', type: 'text_short', required: false, payload: {} }],
    })
    await api(owner, 'POST', `/surveys/${id}/publish`)

    const outsiderCtx = await browser.newContext()
    const outsider = await outsiderCtx.newPage()
    await loginAs(outsider, process.env.E2E_OUTSIDER_USER || '', process.env.E2E_OUTSIDER_PASS || '')

    try {
      // every read surface — uniform 404
      for (const p of [
        `/surveys/${id}`,
        `/surveys/${id}/results`,
        `/surveys/${id}/participation`,
        `/surveys/${id}/sharelinks`,
      ]) {
        const r = await api(outsider, 'GET', p)
        expect(r.status, `GET ${p} must be uniform 404, got ${r.status}: ${r.text}`).toBe(404)
      }

      // every mutation surface — uniform 404 too, and no partial effect
      const mutations = [
        ['PUT', `/surveys/${id}`, { title: 'stolen' }],
        ['DELETE', `/surveys/${id}`, undefined],
        ['POST', `/surveys/${id}/publish`, undefined],
        ['PUT', `/surveys/${id}/questions`, { questions: [{ title: 'x', type: 'text_short', required: false, payload: {} }] }],
        ['POST', `/surveys/${id}/sharelinks`, { label: 'evil' }],
      ]
      for (const [m, p, body] of mutations) {
        const r = await api(outsider, m, p, body)
        expect(r.status, `${m} ${p} must be uniform 404, got ${r.status}: ${r.text}`).toBe(404)
      }

      // participation-scoped surfaces: the answer row IS a credential, so an
      // outsider must not even learn it exists
      const assign = await api(owner, 'POST', `/surveys/${id}/assignments`, {
        targets: [{ type: 'user', id: process.env.E2E_USER }], wave: 'full',
      })
      expect(assign.status).toBe(200)
      const mine = await api(owner, 'GET', '/my')
      const participation = (mine.json.surveys || []).find((x) => x.title.startsWith('E2E isolation'))
      expect(participation, 'owner assignment exists: ' + mine.text).toBeTruthy()
      const pid = participation.participation_id
      for (const [m, p, body] of [
        ['GET', `/answer/${pid}`, undefined],
        ['PUT', `/answer/${pid}/draft`, { answers: {} }],
        ['POST', `/answer/${pid}/submit`, { answers: {}, idem_key: 'outsider' }],
        ['POST', `/answer/${pid}/suggest`, { question_id: 1, text: 'x' }],
        ['POST', `/answer/${pid}/decline`, {}],
      ]) {
        const r = await api(outsider, m, p, body)
        expect(r.status, `${m} ${p} must be uniform 404, got ${r.status}: ${r.text}`).toBe(404)
      }
      const stillPending = await api(owner, 'GET', `/answer/${pid}`)
      expect(stillPending.status, 'outsider attempt left the ballot readable by its owner').toBe(200)
      expect(stillPending.json.answer.status).toBe('pending')

      // the outsider's survey list must not contain the owner's survey
      const list = await api(outsider, 'GET', '/surveys')
      expect(list.status).toBe(200)
      const titles = JSON.stringify(list.json)
      expect(titles).not.toContain('E2E isolation')

      // prove no mutation leaked through: owner's survey is untouched
      const check = await api(owner, 'GET', `/surveys/${id}`)
      expect(check.status).toBe(200)
      expect(check.json.survey.title).toContain('E2E isolation')
      expect(check.json.survey.title).not.toContain('stolen')
    } finally {
      await api(owner, 'DELETE', `/surveys/${id}`)
      await ownerCtx.close()
      await outsiderCtx.close()
    }
  })
})
