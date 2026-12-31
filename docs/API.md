# Client API

Base: the store's **License API address** (Licenses > Settings > Client plugins), such as `https://licenses.example.com/wp-json/cielo-licenses/v1/`; without one, `https://<store>/wp-json/cielo-licenses/v1/`. Client sites `POST` JSON:

```json
{ "license_key": "CIELO-…", "email": "owner@example.com", "domain": "example.com", "plugin": "acme-widgets", "version": "1.0.0" }
```

`domain` may be a URL; the server keeps the host only, lower case, without `www.`. Every answer is HTTP 200 with a `status` (HTTP 429 with `rate_limited` after 60 calls in 10 minutes for one site or one key; from one address, 600 calls in 10 minutes with a known key or no key, 120 with unknown keys, and after 30 unknown keys in an hour that address waits. Each window is fixed: it starts with the first call and ends 10 minutes later. The filter `cls_rate_limits` changes the numbers). Behind Cloudflare, choose CF-Connecting-IP in Licenses > Settings > Visitor address from: the header is trusted only on requests from Cloudflare's published addresses (refreshed weekly from `api.cloudflare.com`). Behind another proxy, choose its header and list the proxy's addresses. Settings also explains an optional Cloudflare rate limiting rule.

Example:

```bash
curl -s -X POST https://store.example.com/wp-json/cielo-licenses/v1/activate \
  -H 'Content-Type: application/json' \
  -d '{"license_key":"CIELO-ABCDEFGHIJKLMNOPQRST","email":"owner@example.com","domain":"example.com","plugin":"acme-widgets","version":"1.0.0"}'
# {"status":"valid","expires":"lifetime","plugin":"acme-widgets","signature":{"v":1,"alg":"ed25519",…}}
```

A ready-made PHP client is in [examples/license-client/](../examples/license-client/); the developer guide is [GUIDE.md](GUIDE.md).

| Endpoint | Answers |
| --- | --- |
| `activate` | `valid` (+ `expires`: `YYYY-MM-DD` or `lifetime`, `plan`, `includes`) · `domain_limit` (+ `domain`: where it is active) · refusals |
| `deactivate` | `deactivated` · `not_active` · refusals (an expired or revoked license can still be deactivated) |
| `verify` | `valid` · `site_inactive` (this domain is not active) · refusals |
| `update` | as `verify`, plus `new_version` (always) and `package` (where to get the update, only when `valid` and `includes` has `updates`; see "Where updates come from"). Without a key: `no_license` (see below). The body may carry `report`, the site's system report (below) |
| `event` | `ok` · `invalid`. `{"domain", "plugin", "version", "event": "deactivated" \| "removed"}`: the plugin was turned off or deleted on this site (1.4.7, SDK 1.2.5). No key, not signed, nothing to wait for: it is only a note under Licenses > Sites, and the site leaves the counts until its next check. It never changes a license |
| `download` (GET) | for products whose updates come from this server only: the signed link from `update`, redirects to the release zip; 403 once expired, changed or no longer licensed; 404 `not_served` for other products |

Refusals: `invalid` (key not found), `replaced` (+ `until`: `YYYY-MM-DD`; the store issued a new key for this license and the old one answers this way for 30 days; the new key is never sent), `email_mismatch`, `wrong_plugin`, `revoked`, `expired`, `site_blocked` (1.4.7: the store blocked this site; without a key a blocked site gets `no_license` with no version and no package, and `claim` answers `site_blocked` too; `deactivate` still works).

**Local and test sites** do not count toward a license's site limit: `localhost`, `*.localhost`, `*.local`, `*.test`, `*.example`, private and loopback IP addresses, and the store's Test and staging sites list (by default `*.wpengine.com`, `*.kinsta.cloud`, `*.pantheonsite.io`, `*.instawp.xyz`, `staging.*`, `dev.*`) (filter `cls_is_dev_domain`). Since 1.4.5 public IP addresses count, except those already active before. They activate, verify and update like any site. Other subdomains of real domains count, unless they are activated with `mode: staging`. `domain_limit` names only the sites that count.

**Multisite networks** (1.4.5): `activate` and the other license calls may send `network`, the main site of the multisite network the plugin is network-activated on (SDK 1.2.2 sends it then). When the product's *Multisite networks* setting is `network` (the default), subsites of that network share one site of the license, counted as the main site: subdomains of the main site always, subsites with their own domain up to 10 per network (filter `cls_network_mapped_max`). With `site`, `network` is ignored and each subsite counts. Each subsite makes its own `activate` call; a domain has no path, so subdirectory subsites are one site either way.

**Release lookups:** `update` asks GitHub for the latest release at most once an hour per product. With `"fresh": 1` in the body (1.4.6, SDK 1.2.3; in `update-many` once, beside `items`) the server looks the release up again now, at most every 5 minutes per release source. Send it only when someone asked to check. When GitHub fails or refuses, the last release seen is used (and GitHub is asked again after 5 minutes). An optional GitHub token in Settings raises GitHub's limit.

Once the store has announced the end of support for a product (at least a year ahead), every `valid` answer also carries `updates_end` (`YYYY-MM-DD`) and `notice` (words to show the site owner). After that day `update` gives no `package`.

An end date counts through that day (UTC). After it the client plugin keeps working; only downloads stop.

**Older clients** (1.0.x) call `verify` with `license_key` and `domain` only. Without `email` the server keeps the old behaviour: the domain is added if the license has room. A call without `plugin` counts as the product in Settings > Client plugins > Product for older clients (set when upgrading a store that has 1.0.2 licenses), so keys for other products get `wrong_plugin`. Licenses made before 1.1.0 have no site limit; new licenses have the product's limit (1 by default).

Each check-in records, per active site, the time, the `plugin` and `version` sent and the server address called (for Licenses > Sites and Installations). No IP addresses are kept.

## Where updates come from (1.4.0)

The store decides, per product (Licenses > Settings > Products), never the plugin. The plugin asks `update` and follows the signed answer's `package`:

| *Updates from* | `package` | The plugin then |
| --- | --- | --- |
| **GitHub releases** (default) | `github:owner/name` | asks `api.github.com/repos/owner/name/releases`, takes the newest release that is not a draft (and not a pre-release unless `#betas`), and downloads its first asset from GitHub, checked against GitHub's SHA-256 `digest`. This server never serves or passes on the zip. Release assets must be public. |
| **Another host** | `url:https://…/latest.json` | reads that file: `{"version": "1.2.0", "package": "https://…zip", "sha256": "<hex>", "beta": {"version": "1.3.0-rc.1", "package": "…", "sha256": "…"}}` (`download_url` is read as `package`; `beta` only with `#betas`), downloads the zip from that host and checks `sha256` when given. |
| **This server** | a one-hour signed link to `download` | downloads it; it redirects to the release zip (GitHub's latest release, or the host's latest.json), to the file's short-lived address when the repo is private and the store's GitHub token can read it (1.4.13), or to a private zip through `cls_download_url`. For a site that may have betas, the link carries `b=1` and leads to the newest pre-release (1.4.13). `package_sha256` is given when known. |

`#betas` is added to `github:` and `url:` pointers when the product's **Betas** setting lets this site have betas and release candidates: *Sites running a beta* (default: the `version` sent contains `-`, such as `1.2.0-beta.1`), *Every site*, or *No one*. GitHub's "latest release" skips pre-releases, so this is how beta sites find the next beta or the final release.

`new_version` is the latest release the server sees (GitHub's latest release, or the host's `version`); the plugin uses the newer of it and what it finds through the pointer. Each download asks `update` again first, so a license that has ended, or a plan without `updates`, stops downloads at once.

**Why no newer version is named (1.4.11).** An empty `new_version`, or one that may be old, does not mean that the plugin is up to date. The unsigned field `update_note`, only for the message, says why: `unknown_product` (the store has no product with that ID), `no_source` (no repo or address filled in), `no_release` (nothing published there, or a private repo without a token), `host_down` (GitHub or the other host gave no answer), `stale` (the same; `new_version` is the last release seen), `not_offered` (*Sites without a license* is *Nothing*) or `site_blocked`. Say that a plugin is up to date only when `new_version` is given without `stale` or `no_release`, or when you read the release list at the pointer yourself.

**Release info (1.4.1).** When `new_version` is given, `update` also returns `info` (not signed; for display): `requires`, `requires_php`, `tested` (from `readme.txt` at the release's tag on GitHub, or the same keys in latest.json), `changelog` (the GitHub release text or latest.json `changelog`, Markdown) and `date`. Clients use it for WordPress's "View details" and put the three versions on the update entry, so WordPress holds back an update the site can't run. It never decides whether or where to download.

**Several plugins in one call (1.4.1).** `POST update-many` with `{"domain", "items": [{"plugin", "version", "license_key", "email"}, …]}` (up to 20; a plugin once) answers `{"status": "ok", "items": {"<plugin>": <the update answer>}}`: each item exactly as its own `update` call, signed for its plugin, with its own refusals and rate limits. An empty key gets the keyless answer. Servers without it answer 404; clients then call `update` per plugin. Since 1.4.2 an item may add `licensed` (bool) and the body one `report` for the site.

**System report (1.4.2, SDK 1.1.2).** `update` (and `update-many`) may carry `report`: `{"level": "full"|"minimum", "wp", "php", "active", "licensed", "env"}`. `env` comes only with `full`: `{server, db, multisite, locale, php_memory, wp_memory, theme: {name, version}, parent_theme: {name, version}, plugins: {"folder/file.php": "version"}}` (up to 100 plugins). The site's administrator chooses `minimum` with *Send only the minimum* in the License box. The server keeps the last report per site (unknown fields dropped, values cut to size) for products it has, shows it under Licenses > Installations > Sites, and deletes it 90 days after the site's last check. It never changes an answer. With `full`, SDK 1.2.4 also sends `sdk` beside `report` (in `update-many`, in each item): the SDK version that plugin ships.

**Staging copies and moving (1.4.1).** `activate` takes an optional `mode`:

| `mode` | What happens |
| --- | --- |
| `staging` | This domain is a test copy: `valid` for 14 days without using a site, with `expires` (signed) set to its last day when that is sooner and `staging_until`. Up to 3 running per license (`staging_limit`); a domain whose 14 days ended can't start again (`staging_used`). `verify`, `update` and downloads treat it as active until then; `deactivate` frees it. |
| `move` | Frees the license's sites when it is full (all subsites of a multisite network too; local and test sites stay), then activates this domain. 5 moves a day per license. |

**Sites without a license.** A plugin with no saved license (or a copy on another domain) calls `update` with an empty `license_key` and `email`, at most every 12 hours. The answer is signed for that `domain`, has `status: no_license`, and follows the product's **Sites without a license** setting: *Can update* (default since 1.4.1: `package` as for a licensed site), *See new versions* (`new_version` only) or *Nothing* (empty `new_version` and `package`). Each call is counted under Licenses > Installations (1.4.1): only the `domain`, `plugin`, `version`, the server address called and the time are kept, in the table `{prefix}cls_sites`, for products set up on the server; rows older than 90 days are removed. With *Can update*, a licensed call that would get no `package` (ended, revoked, not active on the site, wrong key or email, or a plan without `updates`) gets the same `package` as a keyless call, with its own `status`.

## Get license (one click, 1.3.0)

The client's **Get license** and **Buy a license** buttons. These calls are not signed: what they hand over is a key, which the client then activates with the usual signed `activate` call.

| Call | Body | Answer |
| --- | --- | --- |
| `claim` (POST) | `email`, `domain`, `plugin`, `version`, `plan` (`free` by default; `paid`, the cheapest plan on sale unless one is called that, or a plan slug to buy), `return_url` (optional, kept only when on `domain`) | free: `pending` + `claim`, `token` (32 characters, only in this answer), `email`; the store emails a confirm link. Paid: `checkout` + `claim`, `token`, `checkout_url` (the WooCommerce checkout with the plan in the cart). Refusals: `wrong_plugin`, `invalid` (no domain), `email`, `free_closed` (+ `buy_url`), `site_has_license`, `no_checkout` (+ `buy_url`), `rate_limited` (HTTP 429) |
| `claim/status` (POST) | `claim`, `token` | `pending` · `ready` + `license_key`, `email` · `expired` (unknown, wrong token or older than a day) |
| `claim/verify` (GET) | `c`, `t` from the email | a page with a **Confirm** button; nothing happens on GET |
| `claim/verify` (POST) | the Confirm button | makes (or finds) the free license; the link then stops working |

Claims last 24 hours. Free claims: the free window must be open; 5 an hour per address and 3 a day per email (shared with the sign-up form), 5 a day per site; one free license per site (another email's free license active on the same non-test site gets `site_has_license`). Paid claims: the checkout link stores the claim in the WooCommerce session, the order keeps it (`_cls_claim`), and the first license the paid order makes for that product is handed over (action `cls_order_licenses`).

## Plans and what a license includes

Every `valid` answer carries `plan` (the license's plan slug, such as `free`, `lifetime`, `yearly`) and `includes`: what the license unlocks, comma-separated, from `updates`, `templates`, `addons`, `support` (filter `cls_include_types` adds more). Paid-only updates: give the `free` plan no `updates`. Subscriptions: a plan with a term (`+1 year`, `+1 month`) sold as a WooCommerce Subscriptions product; each renewal order extends the same key from its end date. `update` gives a `package` only when `includes` has `updates`. A client unlocks templates or add-ons only from a signed answer that includes them; Phase 6 will serve those items only to licenses that include them.

## Signed answers

Every answer to `activate`, `deactivate`, `verify` and `update` carries a `signature`:

```json
"signature": { "v": 1, "alg": "ed25519", "kid": "3f9a…", "site": "example.com", "ts": 1797552841, "sig": "<base64>" }
```

`sig` is an Ed25519 signature, by the store's key, of these lines joined with `\n` (a missing field is an empty line):

```
cls-sig-v1
<action: activate | deactivate | verify | update>
<site: signature.site>
<plugin: the product slug the call was for>
<status>
<expires>
<updates_end>
<new_version>
<package>
<package_sha256>
<includes>
<ts: signature.ts>
```

### Second signature: the product's offers

Answers for a product the store has also carry what that product offers right now, so the client's License box follows the store's settings with no plugin release:

| Field | Value |
| --- | --- |
| `offers` | comma list: `free` while the product's free window is open; `buy` when one of its plans is sold through WooCommerce on this store (the client can open the checkout). Empty when neither. |
| `unlicensed` | the product's *Sites without a license*: `nothing`, `notify` or `update` |
| `buy_url` | the product's Buy page, or empty |
| `features` | the product's *Features without a license*: `full` (default: the plugin works fully without a license) or `licensed` (its licensed features need a valid license) |

These are covered by a second signature, `signature2` (`"v": 2`, same key, `site` and `ts`), over:

```
cls-sig-v2
<action>
<site>
<plugin>
<status>
<expires>
<updates_end>
<new_version>
<package>
<package_sha256>
<includes>
<offers>
<unlicensed>
<buy_url>
<features>
<ts>
```

`signature` (v1) is unchanged and still covers only its own fields, so clients already shipped keep working and ignore the new fields. A client uses the offers only when `signature2` checks out; without it (servers up to 1.4.0) it keeps its own settings. Filter `cls_product_offers` changes the offers sent.

**Terms (1.4.7, SDK 1.2.5).** Every signed answer for a known product also has `terms`: the rest of the product's terms for this site, as a JSON **text** (not an object, so that exactly those characters are signed):

| Key in `terms` | Value |
| --- | --- |
| `features` | as above: `full` or `licensed` |
| `ended` | what happens once a license or trial is over, when `features` is `licensed`: `same` (as without a license), `full` (keep working) or `stop` (the plugin stops, only if it declares `closed_off`; otherwise `same`) |
| `free` | premium feature keys that need no license even so. Left out when empty. |
| `trial_ends` | when this site's free trial ends or ended (Unix time). Left out when the product has no trial. |
| `grace` | days the premium features stay on after the license's `expires` day. Left out when none. During them `features` is `full` in the answer `expired`, for clients that don't read `terms`. |
| `library` | a mark that changes when the product's library does; left out when it is empty |
| `addons` | products sold as add-ons of this one: `[{ id, name, price, url }]`, `price` in words or empty |
| `text` | usage terms to show in the License box. Left out when empty. |
| `closing` | the store closes for this product: `{ at, state, text }`, a Unix time, `usable` (from then on everything works, license or not) or `unusable` (premium features off, also with a license), and a message for the administrator. Left out when nothing is announced. |
| `plans` | the plans on sale, cheapest first, ten at most: `[{ id, name, price, sites, includes }]`. `price` is words to show as they are ("$20.00 for 1 year"); `sites` 0 means no limit; `id` is the `plan` for `claim`. Left out when nothing is on sale. |
| `account` | the store's https page where a customer manages licenses and subscriptions. Left out when the store has not set one. |
| `servers` | the store's License API addresses in the order to ask them, six at most: its server, then its backups. Left out when it has no backup. |
| `successor` | the server that takes over: `{ at, url, keys }`, the License API address to ask first from `at` on, and its public keys (key id => base64) when it signs with another key. Left out when no move is announced. |

A client applies a `closing` on its day by itself and keeps to it, whatever its license or trial says, until newer signed terms come without it; it then asks once a week and offers no updates. It remembers a `successor` apart from the terms, because the new server's own answers don't repeat it: before `at` an answer without it cancels the move, after `at` the new address stays first and the earlier ones are fallbacks. When `successor.keys` is there, answers dated `at` or later that are signed with the key that announced the move are refused.

A client with `servers` asks those first, in order, and then its own built-in addresses, which it never drops. It ignores addresses that are not `https://`. When a later answer has no `servers`, it is back to its own. A backup answers with the store's key, so nothing else changes; what it can't do (a new activation, `deactivate`, `claim`, `fetch`) it answers with HTTP 503 and `read_only`, which a client treats as a server that is down.

A client ignores keys it does not know: later settings are added here. The third signature, `signature3` (`"v": 3`), covers the same lines as v2 with `<terms>` between `<features>` and `<ts>`, and starts with `cls-sig-v3`. Keep the terms only when it checks out, never replace them with terms signed earlier (`ts`), and keep the last ones when an answer has none. Use `terms.features` rather than the answer's own `features`: that one is for older clients, and says `full` during a trial, and after an ended license when `ended` is `full`. Filter `cls_signed_terms` changes them.

`GET public-key` gives `{ alg, kid, public_key, keys }` (base64): `kid`/`public_key` are the key answers are signed with now, and `keys` maps every key id to build into clients, including the next key while a key change is prepared (1.4.3). Build the public keys into the client; never fetch them at run time. `update` adds `package_sha256` when it is known: the SHA-256 of the zip of the release it announces in `new_version`. Since 1.4.3 the server **pins** it: the first time it sees a version (GitHub or latest.json) it downloads the zip once and keeps that hash. If the host's own checksum later differs (the zip was replaced), the server names no `package` and warns its admins until the host serves the pinned zip again. The answer then has `held: "zip_changed"` (1.4.9), for sites that would otherwise get the download. It is not signed: use it only to choose what to tell the administrator.

A `github:` or `url:` package may end in flags: `#betas` (betas too) and, since 1.4.3, `#signed` (the product requires release signatures). A **release signature** is a JSON object `{ v: 1, alg: "ed25519", kid, sig }` (plus `slug`, `version`, `sha256` for people) over the four lines `cls-release-v1`, the product slug, the version and the zip's lowercase SHA-256, joined by `\n`, made with the plugin's own release key (not the store's key). It is the GitHub asset `<zip name>.sig` or latest.json's `signature`. `bin/release-sign.php` makes keys and signs and checks zips.

## Offline keys

*(1.4.8)* A license an app checks by itself, for computers that can't reach the server. An administrator makes it by hand (guide, "Offline keys for apps"). It is one line of text:

```
CIELO1.<payload>.<signature>
```

Both parts are base64url without padding. Remove all white space first: emails wrap long lines. The signature is Ed25519, by the same key as signed answers, over these bytes, with the payload exactly as it stands in the key (not decoded):

```
cls-key-v1
<payload>
```

(one `\n` between the lines, none at the end). The decoded payload is a JSON object:

| Field | Value |
| --- | --- |
| `v` | `1`. Refuse others |
| `kid` | the key id of the public key to check it with |
| `id` | this offline key's own id |
| `product` | the product slug, or `all-access` (every product of the store) |
| `site` | the computer ID or host it is for, or empty: any |
| `plan`, `includes` | as in a `valid` answer |
| `expires` | the license's end: `YYYY-MM-DD`, or `lifetime` |
| `until` | the last day of this offline key: `YYYY-MM-DD`, or empty |
| `key`, `email` | the license key and email, for calls when the app is online |
| `issued` | when it was made (Unix time, a number) |

Ignore fields you don't know. Dates count through that day, UTC. The app checks in this order:

1. The signature, with the built-in public key for `kid`. Trust nothing else in the payload before that.
2. `product` is its own slug or `all-access`.
3. `site` is empty or its own ID.
4. The clock is not more than 24 hours before `issued`. If it is, ask the user to set it.
5. `until` is not past. If it is, the offline key has ended: ask for a new one, or go online.
6. `expires` is not past. If it is, treat it like the answer `expired`.

Keep the whole text and check it at every start, not only once. When the app is online, it calls `activate` in the background with `key`, `email` and its own ID. **The newest signed statement wins**: a signed answer with `ts` later than `issued` replaces the offline key, also when it is a refusal such as `revoked`. While the server can't be reached the offline key stands. An offline key can't be revoked, so without a connection only `until` and `expires` end it.

Ready-made checks: `check_offline_key.py` and `check-offline-key.mjs` in [the skill's scripts](../skills/cielo-license-integration/scripts/).

## Management API (1.4.4)

For the store's own tools and scripts, never for client plugins. Every call needs a user with the license capability (administrators by default, filter `cls_license_capability`), signed in with an **application password** (Users > Profile > Application Passwords, sent as HTTP Basic auth over HTTPS) or a cookie and REST nonce. Calls are limited to 600 per user per 10 minutes (HTTP 429 after). Every change is in the audit log under the calling user. Answers are not signed.

| Call | What it does |
|---|---|
| `GET admin/licenses` | Lists licenses, newest first. Optional `search` (key, replaced key, email, site, title), `plugin`, `plan`, `kind`, `email`, `status` (`active`, `revoked`, `expired`), `page`, `per_page` (up to 100). Totals in `X-WP-Total` and `X-WP-TotalPages`. |
| `GET admin/licenses/{id}` | One license. |
| `POST admin/licenses` | Makes a license: `plugin` and `email` needed; optional `kind` (`free`, `paid`, `manual`, the default), `plan`, `expires` (`YYYY-MM-DD`, a relative time such as `+1 year`, or `lifetime`), `max_sites` (default 1, 0 = no limit), `notes`, `send` (email the key). Answers 201. |
| `PATCH admin/licenses/{id}` | Changes only the fields given: `status`, `expires`, `plan`, `max_sites`, `kind`, `email`, `notes`, `free_sites` (a list of sites to free). |
| `POST admin/licenses/{id}/revoke` | Turns the license off (status `revoked`). |
| `POST admin/licenses/{id}/new-key` | Issues a new key; the old one answers `replaced` for 30 days. Optional `send`. |
| `POST admin/licenses/{id}/send` | Emails the key to the owner. |
| `POST admin/licenses/{id}/offline-key` | Makes an [offline key](#offline-keys) (1.4.8). Optional `site` (computer ID or host; uses one of the license's sites), `until` (`YYYY-MM-DD` or a relative time), `send` (email it with the license key). Answers 201 with `{ offline_key, id, site, until, issued, old_key }`; 409 `not_active`, `domain_limit`, `no_key`, `no_signing` or `read_only`; 400 `bad_site` or `bad_until`. |
| `GET admin/stats` | Licenses per plugin and status, and active installations per product (7 and 30 days, by version). |

A license is answered as `{ id, key, email, plugin, plan, kind, status, ended, expires, max_sites, sites, staging, old_keys, offline, notes, created, trashed }` (`offline`: its offline keys, newest first; `old_key` marks one made before the license got its present key). Errors are WordPress REST errors (`{ code, message, data: { status } }`).

## Webhooks (1.4.4)

Licenses > Settings > Webhooks sends license and site events to the store's other systems. Each address has its own secret (`whsec_...`) and chooses its events:

| Event | When | `data` |
|---|---|---|
| `license.created` | A license is made (by hand, order, claim, sign-up form or management API) | `license` |
| `license.updated` | An administrator, a bulk action or the management API changed it | `license`, `changes` (field => [before, after]), `by` |
| `license.revoked` | Its status became `revoked` (sent with `license.updated`) | `license` |
| `license.key_replaced` | A new key was issued | `license` |
| `site.activated` | A site was activated | `license`, `site` |
| `site.deactivated` | A site was freed | `license`, `site` |
| `ping` | Send a test, on the settings screen | `message` |

Each delivery is a `POST` with a JSON body `{ id, event, created, store, data }`, where `license` has the fields of the management API without `notes`, and without `key` and `old_keys` unless the address is set to *Include license keys*. Headers: `X-Cielo-Event`, `X-Cielo-Delivery` (the body's `id`, the same on retries, so a receiver can drop repeats) and `X-Cielo-Signature: t=<unix time>,v1=<hex>`, where `v1` is HMAC-SHA256 of `<t>.<raw body>` with the address secret. Check it with a constant-time comparison and refuse a `t` more than 5 minutes off.

Events raised in one request are queued when it ends, with the license as it is then, and sent by WP-Cron. An answer other than 2xx is retried after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours, then given up. Redirects are not followed. Only public `https` addresses are called (`http` and local addresses also on sites whose environment type is `local` or `development`). The delivery log (table `{prefix}cls_webhooks`) keeps deliveries for 30 days (`CLS_WEBHOOK_LOG_DAYS`). Filter `cls_webhook_payload` changes a body; action `cls_webhook_delivered` fires after each attempt.

## Hooks

For code on the store's own site (a small plugin or mu-plugin). Arguments in brackets.

| Hook | Kind | When, and what it can do |
|---|---|---|
| `cls_answer` (data, action, site, plugin) | filter | A License API answer just before it is signed (1.4.4). Add fields; only fields that `CLS_Signing` signs are covered by the signature, others travel unsigned. The status cannot be changed here. |
| `cls_create_license_args` (args) | filter | What a new license is made with: plugin, email, kind, plan, expires, max_domains, owner, title (1.4.4). |
| `cls_license_created` (id, args) | action | A license was made, by hand, order, claim, sign-up form, CLI or management API (1.4.4). |
| `cls_expiry_date` (date, rule, from) | filter | The end date a rule such as `+1 year` gives, for new licenses, renewals, sign-ups and orders; `''` is lifetime (1.4.4). |
| `cls_license_ended` (id, expires) | action | Once per end date, the day after a license's end date passed (daily task `cls_license_ends`; revoked licenses and ends older than 7 days are skipped) (1.4.4). |
| `cls_license_changed` (id, changes, by) | action | An administrator, a bulk action, the CLI or the management API changed a license; `changes` is field => [before, after] (1.4.4). |
| `cls_license_refunded` (id, order) | action | A full refund or cancellation took the license back (1.4.4). |
| `cls_key_replaced` (id, old key) | action | A new key was issued. |
| `cls_license_activated`, `cls_license_deactivated` (license, domain) | action | A site was activated or freed. |
| `cls_order_licenses` (order, product, ids) | action | WooCommerce order licenses were made or renewed. |
| `cls_licenses_restored` (ids, backup) | action | Licenses were restored from a backup. |
| `cls_terms_changed` (version) | action | A new license terms version was saved. |
| `cls_webhook_payload` (payload, event, id) | filter | A webhook body before it is queued (1.4.4). |
| `cls_webhook_delivered` (delivery, ok, status) | action | After each webhook delivery attempt (1.4.4). |
| `cls_products`, `cls_plans` | filter | Add or change products and plans in code. |
| `cls_product_offers` | filter | The offers sent with `signature2`. |
| `cls_signed_terms` (terms, product, domain) | filter | The `terms` sent with `signature3` (1.4.7). |
| `cls_node_sale` (id, node, data) | action | Another store's sale made or renewed a license here (1.4.7). `cls_license_refunded` runs for its refunds, with `null` for the order. |
| `cls_closing_changed` (all) | action | A closing or a move was announced, changed or cancelled (1.4.7). |
| `cls_site_blocked` (blocked, domain) | filter | Whether a site is blocked (Licenses > Sites, *Block this site*). Return true to block sites in code. |
| `cls_download_url` (zip, license, product) | filter | Where a licensed download is sent; serve private zips yourself. |
| `cls_license_capability` | filter | The capability that may manage licenses (default `manage_options`). |
| `cls_network_mapped_max` (max, network) | filter | How many subsites with their own domain may share a network's site (default 10) (1.4.5). |
| `cls_rate_limits`, `cls_allow_list`, `cls_is_dev_domain`, `cls_cloudflare_ranges`, `cls_help_url` | filter | Limits, full-access sites, local and test domains, trusted proxy ranges, help links. |

## Rules for client plugins

1. **Address:** call the store's License API address (a dedicated subdomain), taken from a constant or filter, with a short built-in list of fallback addresses tried in order when one cannot be reached (network error or HTTP 5xx; never on a refusal). An answer that is not JSON, such as a web page from the host's bot check with HTTP 200, is no answer either: try the next address, and never read it as a refusal.
2. **Signatures:** check `signature` with the built-in public key (or keys, by `kid`, so a key can be replaced in a later release). Refuse an answer that is unsigned, wrongly signed, for another `site`, or more than 24 hours from the site's clock. Treat a refused answer like an unreachable server.
3. **Packages:** install an update only where a signed `package` says: a link (checked against `package_sha256` when given), or a `github:` / `url:` pointer (checked against `package_sha256` when the release found is the one in `new_version`, otherwise against GitHub's digest or the latest.json `sha256`). **Refuse a zip that nothing gives a checksum for** (drop-in client and SDK 1.2.0). Never pick an update source the server did not name. **Release signatures** (SDK 1.2.0): a plugin with `release_keys` checks a release's signature when there is one and refuses it when it does not check out; with `#signed` it also refuses a release without one.
4. **Offline grace:** when the server cannot be reached, keep the last good answer for 30 days, then show a notice in the License box. Never switch features off because the server is unreachable. An update may then still install by the last signed `update` answer for this site, at most 30 days old, when its `package` is a `github:` or `url:` pointer and neither the license nor `updates_end` has passed since; any later signed answer, a refusal too, replaces it (SDK 1.2.6).
5. **Site moves:** a copy on another domain is unlicensed until activated there; the owner deactivates the old site or frees it under My licenses.
6. **Offers and features:** a plugin that has never had a signed answer works fully without a license, until further notice. Once it has one, follow the product's last signed `features` (licensed features need a valid license only when it says `licensed`), and take the License box's buttons (Get license, Buy a license, or a link to `buy_url`) and the no-license wording from the last signed `offers` / `unlicensed` (checked with `signature2`), keeping the plugin's own settings only until such an answer has arrived. **Local mode** (SDK 1.1.2): a site on a local domain (`localhost`, an IP address, `*.localhost`, `*.local`, `*.test`, `*.example`, `*.invalid`, `*.lan`, `*.internal`, `*.home.arpa`) and a private or loopback IP address, whose last call failed and which has never had a signed answer, follows the plugin's own `local_mode` (`full`, the default, or `free`: licensed features off) and shows no warnings. The first signed answer ends it for good. **Trial and end** (SDK 1.2.5): during the free trial everything works; once a trial or license has ended, follow `terms.ended`. A public site whose first call failed more than 7 days ago and that never had a signed answer follows the plugin's own `features` from its `cielo-license.json` (`full` by default); it asks again after 1 hour, at 6 hours, then every 12.
7. Without a saved license, send only a keyless `update` (domain, plugin, version) and follow its answer (1.4.0; before, nothing was sent); check at most every 12 hours, in the background with a 5-second timeout an address, never while someone waits for a page unless they clicked (SDK 1.2.4); free the license on uninstall; list the store, and GitHub or the other host when a product uses them, under External services in the readme.

## Library: templates, content and add-ons (1.4.7)

| Call | Body | Answer |
| --- | --- | --- |
| `catalog` (POST) | as `verify` | `valid` + `items`: a JSON text, a list of `{ slug, kind, version, title, size, sha256, needs }` with the newest version of each item this license's plan includes. `package_sha256` is the SHA-256 of that text, so the signature covers it. |
| `fetch` (POST) | as `verify` + `item` (its slug) | `valid` + `package` (a signed link, good for one hour) + `package_sha256` (the file's) + `new_version`; `no_item` when this license can't have it. |
| `item` (GET) | the link from `fetch` | the file; 403 (`link_expired`, `invalid`) once the hour is over or the license no longer allows it. |

`kind` is `template`, `content` (a JSON file each) or `addon` (a WordPress plugin's zip); `needs` is the lowest version of the product it works with, or empty. Refusals are those of `verify` and carry no items. A site on the allow list calls without a key and gets `no_license` with the items.

A client must check the signature, the list against `package_sha256`, and the file against that item's `sha256` **in the list**, so one item can't be passed off as another. It keeps templates and content as data and never runs them, installs only what someone clicked, and keeps what is installed when a license ends. It needs to ask for the list only when `terms.library` or its own license has changed.

Hooks: `cls_license_activated`, `cls_license_deactivated` (license, domain); filters `cls_products`, `cls_download_url` (serve private zips yourself), `cls_is_dev_domain`.

## Nodes: other stores and backups (1.4.7)

For servers that work for this one (Licenses > Nodes); client plugins don't need any of it. Every call is `POST node/<action>` with

```json
{"node":"acme-shop-x1y2z3","time":"1893456000","id":"<a new UUID>","kid":"<the store's key id>","data":"{\"ref\":\"1042:17:0\",…}","signature":"<base64>"}
```

`data` is a JSON **text**. The Ed25519 signature, with the node's own key, covers these lines joined with `\n`: `cls-node-v1`, the action, `node`, `time`, `id`, `kid`, and the SHA-256 (hex) of `data`. A request is refused when its signature doesn't match (HTTP 403), its time is more than 10 minutes off (`clock`), or its `id` was used before (`replayed`). The answer is `{ data, signature }`: a JSON text again, signed with the store's key over `cls-node-answer-v1`, the action, `node`, `id` and the SHA-256 of `data`.

| Action | `data` | Answer |
| --- | --- | --- |
| `enroll` | `code` (one-time), `key` (the node's public key, base64; the request is signed with it and `node` is empty), `url`, `currency` | `node`, `role` (`shop` or `backup`), `name`, `store`, `keys` |
| `catalog` | `currency` | `products` (id => `{ name, plans: id => { name, term, sites, price } }`), `terms`, `account`, `store`, `keys`, `servers` |
| `issue` | `ref` (`order:item:unit`, numbers), `order` (its number), `product`, `plan`, `email`, `amount`, `currency` | `key`, `email`, `plan`, `expires` (empty: lifetime), `sites`, `renewed` |
| `renew` | as `issue`, with `license` (the key): a new term, or another `plan`, for a license this node sold | as `issue` |
| `refund`, `revoke` | `sale` (the order in `ref`) | `keys` that were taken back |
| `copy` | `have` (the last `hash`) | `hash`, `servers`, `keys` and, when it changed, `copy` (backups only) |

Asking twice with the same `ref` gives the same license. Refusals: `not_allowed` (plan or action), `not_yours` (another seller's license), `taken_back` (refunded before), `node_revoked`, `locked`, `busy` (try again). A backup answers every node call with HTTP 503.

A shop that passes client calls on adds the header `X-Cielo-Relay: <node>;<time>;<visitor's address>;<signature>`, signed over `cls-relay-v1`, `node`, `time`, the address and the SHA-256 of the body, so rate limits count the visitor and not the shop.
