"""Cielo License Server product terms: license types, the free trial, what happens
after a license or trial ends, usage terms, and changes that reach every site, new
installs only, or start on a later day. Run after setup-site.sh, like api_test.py."""
import json, os, re, subprocess, sys, time, html, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
DAY = 86400
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-terms.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-terms.php'], capture_output=True, text=True).stdout.strip()
def call(action, domain, **more):
    r = requests.post(API + action, json=dict({'plugin': 'termly', 'domain': domain, 'version': '1.0.0'}, **more)).json()
    r['t'] = json.loads(r['terms']) if 'terms' in r else None
    return r
def save(how='', **fields):
    """Saves termly's fields as Settings does; how: a CLS_Product_Terms::plan() call before it."""
    php("%s $p = get_option('cls_products'); $p['termly'] = array_merge($p['termly'], json_decode('%s', true)); update_option('cls_products', $p);" % (how, json.dumps(fields)))
def installed(domain, days):
    php("global $wpdb; $wpdb->update(CLS_Product_Terms::table(), array('first_seen' => time() - %d * DAY_IN_SECONDS), array('plugin' => 'termly', 'domain' => '%s'));" % (days, domain))
def entry():
    return json.loads(php("echo wp_json_encode(get_option('cls_product_terms', array())['termly'] ?? null);") or 'null')

php("$p = get_option('cls_products'); $p['termly'] = array('name' => 'Termly', 'free_from' => '2020-01-01'); update_option('cls_products', $p); $a = get_option('cls_product_terms', array()); unset($a['termly']); update_option('cls_product_terms', $a); global $wpdb; $wpdb->delete(CLS_Product_Terms::table(), array('plugin' => 'termly'));")

# ---- The signed terms ----
r = call('update', 'old.example.net')
check('a product with no settings: everything free, no trial', r['t'] == {'features': 'full', 'ended': 'same'} and r['features'] == 'full', r.get('terms'))
ok = php("""$d = json_decode('%s', true); $lines = array('cls-sig-v3', 'update', 'old.example.net', 'termly');
foreach (array('status','expires','updates_end','new_version','package','package_sha256','includes','offers','unlicensed','buy_url','features','terms') as $f) { $lines[] = isset($d[$f]) && is_scalar($d[$f]) ? (string) $d[$f] : ''; }
$lines[] = (string) $d['signature3']['ts'];
echo sodium_crypto_sign_verify_detached(base64_decode($d['signature3']['sig']), implode("\\n", $lines), base64_decode(CLS_Signing::public_key())) ? 'y' : 'n';""" % json.dumps({k: v for k, v in r.items() if k != 't'}).replace('\\', '\\\\').replace("'", "\\'"))
check('the third signature covers the terms', ok == 'y', ok)
check('the first two signatures are still there', r['signature']['v'] == 1 and r['signature2']['v'] == 2 and r['signature3']['v'] == 3)

# ---- Free trial ----
installed('old.example.net', 100)
now = time.time()
save(features='licensed', trial_days=14, free_features='Export PDF, export-pdf', usage_terms='One license covers <b>one</b> site.')
r = call('update', 'old.example.net')
check('switching to a trial: a site already there gets the whole trial from the day of the change', abs(r['t'].get('trial_ends', 0) - now - 14 * DAY) < 60, r['terms'])
check('while the trial runs, older clients (second signature) are told features are full', r['features'] == 'full' and r['t']['features'] == 'licensed', r)
check('free features and usage terms are cleaned and sent', r['t'].get('free') == ['export-pdf'] and r['t'].get('text') == 'One license covers one site.', r['terms'])
save(trial_days=30)
r = call('update', 'old.example.net')
check('a longer trial is longer for trials already running', abs(r['t']['trial_ends'] - now - 30 * DAY) < 60, r['terms'])
save(trial_days=14)
r = call('update', 'fresh.example.net')
check('a new site\'s trial starts at its first check-in', abs(r['t']['trial_ends'] - time.time() - 14 * DAY) < 60, r['terms'])
installed('fresh.example.net', 5)
first = call('update', 'fresh.example.net')['t']['trial_ends']
check('and is counted from the first one, not the last (never from before the product had a trial)', abs(first - now - 14 * DAY) < 60, first)
php("$a = get_option('cls_product_terms'); $a['termly']['trial_from'] = 0; update_option('cls_product_terms', $a);")
installed('fresh.example.net', 20)
r = call('update', 'fresh.example.net')
check('trial over: the date is in the past and older clients need a license', r['t']['trial_ends'] < time.time() and r['features'] == 'licensed', r)
save(ended='full')
r = call('update', 'fresh.example.net')
check('after the end "keep working fully": older clients stay on too', r['t']['ended'] == 'full' and r['features'] == 'full', r)
save(ended='same', trial_days=0)

# ---- Ended licenses ----
key = php("$id = cls_create_license(array('plugin' => 'termly', 'email' => 't@example.com', 'max_domains' => 5, 'expires' => gmdate('Y-m-d', time() + 5 * DAY_IN_SECONDS))); echo $id . ' ' . cls_license($id)['key'];").split()
lic = {'license_key': key[1], 'email': 't@example.com'}
r = call('activate', 'paid.example.net', **lic)
check('activate carries the terms too', r['status'] == 'valid' and r['t']['features'] == 'licensed' and 'trial_ends' not in r['t'], r)
php("update_post_meta(%s, '_license_expires', gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS));" % key[0])
r = call('update', 'paid.example.net', **lic)
check('an ended license: features need one again', r['status'] == 'expired' and r['features'] == 'licensed', r)
save(ended='full')
r = call('update', 'paid.example.net', **lic)
check('an ended license with "keep working fully"', r['status'] == 'expired' and r['features'] == 'full' and r['t']['ended'] == 'full', r)
save(ended='bogus')
check('an unknown choice falls back to the default', call('update', 'x.example.net')['t']['ended'] == 'same')

# ---- New installs only, and later days ----
save(features='full', unlicensed='update', trial_days=0, ended='same', free_features='', usage_terms='')
check('a change for every site keeps no earlier terms', entry() and entry()['versions'] == [], entry())
call('update', 'before.example.net'); installed('before.example.net', 3)
save("CLS_Product_Terms::plan('termly', 'new');", features='licensed', unlicensed='nothing')
a = call('update', 'before.example.net'); time.sleep(1); b = call('update', 'after.example.net')
check('new installs only: a site already there keeps its terms', a['t']['features'] == 'full' and a['unlicensed'] == 'update', a)
check('new installs only: a new site gets the new ones', b['t']['features'] == 'licensed' and b['unlicensed'] == 'nothing' and b['new_version'] == '', b)
key = php("$id = cls_create_license(array('plugin' => 'termly', 'email' => 't@example.com', 'max_domains' => 5)); wp_update_post(array('ID' => $id, 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00', 'edit_date' => true)); echo $id . ' ' . cls_license($id)['key'];").split()
lic = {'license_key': key[1], 'email': 't@example.com'}
r = call('activate', 'moved.example.net', **lic)
check('a license made before the change takes its terms to a new site', r['status'] == 'valid' and r['t']['features'] == 'full', r)
save("CLS_Product_Terms::plan('termly', 'all', time() + 3 * DAY_IN_SECONDS);", features='licensed', unlicensed='notify')
a = call('update', 'before.example.net')
check('a change from a later day has not started', a['t']['features'] == 'full' and len(entry()['versions']) == 3, entry())
php("$a = get_option('cls_product_terms'); $a['termly']['versions'][2]['from'] = time() - 5; update_option('cls_product_terms', $a);")
a = call('update', 'before.example.net'); b = call('update', 'after.example.net')
check('once the day comes, it reaches every site', a['t']['features'] == 'licensed' and a['unlicensed'] == 'notify' and b['unlicensed'] == 'notify', (a, b))
save("CLS_Product_Terms::plan('termly', 'new', time() + 9 * DAY_IN_SECONDS);", trial_days=7)
check('terms that no longer reach anyone are dropped', len(entry()['versions']) == 2, entry())
save("CLS_Product_Terms::plan('termly', 'new', time() + 5 * DAY_IN_SECONDS);", trial_days=9)
check('a change that has not started is replaced by the next one', [v['values']['trial_days'] for v in entry()['versions']] == [0, 9], entry())
save(name='Termly 2')
check('saving other fields leaves the terms alone', len(entry()['versions']) == 2, entry())
php("CLS_Product_Terms::same_for_all('termly');")
r = call('update', 'before.example.net')
check('giving every site the same terms: the trial starts now for sites already there', entry()['versions'] == [] and abs(r['t'].get('trial_ends', 0) - time.time() - 9 * DAY) < 60, r['terms'])

# ---- Full access ----
php("update_option('cls_allow_list', cls_parse_allow_list('full.example.net termly'));")
r = call('update', 'full.example.net')
check('a site on the full access list works fully, with no trial', r['t']['features'] == 'full' and 'trial_ends' not in r['t'], r['terms'])
php("delete_option('cls_allow_list');")

# ---- Settings screen ----
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
SETTINGS = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings'
def form():
    page = s.get(SETTINGS).text
    body = re.search(r'<input type="hidden" name="action" value="cls_settings">(.*?)</form>', page, re.S).group(1)
    data = {'action': 'cls_settings'}
    for tag in re.findall(r'<input([^>]*)>', body):
        a = dict(re.findall(r'(\w[\w-]*)="([^"]*)"', tag))
        if 'name' in a and a.get('type') not in ('submit', 'button') and not (a.get('type') in ('checkbox', 'radio') and 'checked' not in tag):
            data[a['name']] = html.unescape(a.get('value', ''))
    for name, inner in re.findall(r'<select[^>]*name="([^"]+)"[^>]*>(.*?)</select>', body, re.S):
        pick = re.search(r"value=\"([^\"]*)\"\s+selected", inner) or re.search(r'value="([^"]*)"', inner)
        data[name] = pick.group(1)
    for name, inner in re.findall(r'<textarea[^>]*name="([^"]+)"[^>]*>(.*?)</textarea>', body, re.S):
        data[name] = html.unescape(inner)
    i = re.search(r'name="products\[(\d+)\]\[slug\]" value="termly"', body).group(1)
    return data, 'products[%s]' % i, page
def post(data):
    s.post(SITE + '/wp-admin/admin-post.php', data=data)

data, p, page = form()
check('the card shows the license type and the new fields', 'data-cls-type=' in page and p + '[trial_days]' in data and data[p + '[trial_days]'] == '9', data.get(p + '[trial_days]'))
before = php("echo wp_json_encode(get_option('cls_products')['termly']);")
post(data)
saved = json.loads(php("echo wp_json_encode(cls_products()['termly']);"))
check('saving the form as it is changes no terms', saved['trial_days'] == 9 and saved['features'] == 'licensed' and entry()['versions'] == [], (before, saved))
data, p, page = form()
data.update({p + '[features]': 'full', p + '[trial_days]': '0', p + '[usage_terms]': "One site per license.\nThank you.", p + '[ended]': 'stop', p + '[closed_off]': 'The shop is closed.', p + '[applies]': 'new'})
post(data)
e = entry()
check('New installs only on the form keeps the earlier terms', len(e['versions']) == 2 and e['versions'][1]['scope'] == 'new' and e['versions'][0]['values']['trial_days'] == 9, e)
data, p, page = form()
check('the card lists who has which terms', 'Different sites have different terms now' in page and 'Sites installed from' in page)
check('and New installs only stays picked for the next change', data[p + '[applies]'] == 'new', data[p + '[applies]'])
check('usage terms keep their lines', data[p + '[usage_terms]'].strip().replace('\r', '') == "One site per license.\nThank you.", data[p + '[usage_terms]'])
data[p + '[applies_same]'] = '1'
post(data)
check('the tick box gives every site the form\'s terms', entry()['versions'] == [], entry())
check('the license types are recognized', php("echo CLS_Product_Terms::preset_of(array()), CLS_Product_Terms::preset_of(array('unlicensed' => 'notify')), CLS_Product_Terms::preset_of(array('features' => 'licensed')), CLS_Product_Terms::preset_of(array('features' => 'licensed', 'trial_days' => 45)), CLS_Product_Terms::preset_of(array('ended' => 'stop'));") == 'optionalupdatespremiumtrialcustom')

# ---- cielo-license.json, backup, upgrade, eraser ----
r = json.loads(php("$c = CLS_Integrate::config('termly'); echo wp_json_encode(array($c, CLS_Import::rows($c, 'acme/termly')['product']));"))
check('cielo-license.json carries the terms, and reads them back', r[0]['ended'] == 'stop' and r[0]['client']['closed_off'] == 'The shop is closed.' and r[1]['ended'] == 'stop' and r[1]['closed_off'] == 'The shop is closed.' and r[1]['usage_terms'].startswith('One site'), r)
n = json.loads(php("""global $wpdb; $wpdb->query('DROP TABLE ' . CLS_Product_Terms::table()); $wpdb->replace(cls_sites_table(), array('plugin' => 'termly', 'domain' => 'long.example.net', 'seen' => time() - 40 * DAY_IN_SECONDS, 'version' => '1', 'host' => ''));
update_option('cls_data_version', 10); cls_upgrade(); echo wp_json_encode(array(CLS_Product_Terms::first_seen('termly', 'long.example.net'), CLS_Product_Terms::first_seen('termly', 'moved.example.net'), get_option('cls_data_version')));"""))
check('updating fills in when each known site was first seen (a license\'s day, or its last check)', abs(n[0] - time.time() + 40 * DAY) < 60 and n[1] < 1577923200 and int(n[2]) >= 11, n)
n = php("CLS_Product_Terms::forget('long.example.net'); global $wpdb; $wpdb->update(CLS_Product_Terms::table(), array('last_seen' => time() - 500 * DAY_IN_SECONDS), array('domain' => 'moved.example.net')); CLS_Product_Terms::purge(); echo $wpdb->get_var('SELECT COUNT(*) FROM ' . CLS_Product_Terms::table() . \" WHERE domain IN ('long.example.net', 'moved.example.net')\");")
check('the eraser and the daily clean-up forget installs', n == '0', n)
php("$p = get_option('cls_products'); unset($p['termly']); update_option('cls_products', $p); foreach (get_posts(array('post_type' => 'cielo_license', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_license_plugin', 'meta_value' => 'termly')) as $id) { wp_delete_post($id, true); }")
check('removing a product forgets its terms', entry() is None, entry())

passed = sum(1 for _, ok in results if ok)
print('\n%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
