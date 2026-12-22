"""Cielo License Server audit log: what administrators do to licenses and the store
is kept with who did it, for a year, and shows in the privacy tools.
Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-audit.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-audit.php'], capture_output=True, text=True).stdout.strip()
def entries(lid=0):
    return json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d, 'limit' => 50)));" % lid))
def session(login, pw):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': pw, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))
# Saves a license the way its screen does, as user 1.
def save(lid, fields):
    post = dict(fields); post['cielo_license_nonce'] = '__NONCE__'
    return php("wp_set_current_user(1); $_POST = json_decode('%s', true); $_POST['cielo_license_nonce'] = wp_create_nonce('cielo_save_license'); CLS_Admin::save(%d, get_post(%d)); echo 'saved';" % (json.dumps(post).replace("'", "\\'"), lid, lid))

# ---- The table ----
php("global $wpdb; $wpdb->query('DROP TABLE IF EXISTS ' . CLS_Audit::table()); update_option('cls_data_version', 5); cls_upgrade();")
v = php("global $wpdb; echo $wpdb->get_var(\"SHOW TABLES LIKE '\" . CLS_Audit::table() . \"'\") ? get_option('cls_data_version') : 'none';")
check('updating adds the audit table (data version 6 or later)', v.isdigit() and int(v) >= 6, v)

# ---- License changes ----
lid = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'audit-owner@example.com', 'max_domains' => 2)); update_post_meta($id, '_license_domains', array('one.example.com', 'two.example.com')); echo $id;"))
check('licenses made by sign-up, orders or code are not logged as admin changes', entries(lid) == [], entries(lid))
base = {'cielo_license_email': 'audit-owner@example.com', 'cielo_license_plugin': 'notebook', 'cielo_license_plan': 'free', 'cielo_license_kind': 'free', 'cielo_license_status': 'active', 'cielo_license_expires': '', 'cielo_license_max': '2'}
save(lid, dict(base, cielo_license_status='revoked', cielo_license_expires='2031-01-02'))
e = entries(lid)
check('an edit is logged with who made it and only the fields that changed', len(e) == 1 and e[0]['action'] == 'edit' and e[0]['user_id'] == 1 and e[0]['detail'].get('status') == ['active', 'revoked'] and e[0]['detail'].get('expires') == ['', '2031-01-02'] and 'email' not in e[0]['detail'], e)
save(lid, dict(base, cielo_license_status='revoked', cielo_license_expires='2031-01-02'))
check('saving without changes adds nothing', len(entries(lid)) == 1, entries(lid))
save(lid, dict(base, cielo_license_status='revoked', cielo_license_expires='2031-01-02', cielo_license_free=['two.example.com']))
e = entries(lid)
check('freeing a site is logged with the sites before and after', e[0]['detail'].get('domains') == [['one.example.com', 'two.example.com'], ['one.example.com']], e[0])
save(lid, dict(base, cielo_license_status='revoked', cielo_license_expires='2031-01-02', cielo_license_send='1'))
check('emailing the key from the license screen is logged', entries(lid)[0]['action'] == 'send', entries(lid)[0])
new = int(php("wp_set_current_user(1); echo wp_insert_post(array('post_type' => 'cielo_license', 'post_status' => 'publish', 'post_title' => 'by hand'));"))
save(new, dict(base, cielo_license_email='audit-hand@example.com'))
check('a license made by hand is logged as made, with its fields', entries(new) and entries(new)[0]['action'] == 'create' and entries(new)[0]['detail'].get('email') == ['', 'audit-hand@example.com'], entries(new))
php("wp_set_current_user(1); wp_trash_post(%d); wp_untrash_post(%d);" % (new, new))
check('trashing and taking out of the trash are logged', [x['action'] for x in entries(new)][:2] == ['untrash', 'trash'], [x['action'] for x in entries(new)])
php("wp_set_current_user(1); wp_delete_post(%d, true);" % new)
check('deleting is logged with the key and email, after the license is gone', entries(new)[0]['action'] == 'delete' and entries(new)[0]['detail'].get('email') == 'audit-hand@example.com', entries(new)[0])
other = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'audit-cron@example.com'));"))
php("wp_trash_post(%d);" % other)
check('changes with no one signed in (scheduled tasks) are not logged as admin changes', entries(other) == [], entries(other))

# ---- Store actions ----
admin = session('admin', 'admin-pass-123')
before = len(entries())
admin.post(ADMIN_POST, data={'action': 'cls_backup_licenses', 'cls_nonce': nonce_for('admin', admin, 'cls_backup_licenses')})
admin.post(ADMIN_POST, data={'action': 'cls_backup_key', 'cls_nonce': nonce_for('admin', admin, 'cls_backup_key')})
latest = [x['action'] for x in entries()[:2]]
check('downloading the licenses and key backups is logged with the administrator', latest == ['cls_backup_key', 'cls_backup_licenses'] and all(x['user_id'] == 1 for x in entries()[:2]), latest)
php("if (!get_user_by('login', 'audit_editor')) { wp_insert_user(array('user_login' => 'audit_editor', 'user_pass' => 'ed-pass-123', 'user_email' => 'audit_editor@example.com', 'role' => 'editor')); }")
ed = session('audit_editor', 'ed-pass-123')
n = len(entries())
ed.post(ADMIN_POST, data={'action': 'cls_backup_key', 'cls_nonce': nonce_for('audit_editor', ed, 'cls_backup_key')})
check('refused attempts by others are not logged as done', len(entries()) == n, entries()[:1])
admin.post(ADMIN_POST, data={'action': 'cls_backup_key', 'cls_nonce': 'wrong'})
check('a request with a bad nonce is not logged', len(entries()) == n, entries()[:1])

# ---- Screens ----
page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-audit').text
check('Licenses > Audit log lists entries with who and what', 'Signing key backup downloaded' in page and 'status: active → revoked' in page, '')
check('the license screen shows its changes by administrators', 'Changes by administrators' in admin.get(SITE + '/wp-admin/post.php?post=%d&action=edit' % lid).text, '')
check('editors cannot open the audit log', 'Signing key backup downloaded' not in ed.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-audit').text, '')

# ---- A year, then gone ----
php("global $wpdb; $wpdb->insert(CLS_Audit::table(), array('at' => time() - 400 * DAY_IN_SECONDS, 'user_id' => 1, 'license_id' => %d, 'action' => 'edit', 'detail' => '{}'));" % lid)
removed = php("echo CLS_Audit::purge();")
check('entries older than a year are removed by the daily clean-up; newer ones stay', removed == '1' and len(entries(lid)) == 3, (removed, len(entries(lid))))
check('the daily clean-up is scheduled', php("CLS_Audit::schedule(); echo wp_next_scheduled('cls_audit_purge') ? 'yes' : 'no';") == 'yes', '')

# ---- Privacy tools ----
exp = json.loads(php("echo wp_json_encode(CLS_Privacy::export('audit-owner@example.com'));"))
groups = [i['group_id'] for i in exp['data']]
check('Export Personal Data includes the changes made to the person\'s licenses', groups.count('cielo-license-audit') == 3, groups)
php("CLS_Privacy::erase('audit-owner@example.com');")
e = entries(lid)
check('Erase Personal Data removes what changed but keeps who did what and when', all(x['detail'] == {'erased': True} for x in e) and [x['action'] for x in e][-1] == 'edit' and all(x['user_id'] == 1 for x in e), e)

print('%d/%d passed' % (sum(ok for _, ok in results), len(results)))
sys.exit(0 if all(ok for _, ok in results) else 1)
