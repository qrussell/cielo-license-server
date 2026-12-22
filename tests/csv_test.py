"""Cielo License Server CSV download and import: licenses as a spreadsheet, and
licenses brought in from CSV files of this or other license plugins, through the
same dry run as Restore. Run after setup-site.sh, like api_test.py."""
import csv, io, json, os, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
SETUP = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-csv.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-csv.php'], capture_output=True, text=True).stdout.strip()
def session(login, password):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))
admin = session('admin', 'admin-pass-123')
def download(s=admin, login='admin'):
    return s.post(ADMIN_POST, data={'action': 'cls_export_csv', 'cls_nonce': nonce_for(login, s, 'cls_export_csv')}, allow_redirects=False)
def upload(text, plugin='', plan='paid'):
    return admin.post(ADMIN_POST, data={'action': 'cls_restore_check', 'cls_nonce': nonce_for('admin', admin, 'cls_restore_check'), 'cls_csv_plugin': plugin, 'cls_csv_plan': plan}, files={'cls_backup': ('licenses.csv', text, 'text/csv')}, allow_redirects=False)
def confirm():
    return admin.post(ADMIN_POST, data={'action': 'cls_restore_apply', 'cls_nonce': nonce_for('admin', admin, 'cls_restore_apply')}, allow_redirects=False)
def cancel():
    return admin.post(ADMIN_POST, data={'action': 'cls_restore_cancel', 'cls_nonce': nonce_for('admin', admin, 'cls_restore_cancel')}, allow_redirects=False)
def plan_counts():
    return json.loads(php("$u = get_user_by('login','admin'); wp_set_current_user($u->ID); $d = CLS_Restore::pending(); $p = $d ? CLS_Restore::plan($d) : null; echo wp_json_encode($p ? array_map('count', $p) : null);"))
def lic_by_key(k):
    return json.loads(php("$id = cls_find_license('%s'); echo $id ? wp_json_encode(cls_license($id)) : 'null';" % k))

# ---- Download ----
a = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'csv-a@example.com', 'max_domains' => 2)); update_post_meta($id, '_license_domains', array('csv-one.example.org', 'csv-two.example.org')); update_post_meta($id, '_license_expires', '2031-05-06'); echo $id;"))
b = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'csv-b@example.com')); update_post_meta($id, '_license_plan', '=HYPERLINK(\"x\")'); echo $id;"))
ka, kb = (php("echo get_post_meta(%d, '_license_key', true);" % i) for i in (a, b))
r = download()
check('Setup offers the CSV download', 'cls_export_csv' in admin.get(SETUP).text, '')
check('the download is a CSV file', r.status_code == 200 and 'text/csv' in r.headers.get('Content-Type', '') and '.csv' in r.headers.get('Content-Disposition', ''), r.headers)
rows = list(csv.reader(io.StringIO(r.text)))
head = rows[0]
check('it has a header row with the documented columns', head == ['key', 'email', 'plugin', 'plan', 'kind', 'status', 'expires', 'max_sites', 'sites', 'created'], head)
row_a = next((x for x in rows if x[0] == ka), None)
check('each license is a row with its sites, end date and site limit', row_a and row_a[1] == 'csv-a@example.com' and row_a[6] == '2031-05-06' and row_a[7] == '2' and row_a[8] == 'csv-one.example.org csv-two.example.org', row_a)
row_b = next((x for x in rows if x[0] == kb), None)
check('a cell that would start a spreadsheet formula is made safe', row_b and row_b[3].startswith("'="), row_b)
php("$u = get_user_by('login','admin'); wp_set_current_user($u->ID);")
check('the download is in the audit log', 'cls_export_csv' in php("echo wp_json_encode(CLS_Audit::entries(array('limit' => 5)));"), '')
php("if (!get_user_by('login','csv-editor')) { wp_insert_user(array('user_login'=>'csv-editor','user_pass'=>'csv-pass-123','user_email'=>'csv-editor@example.com','role'=>'editor')); }")
ed = session('csv-editor', 'csv-pass-123')
r = download(ed, 'csv-editor')
check('editors cannot download licenses as CSV', r.status_code == 403 and ka not in r.text, r.status_code)

# ---- Round trip: our own CSV restores a lost license ----
php("update_post_meta(%d, '_license_plan', 'paid');" % b)
ours = download().text
php("wp_delete_post(%d, true);" % a)
upload(ours)
p = plan_counts()
check('importing our CSV shows a dry run: the lost license is new, the rest already here', p and p['new'] == 1 and p['conflict'] == 0, p)
t = admin.get(SETUP).text
check('the dry run says it is a CSV file', 'CSV file with' in t, '')
check('nothing changes before confirming', lic_by_key(ka) is None, '')
confirm()
la = lic_by_key(ka)
check('confirming brings the license back with its sites, end date, limit and email', la and la['domains'] == ['csv-one.example.org', 'csv-two.example.org'] and la['expires'] == '2031-05-06' and la['max_domains'] == 2 and la['email'] == 'csv-a@example.com', la)

# ---- Other plugins' exports ----
uid = php("echo get_user_by('login','admin')->ID;")
admin_email = php("echo get_user_by('login','admin')->user_email;")
lmfwc = 'id,order_id,product_id,user_id,license_key,expires_at,valid_for,source,status,times_activated,times_activated_max,created_at\n' \
        '7,101,55,%s,LMFWC-AAAA-BBBB-0001,2030-02-03 00:00:00,,1,3,0,3,2025-01-02 03:04:05\n' \
        '8,102,55,,LMFWC-AAAA-BBBB-0002,,,1,5,0,1,2025-01-02 03:04:05\n' % uid
upload(lmfwc, plugin='notebook', plan='paid')
check('a License Manager for WooCommerce export is read (2 new)', plan_counts() and plan_counts()['new'] == 2, plan_counts())
confirm()
l1, l2 = lic_by_key('LMFWC-AAAA-BBBB-0001'), lic_by_key('LMFWC-AAAA-BBBB-0002')
check('its columns map: end date, site limit, plugin and plan chosen on import', l1 and l1['expires'] == '2030-02-03' and l1['max_domains'] == 3 and l1['plugin'] == 'notebook' and l1['plan'] == 'paid', l1)
check('a user id becomes the owner email', l1 and l1['email'] == admin_email.lower(), l1 and l1['email'])
check('a disabled license comes in revoked', l2 and l2['status'] == 'revoked', l2 and l2['status'])
edd = '"License Key";"Customer Email";"Expiration";"Activation Limit";"Sites";"Status"\n' \
      '"EDDSL0000000000000001";"edd-buyer@example.com";"lifetime";"0";"https://www.edd-site.example.org/shop, edd-two.example.org";"active"\n' \
      '"EDDSL0000000000000002";"edd-buyer@example.com";"2029-12-31";"1";"";"expired"\n'
upload(edd, plugin='notebook')
confirm()
e1, e2 = lic_by_key('EDDSL0000000000000001'), lic_by_key('EDDSL0000000000000002')
check('an Easy Digital Downloads export with ; and spaced headers is read', e1 and e1['email'] == 'edd-buyer@example.com' and e1['expires'] == '' and e1['domains'] == ['edd-site.example.org', 'edd-two.example.org'], e1)
check('its expired license stays expired', e2 and e2['status'] == 'expired' and e2['expires'] == '2029-12-31', e2)
upload('key,email\nNOPLUGIN000000000001,x@example.com\n')
check('rows that name no plugin, with none chosen, are left out', plan_counts() and plan_counts()['invalid'] == 1 and plan_counts()['new'] == 0, plan_counts())
cancel()
r = upload('email,name\nx@example.com,X\n')
t = admin.get(SETUP).text
check('a CSV without a key column is refused with a reason', 'no license key column' in t and plan_counts() is None, '')
upload('key,email,plugin\n%s,someone-else@example.com,notebook\n' % ka)
check('a key already here is never changed by an import', plan_counts() and plan_counts()['conflict'] == 1, plan_counts())
confirm()
check('after confirming, that license still has its own email', lic_by_key(ka)['email'] == 'csv-a@example.com', '')

php("foreach (array('%s','%s','LMFWC-AAAA-BBBB-0001','LMFWC-AAAA-BBBB-0002','EDDSL0000000000000001','EDDSL0000000000000002') as $k) { $i = cls_find_license($k); if ($i) wp_delete_post($i, true); }" % (ka, kb))
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
