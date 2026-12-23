# Licensing an app that is not a WordPress plugin

How to license a web app, or an app that runs on a PC, Mac or Linux computer, with your Cielo License Server. You sell and manage it in the same place as your plugins, with the same plans, prices and keys. What differs is the app's side: the SDK is for WordPress only, so your app carries a small license client of its own.

This guide has a working one in Python, [examples/app-client/cielo_license.py](../examples/app-client/cielo_license.py). Copy it into a Python app, or use it as the pattern for another language. The store's side is in the [developer guide](GUIDE.md), the full protocol in [API.md](API.md).

The example app is **Acme Notes** (`acme-notes`) and the store `licenses.example.com`. Use your own.

- [1. How it works](#1-how-it-works)
- [2. Decide four things first](#2-decide-four-things-first)
- [3. Set up the app on your store](#3-set-up-the-app-on-your-store)
- [4. Give out keys](#4-give-out-keys)
- [5. Add the client to your app](#5-add-the-client-to-your-app)
- [6. Web apps](#6-web-apps)
- [7. PC, Mac and Linux apps](#7-pc-mac-and-linux-apps)
- [8. Publish releases](#8-publish-releases)
- [9. Another language](#9-another-language)
- [10. Test before you ship](#10-test-before-you-ship)
- [11. Limits to know about](#11-limits-to-know-about)

## 1. How it works

1. You add the app as a product on your store and give out keys: by hand, from a sign-up form, or through WooCommerce.
2. The user types their email and key into the app once. The app sends them to the store with an ID for this installation, and the store answers *valid* or says why not.
3. The app saves the answer. From then on it reads the saved answer and never waits for the store. In the background it asks again about every 12 hours.
4. Every answer is signed. The app has the store's public key built in and ignores anything that key didn't sign, so nobody can pretend to be your store.
5. If the store can't be reached, the last answer stays in force. An outage never turns anything off.

With a normal license key, the app needs to go online to activate, and now and then after that. For a computer that never goes online, you can make an [offline key](#offline-keys).

## 2. Decide four things first

**What uses up a "site".** The store counts *sites*. For an app, a site is one installation, and its ID goes in the field `domain`. A plan's *Sites* is then the number of installations a key works on.

| Your app | One site is | Its ID |
| --- | --- | --- |
| Web app you host, with customer accounts | One customer | Their address on your app, such as `bluebird.acmenotes.example`, or an ID you make, such as `c1042.acmenotes.example` |
| Web app that customers host themselves | One installation | Its public address, such as `notes.customer.com` |
| The same, often on a home or office network | One installation | A random ID, made once and kept in the app's settings |
| App on a PC, Mac or Linux computer | One computer | A hash of the computer's own ID, such as `3f9a0c1d2e4b5a69.device` |

An ID may have lower case letters, digits, dots and hyphens, up to 190 characters. The store refuses anything else, such as an underscore. `www.` is dropped.

It must stay the same for as long as the installation lives, or each change uses up another site. **IDs that look local never count:** `localhost`, private IP addresses such as `192.168.1.20`, names ending in `.local`, `.test` or `.example`, and those on your store's *Test and staging sites* list (`dev.*` and `staging.*` by default). Such an installation can be activated any number of times. If you want to limit it, use a random ID.

**What happens without a license.** By default an app works fully and the store only counts its installations. You can switch its premium features to *Need a license* on the store at any time, without a new release, but only for features your app already asks about (section 5). So build the questions in from the start, even while everything is free.

**What tells your editions apart.** The signed part of an answer says what a license *includes*: `updates`, `templates`, `addons`, `support`. The plan's name (`plan`) is not signed, so never unlock anything by it. To sell a Team edition with more features, add a word of your own on the store, in a small plugin or mu-plugin:

```php
add_filter( 'cls_include_types', function ( $types ) {
	$types['team'] = 'Team features';
	return $types;
} );
```

It becomes a tick box on every plan, and the app asks `lic.includes("team")`.

**Where updates come from.** GitHub releases, a file on your own host, or nowhere: a web app you host needs no updates from the store. See section 8.

## 3. Set up the app on your store

1. **Licenses > Settings > Products > + Add a product.** *Product ID* such as `acme-notes` (never change it after the first release), *Name*, and *Sites*: the number of installations a key covers.
2. Set *Updates from* to match section 8. Leave *Multisite networks* alone: it does nothing for an app.
3. Under *Sites without a license*, choose the *License type*. *License optional* is the default.
4. Add **plans** if you sell more than one kind, for example Personal (1 computer), Family (5) and Team (20, includes *Team features*).
5. Save, then open **Licenses > Integrate**, pick the app and download **`cielo-license.json`**. It holds the store's addresses and public key. Put it in your app. Nothing in it is secret. You don't need the SDK zip.
6. **Licenses > Settings > Emails:** some built-in texts still speak of plugins and sites. Read *License key*, *Confirm a free license* and *Renewal reminder*, and reword them so they fit apps too. The texts are shared by all your products.

All product and plan fields are explained in the [developer guide, section 4](GUIDE.md#4-add-a-product-for-each-plugin).

## 4. Give out keys

**By hand.** This needs no WooCommerce and works for any app:

1. **Licenses > Add license.** The key is filled in for you.
2. Enter the owner's email, choose the app under *Plugin*, choose the plan, set *Updates through* (empty for lifetime) and *Sites at a time*, and click **Publish**.
3. Send the key yourself, or tick **Email the key to the owner when I update** and click **Update**.

The key works at once. The user enters the same email and key in the app. You can change its end date, change its number of installations, free one, or revoke the key on the same screen, and the app follows at its next check.

### Offline keys

*(Server 1.4.8 or later.)* For a computer that can't reach your store, make a key the app can check by itself. It is one long line that starts with `CIELO1.`, signed by your store.

1. In the app, the user copies the computer's ID from the license screen and sends it to you.
2. Open the license and tick **Make an offline key when I save**. Paste the ID under *Only for this computer ID*, and give a last day if you want one.
3. Click **Update**, then copy the key or download it as a `.license` file and send it.
4. The user pastes it into the same field as any other key.

**Know its limits.** While the app is offline, nothing you change reaches it: not revoking, a refund, a renewal or a new plan. Only the last day in the key ends it, so give one whenever that matters. A key made without a computer ID works on any number of computers, and none of them are counted.

If the computer does go online later, your store's answer takes the offline key's place, also when it is a refusal. More in the [developer guide](GUIDE.md#offline-keys-for-apps).

**Other ways**, the same as for plugins: a free sign-up page, *Get license* inside the app, and WooCommerce. See the [developer guide, section 5](GUIDE.md#5-give-out-licenses). From a script or another system, use the [management API](API.md#management-api-144).

## 5. Add the client to your app

The example needs Python 3.9 or later and one package: `pip install cryptography`.

**Start it once**, when the app starts:

```python
from cielo_license import License, LicenseError, machine_id

lic = License("cielo-license.json", version="1.0.0",
              state_file=settings_folder + "/license.json",
              install=machine_id("acme-notes"))   # or the installation's address: sections 6 and 7
lic.start()                                       # checks in the background, never holds the app up
```

**Ask before a premium feature**, both where you show it and where it runs. This reads the saved answer, so ask every time:

```python
if lic.allowed("export-pdf"):
    export_pdf()
```

`allowed()` follows what you set on the store: license needed or not, free trial, grace days, features that stay free, and what happens after a license ends. Never lock the user out of what they already made: keep it readable, exportable and deletable.

**A license screen** with two fields, email and key, and a few buttons:

```python
MESSAGES = {
    "invalid": "This key was not found. Copy it again from the license email.",
    "email_mismatch": "This key belongs to another email address.",
    "wrong_plugin": "This key is for another product.",
    "domain_limit": "This license is already used on as many computers as it allows.",
    "replaced": "This key was replaced. Use the new one from your license email.",
    "expired": "This license has ended.",
    "revoked": "This license was turned off. Please contact us.",
    "site_blocked": "Please contact us about this license.",
    "rate_limited": "Too many tries. Please wait ten minutes.",
    "unreachable": "The license server did not answer. Please try again later.",
    "offline_invalid": "This key is not complete. Copy all of it, or use the file.",
    "offline_wrong_computer": "This key was made for another computer.",
    "offline_wrong_plugin": "This key is for another product.",
    "offline_clock": "Please set this computer's date and time first.",
    "offline_ended": "This offline key has ended. Please ask for a new one.",
    "offline_expired": "This license has ended.",
    "offline_replaced": "This offline key is out of date. Use your license key, or ask for a new one.",
}

try:
    lic.activate(email, key)
except LicenseError as e:
    show(MESSAGES.get(e.status, "This license could not be turned on."))
```

The key field takes an offline key too: `activate()` sees the difference, needs no email for it, and makes no request. The app keeps the whole key and checks it again every time it asks.

| Button | Call |
| --- | --- |
| Activate | `lic.activate(email, key)` |
| Move the license here (offer it after `domain_limit`) | `lic.activate(email, key, mode="move")`. It frees **every** installation the license is on, then turns this one on. |
| Deactivate on this computer | `lic.deactivate()` |
| Check now | `lic.check(force=True)` |
| Get a free license | `lic.claim(email)`, then `lic.poll_claim()` every 5 seconds until it returns `True`. The store emails a link to confirm. |
| Buy | Open `lic.claim(email, plan["id"])` in the browser, then poll the same way. The key arrives by itself after payment. |

These calls wait for the store, so run them in a worker thread, not on the interface's own.

`lic.screen()` gives what else to show: the standing (`licensed`, `trial`, `grace`, `ended`, `unlicensed` and so on), the end date, plans on sale with prices, the link to the customer's account, your usage terms, a notice, whether a new version is out, and `unreachable_30_days`. Show the installation's ID too, `screen()["install"]`: customers see it on My licenses when they free an old computer, and need it to ask for an offline key. Give it a copy button.

**When the app is uninstalled**, call `lic.uninstall()`. It frees the license for another computer.

**Tell your users** in your privacy text what is sent and when: the email and key once entered, the installation's ID, the product and its version, on activation and about twice a day. The store keeps no IP addresses.

## 6. Web apps

**A web app you host.** The license belongs to a customer, not to a browser. Everything runs on your server:

- Make one `License` per customer, with the customer's ID as `install`. Never send keys or license calls from the browser, and never let a browser decide what is unlocked.
- Keep the state in your database: make a subclass with your own `load()` and `save()`, and pass an empty `state_file`.
- Don't call `start()`. Run `check()` for each customer from a scheduled job every hour; it only asks the store when 12 hours have passed.
- Spread the calls out. The store takes 600 calls in 10 minutes from one address. With more than a few thousand customers, raise it with the filter `cls_rate_limits`.
- When a customer closes their account, call `deactivate()`.

If customers only ever pay on your own site and you have accounts already, compare this with plain subscription billing: the license server earns its place when the same customers also have your plugins or desktop apps, or bring a key from elsewhere.

**A web app that customers host themselves:**

- `install` is the public address from the app's settings, not from the request: a request's `Host` header can be faked. If it often runs without a public address, use `random_id()` once and save the result in the app's settings.
- In Docker, keep the state file and that ID on a volume, or every new container looks like another installation.
- With several worker processes, let one run `start()`. The others read its results with `lic.state = lic.load()`, for example once a minute.
- Show the license screen to administrators only.

## 7. PC, Mac and Linux apps

`machine_id("acme-notes")` makes the ID from the computer's own:

| System | Taken from |
| --- | --- |
| Windows | `MachineGuid` in the registry |
| macOS | The hardware UUID |
| Linux | `/etc/machine-id` |

Only a hash leaves the computer, and it differs for each of your products. It survives reinstalling the app, so that uses no second site. Reinstalling the system usually changes it: then the user picks *Move the license here*. Cloned virtual machines can share one ID.

It returns an empty text when the system has no ID, as in some containers. Then use `random_id()` once and save it:

```python
install = machine_id("acme-notes") or settings.setdefault("install_id", random_id())
```

- **The state file** goes in the user's settings folder: `%LOCALAPPDATA%\Acme Notes`, `~/Library/Application Support/Acme Notes` or `~/.config/acme-notes`. The example makes it readable by that user only on Mac and Linux. For more, keep the key in the system's password store.
- **Several users on one computer** each enter the key, and it counts once.
- **A copy of the folder on another computer** is not licensed: the ID no longer matches, and the key is not sent from there.
- **A command-line tool** that runs for a second never gets to a background check. Call `lic.check()` at the end of a run: it asks only when 12 hours have passed, but can then take some seconds.

## 8. Publish releases

Skip this for a web app you host.

An app usually has a file for each system, but the store checks one file per release: **the first one**. So make the first file a small list, `release.json`, that names the others with their SHA-256:

```json
{
  "product": "acme-notes",
  "version": "1.1.0",
  "files": {
    "windows-x64": { "url": "https://github.com/acme/notes/releases/download/v1.1.0/AcmeNotes-1.1.0.exe", "sha256": "…" },
    "macos":       { "url": "https://github.com/acme/notes/releases/download/v1.1.0/AcmeNotes-1.1.0.dmg", "sha256": "…" },
    "linux-x64":   { "url": "https://github.com/acme/notes/releases/download/v1.1.0/AcmeNotes-1.1.0.AppImage", "sha256": "…" }
  }
}
```

The store signs the SHA-256 of `release.json`, and `release.json` has the SHA-256 of each file, so every download can be checked.

- **GitHub releases:** set *GitHub repo*. Make a draft release tagged `v1.1.0`, upload `release.json` **first**, then the other files, and publish. The files must be public.
- **Another host:** set *latest.json address* to a file such as `{"version": "1.1.0", "package": "https://dl.example.com/notes/1.1.0/release.json", "sha256": "…"}`. Upload the files first and change this one last.

Don't use an installer itself as the first file when it is 64 MB or larger. Before 1.4.8 the store then offers no update at all, and from 1.4.8 it relies on the host's own checksum.

In the app, after the user clicks *Update*:

```python
path = lic.download_update("windows-x64", download_folder)   # None: nothing newer
```

It asks the store again, downloads, checks every SHA-256 and returns the file, or raises `LicenseError`: `no_updates` (this license has none), `bad_checksum`, `bad_release` or `unreachable`. Starting the installer is up to your app. Sign installers for Windows and macOS as usual: this check doesn't replace that. If the app came from a package manager or an app store, or runs in Docker, only show that a new version is out.

The example leaves out two things: betas, and release signatures. Keep the product's *Release signatures* on *Not required*, or add that check ([API.md](API.md#signed-answers)).

## 9. Another language

Any language that can send HTTPS requests and check an Ed25519 signature will do. Follow the Python example function by function; it is about 600 lines. Checked signature code for JavaScript (Node 18 or later) is in [verify-answer.mjs](../skills/cielo-license-integration/scripts/verify-answer.mjs).

Every client must:

1. Build in the store's addresses and public keys. Never fetch the key while running.
2. Believe only an answer signed by that key, for this product, this installation and this call, less than a day old. Treat anything else as "the store can't be reached".
3. Ask the next address only when one can't be reached, never after a refusal.
4. Keep the last signed answer through any outage. After 30 days show a notice, and turn nothing off.
5. Ask at most every 12 hours, in the background, and wait an hour after a failure.
6. Send no key without a license, or from a copy with another ID.
7. Read `terms` only after `signature3` checks out, never replace them with older ones, and follow `closing`, `servers` and `successor` in them ([API.md](API.md#signed-answers)).
8. Install only files whose SHA-256 leads back to the signed answer.
9. Free the license on uninstall.
10. If it takes offline keys, check them as [API.md](API.md#offline-keys) says, at every start. Ready-made checks for Python and JavaScript are in the [skill's scripts](../skills/cielo-license-integration/scripts/).

Two things often go wrong. The signed text uses each field exactly as it was sent, so check the signature on `terms` before you parse it. And send a `User-Agent` of your own, such as `acme-notes/1.0.0`: Cloudflare and some hosts turn away the standard one of a programming language.

With Claude, the [integration skill](../skills/cielo-license-integration/SKILL.md) knows these rules and can write the client.

## 10. Test before you ship

Give yourself a license by hand with *Sites at a time* 1, and check:

- [ ] Without a license the app starts and works as you set it on the store.
- [ ] A wrong key, a wrong email and another product's key each give a clear message.
- [ ] The key turns the app on, and it is still on after a restart.
- [ ] A second computer is refused, and *Move the license here* works. The first one notices at its next check.
- [ ] With the network off, the app starts just as fast and everything stays on.
- [ ] *Revoke* the license on the store, click *Check now*: if the app's features need a license, the premium ones go off, and the user's own work can still be opened.
- [ ] With *Updates through* in the past, the app says the license has ended.
- [ ] With the network off, an offline key for this computer turns the app on. On another computer, or with one character changed, it is refused.
- [ ] A new release is offered, downloaded and checked. With one character changed in `release.json`, it is refused.
- [ ] Deactivate and uninstall free the computer on the license's screen on the store.

Test IDs such as `pc1.test` never use up a site; use names like `pc1.device` to try the limit. The example's own tests, [tests/app_client_test.py](../tests/app_client_test.py), show how to play these cases automatically.

## 11. Limits to know about

- **It keeps honest people honest.** Someone who can change the app's code can remove the check. For a web app you host, the check runs on your server and can't be removed.
- **Mobile apps** can use the same calls, but app stores have their own rules about selling digital features outside them. Read those before you sell keys for one.
- **The library** (Licenses > Library) can hold *Template* and *Content* files for an app, as JSON. *Add-on* takes only WordPress plugins. The example has no code for it; see *Library* in [API.md](API.md).
- **Words on the store** such as "plugin" and "site" also stand for your app and its installations, on My licenses and in the admin.
- **The system report** on Licenses > Sites is for WordPress. An app shows up there with its ID and version only.
