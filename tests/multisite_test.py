"""Cielo License Server multisite policy: subsites of a network where the plugin is
network-activated count once (product setting Multisite networks: network, the
default) or each (site). Run after setup-site.sh, like api_test.py."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-ms.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-ms.php'], capture_output=True, text=True).stdout.strip()
def new_license(email, sites=1):
    lid = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => '%s', 'max_domains' => %d));" % (email, sites)))
    return lid, php("echo get_post_meta(%d, '_license_key', true);" % lid)
def call(action, key, email, domain, network=None):
    body = {'license_key': key, 'email': email, 'domain': domain, 'plugin': 'notebook'}
    if network is not None:
        body['network'] = network
    return requests.post(API + action, json=body).json()
def set_policy(value):
    php("$p = get_option('cls_products'); $p['notebook']['multisite'] = '%s'; update_option('cls_products', $p);" % value)

php("$p = get_option('cls_products'); unset($p['notebook']['multisite']); update_option('cls_products', $p);")
check('products count a network once by default', php("echo cls_product('notebook')['multisite'];") == 'network')
check('an unknown value falls back to the default', php("echo cls_clean_multisite('nope');") == 'network')

lid, key = new_license('ms-one@example.com')
E = 'ms-one@example.com'
a = [call('activate', key, E, 'network-main.com', 'network-main.com')['status'],
     call('activate', key, E, 'shop.network-main.com', 'network-main.com')['status'],
     call('activate', key, E, 'mapped-subsite.com', 'network-main.com')['status']]
check('with one site allowed, the main site and its network-activated subsites all activate', a == ['valid'] * 3, a)
r = call('activate', key, E, 'other-site.com')
check('a site outside the network still needs a free site', r['status'] == 'domain_limit' and r.get('domain') == 'network-main.com', r)
net = json.loads(php("echo wp_json_encode(cls_license_networks(%d));" % lid))
check('the license keeps which subsites belong to which network', net == {'shop.network-main.com': 'network-main.com', 'mapped-subsite.com': 'network-main.com'}, net)
check('the network counts as one site', php("echo count(cls_counted_domains(cls_license(%d)['domains'], cls_license_networks(%d)));" % (lid, lid)) == '1')
r = call('deactivate', key, E, 'mapped-subsite.com')
net = json.loads(php("echo wp_json_encode(cls_license_networks(%d));" % lid))
check('deactivating a subsite forgets its network entry', r['status'] == 'deactivated' and 'mapped-subsite.com' not in net, (r, net))

lid2, key2 = new_license('ms-two@example.com')
E2 = 'ms-two@example.com'
a = [call('activate', key2, E2, 'sub.net-two.com', 'net-two.com')['status'], call('activate', key2, E2, 'net-two.com', 'net-two.com')['status']]
check('a subsite first, then the main site: still one site', a == ['valid', 'valid'], a)

lid3, key3 = new_license('ms-three@example.com')
E3 = 'ms-three@example.com'
a = [call('activate', key3, E3, 'single-a.com', 'single-a.com')['status'], call('activate', key3, E3, 'single-b.com')['status']]
check('sites that are not network-activated count as before', a == ['valid', 'domain_limit'], a)

set_policy('site')
lid4, key4 = new_license('ms-four@example.com')
E4 = 'ms-four@example.com'
a = [call('activate', key4, E4, 'net-four.com', 'net-four.com')['status'], call('activate', key4, E4, 'sub.net-four.com', 'net-four.com')['status']]
check('with Count each subsite, every subsite uses up a site', a == ['valid', 'domain_limit'], a)
check('and no network is recorded', php("echo count(cls_license_networks(%d));" % lid4) == '0')
set_policy('network')

r = call('activate', key, E, 'evil.com', 'network-main.com')
check('a subsite with its own domain may share the network (domain mapping)', r['status'] == 'valid', r)
check('the sites list shows each subsite, so the owner can see and free them', 'evil.com' in php("echo implode(' ', cls_license(%d)['domains']);" % lid))
st = [call('activate', key, E, 'mapped-%d.com' % i, 'network-main.com')['status'] for i in range(12)]
check('but only up to 10 such domains per network (the network a site names cannot be checked)', st.count('valid') == 9 and st[-1] == 'domain_limit', st)
st = [call('activate', key, E, 'x%d.network-main.com' % i, 'network-main.com')['status'] for i in range(3)]
check('subdomains of the main site always share it', st == ['valid'] * 3, st)
v = php("add_filter('cls_network_mapped_max', function () { return 0; }); echo cls_network_has_room(array(), 'a.com', 'net.com') ? 'y' : 'n';")
check('the cls_network_mapped_max filter sets the limit', v == 'n')

s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
page = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings shows the Multisite networks choice on each product', 'Multisite networks' in page and 'Count each subsite' in page)

php("foreach (array(%s) as $id) { wp_delete_post($id, true); }" % ','.join(str(x) for x in (lid, lid2, lid3, lid4)))
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
