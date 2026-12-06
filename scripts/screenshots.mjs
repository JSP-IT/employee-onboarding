// Captures the README screenshots from running instances with demo data (see the README, "Screenshots").
//   npm install --no-save playwright-core
//   node scripts/screenshots.mjs <english base URL> [finnish base URL]
// The demo data is written in the language of APP_LOCALE, so the English and Finnish screenshots come from
// separate instances. Uses the locally installed Microsoft Edge (set BROWSER_CHANNEL=chrome for Google Chrome).
// The completion report is saved as report.pdf; the README image of it is rendered from that file separately.
import { chromium } from 'playwright-core';
import { mkdir, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const [enBase = 'http://localhost:8080', fiBase] = process.argv.slice(2);
const out = fileURLToPath(new URL('../docs/screenshots/', import.meta.url));
await mkdir(out, { recursive: true });

const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL ?? 'msedge', args: ['--lang=en-GB'] });
const problems = [];
const desktop = { viewport: { width: 1440, height: 900 } };
const phone = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true };

async function session(base, language, email, device = desktop) {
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
  // The signed-in user's language decides the page language.
  await Promise.all([page.waitForLoadState('load'), page.locator(`form[action$="/locale/${language}"] button`).first().click()]);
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

const supervisor = await session(enBase, 'en', 'supervisor@example.com');
await shot(supervisor, '/', 'dashboard.png', { height: 1100 });
await shot(supervisor, '/plans', 'plans.png');
const emma = await planPath(supervisor, 'Emma Example');
await shot(supervisor, emma, 'plan.png', { height: 1500 });
await shot(supervisor, emma, 'plan-tasks.png', { height: 1100, scrollTo: 'li.task-item-overdue' });
await shot(supervisor, '/plans/create', 'plan-form.png', { fullPage: true });
await shot(supervisor, '/templates', 'templates.png');
await supervisor.page.goto(`${enBase}/templates`);
const template = await supervisor.page.locator('a[href*="/templates/"]', { hasText: 'IT equipment and accounts' }).first().getAttribute('href');
await shot(supervisor, new URL(template).pathname, 'template.png', { fullPage: true });
const report = await supervisor.context.request.get(`${enBase}${emma}/report`);
if (!report.ok() || report.headers()['content-type'] !== 'application/pdf') problems.push(`report: HTTP ${report.status()} ${report.headers()['content-type']}`);
await writeFile(`${out}report.pdf`, await report.body());
console.log('saved report.pdf');

const admin = await session(enBase, 'en', 'admin@example.com');
await shot(admin, '/admin/users', 'users.png');

const employee = await session(enBase, 'en', 'employee@example.com', phone);
await shot(employee, '/', 'employee-mobile.png', { fullPage: true });

if (fiBase) {
  const fi = await session(fiBase, 'fi', 'supervisor@example.com');
  await shot(fi, '/', 'dashboard-fi.png', { height: 1100 });
  const fiEmployee = await session(fiBase, 'fi', 'employee@example.com', phone);
  await shot(fiEmployee, '/', 'employee-mobile-fi.png', { fullPage: true });
}

await browser.close();
if (problems.length) {
  console.error(problems.join('\n'));
  process.exitCode = 1;
}
