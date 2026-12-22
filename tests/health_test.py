"""Cielo License Server Site Health checks, and what deleting the plugin removes.
Run after setup-site.sh, like api_test.py. Run it LAST: its final part deletes
the plugin's data, as Plugins > Delete would with "Remove all license data"."""
import json, os, subprocess, sys

ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-health.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-health.php'], capture_output=True, text=True).stdout.strip()
def status(test):
    return php("$r = CLS_Health::%s(); echo $r['status'];" % test)

tests = json.loads(php("echo wp_json_encode(array_keys(apply_filters('site_status_tests', array('direct' => array(), 'async' => array()))['direct']));"))
check('Site Health lists the license server checks', all(t in tests for t in ('cls_cron', 'cls_github', 'cls_woo', 'cls_email', 'cls_signing', 'cls_signing_key')), tests)

# Scheduled tasks
php("wp_clear_scheduled_hook('cls_audit_purge'); wp_schedule_event(time() + 3600, 'daily', 'cls_audit_purge'); wp_clear_scheduled_hook('cls_renewal_reminders'); wp_schedule_event(time() + 3600, 'daily', 'cls_renewal_reminders');")
check('scheduled tasks on time: good', status('cron') == 'good', status('cron'))
php("wp_clear_scheduled_hook('cls_audit_purge'); wp_schedule_event(time() - 2 * DAY_IN_SECONDS, 'daily', 'cls_audit_purge');")
check('a task more than a day late: recommended', status('cron') == 'recommended', status('cron'))
php("wp_clear_scheduled_hook('cls_audit_purge'); wp_schedule_event(time() + 3600, 'daily', 'cls_audit_purge');")

# GitHub (the test site answers GitHub calls itself; a failure is simulated)
php("delete_transient('cls_health_github');")
check('GitHub reachable: good', status('github') == 'good', status('github'))
php("set_transient('cls_health_github', 0, 60);")
saved_products = php("echo base64_encode(serialize(get_option('cls_products')));")
php("$p = get_option('cls_products'); $p['notebook']['updates_from'] = 'github'; $p['notebook']['repo'] = 'acme/notebook'; update_option('cls_products', $p);")
check('GitHub unreachable while a product updates from it: critical', status('github') == 'critical', status('github'))
php("update_option('cls_products', unserialize(base64_decode('%s')));" % saved_products)
php("delete_transient('cls_health_github');")

# WooCommerce
saved = php("echo base64_encode(serialize(get_option('cls_plans')));")
php("$p = get_option('cls_plans', array()); $p['notebook']['health-plan'] = array('name' => 'H', 'woo_product_id' => 0, 'price' => '9', 'term' => '+1 year', 'max_domains' => 1, 'includes' => array('updates')); update_option('cls_plans', $p);")
woo = php("echo class_exists('WooCommerce') ? 'yes' : 'no';")
check('a priced plan: good with WooCommerce, recommended without', status('woo') == ('good' if woo == 'yes' else 'recommended'), (woo, status('woo')))
php("update_option('cls_plans', unserialize(base64_decode('%s')));" % saved)

# Email
php("delete_option('cls_mail_log'); delete_option('cls_test_email_at');")
check('email never tested: recommended', status('email') == 'recommended', status('email'))
php("CLS_Emails::log('test', 'x@example.com', true);")
check('last email sent: good', status('email') == 'good', status('email'))
php("CLS_Emails::log('license_key', 'y@example.com', false);")
check('last email refused: critical', status('email') == 'critical', status('email'))
php("delete_option('cls_mail_log');")

# Release signatures
php("$p = get_option('cls_products'); foreach ($p as $k => $v) { $p[$k]['signed'] = 'off'; } update_option('cls_products', $p);")
check('a product without required signatures: recommended', status('signing') == 'recommended', status('signing'))
php("$p = get_option('cls_products'); foreach ($p as $k => $v) { $p[$k]['signed'] = 'require'; } update_option('cls_products', $p);")
check('every product requires signatures: good', status('signing') == 'good', status('signing'))
php("$p = get_option('cls_products'); foreach ($p as $k => $v) { $p[$k]['signed'] = 'off'; } update_option('cls_products', $p);")

# ---- Deleting the plugin ----
UNINSTALL = "define('WP_UNINSTALL_PLUGIN', 'cielo-license-server/cielo_license_server.php'); include WP_PLUGIN_DIR . '/cielo-license-server/uninstall.php';"
COUNT = "global $wpdb; echo wp_json_encode(array('licenses' => (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'cielo_license'\"), 'options' => (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'cls\\_%'\"), 'tables' => count((array) $wpdb->get_col(\"SHOW TABLES LIKE '{$wpdb->prefix}cls\\_%'\")), 'meta' => (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_license\\_%'\")));"
php("cls_create_license(array('plugin' => 'notebook', 'email' => 'gone@example.com')); delete_option('cls_remove_data');")
before = json.loads(php(COUNT))
php(UNINSTALL)
after = json.loads(php(COUNT))
check('by default deleting the plugin keeps every license, setting and table', before == after and after['licenses'] > 0 and after['tables'] >= 3, (before, after))
# Counted in the same request: a later page load would start the still-installed plugin again.
after = json.loads(php("update_option('cls_remove_data', true); " + UNINSTALL + " " + COUNT + " echo '|' . get_option('cls_signing_secret', 'gone');").split('|')[0])
gone = php("update_option('cls_remove_data', true); " + UNINSTALL + " echo get_option('cls_signing_secret', 'gone');")
check('with "Remove all license data", deleting the plugin removes licenses, their meta, settings and tables', after == {'licenses': 0, 'options': 0, 'tables': 0, 'meta': 0}, after)
check('the signing key in the database is gone too', gone == 'gone', gone[:8])

passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
