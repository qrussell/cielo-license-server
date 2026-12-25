// Takes the documentation's screenshots on the demo sites setup.sh made, into docs/assets/.
//   node bin/screenshots/shoot.mjs              every screenshot
//   node bin/screenshots/shoot.mjs setup plans  only these
// Needs Playwright with Chromium, and Python with Pillow (to write WebP).
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('playwright');
const OUT = join(dirname(fileURLToPath(import.meta.url)), '../../docs/assets');
const SHOP = 'http://shop.example.com', PAT = 'http://pat-plans.example.com';
const ADMIN = SHOP + '/wp-admin/edit.php?post_type=cielo_license';
const page_ = (name, more = '') => ADMIN + '&page=cls-' + name + more;

// Opens one product's card and picks a group of its fields.
const open = async (p, slug, group) => {
  await p.evaluate(slug => {
    for (const d of document.querySelectorAll('#cls-product-cards details')) d.open = d.querySelector('.cls-card-slug')?.textContent === slug;
  }, slug);
  const card = p.locator('#cls-product-cards details[open]').first();
  await card.getByRole('button', { name: group, exact: true }).click();
  await card.evaluate(d => window.scrollTo(0, d.getBoundingClientRect().top + scrollY - 60));
};
// Activates a license from the demo store on the customer's site.
const activate = slug => async p => {
  const key = JSON.parse(readFileSync((process.env.SITE_ROOT || '/tmp/cls-demo') + '/keys.json'))[slug];
  if (!(await p.getByRole('button', { name: 'Deactivate on this site' }).count())) {
    await p.evaluate(() => document.querySelectorAll('.wrap details').forEach(d => { d.open = true; }));
    await p.locator('input[name$="email"]').last().fill('pat@example.com');
    await p.locator('input[name$="key"]').last().fill(key);
    await Promise.all([p.waitForNavigation(), p.getByRole('button', { name: 'Activate', exact: true }).click()]);
  }
  await p.goto(box(slug));
};
const box = slug => PAT + '/wp-admin/options.php?page=' + slug + '-license';

// name: [address, how high the picture may be, what to do first, element to cut out]
const shots = {
  // The store
  'setup': [page_('setup'), 1000],
  'signing-key': [page_('setup', '&tab=key'), 640],
  'backup-restore': [page_('setup', '&tab=backups'), 700],
  'close-or-move': [page_('setup', '&tab=closing'), 900],
  'licenses-list': [ADMIN, 860],
  'license-screen': [async p => { await p.goto(ADMIN); await p.goto(await p.locator('tr:has-text("mia@example.org") a.row-title').first().getAttribute('href')); }, 1500],
  'offline-key': [async p => { await p.goto(ADMIN); await p.goto(await p.locator('tr:has-text("press@example.org") a.row-title').first().getAttribute('href')); }, 0, null, 'tr:has-text("Offline keys")'],
  'sites': [page_('sites'), 860],
  'site-page': [page_('sites', '&site=pat-bakes.example.com'), 1000],
  'installations': [page_('installs'), 1050],
  'trends': [page_('installs'), 0, null, 'figure:has(svg)'],
  'products': [page_('settings'), 760],
  'find-a-setting': [page_('settings'), 640, async p => { await p.fill('#cls-find', 'trial recipe'); await p.waitForTimeout(300); }],
  'add-product': [page_('settings', '#cls-from-github'), 900, async p => {
    await p.fill('input[name="link"], input[placeholder*="github.com"]', 'https://github.com/example/time-sheets');
    await Promise.all([p.waitForNavigation(), p.getByRole('button', { name: 'Fill in from GitHub' }).click()]);
  }],
  'product-card': [page_('settings'), 1100, async p => open(p, 'recipe-box', 'Sites without a license')],
  'product-page-card': [page_('settings'), 760, async p => open(p, 'task-board', 'Product page')],
  'plans': [page_('settings', '&tab=plans'), 1000],
  'emails': [page_('settings', '&tab=emails'), 900],
  'site-rules': [page_('settings', '&tab=rules'), 800],
  'webhooks': [page_('settings', '&tab=webhooks'), 760],
  'library': [page_('library'), 900],
  'integrate': [page_('integrate', '&product=recipe-box'), 1000],
  'nodes': [page_('nodes'), 900],
  'audit-log': [page_('audit'), 560],
  // What customers see
  'free-license-form': [SHOP + '/sign-up/task-board/', 1000, null, null, 'guest'],
  'product-page': [SHOP + '/task-board/', 1250, null, null, 'guest'],
  'my-licenses': [SHOP + '/my-licenses/', 1300, null, null, 'pat'],
  'my-licenses-sign-in': [SHOP + '/my-licenses/', 800, null, null, 'guest'],
  // In the plugin
  'plugins-row': [PAT + '/wp-admin/plugins.php', 420, null, null, 'site'],
  'update-found': [PAT + '/wp-admin/plugins.php', 420, async p => { await Promise.all([p.waitForNavigation(), p.locator('tr[data-slug="task-board"], tr:has-text("Task Board")').first().getByText('Check for updates').click()]); }, null, 'site'],
  'license-box': [box('task-board'), 0, null, '#wpbody-content .wrap .card', 'site'],
  'license-box-plans': [box('recipe-box'), 0, async p => { // The plans come with the store's first answer.
    await p.goto(PAT + '/wp-admin/plugins.php');
    await Promise.all([p.waitForNavigation(), p.locator('tr:has-text("Recipe Box")').first().getByText('Check for updates').click()]);
    await p.goto(box('recipe-box'));
  }, '#wpbody-content .wrap .card', 'site'],
  // These two activate a license, so they come last; run setup.sh again to go back.
  'license-box-active': [box('task-board'), 0, activate('task-board'), '#wpbody-content .wrap .card', 'site'],
  'license-box-licensed': [box('recipe-box'), 0, activate('recipe-box'), '#wpbody-content .wrap .card', 'site'],
};

const only = process.argv.slice(2);
const tmp = mkdtempSync(join(tmpdir(), 'cls-shots-'));
mkdirSync(OUT, { recursive: true });
const browser = await chromium.launch({ args: ['--no-proxy-server'] });
const contexts = {};
async function as(who) {
  if (!contexts[who]) {
    const c = contexts[who] = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2, colorScheme: 'light', reducedMotion: 'reduce' });
    if (who !== 'guest') {
      const [login, pass, site] = { shop: ['admin', 'admin-pass-123', SHOP], pat: ['pat', 'pat-pass-123', SHOP], site: ['admin', 'admin-pass-123', PAT] }[who];
      const p = await c.newPage();
      await p.goto(site + '/wp-login.php'); await p.fill('#user_login', login); await p.fill('#user_pass', pass);
      await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]); await p.close();
    }
  }
  return contexts[who].newPage();
}
let failed = 0;
for (const [name, [address, height, before, cut, who = 'shop']] of Object.entries(shots)) {
  if (only.length && !only.includes(name)) continue;
  try {
    const p = await as(who);
    p.setDefaultTimeout(15000);
    if (typeof address === 'string') await p.goto(address); else await address(p);
    if (p.url().includes('wp-login.php')) throw new Error('signed out: do not run this twice at the same time');
    // Only what belongs to the page: other plugins' notices, the admin bar of customer pages.
    await p.addStyleTag({ content: '.woocommerce-layout__header,.woocommerce-message,#wpfooter,.notice:has(a[href*="woocommerce"]),body:not(.wp-admin) #wpadminbar{display:none!important}*{caret-color:transparent!important}' });
    if (before) await before(p);
    const png = join(tmp, name + '.png');
    if (cut) {
      const b = await p.locator(cut).first().boundingBox(), pad = cut.endsWith('.card') ? 16 : 0;
      await p.setViewportSize({ width: 1280, height: Math.ceil(b.y + b.height + pad + 40) });
      const x = Math.max(0, b.x - pad), y = Math.max(0, b.y - pad);
      await p.screenshot({ path: png, fullPage: true, clip: { x, y, width: Math.min(1280 - x, b.width + 2 * pad), height: b.height + 2 * pad } });
    }
    else { await p.setViewportSize({ width: 1280, height: height }); await p.waitForTimeout(250); await p.screenshot({ path: png }); }
    execFileSync('python3', ['-c', 'import sys; from PIL import Image; Image.open(sys.argv[1]).convert("RGB").save(sys.argv[2], quality=80, method=6)', png, join(OUT, name + '.webp')]);
    console.log('ok ', name); await p.close();
  } catch (e) { failed++; console.log('BAD', name, String(e).split('\n')[0]); }
}
await browser.close();
process.exit(failed ? 1 : 0);
