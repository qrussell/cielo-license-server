# Client API

Base: `https://<store>/wp-json/cielo-licenses/v1/`. Client sites `POST` JSON:

```json
{ "license_key": "CIELO-…", "email": "owner@example.com", "domain": "example.com", "plugin": "professional-notebook", "version": "1.0.0" }
```

`domain` may be a URL; the server keeps the host only, lower case, without `www.`. Every answer is HTTP 200 with a `status` (HTTP 429 with `rate_limited` after 120 calls in 10 minutes from one IP).

| Endpoint | Answers |
| --- | --- |
| `activate` | `valid` (+ `expires`: `YYYY-MM-DD` or `lifetime`) · `domain_limit` (+ `domain`: where it is active) · refusals |
| `deactivate` | `deactivated` · `not_active` · refusals (an expired or revoked license can still be deactivated) |
| `verify` | `valid` · `site_inactive` (this domain is not active) · refusals |
| `update` | as `verify`, plus `new_version` (always) and `package` (a download link for one hour, only when `valid`) |
| `download` (GET) | the signed link from `update`: redirects to the release zip, 403 once expired, changed or no longer licensed |

Refusals: `invalid` (key not found), `email_mismatch`, `wrong_plugin`, `revoked`, `expired`.

Once the store has announced the end of support for a product (at least a year ahead), every `valid` answer also carries `updates_end` (`YYYY-MM-DD`) and `notice` (words to show the site owner). After that day `update` gives no `package`.

An end date counts through that day (UTC). After it the client plugin keeps working; only downloads stop.

**Older clients** (1.0.x, such as Cielo Product Fields) call `verify` with `license_key` and `domain` only. Without `email` the server keeps the old behaviour: the domain is added if the license has room. Licenses made before 1.1.0 have no site limit; new licenses have the product's limit (1 by default).

Hooks: `cls_license_activated`, `cls_license_deactivated` (license, domain); filters `cls_products`, `cls_download_url` (serve private zips yourself).
