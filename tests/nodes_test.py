"""Cielo License Server nodes: a shop on another site sells this server's licenses
(join with a one-time code, plans and prices, orders, renewals, refunds, waiting
while the master is down, calls passed on), signed requests that can't be replayed
or forged, and a backup that copies, answers, and takes over.
Makes two more sites from the test site, on ports 8099 (shop) and 8097 (backup).
Needs WooCommerce, like woo_test.py; run after setup-site.sh."""
import base64, hashlib, html, json, os, re, shutil, signal, subprocess, sys, time, uuid, requests
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from cryptography.hazmat.primitives.serialization import Encoding, PublicFormat

ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
WORK = '/tmp/cls-nodes'
PORTS = {'master': 8098, 'shop': 8099, 'backup': 8097}
DIRS = {'master': ROOT, 'shop': WORK + '/shop', 'backup': WORK + '/backup'}
URL = {k: 'http://localhost:%d' % p for k, p in PORTS.items()}
API = {k: u + '/wp-json/cielo-licenses/v1/' for k, u in URL.items()}
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(site, code):
    f = '/tmp/cls-nodes-%s.php' % site
    open(f, 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:%d'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (PORTS[site], DIRS[site], code))
    return subprocess.run(['php', f], capture_output=True, text=True).stdout.strip()
def js(site, code):
    out = php(site, 'echo wp_json_encode((function () { global $wpdb; %s })());' % code)
    try: return json.loads(out)
    except ValueError: return out
def mails(site, to):
    f = DIRS[site] + '/site/wp-content/mail.log'
    if not os.path.exists(f): return []
    return [m for m in map(json.loads, open(f).read().splitlines()) if to in (m['to'] if isinstance(m['to'], list) else [m['to']])]
def day(n): return time.strftime('%Y-%m-%d', time.gmtime(time.time() + n * 86400))

if php('master', "echo class_exists('WooCommerce') ? 'yes' : 'no';") != 'yes':
    print('SKIP WooCommerce is not active (set WC_ZIP for setup-site.sh)'); sys.exit(0)

procs = {}
def start(site):
    d = DIRS[site]
    procs[site] = subprocess.Popen(['php', '-S', '127.0.0.1:%d' % PORTS[site], '-t', 'site', 'router.php'], cwd=d, stdout=open(d + '/server.log', 'a'), stderr=subprocess.STDOUT)
    for _ in range(100):
        try: requests.get(URL[site] + '/wp-login.php', timeout=5); return
        except requests.ConnectionError: time.sleep(0.1)
    sys.exit('The %s site did not start' % site)
def stop(site):
    p = procs.pop(site, None)
    if p: p.terminate(); p.wait()
def master_down(down):
    # The master's own server is started by tests/server.sh: a switch in this test's mu-plugin makes it answer 503.
    php('master', "update_option('nt_down', %d);" % (1 if down else 0))

shutil.rmtree(WORK, ignore_errors=True)
php('master', 'CLS_Signing::key_id();')  # Makes the store's key before the copies are made.
open(ROOT + '/site/wp-content/mu-plugins/nodes-test.php', 'w').write("<?php add_action('init', function () { if (get_option('nt_down') && PHP_SAPI === 'cli-server') { status_header(503); exit('down'); } }, 1);\n")
for site in ('shop', 'backup'):
    os.makedirs(DIRS[site])
    subprocess.run(['cp', '-a', ROOT + '/site', ROOT + '/router.php', DIRS[site]], check=True)
    for f in ('router.php', 'site/wp-config.php'):
        p = DIRS[site] + '/' + f; t = open(p).read().replace(ROOT + '/site', DIRS[site] + '/site').replace('localhost:8098', 'localhost:%d' % PORTS[site]); open(p, 'w').write(t)
    if os.path.exists(DIRS[site] + '/site/wp-content/mail.log'): os.remove(DIRS[site] + '/site/wp-content/mail.log')
    # Every license, also those that earlier tests left in the Trash.
    php(site, "global $wpdb; foreach ($wpdb->get_col(\"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'cielo_license'\") as $i) { wp_delete_post($i, true); }" + ("delete_option('cls_signing_secret');" if site == 'shop' else ''))
    start(site)

js('master', """$s = get_option('cls_products'); $s['atlas'] = array('name' => 'Acme Atlas', 'repo' => 'acme/notebook', 'updates_from' => 'server', 'max_domains' => 1); $s['globe'] = array('name' => 'Acme Globe', 'max_domains' => 1); update_option('cls_products', $s);
$p = get_option('cls_plans', array()); $p = is_array($p) ? $p : array();
$p['atlas'] = array('yearly' => array('name' => 'Yearly', 'term' => '+1 year', 'max_domains' => 1, 'price' => '20', 'woo_product_id' => 0, 'includes' => array('updates')), 'team' => array('name' => 'Team', 'term' => '+1 year', 'max_domains' => 5, 'price' => '90', 'woo_product_id' => 0, 'includes' => array('updates')), 'secret' => array('name' => 'Internal', 'term' => '', 'max_domains' => 0, 'price' => '1', 'woo_product_id' => 0, 'includes' => array('updates')));
update_option('cls_plans', $p); update_option('woocommerce_currency', 'USD'); return 1;""")

ADMIN = {}
def admin(site):
    if site not in ADMIN:
        s = requests.Session()
        s.post(URL[site] + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
        ADMIN[site] = s
    return ADMIN[site]
def page(site): return admin(site).get(URL[site] + '/wp-admin/edit.php?post_type=cielo_license&page=cls-nodes').text
def nonce(text, action, extra=''):
    """The nonce in the form that posts this action (and holds this text)."""
    for form in re.findall(r'<form[^>]*>.*?</form>', text, re.S):
        if 'value="%s"' % action in form and extra in form:
            return re.search(r'name="cls_nonce" value="([^"]+)"', form).group(1)
    return ''
def post(site, action, data, extra=''):
    data = dict(data, action=action, cls_nonce=nonce(page(site), action, extra))
    return html.unescape(admin(site).post(URL[site] + '/wp-admin/admin-post.php', data=data).text)
def notes(text): return re.findall(r'<div class="notice[^>]*>.*?</div>', text, re.S)
def code_in(text):
    m = re.search(r'value="([0-9a-f]{16}-(?:shop|backup)-[A-Za-z0-9]{32})"', text)
    return m.group(1) if m else ''

try:
    # ---- Joining ----
    r = post('master', 'cls_node_save', {'name': 'Acme Shop', 'role': 'shop', 'sell[]': ['atlas|yearly', 'atlas|team'], 'price[atlas|team]': '75.5'})
    code = code_in(r)
    check('adding a shop shows a one-time code', code.split('-')[1:2] == ['shop'], notes(r))
    check('the code is not shown again', code and code not in page('master') and code not in php('master', "echo wp_json_encode(get_option('cls_nodes'));"))
    NODE = php('master', "echo key(get_option('cls_nodes'));")
    r = post('shop', 'cls_node_connect', {'url': URL['master'] + '/', 'code': code[:-1] + ('a' if code[-1] != 'a' else 'b')})
    check('a wrong code is refused', 'This code is not known' in r and php('shop', 'echo CLS_Node::role();') == '')
    r = post('shop', 'cls_node_connect', {'url': URL['master'] + '/', 'code': code})
    check('the shop joins with the code', 'Connected. Each plan has a WooCommerce product' in r and php('shop', 'echo CLS_Node::role();') == 'shop', notes(r))
    check('the same code does not work twice', js('shop', "$o = CLS_Node::ask('enroll', array('code' => '%s', 'key' => CLS_Node::public_key(), 'url' => 'http://x.test/'), array('servers' => array('%s'), 'kid' => '%s')); return is_wp_error($o);" % (code, API['master'], code.split('-')[0])) is True)
    M = js('shop', "return array(CLS_Node::map(), CLS_Node::catalog());")
    MAP, CAT = M
    check('the shop gets the plans it may sell, no others', sorted(CAT['atlas']['plans']) == ['team', 'yearly'] and list(CAT) == ['atlas'], CAT)
    woo = js('shop', "$o = array(); foreach (CLS_Node::map()['atlas'] as $k => $i) { $p = wc_get_product($i); $o[$k] = array($p->get_name(), $p->get_regular_price(), $p->get_status(), $p->is_virtual()); } return $o;")
    check('each plan has a draft product at its price', woo == {'yearly': ['Acme Atlas – Yearly', '20', 'draft', True], 'team': ['Acme Atlas – Team', '75.50', 'draft', True]}, woo)
    js('shop', "foreach (CLS_Node::map()['atlas'] as $i) { $p = wc_get_product($i); $p->set_status('publish'); $p->set_regular_price('1'); $p->save(); } return 1;")
    check('a price typed in the shop gives way to the license server\'s', js('shop', "return wc_get_product(%d)->get_regular_price();" % MAP['atlas']['yearly']) == '20')
    check('only an administrator can open Nodes', requests.get(URL['master'] + '/wp-admin/edit.php?post_type=cielo_license&page=cls-nodes', allow_redirects=False).status_code == 302)

    # ---- Selling ----
    def buy(plan, email, qty=1, site='shop'):
        return js(site, "$o = wc_create_order(); $o->add_product(wc_get_product(%d), %d); $o->set_billing_email('%s'); $o->calculate_totals(); $o->save(); $o->payment_complete(); $k = array(); foreach ($o->get_items() as $i => $x) { $k = array_merge($k, (array) (wc_get_order_item_meta($i, '_cls_node_keys', true) ?: array())); } return array('id' => $o->get_id(), 'keys' => $k);" % (MAP['atlas'][plan], qty, email))
    def lic(key, site='master'): return js(site, "$i = cls_find_license('%s'); return $i ? cls_license($i) + array('node' => get_post_meta($i, '_cls_node', true)) : null;" % key)
    o1 = buy('yearly', 'buyer@shop.example')
    L = lic(o1['keys'][0]['key']) if o1['keys'] else None
    check('a paid order gets a license from the master', L and L['plugin'] == 'atlas' and L['plan'] == 'yearly' and L['email'] == 'buyer@shop.example' and L['expires'] == php('master', "echo cls_expiry_from_rule('+1 year');") and L['node'] == NODE, (o1, L))
    check('the shop itself keeps no license', php('shop', "$n = (array) wp_count_posts('cielo_license'); unset($n['auto-draft']); echo array_sum($n);") == '0')
    m = [x for x in mails('shop', 'buyer@shop.example') if o1['keys'][0]['key'] in x['message']]
    check('the key is in the order email', bool(m), mails('shop', 'buyer@shop.example'))
    php('shop', "wc_get_order(%d)->update_status('completed');" % o1['id'])
    check('later order states ask for nothing more', php('master', "echo count(CLS_Customer::license_ids('buyer@shop.example'));") == '1')
    o2 = buy('team', 'two@shop.example', 2)
    check('two bought, two licenses, for the plan\'s sites', len({k['key'] for k in o2['keys']}) == 2 and lic(o2['keys'][0]['key'])['max_domains'] == 5, o2)
    a = requests.post(API['master'] + 'activate', json={'license_key': o1['keys'][0]['key'], 'email': 'buyer@shop.example', 'domain': 'https://buyer.com', 'plugin': 'atlas', 'version': '1.0.0'}).json()
    check('the key activates at the master', a['status'] == 'valid', a)
    t = page('master')
    check('Nodes shows what the shop sold', '3 sales, 171.00 USD' in t and 'Sold a license' in t, re.findall(r'\d+ sales?,[^<]*', t))
    check('a node-sold license is changed at its shop', 'Bought at Acme Shop' in php('master', "echo CLS_Switch::panel(cls_license(%d), 1);" % L['id']))
    r3 = buy('yearly', 'buyer@shop.example')
    check('buying again long before the end gives a second license', r3['keys'][0]['key'] != o1['keys'][0]['key'])
    php('master', "update_post_meta(%d, '_license_expires', '%s');" % (L['id'], day(10)))
    o4 = buy('yearly', 'buyer@shop.example')
    check('buying again near the end renews the same key from its end', o4['keys'][0]['key'] == o1['keys'][0]['key'] and lic(o1['keys'][0]['key'])['expires'] == php('master', "echo cls_expiry_from_rule('+1 year', strtotime('%s 12:00 UTC'));" % day(10)), o4)

    # ---- Refund ----
    php('shop', "wc_get_order(%d)->update_status('refunded');" % o4['id'])
    check('refunding the renewal puts the old end back', lic(o1['keys'][0]['key'])['expires'] == day(10) and lic(o1['keys'][0]['key'])['status'] == 'active')
    php('shop', "wc_get_order(%d)->update_status('refunded');" % o1['id'])
    x = lic(o1['keys'][0]['key'])
    check('refunding the first order revokes the license and frees its sites', x['status'] == 'revoked' and x['domains'] == [], x)
    check('the order page says so', 'turned off or put back' in php('shop', "$o = wc_get_order(%d); foreach ($o->get_items() as $i => $x) { CLS_Node::show_key($i, $x, $o, true); }" % o1['id']))
    php('shop', "do_action('woocommerce_order_action_cls_node_revoke', wc_get_order(%d));" % o2['id'])
    check('the order action turns off every license of an order', all(lic(k['key'])['status'] == 'revoked' for k in o2['keys']))

    # ---- The master is down ----
    master_down(True)
    o5 = buy('yearly', 'late@shop.example')
    m = mails('shop', 'late@shop.example')
    check('while the master is down the order waits and the buyer reads that the key follows', o5['keys'] == [] and any('follows by email' in x['message'] for x in m), (o5, [re.findall(r'[^<>]{0,80}[Ll]icense key[^<>]{0,80}', x['message']) for x in m]))
    php('shop', "CLS_Node::work();")
    check('it is tried again, and still waits', js('shop', "return array(count(CLS_Node::waiting()), (int) CLS_Node::waiting()[0]->tries);")[0] == 1)
    php('shop', "$wpdb->query('UPDATE ' . CLS_Node::table() . ' SET made = made - 7200');")
    check('after an hour an administrator is told', 'has waited for the license server for more than an hour' in admin('shop').get(URL['shop'] + '/wp-admin/').text)
    o6 = buy('yearly', 'gone@shop.example')
    php('shop', "wc_get_order(%d)->update_status('cancelled');" % o6['id'])
    master_down(False)
    r = post('shop', 'cls_node_here', {'what': 'retry'}, 'value="retry"')
    k5 = js('shop', "foreach (wc_get_order(%d)->get_items() as $i => $x) { return wc_get_order_item_meta($i, '_cls_node_keys', true); }" % o5['id'])
    check('when it answers again, the key goes out by email', 'Nothing waits any more' in r and k5 and any(k5[0]['key'] in x['message'] and 'order #' in x['message'] for x in mails('shop', 'late@shop.example')), (notes(r), k5))
    check('an order cancelled while it waited gets no license', php('master', "echo count(CLS_Customer::license_ids('gone@shop.example'));") == '0')

    # ---- Forged, replayed and refused requests ----
    SECRET = php('shop', "echo get_option('cls_node_secret');")
    KID = php('master', 'echo CLS_Signing::key_id();')
    key = Ed25519PrivateKey.from_private_bytes(base64.b64decode(SECRET)[:32])
    def envelope(action, data, k=key, node=None, t=None, kid=KID, ident=None):
        d = json.dumps(data); t = str(int(t or time.time())); ident = ident or str(uuid.uuid4()); node = node or NODE
        msg = '\n'.join(['cls-node-v1', action, node, t, ident, kid, hashlib.sha256(d.encode()).hexdigest()])
        return {'node': node, 'time': t, 'id': ident, 'kid': kid, 'data': d, 'signature': base64.b64encode(k.sign(msg.encode())).decode()}
    def ask(action, env, site='master'):
        r = requests.post(API[site] + 'node/' + action, json=env); b = r.json()
        return r.status_code, json.loads(b['data']) if 'data' in b else b
    sale = lambda ref, **k: dict({'ref': ref, 'order': '1', 'product': 'atlas', 'plan': 'yearly', 'email': 'raw@shop.example', 'amount': '20', 'currency': 'USD'}, **k)
    e = envelope('issue', sale('900:1:0'))
    c, first = ask('issue', e)
    check('a signed request works', c == 200 and first['status'] == 'ok', first)
    check('the same request again is refused', ask('issue', e)[1]['status'] == 'replayed')
    c, again = ask('issue', envelope('issue', sale('900:1:0')))
    check('the same sale asked again gets the same license', again.get('key') == first['key'] and php('master', "echo count(CLS_Customer::license_ids('raw@shop.example'));") == '1', again)
    other = Ed25519PrivateKey.generate()
    check('another key is refused', ask('issue', envelope('issue', sale('901:1:0'), k=other))[0] == 403)
    check('a request for another store is refused', ask('issue', envelope('issue', sale('902:1:0'), kid='0' * 16))[0] == 403)
    bad = envelope('issue', sale('903:1:0')); bad['data'] = bad['data'].replace('yearly', 'team')
    check('a changed request is refused', ask('issue', bad)[0] == 403)
    check('a request made for one action is refused for another', ask('refund', envelope('issue', sale('904:1:0')))[0] == 403)
    check('an old request is refused, with the time', ask('issue', envelope('issue', sale('905:1:0'), t=time.time() - 3600))[1]['status'] == 'clock')
    check('a plan the shop may not sell is refused', ask('issue', envelope('issue', sale('906:1:0', plan='secret')))[1]['status'] == 'not_allowed')
    check('a product it may not sell is refused', ask('issue', envelope('issue', sale('907:1:0', product='notebook', plan='paid')))[1]['status'] == 'not_allowed')
    own = js('master', "$i = cls_create_license(array('plugin' => 'atlas', 'email' => 'direct@shop.example', 'kind' => 'paid', 'plan' => 'yearly', 'expires' => '%s')); return array($i, get_post_meta($i, '_license_key', true));" % day(30))
    check('a shop can\'t touch a license it did not sell', ask('renew', envelope('renew', sale('908:1:0', license=own[1])))[1]['status'] == 'not_yours')
    r = ask('renew', envelope('renew', sale('909:1:0', license=first['key'], plan='team')))[1]
    check('a plan change keeps the key', r['status'] == 'ok' and r['key'] == first['key'] and r['plan'] == 'team' and r['sites'] == 5, r)
    r = ask('refund', envelope('refund', {'sale': '909'}))[1]
    x = lic(first['key'])
    check('its refund goes back to the old plan', r['keys'] == [first['key']] and x['plan'] == 'yearly' and x['max_domains'] == 1, (r, x))
    check('a refunded sale asked again makes nothing', ask('renew', envelope('renew', sale('909:1:0', license=first['key'], plan='team')))[1]['status'] == 'taken_back')
    check('a shop can\'t ask for the copy', ask('copy', envelope('copy', {}))[1]['status'] == 'not_allowed')

    # ---- Calls passed on ----
    call = {'license_key': first['key'], 'email': 'raw@shop.example', 'domain': 'relay.com', 'plugin': 'atlas', 'version': '1.0.0'}
    check('a shop does not answer for the master\'s products by itself', requests.post(API['shop'] + 'activate', json=call).json()['status'] == 'invalid')
    post('shop', 'cls_node_here', {'what': 'save', 'relay': '1'}, 'value="save"')
    a = requests.post(API['shop'] + 'activate', json=call); j = a.json()
    msg = '\n'.join(['cls-sig-v1', 'activate', 'relay.com', 'atlas', j['status'], j.get('expires', ''), j.get('updates_end', ''), '', '', '', j.get('includes', ''), str(j['signature']['ts'])])
    mk = base64.b64decode(php('master', 'echo CLS_Signing::public_key();'))
    from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey
    try: Ed25519PublicKey.from_public_bytes(mk).verify(base64.b64decode(j['signature']['sig']), msg.encode()); good = True
    except Exception: good = False
    check('turned on, it passes calls on and the master\'s signature holds', j['status'] == 'valid' and j['signature']['kid'] == KID and good, j)
    check('calls about its own products it answers itself', requests.post(API['shop'] + 'verify', json=dict(call, plugin='notebook')).json()['status'] == 'invalid')
    t = str(int(time.time())); body = json.dumps(call)
    def relay_ip(signer):
        s = base64.b64encode(signer.sign('\n'.join(['cls-relay-v1', NODE, t, '198.51.100.7', hashlib.sha256(body.encode()).hexdigest()]).encode())).decode()
        return php('master', "$r = new WP_REST_Request('POST', '/cielo-licenses/v1/verify'); $r->set_body('%s'); $r->set_header('X-Cielo-Relay', '%s;%s;198.51.100.7;%s'); CLS_Nodes::relayed(null, null, $r); echo cls_client_ip();" % (body, NODE, t, s))
    check('the visitor\'s address counts, when the shop signed it', relay_ip(key) == '198.51.100.7' and relay_ip(other) != '198.51.100.7')

    # ---- The backup ----
    r = post('master', 'cls_node_save', {'name': 'Spare', 'role': 'backup', 'listed': '1'}); bcode = code_in(r)
    r = post('shop', 'cls_node_connect', {'url': URL['master'], 'code': bcode})
    check('a connected shop can\'t also be something else', 'already works for' in r or not nonce(page('shop'), 'cls_node_connect'))
    php('backup', "update_option('nt_keep', get_option('cls_signing_secret')); delete_option('cls_signing_secret');")
    r = post('backup', 'cls_node_connect', {'url': URL['master'], 'code': bcode})
    check('a backup without the store\'s key is told to get it', 'needs the license server\'s own signing key' in r and php('backup', 'echo CLS_Node::role();') == '', notes(r))
    php('backup', "update_option('cls_signing_secret', get_option('nt_keep'));")
    php('backup', "wp_insert_post(array('post_type' => 'cielo_license', 'post_status' => 'auto-draft', 'post_title' => 'Auto Draft'));")  # An opened Add license screen is no license.
    r = post('backup', 'cls_node_connect', {'url': URL['master'], 'code': bcode})
    n = php('master', "$n = (array) wp_count_posts('cielo_license'); unset($n['auto-draft']); echo array_sum($n);")
    check('a backup joins and copies every license', 'The first copy is here' in r and php('backup', "$n = (array) wp_count_posts('cielo_license'); unset($n['auto-draft']); echo array_sum($n);") == n and int(n) > 3, (n, notes(r)))
    x, y = lic(first['key']), lic(first['key'], 'backup')
    check('a copied license is the same', all(x[k] == y[k] for k in ('plugin', 'plan', 'email', 'expires', 'status', 'domains', 'max_domains')), (x, y))
    v = {s: requests.post(API[s] + 'verify', json=call).json() for s in ('master', 'backup')}
    check('the backup answers products with the store\'s signature', v['backup']['status'] == 'valid' and v['backup']['signature']['kid'] == KID and v['backup']['terms'] == v['master']['terms'], v)
    BK = [i for i, d in js('master', "return get_option('cls_nodes');").items() if d['role'] == 'backup'][0]
    php('master', "$n = get_option('cls_nodes'); $n['%s']['url'] = 'https://spare.example.com/wp-json/cielo-licenses/v1/'; update_option('cls_nodes', $n);" % BK)
    terms = json.loads(requests.post(API['master'] + 'verify', json=call).json()['terms'])
    check('the signed terms name the backup after the server', terms.get('servers') == [API['master'], 'https://spare.example.com/wp-json/cielo-licenses/v1/'], terms)
    check('activating where it is active works on the backup', requests.post(API['backup'] + 'activate', json=call).json()['status'] == 'valid')
    for what, data in (('activate', dict(call, domain='new.com')), ('deactivate', call), ('claim', {'plugin': 'atlas'}), ('fetch', call)):
        r = requests.post(API['backup'] + what, json=data)
        check('the backup leaves %s to the master' % what, r.status_code == 503 and r.json()['status'] == 'read_only', r.text[:200])
    check('the backup makes no licenses', php('backup', "echo cls_create_license(array('plugin' => 'atlas', 'email' => 'x@y.example'));") == '0')
    check('and says so on its screens', 'This is a backup of the license server' in admin('backup').get(URL['backup'] + '/wp-admin/edit.php?post_type=cielo_license').text)
    check('the backup refuses shops', ask('catalog', envelope('catalog', {}), 'backup')[0] == 503)
    php('master', "wp_delete_post(%d, true); update_post_meta(cls_find_license('%s'), '_license_max_domains', 7);" % (own[0], first['key']))
    php('backup', "update_post_meta(cls_find_license('%s'), '_license_email', 'changed@here.example'); var_dump(CLS_Backup::refresh());" % first['key'])
    y = lic(first['key'], 'backup')
    check('the next copy brings changes and deletions', y['max_domains'] == 7 and y['email'] == 'raw@shop.example' and lic(own[1], 'backup') is None, y)
    before = php('master', "echo CLS_Nodes::last('%s', 'copy');" % BK)
    check('nothing changed: nothing is copied', js('backup', "$m = CLS_Node::master(); $o = CLS_Node::ask('copy', array('have' => $m['hash'])); CLS_Backup::refresh(); $m = CLS_Node::master(); $o = CLS_Node::ask('copy', array('have' => $m['hash'])); return isset($o['copy']);") is False)
    php('backup', "$all = array_sum((array) wp_count_posts('cielo_license')) + 40; for ($n = 0; $n < $all; $n++) { $p = wp_insert_post(array('post_type' => 'cielo_license', 'post_status' => 'publish', 'post_title' => 'ghost')); update_post_meta($p, '_license_key', 'GHOST-' . $n); update_post_meta($p, '_cls_copy_of', 900000 + $n); }")
    php('master', "update_post_meta(cls_find_license('%s'), '_license_max_domains', 8);" % first['key'])
    r = post('backup', 'cls_node_here', {'what': 'copy'}, 'value="copy"')
    check('a copy that lost most licenses is not taken', 'so this backup keeps what it has' in r and lic('GHOST-1', 'backup'), notes(r))
    r = post('backup', 'cls_node_here', {'what': 'anyway', 'sure': '1'}, 'value="anyway"')
    check('unless an administrator says so', 'up to date' in r and lic('GHOST-1', 'backup') is None and lic(first['key'], 'backup'), notes(r))

    # ---- Taking over ----
    php('shop', "CLS_Node::change(array('servers' => array('%s', '%s')));" % (API['master'], API['backup']))
    master_down(True)
    o7 = buy('yearly', 'after@shop.example')
    check('before the backup takes over, orders wait', o7['keys'] == [])
    r = post('backup', 'cls_node_here', {'what': 'promote'}, 'value="promote"')
    check('taking over needs the tick', 'tick the box first' in r and php('backup', 'echo CLS_Node::role();') == 'backup')
    r = post('backup', 'cls_node_here', {'what': 'promote', 'sure': '1'}, 'value="promote"')
    check('the backup becomes the master', 'This site is now the license server' in r and php('backup', 'echo CLS_Node::role();') == '', notes(r))
    php('shop', "delete_transient('cls_node_down'); $wpdb->query('UPDATE ' . CLS_Node::table() . ' SET next_at = 0'); CLS_Node::work();")
    k7 = js('shop', "foreach (wc_get_order(%d)->get_items() as $i => $x) { return wc_get_order_item_meta($i, '_cls_node_keys', true); }" % o7['id'])
    check('the shop finds it, and the waiting order gets its key', k7 and lic(k7[0]['key'], 'backup')['email'] == 'after@shop.example', k7)
    check('a sale the old master made is known: the same key again', ask('issue', envelope('issue', sale('900:1:0')), 'backup')[1].get('key') == first['key'])
    check('it activates new sites now', requests.post(API['backup'] + 'activate', json={'license_key': k7[0]['key'], 'email': 'after@shop.example', 'domain': 'fresh.com', 'plugin': 'atlas', 'version': '1.0.0'}).json()['status'] == 'valid')
    master_down(False)

    # ---- Ending access ----
    t = page('master'); form = [f for f in re.findall(r'<form[^>]*>.*?</form>', t, re.S) if 'value="end"' in f and NODE in f][0]
    r = html.unescape(admin('master').post(URL['master'] + '/wp-admin/admin-post.php', data={'action': 'cls_node_act', 'node': NODE, 'what': 'end', 'cls_nonce': re.search(r'name="cls_nonce" value="([^"]+)"', form).group(1)}).text)
    check('a shop\'s access can be ended', 'Access ended' in r and ask('catalog', envelope('catalog', {}))[1]['status'] == 'node_revoked')
    php('shop', "CLS_Node::change(array('servers' => array('%s'))); CLS_Node::sync();" % API['master'])
    check('then its plans can\'t be bought there', js('shop', "return wc_get_product(%d)->is_purchasable();" % MAP['atlas']['yearly']) is False)
    check('the licenses it sold keep working', requests.post(API['master'] + 'verify', json=call).json()['status'] == 'valid')
    r = post('shop', 'cls_node_here', {'what': 'leave', 'sure': '1'}, 'value="leave"')
    check('a shop can disconnect', 'Disconnected' in r and php('shop', 'echo CLS_Node::role();') == '')
finally:
    for site in list(procs): stop(site)
    master_down(False)
    os.remove(ROOT + '/site/wp-content/mu-plugins/nodes-test.php')
    shutil.rmtree(WORK, ignore_errors=True)

bad = [n for n, ok in results if not ok]
print('%d checks, %d failed' % (len(results), len(bad)))
sys.exit(1 if bad else 0)
