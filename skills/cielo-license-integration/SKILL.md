---
name: cielo-license-integration
description: Use when working with Cielo License Server - configuring a license store (products, plans, prices, trials, free or paid), writing a product's public page (product-page.md), building a new WordPress plugin that has licensing and updates, adding license keys, licensed updates or premium features to an existing plugin or any other software, checking or upgrading such an integration, or finding out why a license or update does not work.
---

# Cielo License Server: configure a store, build and license products

Cielo License Server is a WordPress plugin that turns a WordPress (and optionally WooCommerce) site into a license store. Products (WordPress plugins, themes, desktop apps, services) talk to its **License API** to activate keys, check licenses and find updates. This skill is how to set that store up with its owner, build new plugins for it, and connect products to it correctly.

## What do they want?

| They say | Do | Read |
| --- | --- | --- |
| "Set up my store", "sell this for $29 a year", "free core, paid export", "add a trial" | Ask what the settings need, write and check `cielo-license.json`, say back what customers get, help apply it | [references/configure-store.md](references/configure-store.md), fields in [references/store-setup.md](references/store-setup.md) |
| "Set up my plugins as license products", "add this product to the store" | One product after the other, start to finish: settings, file, card, plans, page | [references/configure-store.md](references/configure-store.md#a-product-from-start-to-finish) |
| "Make a product page", "write the description for this plugin" | Write `product-page.md` in its repo from what the plugin really does, check it, help make the page | [references/product-page.md](references/product-page.md) |
| "Build me a plugin that …" | `scripts/new_plugin.py` makes one that already meets the standard; then build its own part | [references/new-plugin.md](references/new-plugin.md) |
| "Add licensing to this plugin", or it has another updater or license code | **The SDK**: unzip `cielo-license/` into the plugin, add two lines | [references/wordpress-sdk.md](references/wordpress-sdk.md); replacing a renamed copy of the client: "Migrating" there |
| "License my app / theme / service" | Write a client in its language against the API, following every client rule | [references/other-software.md](references/other-software.md), [references/api.md](references/api.md) |
| "It says …", "updates don't show", "customers can't activate" | Go from the exact message to its cause | [references/troubleshooting.md](references/troubleshooting.md) |
| "Is it ready to release?" | Run the test kit and the checklist | [references/testing.md](references/testing.md) |

Read the file for the job before you start. Many jobs need two: a new paid plugin is *configure*, then *build*.

## How to work with the owner

- **Ask little.** Use what the repo, the store and their words already say; offer a default with each question; a few questions at a time.
- **They hold the secrets.** Never ask for the signing key, a customer's license key, or a password, and stop them if they paste one: a pasted signing key must be [replaced](references/store-setup.md). You need only public things: the store's address, the public key and the two downloads from Licenses > Integrate.
- **Ask before what others notice:** saving product settings (every site follows within 12 hours), publishing a WooCommerce product or a release, emailing keys, revoking licenses. Drafts, files and local tests need no asking.
- **Say what is left for them,** with the screen's name, such as Licenses > Settings > Plans.
- **Don't guess the store's side.** If you can't see a setting, ask or say so.

Example names used throughout: product **Acme Widgets** (slug `acme-widgets`), store `shop.example.com`, License API address `https://licenses.example.com/wp-json/cielo-licenses/v1/`. Replace them with the real store's values; never invent a store address or key.

## The model, in five lines

1. **The store decides, the product follows.** Plans, terms, trials, betas, where updates come from, what sites without a license get and what is sold are product settings on the store. They reach every installed copy in signed answers (about every 12 hours) with no product release. Never hard-code a business rule the store can send.
2. **A license brings updates and premium features; it never takes the product away.** By default a product works fully without a license and the store only counts installations. "Stops working" is never a default, and core features are never gated.
3. **Signed or nothing.** Only answers signed (Ed25519) by the store's built-in public key, for this site, within 24 hours, count. An unsigned or wrongly signed answer is an outage, not a refusal.
4. **Never wait on the server, and an outage never takes away what a site already had.** Keep the last good answer; after 30 days unreachable, show a notice only.
5. **One client.** Product code asks the client/SDK; it never calls the API itself or reads the stored license.

## Before you start, get these from the store owner

| Need | Where it comes from |
| --- | --- |
| Product slug | Store: Licenses > Settings > Products (lower case, digits, `-`; never changes after release; should equal the plugin folder) |
| License API address + fallbacks | Store: Licenses > Settings > Client plugins (a dedicated subdomain first, the store's own address as fallback) |
| Public key and key id | Store: Licenses > Setup > Signing key, or `GET <api>/public-key`. Build it in; **never fetch it at run time** |
| `cielo-license.json` and the SDK zip | Store: Licenses > Integrate (WordPress plugins). Already holds address, fallback, key and slug |
| Plans and `includes` | Which plan unlocks what: `updates`, `templates`, `addons`, `support` |
| Premium features | Which features (if any) should need a license once the store says so |
| Where releases live | GitHub releases (default), another host's `latest.json`, or the store itself (private zips) |

If any of these is unknown, ask. Never put the store's signing **secret**, license keys or end-of-support dates in a product or its repo; only the public key.

## Scripts

`new_plugin.py` makes a plugin from `assets/starter-plugin/`; `check_config.py` checks a `cielo-license.json` and `check_page.py` a `product-page.md` before the store reads it (Python 3.8 or later, nothing to install).

For non-PHP clients and tests: `verify_answer.py` (Python, `cryptography`), `verify-answer.mjs` (Node 18+, no dependencies), `check_offline_key.py` and `check-offline-key.mjs` (offline keys, for apps on computers without internet) and `sign_test_answer.py` (makes a test key pair and signed answers for a pretend server).

## WordPress plugin quick start (SDK)

1. On the store: **Licenses > Integrate**, pick the product, download the SDK zip (unzip into the plugin folder; it creates `cielo-license/`) and `cielo-license.json` (next to the main plugin file). Commit both. Don't edit either. The SDK is the same for every product, the JSON is not: check that its `slug` is this plugin's, and that the browser didn't save it as `cielo-license (1).json`.
2. Main plugin file, at top level (not inside a hook):

   ```php
   /**
    * Plugin Name: Acme Widgets
    * Version:     1.0.0
    * Update URI:  https://shop.example.com/acme-widgets
    */

   require_once __DIR__ . '/cielo-license/cielo-license.php';
   cielo_license_register( __FILE__ );
   ```

3. `uninstall.php`:

   ```php
   require_once __DIR__ . '/cielo-license/cielo-license.php';
   cielo_license_uninstall( 'acme-widgets' );
   ```

4. `readme.txt`: paste the Integrate page's **External services** text under `== External services ==`.
5. Gate premium features (only if the product has any) by listing their keys in `client.premium_features` and asking at the point of use, both where the feature is shown and where it runs:

   ```php
   if ( cielo_license_allowed( 'acme-widgets', 'export-pdf' ) ) { // SDK 1.2.4 or later; makes no request, so ask every time
   	// Show it, and run it.
   }
   ```

6. Release: zip's top folder = plugin folder; tag `vX.Y.Z` matching `Version:`; zip is the **first asset** of a public GitHub release; betas/RCs (`-beta.N`, `-rc.N`) marked as pre-releases.

That gives an **Add license** link on the Plugins screen, a License page (Get license, Buy a license, Activate, Check now, Deactivate, staging/move choices), and updates in Dashboard > Updates from wherever the store says.

## Rules every integration keeps

- Ship the SDK folder exactly as the store hands it out: no edits, renames or forks (the newest copy on a site runs for every plugin that ships it). No second license client, no second updater.
- Call the API only through the client. No page load waits on the server; **Check now** is the only manual trigger.
- Install updates only from the signed `package` the store names, checked against `package_sha256` (the SHA-256 the store pinned), or for a newer beta GitHub's asset digest or the `latest.json` `sha256`. Refuse a zip that nothing gives a checksum for.
- Show the SDK's License box to `manage_options` users only; never build your own key form, status text or buy buttons.
- Data made with a premium feature stays readable, exportable and deletable when the feature is off.
- No nagging: one line in the License box, at most one dismissible notice per state change.
- Send only what the disclosure says (key, email once saved, domain, a multisite network's main domain, slug, version, and the system report, which the admin can cut to the minimum). No analytics or other services for licensing.
- WordPress.org builds leave out the SDK folder, `cielo-license.json`, the `Update URI:` header and the External services text about the store; guard calls with `function_exists( 'cielo_license' )`.
- Free the license on uninstall.

## Statuses you will see

`valid`, `no_license` (keyless update call), `domain_limit`, `site_inactive`, `invalid`, `email_mismatch`, `wrong_plugin`, `revoked`, `expired`, `site_blocked` (the store blocked this site: say to contact it), `replaced` (the store issued a new key; ask for it), `staging_limit`, `staging_used`, `deactivated`, `not_active`, `rate_limited` (HTTP 429). Get license adds `pending`, `checkout`, `ready`, `free_closed`, `site_has_license`, `no_checkout`, `email`.

## Site limits and multisite

- **One key, several sites.** Each plan sets how many sites one license can be active on (default 1, 0 = no limit), and the store owner can change it on a single license. The same email and key are used on each site. Never build "one site" into the product, its texts or its readme: the store decides.
- **At the limit** a new site gets `domain_limit` (with the sites in use) and works on as a site without a license. The License box offers the ways out.
- **Not counted:** `localhost`, `*.localhost`, `*.local`, `*.test`, `*.example`, private and loopback IP addresses, the store's editable *Test and staging sites* list (`staging.*`, `dev.*` and managed hosts' staging addresses by default), and staging copies for 14 days. A public IP address counts.
- **WordPress multisite** is a setting per product on the store: *Count the network once* (default) or *Count each subsite*. It needs SDK 1.2.2 or later and a network-activated plugin; otherwise each subsite with its own address counts. Each subsite still activates with the key. Details: [references/store-setup.md](references/store-setup.md), "How sites are counted".
- Ask the store owner which choice applies before writing pricing or license texts for a product that runs on multisite.

## Gotchas

- **HTTP 200 with a web page instead of JSON** is the host's bot check, often on only some calls. Treat it as no answer; see [references/troubleshooting.md](references/troubleshooting.md).
- **Get license before the product's free window opens** answers `free_closed`; the box briefly says free licenses aren't offered, then shows "No license yet". Open the window on the store or issue a key by hand.
- **Plugin and store on the same site** works, but calls are loopback requests: the host must allow loopback and serve more than one request at a time (a single-process `php -S` hangs; use `PHP_CLI_SERVER_WORKERS=4` in tests).
- **WordPress's update check never reaches the client when api.wordpress.org is unreachable** (`$transient->checked` stays empty). The SDK's **Check for updates** link (1.2.3) still asks the store and says what it found, but Dashboard > Updates stays empty until WordPress.org answers.
- **"Nothing is sent from wp-admin" tests fail in CI** where api.wordpress.org answers: WordPress's own update check makes the keyless call. Assert "only keyless calls", not "no calls".
- **`cielo_license()` returns `null` before `plugins_loaded` priority 2.** Handle `null` as "no answer yet", which means full functionality.
- **Version suffixes:** never `-preview` or other suffixes PHP's `version_compare` sorts after the final release; use `-beta.N` / `-rc.N`.
- **Trials, closing and moving** need SDK 1.2.5: the store sends them in signed terms, and the SDK applies them. Product code only asks `cielo_license_allowed()`.
- **Turned off or deleted:** the SDK (1.2.5) tells the store by itself; don't add your own call.
- **Key replacement:** when the store prepares its next signing key, download `cielo-license.json` again (it then holds both public keys) and ship a release before the store switches.
- **Downloading `cielo-license.json` again** drops what the store doesn't know: put your own `client.release_keys` back.
- **A plugin on the same website as the license server** shows the new version but fails on "update now" while that server is 1.4.7 or older (WordPress is in maintenance mode and can't answer itself). License server 1.4.8 fixes it, with no change in the plugin; until then upload the zip.
- **Check for updates link:** SDK 1.2.3 and later add it to the plugin's row on the Plugins page. Check that it is there in every release; if it isn't, the SDK copy is too old.
