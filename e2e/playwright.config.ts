import { defineConfig, devices } from '@playwright/test';

/**
 * Live end-to-end test of a Laravel shop with this package installed (see README, "Pengujian"), against a CoolPay
 * dev or sandbox stack. The shop must already run at SHOP_URL (default http://localhost:8084).
 */
export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 240_000,
  expect: { timeout: 30_000 },
  reporter: [['list']],
  outputDir: 'test-results/output',
  use: {
    ...devices['Desktop Chrome'],
    baseURL: process.env.SHOP_URL ?? 'http://localhost:8084',
    viewport: { width: 1280, height: 800 },
    locale: 'id-ID',
    timezoneId: 'Asia/Jakarta',
    headless: true,
    actionTimeout: 30_000,
    navigationTimeout: 60_000,
    trace: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});
