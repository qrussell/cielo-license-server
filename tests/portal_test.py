"""Cielo License Server customer accounts and plans on sale: signing in to My licenses
with an emailed link, who may, choosing a password; the plans, prices and account page
in the signed terms, and buying a plan. Run after setup-site.sh, like api_test.py;
the plans need WooCommerce (WC_ZIP), like woo_test.py."""
import json, os, re, subprocess, sys, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ADMIN_POST = SITE + '/wp-admin/admin-post.php'
PAGE = SITE + '/my-licenses/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-portal.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-portal.php'], capture_output=True, text=True).stdout.strip()
def mails(to):
    if not os.path.exists(MAIL): return []
    return [m for m in map(json.loads, open(MAIL).read().splitlines()) if to in (m['to'] if isinstance(m['to'], list) else [m['to']])]
def clear_limits():
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\"); wp_cache_flush();")
def ask_link(email, back=None):
    s = requests.Session()
    page = s.get(PAGE).text
    nonce = re.search(r'value="cls_signin_send".*?name="cls_nonce" value="([^"]+)"', page, re.S)
    r = s.post(ADMIN_POST, data={'action': 'cls_signin_send', 'cls_nonce': nonce.group(1) if nonce else '', 'email': email, 'back': back or PAGE}, allow_redirects=False)
    return s, r
def link_for(email):
    found = [re.search(r'http\S+action=cls_signin\S+', m['message']) for m in mails(email)]
    found = [f.group(0) for f in found if f]
    return found[-1] if found else ''
def use(s, link):
    return s.post(ADMIN_POST, data={'action': 'cls_signin', 't': link.split('t=')[-1]}, allow_redirects=False)

clear_limits()
key = php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'portal@example.test')); echo cls_license($id)['key'];")

# ---- Signing in with a link ----
page = requests.get(PAGE).text
check('signed out, My licenses offers a sign-in link and a password', 'Email me a sign-in link' in page and 'name="pwd"' in page and key not in page)
s, r = ask_link('Portal@Example.test')
link = link_for('portal@example.test')
check('a license holder without an account gets a link', r.status_code == 302 and 'cls_signin=sent' in r.headers['Location'] and link, (r.status_code, r.headers.get('Location'), link))
check('and no "choose a password" email', not [m for m in mails('portal@example.test') if 'Login Details' in m['subject']])
page = s.get(link).text
check('opening the link signs nobody in yet: it shows a button', 'Sign in' in page and 'portal@example.test' in page and key not in s.get(PAGE).text)
r = use(s, link)
page = s.get(PAGE).text
check('the button signs in and goes back to My licenses, with the license', r.status_code == 302 and r.headers['Location'].startswith(PAGE) and key in page, (r.status_code, r.headers.get('Location')))
check('the link works once', use(requests.Session(), link).status_code == 200 and 'run out' in requests.get(link).text)
other, r = ask_link('stranger@example.test')
check('an address without a license hears the same, and gets nothing', 'cls_signin=sent' in r.headers['Location'] and not mails('stranger@example.test') and php("echo get_user_by('email', 'stranger@example.test') ? 'yes' : 'no';") == 'no')
admin_mail = php("echo get_user_by('login', 'admin')->user_email;")
before = len(mails(admin_mail)); ask_link(admin_mail)
check('an account that can edit the site gets no link', len(mails(admin_mail)) == before)
s2, r = ask_link('portal@example.test', 'https://evil.example/')
r = use(s2, link_for('portal@example.test'))
check('the way back is never another site', 'evil.example' not in r.headers.get('Location', ''), r.headers.get('Location'))
check('a made-up token does nothing', 'run out' in requests.get(ADMIN_POST, params={'action': 'cls_signin', 't': 'a' * 43}).text)
ask_link('portal@example.test')
n = len(mails('portal@example.test')); _, r = ask_link('portal@example.test')
check('three links an hour for an address', 'cls_signin=slow' in r.headers['Location'] and len(mails('portal@example.test')) == n, r.headers['Location'])

# ---- A password too ----
page = s.get(PAGE).text
nonce = re.search(r'value="cls_password".*?name="cls_nonce" value="([^"]+)"', page, re.S).group(1)
r = s.post(ADMIN_POST, data={'action': 'cls_password', 'cls_nonce': nonce}, headers={'Referer': PAGE}, allow_redirects=False)
check('a signed-in customer can ask to choose a password', 'cls_account=password' in r.headers.get('Location', '') and any('action=rp' in m['message'] for m in mails('portal@example.test')), r.headers.get('Location'))

# ---- Plans on sale ----
if php("echo class_exists('WooCommerce') ? 'yes' : 'no';") == 'yes':
    def terms(domain='plans.example.net'):
        r = requests.post(API + 'update', json={'plugin': 'saleable', 'domain': domain, 'version': '1.0.0'}).json()
        return r, json.loads(r['terms'])
    php("""$p = get_option('cls_products'); $p['saleable'] = array('name' => 'Saleable', 'unlicensed' => 'update'); update_option('cls_products', $p);
    $l = get_option('cls_plans', array()); $l['saleable'] = array();
    foreach (array('yearly' => array('Yearly', '20', '+1 year', 1), 'monthly' => array('Monthly', '2.50', '+1 month', 1), 'forever' => array('Lifetime', '99', '', 3), 'long' => array('Long', '30', '+18 months', 1)) as $id => $d) {
      $w = new WC_Product_Simple(); $w->set_name($d[0]); $w->set_regular_price($d[1]); $w->set_virtual(true); $w->set_status('draft'); $w->save();
      $l['saleable'][$id] = array('name' => $d[0], 'price' => $d[1], 'term' => $d[2], 'max_domains' => $d[3], 'woo_product_id' => $w->get_id(), 'includes' => array('updates')); }
    update_option('cls_plans', $l); update_option('cls_account_url', 'https://shop.example.com/my-licenses/');""")
    r, t = terms()
    check('plans whose WooCommerce product is a draft are not on sale', 'plans' not in t and 'buy' not in r['offers'], (r.get('offers'), t))
    check('the terms name the account page', t.get('account') == 'https://shop.example.com/my-licenses/', t)
    php("foreach (get_option('cls_plans')['saleable'] as $p) { $w = wc_get_product($p['woo_product_id']); $w->set_status('publish'); $w->save(); }")
    r, t = terms()
    plans = t.get('plans', [])
    check('published ones are, cheapest first, with their price in words', [(p['id'], p['price']) for p in plans] == [('monthly', '$2.50 for 1 month'), ('yearly', '$20.00 for 1 year'), ('long', '$30.00 for 18 months'), ('forever', '$99.00 once')] and plans[3]['sites'] == 3 and r['offers'] == 'buy' and r.get('signature3'), plans)
    php("$w = wc_get_product(get_option('cls_plans')['saleable']['yearly']['woo_product_id']); $w->set_sale_price('15'); $w->save();")
    check('a sale price is the price shown', [p['price'] for p in terms()[1]['plans'] if p['id'] == 'yearly'] == ['$15.00 for 1 year'])
    ids = json.loads(php("echo wp_json_encode(array_map(function ($p) { return $p['woo_product_id']; }, get_option('cls_plans')['saleable']));"))
    def buy(plan):
        return requests.post(API + 'claim', json={'plugin': 'saleable', 'domain': 'plans.example.net', 'plan': plan, 'email': ''}).json()
    clear_limits()
    check('Buy opens the checkout with that plan', 'add-to-cart=%d&' % ids['forever'] in buy('forever').get('checkout_url', ''), buy('forever'))
    check('"paid" without a plan of that name is the cheapest', 'add-to-cart=%d&' % ids['monthly'] in buy('paid').get('checkout_url', ''))
    check('a plan that is not on sale can\'t be bought', buy('nope').get('status') == 'no_checkout')
else:
    print('SKIP plans on sale: WooCommerce is not active')
php("delete_option('cls_account_url');")
check('without an https account page the terms name none', 'account' not in json.loads(requests.post(API + 'update', json={'plugin': 'notebook', 'domain': 'plans.example.net'}).json()['terms']))

log = ROOT + '/site/wp-content/debug.log'
errs = [l for l in (open(log).read().splitlines() if os.path.exists(log) else []) if 'cielo-license-server' in l and re.search(r'PHP (Fatal|Parse|Warning|Notice|Deprecated)', l)]
check('no PHP errors, warnings or notices from the plugin', not errs, errs[:5])
bad = [n for n, ok in results if not ok]
print('%d/%d passed' % (len(results) - len(bad), len(results)))
sys.exit(1 if bad else 0)
