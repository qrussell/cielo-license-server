"""Cielo License Server license tables (1.4.5, phase 6c step 1): every license
is copied into cls_licenses / cls_activations / cls_old_keys, in the background
for existing ones and at the end of each request for changes. Run after
setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
WP_CLI = os.environ.get('WP_CLI', '/tmp/wp-cli.phar')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-store.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-store.php'], capture_output=True, text=True).stdout.strip()
def wp(*args):
    r = subprocess.run(['php', WP_CLI, '--path=%s/site' % ROOT, '--url=http://localhost:8098', '--allow-root'] + list(args), capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr).strip()
def lrow(i):
    return json.loads(php("global $wpdb; echo wp_json_encode($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . CLS_Store::table() . ' WHERE id = %%d', %d), ARRAY_A));" % i) or 'null')
def acts(i):
    return json.loads(php("global $wpdb; echo wp_json_encode($wpdb->get_results($wpdb->prepare('SELECT * FROM ' . CLS_Store::table('activations') . ' WHERE license_id = %%d ORDER BY site', %d), ARRAY_A));" % i) or '[]')

check('updating adds the license tables (data version 10 or later)', php("global $wpdb; $ok = true; foreach (array('licenses', 'activations', 'old_keys') as $t) { $ok = $ok && $wpdb->get_var(\"SHOW TABLES LIKE '\" . CLS_Store::table($t) . \"'\"); } echo $ok && (int) get_option('cls_data_version') >= 10 ? 'y' : 'n';") == 'y')

# Licenses from before the tables: made, then their rows removed, as if old.
ids = [int(x) for x in php("$o = array(); for ($i = 0; $i < 5; $i++) { $o[] = cls_create_license(array('plugin' => 'storey', 'email' => \"store$i@example.com\", 'max_domains' => 3)); } echo implode(',', $o);").split(',')]
php("global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Store::table()); $wpdb->query('DELETE FROM ' . CLS_Store::table('activations')); $wpdb->query('DELETE FROM ' . CLS_Store::table('old_keys'));")
total = int(php("global $wpdb; echo $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'cielo_license'\");"))
php("CLS_Store::start();")
check('starting the copy records how many licenses there are and schedules a background run', php("$p = CLS_Store::progress(); echo $p['state'] . ',' . $p['total'] . ',' . (wp_next_scheduled('cls_store_migrate') ? 'y' : 'n');") == 'running,%d,y' % total)
n = int(php("echo CLS_Store::migrate(2);"))
check('a run copies one batch and schedules the next', n == 2 and php("echo wp_next_scheduled('cls_store_migrate') ? 'y' : 'n';") == 'y' and php("echo CLS_Store::progress()['copied'];") == '2')
php("while (CLS_Store::migrate(2)) {}")
p = json.loads(php("echo wp_json_encode(CLS_Store::progress());"))
check('runs continue until every license is copied, then stop', p['state'] == 'done' and p['copied'] == total and int(php("global $wpdb; echo $wpdb->get_var('SELECT COUNT(*) FROM ' . CLS_Store::table());")) == total, p)
check('a finished copy does nothing more', php("echo CLS_Store::migrate();") == '0')

lid = ids[0]
r = lrow(lid)
key = php("echo get_post_meta(%d, '_license_key', true);" % lid)
check('a license row keeps the post id, key, email, plugin, status and site limit', r and r['license_key'] == key and r['email'] == 'store0@example.com' and r['plugin'] == 'storey' and r['max_sites'] == '3' and r['post_status'] == 'publish', r)

# Changes are copied at the end of the request.
php("update_post_meta(%d, '_license_domains', array('one-store.com', 'two-store.com'));" % lid)
a = acts(lid)
check('activating a site adds an activation row', [x['site'] for x in a] == ['one-store.com', 'two-store.com'], a)
php("update_post_meta(%d, '_license_seen', array('one-store.com' => array('t' => 1700000000, 'plugin' => 'storey', 'version' => '1.2.3', 'host' => 'web1')));" % lid)
a = acts(lid)
check('a check-in updates the row\'s last seen, version and host', a and a[0]['last_seen'] == '1700000000' and a[0]['version'] == '1.2.3' and a[0]['host'] == 'web1', a)
php("cls_remove_domain(%d, 'two-store.com');" % lid)
check('deactivating removes the row', [x['site'] for x in acts(lid)] == ['one-store.com'])
php("update_post_meta(%d, '_license_status', 'revoked'); update_post_meta(%d, '_license_notes', 'Hello <b>there</b>');" % (lid, lid))
r = lrow(lid)
check('status changes are copied, and other fields go into data', r['status'] == 'revoked' and json.loads(r['data']).get('_license_notes') == 'Hello <b>there</b>', r)
php("update_post_meta(%d, '_license_old_keys', array('OLD-KEY-STORE' => time() + 3600));" % lid)
check('replaced keys get their own rows', php("global $wpdb; echo $wpdb->get_var($wpdb->prepare('SELECT license_id FROM ' . CLS_Store::table('old_keys') . ' WHERE license_key = %s', 'OLD-KEY-STORE'));") == str(lid))

php("wp_trash_post(%d);" % ids[1])
check('trashing a license is copied', lrow(ids[1])['post_status'] == 'trash')
php("wp_delete_post(%d, true);" % ids[1])
check('deleting a license removes its rows', lrow(ids[1]) is None and acts(ids[1]) == [])

# The API path: a real activation over HTTP lands in the tables too.
k2 = php("echo get_post_meta(%d, '_license_key', true);" % ids[2])
resp = requests.post(SITE + '/wp-json/cielo-licenses/v1/activate', json={'license_key': k2, 'email': 'store2@example.com', 'domain': 'api-store.com', 'plugin': 'storey'})
check('an activation through the API lands in the tables', resp.ok and [x['site'] for x in acts(ids[2])] == ['api-store.com'], resp.text[:200])

check('verify finds nothing to fix when the copy is current', php("echo wp_json_encode(CLS_Store::verify());") == '[]')
php("global $wpdb; $wpdb->update(CLS_Store::table(), array('email' => 'wrong@example.com'), array('id' => %d));" % ids[3])
check('verify reports a license whose row differs', php("echo wp_json_encode(CLS_Store::verify());") == '[%d]' % ids[3])

code, out = wp('cielo-license', 'migrate', '--verify')
check('wp cielo-license migrate --verify fails and names it', code != 0 and str(ids[3]) in out, out)
code, out = wp('cielo-license', 'migrate', '--again')
check('wp cielo-license migrate --again copies everything again', code == 0 and 'Success' in out and lrow(ids[3])['email'] == 'store3@example.com', out)
code, out = wp('cielo-license', 'migrate', '--status')
check('--status shows the state', code == 0 and 'State: done' in out, out)

s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
page = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup').text
check('Setup shows a License tables line', 'License tables' in page and 'kept in step' in page)

php("update_option('cls_store_migration', array('state' => 'running', 'last_id' => 0, 'copied' => 0, 'total' => 1)); wp_clear_scheduled_hook('cls_store_migrate');")
s.get(SITE + '/wp-admin/')
check('a copy whose next run was lost is scheduled again from the admin', php("echo wp_next_scheduled('cls_store_migrate') ? 'y' : 'n';") == 'y')
php("while (CLS_Store::migrate()) {} wp_clear_scheduled_hook('cls_store_migrate');")

check('the posts are still the source: reading a license is unchanged', php("$l = cls_license(%d); echo $l['status'] . ',' . implode('|', $l['domains']);" % lid) == 'revoked,one-store.com')

# Once every license is copied, the tables are the source.
check('with the copy done, licenses are read from the tables', php("echo CLS_Store::live() ? 'y' : 'n';") == 'y')
php("global $wpdb; $wpdb->update(CLS_Store::table(), array('expires' => '2031-01-01'), array('id' => %d));" % ids[4])
check('cls_license() reads the row (a change made only in the table shows)', php("echo cls_license(%d)['expires'];" % ids[4]) == '2031-01-01')
php("update_post_meta(%d, '_license_expires', '2032-02-02'); echo cls_license(%d)['expires'];" % (ids[4], ids[4]))
check('a change to the post is in the row before the next read in the same request', php("update_post_meta(%d, '_license_expires', '2033-03-03'); echo cls_license(%d)['expires'];" % (ids[4], ids[4])) == '2033-03-03')
k4 = php("echo get_post_meta(%d, '_license_key', true);" % ids[4])
check('a key is found through the table, exactly', php("echo cls_find_license('%s') . ',' . cls_find_license(strtolower('%s'));" % (k4, k4)) == '%d,0' % ids[4])
php("update_post_meta(%d, '_license_max_domains', 1);" % ids[4])
def act(domain):
    return requests.post(SITE + '/wp-json/cielo-licenses/v1/activate', json={'license_key': k4, 'email': 'store4@example.com', 'domain': domain, 'plugin': 'storey'}).json().get('status')
check('activating adds one row; the same site again keeps one row', act('race-a.com') == 'valid' and act('race-a.com') == 'valid' and [x['site'] for x in acts(ids[4])] == ['race-a.com'])
check('a second site over the limit is refused and leaves no row', act('race-b.com') == 'domain_limit' and [x['site'] for x in acts(ids[4])] == ['race-a.com'])
check('the post keeps a copy of the sites (the backup)', php("echo implode('|', get_post_meta(%d, '_license_domains', true));" % ids[4]) == 'race-a.com')
php("cls_remove_domain(%d, 'race-a.com');" % ids[4])
check('deactivating removes the row and the post copy', acts(ids[4]) == [] and php("echo count(get_post_meta(%d, '_license_domains', true));" % ids[4]) == '0')
from concurrent.futures import ThreadPoolExecutor
with ThreadPoolExecutor(max_workers=4) as pool:
    got = list(pool.map(act, ['race-%d.com' % i for i in range(8)]))
rows = acts(ids[4])
check('eight sites racing for one free site: at most one gets it', got.count('valid') <= 1 and len(rows) <= 1 and len(rows) == got.count('valid'), (got, rows))
check('verify still finds nothing to fix', php("echo wp_json_encode(CLS_Store::verify());") == '[]')

# The license list: filters, search and sorting on the tables.
php("update_post_meta(%d, '_license_expires', '2030-01-01'); update_post_meta(%d, '_license_expires', '2020-01-01'); update_post_meta(%d, '_license_status', 'active');" % (ids[3], ids[2], ids[0]))
lst = lambda q: s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&post_status=all&posts_per_page=100&' + q).text
def order(page):
    import re
    return [int(x) for x in re.findall(r'id="post-(\d+)"', page)]
o = order(lst('cls_plugin=storey&orderby=cls_expires&order=asc'))
check('the list filters by plugin and sorts by end date (ended first, no end date last)', o[:2] == [ids[2], ids[3]] and set(o) == {ids[0], ids[2], ids[3], ids[4]}, o)
o = order(lst('cls_plugin=storey&cls_state=ended'))
check('the Ended filter runs on the table', o == [ids[2]], o)
o = order(lst('s=store3%40example.com'))
check('search by email finds the license', o == [ids[3]], o)
php("update_post_meta(%d, '_license_domains', array('x-sort.com', 'y-sort.com'));" % ids[3])
o = order(lst('cls_plugin=storey&orderby=cls_sites&order=desc'))
check('sorting by sites puts the license with most sites first', o and o[0] == ids[3], o)
check('the sortable column headers are links', 'orderby=cls_expires' in lst('cls_plugin=storey'))

php("foreach (array(%s) as $i) { wp_delete_post($i, true); }" % ','.join(str(i) for i in ids))
check('test licenses removed with their rows', php("global $wpdb; echo $wpdb->get_var(\"SELECT COUNT(*) FROM \" . CLS_Store::table() . \" WHERE plugin = 'storey'\");") == '0')
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
