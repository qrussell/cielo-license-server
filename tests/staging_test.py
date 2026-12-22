"""Cielo License Server test and staging sites: the editable list of staging
domains (Settings), only private and loopback IP addresses as test sites, and
public IP addresses active before 1.4.5 kept free. Run after setup-site.sh."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
API = SITE + '/wp-json/cielo-licenses/v1/'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def php(code):
    open('/tmp/cls-staging.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-staging.php'], capture_output=True, text=True).stdout.strip()
def dev(*hosts):
    return json.loads(php("echo wp_json_encode(array_map('cls_is_dev_domain', json_decode('%s', true)));" % json.dumps(list(hosts))))

php("delete_option('cls_test_domains'); delete_option('cls_grandfathered_ips');")
check('the built-in list has the managed hosts\' staging domains', json.loads(php("echo wp_json_encode(cls_test_domains());")) == ['*.wpengine.com', '*.kinsta.cloud', '*.pantheonsite.io', '*.instawp.xyz', 'staging.*', 'dev.*'])
r = dev('mysite.wpengine.com', 'wpengine.com', 'env-x.kinsta.cloud', 'live-x.pantheonsite.io', 'x.instawp.xyz', 'staging.shop.com', 'dev.shop.com')
check('staging hosts and staging./dev. names are test sites', all(r), r)
r = dev('shop.com', 'mystaging.com', 'devshop.com', 'notwpengine.com', 'shop.com.staging.evil.com')
check('real sites, and names that only look similar, are not', not any(r), r)
r = dev('localhost', 'localhost:8080', 'shop.local', 'x.test', 'a.example')
check('localhost, .local, .test and .example still are', all(r), r)
r = dev('192.168.1.20', '10.0.0.5', '172.16.3.4', '127.0.0.1', '[::1]', '169.254.1.1')
check('private, loopback and link-local IP addresses are test sites', all(r), r)
r = dev('8.8.8.8', '93.184.216.34', '[2606:4700::1111]')
check('a public IP address is not a test site any more', not any(r), r)

rows = json.loads(php(r"""echo wp_json_encode(cls_parse_test_domains("*.Host.example.net\nstaging.*\n# a note\nqa.shop.com  # copy\nnot a domain\n*.*\nhttps://x.com/\n*.host.example.net"));"""))
check('the box reads exact names, *.host and name.*, and skips the rest', rows == ['*.host.example.net', 'staging.*', 'qa.shop.com'], rows)
php(r"""update_option('cls_test_domains', cls_parse_test_domains("qa.shop.com\n*.previews.example.net"));""")
r = dev('qa.shop.com', 'a.previews.example.net', 'staging.shop.com', 'x.wpengine.com', 'shop.com')
check('a saved list replaces the built-in one', r == [True, True, False, False, False], r)
php("update_option('cls_test_domains', array());")
check('an empty list means none (built-in local names still count)', dev('staging.shop.com', 'shop.local') == [False, True])
php("delete_option('cls_test_domains');")
r = php("add_filter('cls_is_dev_domain', function ($dev, $d) { return $dev || 'preview.partner.com' === $d; }, 10, 2); echo cls_is_dev_domain('preview.partner.com') ? 'y' : 'n';")
check('the cls_is_dev_domain filter still has the last word', r == 'y')

# ---- Activations ----
lid = int(php("echo cls_create_license(array('plugin' => 'notebook', 'email' => 'staging@example.com', 'max_domains' => 1));"))
key = php("echo get_post_meta(%d, '_license_key', true);" % lid)
def activate(domain):
    return requests.post(API + 'activate', json={'license_key': key, 'email': 'staging@example.com', 'domain': domain, 'plugin': 'notebook'}).json().get('status')
a = [activate('shop.com'), activate('staging.shop.com'), activate('mysite.wpengine.com'), activate('10.1.2.3')]
check('with one site allowed, staging copies and private IPs still activate', a == ['valid'] * 4, a)
check('a public IP address now uses up a site', activate('93.184.216.34') == 'domain_limit', '')

# ---- Upgrade keeps public IPs that were already active free ----
other = int(php("$id = cls_create_license(array('plugin' => 'notebook', 'email' => 'staging-old@example.com', 'max_domains' => 1)); update_post_meta($id, '_license_domains', array('old-shop.com', '198.51.100.7', '192.168.5.5', '[2001:4860:4860::8888]')); echo $id;"))
php("update_option('cls_data_version', 7); cls_upgrade();")
ips = json.loads(php("echo wp_json_encode(cls_grandfathered_ips());"))
check('updating keeps the public IPs already active free (and only those)', sorted(ips) == ['198.51.100.7', '2001:4860:4860::8888'] and php("echo get_option('cls_data_version');") == php("echo CLS_DATA_VERSION;"), ips)
check('so a license that was within its limit stays within it', php("echo count(cls_counted_domains(cls_license(%d)['domains']));" % other) == '1')
check('a grandfathered IP is a test site; other public IPs are not', dev('198.51.100.7', '198.51.100.8') == [True, False])

# ---- Settings ----
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
page = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings shows the Test and staging sites box with the list', 'name="test_domains"' in page and '*.kinsta.cloud' in page and 'test_domains_reset' in page)

php("delete_option('cls_grandfathered_ips'); foreach (array(%d, %d) as $id) { wp_delete_post($id, true); }" % (lid, other))
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
