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
| Price | Paid price; the store keeps the WooCommerce product at it. Empty: set it in WooCommerce. |
| Sites | Sites one license can be active on at a time, with the same key (default 1; 0 = no limit). For new licenses; plans have their own number. |
| Multisite networks | *Count the network once* (default) or *Count each subsite*. Needs SDK 1.2.2 in the plugin. See "How sites are counted". |
| Support ends | Leave blank while supported. Must be at least 365 days ahead; emails every holder. |
| Buy page | Where to buy. |
| Updates from | *GitHub releases* (default), *Another host* (`latest.json` address), *This server* (one-hour signed links; private zips, optionally via the `cls_download_url` filter). |
| Sites without a license | *Can update* (default), *See new versions*, *Nothing*. |
| Features without a license | *Work fully* (default) or *Need a license* (products' gated features then need a valid license). |
| Betas | *Sites running a beta* (default), *Every site*, *No one*. |
| Release signatures | *Not required* (default) or *Required*. Turn on only when every release is signed and sites run a plugin version with the release key (SDK 1.2.0): older ones are then offered no updates. |

Changes reach every installed copy at its next check (about 12 hours) without a product release. *Sites* is the exception: it is for new licenses.

## How sites are counted

- **The limit** is set per plan (*Sites*), or on the product for its built-in free and paid plans. Change one license on its own screen (*Sites at a time*). Licenses made by hand get the number typed there. Existing licenses keep theirs when a plan changes.
- **At the limit** the next site gets `domain_limit`. The customer frees one in the plugin (**Deactivate on this site**) or on My licenses (**Free this site**), or uses **Move the license here**, which frees all the license's counted sites when it is full.
- **Free:** `localhost`, `*.localhost`, `*.local`, `*.test`, `*.example`, private and loopback IP addresses, and Licenses > Settings > **Test and staging sites**, one pattern per line (`*.host.com`, `name.*` or an exact address; default `*.wpengine.com`, `*.kinsta.cloud`, `*.pantheonsite.io`, `*.instawp.xyz`, `staging.*`, `dev.*`). A staging copy at any other address is free for 14 days, up to 3 at a time. Public IP addresses count.
- **Multisite networks**, per product:

| Choice | Counts | Suits |
| --- | --- | --- |
| *Count the network once* (default) | Subsites share one site, counted as the main site: its subdomains always, subsites with their own domain up to 10 per network (filter `cls_network_mapped_max`) | Free products; paid ones where a network is one customer's site |
| *Count each subsite* | Each subsite with its own address | Paid products priced by site: otherwise a 1-site license can cover a network of client sites |

  Sharing needs a network-activated plugin with SDK 1.2.2 or later; without it each subsite counts. Subdirectory subsites have one domain and are always one site. Changes apply to new activations. State the choice in the license terms and on the pricing page before selling.

## Plans (Licenses > Settings > Plans)

One row per plan: product slug, plan slug (`lifetime`, `yearly`, `templates`, …), name, WooCommerce product id, term (blank = lifetime, `+1 year`, `+1 month`, or a date), sites, includes (`updates`, `templates`, `addons`, `support`). Every product already has `free` and `paid` plans (updates only); add a row with that slug to change one. Subscriptions: a plan with a term sold as a WooCommerce Subscriptions product; each renewal extends the same key.

Example (illustrative):

| Product | Plan | Name | Woo id | Term | Sites | Includes |
| --- | --- | --- | --- | --- | --- | --- |
| `acme-widgets` | `lifetime` | Lifetime | 101 | | 1 | updates |
| `acme-widgets` | `yearly` | Yearly | 102 | +1 year | 1 | updates, support |
| `acme-widgets` | `agency` | Agency | 104 | +1 year | 0 (no limit) | updates, support |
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
  "signed": "off",
  "multisite": "network",
  "price": "",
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
- **Installations**: active sites per product in the last 7/30 days, with and without a license, by version and address called, a 90-day trend, and each site's last system report.
- **Change the signing key** (Setup): prepare the next key, release every product with both public keys, then switch.
- **Restore licenses** (Setup): from a backup or a CSV of another license plugin, with a dry run first.
- **Automation:** WP-CLI (`wp cielo-license …`), a management REST API (`cielo-licenses/v1/admin/…`, application password) and signed webhooks. For the store's own tools, never for products.
- **My licenses** (customer page): free a site, email the key, see notices.

## Day to day

| Situation | Action |
| --- | --- |
| Customer moves domain | Deactivate on the old site, activate on the new; or **Move the license here** in the product; or free the old site on My licenses / the license screen. |
| Lost key | *Email it to me* on My licenses. |
| Leaked or shared key | *Issue a new key* on the license screen. The old one answers `replaced` for 30 days; sites, plan and dates stay. |
| One more site for a customer | Raise *Sites at a time* on the license. |
| Changed email | Change *Owner email* on the license; the site re-activates with it. |
| Extend by hand | Change *Updates through* (blank = lifetime). |
| Chargeback / abuse | Status *Revoked*: the product keeps working, no updates. |
| Ending support | Set *Support ends* (≥ 365 days ahead). |
