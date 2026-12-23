"""The example client for apps (examples/app-client/cielo_license.py) against the real server:
activation, machines as sites, features, trials, grace, outages, forged answers, closing, a move,
Get license, and updates through release.json. Run after setup-site.sh."""
import copy, hashlib, io, json, os, re, subprocess, sys, tempfile, time, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE + '/../examples/app-client')
import cielo_license as cl

ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
MAIL = ROOT + '/site/wp-content/mail.log'
API = 'http://localhost:8098/wp-json/cielo-licenses/v1/'
MU = ROOT + '/site/wp-content/mu-plugins/app-client-test.php'
TMP = tempfile.mkdtemp()
results = []

def check(name, cond, info=''):
    results.append(bool(cond)); print('PASS' if cond else 'FAIL', name, '' if cond else info)

def php(code):
    path = TMP + '/t.php'
    open(path, 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    r = subprocess.run(['php', path], capture_output=True, text=True)
    return r.stdout.strip() or r.stderr

def product(**changes):
    """Changes the product's settings on the store."""
    php("$p = get_option('cls_products'); $p['acme-notes'] = array_merge( isset($p['acme-notes']) ? $p['acme-notes'] : array(), json_decode('%s', true) ); update_option('cls_products', $p);" % json.dumps(changes))

def new_license(email, plan='', expires='', sites=1):
    return php("$id = cls_create_license(array('email'=>'%s','plugin'=>'acme-notes','kind'=>'manual','plan'=>'%s','expires'=>'%s','max_domains'=>%d)); echo cls_license($id)['key'];" % (email, plan, expires, sites))

def refused(call):
    try:
        call()
    except cl.LicenseError as e:
        return e.status
    return ''

# A release: release.json (the file the store pins) names each platform's file.
EXE = b'pretend installer ' * 1000
BASE = 'https://dl.example.com/acme-notes/'
MANIFEST = json.dumps({'product': 'acme-notes', 'version': '1.10.0', 'files': {
    'windows-x64': {'url': BASE + 'AcmeNotes-1.10.0.exe', 'sha256': hashlib.sha256(EXE).hexdigest()},
    'broken': {'url': BASE + 'AcmeNotes-1.10.0.exe', 'sha256': '0' * 64}}}).encode()
LATEST = json.dumps({'version': '1.10.0', 'package': BASE + 'release.json', 'sha256': hashlib.sha256(MANIFEST).hexdigest()}).encode()
WEB = {BASE + 'latest.json': LATEST, BASE + 'release.json': MANIFEST, BASE + 'AcmeNotes-1.10.0.exe': EXE}

open(MU, 'w').write("""<?php
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$files = array( '%slatest.json' => '%s', '%srelease.json' => '%s' );
	return isset( $files[ $url ] ) ? array( 'headers' => array(), 'body' => $files[ $url ], 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null ) : $pre;
}, 5, 3 );
add_filter( 'cls_include_types', function ( $types ) { return $types + array( 'team' => 'Team features' ); } );
""" % (BASE, LATEST.decode(), BASE, MANIFEST.decode()))

real, sent = urllib.request.urlopen, []
def web(request, timeout=None):
    if request.full_url in WEB:
        return io.BytesIO(WEB[request.full_url])
    if request.data:
        sent.append((request.full_url, json.loads(request.data)))
    return real(request, timeout=timeout)
urllib.request.urlopen = web

product(name='Acme Notes', repo='', updates_from='url', updates_url=BASE + 'latest.json', free_from=time.strftime('%Y-%m-%d', time.gmtime(time.time() - 86400)),
        free_until='', free_expires='', paid_expires='', woo_product_id=0, max_domains=1, unlicensed='notify', features='full')
php("$p = get_option('cls_plans', array()); $p['acme-notes'] = array('team'=>array('name'=>'Team','term'=>'','max_domains'=>2,'includes'=>array('updates','team'))); update_option('cls_plans', $p);")
CONFIG = TMP + '/cielo-license.json'
open(CONFIG, 'w').write(php("echo wp_json_encode(CLS_Integrate::config('acme-notes'));"))

def app(install, name=None, version='1.9.0'):
    return cl.License(CONFIG, version, '%s/%s.json' % (TMP, name or install), install)

try:
    # Without a license
    a = app('aaaa1111aaaa1111.device')
    check('a new installation works fully before it has heard from the store', a.standing() == 'new' and a.allowed('export-pdf'))
    first = a.check()
    check('without a key the check is keyless and signed', first and first['status'] == 'no_license' and sent[-1][1]['license_key'] == '' and set(sent[-1][1]) == {'license_key', 'email', 'domain', 'plugin', 'version'}, sent[-1])
    check('the store counts the installation', php("echo isset(cls_install_stats()['acme-notes']) ? 1 : 0;") == '1' or 'aaaa1111aaaa1111.device' in php("global $wpdb; echo implode(' ', $wpdb->get_col(\"SELECT domain FROM {$wpdb->prefix}cls_sites\"));"))
    n = len(sent)
    check('a second check within 12 hours asks nothing', a.check() is None and len(sent) == n)
    check('"See new versions": the version shows, without a download', a.screen()['new_version'] == '1.10.0' and refused(lambda: a.download_update('windows-x64', TMP)) == 'no_updates', a.screen())
    product(features='licensed'); a.check(force=True)
    check('the store turns premium features off without a new release of the app', a.standing() == 'unlicensed' and not a.allowed('export-pdf'))
    product(free_features='export-pdf'); a.check(force=True)
    check('a feature the store keeps free stays on', a.allowed('export-pdf') and not a.allowed('sync'), a.terms())
    product(free_features='', trial_days=14); a.check(force=True)
    check('a free trial turns everything on', a.standing() == 'trial' and a.allowed('sync'), a.terms())
    product(trial_days=0); a.check(force=True)

    # Activation; a machine is a site
    key = new_license('pat@example.com')
    check('another email is refused, and nothing is saved', refused(lambda: a.activate('eve@example.com', key)) == 'email_mismatch' and not a.state.get('key'))
    a.activate(' Pat@Example.com ', key)
    check('activated: features on, saved, readable by its owner only', a.is_active() and a.allowed('sync') and app('aaaa1111aaaa1111.device').is_active() and os.stat(a.path).st_mode & 0o77 == 0)
    b = app('bbbb2222bbbb2222.device')
    try:
        b.activate('pat@example.com', key); held = 'none'
    except cl.LicenseError as e:
        held = (e.status, e.answer.get('domain'))
    check('a second machine is over the limit, and the first is named', held == ('domain_limit', 'aaaa1111aaaa1111.device'), held)
    b.activate('pat@example.com', key, mode='move')
    a.check(force=True)
    check('moved: on there, off here, app still running', b.is_active() and not a.is_active() and a.state['status'] == 'site_inactive', a.state)
    copied = app('cccc3333cccc3333.device', name='bbbb2222bbbb2222.device')
    copied.check(force=True)
    check('a copy of the files on another machine is not licensed, and does not send the key', not copied.is_active() and sent[-1][1]['license_key'] == '', sent[-1])
    b = app('bbbb2222bbbb2222.device')

    # Plans with your own "includes"
    team = new_license('team@example.com', plan='team', sites=2)
    check('a plan without "team" does not include it', not b.includes('team'))
    b.activate('team@example.com', team)
    check('a signed "includes" of your own tells plans apart', b.includes('team') and b.includes('updates'), b.state)
    a.activate('pat@example.com', key)
    check('changing the license on a machine freed the old one', a.is_active())

    # Updates
    got = a.download_update('windows-x64', TMP)
    check('the update is downloaded and checked through release.json', got.endswith('AcmeNotes-1.10.0.exe') and open(got, 'rb').read() == EXE)
    check('a file that does not match release.json is refused and deleted', refused(lambda: a.download_update('broken', TMP)) == 'bad_checksum' and not [f for f in os.listdir(TMP) if f.endswith('.part')])
    WEB[BASE + 'release.json'] = MANIFEST.replace(b'windows', b'winevil')
    check('a release.json changed after the store pinned it is refused', refused(lambda: a.download_update('windows-x64', TMP)) == 'bad_checksum')
    WEB[BASE + 'release.json'] = MANIFEST
    check('nothing newer: no download', app('aaaa1111aaaa1111.device', version='1.10.0').download_update('windows-x64', TMP) is None)
    check('versions sort as numbers, betas before the release', cl.newer('1.10.0', '1.9.0') and cl.newer('1.3.0', '1.3.0-rc.1') and cl.newer('1.3.0-rc.1', '1.3.0-beta.2') and cl.newer('1.3.0-beta.10', '1.3.0-beta.9') and not cl.newer('1.2', '1.2.0'))

    # Outages and forgeries
    good, a.own_servers = a.own_servers, ['http://localhost:9/']
    check('store down: check gives nothing, the license stays', a.check(force=True) is None and a.is_active() and a.allowed('sync') and not a.screen()['unreachable_30_days'])
    a.state['failed'] = int(time.time()) - 31 * 86400
    check('after 30 days a notice, and still everything on', a.screen()['unreachable_30_days'] and a.allowed('sync'))
    a.own_servers = ['http://localhost:9/'] + good
    check('the next address is asked when the first is down', a.check(force=True)['status'] == 'valid' and a.state['failed'] == 0)
    keys, a.own_keys = a.own_keys, {k: 'A' * 43 + '=' for k in a.own_keys}
    check('an answer signed with another key counts as no answer', a.check(force=True) is None and a.is_active())
    a.own_keys = keys
    answer = a.call('update', key, 'pat@example.com')
    check('a changed field breaks the signature', a.signed('update', answer) and not a.signed('update', dict(answer, expires='2099-01-01')) and not a.signed('update', dict(answer, includes='updates,team')))
    check('so does another machine, call or an old date', not b.signed('update', answer) and not a.signed('verify', answer) and not a.signed('update', dict(answer, signature=dict(answer['signature'], ts=answer['signature']['ts'] - 90000))))
    check('changed terms are refused by the third signature', a.signed('update', answer, 3) and not a.signed('update', dict(answer, terms='{}'), 3))

    # The end of a license
    php("update_post_meta(cls_find_license('%s'), '_license_expires', '%s');" % (key, time.strftime('%Y-%m-%d', time.gmtime(time.time() - 2 * 86400))))
    a.check(force=True)
    check('an ended license: premium features off, said so', a.standing() == 'ended' and not a.allowed('sync') and a.state['status'] == 'expired', a.state)
    product(grace_days=7); a.check(force=True)
    check('grace days keep them on', a.standing() == 'grace' and a.allowed('sync') and a.screen()['grace_ends'] > time.time())
    product(grace_days=0, ended='full'); a.check(force=True)
    check('"Keep working fully" keeps them on', a.standing() == 'ended' and a.allowed('sync'))
    product(ended='same'); a.check(force=True)

    # Closing and moving, as the store's signed terms would say it
    terms = copy.deepcopy(a.state['terms'])
    a.state['terms'] = dict(terms, closing={'at': int(time.time()) - 5, 'state': 'usable', 'text': 'Bye'})
    check('closed as "usable": everything on for good', a.standing() == 'closed' and a.allowed('sync'))
    a.state['terms'] = dict(terms, closing={'at': int(time.time()) + 86400, 'state': 'unusable'})
    check('a closing that has not come changes nothing yet', a.standing() == 'ended' and a.screen()['closing'])
    a.state['terms'] = terms
    old = next(iter(keys)); now = int(time.time())
    a.keep_move({'url': 'https://new.example.com/v1', 'at': now + 100, 'keys': {'k2': 'x'}}, old)
    check('an announced move waits for its day', a.servers() == ['http://localhost:9/'] + good and a.key_for(old, now))
    a.state['moves'][0]['at'] = now - 100
    check('from its day the new address is first, and the replaced key no longer counts', a.servers()[0] == 'https://new.example.com/v1/' and not a.key_for(old, now) and a.key_for('k2', now) == 'x' and a.key_for(old, now - 200))
    a.state['moves'] = []

    # Get license
    d = app('dddd4444dddd4444.device')
    check('Get license asks for an email confirmation', d.claim('new@example.com') == '' and d.poll_claim() is False)
    mail = [m for m in map(json.loads, open(MAIL)) if 'new@example.com' in str(m['to'])][-1]['message']
    link = re.search(r'https?://\S*claim/verify\S*', mail).group(0)
    real(urllib.request.Request(link, data=b''), timeout=20).read()
    check('confirmed: the license turns itself on', d.poll_claim() is True and d.is_active(), d.state)

    # Offline keys, on a computer that never reaches the store
    def offline_key(license_key, site='', until=''):
        return php("$r = CLS_Offline::make(cls_find_license('%s'), '%s', '%s'); echo is_string($r) ? $r : wp_json_encode($r);" % (license_key, site, until))
    def day(n):
        return time.strftime('%Y-%m-%d', time.gmtime(time.time() + n * 86400))
    team2 = new_license('off@example.com', plan='team', expires=day(30))
    off = offline_key(team2, 'eeee5555eeee5555.device', day(10))
    e = app('eeee5555eeee5555.device')
    e.default_features, store, e.own_servers = 'licensed', e.own_servers, ['http://localhost:9/']
    e.activate('', off[:80] + '\r\n ' + off[80:] + '\n')
    check('an offline key turns the license on with no connection, line breaks and all', e.is_active() and e.includes('team') and e.allowed('sync') and e.screen()['offline_until'] == day(10), e.screen())
    e.check(force=True); e.state['failed'] = int(time.time()) - 40 * 86400
    check('never reaching the store changes nothing, and gives no notice', e.is_active() and not e.screen()['unreachable_30_days'])
    e.save(); again = app('eeee5555eeee5555.device')
    check('it is kept whole and checked again after a restart', again.is_active() and again.state['offline'] == off)
    again.state['offline'] = off[:-4] + 'AAAA'
    check('a changed key file does nothing', not again.is_active() and again.standing() in ('new', 'unreached'))
    f = app('ffff6666ffff6666.device')
    check('another computer, a changed key and another product are refused', [refused(lambda: f.activate('', k)) for k in (off, off[:-4] + 'AAAA')] == ['offline_wrong_computer', 'offline_invalid'] and (setattr(f, 'product', 'other') or refused(lambda: f.activate('', off))) == 'offline_wrong_plugin')
    clock = cl.time.time
    try:
        for days, want in ((9, ('valid', True)), (11, ('ended', False)), (-3, ('clock', False))):
            cl.time.time = lambda: clock() + days * 86400
            check('%+d days: %s' % (days, want[0]), (e.screen()['status'], e.is_active()) == want, e.screen())
            if want[0] == 'ended':
                check('its last day over: premium features off where the app says they need a license', e.standing() == 'ended' and not e.allowed('sync'))
    finally:
        cl.time.time = clock
    e.own_servers = store
    e.check(force=True)
    check('online again, the store confirms it and takes over', e.is_active() and not e.state['offline'] and e.state['key'] == team2 and not e.screen()['offline'], e.state)
    check('an offline key older than the store\'s last word is refused', refused(lambda: e.activate('', off)) == 'offline_replaced' or e.state['answered'][1] <= int(e.read_offline(off)[1]['issued']), e.state.get('answered'))
    g = app('9999aaaa9999aaaa.device')
    free = offline_key(new_license('any@example.com'))
    g.activate('', free)
    php("update_post_meta(cls_find_license('%s'), '_license_status', 'revoked');" % g.license()['key'])
    check('revoked, but offline it still works', g.is_active())
    g.check(force=True)
    check('revoked: once online the refusal wins, and pasting it again does not help', not g.is_active() and g.state['status'] == 'revoked' and (time.sleep(1.1) or g.check(force=True) or True) and refused(lambda: g.activate('', free)) == 'offline_replaced', g.state)

    # Leaving
    d.deactivate()
    check('deactivated: the key is gone here', not d.is_active() and 'key' not in d.state and d.standing() == 'unlicensed')
    b.uninstall()
    check('uninstalling frees the machine, tells the store and deletes the state', not os.path.exists(b.path) and sent[-1][0].endswith('/event') and sent[-1][1]['event'] == 'removed' and 'bbbb2222bbbb2222' not in php("echo wp_json_encode(cls_license(cls_find_license('%s')));" % team))
    try:
        app('my_pc.device'); bad = False
    except ValueError:
        bad = True
    check('an id the store would not accept is refused at once', bad and php("echo cls_normalize_domain('my_pc.device');") == '')
    m = cl.machine_id('acme-notes')
    check('the machine id is stable, and different per product', m == cl.machine_id('acme-notes') and (m == '' or m != cl.machine_id('other')))
finally:
    os.remove(MU)
    php("foreach (array('cls_products','cls_plans') as $o) { $p = get_option($o, array()); unset($p['acme-notes']); update_option($o, $p); }")

print('%d of %d passed' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
