# Setting up a product on the store

For the store owner (or an agent helping them) on a WordPress site running Cielo License Server. Menu: **Licenses**.

## Go-live basics (Licenses > Setup)

The Setup page lists the go-live steps with their status. The ones that matter to integrations:

- **License API address**: give the API its own subdomain (e.g. `licenses.example.com`) pointing at the store, so the store's main site can move without breaking installed copies. Products list it first and the store's own address as fallback.
- **Signing key**: shown with its key id and a Copy button. Back up the secret (the setup page can download it as a `wp-config.php` constant line). Losing it means every product needs a release with a new public key. Never commit the secret anywhere.
- **Behind Cloudflare or another proxy**: Licenses > Settings > *Visitor address from* (CF-Connecting-IP is trusted only from Cloudflare's addresses), so rate limits apply per visitor.
- **GitHub token** (optional): raises GitHub's API limit for release lookups; needed with read access for private repos.

## One product row per product (Licenses > Settings > Products)

Add it by hand, or paste the product repo's GitHub link into **Set up a product from GitHub > Fill in from GitHub** (reads the repo's `cielo-license.json`, fills the row and its plans without saving; check, then Save).

| Field | Notes |
| --- | --- |
| Slug | Lower case, digits, `-` or `_`. The product sends it as `plugin`. Never change it later (orphans licenses). |
| Name | Shown in emails, forms and My licenses. |
| GitHub repo | `owner/name` where releases are (can be a public releases repo for a private product). |
| WooCommerce product id | Sells this license; 0 = no paid licenses. |
| Free from / Free until | Free sign-up window (UTC dates). Blank *Free from* = no free licenses. |
| Free / Paid updates end | A date, a term like `+1 year`, or blank for lifetime. |
| Sites | Sites at a time per license (default 1; 0 = no limit). |
| Support ends | Leave blank while supported. Must be at least 365 days ahead; emails every holder. |
| Buy page | Where to buy. |
| Updates from | *GitHub releases* (default), *Another host* (`latest.json` address), *This server* (one-hour signed links; private zips, optionally via the `cls_download_url` filter). |
| Sites without a license | *Can update* (default), *See new versions*, *Nothing*. |
| Features without a license | *Work fully* (default) or *Need a license* (products' gated features then need a valid license). |
| License type | A shortcut that fills in the next fields: *License optional* (default), *License for updates*, *Free plugin, paid features*, *Free trial, then a license*. |
| Free trial (days), After a license or trial ends, Free premium features, Usage terms | Sent to every site in the signed terms (SDK 1.2.5). A change can also apply to new installs only, or from a later day. |
| Grace days after a license ends | Premium features stay on for this many days after a license ends (`terms.grace`). 0 by default. |
| Add-on of | For a paid add-on plugin: the slug of the free plugin it adds to. That plugin's License box lists it with price and Buy page (`terms.addons`). |
| Betas | *Sites running a beta* (default), *Every site*, *No one*. |

Changes reach every installed copy at its next check (about 12 hours) without a product release.

## Plans (Licenses > Settings > Plans)

One row per plan: product slug, plan slug (`lifetime`, `yearly`, `templates`, …), name, WooCommerce product id, term (blank = lifetime, `+1 year`, `+1 month`, or a date), sites, includes (`updates`, `templates`, `addons`, `support`). Every product already has `free` and `paid` plans (updates only); add a row with that slug to change one. Subscriptions: a plan with a term sold as a WooCommerce Subscriptions product; each renewal extends the same key.

Example (illustrative):

| Product | Plan | Name | Woo id | Term | Sites | Includes |
| --- | --- | --- | --- | --- | --- | --- |
| `acme-widgets` | `lifetime` | Lifetime | 101 | | 1 | updates |
| `acme-widgets` | `yearly` | Yearly | 102 | +1 year | 1 | updates, support |
| `acme-widgets` | `templates` | Templates pack | 103 | | 1 | templates |

## `cielo-license.json` in the product repo

Optional for the store, required for WordPress plugins (they read `slug`, `name`, `client`). Store-side fields:

```json
{
  "slug": "acme-widgets",
  "name": "Acme Widgets",
  "repo": "",
  "free_from": "",
  "free_until": "",
  "free_expires": "",
  "paid_expires": "",
  "sites": 1,
  "buy_url": "https://shop.example.com/acme-widgets/",
  "woo_product_id": 0,
  "updates_from": "github",
  "updates_url": "",
  "unlicensed": "update",
  "features": "full",
  "betas": "beta_sites",
  "plans": {
    "free": { "name": "Free", "includes": ["updates"] },
    "yearly": { "name": "Yearly", "term": "+1 year", "sites": 1, "includes": ["updates", "support"], "woo_product_id": 0 }
  },
  "client": { "servers": ["…"], "public_keys": { "…": "…" } }
}
```

Leave `woo_product_id` 0 (store-specific; fill it in on the form). Never put support-end dates, keys or secrets in it. Licenses > Integrate produces a file with `client` filled in.

## Other store settings worth knowing

- **Full access** (allow list): sites that get a product in full without a license (`partner.example.com`, `staging.example.com acme-widgets`, `*.agency.example`).
- **Renewal reminders**: emails 30 and 7 days before a dated license's updates end.
- **Sites**: every site using your products, with filters, CSV, and a page per site: licenses, setup (**Copy setup**), **Block this site**.
- **Installations**: active sites per product in the last 7/30 days, with and without a license, by version and address called.
- **My licenses** (customer page): free a site, email the key, see notices. Customers sign in with an emailed link or a password. Set its https address in Settings, so paid licenses show **Manage my subscription** in the License box.
- **Changing plans** (My licenses, needs WooCommerce; server 1.4.7): the customer keeps the key; unused days count toward the new plan, the rest stays as account credit (on the user's profile) and pays renewals. Plugins need no code: the next check brings the new plan.
- **Library** (Licenses > Library, server 1.4.7): templates and content (JSON, never PHP) and add-ons (plugin zips) for licenses whose plan includes them. Same ID with a higher version = an update. Files are private in `uploads/cls-library`; on nginx deny that folder or set `CLS_LIBRARY_DIR`.
- **Several stores** (Licenses > Nodes, server 1.4.7): other WooCommerce sites can sell this server's licenses, and a second site can be its backup. The plugin needs nothing for it: keys work the same wherever they were sold, and SDK 1.2.5 learns the backup's address from signed answers. Never add a shop's address or key to the plugin by hand.
- **Refunds**: customers can ask for one within 30 days of first buying the product; the store pays back in WooCommerce, newest order first, which turns the license off.
- **Plans on sale**: a plan shows in the License box with its price and a Buy button once its WooCommerce product is published (a draft is not on sale).

## Day to day

| Situation | Action |
| --- | --- |
| Customer moves domain | Deactivate on the old site, activate on the new; or **Move the license here** in the product; or free the old site on My licenses / the license screen. |
| Lost key | *Email it to me* on My licenses. |
| Changed email | Change *Owner email* on the license; the site re-activates with it. |
| Extend by hand | Change *Updates through* (blank = lifetime). |
| Chargeback / abuse | Status *Revoked*: the product keeps working, no updates. |
| Retiring a product, closing the store or moving it to another server | Licenses > Setup > *Close or move the store*, at least 30 days ahead. |
| Ending support | Set *Support ends* (≥ 365 days ahead). |
