"""Cielo License Server terms versions: every license keeps the version of the terms
its holder accepted, and changing the terms text adds a version instead of rewriting.
Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-terms.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-terms.php'], capture_output=True, text=True).stdout.strip()
def terms_of(lid):
    return json.loads(php("echo wp_json_encode(cls_license_terms(%d));" % lid))
def versions():
    return json.loads(php("echo wp_json_encode(cls_terms_versions());"))

saved_text = php("echo get_option('cls_terms_text', '');")
php("update_option('cls_terms_text', ''); delete_option('cls_terms');")
default = php("echo cls_terms_text();")

# ---- Upgrading a store from before terms versions ----
old_ids = json.loads(php("""$ids = array();
foreach (array('2025-03-04 05:06:07', '2026-01-02 03:04:05') as $d) { $id = cls_create_license(array('plugin' => 'notebook', 'email' => 'terms-old@example.com')); wp_update_post(array('ID' => $id, 'post_date_gmt' => $d, 'post_date' => get_date_from_gmt($d))); delete_post_meta($id, '_license_terms'); $ids[] = $id; }
delete_option('cls_terms'); update_option('cls_data_version', 4); cls_upgrade(); echo wp_json_encode($ids);"""))
v = versions()
check('the upgrade keeps the terms text in use as version 0, with no date', v == [{'version': 0, 'date': '', 'text': default}] and php("echo wp_json_encode(get_option('cls_terms'));") != 'false', v)
t = [terms_of(i) for i in old_ids]
check('licenses made before versions get version 0, accepted on the day they were made', t[0] == {'v': 0, 'at': 1741064767} and t[1]['v'] == 0 and t[1]['at'] == 1767323045, t)
check('the data version is at least 5 after the upgrade', int(php("echo get_option('cls_data_version');") or 0) >= 5, '')

# ---- New licenses and new versions ----
a = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'terms-a@example.com'));"))
ta = terms_of(a)
check('a new license records the version in force and when', ta['v'] == 0 and abs(ta['at'] - int(php("echo time();"))) < 30, ta)
php("update_option('cls_terms_text', 'Terms text B for the test.'); echo cls_terms_record();")
v = versions()
check("changing the text adds version 1 with today's date; version 0 is unchanged", len(v) == 2 and v[0] == {'version': 0, 'date': '', 'text': default} and v[1]['version'] == 1 and v[1]['text'] == 'Terms text B for the test.' and v[1]['date'][:10] == php("echo gmdate('Y-m-d');"), v)
check('saving the same text again adds no version', php("echo cls_terms_record();") == '1' and len(versions()) == 2, versions())
b = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'terms-b@example.com'));"))
check('a license made after the change holds version 1; the earlier one keeps version 0', terms_of(b)['v'] == 1 and terms_of(a)['v'] == 0 and terms_of(old_ids[0]) == {'v': 0, 'at': 1741064767}, (terms_of(a), terms_of(b)))
php("update_option('cls_terms_text', ''); cls_terms_record();")
v = versions()
check('going back to the default text is version 2; versions 0 and 1 keep their words', [x['version'] for x in v] == [0, 1, 2] and v[2]['text'] == default and v[1]['text'] == 'Terms text B for the test.', v)
fired = php("$n = 0; add_action('cls_terms_changed', function () use (&$n) { $n++; }); update_option('cls_terms_text', 'Text C'); cls_terms_record(); cls_terms_record(); echo $n;")
check('cls_terms_changed fires once per new version', fired == '1', fired)

# ---- Screens and the backup ----
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
edit = s.get(SITE + '/wp-admin/post.php?post=%d&action=edit' % b).text
check('the license screen shows the version accepted and its text', 'Version 1, accepted' in edit and 'Terms text B for the test.' in edit, '')
settings = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings shows the version in force and the earlier versions', 'In force: version 3' in settings and 'Earlier versions' in settings and 'Terms text B for the test.' in settings, '')
cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
nonce = php("wp_set_current_user(1); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('cls_backup_licenses');" % cookie)
backup = json.loads(s.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_backup_licenses', 'cls_nonce': nonce}).text)
mine = [l for l in backup['licenses'] if l['id'] == b]
check("the licenses backup carries each license's terms and every terms version", mine and mine[0]['meta'].get('_license_terms', {}).get('v') == 1 and len(backup['settings'].get('cls_terms') or []) == 4, (mine[:1], backup['settings'].get('cls_terms')))

php("update_option('cls_terms_text', %s);" % json.dumps(saved_text))
print('%d/%d passed' % (sum(ok for _, ok in results), len(results)))
sys.exit(0 if all(ok for _, ok in results) else 1)
