# Cielo License Server: how it should work

Written 2026-12-17 from Quentin's decisions in the Professional Notebook project. Version 1.1.0 (GitLab `lab/cielo-license-server` MR !1) does all of this unless marked **To decide** or **Later**.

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

Full reference: [docs/API.md](API.md). JSON POST to `https://cielocloud.org/wp-json/cielo-licenses/v1/<call>` with `license_key`, `email`, `domain`, `plugin` (the product slug) and `version`.

- `activate`, `deactivate`, `verify`, `update` (which returns a one-hour signed `download` link), and `download` (GET).
- Answers: `valid`, `site_inactive`, `domain_limit` (+ `domain`), `deactivated`, `not_active`, `invalid`, `email_mismatch`, `wrong_plugin`, `revoked`, `expired`, and `rate_limited` (HTTP 429).
- Domains are stored as the host only, lower case, without `www.`.
- **Older clients** (Cielo Product Fields 1.x: `verify` with key + domain, no email) keep working. Licenses made before 1.1.0 keep unlimited sites.

Client rules (as in Professional Notebook's `includes/license.php`):
- Send nothing while no license is saved.
- Verify at most every 12 hours, from WordPress's update check.
- Keep the last answer if the server can't be reached.
- Treat a copy of the site on another domain as unlicensed.
- Free the license on uninstall.
- List cielocloud.org under External services in the readme.

## 6. Admin (cielocloud.org wp-admin)

- **Licenses list:** plugin, kind (free, paid, or given by hand), updates, and active sites.
- **License screen:** read-only key, owner email (links the license to that account), plugin or all-access, kind, status (active, revoked, or expired), "Updates through" date (blank for lifetime), sites at a time (0 = no limit), free a site, and email the key to the owner. Only administrators can edit licenses.
- **Licenses > Settings:** one row per plugin with slug, name, GitHub repo, WooCommerce product id, Free from, Free until, Free updates end, Paid updates end, Sites, and Support ends. Also the store name, the My licenses page address, the news box text, and the license terms.

**Values for Professional Notebook:** slug `professional-notebook`, repo `qrussell/professional-notebook`, Free from `2027-01-01`, Free until `2027-12-31`, Free updates end blank (lifetime), Paid updates end blank (lifetime), Sites `1`, WooCommerce product id set once the $59 product exists.

## 7. Data and security

- Licenses are `cielo_license` posts. Meta: `_license_key`, `_license_email`, `_license_plugin`, `_license_kind`, `_license_status`, `_license_expires`, `_license_domains`, `_license_max_domains`. The owner is the post author.
- News consent is stored in user meta `cls_news_consent`.
- **Nothing about client sites' users or content is stored or sent.**
- Email and key must both match. API limit: 120 calls per 10 minutes per IP, plus a separate limit on unknown keys. Download links are HMAC-signed and expire after an hour.
- My licenses checks ownership on every action.
- Update cielocloud.org's privacy page to cover license accounts and news consent.

## 8. To decide (Quentin)

1. **How the server handles every licensed plugin.** Today it's one row per plugin plus an optional "all-access" license. Quentin said this is still to be decided: whether there should be bundles, one account-wide key, or different prices or site limits per plugin.
2. **WordPress.org:** recommended to stay off. A WordPress.org listing updates for free from WordPress.org, so the license can't gate those updates.
3. **Private zips:** release zips are public on GitHub, so today a license gates only one-click updates. To make them truly private, store the zips privately and serve them through the `cls_download_url` filter.

## 9. Later: becoming a product

- A drop-in client class other plugin makers can ship (based on Professional Notebook's `includes/license.php`).
- Private zip storage and uploads in wp-admin.
- Activation history and CSV export.
- Payment adapters besides WooCommerce (Easy Digital Downloads, Stripe payment links).
- A setup wizard, a readme and screenshots, and Plugin Check with 0 errors.
- Its own license and updates, served by itself.
- Keep the data format (`cielo_license`, `cls_` options) so a product release can upgrade existing sites.

## 10. Before going live

1. Review and merge MR !1, install it on cielocloud.org, and fill in Settings.
2. Make the Free license and My licenses pages, and check that the site sends email.
3. Run one WooCommerce test order (this wasn't tested in the cloud).
4. Then merge Professional Notebook MR !35 and release. A plugin with license checks but no live server would leave sites unable to update.
