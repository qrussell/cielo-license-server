"""Cielo License Server bulk actions on the license list: revoke, turn back on,
extend, change plan and email the key. Each asks to confirm first and is logged.
Run after setup-site.sh, like api_test.py."""
import json, os, re, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-bulk.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-bulk.php'], capture_output=True, text=True).stdout.strip()
def session(login, pw):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': pw, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def lic(i):
    return json.loads(php("echo wp_json_encode(cls_license(%d));" % i))
def audit(i):
    return json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d, 'limit' => 10)));" % i))
LIST = SITE + '/wp-admin/edit.php?post_type=cielo_license'
def choose(s, action, ids):
    page = s.get(LIST).text
    m = re.search(r'name="_wpnonce" value="([0-9a-f]+)"', page)
    params = [('post_type', 'cielo_license'), ('action', action), ('_wpnonce', m.group(1) if m else '')] + [('post[]', str(i)) for i in ids]
    return s.get(SITE + '/wp-admin/edit.php', params=params)
def confirm(s, page, **extra):
    m = re.search(r'name="cls_nonce" value="([0-9a-f]+)"', page)
    data = dict(action='cls_bulk_apply', cls_nonce=m.group(1) if m else '', **extra)
    return s.post(SITE + '/wp-admin/admin-post.php', data=data, allow_redirects=False)

mk = lambda email, expires, plan='free': int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => '%s')); update_post_meta($id, '_license_expires', '%s'); update_post_meta($id, '_license_plan', '%s'); echo $id;" % (email, expires, plan)))
a = mk('bulk-a@example.com', '2030-01-15')
b = mk('bulk-b@example.com', '2001-01-01')
php("update_post_meta(%d, '_license_status', 'expired');" % b)
c = mk('bulk-c@example.com', '')
admin = session('admin', 'admin-pass-123')

check('the license list offers the bulk actions', all(x in admin.get(LIST).text for x in ('value="cls_revoke"', 'value="cls_extend"', 'value="cls_plan"', 'value="cls_send"', 'value="cls_activate"')), '')

# ---- Revoke, with confirmation ----
r = choose(admin, 'cls_revoke', [a, c])
check('choosing a bulk action shows a confirm screen with the chosen licenses', 'page=cls-bulk' in r.url and 'bulk-a@example.com' in r.text and 'bulk-c@example.com' in r.text and 'bulk-b@example.com' not in r.text, r.url)
check('nothing changes before confirming', lic(a)['status'] == 'active' and lic(c)['status'] == 'active', '')
r2 = confirm(admin, r.text)
check('without ticking the box nothing changes', lic(a)['status'] == 'active' and 'cls-bulk' in r2.headers.get('Location', ''), r2.headers.get('Location'))
r2 = confirm(admin, r.text, cls_confirm='1')
check('confirming revokes the chosen licenses', lic(a)['status'] == 'revoked' and lic(c)['status'] == 'revoked' and lic(b)['status'] == 'expired', '')
check('the list says how many changed', 'cls_bulk_changed=2' in r2.headers.get('Location', '') and '2 licenses changed' in admin.get(r2.headers['Location']).text, r2.headers.get('Location'))
e = audit(a)
check('each license changed is in the audit log as a bulk change, with before and after', e and e[0]['action'] == 'bulk' and e[0]['detail'].get('status') == ['active', 'revoked'] and e[0]['user_id'] == 1, e[:1])
check('confirming twice does nothing more (the choice is used once)', confirm(admin, r.text, cls_confirm='1').headers.get('Location', '').endswith('post_type=cielo_license') and len(audit(a)) == 1, '')
r = choose(admin, 'cls_activate', [a, b])
confirm(admin, r.text, cls_confirm='1')
check('"Turn back on" restores revoked licenses and leaves the others', lic(a)['status'] == 'active' and lic(b)['status'] == 'expired', (lic(a)['status'], lic(b)['status']))

# ---- Extend ----
r = choose(admin, 'cls_extend', [a, b, c])
check('extend asks for a term', 'name="cls_term"' in r.text, '')
r2 = confirm(admin, r.text, cls_confirm='1', cls_term='+1 year')
today = php("echo gmdate('Y-m-d', strtotime('+1 year'));")
check('extend adds the term to the end date', lic(a)['expires'] == '2031-01-15', lic(a)['expires'])
check('an ended license is extended from today and becomes active', lic(b)['expires'] == today and lic(b)['status'] == 'active', lic(b))
check('a lifetime license is left alone and counted as skipped', lic(c)['expires'] == '' and 'cls_bulk_skipped=1' in r2.headers.get('Location', ''), r2.headers.get('Location'))
r = choose(admin, 'cls_extend', [a])
confirm(admin, r.text, cls_confirm='1', cls_term='+99 years')
check('only the offered terms are accepted', lic(a)['expires'] == '2031-01-15', lic(a)['expires'])

# ---- Plan ----
php("update_post_meta(%d, '_license_includes', array('updates'));" % a)
r = choose(admin, 'cls_plan', [a, c])
check('change plan offers the plans of the chosen licenses\' plugins', 'value="notebook:paid"' in r.text, '')
confirm(admin, r.text, cls_confirm='1', cls_plan='notebook:paid')
check('change plan sets the plan and drops own includes', lic(a)['plan'] == 'paid' and php("echo get_post_meta(%d, '_license_includes', true) ? 'own' : 'plan';" % a) == 'plan', lic(a)['plan'])
r = choose(admin, 'cls_plan', [a])
confirm(admin, r.text, cls_confirm='1', cls_plan='other:paid')
check('a plan of another plugin changes nothing', lic(a)['plan'] == 'paid', '')

# ---- Send ----
log = ROOT + '/site/wp-content/mail.log'
before = len(open(log).readlines()) if os.path.exists(log) else 0
r = choose(admin, 'cls_send', [a, c])
confirm(admin, r.text, cls_confirm='1')
sent = [json.loads(l) for l in open(log).readlines()[before:]] if os.path.exists(log) else []
check('"Email the key" sends each owner their own key', sorted(m['to'] for m in sent) == ['bulk-a@example.com', 'bulk-c@example.com'] and lic(a)['key'] in next(m['message'] for m in sent if m['to'] == 'bulk-a@example.com'), [m['to'] for m in sent])
check('the emails are in the audit log', audit(c)[0]['action'] == 'send', audit(c)[:1])

# ---- Only administrators ----
php("if (!get_user_by('login','bulk-editor')) { wp_insert_user(array('user_login'=>'bulk-editor','user_pass'=>'bulk-pass-123','user_email'=>'bulk-editor@example.com','role'=>'editor')); }")
ed = session('bulk-editor', 'bulk-pass-123')
r = ed.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-bulk')
check('editors cannot open the bulk screen', 'bulk-a@example.com' not in r.text, r.status_code)
nonce = php("$u = get_user_by('login','bulk-editor'); wp_set_current_user($u->ID); echo wp_create_nonce('cls_bulk_apply');")
php("$u = get_user_by('login','bulk-editor'); set_transient('cls_bulk_' . $u->ID, array('action' => 'cls_revoke', 'ids' => array(%d)), 600);" % a)
r = ed.post(SITE + '/wp-admin/admin-post.php', data=dict(action='cls_bulk_apply', cls_nonce=nonce, cls_confirm='1'), allow_redirects=False)
check('editors cannot apply a bulk action', r.status_code == 403 and lic(a)['status'] == 'active', r.status_code)
r = choose(admin, 'cls_revoke', [a])
r2 = admin.post(SITE + '/wp-admin/admin-post.php', data=dict(action='cls_bulk_apply', cls_nonce='bad', cls_confirm='1'), allow_redirects=False)
check('a bulk action without a valid nonce is refused', lic(a)['status'] == 'active', r2.status_code)

php("foreach (array(%d, %d, %d) as $i) { wp_delete_post($i, true); }" % (a, b, c))
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
