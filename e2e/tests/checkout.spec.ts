// Pays an order of the demo shop through the real popup (QRIS) and the dashboard payment simulator of a CoolPay
// dev or sandbox stack, then checks that the shop shows "Lunas" from its own database, set by a listener of the
// package's PaymentSucceeded event (the signed callback), not by the popup's onSuccess.
//
// Env: COOLPAY_ENV_FILE (KEY=VALUE file with COOLPAY_SECRET_KEY, COOLPAY_DEV_API, COOLPAY_DEV_ORIGIN,
// COOLPAY_DASHBOARD_EMAIL, COOLPAY_DASHBOARD_PASSWORD), SHOP_URL, SCREENSHOT_DIR, and for the artisan capture
// LARAVEL_APP_DIR and PHP_BINARY. The test never prints a secret.

import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

function loadEnv(): Record<string, string> {
  const file = process.env.COOLPAY_ENV_FILE;
  if (!file) throw new Error('Set COOLPAY_ENV_FILE to the merchant env file of the dev stack.');
  const env: Record<string, string> = {};
  for (const line of readFileSync(file, 'utf8').split(/\r?\n/)) {
    const at = line.indexOf('=');
    if (at > 0) env[line.slice(0, at).trim()] = line.slice(at + 1).trim().replace(/^(['"])(.*)\1$/, '$2');
  }
  for (const name of ['COOLPAY_SECRET_KEY', 'COOLPAY_DEV_API', 'COOLPAY_DEV_ORIGIN', 'COOLPAY_DASHBOARD_EMAIL', 'COOLPAY_DASHBOARD_PASSWORD']) {
    if (!env[name]) throw new Error(`${name} missing in COOLPAY_ENV_FILE`);
  }
  // This test pays bills: only with a sandbox key, and never against production.
  if (!/^cp_test_sk_/.test(env.COOLPAY_SECRET_KEY!)) throw new Error('The e2e test only runs with a sandbox key.');
  if (/(^|\.)coolpay\.id$/.test(new URL(env.COOLPAY_DEV_ORIGIN!).hostname) && !/local\./.test(env.COOLPAY_DEV_ORIGIN!)) {
    throw new Error('The e2e test only runs against a local CoolPay stack.');
  }
  return env;
}

const env = loadEnv();
const screenshotDir = process.env.SCREENSHOT_DIR ?? join('test-results', 'screenshots');
mkdirSync(screenshotDir, { recursive: true });
const shot = (page: Page, name: string) => page.screenshot({ path: join(screenshotDir, name), animations: 'disabled' });
const POPUP = 'iframe[title="Pembayaran CoolPay"]';

test('pays a Laravel order with QRIS through the popup and the dashboard simulator', async ({ page, browser, baseURL }) => {
  // 1. The shop: buy the product, then the order page with the "Bayar" button of <x-coolpay::pay-button>.
  await page.goto('/');
  await expect(page.getByRole('link', { name: 'Toko Uji LARAVEL' })).toBeVisible();
  await expect(page.getByText('Rp 75.000')).toBeVisible();
  await page.getByRole('button', { name: 'Beli', exact: true }).click();
  await expect(page).toHaveURL(/\/orders\/LRV-/);
  const orderRef = (await page.locator('#order-ref').textContent())!.trim();
  await expect(page.locator('#order-status')).toHaveText('Belum dibayar');
  const pay = page.getByRole('button', { name: 'Bayar', exact: true });
  await expect(pay).toHaveAttribute('data-coolpay-token', /.+/);
  await expect(page.locator('script[src$="/v1/coolpay.js"]')).toHaveAttribute('src', `${env.COOLPAY_DEV_ORIGIN}/v1/coolpay.js`);
  await shot(page, '01-shop.png');

  // 2. Bayar opens the popup; choose QRIS and copy the QR content ("Salin isi QR", shown for test payments).
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: baseURL! });
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: env.COOLPAY_DEV_ORIGIN! });
  await pay.click();
  const popup = page.frameLocator(POPUP);
  await expect(popup.getByText('Bayar pakai apa?')).toBeVisible({ timeout: 90_000 });
  await expect(popup.getByText(orderRef)).toBeVisible();
  await popup.getByRole('button', { name: /QRIS/ }).first().click();
  await expect(popup.getByRole('img', { name: 'Kode QRIS untuk dipindai' })).toBeVisible();
  const copy = popup.getByRole('button', { name: 'Salin isi QR' });
  await expect(copy).toBeVisible();
  await copy.click();
  const qr = (await page.evaluate(() => navigator.clipboard.readText())).trim();
  // A sandbox QR carries the amount at the end; a real QRIS payload starts with 000201.
  expect(qr.length).toBeGreaterThan(20);
  expect(qr).toMatch(/(^000201|:75000$)/);
  await shot(page, '02-popup-qris.png');

  // 3. A second browser context signed in to the dashboard as this merchant pays the QR in "Simulator pembayaran".
  const dashboard = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: 'id-ID', timezoneId: 'Asia/Jakarta' });
  let reference = '';
  try {
    const signIn = await dashboard.request.post(`${env.COOLPAY_DEV_API}/api/auth/sign-in/email`, {
      headers: { origin: env.COOLPAY_DEV_ORIGIN! },
      data: { email: env.COOLPAY_DASHBOARD_EMAIL, password: env.COOLPAY_DASHBOARD_PASSWORD },
    });
    expect(signIn.status()).toBe(200);

    const admin = await dashboard.newPage();
    await admin.goto(`${env.COOLPAY_DEV_ORIGIN}/dashboard/integration/sandbox`);
    const simulator = admin.getByRole('region', { name: 'Simulator pembayaran' });
    await expect(simulator).toBeVisible({ timeout: 60_000 });
    await simulator.getByPlaceholder('Nomor VA, isi QR, atau kode e-wallet').fill(qr);
    await simulator.getByRole('button', { name: 'Cari', exact: true }).click();
    await expect(simulator.getByText('Rp 75.000')).toBeVisible();
    const found = (await simulator.getByText(/^[A-Z]+-\d+$/).first().textContent())!.trim();
    await simulator.scrollIntoViewIfNeeded();
    await shot(admin, '03-dashboard-simulator.png');
    await simulator.getByRole('button', { name: 'Bayar', exact: true }).click();
    await expect(admin.getByText(`${found} berhasil dibayar`)).toBeVisible();
    reference = found;
  } finally {
    await dashboard.close();
  }

  // 4. The popup picks up the paid status by itself.
  await page.bringToFront();
  await expect(popup.getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 60_000 });
  await expect(popup.getByText(reference)).toBeVisible();
  await shot(page, '04-popup-paid.png');

  // 5. Back to the shop: the button goes to success-url after the popup closes, and "Lunas" comes from the
  // order row that the PaymentSucceeded listener updated.
  await popup.getByRole('button', { name: /^Kembali ke / }).click();
  await expect(page.locator(POPUP)).toHaveCount(0);
  await expect(page.locator('#order-status')).toHaveText('Lunas', { timeout: 60_000 });
  await expect(page.locator('#paid-detail')).toContainText(reference);
  await expect(page.locator('#paid-detail')).toContainText('QRIS');
  await expect(page.getByRole('button', { name: 'Bayar', exact: true })).toHaveCount(0);
  await shot(page, '05-shop-paid.png');

  const status = await (await page.request.get(`/orders/${orderRef}/status`)).json();
  expect(status).toEqual({ merchant_ref: orderRef, status: 'paid', reference, method: 'QRIS' });
});

test('captures php artisan coolpay:check', async ({ page }) => {
  const appDir = process.env.LARAVEL_APP_DIR;
  test.skip(!appDir, 'Set LARAVEL_APP_DIR (and PHP_BINARY) to capture the artisan command.');

  const output = execFileSync(process.env.PHP_BINARY ?? 'php', ['artisan', 'coolpay:check', '--no-ansi'], { cwd: appDir!, encoding: 'utf8' });
  expect(output).toContain('Mode      : sandbox');
  expect(output).toContain('CoolPay is reachable and the key works.');
  expect(output).not.toContain(env.COOLPAY_SECRET_KEY!);
  expect(output).not.toMatch(/cp_(test|live)_(sk|whsec)_/);

  const escape = (text: string) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  await page.setContent(`<!DOCTYPE html><html lang="en"><head><style>
    body { margin: 0; background: #e9ecef; font-family: ui-sans-serif, system-ui, sans-serif; }
    .term { margin: 60px auto; width: 1040px; border-radius: 12px; overflow: hidden; box-shadow: 0 20px 50px rgba(0,0,0,.25); }
    .bar { background: #2b3036; color: #aab2bb; font-size: 13px; padding: 10px 16px; }
    pre { margin: 0; background: #14181d; color: #d7dde4; font: 16px/1.6 ui-monospace, "DejaVu Sans Mono", monospace; padding: 22px 26px 30px; white-space: pre-wrap; }
    .prompt { color: #7ee2a8; }
  </style></head><body><div class="term"><div class="bar">sites/laravel (Toko Uji LARAVEL)</div><pre><span class="prompt">$</span> php artisan coolpay:check
${escape(output.replace(/\s+$/, ''))}
<span class="prompt">$</span> </pre></div></body></html>`);
  await shot(page, '06-artisan-check.png');
});
