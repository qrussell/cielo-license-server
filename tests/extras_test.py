"""Checks for staging copies, moving a license, several plugins in one update call, release requirements and notes,
and renewal reminders. Run after setup-site.sh (any order with the other suites)."""
import base64, json, os, subprocess, sys, time, requests
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-x.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-x.php'], capture_output=True, text=True).stdout.strip()

def mails(to):
    if not os.path.exists(MAIL): return []
    return [m for m in map(json.loads, open(MAIL).read().splitlines()) if to in (m['to'] if isinstance(m['to'], list) else [m['to']])]

def api(action, **body):
    r = requests.post(API + action, json=body)
    try: return r.status_code, r.json()
    except Exception: return r.status_code, {}

PUB = requests.get(API + 'public-key').json()
def good_sig(action, plugin, d):
    s = d.get('signature') or {}
    lines = ['cls-sig-v1', action, s.get('site', ''), plugin] + [str(d.get(f, '')) for f in ('status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes')] + [str(s.get('ts', ''))]
    try:
        Ed25519PublicKey.from_public_bytes(base64.b64decode(PUB['public_key'])).verify(base64.b64decode(s['sig']), '\n'.join(lines).encode())
        return True
    except Exception:
        return False

# A release as GitHub would give it (no network): notes and requirements included.
php("""set_transient( 'cls_release_' . md5( 'acme/notebook' ), array( 'version' => '1.1.0', 'zip' => 'https://github.com/acme/notebook/releases/download/v1.1.0/notebook.zip', 'sha256' => str_repeat( 'a', 64 ), 'notes' => "## 1.1.0\\n- **New:** things", 'date' => '2026-12-01', 'requires' => '6.2', 'requires_php' => '7.4', 'tested' => '6.9' ), DAY_IN_SECONDS );""")
LID = php("echo cls_create_license( array( 'plugin' => 'notebook', 'email' => 'gap@example.test', 'max_domains' => 1 ) );")
KEY = php("echo cls_license( %s )['key'];" % LID)
base = dict(license_key=KEY, email='gap@example.test', plugin='notebook', version='1.0.0')

# ---- Staging copies and moving ----
code, r = api('activate', **dict(base, domain='one.example.com'))
check('activate on the first site', r.get('status') == 'valid', r)
code, r = api('activate', **dict(base, domain='two.example.com'))
check('a second site hits the limit', r.get('status') == 'domain_limit' and 'one.example.com' in r.get('domain', ''), r)
code, r = api('activate', **dict(base, domain='two.example.com', mode='staging'))
today14 = time.strftime('%Y-%m-%d', time.gmtime(time.time() + 14 * 86400 - 1))
check('staging copy: valid, signed, updates end in 14 days (in the signed "expires")', r.get('status') == 'valid' and r.get('expires') == today14 and r.get('staging_until') == today14 and good_sig('activate', 'notebook', r), r)
check('staging copy uses no site', json.loads(php("echo wp_json_encode( cls_license( %s )['domains'] );" % LID)) == ['one.example.com'], '')
code, r = api('update', **dict(base, domain='two.example.com'))
check('staging copy gets the update (signed link) with release info', r.get('status') == 'valid' and r.get('package', '').startswith(API + 'download') and r.get('expires') == today14 and good_sig('update', 'notebook', r), r)
info = r.get('info', {})
check('release info: requires, requires_php, tested, changelog, date', info.get('requires') == '6.2' and info.get('requires_php') == '7.4' and info.get('tested') == '6.9' and '**New:**' in info.get('changelog', '') and info.get('date') == '2026-12-01', info)
dl = requests.get(r.get('package', ''), allow_redirects=False)
check('the staging copy\'s download link works', dl.status_code == 302, dl.status_code)
code, r = api('verify', **dict(base, domain='two.example.com'))
check('verify on the staging copy', r.get('status') == 'valid' and r.get('staging_until') == today14, r)
for d in ('three.example.com', 'four.example.com'):
    api('activate', **dict(base, domain=d, mode='staging'))
code, r = api('activate', **dict(base, domain='five.example.com', mode='staging'))
check('at most 3 staging copies at a time', r.get('status') == 'staging_limit' and good_sig('activate', 'notebook', r), r)
code, r = api('deactivate', **dict(base, domain='three.example.com'))
check('deactivate frees a staging copy', r.get('status') == 'deactivated' and 'three.example.com' not in json.loads(php("echo wp_json_encode( cls_license( %s )['staging'] );" % LID)), r)
php("$s = cls_staging_sites( %s ); $s['two.example.com'] = time() - 60; update_post_meta( %s, '_license_staging', $s );" % (LID, LID))
code, r = api('verify', **dict(base, domain='two.example.com'))
check('after its 14 days the staging copy is inactive', r.get('status') == 'site_inactive', r)
code, r = api('activate', **dict(base, domain='two.example.com', mode='staging'))
check('the same copy can\'t start another 14 days', r.get('status') == 'staging_used', r)
code, r = api('activate', **dict(base, domain='six.example.com', mode='move'))
check('move: valid on the new site', r.get('status') == 'valid' and good_sig('activate', 'notebook', r), r)
lic = json.loads(php("echo wp_json_encode( cls_license( %s ) );" % LID))
check('move: the old site is freed, the new one holds the license', lic['domains'] == ['six.example.com'], lic['domains'])
check('move: logged', 'moved' in php("echo wp_json_encode( wp_list_pluck( cls_license_log( %s ), 'event' ) );" % LID), '')
code, r = api('activate', **dict(base, domain='seven.example.com', mode='move', email='eve@example.test'))
check('move needs the license email', r.get('status') == 'email_mismatch', r)

# ---- Several plugins in one call ----
code, r = api('update-many', domain='six.example.com', items=[
    dict(plugin='notebook', version='1.0.0', license_key=KEY, email='gap@example.test'),
    dict(plugin='later', version='2.0.0', license_key='', email=''),
    dict(plugin='notebook', version='0.1', license_key='', email=''),
    'junk', dict(version='1')])
items = r.get('items', {})
check('update-many answers each plugin once', code == 200 and sorted(items) == ['later', 'notebook'], r)
n = items.get('notebook', {})
check('update-many: licensed item answered like update, signed for its site and plugin', n.get('status') == 'valid' and n.get('new_version') == '1.1.0' and n.get('signature', {}).get('site') == 'six.example.com' and good_sig('update', 'notebook', n), n)
l = items.get('later', {})
check('update-many: item without a key gets the keyless answer, signed for its plugin', l.get('status') == 'no_license' and good_sig('update', 'later', l), l)
check('update-many: a wrong key is refused for that item only', api('update-many', domain='six.example.com', items=[dict(plugin='notebook', version='1', license_key='CIELO-NOPE', email='gap@example.test')])[1].get('items', {}).get('notebook', {}).get('status') == 'invalid', '')

# ---- Requirements from readme.txt and latest.json ----
req = json.loads(php("""echo wp_json_encode( CLS_API::requirements_from_text( "=== Acme ===\\nRequires at least: 6.2\\nTested up to: 6.9.1\\nRequires PHP: 8.0\\nStable tag: 1.0" ) );"""))
check('readme.txt requirements read', req == {'requires': '6.2', 'requires_php': '8.0', 'tested': '6.9.1'}, req)
host = json.loads(php("""add_filter( 'pre_http_request', function ( $pre, $args, $url ) { return false === strpos( $url, 'host.example' ) ? $pre : array( 'headers' => array(), 'body' => wp_json_encode( array( 'version' => '2.0.0', 'package' => 'https://host.example/a.zip', 'requires' => '6.5', 'requires_php' => '8.1; rm', 'changelog' => '- fixed' ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() ); }, 10, 3 ); echo wp_json_encode( CLS_API::release_info( CLS_API::host_release( 'https://host.example/latest.json' ) ) );"""))
check('latest.json requirements and changelog read; bad values dropped', host.get('requires') == '6.5' and 'requires_php' not in host and host.get('changelog') == '- fixed', host)

# ---- Renewal reminders ----
mk = "cls_create_license( array( 'plugin' => 'notebook', 'email' => '%s', 'kind' => '%s', 'expires' => gmdate( 'Y-m-d', time() + %d * DAY_IN_SECONDS ) ) );"
php("update_option( 'cls_reminders', 'paid' );" + mk % ('paid20@example.test', 'paid', 20) + mk % ('free20@example.test', 'free', 20) + mk % ('paid5@example.test', 'paid', 5) + mk % ('paid90@example.test', 'paid', 90) + "cls_create_license( array( 'plugin' => 'notebook', 'email' => 'life@example.test', 'kind' => 'paid' ) );")
sent = php("echo CLS_Reminders::run();")
check('reminders: paid licenses ending within 30 days get one', len(mails('paid20@example.test')) == 1 and len(mails('paid5@example.test')) == 1, sent)
check('reminders: not free ones (setting: paid), not 90 days away, not lifetime', not mails('free20@example.test') and not mails('paid90@example.test') and not mails('life@example.test'), '')
m = mails('paid20@example.test')[-1]
check('reminder names the date, the renew link and keeps working', 'updates end soon' in m['subject'] and 'renew' in m['message'] and 'keeps working' in m['message'] and '20 days' in m['message'], m)
php("CLS_Reminders::run();")
check('reminders go once', len(mails('paid20@example.test')) == 1 and len(mails('paid5@example.test')) == 1, '')
php("CLS_Reminders::run( time() + 15 * DAY_IN_SECONDS );")
check('the 7-day reminder follows; the 5-day one is not sent twice', len(mails('paid20@example.test')) == 2 and len(mails('paid5@example.test')) == 1, (len(mails('paid20@example.test')), len(mails('paid5@example.test'))))
php("$id = get_posts( array( 'post_type' => 'cielo_license', 'meta_key' => '_license_email', 'meta_value' => 'paid5@example.test', 'fields' => 'ids' ) )[0]; update_post_meta( $id, '_license_expires', gmdate( 'Y-m-d', time() + 25 * DAY_IN_SECONDS ) ); CLS_Reminders::run();")
check('a renewed license (new end date) is reminded again', len(mails('paid5@example.test')) == 2, '')
php("update_option( 'cls_reminders', 'all' ); CLS_Reminders::run();")
check('setting "all": free licenses too', len(mails('free20@example.test')) == 1, '')
php("update_option( 'cls_reminders', 'off' ); CLS_Reminders::run( time() + 15 * DAY_IN_SECONDS );")
check('setting "off": none', len(mails('free20@example.test')) == 1, '')
php("update_option( 'cls_reminders', 'paid' ); delete_transient( 'cls_release_' . md5( 'acme/notebook' ) );")

# ---- Deactivation and translations ----
before = php("CLS_Reminders::schedule(); cls_schedule_cloudflare_refresh(); update_option('cls_ip_header', 'CF-Connecting-IP'); cls_schedule_cloudflare_refresh(); echo (wp_next_scheduled('cls_renewal_reminders') ? 'r' : '') . (wp_next_scheduled('cls_refresh_cloudflare_ranges') ? 'c' : '');")
after = php("require_once ABSPATH . 'wp-admin/includes/plugin.php'; deactivate_plugins('cielo-license-server/cielo_license_server.php'); echo (wp_next_scheduled('cls_renewal_reminders') ? 'r' : '') . (wp_next_scheduled('cls_refresh_cloudflare_ranges') ? 'c' : '') . '|' . count(get_posts(array('post_type' => 'cielo_license', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids'))) . '|' . (get_option('cls_products') ? 'kept' : 'lost');")
check('deactivating stops the recurring jobs and keeps licenses and settings', before == 'rc' and after.startswith('|') and after.endswith('|kept') and after.split('|')[1] != '0', (before, after))
again = php("require_once ABSPATH . 'wp-admin/includes/plugin.php'; activate_plugin('cielo-license-server/cielo_license_server.php'); echo 'on';")
check('turned back on, the reminders are scheduled again on the next page load', php("echo wp_next_scheduled('cls_renewal_reminders') ? 'yes' : 'no'; update_option('cls_ip_header', '');") == 'yes', again)
pot = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'cielo-license-server', 'languages', 'cielo-license-server.pot')
check('the plugin ships a translation template with its strings', os.path.exists(pot) and 'msgid "License key not found."' in open(pot).read(), pot)
check('the plugin loads translations from its own languages folder', php("echo has_action('init') && false !== strpos(file_get_contents(WP_PLUGIN_DIR . '/cielo-license-server/cielo_license_server.php'), \"Domain Path:       /languages\") ? 'ok' : 'no';") == 'ok', '')

print('%d/%d passed' % (sum(ok for _, ok in results), len(results)))
sys.exit(0 if all(ok for _, ok in results) else 1)
