# Find out what is wrong

Start with what the License box or the API says, not with the code. Ask for the exact words and the site's address, and whether it is one site or all. **One site:** its license, address, clock or outgoing connections. **All sites:** the store, its host or the product's settings.

Never ask for the signing key. To look up a license, the owner searches Licenses by email or site; nobody needs to send you a key.

## By status

| Status or message | Cause | Do |
| --- | --- | --- |
| `invalid` | Key mistyped, or from another store | Copy it from the license email; check the store's address in `cielo-license.json` |
| `email_mismatch` | Another email than the license's | Use the email the key was sent to, or the owner changes *Owner email* |
| `wrong_plugin` | The key is for another product, or the slug differs | Compare `slug` in `cielo-license.json` with the Product ID on the store |
| `domain_limit` | In use on as many sites as allowed | Free a site (My licenses, or the old site's License box), or raise *Sites at a time* |
| `site_inactive` | The site's address changed, or it is a copy | Activate again, *Move the license here*, or *This is a staging copy* |
| `expired`, `revoked` | Ended; turned off or refunded | Renew or extend; set the status back to Active |
| `replaced` | The store issued a new key | Enter the new one from the license email |
| `staging_limit`, `staging_used` | Three copies already, or this one's 14 days are over | Deactivate one, or add the address under Site rules > Test and staging sites |
| `site_blocked` | The owner blocked the site | Licenses > Sites > *Unblock* |
| `rate_limited` (429) | Too many calls; behind a proxy, every site may look like one visitor | Wait 10 minutes; set *Visitor address from* on the Advanced tab |
| `read_only` (503) | A backup server answered | Wait for the main server, or make the backup the master |
| `free_closed` | Outside *Free from* and *Free until* | Fix the dates (UTC) |
| "holding back version …" | The release's zip was replaced after the store saw it | Publish a new version. If the owner didn't replace it, treat the GitHub account as possibly broken into |
| "The license server did not answer" | See the next part | |

## "The license server did not answer"

The SDK says this when no address gave an answer it can trust. In this order:

1. **Does the API answer?** From your own machine, ask several times, not once:

   ```bash
   for i in $(seq 12); do curl -s -A "WordPress/6.8; https://example.com" \
     https://licenses.example.com/wp-json/cielo-licenses/v1/public-key | head -c 60; echo; done
   ```

   Every line should start with `{"alg":`.
2. **A 404 or a host's default page:** the subdomain isn't attached to the store's site on the web host. A certificate error: the certificate doesn't cover it.
3. **The wrong key:** the `kid` in that answer must be in `client.public_keys` in the plugin. If not, the plugin was built for another key or store; download `cielo-license.json` again and release.
4. **The site's clock** is more than a day off: answers are refused. Compare Tools > Site Health > Info with the real time.
5. **The site can't reach out:** a firewall, or `WP_HTTP_BLOCK_EXTERNAL`. On that site's server: `wp eval 'print_r( wp_remote_get( "https://licenses.example.com/wp-json/cielo-licenses/v1/public-key" ) );'`
6. **A redirect:** 301 and 302 turn POST into GET. The address must answer itself, or redirect with 308.

Meanwhile nothing breaks on the site: a saved license stays valid, and features stay as they are.

### A web page instead of an answer

Lines that start with `<`, often only some of them, with "One moment, please…" or "Checking your browser": the store's host puts a bot check before the API, and a plugin can't pass it. Status 200 makes it easy to miss. The owner asks the host to leave `/wp-json/cielo-licenses/*` out of the check, or adds a rule on Cloudflare that skips bot and browser checks for that path. Confirm with a dozen requests that all return JSON.

Until then: saved licenses stay valid, and an update already allowed still installs with SDK 1.2.6 (older ones fail and can try again). *Activate* and *Get license* fail until a call gets through. *Deactivate* removes the key from the site but doesn't free it on the store, so the owner frees it on the license screen.

## Updates

| What they see | Look at |
| --- | --- |
| "Up to date", but a newer version is out | With an SDK before 1.2.7 this also shows when the store can't know: no product with that ID (add it under Settings > Products), no repo on the card, no release, or GitHub refusing the store's address (add a token). SDK 1.2.7 names the reason: "Could not tell whether … is the newest version" |
| No update at all | Is there a release with the zip as its first asset, not a draft or pre-release, in the repo named on the card? Is the repo public? The store looks again after up to an hour; **Check for updates** asks at once |
| An update, but no "Update now" | The site has no license that includes updates, and *Updates without a license* is *See new versions* |
| "Download failed", a checksum or a signature | Was the zip replaced? Is *Release signatures* on *Required* while a release has no `.sig`? |
| It installs as a second plugin | The zip's top folder isn't the plugin's folder name |
| The version never goes away | `Version:` in the zip is lower than the tag |
| Nothing on Dashboard > Updates, but the link finds it | The site can't reach api.wordpress.org, so WordPress skips the check |
| No **Check for updates** link | SDK older than 1.2.3; ship the current one |

## Features

- **A premium feature works without a license.** That is the default. Is *Features without a license* set to *Need a license*? Is the site in its trial, on *Full access*, or from before a change for *New installs only*? Did it check since (**Check now**)? Only then look for a place in the code that doesn't ask.
- **A premium feature is off with a valid license.** The keys `templates` and `addons` need a plan that includes them. Is the key spelled the same in the code and on the card?
- **Everything works on localhost.** Local sites that never reached the store follow `client.local_mode`, which is `full` by default.
- **`cielo_license()` is null.** It was called before `plugins_loaded` priority 2.
- **"Class not found" or a fatal error at activation.** The `cielo-license/` folder is missing from the zip.

## Buying

- **No plans or Buy button:** the WooCommerce product is still a draft, out of stock or without a price; or the site hasn't checked since.
- **Paid, but no key:** the order must be *Processing* or *Completed*. On a shop that sells for another server, Licenses > Nodes shows what waits and why.
- **No email:** Settings > Emails > *Emails sent* shows whether it left the store. Then it is SMTP or spam.

## When you fix something

Say what the cause was and how you know. Change one thing at a time, check it with a real request or **Check now**, and leave production settings, licenses and releases to the owner unless they told you to change them.
