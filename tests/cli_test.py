"""Cielo License Server WP-CLI commands (wp cielo-license ...). Needs WP_CLI set to
wp-cli.phar. Run after setup-site.sh, like api_test.py."""
import csv, io, json, os, subprocess, sys

ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
WPCLI = os.environ.get('WP_CLI', '/tmp/wpcli/wp-cli.phar')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)
def wp(*args):
    r = subprocess.run(['php', WPCLI, '--path=%s/site' % ROOT, '--url=http://localhost:8098', '--allow-root', 'cielo-license'] + list(args), capture_output=True, text=True)
    return r.returncode, r.stdout.strip(), r.stderr.strip()
def php(code):
    open('/tmp/cls-cli.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-cli.php'], capture_output=True, text=True).stdout.strip()

# A clean start when run again on the same site.
php("foreach (get_posts(array('post_type' => 'cielo_license', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids')) as $id) { $e = get_post_meta($id, '_license_email', true); if (preg_match('/^(cli-|csv-cli@)/', $e) || 'CSV-CLI-0001-ABCD' === get_post_meta($id, '_license_key', true)) { wp_delete_post($id, true); } }")

code, out, err = wp('--help')
check('wp cielo-license lists its commands', code == 0 and all(c in out for c in ('find', 'create', 'update', 'revoke', 'new-key', 'export', 'import', 'stats', 'check-setup')), (code, out[:300], err[:300]))

code, out, err = wp('create', '--plugin=notebook', '--email=CLI-One@Example.com', '--expires=+1 year', '--max-sites=2', '--kind=paid', '--porcelain', '--user=admin')
lid = int(out) if out.isdigit() else 0
check('create --porcelain makes a license and prints its id', code == 0 and lid > 0, (code, out, err))
code, out, err = wp('create', '--plugin=nope', '--email=x@example.com')
check('create refuses an unknown plugin (exit 1)', code == 1 and 'plugin' in err, (code, err))
code, out, err = wp('get', str(lid), '--format=json')
lic = json.loads(out) if code == 0 else {}
check('get --format=json shows the license', lic.get('email') == 'cli-one@example.com' and lic.get('max_sites') == 2 and lic.get('kind') == 'paid', (code, out[:300], err))
key = lic.get('key', '')
code, out, err = wp('find', '--search=' + key, '--format=ids')
check('find --search by key', code == 0 and out == str(lid), (code, out, err))
code, out, err = wp('find', '--email=cli-one@example.com', '--format=count')
check('find --format=count', code == 0 and out == '1', (code, out, err))
code, out, err = wp('find', '--plugin=notebook', '--format=csv', '--fields=id,email,status')
rows = list(csv.DictReader(io.StringIO(out)))
check('find --format=csv with chosen fields', code == 0 and any(r['id'] == str(lid) and r['status'] == 'active' for r in rows), (code, out[:300], err))

code, out, err = wp('update', str(lid), '--expires=2031-05-06', '--max-sites=4', '--notes=From the CLI', '--user=admin')
lic = json.loads(wp('get', str(lid), '--format=json')[1])
check('update changes only the options given', code == 0 and lic['expires'] == '2031-05-06' and lic['max_sites'] == 4 and lic['notes'] == 'From the CLI' and lic['kind'] == 'paid', (code, err, lic))
code, out, err = wp('update', str(lid))
check('update with nothing to change is an error', code == 1, (code, err))
code, out, err = wp('update', str(lid), '--status=nope')
check('update refuses a bad status', code == 1 and 'status' in err, (code, err))
code, out, err = wp('update', '999999', '--status=active')
check('an unknown id is an error', code == 1, (code, err))

lid2 = int(wp('create', '--plugin=notebook', '--email=cli-two@example.com', '--porcelain')[1])
code, out, err = wp('revoke', str(lid), str(lid2), '--user=admin')
st = php("echo get_post_meta(%d, '_license_status', true) . ' ' . get_post_meta(%d, '_license_status', true);" % (lid, lid2))
check('revoke takes several ids', code == 0 and st == 'revoked revoked', (code, err, st))
code, out, err = wp('new-key', str(lid), '--user=admin')
new = php("echo get_post_meta(%d, '_license_key', true);" % lid)
check('new-key issues a new key and prints it', code == 0 and new != key and new in out, (code, out, err))
check('the old key is kept as replaced', key in php("echo implode(' ', array_keys(cls_old_keys(%d)));" % lid))
code, out, err = wp('send', str(lid))
check('send emails the key', code == 0 and 'Emailed' in out, (code, out, err))

a = json.loads(php("echo wp_json_encode(CLS_Audit::entries(array('license_id' => %d, 'limit' => 20)));" % lid))
uid = int(php("echo get_user_by('login','admin')->ID;"))
acts = [x['action'] for x in a]
check('CLI changes are audit-logged, under --user', all(x in acts for x in ('create', 'edit', 'new_key', 'send')) and any(x['user_id'] == uid for x in a), acts)

code, out, err = wp('stats', '--format=json')
s = json.loads(out) if code == 0 else {}
check('stats counts licenses per plugin and status', s.get('licenses', {}).get('notebook', {}).get('revoked', 0) >= 2, (code, out[:300], err))
code, out, err = wp('stats')
check('stats prints a table', code == 0 and 'notebook' in out and 'sites_30d' in out, (code, out, err))

# ---- Export and import ----
code, out, err = wp('export', '--file=/tmp/cls-cli-backup.json')
data = json.load(open('/tmp/cls-cli-backup.json')) if code == 0 else {}
check('export --file writes the licenses backup', code == 0 and any(l['meta'].get('_license_key') == new for l in data.get('licenses', [])) and data.get('checksum'), (code, err))
code, out, err = wp('export', '--format=csv')
check('export --format=csv prints CSV', code == 0 and out.splitlines()[0].startswith('key,') and new in out, (code, out[:200], err))
code, out, err = wp('export', '--format=xml')
check('export refuses other formats', code == 1)
php("wp_delete_post(%d, true);" % lid2)
code, out, err = wp('import', '/tmp/cls-cli-backup.json', '--dry-run')
check('import --dry-run shows what would happen and adds nothing', code == 0 and 'New: 1.' in out + err and 'Dry run' in out, (code, out, err))
check('the dry run added nothing', php("echo count(get_posts(array('post_type'=>'cielo_license','post_status'=>'any','meta_key'=>'_license_email','meta_value'=>'cli-two@example.com','fields'=>'ids')));") == '0')
code, out, err = wp('import', '/tmp/cls-cli-backup.json', '--user=admin')
check('import adds the missing license back', code == 0 and 'Added 1' in out and php("echo count(get_posts(array('post_type'=>'cielo_license','post_status'=>'any','meta_key'=>'_license_email','meta_value'=>'cli-two@example.com','fields'=>'ids')));") == '1', (code, out, err))
open('/tmp/cls-cli-bad.json', 'w').write(open('/tmp/cls-cli-backup.json').read().replace('cli-one@example.com', 'someone@example.com'))
code, out, err = wp('import', '/tmp/cls-cli-bad.json')
check('import refuses an edited backup', code == 1 and 'checksum' in err, (code, err))
open('/tmp/cls-cli.csv', 'w').write('License Key,Email,Product,Status\nCSV-CLI-0001-ABCD,csv-cli@example.com,unknown-thing,active\n')
code, out, err = wp('import', '/tmp/cls-cli.csv', '--plugin=notebook')
pl = php("$p = get_posts(array('post_type'=>'cielo_license','meta_key'=>'_license_key','meta_value'=>'CSV-CLI-0001-ABCD','fields'=>'ids')); echo $p ? get_post_meta($p[0], '_license_plugin', true) : 'none';")
check('import reads CSV from other plugins, with --plugin for unknown products', code == 0 and pl == 'notebook', (code, out, err, pl))

# ---- Setup check ----
code, out, err = wp('check-setup', '--format=json')
rows = json.loads(out) if out.startswith('[') else []
check('check-setup lists the Setup steps and the Site Health tests', len(rows) > 8 and any('GitHub' in r['check'] for r in rows) and any(r['result'] == 'done' for r in rows), (out[:300], err[:300]))
check('check-setup exits 1 while steps are left to do', code == (1 if any(r['result'] in ('to do', 'critical') for r in rows) else 0), (code, err))

for p in ('/tmp/cls-cli-backup.json', '/tmp/cls-cli-bad.json', '/tmp/cls-cli.csv'):
    os.path.exists(p) and os.remove(p)
passed = sum(1 for _, ok in results if ok)
print('%d/%d passed' % (passed, len(results)))
sys.exit(0 if passed == len(results) else 1)
