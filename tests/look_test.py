"""Checks for the customer pages' colors (Licenses > Settings > Customer pages): match the site
(logo, then theme colors), presets, custom colors. Run after setup-site.sh (any order with the other suites)."""
import json, os, re, subprocess, sys, requests

SITE = 'http://localhost:8098'
ROOT = os.environ.get('SITE_ROOT', '/tmp/cls-site')
results = []
def check(name, cond, info=''):
    results.append((name, bool(cond))); print(('PASS' if cond else 'FAIL'), name, '' if cond else info)

def php(code):
    open('/tmp/cls-look.php', 'w').write("<?php $_SERVER['HTTP_HOST']='localhost:8098'; $_SERVER['REQUEST_URI']='/'; require '%s/site/wp-load.php'; %s" % (ROOT, code))
    return subprocess.run(['php', '/tmp/cls-look.php'], capture_output=True, text=True).stdout.strip()

def page_vars(path='/free/'):
    m = re.search(r'\.cls-ui\{(--cls-brand:[^}]*)\}', requests.get(SITE + path).text)
    return dict(x.split(':', 1) for x in m.group(1).strip(';').split(';')) if m else {}

php("delete_option('cls_look'); CLS_Theme::forget();")

# ---- Color math ----
check('hex: short and bare forms are cleaned', php("echo CLS_Theme::hex('#ABC') . ' ' . CLS_Theme::hex('112233') . ' ' . CLS_Theme::hex('red');") == '#aabbcc #112233', '')
check('white text on dark colors, dark text on light ones', php("echo CLS_Theme::ink('#1d64d8') . ' ' . CLS_Theme::ink('#ffee58');") == '#ffffff #1b1606', '')
check('grays and near white are not brand colors', php("echo CLS_Theme::score('#777777') . ' ' . CLS_Theme::score('#fbfaf3');") == '0 0', '')

# ---- Match this site: theme colors (Twenty Twenty-Five's palette, not WordPress's defaults) ----
d = json.loads(php("echo wp_json_encode(CLS_Theme::detect());"))
check('auto: takes the theme palette\'s strongest color and a different accent', d.get('brand') == '#503aa8' and d.get('accent') == '#ffee58' and 'theme' in d.get('source', ''), d)
v = page_vars()
check('the sign-up page prints the colors as --cls-* variables', v.get('--cls-brand') == '#503aa8' and v.get('--cls-brand-ink') == '#ffffff' and '--cls-brass' in v, v)

# ---- Match this site: the logo wins ----
if php("echo function_exists('imagecreatetruecolor') ? 1 : 0;") != '1':
    print('SKIP logo checks: PHP has no GD here (the plugin then uses the theme colors)')
else:
    logo = php(r"""$im = imagecreatetruecolor(120, 60); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagefilledrectangle($im, 0, 0, 79, 59, imagecolorallocate($im, 232, 93, 4)); imagefilledrectangle($im, 80, 0, 119, 59, imagecolorallocate($im, 3, 105, 161));
    $up = wp_upload_dir(); wp_mkdir_p($up['path']); $f = $up['path'] . '/cls-test-logo.png'; imagepng($im, $f);
    $id = wp_insert_attachment(array('post_mime_type' => 'image/png', 'post_title' => 'logo', 'post_status' => 'inherit'), $f);
    set_theme_mod('custom_logo', $id); echo $id;""")
    d = json.loads(php("echo wp_json_encode(CLS_Theme::detect());"))
    check('auto: a new logo is noticed and its main color leads, its second color is the accent', d.get('brand') == '#e85d04' and d.get('accent') == '#0369a1' and 'logo' in d.get('source', ''), d)
    v = page_vars('/my-licenses/')
    check('the logo\'s orange is darkened for white button text', v.get('--cls-brand-ink') == '#ffffff' and v.get('--cls-brand') != '#e85d04' and php("echo round(CLS_Theme::contrast('%s', '#ffffff'), 1) >= 3.6 ? 'ok' : 'no';" % v.get('--cls-brand', '#000')) == 'ok', v)
    php("remove_theme_mod('custom_logo'); wp_delete_attachment(%s, true);" % logo)
    check('auto: back to the theme colors once the logo is gone', json.loads(php("echo wp_json_encode(CLS_Theme::detect());")).get('brand') == '#503aa8', '')

# ---- Preset and custom ----
php("update_option('cls_look', CLS_Theme::clean(array('mode' => 'preset', 'preset' => 'ocean')));")
check('preset: Ocean', page_vars().get('--cls-brand') == '#1d64d8', page_vars())
php("update_option('cls_look', CLS_Theme::clean(array('mode' => 'custom', 'brand' => '#7c3aed', 'accent' => '#22d3ee')));")
v = page_vars()
check('custom: the store\'s own two colors', v.get('--cls-brand') == '#7c3aed' and v.get('--cls-brass') == '#22d3ee', v)
c = json.loads(php("echo wp_json_encode(CLS_Theme::clean(array('mode' => 'nope', 'preset' => 'nope', 'brand' => 'javascript:x', 'accent' => '#12345')));"))
check('settings: bad values fall back (mode auto, preset green, default colors)', c == {'mode': 'auto', 'preset': 'cielo', 'brand': '#0d8a74', 'accent': '#f2b632'}, c)

# ---- Admin and claim pages ----
s = requests.Session()
s.post(SITE + '/wp-login.php', data={'log': 'admin', 'pwd': 'admin-pass-123', 'wp-submit': 'Log In', 'testcookie': '1'}, cookies={'wordpress_test_cookie': 'WP Cookie check'})
p = s.get(SITE + '/wp-admin/edit.php?post_type=cielo_license&page=cls-settings').text
check('Settings has the Customer pages section with the three choices and a preview', 'id="cls-look"' in p and re.search(r'name="look\[mode\]" value="custom"\s+checked', p) is not None and 'Your licenses' in p, '')
r = requests.get(SITE + '/wp-json/cielo-licenses/v1/claim/verify?c=nope&t=nope')
check('the Get license pages use the same colors', ':root{--cls-brand:#7c3aed' in r.text, r.text[:200])

php("delete_option('cls_look'); CLS_Theme::forget();")
print('\n%d passed, %d failed' % (sum(1 for _, ok in results if ok), sum(1 for _, ok in results if not ok)))
sys.exit(0 if all(ok for _, ok in results) else 1)
