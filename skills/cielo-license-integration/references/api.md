# License API (wire protocol)

For writing a client in another language, a test double, or debugging. Applies to Cielo License Server 1.4.x.

## Basics

- Base: the store's **License API address**, e.g. `https://licenses.example.com/wp-json/cielo-licenses/v1/`; without one, `https://<store>/wp-json/cielo-licenses/v1/`.
- Calls are `POST` with a JSON body (except `download`, `claim/verify` GET and `public-key`).
- Every answer is HTTP 200 with a `status`, except HTTP 429 `rate_limited` (120 calls / 10 min per address; 60 / 10 min per site or key; 30 unknown keys / hour per address). Treat network errors, timeouts and 5xx as "unreachable".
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

## Endpoints

| Endpoint | Answers |
| --- | --- |
| `activate` | `valid` (+ `expires` `YYYY-MM-DD` or `lifetime`, `plan`, `includes`) · `domain_limit` (+ `domain` where it is active) · refusals. Optional `mode`: `staging` (14 days valid without using a site, up to 3 at a time, `staging_until`; `staging_used` / `staging_limit` refusals) or `move` (frees the license's sites when full, then activates here; 5 a day). |
| `deactivate` | `deactivated` · `not_active` · refusals (expired or revoked licenses can still be deactivated) |
| `verify` | `valid` · `site_inactive` · refusals |
| `update` | as `verify`, plus `new_version` (always) and `package` (only when valid and `includes` has `updates`, or when the product lets sites without a license update). Empty key and email: `no_license`. Also `info` (unsigned, display only): `requires`, `requires_php`, `tested`, `changelog` (Markdown), `date`. |
| `update-many` | `{"domain", "items": [{"plugin","version","license_key","email"}, …]}` (up to 20) → `{"status":"ok","items":{"<plugin>": <update answer>}}`, each signed for its own plugin. Older servers answer 404: fall back to `update` per product. |
| `download` (GET) | Only for *Updates from: This server*: the one-hour signed link from `update`; redirects to the zip. 403 when expired/changed/unlicensed. |
| `public-key` (GET) | `{ alg, kid, public_key }`. For setting up a client only; never fetch at run time. |

Refusals: `invalid` (key not found), `email_mismatch`, `wrong_plugin`, `revoked`, `expired`. An end date counts through that day (UTC); after it the product keeps working and only downloads stop.

Local/test domains never count toward a site limit: `localhost`, `*.localhost`, `*.local`, `*.test`, `*.example`, IP addresses. Staging subdomains of real domains do count (use `mode: staging`).

When the store has announced the end of support (at least a year ahead), `valid` answers carry `updates_end` and `notice` (show it to the admin). After that day `update` gives no `package`.

## Where updates come from (`package`)

The store decides per product. The client follows the signed `package`:

| Store setting | `package` | Client does |
| --- | --- | --- |
| GitHub releases (default) | `github:owner/name` (`#betas` appended when this site may have betas) | `GET https://api.github.com/repos/owner/name/releases`, newest non-draft release (pre-releases only with `#betas`), downloads its **first asset**, checks it against GitHub's asset `digest` (`sha256:…`). |
| Another host | `url:https://host/path/latest.json` (`#betas` optional) | Reads `{"version","package","sha256","beta":{…},"requires","requires_php","tested","changelog"}` (`download_url` read as `package`; `beta` only with `#betas`), downloads `package`, checks `sha256` when given. |
| This server | `https://…/download?…` (one-hour signed link) | Downloads it; checks `package_sha256` when given. |

`new_version` is the newest release the store sees; use the newer of it and what the pointer finds. **Ask `update` again right before each download**, so an ended license or a plan without `updates` stops downloads at once. Never pick a source the store didn't name.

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
