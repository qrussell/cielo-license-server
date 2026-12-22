# License API (wire protocol)

For writing a client in another language, a test double, or debugging. Applies to Cielo License Server 1.4.6; fields added later than 1.4.0 say so.

## Basics

- Base: the store's **License API address**, e.g. `https://licenses.example.com/wp-json/cielo-licenses/v1/`; without one, `https://<store>/wp-json/cielo-licenses/v1/`.
- Calls are `POST` with a JSON body (except `download`, `claim/verify` GET and `public-key`).
- Every answer is HTTP 200 with a `status`, except HTTP 429 `rate_limited` (60 calls / 10 min per site and per key; from one address 600 / 10 min with a known key or no key, 120 / 10 min with unknown keys, and 30 unknown keys / hour; the store can change the numbers). Treat network errors, timeouts and 5xx as "unreachable".
- `domain`: the site's host, lower case, without `www.`, port kept (`example.com`, `shop.example.com:8443`). A URL is accepted; the server keeps the host.

Body for `activate`, `deactivate`, `verify`, `update`:

```json
{ "license_key": "CIELO-ABCDEFGHIJKLMNOPQRST", "email": "owner@example.com", "domain": "example.com", "plugin": "acme-widgets", "version": "1.0.0" }
```

```bash
curl -s -X POST https://licenses.example.com/wp-json/cielo-licenses/v1/activate \
  -H 'Content-Type: application/json' \
  -d '{"license_key":"CIELO-ABCDEFGHIJKLMNOPQRST","email":"owner@example.com","domain":"example.com","plugin":"acme-widgets","version":"1.0.0"}'
# {"status":"valid","expires":"lifetime","plan":"free","includes":"updates","plugin":"acme-widgets","signature":{…},"signature2":{…}}
```

Optional body fields:

| Field | On | Meaning |
| --- | --- | --- |
| `mode` | `activate` | `staging` or `move` (below). |
| `network` (1.4.5) | `activate` and the other license calls | The main site of the WordPress multisite network the plugin is network-activated on, normalised like `domain`. Leave it out everywhere else. |
| `fresh` (1.4.6) | `update`, `update-many` (beside `items`) | `1`: look the release up again now instead of using the store's copy of up to an hour, at most every 5 minutes per release source. Send it only when a person asked to check. |
| `report` (1.4.2) | `update`, `update-many` (one for the site) | The system report: `{"level": "full" or "minimum", "wp", "php", "active", "licensed", "env"}`. `env` (server, database, theme, other plugins, …) only with `full`. Never changes an answer. Disclose it and let the admin choose the minimum. |

## Endpoints

| Endpoint | Answers |
| --- | --- |
| `activate` | `valid` (+ `expires` `YYYY-MM-DD` or `lifetime`, `plan`, `includes`) · `domain_limit` (+ `domain` where it is active) · refusals. Optional `mode`: `staging` (14 days valid without using a site, up to 3 at a time, `staging_until`; `staging_used` / `staging_limit` refusals) or `move` (frees the license's sites when full, then activates here; 5 a day). `move` frees **all** the sites the license counts, so on a license for several sites offer freeing one instead. |
| `deactivate` | `deactivated` · `not_active` · refusals (expired or revoked licenses can still be deactivated) |
| `verify` | `valid` · `site_inactive` · refusals |
| `update` | as `verify`, plus `new_version` (always) and `package` (only when valid and `includes` has `updates`, or when the product lets sites without a license update). Empty key and email: `no_license`. Also `info` (unsigned, display only): `requires`, `requires_php`, `tested`, `changelog` (Markdown), `date`. |
| `update-many` | `{"domain", "items": [{"plugin","version","license_key","email"}, …]}` (up to 20) → `{"status":"ok","items":{"<plugin>": <update answer>}}`, each signed for its own plugin. Older servers answer 404: fall back to `update` per product. |
| `download` (GET) | Only for *Updates from: This server*: the one-hour signed link from `update`; redirects to the zip. 403 when expired/changed/unlicensed. |
| `public-key` (GET) | `{ alg, kid, public_key, keys }`. Build in every key of `keys` (key id => public key): it also has the next key while a key change is prepared (1.4.3). For setting up a client only; never fetch at run time. |

Refusals: `invalid` (key not found), `replaced` (+ `until`; the store issued a new key and never sends it here; ask the user for the new one; after 30 days the old key is `invalid`), `email_mismatch`, `wrong_plugin`, `revoked`, `expired`. An end date counts through that day (UTC); after it the product keeps working and only downloads stop.

**Site limit.** A license is active on as many domains at a time as its `Sites` number allows (0 = no limit). When it is full, `activate` answers `domain_limit` with the counted sites in `domain`, comma-separated. These never count: `localhost`, `*.localhost`, `*.local`, `*.test`, `*.example`, private and loopback IP addresses (public ones count since 1.4.5), and the store's *Test and staging sites* list (default `*.wpengine.com`, `*.kinsta.cloud`, `*.pantheonsite.io`, `*.instawp.xyz`, `staging.*`, `dev.*`). Any other copy counts unless activated with `mode: staging`. Don't repeat this list in a client: send the domain and follow the answer.

**Multisite (1.4.5).** With `network` sent and the product set to *Count the network once* (the default), subsites share one site, counted as the network's main site: subdomains of it always, subsites with their own domain up to 10. With *Count each subsite* the store ignores `network`. Each subsite makes its own `activate` call either way.

When the store has announced the end of support (at least a year ahead), `valid` answers carry `updates_end` and `notice` (show it to the admin). After that day `update` gives no `package`.

## Where updates come from (`package`)

The store decides per product. The client follows the signed `package`:

| Store setting | `package` | Client does |
| --- | --- | --- |
| GitHub releases (default) | `github:owner/name` (`#betas` appended when this site may have betas) | `GET https://api.github.com/repos/owner/name/releases`, newest non-draft release (pre-releases only with `#betas`), downloads its **first asset**, checks it against `package_sha256` when it is the release in `new_version`, else against GitHub's asset `digest` (`sha256:…`). |
| Another host | `url:https://host/path/latest.json` (`#betas` optional) | Reads `{"version","package","sha256","beta":{…},"requires","requires_php","tested","changelog"}` (`download_url` read as `package`; `beta` only with `#betas`), downloads `package`, checks it against `package_sha256` when it is the release in `new_version`, else against `sha256`. |
| This server | `https://…/download?…` (one-hour signed link) | Downloads it; checks `package_sha256`. |

`new_version` is the newest release the store sees; use the newer of it and what the pointer finds. **Ask `update` again right before each download**, so an ended license or a plan without `updates` stops downloads at once. Never pick a source the store didn't name.

**Pinned zips (1.4.3).** The store downloads each new release once and sends its SHA-256 as the signed `package_sha256`. If the host's zip changes later, the store names no `package`. **Refuse a zip that nothing gives a checksum for.**

**Release signatures (1.4.3).** `#signed` after the pointer (it can follow `#betas`) means the product requires them. The signature is `{ "v": 1, "alg": "ed25519", "kid", "sig" }`, in the GitHub asset `<zip name>.sig` or as `signature` in latest.json: Ed25519, made with the product's own release key (not the store's), over these lines joined with `\n`: `cls-release-v1`, the product slug, the version, the zip's lower-case SHA-256. A client with built-in release keys refuses a release whose signature doesn't check out, and with `#signed` also one without a signature.

Betas: the store's *Betas* setting (default: sites whose sent `version` contains `-`, i.e. already on a beta; or every site; or no one) decides whether `#betas` is added.

## Sites without a license

A product with no saved license (or a copy on another domain) calls `update` with empty `license_key` and `email`, at most every 12 hours. The answer is signed for that domain, `status: no_license`, and follows the product's *Sites without a license*: `update` (default: `package` as for a licensed site), `notify` (`new_version` only) or `nothing` (both empty). The store keeps only domain, product, version, the address called and the time (rows older than 90 days removed), for its Installations report.

## Get license and Buy a license (unsigned)

| Call | Body | Answer |
| --- | --- | --- |
| `claim` (POST) | `email`, `domain`, `plugin`, `version`, `plan` (`free` default; `paid` or a plan slug to buy), `return_url` (optional, on `domain`) | free: `pending` + `claim`, `token`, `email` (store emails a confirm link). Paid: `checkout` + `claim`, `token`, `checkout_url`. Refusals: `wrong_plugin`, `invalid`, `email`, `free_closed` (+ `buy_url`), `site_has_license`, `no_checkout` (+ `buy_url`), `rate_limited` |
| `claim/status` (POST) | `claim`, `token` | `pending` · `ready` + `license_key`, `email` · `expired` |

These answers are **not signed**: only use the key they hand over by activating it through the signed `activate` call. Open a `checkout_url` only after the user clicks. Claims last 24 hours; poll `claim/status` gently (e.g. every 5 s while the box is open, then on page load).

## Plans

`valid` answers carry `plan` (`free`, `paid`, `lifetime`, `yearly`, …) and `includes`: comma list of `updates`, `templates`, `addons`, `support` (stores can add more). Unlock templates or add-ons only from a signed answer that includes them.

## Signatures

Every answer to `activate`, `deactivate`, `verify`, `update` (and each `update-many` item) carries:

```json
"signature":  { "v": 1, "alg": "ed25519", "kid": "3f9a0c1d2e4b5a69", "site": "example.com", "ts": 1797552841, "sig": "<base64, 64 bytes>" },
"signature2": { "v": 2, "alg": "ed25519", "kid": "3f9a0c1d2e4b5a69", "site": "example.com", "ts": 1797552841, "sig": "<base64>" }
```

`sig` is an Ed25519 detached signature over these lines joined with `\n` (no trailing newline; a missing field is an empty line; values as strings):

v1 (`signature`):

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

v2 (`signature2`) adds the product's offers:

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
<offers>       comma list: free (free window open), buy (sold via WooCommerce); may be empty
<unlicensed>   nothing | notify | update
<buy_url>
<features>     full | licensed
<ts>
```

Accept an answer only when:

1. `kid` names a key built into the client, and the signature verifies with it;
2. `site` equals this site's own normalised domain (computed locally, not taken from the answer);
3. `plugin` in the signed text is the product slug the client asked about (the client supplies it, so a swapped answer fails);
4. `|now - ts| <= 86400` seconds.

Anything else is treated as unreachable (try the next address), never as a refusal. Use `signature2`'s fields (`offers`, `unlicensed`, `buy_url`, `features`) only when `signature2` verifies; older servers don't send it.

Key id = first 16 hex chars of SHA-256 of the raw 32-byte public key.

Reference implementations: `scripts/verify_answer.py`, `scripts/verify-answer.mjs`.
