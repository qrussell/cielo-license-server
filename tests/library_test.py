"""Cielo License Server library checks: adding templates, content and add-ons under
Licenses > Library, the private folder, the catalog and fetch calls and their signed
links, who is refused, counting, privacy, and add-on products. Run after setup-site.sh."""
import hashlib, io, json, os, re, subprocess, sys, zipfile, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
POST = SITE + '/wp-admin/admin-post.php'
PAGE = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-library'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-lib.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-lib.php'], capture_output=True, text=True).stdout.strip()
def js(code): return json.loads(php('echo wp_json_encode((function () { %s })());' % code))
def plugin_zip(name='acme-extra/acme-extra.php', text='<?php\n/**\n * Plugin Name: Acme Extra\n */\n'):
    b = io.BytesIO(); z = zipfile.ZipFile(b, 'w'); z.writestr(name, text); z.writestr(name.split('/')[0] + '/readme.txt', 'hi'); z.close(); return b.getvalue()

php("$s = get_option('cls_products'); $s['lib'] = array('name' => 'Lib Widgets', 'repo' => 'acme/lib', 'unlicensed' => 'update'); update_option('cls_products', $s); $p = (array) get_option('cls_plans', array()); $p['lib'] = array('all' => array('name' => 'All', 'term' => '', 'max_domains' => 1, 'woo_product_id' => 0, 'includes' => array('updates', 'templates', 'addons')), 'basic' => array('name' => 'Basic', 'term' => '', 'max_domains' => 1, 'woo_product_id' => 0, 'includes' => array('updates'))); update_option('cls_plans', $p);")
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})

def add(slug, version, kind, name, data, title='', needs='', who=s):
    page = who.get(PAGE).text
    nonce = re.search(r'name="action" value="cls_library_add">\s*<input type="hidden" id="cls_nonce" name="cls_nonce" value="(\w+)"', page)
    r = who.post(POST, data={'action': 'cls_library_add', 'cls_nonce': nonce.group(1) if nonce else '', 'plugin': 'lib', 'kind': kind, 'slug': slug, 'version': version, 'title': title or slug.title(), 'needs': needs}, files={'file': (name, data)})
    err = re.search(r'notice-error inline"><p>([^<]+)', r.text)
    return 'Added. Sites notice' in r.text, err.group(1) if err else r.status_code
PACK = b'{"pages": ["one"]}'

# ---- Adding ----
check('the page starts empty and explains itself', 'Nothing here yet' in s.get(PAGE).text and 'only licensed sites can download' in s.get(PAGE).text)
check('a template is added', add('pack', '1.0', 'template', 'pack.json', PACK, 'Meeting pack')[0])
check('an add-on is added', add('extra', '1.0', 'addon', 'extra.zip', plugin_zip(), needs='2.0')[0])
for name, args in {
    'PHP as a template': ('evil', '1.0', 'template', 'evil.php', b'<?php echo 1;'),
    'JSON with PHP in it': ('evil', '1.0', 'content', 'evil.json', b'{"a": "<?php echo 1;"}'),
    'a zip as a template': ('evil', '1.0', 'template', 'evil.zip', plugin_zip()),
    'a zip without a plugin': ('evil', '1.0', 'addon', 'evil.zip', plugin_zip(text='<?php\n')),
    'a zip that climbs out of its folder': ('evil', '1.0', 'addon', 'evil.zip', plugin_zip('acme/../../evil.php')),
    'the same version again': ('pack', '1.0', 'template', 'pack.json', PACK),
    'a version that is not one': ('pack', 'new', 'template', 'pack.json', PACK),
    'another kind for an item': ('pack', '2.0', 'content', 'pack.json', PACK)}.items():
    ok, err = add(*args)
    check('refused: ' + name, not ok and isinstance(err, str), err)
check('and none of them was kept', js("return count(CLS_Library::all('lib'));") == 2)
sub = requests.Session()
php("wp_insert_user(array('user_login' => 'libreader', 'user_pass' => 'reader-pass-123', 'user_email' => 'libreader@example.test', 'role' => 'editor'));")
sub.post(SITE + '/wp-login.php', data={'log': 'libreader', 'pwd': 'reader-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
check('others can\'t open the page or add', sub.get(PAGE).status_code == 403 and not add('x', '1.0', 'template', 'x.json', PACK, who=sub)[0])

# ---- The folder ----
info = js("$i = CLS_Library::newest('lib')['pack']; return array($i['file'], $i['sha256'], CLS_Library::dir(), file_get_contents(CLS_Library::dir() . '/.htaccess'));")
check('files have names that say nothing, and the folder is closed', re.match(r'^[0-9a-f]{40}\.bin$', info[0]) and 'Require all denied' in info[3] and info[1] == hashlib.sha256(PACK).hexdigest(), info)
php("set_transient('cls_library_probe', 'open', 60);")
check('a web server that ignores the rules is reported', 'ignores the rules that close the folder' in s.get(PAGE).text)
php("set_transient('cls_library_probe', 'closed', 60);")

# ---- catalog and fetch ----
KEYS = js("$o = array(); foreach (array('all', 'basic') as $p) { $id = cls_create_license(array('plugin' => 'lib', 'email' => 'lib@example.test', 'plan' => $p, 'kind' => 'paid')); $o[$p] = array($id, cls_license($id)['key']); } return $o;")
def call(action, plan='all', domain='lib.example.org', **more):
    body = {'license_key': KEYS[plan][1] if plan else '', 'email': 'lib@example.test', 'plugin': 'lib', 'domain': domain, 'version': '2.1'}
    body.update(more)
    return requests.post(API + action, json=body).json()
def items(r): return {i['slug']: i for i in json.loads(r['items'])} if r.get('items') else {}
for plan, d in (('all', 'lib.example.org'), ('basic', 'basic.example.org')): call('activate', plan, d)
r = call('catalog'); got = items(r)
check('a valid license gets the list', r['status'] == 'valid' and set(got) == {'pack', 'extra'} and got['pack'] == {'slug': 'pack', 'kind': 'template', 'version': '1.0', 'title': 'Meeting pack', 'size': len(PACK), 'sha256': info[1], 'needs': ''} and got['extra']['needs'] == '2.0', r)
signed = js("""$r = json_decode(%s, true); $f = array('action' => 'catalog', 'site' => 'lib.example.org', 'plugin' => 'lib', 'ts' => $r['signature']['ts']); foreach (array('status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes') as $k) { $f[$k] = isset($r[$k]) ? $r[$k] : ''; }
return array(sodium_crypto_sign_verify_detached(base64_decode($r['signature']['sig']), CLS_Signing::message($f), base64_decode(CLS_Signing::public_key())), hash('sha256', $r['items']) === $r['package_sha256']);""" % json.dumps(json.dumps(r)).replace('$', '\\$'))
check('the list is signed by its SHA-256', signed == [True, True], signed)
check('a plan without templates or add-ons gets an empty list', items(call('catalog', 'basic', 'basic.example.org')) == {})
check('another site gets none', call('catalog', domain='elsewhere.example.org')['status'] == 'site_inactive')
check('nor a wrong email, or no license', call('catalog', email='x@example.test')['status'] == 'email_mismatch' and 'items' not in call('catalog', None))
check('nor another product', call('catalog', plugin='notebook')['status'] == 'wrong_plugin')
r = call('fetch', item='pack'); link = r.get('package', '')
f = requests.get(link)
check('fetch gives a link to the file with its SHA-256', f.status_code == 200 and f.content == PACK and r['package_sha256'] == info[1] and r['new_version'] == '1.0', (r, f.status_code))
check('sent as a download that nobody caches', 'attachment' in f.headers.get('Content-Disposition', '') and 'no-cache' in f.headers.get('Cache-Control', '') and f.headers.get('X-Content-Type-Options') == 'nosniff', dict(f.headers))
check('a changed link does nothing', requests.get(link.replace('d=lib.', 'd=lab.')).status_code == 403 and requests.get(re.sub(r'([?&])i=\d+', r'\1i=2', link) if 'i=2&' not in link else link.replace('i=2&', 'i=1&')).status_code == 403)
old = js("$m = new ReflectionMethod('CLS_Library', 'sign'); $m->setAccessible(true); $a = array('i' => CLS_Library::newest('lib')['pack']['id'], 'l' => %d, 'd' => 'lib.example.org', 'e' => time() - 5); $a['s'] = $m->invoke(null, $a); return add_query_arg($a, cls_api_url() . 'item');" % KEYS['all'][0])
check('nor one older than an hour', requests.get(old).json()['status'] == 'link_expired')
check('no such item', call('fetch', item='nothing')['status'] == 'no_item' and call('fetch')['status'] == 'no_item')
check('nor one the plan does not include', call('fetch', 'basic', 'basic.example.org', item='pack')['status'] == 'no_item')

# ---- A new version, and the mark that tells sites ----
mark = js("return CLS_Library::mark('lib');")
t = json.loads(call('update')['terms'])
check('the signed terms carry a mark of the library', t.get('library') == mark and mark, t)
check('a new version is added', add('pack', '1.10', 'template', 'pack.json', b'{"pages": []}', 'Meeting pack')[0] and add('pack', '1.9', 'template', 'pack.json', b'{"pages": [9]}', 'Meeting pack')[0])
check('sites get the highest version, and the mark changes', items(call('catalog'))['pack']['version'] == '1.10' and js("return CLS_Library::mark('lib');") != mark)

# ---- Counting, privacy, blocked and ended ----
page = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', s.get(PAGE).text))
check('downloads are counted per version', '1 on 1 sites' in page and '(older)' in page, page[-600:])
check('and shown on the site\'s page', 'From the library' in s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-sites&site=lib.example.org').text)
r = js("$e = wp_list_filter(CLS_Privacy::export('lib@example.test')['data'], array('group_id' => 'cielo-license-library')); return array_values($e);")
check('they are in the privacy export', len(r) == 1 and 'Meeting pack 1.0' in json.dumps(r), r)
link = call('fetch', item='pack')['package']
php("CLS_Sites::block('lib.example.org');")
check('a blocked site gets nothing, not even with a link it has', call('catalog')['status'] == 'site_blocked' and requests.get(link).status_code == 403)
php("CLS_Sites::unblock('lib.example.org');")
check('unblocked, the link works', requests.get(link).status_code == 200)
php("update_post_meta(%d, '_license_expires', gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS));" % KEYS['all'][0])
r = call('catalog')
check('an ended license gets no list, no item and no file', r['status'] == 'expired' and 'items' not in r and call('fetch', item='pack')['status'] == 'expired' and requests.get(link).status_code == 403, r)
php("update_option('cls_allow_list', array(array('domain' => 'full.example.org', 'product' => 'lib')));")
r = call('catalog', None, 'full.example.org'); f = call('fetch', None, 'full.example.org', item='extra')
check('a site with full access gets everything without a key', set(items(r)) == {'pack', 'extra'} and requests.get(f.get('package', SITE + '/nope')).content[:2] == b'PK', (r, f))
php("delete_option('cls_allow_list'); CLS_Privacy::erase('lib@example.test');")
check('erasing a customer forgets which site downloaded what', js("return count(CLS_Library::downloads_of('lib.example.org'));") == 0)

# ---- Deleting ----
page = s.get(PAGE).text
m = re.search(r'name="item" value="(\d+)">\s*<input type="hidden" id="cls_nonce" name="cls_nonce" value="(\w+)"', page)
n = js("return count(glob(CLS_Library::dir() . '/*.bin'));")
r = s.post(POST, data={'action': 'cls_library_delete', 'item': m.group(1), 'cls_nonce': m.group(2)})
check('deleting removes the version and its file', 'Deleted here' in r.text and js("return count(glob(CLS_Library::dir() . '/*.bin'));") == n - 1)

# ---- Add-on products ----
php("$s = get_option('cls_products'); $s['lib-pro'] = array('name' => 'Lib Pro', 'repo' => '', 'addon_of' => 'lib', 'buy_url' => 'https://shop.example.com/lib-pro/'); update_option('cls_products', $s);")
t = json.loads(call('update', None, 'new.example.org')['terms'])
check('a product can be sold as an add-on of another, listed in that one\'s terms', t.get('addons') == [{'id': 'lib-pro', 'name': 'Lib Pro', 'price': '', 'url': 'https://shop.example.com/lib-pro/'}], t)
check('the field is on the product card and in cielo-license.json', 'addon_of' in s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text)

php("foreach (CLS_Library::all() as $i) { CLS_Library::delete($i['id']); } $s = get_option('cls_products'); unset($s['lib'], $s['lib-pro']); update_option('cls_products', $s); $p = get_option('cls_plans'); unset($p['lib']); update_option('cls_plans', $p);")
failed = [n for n, ok in results if not ok]
print('%d checks, %d failed' % (len(results), len(failed)))
sys.exit(1 if failed else 0)
