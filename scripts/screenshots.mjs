// Captures actual application screenshots for the Phase 1 audit.
// Runs in CI against a seeded local server; no mockups.
import { chromium } from 'playwright-core';

const base = process.env.APP_URL ?? 'http://127.0.0.1:8000';
const out = process.env.SCREENSHOT_DIR ?? 'docs/screenshots';

const browser = await chromium.launch();
const desktop = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await desktop.newPage();

async function shot(name) {
  await page.waitForTimeout(800);
  await page.screenshot({ path: `${out}/${name}.png`, fullPage: true });
  console.log(`captured ${name}`);
}

// Staff login (seeded owner).
await page.goto(`${base}/login`);
await page.fill('#email', 'owner@dhaka-darbar.test');
await page.fill('#password', 'password');
await page.click('button[type="submit"]');
await page.waitForTimeout(1500);

// POS with an occupied table selected.
await page.goto(`${base}/staff/pos-screen`);
await page.waitForTimeout(1200);
await page.getByRole('button', { name: /T3/ }).first().click();
await shot('pos-desktop');

// Modifier picker (Mutton Kacchi has extras).
const dialog = page.locator('#livewire-error');
if (await dialog.isVisible().catch(() => false)) {
  const frame = page.frameLocator('#livewire-error iframe');
  console.log('LIVEWIRE ERROR DIALOG:', await frame.locator('body').innerText().catch(() => 'unreadable'));
  await page.screenshot({ path: `${out}/livewire-error.png`, fullPage: true });
  throw new Error('Livewire error dialog present after table selection');
}
await page.getByRole('button', { name: /Mutton Kacchi/ }).first().click();
await shot('pos-modifier-picker');
await page.getByRole('button', { name: 'Cancel' }).click();

// Payment screen: open the seeded invoice from Open invoices if present,
// otherwise the paid receipt list + cash panel are visible on POS.
await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
await shot('pos-invoices-cash');

// Kitchen display.
await page.goto(`${base}/staff/kitchen-display`);
await shot('kitchen-display-desktop');

// Receipt and KOT print views (ids from seeded data: invoice 1, ticket 1).
await page.goto(`${base}/print/receipt/1`);
await shot('receipt');
await page.goto(`${base}/print/kot/1`);
await shot('kot');

// Filament admin: menu products and table sessions.
await page.goto(`${base}/admin/login`);
await page.waitForLoadState('networkidle');
console.log(`filament login url: ${page.url()}`);
if (page.url().includes('/login')) {
  await page.locator('input[type="email"]:visible').first().waitFor({ state: 'visible', timeout: 20000 });
  await page.locator('input[type="email"]:visible').first().fill('owner@dhaka-darbar.test');
  await page.locator('input[type="password"]:visible').first().fill('password');
  await page.getByRole('button', { name: /sign in/i }).click();
  await page.waitForTimeout(2000);
}
await page.goto(`${base}/admin/products`);
await shot('filament-menu-admin');
await page.goto(`${base}/admin/table-sessions`);
await shot('filament-table-sessions');

// Mobile views.
const mobile = await browser.newContext({ viewport: { width: 390, height: 844 } });
const mpage = await mobile.newPage();
await mpage.goto(`${base}/login`);
await mpage.fill('#email', 'owner@dhaka-darbar.test');
await mpage.fill('#password', 'password');
await mpage.click('button[type="submit"]');
await mpage.waitForTimeout(1500);
await mpage.goto(`${base}/staff/pos-screen`);
await mpage.waitForTimeout(1200);
await mpage.screenshot({ path: `${out}/pos-mobile.png`, fullPage: true });
console.log('captured pos-mobile');
await mpage.goto(`${base}/staff/kitchen-display`);
await mpage.waitForTimeout(800);
await mpage.screenshot({ path: `${out}/kitchen-display-mobile.png`, fullPage: true });
console.log('captured kitchen-display-mobile');

await browser.close();
