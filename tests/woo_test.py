"""Cielo License Server WooCommerce checks: paid orders give one license per unit,
guest buyers get an account, renewals keep the key, refunds and cancellations take
licenses back, keys on the receipt. Needs WooCommerce on the test site:
WC_ZIP=/path/woocommerce.zip tests/setup-site.sh, then run api_test.py and this."""
import json, os, re, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-w.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-w.php'], capture_output=True, text=True).stdout.strip()

def api(action, **body):
    r = requests.post(API + action, json=body)
    try: return r.status_code, r.json()
    except Exception: return r.status_code, {}

def mails(to):
    if not os.path.exists(MAIL): return []
    return [m for m in map(json.loads, open(MAIL).read().splitlines()) if to in (m['to'] if isinstance(m['to'], list) else [m['to']])]

if php("echo class_exists('WooCommerce') ? 'yes' : 'no';") != 'yes':
    print('SKIP WooCommerce is not active (set WC_ZIP for setup-site.sh)'); sys.exit(0)
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")

PID = php("""$p = new WC_Product_Simple(); $p->set_name('Pro license'); $p->set_regular_price('59'); $p->set_virtual(true); $p->save();
$s = get_option('cls_products'); $s['pro'] = array('name'=>'Pro','repo'=>'acme/notebook','unlicensed'=>'nothing','woo_product_id'=>$p->get_id(),'free_from'=>'','free_until'=>'','free_expires'=>'','paid_expires'=>'','max_domains'=>1); update_option('cls_products', $s);
echo $p->get_id();""")
check('HPOS (order tables) is on, as on new WooCommerce sites', php("echo \\Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled() ? 'yes' : 'no';") == 'yes', '')

def order(email, qty=1, customer=0):
    return php("""$o = wc_create_order(array('customer_id'=>%d)); $o->add_product(wc_get_product(%s), %d); $o->set_billing_email('%s'); $o->set_billing_first_name('Gus'); $o->set_billing_last_name('Buyer'); $o->calculate_totals(); $o->save(); $o->payment_complete(); echo $o->get_id();""" % (customer, PID, qty, email))

def keys_of(oid):
    return json.loads(php("""$o = wc_get_order(%s); $k = array(); foreach ($o->get_items() as $id => $it) { foreach ((array) wc_get_order_item_meta($id, '_cielo_license_ids', true) as $l) { $k[] = get_post_meta($l, '_license_key', true); } } echo wp_json_encode($k);""" % oid))

def lic(key):
    return json.loads(php("echo wp_json_encode(cls_license(cls_find_license('%s')));" % key))

# Guest checkout, two units
oid = order('guest@example.test', qty=2)
keys = keys_of(oid)
check('a paid order gives one license per unit bought', len(keys) == 2 and len(set(keys)) == 2 and all(k.startswith('CIELO-') for k in keys), keys)
L = lic(keys[0]) if keys else {}
check('the licenses are paid, lifetime, one site, for that product', L.get('kind') == 'paid' and L.get('expires') == '' and L.get('max_domains') == 1 and L.get('plugin') == 'pro', L)
u = json.loads(php("$u = get_user_by('email','guest@example.test'); echo wp_json_encode($u ? array('id'=>$u->ID,'roles'=>$u->roles) : null);"))
check('a guest buyer gets a subscriber account that owns the licenses', u and u['roles'] == ['subscriber'] and L.get('owner') == u['id'], (u, L.get('owner')))
check('the new account gets a choose-password email', any('password' in m['message'].lower() or 'Login Details' in m['subject'] for m in mails('guest@example.test')), '')
again = php("do_action('woocommerce_order_status_completed', %s); echo count(get_posts(array('post_type'=>'cielo_license','posts_per_page'=>-1,'fields'=>'ids','meta_key'=>'_license_plugin','meta_value'=>'pro')));" % oid)
check('WooCommerce\'s other "paid" hooks make no second set', again == '2', again)
receipt = php("$o = wc_get_order(%s); foreach ($o->get_items() as $id => $it) { do_action('woocommerce_order_item_meta_end', $id, $it, $o, false); }" % oid)
check('both keys and the terms are on the receipt', all(k in receipt for k in keys) and 'License keys:' in receipt and 'sole discretion' in receipt, receipt[:300])
php("wp_set_password('guest-pass-123', get_user_by('email','guest@example.test')->ID);")
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': u['id'] and php("echo get_userdata(%s)->user_login;" % u['id']), 'pwd': 'guest-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
page = s.get(SITE + '/my-licenses/').text
check('the buyer sees both licenses on My licenses', all(k in page for k in keys), '')

# Refund
code, r = api('activate', license_key=keys[0], email='guest@example.test', domain='buyer-shop.com', plugin='pro')
check('a bought key activates', r.get('status') == 'valid', r)
php("wc_get_order(%s)->update_status('refunded');" % oid)
L = lic(keys[0])
check('a full refund revokes the order\'s licenses and frees their sites', L['status'] == 'revoked' and L['domains'] == [] and lic(keys[1])['status'] == 'revoked', L)
code, r = api('verify', license_key=keys[0], email='guest@example.test', domain='buyer-shop.com', plugin='pro')
check('a refunded key is refused', r.get('status') == 'revoked', r)
note = php("echo wp_json_encode(array_map(function($n){return $n->content;}, wc_get_order_notes(array('order_id'=>%s))));" % oid)
check('the order notes say which keys were taken back', keys[0] in note, note[:200])

# Cancellation
oid2 = order('guest@example.test')
k2 = keys_of(oid2)
check('a signed-in or returning buyer with a running license gets a new license', len(k2) == 1 and k2[0] not in keys and lic(k2[0])['owner'] == u['id'], k2)
php("wc_get_order(%s)->update_status('cancelled');" % oid2)
check('a cancelled order revokes its license', lic(k2[0])['status'] == 'revoked', lic(k2[0]))

# Renewal of an ended license keeps the key; a refund puts it back
old = php("$id = cls_create_license(array('plugin'=>'pro','email'=>'guest@example.test','kind'=>'free','expires'=>'2020-01-01','owner'=>%s)); echo get_post_meta($id,'_license_key',true);" % u['id'])
oid3 = order('guest@example.test', customer=u['id'])
k3 = keys_of(oid3)
L = lic(old)
check('buying again after a license has ended renews it: same key, paid, lifetime', k3 == [old] and L['kind'] == 'paid' and L['expires'] == '' and L['status'] == 'active', (k3, L))
php("wc_get_order(%s)->update_status('refunded');" % oid3)
L = lic(old)
check('refunding a renewal puts the license back as it was (ended, not revoked)', L['kind'] == 'free' and L['expires'] == '2020-01-01' and L['status'] == 'expired', L)

# Free license holder who buys gets a new one
free = php("$id = cls_create_license(array('plugin'=>'pro','email'=>'fan@example.test','kind'=>'free','owner'=>0)); echo get_post_meta($id,'_license_key',true);")
k4 = keys_of(order('fan@example.test'))
check('someone with a free license who buys gets a second, paid license', len(k4) == 1 and k4[0] != free and lic(free)['kind'] == 'free', (k4, free))

# ---- Plans: lifetime, yearly, templates ----
plans = json.loads(php("""$ids = array(); foreach (array('Pro lifetime'=>59, 'Pro yearly'=>29, 'Pro templates'=>19) as $n => $price) { $p = new WC_Product_Simple(); $p->set_name($n); $p->set_regular_price($price); $p->set_virtual(true); $p->save(); $ids[] = $p->get_id(); }
update_option('cls_plans', array('pro' => array(
  'lifetime' => array('name'=>'Lifetime','woo_product_id'=>$ids[0],'term'=>'','max_domains'=>1,'includes'=>array('updates')),
  'yearly' => array('name'=>'Yearly','woo_product_id'=>$ids[1],'term'=>'+1 year','max_domains'=>1,'includes'=>array('updates')),
  'templates' => array('name'=>'Templates','woo_product_id'=>$ids[2],'term'=>'+1 year','max_domains'=>1,'includes'=>array('templates','addons')))));
echo wp_json_encode($ids);"""))
def order_of(pid, email, customer=0):
    return php("""$o = wc_create_order(array('customer_id'=>%d)); $o->add_product(wc_get_product(%s), 1); $o->set_billing_email('%s'); $o->calculate_totals(); $o->save(); $o->payment_complete(); echo $o->get_id();""" % (customer, pid, email))
uid = php("$u = cls_get_or_create_customer('plans@example.test'); echo $u->ID;")
k_life = keys_of(order_of(plans[0], 'plans@example.test', int(uid)))
L = lic(k_life[0]) if k_life else {}
check('a lifetime plan sells a lifetime license on that plan', L.get('expires') == '' and L.get('plan') == 'lifetime', L)
k_year = keys_of(order_of(plans[1], 'plans@example.test', int(uid)))
Y = lic(k_year[0]) if k_year else {}
year = php("echo gmdate('Y-m-d', strtotime('+1 year'));")
check('a yearly plan ends a year from today', Y.get('plan') == 'yearly' and Y.get('expires') == year and k_year[0] != k_life[0], Y)
k_again = keys_of(order_of(plans[1], 'plans@example.test', int(uid)))
check('buying the yearly plan again while it has most of a year left makes a second license', k_again and k_again[0] != k_year[0], (k_again, k_year))
soon = php("echo gmdate('Y-m-d', time() + 10*86400);")
php("update_post_meta(cls_find_license('%s'), '_license_expires', '%s');" % (k_year[0], soon))
php("update_post_meta(cls_find_license('%s'), '_license_terms', array('v' => 0, 'at' => 1000)); update_option('cls_terms_text', 'Renewal terms test'); cls_terms_record();" % k_year[0])
oid_renew = order_of(plans[1], 'plans@example.test', int(uid))
k_renew = keys_of(oid_renew)
after = php("echo gmdate('Y-m-d', strtotime('%s 12:00:00 UTC +1 year'));" % soon)
check('a renewal records the terms accepted at checkout (the version in force now)', php("$t = cls_license_terms(cls_find_license('%s')); echo $t['v'] === cls_terms_current()['version'] && $t['v'] > 0 && $t['at'] > 1000 ? 'ok' : wp_json_encode($t);" % k_year[0]) == 'ok', '')
php("update_option('cls_terms_text', '');")
check('renewing within 30 days of the end keeps the key and adds a year from the end date', k_renew == [k_year[0]] and lic(k_year[0])['expires'] == after and lic(k_year[0])['status'] == 'active', (k_renew, lic(k_year[0])))
php("wc_get_order(%s)->update_status('refunded');" % oid_renew)
R = lic(k_year[0])
check('refunding an early renewal puts back the old end date, still active', R['expires'] == soon and R['status'] == 'active' and R['plan'] == 'yearly', R)
k_tpl = keys_of(order_of(plans[2], 'plans@example.test', int(uid)))
code, r = api('activate', license_key=k_tpl[0], email='plans@example.test', domain='tpl-site.com', plugin='pro')
code, r = api('update', license_key=k_tpl[0], email='plans@example.test', domain='tpl-site.com', plugin='pro')
check('a templates-and-add-ons plan includes those, and no updates', r.get('status') == 'valid' and r.get('includes') == 'templates,addons' and r.get('package') == '', r)
code, r = api('activate', license_key=k_life[0], email='plans@example.test', domain='life-site.com', plugin='pro')
code, r = api('update', license_key=k_life[0], email='plans@example.test', domain='life-site.com', plugin='pro')
check('the lifetime plan includes updates and is pointed at GitHub (the default source)', r.get('includes') == 'updates' and r.get('package') == 'github:acme/notebook', r)

# ---- Subscriptions (WooCommerce Subscriptions, stood in for here) ----
php("$p = get_option('cls_plans'); $p['pro']['yearly']['includes'] = array('updates','support'); update_option('cls_plans', $p);")
sub_uid = php("$u = cls_get_or_create_customer('subs@example.test'); echo $u->ID;")
parent = order_of(plans[1], 'subs@example.test', int(sub_uid))
k_sub = keys_of(parent)
first_end = lic(k_sub[0])['expires'] if k_sub else ''
STUB = """if (!function_exists('wcs_order_contains_renewal')) { function wcs_order_contains_renewal($o) { return (bool) $o->get_meta('_test_renewal_of'); } }
if (!function_exists('wcs_get_subscriptions_for_renewal_order')) { function wcs_get_subscriptions_for_renewal_order($o) { $p = wc_get_order($o->get_meta('_test_renewal_of')); return array(new class($p) { private $p; function __construct($p) { $this->p = $p; } function get_parent() { return $this->p; } }); } }"""
renewal = php(STUB + """$o = wc_create_order(array('customer_id'=>%s)); $o->add_product(wc_get_product(%s), 1); $o->set_billing_email('subs@example.test'); $o->update_meta_data('_test_renewal_of', %s); $o->calculate_totals(); $o->save(); $o->payment_complete(); echo $o->get_id();""" % (sub_uid, plans[1], parent))
next_end = php("echo gmdate('Y-m-d', strtotime('%s 12:00:00 UTC +1 year'));" % first_end)
check('a subscription renewal order renews the same key a year from its end, even months early', keys_of(renewal) == k_sub and lic(k_sub[0])['expires'] == next_end and lic(k_sub[0])['status'] == 'active', (keys_of(renewal), k_sub, lic(k_sub[0]) if k_sub else None))
code, r = api('activate', license_key=k_sub[0], email='subs@example.test', domain='sub-site.com', plugin='pro')
check('a plan can include support next to updates', r.get('status') == 'valid' and r.get('includes') == 'updates,support', r)

# ---- Buy a license from the plugin (Get license, paid) ----
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
code, r = api('claim', email='buyer-gl@example.test', domain='buy-site.com', plugin='pro', plan='paid', version='1.0.0', return_url='https://buy-site.com/wp-admin/')
check('Buy a license answers the checkout address with the product in the cart', r.get('status') == 'checkout' and ('add-to-cart=%s' % PID) in r.get('checkout_url', '') and 'cls_claim=' + r.get('claim', '-') in r.get('checkout_url', ''), r)
BC = r
s = requests.Session()
s.get(BC.get('checkout_url', SITE))
check('opening the checkout link keeps the request in the shopper\'s session', php("global $wpdb; echo (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions WHERE session_value LIKE '%%%s%%'\");" % BC.get('claim', '-')) == '1', '')
code, r = api('claim/status', claim=BC.get('claim'), token=BC.get('token'))
check('the plugin waits while the order is not paid', r.get('status') == 'pending', r)
oid = php("""$o = wc_create_order(); $o->add_product(wc_get_product(%s), 1); $o->set_billing_email('buyer-gl@example.test'); $o->update_meta_data('_cls_claim', '%s'); $o->calculate_totals(); $o->save(); $o->payment_complete(); echo $o->get_id();""" % (PID, BC.get('claim')))
code, r = api('claim/status', claim=BC.get('claim'), token=BC.get('token'))
check('once paid, the plugin gets the order\'s key and email', r.get('status') == 'ready' and r.get('license_key') == keys_of(oid)[0] and r.get('email') == 'buyer-gl@example.test', (r, keys_of(oid)))
code, r = api('claim', email='x@example.test', domain='buy-site.com', plugin='notebook', plan='paid')
check('Buy for a product not sold in WooCommerce says no_checkout', r.get('status') == 'no_checkout', r)

log = ROOT + '/site/wp-content/debug.log'
errs = [l for l in (open(log).read().splitlines() if os.path.exists(log) else []) if 'cielo-license-server' in l and re.search(r'PHP (Fatal|Parse|Warning|Notice|Deprecated)', l)]
check('no PHP errors, warnings or notices from the plugin', not errs, errs[:5])
ok = sum(1 for _, c in results if c)
print(f'{ok}/{len(results)} passed')
sys.exit(0 if ok == len(results) else 1)
