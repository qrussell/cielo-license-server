"""Cielo License Server emails: editable templates with placeholders, and a log of
every email sent (no text kept). Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
SETTINGS = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-mail.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-mail.php'], capture_output=True, text=True).stdout.strip()
def session(login, password):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))
def mails_to(addr):
    return [json.loads(l) for l in open(MAIL)] if os.path.exists(MAIL) else []
def last_to(addr):
    m = [x for x in mails_to(addr) if x['to'] == addr]
    return m[-1] if m else None
def log():
    return json.loads(php("echo wp_json_encode(CLS_Emails::entries());"))
admin = session('admin', 'admin-pass-123')
def save_templates(data, s=admin, login='admin'):
    form = {'action': 'cls_emails', 'cls_nonce': nonce_for(login, s, 'cls_emails')}
    for tid, fields in data.items():
        for k, v in fields.items():
            form['cls_emails[%s][%s]' % (tid, k)] = v
    return s.post(ADMIN_POST, data=form, allow_redirects=False)

php("delete_option('cls_emails'); delete_option('cls_mail_log');")
lid = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'mail-owner@example.com'));"))
key = php("echo get_post_meta(%d, '_license_key', true);" % lid)

# ---- Built-in text, logged ----
php("cls_send_license_email(%d);" % lid)
m = last_to('mail-owner@example.com')
check('without a template the built-in license email is sent', m and key in m['message'] and 'License key:' in m['message'], m)
e = log()
check('the send is logged: when, to whom, which email, sent', e and e[-1]['to'] == 'mail-owner@example.com' and e[-1]['template'] == 'license_key' and e[-1]['ok'] is True and e[-1]['custom'] is False, e[-1:])
check('the log never keeps the text', key not in json.dumps(e), '')

# ---- Edited template ----
t = admin.get(SETTINGS).text
check('Settings has an Emails section with every template and its placeholders', 'id="cls-emails"' in t and 'cls_emails[license_key][subject]' in t and 'cls_emails[reminder][body]' in t and '{key}' in t, '')
r = save_templates({'license_key': {'subject': 'Your key for {product} at {store}', 'body': 'Hello {email},\nyour key: {key}\nManage: {account_url}\n{unknown}'}})
check('saving templates goes back to Settings', 'cls_emails_saved=1' in r.headers.get('Location', ''), r.headers.get('Location'))
php("cls_send_license_email(%d);" % lid)
m = last_to('mail-owner@example.com')
check('a saved template replaces the subject and text, with placeholders filled', m and m['subject'].startswith('Your key for ') and 'Hello mail-owner@example.com,' in m['message'] and ('your key: %s' % key) in m['message'], m)
check('an unknown placeholder is left as written', m and '{unknown}' in m['message'], '')
check('the log marks the changed text', log()[-1]['custom'] is True, log()[-1:])
r = save_templates({'license_key': {'subject': 'Only the subject {key}', 'body': ''}})
php("cls_send_license_email(%d);" % lid)
m = last_to('mail-owner@example.com')
check('an empty text keeps the built-in text, while the subject is the saved one', m and m['subject'] == 'Only the subject ' + key and 'License key:' in m['message'], m)
r = save_templates({'license_key': {'subject': '', 'body': ''}})
check('emptying both fields goes back to the built-in email', php("echo isset(CLS_Emails::saved()['license_key']) ? 'kept' : 'gone';") == 'gone', '')

# ---- Reminder template keeps its filter ----
save_templates({'reminder': {'subject': 'Ends in {days} days', 'body': 'Renew: {renew_url}\nKey ends {key_end}'}})
php("update_post_meta(%d, '_license_expires', gmdate('Y-m-d', time() + 7 * DAY_IN_SECONDS)); add_filter('cls_renewal_reminder', function ($m) { $m['lines'][] = 'FILTERED'; return $m; }); CLS_Reminders::send(cls_license(%d), 7);" % (lid, lid))
m = last_to('mail-owner@example.com')
check('the renewal reminder uses its template', m and m['subject'] == 'Ends in 7 days' and ('Key ends ' + key[-4:]) in m['message'], m)
check('the cls_renewal_reminder filter still runs on it', m and 'FILTERED' in m['message'], '')
check('the reminder is logged', log()[-1]['template'] == 'reminder', log()[-1:])

# ---- Log on the Settings page, retention ----
t = admin.get(SETTINGS).text
check('Settings lists the emails sent', 'Emails sent' in t and 'mail-owner@example.com' in t and 'Renewal reminder' in t, '')
php("$l = CLS_Emails::entries(); $l[0]['at'] = time() - 91 * DAY_IN_SECONDS; update_option('cls_mail_log', $l, false); CLS_Emails::log('test', 'mail-new@example.com', true);")
check('entries older than 90 days are dropped', all(x['at'] > int(php('echo time();')) - 90 * 86400 for x in log()), '')

# ---- Privacy ----
exp = php("$r = apply_filters('wp_privacy_personal_data_exporters', array()); $o = ''; foreach ($r as $e) { if (strpos($e['exporter_friendly_name'], 'icense') !== false) { $d = call_user_func($e['callback'], 'mail-owner@example.com', 1); $o .= wp_json_encode($d['data']); } } echo $o;")
check('the personal data export lists the emails sent', 'Emails sent' in exp and 'license_key' in exp, exp[:200])
php("$r = apply_filters('wp_privacy_personal_data_erasers', array()); foreach ($r as $e) { if (strpos($e['eraser_friendly_name'], 'icense') !== false) { call_user_func($e['callback'], 'mail-owner@example.com', 1); } }")
check('the eraser removes the address from the email log', 'mail-owner@example.com' not in json.dumps(log()) and any(x['to'] == '' for x in log()), '')

# ---- Only administrators ----
php("if (!get_user_by('login','mail-editor')) { wp_insert_user(array('user_login'=>'mail-editor','user_pass'=>'mail-pass-123','user_email'=>'mail-editor@example.com','role'=>'editor')); }")
ed = session('mail-editor', 'mail-pass-123')
r = save_templates({'license_key': {'subject': 'hacked', 'body': 'hacked'}}, ed, 'mail-editor')
check('editors cannot change the emails', r.status_code == 403 and php("echo isset(CLS_Emails::saved()['license_key']) ? 'changed' : 'not';") == 'not', r.status_code)

php("delete_option('cls_emails'); wp_delete_post(%d, true);" % lid)
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
