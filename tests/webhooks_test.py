"""Cielo License Server webhooks: signed JSON deliveries on license and site events,
retried with backoff, with a delivery log. Starts its own receiver on
localhost:8099 (tests/webhook_receiver.php). Run after setup-site.sh, like api_test.py."""
import hashlib, hmac, json, os, shutil, subprocess, sys, time, requests
from urllib.parse import unquote

SITE = 'http://localhost:8098'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
SETTINGS = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
HERE = os.path.dirname(os.path.abspath(__file__))
HOOKS = '/tmp/cls-hooks'
RECEIVER = 'http://localhost:8099/hook'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-hook.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-hook.php'], capture_output=True, text=True).stdout.strip()
def session(login, password):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def nonce_for(login, s, action):
    cookie = next((unquote(c.value) for c in s.cookies if c.name.startswith('wordpress_logged_in_')), '')
    return php("$u = get_user_by('login', '%s'); wp_set_current_user($u->ID); $_COOKIE[LOGGED_IN_COOKIE] = '%s'; echo wp_create_nonce('%s');" % (login, cookie, action))
def received():
    p = HOOKS + '/requests.log'
    return [json.loads(l) for l in open(p)] if os.path.exists(p) else []
def reset_received(code=200):
    open(HOOKS + '/requests.log', 'w').close(); open(HOOKS + '/code', 'w').write(str(code))
def process():
    return php("echo CLS_Webhooks::process();")
def deliveries():
    return json.loads(php("echo wp_json_encode(CLS_Webhooks::log(100));"))
def hooks():
    return json.loads(php("echo wp_json_encode(CLS_Webhooks::hooks());"))
def verify(req, secret):
    parts = dict(p.split('=', 1) for p in req['signature'].split(','))
    want = hmac.new(secret.encode(), (parts['t'] + '.' + req['body']).encode(), hashlib.sha256).hexdigest()
    return hmac.compare_digest(want, parts.get('v1', '')) and abs(time.time() - int(parts['t'])) < 300

shutil.rmtree(HOOKS, ignore_errors=True); os.makedirs(HOOKS)
reset_received()
env = dict(os.environ, CLS_HOOK_DIR=HOOKS)
receiver = subprocess.Popen(['php', '-S', 'localhost:8099', os.path.join(HERE, 'webhook_receiver.php')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1)
try:
    php("delete_option('cls_webhooks'); global $wpdb; $wpdb->query('DELETE FROM ' . CLS_Webhooks::table());")
    admin = session('admin', 'admin-pass-123')

    # ---- Settings ----
    r = admin.post(ADMIN_POST, data={'action': 'cls_webhooks', 'cls_nonce': nonce_for('admin', admin, 'cls_webhooks'),
        'cls_webhooks[new][url]': RECEIVER, 'cls_webhooks[new][events][]': ['license.created', 'license.updated', 'license.revoked', 'license.key_replaced', 'site.activated', 'site.deactivated'], 'cls_webhooks[new][active]': '1'}, allow_redirects=False)
    h = hooks()
    hid, hook = next(iter(h.items())) if h else (None, {})
    check('Settings > Webhooks saves an address with its own secret', r.status_code == 302 and hook.get('url') == RECEIVER and hook.get('secret', '').startswith('whsec_') and len(hook['secret']) > 30 and not hook.get('keys'), (r.status_code, h))
    page = admin.get(SETTINGS).text
    check('the settings page shows the address, its secret and the delivery log', RECEIVER in page and hook.get('secret', 'x') in page and 'Deliveries' in page)
    r = requests.post(ADMIN_POST, data={'action': 'cls_webhooks', 'cls_nonce': 'x', 'cls_webhooks[new][url]': 'https://evil.example.com/'}, allow_redirects=False)
    check('signed-out visitors cannot add an address', len(hooks()) == 1, hooks())
    php("if (!get_user_by('login','hook-editor')) { wp_insert_user(array('user_login'=>'hook-editor','user_pass'=>'hook-pass-123','user_email'=>'hook-editor@example.com','role'=>'editor')); }")
    ed = session('hook-editor', 'hook-pass-123')
    r = ed.post(ADMIN_POST, data={'action': 'cls_webhooks', 'cls_nonce': nonce_for('hook-editor', ed, 'cls_webhooks'), 'cls_webhooks[new][url]': 'https://evil.example.com/'}, allow_redirects=False)
    check('an editor cannot add an address (403)', r.status_code == 403 and len(hooks()) == 1, r.status_code)
    r = admin.post(ADMIN_POST, data={'action': 'cls_webhooks', 'cls_nonce': 'wrong'}, allow_redirects=False)
    check('a bad nonce is refused', r.status_code in (403, 400) or 'expired' in r.text.lower(), r.status_code)
    check('the store accepts only http(s) addresses', php("echo (CLS_Webhooks::valid_url('ftp://x.example.com/') ? 'y' : 'n') . (CLS_Webhooks::valid_url('javascript:alert(1)') ? 'y' : 'n');") == 'nn')
    v = php("foreach (array('http://hooks.example.com/', 'https://127.0.0.1:8099/', 'https://127.0.0.1/x', 'https://10.0.0.5/x', 'https://192.168.1.2/x') as $u) { echo CLS_Webhooks::valid_url($u, false) ? 'y' : 'n'; }")
    check('outside local or development sites http, loopback and private addresses are refused', v == 'nnnnn', v)

    # ---- license.created: queued at the end of the request, sent by cron, signed ----
    reset_received()
    lid = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'hook-owner@example.com', 'kind' => 'manual')); update_post_meta($id, '_license_notes', 'secret note'); echo $id;"))
    d = deliveries()
    check('a new license queues one license.created delivery (nothing sent during the request)', len(d) == 1 and d[0]['event'] == 'license.created' and d[0]['status'] == 'pending' and received() == [], d)
    check('the background task is scheduled', php("echo wp_next_scheduled('cls_webhooks_send') ? 'y' : 'n';") == 'y')
    process()
    got = received()
    body = json.loads(got[0]['body']) if got else {}
    check('the delivery is sent as JSON with event and delivery headers', len(got) == 1 and got[0]['event'] == 'license.created' and got[0]['delivery'] == body.get('id') and body.get('event') == 'license.created', got)
    check('its signature checks out with the address secret (HMAC-SHA256 over t.body)', got and verify(got[0], hook['secret']), got and got[0]['signature'])
    check('a wrong secret does not check out', got and not verify(got[0], 'whsec_wrong'))
    lic = body.get('data', {}).get('license', {})
    check('the body has the license, without its key or internal notes', lic.get('id') == lid and lic.get('email') == 'hook-owner@example.com' and 'key' not in lic and 'notes' not in lic and 'secret note' not in got[0]['body'], lic)
    check('the log shows it sent', deliveries()[0]['status'] == 'sent' and int(deliveries()[0]['code']) == 200)

    # ---- Changes ----
    reset_received()
    php("wp_set_current_user(1); $b = CLS_Audit::snapshot(%d); update_post_meta(%d, '_license_max_domains', 4); update_post_meta(%d, '_license_notes', 'another note'); CLS_Audit::edited(%d, $b, 'edit');" % (lid, lid, lid, lid))
    process()
    got = received()
    body = json.loads(got[0]['body']) if got else {}
    check('an edit sends license.updated with only the changed fields (notes left out)', len(got) == 1 and body.get('event') == 'license.updated' and body['data'].get('changes') == {'max_domains': [1, 4]}, body)
    reset_received()
    php("wp_set_current_user(1); $b = CLS_Audit::snapshot(%d); update_post_meta(%d, '_license_status', 'revoked'); CLS_Audit::edited(%d, $b, 'bulk');" % (lid, lid, lid))
    process()
    ev = sorted(x['event'] for x in received())
    check('revoking sends license.revoked and license.updated', ev == ['license.revoked', 'license.updated'], ev)
    reset_received()
    php("update_post_meta(%d, '_license_status', 'active'); cls_replace_key(%d);" % (lid, lid))
    process()
    ev = [x['event'] for x in received()]
    check('a new key sends license.key_replaced (no key in it)', ev == ['license.key_replaced'] and 'CIELO-' not in received()[0]['body'], received())
    key = php("echo get_post_meta(%d, '_license_key', true);" % lid)
    reset_received()
    r = requests.post(SITE + '/wp-json/cielo-licenses/v1/activate', json={'license_key': key, 'email': 'hook-owner@example.com', 'domain': 'hook-site.example.com', 'plugin': 'notebook'})
    process()
    got = received()
    check('activating a site sends site.activated with the site', r.status_code == 200 and [x['event'] for x in got] == ['site.activated'] and json.loads(got[0]['body'])['data'].get('site') == 'hook-site.example.com', (r.status_code, r.text[:200], got))
    reset_received()
    requests.post(SITE + '/wp-json/cielo-licenses/v1/deactivate', json={'license_key': key, 'email': 'hook-owner@example.com', 'domain': 'hook-site.example.com', 'plugin': 'notebook'})
    process()
    check('freeing a site sends site.deactivated', [x['event'] for x in received()] == ['site.deactivated'], received())

    # ---- Keys only when asked; events filter ----
    php("$h = CLS_Webhooks::hooks(); $h['%s']['keys'] = true; $h['%s']['events'] = array('license.created'); update_option('cls_webhooks', $h);" % (hid, hid))
    reset_received()
    lid2 = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'hook-two@example.com'));"))
    php("$b = CLS_Audit::snapshot(%d); update_post_meta(%d, '_license_max_domains', 9); CLS_Audit::edited(%d, $b, 'edit');" % (lid2, lid2, lid2))
    process()
    got = received()
    k2 = php("echo get_post_meta(%d, '_license_key', true);" % lid2)
    check('with Include license keys the key is sent', len(got) == 1 and json.loads(got[0]['body'])['data']['license'].get('key') == k2, got)
    check('events the address does not listen to are not sent', [x['event'] for x in got] == ['license.created'], got)

    # ---- Retries ----
    reset_received(500)
    php("$h = CLS_Webhooks::hooks(); $h['%s']['events'] = array_keys(CLS_Webhooks::events()); update_option('cls_webhooks', $h);" % hid)
    php("$b = CLS_Audit::snapshot(%d); update_post_meta(%d, '_license_max_domains', 7); CLS_Audit::edited(%d, $b, 'edit');" % (lid, lid, lid))
    process()
    d = deliveries()[0]
    check('a failed delivery is kept for a retry about a minute later', d['status'] == 'pending' and int(d['attempts']) == 1 and int(d['code']) == 500 and 50 <= int(d['next_at']) - time.time() <= 61, d)
    check('the retry is scheduled', php("echo wp_next_scheduled('cls_webhooks_send') ? 'y' : 'n';") == 'y')
    process()
    check('it is not sent again before its time', int(deliveries()[0]['attempts']) == 1)
    for i in range(5):
        php("global $wpdb; $wpdb->query('UPDATE ' . CLS_Webhooks::table() . ' SET next_at = 0 WHERE status = \"pending\"');")
        process()
    d = deliveries()[0]
    check('after 6 tries (backoff up to 12 hours) it gives up', d['status'] == 'failed' and int(d['attempts']) == 6, d)
    reset_received(200)
    php("$b = CLS_Audit::snapshot(%d); update_post_meta(%d, '_license_max_domains', 8); CLS_Audit::edited(%d, $b, 'edit');" % (lid, lid, lid))
    php("global $wpdb; $wpdb->query('UPDATE ' . CLS_Webhooks::table() . ' SET next_at = 0 WHERE status = \"pending\"');")
    open(HOOKS + '/code', 'w').write('503'); process()
    open(HOOKS + '/code', 'w').write('200')
    php("global $wpdb; $wpdb->query('UPDATE ' . CLS_Webhooks::table() . ' SET next_at = 0 WHERE status = \"pending\"');"); process()
    d = deliveries()[0]
    check('a delivery that fails once is sent on the retry', d['status'] == 'sent' and int(d['attempts']) == 2, d)

    # ---- Test button, turning off, removing ----
    reset_received()
    r = admin.post(ADMIN_POST, data={'action': 'cls_webhook_test', 'hook': hid, 'cls_nonce': nonce_for('admin', admin, 'cls_webhook_test')}, allow_redirects=False)
    got = received()
    check('Send a test delivers a signed ping at once', 'cls_webhook_test=1' in r.headers.get('Location', '') and [x['event'] for x in got] == ['ping'] and verify(got[0], hooks()[hid]['secret']), (r.headers.get('Location'), got))
    php("$h = CLS_Webhooks::hooks(); $h['%s']['active'] = false; update_option('cls_webhooks', $h);" % hid)
    reset_received()
    php("cls_create_license(array('plugin' => 'notebook', 'email' => 'hook-off@example.com'));")
    process()
    check('an address turned off gets nothing', received() == [] and deliveries()[0]['event'] == 'ping')
    old_secret = hooks()[hid]['secret']
    admin.post(ADMIN_POST, data={'action': 'cls_webhooks', 'cls_nonce': nonce_for('admin', admin, 'cls_webhooks'), 'cls_webhooks[%s][url]' % hid: RECEIVER, 'cls_webhooks[%s][active]' % hid: '1', 'cls_webhooks[%s][new_secret]' % hid: '1', 'cls_webhooks[%s][events][]' % hid: 'license.created'}, allow_redirects=False)
    check('Make a new secret replaces it', hooks()[hid]['secret'] != old_secret and hooks()[hid]['active'] is True)
    a = json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('limit' => 5)));"))
    check('saving webhooks is in the audit log', any(x['action'] == 'cls_webhooks' for x in a), [x['action'] for x in a])

    # ---- Privacy and clean-up ----
    n = int(php("global $wpdb; echo (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . CLS_Webhooks::table() . ' WHERE license_id = %%d', %d));" % lid))
    php("CLS_Privacy::erase('hook-owner@example.com');")
    m = int(php("global $wpdb; echo (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . CLS_Webhooks::table() . ' WHERE license_id = %%d', %d));" % lid))
    check('Erase Personal Data removes the deliveries about the person\'s licenses', n > 0 and m == 0, (n, m))
    php("global $wpdb; $wpdb->query('UPDATE ' . CLS_Webhooks::table() . ' SET created = ' . (time() - 31 * DAY_IN_SECONDS));")
    php("CLS_Webhooks::purge();")
    check('deliveries are removed after 30 days', deliveries() == [], deliveries())
    admin.post(ADMIN_POST, data={'action': 'cls_webhooks', 'cls_nonce': nonce_for('admin', admin, 'cls_webhooks'), 'cls_webhooks[%s][url]' % hid: RECEIVER, 'cls_webhooks[%s][remove]' % hid: '1'}, allow_redirects=False)
    check('Remove this address removes it', not hooks(), hooks())
finally:
    receiver.terminate()
    php("delete_option('cls_webhooks');")

passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
