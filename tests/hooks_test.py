"""Cielo License Server hooks for other plugins: cls_answer (before signing),
cls_create_license_args, cls_expiry_date and cls_license_ended (daily), and the
webhook event it raises. Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MU = ROOT + '/site/wp-content/mu-plugins/cls-hooks-test.php'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-hooks.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-hooks.php'], capture_output=True, text=True).stdout.strip()

open(MU, 'w').write("""<?php
// Test only (tests/hooks_test.py): adds a field to License API answers.
add_filter( 'cls_answer', function ( $data, $action, $site, $plugin ) {
	if ( get_option( 'cls_test_answer_hook' ) ) {
		$data['note_from_hook'] = $action . '|' . $site . '|' . $plugin;
		$data['status']         = 'changed-by-hook-ignored';
	}
	return $data;
}, 10, 4 );
""")
try:
    php("update_option('cls_test_answer_hook', 1);")
    lid = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks@example.com', 'max_domains' => 2));"))
    key = php("echo get_post_meta(%d, '_license_key', true);" % lid)
    r = requests.post(API + 'activate', json={'license_key': key, 'email': 'hooks@example.com', 'domain': 'hooks.example.com', 'plugin': 'notebook'})
    d = r.json()
    check('cls_answer gets the action, site and plugin and can add fields before signing', d.get('note_from_hook') == 'activate|hooks.example.com|notebook' and 'signature' in d, d)
    check('cls_answer cannot change the status', d.get('status') == 'valid', d.get('status'))
    php("delete_option('cls_test_answer_hook');")
    d = requests.post(API + 'verify', json={'license_key': key, 'domain': 'hooks.example.com', 'plugin': 'notebook'}).json()
    check('without the filter answers are as before', 'note_from_hook' not in d, d)

    v = php("add_filter('cls_create_license_args', function ($a) { $a['max_domains'] = 7; $a['plan'] = 'from-hook'; return $a; }); $id = cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks-2@example.com')); echo get_post_meta($id, '_license_max_domains', true) . ' ' . get_post_meta($id, '_license_plan', true);")
    check('cls_create_license_args changes what a new license is made with', v == '7 from-hook', v)
    v = php("$seen = 0; add_action('cls_license_created', function ($id, $args) use (&$seen) { $seen = $id; }, 10, 2); $id = cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks-3@example.com')); echo $seen === $id ? 'y' : 'n';")
    check('cls_license_created fires with the new license id', v == 'y', v)

    v = php("add_filter('cls_expiry_date', function ($date, $rule, $from) { return '+1 year' === $rule ? '2040-01-01' : $date; }, 10, 3); echo cls_expiry_from_rule('+1 year') . ' ' . cls_expiry_from_rule('2031-02-03') . ' ' . (cls_expiry_from_rule('lifetime') === '' ? 'lifetime' : 'x');")
    check('cls_expiry_date changes the end date a rule gives', v == '2040-01-01 2031-02-03 lifetime', v)

    # ---- cls_license_ended ----
    php("$h = array('wh_test' => array('url' => 'http://127.0.0.1:9/', 'secret' => 'whsec_x', 'events' => array('license.ended'), 'keys' => false, 'active' => true)); update_option('cls_webhooks', $h); global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Webhooks::table());")
    ended = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks-end@example.com', 'expires' => gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS)));"))
    old = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks-old@example.com', 'expires' => gmdate('Y-m-d', time() - 30 * DAY_IN_SECONDS)));"))
    rev = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks-rev@example.com', 'expires' => gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS))); update_post_meta($id, '_license_status', 'revoked'); echo $id;"))
    today = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'hooks-today@example.com', 'expires' => gmdate('Y-m-d')));"))
    v = php("$ids = array(); add_action('cls_license_ended', function ($id, $expires) use (&$ids) { $ids[] = $id . ':' . $expires; }, 10, 2); CLS_Reminders::ended(); echo implode(',', $ids);")
    fired = [int(x.split(':')[0]) for x in v.split(',') if x]
    check('cls_license_ended fires for a license whose end date just passed', ended in fired, v)
    check('not for one that ended long ago, a revoked one, or one ending today', old not in fired and rev not in fired and today not in fired, v)
    v = php("$n = 0; add_action('cls_license_ended', function () use (&$n) { $n++; }); CLS_Reminders::ended(); echo $n;")
    check('it fires only once per end date', v == '0', v)
    d = json.loads(php("echo wp_json_encode(CLS_Webhooks::log(10));"))
    check('it raises the license.ended webhook event', any(x['event'] == 'license.ended' and int(x['license_id']) == ended for x in d), d)
    php("update_post_meta(%d, '_license_expires', gmdate('Y-m-d', time() - DAY_IN_SECONDS));" % ended)
    v = php("$n = 0; add_action('cls_license_ended', function () use (&$n) { $n++; }); CLS_Reminders::ended(); echo $n;")
    check('a new end date that passes fires it again', v == '1', v)
    check('the daily run is scheduled', php("echo wp_next_scheduled('cls_license_ends') ? 'y' : 'n';") == 'y')
    v = php("echo wp_json_encode(array_keys(CLS_Webhooks::events()));")
    check('webhooks offer license.ended and license.refunded', 'license.ended' in v and 'license.refunded' in v, v)
finally:
    os.path.exists(MU) and os.remove(MU)
    php("delete_option('cls_test_answer_hook'); delete_option('cls_webhooks'); global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Webhooks::table()); foreach (get_posts(array('post_type' => 'cielo_license', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids')) as $id) { if (0 === strpos(get_post_meta($id, '_license_email', true), 'hooks')) { wp_delete_post($id, true); } }")

passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
