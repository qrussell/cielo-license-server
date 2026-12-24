# Testing an integration

## Conformance test kit (WordPress plugins)

```bash
git clone --depth 1 https://github.com/qrussell/cielo-license-server.git /tmp/cielo
php /tmp/cielo/test-kit/check-files.php path/to/acme-widgets
php /tmp/cielo/test-kit/play-store.php --wp=/path/to/test-site --plugin=acme-widgets --test-site
```

The first checks the files; the second plays a pretend store through 53 license states and outages, trials, a closed store and a moved one, on a **test site** (it runs the plugin's `uninstall.php` at the end; `--keep-data` skips that). Write a `cielo-license-probes.php` that uses each premium feature the way the plugin does, or the kit only sees what the SDK answers. See `test-kit/README.md`.

## Conformance checklist (before every release)

- [ ] `cielo-license/` identical to the store's current SDK (diff against a fresh download from Licenses > Integrate). Non-WP: client follows every rule in other-software.md.
- [ ] `cielo-license.json` from Licenses > Integrate, committed; slug matches the store.
- [ ] `Update URI:` header; the two registration lines at top level of the main file; `cielo_license_uninstall()` in `uninstall.php`.
- [ ] No other code calls the license server, reads `<slug>_license`, or ships a second updater:
      `grep -rn --include=*.php --exclude-dir=cielo-license "cielo-licenses/v1\|get_option( 'acme_widgets_license'" .` finds nothing.
- [ ] Every premium feature asks the client where it is shown and where it runs; core features never gated; premium data stays readable/exportable/deletable.
- [ ] License box reachable by administrators only; no custom key form.
- [ ] **Check for updates** link shows under the plugin on the Plugins page (SDK 1.2.3 or later).
- [ ] No text in the product promises a number of sites or a multisite rule that the store decides.
- [ ] External services text current in `readme.txt`.
- [ ] Release zip's top folder is the plugin folder; tag matches `Version:`; zip is the first asset; pre-releases marked; `Requires at least` / `Requires PHP` / `Tested up to` current.
- [ ] WordPress.org build (if any) has no SDK, JSON, `Update URI:` or store text; Plugin Check 0 errors.
- [ ] Manual run on a local test site with a key issued by hand: Activate, Check now, an update shows and installs, Deactivate, delete the plugin frees the site.
- [ ] Without a license: product works fully, and Dashboard > Updates behaves as the store's *Sites without a license* says.

## Automated tests with a pretend server

Don't test against a production store. Build a pretend server that signs with its **own test key**, and inject that key and address only in tests:

- WordPress: an mu-plugin that answers `/wp-json/cielo-licenses/v1/*` on the test site (or intercepts with `pre_http_request`), with a test copy of `cielo-license.json` whose `client.servers` and `client.public_keys` point at the pretend server and its test key (the filter `<option>_servers` can also redirect the address). Never ship test keys in a release.
- Other software: a small HTTP server (Flask, Express, `php -S`) and a config/env override for addresses and keys in test builds.

`scripts/sign_test_answer.py` makes a key pair and signs answers in the exact v1/v2/v3 format:

```bash
python3 scripts/sign_test_answer.py keygen > test-key.json      # {"kid","public_key","secret_key"}
python3 scripts/sign_test_answer.py sign test-key.json update example.com acme-widgets \
  '{"status":"valid","expires":"lifetime","includes":"updates","new_version":"1.1.0","package":"github:acme/acme-widgets","offers":"free","unlicensed":"update","features":"full"}'
```

Make the pretend server switchable (a JSON file or query flag) between these cases, and assert the product's behaviour for each:

| Case | Expect |
| --- | --- |
| No license saved | Only keyless `update` calls (domain, product, version); answer `nothing` / `notify` / `update` followed; nothing saved as a license |
| `valid` with `updates` | Update offered; zip checksum checked; installs |
| Plan without `updates` | No package; product works |
| `github:` / `url:` pointer, `#betas` | Newest release (pre-release only with `#betas`); digest/sha256 mismatch refused |
| Unsigned / wrong key / tampered field / other site / `ts` > 24 h | Refused, treated as outage, fallback address tried |
| A web page with HTTP 200 instead of JSON (a host's bot check) | No answer: fallback tried, last answer kept |
| Primary down, fallback up | Fallback used |
| Signed refusal (`invalid`, `email_mismatch`, `expired`, `revoked`) | Shown; no fallback tried; product keeps working |
| Server down after a valid answer | Last answer kept; notice after 30 days; nothing switched off |
| Server down when an update starts (SDK 1.2.6) | It installs by the last signed answer (GitHub or another host); refused after a refusal or an end date |
| Release zip replaced under the same version (`held`) | No download; the user is told the store holds the version back |
| No `new_version`, or `update_note: stale` | The user is told that it could not be checked, and why; never "up to date" |
| `features: licensed` in `signature2` | Gated features need a valid license; core still works |
| `terms` with a trial running / over, `ended` `same` / `full` / `stop`, `free` features | On during the trial; after it as `ended` says; free features stay on |
| `terms.closing` announced / in effect, then an answer without it | Notice; the final state on the day, also with the server down; back to normal |
| `terms.plans` / none; `terms.account` with a paid license | Plans listed with price and Buy; none: no Buy button. *Manage my subscription* link |
| `terms.grace` with status `expired`, before and after those days | Premium features on, and the box names the last day; then as after the end |
| `terms.library` changes, then `catalog` and `fetch` | The list is asked for once; a file or list with another hash is refused; what is installed stays after the license ends |
| `terms.servers` with a second address, first one down | The second is asked; built-in addresses still tried last; an `http://` address ignored |
| `terms.successor`, same key / another key, before / after `at` | New address first from that day; its key trusted; the old key refused |
| `notice` / `updates_end` | Notice shown; no package after the date |
| `domain_limit` (+ `domain`) | The sites in use are named; the product works on as without a license |
| `replaced` | The user is told to enter the new key; nothing switched off |
| Zip differs from `package_sha256`, or nothing gives a checksum | Refused |
| `#signed` with a missing or wrong release signature | Refused |
| Network-activated on a multisite | `activate` from each subsite carries `network` = the main site; not network-activated: no `network` |
| **Check for updates** link (WordPress, SDK 1.2.3) | On the Plugins page; asks at once (`fresh`) and shows the result |
| Copy on another domain | Unlicensed (keyless) until activated; move/staging work |
| Deactivate / uninstall | `deactivate` sent; local state removed |
| Product turned off / deleted | One `event` call (`deactivated` / `removed`), without a key, only when the store has answered before; nothing waits for it |
| `site_blocked` | Says to contact the store; works as without a license |
| Non-admin user | Can't see the box or post its forms |
| What is sent | Only key, email, domain, product, version, `network` on a network-activated multisite, and the disclosed system report (inspect request bodies) |

## Gotchas in test environments

- Loopback calls on a single-process `php -S` deadlock; use `PHP_CLI_SERVER_WORKERS=4`.
- In CI where api.wordpress.org is reachable, WordPress's own update check runs during admin page loads and makes the keyless call: assert "only keyless calls", not "no calls".
- If api.wordpress.org is unreachable, WordPress never calls the update filter (`checked` is empty); call the client's check directly or fill `checked` from the plugin header.
- Test domains (`localhost`, `*.test`, private IP addresses, and by default `staging.*` and `dev.*`) never use a site slot; use a real-looking domain when testing `domain_limit`.

## Before a free plugin starts to cost money

Rehearse it on a quiet copy of the store (no cron, no email, test payments) with three sites that run the released plugin: one that used it before the change, one with a free license, and one that installs it afterwards. Point them at the copy with the filter `acme_widgets_license_servers` (the slug with `_` for `-`). With *New installs only*, the first two keep every feature; the third has premium features off until it has a paid license, on after buying, off again after a refund. Then undo the change once to see that the way back works. Steps and checklist: the guide, section 9, "Rehearse selling a free plugin".
