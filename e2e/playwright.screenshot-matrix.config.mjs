// Dedicated config for the opt-in visual matrix capture. It reuses the app's
// env loading, baseURL and shared-instance lock, but runs only the capture spec.
import { defineConfig, devices } from '@playwright/test'
import baseConfig from '../playwright.config.js'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const appRoot = resolve(here, '..')

export default defineConfig({
  ...baseConfig,
  testDir: here,
  testMatch: 'capture-screenshot-matrix.spec.js',
  testIgnore: [],
  timeout: 600000,
  globalSetup: resolve(appRoot, 'tests/e2e/global-setup.mjs'),
  globalTeardown: resolve(appRoot, 'tests/e2e/global-teardown.mjs'),
  projects: [{ name: 'matrix', use: { ...devices['Desktop Chrome'] } }],
})
