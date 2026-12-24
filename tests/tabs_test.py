#!/usr/bin/env python3
"""Tabs on Licenses > Settings and Setup, and the Licenses menu, on the site from setup-site.sh."""
import html, os, re, requests, subprocess, sys
SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
BASE = SITE + '/wp-admin/edit.php?post_type=cielo_license'
SETTINGS, SETUP = BASE + '&page=cls-settings', BASE + '&page=cls-setup'
POST = SITE + '/wp-admin/admin-post.php'
fails = []
def check(name, ok, detail=''):
    print(('ok   ' if ok else 'FAIL ') + name + ('' if ok else '  ' + str(detail)[:300]))
    if not ok: fails.append(name)
def php(code):
    open('/tmp/cls-tabs.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-tabs.php'], capture_output=True, text=True).stdout.strip()
s = requests.Session()
s.get(SITE + '/wp-login.php')
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'testcookie': '1'})

def active(page): return re.findall(r'class="nav-tab nav-tab-active"[^>]*data-cls-tab="(\w+)"', page)
def panel_of(page, marker):
    """The tabs of the panel that holds a piece of the page, and whether it is hidden."""
    at = page.index(marker)
    return re.findall(r'data-cls-panel="([\w ]+)"( hidden)?', page[:at])[-1]

page = s.get(SETTINGS).text
check('Settings opens on Products, the other tabs are in the page but hidden', active(page) == ['products'] and panel_of(page, 'id="cls-products"') == ('products', '') and panel_of(page, 'id="cls-plans"') == ('plans', ' hidden'), active(page))
where = {'cls-from-github': 'products', 'cls-store-pages': 'store', 'cls-texts': 'store', 'cls-look': 'store', 'cls-reminders': 'emails', 'cls-emails': 'emails', 'cls-allow': 'rules', 'cls-test-domains': 'rules', 'cls-api-url': 'plugins', 'cls-token': 'plugins', 'cls-legacy': 'plugins', 'cls-webhooks': 'webhooks', 'cls-ip': 'advanced', 'cls-cloudflare': 'advanced', 'cls-delete': 'advanced'}
wrong = {i: panel_of(page, 'id="%s"' % i)[0] for i in where if panel_of(page, 'id="%s"' % i)[0] != where[i]}
check('every section is on its tab', not wrong, wrong)
page = s.get(SETTINGS + '&tab=plans').text
check('a tab has its own address', active(page) == ['plans'] and panel_of(page, 'id="cls-plans"') == ('plans', ''), active(page))
check('an unknown tab opens the first one', active(s.get(SETTINGS + '&tab=nope').text) == ['products'])
ids = re.findall(r'\sid="(cls-[\w-]+)"', page)
check('no id is used twice', len(ids) == len(set(ids)), sorted(i for i in set(ids) if ids.count(i) > 1))
page = s.get(SETUP).text
check('Setup has its sections in tabs', active(page) == ['checklist'] and [panel_of(page, 'id="%s"' % i)[0] for i in ('cls-checks', 'cls-key-backup', 'cls-key-change', 'cls-backup', 'cls-restore', 'cls-closing')] == ['checklist', 'key', 'key', 'backups', 'backups', 'closing'])

def form(page, action):
    body = re.search(r'<input type="hidden" name="action" value="%s">(.*?)</form>' % action, page, re.S).group(1)
    out = [('action', action)]
    for tag in re.findall(r'<input([^>]*)>', body):
        a = dict(re.findall(r'([\w-]+)="([^"]*)"', tag))
        if a.get('name') and a.get('type') not in ('submit', 'checkbox', 'radio') or 'checked' in tag:
            out.append((a['name'], html.unescape(a.get('value', ''))))
    for name, inner in re.findall(r'<select[^>]*name=["\']([^"\']+)["\'][^>]*>(.*?)</select>', body, re.S):
        pick = re.search(r'value="([^"]*)"\s+selected', inner) or re.search(r'value="([^"]*)"', inner)
        out.append((name, pick.group(1) if pick else ''))
    for name, inner in re.findall(r'<textarea[^>]*name="([^"]+)"[^>]*>(.*?)</textarea>', body, re.S):
        out.append((name, html.unescape(inner)))
    return out

OPTIONS = "echo wp_json_encode(array_map('get_option', array('cls_products','cls_plans','cls_store_name','cls_account_url','cls_reminders','cls_api_url','cls_ip_header','cls_remove_data','cls_allow_list','cls_test_domains')));"
data = form(s.get(SETTINGS + '&tab=store').text, 'cls_settings')
s.post(POST, data=data)
before = php("update_option('cls_reminders', 'all'); " + OPTIONS)
r = s.post(POST, data=form(s.get(SETTINGS + '&tab=store').text, 'cls_settings'))
check('saving comes back to the same tab', 'tab=store' in r.url and active(r.text) == ['store'] and 'Settings saved' in r.text, r.url)
check('saving one tab changes nothing on the others, reminders included', php(OPTIONS) == before, php(OPTIONS))
r = s.post(POST, data=[(k, 'off' if k == 'reminders' else v) for k, v in form(s.get(SETTINGS + '&tab=emails').text, 'cls_emails')])
check('Renewal reminders are saved on the Emails tab', active(r.text) == ['emails'] and 'Emails saved' in r.text and php("echo get_option('cls_reminders');") == 'off', r.url)
php("update_option('cls_reminders', 'paid');")

# ---- Paste the address, check, save, download ----
def fill(link):
    nonce = re.search(r'name="cls_import_nonce" value="([^"]+)"', s.get(SETTINGS).text).group(1)
    return s.post(POST, data={'action': 'cls_import_product', 'cls_import_nonce': nonce, 'github_link': link}).text
p = s.get(SETTINGS).text
check('the GitHub form shows the pattern of the address and says where its parts are', 'GitHub repo address' in p and 'https://github.com/[owner-username]/[repo-name]' in p and 'address bar' in p)
p = fill('https://github.com/acme/Recipe-Box')
check('a repo without cielo-license.json fills in the ID, name and repo from its name', 'has no cielo-license.json yet' in p and 'value="recipe-box"' in p and 'value="Recipe Box"' in p and 'value="acme/Recipe-Box"' in p and php("echo cls_product('recipe-box') ? 1 : 0;") == '0', re.findall(r'notice-[a-z]+"><p>[^<]*', p))
r = s.post(POST, data=form(p, 'cls_settings'))
check('saving it offers its downloads right there', 'Recipe Box is ready' in r.text and php("echo cls_product('recipe-box')['repo'];") == 'acme/Recipe-Box', r.url)
link = html.unescape(re.search(r'href="([^"]*what=config[^"]*product=recipe-box[^"]*)"', r.text).group(1))
f = s.get(link)
check('and the file is the product\'s cielo-license.json', f.json().get('slug') == 'recipe-box', f.text[:200])
r = s.post(POST, data=form(s.get(SETTINGS).text, 'cls_settings'))
check('an ordinary save does not offer downloads', 'is ready. Next' not in r.text)
p = fill('acme/recipe-box')
check('a product that is here already is not filled with defaults', 'is a product here already' in p and 'Filled in' not in p, re.findall(r'notice-[a-z]+"><p>[^<]*', p))
check('a repo that is not there says so', 'No cielo-license.json found' in fill('acme/nope'))
i = s.get(BASE + '&page=cls-integrate').text
check('Integrate links to the form for a product that is not listed', 'Not in the list?' in i and 'tab=products#cls-from-github' in i)
i = s.get(BASE + '&page=cls-integrate&product=recipe-box').text
check('Integrate: the list, the button and its name are of the same plugin', re.findall(r'data-shown="([^"]*)"', i) == ['recipe-box'] and re.search(r'value="recipe-box"[^>]*selected', i) and re.findall(r'what=config[^"]*product=([\w-]+)', html.unescape(i)) == ['recipe-box'] and 'cielo-license.json for <span class="cls-config-name">Recipe Box</span>' in i, re.findall(r'what=config[^"]*"', i))
php("$p = get_option('cls_products'); unset($p['recipe-box']); update_option('cls_products', $p);")

menu = re.search(r'<li[^>]*id="menu-posts-cielo_license".*?</ul>', page, re.S).group(0)
links = [html.unescape(l) for l in re.findall(r"<li[^>]*><a href='([^']+)'", menu)]
order = [l.split('page=')[-1].split('?')[0] for l in links]
check('the menu starts with the licenses and keeps every page', order == ['edit.php', 'post-new.php', 'cls-sites', 'cls-installs', 'cls-settings', 'cls-library', 'cls-setup', 'cls-integrate', 'cls-nodes', 'cls-audit'] or order[:10] == ['edit.php', 'post-new.php', 'cls-sites', 'cls-installs', 'cls-settings', 'cls-library', 'cls-setup', 'cls-integrate', 'cls-nodes', 'cls-audit'], order)
check('the screens without a menu item still open', s.get(BASE + '&page=cls-customer').status_code == 200 and s.get(BASE + '&page=cls-bulk').status_code == 200)

log = ROOT + '/site/wp-content/debug.log'
errs = [l for l in (open(log).read().splitlines() if os.path.exists(log) else []) if 'cielo-license-server' in l and re.search(r'PHP (Fatal|Parse|Warning|Notice|Deprecated)', l)]
check('no PHP errors', not errs, errs[:3])
print('%d failed' % len(fails)); sys.exit(1 if fails else 0)
