// @ts-check
/**
 * ATLAS screenshot-matrix capture for SurveyCheck.
 *
 * Creates one real survey through the JSON API, publishes it, assigns the
 * capture user, gathers real guest responses through the public ballot and
 * leaves one pending suggestion in moderation. Every captured surface is
 * therefore the real server-rendered/client-rendered product surface — no
 * fixture-only mock DOM. The survey is deleted in afterAll; screenshots stay
 * under .cursor/atlas-farm-v3/artifacts/surveycheck/craft/web/.
 *
 * Run from the app directory:
 *   npx playwright test -c e2e/playwright.screenshot-matrix.config.mjs
 */
import { test, expect } from '@playwright/test'
import { existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname(fileURLToPath(import.meta.url))
const MANIFEST = JSON.parse(readFileSync(join(HERE, 'screenshot-matrix.json'), 'utf8'))
const OUT = resolve(HERE, '../../../../.cursor/atlas-farm-v3/artifacts/surveycheck', MANIFEST.outDir)
const APP = '/apps/surveycheck'
const API = `${APP}/api`
const RUN = Date.now().toString(36)

const seed = {
  surveyId: 0,
  participationId: 0,
  shareToken: '',
  shareUrl: '',
  suggestQuestionId: 0,
}
const written = []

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
  const res = await page.request.fetch(API + path, {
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

function must(result, label) {
  expect(result.status, `${label}: ${result.text}`).toBe(200)
  expect(result.json?.success, `${label}: ${result.text}`).not.toBe(false)
  return result.json
}

async function seedSurvey(page, browser) {
  const created = must(await api(page, 'POST', '/surveys', {
    title: `ATLAS matrix ${RUN}`,
    description: 'Temporary visual-matrix fixture. Deleted after capture.',
  }), 'create survey')
  seed.surveyId = created.survey.id

  const questions = must(await api(page, 'PUT', `/surveys/${seed.surveyId}/questions`, {
    questions: [
      {
        title: 'What should we improve first?',
        type: 'text_long',
        required: true,
        help_text: 'One or two concrete sentences are enough.',
        section: 1,
        section_title: 'Feedback',
        payload: { max_len: 500 },
      },
      {
        title: 'How confident are you in the current plan?',
        type: 'rating',
        required: false,
        section: 1,
        section_title: 'Feedback',
        payload: { min: 1, max: 5, min_label: 'Low', max_label: 'High' },
      },
      {
        title: 'Which improvement should we vote on?',
        type: 'suggest_choice',
        required: false,
        section: 2,
        section_title: 'Priorities',
        payload: {
          suggest: {
            who: 'internal',
            max_per_respondent: 3,
            max_len: 120,
            moderation: 'pre',
            vote_mode: 'multi',
            seed_options: ['Better onboarding', 'Clearer ownership'],
            pin_seed: true,
          },
        },
      },
    ],
  }), 'save questions')
  expect(questions.success).toBe(true)

  must(await api(page, 'POST', `/surveys/${seed.surveyId}/publish`), 'publish survey')

  const shown = must(await api(page, 'GET', `/surveys/${seed.surveyId}`), 'show survey')
  const suggest = (shown.survey.questions || []).find((q) => q.type === 'suggest_choice')
  expect(suggest, 'suggest question id').toBeTruthy()
  seed.suggestQuestionId = suggest.id

  must(await api(page, 'POST', `/surveys/${seed.surveyId}/assignments`, {
    targets: [{ type: 'user', id: process.env.E2E_USER || '' }],
  }), 'assign capture user')

  const mine = must(await api(page, 'GET', '/my'), 'my assignments')
  const row = (mine.surveys || []).find((s) => Number(s.survey_id) === Number(seed.surveyId))
  expect(row, 'capture user participation row').toBeTruthy()
  seed.participationId = row.participation_id

  const link = must(await api(page, 'POST', `/surveys/${seed.surveyId}/sharelinks`, { label: 'ATLAS matrix' }), 'create share link')
  seed.shareUrl = link.url
  seed.shareToken = String(link.url).split('/s/')[1]
  expect(seed.shareToken).toMatch(/^[A-Za-z0-9_-]{20,}$/)

  // Five independent guest answers lift results over the product's n≥5 floor.
  for (let i = 1; i <= 5; i++) {
    const ctx = await browser.newContext()
    const guest = await ctx.newPage()
    try {
      const res = await guest.goto(seed.shareUrl)
      expect(res?.status(), `guest ballot ${i}`).toBe(200)
      await guest.locator('textarea[name^="answers["]').first().fill(`Matrix response ${i}: clearer ownership and faster feedback.`)
      const rating = guest.locator('input[type="radio"][value="4"]').first()
      if (await rating.count()) { await rating.check().catch(() => {}) }
      await guest.waitForTimeout(2600) // server-side human time-on-form floor
      await guest.locator('button[type="submit"], input[type="submit"]').first().click()
      await expect(guest.locator('body')).toContainText(/thank|submitted|received|danke/i, { timeout: 15000 })
    } finally {
      await ctx.close()
    }
  }

  // A pending internal suggestion makes the moderation surface populated.
  must(await api(page, 'POST', `/answer/${seed.participationId}/suggest`, {
    question_id: seed.suggestQuestionId,
    text: 'Publish the decision criteria',
  }), 'create pending suggestion')
}

async function cleanup(page) {
  if (seed.surveyId) {
    await api(page, 'DELETE', `/surveys/${seed.surveyId}`)
  }
}

function resolvePath(path) {
  return path
    .replace('{surveyId}', String(seed.surveyId))
    .replace('{participationId}', String(seed.participationId))
    .replace('{shareToken}', seed.shareToken)
}

const READY = {
  surveys: '[data-svc-survey-list] .svc-entity-card, [data-svc-todo-list] .svc-entity-card',
  editor: '[data-svc-editor] #svc-ed-name, [data-svc-editor] .svc-qedit',
  participation: '[data-svc-participation] .svc-stat-tile, [data-svc-links] .svc-entity-card, [data-svc-invites] .svc-entity-card',
  results: '[data-svc-results] .svc-stat-tile, [data-svc-results-list] .svc-q',
  moderation: '[data-svc-moderation] .svc-entity-card, [data-svc-mod-empty]:not([hidden])',
  answer: '[data-svc-answer] form, [data-svc-answer] .svc-ballot',
  settings: '[data-svc-settings] .svc-panel',
  'guest-ballot': '.svc-ballot',
  'guest-not-found': '.svc-guest-card',
}

async function applyTheme(page, theme) {
  await page.evaluate((id) => {
    const body = document.body
    ;['theme--light', 'theme--dark', 'theme--dark-highcontrast', 'theme--light-highcontrast']
      .forEach((c) => body.classList.remove(c))
    ;['data-theme-default', 'data-theme-light', 'data-theme-dark', 'data-theme-dark-highcontrast', 'data-theme-light-highcontrast']
      .forEach((a) => body.removeAttribute(a))
    body.removeAttribute('data-themes')
    if (id === 'dark') {
      body.classList.add('theme--dark')
      body.setAttribute('data-theme-dark', 'true')
      body.setAttribute('data-themes', 'dark')
    } else {
      body.classList.add('theme--light')
      body.setAttribute('data-theme-light', 'true')
      body.setAttribute('data-themes', 'default')
    }
    document.documentElement.style.colorScheme = id === 'dark' ? 'dark' : 'light'
  }, theme)
  await page.waitForTimeout(120)
}

async function paintedFrames(page) {
  await page.evaluate(() => new Promise((res) => {
    const timer = setTimeout(res, 5000)
    requestAnimationFrame(() => requestAnimationFrame(() => { clearTimeout(timer); res() }))
  })).catch(() => {})
}

async function settle(page, surface) {
  const url = APP + resolvePath(surface.path)
  await page.goto(url, { waitUntil: 'domcontentloaded' })
  await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {})
  const ready = READY[surface.id]
  if (ready) {
    await page.waitForSelector(ready, { timeout: 20000 })
  } else {
    await page.waitForSelector('body', { timeout: 10000 })
  }
  await paintedFrames(page)
}

async function shot(page, name, vpHeight) {
  const contentH = await page.evaluate(() => {
    let h = (document.querySelector('#app-content') || document.documentElement).scrollHeight
    for (const sel of ['#content', '.svc-guest', '.svc-ballot']) {
      const el = document.querySelector(sel)
      if (el) {
        h = Math.max(h, Math.ceil(el.getBoundingClientRect().top) + el.scrollHeight)
      }
    }
    return h
  })
  const width = page.viewportSize()?.width || 1280
  const shotH = Math.min(Math.max(contentH + 60, vpHeight), 8192)
  if (shotH !== vpHeight) {
    await page.setViewportSize({ width, height: shotH })
    await paintedFrames(page)
  }
  const file = join(OUT, `${name}.png`)
  await page.screenshot({ path: file, timeout: 60000 })
  const size = existsSync(file) ? statSync(file).size : 0
  expect(size, `${name}.png implausibly small — blank/error frame`).toBeGreaterThan(4096)
  written.push({ id: name, path: `craft/web/${name}.png`, bytes: size })
}

function shotName(surface, state, vp, theme) {
  return `${MANIFEST.prefix}-${surface.id}-${state}-${vp.name}${theme === 'dark' ? '-dark' : ''}`
}

function* matrixCells(theme) {
  for (const surface of MANIFEST.surfaces) {
    for (const state of surface.states) {
      for (const vp of MANIFEST.viewports) {
        if (theme === 'dark' && (!surface.dark || vp.name !== 'desktop' || state !== surface.states[0])) { continue }
        yield { surface, state, vp }
      }
    }
  }
}

test.describe('SurveyCheck screenshot matrix', () => {
  test.describe.configure({ mode: 'serial' })
  test.setTimeout(600000)

  test('captures every declared cell', async ({ page, browser }) => {
    test.skip(!process.env.E2E_USER || !process.env.E2E_PASS, 'E2E_USER/E2E_PASS not configured')
    await login(page)
    await seedSurvey(page, browser)
    mkdirSync(OUT, { recursive: true })

    try {
      const guestCtx = await browser.newContext()
      const guestPage = await guestCtx.newPage()
      try {
        for (const theme of ['light', 'dark']) {
          for (const { surface, state, vp } of matrixCells(theme)) {
            const target = surface.guest ? guestPage : page
            await target.setViewportSize({ width: vp.width, height: vp.height })
            await settle(target, surface)
            await applyTheme(target, theme)
            const name = shotName(surface, state, vp, theme)
            console.log(`[matrix] ${name}.png`)
            await shot(target, name, vp.height)
          }
        }
      } finally {
        await guestCtx.close()
      }
      writeFileSync(join(OUT, '_screenshot-matrix-manifest.json'), JSON.stringify({
        app: 'surveycheck',
        generatedAt: new Date().toISOString(),
        cells: written,
      }, null, 2) + '\n')
    } finally {
      await cleanup(page)
    }
  })
})
