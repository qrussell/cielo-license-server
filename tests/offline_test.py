"""Cielo License Server: offline keys, licenses an app checks without calling the
server. Made on the license screen, by the management API and WP-CLI, and checked
with the skill's Python and (when node is there) JavaScript checkers. Run after
setup-site.sh, like api_test.py."""
import base64, json, os, shutil, subprocess, sys, tempfile, time, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
SCRIPTS = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'skills', 'cielo-license-integration', 'scripts')
sys.path.insert(0, SCRIPTS)
from check_offline_key import check as offline_check, read
from verify_answer import verify
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    path = os.path.join(tmp, 'run.php')
    open(path, 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', path], capture_output=True, text=True).stdout.strip()
def api(action, **body):
    return requests.post(API + action, json=body).json()
def day(offset):
    return time.strftime('%Y-%m-%d', time.gmtime(time.time() + 86400 * offset))
tmp = tempfile.mkdtemp()
DAY = 86400
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
KEYS = requests.get(API + 'public-key').json()['keys']
PW = php("echo WP_Application_Passwords::create_new_application_password(1, array('name' => 'offline test ' . time()))[0];")
def admin(method, path, **body):
    r = requests.request(method, API + 'admin/' + path, json=body, auth=('admin', PW))
    return r.status_code, r.json()
def saved(lid):
    return json.loads(php("echo wp_json_encode(CLS_Offline::all(%d));" % lid))
def sites(lid):
    return json.loads(php("echo wp_json_encode(cls_license(%d)['domains']);" % lid))

# ---- The license screen, in a browser session ----
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
def form(page):
    """The post form's hidden fields and the license fields a browser would send."""
    import re
    out = {}
    for tag in re.findall(r'<input[^>]*>', page[page.index('<form name="post"'):]):
        a = dict(re.findall(r'([a-z-]+)=[\'"]([^\'"]*)[\'"]', tag))
        if a.get('name') and a.get('type') in ('hidden', 'text', 'email', 'number', 'date'):
            out.setdefault(a['name'], a.get('value', ''))
    return out
page = s.get(SITE + '/wp-admin/post-new.php?post_type=cielo_license').text
check('Add license offers an offline key', 'name="cielo_license_offline"' in page and 'name="cielo_license_offline_site"' in page)
f = form(page)
lid = int(f['post_ID'])
fields = dict(cielo_license_email='studio@example.com', cielo_license_plugin='notebook', cielo_license_plan='paid', cielo_license_kind='manual', cielo_license_status='active', cielo_license_expires=day(300), cielo_license_max='1')
f.update(fields, post_status='publish', publish='Publish', post_title='Studio')
f.update(cielo_license_offline='1', cielo_license_offline_site='4F1C0A9BE27D.Device', cielo_license_offline_until=day(90), cielo_license_send='1')
page = s.post(SITE + '/wp-admin/post.php', data=f).text
rows = saved(lid)
check('publishing with the box ticked makes the license and its offline key at once', len(rows) == 1, rows)
key = rows[0]['offline_key']
check('the screen shows it to copy and as a download, with a notice', key in page and 'href="data:text/plain,' + key in page and 'The offline key is ready' in page)
mails = [json.loads(l) for l in open(ROOT + '/site/wp-content/mail.log')]
mail = next(m for m in reversed(mails) if m['to'] == 'studio@example.com')['message']
check('the license email carries the offline key too', key in mail and rows[0]['id'] and 'WordPress), enter this email' in mail, mail)
page = s.get(SITE + '/wp-admin/post.php?action=edit&post=%d' % lid).text
check('the notice shows once', 'The offline key is ready' not in page)
f = form(page); f.update(fields)
s.post(SITE + '/wp-admin/post.php', data=f)
check('saving again without the box makes no second one', len(saved(lid)) == 1)
check('the computer is one of the license\'s sites', sites(lid) == ['4f1c0a9be27d.device'], sites(lid))
seen = php("echo wp_json_encode(cls_license_seen(%d));" % lid)
check('making a key is not a check-in of that computer', seen == '[]', seen)

# ---- What the app sees, with no server ----
ME = '4f1c0a9be27d.device'
status, data = offline_check(key, 'notebook', ME, KEYS)
lic = php("echo get_post_meta(%d, '_license_key', true);" % lid)
check('the app finds it valid, with plan, includes, end date, key and email', status == 'valid' and data['plan'] == 'paid' and 'updates' in data['includes'].split(',') and data['expires'] == day(300) and data['key'] == lic and data['email'] == 'studio@example.com', (status, data))
check('wrapped over lines by an email it still works', offline_check('\n'.join(key[i:i+60] for i in range(0, len(key), 60)) + ' \r\n', 'notebook', ME, KEYS)[0] == 'valid')
check('it is refused on another computer', offline_check(key, 'notebook', 'other.device', KEYS)[0] == 'wrong_computer')
check('it is refused by another app', offline_check(key, 'later', ME, KEYS)[0] == 'wrong_product')
now = time.time()
check('its last day counts, the day after does not', offline_check(key, 'notebook', ME, KEYS, int(now // DAY + 90) * DAY + DAY - 1)[0] == 'valid' and offline_check(key, 'notebook', ME, KEYS, int(now // DAY + 91) * DAY)[0] == 'ended')
check('a clock set back before it was made is noticed', offline_check(key, 'notebook', ME, KEYS, now - 3 * DAY)[0] == 'clock')
prefix, payload, sig = key.split('.')
def b64(b): return base64.urlsafe_b64encode(b).decode().rstrip('=')
changed = dict(data, expires='lifetime', until='')
forged = '.'.join([prefix, b64(json.dumps(changed).encode()), sig])
check('a changed key is refused', offline_check(forged, 'notebook', ME, KEYS)[0] == 'invalid')
check('a cut-off key, a license key and nothing are refused', all(offline_check(x, 'notebook', ME, KEYS)[0] == 'invalid' for x in (key[:-9], lic, '', '..', 'CIELO1..', 'CIELO1.e30.e30', 'CIELO1.W10.AA')))
check('a key signed by a store the app does not know is refused', offline_check(key, 'notebook', ME, {'0' * 16: list(KEYS.values())[0]})[0] == 'invalid' and offline_check(key, 'notebook', ME, {data['kid']: base64.b64encode(b'x' * 32).decode()})[0] == 'invalid')
answer = api('verify', license_key=lic, email='studio@example.com', domain=ME, plugin='notebook')
check('its signature never passes for an answer\'s', not verify(dict(answer, signature=dict(answer['signature'], sig=base64.b64encode(base64.urlsafe_b64decode(sig + '==')).decode())), 'verify', 'notebook', ME, KEYS))

# ---- The same app gets online ----
check('online, the key inside is active on that computer already', answer['status'] == 'valid' and verify(answer, 'verify', 'notebook', ME, KEYS), answer)
r = api('activate', license_key=lic, email='studio@example.com', domain='second.device', plugin='notebook')
check('another computer finds the license full', r['status'] == 'domain_limit', r)

# ---- Management API, limits and refusals ----
code, r = admin('POST', 'licenses/%d/offline-key' % lid, site='second.device')
check('an offline key for one computer too many is refused', code == 409 and r['code'] == 'domain_limit' and ME in r['message'] and len(saved(lid)) == 1, (code, r))
code, r = admin('POST', 'licenses/%d/offline-key' % lid)
anyone = r.get('offline_key', '')
check('without a computer ID it works on any computer and uses no site', code == 201 and offline_check(anyone, 'notebook', 'whatever', KEYS)[0] == 'valid' and sites(lid) == [ME], (code, r))
check('without a last day it ends with the license', offline_check(anyone, 'notebook', 'x', KEYS, now + 299 * DAY)[0] == 'valid' and offline_check(anyone, 'notebook', 'x', KEYS, now + 302 * DAY)[0] == 'expired')
code, r = admin('POST', 'licenses/%d/offline-key' % lid, site=ME, until='+1 month')
check('a computer that has a site can get a new one, until a relative date', code == 201 and r['until'] > day(26) and sites(lid) == [ME], (code, r))
bad = [admin('POST', 'licenses/%d/offline-key' % lid, **b)[0] for b in (dict(until=day(-1)), dict(until='2030-02-31'), dict(site='my computer!'))]
check('a past or impossible last day and an odd computer ID are refused', bad == [400, 400, 400] and len(saved(lid)) == 3, bad)
code, r = admin('GET', 'licenses/%d' % lid)
check('the license lists its offline keys, newest first', [o['site'] for o in r['offline']] == [ME, '', ME], r.get('offline'))
check('only administrators can make one', requests.post(API + 'admin/licenses/%d/offline-key' % lid, json={}).status_code == 401)
audit = json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d)));" % lid))
made = [a for a in audit if a['action'] == 'offline_key']
check('each one is in the audit log, without the key itself', len(made) == 3 and 'CIELO1' not in json.dumps(made) and made[-1]['detail']['site'] == ME, made)

# ---- After the license changes ----
php("cls_remove_domain(%d, '%s', 'freed_admin'); cls_replace_key(%d);" % (lid, ME, lid))
page = s.get(SITE + '/wp-admin/post.php?action=edit&post=%d' % lid).text
check('the screen says a freed computer\'s key still works, and which used a replaced key', 'this computer was freed' in page and 'made with a replaced license key' in page and all(o['old_key'] for o in saved(lid)))
admin('POST', 'licenses/%d/revoke' % lid)
code, r = admin('POST', 'licenses/%d/offline-key' % lid)
check('a revoked license makes none', code == 409 and r['code'] == 'not_active', (code, r))
check('revoking does not reach one already out (as the guide says)', offline_check(key, 'notebook', ME, KEYS)[0] == 'valid')
ended = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'x@example.com', 'expires' => '2020-01-01'));"))
check('neither does one that has ended', admin('POST', 'licenses/%d/offline-key' % ended)[0] == 409)
all_id = int(php("echo cls_create_license(array('plugin' => 'all-access', 'email' => 'x@example.com'));"))
check('an all-access key works for every product, for life', offline_check(admin('POST', 'licenses/%d/offline-key' % all_id)[1]['offline_key'], 'later', 'x', KEYS, now + 9999 * DAY)[0] == 'valid')

# ---- Email wording, backup, privacy, big files ----
php("update_option('cls_emails', array('license_key' => array('subject' => '', 'body' => 'Key {key}'))); cls_send_license_email(%d, 'CIELO1.a.b'); cls_send_license_email(%d); delete_option('cls_emails');" % (all_id, all_id))
mails = [json.loads(l)['message'] for l in open(ROOT + '/site/wp-content/mail.log')][-2:]
check('a store\'s own email text without {offline_key} gets it added, only when there is one', 'CIELO1.a.b' in mails[0] and 'ffline' not in mails[1], mails)
backup = json.loads(php("echo wp_json_encode(CLS_Restore::export());"))
check('a licenses backup carries offline keys', any(key in json.dumps(l['meta'].get('_license_offline', '')) for l in backup['licenses']))
exported = php("echo wp_json_encode(CLS_Privacy::export('studio@example.com'));")
php("CLS_Privacy::erase('studio@example.com');")
check('the privacy tools export and erase them', key in exported and saved(lid) == [], '')
big = php("add_filter('pre_http_request', function() { return array('headers' => array(), 'body' => str_repeat('x', CLS_API::HASH_MAX), 'response' => array('code' => 200, 'message' => ''), 'cookies' => array(), 'filename' => null); }, 99); ini_set('memory_limit', '512M'); echo '[' . CLS_API::hash_zip('https://dl.example.com/app.exe') . ']';")
check('a release file too big to read whole is not pinned with a wrong hash', big == '[]', big)

# ---- WP-CLI and the JavaScript checker ----
if os.environ.get('WP_CLI'):
    out = subprocess.run(['php', os.environ['WP_CLI'], '--allow-root', '--path=' + ROOT + '/site', '--user=admin', 'cielo-license', 'offline-key', str(all_id), '--site=cli.device', '--until=+1 year'], capture_output=True, text=True)
    check('WP-CLI prints the offline key and nothing else', offline_check(out.stdout, 'notebook', 'cli.device', KEYS)[0] == 'valid' and out.stdout.count('\n') == 1, out.stdout + out.stderr)
if shutil.which('node'):
    kf = os.path.join(tmp, 'keys.json'); json.dump(KEYS, open(kf, 'w'))
    def js(text, product, me):
        p = os.path.join(tmp, 'k.license'); open(p, 'w').write(text)
        return subprocess.run(['node', os.path.join(SCRIPTS, 'check-offline-key.mjs'), p, product, me, kf], capture_output=True, text=True).stdout.split('\n')[0]
    got = [js(key, 'notebook', ME), js(key, 'notebook', 'other.device'), js(key, 'later', ME), js(forged, 'notebook', ME), js(lic, 'notebook', ME), js('CIELO1.e30.e30', 'notebook', ME)]
    check('the JavaScript checker agrees with the Python one', got == ['valid', 'wrong_computer', 'wrong_product', 'invalid', 'invalid', 'invalid'], got)

shutil.rmtree(tmp)
bad = [n for n, ok in results if not ok]
print('%d checks, %d failed' % (len(results), len(bad)))
sys.exit(1 if bad else 0)
