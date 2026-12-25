# Cielo License SDK

Licenses and updates for a WordPress plugin, from a store running Cielo License Server. Two lines of code, nothing to rename.

## Add it in five minutes

1. **On the store**, open **Licenses > Integrate**, pick the plugin, and download:
   - **the SDK** (`cielo-license-sdk.zip`): unzip it into your plugin's folder. It makes `cielo-license/`.
   - **`cielo-license.json`**: put it next to your main plugin file. It already holds the store's License API address, a fallback address, the store's public key, the product slug and the product's settings.
2. **In your main plugin file**, add `Update URI:` to the header and two lines:

   ```php
   /**
    * Plugin Name: Acme Widgets
    * Version:     1.0.0
    * Update URI:  https://store.example.com/acme-widgets
    */

   require_once __DIR__ . '/cielo-license/cielo-license.php';
   cielo_license_register( __FILE__ );
   ```

3. **In `uninstall.php`**, free the license when the plugin is deleted:

   ```php
   require_once __DIR__ . '/cielo-license/cielo-license.php';
   cielo_license_uninstall( 'acme-widgets' );
   ```

4. **In `readme.txt`**, paste the "External services" text from the Integrate page.

Done. Your plugin now has:

- an **Add license** link on the Plugins screen (it reads **License** once a license is active), opening a License page with **Get license** (one click; the store emails a confirm link), **Buy a license** when the store sells it, **Activate** for an existing key, **Check now** and **Deactivate on this site**;
- updates in **Dashboard > Updates**, from wherever the store says (GitHub releases, another host, or the store itself), checked against the store's signature and the zip's SHA-256;
- no change in behaviour without a license: the store decides, per product, whether unlicensed sites get nothing, see new versions, or can update. The plugin itself keeps working; only features you gate as [premium features](#premium-features) can need a license, and only once the store says so.

Every plugin that ships the SDK must follow the store's integration standard (`docs/STANDARD.md` in Cielo License Server).

## Optional

```php
// After plugins_loaded (priority 2 or later), or on init / admin_init:
$license = cielo_license( 'acme-widgets' );
if ( $license && $license->includes( 'templates' ) ) {
	// The license's plan includes templates, and it is valid on this site.
}
$license->is_active();   // Any valid license active here.
$license->render_box();  // The License box on your own settings page.

// No License page or Plugins-screen link from the SDK (you show render_box() yourself):
cielo_license_register( __FILE__, array( 'license_page' => false ) );

// Settings without a cielo-license.json (or to override one of its values):
cielo_license_register(
	__FILE__,
	array(
		'product'     => 'acme-widgets',
		'name'        => 'Acme Widgets',
		'servers'     => array( 'https://licenses.example.com/wp-json/cielo-licenses/v1/', 'https://store.example.com/wp-json/cielo-licenses/v1/' ),
		'public_keys' => array( '3f9a0c1d2e4b5a69' => 'base64 public key' ),
		'get_url'     => 'https://store.example.com/acme-widgets/license/',
		'free_button' => true,
		'buy_button'  => false,
		'local_mode'  => 'full', // Or 'free': licensed features off on local sites that never reached the store.
	)
);
$license->local_mode();  // '' (not in local mode), 'full' or 'free'.
```

The filter `<product>_license_servers` (with `-` as `_`, such as `acme_widgets_license_servers`) lets a site owner point the plugin at another address.

## How it works

- Every plugin that ships this folder registers its copy when it loads. On `plugins_loaded` (priority 1) the **newest** copy's code is loaded, once, and starts a client for every registered plugin. So two plugins can ship different SDK versions without clashing, and nothing needs renaming.
- `cielo-license.json` is read for `slug`, `name`, the `client` object, and `features` for a public site that has not reached the store in its first 7 days. Its other fields are the store's (Licenses > Settings > Set up a product from GitHub reads the same file), and the plugin ignores them: **the store decides** sites, terms, betas and where updates come from, and sends it in signed answers.
- The client accepts only answers signed by the public key written into `cielo-license.json`, for this site, made within a day. It keeps the last good answer if the store can't be reached and shows a notice after 30 days. A copy of the site on another domain is unlicensed until activated there.
- No page waits for the store: checks run in WP-Cron (or after the page has been sent, where WP-Cron does not run) with a 5-second timeout, and pages use the last answer known. Only clicks such as Activate, Check now or an update wait.
- When two or more plugins on a site use the SDK, their update checks go to the store in one call.
- **View details** shows the release notes from the store, and WordPress holds back an update whose *Requires PHP* or *Requires at least* the site doesn't meet.
- The plans on sale, with the store's prices and a **Buy** button each, and **Manage my subscription** for a paid license, when the store has set them up.
- A copy of the site offers **Move the license here** or **This is a staging copy** (14 days of updates without using a site).
- **Local mode:** on a local site (such as `localhost` or `*.test` on a private or loopback address) that has never reached the store, the plugin works as `local_mode` in `cielo-license.json` says: `full` (the default) or `free` (licensed features off, as without a license), with no warnings in the License box. The first signed answer from the store ends local mode for good.
- It sends the license key and email (once saved), this site's domain, the plugin slug and version. With the update check it adds a **system report**: always whether the plugin is active and licensed and the WordPress and PHP versions; unless the site's administrator ticks **Send only the minimum** in the License box (one choice for every plugin on the site), also the web server, database, memory limits, language, multisite, theme and parent theme, the SDK version each plugin ships, and the other active plugins with their versions. No names, emails, users or content. The store shows the last report per site under Licenses > Sites. When the plugin is turned off or deleted it says so (domain, slug, version; no key), so the store stops counting it.

## Premium features

List the keys of the features that can need a license in `cielo-license.json` (the store's product card fills them in):

```json
"client": { "premium_features": ["export-pdf"], "premium_off": "PDF export is hidden; files already made stay available." }
```

and ask each time, both where the feature is shown and where it runs:

```php
if ( cielo_license_allowed( 'acme-widgets', 'export-pdf' ) ) { … }
```

It answers yes until the store says the product's features need a license, then only with a valid license on this site (the keys `templates` and `addons` also need a plan that includes them). It reads the last signed answer and makes no request, so don't keep the result.

The store can also give new sites a free trial, leave single features free, and say what happens once a license or trial ends; `cielo_license_allowed()` follows all of it. A plugin with no free use can say what stopping means for it in `"closed_off"`, and asks `cielo_license_stopped( 'acme-widgets' )` once `plugins_loaded` has run; for any other plugin that is always false. `cielo_license( 'acme-widgets' )->state()` gives `licensed`, `trial`, `trial_ended`, `ended`, `unlicensed`, `new`, `unreached` or `local`.

Before each release, run the [conformance test kit](https://github.com/qrussell/cielo-license-server/tree/main/test-kit) against the plugin.

## Upgrading the SDK

Replace the `cielo-license/` folder with a newer one from the store's Integrate page. Keep `cielo-license.json`. If the store's public key or address changes, download the JSON again and ship a release before the old key is retired.

## Without the SDK

`class-cielo-license-client.php` also works on its own (copy it, rename the class with your prefix, and construct it yourself). See the store's guide, section 6, and `docs/API.md` to write a client in another language.
