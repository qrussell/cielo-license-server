# Cielo License Server

A WordPress plugin for cielocloud.org that sells and checks license keys for Cielo Cloud's own plugins. GitLab `lab/cielo-license-server` is the main repository; its push mirror copies `main` and `v*` tags to GitHub `qrussell/cielo-license-server`, whose releases the plugin updates itself from (see [docs/RELEASING.md](docs/RELEASING.md)).

- **Free licenses by email**: `[cielo_license_signup product="slug"]` creates a subscriber account (with a choose-password email) and emails the key. One free license per person and product; open only between the product's "Free from" and "Free until" dates. An unticked box records news consent with its text and time.
- **Paid licenses from WooCommerce**: a paid order for the product's WooCommerce product id gives a license; a buyer whose license has ended keeps the same key (renewal); otherwise each order makes a new license. Works with WooCommerce order tables (HPOS).
- **One site at a time** (per product setting): a license is tied to its owner's email and to the domain it is activated on. Moving: deactivate in the client plugin, or free the old site under My licenses.
- **My licenses**: `[cielo_my_licenses]` shows a signed-in subscriber their keys, end dates and active sites, with **Free this site** and **Email it to me**.
- **Updates**: the client's `update` call gets the latest GitHub release version and a one-hour signed download link.
- **Ending support** (per product, "Support ends" in Settings): the date must be at least 365 days away when set or moved earlier. Saving it emails every license holder once (WP-Cron, 50 at a time), shows it on My licenses and in license emails, and sends `updates_end` + `notice` to client plugins. After that day licenses still verify but get no downloads.
- **Full access (allow list)**: Licenses > Settings lists domains that get a product in full without a license (works fully and can update, whatever the product's settings say): `domain` for every product, `domain slug` for one, `*.example.com` for a domain and every name under it.
- **The server's own license**: on Cielo Cloud's store (`licenses.cielocloud.org`, `cielocloud.org`) the server never needs one. Anywhere else the `cielo-license-server` product on cielocloud.org decides: with *Features without a license: Need a license*, a store without a valid license makes no new licenses (existing ones keep working) until one is added on its License page.
- **Local and test sites** (localhost, .local, .test, .example, IP addresses) never use up the one site.
- **Refunds and cancellations** take an order's licenses back. Guest buyers get an account. One license per unit bought.
- **Privacy**: WordPress's Export and Erase Personal Data cover licenses and news consent.
- **Active installations** (Licenses > Installations): sites active in the last 7 and 30 days per plugin, licensed or not (sites without a license are counted from the plugin's keyless check), by version and by the server address they called, so an old address can be retired once no site uses it.
- **Admin**: Licenses list (plugin, kind, updates, active sites), a license screen (email, plugin, kind, status, end date, sites at a time, free a site, email the key, last check per site, history), Licenses > Settings (products with Buy page, store name, My licenses page, news box text, product for older clients, visitor address behind a proxy, GitHub token).

**Documentation:**

- [docs/STANDARD.md](docs/STANDARD.md): the integration standard every product must follow (what to ship, gating features, behaviour in each state, outages, releases, disclosure, conformance checklist).
- [docs/GUIDE.md](docs/GUIDE.md): guide for plugin developers (set up a store, add products, give out licenses, add licensing to a plugin, releases, troubleshooting).
- [sdk/](sdk/README.md): the SDK for client plugins (two lines of code; handed out with the product's settings on Licenses > Integrate).
- [skills/cielo-license-integration/](skills/cielo-license-integration/SKILL.md): a Claude skill for integrating WordPress plugins and other software with a store (example names only; the website offers it as a zip, rebuilt with `bin/build-skill-zip.sh`).
- [examples/license-client/](examples/license-client/): a drop-in client class (License box + WordPress updates) to copy into a plugin.
- [docs/API.md](docs/API.md): the client API.
- [docs/DESIGN.md](docs/DESIGN.md): how it should work, with Quentin's decisions.
- [docs/index.html](docs/index.html): the product website for GitHub Pages (`docs/` on `main`), with screenshots in `docs/assets/`.

## Setting it up on cielocloud.org

**Licenses > Setup** in wp-admin walks through these steps with a done / to do mark on each, shows the public key with a Copy button, and has the backup buttons.

1. Install and activate the plugin (zip the `cielo-license-server` folder).
2. Licenses > Settings, one product row each. Professional Notebook (Quentin, 2026-12-17): early adopters who claim a free key during 2027 get lifetime updates; from 2028 a key is $59 with lifetime updates.

   | Slug | Name | GitHub repo | WooCommerce product id | Free from | Free until | Free updates end | Paid updates end | Sites | Buy page |
   | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
   | `professional-notebook` | Professional Notebook | `qrussell/professional-notebook` | (the $59 lifetime product, from 2028) | 2027-01-01 | 2027-12-31 | (blank = lifetime) | (blank = lifetime) | 1 | (the product page, from 2028) |
   | `cielo-product-fields` | Cielo Product Fields | | 123 (as in 1.0.2) | | | | `+1 year` | 1 | |

3. Settings > Plans: free 2027 Professional Notebook licenses include templates (Quentin, 2026-12-18). Add the row product `professional-notebook`, plan slug `free`, name Free (2027), term blank, includes `updates, templates`. Add rows for yearly, template-only or add-on plans as their WooCommerce products are made.
4. Check **License terms** in Settings. The default says lifetime updates last as long as the store offers them and that it may stop support or updates at its sole discretion, with at least one year's notice (Quentin, 2026-12-17); it appears on the sign-up form, product pages, receipts, license emails and My licenses.
5. Make a page **My licenses** with `[cielo_my_licenses]` and enter its address in Settings. Make a page with `[cielo_license_signup product="professional-notebook"]` at `https://cielocloud.org/professional-notebook/license/` (the link inside Professional Notebook).
6. Make sure the site sends email (Setup > Send a test email).
7. Point `licenses.cielocloud.org` at the same site (DNS and the web server's site aliases), enter `https://licenses.cielocloud.org/wp-json/cielo-licenses/v1/` as **License API address**, and press **Check the address** on the Setup page.
8. Copy the **public key** (Setup page, Copy button) into each client plugin before it ships licensing.
9. **Back up the signing key** (Setup > Download the signing key): the file holds a `define( 'CLS_SIGNING_SECRET', ... );` line to keep offline or to paste into wp-config.php. Without it, a restored or moved site makes a new key and every shipped client refuses its answers. **Download all licenses** saves every license, site and setting as JSON (no secret) for a separate backup; keep normal database backups too.
10. Under **Client plugins**: Product for older clients = Cielo Product Fields (set on upgrade); Visitor address from = `CF-Connecting-IP` if cielocloud.org is behind Cloudflare, else the connection; GitHub token optional. If behind Cloudflare, add the rate limiting rule described on the Setup page (a follow-up after install, Quentin 2026-12-17). The server contacts `api.cloudflare.com` weekly for Cloudflare's address list only while CF-Connecting-IP is chosen.
11. Test from a scratch site (sign up, activate, update), then release the client plugins.

Upgrading from 1.0.2 keeps every license: same post type and meta keys, and the old `verify` call still works for Cielo Product Fields. Licenses from 1.0.2 have no site limit; set "Sites at a time" on one to limit it.

## Tests

```bash
WC_ZIP=/path/woocommerce.zip tests/setup-site.sh   # throwaway WordPress on localhost:8098 (SQLite, php -S), needs php 8 + git; WC_ZIP optional
python3 tests/api_test.py    # 169 checks: Get license (confirm link, one free license per site), Setup page and backups, plans, signed answers, sign-up, API, one site, test sites, older clients, rate limits (Cloudflare, per key and site), My licenses, admin, privacy, PHP notices
python3 tests/woo_test.py    # 30 checks with WooCommerce: Buy a license from the plugin, plans (lifetime, yearly, templates), early renewal, one license per unit, guest accounts, renewals, refunds, receipts (skips without WooCommerce)
tests/client_test.sh         # 60 checks: the drop-in client in examples/ against the server (Get license, offers from the store, signatures, plans and includes, fallback address, package hash, offline notice, activate, copies, domain limit, revoked, deactivate)
python3 tests/extras_test.py # 30 checks: staging copies, moving a license, update-many, release requirements and notes, renewal reminders
tests/sdk_test.sh            # 38 checks: the SDK (two plugins, newest copy loaded, one update-many call, View details, staging and move from the License box, JSON from Licenses > Integrate, Plugins link, License page, uninstall) and the Integrate page and downloads (admin only)
```

Run each on a freshly built site. CI (`.gitlab-ci.yml`) runs all three on every merge request, with WooCommerce 10.4.2 from its GitHub release.

## Becoming a product later

Built so it can be sold to other plugin makers without a rewrite; see the plan doc linked from the merge request.

## License

Cielo License Server is free software, released under the GNU General Public License, version 2 or (at your option) any later version (GPL-2.0-or-later), the same license as WordPress. The full text is in [LICENSE](LICENSE).

The GPL covers the code, not the Cielo names and logos: a changed copy you share needs its own name and branding. See [TRADEMARKS.md](TRADEMARKS.md).
