# Cielo License integration standard

How every software product that uses Cielo License Server must integrate with it, so that one change on the server works for every product at once.

| | |
| --- | --- |
| Standard version | 1 (2026-12-22) |
| Applies to | WordPress plugins using SDK 1.2.5 or later (1.2.6 is the current one) with a store on Cielo License Server 1.4.x. Software that is not a WordPress plugin follows section 13. |
| Owner | Quentin. Changes go through a merge request on `lab/cielo-license-server`. |
| Related | [GUIDE.md](GUIDE.md) (setting up a store and products), [../sdk/README.md](../sdk/README.md) (the SDK), [API.md](API.md) (the wire protocol) |

The words **must**, **must not**, **should** and **may** mean what they say: a product that breaks a *must* is not integrated, a *should* needs a reason written in the product's own docs.

Each rule is marked:

- **Now**: the SDK and server already do or allow it. Follow it today.
- **Planned (phase X)**: decided, not built yet (phases are in the roadmap of the [plan doc](https://claude.ai/artifact/MAeoTvzG9E9Vz8n88cbz4Z)). Design for it now so the product needs no rework, but the test kit won't check it until it ships.

## 1. Principles

1. **The server decides, the product follows.** Terms, plans, trials, where updates come from, betas, what sites without a license get and what is sold are settings on the store. They reach every installed copy in signed answers within about 12 hours, without a product release. A product never hard-codes a business rule the server can send.
2. **One client.** Only the shared SDK talks to the license server. Product code asks the SDK; it never calls the API, reads the license option, or keeps its own copy of the license state.
3. **A license brings updates and premium features; it never takes the product away.** Stopping the whole product is never a default. By default every product works fully without a license and the server just counts installations.
4. **Never wait on the server.** No page a visitor or admin opens waits for the license server.
5. **Signed or nothing.** Only an answer signed with the store's key, for this site, counts. An unsigned or wrongly signed answer is treated as an outage, never as a refusal.
6. **An outage never takes away what a site already had.**
7. **Say what is sent.** Every product discloses the license server and what it sends.

## 2. What the product ships

A conforming WordPress plugin has these files. **Now** unless marked.

```
acme-widgets/
├─ acme-widgets.php          main file: Update URI header + two lines (section 4)
├─ cielo-license.json        from the store's Licenses > Integrate page (section 3)
├─ cielo-license/            the SDK folder, unchanged (from Licenses > Integrate)
│  ├─ cielo-license.php
│  ├─ class-cielo-license-sdk.php
│  ├─ class-cielo-license-client.php
│  └─ README.md
├─ uninstall.php             frees the license (section 9)
└─ readme.txt                External services text (section 10); Requires at least, Requires PHP, Tested up to
```

Rules:

- **Must** ship the `cielo-license/` folder exactly as the store hands it out. No edits, no renames, no forks, no moving files out of it. **Now**
  - Why: every plugin on a site registers its copy and only the newest copy's code runs, so a changed copy would change every other plugin on that site too.
- **Must not** ship its own license client, or a renamed copy of `class-cielo-license-client.php`, next to the SDK. (Plugins integrated before the SDK, with their own copy of the client, move to the SDK in their next release.) **Now**
- **Must** keep the SDK no older than the oldest version the store supports (stated on Licenses > Integrate, which also shows the SDK versions your sites run). **Now**

## 3. `cielo-license.json`

Download it from the store's **Licenses > Integrate** page for the product and put it next to the main plugin file. **Now**

The plugin reads only three parts of it; the other fields are the store's (Settings > Products > *Set up a product from GitHub* reads the same file back) and the plugin ignores them.

| Field | Read by the plugin | Rule |
| --- | --- | --- |
| `slug` | yes | The product slug on the store. **Must** be lower case letters, digits and `-` only, and **should** equal the plugin's folder name. Never changes once released. |
| `name` | yes | The product's name as people see it. |
| `client.servers` | yes | License API address first, then fallbacks. **Must not** be edited by hand; download the file again instead. |
| `client.public_keys` | yes | Key id => public key. Written in, **never fetched**. When the store replaces its key, ship a release with both keys before the old one is retired. |
| `client.get_url`, `client.free_button`, `client.buy_button`, `client.buy_plan` | yes | Used only until the plugin has heard from the store; after that the store's signed offers decide. |
| `client.license_page` | yes | `false` when the plugin shows the License box on its own page (section 6). |
| `client.premium_features` | yes | The feature keys the product gates (section 5). Set them on the product's card (*Premium features*) or here, and *Set up a product from GitHub* reads them back. **Now** (SDK 1.2.4) |
| `client.premium_off` | yes | One sentence for the site's administrator: what "premium features off" means for this product. The License box shows it while they are off. **Now** (SDK 1.2.4) |
| `client.local_mode` | yes | `full` (default) or `free`: behaviour on local sites that never reached the store (section 7). **Now** (SDK 1.1.2) |
| `client.closed_off` | yes | Only for a product with no free use: one sentence, what "the plugin has stopped" means for it, after a license or trial ends (section 7) or under the closing protocol (section 8a). A product that sets it **must** ask `cielo_license_stopped()` (section 5). **Now** (SDK 1.2.5) |
| `features` | yes | Only for a public site that has not reached the store in its first 7 days (section 8); after that the store's answers decide. **Now** (SDK 1.2.5) |
| everything else (`plans`, `unlicensed`, `trial_days`, `grace_days`, `ended`, `betas`, `updates_from`, …) | no | The store's settings. Change them on the store, not in the plugin. |

Example of the `client` block:

```json
"client": {
  "servers": ["https://licenses.example.com/wp-json/cielo-licenses/v1/", "https://shop.example.com/wp-json/cielo-licenses/v1/"],
  "public_keys": { "ad7c779d16052891": "…" },
  "premium_features": ["templates", "export-pdf"],
  "premium_off": "Premium screens are hidden; data made with them stays readable.",
  "local_mode": "full"
}
```

- **Must** be committed to the product's repository at the same path, so the store can set the product up from it. **Now**
- **Must not** hold license keys, Support ends dates or secrets. **Now**

## 4. Registering

In the main plugin file, at the top level (not inside a hook):

```php
/**
 * Plugin Name: Acme Widgets
 * Version:     1.0.0
 * Update URI:  https://shop.example.com/acme-widgets
 */

require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register( __FILE__ );
```

- **Must** have an `Update URI:` header on the store's domain, so WordPress.org never offers another plugin with the same folder name as an update. **Now** (The `--wporg` build of a product listed on WordPress.org leaves out the SDK and the header; section 11.)
- **Must** call `cielo_license_register( __FILE__ )` once, from the main plugin file. **Now**
- **Must** get the client only with `cielo_license( 'slug' )`, from `plugins_loaded` at priority 2 or later, or a later hook (`init`, `admin_init`). Before that it returns `null`; code must handle `null` as "no answer yet" (section 7). **Now**
- **May** override a `cielo-license.json` value with the second argument of `cielo_license_register()`. Overrides **must not** change `servers` or `public_keys` in a release build. **Now**

## 5. Gating premium features

A *premium feature* is anything that needs a license under some product setting. Everything else is core and **must not** be gated.

**Now** (SDK 1.2.4): one call per feature. It reads the last signed answer and makes no request, so it is cheap to call on every page:

```php
if ( cielo_license_allowed( 'acme-widgets', 'export-pdf' ) ) {
	// Show and run the PDF export.
}
```

It says yes while the product's *Features without a license* is *Work fully* (the default) and while this copy has never heard from the store. When the store says *Need a license*, it says yes only with a valid license on this site. The keys `templates` and `addons` also need a plan that includes them; every other key needs only the license. A key that is not in `premium_features` follows the same rule and is reported as a mistake with `WP_DEBUG`.

The store can leave single features free, give new sites a free trial, and say what happens once a license or trial ends. The call in the plugin stays the same. **Now** (SDK 1.2.5)

A product with no free use, which declares `client.closed_off`, also asks whether it must stop altogether, on `plugins_loaded` at priority 2 or later (always false for any other product):

```php
add_action( 'plugins_loaded', function () {
	if ( cielo_license_stopped( 'acme-widgets' ) ) {
		return; // The SDK tells the administrators why. Keep a way to export or delete the site's data.
	}
	// Start the plugin.
}, 10 );
```

**Now** (SDK 1.2.5)

Before SDK 1.2.4 the same question was `cielo_license( 'acme-widgets' )->features_unlocked()`; it still works.

Rules:

- **Must** ask the SDK at the point of use, every time. **Must not** cache the answer in its own option, transient or constant, and **must not** read the `<slug>_license` option. **Now**
- **Must** gate each premium feature both where it is shown (menu, button, block) and where it runs (REST route, AJAX handler, cron job, CLI command). Hiding a button is not enough. **Now**
- **Must** list every feature key it gates in `client.premium_features`, and use only those keys. Keys are lower case with `-`, and never change meaning once released. **Now**
- **Must** keep data made with a premium feature readable, exportable and deletable when the feature is off. Only creating and changing more of it may stop. **Now**
- **Should** sell paid functionality as a separate add-on plugin on a free, license-optional core plugin. When an add-on's license ends, only the add-on changes. Name the core plugin in the store's *Add-on of* field so its License box lists the add-on. **Now**
- **Must** treat library templates and content (`item_data()`) as data: escape them, never run them. Install library items only on a click, after a capability and nonce check. What is installed stays when a license ends. **Now** (SDK 1.2.5)
- **Must not** nag. One line in the License box and, at most, one dismissible admin notice per state change. **Now**

## 6. The License box

- **Must** show the SDK's License box to administrators: either the SDK's own License page (the default, with a **License** / **Add license** link on the Plugins screen) or `cielo_license( 'slug' )->render_box()` on the product's settings page with `license_page => false`. **Now**
- **Must not** build its own key form, status text, Get license or Buy buttons. Every word and button in the box comes from the SDK and the store's signed answer, so the store can change offers, prices, trials and terms for every product at once. **Now** (trial, usage terms, plans with prices and *Manage my subscription*: SDK 1.2.5)
- **Must** show it only to users who can `manage_options`. **Now** (the SDK does this)

## 7. Behaviour in each state

Every product **must** say, in its own docs before its first release with a premium feature, what it does in each state. The store's product settings choose between the modes; the product only defines what "premium features off" means (`client.premium_off`, or `client.closed_off` for a product with no free use) and what local mode allows (`client.local_mode`). `cielo_license( 'slug' )->state()` names the state.

| State | Who decides | Default | Status |
| --- | --- | --- | --- |
| New install, no answer yet (first 7 days) | The SDK | Full functionality | **Now** (7 days: SDK 1.2.5) |
| Answer received, no license | Store: *Features without a license* | Full (until a product is switched to paid) | **Now** |
| Free trial running | Store: *Free trial (days)* | Full; the License box shows days left | **Now** (SDK 1.2.5) |
| License ended, grace days running | Store: *Grace days after a license ends* | Full, for what the license's plan included; the License box names the last day | **Now** (SDK 1.2.5) |
| Trial or license ended | Store: *After a license or trial ends* | As without a license; updates follow *Updates without a license* | **Now** (choice per product: SDK 1.2.5) |
| License revoked (refund, chargeback) | Store | Same as no license | **Now** |
| Local mode (local domain, private IP, store unreachable) | The product's `client.local_mode` | Developer's choice, default full | **Now** (SDK 1.1.2) |
| Store closed (the closing's day has come) | Store: `closing` instruction (section 8a) | Not closed; `usable` unless the store says otherwise | **Now** (SDK 1.2.5) |
| Public site that never reached the store, after 7 days | `features` in `cielo-license.json` | Full; premium features off when the file says `licensed` | **Now** (SDK 1.2.5) |

"Stops working" **must never** be a product's default, and a product **must not** switch off core features in any state, except one that declares `client.closed_off`, once `cielo_license_stopped()` says so.

## 8. Network, timing and outages

The SDK does all of this; a product **must not** work around it.

- **Must not** call the license server from product code, or force a check on a page load. **Check now** in the License box is the only manual trigger. **Now**
- Checks run with WordPress's own update check (WP-Cron, or the Updates screen), at most every 12 hours per site; when several products on a site use the SDK, they ask in one call. **Now**
- No page waits for a check. When the last answer has run out, a page shows the last one known and has WP-Cron ask; where WP-Cron does not run (an event more than an hour late), the check runs once the page has been sent. Each address gets 5 seconds. Only what an administrator clicks waits for the store, up to 15 seconds an address: Get license, Activate, Deactivate, Check now, Check for updates, Check again and installing an update. **Now** (SDK 1.2.4)
- "Unreachable" means a network error, a timeout, an HTTP 5xx, or an answer that fails the signature check. A signed refusal (`invalid`, `revoked`, `expired`) is an answer. **Now**

| Situation | What happens | Status |
| --- | --- | --- |
| One address down | The SDK tries the other addresses in order (the store's signed list, then those in `cielo-license.json`), on network errors, 5xx and bad signatures only, never on a refusal | **Now** (signed list: SDK 1.2.5) |
| Had a signed answer, now unreachable | Keeps that answer: licensed stays licensed; signed end dates still apply on their day | **Now** |
| Unreachable for more than 30 days | Same, plus a notice in the License box with **Check now**; features never switch off for this reason | **Now** |
| Updates while unreachable | What the last signed answer allowed stays offered and installs, for up to 30 days, when it comes from GitHub or another host: the same checksum and release signature checks apply. A signed refusal, an end date that has passed, or an answer for another site allows nothing. Zips from the store itself wait for the store. | **Now** (SDK 1.2.6; before it, no update installs) |
| The store holds a release back (its zip was replaced under the same version) | No download; the SDK tells the administrator why | **Now** (SDK 1.2.6) |
| *Check for updates* when the newest version is not known (no such product on the store, no release found, GitHub without an answer, a store that names no version) | Never "up to date": the SDK says that it could not tell, and why | **Now** (SDK 1.2.7, server 1.4.11) |
| Never reached, first 7 days | Full; retries at 1 hour, 6 hours, then every 12 hours | **Now** (SDK 1.2.5) |
| Never reached, after 7 days, public site | As `features` in `cielo-license.json` says (full by default); applies the store's answer as soon as one arrives | **Now** (SDK 1.2.5) |
| Never reached, local mode | `client.local_mode`; no notices | **Now** (SDK 1.1.2) |
| Store closes, a product is retired, or the server moves | The closing protocol (section 8a) | **Now** (SDK 1.2.5) |

Local mode, as the SDK applies it: the site's address is a local domain (`localhost`, an IP address, or a name ending in `.localhost`, `.local`, `.test`, `.example`, `.invalid`, `.lan`, `.internal` or `.home.arpa`), the site runs on a private or loopback IP address, its last call to the store failed, and it has never had a signed answer. The first signed answer ends local mode for good; after that the outage rules above apply. `cielo_license( 'slug' )->local_mode()` says `full`, `free` or `''` (not in local mode), and `features_unlocked()` already follows it.

### Addresses, backups and other stores

- Products trust the store's **signing key**, never an address. Any address that gives an answer signed with that key is the store. **Now**
- The store's signed `servers` list (its server first, then its backups) updates the addresses a site asks, without a release. The addresses in `cielo-license.json` stay as the last resort, and a list without a signature is ignored. **Now** (SDK 1.2.5)
- A license key is not tied to where it was sold. One store can have several shops on other sites sell its licenses; a product **must not** show, check or assume which one, and **must** link customers only to what the store sends (`plans`, `buy_url`, `account`). **Now**
- A server that passes calls on **must** hand the store's signed answers over unchanged. It never signs for the store. **Now**

## 8a. Closing protocol

Every product supports a closing instruction, so the store can put all its products into a known final state before it stops answering: the store closes, a product is retired, or the server moves. The product stays locked in that state until the server answers again with a new configuration. **Now** (SDK 1.2.5): the SDK does all of it, a product only declares its final-state behaviour. The store announces it under Licenses > Setup > *Close or move the store*.

| Part | Requirement |
| --- | --- |
| Instruction | Part of the signed terms of every answer: `closing`, with an effective date and a final state, `usable` (every feature on, license or not) or `unusable` (premium features off, or the plugin stops), plus a message for the site admin. The signature covers it, so nobody else can send it. |
| Scope | One product, or every product at once (store-wide). |
| Notice | Sent at least 30 days before the effective date; the store refuses an earlier day. From the first answer that carries it, the License box shows the date, the final state and the message. Before an `unusable` closing, administrators also see it on the Dashboard and Plugins screens. |
| On the effective date | The product applies the final state and locks it. No local rule, trial, expiry or 7-day window changes it. An unreachable server is expected, not an error: no 30-day notice, no retries every 12 hours, one check a week. **Check now** stays in the License box. |
| Unlocking | Only a new signed answer from the server, with a configuration that cancels or replaces the closing. |
| Cancelling before the date | The server stops sending `closing`; the next signed answer clears the notice. |
| Updates | None after the effective date. A final release has to go out before it. |

A product that never receives a closing instruction follows the outage rules in section 8.

### Moving to another license server

The store can also name a **successor**, the server that takes over, with or without a closing. **Now** (SDK 1.2.5). Products trust the store's signing key, not its address, so a move signed with the current key needs no emergency release; the old server stays on until every active installation has moved.

1. **Set up the new server.** The old server exports licenses, plans, product settings and installations (Licenses > Setup > Backup and restore > *Download a backup of all licenses*); the new server imports them with *Restore licenses* (dry run first, keys kept, nothing overwritten; tick the box that adds the products). It keeps the same signing key, or, if it gets a new one, the announcement carries the new public key and key id, vouched for by the current key.
2. **Register the new domain with active installations.** From the notice onward, the old server's signed answers carry `successor` (address, public key and key id when it changes, effective date). Each installation saves the new address and, from the effective date, asks it first, with the old address as its fallback. The old key stays trusted only for answers dated before that day.
3. **Ship the new address in the next release of every product.** Download `cielo-license.json` again from the new server's Licenses > Integrate (new address first, plus the new key if there is one) and release every plugin and software product with it.
4. **Watch Installations.** Licenses > Installations shows each site's version and the server address it called. The old server's Setup page counts the installs that still check in there.
5. **Turn the old server off** only once every active installation is on a release with the new address. Until then it keeps answering.
6. Before the effective date, a later signed answer from the old server can cancel or replace the successor.

A site still on an old release that never got the successor notice keeps its last state (section 8) and moves when it installs the release from step 3.

Rules for products:

- **Must not** override, shorten or work around a received `closing` or `successor`, and **must not** pin the server address or key in code (section 4), so the SDK can follow a move.
- **Must** ship the new `cielo-license.json` in its next release once a move is announced. **Now**
- **Must** declare what `unusable` means for it (`client.premium_off`, or `client.closed_off` for a product with no free use) before its first release with a premium feature. Even when the plugin stops, the site owner **should** still be able to export or delete their data. **Now**

## 9. Updates and releases

- **Must** install updates only from the signed `package` the store names (GitHub releases, another host's `latest.json`, or the store itself), checked against the store's pinned SHA-256 (`package_sha256`), or GitHub's digest or the latest.json `sha256` for a newer beta. A zip with no checksum is refused. The SDK does this; a product **must not** ship a second updater for the same plugin. **Now**
- **Should** sign its releases with its own release key and carry the public half in `release_keys` (GUIDE section 7, *Sign your releases*), so a zip uploaded by someone else is refused; **must** refuse an unsigned release when the store's pointer says `#signed`. The SDK does this. **Now** (1.4.3)
- The release zip's top folder **must** be the plugin's folder name (`acme-widgets/acme-widgets.php`). **Now**
- With *Updates from: GitHub releases* (the default), the zip **must** be the **first asset** of a public GitHub release, tagged `vX.Y.Z` (or `X.Y.Z`). Betas and release candidates (`vX.Y.Z-beta.N`, `-rc.N`) **must** be marked as pre-releases. **Must not** use `-preview` or other suffixes that PHP's `version_compare` sorts after the final release. **Now**
- `Version:` in the main file **must** match the tag. **Now**
- `readme.txt` **must** keep `Requires at least`, `Requires PHP` and `Tested up to` current: the store reads them at the tag and WordPress holds back the update on sites that can't run it. The release text is the **View details** changelog. **Now**
- **Must** free the license when the plugin is deleted, in `uninstall.php`. **Now**

  ```php
  require_once __DIR__ . '/cielo-license/cielo-license.php';
  cielo_license_uninstall( 'acme-widgets' );
  ```

- Tell the store when the plugin is turned off or deleted, so it is not counted as in use. **Now** (SDK 1.2.5): the SDK does it, no product code needed. It sends the domain, slug, version and what happened, no key, and nobody waits for it.

## 10. Privacy and disclosure

- **Must** paste the **External services** text from Licenses > Integrate into `readme.txt`, under `== External services ==`, and keep it current when the store's address or *Updates from* changes. **Now**. Today it says: the store's license server is contacted on Get license, Activate, Deactivate, when something from the store's library is installed, when the plugin is turned off or deleted, and about twice a day with WordPress's update check; it receives the license key and email once saved, the site's domain (on a multisite network where the plugin is turned on for the whole network, the main site's domain too), the plugin's slug and version, and with the update check the system report below; update downloads come from GitHub (or the named host), which receives an ordinary download request; with a link to the terms and privacy page.
- **Must not** send anything else to the store, or to any other service for licensing or analytics. **Now**
- System report (WordPress, PHP, web server, database, memory limits, language, multisite, theme, parent theme, other active plugins) sent by the SDK with the update check, with a disclosure in the License box and the admin's *Send only the minimum* opt-out (one choice per site, for every plugin using the SDK). The minimum (domain, slug, version, active, licensed, key, WordPress and PHP versions) is always sent. No names, emails, users or content. **Now** (SDK 1.1.2; from 1.2.4 the full report also names the SDK version the plugin ships): a product **must not** collect any of this itself.

## 11. WordPress.org builds

A product listed on WordPress.org **must** ship a second build without licensing: no `cielo-license/` folder, no `cielo-license.json`, no `Update URI:` header, no calls to `cielo_license*()` (guard them with `function_exists( 'cielo_license' )`), and no External services text about the store. WordPress.org's own updates apply to that build. **Now**

## 12. SDK versions and compatibility

The server and the SDK keep this promise, so products don't have to release in step with the store:

- New answer fields are optional. An older SDK ignores what it doesn't know (as the second signature `signature2` did in 1.4.1).
- The server never sends a value an older SDK can misread, and keeps answering every SDK version still in use (Licenses > Sites and Installations show which).
- Function names in `cielo-license.php` never change; new ones are only added.
- A product picks up a newer SDK by replacing the `cielo-license/` folder in its next release; it **should** do so within one release of a new SDK.

## 13. Software that is not a WordPress plugin

Themes, apps and services that can't use the PHP SDK **must** follow the protocol in [API.md](API.md) and every client rule in [GUIDE.md, "Client rules"](GUIDE.md#client-rules): address with fallbacks, Ed25519 signature check with a built-in key, signed packages only, 30-day offline grace, site moves, plans, offers from `signature2`, keyless `update` without a license, at most one check every 12 hours, freeing the license on uninstall, disclosure. An app **may** also accept offline keys (API.md, "Offline keys") for computers without internet; it **must** then check them as written there, at every start. Sections 1, 5, 7, 8 and 10 of this standard apply as written. [APPS.md](APPS.md) is the guide, with a tested client in Python to start from. The test kit (section 14) is for WordPress plugins; such a client **must** be tested against the same states before release.

## 14. Conformance

A product is integrated when it passes the checklist below before **every** release.

**Now**: run the [conformance test kit](../test-kit/README.md). `check-files.php` checks the plugin's files (marked *files* below); `play-store.php` plays a pretend store through the states of section 7 and the outages of section 8 on a test site (marked *store*). The rest is by hand.

- [ ] *(files, store)* Both parts of the test kit pass, with a probe for every premium feature.
- [ ] *(files)* `cielo-license/` identical to the store's current SDK.
- [ ] *(files)* `cielo-license.json` from Licenses > Integrate, committed; slug matches the store.
- [ ] *(files)* `Update URI:` header; two registration lines in the main file; `cielo_license_uninstall()` in `uninstall.php`.
- [ ] *(files)* No other code calls the license server, reads `<slug>_license`, or ships a second updater.
- [ ] *(store, with probes)* Every premium feature asks the SDK where it is shown and where it runs. By hand: core features are never gated.
- [ ] License box reachable by administrators; no custom key form.
- [ ] *(files)* External services text current in `readme.txt`.
- [ ] Release zip's top folder is the plugin folder; tag matches `Version:`; zip is the first asset; pre-releases marked.
- [ ] On a local test site with a key given by hand: Activate, Check now, an update shows and installs, Deactivate, delete the plugin frees the site.
- [ ] Without a license: the plugin works fully and Dashboard > Updates behaves as the store's *Sites without a license* setting says.

The kit also plays free trials, what happens after the end, the 7-day window, a closing in both final states with its lock and unlock, and a move to a successor server with the same or another key (SDK 1.2.5).

Licenses > Integrate shows, per product, the SDK version each installed plugin version ships and whether it is new enough. It comes from the full system report, so sites that send only the minimum are counted as *Not reported*. The store does not see the test kit's results.

## Summary: the musts

| # | Must | Section | Status |
| --- | --- | --- | --- |
| 1 | Use the shared SDK, never a fork | 2 | Now |
| 2 | Describe the product in `cielo-license.json` | 3 | Now |
| 3 | Ask the SDK before every premium feature | 5 | Now |
| 4 | Declare a behaviour for each no-license state | 7 | Now |
| 5 | Never block a page on the server; honour the closing protocol | 8, 8a | Now (closing protocol: SDK 1.2.5) |
| 6 | Show the SDK's License box | 6 | Now |
| 7 | Send the system report only through the SDK | 10 | Now |
| 8 | Install updates only from the signed package | 9 | Now |
| 9 | Free the license on uninstall (and report deactivation) | 9 | Now |
| 10 | Disclose it in `readme.txt` | 10 | Now |
| 11 | Pass the conformance checklist before each release | 14 | Now |
