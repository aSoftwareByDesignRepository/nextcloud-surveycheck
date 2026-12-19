// @ts-check
// Remaining acceptance proofs, executed against the real instance:
//  - US-040: results update without a manual reload (polling observed)
//  - US-003 AC-2: a moved question keeps an in-flight draft (mapped by id)
//  - US-060 AC-2: a new voting-code batch never invalidates the old one
//  - US-072 AC-2: the preview pipeline renders the theme on guest modes,
//    with the real invitation mail and the real board-report PDF
import { test, expect } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'

async function login(page) {
  await page.goto('/login')
  await page.waitForSelector('input[name="user"], #user', { timeout: 15000 })
  await page.fill('input[name="user"], #user', process.env.E2E_USER || '')
  await page.fill('input[name="password"], #password', process.env.E2E_PASS || '')
  await page.click('button[type="submit"], input[type="submit"]')
  // The session is established at the redirect; waiting for the dashboard's
  // full load event stalls under farm load with several agents on one instance.
  await page.waitForURL(/apps|dashboard/, { timeout: 45000, waitUntil: 'domcontentloaded' })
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

async function publishWithLink(page, title, questions) {
  const created = await api(page, 'POST', '/surveys', { title })
  expect(created.status, 'create survey: ' + created.text).toBe(200)
  const id = created.json.survey.id
  const qs = await api(page, 'PUT', `/surveys/${id}/questions`, { questions })
  expect(qs.status, 'save questions: ' + qs.text).toBe(200)
  expect((await api(page, 'POST', `/surveys/${id}/publish`)).status).toBe(200)
  const link = await api(page, 'POST', `/surveys/${id}/sharelinks`, { label: 'e2e' })
  expect(link.status, 'share link: ' + link.text).toBe(200)
  return { id, token: String(link.json.url).split('/s/')[1] }
}

test.describe('remaining acceptance proofs', () => {
  test('concurrent share-link creation never exceeds the free cap', async ({ page }) => {
    test.setTimeout(120000)
    await login(page)
    // The cap is instance-wide; if a link already exists the probe cannot run.
    const owned = await api(page, 'GET', '/surveys')
    let liveBefore = 0
    for (const s of owned.json.surveys || []) {
      const links = await api(page, 'GET', `/surveys/${s.id}/sharelinks`)
      liveBefore += ((links.json || {}).links || []).filter((l) => !l.revoked).length
    }
    test.skip(liveBefore > 0, 'another live link already occupies the free slot')
    const ids = []
    try {
      for (let i = 0; i < 5; i++) {
        const c = await api(page, 'POST', '/surveys', { title: `E2E cap race ${Date.now()}-${i}` })
        const id = c.json.survey.id
        ids.push(id)
        await api(page, 'PUT', `/surveys/${id}/questions`, {
          questions: [{ title: 'Q', type: 'text_short', required: false, payload: {} }],
        })
        await api(page, 'POST', `/surveys/${id}/publish`)
      }
      const results = await Promise.all(ids.map((id) =>
        api(page, 'POST', `/surveys/${id}/sharelinks`, { label: 'race' })))
      const statuses = results.map((r) => r.status)
      expect(statuses, 'no error may hide a created link').not.toContain(503)
      let live = 0
      for (const id of ids) {
        const links = await api(page, 'GET', `/surveys/${id}/sharelinks`)
        live += ((links.json || {}).links || []).filter((l) => !l.revoked).length
      }
      if (statuses.includes(403)) {
        // unlicensed instance: exactly one may win, never two
        expect(live, 'free cap is one live link: ' + statuses.join(',')).toBe(1)
      } else {
        expect(live, 'licensed instance: all five succeed: ' + statuses.join(',')).toBe(5)
      }
    } finally {
      for (const id of ids) { await api(page, 'DELETE', `/surveys/${id}`) }
    }
  })

  test('unsubscribe confirms before it acts — GET never opts anyone out', async ({ page }) => {
    // Mail scanners fetch every URL in a message; the GET must stay inert.
    // Uniform page for valid and invalid tokens (no unsubscribe oracle).
    await page.goto('/apps/surveycheck/u/AAAAAAAAAAAAAAAAAAAAAAAABBBBBBBBBBBBBBBBBBBBBBBB')
    await expect(page.getByRole('heading', { name: 'Unsubscribe from survey invitations?' })).toBeVisible()
    await expect(page.getByText('You are unsubscribed')).toBeHidden()
    await page.getByRole('button', { name: 'Unsubscribe' }).click()
    await expect(page.getByRole('heading', { name: 'You are unsubscribed' })).toBeVisible({ timeout: 10000 })
  })

  test('US-040 results update without a manual reload', async ({ page, browser }) => {
    test.setTimeout(150000)
    await login(page)
    const fx = await publishWithLink(page, 'E2E live results ' + Date.now(),
      [{ title: 'Live question', type: 'text_short', required: false, payload: {} }])
    try {
      await page.goto('/apps/surveycheck/surveys/' + fx.id + '/results')
      await page.waitForSelector('[data-svc-turnout]')
      const answeredTile = page.locator('.svc-stat-tile', { hasText: 'Answered' })
        .locator('.svc-stat-tile__value')
      await expect(answeredTile).toHaveText('0')

      // A guest submits in a separate context; the owner page is untouched.
      const guestCtx = await browser.newContext()
      const guest = await guestCtx.newPage()
      try {
        await guest.goto('/apps/surveycheck/s/' + fx.token)
        await guest.locator('input[name^="answers["]').first().fill('live answer')
        await guest.waitForTimeout(2600) // server-side human time-on-form floor
        await guest.locator('button[type="submit"]').click()
        await expect(guest.locator('body')).toContainText(/thank|submitted|received/i, { timeout: 15000 })
      } finally {
        await guestCtx.close()
      }
      // The page polls every 30 s; no reload is issued by the test.
      await expect(answeredTile).toHaveText('1', { timeout: 45000 })
    } finally {
      await api(page, 'DELETE', `/surveys/${fx.id}`)
    }
  })

  test('US-003 AC-2 moving a question between sections keeps the in-flight draft', async ({ page }) => {
    test.setTimeout(120000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', { title: 'E2E draft remap ' + Date.now() })
    const id = created.json.survey.id
    try {
      const initial = [
        { title: 'Remap A', type: 'text_short', required: false, section: 1, section_title: 'First', payload: {} },
        { title: 'Remap B', type: 'text_short', required: false, section: 2, section_title: 'Second', payload: {} },
      ]
      expect((await api(page, 'PUT', `/surveys/${id}/questions`, { questions: initial })).status).toBe(200)
      const detail = await api(page, 'GET', `/surveys/${id}`);
      const stored = detail.json.survey.questions || []
      const qa = stored.find((q) => q.title === 'Remap A')
      expect(qa, 'question A persisted: ' + detail.text).toBeTruthy()
      // The editor round-trips full defs WITH ids; do the same so the save is
      // an in-place edit, not a delete-and-recreate.
      const asDefs = stored.map((q) => ({
        id: q.id, type: q.type, title: q.title, required: q.required,
        help_text: q.help_text || null, section: q.section,
        section_title: q.section_title, demographic: q.demographic,
        payload: q.payload || {},
      }))
      expect((await api(page, 'POST', `/surveys/${id}/publish`)).status).toBe(200)
      expect((await api(page, 'POST', `/surveys/${id}/assignments`, {
        targets: [{ type: 'user', id: process.env.E2E_USER }], wave: 'full',
      })).status).toBe(200)
      const mine = await api(page, 'GET', '/my')
      const row = (mine.json.surveys || []).find((x) => x.title.startsWith('E2E draft remap'))
      expect(row, 'assignment visible: ' + mine.text).toBeTruthy()

      await page.goto('/apps/surveycheck/answer/' + row.participation_id)
      const draftInput = page.locator(`input[name="a_${qa.id}"]`)
      await expect(draftInput).toBeVisible({ timeout: 15000 })
      await draftInput.fill('kept across the move')
      await page.getByRole('button', { name: 'Save draft' }).click()
      await expect(page.locator('#svc-toasts').getByText('Draft saved.')).toBeVisible()

      // Author moves A into section 2 (order of sections changes entirely).
      const moved = asDefs.map((d) => ({ ...d, section: 2, section_title: 'Second' }))
      expect((await api(page, 'PUT', `/surveys/${id}/questions`, { questions: moved })).status).toBe(200)

      await page.reload()
      await expect(page.locator(`input[name="a_${qa.id}"]`)).toHaveValue('kept across the move', { timeout: 15000 })
    } finally {
      await api(page, 'DELETE', `/surveys/${id}`)
    }
  })

  test('US-072 AC-2 the preview pipeline themes guest modes and shows the real mail and board report', async ({ page }) => {
    test.setTimeout(180000)
    await login(page)
    const created = await api(page, 'POST', '/surveys', { title: 'E2E preview theme ' + Date.now() })
    expect(created.status, 'create survey: ' + created.text).toBe(200)
    const id = created.json.survey.id
    let themeId = null
    try {
      expect((await api(page, 'PUT', `/surveys/${id}/questions`, {
        questions: [
          { title: 'How is the plan?', type: 'rating', required: false, payload: { min: 1, max: 5 } },
          { title: 'What first?', type: 'single', required: false,
            payload: { options: [{ id: 'o1', text: 'Speed' }, { id: 'o2', text: 'Clarity' }] } },
        ],
      })).status).toBe(200)
      const theme = await api(page, 'POST', '/themes', {
        name: 'E2E preview theme ' + Date.now(),
        tokens: {
          bg: '#0b1220', surface: '#131c30', text: '#f4f7fb', muted: '#b8c4d6',
          primary: '#7ab3ff', on_primary: '#0b1220', border: '#2a3a57',
          accent: '#7ab3ff', danger: '#ff8a8a', danger_text: '#0b1220',
          radius: '10px', font: 'system',
        },
      })
      if (theme.status === 200) {
        themeId = theme.json.id
        expect((await api(page, 'PUT', `/surveys/${id}`, { theme_id: themeId })).status).toBe(200)
      }

      await page.goto('/apps/surveycheck/surveys/' + id + '/edit')
      await page.getByRole('button', { name: 'Preview', exact: true }).click()
      const dlg = page.getByRole('dialog', { name: 'Preview as respondent' })
      await expect(dlg).toBeVisible()

      // Internal mode is in-app chrome: the theme must NOT leak into it (§10.9).
      const frame = dlg.locator('.svc-preview-frame')
      const ballot = dlg.locator('.svc-preview-ballot')
      await expect(frame).toHaveClass(/svc-preview-frame--app/)
      expect(await ballot.evaluate((el) => el.style.getPropertyValue('--svc-primary'))).toBe('')

      // Invited mode is a guest surface: theme applied + real mail preview.
      await dlg.getByRole('radio', { name: 'Invited guest' }).click()
      await expect(frame).toHaveClass(/svc-preview-frame--guest/)
      await expect(ballot).toHaveClass(/svc-preview-ballot--themed/)
      const primary = (await ballot.evaluate((el) =>
        el.style.getPropertyValue('--svc-primary'))).trim().toLowerCase()
      expect(primary, 'guest preview carries a resolved theme').not.toBe('')
      if (themeId !== null) { expect(primary).toBe('#7ab3ff') }

      const mail = dlg.locator('iframe[data-svc-preview-mail]')
      await expect(mail).toBeVisible()
      const mailHtml = await mail.evaluate((el) => el.srcdoc || '')
      expect(mailHtml).toContain('Open survey')
      if (themeId !== null) {
        expect(mailHtml.toLowerCase(), 'mail renders the theme accent').toContain('#7ab3ff')
      }

      // Board report preview: real PDF when licensed, the same gate message otherwise.
      const reportEl = dlg.locator('iframe[data-svc-preview-report], [data-svc-preview-report-unavailable]').first()
      await expect(reportEl).toBeVisible()
      const apiPreview = await api(page, 'GET', `/surveys/${id}/preview?mode=invited`)
      expect(apiPreview.status, 'preview api: ' + apiPreview.text).toBe(200)
      const report = apiPreview.json.preview.report || {}
      if (report.available) {
        expect(Buffer.from(report.pdf_base64, 'base64').subarray(0, 5).toString('latin1')).toBe('%PDF-')
        await expect(reportEl).toHaveAttribute('src', /^blob:/)
      } else {
        expect(report.reason).toBe('license_required')
      }

      const scan = await new AxeBuilder({ page }).include('dialog.svc-dialog')
        .withTags(['wcag2a', 'wcag2aa']).analyze()
      expect(scan.violations, scan.violations.map((v) => v.id + ' ' + v.nodes.map((n) => n.target.join(' ')).join(',')).join('\n')).toEqual([])
    } finally {
      if (themeId !== null) { await api(page, 'DELETE', `/themes/${themeId}`) }
      await api(page, 'DELETE', `/surveys/${id}`)
    }
  })

  test('owner clarity: filters, humanized matrix, honest floor, moderation context', async ({ page, browser }) => {
    test.setTimeout(180000)
    await login(page)
    const stamp = Date.now()
    const live = await api(page, 'POST', '/surveys', { title: 'E2E clarity live ' + stamp })
    const draft = await api(page, 'POST', '/surveys', { title: 'E2E clarity draft ' + stamp })
    expect(live.status, live.text).toBe(200)
    expect(draft.status, draft.text).toBe(200)
    const liveId = live.json.survey.id
    const draftId = draft.json.survey.id
    try {
      expect((await api(page, 'PUT', `/surveys/${liveId}/questions`, {
        questions: [{
          title: 'Which improvement matters most?',
          type: 'suggest_choice', required: false,
          payload: { suggest: { who: 'internal', max_per_respondent: 3, max_len: 120, moderation: 'pre', vote_mode: 'multi', seed_options: ['Faster replies'], pin_seed: true } },
        }],
      })).status).toBe(200)
      expect((await api(page, 'POST', `/surveys/${liveId}/publish`)).status).toBe(200)
      expect((await api(page, 'POST', `/surveys/${liveId}/assignments`, {
        targets: [{ type: 'user', id: process.env.E2E_USER }],
      })).status).toBe(200)

      // UXC-1: one recipe-B pill bar filters the list (archived included).
      await page.goto('/apps/surveycheck/surveys')
      const list = page.locator('[data-svc-survey-list]')
      const draftPill = page.getByRole('button', { name: /^Draft \(/ })
      await expect(draftPill).toBeVisible()
      await expect(list).toContainText('E2E clarity live ' + stamp)
      await draftPill.click()
      await expect(list).not.toContainText('E2E clarity live ' + stamp)
      await expect(list).toContainText('E2E clarity draft ' + stamp)
      // roving tabindex: ArrowRight moves focus to the next pill
      await draftPill.press('ArrowRight')
      expect(await page.evaluate(() => document.activeElement?.className || '')).toContain('svc-filter')
      await page.getByRole('button', { name: /^All \(/ }).click()

      // UXC-2: the participation matrix speaks human, not DB tokens.
      await page.goto('/apps/surveycheck/surveys/' + liveId + '/participation')
      const matrix = page.locator('[data-svc-matrix-table]')
      await expect(matrix).toContainText('Assignment')
      await expect(matrix).toContainText('Full')
      // A second participation (guest via the open link) makes the recipe-B
      // pills meaningful (mixed statuses). On a free instance whose single
      // link slot is taken, the filter proof cannot be set up.
      const link = await api(page, 'POST', `/surveys/${liveId}/sharelinks`, { label: 'clarity' })
      if (link.status === 200) {
        const guestCtx = await browser.newContext()
        const guest = await guestCtx.newPage()
        try {
          await guest.goto('/apps/surveycheck/s/' + String(link.json.url).split('/s/')[1])
          await guest.waitForTimeout(2600) // server-side human time-on-form floor
          await guest.locator('button[type="submit"], input[type="submit"]').first().click()
          await expect(guest.locator('body')).toContainText(/thank|submitted|received|danke/i, { timeout: 15000 })
        } finally {
          await guestCtx.close()
        }
        await page.reload()
        // Recipe-B pills filter the participation matrix too.
        await expect(page.locator('[data-svc-matrix-filters] button.svc-filter').first()).toBeVisible()
        await page.getByRole('button', { name: /^Pending \(/ }).click()
        await expect(page.locator('[data-svc-matrix-table] tbody tr')).toHaveCount(1)
        await page.getByRole('button', { name: /^Answered \(/ }).click()
        await expect(page.locator('[data-svc-matrix-table]')).not.toContainText('Assignment')
      }

      // UXC-3: the pool states the n>=5 floor in plain words, never "protected".
      await page.goto('/apps/surveycheck/surveys/' + liveId + '/results')
      await expect(page.locator('[data-svc-pool]')).toBeVisible()
      await expect(page.locator('[data-svc-votes-floor]')).toBeVisible()
      await expect(page.locator('[data-svc-pool-body]')).not.toContainText('protected')

      // UXC-4b: the editor's destructive action lives in Advanced, not on every card head.
      await page.goto('/apps/surveycheck/surveys/' + liveId + '/edit')
      const qCard = page.locator('[data-svc-editor] .svc-qedit').first()
      await expect(qCard).toBeVisible()
      await expect(qCard.locator('.svc-qedit__head .svc-btn--danger')).toHaveCount(0)
      await qCard.locator('details.svc-qedit__advanced summary').click()
      await qCard.getByRole('button', { name: 'Remove question' }).click()
      const removeDlg = page.getByRole('dialog', { name: 'Remove question?' })
      await expect(removeDlg).toBeVisible()
      await removeDlg.getByRole('button', { name: 'Cancel' }).click()
      await expect(qCard).toBeVisible()

      // UXC-4: a queued suggestion carries its question context.
      const mine = await api(page, 'GET', '/my')
      const row = (mine.json.surveys || []).find((x) => Number(x.survey_id) === Number(liveId))
      expect(row, 'participation row: ' + mine.text).toBeTruthy()
      const detail = await api(page, 'GET', `/surveys/${liveId}`)
      const question = (detail.json.survey.questions || []).find((x) => x.type === 'suggest_choice')
      expect(question, 'suggestion question: ' + detail.text).toBeTruthy()
      expect((await api(page, 'POST', `/answer/${row.participation_id}/suggest`, {
        question_id: question.id, text: 'Clearer ownership',
      })).status).toBe(200)
      await page.goto('/apps/surveycheck/surveys/' + liveId + '/moderation')
      const card = page.locator('[data-svc-mod-queue] .svc-entity-card').first()
      await expect(card).toContainText('Which improvement matters most?')
      await expect(card).toContainText('Suggested')

      // UXC-5: declining is a quiet action, not the loudest button on the page.
      await page.goto('/apps/surveycheck/answer/' + row.participation_id)
      const decline = page.getByRole('button', { name: 'Decline to participate' })
      await expect(decline).toBeVisible()
      await expect(decline).not.toHaveClass(/svc-btn--danger/)
      // ...but it stays confirmed: opening the dialog and cancelling changes nothing.
      await decline.click()
      const confirm = page.getByRole('dialog', { name: 'Decline participation?' })
      await expect(confirm).toBeVisible()
      await confirm.getByRole('button', { name: 'Cancel' }).click()
      await expect(decline).toBeVisible()
    } finally {
      await api(page, 'DELETE', `/surveys/${liveId}`)
      await api(page, 'DELETE', `/surveys/${draftId}`)
    }
  })

  test('settings is one topic per URL: redirect, allowlist and denial card', async ({ page }) => {
    await login(page)
    const index = await page.goto('/apps/surveycheck/settings')
    expect(index?.status()).toBe(200)
    await expect(page).toHaveURL(/\/apps\/surveycheck\/settings\/access$/)
    // A member may open the shell but never gets admin partials.
    await expect(page.getByRole('heading', { name: 'Settings restricted' })).toBeVisible()
    // The slug allowlist is the catalog: anything else never renders.
    const unknown = await page.goto('/apps/surveycheck/settings/not-a-section')
    expect(unknown?.status()).toBe(404)

    await page.goto('/apps/surveycheck/settings/access')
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
        if (!inCoreHeader) appViolations.push(v.id + ' ' + n.target.join(' '))
      }
    }
    expect(appViolations).toEqual([])
  })

  test('US-060 AC-2 a new code batch does not invalidate the old one', async ({ page, browser }) => {
    test.setTimeout(150000)
    await login(page)
    const fx = await publishWithLink(page, 'E2E code batches ' + Date.now(),
      [{ title: 'Code question', type: 'text_short', required: false, payload: {} }])
    try {
      await page.goto('/apps/surveycheck/surveys/' + fx.id + '/participation')
      await page.waitForSelector('[data-svc-codes-mint]')
      const count = page.locator('[data-svc-codes-count]')
      const codesList = page.locator('[data-svc-codes-list]')
      await count.fill('1')
      await page.click('[data-svc-codes-mint]')
      await expect(codesList).not.toHaveValue('')
      const firstBatchCode = (await codesList.inputValue()).split('\n')[0]
      await expect(page.locator('[data-svc-codes-note]')).toBeHidden()

      await count.fill('1')
      await page.click('[data-svc-codes-mint]')
      await expect(page.locator('[data-svc-codes-note]')).toBeVisible()
      await expect(page.locator('[data-svc-codes-note]')).toContainText(/earlier batches stay valid/i)

      // The proof behind the note: the FIRST batch's code still opens a ballot.
      const guestCtx = await browser.newContext()
      const guest = await guestCtx.newPage()
      try {
        await guest.goto('/apps/surveycheck/c/' + fx.token)
        await guest.locator('#svc-code').fill(firstBatchCode)
        await guest.locator('input[name^="answers["]').first().fill('old batch answer')
        await guest.waitForTimeout(2600)
        await guest.getByRole('button', { name: /submit/i }).click()
        // The code from the FIRST batch still casts a ballot after the second mint.
        await expect(guest.locator('body')).toContainText(/thank|submitted|received/i, { timeout: 15000 })
      } finally {
        await guestCtx.close()
      }
    } finally {
      await api(page, 'DELETE', `/surveys/${fx.id}`)
    }
  })
})
