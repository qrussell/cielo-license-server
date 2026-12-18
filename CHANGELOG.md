# Changelog

## 1.1.0 (unreleased)

- **Fix:** the plugin no longer fails to load (`endfor` closing a `foreach` in the license screen).
- **New:** licenses carry the owner's email; new clients must send it. One site at a time per license (setting per product and per license), activate and deactivate calls, `verify` says `site_inactive` for other domains, the product is checked.
- **New:** free licenses by email (`[cielo_license_signup]`), subscriber accounts, My licenses page (`[cielo_my_licenses]`) with Free this site.
- **New:** update downloads: `update` returns the latest GitHub release and a signed one-hour link; `download` redirects to the zip.
- **New:** Licenses > Settings for products (WooCommerce product id, free window, end dates, site limit), store name, My licenses page, news box text.
- **Fix:** WooCommerce orders work with order tables (HPOS); a buyer renewing an ended license keeps the key; paid end date per product (lifetime allowed).
- **New:** license terms (setting, with a default that says the store may stop support or updates at its sole discretion with at least one year's notice) on the sign-up form, product pages, receipts, license emails and My licenses.
- **New:** "Support ends" date per product, at least a year ahead: license holders are emailed, My licenses and the API show it, downloads stop after it.
- **Security:** permission check when saving a license, rate limits on the API and sign-up, end dates count through the day.

## 1.0.2

Quentin's first version: license posts, `verify` endpoint, WooCommerce keys for product 123.
