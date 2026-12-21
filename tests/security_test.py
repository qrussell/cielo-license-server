"""Cielo License Server security checks: rate limits (more to come with each hardening step).
Run after setup-site.sh, like api_test.py."""
import os, re, subprocess, sys, time, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
API = SITE + '/wp-json/cielo-licenses/v1/'
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-sec.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-sec.php'], capture_output=True, text=True).stdout.strip()

def clear_limits():
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'\");")

def post(action, body):
    r = requests.post(API + action, json=body)
    try: return r.status_code, r.json()
    except Exception: return r.status_code, {}

# ---- Rate limits: fixed windows ----
clear_limits()
# Old behaviour: every hit restarted the window's timer, so hits at 0 s and 2 s of a
# 3-second window kept the count until 5 s, and a third hit at 4 s was refused.
first = php("echo cls_rate_limit('sec-window', 2, 3) ? 'y' : 'n';")
time.sleep(2)
second = php("echo cls_rate_limit('sec-window', 2, 3) ? 'y' : 'n';")
full = php("echo cls_rate_limit('sec-window', 2, 3) ? 'y' : 'n';")
time.sleep(2.2)
fresh = php("echo cls_rate_limit('sec-window', 2, 3) ? 'y' : 'n';")
check('a limit allows its hits, then refuses within the window', (first, second, full) == ('y', 'y', 'n'), (first, second, full))
check('a window ends on time even when hits kept coming, and counting starts again', fresh == 'y', fresh)
check('checking a limit does not count a hit', php("cls_rate_limit('sec-peek', 1, 60); echo (cls_rate_limited('sec-peek', 1) && cls_rate_limited('sec-peek', 1) && ! cls_rate_limited('sec-other', 1)) ? 'ok' : 'no';") == 'ok', '')
check('a limit saved by an older version reads as an empty window', php("set_transient('cls_rl_' . md5('sec-old'), 5, 60); echo cls_rate_limit('sec-old', 1, 60) ? 'ok' : 'no';") == 'ok', '')
check('the limits can be changed with the cls_rate_limits filter', php("add_filter('cls_rate_limits', function ($l) { $l['ip_known'] = 900; return $l; }); $l = cls_rate_limits(); echo $l['ip_known'] . ',' . $l['ip'];") == '900,120', '')

# ---- Rate limits: a managed host sends many sites from one address ----
clear_limits()
codes = [post('update', dict(domain='site%d.example.com' % i, plugin='notebook', version='1.0.0'))[0] for i in range(130)]
check('130 sites without a license on one address all get answers (was held off after 120)', all(c == 200 for c in codes), [c for c in codes if c != 200][:3])
clear_limits()
keys = php("$out = array(); for ($i = 0; $i < 3; $i++) { $id = cls_create_license(array('plugin' => 'notebook', 'email' => \"host$i@example.com\", 'max_domains' => 0)); $out[] = get_post_meta($id, '_license_key', true); } echo implode(',', $out);").split(',')
codes = []
for n, key in enumerate(keys):
    for i in range(45):
        codes.append(post('verify', dict(license_key=key, email='host%d@example.com' % n, domain='k%d-%d.example.com' % (n, i), plugin='notebook'))[0])
check('135 calls with known keys from one address all get answers', all(c == 200 for c in codes), [c for c in codes if c != 200][:3])
code, r = post('verify', dict(license_key=keys[0], email='host0@example.com', domain='k0-extra.example.com', plugin='notebook'))
check('one key is still held to its own limit (60 calls in 10 minutes)', 200 == code, (code, r))
for i in range(15):
    code, r = post('verify', dict(license_key=keys[0], email='host0@example.com', domain='k0-more%d.example.com' % i, plugin='notebook'))
check('after 60 calls the key waits', code == 429 and r.get('status') == 'rate_limited', (code, r))

# ---- Rate limits: guessing keys stays slow ----
clear_limits()
for i in range(30):
    post('verify', dict(license_key='CIELO-GUESS%02d' % i, email='x@example.test', domain='g.example.com', plugin='notebook'))
code, r = post('verify', dict(license_key=keys[1], email='host1@example.com', domain='k1-0.example.com', plugin='notebook'))
check('after 30 unknown keys, that address waits, even with a real key', code == 429 and r.get('status') == 'rate_limited', (code, r))
clear_limits()

ok = sum(1 for _, c in results if c)
print(f'{ok}/{len(results)} passed')
sys.exit(0 if ok == len(results) else 1)
