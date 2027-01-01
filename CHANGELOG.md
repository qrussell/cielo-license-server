# Changelog

## 1.4.13 (2027-01-01)

Updates for plugins in private GitHub repos, straight from GitHub. Nothing in the SDK changes, so plugins need no new release.

### New
- **Updates from a private GitHub repo**: with *Updates from: This server* and a GitHub token that can read the repo, licensed sites get the release zip straight from GitHub, through a link that works for a few minutes. Neither the zip nor the repo has to be public, and the token never leaves the server. Before, this needed a `cls_download_url` filter of your own.
- *Updates from: This server* also delivers betas and release candidates to the sites the product's *Betas* setting allows. Before, only final releases were found.

### Upgrading
- Nothing to do for products whose updates come from *GitHub releases* or *Another host*.
- For a plugin in a private repo: give the *GitHub token* (Licenses > Settings > Client plugins) *Contents: Read-only* on that repo, and set the product's *Updates from* to *This server*. If the store already looked that repo up, the change can take up to an hour.

## 1.4.12 (2026-12-25)

A public page for each product, written in its repo, with the right free sign-up or prices from the store. Nothing in the License API or the SDK changes, so plugins need no new release.

### New
- **Product pages** (Settings > Products > a product's card > *Product page*): one public page per product, made as a draft from `product-page.md` in its GitHub repo, or from its `readme.txt`. Headline, features, screenshots and questions come from the repo and are read again every day. The free sign-up form, the plans with their prices, the trial and the download come from the product's settings, so the page goes from free to paid by itself. *Edit the text here* turns the text into ordinary blocks. Shortcode: `[cielo_product_page product="acme-widgets"]`. New `tests/product_page_test.py`.
- **AI skill**: sets up one or many plugins as license products from start to finish, writes `product-page.md` and checks it (`scripts/check_page.py`).

### Changes
- The free sign-up form comes back to the form itself after sending, also when it is far down a page.

### Fixes
- **Licenses > Integrate**: the `cielo-license.json` button could belong to another plugin than the one picked in the list: after the browser's Back button, and while the page was still loading or when it did not load. The button now follows the list at once and names its plugin. The page also says that the SDK is the same for every plugin, and what to do when the browser saves the file as `cielo-license (1).json`.

## 1.4.11 (2026-12-24)

*Check for updates* says "up to date" only when that is known. The guide has pictures, the Help tabs cover every screen, and the AI skill can set up a store and build plugins. Plugins get the better messages with SDK 1.2.7; they can take it with their next release, nothing else depends on it.

### New
- **AI skill**: `cielo-license-integration` now also configures a store with its owner (plans, prices, trials, free or paid), builds a new WordPress plugin from a tested starter, and finds out why a license or update does not work. It checks a `cielo-license.json` before the store reads it. Licenses > Integrate links to it.
- **Pictures in the guide**, of every screen that has a section, and a table at the top that leads to the right one. `bin/screenshots/` takes them all again on a demo store.
- **Videos** on [the website](https://license-server.cielocloud.org/): a one-minute introduction and a four-minute walkthrough with chapters, both with captions.
- **Help tabs** (top right of each Licenses screen) list the sections on prices, premium features, site limits, add-ons, emails, webhooks, backups, the signing key and the AI skill. The audit log has one now.

### Fixes
- **Check for updates** said that a plugin was up to date whenever the store named no newer version, also when the store could not know (SDK 1.2.7; the license server's own row has it with this release). It now says so and gives the reason: the store has no product with that ID, the product has no repo filled in, nothing is published there, GitHub or the other host gave no answer, only sites with a license hear about new versions, the store is busy or has closed, or it does not serve the site. Where the store's owner can fix it, the message names the setting. The server sends the reason in the new, unsigned field `update_note` of `update` answers.
- A new version that a site could not fetch from GitHub was reported as needing a license.
- The guide lists every field of `cielo-license.json` and every constant for `wp-config.php`, says what to do about a web host's bot check, and names the filter that points a plugin at another address correctly: `acme_widgets_license_servers`, with `_` for `-`.

## 1.4.10 (2026-12-24)

Settings and Setup are in tabs, with a box that finds any setting. Only the store's own admin screens change: nothing in the License API or the SDK, so plugins need no new release.

### New
- **Tabs on Licenses > Settings**: Products, Plans, Store, Emails, Site rules, Client plugins, Webhooks and Advanced, instead of one long page. A product card has a button for each group of its fields.
- **Tabs on Licenses > Setup**: Checklist, Signing key, Backup and restore, Close or move. The checklist's steps link to the tab they are about.
- **Adding a product in one go** (Settings > Products > Set up a product from GitHub): the field shows the pattern of the address and where to find its parts, a repo without a `cielo-license.json` gets its ID, name and repo filled in from its name, and after saving the SDK and `cielo-license.json` are there to download. Licenses > Integrate links to the form for a plugin that is not in its list.
- **Find a setting** (top right of Settings): looks through every tab, product and plan by name and description, opens the right tab and card and highlights the field. It also finds what is on other screens, such as backups and the test email.

### Changes
- The Licenses menu is in groups: licenses and sites first, then Settings and Library, then Setup, Integrate and Nodes, then the audit log. The names and addresses are the same, but *Licenses* now opens the list of licenses instead of Setup. Links to the pages from before the tabs open the right tab.
- **Save Changes** stays in view, saves its tabs together and comes back to the tab you were on. Leaving with unsaved changes asks first.
- *Renewal reminders* moved to the Emails tab and is saved with *Save emails*. The long instructions above Products and Plans are folded under *How this works*.

## 1.4.9 (2026-12-24)

Plugins finish an update while the license server is down, and customers read the real reason when a release is held back. Both need SDK 1.2.6 in the plugin: download it again from Licenses > Integrate and ship it with your next release.

### New
- **Updates finish while the license server is down** (SDK 1.2.6). When no address answers, or the server is busy, a plugin goes by the last answer the store signed for that site, for up to 30 days: a new version stays offered and installs, from GitHub or another host, against the checksum the store pinned. A refusal still stands, a license that has ended since gets nothing (unless the product lets sites without a license update), and a product whose zips come from *This server* has to wait for it.

### Fixes
- **A release whose zip was replaced under the same version** was rightly held back, but customers read "The license server did not answer". With SDK 1.2.6 the update message, the Plugins screen and *Check for updates* say that the store holds the version back and why. The server names the reason in the new, unsigned field `held` of `update` answers.
- The update message also tells apart a busy license server, a release that can't be found on GitHub or the other host, and a store with no download to offer.

## 1.4.8 (2026-12-23)

Plugins on the same website as the license server can be updated again, and offline keys: a license made by hand that an app checks without internet. To update that website itself from 1.4.7 or older, upload the zip once (see Fixes).

### New
- **Offline keys** (license screen, *Make an offline key when I save*): a signed key for desktop apps, command-line tools and self-hosted apps on computers that can't reach your server. The app checks it with the public key built into it. Make it for one computer ID, which then uses one of the license's sites, or for any computer, and give it a last day if you want one. Copy it, download it as a file, or send it with the license email (`{offline_key}` in your own email text). It can't be taken back once it is out: see the guide, "Offline keys for apps".
- The same from the management API (`POST admin/licenses/{id}/offline-key`) and WP-CLI (`wp cielo-license offline-key`). Each one is in the audit log.
- The integration skill has ready-made checks for offline keys in Python and JavaScript. New `tests/offline_test.py` (39 checks).
- **Guide for apps** ([docs/APPS.md](https://github.com/qrussell/cielo-license-server/blob/main/docs/APPS.md)): licensing web apps and apps for PC, Mac and Linux, with a working client in Python (`examples/app-client/cielo_license.py`), tested against the server.

### Changes
- The license email no longer assumes a WordPress plugin, and names how many sites or computers the license is for.

### Fixes
- **Updating a plugin on the same website as the license server** (the license server itself included) failed after *update now*: WordPress puts the site in maintenance mode first, so the site could not answer its own plugin. The server now answers plugins on its own site directly, which also works on hosts that don't let a site call itself. No change in the plugins. Going from 1.4.7 or older to this version on such a site still needs the zip uploaded once (Plugins > Add Plugin > Upload Plugin). New `tests/same_site_test.py` (9 checks).
- A release whose file is 64 MB or larger, such as an app's installer, was taken for a replaced file and offered no update. It is no longer pinned; the host's own checksum still counts.

## 1.4.7 (2026-12-23)

License terms and trials per product, a list of every site, plan changes and refunds on My licenses, a library of templates and add-ons, several stores for one license server, and a backup server. Nothing changes for existing products and licenses until you set it.

### New
- **License types and terms per product** (Settings > Products > Sites without a license): a *License type* shortcut, a **free trial** in days, premium features that stay free, what happens **after a license or trial ends** (the same as without a license, keep working fully, or stop), and usage terms shown in the License box. Nothing changes for existing products: features stay on without a license unless you say otherwise.
- **New installs only, or from a later day**: a change to those terms can leave sites already using the plugin, and licenses already made, on the terms they have. The card lists who has which terms.
- **Close or move the store** (Licenses > Setup): tell every site, at least 30 days ahead, that a product or the whole store closes and what stays on then (everything, or without premium features), or that the license server moves to another address, also with another signing key. Sites follow by themselves on that day; a new answer from the store undoes a closing.
- **Licenses > Sites**: every site that uses your products, with or without a license, with its WordPress, PHP, theme and products. Filter by product, version, theme, license and more, search by address or key, and download as CSV. A site's page shows each product's license and check, and its setup with **Copy setup**, to reproduce a problem.
- **Block a site** from its page: no activation, free license or updates from your store; the plugin on it keeps working as without a license.
- **Plugins say when they are turned off or deleted** (SDK 1.2.5), so Installations counts only plugins in use. It never changes a license.
- **Plans and prices in the License box** (SDK 1.2.5): what is on sale, with the shop's price in words and a Buy button for each plan. **Manage my subscription** links a paid license to My licenses.
- **My licenses: sign in with an emailed link**, next to the password. The link works once, for 15 minutes. Customers can choose a password at any time.
- **Change plans and renew on My licenses**: the key stays, unused time counts toward the new plan, and what is left stays on the account as credit that pays for renewals. The page says all of it before the checkout. Needs WooCommerce.
- **Ask for a refund** on My licenses, for 30 days after first buying a product. The store gets an email and pays back in WooCommerce; nothing is refunded by itself.
- **Grace days** per product: premium features keep working for some days after a license ends (none by default).
- **Licenses > Library**: templates, content and add-ons that only licensed sites can download, with versions and download counts. The License box (SDK 1.2.5) installs and updates them; a site keeps what it has when its license ends.
- **Add-on of**: sell a paid add-on plugin next to a free one, listed with its price in the free plugin's License box.
- **Licenses > Nodes: sell from several stores.** Other WooCommerce sites sell this server's licenses. You choose their plans and prices and connect them with a one-time code; they ask this server for each license with a key of their own. Orders, renewals, refunds and plan changes follow; an order paid while this server is down waits, and its key goes out by email. Your plugins need no change.
- **A backup server**: a second site copies this one every 15 minutes, answers your plugins while this one is down (SDK 1.2.5 learns its address by itself), and can take over for good with every license and shop.
- **Restore** can also add a backup's products, plans and terms that are missing, and the day each site was first seen.
- The terms travel in every answer under a third signature (`terms`, `signature3`); older plugins ignore them and get what fits best in `features`.
- **SDK 1.2.5**: follows the terms; `cielo_license_stopped()` for a plugin with no free use; a new site that never reaches the store works fully for 7 days, then as the plugin's own `cielo-license.json` says (fully, by default), and asks again after 1 hour, at 6 hours, then every 12.
- **`cielo_license_allowed( 'slug', 'feature' )`** (SDK 1.2.4): one call before every premium feature. It reads the last signed answer and follows the product's *Features without a license*; the keys `templates` and `addons` also need a plan that includes them.
- **Premium features** on the product's card: the feature keys, one sentence on what "off" means (shown in the License box while they are off), and how local sites that never reached the store behave. Licenses > Integrate writes them into `cielo-license.json`; *Set up a product from GitHub* reads them back.
- **Conformance test kit** (`test-kit/`): `check-files.php` checks a plugin's files against docs/STANDARD.md; `play-store.php` plays 53 license states and outages against it on a test site. New `tests/conformance_test.sh` (25 checks), `tests/product_terms_test.py` (38 checks), `tests/closing_test.py` (33 checks), `tests/sites_test.py` (40 checks), `tests/portal_test.py` (21 checks), `tests/switch_test.py` (43 checks), `tests/library_test.py` (41 checks) and `tests/nodes_test.py` (75 checks).
- **Licenses > Integrate** shows the test kit, and which SDK version each installed plugin version ships.
- **Rehearse selling a free plugin** (guide, section 9): how to play the change on copies first, with a checklist for each kind of site.

### Changes
- **No page waits for the license server** (client/SDK 1.2.4). Checks run in WP-Cron, or after the page has been sent where WP-Cron does not run, with 5 seconds per address (15 before, 20 for several plugins). Pages show the last answer known. What an administrator clicks still waits, up to 15 seconds per address. The License box no longer asks while it is being shown; it picks up a confirmed license from the browser.
- Licenses > Installations starts with a table that compares your products. Its Sites part moved to Licenses > Sites.
- The External services text (Licenses > Integrate) also names the note a plugin sends when it is turned off or deleted, and the main site's address a multisite network sends. Paste the new text into each plugin's `readme.txt` with SDK 1.2.5.
- *Buy a license* is offered only when a plan's WooCommerce product is published and can be bought. Before, a draft product also showed the button, and its checkout failed.
- When no address answers the joint check for several plugins, they all ask again in an hour instead of each trying at once.
- The full system report also names the SDK version the plugin ships. The disclosure in the License box and the External services text say so: paste the new text into each plugin's `readme.txt` with SDK 1.2.4. Sites that send only the minimum don't send it.

### Fixes
- *Move the license here* from outside a multisite network whose sites share one license slot frees the whole network. Before, the subsites kept the slot and the move was refused.

### Upgrading
- **Back up the database and the plugin's folder first**, and update at a quiet moment. The update adds five tables and changes no license.
- **Going back to 1.4.6** needs no database change: put the 1.4.6 plugin folder back. Licenses made with 1.4.7 stay. What 1.4.6 doesn't know (terms, blocked sites, the library, other stores) does nothing until you update again.
- The library adds two tables, `cls_items` and `cls_item_downloads`, and the folder `cls-library` in uploads. The External services text names it: paste the new text with SDK 1.2.5.
- Several stores and the backup add `cls_node_log` and `cls_node_queue`.
- The database also gets the table `cls_installs`: when each site was first and last seen with a product, its version and license. It is filled from the checks already on record. A site not heard from for 400 days is forgotten.
- Plugins get this by shipping the new SDK folder. `features_unlocked()` and `includes()` work as before.

## 1.4.6 (2026-12-22)

A Check for updates link on the Plugins page, and update checks that ask again when you ask.

### New
- **Check for updates** link under the plugin on the Plugins page, for the license server and every plugin with the drop-in client or SDK 1.2.3. It asks the license server now (no saved answer) and says whether a new version was found, that the site needs a license to download it, that the plugin is up to date, or that the server could not be reached. Dashboard > Updates > *Check again* now also asks again instead of using the 12-hour answer.
- The license API takes `fresh` on `update` and `update-many`: the server then looks the release up on GitHub or the release host again instead of using its saved copy for the hour, at most once every 5 minutes per release source.
- Release check: `bin/build-zip.sh` (and so every CI build and release) fails if the bundled client no longer adds the Check for updates link. New `tests/updates_link_test.py` (12 checks).

### Upgrading
- Sites on 1.4.5 or older keep their last update answer for up to 12 hours, so 1.4.6 may show up late there: install it by hand from the release zip, or wait. From 1.4.6 on, *Check for updates* (Plugins page) and Dashboard > Updates > *Check again* ask at once.
- Client plugins can ship the new SDK copy (1.2.3) to get the link too; the license server's own copy already has it.

## 1.4.5 (2026-12-22)

More accurate site counting and licenses in their own tables: an editable list of staging hosts, public IP addresses counted as sites, multisite networks, install trends, and license tables that end the race for a license's last free site.

### New
- **Test and staging sites** (Licenses > Settings): an editable list of addresses that never use up a license's site, starting with managed hosts' staging addresses (`*.wpengine.com`, `*.kinsta.cloud`, `*.pantheonsite.io`, `*.instawp.xyz`) and any address starting with `staging.` or `dev.`. Patterns: `*.host.com`, `name.*` or an exact address. New `tests/staging_test.py` (16 checks).

- **Multisite networks** (product setting): when a plugin is network-activated on a WordPress multisite, its subsites share one of the license's sites, counted as the network's main site (the default), or each subsite counts (*Count each subsite*). Subdomains of the main site always share it; subsites with their own domain up to 10 per network (filter `cls_network_mapped_max`), since the network a site names can't be checked. The drop-in client and SDK 1.2.2 send `network` (the main site) when network-activated; older copies count each subsite as before. New `tests/multisite_test.py` (17 checks).
- **Install trends** (Licenses > Installations): a daily snapshot per product drives a 90-day chart of active sites (30 and 7 days), new and lost sites by week, and the WordPress and PHP versions in use (from system reports). Snapshots are kept two years (`CLS_TRENDS_DAYS`); data version 9 adds the tables `{prefix}cls_trends` and `{prefix}cls_site_days` (domains and dates only; cleared by the privacy eraser and on uninstall). New `tests/trends_test.py` (13 checks).

- **License tables** (first step of moving licenses out of posts): data version 10 adds `{prefix}cls_licenses` (indexed by key, email, plugin, status, expiry and owner), `{prefix}cls_activations` (one row per license and site, with its last check-in) and `{prefix}cls_old_keys`. Existing licenses are copied in the background, 200 per run; every later change is copied at the end of the request (and before any read from the tables). Once the copy is done (at once on a new install), licenses are read from the tables: a key lookup is one indexed query, and activating a site is one row insert on the unique (license, site) key, checked against the limit after the insert, so two sites racing for a license's last free site can no longer both get it. The posts are kept current as a backup. The license list's filters, search and sorting run on the tables too, and it can now be sorted by plugin, kind, end date and number of sites. Licenses > Setup shows how far the copy is; `wp cielo-license migrate` copies now (`--status`, `--verify`, `--again`). New `tests/store_test.py` (38 checks).

### Changes
- Only private and loopback IP addresses are test sites now; a public IP address uses up a site like any other. Public addresses already active stay free (data version 8 keeps them in `cls_grandfathered_ips`), so no license goes over its limit.

### Upgrading
- Data versions 8, 9 and 10 run on the first page load: public IP addresses already active stay free (`cls_grandfathered_ips`); the tables `{prefix}cls_trends` and `{prefix}cls_site_days` are added; the license tables `{prefix}cls_licenses`, `{prefix}cls_activations` and `{prefix}cls_old_keys` are added and licenses copied into them in the background (Licenses > Setup shows progress; `wp cielo-license migrate` does it at once). Licenses are read from the posts until the copy is done.
- The license posts stay current as a backup in this release.
- Client plugins can ship the new SDK copy (1.2.2) so network-activated multisite installs send their network; older copies count each subsite.

## 1.4.4 (2026-12-22)

Support and integration tools: find and re-key licenses, bulk actions, a customer view, CSV import and export, editable emails, Site Health checks, a clean uninstall, a management API, signed webhooks, WP-CLI commands and more hooks.

### New
- **More hooks** (docs/API.md, Hooks): filters `cls_answer` (an answer just before it is signed; the status stays as it is), `cls_create_license_args` and `cls_expiry_date`; actions `cls_license_ended` (once per end date, from a new daily task) and `cls_license_refunded`. Webhooks gain `license.ended` and `license.refunded`, and use WooCommerce's Action Scheduler when it is there. New `tests/hooks_test.py` (13 checks).
- **WP-CLI commands** (`wp cielo-license ...`): `find`, `get`, `create`, `update`, `revoke`, `new-key`, `send`, `stats`, `export` (JSON backup or CSV), `import` (backup or CSV, with `--dry-run`) and `check-setup` (Setup steps and Site Health tests; exits 1 when something needs work). Changes are audit-logged under `--user`. New `tests/cli_test.py` (28 checks).
- **Webhooks** (Licenses > Settings > Webhooks, docs/API.md): signed JSON deliveries when a license is made, changed, revoked or given a new key and when a site is activated or freed, retried for about 15 hours, with a delivery log (30 days, in the privacy eraser) and a Send a test button. Keys are left out unless an address asks for them. New actions `cls_license_created` and `cls_license_changed`; data version 7 adds the table `{prefix}cls_webhooks`. New `tests/webhooks_test.py` (33 checks).
- **Management API** (`cielo-licenses/v1/admin/...`, docs/API.md): find, read, make, change, revoke and re-key licenses, email keys, and read counts, for administrators signed in with an application password. Its own rate limit per user; every change is in the audit log. New `tests/admin_api_test.py` (22 checks).
- **Find licenses** (Licenses): search by key (also a replaced one), owner email or site, and filter by plugin, status (Active, Ended, Revoked) and kind.
- **Site Health checks**: daily tasks on time, GitHub reachable, WooCommerce active for priced plans, email working, and products not yet requiring signed releases (next to the signing key check).
- **Uninstall**: deleting the plugin keeps everything unless Settings > *Remove all license data when the plugin is deleted* is ticked; then licenses, tables, settings, logs and the database copy of the signing key are removed.
- **Plugin Check in CI** (`bin/plugin-check.sh`): WordPress's Plugin Check runs on the release zip; it fails only on errors and is allowed to fail until its first clean run.
- **Editable emails and an email log** (Licenses > Settings > Emails): templates with placeholders for the license key, renewal reminder, free-license confirmation and end-of-updates emails; a log of every email sent (no text), kept 90 days, in the privacy export and eraser.
- **CSV download and import** (Licenses > Setup): download all licenses as CSV; *Restore licenses* also reads CSV files from this store or other license plugins (Easy Digital Downloads Software Licensing, License Manager for WooCommerce, or similar columns), through the same dry run.
- **Customer view** (Customer under a license on the list): all licenses of an email, also trashed ones, with keys, sites and notes, plus WooCommerce orders, the account, links to the privacy tools, and the audit trail.
- **Internal notes** on a license, for administrators only (audit-logged, in the personal data export, removed by the eraser).
- **Bulk actions** on the license list: revoke, turn back on, extend by a term, change plan, and email the key. A confirm screen lists the licenses first; every license changed is in the audit log (up to 500 at a time).
- **Issue a new key** (license screen) for a key that leaked or was shared: the license keeps its sites, plan and dates; the old key stops working at once and, for 30 days (`CLS_REPLACED_DAYS`), answers `replaced` without naming the new key. Logged in the audit log. The drop-in client and SDK 1.2.1 tell the admin to enter the new key; older copies show "key not found".

### Fixes
- **Plugin Check clean-up**: the sign-up page picker's "None" text is escaped, the customer page colors are escaped, and a Setup text has ordered placeholders. `bin/plugin-check.sh` no longer counts the two WordPress.org-only rules (no readme.txt, own updater), since this plugin is not hosted there.

### Upgrading
- Data version 7: adds the table `{prefix}cls_webhooks` and a daily task `cls_license_ends`.
- Deleting the plugin still keeps all data unless Settings > *Remove all license data when the plugin is deleted* is ticked.
- Client plugins can ship the new SDK copy (1.2.1) so admins are told to enter a new key when theirs was replaced; older copies show "key not found".

## 1.4.3 (2026-12-22)

Safer updates and store upkeep: pinned and signed release zips, a two-step signing key change, restore from a backup, versioned license terms and an audit log of admin changes.

### New
- **Change the signing key without cutting plugins off** (Licenses > Setup > Change the signing key): **Prepare the next signing key** makes a second key; the `public-key` address (new `keys` map) and Licenses > Integrate then give client plugins both public keys, while answers stay signed with the current key. Once most sites run plugin releases that carry both, **Switch to the next key** (key in the database) or replacing the `CLS_SIGNING_SECRET` line with the next key backup (key in wp-config.php, finished on the next admin page) changes the key. The old key is kept so the change can be undone (**Switch back**). Plugins with only the old key keep their last answer and show a notice after 30 days, as when the store is unreachable. Client plugins need no change: they already accept a map of keys.
- **Restore licenses from a backup** (Licenses > Setup): reads the licenses backup JSON, shows a dry run (new, already here, different here, unreadable), then adds only licenses whose key is not on the site, with their sites, staging copies, dates, plan, log and owner (found again by email). Existing licenses are never changed. The backup now has a format version, a checksum, trashed licenses and owners' emails; an edited or cut-short file is refused. `CLS_Restore::export()` / `read()` / `plan()` / `apply()` and the action `cls_licenses_restored` are there for scripts and the future server move. New `tests/restore_test.py` (23 checks).
- **Terms versions.** The license terms text is kept as numbered versions (option `cls_terms`): saving a changed text in Licenses > Settings adds a version with its date, and earlier versions are never rewritten (Settings lists them). Every new license, claim, order, renewal and license given by hand records the version in force and when (`_license_terms`), shown on the license screen and carried in the licenses backup. This is what grandfathering and the 2028 change will rely on. Functions `cls_terms_versions()`, `cls_terms_current()`, `cls_license_terms()`, action `cls_terms_changed`. New `tests/terms_test.py` (12 checks).
- **Audit log** (Licenses > Audit log, and on each license screen): what administrators did and who, kept for a year (`CLS_AUDIT_DAYS`, daily clean-up): licenses made by hand, edits (only the fields that changed, before and after, including freed sites), keys emailed, trash, untrash, delete, restores, and store actions on Setup and Settings (key and license backups, key changes, settings saved, product set-ups, Integrate downloads), logged once the nonce checks out. No IP addresses. Tools > Export Personal Data includes the entries about a person's licenses; Erase Personal Data removes what changed but keeps who did what and when. New table `{prefix}cls_audit`, `tests/audit_test.py` (20 checks).

### Fixes
- **Security: release signatures (drop-in client and SDK 1.2.0).** A plugin can carry its own release key (`release_keys` in its `cielo-license.json`) and then installs a GitHub or latest.json release only if the release's signature (a `<zip>.sig` asset, or `signature` in latest.json) checks out. A new product setting, **Release signatures: Required**, makes plugins refuse unsigned releases too. `bin/release-sign.php` makes the key and signs zips. This server's own releases are signed in GitLab CI once the release key is set up (docs/RELEASING.md), and GitLab CI can publish the GitHub release with the same zip and its `.sig`.
- **Security: update zips are pinned (drop-in client and SDK 1.2.0).** The first time the store sees a release (on GitHub or another host's latest.json), it downloads the zip once and keeps its SHA-256. Every signed update answer carries that hash, and plugins install only a zip that matches it, so a zip replaced on GitHub later is never installed, even if GitHub's own checksum is changed with it. When the host's checksum stops matching, the store names no download and every admin screen says which release changed, until the host serves the pinned zip again. Plugins also no longer install a zip that nothing gives a checksum for. Plugins should ship the new SDK copy; older copies still get updates and still check GitHub's digest.

### Upgrading
- Data version 5: the terms text in use becomes version 0, and every existing license gets version 0 dated the day it was made.
- Data version 6: adds the table `{prefix}cls_audit`.
- Client plugins should ship the new SDK copy (1.2.0) for pinned zips and release signatures; older copies keep working.

## 1.4.2 (2026-12-21)

Security fixes and a self-updater: fairer rate limits, licenses only for store managers, the signing key kept out of the database, prices set on the server, local mode and system reports for client plugins, and brighter customer pages. From this version on the plugin updates itself from GitHub releases.

### New
- **A Claude skill for integrations:** the website's For developers section offers **cielo-license-integration**, a skill that teaches Claude to connect a WordPress plugin through the SDK, or other software through the API, with signature checkers in Python and Node. Source: https://github.com/qrussell/cielo-license-server/tree/main/skills/cielo-license-integration

- **Local mode (drop-in client and SDK 1.1.2):** a site on a local address (such as `localhost` or `*.test` on a private or loopback IP) that has never reached the store, and whose last check failed, follows the plugin's own `local_mode` setting in `cielo-license.json`: `full` (the default) or `free` (licensed features off, as without a license). The License box says "Local mode" and shows no warnings. The first signed answer from the store ends it for good. Licenses > Integrate adds `"local_mode": "full"` to the file.
- **System report with an opt-out (drop-in client and SDK 1.1.2):** the update check now sends a system report so problems can be reproduced: always whether the plugin is active and licensed and the WordPress and PHP versions; unless the site's administrator ticks **Send only the minimum** in the License box (one choice for every plugin on the site), also the web server, database, memory limits, language, multisite, theme and parent theme, and the other active plugins with their versions. No names, emails, users or content. The License box explains what is sent. **Licenses > Installations > Sites** shows each site's last report (with a Find box); reports are deleted 90 days after a site's last check, and Tools > Export / Erase Personal Data include the reports of a license's sites. The Integrate page's External services text and the privacy policy text say so.

- **Prices are set on the license server.** Each plan, and each product's built-in paid plan, has a **Price**. Saving Licenses > Settings puts it on the plan's WooCommerce product, so the price is typed in one place. A priced plan without a WooCommerce product gets a new virtual product, saved as a draft (nothing goes on sale until it is published). Later price changes made in WooCommerce are put back, and the product screen says where the price is set. WooCommerce Subscriptions products also get the subscription price and billing period from the plan's term. Sale prices, coupons and taxes stay WooCommerce's; an empty price leaves WooCommerce's own price alone, as before. `cielo-license.json` and Licenses > Integrate carry `price` too.

### Changes
- **Products and Plans are easier to fill in.** Licenses > Settings shows each product and each plan as a card instead of a long table row. A closed card sums up its settings on one line; opened, its fields are in labeled groups (Basics, Free licenses, Paid licenses and sites, Updates, Sites without a license, Ending support) in columns that fit the window, each with its explanation under it and every choice of a drop-down explained. Dates use a date picker, plan Includes are tick boxes, and a plan's plugin is picked from a list. Open all / Close all buttons, and a closed card opens by itself when one of its fields needs fixing. The instructions are lists instead of paragraphs.
- **One sign-up page for every product, and "slug" explained.** The first product field is now *Product ID (slug)*, with an explanation that "slug" always means this ID (usually the plugin's folder name). Each product card shows its ready-to-copy shortcode (`[cielo_license_signup product="acme-widgets"]`) with a Copy button. New setting Store > **Sign-up page**: a page with just `[cielo_license_signup]` shows each product's form at its own address, such as `/sign-up/acme-widgets/` (or `?cls_product=acme-widgets` with plain permalinks), so every sign-up page looks the same; the page alone lists the products that give free licenses now.
- **Buttons on customer pages** keep their white text inside text with links (the Buy button on a closed sign-up page was brand-colored on brand color).
- **Help everywhere.** Every section of the admin screens has a Help link to its part of the guide (docs/GUIDE.md), each Licenses screen has a Help tab (top right) listing the guide sections for that screen, and the Licenses menu has a Help guide item. The filter `cls_help_url` points the links at another copy of the guide. The guide explains every product and plan field in detail, with new sections for Installations and the system report.
- **A brighter look for customers.** My licenses (`[cielo_my_licenses]`) is now a dashboard: a colored banner with the customer's licenses, licenses getting updates and sites in use, then a card per license with a status (Active, Ends soon, Ended, Turned off), the plan, what it includes, the key with a Copy button, the update date, a meter of sites used out of those allowed, and a Free this site button per site. The sign-up form, the sign-in form and the Get license confirmation pages share the same look, with colorful gradient buttons. The styles live in `assets/frontend.css`, load only on pages with a shortcode, and sit under `.cls-ui`; a theme can change the colors with the `--cls-*` variables (for example `.cls-ui { --cls-brand: #6d28d9; }`).
- **Customer pages match the store's site.** New **Licenses > Settings > Customer pages**: *Match this site* (the default) takes the colors from the site logo (or site icon), then the theme's button, link and palette colors (block themes) or Customizer colors (classic themes), and falls back to green and brass; or pick a preset (Green and brass, Ocean, Violet, Sunset, Forest, Graphite); or choose two colors of your own. A preview shows the result. Colors are adjusted where needed so button text stays readable, each product's card gets a shade near the main color, and fonts always follow the theme. The Get license confirmation pages use the same colors. Found colors are kept for a day and looked at again when the theme, logo or Customizer colors change. Saved in the option `cls_look` (included in Setup's settings download).
- **Free licenses no longer make an account.** The sign-up form and Get license keep only the email on the license (and the news choice, if ticked), send no "choose a password" email, and the form no longer asks for a name. The key email explains how to move a license (Deactivate on the old site, or choose Move when activating). Paid orders still use the buyer's account, ready for the planned customer portal. Free licenses made before this keep their accounts.
- **Deactivating the plugin stops its background jobs** (renewal reminders and the Cloudflare address refresh); they start again when it is turned back on. Licenses, settings and tables are always kept.
- **Ready for translation:** the plugin ships `languages/cielo-license-server.pot` and loads translations from its `languages` folder (or `wp-content/languages/plugins/`). `bin/make-pot.sh` rebuilds the template.

### Fixes
- **Security: the signing key can leave the database.** Anyone with the signing key can sign answers and point every client plugin at an update, and by default it was kept in the database, so any database backup or leak carried it. Licenses > Setup's step is now **Back up the signing key and keep it out of the database**: download the key backup, add its `CLS_SIGNING_SECRET` line to wp-config.php, then press **Remove the copy in the database** (after ticking that the backup is kept safe). The button removes nothing unless wp-config.php holds the very same key. A key in wp-config.php that differs from the one this store used before, or that is not a valid key, is flagged on every admin screen, because client plugins would refuse every answer. **Tools > Site Health** shows where the key is kept.
- **Security: only administrators see licenses.** Licenses used the same permissions as posts, so authors and contributors could see the Licenses list (with each owner's email) and editors could open any license, see its key, and trash it, which stopped it working. Licenses now have capabilities of their own (`edit_cielo_licenses` and the rest), given only to users who can manage options. A store that wants a support role to manage licenses can name another capability with the new filter `cls_license_capability`. Settings, Setup, Installations and Integrate still need an administrator. Nothing is saved in user roles.
- **Rate limits reset on time, and busy hosts are no longer held off.** A limit's 10 minutes restarted with every call, so an address that kept calling stayed counted until it went quiet. Each window now starts with the first call and ends 10 minutes later. Managed hosts send many sites from one address, so calls with a known key or no key may now make 600 calls per 10 minutes from one address (was 120); each site and each key keep their limit of 60, and unknown keys keep 120 per address and 30 an hour before that address waits. The new filter `cls_rate_limits` changes the numbers.
- **Privacy policy text:** the text suggested in Settings > Privacy now says what is kept for sites without a license (domain, plugin, version, time of the last check) and that it is deleted 90 days after a site's last check.
- **Installations:** says that the count of sites without a license is an estimate, since anyone can send such a check, and when those sites are forgotten.
- **An ended license no longer loses updates that sites without a license get.** With *Sites without a license: Can update* (the default since 1.4.1), a site whose license had ended, been revoked, was not active on that site, or whose plan leaves out updates got no update at all, while a site with no license got it. Those sites now get the same update as a site without a license. With *See new versions* or *Nothing*, nothing changes.
- **Drop-in client and SDK (1.1.1):** install any update the server's signed answer gives (it already decides which sites may update), and say "This license has ended. The plugin keeps working and still gets updates." when that is the case. Plugins should ship the new copy; older copies still get updates without a license, but not with an ended one.

### Upgrading
- Install this version by hand (upload the zip under Plugins > Add New): 1.4.1 and older have no updater. From 1.4.2 on, updates appear in Dashboard > Updates.
- Authors, contributors and editors no longer see the Licenses menu. To let another role manage licenses, use the filter `cls_license_capability` (for example, return `edit_others_posts` for editors).
- Adds the table `{prefix}cls_reports` (data version 4), created on the first page load after the update.

## 1.4.1 (2026-12-19)

Licenses are optional by default: every site can update, and sites without a license are still counted as installations.

### New
- **The store decides what each plugin's License box offers:** every signed answer now carries the product's offers (Get license while the free window is open, Buy a license when a plan is sold through WooCommerce, the Buy page link) and its *Sites without a license* setting. The drop-in client shows its buttons and its no-license wording from them, so switching a product between free and paid, or making a license optional, needs no plugin release. A new product setting, **Features without a license** (*Work fully*, the default, or *Need a license*), travels the same way; the client's `features_unlocked()` follows it, and a plugin that has never heard from the store always works fully. Plugins already shipped keep working: the offers have their own second signature (`signature2`), and the first is unchanged. Details: https://gitlab.cielocloud.dev/lab/cielo-license-server/-/blob/main/docs/API.md
- **Drop-in client:** with *Sites without a license: Can update*, the License box says "No license yet. The plugin works and gets updates without one; a license is optional." instead of "a license brings updates".
- **Add licensing to a plugin in two lines:** Licenses > Integrate gives you the SDK folder and the product's `cielo-license.json`, with this store's address, fallback and public key already in it. The plugin adds `require_once …/cielo-license/cielo-license.php;` and `cielo_license_register( __FILE__ );` and gets an "Add license" link on the Plugins screen, a License page and updates. Nothing to rename: when several plugins ship the SDK, the newest copy is loaded once. `cielo_license_uninstall( 'slug' )` frees the license on delete. Guide: https://gitlab.cielocloud.dev/lab/cielo-license-server/-/blob/main/sdk/README.md
- **Staging copies and moving a license:** when a site is copied or moved, the plugin's License box offers **Move the license here** (frees the other site) and **This is a staging copy** (updates for 14 days without using a site; up to 3 at a time per license). Both need the saved email and key. The license screen lists staging copies.
- **Renewal reminders:** the owner gets an email 30 days and 7 days before a license's updates end, with the product's Buy page (or My licenses). Licenses > Settings > Renewal reminders: paid licenses (default), every dated license, or off. Lifetime licenses never get one; a renewed license is reminded again before its new date.
- **Requirements and release notes:** update answers carry the release's *Requires at least*, *Requires PHP* and *Tested up to* (from `readme.txt` at the release tag, or `requires`, `requires_php`, `tested` in latest.json) and its notes (the GitHub release text, or `changelog`). The client fills WordPress's **View details** with them, and WordPress itself holds back an update the site can't run. The site's own PHP and WordPress versions are never sent.
- **Several plugins, one call:** plugins that use the SDK on the same site ask for their updates together (`update-many`, up to 20), each answer signed for its own plugin as before.
- **Set up a product from GitHub:** paste a plugin's GitHub link in Licenses > Settings and the server reads `cielo-license.json` from the repo, filling in the product row and its plans for you to check and save. Private repos work with the GitHub token saved in Settings. Adding a product by hand still works as before. Example file: https://gitlab.cielocloud.dev/lab/cielo-license-server/-/blob/main/examples/cielo-license.json
- **Active installations include sites without a license:** Licenses > Installations now counts every site that checks in, licensed or not, with the part without a license on its own line. Plugins with the drop-in client from 1.4.0 already ask the server every 12 hours without a key; each of those checks is now recorded (site address, plugin, version, server address and time only; no key, email or IP address). A site that later gets a license is counted once. Sites not seen for 90 days are removed.
- **Works without a license by default:** every product's **Sites without a license** setting now defaults to *Can update*, so plugins update like free plugins and licenses stay optional. Choose *See new versions* or *Nothing* per product to keep updates for licensed sites.

### Upgrading
- Adds the table `{prefix}cls_sites` (data version 3), created on the first page load after the update.
- Products set to *Nothing* for sites without a license (the 1.4.0 default) switch to *Can update*. Products set to *See new versions* keep it.

## 1.4.0 (2026-12-18)

Updates: the license server decides where plugins get them, and never has to host the zip.

### New
- **Updates from, per product:** GitHub releases (the default: the plugin downloads the newest release straight from GitHub), another host (a latest.json address), or this server (a one-hour link, for private zips). The plugin follows the server's signed answer and never picks a source itself; only sites whose license includes updates are told where to download.
- **Betas:** sites running a beta or release candidate also get newer GitHub pre-releases (or the latest.json `beta`) and then the final release. Per product: sites running a beta (default), every site, or no one.
- **Sites without a license:** per product, they get nothing (default), see new versions without being able to install them, or can update like a free plugin.
- **Subscriptions:** WooCommerce Subscriptions renewal orders renew the same key from its end date, so a yearly or monthly plan keeps updates and support going.
- **Support** can be included in a plan, next to updates, templates and add-ons.

### Upgrading
- Products saved before this version get their updates from GitHub, with nothing for sites without a license. Choose *This server* under Updates from to keep the old one-hour links.
- Plugins need the updated drop-in client (`examples/license-client/`) to follow GitHub and latest.json pointers. Older clients get no download from products set to GitHub or another host. Without a saved license the client now asks the server once every 12 hours, without a key.

## 1.3.0 (2026-12-18)

Get license: plugins can get their license with one click.

### New
- **Get license button in the plugin:** the site owner clicks Get license, confirms the email from the link the store sends, and the license turns on by itself. Nothing to copy or paste. The link opens a page with a Confirm button, so mail scanners can't confirm for anyone, and it works once, for 24 hours.
- **One free license per site:** a site that already has a free license under another email is refused until it is deactivated or freed under My licenses. Local and test sites are not held to it. The sign-up form's limits apply too.
- **Buy a license from the plugin:** opens your WooCommerce checkout with the plan in the cart and the email filled in; once the order is paid, the key comes back to the plugin by itself.
- **Drop-in client:** Get license (on by default, `free_button`) and Buy a license (`buy_button`) in the License box; the key field moves under "Already have a key?".

### Under the hood
- New API calls `claim`, `claim/status` and `claim/verify` (docs/API.md); action `cls_order_licenses` when a paid order makes licenses. Tests: API 128 checks, WooCommerce 30, client 34.

## 1.2.0 (2026-12-18)

Ready for launch on cielocloud.org and for paid sales.

### Security
- **Keys for one plugin no longer unlock another through older clients.** Calls without a product (1.0.x clients) count as the product chosen in Settings > Product for older clients; upgrading sets it from your 1.0.2 licenses.
- **Guessing keys is really slowed now:** after 30 unknown keys in an hour, that address waits.
- **Rate limits behind Cloudflare or a proxy:** Settings > Visitor address from takes the visitor's address from CF-Connecting-IP, trusted only on requests from Cloudflare's published addresses (refreshed weekly), or from your own proxy's header, trusted only from the addresses you list. Off by default.
- **Limits per site and per license key** as well as per address, so one busy site or key never holds off others.
- **Cloudflare rate limiting rule:** Settings explains how to add one in front of the license API after install.

### New
- **Licenses > Setup:** the go-live steps with a done / to do mark on each, the public key with a Copy button, Check the address, Send a test email, Download the signing key (as a wp-config.php line) and Download all licenses (JSON, no secret).
- **Local and test sites are free:** localhost, .local, .test, .example and IP addresses don't use up a license's one site.
- **Plans:** several license types per plugin (lifetime, yearly, free, templates, add-ons), each with its WooCommerce product, term, sites and what it includes. Answers tell plugins the plan and what it includes; updates only for plans that include them. Buying a yearly plan again near or after its end renews the same key from its end date; refunding puts it back.
- **Signed answers:** every answer to client plugins is signed with the store's Ed25519 key, and update answers include the zip's SHA-256, so plugins can refuse anything that did not come from this server. The public key is on Licenses > Settings and at `public-key`.
- **License API address:** a setting for a dedicated address (such as a licenses subdomain) that client plugins call; download links follow it.
- **Active installations** (Licenses > Installations): licensed sites that checked in during the last 7 and 30 days, per plugin, by version and by the server address they called. Local and test sites counted apart.
- **History on the license screen:** when each site last checked in, and every activation and freed site (no IP addresses kept).
- **Privacy tools:** Tools > Export and Erase Personal Data cover licenses, sites, history and news consent; suggested privacy policy text.
- **Guest buyers get an account** to manage their licenses, with a choose-password email.
- **One license per unit bought;** all keys on the receipt and in the order emails.
- **Refunds and cancellations take licenses back:** new licenses are revoked and their sites freed; a renewed license goes back to how it was. The order notes list the keys.
- **Buy page per product:** once free licenses end, the sign-up page links to it.
- **Updates keep working when GitHub doesn't answer:** the last release seen is used. Optional GitHub token in Settings.

### Documentation
- **Guide for plugin developers** (docs/GUIDE.md): set up a store, add products, give out licenses, add licensing to a plugin, publish releases, day-to-day tasks and troubleshooting.
- **Drop-in client** (examples/license-client/): a License box and WordPress update checks to copy into a plugin, tested against the server.
- **Product website draft** (docs/index.html), not published.

### Under the hood
- CI: PHP lint on 7.4 and 8.4, the API tests (105 checks), the WooCommerce tests (25 checks), the drop-in client tests and a check that the website shows the plugin's version.

## 1.1.0 (not released on its own; included in 1.2.0)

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

Quentin's first version: license posts, `verify` endpoint, WooCommerce keys for one product.
