// @ts-check
// Website-embed contract (US-075/076, MH-28), now that the dev instance can
// hold a license: render mode is a property of an existing share link.
//   - ?embed=1 on an undeclared link is uniform-404
//   - the embed response never emits frame-ancestors * and names the domains
//   - a same-origin host page renders the survey in the iframe and the
//     script resizes it through the validated postMessage channel
//   - a host page whose origin is neither 'self' nor a declared domain is
//     refused by the browser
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
    headers: { requesttoken: token, 'Content-Type': 'application/json', Accept: 'application/json' },
  })
  const text = await res.text()
  let json = null
  try { json = JSON.parse(text) } catch { /* non-JSON */ }
  return { status: res.status(), json, text }
}

test.describe('website embeds', () => {
  test('embed render, resize and domain custody', async ({ page, browser }) => {
    test.setTimeout(150000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', { title: 'E2E embed ' + Date.now() })
    expect(created.status, created.text).toBe(200)
    const id = created.json.survey.id
    try {
      expect((await api(page, 'PUT', `/surveys/${id}/questions`, {
        questions: [
          { title: 'Embedded question', type: 'text_short', required: false, payload: {} },
          { title: 'Second section', type: 'text_short', required: false, section: 2, section_title: 'More', payload: {} },
        ],
      })).status).toBe(200)
      expect((await api(page, 'POST', `/surveys/${id}/publish`)).status).toBe(200)

      // Declared-domain link (requires the license, which the dev instance holds).
      const declared = await api(page, 'POST', `/surveys/${id}/sharelinks`, {
        label: 'embed', allowed_domains: ['example.org'],
      })
      expect(declared.status, 'declared-domain link: ' + declared.text).toBe(200)
      const token = String(declared.json.url).split('/s/')[1]
      // A second link with NO declared domains: embed mode must not exist for it.
      const plain = await api(page, 'POST', `/surveys/${id}/sharelinks`, { label: 'plain' })
      expect(plain.status, plain.text).toBe(200)
      const plainToken = String(plain.json.url).split('/s/')[1]

      // ── HTTP custody ────────────────────────────────────────────────
      const embedUrl = `http://localhost:8081/apps/surveycheck/s/${token}?embed=1`
      const unauth = await browser.newContext()
      try {
        const res = await unauth.request.get(embedUrl)
        expect(res.status()).toBe(200)
        const csp = res.headers()['content-security-policy'] || ''
        expect(csp).toContain("frame-ancestors 'self' https://example.org https://*.example.org")
        expect(csp).not.toContain('frame-ancestors *')
        const refused = await unauth.request.get(`http://localhost:8081/apps/surveycheck/s/${plainToken}?embed=1`)
        expect(refused.status(), 'embed mode on an undeclared link is uniform-404').toBe(404)
      } finally {
        await unauth.close()
      }

      // ── browser render + postMessage resize (same-origin host) ─────
      const hostCtx = await browser.newContext({ viewport: { width: 1100, height: 900 } })
      const host = await hostCtx.newPage()
      try {
        await host.goto('http://localhost:8081/login') // origin: localhost (allowed by 'self')
        await host.evaluate(({ src }) => {
          const sc = document.createElement('script')
          sc.src = '/apps/surveycheck/embed.js'
          sc.setAttribute('data-src', src)
          sc.setAttribute('data-title', 'Embedded survey')
          document.body.appendChild(sc)
        }, { src: `http://localhost:8081/apps/surveycheck/s/${token}` })
        const frameEl = host.locator('iframe[title="Embedded survey"]')
        await expect(frameEl).toBeVisible({ timeout: 15000 })
        const frame = host.frameLocator('iframe[title="Embedded survey"]')
        await expect(frame.getByText('Embedded question')).toBeVisible({ timeout: 15000 })
        // postMessage resize: the script set an explicit height from the guest report.
        await expect.poll(async () => parseInt(await frameEl.evaluate((el) => el.style.height || '0'), 10))
          .toBeGreaterThan(200)
      } finally {
        await hostCtx.close()
      }

      // ── browser deny path: ancestor neither 'self' nor declared ────
      const denyCtx = await browser.newContext({ viewport: { width: 1100, height: 900 } })
      const deny = await denyCtx.newPage()
      try {
        // The framed survey comes from localhost, the ancestor is 127.0.0.1
        // (so 'self' does not match either), and the only declared domain is
        // example.com: the browser must refuse to render the frame.
        const other = await api(page, 'POST', `/surveys/${id}/sharelinks`, {
          label: 'other-domain', allowed_domains: ['example.com'],
        })
        expect(other.status, other.text).toBe(200)
        const otherToken = String(other.json.url).split('/s/')[1]
        await deny.goto('http://127.0.0.1:8081/login')
        await deny.evaluate(({ src }) => {
          const sc = document.createElement('script')
          sc.src = 'http://127.0.0.1:8081/apps/surveycheck/embed.js'
          sc.setAttribute('data-src', src)
          sc.setAttribute('data-title', 'Refused survey')
          document.body.appendChild(sc)
        }, { src: `http://localhost:8081/apps/surveycheck/s/${otherToken}` })
        const deniedFrame = deny.frameLocator('iframe[title="Refused survey"]')
        // The browser refuses to render the document: no ballot question ever appears.
        await expect(deniedFrame.getByText('Embedded question')).toBeHidden({ timeout: 5000 })
      } finally {
        await denyCtx.close()
      }
    } finally {
      await api(page, 'DELETE', `/surveys/${id}`)
    }
  })
})
