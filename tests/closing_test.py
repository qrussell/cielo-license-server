"""Cielo License Server closing and moving: the announcement in the signed terms, the
notice period, a closed product, the new server's address and key, the forms on Setup,
and products that come along in a restored backup. Run after setup-site.sh, like
api_test.py."""
import json, os, re, subprocess, sys, time, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
SETUP = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
DAY = 86400
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-closing.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-closing.php'], capture_output=True, text=True).stdout.strip()
def session(login, password):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))
def post(action, s=None, login='admin', **data):
    return (s or admin).post(ADMIN_POST, data=dict({'action': action, 'cls_nonce': nonce_for(login, s or admin, action)}, **data), allow_redirects=False)
def ask(plugin='closely', action='update', **more):
    r = requests.post(API + action, json=dict({'plugin': plugin, 'domain': 'site.example.net', 'version': '1.0.0'}, **more)).json()
    r['t'] = json.loads(r['terms']) if 'terms' in r else {}
    return r
def result(code):
    """'ok' or the error code."""
    return php("$r = %s; echo is_wp_error($r) ? $r->get_error_code() : 'ok';" % code)
def day(n):
    return time.strftime('%Y-%m-%d', time.gmtime(time.time() + n * DAY))
def took_effect(slug):
    php("$a = get_option('cls_closing'); $a['closings']['%s']['at'] = time() - 60; update_option('cls_closing', $a);" % slug)

admin = session('admin', 'admin-pass-123')
php("""delete_option('cls_closing'); $p = get_option('cls_products');
foreach (array('closely', 'otherly') as $s) { $p[$s] = array('name' => ucfirst($s), 'free_from' => '2020-01-01', 'features' => 'licensed', 'unlicensed' => 'update', 'updates_from' => 'github', 'repo' => 'acme/' . $s); }
update_option('cls_products', $p); set_transient('cls_release_' . md5('acme/closely'), array('version' => '2.0.0', 'zip' => 'https://github.com/acme/closely/releases/download/v2/c.zip', 'sha256' => str_repeat('a', 64)), 3600);""")

# ---- Announcing ----
r = ask()
check('nothing announced: no closing and no successor in the terms', 'closing' not in r['t'] and 'successor' not in r['t'] and r.get('package'), r)
check('less than 30 days\' notice is refused', result("CLS_Closing::close('closely', time() + 20 * DAY_IN_SECONDS, 'usable')") == 'cls_closing_soon')
check('an unknown product or result is refused', result("CLS_Closing::close('nope', time() + 40 * DAY_IN_SECONDS, 'usable')") == 'cls_closing_product' and result("CLS_Closing::close('closely', time() + 40 * DAY_IN_SECONDS, 'gone')") == 'cls_closing_state')
check('30 days\' notice is accepted', result("CLS_Closing::close('closely', time() + 40 * DAY_IN_SECONDS, 'usable', 'Thanks for <b>using</b> it.')") == 'ok')
r = ask()
c = r['t'].get('closing', {})
check('the signed terms carry the day, the result and the message', abs(c.get('at', 0) - time.time() - 40 * DAY) < 60 and c['state'] == 'usable' and c['text'] == 'Thanks for using it.', r.get('terms'))
check('until that day nothing else changes', r.get('package') and r['unlicensed'] == 'update', r)
check('another product is not closing', 'closing' not in ask('otherly')['t'])
check('a later day needs no new notice, a worse result does', result("CLS_Closing::close('closely', time() + 41 * DAY_IN_SECONDS, 'usable')") == 'ok' and result("CLS_Closing::close('closely', time() + 10 * DAY_IN_SECONDS, 'unusable')") == 'cls_closing_soon')

# ---- Closed ----
key = php("$id = cls_create_license(array('plugin' => 'closely', 'email' => 'c@example.com', 'max_domains' => 5)); echo cls_license($id)['key'];")
took_effect('closely')
r = ask()
check('closed: no download and no offers', not r.get('package') and not r.get('offers') and not r.get('buy_url') and r['t']['closing']['at'] < time.time(), r)
check('closed and usable: older clients keep all features', r['features'] == 'full', r)
r = ask(action='activate', license_key=key, email='c@example.com')
r2 = ask(license_key=key, email='c@example.com')
check('a license still answers, without a download', r['status'] == 'valid' and not r2.get('package'), (r, r2))
php("$a = get_option('cls_closing'); $a['closings']['closely']['state'] = 'unusable'; update_option('cls_closing', $a);")
check('closed and unusable: older clients need a license for premium features', ask()['features'] == 'licensed')
php("CLS_Closing::reopen('closely');")
r = ask()
check('cancelled: the product is as before', r.get('package') and 'closing' not in r['t'], r)
php("CLS_Closing::close('*', time() + 40 * DAY_IN_SECONDS, 'usable');")
check('closing every product reaches each of them', 'closing' in ask()['t'] and 'closing' in ask('otherly')['t'])
php("CLS_Closing::reopen('*');")

# ---- Moving ----
NEW = 'https://licenses.example.com/wp-json/cielo-licenses/v1/'
fake = "add_filter('pre_http_request', function($p, $a, $u) { return array('headers' => array(), 'body' => wp_json_encode(%s), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array()); }, 10, 3); "
pair = "$k = str_repeat('k', 32); $id = substr(hash('sha256', $k), 0, 16); "
move = "CLS_Closing::announce_move('%s', time() + %d * DAY_IN_SECONDS)"
def announce(answer, url=NEW, days=40):
    return php(pair + fake % answer + "$r = " + move % (url, days) + "; echo is_wp_error($r) ? $r->get_error_code() : 'ok';")
same = "array('kid' => CLS_Signing::key_id(), 'public_key' => CLS_Signing::public_key())"
check('a move to an address where no license server answers is refused', announce("array('hello' => 'world')") == 'cls_move_no_answer')
check('so is a key that does not match its id', announce("array('kid' => 'aaaaaaaaaaaaaaaa', 'public_key' => base64_encode(str_repeat('k', 32)))") == 'cls_move_no_answer')
check('and an address that is not https or not a License API address', announce(same, NEW.replace('https', 'http')) == 'cls_move_url' and announce(same, 'https://licenses.example.com/') == 'cls_move_url')
check('and one without notice', announce(same, days=5) == 'cls_closing_soon')
check('the new server has the same key: only its address is sent', announce(same) == 'ok' and set(ask()['t']['successor']) == {'at', 'url'} and ask()['t']['successor']['url'] == NEW, ask().get('terms'))
got = announce("array('kid' => $id, 'public_key' => base64_encode($k))".replace('$id', "substr(hash('sha256', str_repeat('k', 32)), 0, 16)").replace('$k)', "str_repeat('k', 32))"))
s = ask('otherly')['t'].get('successor', {})
check('another key: it is sent along, for every product', got == 'ok' and len(s.get('keys', {})) == 1, (got, s))
php("CLS_Closing::stay();")
check('cancelled: no successor any more', 'successor' not in ask()['t'])

# ---- The forms on Setup ----
r = post('cls_closing_close', cls_product='closely', cls_day=day(45), cls_state='usable', cls_text='Bye.')
check('the closing form does nothing without its tick box', 'tick the box' in admin.get(SETUP).text and 'closing' not in ask()['t'], r.status_code)
post('cls_closing_close', cls_product='closely', cls_day=day(45), cls_state='unusable', cls_text='Bye.', cls_sure='1')
page = admin.get(SETUP).text
check('the closing form announces it; Setup and the notice say so', 'closing' in ask()['t'] and page.count('Closely closes on %s' % day(45)) == 2, re.findall(r'Closely clos[^<]*', page))
editor = php("if (!get_user_by('login', 'closing_editor')) { wp_insert_user(array('user_login' => 'closing_editor', 'user_pass' => 'ed-pass-123', 'user_email' => 'closing_editor@example.com', 'role' => 'editor')); }")
ed = session('closing_editor', 'ed-pass-123')
codes = [post(a, ed, 'closing_editor', cls_product='closely', cls_sure='1', cls_day=day(45), cls_state='usable').status_code for a in ('cls_closing_close', 'cls_closing_reopen', 'cls_closing_move', 'cls_closing_stay')]
check('editors cannot announce or cancel, even with a valid nonce', codes == [403] * 4 and 'closing' in ask()['t'], codes)
post('cls_closing_reopen', cls_product='closely')
log = [e[0] for e in json.loads(php("echo wp_json_encode(array_map(function($e) { $e = (array) $e; return array($e['action']); }, CLS_Audit::entries()));") or '[]')]
check('the audit log has both, and nothing for what was refused', log[:2] == ['reopened', 'closing'] and log[2] != 'closing', log[:5])
check('the Cancel button cancels it', 'closing' not in ask()['t'])
r = admin.post(ADMIN_POST, data={'action': 'cls_closing_close', 'cls_nonce': 'x', 'cls_product': 'closely', 'cls_sure': '1', 'cls_day': day(45), 'cls_state': 'usable'}, allow_redirects=False)
check('a wrong nonce is refused', r.status_code == 403 and 'closing' not in ask()['t'], r.status_code)

# ---- The new server: restoring a backup with its products ----
php("$p = get_option('cls_products'); $p['closely']['trial_days'] = 14; $p['closely']['woo_product_id'] = 77; update_option('cls_products', $p); $l = get_option('cls_plans', array()); $l['closely'] = array('yearly' => array('name' => 'Yearly', 'term' => 'year', 'max_domains' => 2, 'woo_product_id' => 78, 'includes' => array('updates'))); update_option('cls_plans', $l); global $wpdb; $wpdb->update(CLS_Product_Terms::table(), array('first_seen' => time() - 50 * DAY_IN_SECONDS), array('plugin' => 'closely', 'domain' => 'site.example.net'));")
r = post('cls_backup_licenses')
data = json.loads(r.text)
check('the backup holds products, plans, terms and when sites were first seen', 'closely' in data['settings']['cls_products'] and data['settings']['cls_plans']['closely'] and data['settings']['cls_product_terms']['closely'] and any(i[:2] == ['closely', 'site.example.net'] for i in data['installs']), list(data))
before = php("echo wp_json_encode(get_option('cls_products')['otherly']);")
php("foreach (array('cls_products', 'cls_plans', 'cls_product_terms') as $o) { $v = get_option($o); unset($v['closely']); update_option($o, $v); } global $wpdb; $wpdb->delete(CLS_Product_Terms::table(), array('plugin' => 'closely')); $v = get_option('cls_products'); $v['otherly']['name'] = 'Renamed here'; update_option('cls_products', $v);")
def upload():
    return admin.post(ADMIN_POST, data={'action': 'cls_restore_check', 'cls_nonce': nonce_for('admin', admin, 'cls_restore_check')}, files={'cls_backup': ('backup.json', r.text, 'application/json')}, allow_redirects=False)
upload()
page = admin.get(SETUP).text
check('restore names the products that are missing here', 'products that are not here (closely)' in page, re.findall(r'Also add[^<]*', page))
post('cls_restore_apply')
check('without the tick, products stay as they are', php("echo cls_product('closely') ? 'there' : 'not';") == 'not')
upload(); post('cls_restore_apply', cls_products='1')
now = json.loads(php("global $wpdb; echo wp_json_encode(array('p' => get_option('cls_products')['closely'] ?? null, 'l' => get_option('cls_plans')['closely'] ?? null, 't' => get_option('cls_product_terms')['closely'] ?? null, 'other' => cls_product('otherly')['name'], 'seen' => (int) $wpdb->get_var('SELECT first_seen FROM ' . CLS_Product_Terms::table() . \" WHERE plugin = 'closely' AND domain = 'site.example.net'\")));"))
check('with it: the product, its plans and its terms are back, without the other shop\'s WooCommerce ids', now['p'] and now['p']['trial_days'] == 14 and not now['p'].get('woo_product_id') and now['l']['yearly']['max_domains'] == 2 and not now['l']['yearly'].get('woo_product_id') and now['t'] and now['t']['trial_from'] == data['settings']['cls_product_terms']['closely']['trial_from'], now)
check('products already here are not changed', now['other'] == 'Renamed here', now['other'])
check('sites keep the day they were first seen', abs(now['seen'] - time.time() + 50 * DAY) < 120, now['seen'])

php("delete_option('cls_closing'); foreach (array('cls_products', 'cls_plans', 'cls_product_terms') as $o) { $v = get_option($o); unset($v['closely'], $v['otherly']); update_option($o, $v); }")
print('%d/%d passed' % (sum(ok for _, ok in results), len(results)))
sys.exit(0 if all(ok for _, ok in results) else 1)
