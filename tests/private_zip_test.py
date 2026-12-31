"""Updates from "This server" for a plugin in a private GitHub repo: the store asks GitHub, with its
token, for the address of the release zip, and only sends sites there that may have it. Betas too.
Run after setup-site.sh."""
import hashlib, os, re, shutil, subprocess, sys, requests
sys.argv = sys.argv[:1]
SITE = 'http://localhost:8098'; ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site'); API = SITE + '/wp-json/cielo-licenses/v1/'
HERE = os.path.dirname(os.path.abspath(__file__)); MU = ROOT + '/site/wp-content/mu-plugins/cls-fake-private-repo.php'
bad = 0
def check(name, cond, info=''):
    global bad
    bad += not cond; print('PASS' if cond else 'FAIL', name, '' if cond else info)
def php(code):
    open('/tmp/cls-pz.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    r = subprocess.run(['php', '/tmp/cls-pz.php'], capture_output=True, text=True); return (r.stdout + r.stderr).strip()
FORGET = "foreach (array('acme/secret','acme/secret#betas') as $w) { delete_transient('cls_release_' . md5($w)); delete_transient('cls_release_' . md5($w) . '_f'); %s } "
def forget(more=''): return php(FORGET % "delete_option('cls_last_release_' . md5($w));" + more)
def api(action, **b): return requests.post(API + action, json=dict({'plugin': 'secret', 'domain': 'pz-shop.com', 'version': '0.9.0'}, **b)).json()
def go(link): return requests.get(link, allow_redirects=False)
def sha(v): return hashlib.sha256(('zip ' + v).encode()).hexdigest()

shutil.copy(HERE + '/fake-private-repo.php', MU)
try:
    key = php("""update_option('cls_test_stable', '1.1.0'); update_option('cls_github_token', 'good_token'); delete_option('cls_test_token_leaked');
        $p = get_option('cls_products'); $p['secret'] = array('name' => 'Secret', 'repo' => 'acme/secret', 'updates_from' => 'server', 'unlicensed' => 'nothing', 'betas' => 'beta_sites', 'max_domains' => 1); update_option('cls_products', $p);
        echo cls_license(cls_create_license(array('email' => 'pz@example.org', 'plugin' => 'secret', 'type' => 'manual')))['key'];""")
    check('a license is made by hand', re.match(r'^CIELO-[A-Z0-9]{20}$', key), key)
    lic = dict(license_key=key, email='pz@example.org')
    check('it activates', api('activate', **lic).get('status') == 'valid')
    r = api('update', **lic); link = r.get('package', '')
    check('the licensed site hears about the release, with a link on this server and its checksum', r.get('new_version') == '1.1.0' and '/cielo-licenses/v1/download' in link and r.get('package_sha256') == sha('1.1.0'), r)
    d = go(link)
    check('the link leads to the address GitHub gives for the private file', d.status_code == 302 and d.headers.get('Location') == 'https://files.example.net/1.1.0.zip?sig=1', (d.status_code, d.headers.get('Location')))
    check('the token is in no answer', 'good_token' not in str(r) + d.text + str(d.headers))
    check('the zip was pinned from the private repo, without sending the token on', php("$r = get_option('cls_last_release_' . md5('acme/secret')); echo $r['pinned'], ',', get_option('cls_test_token_leaked') ? 'leaked' : 'safe';") == sha('1.1.0') + ',safe')
    r = api('update')
    check('a site without a license gets no link and no version', r.get('package') == '' and r.get('new_version') == '', r)
    r = api('update', **dict(lic, domain='pz-other.com'))
    check('nor does a site where the license is not active', r.get('package') == '', r)
    check('a changed link is refused', go(link.replace('pz-shop', 'pz-other')).status_code == 403 and go(link + '&b=1').status_code == 403)

    # Betas
    r = api('update', **dict(lic, version='1.0.0-beta.9')); beta = r.get('package', '')
    check('a site on a beta gets the final once it is newer', r.get('new_version') == '1.1.0', r)
    forget("delete_option('cls_test_stable');")
    r = api('update', **dict(lic, version='1.0.0-beta.9')); beta = r.get('package', '')
    check('with only betas out, a site on a beta gets the newest one, no draft', r.get('new_version') == '1.0.0-beta.10' and r.get('package_sha256') == sha('1.0.0-beta.10'), r)
    check('and its link leads to that zip', go(beta).headers.get('Location') == 'https://files.example.net/1.0.0-beta.10.zip?sig=1', go(beta).headers)
    check('the same link without the beta mark is refused', go(beta.replace('&b=1', '')).status_code == 403)
    r = api('update', **lic)
    check('a site not on a beta is told of no release', r.get('new_version') == '' and r.get('package') == '' and r.get('update_note') == 'no_release', r)
    forget("$p = get_option('cls_products'); $p['secret']['betas'] = 'off'; update_option('cls_products', $p);")
    check('Betas: No one', api('update', **dict(lic, version='1.0.0-beta.9')).get('new_version') == '')
    forget("$p = get_option('cls_products'); $p['secret']['betas'] = 'everyone'; update_option('cls_products', $p); update_option('cls_test_empty', 1);")
    r = api('update', **lic); check('an empty list is "no release"', r.get('update_note') == 'no_release', r)
    forget("delete_option('cls_test_empty');")
    check('Betas: Every site', api('update', **lic).get('new_version') == '1.0.0-beta.10')

    # A zip replaced on GitHub, seen first by only one kind of site
    for first, then in (('0.9.0', '1.1.0-beta.1'), ('1.1.0-beta.1', '0.9.0')):
        forget("delete_option('cls_test_swap'); delete_option('cls_swapped_releases'); update_option('cls_test_stable', '1.1.0'); $p = get_option('cls_products'); $p['secret']['betas'] = 'beta_sites'; update_option('cls_products', $p);")
        api('update', **dict(lic, version=first))
        php("update_option('cls_test_swap', 'all');")
        r = api('update', **dict(lic, version=then))
        check('a zip replaced after a site on %s saw it is held for a site on %s too' % (first, then), r.get('package') == '' and r.get('held') == 'zip_changed', r)
    forget("delete_option('cls_test_swap'); delete_option('cls_swapped_releases'); delete_option('cls_test_stable'); $p = get_option('cls_products'); $p['secret']['betas'] = 'everyone'; update_option('cls_products', $p);")

    # Replaced zip, no token, ended license
    php((FORGET % '') + "update_option('cls_test_swap', 1);")
    r = api('update', **lic); check('a zip that was replaced is held back', r.get('package') == '' and r.get('held') == 'zip_changed', r)
    forget("delete_option('cls_test_swap'); delete_option('cls_swapped_releases'); update_option('cls_test_stable', '1.1.0'); $p = get_option('cls_products'); $p['secret']['betas'] = 'beta_sites'; update_option('cls_products', $p);")
    link = api('update', **lic).get('package', '')
    php("update_option('cls_github_token', 'old_token');")
    check('with a token GitHub refuses, the link falls back to the public address', go(link).headers.get('Location', '').endswith('/v1.1.0/secret.zip'))
    php("update_option('cls_github_token', 'good_token'); update_post_meta(cls_find_license('%s'), '_license_status', 'revoked');" % key)
    revoked = php("echo cls_license(cls_find_license('%s'))['status'];" % key)
    check('a revoked license stops the link at once', revoked == 'revoked' and go(link).status_code == 403, (revoked, go(link).status_code))
finally:
    forget("foreach (array('cls_test_stable','cls_test_empty','cls_test_swap','cls_github_token','cls_test_token_leaked','cls_swapped_releases') as $o) delete_option($o); $p = get_option('cls_products'); unset($p['secret']); update_option('cls_products', $p); foreach (get_posts(array('post_type' => 'cielo_license', 'post_status' => 'any', 'numberposts' => -1)) as $l) { if ('secret' === cls_license($l->ID)['plugin']) wp_delete_post($l->ID, true); }")
    if os.path.exists(MU): os.remove(MU)
print('\n%d failed' % bad); sys.exit(1 if bad else 0)
