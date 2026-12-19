# Cielo License Server: how it should work

Written 2026-12-17 from Quentin's decisions in the Professional Notebook project, updated the same day for 1.2.0 (MR !2) and the plan review (https://claude.ai/artifact/MAeoTvzG9E9Vz8n88cbz4Z). The server does all of this unless marked **Later**; client rules are for each client plugin.

## 1. Purpose

One WordPress plugin on **cielocloud.org** issues and checks license keys for all of Cielo Cloud's plugins. A license only controls **updates**: a plugin keeps working fully without one, and after a license ends.

It stays **private** (GitLab only, never on GitHub or WordPress.org) but is built so it can be sold to other plugin makers later (section 9).

## 2. License rules (Quentin)

| | Early adopters | Everyone after |
| --- | --- | --- |
| When | Sign-ups Jan 1 to Dec 31, 2027 | From Jan 1, 2028 |
| How | Email sign-up on cielocloud.org | WooCommerce purchase |
| Price | Free | $59 once |
| Updates | Lifetime | Lifetime |
| Sites | One at a time | One at a time |

- A license is tied to the **owner's email** and **one domain** at a time. A site proves it holds the license by sending email + key + its domain.
- **Moving a site:** deactivate in the plugin on the old site (or "Free this site" on My licenses if the old site is gone), then activate on the new site. Activating while another domain holds the license is refused, and the answer names that domain.
- **Owners are subscribers** on cielocloud.org and manage their licenses on the **My licenses** page.
- One free license per person and plugin: signing up again resends the same key.
- Each purchase makes a new license (a second site needs a second key). Renewing a license that has ended keeps its key.
- **Anyone can report issues** on each plugin's GitHub repo, with or without a license.

## 2a. License types: plans (Quentin, 2026-12-17)

Quentin wants several license types: lifetime, yearly, free, add-on access and template access. Each plugin has **plans** (Licenses > Settings > Plans): a WooCommerce product, a term (lifetime, `+1 year` or the like, or a date), sites at a time, and what it includes (`updates`, `templates`, `addons`). Every plugin has a `free` plan (its free sign-up) and a `paid` plan (its product row) by default, both updates only; a row with that slug changes them.

- A license records its plan; what it includes follows the plan (so changing a plan changes its licenses), unless the license screen gives it its own list. All-access licenses include everything.
- Buying a dated plan (such as yearly) again within 30 days of its end, or after any license for that plugin has ended, renews the same key from its end date. Otherwise each purchase makes a new license. Refunding a renewal puts the old end date back.
- An add-on that is its own plugin can still be its own product row with its own key.

## 3. Terms (Quentin)

"Lifetime updates" means updates for as long as cielocloud.org offers them for that plugin. **cielocloud.org may discontinue support or updates at its sole discretion, with at least one year's advance notice.** The plugin keeps working either way.

Shown on: the sign-up form, WooCommerce product pages, receipts and order emails, license emails, My licenses, and in each client plugin's License box and readme. The wording is a setting (Licenses > Settings > License terms). Not legal advice: have it checked before launch.

**Enforced by the server:** each plugin has a **Support ends** date in Settings.
- It can only be set, or moved earlier, **at least 365 days ahead**.
- Saving it emails every license holder for that plugin once (in batches of 50 through WP-Cron).
- The notice shows on My licenses and in license emails, and the API sends `updates_end` and `notice`, so client plugins show it in their License box.
- After that day licenses still verify, but no downloads are given.

## 4. Pages on cielocloud.org

| Page | Shortcode | Behaviour |
| --- | --- | --- |
| Free license | `[cielo_license_signup product="<slug>"]` | Email, optional name, unticked news box (consent saved with its text and time), hidden honeypot field, nonce, limits of 5 per hour per IP and 3 per day per email. Creates a subscriber account (with a "choose a password" email) if the email is new, then emails the key. Always answers "check your email", so it never reveals who has an account. Shows "opens on <date>" or "no longer offered" outside the free window. |
| My licenses | `[cielo_my_licenses]` | Signed-in subscribers see each key, its plugin, free or paid, updates, the active site, any end-of-support notice, and the terms. Buttons: **Free this site** and **Email it to me**. Signed out, it shows a sign-in form and a password-reset link. |
| WooCommerce product | none | The terms appear above Add to cart. A paid order gives a license, and the key appears on the receipt and in order emails. |

Each plugin's GitHub Pages site links to its sign-up page (Professional Notebook: https://professional-notebook.cielocloud.org/#license).

## 5. API for client plugins

Full reference: [API.md](API.md). JSON POST to `https://cielocloud.org/wp-json/cielo-licenses/v1/<call>` with `license_key`, `email`, `domain`, `plugin` (the product slug) and `version`.

- `activate`, `deactivate`, `verify`, `update` (which returns a one-hour signed `download` link), and `download` (GET).
- Answers: `valid`, `site_inactive`, `domain_limit` (+ `domain`), `deactivated`, `not_active`, `invalid`, `email_mismatch`, `wrong_plugin`, `revoked`, `expired`, and `rate_limited` (HTTP 429).
- Domains are stored as the host (and port) only, lower case, without `www.`.
- **Local and test sites** (`localhost`, `.localhost`, `.local`, `.test`, `.example`, IP addresses) never use up the one site (Quentin, 2026-12-17). Staging subdomains count.
- **Older clients** (Cielo Product Fields 1.x: `verify` with key + domain, no email) keep working. Licenses made before 1.1.0 keep unlimited sites. A call without `plugin` counts as Settings > Product for older clients (Cielo Product Fields), so other products' keys are refused.

Client rules (as in Professional Notebook's `includes/license.php`):
- Send nothing while no license is saved.
- Verify at most every 12 hours, from WordPress's update check.
- Keep the last good answer for 30 days if the server can't be reached, then show a notice; never switch features off.
- Call the License API address (constant or filter, with fallbacks) and check every answer's signature with the built-in public key.
- Treat a copy of the site on another domain as unlicensed.
- Free the license on uninstall.
- List cielocloud.org under External services in the readme.

## 6. Admin (cielocloud.org wp-admin)

- **Licenses list:** plugin, kind (free, paid, or given by hand), updates, and active sites.
- **License screen:** read-only key, owner email (links the license to that account), plugin or all-access, kind, status (active, revoked, or expired), "Updates through" date (blank for lifetime), sites at a time (0 = no limit), free a site, email the key to the owner, each site's last check (version and server address called), and a history of activations, freed sites, orders and refunds. Only administrators can edit licenses.
- **Licenses > Installations:** sites active in the last 7 and 30 days per plugin, by version and by the server address they called (Quentin, 2026-12-17). Local and test sites apart. Since 1.5.0 sites without a license are counted too, from the client's keyless `update` call (Quentin, 2026-12-19: licenses optional for the current releases, installs still monitored), and shown as their own line.
- **Licenses > Settings:** one row per plugin with slug, name, GitHub repo, WooCommerce product id, Free from, Free until, Free updates end, Paid updates end, Sites, Support ends and Buy page (linked once free licenses end). Also the store name, the My licenses page address, the news box text, the license terms, the product for older clients, where the visitor address comes from (CF-Connecting-IP, trusted only from Cloudflare's published addresses; or your own proxy's header from addresses you list), and an optional GitHub token. The page also explains an optional Cloudflare rate limiting rule, a follow-up after install.

**Values for Professional Notebook:** slug `professional-notebook`, repo `qrussell/professional-notebook`, Free from `2027-01-01`, Free until `2027-12-31`, Free updates end blank (lifetime), Paid updates end blank (lifetime), Sites `1`, WooCommerce product id set once the $59 product exists.

## 7. Data and security

- Licenses are `cielo_license` posts. Meta: `_license_key`, `_license_email`, `_license_plugin`, `_license_kind`, `_license_status`, `_license_expires`, `_license_domains`, `_license_max_domains`, `_license_seen` (per active site: last check, plugin, version, server address), `_license_log` (last 50 events). The owner is the post author.
- News consent is stored in user meta `cls_news_consent`.
- **Nothing about client sites' users or content is stored or sent.** No IP addresses are kept.
- Email and key must both match. API limits: 120 calls per 10 minutes per address, 60 per 10 minutes per site and per key, 30 unknown keys an hour per address. Download links are HMAC-signed and expire after an hour.
- WordPress's Export and Erase Personal Data cover licenses, sites, history and news consent.
- Paid orders: one license per unit; guest buyers get an account; a full refund or cancellation revokes new licenses and puts renewed ones back.
- My licenses checks ownership on every action.
- Update cielocloud.org's privacy page to cover license accounts and news consent.

## 8. Decided (Quentin, 2026-12-17)

1. **Every licensed plugin** is one row in Settings with its own free window, price, end dates and site limit. All-access licenses only by hand; no bundle yet (a bundle can be a WooCommerce product later without a data change).
2. **WordPress.org:** stay off for licensed plugins.
3. **Private zips:** not now; public GitHub release zips, the license gates one-click updates. Revisit later (the `cls_download_url` filter is ready).
4. Local and test sites don't use up the one site. CI runs lint and tests on every merge request.

5. **If the server's address changes** (plan decisions 6 to 10, accepted 2026-12-17): a dedicated address, `licenses.cielocloud.org` (setting: License API address); clients take the address from a constant or filter with fallback addresses; every answer is signed (Ed25519) and clients check it with a public key built in, plus the zip's SHA-256; clients keep the last good answer for 30 days offline and never switch features off; site moves as in section 2. The address and the public key must be in each client before it ships licensing. Client rules: [API.md](API.md).

## 8a. Planned: licensed templates and add-ons (Phase 6, approved 2026-12-18, not built)

Premium material lives on the server and downloads only to a licensed site, so a copy with the license code removed still lacks it. Plan: https://claude.ai/artifact/MAeoTvzG9E9Vz8n88cbz4Z (section "Licensed templates and add-ons").

- **Items** (Licenses > Library): product, kind (`template`: data such as JSON, never PHP; `addon`: a zip the plugin installs; `content`: presets that keep arriving), slug, version, title, needed plugin version, file; the server records SHA-256 and size.
- **Storage:** a private uploads folder with a deny-all rule, served by PHP after the license check; never on public GitHub releases.
- **API:** `catalog` and `fetch` (see [API.md](API.md), "Planned"), signed like every answer, with checksums.
- **After a license ends:** no new items or versions; installed items keep working (recommended, decision 12).
- Items are served only to licenses whose plan includes them (`templates` for templates and content, `addons` for add-ons).
- **Decided (Quentin, 2026-12-18):** free 2027 Professional Notebook licenses include templates (decision 14; plan row `free` with includes `updates, templates`).
- **To confirm (decisions 11, 12, 13, 15):** Professional Notebook's template packs first; installed items keep working; add-on code GPL, templates and content under the store's terms (have them checked); server-side generation later as its own decision.

## 9. Later: becoming a product

- A drop-in client class other plugin makers can ship (based on Professional Notebook's `includes/license.php`).
- Private zip storage and uploads in wp-admin.
- Activation history and CSV export.
- Payment adapters besides WooCommerce (Easy Digital Downloads, Stripe payment links).
- A setup wizard, a readme and screenshots, and Plugin Check with 0 errors.
- Its own license and updates, served by itself.
- Keep the data format (`cielo_license`, `cls_` options) so a product release can upgrade existing sites.

## 10. Before going live

1. Install on cielocloud.org and follow Licenses > Setup (also in the README).
2. Make the Free license and My licenses pages, and check that the site sends email.
3. Have the terms checked (not legal advice). Run one real WooCommerce test order before paid sales (WooCommerce flows are covered by `tests/woo_test.py`).
4. If behind Cloudflare, add the rate limiting rule from Settings.
5. Then merge Professional Notebook MR !35 and release. A plugin with license checks but no live server would leave sites unable to update.
