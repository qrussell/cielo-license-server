# Software that is not a WordPress plugin

Themes, desktop apps, CLIs, mobile apps, self-hosted services and SaaS can't use the PHP SDK. They write a small client in their own language against the API (api.md) and must keep every client rule below. The principles in SKILL.md apply as written.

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
4. **Offline grace.** Unreachable: keep the last good signed answer (licensed stays licensed; signed end dates still apply on their day). After 30 days unreachable, show a notice with a **Check now** action. Never switch features off because of an outage. No new update is offered while unreachable.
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

## Updating outside WordPress

- Desktop apps: download to a temp file, verify SHA-256, then hand to the platform updater; keep the old version until the new one is verified.
- Services/containers: the client can report "update available" and the verified artifact URL; deployment tooling installs it. Never auto-run unverified code.
- Version comparison: semantic versions with pre-releases (`1.3.0-beta.1 < 1.3.0-rc.1 < 1.3.0`). Never `-preview`-style suffixes that sort after the final.

## Minimal Python client sketch

```python
import json, time, urllib.request
from verify_answer import verify  # scripts/verify_answer.py

SERVERS = ["https://licenses.example.com/wp-json/cielo-licenses/v1/",
           "https://shop.example.com/wp-json/cielo-licenses/v1/"]
PUBLIC_KEYS = {"3f9a0c1d2e4b5a69": "base64 public key"}
PRODUCT, VERSION = "acme-widgets", "1.0.0"

def call(action, domain, key="", email="", **extra):
    body = json.dumps({"license_key": key, "email": email, "domain": domain,
                       "plugin": PRODUCT, "version": VERSION, **extra}).encode()
    for base in SERVERS:
        try:
            req = urllib.request.Request(base + action, body, {"Content-Type": "application/json"})
            with urllib.request.urlopen(req, timeout=10) as r:
                answer = json.load(r)
        except Exception:
            continue                          # unreachable: next address
        if verify(answer, action, PRODUCT, domain, PUBLIC_KEYS):
            return answer                     # signed: an answer, even a refusal
        # bad signature: treat as unreachable, try the next address
    return None                               # keep the last good answer
```

Add scheduling (12 h), the 30-day notice, storage, offers from `signature2` and package handling per the rules.

## Testing

Use `scripts/sign_test_answer.py` to build a pretend server that signs with a test key, inject that key in test builds only, and cover the cases in testing.md.
