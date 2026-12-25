"""Cielo License Server update and going back: a site on the previous release, with
licenses, is updated to this copy, put back on the previous release, and updated
again. Nothing may be lost on the way, and the database must take every query.

Makes its own test site (it replaces the one in SITE_ROOT). Needs the release's git tag.
    PREVIOUS=v1.4.11 python3 tests/upgrade_test.py
On MySQL or MariaDB instead of SQLite (an empty database):
    CLS_TEST_DB=host:name:user:password python3 tests/upgrade_test.py
With WC_ZIP (see setup-site.sh) it also sells licenses."""
import json, os, re, shutil, subprocess, sys, requests

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
PREVIOUS = os.environ.get('PREVIOUS', 'v1.4.11')
DB = os.environ.get('CLS_TEST_DB', '')
OLD = '/tmp/cls-previous'
PLUGIN = ROOT + '/site/wp-content/plugins/cielo-license-server'
LOG = ROOT + '/site/wp-content/debug.log'
SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info, flush=True)
def run(*cmd, **more): return subprocess.run(cmd, check=True, **more)
def php(code):
    open('/tmp/cls-up.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    r = subprocess.run(['php', '/tmp/cls-up.php'], capture_output=True, text=True)
    return r.stdout.strip()
def js(code): return json.loads(php('echo wp_json_encode((function () { global $wpdb; %s })());' % code) or 'null')
def version(): return php('echo CLS_VERSION;')
def use(repo):
    """Puts this copy of the plugin on the site, as an update from the Plugins page does."""
    run(REPO + '/tests/server.sh', 'stop')  # A new server: PHP's opcode cache may still hold the other version.
    shutil.rmtree(PLUGIN)
    shutil.copytree(repo + '/cielo-license-server', PLUGIN)
    run(repo + '/bin/copy-sdk.sh', PLUGIN + '/sdk')
    run(REPO + '/tests/server.sh', 'start', ROOT)
    requests.get(SITE + '/')
def licenses(): return js("$o = array(); foreach (CLS_Restore::export()['licenses'] as $l) { $o[] = $l; } return $o;")
def same(before, after):
    """Licenses whose key, owner, status or meta changed or went missing."""
    b = {json.dumps(x, sort_keys=True) for x in before}; a = {json.dumps(x, sort_keys=True) for x in after}
    return sorted(b - a)[:2]
def settings(): return js("$o = array(); foreach (array('cls_products', 'cls_plans', 'cls_signing_secret', 'cls_account_url', 'cls_allow_list') as $k) { $o[$k] = md5(maybe_serialize(get_option($k))); } return $o;")
def errors():
    """Lines about the database or a crash since the last call."""
    text = open(LOG, errors='replace').read() if os.path.exists(LOG) else ''
    new = text[errors.at:]; errors.at = len(text)
    found = []
    for entry in re.split(r'(?m)^(?=\[\d\d-\w{3}-\d{4} )', new):  # SQLite's errors run over several lines.
        if re.search(r'WordPress database error|PHP (Fatal|Parse|Recoverable)|PHP (Warning|Notice|Deprecated).*cielo-license-server', entry) and 'actionscheduler' not in entry and 'Unable to claim actions' not in entry \
                and 'LIMIT 0, 18446744073709551615' not in entry:  # WooCommerce's own queries that SQLite can't take.
            found.append(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', entry))[:700])
    return found[:4]
errors.at = 0
def verify(key, email, domain): return requests.post(API + 'verify', json={'license_key': key, 'email': email, 'domain': domain, 'plugin': 'notebook', 'version': '1.0.0'}).json()
def pages(more=()):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    base = SITE + '/wp-admin/edit.php?post_type=cielo_license'
    bad = []
    for u in [base] + [base + '&page=' + p for p in ('cls-installs', 'cls-settings', 'cls-setup') + tuple(more)]:
        r = s.get(u)
        if r.status_code != 200 or 'critical error' in r.text or 'wpbody' not in r.text: bad.append((u, r.status_code))
    return bad
def make(email, domain):
    key = php("$l = cls_license(cls_create_license(array('plugin' => 'notebook', 'email' => '%s', 'max_domains' => 1))); echo $l['key'];" % email)
    r = requests.post(API + 'activate', json={'license_key': key, 'email': email, 'domain': domain, 'plugin': 'notebook', 'version': '1.0.0'}).json()
    return key, email, domain, r.get('status')

# ---- A site on the previous release, with licenses ----
shutil.rmtree(OLD, ignore_errors=True); os.makedirs(OLD)
tar = subprocess.run(['git', '-C', REPO, 'archive', PREVIOUS], check=True, capture_output=True).stdout
run('tar', '-xf', '-', '-C', OLD, input=tar)
if DB:
    host, name, user, password = DB.split(':', 3)
    p = OLD + '/tests/wp-config.php'; t = open(p).read()
    for k, v in (('DB_NAME', name), ('DB_USER', user), ('DB_PASSWORD', password), ('DB_HOST', host), ('DB_CHARSET', 'utf8mb4')):
        t = re.sub(r"define\('%s','[^']*'\)" % k, lambda m: "define('%s','%s')" % (k, v), t)
    open(p, 'w').write(t)
    p = OLD + '/tests/setup-site.sh'; t = open(p).read()
    t, n = re.subn(r'(?m)^(sed .* > site/wp-content/db\.php)$', 'true', t)
    if n != 1: sys.exit('setup-site.sh of %s changed: no SQLite line to leave out' % PREVIOUS)
    open(p, 'w').write(t)
run(OLD + '/tests/setup-site.sh', stdout=subprocess.DEVNULL)
print('Database:', php("global $wpdb; echo $wpdb->db_server_info();"))
for t in ['api_test.py'] + (['woo_test.py'] if os.environ.get('WC_ZIP') else []):
    r = subprocess.run([sys.executable, OLD + '/tests/' + t], capture_output=True, text=True)
    print('Previous release,', t + ':', (r.stdout.strip().splitlines() or ['?'])[-1], flush=True)
    for l in r.stdout.splitlines():
        if l.startswith('FAIL'): print('  ', l[:300])
A = make('before@example.com', 'before-update.example.com')
was = version(); db_was = js("return (int) get_option('cls_data_version');")
before, kept = licenses(), settings()
errors()
check('the previous release runs, with licenses', 'v' + was == PREVIOUS and len(before) > 5 and A[3] == 'valid', (was, len(before), A))

# ---- Update ----
use(REPO)
now = version(); db_now = js("return (int) get_option('cls_data_version');")
db_new = js('return CLS_DATA_VERSION;')  # The same as before when a release changes nothing in the database.
check('the update runs on the first page view', now != was and db_now == db_new >= db_was, (was, now, db_was, db_now, db_new))
lost = same(before, licenses())
check('every license is as it was', not lost, lost)
check('products, plans, settings and the signing key are as they were', settings() == kept)
check('a site from before is still licensed', verify(*A[:3])['status'] == 'valid')
want = js("$f = file_get_contents('%s/uninstall.php'); preg_match('/foreach \\( array\\( (.*?) \\) as \\$cls_table/', $f, $m); $t = array_map(function ($x) { return trim($x, \" '\"); }, explode(',', $m[1])); $o = array(); foreach ($t as $n) { if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %%s', $wpdb->prefix . $n)) !== $wpdb->prefix . $n) { $o[] = $n; } } return array(count($t), $o);" % PLUGIN)
check('every table is there', want and want[0] > 10 and not want[1], want)
check('sites that checked in before are on Licenses > Sites', js("return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . CLS_Product_Terms::table() . \" WHERE domain = 'before-update.example.com'\");") == 1)
NEW = ('cls-sites', 'cls-library', 'cls-nodes')
bad = pages(NEW)
check('the admin pages open', not bad, bad)
e = errors()
check('no database errors, crashes or warnings from the plugin', not e, e)

# ---- The new parts, on this database ----
for t in ['sites_test.py', 'portal_test.py', 'product_terms_test.py', 'library_test.py'] + (['switch_test.py'] if os.environ.get('WC_ZIP') else []):
    r = subprocess.run([sys.executable, REPO + '/tests/' + t], capture_output=True, text=True)
    failed = [l[:300] for l in r.stdout.splitlines() if l.startswith('FAIL')]
    check(t + ' passes', r.returncode == 0, (failed, r.stderr[-300:]))
e = errors()
check('still no database errors', not e, e)

# ---- Going back ----
B = make('during@example.com', 'during-update.example.com')
before, kept = licenses(), settings()
use(OLD)
check('the previous release runs again', version() == was)
lost = same(before, licenses())
check('and has every license, also those made after the update', not lost, lost)
check('sites from before and after the update are licensed', verify(*A[:3])['status'] == 'valid' and verify(*B[:3])['status'] == 'valid')
C = make('after@example.com', 'after-going-back.example.com')
check('new licenses work', C[3] == 'valid', C)
bad = pages()
check('its admin pages open', not bad, bad)
e = errors()
check('no database errors or crashes there', not e, e)

# ---- And updating again ----
use(REPO)
check('the update can be done again', version() == now and all(verify(*x[:3])['status'] == 'valid' for x in (A, B, C)))
bad = pages(NEW)
check('with its admin pages', not bad, bad)
e = errors()
check('and no database errors', not e, e)
shutil.rmtree(OLD, ignore_errors=True)
ok = sum(1 for _, c in results if c)
print('%d checks, %d failed' % (len(results), len(results) - ok))
sys.exit(0 if ok == len(results) else 1)
