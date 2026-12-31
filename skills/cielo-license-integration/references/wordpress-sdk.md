# WordPress plugins: the Cielo License SDK

Applies to WordPress plugins using the current SDK (1.2.7) with a store on Cielo License Server 1.4.x. Check the SDK's own `README.md` (inside `cielo-license/`) for anything newer.

## What the plugin ships

```
acme-widgets/
├─ acme-widgets.php          main file: Update URI header + two lines
├─ cielo-license.json        from the store's Licenses > Integrate page
├─ cielo-license/            the SDK folder, unchanged
│  ├─ cielo-license.php
│  ├─ class-cielo-license-sdk.php
│  ├─ class-cielo-license-client.php
│  └─ README.md
├─ uninstall.php             frees the license
└─ readme.txt                External services text; Requires at least, Requires PHP, Tested up to
```

**Why no renaming:** every plugin that ships `cielo-license/` registers its copy when it loads. On `plugins_loaded` (priority 1) the newest copy's code loads once and starts a client for every registered plugin. Two plugins can ship different SDK versions without clashing. An edited copy would change every other plugin on that site, so never edit it.

## `cielo-license.json`

Download it from Licenses > Integrate and keep it next to the main plugin file, committed at the same path in the repo (the store can also set the product up from the repo's copy). `scripts/check_config.py` checks it.

The plugin reads only:

| Field | Meaning |
| --- | --- |
| `slug` | Product slug on the store. Lower case, digits, `-`. Should equal the plugin folder. Never changes once released. |
| `name` | Product name as people see it. |
| `client.servers` | License API address first, then fallbacks. Don't hand-edit; download again. |
| `client.public_keys` | Key id => base64 Ed25519 public key. Written in, never fetched. |
| `client.get_url`, `client.free_button`, `client.buy_button`, `client.buy_plan` | Used only until the plugin hears from the store; then the store's signed offers decide. |
| `client.premium_features` | Keys of the features the plugin gates, such as `["export-pdf", "templates"]` (lower case, digits, `-`). Set on the store's product card. |
| `client.premium_off` | One sentence, shown in the License box while they are off. |
| `client.closed_off` | Only for a plugin with no free use: one sentence, what "the plugin has stopped" means. Such a plugin must ask `cielo_license_stopped()`. |
| `client.local_mode` | `full` (default) or `free`: local sites that never reached the store. |
| `client.license_page` | `false` when the plugin shows the License box on its own settings page. |

Everything else in the file (`plans`, `unlicensed`, `features`, `betas`, `updates_from`, `free_from`, …) is the **store's** product setup (see store-setup.md). The plugin ignores it. Never put license keys, support-end dates or secrets in it.

A `client` block looks like:

```json
"client": {
  "servers": [
    "https://licenses.example.com/wp-json/cielo-licenses/v1/",
    "https://shop.example.com/wp-json/cielo-licenses/v1/"
  ],
  "public_keys": { "3f9a0c1d2e4b5a69": "base64 public key" },
  "get_url": "https://shop.example.com/acme-widgets/license/",
  "free_button": true,
  "buy_button": false
}
```

The key id is the first 16 hex characters of the SHA-256 of the raw 32-byte public key.

Optional, added by hand: `"release_keys": {"<key id>": "<public key>"}` in `client`, the plugin's own release-signing key (SDK 1.2.0). The store doesn't know it, so put it back after downloading the file again.

## What the SDK version adds

The version is in `cielo-license/cielo-license.php`. A store setting that needs something from the plugin works only on sites running a release with that SDK.

| SDK | Adds |
| --- | --- |
| 1.1.0 | `update-many`, *View details*, moving a license and staging copies |
| 1.1.1 | Updates after a license ended, when sites without a license can update |
| 1.1.2 | Local mode (`client.local_mode`: `full` or `free`), system report with an opt-out |
| 1.2.0 | Pinned zips, release signatures |
| 1.2.1 | Says so when the store replaced the key |
| 1.2.2 | Sends the network's main site, for the store's *Multisite networks* setting |
| 1.2.3 | **Check for updates** link on the Plugins page |
| 1.2.4 | `cielo_license_allowed()`, `client.premium_features` and `client.premium_off`; checks run in the background and no page waits for the store |
| 1.2.5 | Signed product terms (trials, after a license ends, grace days, closing, moving, several server addresses), plans with prices, paid add-ons, the library, **Manage my subscription**; an `event` call when the plugin is turned off or deleted |
| 1.2.6 | An update the store allowed also installs while the store gives no answer (up to 30 days; GitHub and *Another host* only); says why an update has no download, for example a zip replaced under the same version |
| 1.2.7 | *Check for updates* says "up to date" only when that is known, and otherwise why it can't tell |

## Registering

At the top level of the main plugin file:

```php
/**
 * Plugin Name: Acme Widgets
 * Version:     1.0.0
 * Update URI:  https://shop.example.com/acme-widgets
 */

require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register( __FILE__ );
```

- `Update URI:` on the store's domain stops WordPress.org offering a same-named plugin as an update.
- Overrides go in the second argument (they win over the JSON). A release build must not override `servers` or `public_keys`.

```php
cielo_license_register(
	__FILE__,
	array(
		'license_page' => false,          // show render_box() yourself
		'buy_button'   => true,           // until the store's signed offers arrive
		'buy_plan'     => 'yearly',
		// 'option' => 'acme_widgets_license' (default: <slug with _>_license)
	)
);
```

Without a JSON file, pass `product`, `name`, `servers`, `public_keys` (and optionally `get_url`) in the array. With no slug, servers or keys the SDK logs a message under `WP_DEBUG` and licensing stays off for that plugin.

A site owner can point the plugin elsewhere with the filter `<option>_servers`, e.g. `acme_widgets_license_servers`.

## Using the client

Get it with `cielo_license( 'acme-widgets' )` from `plugins_loaded` priority 2 or later (`init`, `admin_init`, REST callbacks). Earlier it returns `null`: treat that as "no answer yet" (full functionality).

| Method | What it tells you (reads the saved signed answer; no request) |
| --- | --- |
| `is_active()` | A valid license is active on this site. |
| `includes( $type )` | Valid here and the plan includes `updates`, `templates`, `addons` or `support`. |
| `features_unlocked( $type = '' )` | True unless the store's product says *Features without a license: Need a license*; then needs a valid license (and, with `$type`, a plan that includes it). Never-heard-from-the-store copies always get `true`. |
| `render_box()` | The License box, for your own settings page (with `license_page => false`). Admins only. |
| `cielo_license_stopped( 'acme-widgets' )` | True when a plugin that declares `client.closed_off` must stop: its license or trial ended and the store's terms say so, or the store closed that way. Always false otherwise. |
| `terms()`, `trial_ends()`, `closing()` | The product's signed terms, when this site's trial ends, and an announced closing. The License box shows all of it already. |
| `grace_ends()` | Until when an ended license's premium features stay on (Unix time), or 0. `state()` is `grace` until then; `cielo_license_allowed()` already follows it. |
| `catalog()`, `install_item( $id )`, `item_data( $id )`, `installed_items()`, `remove_item( $id )` | The store's library: what this site may have, installing on a click, an installed template's JSON as an array. The License box already lists and installs items. |
| `addons()` | Add-on products the store sells for this plugin (name, price, url). The License box lists them. |
| `offers()` | What the box offers now (`free`, `buy`, `buy_url`, `unlicensed`, `features`). Rarely needed in product code. |

### Gating premium features

```php
// The guard is for a WordPress.org build without the SDK; leave it out otherwise.
function acme_can_export() {
	return ! function_exists( 'cielo_license_allowed' ) || cielo_license_allowed( 'acme-widgets', 'export-pdf' );
}

// Where it is shown:
if ( acme_can_export() ) {
	add_submenu_page( /* … PDF export screen … */ );
}

// Where it runs, too:
register_rest_route( 'acme/v1', '/export-pdf', array(
	'methods'             => 'POST',
	'permission_callback' => function () {
		return current_user_can( 'edit_posts' ) && acme_can_export();
	},
	'callback'            => 'acme_export_pdf',
) );
```

`cielo_license_allowed()` answers yes until the store says the product's features need a license, then only with a valid license here. The keys `templates` and `addons` also need a plan that includes them.

Rules:

- Ask at the point of use, every time. Don't cache the answer in your own option, transient or constant; don't read `<slug>_license` yourself.
- Gate both where a feature is shown (menu, button, block) and where it runs (REST, AJAX, cron, CLI).
- Core features are never gated. Data made with a premium feature stays readable, exportable and deletable when it is off; only creating more may stop.
- Prefer a free, license-optional core plugin plus a paid add-on plugin: when the add-on's license ends, only the add-on changes.
- Templates or add-ons a plan unlocks: `includes( 'templates' )` / `includes( 'addons' )`. Material that should not ship in the plugin goes in the store's library: read it with `item_data( 'meeting-pack' )` and escape it like any input. `catalog()` makes no request; call `install_item()` only on a click, after a capability and nonce check.
- Trials, features that stay free, what happens after a license ends, a closing and a move to another server all come from the store: the same call covers them, and the plugin adds nothing.

Only for a plugin with no free use at all:

```php
if ( cielo_license_stopped( 'acme-widgets' ) ) {
	return; // Its work stops; the settings page, data export and delete stay.
}
```

## The License box

The SDK's License page (default) gives a **License** / **Add license** link on the Plugins screen and a page with: status, **Get license** (one click; the store emails a confirm link, then the key activates itself), **Buy a license** (WooCommerce checkout on the store), *Already have a key?* with **Activate**, **Check now**, **Deactivate on this site**, the store's notices, and on a copied site **Move the license here** or **This is a staging copy** (14 days of updates without using a site).

**Check for updates** (SDK 1.2.3) is a link in the plugin's row on the Plugins page. It asks the store at once and shows the result: a new version, a new version that needs a license, one the store holds back (SDK 1.2.6), up to date, or no answer. When it can't tell, SDK 1.2.7 with store 1.4.11 says why (no such product on the store, no repo, no release, GitHub without an answer, only for licensed sites); older ones say "up to date" then too, so don't trust that message from them. Don't add a second one, and make sure it is there in every release.

Don't build your own key form, status text or buy buttons: every word comes from the SDK and the store's signed answer so the store can change offers for every product at once. On your own settings page use `render_box()` and add, at most, one line on what a license does and a link to your support page.

## Multisite

- The license is saved per subsite, and each subsite activates with the same email and key.
- When the plugin is **network-activated**, SDK 1.2.2 and later send the network's main site with each call. The store then counts the network once, or each subsite, as its *Multisite networks* setting says. Nothing to do in the plugin.
- Activated on single subsites instead, each subsite with its own address counts. Subdirectory subsites share one domain and are always one site.
- Tell the store owner if the plugin is meant to be network-activated, so they can pick the setting.

## Uninstall

```php
// uninstall.php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_uninstall( 'acme-widgets' );
```

It frees this site's license on the store (using the settings saved the last time the plugin ran) and removes the saved option.

## readme.txt: External services

Paste the text from Licenses > Integrate and keep it current. It must say:

- the store's license server is contacted on Get license, Buy a license, Activate, Check now, Deactivate, when the plugin is turned off or deleted, and about twice a day with WordPress's update check;
- what it receives: license key and email once saved, the site's domain, on a network-activated multisite the network's main domain, the plugin slug and installed version; with the update check a system report (whether the plugin is active and licensed, WordPress and PHP versions, and unless the admin ticks *Send only the minimum* in the License box, web server, database, memory limits, language, theme, parent theme and other active plugins with versions); nothing about users or content;
- update downloads come from GitHub (`api.github.com`, `github.com`) or the named host, which receives an ordinary download request; answers are signed and zips checksum-checked;
- links to the store's terms and privacy policy.

## WordPress.org build

WordPress.org forbids self-updaters. A plugin listed there ships a second build with no `cielo-license/` folder, no `cielo-license.json`, no `Update URI:` header and no External services text about the store. Guard every call:

```php
if ( file_exists( __DIR__ . '/cielo-license/cielo-license.php' ) ) {
	require_once __DIR__ . '/cielo-license/cielo-license.php';
	cielo_license_register( __FILE__ );
}
// elsewhere: function_exists( 'cielo_license' ) before calling it
```

Build script sketch: copy the plugin, `rm -rf cielo-license cielo-license.json`, `sed -i '/^ \* Update URI:/d' acme-widgets.php`, drop the store paragraph from readme.txt, zip. Run Plugin Check on that build (0 errors expected).

## Releases

- Zip's top folder = plugin folder (`acme-widgets/acme-widgets.php`), or WordPress installs it as a second plugin.
- `Version:` in the main file matches the tag (`v1.2.0` or `1.2.0`).
- With *Updates from: GitHub releases* (default): the zip is the **first asset** of a public, non-draft GitHub release. Assets must be public. Never replace a release's zip: the store holds that version back everywhere. Publish a new version. For a private repo, use *This server* with a GitHub token (server 1.4.13 or later), a separate public releases repo (the product's `repo` setting) or *Another host*.
- Betas/RCs: `v1.3.0-beta.1`, `v1.3.0-rc.1`, marked as GitHub pre-releases. Only sites the store's *Betas* setting allows get them (default: sites already on a beta, which also get the final). Never `-preview`.
- Keep `Requires at least`, `Requires PHP`, `Tested up to` current in `readme.txt`: the store reads them at the tag and WordPress holds back updates the site can't run. The release text becomes **View details**.
- Sites see a new release within about an hour (the store's GitHub cache) at their next check; **Check for updates** on the Plugins page or **Check now** in the License box asks at once (SDK 1.2.3).
- Optional: sign releases with your own release key (`bin/release-sign.php` in the license server's repository; the guide's section 7 has the steps). Upload `<zip>.sig` as the asset after the zip.

## Upgrading the SDK

Replace the `cielo-license/` folder with a fresh download from Licenses > Integrate; keep `cielo-license.json` (and its `release_keys`). Do it within one release of a new SDK. If the store's address or key changes, download the JSON again and release before the old key is retired. Sites on SDK 1.2.5 follow an announced move to another server by themselves; the new JSON is for new installs.

## Migrating a plugin that ships its own renamed client

Older integrations copied `class-cielo-license-client.php` as `includes/class-<prefix>-license-client.php`, renamed the class, and built it in `includes/license.php`. Move them to the SDK:

1. Add `cielo-license/` and `cielo-license.json` (slug = the old `product`).
2. Keep the same option name so the saved license carries over: pass `'option' => '<prefix>_license'` to `cielo_license_register()` if it differs from `<slug with _>_license`.
3. Replace `<prefix>_license_client()` calls with `cielo_license( 'slug' )`; replace `<prefix>_license_is_active()` / `<prefix>_license_includes()` with the client's `is_active()` / `includes()`.
4. If the plugin had its own License box, either keep `render_box()` with `license_page => false`, or drop it and use the SDK's page.
5. Delete the renamed client class and the old wiring; delete any separate GitHub updater that offers downloads (keep only a "View details"/"Check for updates" helper if it offers no downloads).
6. Uninstall: `cielo_license_uninstall( 'slug' )`.
7. Run the license tests (testing.md) and a manual activate / update / deactivate on a test site.
