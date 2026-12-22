"""Cielo License Server install trends: daily snapshots of active, new and lost
sites and the versions in use, and the chart on Installations. Run after
setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-trends.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-trends.php'], capture_output=True, text=True).stdout.strip()
def row(day_offset=0):
    return json.loads(php("global $wpdb; echo wp_json_encode($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . CLS_Trends::table() . ' WHERE plugin = %%s AND day = %%s', 'trendy', gmdate('Y-m-d', time() + %d * DAY_IN_SECONDS)), ARRAY_A));" % day_offset) or 'null')

php("global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Trends::table()); $wpdb->query('DELETE FROM ' . CLS_Trends::sites_table());")
check('updating adds the trends tables (data version 9 or later)', php("global $wpdb; echo $wpdb->get_var(\"SHOW TABLES LIKE '\" . CLS_Trends::table() . \"'\") && $wpdb->get_var(\"SHOW TABLES LIKE '\" . CLS_Trends::sites_table() . \"'\") ? 'y' : 'n';") == 'y' and int(php("echo get_option('cls_data_version');")) >= 9)
check('the daily snapshot is scheduled', php("echo wp_next_scheduled('cls_trends_snapshot') ? 'y' : 'n';") == 'y')

seen = "array('a-trend.com' => array('t' => time() - 3600, 'plugin' => 'trendy', 'version' => '2.0.0', 'host' => 'localhost'), 'b-trend.com' => array('t' => time() - 10 * DAY_IN_SECONDS, 'plugin' => 'trendy', 'version' => '1.9.0', 'host' => 'localhost'), 'dev.trend.local' => array('t' => time(), 'plugin' => 'trendy', 'version' => '2.0.0', 'host' => 'localhost'))"
lid = int(php("$id = cls_create_license(array('plugin' => 'trendy', 'email' => 'trends@example.com', 'max_domains' => 0)); update_post_meta($id, '_license_domains', array('a-trend.com', 'b-trend.com', 'dev.trend.local')); update_post_meta($id, '_license_seen', %s); echo $id;" % seen))
php("global $wpdb; foreach (array('a-trend.com' => array('6.7.1', '8.2.10'), 'b-trend.com' => array('6.6.2', '8.2.4')) as $d => $v) { $wpdb->replace(cls_reports_table(), array('domain' => $d, 'seen' => time(), 'level' => 'full', 'wp' => $v[0], 'php' => $v[1], 'data' => '{}')); }")

n = php("echo CLS_Trends::snapshot();")
r = row()
check('the first snapshot records active sites (test sites apart) as a baseline, none new', r and r['d30'] == '2' and r['d7'] == '1' and r['new_sites'] == '0' and r['lost_sites'] == '0', r)
check('it records plugin versions, and WordPress and PHP versions from the system reports', r and json.loads(r['versions']) == {'2.0.0': 1, '1.9.0': 1} and json.loads(r['wp']) == {'6.7': 1, '6.6': 1} and json.loads(r['php']) == {'8.2': 2}, r)
php("CLS_Trends::snapshot();")
check('running it again the same day replaces that day', php("global $wpdb; echo $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . CLS_Trends::table() . ' WHERE plugin = %s', 'trendy'));") == '1')

php("$s = get_post_meta(%d, '_license_seen', true); $s['c-trend.com'] = array('t' => time(), 'plugin' => 'trendy', 'version' => '2.0.0', 'host' => 'localhost'); update_post_meta(%d, '_license_seen', $s); update_post_meta(%d, '_license_domains', array('a-trend.com', 'b-trend.com', 'dev.trend.local', 'c-trend.com'));" % (lid, lid, lid))
php("global $wpdb; $wpdb->insert(CLS_Trends::sites_table(), array('plugin' => 'trendy', 'domain' => 'gone-trend.com', 'first_seen' => '2026-01-01', 'last_seen' => gmdate('Y-m-d', time() + DAY_IN_SECONDS - 31 * DAY_IN_SECONDS)));")
php("CLS_Trends::snapshot(time() + DAY_IN_SECONDS);")
r = row(1)
check('the next day counts a site checking in for the first time as new', r and r['new_sites'] == '1' and r['d30'] == '3', r)
check('and a site with no check-in for 30 days as lost', r and r['lost_sites'] == '1', r)
php("global $wpdb; $wpdb->update(CLS_Trends::sites_table(), array('last_seen' => gmdate('Y-m-d', time() - 40 * DAY_IN_SECONDS)), array('plugin' => 'trendy', 'domain' => 'b-trend.com'));")
php("CLS_Trends::snapshot(time() + 2 * DAY_IN_SECONDS);")
check('a site back after more than 30 days counts as new again', row(2) and row(2)['new_sites'] == '1', row(2))

s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
page = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-installs').text
check('Installations shows a trends chart with its legend, hover titles and a table view', 'Trends (last 90 days)' in page and '<svg' in page and '<polyline' in page and '<title>' in page and 'Show as a table' in page and 'Active (7 days)' in page)
check('and the WordPress and PHP versions in use', 'WordPress versions' in page and '6.7: 1' in page and 'PHP versions' in page)
check('the chart escapes nothing it should not (no raw tags from data)', '<script' not in page.split('Trends (last 90 days)')[1].split('</figure>')[0])

php("CLS_Privacy::erase('trends@example.com');")
check('Erase Personal Data forgets the person\'s sites in the trends data', php("global $wpdb; echo $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . CLS_Trends::sites_table() . ' WHERE domain IN (%s, %s)', 'a-trend.com', 'c-trend.com'));") == '0')
php("global $wpdb; $wpdb->query($wpdb->prepare('UPDATE ' . CLS_Trends::table() . ' SET day = %s WHERE plugin = %s', gmdate('Y-m-d', time() - 800 * DAY_IN_SECONDS), 'trendy')); CLS_Trends::snapshot();")
check('snapshots older than two years are removed', php("global $wpdb; echo $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . CLS_Trends::table() . ' WHERE day < %s', gmdate('Y-m-d', time() - 731 * DAY_IN_SECONDS)));") == '0')

php("wp_delete_post(%d, true); global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Trends::table()); $wpdb->query('DELETE FROM ' . CLS_Trends::sites_table()); $wpdb->query(\"DELETE FROM \" . cls_reports_table() . \" WHERE domain LIKE '%%-trend.com'\");" % lid)
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
