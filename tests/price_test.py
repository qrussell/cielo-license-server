"""Cielo License Server plan price checks: a price set on Licenses > Settings is put
on the plan's WooCommerce product, a priced plan without a product gets a draft
one, later edits in WooCommerce get the plan's price back, subscriptions get their
billing period from the term, and a bad price keeps the old one. Needs WooCommerce
on the test site: WC_ZIP=/path/woocommerce.zip tests/setup-site.sh, then this."""
import json, os, re, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-p.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-p.php'], capture_output=True, text=True).stdout.strip()

if php("echo class_exists('WooCommerce') ? 'yes' : 'no';") != 'yes':
    print('SKIP WooCommerce is not active (set WC_ZIP for setup-site.sh)'); sys.exit(0)

check('prices are cleaned to plain decimals', json.loads(php("echo wp_json_encode(array_map('cls_clean_price', array('49', ' 9,5 ', '9.99', '', '007', 'abc', '-3', '1.234')));")) == ['49', '9.50', '9.99', '', '7', None, None, None])

# A product with a Woo product already, and a plan without one.
WOO = php("""$p = new WC_Product_Simple(); $p->set_name('Shop item'); $p->set_regular_price('10'); $p->set_virtual(true); $p->set_status('publish'); $p->save(); echo $p->get_id();""")
php("""$s = get_option('cls_products'); $s['priced'] = array('name'=>'Priced','repo'=>'acme/priced','woo_product_id'=>0,'free_from'=>'','free_until'=>'','free_expires'=>'','paid_expires'=>'','max_domains'=>1); update_option('cls_products', $s); delete_option('cls_plans');""")

s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
SETTINGS = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings'

def form():
    """The settings form's fields as WordPress would post them (text inputs, selects, checked boxes)."""
    page = s.get(SETTINGS).text
    m = re.search(r'<form method="post" action="[^"]*admin-post\.php"[^>]*>\s*<input type="hidden" name="action" value="cls_settings">(.*?)</form>', page, re.S)
    body = m.group(1) if m else ''
    data = [('action', 'cls_settings')]
    for tag in re.finditer(r'<input([^>]*)>', body):
        a = dict(re.findall(r'(\w[\w-]*)="([^"]*)"', tag.group(1)))
        if 'name' not in a or a.get('type') in ('submit', 'button'):
            continue
        if a.get('type') == 'checkbox' and 'checked' not in tag.group(1):
            continue
        data.append((a['name'], a.get('value', '')))
    for sel in re.finditer(r'<select name="([^"]+)"[^>]*>(.*?)</select>', body, re.S):
        opt = re.search(r'<option value="([^"]*)"\s*selected', sel.group(2)) or re.search(r'<option value="([^"]*)"', sel.group(2))
        data.append((sel.group(1), opt.group(1) if opt else ''))
    for ta in re.finditer(r'<textarea name="([^"]+)"[^>]*>(.*?)</textarea>', body, re.S):
        data.append((ta.group(1), ta.group(2)))
    return page, data

def save(changes):
    page, data = form()
    data = [(k, changes.pop(k)) if k in changes else (k, v) for k, v in data] + list(changes.items())
    r = s.post(SITE + '/wp-admin/admin-post.php', data=data)
    return r

page, data = form()
check('the settings form has a price field on products and plans', re.search(r'Price \(USD\)', page) and any(k.endswith('[price]') for k, _ in data), '')
idx = [k for k, v in data if k.endswith('[slug]') and v == 'priced']
pi = idx[0].split('[')[1].split(']')[0] if idx else '0'
new_plan = max(int(k.split('[')[1].split(']')[0]) for k, _ in data if k.startswith('plans[')) if any(k.startswith('plans[') for k, _ in data) else 0

r = save({
    'products[%s][woo_product_id]' % pi: WOO,
    'products[%s][price]' % pi: '49',
    'plans[%d][product]' % new_plan: 'priced',
    'plans[%d][plan]' % new_plan: 'monthly',
    'plans[%d][name]' % new_plan: 'Monthly',
    'plans[%d][woo_product_id]' % new_plan: '0',
    'plans[%d][price]' % new_plan: '4,5',
    'plans[%d][term]' % new_plan: '+1 month',
})
check('saving goes back to the settings', r.status_code == 200 and 'Settings saved' in r.text, r.status_code)
check('the product\'s paid price is put on its WooCommerce product', php("echo wc_get_product(%s)->get_regular_price();" % WOO) == '49', php("echo wc_get_product(%s)->get_regular_price();" % WOO))
check('the screen says the WooCommerce price changed', 'now costs' in r.text, '')
plan = json.loads(php("echo wp_json_encode(cls_plan('priced','monthly'));"))
check('the plan price is stored as a decimal', plan.get('price') == '4.50', plan)
made = plan.get('woo_product_id', 0)
mp = json.loads(php("$p = wc_get_product(%d); echo wp_json_encode($p ? array('status'=>$p->get_status(),'price'=>$p->get_regular_price(),'name'=>$p->get_name(),'virtual'=>$p->get_virtual()) : null);" % made)) if made else None
check('a priced plan without a product gets a draft WooCommerce product at its price', mp and mp['status'] == 'draft' and mp['price'] == '4.50' and mp['virtual'] and 'Monthly' in mp['name'], (made, mp))
check('the screen says a draft product was made', 'as a draft' in r.text, '')
check('the price shows on the plan card', 'Price $4.50' in r.text or 'Price &#36;4.50' in r.text, re.findall(r'Price [^<]{0,20}', r.text)[:4])

# WooCommerce side: a price typed there is put back.
php("$p = wc_get_product(%s); $p->set_regular_price('5'); $p->save();" % WOO)
check('a price changed in WooCommerce is put back to the plan\'s', php("echo wc_get_product(%s)->get_regular_price();" % WOO) == '49', php("echo wc_get_product(%s)->get_regular_price();" % WOO))
check('the shop price follows', php("echo wc_get_product(%s)->get_price();" % WOO) == '49', '')
edit = s.get(SITE + '/wp-admin/post.php?post=%s&action=edit' % WOO).text
check('the WooCommerce product screen says where the price is set', 'set on the license server' in edit and 'Licenses &gt; Settings' in edit, '')
other = php("""$p = new WC_Product_Simple(); $p->set_name('Unlinked'); $p->set_regular_price('12'); $p->save(); $p->set_regular_price('13'); $p->save(); echo wc_get_product($p->get_id())->get_regular_price();""")
check('products not linked to a priced plan keep their own price', other == '13', other)

# Changing the price on the server changes WooCommerce.
page, data = form()
pk = [k for k, v in data if k.endswith('[plan]') and v == 'monthly'][0].replace('[plan]', '[price]')
r = save({pk: '6'})
check('a new plan price reaches the WooCommerce product', php("echo wc_get_product(%d)->get_regular_price();" % made) == '6', '')

# A bad price keeps the old one.
r = save({pk: 'six'})
check('a price that is not a number keeps the saved one and says so', php("echo cls_plan('priced','monthly')['price'];") == '6' and 'Price not saved for priced / monthly' in r.text, php("echo cls_plan('priced','monthly')['price'];"))

# Clearing the price hands it back to WooCommerce.
r = save({pk: ''})
php("$p = wc_get_product(%d); $p->set_regular_price('8'); $p->save();" % made)
check('an empty plan price leaves WooCommerce\'s own price alone', php("echo wc_get_product(%d)->get_regular_price();" % made) == '8', '')

# Subscriptions: billing period from the term (meta, as WooCommerce Subscriptions stores it).
sub = json.loads(php("""
class CLS_Test_Sub extends WC_Product_Simple { public function get_type() { return 'subscription'; } }
add_filter('woocommerce_product_class', function ($class, $type) { return 'subscription' === $type ? 'CLS_Test_Sub' : $class; }, 10, 2);
$p = new CLS_Test_Sub(); $p->set_name('Sub'); $p->set_regular_price('1'); $p->save(); wp_set_object_terms($p->get_id(), 'subscription', 'product_type'); wp_cache_flush();
$plans = get_option('cls_plans'); $plans['priced']['yearly'] = array('name'=>'Yearly','woo_product_id'=>$p->get_id(),'price'=>'99','term'=>'+1 year','max_domains'=>1,'includes'=>array('updates')); update_option('cls_plans', $plans);
CLS_Prices::sync(); wp_cache_flush(); $p = wc_get_product($p->get_id());
echo wp_json_encode(array($p->get_regular_price(), $p->get_meta('_subscription_price'), $p->get_meta('_subscription_period'), $p->get_meta('_subscription_period_interval')));"""))
check('a subscription product gets the price and billing period from the plan', sub == ['99', '99', 'year', '1'], sub)

# Import and export carry prices.
rows = json.loads(php("""echo wp_json_encode(CLS_Import::rows(array('slug'=>'x','price'=>'19','plans'=>array('yearly'=>array('price'=>'29.9','term'=>'+1 year'))), 'acme/x'));"""))
check('cielo-license.json can set prices', rows['product'].get('price') == '19' and rows['plans'][0].get('price') == '29.90', rows)

log = ROOT + '/server.log'
errs = [l for l in (open(log).read().splitlines() if os.path.exists(log) else []) if 'cielo-license-server' in l and re.search(r'PHP (Fatal|Parse|Warning|Notice|Deprecated)', l)]
check('no PHP errors, warnings or notices from the plugin', not errs, errs[:5])
ok = sum(1 for _, c in results if c)
print(f'{ok}/{len(results)} passed')
sys.exit(0 if ok == len(results) else 1)
