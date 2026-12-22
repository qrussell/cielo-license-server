"""Check for updates link on the Plugins page (drop-in client and SDK 1.2.3):
the license server's own row and a client plugin's row get the link; it asks
again without saved answers and says what it found. Run after client_test.sh,
which installs the Acme Widgets test plugin."""
import os, re, html, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-updlink.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-updlink.php'], capture_output=True, text=True).stdout.strip()

php("require_once ABSPATH . 'wp-admin/includes/plugin.php'; activate_plugin('acme-widgets/acme-widgets.php');")
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
page = s.get(SITE + '/wp-admin/plugins.php').text
links = dict((m[0], html.unescape(m[1])) for m in re.findall(r'href="([^"]*action=([a-z_]+)_updates[^"]*)">Check for updates', page) and [(a, b) for b, a in re.findall(r'href="([^"]*action=([a-z_]+_updates)[^"]*)">Check for updates', page)])
check('the license server and a client plugin each get a Check for updates link', 'cielo_license_server_license_updates' in links and 'notebook_license_updates' in links, list(links))

def notice(r):
    m = re.findall(r'<div class="notice (notice-[a-z]+) is-dismissible"><p>(.*?)</p>', r.text)
    return m[0] if m else None

r = s.get(links['cielo_license_server_license_updates'])
check('clicking it goes back to the Plugins page with a result notice', r.url.startswith(SITE + '/wp-admin/plugins.php?cls_updates=cielo_license_server_license') and notice(r) is not None, (r.url, notice(r)))

# The click's handler, run from PHP (the test server can't call itself while it
# answers a page): it must ask the store again, not use a saved answer.
def click(env=None):
    code = ("wp_set_current_user(1); $_REQUEST['_wpnonce'] = wp_create_nonce('notebook_license_updates');"
            " add_filter('wp_redirect', function ($l) { echo $l; exit; }); do_action('admin_post_notebook_license_updates');")
    open('/tmp/cls-updlink.php', 'w').write("<?php $_SERVER['HTTP_HOST']='shop.example.net'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    e = dict(os.environ); e.update(env or {})
    return subprocess.run(['php', '/tmp/cls-updlink.php'], capture_output=True, text=True, env=e).stdout.strip()
php("set_transient('cls_client_anon_' . md5('notebook_license'), array('status' => 'no_license', 'new_version' => '9.9.9', 'package' => ''), DAY_IN_SECONDS); update_option('notebook_license', array());")
out = click()
check('it asked the store again instead of using the saved answer', 'cls_updates=notebook_license%3A' in out or 'cls_updates=notebook_license:' in out, out)
check('and says what it found (not the saved 9.9.9, not a failure)', '9.9.9' not in out and ':fail' not in out.replace('%3A', ':'), out)
check('the saved answer was replaced', php("$c = get_transient('cls_client_anon_' . md5('notebook_license')); echo is_array($c) && isset($c['new_version']) ? $c['new_version'] : 'none';") != '9.9.9')
out = click({'BAD_KEY': '1'}).replace('%3A', ':')
check('when no store answers (or answers unsigned) it says it could not check', 'cls_updates=notebook_license:fail' in out, out)
r = s.get(SITE + '/wp-admin/plugins.php?cls_updates=notebook_license:fail')
check('the failure notice says so', notice(r) and notice(r)[0] == 'notice-error' and 'did not answer' in notice(r)[1], notice(r))

# The server looks a release up again for a "fresh" call, at most every 5 minutes.
php("set_transient('cls_release_' . md5('acme/notebook'), array('version' => '0.0.1', 'zip' => ''), HOUR_IN_SECONDS); delete_transient('cls_release_' . md5('acme/notebook') . '_f');")
check('a fresh call skips the saved release once', php("$m = new ReflectionMethod('CLS_API', 'refetch'); $m->setAccessible(true); $p = new ReflectionProperty('CLS_API', 'fresh'); $p->setAccessible(true); $p->setValue(null, true); echo ($m->invoke(null, 'cls_release_x') ? 'y' : 'n') . ($m->invoke(null, 'cls_release_x') ? 'y' : 'n'); delete_transient('cls_release_x_f');") == 'yn')
check('a normal call uses the saved release', php("$m = new ReflectionMethod('CLS_API', 'refetch'); $m->setAccessible(true); echo $m->invoke(null, 'cls_release_y') ? 'y' : 'n';") == 'n')

r = s.get(SITE + '/wp-admin/admin-post.php?action=notebook_license_updates&_wpnonce=bad')
check('a link without a valid nonce does nothing', 'cls_updates=' not in r.url and r.status_code in (403, 200) and 'link you followed has expired' in r.text, (r.status_code, r.url))
r = requests.get(links['notebook_license_updates'])
check('signed-out visitors cannot use it', 'cls_updates=' not in r.url, r.url)
r = s.get(SITE + '/wp-admin/plugins.php?cls_updates=notebook_license:new&cls_version=<script>1.0')
check('the notice escapes what is in the address', '<script>' not in r.text.split('id="wpbody-content"')[-1][:20000] and 'Acme Widgets 1.0 is available' in r.text, notice(r))

php("require_once ABSPATH . 'wp-admin/includes/plugin.php'; deactivate_plugins('acme-widgets/acme-widgets.php');")
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
