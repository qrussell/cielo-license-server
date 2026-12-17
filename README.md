# Cielo License Server

A WordPress plugin for cielocloud.org that sells and checks license keys for Cielo Cloud's own plugins. **Private**: this project is not mirrored to GitHub.

- **Free licenses by email**: `[cielo_license_signup product="slug"]` creates a subscriber account (with a choose-password email) and emails the key. One free license per person and product; open only between the product's "Free from" and "Free until" dates. An unticked box records news consent with its text and time.
- **Paid licenses from WooCommerce**: a paid order for the product's WooCommerce product id gives a license; a buyer whose license has ended keeps the same key (renewal); otherwise each order makes a new license. Works with WooCommerce order tables (HPOS).
- **One site at a time** (per product setting): a license is tied to its owner's email and to the domain it is activated on. Moving: deactivate in the client plugin, or free the old site under My licenses.
- **My licenses**: `[cielo_my_licenses]` shows a signed-in subscriber their keys, end dates and active sites, with **Free this site** and **Email it to me**.
- **Updates**: the client's `update` call gets the latest GitHub release version and a one-hour signed download link.
- **Ending support** (per product, "Support ends" in Settings): the date must be at least 365 days away when set or moved earlier. Saving it emails every license holder once (WP-Cron, 50 at a time), shows it on My licenses and in license emails, and sends `updates_end` + `notice` to client plugins. After that day licenses still verify but get no downloads.
- **Admin**: Licenses list (plugin, kind, updates, active sites), a license screen (email, plugin, kind, status, end date, sites at a time, free a site, email the key), Licenses > Settings (products, store name, My licenses page, news box text).

API: [docs/API.md](docs/API.md). How it should work, decisions and open questions: [docs/DESIGN.md](docs/DESIGN.md).

## Setting it up on cielocloud.org

1. Install and activate the plugin (zip the `cielo-license-server` folder).
2. Licenses > Settings, one product row each. Professional Notebook (Quentin, 2026-12-17): early adopters who claim a free key during 2027 get lifetime updates; from 2028 a key is $59 with lifetime updates.

   | Slug | Name | GitHub repo | WooCommerce product id | Free from | Free until | Free updates end | Paid updates end | Sites |
   | --- | --- | --- | --- | --- | --- | --- | --- | --- |
   | `professional-notebook` | Professional Notebook | `qrussell/professional-notebook` | (the $59 lifetime product, from 2028) | 2027-01-01 | 2027-12-31 | (blank = lifetime) | (blank = lifetime) | 1 |
   | `cielo-product-fields` | Cielo Product Fields | | 123 (as in 1.0.2) | | | | `+1 year` | 1 |

3. Check **License terms** in Settings. The default says lifetime updates last as long as the store offers them and that it may stop support or updates at its sole discretion, with at least one year's notice (Quentin, 2026-12-17); it appears on the sign-up form, product pages, receipts, license emails and My licenses.
4. Make a page **My licenses** with `[cielo_my_licenses]` and enter its address in Settings. Make a page with `[cielo_license_signup product="professional-notebook"]` at `https://cielocloud.org/professional-notebook/license/` (the link inside Professional Notebook).
5. Make sure the site sends email (keys and password links go by email).

Upgrading from 1.0.2 keeps every license: same post type and meta keys, and the old `verify` call still works for Cielo Product Fields. Licenses from 1.0.2 have no site limit; set "Sites at a time" on one to limit it.

## Tests

```bash
tests/setup-site.sh          # throwaway WordPress on localhost:8098 (SQLite, php -S), needs php 8 + git
python3 tests/api_test.py    # 40 checks: sign-up, API, one site, older clients, My licenses, admin, PHP notices
```

## Becoming a product later

Built so it can be sold to other plugin makers without a rewrite; see the plan doc linked from the merge request.
