# Cielo License Server

A WordPress plugin that gives out and checks license keys, and delivers updates, for the WordPress plugins you make. Built for and used by Cielo Cloud's own plugins. GitLab `lab/cielo-license-server` is the main repository; its push mirror copies `main` and `v*` tags to GitHub `qrussell/cielo-license-server`, whose releases the plugin updates itself from (see [docs/RELEASING.md](docs/RELEASING.md)).

- **Free licenses by email**: `[cielo_license_signup product="slug"]` emails a key to the address given; no account is made. One free license per email and product; open only between the product's "Free from" and "Free until" dates. An unticked box records news consent with its text and time.
- **Product pages**: one public page per product, written in `product-page.md` in its repo (or taken from `readme.txt`), with the free sign-up form or the plans and prices from the settings.
- **Paid licenses from WooCommerce**: a paid order for the product's WooCommerce product id gives a license; a buyer whose license has ended keeps the same key (renewal); otherwise each order makes a new license. Works with WooCommerce order tables (HPOS).
- **As many sites as you choose** (per product, plan or license; 1 by default, 0 for no limit): a license is tied to its owner's email and to the domain it is activated on. Moving: deactivate in the client plugin, or free the old site under My licenses.
- **My licenses**: `[cielo_my_licenses]` shows a signed-in subscriber their keys, end dates and active sites, with **Free this site** and **Email it to me**.
- **Updates**: the client's `update` call gets the newest version and where to download it, signed: a GitHub release (the default), another host's `latest.json`, or a one-hour link on this server for private zips. Zips are checked against a pinned SHA-256, and release signatures are optional.
- **Terms per product**: everything free, a license for updates, paid premium features, or a free trial; grace days, and what happens when a license ends. Sites follow within about 12 hours, without a plugin release.
- **Plans and prices**: several license types per plugin, each with its term, sites, contents and price. The server keeps the WooCommerce products in step, and the plugin's License box shows what is on sale.
- **Library**: templates, content and add-ons that only licensed sites can download.
- **Offline keys** for apps on computers without internet.
- **Several stores and a backup**: other WooCommerce sites can sell this server's licenses, and a backup server answers while this one is down.
- **Closing and moving**: retire a product, stop the server or move it, with 30 days' notice to every site.
- **For other systems**: WP-CLI, a management API and signed webhooks, with an audit log of what administrators changed.
- **Ending support** (per product, "Support ends" in Settings): the date must be at least 365 days away when set or moved earlier. Saving it emails every license holder once (WP-Cron, 50 at a time), shows it on My licenses and in license emails, and sends `updates_end` + `notice` to client plugins. After that day licenses still verify but get no downloads.
- **Full access (allow list)**: Licenses > Settings > Site rules lists domains that get a product in full without a license (works fully and can update, whatever the product's settings say): `domain` for every product, `domain slug` for one, `*.example.com` for a domain and every name under it.
- **The server's own license**: the server checks for its own updates with Cielo Cloud's store, which decides its terms: with *Features without a license: Need a license*, a store without a valid license makes no new licenses (existing ones keep working) until one is added on its License page.
- **Local, test and staging sites** (localhost, .local, .test, .example, private IP addresses, and an editable list of staging addresses) never use up any of a license's sites.
- **Refunds and cancellations** take an order's licenses back. Guest buyers get an account. One license per unit bought.
- **Privacy**: WordPress's Export and Erase Personal Data cover licenses and news consent.
- **Sites** (Licenses > Sites): every site that uses your products, with its WordPress, PHP and theme, filters, CSV, a page per site with its setup to copy, and blocking a site.
- **Active installations** (Licenses > Installations): sites active in the last 7 and 30 days per plugin, licensed or not (sites without a license are counted from the plugin's keyless check), by version and by the server address they called, so an old address can be retired once no site uses it.
- **Admin**: Licenses list (plugin, kind, updates, active sites), a license screen (email, plugin, kind, status, end date, sites at a time, free a site, email the key, last check per site, history), Licenses > Settings in tabs (Products, Plans, Store, Emails, Site rules, Client plugins, Webhooks, Advanced) with a *Find a setting* box, and Licenses > Setup (Checklist, Signing key, Backup and restore, Close or move).

**Documentation:**

- [docs/STANDARD.md](docs/STANDARD.md): the integration standard every product must follow (what to ship, gating features, behaviour in each state, outages, releases, disclosure, conformance checklist).
- [docs/GUIDE.md](docs/GUIDE.md): guide for plugin developers (set up a store, add products, give out licenses, add licensing to a plugin, releases, troubleshooting).
- [docs/APPS.md](docs/APPS.md): licensing an app that is not a WordPress plugin (web apps, PC, Mac and Linux apps), with a working client in Python, [examples/app-client/](examples/app-client/cielo_license.py).
- [sdk/](sdk/README.md): the SDK for client plugins (two lines of code; handed out with the product's settings on Licenses > Integrate).
- [skills/cielo-license-integration/](skills/cielo-license-integration/SKILL.md): a Claude skill that configures a store, builds new plugins with licensing, adds licensing to existing plugins and other software, and finds faults (example names only; the website offers it as a zip, rebuilt with `bin/build-skill-zip.sh`).
- [test-kit/](test-kit/README.md): the conformance test kit; checks a client plugin's files and plays a pretend store against it.
- [examples/license-client/](examples/license-client/): a drop-in client class (License box + WordPress updates) to copy into a plugin.
- [docs/API.md](docs/API.md): the client API.
- [docs/index.html](docs/index.html): the product website for GitHub Pages (`docs/` on `main`), with screenshots in `docs/assets/`, which the guide uses too.
- [bin/screenshots/](bin/screenshots/): makes a demo store and takes every screenshot again.

## Setting it up

**Licenses > Setup** in wp-admin walks through these steps with a done / to do mark on each, shows the public key with a Copy button, and has the backup buttons. The values below are examples: a store at `shop.example.com` with a plugin called Acme Widgets.

1. Install and activate the plugin (the release zip from GitHub, or zip the `cielo-license-server` folder).
2. Licenses > Settings, one product row per plugin (or paste the plugin's GitHub link under *Set up a product from GitHub*). For example, free keys during a launch window, then a paid yearly plan:

   | Slug | Name | GitHub repo | WooCommerce product id | Free from | Free until | Free updates end | Paid updates end | Sites | Buy page |
   | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
   | `acme-widgets` | Acme Widgets | `example/acme-widgets` | (your paid product) | 2030-01-01 | 2030-06-30 | (blank = lifetime) | `+1 year` | 1 | `https://shop.example.com/acme-widgets/` |

3. Settings > Plans: every product has a `free` and a `paid` plan with updates only. Add rows to change them or to sell more, for example plan slug `free`, term blank, includes `updates, templates`, or a `yearly` plan with its own WooCommerce product.
4. Check **License terms** in Settings > Store. The default says lifetime updates last as long as the store offers them and that it may stop support or updates at its sole discretion, with at least one year's notice; it appears on the sign-up form, product pages, receipts, license emails and My licenses.
5. Make a page **My licenses** with `[cielo_my_licenses]` and enter its address in Settings > Store. To offer free keys from your site too, make a page with `[cielo_license_signup product="acme-widgets"]`.
6. Make sure the site sends email (Setup > Checklist > *Send me a test email*).
7. Optional: give the API its own address, such as `licenses.example.com` pointed at the same site, enter `https://licenses.example.com/wp-json/cielo-licenses/v1/` as **License API address**, and press **Check the address** on the Setup page.
8. Copy the **public key** (Setup > Signing key, Copy button) into each client plugin before it ships licensing, or download the product's `cielo-license.json` from Licenses > Integrate, which already holds it.
9. **Back up the signing key** (Setup > Signing key > *Download the signing key backup*): the file holds a `define( 'CLS_SIGNING_SECRET', ... );` line to keep offline or to paste into wp-config.php. Without it, a restored or moved site makes a new key and every shipped client refuses its answers. Then paste that line into wp-config.php and press **Remove the copy in the database** on that tab, so database backups and leaks no longer carry the key. **Download a backup of all licenses** saves every license, site and setting as JSON with a checksum (no secret) for a separate backup, and **Restore licenses** reads it back (dry run first; licenses already there are never changed); keep normal database backups too.
10. Under **Settings > Client plugins**: Product for older clients (1.0.x clients that send no product). Under **Settings > Advanced**: Visitor address from = `CF-Connecting-IP` if the store is behind Cloudflare, else the connection; The *GitHub token* (Client plugins) is needed only for private repos and raises GitHub's lookup limit. If behind Cloudflare, add the rate limiting rule described there. The server contacts `api.cloudflare.com` weekly for Cloudflare's address list only while CF-Connecting-IP is chosen.
11. Test from a scratch site (sign up, activate, update), then release the client plugins.

Upgrading from 1.0.2 keeps every license: same post type and meta keys, and the old `verify` call still works for 1.0.x clients. Licenses from 1.0.2 have no site limit; set "Sites at a time" on one to limit it.

## Tests

```bash
WC_ZIP=/path/woocommerce.zip tests/setup-site.sh   # throwaway WordPress on localhost:8098 (SQLite, php -S), needs php 8 + git; WC_ZIP optional
python3 tests/security_test.py # security checks: rate limits (fixed windows, many sites behind one address, key guessing), who can see and change licenses (every role, store actions with valid nonces), the signing key kept out of the database
python3 tests/api_test.py    # 169 checks: Get license (confirm link, one free license per site), Setup page and backups, plans, signed answers, sign-up, API, one site, test sites, older clients, rate limits (Cloudflare, per key and site), My licenses, admin, privacy, PHP notices
python3 tests/woo_test.py    # 30 checks with WooCommerce: Buy a license from the plugin, plans (lifetime, yearly, templates), early renewal, one license per unit, guest accounts, renewals, refunds, receipts (skips without WooCommerce)
tests/client_test.sh         # 60 checks: the drop-in client in examples/ against the server (Get license, offers from the store, signatures, plans and includes, fallback address, package hash, offline notice, activate, copies, domain limit, revoked, deactivate)
python3 tests/app_client_test.py # 54 checks: the example client for apps against the server (machines as sites, features, trials, outages, forged answers, offline keys, updates through release.json)
python3 tests/same_site_test.py # 9 checks: plugins on the same site as the license server check, activate and update without the site calling itself, also in maintenance mode
python3 tests/extras_test.py # 30 checks: staging copies, moving a license, update-many, release requirements and notes, renewal reminders
python3 tests/product_terms_test.py # 38 checks: license types, free trials, after the end, terms for new installs only or from a later day
python3 tests/closing_test.py # 33 checks: closing a product or the store, moving to another server, products in a restored backup
python3 tests/portal_test.py # 21 checks: signing in to My licenses with an emailed link, plans and prices on sale
python3 tests/switch_test.py # 43 checks with WooCommerce: changing plans, credit, renewals, refund requests, grace days
python3 tests/library_test.py # 41 checks: the library (adding, private files, catalog, fetch and signed links), add-on products
python3 tests/nodes_test.py # 75 checks with WooCommerce: a shop on a second site and a backup on a third (joining, sales, refunds, waiting orders, signed requests, passing calls on, the copy, taking over)
python3 tests/sites_test.py # 40 checks: the Sites list, filters and CSV, a site's page, blocking, plugins turned off or removed
tests/conformance_test.sh    # 25 checks: the conformance test kit against a plugin that follows the standard and copies that break it; no page waits for the store
tests/skill_test.sh          # 36 checks: the AI skill's tools: the starter plugin meets the standard, builds and obeys a pretend store; checking cielo-license.json
tests/sdk_test.sh            # 56 checks: the SDK (two plugins, newest copy loaded, one update-many call, View details, staging and move from the License box, JSON from Licenses > Integrate, Plugins link, License page, uninstall) and the Integrate page and downloads (admin only)
python3 tests/offline_test.py # 39 checks: offline keys (license screen, management API, WP-CLI), checked with the skill's Python and JavaScript scripts, limits, refusals
python3 tests/upgrade_test.py # 24 checks: updating a site from the last release and going back (makes its own site; CLS_TEST_DB for MySQL or MariaDB)
```

Run each on a freshly built site. CI (`.gitlab-ci.yml`) runs them all on every merge request, with WooCommerce 10.4.2 from its GitHub release, and the update test on MariaDB.

## Becoming a product later

Built so it can be sold to other plugin makers without a rewrite; see the plan doc linked from the merge request.

## License

Cielo License Server is free software, released under the GNU General Public License, version 2 or (at your option) any later version (GPL-2.0-or-later), the same license as WordPress. The full text is in [LICENSE](LICENSE).

The GPL covers the code, not the Cielo names and logos: a changed copy you share needs its own name and branding. See [TRADEMARKS.md](TRADEMARKS.md).
