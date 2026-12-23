"""Cielo License Server sites: Licenses > Sites (list, filters, CSV), a site's page,
blocking a site, plugins that say they were turned off or removed, and moving a
license off a multisite network. Run after setup-site.sh, like api_test.py."""
import csv, io, json, os, re, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
LIST = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-sites'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-sites.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-sites.php'], capture_output=True, text=True).stdout.strip()
def session(login, password):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))
def post(action, **data):
    return admin.post(ADMIN_POST, data=dict({'action': action, 'cls_nonce': nonce_for('admin', admin, action)}, **data), allow_redirects=False)
def call(action, domain, plugin='siteful', **more):
    return requests.post(API + action, json=dict({'plugin': plugin, 'domain': domain, 'version': '1.0.0'}, **more)).json()
def clear_limits():
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%cls_rl%'\"); wp_cache_flush();")
def license(email, sites=1, **more):
    extra = ''.join(", '%s' => '%s'" % kv for kv in more.items())
    return php("$id = cls_create_license(array('plugin' => 'siteful', 'email' => '%s', 'max_domains' => %d%s)); echo cls_license($id)['key'];" % (email, sites, extra))
def listed(**f):
    """The sites the list shows with these filters."""
    page = admin.get(LIST, params=f).text
    return re.findall(r'<strong><a href="[^"]*[?&](?:amp;|#038;)?site=([^"&]+)">', page)
def report(theme, wp, php_version):
    e = {'server': 'nginx/1.25', 'db': '10.6.12-MariaDB', 'multisite': False, 'locale': 'en_US', 'php_memory': '256M', 'wp_memory': '40M',
         'theme': {'name': theme, 'version': '1.0'}, 'parent_theme': {'name': '', 'version': ''}, 'plugins': {'forms/forms.php': '5.1'}}
    return {'level': 'full', 'wp': wp, 'php': php_version, 'active': True, 'licensed': False, 'env': e}
def install(domain, plugin='siteful'):
    return json.loads(php("global $wpdb; echo wp_json_encode($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . CLS_Product_Terms::table() . ' WHERE plugin = %%s AND domain = %%s', '%s', '%s'), ARRAY_A));" % (plugin, domain)) or 'null')

admin = session('admin', 'admin-pass-123')
php("""$p = get_option('cls_products');
foreach (array('siteful', 'sitely') as $s) { $p[$s] = array('name' => ucfirst($s), 'free_from' => '2020-01-01', 'unlicensed' => 'update', 'updates_from' => 'github', 'repo' => 'acme/' . $s);
set_transient('cls_release_' . md5('acme/' . $s), array('version' => '2.0.0', 'zip' => 'https://github.com/acme/x/releases/download/v2/x.zip', 'sha256' => str_repeat('a', 64)), 3600); }
update_option('cls_products', $p); delete_option('cls_blocked');""")

# ---- The list ----
E = 'sites@example.com'
key = license(E, 5)
call('activate', 'withkey.example.net', license_key=key, email=E)
call('update', 'withkey.example.net', license_key=key, email=E, version='1.4.0', report=report('Paper', '6.9.1', '8.3.4'))
call('update', 'withkey.example.net', 'sitely', version='3.0.0', report=report('Paper', '6.9.1', '8.3.4'))
call('update', 'nokey.example.net', version='1.5.0', report=report('Granite', '6.8', '8.30.1'))
call('update', 'dev.test', version='1.5.0')
i = install('withkey.example.net')
check('a check keeps the version, server address and license of each product on a site', i and i['version'] == '1.4.0' and i['host'] == 'localhost' and int(i['license_id']) > 0 and i['kind'] == '' and i['state'] == '', i)
check('a site without a license, and a test site, are told apart', int(install('nokey.example.net')['license_id']) == 0 and install('dev.test')['kind'] == 'test')
page = admin.get(LIST + '&product=siteful').text
check('the list shows one row per site with its setup and products', listed(product='siteful').count('withkey.example.net') == 1 and 'Siteful 1.4.0' in page and 'Sitely 3.0.0' in page and 'Paper 1.0' in page and '1 of 2' in page)
S = {'product': 'siteful'}
check('filter: product', set(listed(product='sitely')) == {'withkey.example.net'}, listed(product='sitely'))
check('filter: version', set(listed(version='1.5.0', **S)) == {'nokey.example.net', 'dev.test'})
check('filter: WordPress and PHP versions match whole parts', listed(wp='6.9', **S) == ['withkey.example.net'] and listed(php='8.3', **S) == ['withkey.example.net'] and listed(wp='6.9.1', php='8.3', **S) == ['withkey.example.net'])
check('filter: theme', listed(theme='gran', **S) == ['nokey.example.net'])
check('filter: with and without a license', listed(licensed='yes', **S) == ['withkey.example.net'] and set(listed(licensed='no', **S)) == {'nokey.example.net', 'dev.test'})
check('filter: kind', set(listed(kind='real', **S)) == {'withkey.example.net', 'nokey.example.net'} and listed(kind='test', **S) == ['dev.test'])
check('search: a domain, an address, a license key', listed(s='nokey.ex') == ['nokey.example.net'] and listed(s='https://www.nokey.example.net/shop') == ['nokey.example.net'] and listed(s=key) == ['withkey.example.net'])
php("global $wpdb; $wpdb->update(CLS_Product_Terms::table(), array('last_seen' => time() - 10 * DAY_IN_SECONDS), array('plugin' => 'siteful', 'domain' => 'nokey.example.net'));")
check('filter: checked in lately', 'nokey.example.net' not in listed(active='7', **S) and 'nokey.example.net' in listed(active='30', **S))
check('no match says so', 'No site matches' in admin.get(LIST + '&s=nothing-here').text)
check('quotes in a filter are harmless', listed(s="x' OR '1'='1") == [] and listed(theme="' OR 1=1 -- ") == [])

# ---- CSV ----
n = nonce_for('admin', admin, 'cls_sites_csv')
r = admin.get(ADMIN_POST, params={'action': 'cls_sites_csv', 'cls_nonce': n, 'product': 'siteful'})
rows = list(csv.DictReader(io.StringIO(r.text)))
paid = next((x for x in rows if x['site'] == 'withkey.example.net' and x['product'] == 'siteful'), {})
check('CSV: one row per site and product, without license keys', r.headers['content-type'].startswith('text/csv') and paid.get('version') == '1.4.0' and paid.get('licensed') == 'yes' and paid.get('php') == '8.3.4' and len([x for x in rows if x['site'] == 'withkey.example.net']) == 2 and key not in r.text, r.text[:400])
call('update', 'formula.example.net', version='=1+1')
r = admin.get(ADMIN_POST, params={'action': 'cls_sites_csv', 'cls_nonce': n, 's': 'formula'})
check('CSV: a cell never starts a formula', ',=1+1' not in r.text and 'formula.example.net' in r.text, r.text)

# ---- One site ----
page = admin.get(LIST + '&site=withkey.example.net').text
check('a site\'s page: every product with its license, plan and check', 'Siteful' in page and 'Sitely' in page and key[-4:] in page and key not in page and 'Active' in page and 'No license' in page)
setup = re.search(r'<textarea id="cls-setup-text"[^>]*>(.*?)</textarea>', page, re.S)
setup = setup.group(1) if setup else ''
check('a site\'s page: its setup as text to copy', 'WordPress: 6.9.1' in setup and 'Theme: Paper 1.0' in setup and '- siteful 1.4.0' in setup and '- forms/forms.php 5.1' in setup and 'Copy setup' in page, setup)
check('a site that never checked in says so', 'has not checked in' in admin.get(LIST + '&site=unknown.example.net').text)
page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license').text
check('the license list links to the site', 'site=withkey.example.net' in page)
php("wp_insert_user(array('user_login' => 'patsy', 'user_email' => 'patsy@example.test', 'user_pass' => 'patsy-pass-123', 'role' => 'subscriber'));")
pat = session('patsy', 'patsy-pass-123')
r = pat.get(LIST)
check('only administrators see it', r.status_code == 403 and 'withkey.example.net' not in r.text, r.status_code)

# ---- Ended licenses ----
old = license('ended@example.com', 1)
call('activate', 'ended.example.net', license_key=old, email='ended@example.com')
php("$id = cls_find_license('%s'); update_post_meta($id, '_license_expires', '2020-01-01');" % old)
r = call('update', 'ended.example.net', license_key=old, email='ended@example.com', version='1.6.0')
i = install('ended.example.net')
check('a site with an ended license stays known, with its new version', r['status'] == 'expired' and i['version'] == '1.6.0' and int(i['license_id']) > 0 and 'Ended' in admin.get(LIST + '&site=ended.example.net').text, (r, i))
check('and counts as without a license', 'ended.example.net' in listed(licensed='no', **S), listed(licensed='no', **S))

# ---- Turned off and removed ----
def counted():
    return json.loads(php("$s = cls_install_stats(); echo wp_json_encode($s['siteful']['d30']);"))
before = counted()
check('a plugin says it was turned off', call('event', 'withkey.example.net', event='deactivated') == {'status': 'ok'} and install('withkey.example.net')['state'] == 'deactivated')
check('it is no longer counted, and the license keeps the site', counted() == before - 1 and php("echo in_array('withkey.example.net', cls_license(cls_find_license('%s'))['domains'], true) ? 'yes' : 'no';" % key) == 'yes', (before, counted()))
check('the list says so and finds it', listed(kind='off', **S) == ['withkey.example.net'] and 'Turned off' in admin.get(LIST + '&site=withkey.example.net').text)
call('update', 'withkey.example.net', license_key=key, email=E, version='1.4.0')
check('its next check turns it on again', install('withkey.example.net')['state'] == '' and counted() == before)
call('event', 'nokey.example.net', event='removed')
check('a removed plugin is told apart', install('nokey.example.net')['state'] == 'removed' and 'Removed' in admin.get(LIST + '&site=nokey.example.net').text)
check('an unknown site or event adds nothing', call('event', 'never.example.net', event='removed')['status'] == 'ok' and install('never.example.net') is None and call('event', 'withkey.example.net', event='hacked')['status'] == 'invalid')

# ---- Blocking ----
clear_limits()
r = post('cls_sites_block', site='withkey.example.net', note='Shared key')
page = admin.get(LIST + '&site=withkey.example.net').text
check('a site is blocked from its page, with a note', r.status_code == 302 and 'Blocked since' in page and 'Shared key' in page and 'Unblock this site' in page)
r = call('update', 'withkey.example.net', license_key=key, email=E)
check('blocked: its license is refused and no update is offered', r['status'] == 'site_blocked' and not r['package'] and not r['new_version'] and r.get('signature'), r)
r = call('update', 'withkey.example.net')
check('blocked: nor without a license', r['status'] == 'no_license' and not r['package'] and not r['new_version'], r)
r = call('activate', 'withkey.example.net', license_key=key, email=E)
c = call('claim', 'withkey.example.net', email='new@example.com')
check('blocked: no activation and no free license', r['status'] == 'site_blocked' and c['status'] == 'site_blocked', (r, c))
check('blocked: another site with the same key works', call('activate', 'fine.example.net', license_key=key, email=E)['status'] == 'valid')
check('the list finds blocked sites', listed(kind='blocked') == ['withkey.example.net'])
check('blocking is in the audit log', 'Site blocked' in admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-audit').text)
r = admin.post(ADMIN_POST, data={'action': 'cls_sites_unblock', 'site': 'withkey.example.net', 'cls_nonce': 'bad'}, allow_redirects=False)
check('a form without a valid nonce is refused', r.status_code == 403 and php("echo CLS_Sites::blocked('withkey.example.net') ? 'yes' : 'no';") == 'yes', r.status_code)
post('cls_sites_unblock', site='withkey.example.net')
check('unblocked: it works again', call('update', 'withkey.example.net', license_key=key, email=E)['status'] == 'valid')

# ---- Moving off a network ----
clear_limits()
net = license('net@example.com', 1)
N = {'license_key': net, 'email': 'net@example.com'}
a = [call('activate', d, network='net.example.net', **N)['status'] for d in ('net.example.net', 'a.net.example.net', 'b.net.example.net')]
r = call('activate', 'new.example.org', mode='move', **N)
left = json.loads(php("echo wp_json_encode(cls_license(cls_find_license('%s'))['domains']);" % net))
check('moving a one-site license off a multisite network frees the whole network', a == ['valid'] * 3 and r['status'] == 'valid' and left == ['new.example.org'], (a, r, left))

# ---- Upgrade ----
php("global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Product_Terms::table()); update_option('cls_data_version', 11); cls_upgrade();")
i = install('withkey.example.net')
check('the upgrade fills the list from earlier checks', i and i['version'] == '1.0.0' and int(i['license_id']) > 0 and install('dev.test')['kind'] == 'test', i)

log = ROOT + '/site/wp-content/debug.log'
errs = [l for l in (open(log).read().splitlines() if os.path.exists(log) else []) if 'cielo-license-server' in l and re.search(r'PHP (Fatal|Parse|Warning|Notice|Deprecated)', l)]
check('no PHP errors, warnings or notices from the plugin', not errs, errs[:5])
bad = [n for n, ok in results if not ok]
print('%d/%d passed' % (len(results) - len(bad), len(results)))
sys.exit(1 if bad else 0)
