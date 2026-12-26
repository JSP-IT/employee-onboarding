// Captures the README screenshots from running instances with demo data (see the README, "Screenshots").
//   npm install --no-save playwright-core
//   node scripts/screenshots.mjs <english base URL> [finnish base URL]
// The demo data is written in the language of APP_LOCALE, so the English and Finnish screenshots come from
// separate instances, seeded the same day so that they show the same plans and dates. With a Finnish URL the script
// also saves a Finnish version of every English screenshot in docs/screenshots/fi/ with the same file name (same
// views, sizes and devices), next to the Finnish README images dashboard-fi.png and employee-mobile-fi.png.
// Uses the locally installed Microsoft Edge (set BROWSER_CHANNEL=chrome for Google Chrome).
// The completion report is saved as report.pdf, the Finnish one in the system's temporary folder (the path is
// printed). report.png and fi/report.png are their first pages, rendered separately at 909 × 1286 pixels, e.g.
//   pdftoppm -png -singlefile -f 1 -l 1 -scale-to-x 909 -scale-to-y 1286 report.pdf report
import { chromium } from 'playwright-core';
import { mkdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [enBase = 'http://localhost:8080', fiBase] = process.argv.slice(2);
const out = fileURLToPath(new URL('../docs/screenshots/', import.meta.url));
await mkdir(`${out}fi/`, { recursive: true });

// The browser UI language decides the format of the date fields, so each language has its own browser.
const browsers = {};
const browserFor = async (language) => (browsers[language] ??= await chromium.launch({
  channel: process.env.BROWSER_CHANNEL ?? 'msedge', args: [language === 'fi' ? '--lang=fi-FI' : '--lang=en-GB'],
}));
const problems = [];
const desktop = { viewport: { width: 1440, height: 900 } };
const phone = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true };

async function session(base, language, email, device = desktop) {
  const browser = await browserFor(language);
  const context = await browser.newContext({ ...device, locale: language === 'fi' ? 'fi-FI' : 'en-GB' });
  const page = await context.newPage();
  const tag = `[${language} ${email}]`;
  page.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') problems.push(`${tag} console ${m.type()}: ${m.text()}`); });
  page.on('pageerror', (e) => problems.push(`${tag} page error: ${e.message}`));
  page.on('response', (r) => { if (r.status() >= 400) problems.push(`${tag} HTTP ${r.status()} ${r.url()}`); });
  await page.goto(`${base}/login`);
  await page.fill('#f-email', email);
  await page.fill('#f-password', 'demo-password');
  await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login')), page.click('form[action$="/login"] button[type=submit]')]);
  // The signed-in user's language decides the page language. On a phone the switch is inside the account menu.
  await Promise.all([page.waitForNavigation(), page.locator(`form[action$="/locale/${language}"] button`).first().evaluate((b) => b.click())]);
  return { context, page, base };
}

async function shot({ page, base }, path, name, options = {}) {
  if (options.height) await page.setViewportSize({ width: 1440, height: options.height });
  await page.goto(`${base}${path}`);
  await page.waitForLoadState('networkidle');
  if (options.scrollTo) await page.locator(options.scrollTo).first().evaluate((e) => window.scrollTo(0, e.getBoundingClientRect().top + window.scrollY - 16));
  await page.screenshot({ path: `${out}${name}`, fullPage: options.fullPage ?? false });
  if (options.height) await page.setViewportSize(desktop.viewport);
  console.log('saved', name);
}

async function planPath({ page, base }, name) {
  await page.goto(`${base}/plans?status=all`);
  const href = await page.locator('table a[href*="/plans/"]', { hasText: name }).first().getAttribute('href');
  return new URL(href).pathname;
}

// The README screenshots of one instance: English in docs/screenshots/, Finnish in docs/screenshots/fi/.
async function readmeShots(base, language) {
  const fi = language === 'fi';
  const dir = fi ? 'fi/' : '';
  const supervisor = await session(base, language, 'supervisor@example.com');
  await shot(supervisor, '/', `${dir}dashboard.png`, { height: 1100 });
  if (fi) await shot(supervisor, '/', 'dashboard-fi.png', { height: 1100 });
  await shot(supervisor, '/plans', `${dir}plans.png`);
  const emma = await planPath(supervisor, fi ? 'Emilia Esimerkki' : 'Emma Example');
  await shot(supervisor, emma, `${dir}plan.png`, { height: 1500 });
  await shot(supervisor, emma, `${dir}plan-tasks.png`, { height: 1100, scrollTo: 'li.task-item-overdue' });
  await shot(supervisor, '/plans/create', `${dir}plan-form.png`, { fullPage: true });
  await shot(supervisor, '/templates', `${dir}templates.png`);
  await supervisor.page.goto(`${base}/templates`);
  const template = await supervisor.page.locator('a[href*="/templates/"]', { hasText: fi ? 'IT-laitteet ja tunnukset' : 'IT equipment and accounts' }).first().getAttribute('href');
  await shot(supervisor, new URL(template).pathname, `${dir}template.png`, { fullPage: true });
  const report = await supervisor.context.request.get(`${base}${emma}/report`);
  if (!report.ok() || report.headers()['content-type'] !== 'application/pdf') problems.push(`[${language}] report: HTTP ${report.status()} ${report.headers()['content-type']}`);
  const reportFile = fi ? join(tmpdir(), 'employee-onboarding-report-fi.pdf') : `${out}report.pdf`;
  await writeFile(reportFile, await report.body());
  console.log('saved', fi ? reportFile : 'report.pdf');

  const admin = await session(base, language, 'admin@example.com');
  await shot(admin, '/admin/users', `${dir}users.png`);

  const employee = await session(base, language, 'employee@example.com', phone);
  await shot(employee, '/', `${dir}employee-mobile.png`, { fullPage: true });
  if (fi) await shot(employee, '/', 'employee-mobile-fi.png', { fullPage: true });
}

await readmeShots(enBase, 'en');
if (fiBase) await readmeShots(fiBase, 'fi');

for (const browser of Object.values(browsers)) await browser.close();
if (problems.length) {
  console.error(problems.join('\n'));
  process.exitCode = 1;
}
