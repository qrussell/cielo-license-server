"""Cielo License Server customer view and internal notes: one screen per email with
its licenses, sites, orders and admin changes; notes on a license that only
administrators see. Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests
from urllib.parse import quote

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-cust.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-cust.php'], capture_output=True, text=True).stdout.strip()
def session(login, pw):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': pw, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def save(lid, fields):
    return php("wp_set_current_user(1); $_POST = json_decode('%s', true); $_POST['cielo_license_nonce'] = wp_create_nonce('cielo_save_license'); CLS_Admin::save(%d, get_post(%d)); echo 'saved';" % (json.dumps(fields).replace("'", "\\'"), lid, lid))
CUST = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-customer&email='

a = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'cust-one@example.com')); update_post_meta($id, '_license_domains', array('cust-site.example.org')); echo $id;"))
b = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'cust-one@example.com'));"))
other = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'cust-two@example.com'));"))
php("wp_trash_post(%d);" % b)
fields = {'cielo_license_email': 'cust-one@example.com', 'cielo_license_plugin': 'notebook', 'cielo_license_plan': 'free', 'cielo_license_kind': 'free', 'cielo_license_status': 'active', 'cielo_license_expires': '', 'cielo_license_max': '1'}

# ---- Internal notes ----
save(a, dict(fields, cielo_license_notes='Called on 3 May <script>x</script>\nPromised a refund.'))
notes = php("echo get_post_meta(%d, '_license_notes', true);" % a)
check('notes are saved, as plain text', 'Called on 3 May' in notes and 'Promised a refund.' in notes and '<script>' not in notes, notes)
e = json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d, 'limit' => 5)));" % a))
check('a change to the notes is in the audit log', e and e[0]['detail'].get('notes', [None, ''])[1].startswith('Called on 3 May'), e[:1])
admin = session('admin', 'admin-pass-123')
check('the license screen shows the notes field', 'name="cielo_license_notes"' in admin.get(SITE + '/wp-admin/post.php?post=%d&action=edit' % a).text, '')
key = php("echo get_post_meta(%d, '_license_key', true);" % a)
code = requests.post(API + 'verify', json=dict(license_key=key, email='cust-one@example.com', domain='cust-site.example.org', plugin='notebook', version='1.0.0')).text
check('notes are never sent to sites', 'refund' not in code and 'Called on' not in code, code[:200])
mine = php("$u = get_user_by('email', 'cust-one@example.com'); echo $u ? 'account' : 'none';")
exp = php("$r = apply_filters('wp_privacy_personal_data_exporters', array()); $out = ''; foreach ($r as $e) { if (strpos($e['exporter_friendly_name'], 'icense') !== false) { $d = call_user_func($e['callback'], 'cust-one@example.com', 1); $out .= wp_json_encode($d['data']); } } echo $out;")
check('the personal data export includes the notes', 'Promised a refund.' in exp, exp[:200])
save(a, dict(fields, cielo_license_notes=''))
check('clearing the notes removes them', php("echo metadata_exists('post', %d, '_license_notes') ? 'yes' : 'no';" % a) == 'no', '')
save(a, dict(fields, cielo_license_notes='Keep this one.'))

# ---- Customer view ----
t = admin.get(CUST + quote('Cust-One@example.com')).text
check('the customer view lists every license of the email, also one in the trash', ('post=%d&' % a) in t and ('post=%d&' % b) in t and ('post=%d&' % other) not in t and 'In the trash' in t, [('post=%d&' % i) in t for i in (a, b, other)] + ['In the trash' in t])
check('it shows keys, sites and notes', key in t and 'cust-site.example.org' in t and 'Keep this one.' in t, '')
check('it shows the changes administrators made', 'Changes by administrators' in t and 'Edited' in t, '')
check('it links to the privacy tools', 'export-personal-data.php' in t and 'erase-personal-data.php' in t, '')
check('an email with no licenses says so', 'No licenses for this email.' in admin.get(CUST + quote('nobody-here@example.com')).text, '')
lst = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license').text
check('the license list links each license to its customer view', 'page=cls-customer' in lst and 'cust-one%40example.com' in lst.lower() or 'cust-one@example.com' in lst, '')
check('the license screen links to the customer view', 'page=cls-customer' in admin.get(SITE + '/wp-admin/post.php?post=%d&action=edit' % a).text, '')
woo = php("echo function_exists('wc_get_orders') ? 'yes' : 'no';")
if woo == 'yes':
    oid = int(php("$o = wc_create_order(); $o->set_billing_email('cust-one@example.com'); $o->set_status('completed'); $o->save(); echo $o->get_id();"))
    t = admin.get(CUST + quote('cust-one@example.com')).text
    check('with WooCommerce, the customer view lists the email\'s orders', ('#%d' % oid) in t, '')
    php("wc_get_order(%d)->delete(true);" % oid)

# ---- Only administrators ----
php("if (!get_user_by('login','cust-editor')) { wp_insert_user(array('user_login'=>'cust-editor','user_pass'=>'cust-pass-123','user_email'=>'cust-editor@example.com','role'=>'editor')); }")
ed = session('cust-editor', 'cust-pass-123')
r = ed.get(CUST + quote('cust-one@example.com'))
check('editors cannot open the customer view', key not in r.text and 'Keep this one.' not in r.text, r.status_code)
php("$u = get_user_by('login','cust-editor'); wp_set_current_user($u->ID); $_POST = array('cielo_license_notes' => 'editor was here', 'cielo_license_nonce' => wp_create_nonce('cielo_save_license')); CLS_Admin::save(%d, get_post(%d));" % (a, a))
check('editors cannot change notes', php("echo get_post_meta(%d, '_license_notes', true);" % a) == 'Keep this one.', '')

php("foreach (array(%d, %d, %d) as $i) { wp_delete_post($i, true); }" % (a, b, other))
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
