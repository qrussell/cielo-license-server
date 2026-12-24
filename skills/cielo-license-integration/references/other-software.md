# Software that is not a WordPress plugin

Themes, desktop apps, CLIs, mobile apps, self-hosted services and SaaS can't use the PHP SDK. They write a small client in their own language against the API (api.md) and must keep every client rule below. The principles in SKILL.md apply as written.

Start from the guide for apps, [docs/APPS.md](https://github.com/qrussell/cielo-license-server/blob/main/docs/APPS.md), and its working client in Python, [examples/app-client/cielo_license.py](https://github.com/qrussell/cielo-license-server/blob/main/examples/app-client/cielo_license.py) (tested against the server). Copy that file into a Python app; for another language, port it function by function. It takes offline keys too. It leaves out betas, release signatures (`#signed`, which it refuses) and the library.

## What to build

A client module with one public surface the rest of the product uses, for example:

```
license.status()            -> "valid" | "no_license" | "expired" | … (from the saved signed answer)
license.is_active()         -> bool
license.includes(type)      -> bool   # "updates", "templates", "addons", "support"
license.features_unlocked(type="") -> bool
license.activate(email, key, mode="")   # user action
license.deactivate()                    # user action and uninstall
license.check(force=False)              # background, at most every 12 h
license.update_available()  -> {version, package, sha256, info} | None
license.download_update()   -> verified file path               # asks update again first
```

Product code calls only these. Nothing else talks to the server or reads the stored state.

## Client rules (all required)

1. **Addresses.** Built-in list: License API address first, then fallbacks, overridable by config/env for the site owner. Try the next address only on network error, timeout, HTTP 5xx or a bad signature, never on a signed refusal. Timeout 5 to 15 seconds.
2. **Signatures.** Built-in public key(s) by `kid`. Accept only answers that verify, are for this site's own domain (computed locally), name this product in the signed text, and are within 24 hours of the local clock. Anything else counts as unreachable.
3. **Packages.** Install only from the signed `package`: a link (match `package_sha256` when given), `github:owner/name[#betas]` (first asset of newest non-draft release, pre-releases only with `#betas`, match GitHub's `digest`), or `url:…/latest.json[#betas]` (match `sha256`). When the answer has `package_sha256` and the release found is its `new_version`, the zip must match that hash. Refuse a zip with no checksum at all. Pointers can also end in `#signed`: then check the release signature too (api.md). Ask `update` again right before every download. Never choose a source the store didn't name.
4. **Offline grace.** Unreachable: keep the last good signed answer (licensed stays licensed; signed end dates still apply on their day). After 30 days unreachable, show a notice with a **Check now** action. Never switch features off because of an outage. An update the last signed answer allowed may still install while unreachable, with the same checks, if it comes from GitHub or another host (rule in [api.md](api.md), "Where updates come from"); otherwise offer none.
5. **Copies.** A copy on another domain/machine identity is unlicensed (it asks only keyless) until activated there. Offer "move the license here" (`mode: move`) and "this is a staging copy" (`mode: staging`).
6. **Offers and features.** A copy that never had a signed answer works fully. After one, follow the last `signature2`-verified `features` (`licensed` = premium features need a valid license) and show Get license / Buy / buy link and no-license wording from `offers`, `unlicensed`, `buy_url`. When `signature3` verifies, follow its `terms` instead (free trial, what happens after the end, free features, usage terms): api.md, "Terms".
7. **Plans.** Offer updates only when `includes` has `updates`; unlock templates/add-ons only from a signed answer that includes them.
8. **Without a key** send only a keyless `update` (domain, product, version), at most every 12 hours, and follow its answer. Nothing is stored server-side beyond domain, product, version, address and time.
9. **Uninstall** tells the store (`event` with `removed`) and frees the license (`deactivate`), then deletes the stored state.
10. **Notices.** Show `notice` (end of support) to the admin. No nagging: one line in the license screen, at most one dismissible notice per state change.
11. **Disclosure.** Document the license server, what is sent and when, the update host, and link the store's terms and privacy policy.
12. **Get license** (`claim`, `claim/status`) answers are unsigned: only activate the handed-over key through signed `activate`. Open checkout links only on a click.
13. **Never on the hot path.** No user-facing request, page load or app start waits for the server. Run checks in the background (scheduler, worker, after start-up).
14. **Closing and moving.** Follow a signed `closing` and `successor` (api.md, "Terms"): a closed product keeps its announced final state without the store, and a moved store is asked at its new address first. Ask the addresses in the signed `servers` first, then the built-in ones.

## What "domain" means outside WordPress

The signed `site` must equal what the client sends as `domain`, normalised (lower case, no `www.`, port kept). Choose one stable identity per installation and document it:

| Product | Use as `domain` |
| --- | --- |
| Self-hosted web app / service | Its public host name (`app.example.com`) |
| WordPress theme | `home_url()` host, like the SDK |
| Desktop / CLI app | A stable per-machine host-like id, e.g. `<machine-id-hash>.device` (keep it lower case, letters, digits, `-`, `.`) |
| SaaS tenant | The tenant's host (`acme.yoursaas.example`) |

The store keeps only lower case letters, digits, `.` and `-` in an id (an underscore makes it empty, so nothing works). For a computer, hash the system's id (`MachineGuid`, `IOPlatformUUID`, `/etc/machine-id`) with the product slug. For a container or an app on a home network, make a random id once and keep it in the app's settings, on a volume. For a tenant of a hosted app, check on the server, never in the browser.

Machine-style ids are real domains to the store and use a site slot, so a plan's *Sites* is then its number of machines or tenants. Local and test names (`localhost`, `*.local`, `*.test`, `*.example`, private IP addresses, and the store's *Test and staging sites* list) don't. A public IP address does. `network` is for WordPress multisite only. Don't send hardware details beyond the id.

## Offline keys (server 1.4.8)

For computers that can't reach the store. The store's administrator makes one on the license screen: `CIELO1.<payload>.<signature>`, one line, checked with the built-in public key and no request. Use `scripts/check_offline_key.py` or `scripts/check-offline-key.mjs`; format and order of checks are in api.md, "Offline keys".

- One entry field takes both: text starting with `CIELO1.` is an offline key, anything else a license key. Accept a `.license` file too, and show the computer ID with a copy button next to it.
- Save the whole text and check it at every start. Never save only the result.
- Online, call `activate` in the background with the `key` and `email` inside and this computer's own ID. The newest signed statement wins: an answer with `ts` later than `issued` replaces the offline key, also a refusal. Unreachable: the offline key stands.
- `ended` (its own last day): ask for a new key or a connection. `expired`: as an expired license online.
- Keep old public keys built in while offline keys signed with them are out, unless that key leaked.
- Tell the store owner the limits: offline it can't be revoked, and one made for any computer isn't counted.

## Storage

Persist: `email`, `key`, `site` (domain it was activated for), last signed answer fields (`status`, `expires`, `plan`, `includes`, `new_version`, `notice`, `updates_end`), `checked` (last attempt), `ok` (last verified answer), and the verified offers (`offers`, `unlicensed`, `buy_url`, `features`), the verified `terms` with their `ts`, and the store's moves. Store the key like a credential (OS keychain / encrypted config where available). On start-up, if stored `site` ≠ current domain, treat as unlicensed copy.

## Editions

`plan` is not signed; `includes` is. Never unlock anything by the plan's name. To sell editions, add a word to what plans can include on the store (filter `cls_include_types`), tick it on the plan, and check it in the signed `includes`.

## Updating outside WordPress

- **Several files per release:** the store pins and signs the SHA-256 of the release's **first** file only. Make that a small `release.json` (`{"product", "version", "files": {"windows-x64": {"url", "sha256"}, ...}}`) and check each file against it.
- **Never a first file of 64 MB or more:** before server 1.4.8 the store takes such a release for swapped and offers no update; from 1.4.8 it doesn't pin it and relies on the host's checksum.
- Desktop apps: download to a temp file, verify SHA-256, then hand to the platform updater; keep the old version until the new one is verified.
- Services/containers: the client can report "update available" and the verified artifact URL; deployment tooling installs it. Never auto-run unverified code.
- Version comparison: semantic versions with pre-releases (`1.3.0-beta.1 < 1.3.0-rc.1 < 1.3.0`). Never `-preview`-style suffixes that sort after the final.

## User agent

Send one of the product's own, such as `acme-widgets/1.0.0`: Cloudflare and some hosts refuse a language's standard one.

## Testing

Use `scripts/sign_test_answer.py` to build a pretend server that signs with a test key, inject that key in test builds only, and cover the cases in testing.md.
