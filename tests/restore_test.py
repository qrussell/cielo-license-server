"""Cielo License Server restore checks: the licenses backup restores into the store,
with a dry run first, and never changes a license that is already there.
Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
API = SITE + '/wp-json/cielo-licenses/v1/'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
SETUP = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-restore.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-restore.php'], capture_output=True, text=True).stdout.strip()

def session(login, password):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s

def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))

admin = session('admin', 'admin-pass-123')
def backup():
    r = admin.post(ADMIN_POST, data={'action': 'cls_backup_licenses', 'cls_nonce': nonce_for('admin', admin, 'cls_backup_licenses')}, allow_redirects=False)
    return json.loads(r.text)
def upload(raw, s=admin, login='admin'):
    return s.post(ADMIN_POST, data={'action': 'cls_restore_check', 'cls_nonce': nonce_for(login, s, 'cls_restore_check')}, files={'cls_backup': ('backup.json', raw, 'application/json')}, allow_redirects=False)
def confirm(s=admin, login='admin'):
    return s.post(ADMIN_POST, data={'action': 'cls_restore_apply', 'cls_nonce': nonce_for(login, s, 'cls_restore_apply')}, allow_redirects=False)
def plan(raw):
    return json.loads(php("$d = CLS_Restore::read(file_get_contents('/tmp/cls-restore.json')); echo is_wp_error($d) ? wp_json_encode($d->get_error_code()) : wp_json_encode(array_map('count', CLS_Restore::plan($d)));") if open('/tmp/cls-restore.json', 'w').write(raw) else 'null')
def by_key(data, keys):
    return {l['meta']['_license_key']: l for l in data['licenses'] if l['meta'].get('_license_key') in keys}

# ---- A store with licenses worth keeping ----
seed = json.loads(php("""
if (!get_user_by('email', 'restore-owner@example.com')) { wp_insert_user(array('user_login' => 'restore_owner', 'user_pass' => 'x-pass-123', 'user_email' => 'restore-owner@example.com', 'role' => 'subscriber')); }
$owner = get_user_by('email', 'restore-owner@example.com')->ID;
$a = cls_create_license(array('plugin' => 'notebook', 'email' => 'restore-a@example.com', 'max_domains' => 3, 'expires' => '2031-05-06'));
update_post_meta($a, '_license_domains', array('one.example.com', 'two.example.com'));
update_post_meta($a, '_license_staging', array('staging.example.com' => time() + 86400 * 5));
update_post_meta($a, '_license_plan', 'yearly');
wp_update_post(array('ID' => $a, 'post_author' => $owner));
cls_log($a, 'activated', 'one.example.com'); cls_log($a, 'activated', 'two.example.com');
$b = cls_create_license(array('plugin' => 'notebook', 'email' => 'restore-b@example.com'));
update_post_meta($b, '_license_status', 'revoked'); cls_log($b, 'revoked'); wp_update_post(array('ID' => $b, 'post_author' => $owner));
$c = cls_create_license(array('plugin' => 'notebook', 'email' => 'restore-c@example.com'));
wp_trash_post($c);
$keys = array(); foreach (array($a, $b, $c) as $id) { $keys[] = get_post_meta($id, '_license_key', true); }
echo wp_json_encode(array('ids' => array($a, $b, $c), 'keys' => $keys));
"""))
A, B, C = seed['keys']

# ---- The backup ----
original = backup()
raw = json.dumps(original)
mine = by_key(original, seed['keys'])
check('the backup has a format version and a checksum of its licenses', original.get('format') == 1 and len(original.get('checksum', '')) == 64, {k: original.get(k) for k in ('format', 'checksum')})
check('the backup includes trashed licenses and the owner\'s email', len(mine) == 3 and mine[C]['status'] == 'trash' and mine[A]['owner_email'] == 'restore-owner@example.com', {k: (v['status'], v['owner_email']) for k, v in mine.items()})
check('the backup has no signing key', 'cls_signing_secret' not in raw and php("echo get_option('cls_signing_secret');") not in raw, '')
p = plan(raw)
check('dry run on the same store: everything is already here, nothing new', p['new'] == 0 and p['conflict'] == 0 and p['same'] == len(original['licenses']), p)

# ---- A store that lost licenses, and changed one ----
php("$a = cls_find_license('%s'); update_post_meta($a, '_license_expires', '2099-01-01');" % A)
php("wp_delete_post(%d, true); wp_delete_post(%d, true);" % (seed['ids'][1], seed['ids'][2]))
php("$u = get_user_by('email', 'restore-owner@example.com'); require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user($u->ID); wp_insert_user(array('user_login' => 'restore_owner2', 'user_pass' => 'x-pass-123', 'user_email' => 'restore-owner@example.com', 'role' => 'subscriber'));")
p = plan(raw)
check('dry run: lost licenses are new, the changed one is a conflict', p['new'] == 2 and p['conflict'] == 1, p)
check('the dry run changes nothing', php("echo (cls_find_license('%s') || cls_find_license('%s')) ? 'changed' : 'same';" % (B, C)) == 'same', '')

# ---- Restore through Setup ----
r = upload(raw)
page = admin.get(SETUP).text
check('upload: Setup shows the dry run with a Restore button, before anything changes', 'cls_restore_apply' in page and 'Restore 2 licenses' in page and B not in by_key(backup(), [B]), r.headers.get('Location'))
check('upload: the conflicting key is named', A in page, '')
r = confirm()
check('restore: reports what it added and left out', 'cls_restored=2' in r.headers.get('Location', '') and 'cls_skipped=%d#' % (len(original['licenses']) - 2) in r.headers.get('Location', ''), r.headers.get('Location'))
after = by_key(backup(), seed['keys'])
after_c_id = after[C]['id'] if C in after else 0
same = True
diffs = []
for key in (B, C):
    o, n = mine[key], after.get(key)
    if not n:
        diffs.append((key, 'missing')); same = False; continue
    for f in ('title', 'status', 'date', 'owner_email'):
        if o[f] != n[f]: diffs.append((key, f, o[f], n[f])); same = False
    om = dict(o['meta']); nm = dict(n['meta'])
    ol, nl = om.pop('_license_log', []), nm.pop('_license_log', [])
    if om != nm: diffs.append((key, 'meta', om, nm)); same = False
    if nl[1:] != ol or nl[0]['event'] != 'restored': diffs.append((key, 'log', ol, nl)); same = False
check('restored licenses match the backup: key, sites, status, dates, plan, owner, log (plus a "restored" entry)', same, diffs)
check('a trashed license comes back in the trash', after.get(C, {}).get('status') == 'trash', after.get(C, {}).get('status'))
check('the owner is found again by email, under the new account', php("echo (int) get_post_field('post_author', cls_find_license('%s')) === (int) get_user_by('email', 'restore-owner@example.com')->ID ? 'ok' : 'no';" % B) == 'ok', '')
check('the license that was different here is left as it is here', php("echo get_post_meta(cls_find_license('%s'), '_license_expires', true);" % A) == '2099-01-01', '')
check('the pending upload is gone after restoring', 'cls_restore_apply' not in admin.get(SETUP).text, '')
code = requests.post(API + 'verify', json=dict(license_key=B, email='restore-b@example.com', domain='x.example.com', plugin='notebook'))
check('a restored license answers the API as before (revoked stays revoked)', code.json().get('status') == 'revoked', code.text[:200])

# ---- Restoring twice never overwrites ----
php("update_post_meta(cls_find_license('%s'), '_license_email', 'changed-after@example.com');" % B)
upload(raw); r = confirm()
check('restoring the same backup again adds nothing and changes nothing', 'cls_restored=0' in r.headers.get('Location', '') and php("echo get_post_meta(cls_find_license('%s'), '_license_email', true);" % B) == 'changed-after@example.com', r.headers.get('Location'))

# ---- Files that must not restore ----
php("wp_delete_post(%d, true);" % after_c_id)
bad = json.loads(raw); bad['licenses'][-1]['meta']['_license_domains'] = ['evil.example.com']
r = upload(json.dumps(bad))
check('an edited backup (checksum does not match) is refused before the dry run', 'restore_error' in r.headers.get('Location', '') and 'cls_restore_apply' not in admin.get(SETUP).text, r.headers.get('Location'))
newer = json.loads(raw); newer['format'] = 99
check('a backup from a newer format is refused', plan(json.dumps(newer)) == 'cls_restore_newer', '')
check('a file that is not a backup is refused', plan(json.dumps({'hello': 'world'})) == 'cls_restore_not_backup', '')
old = json.loads(raw); old.pop('format'); old.pop('checksum')
check('a backup from before format 1 (no checksum) still restores', plan(json.dumps(old)).get('new') == 1, '')
dup = json.loads(raw); dup.pop('format'); dup.pop('checksum'); dup['licenses'].append(dict(dup['licenses'][-1]))
check('a key twice in one file is left out as unreadable', plan(json.dumps(dup)).get('invalid', 0) >= 1, '')

# ---- Only administrators ----
php("if (!get_user_by('login', 'restore_editor')) { wp_insert_user(array('user_login' => 'restore_editor', 'user_pass' => 'ed-pass-123', 'user_email' => 'restore_editor@example.com', 'role' => 'editor')); }")
ed = session('restore_editor', 'ed-pass-123')
r1 = upload(raw, ed, 'restore_editor'); r2 = confirm(ed, 'restore_editor')
check('editors cannot check or restore backups, even with valid nonces', r1.status_code == 403 and r2.status_code == 403 and C not in by_key(backup(), [C]), (r1.status_code, r2.status_code))
r = requests.post(ADMIN_POST, data={'action': 'cls_restore_check'}, files={'cls_backup': ('b.json', raw, 'application/json')}, allow_redirects=False)
check('logged out: restore is refused', C not in by_key(backup(), [C]), r.status_code)

print('%d/%d passed' % (sum(ok for _, ok in results), len(results)))
sys.exit(0 if all(ok for _, ok in results) else 1)
