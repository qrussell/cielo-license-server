#!/usr/bin/env bash
# The AI skill's own tools (skills/cielo-license-integration): the starter plugin made by
# new_plugin.py must meet the integration standard, build, and obey a pretend store; and
# check_config.py must accept what the store hands out and name each mistake.
# Run after setup-site.sh. Exits non-zero on any FAIL.
set -uo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"; SKILL="$REPO/skills/cielo-license-integration"
ROOT="${SITE_ROOT:-/tmp/cls-site}"; P="$ROOT/site/wp-content/plugins/recipe-cards"; T=$(mktemp -d); PASS=0; FAIL=0
ok() { if [ "$2" = 0 ]; then echo "PASS $1"; PASS=$((PASS+1)); else echo "FAIL $1"; [ -n "${3:-}" ] && echo "$3"; FAIL=$((FAIL+1)); fi; }
wp() { SITE="$ROOT/site" php -r '$_SERVER["HTTP_HOST"]="localhost:8098"; $_SERVER["REQUEST_URI"]="/"; require getenv("SITE")."/wp-load.php"; require_once ABSPATH."wp-admin/includes/plugin.php"; '"$1"; }
new() { python3 "$SKILL/scripts/new_plugin.py" --slug recipe-cards --name "Recipe Cards" --store https://shop.example.com "$@" 2>&1; }
check() { python3 "$SKILL/scripts/check_config.py" "$@" 2>&1; }

OTHERS=$(wp 'echo base64_encode( serialize( get_option( "active_plugins" ) ) ); update_option( "active_plugins", array() );')
trap 'rm -rf "$P" "$T"; OTHERS="$OTHERS" wp '"'"'update_option( "active_plugins", unserialize( base64_decode( getenv( "OTHERS" ) ) ) );'"'"'' EXIT

# The two downloads from Licenses > Integrate, with the starter's own product settings.
"$REPO/bin/copy-sdk.sh" "$T/cielo-license"; ( cd "$T" && zip -qr sdk.zip cielo-license )
python3 - "$SKILL/assets/starter-plugin/cielo-license.json" "$T/config.json" <<'PY'
import base64, hashlib, json, sys
raw = bytes(range(32)); c = json.load(open(sys.argv[1])); c['slug'], c['name'] = 'recipe-cards', 'Recipe Cards'
c['client'].update(servers=['https://licenses.example.com/wp-json/cielo-licenses/v1/', 'https://shop.example.com/wp-json/cielo-licenses/v1/'],
    public_keys={hashlib.sha256(raw).hexdigest()[:16]: base64.b64encode(raw).decode()})
json.dump(c, open(sys.argv[2], 'w'), indent=2)
PY

rm -rf "$P"
OUT=$(new --out "$P" --sdk "$T/sdk.zip" --config "$T/config.json"); ok "new_plugin.py makes the plugin" $? "$OUT"
! grep -rniE "acme|shop\.example\.com/recipe-cards/recipe" "$P" --exclude-dir=cielo-license; ok "no example name is left in it" $?
for f in $(find "$P" -name '*.php'); do php -l "$f" > /dev/null || echo "$f"; done | grep . ; [ "${PIPESTATUS[1]}" = 1 ]; ok "every PHP file parses" $?
OUT=$(cd "$P" && ./build.sh 2>&1); [ $? = 1 ] && grep -q "External services" <<< "$OUT"; ok "build.sh refuses until the readme has the External services text" $? "$OUT"
sed -i 's/^REPLACE THIS.*/This plugin contacts licenses.example.com for licenses and updates and sends a system report./' "$P/readme.txt"
OUT=$(php "$REPO/test-kit/check-files.php" "$P"); ok "it meets the standard's file rules" $? "$OUT"
grep -q ' 0 warnings, 0 failed' <<< "$OUT"; ok "and without a warning" $? "$OUT"
OUT=$(cd "$P" && ./build.sh 2>&1); ok "build.sh builds the zip" $? "$OUT"
OUT=$(unzip -Z1 "$P/dist/recipe-cards.zip"); ! grep -qvE '^recipe-cards/' <<< "$OUT" && grep -q '^recipe-cards/recipe-cards.php$' <<< "$OUT" && grep -q '^recipe-cards/cielo-license/cielo-license.php$' <<< "$OUT"; ok "the zip has one top folder, the plugin's" $? "$OUT"
! grep -qE 'probes|build\.sh|/\.git|dist/' <<< "$OUT"; ok "and none of the tools" $? "$OUT"
OUT=$(cd "$P" && TAG=v9.9.9 ./build.sh 2>&1); [ $? = 1 ]; ok "a tag that differs from the version is refused" $? "$OUT"
rm -rf "$P/dist"
OUT=$(php "$REPO/test-kit/play-store.php" --wp="$ROOT/site" --plugin=recipe-cards --test-site 2>&1); [ $? = 0 ] && ! grep -q WARN <<< "$OUT"; ok "it obeys the pretend store in every state" $? "$(grep -v '^PASS' <<< "$OUT")"
OUT=$(new --out "$P"); [ $? != 0 ] && grep -q "not empty" <<< "$OUT"; ok "it never writes over a folder with files in it" $? "$OUT"
OUT=$(python3 "$SKILL/scripts/new_plugin.py" --slug "Bad Slug" --name x --store https://shop.example.com --out "$T/x" 2>&1); [ $? != 0 ]; ok "a bad slug is refused" $? "$OUT"

OUT=$(check "$T/config.json"); ok "check_config.py accepts a file from the store" $? "$OUT"
OUT=$(check "$REPO/examples/cielo-license.json" --store); ok "and one written for the store" $? "$OUT"
for f in "$SKILL"/references/*.md; do
	python3 - "$f" "$T" <<'PY'
import json, re, sys
for i, block in enumerate(re.findall(r'```json\n(\{.*?\n\})\n```', open(sys.argv[1]).read(), re.S)):
    try: data = json.loads(block)
    except ValueError: sys.exit(f'{sys.argv[1]}: example {i} is not valid JSON')
    if 'slug' in data and 'client' not in data or data.get('client', {}).get('servers') is None and 'slug' in data:
        json.dump(data, open(f'{sys.argv[2]}/example-{i}.json', 'w'))
PY
	ok "$(basename "$f"): its JSON examples are valid JSON" $?
	for e in "$T"/example-*.json; do [ -e "$e" ] || continue; OUT=$(check "$e" --store); ok "$(basename "$f"): the store takes $(basename "$e")" $? "$OUT"; rm "$e"; done
done
R="$T/repo"; mkdir -p "$R/.wordpress-org"
python3 - "$SKILL/references/product-page.md" "$R/product-page.md" <<'PY'
import re, sys
open(sys.argv[2], 'w').write(re.search(r'```markdown\n(.*?)\n```', open(sys.argv[1]).read(), re.S).group(1) + '\n')
PY
page() { python3 "$SKILL/scripts/check_page.py" "$R" 2>&1; }
OUT=$(page); [ $? = 1 ] && grep -q "not in the repo: .wordpress-org/screenshot-1.png" <<< "$OUT"; ok "check_page.py names pictures that are not there" $? "$OUT"
for f in icon-256x256 screenshot-1 screenshot-2; do printf '\x89PNG\r\n\x1a\n0000' > "$R/.wordpress-org/$f.png"; done
OUT=$(page); [ $? = 0 ] && ! grep -q NOTE <<< "$OUT"; ok "and accepts the example in product-page.md" $? "$OUT"
printf '\nNow $29. <b>Bold</b> [guide](docs/guide.md)\n' >> "$R/product-page.md"
OUT=$(page); [ $? = 1 ] && grep -q "HTML shows as text: <b>" <<< "$OUT" && grep -q 'link "guide"' <<< "$OUT" && grep -q "NOTE a price" <<< "$OUT"; ok "and names HTML, short links and prices" $? "$OUT"

# finds <what> <words in the message> <python that breaks c>
finds() {
	python3 -c "import json,sys; c=json.load(open(sys.argv[1])); $3; json.dump(c,open(sys.argv[2],'w'))" "$T/config.json" "$T/broken.json"
	OUT=$(check "$T/broken.json"); [ $? = 1 ] && grep -q "$2" <<< "$OUT" && [ "$(grep -c '^FIX' <<< "$OUT")" = 1 ]; ok "check_config.py finds $1" $? "$OUT"
}
finds "a misspelled choice" "unlicensed" "c['unlicensed']='yes'"
finds "an unknown field" "trail_days" "c['trail_days']=14"
finds "a trial with nothing to try" "trial_days has no effect" "c['trial_days']=14"
finds "a price with a currency sign" "not a price" "c['price']='\$49'"
finds "a bad term" "neither a date" "c['plans']={'yearly':{'name':'Yearly','term':'1 year'}}"
finds "a key under the wrong id" "not the one with that id" "k=c['client']['public_keys']; k['0'*16]=k.pop(list(k)[0])"
finds "a license key in the file" "Every customer can read" "c['usage_terms']='CIELO-'+'A'*20"
finds "a free feature that isn't premium" "not in client.premium_features" "c['free_features']=['other']"

echo; echo "$PASS passed, $FAIL failed"; [ "$FAIL" = 0 ]
