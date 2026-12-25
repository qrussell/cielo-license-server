"""Checks for product pages ([cielo_product_page], the Product page section of a product's card): made
from product-page.md or readme.txt in a pretend GitHub repo. Run after setup-site.sh with WC_ZIP."""
import base64, html, json, os, re, shutil, subprocess, sys, zlib, struct, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
HERE = os.path.dirname(os.path.abspath(__file__))
REPOS = '/tmp/cls-fake-repos'
MU = ROOT + '/site/wp-content/mu-plugins/cls-fake-repos.php'
UP = ROOT + '/site/wp-content/uploads/cls-product-pages/pagey'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else str(info)[:600])

def php(code):
    open('/tmp/cls-page.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    r = subprocess.run(['php', '/tmp/cls-page.php'], capture_output=True, text=True); return (r.stdout + r.stderr[-300:]).strip()

def png(w, h, shade):
    raw = b''.join(b'\0' + bytes([shade, 90, 160]) * w for _ in range(h))
    chunk = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')

def put(repo, path, body):
    f = '%s/%s/%s' % (REPOS, repo, path); os.makedirs(os.path.dirname(f), exist_ok=True)
    open(f, 'wb').write(body if isinstance(body, bytes) else body.encode())

def product(**fields):
    php("$p = get_option('cls_products'); $p['pagey'] = array_merge(isset($p['pagey']) ? $p['pagey'] : array(), json_decode(base64_decode('%s'), true)); update_option('cls_products', $p);" % base64.b64encode(json.dumps(fields).encode()).decode())

TEXT = '''---
tagline: "Pages for <b>everyone</b>, made simply"
icon: ./art/icon.png
website: https://pagey.example.com/
demo: javascript:alert(1)
---
# Pagey

Pagey makes **pages**. Read the [guide](https://pagey.example.com/guide?a=1&b=2), the [bad link](javascript:alert(2)) or the [file](docs/x.md).
<script>alert(3)</script> <img src=x onerror=alert(4)>

Never run: [cielo_my_licenses] and `[cielo_license_signup]`.

## Features

- **Fast**: it is `quick`
- **Small**: one file
  - and nested

## Compare

| Free | Paid |
| --- | --- |
| One | *Many* |

## Screenshots

![The first screen](art/one.png)

![A drawing](art/evil.svg)
![Not a picture](art/fake.png)
![Elsewhere](https://tracker.example.com/pixel.png)

## FAQ

### Is it free?

Yes, "for now".
'''

# ---- Set up ----
shutil.rmtree(REPOS, ignore_errors=True); shutil.rmtree(UP, ignore_errors=True)
shutil.copy(HERE + '/fake-repos.php', MU)
put('acme/pagey', 'art/icon.png', png(64, 64, 10)); put('acme/pagey', 'art/one.png', png(2400, 600, 20)); put('acme/pagey', 'art/unused.png', png(9, 9, 30))
put('acme/pagey', 'art/evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(5)</script></svg>'); put('acme/pagey', 'art/fake.png', '<?php echo "no"; ?>')
php("foreach (get_posts(array('post_type' => 'page', 'name' => 'pagey', 'post_status' => 'any')) as $x) wp_delete_post($x->ID, true); delete_option('cls_page_pagey'); delete_option('cls_fake_calls'); delete_option('cls_plans'); delete_option('cls_last_release_' . md5('acme/pagey'));")
product(name='Pagey', repo='acme/pagey', free_from='', free_until='', unlicensed='update', updates_from='github', buy_url='', features='full', trial_days=0, woo_product_id=0, price='')

s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
SETTINGS = SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings'
def card():
    p = s.get(SETTINGS).text; i = p.find('id="cls-page-pagey"'); return p[i:p.find('</fieldset>', i)]
def press(what, session=s):
    m = re.search(r'name="cls_page_nonce" value="(\w+)"', s.get(SETTINGS).text)
    r = session.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_product_page', 'cls_page_nonce': m.group(1) if m else '', 'cls_page': what + ':pagey'}, allow_redirects=False)
    return r
def page_id(): return php("echo CLS_Product_Page::get('pagey')['page'];")
def view(): return requests.get(SITE + '/pagey/').text
def body(t): i = t.find('cls-ui cls-product'); return t[i:t.find('</main>', i) if '</main>' in t[i:] else None]
def content(): return php("echo get_post(%s)->post_content;" % page_id())

# ---- No text yet ----
check('card: offers to make the page and a file to start with', 'value="make:pagey"' in card() and 'tagline: What Pagey does' in card(), card())
r = press('make')
check('no product-page.md and no readme.txt: says which file to add, and makes no page', r.status_code == 302 and r.headers['Location'].endswith('#cls-page-pagey') and 'acme/pagey has no product-page.md or readme.txt' in card() and page_id() == '0', card())
put('acme/pagey', 'product-page.md', TEXT)

# ---- Make ----
check('only administrators can make a page', press('make', requests.Session()).status_code in (302, 400, 403) and page_id() == '0', page_id())
press('make'); c = card()
check('make: a draft page with only the shortcode', php("echo get_post_status(%s);" % page_id()) == 'draft' and content() == '<!-- wp:shortcode -->\n[cielo_product_page product="pagey"]\n<!-- /wp:shortcode -->', content())
check('make: the tagline is the excerpt, as text', php("echo get_post(%s)->post_excerpt;" % page_id()).startswith('Pages for') , php("echo get_post(%s)->post_excerpt;" % page_id()))
check('card: says where the text came from and offers the next steps', 'product-page.md in github.com/acme/pagey' in c and 'value="read:pagey"' in c and 'value="here:pagey"' in c and 'Not published' in c, c)
check('card: names the pictures left out', all(x in c for x in ('art/evil.svg', 'art/fake.png', 'tracker.example.com')) and 'art/one.png' not in c, c)
check('a draft is not public', requests.get(SITE + '/pagey/').status_code == 404)
php("wp_update_post(array('ID' => %s, 'post_status' => 'publish'));" % page_id())

# ---- The page ----
t = body(view())
check('page: tagline, text, link and website', '<h2>Pages for &lt;b&gt;everyone&lt;/b&gt;, made simply</h2>' in t and '<strong>pages</strong>' in t and 'href="https://pagey.example.com/guide?a=1&#038;b=2"' in t and '>Website</a>' in t, t)
check('page: features, table, screenshots and questions', '<div class="cls-features"><ul>' in t and '<strong>Fast</strong>: it is <code>quick</code>' in t and '<td><em>Many</em></td>' in t and 'class="cls-shots"' in t and '<summary>Is it free?</summary>' in t, t)
check('page: nested list', re.search(r'<li><strong>Small</strong>: one file\s*<ul>\s*<li>and nested</li>', t), t)
check('untrusted text: no tag, script or script address gets through', '<script>alert' not in t and '<img src=x' not in t and 'javascript:' not in t and '&lt;script&gt;' in t, t)
check('untrusted text: shortcodes in it never run', '[cielo_my_licenses]' in html.unescape(t) and 'cls-account' not in t and 'cls-product-list' not in t, t)
imgs = re.findall(r'<img[^>]+src="([^"]+)"', t)
check('pictures: served by this site only, the SVG, the fake and the outside one left out', len(imgs) == 2 and all('/wp-content/uploads/cls-product-pages/pagey/' in x for x in imgs), imgs)
check('pictures: a wide one is made smaller', php("$p = CLS_Product_Page::get('pagey')['pictures']; echo $p['art/one.png']['width'];") == ('1800' if php("echo extension_loaded('gd') || extension_loaded('imagick') ? 1 : 0;") == '1' else '2400'))
check('pictures: only used ones are copied', len(os.listdir(UP)) == 2, os.listdir(UP))
check('the stylesheet is loaded on the page', 'cielo-license-server/assets/frontend.css' in view())

# ---- The license part follows the settings ----
check('nothing to give or sell: no form, no Buy', 'cls_signup' not in t and 'add-to-cart' not in t and 'cls-btn' not in t, t)
php("update_option('cls_last_release_' . md5('acme/pagey'), array('version' => '3.2.1', 'zip' => 'https://github.com/acme/pagey/releases/download/v3.2.1/pagey.zip', 'requires' => '6.2', 'requires_php' => '7.4', 'date' => '2026-12-01'), false);")
t = body(view())
check('download: newest version, what it needs and its zip', 'v3.2.1/pagey.zip' in t and 'Version 3.2.1' in t and 'WordPress 6.2 or newer' in t and '>Download</a>' in t, t)
product(unlicensed='notify'); t = body(view())
check('download: no zip when updates need a license', 'pagey.zip' not in t and 'Version 3.2.1' in t, t)
product(unlicensed='update', free_from='2020-01-01'); t = body(view())
check('free licenses open: the sign-up form, and a button to it', 'name="action" value="cls_signup"' in t and 'Get a free license</a>' in t and 'href="#cls-license-pagey"' in t, t)
m = re.search(r'name="cls_nonce" value="(\w+)"', t)
r = requests.post(SITE + '/wp-admin/admin-post.php', data={'action': 'cls_signup', 'product': 'pagey', 'cls_nonce': m.group(1), 'email': 'nope'}, headers={'Referer': SITE + '/pagey/'}, allow_redirects=False)
check('sign-up: comes back to the form on the page', r.headers.get('Location') == SITE + '/pagey/?cls_signup=email#cls-signup-pagey', r.headers.get('Location'))
product(free_from='2090-01-01'); check('free licenses later: says when', 'open on January 1, 2090' in body(view()), '')
product(free_from='', buy_url='https://shop.example.com/pagey/'); check('a Buy page elsewhere: a Buy button', 'href="https://shop.example.com/pagey/"' in body(view()), '')
product(buy_url=SITE + '/pagey/'); check('the page itself as Buy page: no button to itself', 'Buy a' not in body(view()), '')
product(buy_url='', features='licensed', trial_days=14); check('trial: named on the page', 'free for 14 days' in body(view()), '')
if php("echo CLS_Prices::woo() ? 1 : 0;") == '1':
    woo = php("$w = new WC_Product_Simple(); $w->set_name('Pagey yearly'); $w->set_regular_price('29'); $w->set_status('draft'); $w->save(); update_option('cls_plans', array('pagey' => array('yearly' => array('name' => 'Yearly <i>', 'woo_product_id' => $w->get_id(), 'price' => '29', 'term' => '+1 year', 'max_domains' => 3, 'includes' => array('updates', 'support'))))); echo $w->get_id();")
    check('a plan whose WooCommerce product is a draft is not on the page', 'add-to-cart' not in body(view()), '')
    php("$w = wc_get_product(%s); $w->set_status('publish'); $w->save();" % woo); t = body(view())
    check('a plan on sale: its price, sites and Buy link', 'Yearly &lt;i&gt;' in t and '$29.00 for 1 year' in t and '3 sites' in t and 'add-to-cart=%s' % woo in t and 'See plans and prices' in t, t)
    php("wp_delete_post(%s, true); delete_option('cls_plans');" % woo)
else:
    print('SKIP plans: no WooCommerce here')
product(features='full', trial_days=0, free_from='2020-01-01')

# ---- Changes in the repo ----
php("delete_option('cls_fake_calls'); CLS_Product_Page::refresh_all();")
calls = php("echo count(get_option('cls_fake_calls', array()));")
check('daily read: one question while nothing changed', calls == '1', calls)
put('acme/pagey', 'product-page.md', TEXT.replace('makes **pages**', 'makes **new words**').replace('![The first screen](art/one.png)', ''))
check('visitors never cause a read', 'new words' not in view())
php("CLS_Product_Page::refresh_all();"); t = body(view())
check('daily read: new text shows, and a picture no longer used is deleted', 'new words' in t and len(os.listdir(UP)) == 1, t)
php("update_option('cls_test_github_down', 1); CLS_Product_Page::refresh_all();")
check('GitHub down: the page keeps its text and the card says so', 'new words' in view() and 'The last read did not work' in card(), card())
php("delete_option('cls_test_github_down');"); press('read')
check('Read again now: works again', 'The last read did not work' not in card() and php("echo CLS_Product_Page::get('pagey')['error'];") == '', card())
put('acme/pagey', 'product-page.md', TEXT); press('read')

# ---- Edit here, and back ----
php("$p = get_post(%s); wp_update_post(wp_slash(array('ID' => $p->ID, 'post_content' => \"<!-- wp:paragraph -->\\n<p>My own words above.</p>\\n<!-- /wp:paragraph -->\\n\\n\" . $p->post_content)));" % page_id())
check('own text around the shortcode shows too', 'My own words above.' in view() and 'cls-features' in view())
press('here'); c = content()
check('Edit here: the text becomes blocks, own text stays, the license part stays live', c.startswith('<!-- wp:paragraph -->\n<p>My own words above.') and '<!-- wp:list-item -->' in c and '[cielo_product_page product="pagey" part="license"]' in c and '[cielo_product_page product="pagey"]' not in c, c)
check('Edit here: pictures are in the Media Library', 'cls-product-pages' not in c and re.search(r'<!-- wp:image \{"id":\d+', c), c)
check('Edit here: still nothing dangerous', '<script>' not in c and '[cielo_my_licenses]' not in c and 'javascript:' not in c, c)
t = view()
check('Edit here: page shows the text and the sign-up form, and runs no shortcode from the text', 'new words' not in t and 'value="cls_signup"' in t and 'cls-account' not in t, '')
put('acme/pagey', 'product-page.md', TEXT.replace('makes **pages**', 'makes **later words**')); php("CLS_Product_Page::refresh_all();")
check('Edit here: the repo no longer reaches the page', content() == c and 'later words' not in view())
press('follow')
check('Follow the repo again: its text is back, the edited one is a revision', 'later words' in view() and php("$n = 0; foreach (wp_get_post_revisions(%s) as $r) $n += false !== strpos($r->post_content, 'My own words above') && false !== strpos($r->post_content, 'part=') ? 1 : 0; echo $n ? 'yes' : 'no';" % page_id()) == 'yes', content())

# ---- readme.txt ----
os.remove(REPOS + '/acme/pagey/product-page.md')
for n in (2, 1): put('acme/pagey', '.wordpress-org/screenshot-%d.png' % n, png(30, 20, 40 + n))
put('acme/pagey', '.wordpress-org/icon-128x128.png', png(16, 16, 60))
put('acme/pagey', 'readme.txt', '''=== Pagey ===
Contributors: acme
Stable tag: 1.0

Short words about
Pagey.

== Description ==

Pagey from the readme.

= Features =

* **One** thing
* Another

== Installation ==

1. Never on the page.

== Screenshots ==

1. First picture
2. Second picture

== Frequently Asked Questions ==

= Why? =

Because. See https://pagey.example.com/why.

== Changelog ==

= 1.0 =
* Secret history
''')
press('read'); t = body(view())
check('readme.txt: short description, description, features and questions', '<h2>Short words about Pagey.</h2>' in t and 'Pagey from the readme.' in t and 'cls-features' in t and '<summary>Why?</summary>' in t and '<a href="https://pagey.example.com/why">https://pagey.example.com/why</a>.' in t, t)
check('readme.txt: pictures from .wordpress-org in order, with captions', t.find('First picture</figcaption>') > 0 and t.find('First picture</figcaption>') < t.find('Second picture</figcaption>') and 'cls-product-icon' in t, t)
check('readme.txt: no installation steps, header lines or changelog', not any(x in t for x in ('Never on the page', 'Contributors', 'Secret history')), t)

# ---- Private repo, trash, shortcode mistakes ----
put('acme/pagey', '.private', ''); press('read'); check('private repo without a token: says what to do', 'save a GitHub token' in html.unescape(card()), card())
php("wp_trash_post(%s);" % page_id()); check('page in the trash: a new one can be made', 'value="make:pagey"' in card(), card())
check('unknown product: visitors see nothing', php("echo '[' . do_shortcode('[cielo_product_page product=\"nope\"]') . ']';") == '[]')

# ---- The parser alone ----
def parse(text): return php("$p = CLS_Page_Text::parse(base64_decode('%s')); foreach ($p['sections'] as $x) echo CLS_Page_Text::html($x['blocks'], '__return_null');" % base64.b64encode(text if isinstance(text, bytes) else text.encode()).decode())
check('parser: crossing marks leave no tag open', parse('a **b [c** d](https://x.example/)').count('<strong>') == parse('a **b [c** d](https://x.example/)').count('</strong>'))
check('parser: a quote in an address cannot leave the attribute', 'onmouseover="' not in parse('[x](https://a.example/"onmouseover="alert(1)) https://b.example/"onmouseover="x"'), parse('[x](https://a.example/"onmouseover="alert(1)) https://b.example/"onmouseover="x"'))
check('parser: block comments cannot be smuggled in', '<!--' not in parse('x <!- -> <!-- wp:html --> <!<!-- -->-- wp:html -->'), parse('x <!<!-- -->-- wp:html -->'))
check('parser: broken bytes do not empty the page', 'after' in parse(b'be\xfffore after'), parse(b'be\xfffore after'))
check('parser: names_with_underscores and 2 * 3 * 4 stay as they are', parse('my_var_name 2 * 3 * 4') == '<p>my_var_name 2 * 3 * 4</p>', parse('my_var_name 2 * 3 * 4'))

# ---- Tidy up ----
php("wp_delete_post(%s, true); delete_option('cls_page_pagey'); delete_option('cls_fake_calls'); delete_option('cls_last_release_' . md5('acme/pagey')); $p = get_option('cls_products'); unset($p['pagey']); update_option('cls_products', $p);" % page_id())
os.remove(MU); shutil.rmtree(REPOS, ignore_errors=True); shutil.rmtree(UP, ignore_errors=True)
bad = [n for n, ok in results if not ok]
print('%d checks, %d failed' % (len(results), len(bad)))
sys.exit(1 if bad else 0)
