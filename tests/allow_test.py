"""Checks for the allow list (Licenses > Settings > Full access): listed sites get a product in full
without a license. Run after setup-site.sh (any order with the other suites)."""
import json, os, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-allow.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-allow.php'], capture_output=True, text=True).stdout.strip()

def keyless(domain, plugin='notebook'):
    r = requests.post(API + 'update', json=dict(plugin=plugin, domain=domain, version='1.0.0'))
    return r.json()

# A release (no network), and the product set to need a license, with nothing for sites without one.
php("""set_transient( 'cls_release_' . md5( 'acme/notebook' ), array( 'version' => '1.1.0', 'zip' => 'https://github.com/acme/notebook/releases/download/v1.1.0/notebook.zip', 'sha256' => str_repeat( 'a', 64 ) ), DAY_IN_SECONDS );""")
OLD = php("echo wp_json_encode( get_option( 'cls_products' ) );")
php("""$p = get_option( 'cls_products' ); $p['notebook']['features'] = 'licensed'; $p['notebook']['unlicensed'] = 'nothing'; update_option( 'cls_products', $p );""")

# ---- The text box ----
rows = json.loads(php(r"""echo wp_json_encode( cls_parse_allow_list( "partner.example.com\n# a note\n\nhttps://www.Staging.Example.com/path notebook\n*.agency.example\nnot a domain at all\nlocalhost\npartner.example.com" ) );"""))
check('allow list: domains cleaned (scheme, www, path, case), duplicates, notes and junk dropped',
      rows == [{'domain': 'partner.example.com', 'product': '*'}, {'domain': 'staging.example.com', 'product': 'notebook'}, {'domain': '*.agency.example', 'product': '*'}, {'domain': 'localhost', 'product': '*'}], rows)
php(r"""update_option( 'cls_allow_list', cls_parse_allow_list( "partner.example.com\nstaging.example.com notebook\n*.agency.example\nother.example.com some-other-plugin" ) );""")
check('allow list: shown back in the box as typed', php("echo cls_allow_list_text();").split('\n') == ['partner.example.com', 'staging.example.com notebook', '*.agency.example', 'other.example.com some-other-plugin'])

# ---- Answers ----
r = keyless('nobody.example.com')
check('a site not on the list: needs a license, no download', r.get('features') == 'licensed' and r.get('unlicensed') == 'nothing' and not r.get('package') and not r.get('new_version'), r)
r = keyless('partner.example.com')
check('a listed site (every product): works fully and can update without a license', r.get('features') == 'full' and r.get('unlicensed') == 'update' and r.get('new_version') == '1.1.0' and r.get('package'), r)
if r.get('package', '').startswith('http'):
    check('a listed site\'s download link works', requests.get(r['package'], allow_redirects=False).status_code == 302)
r = keyless('www.partner.example.com')
check('www. counts as the same site', r.get('features') == 'full', r)
r = keyless('staging.example.com')
check('a site listed for this product', r.get('features') == 'full' and r.get('package'), r)
r = keyless('other.example.com')
check('a site listed for another product only: not this one', r.get('features') == 'licensed' and not r.get('package'), r)
r = keyless('shop.agency.example')
check('*.agency.example covers names under it', r.get('features') == 'full', r)
r = keyless('agency.example')
check('*.agency.example covers agency.example too', r.get('features') == 'full', r)
r = keyless('evilagency.example')
check('*.agency.example does not cover evilagency.example', r.get('features') == 'licensed', r)
r = keyless('sub.partner.example.com')
check('a plain domain does not cover names under it', r.get('features') == 'licensed', r)

# ---- The settings page ----
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'rememberme': 'forever', 'wp-submit': 'Log In'}, allow_redirects=False)
page = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings shows the Full access box with the list', 'name="allow_list"' in page and '*.agency.example' in page and 'staging.example.com notebook' in page)

php("delete_option( 'cls_allow_list' ); update_option( 'cls_products', json_decode( '%s', true ) );" % OLD.replace("'", "\\'"))
r = keyless('partner.example.com')
check('list emptied: back to the product settings', r.get('features') != 'full' or json.loads(OLD)['notebook'].get('features', 'full') == 'full', r)

ok = sum(1 for _, c in results if c)
print('%d/%d passed' % (ok, len(results)))
sys.exit(0 if ok == len(results) else 1)
