"""Cielo License Server checks: free sign-up, Get license (one click), the client API (activate, deactivate, verify,
update, download), one site at a time, older clients, My licenses. Run after setup-site.sh."""
import hashlib, html, json, os, re, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-t.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-t.php'], capture_output=True, text=True).stdout.strip()

def mails(to):
    if not os.path.exists(MAIL): return []
    return [m for m in map(json.loads, open(MAIL).read().splitlines()) if to in (m['to'] if isinstance(m['to'], list) else [m['to']])]

def api(action, **body):
    r = requests.post(API + action, json=body)
    try: return r.status_code, r.json()
    except Exception: return r.status_code, {}

def signup(email, news=False, website='', product='notebook'):
    s = requests.Session()
    page = s.get(SITE + '/free/').text
    nonce = re.search(r'name="cls_nonce" value="([^"]+)"', page).group(1)
    data = {'action': 'cls_signup', 'product': product, 'cls_nonce': nonce, 'email': email, 'name': 'Pat', 'website': website}
    if news: data['news'] = '1'
    r = s.post(SITE + '/wp-admin/admin-post.php', data=data, headers={'Referer': SITE + '/free/'}, allow_redirects=False)
    return r.headers.get('Location', '')

def login(user, pw):
    s = requests.Session()
    s.post(SITE + '/wp-login.php', data={'log': user, 'pwd': pw, 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
    return s

def key_from_mail(email):
    m = [x for x in mails(email) if 'license key' in x['subject'].lower()]
    k = re.search(r'License key: (CIELO-[A-Z0-9]{20})', m[-1]['message']) if m else None
    return k.group(1) if k else None

# ---- Free sign-up ----
page = requests.get(SITE + '/free/').text
check('the sign-up page shows the form with an unticked news box', 'name="email"' in page and 'name="news" value="1">' in page and 'checked' not in page.split('name="news"')[1][:30], '')
check('the sign-up form shows the license terms (sole discretion)', 'sole discretion' in page, '')
loc = signup('Pat@Example.test')
check('signing up answers "check your email"', 'cls_signup=sent' in loc, loc)
KEY = key_from_mail('pat@example.test')
check('the key is emailed to that address', KEY, mails('pat@example.test'))
check('the license email carries the terms', any('sole discretion' in m['message'] for m in mails('pat@example.test') if 'license key' in m['subject'].lower()), '')
check('a free license makes no account and sends no choose-password email', php("echo get_user_by('email','pat@example.test') ? 'user' : 'none';") == 'none' and not any('Login Details' in m['subject'] or 'password' in m['message'].lower() for m in mails('pat@example.test')), '')
info = json.loads(php("$id = cls_find_license('%s'); echo wp_json_encode(array('consent'=>get_post_meta($id,'_license_news_consent',true),'l'=>cls_license($id)));" % KEY))
check('no news consent when the box is left unticked', info['consent'] == '', info['consent'])
check('the license is free, one site, the product\'s end date, kept by email only', info['l']['kind'] == 'free' and info['l']['max_domains'] == 1 and info['l']['expires'] != '' and info['l']['owner'] == 0 and info['l']['email'] == 'pat@example.test', info['l'])
check('the email says how to move the license without an account', any('click Deactivate' in m['message'] for m in mails('pat@example.test') if 'license key' in m['subject'].lower()), '')
n = int(php("echo count(get_posts(array('post_type'=>'cielo_license','posts_per_page'=>-1,'fields'=>'ids')));"))
signup('pat@example.test')
check('signing up again resends the same key, no second license', key_from_mail('pat@example.test') == KEY and int(php("echo count(get_posts(array('post_type'=>'cielo_license','posts_per_page'=>-1,'fields'=>'ids')));")) == n, '')
signup('sam@example.test', news=True)
c = json.loads(php("echo wp_json_encode(get_post_meta(cls_find_license('%s'),'_license_news_consent',true));" % key_from_mail('sam@example.test')))
check('ticking the box saves consent with its text and time', c.get('granted') is True and c.get('text') and c.get('at'), c)
SAM = key_from_mail('sam@example.test')
signup('bot@example.test', website='http://spam')
check('the hidden field stops bots without telling them', key_from_mail('bot@example.test') is None, '')

php("wp_update_post(array('ID'=>get_page_by_path('free')->ID,'post_content'=>'[cielo_license_signup product=\"later\"]'));")
check('a product whose free window has not opened says when it opens', 'licenses open on' in requests.get(SITE + '/free/').text, '')
php("wp_update_post(array('ID'=>get_page_by_path('free')->ID,'post_content'=>'[cielo_license_signup product=\"notebook\"]'));")


# ---- API ----
base = dict(license_key=KEY, email='pat@example.test', domain='https://www.Shop-site.com/notebook', plugin='notebook', version='1.0.0')
code, r = api('activate', **dict(base, email='eve@example.test'))
check('activate with another email is refused', r.get('status') == 'email_mismatch', r)
code, r = api('activate', **dict(base, plugin='other-plugin'))
check('activate for another plugin is refused', r.get('status') == 'wrong_plugin', r)
code, r = api('activate', **dict(base, license_key='CIELO-NOPE'))
check('an unknown key is refused', r.get('status') == 'invalid', r)
code, r = api('activate', **base)
check('the right email and key activate', r.get('status') == 'valid' and r.get('expires') == info['l']['expires'], r)
check('the domain is stored as host only, without www', php("echo implode(',', cls_license(cls_find_license('%s'))['domains']);" % KEY) == 'shop-site.com', '')
code, r = api('activate', **dict(base, domain='other-site.com'))
check('a second domain is refused and the answer names the first', r.get('status') == 'domain_limit' and r.get('domain') == 'shop-site.com', r)
code, r = api('verify', **dict(base, domain='other-site.com'))
check('verify from a domain that is not active says site_inactive', r.get('status') == 'site_inactive', r)
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('verify from the active domain is valid', r.get('status') == 'valid', r)
code, r = api('update', **dict(base, domain='shop-site.com'))
check('update gives the latest version and a download link', r.get('new_version') == '2.0.0' and '/cielo-licenses/v1/download' in r.get('package', '') and KEY not in r.get('package', ''), r)
pkg = r.get('package', '')
d = requests.get(pkg, allow_redirects=False)
check('the download link sends the release zip', d.status_code == 302 and d.headers.get('Location', '').endswith('/notebook.zip'), (d.status_code, d.headers.get('Location')))
d = requests.get(pkg.replace('d=shop-site.com', 'd=other-site.com'), allow_redirects=False)
check('a changed download link is refused', d.status_code == 403, d.status_code)
php("$p = get_option('cls_products'); $p['notebook']['unlicensed'] = 'nothing'; update_option('cls_products', $p);") # Licensed-only updates for these checks.
code, r = api('update', **dict(base, domain='other-site.com'))
check('update from an inactive domain gives the version but no download (sites without a license: Nothing)', r.get('new_version') == '2.0.0' and r.get('package') == '' and r.get('status') == 'site_inactive', r)
code, r = api('deactivate', **dict(base, domain='shop-site.com'))
check('deactivate frees the domain', r.get('status') == 'deactivated' and php("echo count(cls_license(cls_find_license('%s'))['domains']);" % KEY) == '0', r)
d = requests.get(pkg, allow_redirects=False)
check('an old download link stops working once the site is freed', d.status_code == 403, d.status_code)
code, r = api('activate', **dict(base, domain='other-site.com'))
check('then the license activates on the new domain', r.get('status') == 'valid', r)

# Older clients (key + domain only, 1.0.x behaviour)
legacy = php("$id = wp_insert_post(array('post_type'=>'cielo_license','post_status'=>'publish','post_title'=>'old')); update_post_meta($id,'_license_key','CIELO-LEGACY0000000000000'); update_post_meta($id,'_license_status','active'); update_post_meta($id,'_license_plugin','cielo-product-fields'); echo $id;")
code, r = api('verify', license_key='CIELO-LEGACY0000000000000', domain='https://a-site.com')
code2, r2 = api('verify', license_key='CIELO-LEGACY0000000000000', domain='https://b-site.com')
check('an older client still verifies with key and domain (licenses from 1.0.x have no site limit)', r.get('status') == 'valid' and r2.get('status') == 'valid' and r.get('expires') == 'lifetime', (r, r2))
code, r = api('verify', license_key=SAM, domain='https://c-site.com')
code2, r2 = api('verify', license_key=SAM, domain='https://d-site.com')
check('an older client is held to the one-site limit on new licenses', r.get('status') == 'valid' and r2.get('status') == 'domain_limit', (r, r2))

php("update_post_meta(cls_find_license('%s'),'_license_status','revoked');" % SAM)
code, r = api('verify', license_key=SAM, email='sam@example.test', domain='c-site.com', plugin='notebook')
check('a revoked license is refused', r.get('status') == 'revoked', r)
php("$id = cls_find_license('%s'); update_post_meta($id,'_license_status','active'); update_post_meta($id,'_license_expires','2020-01-01');" % SAM)
code, r = api('update', license_key=SAM, email='sam@example.test', domain='c-site.com', plugin='notebook')
check('an expired license gets no download (sites without a license: Nothing)', r.get('status') == 'expired' and r.get('package') == '', r)
php("$p = get_option('cls_products'); unset($p['notebook']['unlicensed']); update_option('cls_products', $p);")
php("update_post_meta(cls_find_license('%s'),'_license_expires', gmdate('Y-m-d'));" % SAM)
code, r = api('verify', license_key=SAM, email='sam@example.test', domain='c-site.com', plugin='notebook')
check('a license ending today still works today', r.get('status') == 'valid', r)

# ---- My licenses ----
# Free licenses have no account; one made later (a paid purchase, or by hand) shows them on My licenses.
php("wp_insert_user(array('user_login'=>'pat','user_email'=>'pat@example.test','user_pass'=>'pat-pass-123','role'=>'subscriber')); wp_insert_user(array('user_login'=>'sam','user_email'=>'sam@example.test','user_pass'=>'sam-pass-123','role'=>'subscriber'));")
pat = login('pat', 'pat-pass-123')
page = pat.get(SITE + '/my-licenses/').text
check('My licenses shows the key, end date and the active site', KEY in page and 'other-site.com' in page and 'Updates through' in page, '')
check('it does not show other people\'s licenses', SAM not in page, '')
check('it shows the license terms', 'sole discretion' in page, '')
lid = re.search(r'name="license" value="(\d+)">\s*<input type="hidden" name="domain" value="other-site.com"', page)
form = page[:lid.end()] if lid else ''
nonce = re.findall(r'name="cls_nonce" value="([^"]+)"', form)[-1] if form else ''
sam = login('sam', 'sam-pass-123')
r = sam.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_account', 'do': 'free', 'license': lid.group(1) if lid else '', 'domain': 'other-site.com', 'cls_nonce': nonce}, allow_redirects=False)
check('someone else cannot free your site', r.status_code == 403 and 'other-site.com' in php("echo implode(',', cls_license(cls_find_license('%s'))['domains']);" % KEY), r.status_code)
r = pat.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_account', 'do': 'free', 'license': lid.group(1) if lid else '', 'domain': 'other-site.com', 'cls_nonce': nonce}, headers={'Referer': SITE + '/my-licenses/'}, allow_redirects=False)
check('the owner frees a site from My licenses', 'cls_account=freed' in r.headers.get('Location', '') and php("echo count(cls_license(cls_find_license('%s'))['domains']);" % KEY) == '0', r.headers.get('Location'))
check('signed out, My licenses shows a sign-in form', 'name="log"' in requests.get(SITE + '/my-licenses/').text, '')

# ---- Admin ----
r = pat.get(SITE + '/wp-admin/post-new.php?post_type=cielo_license', allow_redirects=False)
check('subscribers cannot add licenses', r.status_code in (302, 403) or 'not allowed' in r.text, r.status_code)
admin = login('admin', 'admin-pass-123')
p = admin.get(SITE + '/wp-admin/post-new.php?post_type=cielo_license').text
check('the admin license screen loads with a generated key', re.search(r'id="cielo_license_key" name="cielo_license_key" value="CIELO-[A-Z0-9]{20}"', p), '')
p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('the settings page lists the products', 'acme/notebook' in p, '')
check('each product says where its updates come from (GitHub or this server)', re.search(r'<select name="products\[\d+\]\[updates_from\]".*?<option value="server"\s+selected', p, re.S) is not None and 'value="github"' in p, '')
check('the terms promise at least a year\'s notice', "at least one year" in requests.get(SITE + '/free/').text.replace('&#039;', "'"), '')

# ---- Ending support needs a year's notice ----
def save_end(date):
    page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
    nonce = re.search(r'name="cls_nonce" value="([^"]+)"', page).group(1)
    data = {'action': 'cls_settings', 'cls_nonce': nonce, 'store_name': '', 'account_url': php("echo get_option('cls_account_url');"), 'news_text': '', 'terms_text': ''}
    for i, f, v in re.findall(r'name="products\[(\d+)\]\[(\w+)\]" value="([^"]*)"', page):
        data[f'products[{i}][{f}]'] = html.unescape(v)
    for i, f, v in re.findall(r'<select name="products\[(\d+)\]\[(\w+)\]".*?<option value="(\w+)"\s+selected', page, re.S):
        data[f'products[{i}][{f}]'] = v
    for k in [k for k in data if k.endswith('[slug]') and data[k] == 'notebook']:
        data[k.replace('[slug]', '[updates_end]')] = date
    return admin.post(SITE + '/wp-admin/admin-post.php', data=data, allow_redirects=False).headers.get('Location', '')
soon = php("echo gmdate('Y-m-d', time() + 200*86400);")
later = php("echo gmdate('Y-m-d', time() + 400*86400);")
loc = save_end(soon)
check('an end of support less than a year away is refused', 'too_soon' in loc and php("echo cls_product('notebook')['updates_end'];") == '', loc)
before = len(mails('pat@example.test'))
loc = save_end(later)
check('an end of support a year or more away is saved', 'too_soon' not in loc and php("echo cls_product('notebook')['updates_end'];") == later, loc)
check('saving the settings keeps where updates come from', php("echo cls_product('notebook')['updates_from'] . ',' . cls_product('later')['updates_from'] . ',' . cls_product('notebook')['betas'];") == 'server,github,beta_sites', '')
php("do_action('cls_send_end_notices', 'notebook');")
check('every license holder is emailed the notice once', len([m for m in mails('pat@example.test')[before:] if 'Notice' in m['subject']]) == 1 and any('Notice' in m['subject'] for m in mails('sam@example.test')), '')
php("do_action('cls_send_end_notices', 'notebook');")
check('running it again sends no second notice', len([m for m in mails('pat@example.test')[before:] if 'Notice' in m['subject']]) == 1, '')
api('activate', **dict(base, domain='shop-site.com'))
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('the plugin is told the end date', r.get('updates_end') == later and 'will stop support' in r.get('notice', ''), r)
check('My licenses shows the end date', 'will stop support' in pat.get(SITE + '/my-licenses/').text, '')
loc = save_end(php("echo gmdate('Y-m-d', time() + 380*86400);"))
check('moving the end earlier still needs a year\'s notice (380 days is fine)', 'too_soon' not in loc, loc)
php("$p = get_option('cls_products'); $p['notebook']['updates_end'] = '2020-01-01'; update_option('cls_products', $p);")
code, r = api('update', **dict(base, domain='shop-site.com'))
check('after the end date the license still verifies but gets no downloads', r.get('status') == 'valid' and r.get('package') == '', r)

# ---- 1.2.0: launch fixes ----
def clear_limits():
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
clear_limits()
php("$p = get_option('cls_products'); $p['notebook']['updates_end'] = ''; update_option('cls_products', $p); update_option('cls_legacy_product', 'cielo-product-fields');")
code, r = api('verify', license_key=KEY, domain='https://legacy.example.com')
check('an older client (no plugin sent) is refused a key for another product', r.get('status') == 'wrong_plugin', r)
code, r = api('verify', license_key='CIELO-LEGACY0000000000000', domain='https://a-site.com')
check('an older client still verifies its own product\'s key', r.get('status') == 'valid', r)
check('a fresh install keeps the older-client product empty unless 1.0.2 licenses exist', php("delete_option('cls_legacy_product'); update_option('cls_data_version', 1); cls_upgrade(); echo get_option('cls_legacy_product');") == 'cielo-product-fields', '')

for i in range(30):
    api('verify', license_key='CIELO-GUESS%02d' % i, email='x@example.test', domain='x.com', plugin='notebook')
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('after 30 unknown keys in an hour, that address is held off', code == 429 and r.get('status') == 'rate_limited', (code, r))
clear_limits()
for i in range(30):
    requests.post(API + 'verify', json=dict(license_key='CIELO-GUESS%02d' % i, email='x@example.test', domain='x.com', plugin='notebook'), headers={'CF-Connecting-IP': '203.0.113.%d' % i})
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('with no proxy set, a forged CF-Connecting-IP header changes nothing', code == 429, (code, r))
clear_limits()
php("update_option('cls_ip_header', 'CF-Connecting-IP');")
for i in range(30):
    requests.post(API + 'verify', json=dict(license_key='CIELO-GUESS%02d' % i, email='x@example.test', domain='x.com', plugin='notebook'), headers={'CF-Connecting-IP': '203.0.113.%d' % i})
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('with Cloudflare chosen, the header is ignored on requests not from Cloudflare\'s addresses', code == 429, (code, r))
clear_limits()
php("update_option('cls_test_cf_local', 1);")
for i in range(30):
    requests.post(API + 'verify', json=dict(license_key='CIELO-GUESS%02d' % i, email='x@example.test', domain='x.com', plugin='notebook'), headers={'CF-Connecting-IP': '203.0.113.7'})
r1 = requests.post(API + 'verify', json=dict(base, domain='shop-site.com'), headers={'CF-Connecting-IP': '203.0.113.7'})
r2 = requests.post(API + 'verify', json=dict(base, domain='shop-site.com'), headers={'CF-Connecting-IP': '203.0.113.8'})
check('behind a proxy, limits count each visitor\'s own address', r1.status_code == 429 and r2.status_code == 200, (r1.status_code, r2.status_code))
php("update_option('cls_ip_header', ''); delete_option('cls_test_cf_local');")
clear_limits()
check('Cloudflare ranges match v4 and v6 addresses, and nothing else', php("echo (cls_ip_in_ranges('104.16.5.5', cls_cloudflare_ranges()) && cls_ip_in_ranges('2606:4700::1', cls_cloudflare_ranges()) && ! cls_ip_in_ranges('8.8.8.8', cls_cloudflare_ranges()) && ! cls_ip_in_ranges('2001:db8::1', cls_cloudflare_ranges())) ? 'ok' : 'no';") == 'ok', '')

for i in range(60):
    requests.post(API + 'verify', json=dict(base, domain='shop-site.com'), headers={'CF-Connecting-IP': '203.0.113.9'})
code, r = api('verify', **dict(base, domain='shop-site.com'))
code2, r2 = api('verify', license_key='CIELO-LEGACY0000000000000', domain='https://a-site.com')
check('one key or site calling too often is held off without holding off others', code == 429 and r2.get('status') == 'valid', (code, r2))
clear_limits()

admin_settings = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('the settings page explains the Cloudflare rate limiting rule for this site\'s API path', 'Rate limiting rules' in admin_settings and '/wp-json/cielo-licenses/v1/' in admin_settings and 'name="trusted_proxies"' in admin_settings, '')

code, r = api('activate', **dict(base, domain='http://localhost:8080'))
code2, r2 = api('activate', **dict(base, domain='shop.local'))
code3, r3 = api('activate', **dict(base, domain='192.168.1.20'))
check('local and test sites activate without using the one site', r.get('status') == 'valid' and r2.get('status') == 'valid' and r3.get('status') == 'valid', (r, r2, r3))
code, r = api('activate', **dict(base, domain='copy.shop.com'))
check('another real site counts, and the answer names only the real site', r.get('status') == 'domain_limit' and r.get('domain') == 'shop-site.com', r)

php("delete_transient('cls_release_' . md5('acme/notebook')); update_option('cls_test_github_down', 1);")
code, r = api('update', **dict(base, domain='shop-site.com'))
check('with GitHub down, update still gives the last release and a download link', r.get('new_version') == '2.0.0' and '/download' in r.get('package', ''), r)
d = requests.get(r.get('package', ''), allow_redirects=False) if r.get('package') else None
check('and the download link still works', d is not None and d.status_code == 302, d.status_code if d is not None else None)
php("delete_option('cls_test_github_down');")

lid_pat = php("echo cls_find_license('%s');" % KEY)
p = admin.get(SITE + '/wp-admin/post.php?post=%s&action=edit' % lid_pat).text
check('the license screen shows each site\'s last check and the history', 'Last check:' in p and 'History' in p and 'Activated' in p and 'Deactivated by the plugin' in p and 'Freed on My licenses' in p and 'local or test site' in p, '')
check('the history keeps no IP addresses', '127.0.0.1' not in php("echo wp_json_encode(get_post_meta(%s,'_license_log',true));" % lid_pat), '')

# ---- Active installations ----
clear_limits()
api('verify', **dict(base, domain='shop-site.com', version='1.4.0'))
seen = json.loads(php("echo wp_json_encode(cls_license_seen(%s));" % lid_pat))
e = seen.get('shop-site.com', {})
check('a check-in records the plugin, its version and the server address called', e.get('plugin') == 'notebook' and e.get('version') == '1.4.0' and e.get('host') == 'localhost', seen)
r = requests.post(API + 'verify', json=dict(base, domain='shop-site.com', version='1.5.0'), headers={'Host': 'licenses.localhost:8098'})
e = json.loads(php("echo wp_json_encode(cls_license_seen(%s));" % lid_pat)).get('shop-site.com', {})
check('calling the server on another address is recorded as that address', r.status_code == 200 and e.get('host') == 'licenses.localhost' and e.get('version') == '1.5.0', (r.status_code, e))
php("$id = cls_create_license(array('plugin'=>'tracked','email'=>'old@example.test','kind'=>'manual')); update_post_meta($id,'_license_domains',array('old-site.com','dev.local','gone-site.com')); update_post_meta($id,'_license_seen',array('old-site.com'=>array('t'=>time()-10*86400,'plugin'=>'tracked','version'=>'1.0.0','host'=>'localhost'),'dev.local'=>array('t'=>time(),'plugin'=>'tracked','version'=>'1.5.0','host'=>'localhost'),'gone-site.com'=>array('t'=>time()-40*86400,'plugin'=>'tracked','version'=>'0.9.0','host'=>'localhost')));")
stats = json.loads(php("echo wp_json_encode(cls_install_stats());"))
st = stats.get('tracked', {})
check('installations: 7 and 30 days, test sites apart, sites gone over 30 days left out', st.get('d7') == 0 and st.get('d30') == 1 and st.get('dev') == 1 and '0.9.0' not in st.get('versions', {}), st)
nb = stats.get('notebook', {})
check('installations by version and by server address', nb.get('versions', {}).get('1.5.0', 0) >= 1 and nb.get('hosts', {}).get('licenses.localhost') == 1 and st.get('versions', {}).get('1.0.0') == 1, stats)
page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-installs').text
check('Licenses > Installations shows each product\'s counts', 'Active installations' in page and 'Active in the last 7 days' in page and 'licenses.localhost: 1' in page and '1.5.0: 1' in page, '')
check('subscribers cannot see Installations', pat.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-installs', allow_redirects=False).status_code in (302, 403) or 'Active installations' not in pat.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-installs').text, '')
p = admin.get(SITE + '/wp-admin/post.php?post=%s&action=edit' % lid_pat).text
check('the license screen shows each site\'s version and server address', 'version 1.5.0' in p and 'via licenses.localhost' in p, '')
api('deactivate', **dict(base, domain='shop-site.com'))
check('a freed site drops out of the installations', 'shop-site.com' not in php("echo wp_json_encode(cls_license_seen(%s));" % lid_pat), '')
api('activate', **dict(base, domain='shop-site.com'))

# ---- Signed answers and the license API address ----
import base64, time
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey
from cryptography.exceptions import InvalidSignature
clear_limits()
pk = requests.get(API + 'public-key').json()
pub = Ed25519PublicKey.from_public_bytes(base64.b64decode(pk.get('public_key', '')))
FIELDS = ['action', 'site', 'plugin', 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes', 'ts']
def sig_ok(action, r, plugin='notebook'):
    sg = r.get('signature') or {}
    f = {'action': action, 'site': sg.get('site', ''), 'plugin': plugin, 'ts': sg.get('ts', '')}
    for k in ['status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes']:
        f[k] = r.get(k, '')
    msg = '\n'.join(['cls-sig-v1'] + [str(f[k]) for k in FIELDS]).encode()
    try:
        pub.verify(base64.b64decode(sg.get('sig', '')), msg); return sg.get('kid') == pk.get('kid')
    except (InvalidSignature, ValueError):
        return False
FIELDS_V2 = FIELDS[:-1] + ['offers', 'unlicensed', 'buy_url', 'features', 'ts']
def sig2_ok(action, r, plugin='notebook'):
    sg = r.get('signature2') or {}
    f = {'action': action, 'site': sg.get('site', ''), 'plugin': plugin, 'ts': sg.get('ts', '')}
    for k in FIELDS_V2[3:-1]:
        f[k] = r.get(k, '')
    msg = '\n'.join(['cls-sig-v2'] + [str(f[k]) for k in FIELDS_V2]).encode()
    try:
        pub.verify(base64.b64decode(sg.get('sig', '')), msg); return sg.get('v') == 2 and sg.get('kid') == pk.get('kid')
    except (InvalidSignature, ValueError):
        return False
check('the public key is published with its id', pk.get('alg') == 'ed25519' and len(pk.get('kid', '')) == 16, pk)
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('a verify answer is signed for this site, recently, and checks out with the public key', sig_ok('verify', r) and r['signature']['site'] == 'shop-site.com' and abs(r['signature']['ts'] - time.time()) < 300, r)
code, r = api('update', **dict(base, domain='shop-site.com'))
check('an update answer signs the package link and the zip\'s SHA-256', sig_ok('update', r) and r.get('package') and r.get('package_sha256') == hashlib.sha256(b'zip-bytes').hexdigest(), r)
forged = dict(r, package='https://evil.example.com/zip')
check('a changed package link fails the signature check', not sig_ok('update', forged), '')
code, r = api('activate', **dict(base, email='eve@example.test'))
check('refusals are signed too', r.get('status') == 'email_mismatch' and sig_ok('activate', r), r)
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('an answer for one site cannot be passed off as another\'s', r['signature']['site'] == 'shop-site.com' and not sig_ok('verify', dict(r, signature=dict(r['signature'], site='other-site.com'))), '')
check('the signing key stays out of every answer', php("echo get_option('cls_signing_secret');")[:20] not in json.dumps(r), '')
php("update_option('cls_api_url', 'https://licenses.example.com/wp-json/cielo-licenses/v1/');")
code, r = api('update', **dict(base, domain='shop-site.com'))
check('with a License API address set, download links use it', r.get('package', '').startswith('https://licenses.example.com/wp-json/cielo-licenses/v1/download?'), r.get('package'))
php("delete_option('cls_api_url');")

# Each product's offers ride in every answer under a second signature; the first is unchanged.
code, ro = api('verify', **dict(base, domain='shop-site.com'))
check('answers carry the product\'s offers (free window open, no WooCommerce plan, Sites without a license: Can update, the default)', ro.get('offers') == 'free' and ro.get('unlicensed') == 'update' and ro.get('buy_url') == '' and ro.get('features') == 'full', ro)
check('the offers are covered by a second signature, and the first still checks out as before', sig_ok('verify', ro) and sig2_ok('verify', ro), ro)
check('changed offers fail the second signature', not sig2_ok('verify', dict(ro, offers='free,buy')) and not sig2_ok('verify', dict(ro, buy_url='https://evil.example.com/')) and not sig2_ok('verify', dict(ro, unlicensed='nothing')) and not sig2_ok('verify', dict(ro, features='full' if ro.get('features') != 'full' else 'licensed')), '')
code, ro = api('update', license_key='', email='', domain='keyless-site.com', plugin='later', version='1.0.0')
check('a keyless answer carries the offers too (free window not open yet)', ro.get('status') == 'no_license' and ro.get('offers') == '' and sig2_ok('update', ro, plugin='later'), ro)
php("$p = get_option('cls_products'); $p['later']['features'] = 'licensed'; update_option('cls_products', $p);")
code, ro = api('update', license_key='', email='', domain='keyless-site.com', plugin='later', version='1.0.0')
check('Features without a license: Need a license is sent, signed', ro.get('features') == 'licensed' and sig2_ok('update', ro, plugin='later'), ro)
php("$p = get_option('cls_products'); unset($p['later']['features']); update_option('cls_products', $p);")
check('products saved before this setting: features work fully without a license', php("echo cls_product('later')['features'];") == 'full', '')
code, ro = api('update', license_key='', email='', domain='keyless-site.com', plugin='no-such-product', version='1.0.0')
check('no offers for a product the store does not have', 'offers' not in ro and sig_ok('update', ro, plugin='no-such-product'), ro)

# Where updates come from is the server's choice, per product.
def set_product(**kw):
    php("$p = get_option('cls_products'); $p['notebook'] = array_merge($p['notebook'], json_decode('%s', true)); update_option('cls_products', $p);" % json.dumps(kw))
old_link = r.get('package', '')
set_product(updates_from='github')
code, r = api('update', **dict(base, domain='shop-site.com'))
check('updates from GitHub: a valid license is pointed at the GitHub repo, signed, with the zip\'s pinned SHA-256', r.get('package') == 'github:acme/notebook' and r.get('package_sha256') == hashlib.sha256(b'zip-bytes').hexdigest() and sig_ok('update', r) and r.get('new_version') == '2.0.0', r)
d = requests.get(old_link.replace('https://licenses.example.com', SITE), allow_redirects=False)
check('and this server serves no downloads for it', d.status_code == 404 and d.json().get('status') == 'not_served', (d.status_code, d.text[:200]))
code, r = api('update', **dict(base, domain='shop-site.com', version='2.1.0-beta.1'))
check('a site running a beta is pointed at betas too (Betas: sites running a beta, the default)', r.get('package') == 'github:acme/notebook#betas' and sig_ok('update', r), r)
set_product(betas='off')
code, r = api('update', **dict(base, domain='shop-site.com', version='2.1.0-beta.1'))
check('Betas off: no betas, even for a beta site', r.get('package') == 'github:acme/notebook', r)
set_product(betas='everyone')
code, r = api('update', **dict(base, domain='shop-site.com', version='1.0.0'))
check('Betas for every site', r.get('package') == 'github:acme/notebook#betas', r)
set_product(betas='beta_sites')
set_product(unlicensed='nothing')
code, r = api('update', **dict(base, domain='other-site.com'))
check('updates from GitHub: an inactive site is not told where to download', r.get('status') == 'site_inactive' and r.get('package') == '', r)
php("update_post_meta(cls_find_license('%s'), '_license_includes', array('templates'));" % KEY)
code, r = api('update', **dict(base, domain='shop-site.com'))
check('updates from GitHub: a plan without updates is not told where to download', r.get('status') == 'valid' and r.get('package') == '', r)
php("delete_post_meta(cls_find_license('%s'), '_license_includes');" % KEY)
set_product(updates_from='url', updates_url='https://dl.example.com/notebook/latest.json')
code, r = api('update', **dict(base, domain='shop-site.com'))
check('updates from another host: pointed at its latest.json, the version read from it', r.get('package') == 'url:https://dl.example.com/notebook/latest.json' and r.get('new_version') == '2.2.0' and sig_ok('update', r), r)
set_product(updates_from='github')
# Sites without a license: the server decides what they get.
anon = dict(license_key='', email='', domain='fresh-site.com', plugin='notebook', version='1.0.0')
set_product(unlicensed='nothing')
code, r = api('update', **anon)
check('no license, "Nothing": no version, no download, signed', r.get('status') == 'no_license' and r.get('new_version') == '' and r.get('package') == '' and sig_ok('update', r), r)
set_product(unlicensed='notify')
code, r = api('update', **anon)
check('no license, "See new versions": the version but no download', r.get('status') == 'no_license' and r.get('new_version') == '2.0.0' and r.get('package') == '', r)
set_product(unlicensed='update')
code, r = api('update', **anon)
check('no license, "Can update": pointed at GitHub too', r.get('package') == 'github:acme/notebook' and sig_ok('update', r), r)
# With "Can update", a license that gives no updates is never worse off than no license.
code, r = api('update', **dict(base, domain='other-site.com'))
check('"Can update": a site where the license is not active is pointed at GitHub too, signed', r.get('status') == 'site_inactive' and r.get('package') == 'github:acme/notebook' and sig_ok('update', r), r)
php("update_post_meta(cls_find_license('%s'), '_license_includes', array('templates'));" % KEY)
code, r = api('update', **dict(base, domain='shop-site.com'))
check('"Can update": a plan without updates still gets them, like a site without a license', r.get('status') == 'valid' and r.get('package') == 'github:acme/notebook', r)
php("delete_post_meta(cls_find_license('%s'), '_license_includes');" % KEY)
php("update_post_meta(cls_find_license('%s'), '_license_expires', '2020-01-01');" % KEY)
code, r = api('update', **dict(base, domain='shop-site.com'))
check('"Can update": an ended license still gets updates, signed', r.get('status') == 'expired' and r.get('package') == 'github:acme/notebook' and sig_ok('update', r), r)
php("$id = cls_find_license('%s'); delete_post_meta($id, '_license_expires'); update_post_meta($id, '_license_status', 'active');" % KEY)
code, r = api('update', **dict(base, domain='shop-site.com', email='eve@example.test'))
check('"Can update": a key with the wrong email gets only what a site without a license gets', r.get('status') == 'email_mismatch' and r.get('package') == 'github:acme/notebook' and 'includes' not in r, r)
set_product(unlicensed='notify')
code, r = api('update', **dict(base, domain='other-site.com'))
check('"See new versions": a site where the license is not active gets no download', r.get('status') == 'site_inactive' and r.get('package') == '', r)
set_product(unlicensed='update')
set_product(updates_from='server')
code, r = api('update', **anon)
d = requests.get(r.get('package', ''), allow_redirects=False) if r.get('package') else None
check('no license, "Can update", from this server: a working one-hour link', d is not None and d.status_code == 302, r)
set_product(unlicensed='notify')
d = requests.get(r.get('package', ''), allow_redirects=False) if r.get('package') else None
check('and that link stops once sites without a license may no longer update', d is not None and d.status_code == 403, d.status_code if d is not None else None)
set_product(unlicensed='nothing')
php("$p = get_option('cls_products'); foreach (array('updates_from','updates_url','unlicensed','betas') as $f) unset($p['notebook'][$f]); update_option('cls_products', $p);")
check('a product saved before these settings: GitHub, updates for sites without a license, betas for beta sites', php("$p = cls_product('notebook'); echo $p['updates_from'] . ',' . $p['unlicensed'] . ',' . $p['betas'];") == 'github,update,beta_sites', '')
set_product(updates_from='server')
# ---- Set up a product from its GitHub repo (cielo-license.json) ----
SETTINGS = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings'
def import_link(link):
    page = admin.get(SETTINGS).text
    nonce = re.search(r'name="cls_import_nonce" value="([^"]+)"', page).group(1)
    r = admin.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_import_product', 'cls_import_nonce': nonce, 'github_link': link}, allow_redirects=False)
    return admin.get(r.headers.get('Location', SETTINGS)).text
def submit_settings(page):
    nonce = re.search(r'name="cls_nonce" value="([^"]+)"', page).group(1)
    data = {'action': 'cls_settings', 'cls_nonce': nonce}
    for n, v in re.findall(r'<input type="(?:text|date|number|url)" name="((?:products|plans)\[\d+\]\[\w+\])" value="([^"]*)"', page):
        data[n] = html.unescape(v)
    for n, v in re.findall(r'<select name="((?:products|plans)\[\d+\]\[\w+\])".*?<option value="([\w-]+)"\s+selected', page, re.S):
        data[n] = v
    for n in ['store_name', 'account_url', 'news_text', 'api_url']:
        m = re.search(r'name="%s"[^>]*value="([^"]*)"' % n, page)
        data[n] = html.unescape(m.group(1)) if m else ''
    data['account_url'] = php("echo get_option('cls_account_url');")
    data['legacy_product'] = php("echo get_option('cls_legacy_product');")
    fields = list(data.items())
    # Ticked "Includes" boxes on the plan cards (several values under one name).
    fields += re.findall(r'<input type="checkbox" name="(plans\[\d+\]\[includes\]\[\])" value="(\w+)"\s+checked', page)
    return admin.post(SITE + '/wp-admin/admin-post.php', data=fields, allow_redirects=False)
before = php("echo wp_json_encode(get_option('cls_products'));")
page = import_link('https://github.com/acme/widgets')
check('Fill in from GitHub reads cielo-license.json and fills in the product row, highlighted, unsaved', 'Filled in &quot;widgets&quot;' in page and 'value="widgets"' in page and 'cls-imported' in page and php("echo wp_json_encode(get_option('cls_products'));") == before, page[:300])
check('the filled-in row has the file\'s values (name cleaned, the linked repo, sites, choices)', 'value="Acme Widgets Pro"' in page and 'value="acme/widgets"' in page and 'value="+1 year"' in page and re.search(r'name="products\[\d+\]\[betas\]".*?<option value="everyone"\s+selected', page, re.S) is not None, '')
yearly = re.search(r'name="plans\[(\d+)\]\[plan\]" value="yearly"', page)
ticked = re.findall(r'name="plans\[%s\]\[includes\]\[\]" value="(\w+)"\s+checked' % (yearly.group(1) if yearly else 'x'), page)
check('its plans are filled in too, unknown includes dropped', yearly is not None and ticked == ['updates', 'support'] and 'bogus' not in page, ticked)
r = submit_settings(page)
W = json.loads(php("echo wp_json_encode(array('p'=>cls_product('widgets'),'y'=>cls_plan('widgets','yearly'),'f'=>cls_plan('widgets','free'),'n'=>cls_product('notebook')));"))
check('after Save the product and its plans are stored, other products kept', W['p'] and W['p']['name'] == 'Acme Widgets Pro' and W['p']['repo'] == 'acme/widgets' and W['p']['max_domains'] == 2 and W['p']['unlicensed'] == 'notify' and W['p']['betas'] == 'everyone' and W['p']['features'] == 'licensed' and W['y'] and W['y']['includes'] == ['updates', 'support'] and W['y']['max_domains'] == 3 and W['f']['includes'] == ['templates'] and W['n'] and W['n']['repo'] == 'acme/notebook', W)
check('"Support ends" is never taken from the file', W['p']['updates_end'] == '', W['p'])
page = import_link('acme/private-widgets')
check('a private repo without a GitHub token says to save one', 'save a GitHub token' in page and 'value="private-widgets"' not in page, page[:300])
php("update_option('cls_github_token', 'test_token');")
page = import_link('https://github.com/acme/private-widgets/tree/main')
check('with the token, a private repo fills in, and the file\'s own release repo is used', 'value="private-widgets"' in page and 'value="acme/private-widgets-releases"' in page, '')
php("delete_option('cls_github_token');")
page = import_link('not a link')
check('a bad link is refused with a hint', 'Paste the GitHub repo address' in page, '')
php("$p = get_option('cls_products'); unset($p['widgets']); update_option('cls_products', $p); $q = get_option('cls_plans'); unset($q['widgets']); update_option('cls_plans', $q);")
nb = admin.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_import_product', 'cls_import_nonce': 'x', 'github_link': 'acme/widgets'}, allow_redirects=False)
check('Fill in from GitHub needs the form\'s nonce', nb.status_code in (403, 302) and 'imported' not in nb.headers.get('Location', ''), nb.status_code)

p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings show the License API address and the public key to build into clients', 'name="api_url"' in p and pk['public_key'] in p and '308 redirect' in p, '')

# ---- Sites without a license are counted as installations ----
clear_limits()
rows = json.loads(php("global $wpdb; echo wp_json_encode($wpdb->get_results(\"SELECT * FROM {$wpdb->prefix}cls_sites WHERE domain = 'fresh-site.com'\", ARRAY_A));") or 'null')
check('a keyless check-in is recorded: site, plugin, version and server address only', rows and rows[0]['plugin'] == 'notebook' and rows[0]['version'] == '1.0.0' and rows[0]['host'] == 'localhost' and sorted(rows[0].keys()) == ['domain', 'host', 'plugin', 'seen', 'version'], rows)
set_product(unlicensed='nothing')
api('update', **dict(anon, domain='nothing-site.com', version='1.1.0'))
api('update', **dict(anon, domain='ghost-site.com', plugin='not-a-product'))
api('update', **dict(anon, domain='dev-copy.local'))
n = php("global $wpdb; echo $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}cls_sites WHERE domain IN ('nothing-site.com','ghost-site.com')\");")
check('counted whatever sites without a license get, but only for products set up here', n == '1', n)
before = json.loads(php("echo wp_json_encode(cls_install_stats());")).get('notebook', {})
check('installations count sites without a license, test sites apart', before.get('free_d30', 0) >= 2 and before.get('free_d7', 0) >= 2 and before.get('d30', 0) >= before.get('free_d30', 0) and before.get('versions', {}).get('1.1.0') == 1 and before.get('dev', 0) >= 1, before)
api('update', **dict(anon, domain='shop-site.com', version='1.5.0'))
after = json.loads(php("echo wp_json_encode(cls_install_stats());")).get('notebook', {})
check('a licensed site is never counted twice', after.get('d30') == before.get('d30') and after.get('free_d30') == before.get('free_d30'), (before, after))
php("cls_request_context(array('plugin'=>'notebook','version'=>'1.2.0')); cls_mark_seen(%s, 'nothing-site.com');" % lid_pat)
n = php("global $wpdb; echo $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}cls_sites WHERE domain = 'nothing-site.com'\");")
check('a site that gets a license leaves the list of sites without one', n == '0', n)
php("$s = cls_license_seen(%s); unset($s['nothing-site.com']); update_post_meta(%s, '_license_seen', $s);" % (lid_pat, lid_pat))
php("global $wpdb; $wpdb->insert($wpdb->prefix.'cls_sites', array('plugin'=>'notebook','domain'=>'old-free.com','seen'=>time()-100*86400,'version'=>'0.1.0','host'=>'localhost')); $wpdb->insert($wpdb->prefix.'cls_sites', array('plugin'=>'notebook','domain'=>'month-free.com','seen'=>time()-40*86400,'version'=>'0.2.0','host'=>'localhost'));")
st = json.loads(php("echo wp_json_encode(cls_install_stats());")).get('notebook', {})
n = php("global $wpdb; echo $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}cls_sites WHERE domain IN ('old-free.com','month-free.com')\");")
check('sites gone over 30 days are left out and removed after 90', '0.1.0' not in st.get('versions', {}) and '0.2.0' not in st.get('versions', {}) and n == '1', (st, n))
page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-installs').text
check('Licenses > Installations shows the sites without a license', 'without a license (7 / 30 days)' in page and 'with or without a license' in page, '')
check('Installations says the count without a license is an estimate', 'treat that count as an estimate' in page and '90 days after their last check' in page, '')
n = php("global $wpdb; $wpdb->query(\"DROP TABLE {$wpdb->prefix}cls_sites\"); update_option('cls_data_version', 2); cls_upgrade(); echo get_option('cls_data_version') . ',' . (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}cls_sites\");")
DATA_VERSION = php("echo CLS_DATA_VERSION;")
check('updating from 1.4.0 adds the table (and reaches the current data version)', n == DATA_VERSION + ',0', (n, DATA_VERSION))
n = php("global $wpdb; $wpdb->query(\"DROP TABLE {$wpdb->prefix}cls_reports\"); update_option('cls_data_version', 3); cls_upgrade(); echo get_option('cls_data_version') . ',' . (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}cls_reports\");")
check('updating from 1.4.1 adds the system reports table (current data version)', n == DATA_VERSION + ',0', (n, DATA_VERSION))
n = php("$p = get_option('cls_products'); $p['notebook']['unlicensed'] = 'nothing'; $p['later']['unlicensed'] = 'notify'; update_option('cls_products', $p); update_option('cls_data_version', 2); cls_upgrade(); $p = get_option('cls_products'); echo $p['notebook']['unlicensed'] . ',' . $p['later']['unlicensed'] . ',' . cls_clean_unlicensed('');")
check('updating from 1.4.0: products set to Nothing now work without a license (others kept); the default is Can update', n == 'update,notify,update', n)
set_product(unlicensed='nothing')

# ---- Plans: what a license includes ----
clear_limits()
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('a free sign-up is on the "free" plan, which includes updates', r.get('plan') == 'free' and r.get('includes') == 'updates' and sig_ok('verify', r), r)
check('a forged "includes" fails the signature check', not sig_ok('verify', dict(r, includes='updates,templates,addons')), '')
php("update_option('cls_plans', array('notebook' => array('free' => array('name'=>'Early adopter','term'=>'','max_domains'=>1,'includes'=>array('updates','templates')))));")
code, r = api('verify', **dict(base, domain='shop-site.com'))
check('changing a plan changes what its licenses include', r.get('includes') == 'updates,templates', r)
php("update_post_meta(cls_find_license('%s'), '_license_includes', array('templates'));" % KEY)
code, r = api('update', **dict(base, domain='shop-site.com'))
check('a license whose own list leaves out updates gets the version but no download', r.get('status') == 'valid' and r.get('includes') == 'templates' and r.get('package') == '' and r.get('new_version') == '2.0.0', r)
php("delete_post_meta(cls_find_license('%s'), '_license_includes'); delete_option('cls_plans');" % KEY)
php("$p = get_option('cls_products'); $p['notebook']['free_until'] = gmdate('Y-m-d', time()+86400*30); update_option('cls_products', $p);")
page = pat.get(SITE + '/my-licenses/').text
check('My licenses shows each license\'s plan and what it includes', 'Free plan' in page and 'cls-includes' in page and 'Updates' in page, '')
p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings has a Plans table', 'name="plans[0][plan]"' in p and 'Includes' in p, '')
check('Products and Plans are cards with labeled fields, each choice explained', '<details class="cls-card' in p and '<label class="cls-label" for="cls-p0-slug">' in p and 'id="cls-plan-cards"' in p and '<ul class="cls-choices">' in p, '')
check('help links lead to the guide, with the Help tab and the admin styles', 'GUIDE.md#plans-several-license-types-per-plugin' in p and 'GUIDE.md#where-updates-come-from' in p and 'id="tab-panel-cls-help"' in p and 'assets/admin.css' in p, '')
check('each product card has its ready-to-copy sign-up shortcode and says what the Product ID is', 'value="[cielo_license_signup product=&quot;notebook&quot;]"' in p and 'Product ID (slug)' in p and "name='signup_page'" in p, '')
# ---- One shared sign-up page for every product ----
shared = php('echo wp_insert_post(array("post_type"=>"page","post_status"=>"publish","post_title"=>"Sign up","post_name"=>"sign-up","post_content"=>"[cielo_license_signup]"));')
php("update_option('cls_signup_page', %s); CLS_Frontend::add_rewrite(); flush_rewrite_rules(false);" % shared)
t = requests.get(SITE + '/sign-up/notebook/').text
check('the shared sign-up page shows a product\'s form at /sign-up/<product id>/', 'name="product" value="notebook"' in t, t[:200])
t = requests.get(SITE + '/sign-up/?cls_product=notebook').text
check('and at ?cls_product=<product id> (?product= belongs to WooCommerce)', 'name="product" value="notebook"' in t, '')
t = requests.get(SITE + '/sign-up/').text
check('the shared page alone lists the products that give free licenses now', '/sign-up/notebook/' in t and 'name="product"' not in t and '/sign-up/later/' not in t, t[:300])
t = requests.get(SITE + '/sign-up/nope/').text
check('an unknown product on the shared page says so and lists the others', 'could not find that plugin' in t and '/sign-up/notebook/' in t, '')
check('the product card links to its address on the shared page', '/sign-up/notebook/' in admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text, '')
php("delete_option('cls_signup_page'); wp_delete_post(%s, true);" % shared)
for screen in ['edit.php?post_type=cielo_license&page=cls-setup', 'edit.php?post_type=cielo_license&page=cls-installs', 'edit.php?post_type=cielo_license&page=cls-integrate', 'edit.php?post_type=cielo_license', 'post-new.php?post_type=cielo_license']:
    t = admin.get(SITE + '/wp-admin/' + screen).text
    check('help guide links on ' + screen, 'class="cls-help-link"' in t or 'id="tab-panel-cls-help"' in t, '')

# ---- Licenses > Setup ----
page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup').text
check('Setup lists the go-live steps with their status', 'Set up the license server' in page and 'Give the license API its own address' in page and 'cls-done' in page and 'cls-todo' in page, '')
check('Setup shows the public key with a Copy button', pk['public_key'] in page and 'cls-copy-key' in page, '')
def setup_post(action):
    page = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-setup').text
    m = re.search(r'name="action" value="%s">\s*<input type="hidden" id="cls_nonce" name="cls_nonce" value="([^"]+)"' % action, page)
    return admin.post(SITE + '/wp-admin/admin-post.php', data={'action': action, 'cls_nonce': m.group(1) if m else ''}, allow_redirects=False)
r = setup_post('cls_backup_key')
secret = php("echo get_option('cls_signing_secret');")
check('the key backup downloads the secret as a wp-config line, and is recorded', r.status_code == 200 and "define( 'CLS_SIGNING_SECRET', '%s' );" % secret in r.text and 'attachment' in r.headers.get('Content-Disposition', '') and php("echo get_option('cls_key_backup_at') ? 'y' : 'n';") == 'y', (r.status_code, r.text[:200]))
r = setup_post('cls_backup_licenses')
b = r.json() if r.headers.get('Content-Type', '').startswith('application/json') else {}
check('the licenses backup has every license and the settings, without the signing key', KEY in r.text and len(b.get('licenses', [])) >= 3 and 'cls_products' in b.get('settings', {}) and secret not in r.text, r.text[:200])
check('backups need an administrator', pat.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_backup_key', 'cls_nonce': 'x'}, allow_redirects=False).status_code in (302, 403) or 'CLS_SIGNING_SECRET' not in pat.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_backup_key', 'cls_nonce': 'x'}).text, '')
php("define('CLS_SIGNING_SECRET', get_option('cls_signing_secret')); echo CLS_Signing::key_id();")
check('a key restored into wp-config.php gives the same public key', php("define('CLS_SIGNING_SECRET', get_option('cls_signing_secret')); delete_option('cls_signing_secret'); $k = CLS_Signing::public_key(); update_option('cls_signing_secret', CLS_SIGNING_SECRET); echo $k;") == pk['public_key'], '')
r = setup_post('cls_check_address')
check('Check the address confirms the API answers with this server\'s key', 'cls_done=address_ok' in r.headers.get('Location', ''), r.headers.get('Location'))
before = len(mails('admin@example.test'))
r = setup_post('cls_test_email')
check('Send me a test email sends one', len(mails('admin@example.test')) == before + 1, '')

exp = json.loads(php("echo wp_json_encode(CLS_Privacy::export('pat@example.test'));"))
flat = json.dumps(exp)
check('Export Personal Data lists the person\'s licenses, sites and history', KEY in flat and 'shop-site.com' in flat and 'activated' in flat, flat[:300])
sam_id = php("echo cls_find_license('%s');" % SAM)
exp = json.dumps(json.loads(php("echo wp_json_encode(CLS_Privacy::export('sam@example.test'));")))
check('Export lists news consent saved with a free license', 'News by email' in exp, exp[:300])
php("CLS_Privacy::erase('sam@example.test');")
after = json.loads(php("$l = cls_license(%s); echo wp_json_encode(array('l'=>$l,'c'=>get_post_meta(%s,'_license_news_consent',true)));" % (sam_id, sam_id)))
check('Erase removes the email, owner and sites from the license, and the news consent', after['l']['email'] == '' and after['l']['domains'] == [] and after['l']['owner'] == 0 and after['c'] == '', after)
code, r = api('verify', license_key=SAM, email='sam@example.test', domain='c-site.com', plugin='notebook')
check('an erased license can no longer be used', r.get('status') == 'email_mismatch', r)
policy = admin.get(SITE + '/wp-admin/options-privacy.php?tab=policyguide').text
check('the privacy policy guide mentions licenses', 'Cielo License Server' in policy, '')
check('the privacy policy guide covers sites without a license and system reports', 'without a license send only' in policy and 'delete these records 90 days after' in policy and 'Send only the minimum' in policy, '')

# ---- Get license (one click from the plugin) ----
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
def claim(**body):
    return api('claim', **dict(dict(email='gl@example.test', domain='getlicense-site.com', plugin='notebook', version='1.0.0'), **body))
def verify_link(email):
    m = [x for x in mails(email) if 'Confirm your email' in x['subject']]
    k = re.search(r'(http\S+/claim/verify\S+)', m[-1]['message']) if m else None
    return k.group(1) if k else None
code, r = claim(plugin='unknown-plugin')
check('Get license for a plugin the store does not sell is refused', r.get('status') == 'wrong_plugin', r)
code, r = claim(email='not-an-email')
check('Get license needs a valid email', r.get('status') == 'email', r)
code, r = claim(plugin='later')
check('Get license before the free window opens says free_closed', r.get('status') == 'free_closed', r)
code, r = claim(return_url='https://evil.example.com/steal')
check('Get license answers pending with a claim and a token', r.get('status') == 'pending' and r.get('claim') and len(r.get('token', '')) == 32, r)
check('a way back on another site is dropped', php("echo get_transient('cls_claim_%s')['return'];" % r.get('claim')) == '', '')
CL = r
link = verify_link('gl@example.test')
check('a confirm link is emailed to that address', link and CL['token'] not in link, mails('gl@example.test'))
check('nothing is made before the link is confirmed (no account, no license)', php("echo get_user_by('email','gl@example.test') ? 'user' : 'none';") == 'none', '')
code, r = api('claim/status', claim=CL['claim'], token=CL['token'])
check('the plugin sees pending while the email is not confirmed', r.get('status') == 'pending' and 'license_key' not in r, r)
code, r = api('claim/status', claim=CL['claim'], token='x' * 32)
check('a wrong token gets nothing', r.get('status') == 'expired' and 'license_key' not in r, r)
g = requests.get(link)
check('opening the link shows a Confirm button and confirms nothing (mail scanners)', 'name="t"' in g.text and 'Confirm' in g.text and api('claim/status', claim=CL['claim'], token=CL['token'])[1].get('status') == 'pending', g.text[:300])
g = requests.get(link.replace('t=', 't=x'))
check('a changed link is refused', 'run out' in g.text, g.text[:300])
q = dict(x.split('=', 1) for x in link.split('?', 1)[1].split('&'))
g = requests.post(link.split('?')[0], data=q)
check('Confirm says the license turns on by itself', 'Email confirmed' in g.text, g.text[:300])
code, r = api('claim/status', claim=CL['claim'], token=CL['token'])
GLKEY = r.get('license_key')
check('then the plugin gets the key and email', r.get('status') == 'ready' and GLKEY and r.get('email') == 'gl@example.test', r)
L = json.loads(php("echo wp_json_encode(cls_license(cls_find_license('%s')));" % GLKEY)) if GLKEY else {}
check('the license is free, kept by email only: no account is made', L.get('kind') == 'free' and L.get('plan') == 'free' and L.get('owner') == 0 and L.get('email') == 'gl@example.test' and php("echo get_user_by('email','gl@example.test') ? 'user' : 'none';") == 'none', L)
check('the key is emailed too, for the record', key_from_mail('gl@example.test') == GLKEY, '')
g = requests.post(link.split('?')[0], data=q)
check('the link works once', 'run out' in g.text, g.text[:300])
code, r = api('activate', license_key=GLKEY, email='gl@example.test', domain='getlicense-site.com', plugin='notebook')
check('the key activates on the site with the usual signed answer', r.get('status') == 'valid' and r.get('signature'), r)
code, r = claim(email='other-gl@example.test')
check('one free license per site: another email on the same site is refused', r.get('status') == 'site_has_license', r)
code, r = claim(email='other-gl@example.test', domain='localhost:8080')
check('local and test sites are not held to one free license', r.get('status') == 'pending', r)
code, r = claim()
q2 = dict(x.split('=', 1) for x in verify_link('gl@example.test').split('?', 1)[1].split('&'))
requests.post(link.split('?')[0], data=q2)
check('the same email again gets the same free license (no second one)', api('claim/status', claim=r.get('claim'), token=r.get('token'))[1].get('license_key') == GLKEY, '')
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
codes = [claim(email='rl%d@example.test' % i, domain='rl-site%d.com' % i)[1].get('status') for i in range(6)]
check('Get license keeps the sign-up limit: 5 an hour from one address', codes[:5] == ['pending'] * 5 and codes[5] == 'rate_limited', codes)
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")
code, r = claim(plan='paid', domain='buy-site.com')
check('without WooCommerce selling a plan, Buy answers no_checkout', r.get('status') in ('no_checkout',), r)
php("delete_transient('cls_claim_%s'); " % CL['claim'])
code, r = api('claim/status', claim=CL['claim'], token=CL['token'])
check('a claim that has run out says expired', r.get('status') == 'expired', r)

php("$p = get_option('cls_products'); $p['notebook']['free_until'] = '2020-12-31'; $p['notebook']['buy_url'] = 'https://store.example.com/buy-notebook/'; update_option('cls_products', $p);")
page = requests.get(SITE + '/free/').text
check('once free licenses end, the sign-up page links to the Buy page', 'no longer offered' in page and 'https://store.example.com/buy-notebook/' in page, '')
p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('settings show the Buy page, older-client product, proxy and GitHub token fields', 'buy_url' in p and 'name="legacy_product"' in p and 'name="ip_header"' in p and 'name="github_token"' in p, '')

# ---- 1.4.2: system reports ----
clear_limits()
FULL = {'level': 'full', 'wp': '6.8.3', 'php': '8.3.1', 'active': True, 'licensed': False,
        'env': {'server': 'nginx/1.25', 'db': '10.6.12-MariaDB', 'multisite': False, 'locale': 'en_US', 'php_memory': '256M', 'wp_memory': '40M',
                'theme': {'name': 'Child Theme', 'version': '1.0'}, 'parent_theme': {'name': 'Parent Theme', 'version': '2.1'},
                'plugins': {'acme/acme.php': '1.2.3', 'bad<b>/x.php': '<b>1</b>'}, 'admin_email': 'owner@example.test'}}
def report_of(domain):
    rows = json.loads(php("echo wp_json_encode(cls_reports(1, '%s'));" % domain) or '[]')
    return rows[0] if rows else None
api('update', license_key='', email='', domain='report-site.com', plugin='notebook', version='1.0.0', report=FULL)
rep = report_of('report-site.com')
check('reports: a keyless update call keeps the site\'s full system report', rep and rep['level'] == 'full' and rep['wp'] == '6.8.3' and rep['php'] == '8.3.1' and rep['env']['theme']['name'] == 'Child Theme' and rep['env']['parent_theme']['name'] == 'Parent Theme' and rep['products']['notebook']['version'] == '1.0.0' and rep['products']['notebook']['licensed'] is False, rep)
check('reports: values are cleaned and unknown fields dropped', rep and 'admin_email' not in rep['env'] and rep['env']['plugins'].get('acme/acme.php') == '1.2.3' and all('<' not in k and '<' not in v for k, v in rep['env']['plugins'].items()), rep)
api('update', license_key='', email='', domain='report-site.com', plugin='notebook', version='1.0.1', report=dict(FULL, level='minimum'))
rep = report_of('report-site.com')
check('reports: "Send only the minimum" keeps only the versions and the plugin\'s state, and replaces the full report', rep and rep['level'] == 'minimum' and not rep['env'] and rep['wp'] == '6.8.3' and rep['products']['notebook']['version'] == '1.0.1', rep)
api('update', license_key='', email='', domain='nope-report.com', plugin='not-a-product', version='1.0.0', report=FULL)
check('reports: nothing is kept for a product this store does not have', report_of('nope-report.com') is None, '')
api('update', license_key='', email='', domain='old-client.com', plugin='notebook', version='1.0.0')
check('reports: an older client without a report is still answered and keeps no report', report_of('old-client.com') is None, '')
code, r = api('update-many', domain='many-report.com', items=[{'plugin': 'notebook', 'version': '2.0.0', 'licensed': True}], report=dict(FULL, licensed=False))
rep = report_of('many-report.com')
check('reports: update-many keeps one report for the site, with each item\'s licensed state', code == 200 and rep and rep['env']['server'] == 'nginx/1.25' and rep['products']['notebook']['licensed'] is True and rep['products']['notebook']['version'] == '2.0.0', rep)
p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-sites').text
check('reports: Licenses > Sites lists sites with their setup', 'many-report.com' in p and 'Child Theme' in p and 'report-site.com' in p, '')
p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-sites&site=report-site.com').text
check('reports: a site\'s page says when it sent only the minimum', 'report-site.com' in p and 'Minimum only' in p and 'many-report.com' not in p, '')
p = admin.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-installs').text
check('reports: Installations links to the sites', 'page=cls-sites&#038;product=notebook' in p, '')

log = ROOT + '/site/wp-content/debug.log'
errs = [l for l in (open(log).read().splitlines() if os.path.exists(log) else []) if 'cielo-license-server' in l and re.search(r'PHP (Fatal|Parse|Warning|Notice|Deprecated)', l)]
check('no PHP errors, warnings or notices from the plugin', not errs, errs[:5])
ok = sum(1 for _, c in results if c)
print(f'{ok}/{len(results)} passed')
sys.exit(0 if ok == len(results) else 1)
