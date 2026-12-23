"""Cielo License Server plan changes: Change plan and Renew on My licenses, credit
for unused time at the real checkout (block and classic), account credit, unpaid
and refunded orders, asking for a refund, and the grace days after a license ends.
Needs WooCommerce on the test site, like woo_test.py; run after setup-site.sh."""
import html, json, os, re, subprocess, sys, time, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
STORE = SITE + '/wp-json/wc/store/v1/'
PAGE = SITE + '/my-licenses/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
DAY = 86400
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-switch.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-switch.php'], capture_output=True, text=True).stdout.strip()
def js(code):
    out = php('echo wp_json_encode((function () { %s })());' % code)
    try: return json.loads(out)
    except ValueError: return out
def mails(to):
    if not os.path.exists(MAIL): return []
    return [m for m in map(json.loads, open(MAIL).read().splitlines()) if to in (m['to'] if isinstance(m['to'], list) else [m['to']])]
def day(n): return time.strftime('%Y-%m-%d', time.gmtime(time.time() + n * DAY))

if php("echo class_exists('WooCommerce') ? 'yes' : 'no';") != 'yes':
    print('SKIP WooCommerce is not active (set WC_ZIP for setup-site.sh)'); sys.exit(0)

IDS = js("""$out = array();
foreach (array('monthly' => 10, 'yearly' => 100, 'five' => 200, 'forever' => 300) as $k => $price) { $p = new WC_Product_Simple(); $p->set_name('Switch ' . $k); $p->set_regular_price((string) $price); $p->set_virtual(true); $p->set_status('publish'); $p->save(); $out[$k] = $p->get_id(); }
$s = get_option('cls_products'); $s['switch'] = array('name' => 'Switcher', 'repo' => 'acme/switcher', 'max_domains' => 1); update_option('cls_products', $s);
$plans = get_option('cls_plans', array()); $all = is_array($plans) ? $plans : array();
$all['switch'] = array();
foreach (array('monthly' => array('Monthly', '+1 month', 1), 'yearly' => array('Yearly', '+1 year', 1), 'five' => array('Five sites', '+1 year', 5), 'forever' => array('Forever', '', 1)) as $k => $v) { $all['switch'][$k] = array('name' => $v[0], 'term' => $v[1], 'max_domains' => $v[2], 'woo_product_id' => $out[$k], 'includes' => array('updates')); }
update_option('cls_plans', $all);
update_option('woocommerce_cheque_settings', array('enabled' => 'yes', 'title' => 'Check'));
update_option('woocommerce_enable_coupons', 'no');
update_option('woocommerce_coming_soon', 'no');
$c = wc_create_new_customer('switch@example.test', 'switcher', 'switch-pass-123');
wc_create_new_customer('other@example.test', 'otherone', 'other-pass-123');
return $out + array('user' => $c);""")
USER = IDS['user']

def login(name, pwd):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': name, 'pwd': pwd, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s
def buy(plan, user=USER, email='switch@example.test'):
    """A paid order made by the store, as woo_test.py does: [ order, license ]."""
    return js("$o = wc_create_order(array('customer_id' => %d)); $o->add_product(wc_get_product(%d), 1); $o->set_billing_email('%s'); $o->calculate_totals(); $o->save(); $o->payment_complete(); foreach ($o->get_items() as $id => $i) { $l = wc_get_order_item_meta($id, '_cielo_license_id', true); } return array($o->get_id(), (int) $l);" % (user, IDS[plan], email))
def lic(i): return js("return cls_license(%d) + array('terms' => CLS_Switch::terms(%d));" % (i, i))
def balance(): return float(php("wp_cache_flush(); echo CLS_Switch::balance(%d);" % USER) or 0)
def spend(i, days):
    """Lets days of a license's term go by."""
    php("$t = CLS_Switch::terms(%d); foreach ($t as &$x) { $x['from'] -= %d * DAY_IN_SECONDS; $x['until'] = $x['until'] ? $x['until'] - %d * DAY_IN_SECONDS : 0; } update_post_meta(%d, '_cls_paid_terms', $t); $e = get_post_meta(%d, '_license_expires', true); if ($e) { update_post_meta(%d, '_license_expires', gmdate('Y-m-d', strtotime($e) - %d * DAY_IN_SECONDS)); }" % (i, days, days, i, i, i, days))
def links(s):
    page = s.get(PAGE).text
    out = {}
    for m in re.finditer(r'href="([^"]*cls_switch=(\d+)[^"]*)"', page):
        url = html.unescape(m.group(1)); out[(int(m.group(2)), re.search(r'cls_plan=([a-z]+)', url).group(1))] = url
    return page, out
def cart(s):
    r = s.get(STORE + 'cart'); return r.json(), r.headers.get('Nonce', '')
def checkout(s):
    c, nonce = cart(s)
    a = {'first_name': 'Sam', 'last_name': 'Switcher', 'address_1': '1 Example St', 'city': 'Springfield', 'state': 'IL', 'postcode': '62701', 'country': 'US', 'email': 'switch@example.test', 'phone': ''}
    r = s.post(STORE + 'checkout', headers={'Nonce': nonce}, json={'billing_address': a, 'shipping_address': {k: v for k, v in a.items() if k != 'email'}, 'payment_method': 'cheque' if float(c['totals']['total_price']) else ''})
    try: return r.json()
    except ValueError: return {'body': r.text[:300]}
def pay(o): php("wc_get_order(%d)->payment_complete();" % o)
def refund(o): php("wc_get_order(%d)->update_status('refunded');" % o)
def total(c): return int(c['totals']['total_price']) / 100

s = login('switcher', 'switch-pass-123')

# ---- Monthly to yearly ----
o1, L = buy('monthly')
l = lic(L)
check('a paid order notes what its term cost', len(l['terms']) == 1 and l['terms'][0]['amount'] == 10 and l['terms'][0]['order'] == o1, l['terms'])
length = round((l['terms'][0]['until'] - l['terms'][0]['from']) / DAY)
spend(L, 10)
left = js("return CLS_Switch::unused(cls_license(%d));" % L)
want = int(10 * left['left'] / length * 100 + 1e-6) / 100
check('unused time is the days left of what was paid', left['days'] == length and left['left'] in (length - 11, length - 10) and abs(left['amount'] - want) < 0.001, left)
page, go = links(s)
text = html.unescape(re.sub(r'<[^>]+>', ' ', page))
check('My licenses offers Renew and the other plans, and says what each means', all((L, p) in go for p in ('monthly', 'yearly', 'five', 'forever')) and 'Renew Monthly' in text and 'Change to Yearly' in text and 'They count for $%.2f' % want in text and 'You pay $%.2f today' % (100 - want) in text and 'runs through ' + js("return cls_expiry_from_rule('+1 year');") in text, text[:200])
s.get(go[(L, 'yearly')])
c, _ = cart(s)
check('the checkout has only the new plan, with the unused time taken off', len(c['items']) == 1 and c['items'][0]['id'] == IDS['yearly'] and abs(total(c) - (100 - want)) < 0.001, c.get('totals'))
r = checkout(s); o2 = r.get('order_id')
check('the order is placed, and nothing changes until it is paid', o2 and lic(L)['plan'] == 'monthly' and js("return wc_get_order(%s)->get_meta('_cls_credit');" % (o2 or 0))['unused'] == want, r)
pay(o2); l = lic(L)
check('paid: the same key, on the new plan from today', l['plan'] == 'yearly' and l['expires'] == js("return cls_expiry_from_rule('+1 year');") and len(l['terms']) == 1 and l['terms'][0]['amount'] == 100, l)
check('no second license was made', js("return count(cls_user_licenses(get_userdata(%d)));" % USER) == 1)
check('and no credit is left over', balance() == 0, balance())
refund(o2); l = lic(L)
check('refunding the change puts the old plan back', l['plan'] == 'monthly' and l['status'] == 'active' and l['terms'][0]['order'] == o1 and balance() == 0, (l, balance()))

# ---- Yearly to monthly: the rest stays on the account ----
o3, Y = buy('yearly')
page, go = links(s)
s.get(go[(Y, 'monthly')]); c, _ = cart(s)
check('a cheaper plan can cost nothing today', total(c) == 0, c['totals'])
r = checkout(s); o4 = r.get('order_id'); l = lic(Y)
rest = balance()
check('an order with nothing to pay changes the plan at once', l['plan'] == 'monthly' and l['expires'] == js("return cls_expiry_from_rule('+1 month');"), (r, l))
check('what is left over is credit on the account', 88 < rest <= 90, rest)
check('My licenses says so', '$%.2f in credit' % rest in html.unescape(s.get(PAGE).text))

# ---- The credit pays for a renewal ----
ends = l['expires']; page, go = links(s)
s.get(go[(Y, 'monthly')]); c, _ = cart(s)
check('the account credit comes off a renewal', total(c) == 0, c['totals'])
r = checkout(s); l = lic(Y)
check('which adds a term after the current one', l['expires'] == js("return cls_expiry_from_rule('+1 month', strtotime('%s 12:00:00 UTC'));" % ends) and len(l['terms']) == 2 and l['terms'][1]['amount'] == 10, l)
check('and uses 10.00 of the credit', abs(balance() - (rest - 10)) < 0.001, balance())
rest = balance()

# ---- Unpaid orders ----
page, go = links(s)
s.get(go[(Y, 'five')]); first = checkout(s).get('order_id')
php("wc_get_order(%s)->update_status('failed');" % first)
page, go = links(s); s.get(go[(Y, 'five')]); a = checkout(s).get('order_id'); held = balance()
check('after a payment that failed, a new order takes over the credit', first != a and js("return array(wc_get_order(%s)->get_status(), wc_get_order(%s)->get_total() === wc_get_order(%s)->get_total());" % (first, a, first)) == ['cancelled', True], (first, a))
check('an unpaid order sets the credit it uses aside', held == 0, held)
c, _ = cart(s)
page, go = links(s)
s.get(go[(Y, 'five')]); c2, _ = cart(s)
check('starting again offers the same credit', js("return (float) wc_get_order(%s)->get_total();" % a) == total(c2), (js("return wc_get_order(%s)->get_total();" % a), total(c2)))
b = checkout(s).get('order_id')
check('and the first order is cancelled, so the credit is used once', b != a and js("return array(wc_get_order(%s)->get_status(), wc_get_order(%s)->get_status());" % (a, b)) in (['cancelled', 'on-hold'], ['cancelled', 'pending']) and balance() == 0, (a, b, js("return array(wc_get_order(%s)->get_status(), wc_get_order(%s)->get_status());" % (a, b)), balance()))
php("wc_get_order(%s)->update_status('cancelled');" % b)
check('cancelling gives the credit back', abs(balance() - rest) < 0.001 and lic(Y)['plan'] == 'monthly', (balance(), rest))

# ---- The classic checkout ----
CLASSIC = js("$id = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Classic', 'post_name' => 'classic-checkout', 'post_content' => '[woocommerce_checkout]')); $old = get_option('woocommerce_checkout_page_id'); update_option('woocommerce_checkout_page_id', $id); return $old;")
page, go = links(s)
form = s.get(go[(Y, 'yearly')]).text
nonce = re.search(r'name="woocommerce-process-checkout-nonce" value="([^"]+)"', form)
check('the classic checkout names the credit', 'License credit' in form and nonce, form[:300])
r = s.post(SITE + '/?wc-ajax=checkout', data={'woocommerce-process-checkout-nonce': nonce.group(1) if nonce else '', 'billing_first_name': 'Sam', 'billing_last_name': 'Switcher', 'billing_address_1': '1 Example St', 'billing_city': 'Springfield', 'billing_state': 'IL', 'billing_postcode': '62701', 'billing_country': 'US', 'billing_phone': '555 0100', 'billing_email': 'switch@example.test', 'payment_method': 'cheque', 'terms': '1'})
# Early in the UTC day no day has been used yet, so the credit covers all of it:
# WooCommerce then answers without order_id, only with the order's address.
o5 = re.search(r'order-received\\?/(\d+)', r.text)
o5 = o5 and int(o5.group(1))
if o5: pay(o5)
l = lic(Y)
check('and changes the plan like the other', o5 and l['plan'] == 'yearly' and l['max_domains'] == 1, r.text[:300])
php("update_option('woocommerce_checkout_page_id', %s);" % CLASSIC)

# ---- Sites, lifetime, other people ----
o6, F = buy('five')
for d in ('one.example.net', 'two.example.net'):
    requests.post(API + 'activate', json={'license_key': lic(F)['key'], 'email': 'switch@example.test', 'plugin': 'switch', 'domain': d})
page, go = links(s)
check('a plan for fewer sites than are in use can\'t be chosen', (F, 'yearly') not in go and 'Free some sites first' in page and (F, 'five') in go, sorted(go))
o7, E = buy('forever')
page, go2 = links(s)
check('a lifetime license has no plan to change to', not [k for k in go2 if k[0] == E], sorted(go2))
other = login('otherone', 'other-pass-123')
r = other.get(go[(F, 'five')])
check('someone else\'s link does nothing', not cart(other)[0]['items'], r.url)
bad = re.sub(r'cls_nonce=\w+', 'cls_nonce=abc', go[(F, 'five')]); s.delete(STORE + 'cart/items', headers={'Nonce': cart(s)[1]}); s.get(bad)
check('nor does one without its nonce', not [i for i in cart(s)[0]['items'] if i['id'] == IDS['five']])
c, nonce = cart(other)
r = other.post(STORE + 'cart/add-item', headers={'Nonce': nonce}, json={'id': IDS['yearly'], 'quantity': 1})
r = other.post(STORE + 'cart/apply-coupon', headers={'Nonce': cart(other)[1]}, json={'code': 'license-credit'})
check('typing the credit\'s code gives nobody anything', total(cart(other)[0]) == 100, cart(other)[0].get('totals'))

# ---- A free license becomes a paid one ----
FREE = js("return cls_create_license(array('plugin' => 'switch', 'email' => 'switch@example.test', 'plan' => 'free'));")
page, go = links(s)
check('a free license can change to a paid plan', (FREE, 'yearly') in go and (FREE, 'free') not in go, sorted(go))

# ---- WooCommerce Subscriptions' renewal orders ----
php("CLS_Switch::add_credit(%d, 5 - CLS_Switch::balance(%d), 'test');" % (USER, USER))
r = js("$o = wc_create_order(array('customer_id' => %d)); $o->add_product(wc_get_product(%d), 1); $o->calculate_totals(); $o->save(); CLS_Switch::credit_order($o); return array((float) wc_get_order($o->get_id())->get_total(), CLS_Switch::balance(%d));" % (USER, IDS['monthly'], USER))
check('account credit pays a renewal order first', r == [5, 0], r)

# ---- Refund requests ----
page = s.get(PAGE).text
m = re.search(r'name="license" value="%d">\s*<input type="hidden" id="cls_nonce" name="cls_nonce" value="(\w+)"[^>]*>(?:(?!</form>).)*Ask the store for a refund' % F, page, re.S)
check('within 30 days a refund can be asked for', m, page.count('Ask for a refund'))
admin = php("echo get_option('admin_email');"); n = len(mails(admin))
r = s.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_refund', 'license': F, 'cls_nonce': m.group(1) if m else ''}, headers={'Referer': PAGE}, allow_redirects=False)
new = [x for x in mails(admin)[n:] if 'Refund asked for' in x['subject']]
check('the store gets an email with the order, and a note on it', 'cls_account=refund' in r.headers.get('Location', '') and new and 'switch@example.test' in new[-1]['message'] and '#%d' % o6 in new[-1]['message'] and js("return wc_get_order(%d)->get_meta('_x') . implode('', wp_list_pluck(wc_get_order_notes(array('order_id' => %d)), 'content'));" % (o6, o6)).count('asked for a refund') == 1, (r.headers.get('Location'), new))
check('nothing is paid back or turned off by asking', lic(F)['status'] == 'active' and 'Refund asked for on' in s.get(PAGE).text)
refund(o6)
check('the store\'s refund turns the license off', lic(F)['status'] == 'revoked')
php("foreach (cls_user_licenses(get_userdata(%d)) as $l) { if ('revoked' !== $l['status']) { continue; } update_post_meta($l['id'], '_cls_bought', time() - 31 * DAY_IN_SECONDS); }" % USER)
check('the 30 days run from the first purchase of the product, refunded or not', js("return CLS_Switch::refund_until(cls_license(%d), %d) < time();" % (Y, USER)) is True and 'Ask for a refund' not in s.get(PAGE).text)

# ---- Refunding the first purchase takes back the credit it became ----
o8, Z = buy('yearly'); before = balance(); page, go = links(s)
s.get(go[(Z, 'monthly')]); o9 = checkout(s).get('order_id'); more = balance()
refund(o8)
check('refunding a first order takes back the credit made from it', more > before + 80 and lic(Z)['status'] == 'revoked' and abs(balance() - before) < 0.02, (before, more, balance()))
refund(o9)
check('and refunding the change later does not turn the license on again', lic(Z)['status'] == 'revoked' and abs(balance() - before) < 0.02, (lic(Z)['status'], balance()))

# ---- The store sees and changes the credit ----
a = login('admin', 'admin-pass-123')
edit = a.get(SITE + '/wp-admin/user-edit.php?user_id=%d' % USER).text
check('the credit is on the customer\'s profile', 'name="cls_credit"' in edit and 'refunded' in edit)
php("$_POST['cls_credit'] = '12,5'; wp_set_current_user(1); CLS_Switch::save_profile(%d);" % USER)
check('and an administrator can change it', balance() == 12.5, balance())
php("$_POST['cls_credit'] = '99'; wp_set_current_user(%d); CLS_Switch::save_profile(%d);" % (USER, USER))
check('a customer can\'t', balance() == 12.5, balance())
r = js("$e = CLS_Privacy::export('switch@example.test'); $has = wp_list_filter($e['data'], array('group_id' => 'cielo-license-credit')); CLS_Privacy::erase('switch@example.test'); return array(count($has), get_user_meta(%d, 'cls_credit_log', true));" % USER)
check('credit is in the privacy export, and erased with the rest', r == [1, ''], r)

# ---- Grace days ----
php("$s = get_option('cls_products'); $s['switch']['features'] = 'licensed'; $s['switch']['grace_days'] = 14; update_option('cls_products', $s);")
G = js("$id = cls_create_license(array('plugin' => 'switch', 'email' => 'grace@example.test', 'plan' => 'yearly', 'kind' => 'paid')); update_post_meta($id, '_license_expires', '%s'); return array($id, cls_license($id)['key']);" % day(-5))
def ask(): return requests.post(API + 'update', json={'license_key': G[1], 'email': 'grace@example.test', 'plugin': 'switch', 'domain': 'grace.example.net', 'version': '1.0'}).json()
r = ask()
check('an ended license\'s answer has the grace days, and older plugins keep working fully', r['status'] == 'expired' and json.loads(r['terms'])['grace'] == 14 and json.loads(r['terms'])['features'] == 'licensed' and r['features'] == 'full', r)
php("update_post_meta(%d, '_license_expires', '%s');" % (G[0], day(-20)))
r = ask()
check('after them, features need a license again', r['status'] == 'expired' and r['features'] == 'licensed', r)

php("update_option('woocommerce_enable_coupons', 'yes'); $s = get_option('cls_products'); unset($s['switch']); update_option('cls_products', $s); $p = get_option('cls_plans'); unset($p['switch']); update_option('cls_plans', $p);")
failed = [n for n, ok in results if not ok]
print('%d checks, %d failed' % (len(results), len(failed)))
sys.exit(1 if failed else 0)
