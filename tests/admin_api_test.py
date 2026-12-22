"""Cielo License Server management API (cielo-licenses/v1/admin/...): only for users
with the license capability, signed in with an application password; every change
is audit-logged. Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/admin/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-aapi.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-aapi.php'], capture_output=True, text=True).stdout.strip()
def app_password(login):
    return php("$u = get_user_by('login', '%s'); list($pw) = WP_Application_Passwords::create_new_application_password($u->ID, array('name' => 'test ' . microtime())); echo $pw;" % login)
php("if (!get_user_by('login','aapi-editor')) { wp_insert_user(array('user_login'=>'aapi-editor','user_pass'=>'aapi-pass-123','user_email'=>'aapi-editor@example.com','role'=>'editor')); }")
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
ADMIN = ('admin', app_password('admin'))
EDITOR = ('aapi-editor', app_password('aapi-editor'))
def call(method, path, auth=ADMIN, **kw):
    r = requests.request(method, API + path, auth=auth, **kw)
    try: return r.status_code, r.json(), r
    except Exception: return r.status_code, None, r

# ---- Who may call ----
code, body, _ = call('GET', 'licenses', auth=None)
check('without signing in the API refuses (401)', code == 401, code)
code, body, _ = call('GET', 'licenses', auth=EDITOR)
check('an editor is refused (403)', code == 403, code)
code, body, _ = call('GET', 'licenses', auth=('admin', 'wrong pass word here'))
check('a wrong application password is refused', code in (401, 403), code)

# ---- Create, read, find ----
code, made, _ = call('POST', 'licenses', json={'plugin': 'notebook', 'email': 'AAPI-One@Example.com', 'expires': '+1 year', 'max_sites': 3, 'kind': 'paid', 'plan': 'paid', 'notes': 'From the API'})
check('POST licenses makes a license (201) with the fields given', code == 201 and made['email'] == 'aapi-one@example.com' and made['max_sites'] == 3 and made['kind'] == 'paid' and len(made['expires']) == 10 and made['key'].startswith('CIELO-'), (code, made))
lid = made['id'] if made else 0
code, body, _ = call('POST', 'licenses', json={'plugin': 'no-such-plugin', 'email': 'x@example.com'})
check('an unknown plugin or bad email is refused (400)', code == 400, code)
code, body, _ = call('POST', 'licenses', json={'plugin': 'notebook', 'email': 'x@example.com', 'expires': 'someday maybe'})
check('a bad end date is refused (400)', code == 400, code)
code, body, _ = call('GET', 'licenses/%d' % lid)
check('GET licenses/{id} reads it, with notes and sites', code == 200 and body['notes'] == 'From the API' and body['sites'] == [], body)
code, body, _ = call('GET', 'licenses/999999')
check('an unknown id is 404', code == 404, code)
code, body, r = call('GET', 'licenses', params={'search': made['key']})
check('search by key finds it', code == 200 and [x['id'] for x in body] == [lid], body)
code, body, r = call('GET', 'licenses', params={'email': 'aapi-one@example.com', 'plugin': 'notebook', 'status': 'active'})
check('filters by email, plugin and status combine', code == 200 and lid in [x['id'] for x in body], body)
code, body, r = call('GET', 'licenses', params={'per_page': 1})
check('lists are paged, with totals in headers', code == 200 and len(body) == 1 and int(r.headers.get('X-WP-Total', 0)) >= 1, r.headers.get('X-WP-Total'))

# ---- Change ----
code, body, _ = call('PATCH', 'licenses/%d' % lid, json={'expires': '2032-03-04', 'max_sites': 5, 'notes': ''})
check('PATCH changes only the fields given', code == 200 and body['expires'] == '2032-03-04' and body['max_sites'] == 5 and body['notes'] == '' and body['kind'] == 'paid', body)
code, body, _ = call('PATCH', 'licenses/%d' % lid, json={'status': 'gone'})
check('a bad status is refused', code == 400, code)
code, body, _ = call('POST', 'licenses/%d/revoke' % lid)
check('revoke turns the license off', code == 200 and body['status'] == 'revoked', body)
code, body, _ = call('PATCH', 'licenses/%d' % lid, json={'expires': 'lifetime', 'status': 'active'})
check('lifetime and active again', code == 200 and body['expires'] == 'lifetime' and body['status'] == 'active', body)
old = made['key']
code, body, _ = call('POST', 'licenses/%d/new-key' % lid)
check('new-key replaces the key and lists the old one', code == 200 and body['key'] != old and old in body['old_keys'], body)
code, body, _ = call('POST', 'licenses/%d/send' % lid)
check('send emails the key', code == 200 and body.get('sent') is True, body)
e = json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d, 'limit' => 20)));" % lid))
acts = [x['action'] for x in e]
uid = int(php("echo get_user_by('login','admin')->ID;"))
check('every API change is in the audit log under the calling user', all(a in acts for a in ('create', 'edit', 'new_key', 'send')) and all(x['user_id'] == uid for x in e), acts)
code, body, _ = call('PATCH', 'licenses/%d' % lid, auth=EDITOR, json={'status': 'revoked'})
check('an editor cannot change a license', code == 403 and php("echo get_post_meta(%d, '_license_status', true);" % lid) == 'active', code)

# ---- Stats ----
code, body, _ = call('GET', 'stats')
check('stats counts licenses per plugin and status, and installations', code == 200 and body['licenses'].get('notebook', {}).get('active', 0) >= 1 and 'installations' in body, body)

# ---- Rate limit ----
php("$u = get_user_by('login','admin'); for ($i = 0; $i < CLS_Admin_API::LIMIT; $i++) { cls_rate_limit('admin-api-' . $u->ID, CLS_Admin_API::LIMIT, 600); }")
code, body, _ = call('GET', 'stats')
check('the API has its own rate limit per user (429)', code == 429, code)
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
code, body, _ = requests.post(SITE + '/wp-json/cielo-licenses/v1/verify', json={'license_key': 'x'}).status_code, None, None
check('the public License API is untouched by it', code == 200, code)

php("wp_delete_post(%d, true);" % lid)
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
