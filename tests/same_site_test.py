"""A plugin on the same WordPress as the license server (1.4.8): its checks,
activation and update downloads are answered without the site calling itself, also
in maintenance mode, which WordPress is in while it installs an update."""
import json, os, subprocess, sys

ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PLUGIN = ROOT + '/site/wp-content/plugins/same-site'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-same.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; require_once ABSPATH . 'wp-admin/includes/admin.php'; %s" % (ROOT, code))
    r = subprocess.run(['php', '/tmp/cls-same.php'], capture_output=True, text=True)
    return r.stdout.strip() or r.stderr[-500:]

# A plugin with the SDK, set up by Licenses > Integrate for this very store.
php("wp_mkdir_p('%s');" % PLUGIN)
subprocess.run([REPO + '/bin/copy-sdk.sh', PLUGIN + '/cielo-license'], check=True, stdout=subprocess.DEVNULL)
php("file_put_contents('%s/cielo-license.json', CLS_Integrate::config_json('notebook')); update_option('t_same_products', get_option('cls_products'));" % PLUGIN)
open(PLUGIN + '/same-site.php', 'w').write("<?php\n/**\n * Plugin Name: Same Site\n * Version: 1.0.0\n * Update URI: https://store.example.com/notebook\n */\nrequire_once __DIR__ . '/cielo-license/cielo-license.php';\ncielo_license_register( __FILE__ );\n")
# Other tests leave plugins for the same product on, and the first one to register it wins: off meanwhile.
php("$on = (array) get_option('active_plugins'); update_option('t_same_plugins', $on); update_option('active_plugins', array_values(array_intersect($on, array('cielo-license-server/cielo_license_server.php')))); activate_plugin('same-site/same-site.php');")

# Every request that would leave for this site is stopped and counted, as on a host that blocks them.
BLOCK = "$out = array(); add_filter('pre_http_request', function ($p, $a, $u) use (&$out) { if (false === $p && preg_match('#localhost(:8098|\\.example\\.com)/#', $u)) { $out[] = $u; return new WP_Error('http_request_failed', 'blocked'); } return $p; }, 99, 3); wp_set_current_user(1); $c = cielo_license('notebook'); "
MAINT = "file_put_contents(ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';'); register_shutdown_function(function () { @unlink(ABSPATH . '.maintenance'); }); "
def source(where, **more):
    sets = ''.join("$p['notebook']['%s'] = '%s'; " % kv for kv in dict(more, updates_from=where).items())
    php("$p = cls_products(); %s update_option('cls_products', $p); global $wpdb; $wpdb->query(\"DELETE FROM $wpdb->options WHERE option_name LIKE '%%transient%%cls_%%'\");" % sets)
def download(extra=''):
    return json.loads(php(BLOCK + extra + MAINT + "$f = apply_filters('upgrader_pre_download', false, 'x', null, array('plugin' => 'same-site/same-site.php')); echo wp_json_encode(array('err' => is_wp_error($f) ? $f->get_error_code() : '', 'body' => is_string($f) ? file_get_contents($f) : '', 'out' => $out, 'user' => get_current_user_id(), 'host' => $_SERVER['HTTP_HOST']));"))

try:
    source('github', unlicensed='update')
    r = json.loads(php(BLOCK + "$l = $c->latest(true); echo wp_json_encode(array('v' => $l ? $l['version'] : '', 'out' => $out));"))
    check('the plugin sees the new version without the site calling itself', r == {'v': '2.0.0', 'out': []}, r)
    r = download()
    check('GitHub releases: the update downloads in maintenance mode', r['body'] == 'zip-bytes' and r['out'] == [], r)
    check('the administrator and the address are put back afterwards', r['user'] == 1 and r['host'] == 'localhost:8098', r)
    source('server', unlicensed='update')
    r = download()
    check('This server: the signed link works in maintenance mode', r['body'] == 'zip-bytes' and r['out'] == [], r)
    r = download("add_filter('cls_download_url', function ($z) { return $z; }); ")
    check('a store that serves its zips itself keeps its links on HTTP', len(r['out']) == 1 and '/download?' in r['out'][0], r)
    source('github', unlicensed='nothing')
    r = download()
    check('without a license the update is still refused when the product says so', r['err'] == 'license_package' and r['out'] == [], r)
    r = json.loads(php(BLOCK + "$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'same@example.com')); $l = cls_license($id); $a = $c->activate('same@example.com', $l['key']); echo wp_json_encode(array('ok' => !is_wp_error($a) && $c->is_active(), 'sites' => cls_license($id)['domains'], 'out' => $out));"))
    check('a license activates', r['ok'] and len(r['sites']) == 1 and r['out'] == [], r)
    r = download()
    check('and then the update downloads', r['body'] == 'zip-bytes' and r['out'] == [], r)
    r = json.loads(php(BLOCK + "$c->deactivate(); wp_remote_get('http://localhost:8098/wp-json/wp/v2/types'); wp_remote_post('http://localhost:8098/wp-json/cielo-licenses/v1/admin/licenses', array('body' => '{}')); wp_remote_post('https://localhost.example.com/wp-json/cielo-licenses/v1/update', array('timeout' => 1, 'body' => '{}')); echo wp_json_encode($out);"))
    check('other addresses, and the management API, are left alone', len(r) == 3, r)
finally:
    php("@unlink(ABSPATH . '.maintenance'); update_option('active_plugins', get_option('t_same_plugins')); delete_option('t_same_plugins'); update_option('cls_products', get_option('t_same_products')); delete_option('t_same_products'); delete_option('notebook_license'); foreach (get_posts(array('post_type' => 'cielo_license', 'numberposts' => -1, 'title' => 'same@example.com')) as $x) wp_delete_post($x->ID, true); global $wpdb; $wpdb->query(\"DELETE FROM $wpdb->options WHERE option_name LIKE '%transient%cls_%'\");")
    subprocess.run(['rm', '-rf', PLUGIN])

passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
