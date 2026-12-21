"""Cielo License Server security checks: rate limits, who can see and change licenses, where the signing key is kept, and pinned update packages.
Run after setup-site.sh, like api_test.py."""
import os, re, subprocess, sys, time, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-sec.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-sec.php'], capture_output=True, text=True).stdout.strip()

def clear_limits():
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")

def post(action, body):
    r = requests.post(API + action, json=body)
    try: return r.status_code, r.json()
    except Exception: return r.status_code, {}

# ---- Rate limits: fixed windows ----
clear_limits()
# Old behaviour: every hit restarted the window's timer, so hits at 0 s and 2 s of a
# 5-second window kept the count until 7 s, and a hit at 5.3 s was refused.
# One PHP process with real pauses, so slow page loads can't shift the timing. The
# window is counted in whole seconds, so the gaps leave a second's margin each way.
first, second, full, fresh = php("$h = function () { return cls_rate_limit('sec-window', 2, 5) ? 'y' : 'n'; }; $a = $h(); sleep(2); $b = $h(); $c = $h(); usleep(3300000); $d = $h(); echo \"$a,$b,$c,$d\";").split(',')
check('a limit allows its hits, then refuses within the window', (first, second, full) == ('y', 'y', 'n'), (first, second, full))
check('a window ends on time even when hits kept coming, and counting starts again', fresh == 'y', fresh)
check('checking a limit does not count a hit', php("cls_rate_limit('sec-peek', 1, 60); echo (cls_rate_limited('sec-peek', 1) && cls_rate_limited('sec-peek', 1) && ! cls_rate_limited('sec-other', 1)) ? 'ok' : 'no';") == 'ok', '')
check('a limit saved by an older version reads as an empty window', php("set_transient('cls_rl_' . md5('sec-old'), 5, 60); echo cls_rate_limit('sec-old', 1, 60) ? 'ok' : 'no';") == 'ok', '')
check('the limits can be changed with the cls_rate_limits filter', php("add_filter('cls_rate_limits', function ($l) { $l['ip_known'] = 900; return $l; }); $l = cls_rate_limits(); echo $l['ip_known'] . ',' . $l['ip'];") == '900,120', '')

# ---- Rate limits: a managed host sends many sites from one address ----
clear_limits()
codes = [post('update', dict(domain='site%d.example.com' % i, plugin='notebook', version='1.0.0'))[0] for i in range(130)]
check('130 sites without a license on one address all get answers (was held off after 120)', all(c == 200 for c in codes), [c for c in codes if c != 200][:3])
clear_limits()
keys = php("$out = array(); for ($i = 0; $i < 3; $i++) { $id = cls_create_license(array('plugin' => 'notebook', 'email' => \"host$i@example.com\", 'max_domains' => 0)); $out[] = get_post_meta($id, '_license_key', true); } echo implode(',', $out);").split(',')
codes = []
for n, key in enumerate(keys):
    for i in range(45):
        codes.append(post('verify', dict(license_key=key, email='host%d@example.com' % n, domain='k%d-%d.example.com' % (n, i), plugin='notebook'))[0])
check('135 calls with known keys from one address all get answers', all(c == 200 for c in codes), [c for c in codes if c != 200][:3])
code, r = post('verify', dict(license_key=keys[0], email='host0@example.com', domain='k0-extra.example.com', plugin='notebook'))
check('one key is still held to its own limit (60 calls in 10 minutes)', 200 == code, (code, r))
for i in range(15):
    code, r = post('verify', dict(license_key=keys[0], email='host0@example.com', domain='k0-more%d.example.com' % i, plugin='notebook'))
check('after 60 calls the key waits', code == 429 and r.get('status') == 'rate_limited', (code, r))

# ---- Rate limits: guessing keys stays slow ----
clear_limits()
for i in range(30):
    post('verify', dict(license_key='CIELO-GUESS%02d' % i, email='x@example.test', domain='g.example.com', plugin='notebook'))
code, r = post('verify', dict(license_key=keys[1], email='host1@example.com', domain='k1-0.example.com', plugin='notebook'))
check('after 30 unknown keys, that address waits, even with a real key', code == 429 and r.get('status') == 'rate_limited', (code, r))
clear_limits()

# ---- Who can see and change licenses ----
from urllib.parse import unquote
lic = php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'secret-owner@example.com')); echo $id . ',' . get_post_meta($id, '_license_key', true);").split(',')
LID, LKEY = int(lic[0]), lic[1]

def user_session(role):
    login = 'sec_' + role
    php("if (!get_user_by('login', '%s')) { wp_insert_user(array('user_login' => '%s', 'user_pass' => 'sec-pass-123', 'user_email' => '%s@example.com', 'role' => '%s')); }" % (login, login, login, role))
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': 'sec-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return login, s

def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))

def can(login, cap, *args):
    extra = ''.join(', ' + str(a) for a in args)
    return php("$u = get_user_by('login', '%s'); echo user_can($u, '%s'%s) ? 'yes' : 'no';" % (login, cap, extra)) == 'yes'

ADMIN_POST = SITE + '/wp-admin/admin-post.php'
for role in ('subscriber', 'contributor', 'author', 'editor'):
    login, s = user_session(role)
    listing = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license')
    edit = s.get(SITE + '/wp-admin/post.php?post=%d&action=edit' % LID)
    check('%s: the license list and screen show no key or email' % role,
          LKEY not in listing.text and 'secret-owner@example.com' not in listing.text and LKEY not in edit.text and 'secret-owner@example.com' not in edit.text,
          (listing.status_code, edit.status_code))
    check('%s: may not edit, delete or add licenses' % role,
          not can(login, 'edit_post', LID) and not can(login, 'delete_post', LID) and not can(login, 'edit_cielo_licenses') and not can(login, 'delete_others_cielo_licenses'), '')
    s.get(SITE + '/wp-admin/post.php', params={'post': LID, 'action': 'trash', '_wpnonce': nonce_for(login, s, 'trash-post_%d' % LID)})
    check('%s: trashing a license with a valid nonce does nothing' % role, php("echo get_post_status(%d);" % LID) == 'publish', '')
    leaked = []
    for action, field in (('cls_backup_key', 'cls_nonce'), ('cls_backup_licenses', 'cls_nonce'), ('cls_test_email', 'cls_nonce'), ('cls_check_address', 'cls_nonce'), ('cls_settings', 'cls_nonce'), ('cls_import_product', 'cls_import_nonce'), ('cls_integrate_download', '_wpnonce'), ('cls_drop_db_key', 'cls_nonce')):
        r = s.post(ADMIN_POST, data={'action': action, field: nonce_for(login, s, action), 'product': 'notebook', 'what': 'json'}, allow_redirects=False)
        if r.status_code in (200, 302) and ('CLS_SIGNING_SECRET' in r.text or LKEY in r.text or 'cls_done' in r.headers.get('Location', '') or 'updated' in r.headers.get('Location', '') or 'attachment' in r.headers.get('Content-Disposition', '')):
            leaked.append(action)
    check('%s: store actions (key and license backups, settings, import, Integrate downloads, removing the key copy) are refused even with a valid nonce' % role, not leaked, leaked)

login, s = 'admin', requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
r = s.post(ADMIN_POST, data={'action': 'cls_backup_key', 'cls_nonce': nonce_for(login, s, 'cls_backup_key')}, allow_redirects=False)
r2 = s.post(ADMIN_POST, data={'action': 'cls_backup_licenses', 'cls_nonce': nonce_for(login, s, 'cls_backup_licenses')}, allow_redirects=False)
check('administrators still download the key and license backups (so the refusals above are real)', 'CLS_SIGNING_SECRET' in r.text and LKEY in r2.text, (r.status_code, r2.status_code))
edit = s.get(SITE + '/wp-admin/post.php?post=%d&action=edit' % LID)
check('administrators still see the license screen with its key', LKEY in edit.text, edit.status_code)
r = requests.post(ADMIN_POST, data={'action': 'cls_backup_key'}, allow_redirects=False)
check('logged out: the signing key backup is refused', 'CLS_SIGNING_SECRET' not in r.text, r.status_code)
check('administrators keep every license capability', all(can('admin', c, *a) for c, a in (('edit_post', (LID,)), ('delete_post', (LID,)), ('edit_cielo_licenses', ()), ('edit_others_cielo_licenses', ())) ), '')
check('the cls_license_capability filter can let another role manage licenses', php("add_filter('cls_license_capability', function () { return 'edit_others_posts'; }); $u = get_user_by('login', 'sec_editor'); echo (user_can($u, 'edit_post', %d) && ! user_can($u, 'manage_options')) ? 'ok' : 'no';" % LID) == 'ok', '')
check('the license capabilities never reach anyone through the post type alone', php("$o = get_post_type_object('cielo_license'); echo ($o->cap->edit_posts === 'edit_cielo_licenses' && $o->cap->delete_others_posts === 'delete_others_cielo_licenses') ? 'ok' : 'no';") == 'ok', '')

# ---- The signing key kept out of the database ----
admin_s = requests.Session()
admin_s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
def state():
    return php("$s = CLS_Signing::key_state(); echo $s['constant'] . ',' . ($s['db_copy'] ? 'db' : 'nodb') . ',' . var_export($s['same'], true);")
def health():
    return php("echo CLS_Setup::site_health_key()['status'];")
def setup_page():
    return admin_s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup').text
def kid_of_answer():
    code, r = post('update', dict(domain='kid.example.com', plugin='notebook', version='1.0.0'))
    return (r.get('signature') or {}).get('kid', '')
original = php("echo get_option('cls_signing_secret');")
kid = php("echo CLS_Signing::key_id();")
check('without the constant the key is in the database, and Setup and Site Health say so', state() == 'unset,db,NULL' and health() == 'recommended' and 'keep it out of the database' in setup_page(), (state(), health()))
php("update_option('cls_test_secret', get_option('cls_signing_secret'));")
page = setup_page()
check('with the same key in wp-config.php, Setup offers to remove the database copy', state() == 'ok,db,true' and 'Remove the copy in the database' in page and 'cls_drop_db_key' in page, state())
r = admin_s.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_drop_db_key', 'cls_nonce': nonce_for('admin', admin_s, 'cls_drop_db_key')}, allow_redirects=False)
check('the copy is kept unless the backup box is ticked', 'key_not_dropped' in r.headers.get('Location', '') and state() == 'ok,db,true', r.headers.get('Location'))
r = admin_s.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_drop_db_key', 'cls_confirm': '1', 'cls_nonce': nonce_for('admin', admin_s, 'cls_drop_db_key')}, allow_redirects=False)
check('with the box ticked, the database copy is removed', 'key_dropped' in r.headers.get('Location', '') and state() == 'ok,nodb,NULL' and php("echo get_option('cls_signing_secret', 'gone');") == 'gone', (r.headers.get('Location'), state()))
check('answers are still signed with the same key after the copy is removed', kid_of_answer() == kid and php("echo CLS_Signing::key_id();") == kid, kid)
check('Site Health reports the key as kept outside the database', health() == 'good', health())
check('the Setup step is done', re.search(r'keep it out of the database</strong> <span class="cls-badge cls-done"', setup_page()) is not None, '')
php("update_option('cls_signing_secret', '%s'); update_option('cls_test_secret', base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));" % original)
dash = admin_s.get(SITE + '/wp-admin/').text
check('a different key in wp-config.php is flagged on every admin screen and in Site Health', state() == 'ok,db,false' and 'is not the key this store used before' in dash and health() == 'critical', (state(), health()))
check('a different key is never removed from the database by the button', php("echo CLS_Signing::drop_database_copy() ? 'dropped' : 'kept';") == 'kept' and php("echo get_option('cls_signing_secret');") == original, '')
php("update_option('cls_test_secret', 'not-a-key');")
dash = admin_s.get(SITE + '/wp-admin/').text
check('a broken key in wp-config.php is flagged too', state() == 'invalid,db,NULL' and 'is not a valid key' in dash and health() == 'critical', (state(), health()))
php("delete_option('cls_test_secret'); update_option('cls_signing_secret', '%s');" % original)
check('back to the database key, answers carry the original key id again', kid_of_answer() == kid, '')

# ---- Changing the signing key ----
import json
def act(action, **extra):
    data = dict(action=action, cls_nonce=nonce_for('admin', admin_s, action)); data.update(extra)
    return admin_s.post(SITE + '/wp-admin/admin-post.php', data=data, allow_redirects=False)
def published():
    return requests.get(API + 'public-key').json()
def integrate_keys():
    return json.loads(php("echo wp_json_encode(CLS_Signing::keys());"))
check('before a change, the public-key address lists one key', list(published().get('keys', {}).keys()) == [kid], published())
act('cls_key_prepare')
nxt = php("$n = CLS_Signing::next_key(); echo $n ? $n['kid'] : '';")
pub = published()
check('"Prepare the next signing key" makes a second key, listed next to the current one', nxt and nxt != kid and list(pub['keys'].keys()) == [kid, nxt] and pub['kid'] == kid, pub)
check('Licenses > Integrate gives client plugins both public keys', list(integrate_keys().keys()) == [kid, nxt], integrate_keys())
check('answers are still signed with the current key while the next one waits', kid_of_answer() == kid, kid_of_answer())
act('cls_key_prepare')
check('preparing again keeps the same next key', php("echo CLS_Signing::next_key()['kid'];") == nxt, '')
r = act('cls_backup_next_key')
next_secret = php("echo get_option('cls_signing_next');")
check('the next key backup holds the next key\'s wp-config.php line, not the current key', ("define( 'CLS_SIGNING_SECRET', '%s' );" % next_secret) in r.text and original not in r.text and nxt in r.text, r.status_code)
r = act('cls_key_switch')
check('switching needs the box ticked', 'key_not_switched' in r.headers.get('Location', '') and kid_of_answer() == kid, r.headers.get('Location'))
r = act('cls_key_switch', cls_confirm='1')
check('after "Switch to the next key", answers are signed with the new key', 'key_switched' in r.headers.get('Location', '') and kid_of_answer() == nxt and published()['kid'] == nxt, r.headers.get('Location'))
check('the old key is kept as the previous key, and no next key is left', php("echo CLS_Signing::previous_id();") == kid and php("echo CLS_Signing::next_key() ? 'next' : 'none';") == 'none' and list(published()['keys'].keys()) == [nxt], published())
check('Setup offers to switch back', 'cls_key_back' in setup_page(), '')
r = act('cls_key_back')
check('"Switch back" signs with the previous key again and keeps the newer one as next', 'key_back' in r.headers.get('Location', '') and kid_of_answer() == kid and php("echo CLS_Signing::next_key()['kid'];") == nxt, r.headers.get('Location'))
# With the key in wp-config.php: the change is the line in wp-config.php.
php("update_option('cls_test_secret', get_option('cls_signing_secret'));")
check('with the key in wp-config.php, Setup explains the switch instead of a button', 'replace the <code>CLS_SIGNING_SECRET</code> line' in setup_page() and php("echo CLS_Signing::switch_to_next() ? 'switched' : 'refused';") == 'refused', '')
php("update_option('cls_test_secret', get_option('cls_signing_next'));")
dash = admin_s.get(SITE + '/wp-admin/').text
check('putting the next key in wp-config.php finishes the change on the next admin page, with no warning', kid_of_answer() == nxt and 'is not the key this store used before' not in dash and state() == 'ok,nodb,NULL' and php("echo CLS_Signing::previous_id();") == kid and php("echo get_option('cls_signing_next', 'gone');") == 'gone', (state(), kid_of_answer()))
act('cls_key_prepare')
act('cls_key_discard')
check('"Forget the next key" removes a prepared key', php("echo CLS_Signing::next_key() ? 'next' : 'none';") == 'none', '')
# Put the original key back for the suites that run after this one.
php("delete_option('cls_test_secret'); update_option('cls_signing_secret', '%s'); delete_option('cls_signing_previous'); delete_option('cls_signing_next');" % original)
check('back to the original key', kid_of_answer() == kid, '')
for role in ('editor',):
    login, s = user_session(role)
    refused = []
    for action in ('cls_key_prepare', 'cls_key_switch', 'cls_key_back', 'cls_key_discard', 'cls_backup_next_key'):
        r = s.post(SITE + '/wp-admin/admin-post.php', data={'action': action, 'cls_confirm': '1', 'cls_nonce': nonce_for(login, s, action)}, allow_redirects=False)
        refused.append(r.status_code == 403)
    check('editors cannot prepare, switch, undo, forget or download signing keys', all(refused) and php("echo CLS_Signing::next_key() ? 'next' : 'none';") == 'none' and kid_of_answer() == kid, refused)
# ---- Update packages: pinned hashes ----
import hashlib
ZIP_SHA = hashlib.sha256(b'zip-bytes').hexdigest()
saved_products = php("echo base64_encode(serialize(get_option('cls_products')));")
php("$p = get_option('cls_products'); $p['notebook']['updates_from'] = 'github'; $p['notebook']['repo'] = 'acme/notebook'; $p['notebook']['unlicensed'] = 'update'; update_option('cls_products', $p); delete_option('cls_test_swap'); delete_transient('cls_release_' . md5('acme/notebook')); delete_option('cls_last_release_' . md5('acme/notebook')); delete_option('cls_swapped_releases');")
clear_limits()
code, r = post('update', dict(domain='pin.example.com', plugin='notebook', version='1.0.0'))
check('a GitHub release is pinned: the signed answer carries the SHA-256 of the zip the server downloaded', r.get('package') == 'github:acme/notebook' and r.get('package_sha256') == ZIP_SHA, r)
php("update_option('cls_test_swap', 1); delete_transient('cls_release_' . md5('acme/notebook'));")
code, r = post('update', dict(domain='pin.example.com', plugin='notebook', version='1.0.0'))
dash = admin_s.get(SITE + '/wp-admin/').text
check('when the zip on GitHub is replaced after pinning, no site is told to download it', not r.get('package') and r.get('new_version') == '2.0.0', r)
check('the store\'s admins see a warning that the release zip changed', 'is not the one this server saw first' in dash and 'acme/notebook' in dash, '')
php("delete_option('cls_test_swap'); delete_transient('cls_release_' . md5('acme/notebook'));")
code, r = post('update', dict(domain='pin.example.com', plugin='notebook', version='1.0.0'))
check('once GitHub serves the pinned zip again, updates and the warning go back to normal', r.get('package_sha256') == ZIP_SHA and 'is not the one this server saw first' not in admin_s.get(SITE + '/wp-admin/').text, r)
php("update_option('cls_products', unserialize(base64_decode('%s'))); delete_transient('cls_release_' . md5('acme/notebook'));" % saved_products)
clear_limits()

ok = sum(1 for _, c in results if c)
print(f'{ok}/{len(results)} passed')
sys.exit(0 if ok == len(results) else 1)
