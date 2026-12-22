"""Cielo License Server: find licenses (search by key, email or site, filters) and
issue a new key when one leaked. The old key answers "replaced" for 30 days and
never learns the new key. Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-find.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-find.php'], capture_output=True, text=True).stdout.strip()
def api(action, **body):
    r = requests.post(API + action, json=body)
    try: return r.status_code, r.json()
    except Exception: return r.status_code, {}
def session(login, pw):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': pw, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
# Saves a license the way its screen does, as user 1.
def save(lid, fields):
    return php("wp_set_current_user(1); $_POST = json_decode('%s', true); $_POST['cielo_license_nonce'] = wp_create_nonce('cielo_save_license'); CLS_Admin::save(%d, get_post(%d)); echo 'saved';" % (json.dumps(fields).replace("'", "\\'"), lid, lid))
def key_of(lid):
    return php("echo get_post_meta(%d, '_license_key', true);" % lid)
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")

# ---- Issue a new key ----
lid = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'find-owner@example.com', 'max_domains' => 2)); echo $id;"))
old = key_of(lid)
base = dict(email='find-owner@example.com', plugin='notebook', version='1.0.0')
code, r = api('activate', license_key=old, domain='leaky-shop.example.org', **base)
check('the license is active on a site with its first key', r.get('status') == 'valid', r)
fields = {'cielo_license_email': 'find-owner@example.com', 'cielo_license_plugin': 'notebook', 'cielo_license_plan': 'free', 'cielo_license_kind': 'free', 'cielo_license_status': 'active', 'cielo_license_expires': '', 'cielo_license_max': '2'}
save(lid, fields)
check('saving the license without the box keeps its key', key_of(lid) == old, key_of(lid))
save(lid, dict(fields, cielo_license_new_key='1', cielo_license_send='1'))
new = key_of(lid)
check('"Issue a new key" gives the license a different key in the same format', new != old and new.startswith('CIELO-') and len(new) == len(old), (old, new))
lic = json.loads(php("echo wp_json_encode(cls_license(%d));" % lid))
check('the license keeps its sites, plan and owner', lic['domains'] == ['leaky-shop.example.org'] and lic['plan'] == 'free' and lic['email'] == 'find-owner@example.com', lic)
log = ROOT + '/site/wp-content/mail.log'
mails = [json.loads(l) for l in open(log)] if os.path.exists(log) else []
mail = next((m['message'] for m in reversed(mails) if m['to'] == 'find-owner@example.com'), '')
check('with "Email the key", the owner gets the new key', new in mail and old not in mail, mail[:200])
code, r = api('verify', license_key=old, domain='leaky-shop.example.org', **base)
check('the old key answers "replaced", with when the notice ends', r.get('status') == 'replaced' and len(r.get('until', '')) == 10, r)
check('the "replaced" answer never names the new key', new not in json.dumps(r), r)
check('the "replaced" answer is signed, so plugins trust it', bool(r.get('signature')), list(r.keys()))
code, r = api('activate', license_key=old, domain='thief.example.net', **base)
check('the old key cannot activate a new site', r.get('status') == 'replaced' and 'thief.example.net' not in json.loads(php("echo wp_json_encode(cls_license(%d)['domains']);" % lid)), r)
code, r = api('update', license_key=old, domain='leaky-shop.example.org', **base)
check('the old key gets no licensed download', r.get('status') != 'ok' and new not in json.dumps(r), r)
code, r = api('verify', license_key=new, domain='leaky-shop.example.org', **base)
check('the new key is valid on the same site, with no new activation needed', r.get('status') == 'valid', r)
php("$k = cls_old_keys(%d); $k['%s'] = time() - 1; update_post_meta(%d, '_license_old_keys', $k);" % (lid, old, lid))
code, r = api('verify', license_key=old, domain='leaky-shop.example.org', **base)
check('after 30 days the old key is simply not found', r.get('status') == 'invalid', r)
e = json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d, 'limit' => 5)));" % lid))
check('the audit log records the new key, with the key it replaced', any(x['action'] == 'new_key' and x['detail'].get('old_key') == old for x in e), [x['action'] for x in e])
page = session('admin', 'admin-pass-123').get(SITE + '/wp-admin/post.php?post=%d&action=edit' % lid).text
check('the license screen offers a new key and lists replaced keys', 'cielo_license_new_key' in page and old in page, '')
fresh = int(php("wp_set_current_user(1); echo wp_insert_post(array('post_type' => 'cielo_license', 'post_status' => 'publish', 'post_title' => 'by hand'));"))
save(fresh, dict(fields, cielo_license_email='find-hand@example.com', cielo_license_new_key='1'))
check('a license being made gets one key, not a replaced one', key_of(fresh) and php("echo count(cls_old_keys(%d));" % fresh) == '0', '')
code, r = api('verify', license_key='CIELO-"%', domain='x.example.org', **base)
check('odd characters in a key are not searched for as old keys', r.get('status') == 'invalid', r)

# ---- Find licenses ----
php("update_post_meta(%d, '_license_kind', 'paid'); update_post_meta(%d, '_license_status', 'revoked');" % (fresh, fresh))
admin = session('admin', 'admin-pass-123')
def listed(**q):
    t = admin.get(SITE + '/wp-admin/edit.php', params=dict(post_type='cielo_license', post_status='all', **q)).text
    return t
t = listed(s=new)
check('searching for a key finds its license', 'post-%d"' % lid in t and 'post-%d"' % fresh not in t, '')
t = listed(s=old)
check('searching for a replaced key finds the license it was replaced on', 'post-%d"' % lid in t, '')
t = listed(s='FIND-OWNER@Example.com')
check('searching for an email finds its licenses, in any case', 'post-%d"' % lid in t and 'post-%d"' % fresh not in t, '')
t = listed(s='leaky-shop')
check('searching for part of a site finds the license active there', 'post-%d"' % lid in t and 'post-%d"' % fresh not in t, '')
check('the search box keeps the search', 'value="leaky-shop"' in t, '')
t = listed(s='nothing-matches-this-zz')
check('a search that matches nothing lists nothing', 'post-%d"' % lid not in t and 'no-items' in t, '')
t = listed(cls_state='revoked')
check('the Revoked filter lists revoked licenses only', 'post-%d"' % fresh in t and 'post-%d"' % lid not in t, '')
t = listed(cls_state='active', cls_kind='free')
check('the Active and Free filters combine', 'post-%d"' % lid in t and 'post-%d"' % fresh not in t, '')
t = listed(cls_kind='paid', s='find-hand')
check('a filter and a search combine', 'post-%d"' % fresh in t and 'post-%d"' % lid not in t, '')
php("update_post_meta(%d, '_license_expires', '2001-01-01');" % lid)
t = listed(cls_state='ended')
check('the Ended filter lists licenses past their end date', 'post-%d"' % lid in t and 'post-%d"' % fresh not in t, '')
check('the list has Plugin, Status and Kind filters', all(n in t for n in ('name="cls_plugin"', 'name="cls_state"', 'name="cls_kind"')), '')

# ---- Only administrators ----
php("if (!get_user_by('login','find-editor')) { wp_insert_user(array('user_login'=>'find-editor','user_pass'=>'find-pass-123','user_email'=>'find-editor@example.com','role'=>'editor')); }")
ed = session('find-editor', 'find-pass-123')
r = ed.get(SITE + '/wp-admin/edit.php', params=dict(post_type='cielo_license', s=new))
check('editors cannot search licenses', new not in r.text and 'post-%d"' % lid not in r.text, r.status_code)
before = key_of(lid)
php("$u = get_user_by('login','find-editor'); wp_set_current_user($u->ID); $_POST = array('cielo_license_new_key' => '1', 'cielo_license_nonce' => wp_create_nonce('cielo_save_license')); CLS_Admin::save(%d, get_post(%d));" % (lid, lid))
check('editors cannot issue a new key', key_of(lid) == before, '')

php("wp_delete_post(%d, true); wp_delete_post(%d, true);" % (lid, fresh))
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
