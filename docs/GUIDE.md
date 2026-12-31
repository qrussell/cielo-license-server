# Cielo License Server: guide for plugin developers

How to use Cielo License Server to give out license keys for WordPress plugins you make, and how to add licensing to those plugins. For a web app or an app for PC, Mac or Linux, see [Licensing an app that is not a WordPress plugin](APPS.md). Written for version 1.4.12. The pictures show a demo store with made-up products and customers.

| You want to | Go to |
| --- | --- |
| Set the store up for the first time | [Section 3](#3-set-up-your-store), and Licenses > Setup in your store |
| Add a plugin to the store | [Set up a product from GitHub](#set-up-a-product-from-github) |
| Choose free, paid, a trial or premium features | [Common set-ups](#common-set-ups) |
| Put licensing in a plugin | [Quick start: the SDK](#quick-start-the-sdk-two-lines) |
| Watch how it works | The [walkthrough](https://license-server.cielocloud.org/#walkthrough), 4 minutes, with chapters |
| Have an AI assistant do it with you | [Work with an AI assistant](#work-with-an-ai-assistant) |
| Give a plugin a public page | [Product pages](#product-pages) |
| Release a new version | [Section 7](#7-publish-releases) |
| Help a customer | [Section 8](#8-day-to-day) |
| Find out why something doesn't work | [Section 10](#10-troubleshooting) |

- [1. What a license does](#1-what-a-license-does)
- [2. How the pieces fit](#2-how-the-pieces-fit)
- [3. Set up your store](#3-set-up-your-store)
- [4. Add a product for each plugin](#4-add-a-product-for-each-plugin)
- [5. Give out licenses](#5-give-out-licenses)
- [6. Add licensing to your plugin](#6-add-licensing-to-your-plugin)
- [7. Publish releases](#7-publish-releases)
- [8. Day to day](#8-day-to-day)
- [9. Test before you ship](#9-test-before-you-ship)
- [10. Troubleshooting](#10-troubleshooting)
- [11. Reference](#11-reference)

## 1. What a license does

A license brings **updates** and, where you choose so, premium features, templates and add-ons. By default a plugin keeps working fully without a license, and after one ends, every site gets one-click updates, licensed or not, and is counted under Licenses > Installations. Each product can instead keep updates for licensed sites only, or need a license for the [premium features](#premium-features) you name.

Each license has:

| | |
| --- | --- |
| **Key** | `CIELO-` and 20 letters and digits. Made by the server. It stays the same, also on renewal, unless you [issue a new one](#8-day-to-day). |
| **Owner email** | A site must send the email and the key together. The account with this email sees the license on **My licenses**. |
| **Plugin** | One product slug, or `all-access` (every product; given by hand only). |
| **Kind** | Free (sign-up form), paid (WooCommerce) or given by hand. |
| **Plan** | The license type, such as `free`, `lifetime` or `yearly` (section 4). It decides the term, sites and what the license **includes**: `updates`, `templates`, `addons`, `support`. |
| **Updates through** | A date, or blank for lifetime. After it, updates stop; the plugin keeps working, and its premium features follow the product's [settings](#sites-without-a-license). |
| **Sites at a time** | How many sites the same key can be active on. Usually 1; 0 means no limit. Local, test and staging sites never count, and a multisite network can count once. See [How sites are counted](#how-sites-are-counted). |
| **Status** | Active, revoked (turned off by you) or expired. |

## 2. How the pieces fit

```
 Your store (WordPress + Cielo License Server)          Customer's site (your plugin + the client)
 ├─ Licenses > Settings: one row per plugin             ├─ License box: email + key → Activate
 ├─ Free sign-up page, My licenses page                 ├─ every ~12 h, WordPress's update check:
 ├─ WooCommerce product → paid licenses                 │     POST /update → new_version + where to download
 ├─ signs every answer (Ed25519) ───────────────────────┤     (checked with the public key built in)
 └─ License API address, e.g.                           │
    licenses.example.com/wp-json/cielo-licenses/v1/ ◄───┘
          │
          └─ tells licensed sites where the update is (per product: the GitHub repo,
             another host's latest.json, or a one-hour link on this server);
             the plugin downloads the zip from there, never from the store
```

1. You set up the store once (section 3) and add a row for each plugin (section 4).
2. Customers get keys: free from a sign-up form, paid from WooCommerce, or from you by hand (section 5).
3. Your plugin ships the client (section 6). The site owner types the email and key once.
4. You publish a GitHub release (section 7). Licensed sites see it in Dashboard > Updates and install it like any update.

## 3. Set up your store

You need a WordPress site (6.2 or later, PHP 7.4 or later) that sends email reliably. WooCommerce is needed only for paid licenses.

Licenses > **Setup** is a checklist of these steps. It says which are done, links each one to its screen, and lets you **Check the address** and **Send me a test email**.

![Licenses > Setup: the checklist, with what is done and what is left](assets/setup.webp)

1. **Install.** Zip the `cielo-license-server` folder, upload it under Plugins > Add New > Upload, and activate it. A **Licenses** menu appears.
2. **Store settings** (Licenses > Settings > Store):
   - *Store name in emails*: defaults to the site title.
   - *My licenses page*: the address of the page from step 3. License emails link to it.
   - *News box text*: the unticked box on the sign-up form. The text someone agreed to is saved with their consent.
   - *License terms*: shown on the sign-up form, WooCommerce product pages, receipts, license emails and My licenses. The default says lifetime updates last as long as you offer them and that you may stop with at least a year's notice. Have your own wording checked; this is not legal advice. Each saved change of the text becomes a new numbered **version** (earlier versions are kept as they were, and listed under the field), and every license records the version its holder accepted and when: on the license screen and in the licenses backup. Renewals record the version in force at checkout.
3. **Pages.** Make a page called *My licenses* with the shortcode `[cielo_my_licenses]`. For free licenses, make one *Sign up* page with `[cielo_license_signup]` and pick it as *Sign-up page*, or one page per plugin with `[cielo_license_signup product="acme-widgets"]` (the Product ID from its card). See [Free sign-up](#free-sign-up).
4. **Client plugins** (Licenses > Settings > Client plugins):
   - *License API address*: the address your plugins call, built into each of them. Best on its own subdomain pointed at the store (such as `https://licenses.example.com/wp-json/cielo-licenses/v1/`), so the main site can move without breaking licenses. Empty = the store's own address. Download links use it too. If it ever has to change, keep the old address answering for at least a year with a **308** redirect (301 and 302 turn the plugins' POST into a GET), and watch Licenses > Installations until no site uses it.
   - *Signing key*: every answer to a plugin is signed. Copy the public key and its id from here into each plugin (section 6). **Back it up** with Licenses > Setup > Signing key > Download the signing key backup (a `CLS_SIGNING_SECRET` line for `wp-config.php`; the tab also has a Copy button for the public key): if it is lost, every plugin needs an update with a new public key. Then paste that line into `wp-config.php` and press **Remove the copy in the database** there, so database backups no longer hold the key (Tools > Site Health checks this). Needs PHP's sodium extension (standard since PHP 7.2).
   - *Product for older clients*: only if you have sites running a 1.0.x client that sends no product (see section 11). Otherwise leave it.
   - *Visitor address from* (on the **Advanced** tab): rate limits count requests per visitor address. Behind Cloudflare choose `CF-Connecting-IP` (trusted only from Cloudflare's published addresses, refreshed weekly from `api.cloudflare.com`). Behind your own proxy choose its header and list its addresses under *Trusted proxy addresses*. With no proxy keep *The connection*.
   - *GitHub token*: optional for public repos, needed for private ones; give it read access to the repos' contents only (GitHub: a fine-grained token, *Contents: Read-only*, with every private repo of your products selected). It also lets products with *Updates from: This server* deliver the release zip of a private repo. Raises GitHub's limit from 60 to 5,000 release lookups an hour. Without it the server uses the last release it saw whenever GitHub refuses.
5. **Optional:** if you are behind Cloudflare, add the rate limiting rule described under Licenses > Settings > Advanced.
6. **Privacy page:** add the suggested text from Settings > Privacy (license accounts, licensed sites, news consent).

### Find your way around

The Licenses menu goes from daily work to the server itself: **Licenses**, **Add license**, **Sites** and **Installations**; then **Settings** and **Library** (what you give and sell); then **Setup**, **Integrate** and **Nodes** (the server, your plugins and other stores); then **Audit log** and this guide. Two screens have tabs:

| Licenses > Settings | What is on the tab |
|---|---|
| **Products** | *Set up a product from GitHub*, and a card per plugin |
| **Plans** | The kinds of license per plugin, with prices |
| **Store** | Store name, *My licenses* and *Sign-up* pages, news text, license terms, colors of the customer pages |
| **Emails** | Renewal reminders, the text of each email, the emails sent |
| **Site rules** | *Full access* and *Test and staging sites* |
| **Client plugins** | License API address, public key, GitHub token, product for older clients |
| **Webhooks** | Addresses told about license changes, and deliveries |
| **Advanced** | Visitor address, trusted proxies, the Cloudflare rule, what deleting the plugin removes |

| Licenses > Setup | What is on the tab |
|---|---|
| **Checklist** | The steps to go live, *Check the address*, *Send me a test email* |
| **Signing key** | Public key, its backup, changing the key |
| **Backup and restore** | Download every license as JSON or CSV, restore from a file |
| **Close or move** | Retire a product, close the store or move it |

![Find a setting: typing a word lists the matching fields on every tab](assets/find-a-setting.webp)

- **Find a setting** (top right of Settings) looks through every tab, product and plan by name and description. Add the plugin's name to narrow it down, such as `betas acme`. Enter opens the first result. It also knows what is on the other screens, such as the backups.
- **Save Changes** saves every tab it shows on together, so you can go from tab to tab before saving. *Emails* and *Webhooks* have a button of their own. Leaving with unsaved changes asks first.
- Each tab has its own address, and links to the page from before the tabs still open the right one.

### Give the license API its own address

A subdomain such as `licenses.example.com` that points at the store is optional but recommended: plugins build the address in, so with a subdomain you can later move the license server by changing one DNS record. It is the same WordPress site; nothing is installed twice.

1. **DNS.** Add a **CNAME** record: name `licenses`, target your store's domain (`example.com`). A CNAME holds only a host name, never a path. On Cloudflare, leave it **Proxied** (orange cloud); Cloudflare's certificate covers the subdomain.
2. **Web host.** Tell the host that the new name belongs to the store's site. Without this the host answers **404** (or its default page) before WordPress sees the request.
   - **cPanel:** Domains > Create a New Domain, enter `licenses.example.com`, tick **Share document root** with the store's domain. Older cPanel: Aliases or Parked Domains.
   - **Plesk:** the store's domain > Add Domain Alias.
   - **Managed WordPress hosts:** the site's Domains page > add a domain or alias.
3. **HTTPS.** The origin needs a certificate for the new name when Cloudflare's SSL mode is *Full (strict)* or there is no Cloudflare: use the host's SSL / Let's Encrypt page (often automatic once the domain is added).
4. **Check in a browser:** `https://licenses.example.com/wp-json/cielo-licenses/v1/public-key` shows the same JSON (`alg`, `kid`, `public_key`) as the store's own address. WordPress answers API calls on the extra name without redirecting to the main domain.
5. **Settings > Client plugins:** enter `https://licenses.example.com/wp-json/cielo-licenses/v1/` as *License API address*, save, then press **Check the address** on Licenses > Setup.
6. In each plugin, list the subdomain address first and the store's own address (`https://example.com/wp-json/cielo-licenses/v1/`) as the fallback (section 6), and keep both answering.

If the subdomain doesn't answer yet, leave *License API address* empty: everything keeps using the store's own address.

## 4. Add a product for each plugin

Licenses > Settings > **Products** has one card per plugin. A closed card shows the plugin's name, slug and a line of its main settings (free window, WooCommerce product, where updates come from, what sites without a license get). Click a card to open it; **Open all** and **Close all** sit above the list. Inside, the fields are in groups, with a button for each at the top of the card: [Basics](#product-basics), [Free licenses](#free-licenses), [Paid licenses and sites](#paid-licenses), [Product page](#product-pages), [Updates](#where-updates-come-from), [Sites without a license](#sites-without-a-license) and [Ending support](#ending-support). Each field has its explanation under it, and each group has a **Help** link to its part of this guide.

- **Add a plugin:** open **+ Add a product** at the end of the list, fill it in, and click **Save Changes** at the bottom of the page. Or let the plugin's repo describe itself (next section).
- **Change a plugin:** open its card, change the fields, Save Changes. Every installed copy follows at its next check (about every 12 hours), with no plugin release: the server decides, never the plugin.
- **Remove a plugin:** clear its *Slug* and save. Its licenses stay in the list but no longer work with any product.
- **Nothing is saved** until you click Save Changes. If a field in a closed card needs fixing, the browser opens that card and points at it.

![Settings > Products: one card per plugin, with its main settings on the closed card](assets/products.webp)

### Set up a product from GitHub

The quickest way to add a plugin: paste the repo's address, check, save, download.

1. Open **Set up a product from GitHub** at the top of Licenses > Settings > Products and paste the **GitHub repo address**: `https://github.com/[owner-username]/[repo-name]`, such as `https://github.com/acme/acme-widgets`. The owner is the GitHub account's name and the repo is the project's name; the browser's address bar on the project's GitHub page has both. `acme/acme-widgets` works too, and a `/tree/<branch>` address reads that branch.
2. Click **Fill in from GitHub**. If the repo has a `cielo-license.json` at its root ([example](../examples/cielo-license.json)), the product card and its plan cards are filled in from it, open and highlighted. If it has none yet, as a new plugin's repo, the *Product ID*, name and repo are filled in from the repo's name (1.4.10). Nothing is saved yet.
3. Check the highlighted card and its plans on the Plans tab, change anything, then **Save Changes**. Pick the Product ID now: it should be the plugin's folder name, and it can't change later.
4. **Download the SDK and `cielo-license.json`** with the buttons that show after saving, and add them to the plugin ([section 6](#6-add-licensing-to-your-plugin)). They stay available under Licenses > Integrate, which also links back here for a plugin that is not in its list.

![Set up a product from GitHub: paste the address, then check the card it fills in](assets/add-product.webp)

Running it again for an existing slug fills that card in again and replaces its plans on the form. Private repos need the *GitHub token* under Client plugins, with read access to the repo's contents. *Support ends* is never taken from the file. A field the file leaves out is filled in with its default, so look over the whole card before you save.

**The fields of `cielo-license.json`.** All are optional except `slug`. The names in the second column are the fields on the card.

| Field | On the card | Values |
| --- | --- | --- |
| `slug`, `name` | Product ID, Name | The ID never changes once the plugin is out |
| `repo` | GitHub repo | Where the releases are. Left out: the linked repo. Name a public `…-releases` repo for a private plugin |
| `free_from`, `free_until`, `free_expires` | Free licenses | Dates `YYYY-MM-DD`; `free_expires` also takes a length such as `+1 year` |
| `paid_expires`, `sites`, `price` | Paid licenses | A date or a length; a number, `0` for no limit; a price such as `"49"` |
| `buy_url`, `woo_product_id` | Buy page, WooCommerce product id | The id belongs to your store: leave it `0` and fill it in on the form |
| `multisite` | Multisite networks | `network` (default), `site` |
| `updates_from`, `updates_url` | Updates from | `github` (default), `url`, `server` |
| `betas`, `signed` | Betas, Release signatures | `beta_sites` (default), `everyone`, `off`; `off` (default), `require` |
| `unlicensed` | Updates without a license | `update` (default), `notify`, `nothing` |
| `features` | Features without a license | `full` (default), `licensed` |
| `free_features` | Premium features that stay free | A list of feature keys |
| `trial_days`, `grace_days` | Free trial, Grace days | Numbers, `0` for none |
| `ended` | After a license or trial ends | `same` (default), `full`, `stop` |
| `usage_terms` | Usage terms shown in the plugin | A few plain sentences |
| `addon_of` | Add-on of | The Product ID of the free plugin it adds to |
| `plans` | The cards on the Plans tab | `{ "<plan slug>": { "name", "term", "sites", "includes": [ "updates", "templates", "addons", "support" ], "woo_product_id", "price" } }` |
| `client` | Premium features | `premium_features` (a list), `premium_off`, `closed_off`, `local_mode` (`full` or `free`). The rest of this block (`servers`, `public_keys` and the buttons) is for the plugin; the store writes it |

The file can be up to 64 KB. It goes to every customer with the plugin, so never put license keys or secrets in it.

### Product basics

| Field | What to enter |
| --- | --- |
| **Product ID (slug)** | The product's short ID, usually the plugin's folder name: lower case letters, digits, `-` or `_`, such as `acme-widgets`. "Slug" in this guide, in shortcodes and in `cielo-license.json` always means this ID. Your plugin sends it as `plugin`, so it must match the plugin's `cielo-license.json` or client settings. Pick it once: changing it later cuts off existing licenses. `all-access` is reserved. Clear it to remove the product. |
| **Name** | What customers see: in license emails, on the sign-up form and on My licenses. Defaults to the slug. |
| **GitHub repo** | `owner/name` (not the full link) of the repo whose releases sites update to. For a private plugin, use *Updates from: This server* with a GitHub token, or point it at a public releases-only repo. See [Publish releases](#7-publish-releases). |
| **Buy page** | The full address where customers buy a license. The sign-up page links to it once free licenses close, the License box's **Buy a license** opens it when no plan is sold through WooCommerce, and renewal reminders point to it. |

![An open product card: the fields are in groups, each with a button at the top](assets/product-card.webp)

### Free licenses

Free keys come from the sign-up form (`[cielo_license_signup product="slug"]`) and from the **Get license** button in the plugin. They need no account on the store: only an email.

| Field | What to enter |
| --- | --- |
| **Free from** | The first day (UTC) free licenses are given. Empty: no free licenses at all, and Get license is not offered. |
| **Free until** | The last day (UTC) free licenses are given. Empty: no end. After it, the sign-up page links to the *Buy page*. |
| **Free updates end** | How long a free license gets updates: a date (`2030-12-31`), a length of time counted from the sign-up (`+1 year`, `+6 months`), or empty for lifetime. The plugin keeps working after it either way. |

### Paid licenses

| Field | What to enter |
| --- | --- |
| **WooCommerce product id** | The WooCommerce product that sells this license. Find the id under Products > All Products (point at a product; the id shows under its name). 0 or empty: no paid licenses through this card, unless you set a *Price* (then a product is made for you); [plans](#plans-several-license-types-per-plugin) can still sell some. |
| **Price** | What a paid license costs, such as `49` or `9.99`, in the store's currency. See [Prices](#prices). Empty: set the price in WooCommerce as before. |
| **Paid updates end** | How long a paid license gets updates, counted from the order: a date, a length of time (`+1 year`), or empty for lifetime. |
| **Sites** | How many sites a new license can be active on at a time (free and paid). Default 1. 0 = no limit. Local, test and staging sites never count. Changing it affects new licenses only; change an existing license on its own screen. See [How sites are counted](#how-sites-are-counted). |
| **Multisite networks** | How a network-activated plugin counts on a WordPress multisite: **Count the network once** (default) or **Count each subsite**. Needs SDK 1.2.2 or later in the plugin. See [Multisite networks](#multisite-networks). |

### How sites are counted

One license key works on as many sites at a time as its plan allows. The customer uses the same email and key on each site.

**Setting the limit**

- **Per plan:** *Sites* on the plan's card, such as 1 for Personal, 5 for Business and 0 (no limit) for Agency. Without a plan card of its own, a license uses *Sites* on the product's card. The default is 1.
- **Per license:** *Sites at a time* on the license's own screen, for example to give one customer an extra site.
- Changing *Sites* on a plan or product affects licenses made from then on. Licenses already made keep their number until you change it on their own screens.

**At the limit,** activating one more site answers `domain_limit` and names the sites in use. Nothing is taken from the sites already active, and the new site keeps working as a site without a license. To make room, the customer can:

- click **Deactivate on this site** in the plugin on a site they no longer use,
- click **Free this site** next to it on My licenses,
- click **Move the license here** on the new site. When the license is full, this frees **all** the sites it counts, so with a license for several sites use one of the other two. Do the same to move off a [multisite network](#multisite-networks) that shares one site: free each of its subsites first.

My licenses shows every active site in its "Active on" count, also those that use up no site, so that number can be higher than the number of sites allowed.

**What never uses up a site**

| Site | Counted? |
| --- | --- |
| `localhost`, `*.localhost`, `*.local`, `*.test`, `*.example` | No |
| Private and loopback IP addresses (`192.168.…`, `10.…`, `127.0.0.1`) | No |
| Addresses on the [Test and staging sites](#test-and-staging-sites) list, such as `*.wpengine.com` or `staging.*` | No |
| A copy activated with **This is a staging copy** | No, for 14 days, up to 3 copies at a time |
| A public IP address | Yes, since 1.4.5 (those active before that stay free) |
| Any other address, including other subdomains such as `shop.example.com` | Yes, each one. `www.` is ignored. |

#### Test and staging sites

Licenses > Settings > Site rules > **Test and staging sites** is the list of addresses that can be activated without using up a site. Built in: `*.wpengine.com`, `*.kinsta.cloud`, `*.pantheonsite.io`, `*.instawp.xyz`, `staging.*` and `dev.*`. One per line:

- `*.host.com`: `host.com` and every name under it.
- `name.*`: any address starting with `name.`.
- `shop-copy.example.com`: that address only.
- Lines starting with `#` are notes.

An empty box means no list; *Reset to the built-in list* brings it back. The local names and private IP addresses above always stay free. The filter `cls_is_dev_domain` has the last word.

![Settings > Site rules: full access, and test and staging sites](assets/site-rules.webp)

#### Multisite networks

**Multisite networks** on the product's card decides how a WordPress multisite counts, for each plugin on its own:

| Choice | What counts | Good for |
| --- | --- | --- |
| **Count the network once** (default) | The subsites share one of the license's sites, counted as the network's main site. | Free plugins, and paid ones where a network is one customer's site |
| **Count each subsite** | Each subsite with its own address uses up a site. | Paid plugins sold by the number of sites: otherwise a license for 1 site could cover a whole network of client sites |

- **Subdomains** of the main site always share its site. **Subsites with their own domain** share it up to 10 per network (filter `cls_network_mapped_max`), because the store can't check which network a site belongs to. Further ones each use up a site.
- **Subdirectory networks** (`example.com/one`, `example.com/two`) have a single domain, so they are one site with either choice.
- **Network-activated only.** Sharing works when the plugin is network-activated. Activated on single subsites, each of those with its own address counts.
- **Each subsite still activates** with the email and key. Sharing only means that it uses up no extra site. Every subsite is listed on the license, where it can be freed.
- **The plugin needs SDK 1.2.2 or later** (or that version of the drop-in client), which sends the network's main site. With older copies each subsite counts, whatever you choose.
- A change applies to new activations; subsites already active stay as they were counted.

Decide before you start selling, and say in your license terms and on the pricing page which one applies.

### Where updates come from

The server tells each plugin where to download new versions, in its signed answer. Only sites whose license includes updates are told where to download, unless *Sites without a license* is *Can update*.

| Field | Choices |
| --- | --- |
| **Updates from** | **GitHub releases** (default): the plugin finds the newest release of *GitHub repo* and downloads its zip from GitHub, so the release files must be public. **Another host (latest.json)**: the same from the *latest.json address*. **This server**: a one-hour link on this server that works only for that site; it leads to the GitHub zip, also in a private repo when the *GitHub token* can read it (from 1.4.13), or to a private zip elsewhere through the `cls_download_url` filter. Use it for zips that must stay private. Betas reach the sites that *Betas* allows. |
| **latest.json address** | Only for *Another host*: an `https://` address of a JSON file `{"version", "package", "sha256", "beta": {…}}`. |
| **Betas** | Who is also offered betas and release candidates (GitHub pre-releases, or the latest.json `beta`): **Sites running a beta** (default: a site already on a beta gets the next one), **Every site**, or **No one**. |
| **Release signatures** | **Not required** (default) or **Required**: plugins install a GitHub or latest.json release only if its release signature checks out with the release key built into the plugin (section 7, *Sign your releases*). Turn it on only once every release is signed and the plugin version that carries your release key is out: older plugin versions are offered no updates while it is on. |

### Sites without a license

What the plugin does on a site with no license, during a free trial, and after a license ends. These sites are counted under Licenses > Installations either way.

**License type** at the top is a shortcut that fills in the fields under it: *License optional* (the default), *License for updates*, *Free plugin, paid features* or *Free trial, then a license*. Change a field afterwards and it says *Custom*.

| Field | Choices |
| --- | --- |
| **Updates without a license** | **Can update** (default): one-click updates like a free plugin. **See new versions**: the site sees that a new version exists but can't install it; good for paid-only updates. **Nothing**: no update is shown. |
| **Features without a license** | **Work fully** (default): every feature works and a license is optional. **Need a license**: the plugin turns off its licensed (premium) features until it has a valid license; the plugin itself keeps working. The plugin checks this with `cielo_license_allowed()` (section 6). |
| **Premium features that stay free** | With *Need a license*: feature keys that work without one all the same. |
| **Free trial (days)** | With *Need a license*: a new site uses everything for this many days from its first check-in. Reinstalling does not start it again. When a product gets a trial, sites already using it get the whole trial from that day. 0: no trial. |
| **Grace days after a license ends** | With *Need a license*: the premium features keep working for this many days after a license ends, so a late renewal breaks nothing. The License box names the last day. New versions still follow *Sites without a license*. Older plugin versions keep their features on too. 0 (default): none. Needs SDK 1.2.5 for the text in the box. |
| **After a license or trial ends** | **The same as without a license** (default), **Keep working fully**, or **Stop working**, which only a plugin made for it does (see *What "stopped" means* below); any other plugin turns its premium features off. |
| **Usage terms shown in the plugin** | A few plain sentences for the License box. |
| **A change to this group applies to** | **Every site** (default), or **New installs only**: sites already using the plugin, and licenses already made, keep the terms they have. With a date, the change waits until then. The card lists who has which terms, and a tick box gives every site the same ones again. |

Every site follows at its next check-in, within about 12 hours, without a plugin release. Trials, free features and *After a license or trial ends* need SDK 1.2.5 in the plugin; with an older one, a site works fully during its trial and then as *Features without a license* says.

A new copy works fully until it has heard from the store. If that never happens, a public site follows *Features without a license* as written in the plugin's `cielo-license.json` after 7 days (SDK 1.2.5), so with the default nothing changes; a local site follows *Local sites that never reached this store*. A site on the [Full access list](#full-access-allow-list) always gets *Work fully* and *Can update*.

### Premium features

What the plugin's developer declares about the features that can need a license. The store keeps it so that the `cielo-license.json` from **Licenses > Integrate** has it (and *Set up a product from GitHub* reads it from the plugin's repo). A change here reaches sites with the plugin's **next release**; whether the features need a license is *Features without a license* above, which reaches every site at its next check.

| Field | What it is |
| --- | --- |
| **Feature keys** | The keys the plugin asks about with `cielo_license_allowed()`, separated by commas: `export-pdf, templates`. |
| **What "off" means** | One sentence the License box shows while they are off, such as "PDF export is hidden; files already made stay available." |
| **What "stopped" means** | Only for a plugin with no free use that can stop completely: one sentence for the administrator. Leave it empty for every other plugin. |
| **Local sites that never reached this store** | **Work fully** (default) or **Premium features off**: what the plugin does on a developer's local site that has never reached the store. |

### Full access (allow list)

Licenses > Settings > Site rules > *Full access* lists sites that get a product in full without any license: their answers say *Work fully* and *Can update*, whatever the product says. One line each:

- `partner.example.com`: that domain, every product.
- `staging.example.com acme-widgets`: that domain, one product.
- `*.agency.example`: that domain and every name under it.
- Lines starting with `#` are notes.

A site using a license still gets that license's answers.

### Common set-ups

| You want | Settings |
| --- | --- |
| Free during a launch window, then paid with lifetime updates | Free from `2030-01-01`, Free until `2030-06-30`, both *updates end* empty, WooCommerce product id of the paid product, Buy page set |
| Paid only, one year of updates, renew to continue | Free from empty, Paid updates end `+1 year`, WooCommerce product id |
| Free forever, but you want to know who uses it | Free from today, Free until empty, Free updates end empty |
| Free core, premium features later | *Features without a license: Work fully* now; switch to *Need a license* when you start selling, with a plan sold through WooCommerce |
| 14 days free, then paid | *License type: Free trial, then a license*, 14 days, with a plan sold through WooCommerce |
| Start selling next year without changing anything for today's users | *License type: Free plugin, paid features*, applies to *New installs only* from `2030-01-01` |
| Do that safely | First on copies: [Rehearse selling a free plugin](#rehearse-selling-a-free-plugin) |
| Agency licence for 5 sites | A plan with Sites 5 and its own WooCommerce product, or give it by hand with *Sites at a time* 5 |

### Plans: several license types per plugin

Licenses > Settings > **Plans** sells more than one kind of license for the same plugin, such as Lifetime, Yearly, Monthly or a Templates pack, each with its own WooCommerce product. Plans are shown as cards grouped by plugin; a closed card shows the plan's name, slug, term, sites, what it includes and its WooCommerce product.

- **Add a plan:** open **+ Add a plan** at the end, pick the plugin, fill it in, and Save Changes. A new plugin must be saved before it can get plans.
- **Remove a plan:** clear its *Plan slug* and save.
- **Built-in plans:** every plugin already has two plans without a card: **free** (its free sign-up, with *Free updates end*) and **paid** (its product card's WooCommerce product id and *Paid updates end*), both including updates only. Add a plan with slug `free` or `paid` to change one.

![Settings > Plans: a card per plan, grouped by plugin](assets/plans.webp)

#### Plan fields

| Field | What to enter |
| --- | --- |
| **Plugin** | The product this plan belongs to (a list of your products). |
| **Plan slug** | A short id such as `lifetime`, `yearly`, `monthly`, `templates`: lower case letters, digits, `-` or `_`. Sent to plugins as `plan`. |
| **Name** | What customers see on My licenses and in emails. |
| **WooCommerce product id** | The product that sells this plan. Each plan needs its own WooCommerce product. 0 with a *Price*: a draft product is made for you. |
| **Price** | What this plan costs, such as `49` or `9.99`, in the store's currency; billed every term for a subscription product. See [Prices](#prices). Empty: set the price in WooCommerce. |
| **Term** | How long its updates last: empty for lifetime, a length of time counted from the order (`+1 year`, `+1 month`), or a date. |
| **Sites** | Sites a license on this plan can be active on at a time, with the same key. Default 1; 0 = no limit. See [How sites are counted](#how-sites-are-counted). |
| **Includes** | Tick what a license on this plan unlocks: **Updates** (new versions), **Templates and content**, **Add-ons**, **Support** (tells the plugin the customer may ask for help). The filter `cls_include_types` adds more. |

Buying a dated plan again within 30 days of its end, or after it ended, renews the same key from its end date.

Example: the same plugin sold by the number of sites:

| Plugin | Plan slug | Name | Term | Sites | Includes |
| --- | --- | --- | --- | --- | --- |
| `acme-widgets` | `personal` | Personal | +1 year | 1 | Updates |
| `acme-widgets` | `business` | Business | +1 year | 5 | Updates, Support |
| `acme-widgets` | `agency` | Agency | +1 year | 0 (no limit) | Updates, Support |

Example: a plugin sold as lifetime for $59 or yearly for $19, with a templates pack for $29:

| Plugin | Plan slug | Name | WooCommerce product id | Price | Term | Sites | Includes |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `acme-widgets` | `lifetime` | Lifetime | 101 | 59 | | 1 | Updates |
| `acme-widgets` | `yearly` | Yearly | 102 | 19 | +1 year | 1 | Updates |
| `acme-widgets` | `templates` | Templates pack | 103 | 29 | | 1 | Templates and content |

A license follows its plan: change a plan's *Includes* and every license on it changes. The license screen can give one license its own list instead. All-access licenses include everything. *Templates and content* and *Add-ons* also open the [library](#library-templates-content-and-add-ons) to the license.

### Prices

Set each plan's price here, on the license server, and the server keeps its WooCommerce product in step. You never type the price in two places.

- **Saving the settings** puts every plan's price on its WooCommerce product (the regular price). A notice lists each product whose price changed.
- **A plan with a price and no product** (WooCommerce product id 0) gets a new virtual WooCommerce product named after the plugin and plan, saved as a **draft** at that price, and its id is filled in. Nothing goes on sale until you publish it in WooCommerce.
- **Changing the price in WooCommerce** does not stick: the product screen shows where the price is set, the price box is read-only, and any save (product screen, quick edit, REST API, import) puts the plan's price back.
- **Subscriptions** (WooCommerce Subscriptions): a subscription product gets the price as its subscription price, and its billing period from the plan's *Term* (`+1 month` bills monthly, `+1 year` yearly).
- **Left to WooCommerce:** sale prices, coupons, taxes and the currency. A product with variations can't take a plan price (each variation has its own); link the plan to a simple product, or leave the price empty.
- **Empty price:** WooCommerce's own price is used, as before. Clearing a price hands the product back to WooCommerce.
- A price that isn't a number (such as `six`) is not saved; the earlier price is kept and a notice says so.
- **In the plugin** (1.4.7, SDK 1.2.5): the License box lists the plans on sale with name, price, sites and what each includes, cheapest first, and a **Buy** button for each. A plan is on sale once its WooCommerce product is **published**, in stock and can be bought; a draft is not shown, and no Buy button appears for it. The price is the one your shop shows, sale prices included, with the term in words ("$20.00 for 1 year", "$99.00 once"; a WooCommerce subscription says "every 1 year"). A change reaches sites with their next check, within about 12 hours.
- **cielo-license.json** can set `price` on the product and on each plan.

### Product pages

One public page per product, with its description, features, screenshots, questions, and the right way to get it: the free sign-up form, or the plans with their prices (1.4.12).

![A product page: headline, features and the free license form](assets/product-page.webp)

**Who says what.** The words and pictures come from a file in the product's GitHub repo, so they change together with the product. Everything about licenses comes from this server's settings, as they are now:

| On the page | Shown when |
| --- | --- |
| The plans with price, sites, what they include and a **Buy** button | A plan's WooCommerce product is published (a draft is not on sale) |
| The free sign-up form | The free window is open. Before it, the day it opens |
| **Buy a license** | The product has a *Buy page*, and no plan is on sale here |
| "Try everything free for 14 days" | *Features without a license* is Need a license, and there is a trial |
| **Download** | *Updates without a license* is Can update, and the releases are on GitHub or another host |
| Version and requirements | The server has seen a release |

So when you go from free to paid, the page follows by itself.

**Make a page:**

1. Put a `product-page.md` in the top folder of the repo, on its default branch. The product's card has one to copy under **Product page** > *Start a product-page.md*, or let the [AI skill](#work-with-an-ai-assistant) write it. Without this file the page is made from `readme.txt`: its short description, Description, Screenshots (with the pictures in `.wordpress-org/`) and FAQ.
2. Open the product's card under Licenses > Settings > Products, pick **Product page** and click **Make the page**. It makes a WordPress page as a draft.
3. Look at **Preview**, then publish the page like any other. You can move it under another page, add it to a menu and give it your own text above or below the shortcode; that text is never touched.

If the card says that pictures were left out, they are not in the repo, too large, or of a kind that isn't used.

![The Product page part of a product card](assets/product-page-card.webp)

**The file:**

```markdown
---
tagline: Plan your projects on one board.
icon: .wordpress-org/icon-256x256.png
website: https://example.com/
documentation: https://example.com/guide/
---

Two or three sentences: who it is for, and what gets easier.

## Features

- **Boards**: drag tasks from one column to the next.
- **Reminders**: an email the day before something is due.

## Screenshots

![A board with three columns](.wordpress-org/screenshot-1.png)

## Frequently asked questions

### Does it work with any theme?

Yes.
```

- Between the `---` lines: `tagline`, `icon`, and links called `website`, `documentation`, `demo` and `support`. All are optional.
- A list under **Features** becomes cards, **Screenshots** are shown side by side, and each `###` under **Frequently asked questions** opens. Any other `##` heading is a section of its own.
- Headings, lists, bold, italic, code, quotes, tables and links work. HTML is shown as text and shortcodes don't run, so nothing in a repo can put code on your site.
- Pictures are files in the same repo: PNG, JPEG, GIF or WebP, up to 5 MB each and 30 on a page. The server keeps its own copies, so visitors never connect to GitHub. From a private repo they become public with the page.
- Leave prices and dates out: the server adds them.
- Keep the file out of the plugin's zip; customers don't need it.

**Changing the text.** The server looks in the repo once a day and shows what changed; **Read again now** does it at once. If GitHub can't be reached the page stays as it was, and the card says so. A private repo needs the *GitHub token* on the Client plugins tab, with read access to its contents.

**Edit the text here** puts the text into the page as ordinary blocks, with the pictures in your Media Library, and stops reading the repo. The license part stays a shortcode, so prices and forms still follow the settings. **Follow the repo again** puts the repo's text back; what you wrote stays under Revisions in the page's editor.

**On other pages:** `[cielo_product_page product="acme-widgets"]` shows the whole page, and `[cielo_product_page product="acme-widgets" part="license"]` only the license part, for a page you design yourself.

Tip: put the page's address in the product's *Buy page*, so the plugin, the sign-up page and renewal reminders lead to it.

### Library: templates, content and add-ons

Licenses > **Library** holds what only licensed sites get: it stays on your store and downloads to a site with a valid license whose plan includes it. A copy of your plugin without its license code still lacks it.

| Kind | What it is | File | The plan includes |
| --- | --- | --- | --- |
| **Template** | A design or template pack your plugin uses | JSON, up to 2 MB, no PHP | Templates and content |
| **Content** | Presets, blocks or texts that keep arriving | JSON, up to 2 MB, no PHP | Templates and content |
| **Add-on** | A plugin of its own that adds to this one | A plugin's zip | Add-ons |

1. Tick what the plan includes on its card under Settings > Plans.
2. Under Licenses > Library choose the product and kind, give the item a title, an ID (such as `meeting-pack`) and a version, and upload the file. *Needs plugin version* keeps it from sites with an older plugin.
3. Sites notice at their next check (SDK 1.2.5). Their License box lists the items under **Included with your license**, with **Install** and, for a higher version of the same ID, **Update**.

- **When a license ends** a site keeps what it installed and gets nothing new.
- **Sites with full access** (allow list) get every item without a key.
- **Downloads** are counted per version and site, without IP addresses. A site's page under Licenses > Sites lists its own.
- **The files** are in `wp-content/uploads/cls-library`, closed by rules that Apache, LiteSpeed and IIS follow, under names nobody can guess. nginx ignores such rules: the page tells you, and you can deny `/wp-content/uploads/cls-library/` there or name a folder outside the website with `define( 'CLS_LIBRARY_DIR', '/path/to/folder' );`. Files are not in the license backup: include the folder in your site's backup.
- Add-on code must be GPL, like the plugin it extends. Templates and content can have terms of their own.

How your plugin uses an item is in [section 6](#use-items-from-the-library).

![Licenses > Library: templates, content and add-ons for licensed sites](assets/library.webp)

### Paid add-ons for a free plugin

The recommended way to sell more: the plugin stays free and works without a license; the paid part is a plugin of its own with a product, plans and a license of its own. When that license ends, only the add-on changes.

1. Add the add-on as a product (Settings > Products), with its plans, *Need a license* and its Buy page.
2. Fill in **Add-on of** with the free plugin's Product ID. The free plugin's License box then lists the add-on with its price and a link (SDK 1.2.5).
3. Ship the SDK in both plugins. In the add-on's header, `Requires Plugins:` names the free plugin's folder.

Use the library's kind *Add-on* instead when one license of the main plugin should include it.

## 5. Give out licenses

**Who can see licenses.** Only administrators see the Licenses menu, license keys and owners' emails. To let a support role manage licenses, add a filter that names a capability that role has, for example `add_filter( 'cls_license_capability', fn() => 'edit_others_posts' );` for editors. Settings, Setup, Installations and Integrate always need an administrator.

### Free sign-up

A sign-up page shows a form: email, the unticked news box, the terms. There are two ways to make sign-up pages.

**What "slug" means.** Everywhere in the server, a product's *slug* is its **Product ID**: the short name in the first field of its card under Licenses > Settings > Products, usually the plugin's folder name (`acme-widgets` for `wp-content/plugins/acme-widgets`). The plugin sends the same ID, from its `cielo-license.json`. In `product="…"` you put that ID, never the product's display name or the page's own WordPress slug.

**One shared page for every product (recommended).**

1. Make a page, for example *Sign up* at `/sign-up/`, with only the shortcode `[cielo_license_signup]` (no product).
2. Pick it under Licenses > Settings > Store > **Sign-up page** and save.
3. Each product's form is now at the page's address followed by its Product ID: `/sign-up/acme-widgets/`, `/sign-up/recipe-box/`. Every product's page looks the same, and a new product gets its page as soon as it is saved. With plain permalinks the address is `?cls_product=acme-widgets` instead. The page alone (`/sign-up/`) lists every product that gives free licenses now.

Each product card shows its address on the shared page, under Free licenses.

**One page per product.** Copy the ready-made shortcode from the product's card (Free licenses > *Sign-up form for this product*, with a Copy button), such as `[cielo_license_signup product="acme-widgets"]`, into its own page. Use this when a product's page needs its own text around the form.

![A free sign-up page on the store](assets/free-license-form.webp)

On submit the server:

- makes no account: the license keeps only the email (and the news choice, if ticked),
- makes one free license per email and plugin (signing up again resends the same key),
- emails the key and always answers "check your email", so the form never reveals who already has a license.

Limits: 5 sign-ups an hour per address and 3 a day per email; a hidden honeypot field stops simple bots. Outside the free window the form says when it opens, or that it is closed with a link to the Buy page.

### Get license, from inside the plugin

With the drop-in client (1.3.0 and later) the License box has a **Get license** button, so nobody copies a key:

1. The site owner checks the email (the site's admin email is filled in) and clicks **Get license**. The plugin sends the email and the site's address to the store.
2. The store emails a link to that address. Opening it shows a **Confirm** button (a page, not an action, so mail scanners that open links confirm nothing). The link works once, for 24 hours.
3. On Confirm the store makes the free license the same way as the sign-up form, with no account (one per email and plugin; the same email again gets the same key) and emails the key for the record.
4. The License box checks every few seconds and activates the key by itself with the usual signed `activate` call.

Rules: the free window must be open; the sign-up form's limits apply (5 an hour per address, 3 a day per email) plus 5 a day per site; **one free license per site**: a site that already holds a free license for the plugin under another email is refused until it is deactivated or freed under My licenses (local and test sites excepted).

**Buy a license** (turn it on with `'buy_button' => true`) opens the store's WooCommerce checkout with the plan in the cart and the license email filled in. When the order is paid, the License box picks up the key the same way. It sells the product's first plan with a WooCommerce product, or the plan named in `'buy_plan'`.

### WooCommerce

Create a simple WooCommerce product, then put its id on the product card (the **paid** plan) or on a plan card, or set a *Price* and let the server make the product (see [Prices](#prices)). When an order is paid:

- each unit bought gives one license (quantity 3 = three keys),
- a buyer whose license for that plugin has **ended**, or whose license on the same dated plan (such as yearly) ends **within 30 days**, keeps the same key: a renewal, counted from the old end date. Anyone else gets a new license (for example for a second site),
- guest buyers get an account so they can use My licenses,
- the keys appear on the order page, the receipt and the order emails, with the terms.

A full refund or a cancellation revokes new licenses (and frees their sites) and puts a renewed license back to how it was. The order notes list the keys.

### By hand

Licenses > Add license (administrators only). The key is filled in for you. Choose the owner email, plugin (or *All plugins (all-access)*), **plan** (or tick *This license includes, instead of its plan* and pick), kind *Given by hand*, *Updates through* (blank for lifetime) and *Sites at a time*, then **Publish**. Save after changing the plugin to see its plans. To send the key, tick **Email the key to the owner when I update** and click **Update**. If an account with that email exists, the license is linked to it.

Use this for reviewers, agencies, support cases, refunds outside WooCommerce, and licenses for your own sites.

The same license works for an app (a desktop app, a command-line tool, a web app you host): choose its product, and count each computer as a site. When the app can reach your server, the license key is all it needs. The guide for apps is [APPS.md](APPS.md).

![A license: owner, plugin, plan, dates, sites, history and changes by administrators](assets/license-screen.webp)

### Offline keys for apps

*(1.4.8)* For a computer that can't reach your server, make an **offline key**: one long line of text, signed by your server, that the app checks by itself with the public key built into it.

1. Open the license (or start a new one) and tick **Make an offline key when I save**.
2. **Only for this computer ID**: paste the ID the app shows. The key then works on that computer only, and the computer uses one of the license's sites. Blank: the key works on any computer.
3. **Last day the offline key works**: a date, or blank for no last day of its own.
4. **Publish** or **Update**. The key is under *Offline keys*, to copy or download as a `.license` file. With *Email the key to the owner* ticked at the same time, it goes out with the license email.

![Making an offline key on the license screen](assets/offline-key.webp)

The license's plan, what it includes, its end date, email and license key are inside the offline key, so changes you make later are not in keys already made. Make a new one after a renewal or a plan change.

**What an offline key can't do.** The app never asks your server, so:

| | License key, online | Offline key |
| --- | --- | --- |
| Revoke, refund, free the computer or issue a new key | Reaches the app at its next check | Does not reach the app |
| Count computers | Every activation | One made for a computer ID counts once, when you make it. One for any computer is not counted |
| Renewals and plan changes | By themselves | Need a new offline key |
| New versions | The server names them | The app does not hear of them |

Give a last day when that matters: it is the only sure way to end an offline key. Prefer a computer ID over *any computer*, which can be passed around freely. If the app does get online later, it uses the license key inside, and your server's answer replaces the offline key, also when that answer is a refusal.

Offline keys are checked with the store's signing key. After [changing it](#change-the-signing-key), keep the old public key in your app for as long as offline keys signed with it are out. If the old key leaked, take it out and make new offline keys, because whoever has it can make their own.

WordPress plugins with the SDK don't use offline keys. How an app checks one: [API.md](API.md#offline-keys).

### What customers see

**My licenses** shows a signed-in customer each key, its plugin, kind, how long updates last, the active sites out of those allowed, any end-of-support notice and the terms, with a **Free this site** button by each site (to move to a new site when the old one is gone) and **Email it to me**.

![My licenses: a signed-in customer sees each key, its sites and what they can change](assets/my-licenses.webp)

Signed out, it offers two ways in (1.4.7). Both always work:

- **Email me a sign-in link**: the customer types the license email and gets a link that works once, for 15 minutes. No password or account is needed; a license holder without an account gets one the first time. The page answers the same for every address, so it says nothing about who is a customer. Change the email's wording under Settings > Emails.
- **Sign in with a password**, chosen from the paid order's email, or at any time with *Choose or change my password* on the page.

![My licenses, signed out: a sign-in link by email, or a password](assets/my-licenses-sign-in.webp)

Accounts that can edit your site (authors, shop managers, administrators) get no sign-in link and use their password. The filter `cls_signin_link_allowed` changes who may.

Set the page's address under Settings > Store > *My licenses page* (https): it then travels to every site, and the License box of a paid license shows **Manage my subscription** (SDK 1.2.5).

#### Changing plans and renewing

With WooCommerce, each license on My licenses lists the other plans of its product that are on sale, and *Renew* for its own plan. The customer sees, before the checkout, what the change means: the days left, what they count for, what is paid today, what stays as credit, and the new end date.

- **The key stays the same.** Sites notice the new plan at their next check. Nothing changes until the order is paid.
- **Unused time is credited, both ways** (monthly to yearly, yearly to monthly): what was paid for the current term × whole days left ÷ days in the term. A lifetime license can't be changed. A free one can become a paid one.
- **What is left over stays on the account** as credit and comes off the next license the customer buys or renews. It is never paid out. See or change it on the user's profile (administrators only), under *License credit*.
- **A new plan starts today; a renewal** adds its term after the current end date.
- **A plan for fewer sites** than are in use can't be chosen until sites are freed.
- In the cart and on the order the credit is a coupon called `license-credit`, so taxes are right. An unpaid order sets account credit aside; cancelling the order gives it back, and a new checkout replaces the old order.
- **WooCommerce Subscriptions**: after a change the old plan's subscription is cancelled. Account credit pays renewal orders first.
- A full refund of a plan change puts the old plan and its credit back. To refund everything, refund the newest order first.

Only orders paid since 1.4.7 have credit: the server did not note what earlier ones cost.

#### Asking for a refund

For 30 days after a customer first buys a product, My licenses shows **Ask the store for a refund**. Changing plans or buying again does not restart those days. You get an email with the orders (Settings > Emails > *Refund asked for*), and each order gets a note. Nothing is paid back by itself: refund the orders in full in WooCommerce, the newest first, and the license is turned off.

## 6. Add licensing to your plugin

Every product must also meet the [integration standard](STANDARD.md): this section shows how, the standard says what is required and checked before each release.

### Work with an AI assistant

The [cielo-license-integration skill](../skills/cielo-license-integration/SKILL.md) teaches Claude this guide, the standard and the API. You say what you want in your own words, and it asks only what it needs to know.

**Get it.** Download [cielo-license-integration-skill.zip](assets/cielo-license-integration-skill.zip) (also under *For developers* on the website). In the Claude app, open Customize > Skills, click **+** and upload the zip (*Code execution and file creation* must be on under Settings > Capabilities); for Claude Code, unzip it into `~/.claude/skills/`, or into `.claude/skills/` in your plugin's repo. An assistant without skills can use it too: unzip it and point it at `SKILL.md`.

| Say something like | What it does |
| --- | --- |
| "Set up my license store for Acme Widgets: free core, PDF export paid, $29 a year, 14 days free" | Turns that into the product's and plans' settings, writes the `cielo-license.json` that *Set up a product from GitHub* reads, checks the file, and lists what is left to click |
| "Set up my three plugins as license products" | Goes through each repo, agrees on one table of free and paid licenses with you, then writes the files and says what to click |
| "Write the product page for this plugin" | Writes `product-page.md` from what the plugin does, and checks its links and pictures |
| "Build a new WordPress plugin called Recipe Box that uses my license server" | Makes a working plugin: main file, SDK, `cielo-license.json`, uninstall, readme with the External services text, tests and a release workflow |
| "Add licensing to this plugin" | Adds the SDK, moves an old updater or license code out, gates the premium features and runs the test kit |
| "License my Python desktop app" | Writes the client with signature checks, or an offline key check |
| "Customers see 'The license server did not answer'" | Goes through the causes in order and says what to change |

**What to give it.** Your store's License API address and the two downloads from **Licenses > Integrate** (the SDK and `cielo-license.json`). It needs no password for that. Never paste the signing key, a customer's license key or an application password into a chat; the skill tells the assistant not to ask for them.

**Check its work** as you would a colleague's: the [test kit](../test-kit/README.md) says whether the plugin meets the standard, and nothing changes on the store until you press Save Changes.

### Quick start: the SDK (two lines)

1. On the store, open **Licenses > Integrate** and pick the plugin. Download **the SDK** (unzip it into your plugin's folder: it makes `cielo-license/`) and **`cielo-license.json`** (put it next to your main plugin file). The JSON already holds the License API address, the store's own address as the fallback, the public key and its id, and the product's settings. The SDK is the same for every plugin; the JSON is different for each, and its button names the plugin. Keep the file's name: rename a `cielo-license (1).json` that the browser made. The `slug` at its top says which plugin it is for.
2. In the main plugin file, add an `Update URI:` header line and:
   ```php
   require_once __DIR__ . '/cielo-license/cielo-license.php';
   cielo_license_register( __FILE__ );
   ```
3. In `uninstall.php`:
   ```php
   require_once __DIR__ . '/cielo-license/cielo-license.php';
   cielo_license_uninstall( 'acme-widgets' );
   ```
4. Paste the Integrate page's **External services** text into `readme.txt`.

![Licenses > Integrate: the downloads, the lines to add and the readme text](assets/integrate.webp)

The plugin now has an **Add license** link on the Plugins screen (a License page with Get license, Activate, Check now and Deactivate) and updates through Dashboard > Updates, as the store decides. Use `cielo_license( 'acme-widgets' )` (after `plugins_loaded`) for `includes( 'templates' )`, `is_active()` or `render_box()` on your own page; `cielo_license_register( __FILE__, array( 'license_page' => false ) )` drops the SDK's own page. Several plugins can ship the SDK without renaming anything: every copy registers itself and only the newest is loaded. Details: [sdk/README.md](../sdk/README.md).

![The License box during a free trial: the days left, the plans on sale with their prices, and a paid add-on](assets/license-box-plans.webp)

With a valid license it shows the plan, the end date, and what the license includes:

![The License box with a valid license](assets/license-box-licensed.webp)

**Premium features:** list their keys on the product's card (*Premium features*) and ask before each one, both where it is shown and where it runs:

```php
if ( cielo_license_allowed( 'acme-widgets', 'export-pdf' ) ) {
	// Show it, and run it.
}
```

**Check it before each release** with the [conformance test kit](../test-kit/README.md): it checks the plugin's files against the [integration standard](STANDARD.md) and plays a pretend store against it on a test site. **Licenses > Integrate** also shows which SDK versions your sites run.

The SDK is the drop-in client below plus a loader; everything in the rest of this section (client rules, what it sends) applies to it too. Use the steps below instead when you want the class inside your own code with your own prefix.

### Without the SDK

The repo ships a drop-in client: [`examples/license-client/class-cielo-license-client.php`](../examples/license-client/class-cielo-license-client.php). It gives your plugin a License box, adds your updates to WordPress's update list, and follows every client rule below. `tests/client_test.sh` checks it against a real server.

#### Step 1: copy and rename

1. Copy the file to your plugin, for example `includes/class-acme-license-client.php`.
2. Rename the class `Cielo_License_Client` to your own prefix, such as `Acme_License_Client`. Two plugins that ship the same class name would clash.
3. Replace the text domain `cielo-license-client` with your plugin's.

#### Step 2: connect it

In your main plugin file:

```php
/**
 * Plugin Name: Acme Widgets
 * Version:     1.0.0
 * Update URI:  https://store.example.com/acme-widgets
 */

require_once __DIR__ . '/includes/class-acme-license-client.php';

if ( ! defined( 'ACME_LICENSE_SERVER' ) ) {
	define( 'ACME_LICENSE_SERVER', 'https://licenses.example.com/wp-json/cielo-licenses/v1/' );
}

$acme_license = new Acme_License_Client(
	array(
		// The License API address first, then fallbacks tried when it can't be reached.
		'servers'     => array( ACME_LICENSE_SERVER, 'https://store.example.com/wp-json/cielo-licenses/v1/' ),
		// Licenses > Setup > Signing key: key id => public key. Written in, never fetched.
		'public_keys' => array( '3f9a0c1d2e4b5a69' => 'kq3…your public key…=' ),
		'product'     => 'acme-widgets',        // The slug from Licenses > Settings.
		'file'    => __FILE__,                  // Your main plugin file.
		'name'    => 'Acme Widgets',
		'get_url' => 'https://store.example.com/acme-widgets/license/', // Your sign-up or shop page.
		'buy_button' => true,                    // Optional: Buy a license (WooCommerce checkout).
	)
);
```

- **`Update URI`** in the header stops WordPress.org from offering a plugin with the same folder name as an update for yours. Use any address on your store.
- **`servers`**: the License API address from the store's settings, then one or two fallbacks (such as the store's own address). The client tries the next one only when an address can't be reached (network error, HTTP 5xx or a bad signature), never when the server refuses a key. The constant lets a site owner point elsewhere if they must; the filter `acme_widgets_license_servers` (the slug with `_` for `-`, then `_license_servers`) does the same in code.
- **`public_keys`**: the store's public key, by its id. The client accepts only answers signed by it, for this site, made within 24 hours of the site's clock. When you replace the store's key, ship a release with both keys first.

#### Step 3: show the License box

On your settings page, for administrators:

```php
$acme_license->render_box();
```

It shows the status, **Get license** and **Buy a license** as the store offers them (see below), the email and key fields with **Activate** under *Already have a key?*, then **Check now** and **Deactivate on this site** once active, plus any end-of-support notice from the store. Activating sends the email, the key and the site's domain; Get license sends the email and the domain; the box says so.

**The store decides what the box offers.** Every signed answer, including the keyless update check from sites without a license, says what the product offers right now: **Get license** while its free window (Free from / Free until) is open, **Buy a license** when one of its plans is sold through WooCommerce (or a link to its *Buy page* otherwise), and what sites without a license get (*Sites without a license*; with *Can update* the box says a license is optional). **Features without a license** decides what the plugin itself does: *Work fully* (the default; licenses are optional) or *Need a license* (the plugin's licensed features, checked with `$acme_license->features_unlocked()`, or `features_unlocked( 'addons' )` for what a plan must include, need a valid license). A copy that has never heard from the store always works fully. Change those in Licenses > Settings and every installed copy follows at its next check (about every 12 hours), with no plugin release. `free_button` and `buy_button` are only used until the plugin has heard from a store that sends offers.

**Full access (allow list).** Sites on the Full access list get a product in full without any license; see [Full access (allow list)](#full-access-allow-list).

To unlock what a plan includes, use `$acme_license->includes( 'templates' )` (or `'addons'`, `'updates'`): true only while the license is valid here and its last signed answer included it. `$acme_license->is_active()` says whether any valid license is active. Both read the saved answer and make no request. Don't switch core features off without a license: the model is "a license brings updates". For features that should need a license, gate them with `$acme_license->features_unlocked()`: true until the store's product is set to *Features without a license: Need a license*, so a plugin can ship free now and turn paid later from the store alone.

#### Use items from the library

The License box installs and updates items by itself. To use them, or to show them in a screen of your own (SDK 1.2.5):

```php
$license = cielo_license( 'acme-widgets' );
$pack    = $license->item_data( 'meeting-pack' );   // The JSON as an array, or null when it is not installed.
$items   = $license->catalog();                     // What this site may have: title, kind, version, installed, update, fits.
$result  = $license->install_item( 'meeting-pack' ); // On a click: installs or updates it; WP_Error when it can't.
```

`catalog()` reads the list the regular check brought and makes no request. Check the capability and a nonce before `install_item()`. An add-on is installed as a plugin and left turned off. Treat a template's data like any input: escape it where you show it. The action `<option>_item_installed` runs after each install.

#### Step 4: free the license on uninstall

In `uninstall.php`, build the client with the same settings (keep them in one function you can call from both files) and call:

```php
$acme_license->tell( 'removed' );
$acme_license->deactivate();
```

#### Step 5: say what it sends

In `readme.txt`, under **External services**, name your store, what is sent (license key, license email, the site's domain, the plugin slug and version, and the system report: WordPress and PHP versions, and unless the admin chose *Send only the minimum*, web server, database, theme, the version of the license code and other active plugins), when (on Get license, Activate, Deactivate, when something from the library is installed, when the plugin is turned off or deleted, and about twice a day with WordPress's update check; without a saved license no key or email is sent), and link your terms and privacy policy.

If your plugin can be network-activated on a multisite, say that the network's main domain is sent too (SDK 1.2.2 or later).

### What the SDK version adds

The version is in `cielo-license/cielo-license.php`. Store settings that need something from the plugin work only on sites that run a plugin release with that SDK (or the drop-in client of the same version); older copies keep working.

| SDK | Adds |
| --- | --- |
| 1.1.0 | One update call for all plugins on a site, *View details* with requirements and release notes, **Move the license here** and **This is a staging copy** |
| 1.1.1 | Updates for sites whose license ended, when sites without a license can update |
| 1.1.2 | Local mode, and the system report with *Send only the minimum* |
| 1.2.0 | Zips checked against the SHA-256 the store pinned, and [release signatures](#sign-your-releases-optional-recommended) |
| 1.2.1 | Tells the administrator to enter the new key when theirs was replaced |
| 1.2.2 | Sends the network's main site, so a [multisite network](#multisite-networks) can count as one site |
| 1.2.3 | **Check for updates** link on the Plugins page |
| 1.2.4 | `cielo_license_allowed()` for [premium features](#premium-features), and update checks in the background, so no page waits for the store |
| 1.2.5 | Signed product terms: trials, what happens when a license ends, grace days, closing and moving a store, several server addresses and a backup; plans with prices, paid add-ons, the library and **Manage my subscription** in the License box; tells the store when the plugin is turned off or deleted |
| 1.2.6 | An update the store allowed also installs [while the store gives no answer](#updates-while-the-store-is-down), and the administrator reads why an update has no download, for example because its zip was replaced |
| 1.2.7 | *Check for updates* says "up to date" only when that is known, and otherwise [why it can't tell](#check-for-updates-link) |

To upgrade, replace the `cielo-license/` folder with a new download from Licenses > Integrate, and ship it in your next release. If you download `cielo-license.json` again too, put your own `release_keys` back into its `client` block: the store doesn't know them.

### Check for updates link

With SDK 1.2.3 or later, the plugin's row on the Plugins page has a **Check for updates** link for everyone who may update plugins. It asks the store at once, without saved answers, and says that a new version is available, that the site needs a license to download it, that you are holding it back (SDK 1.2.6), that the plugin is up to date, or that no server answered. When it can't tell whether there is a newer version, SDK 1.2.7 says so and why; [Troubleshooting](#10-troubleshooting) has the reasons. Older SDKs say "up to date" then too. There is nothing to add to your plugin. Make sure the link is there in every release.

![Check for updates on the Plugins screen found a new version](assets/update-found.webp)

### Updates while the store is down

A plugin asks the store again right before it installs an update. With SDK 1.2.6, when no address answers, or the store is busy, it goes by the last answer the store signed for that site, for up to 30 days. A new version stays offered and installs, also as an automatic update. With an older SDK the update fails with "The license server did not answer" until the store is back.

- The zip still has to match the checksum you pinned, and a required release signature still counts.
- A refusal stands: a site whose last answer was *revoked* or *ended* gets nothing, nor does one whose license has ended since (unless the product lets sites without a license update). A license you revoke during the outage is refused once the store answers again.
- It works for *GitHub releases* and *Another host*. Zips from *This server* need the store: their links last one hour.

### Client rules

The drop-in client already does these (docs/API.md, "Rules for client plugins"). If you write your own client, do them too:

1. **Address:** call the License API address, from a constant or filter, with a short built-in list of fallbacks tried in order when one can't be reached (network error or HTTP 5xx; never on a refusal).
2. **Signatures:** check `signature` with the built-in public key (by `kid`). Refuse an answer that is unsigned, wrongly signed, for another site, or more than 24 hours from the site's clock, and treat it like an unreachable server.
3. **Packages:** install an update only from a signed `package`, and only if the zip matches `package_sha256` (or, for a newer beta than the store announced, GitHub's digest or the latest.json `sha256`). A zip with no checksum at all is refused. The drop-in client asks for a fresh signed answer when the update starts, so the one-hour link never goes stale. When there is no answer, go by the last signed one for this site only if it named a `github:` or `url:` package and nothing in it has ended since; any later signed answer, a refusal too, replaces it.
4. **Offline grace:** when the server can't be reached, keep the last good answer; after 30 days show a notice in the License box. Never switch features off.
5. **Site moves:** a copy on another domain is unlicensed (it asks only as a site without a license) until activated there.
6. **Plans:** offer updates only when `includes` has `updates`; unlock templates or add-ons only from a signed answer that includes them.
7. **Offers:** show Get license / Buy a license and the no-license wording from the last signed `offers` and `unlicensed`, checked with the second signature `signature2` (see "Signed answers" in API.md).
8. Without a saved license, send only a keyless `update` call and follow its answer; ask at most every 12 hours (the server allows 60 calls in 10 minutes per site and per key); free the license on uninstall; show `notice` (an announced end of support); list the store under External services.

Writing your own client: the full API is in [API.md](API.md), including the exact signed text under "Signed answers". In short, `POST` JSON `{license_key, email, domain, plugin, version}` to `activate`, `deactivate`, `verify` or `update`; every answer has a `status` and a `signature`.

### Copies, staging sites and moves

A copy of a licensed site on another domain is unlicensed until the owner chooses, in the License box: **Move the license here** (frees the old site; for a site that moved) or **This is a staging copy** (updates for 14 days without using a site, up to 3 copies at a time). Local, test and staging addresses that [never use up a site](#how-sites-are-counted) need neither: activate them with the email and key as usual. A local site that has never reached the store at all runs in **local mode**: the plugin's own `local_mode` setting in `cielo-license.json` decides (`full`, the default, or `free`), and the License box shows no warnings until the store answers.

### Renewal reminders

Licenses > Settings > Emails > **Renewal reminders** emails the owner 30 days and 7 days before a dated license's updates end, with the product's Buy page (or My licenses). Default: paid licenses only. The filter `cls_renewal_reminder` changes the email. The same tab has the text of every email the store sends, and a list of the last 50.

![Settings > Emails: renewal reminders, the text of each email and the emails sent](assets/emails.webp)

## 7. Publish releases

Where sites get the zip is set per product with **Updates from** (section 4); the plugin follows the server's signed answer and never picks a source itself. With *GitHub releases* (the default) the plugin downloads the **first asset of the newest GitHub release** straight from GitHub, checked against the SHA-256 the store pinned: the first time the store sees a release it downloads the zip once and keeps its hash, so a zip replaced on GitHub later is never installed: the store warns you, and sites are told that you are holding the version back (SDK 1.2.6). **Never replace a release's zip; publish a new version instead.** The store never hosts or passes on the zip.

1. Raise the `Version:` in your plugin header. Keep `Requires at least`, `Requires PHP` and `Tested up to` current in `readme.txt`: the server reads them at the release's tag and WordPress then holds back the update on sites that can't run it. The GitHub release text becomes the **View details** changelog. (With *Another host*, put `requires`, `requires_php`, `tested` and `changelog` in latest.json.)
2. Build the zip. Its top folder must be your plugin's folder name (for example `acme-widgets/acme-widgets.php`), or WordPress installs it as a second plugin.
3. Tag `v1.1.0` (or `1.1.0`; a leading `v` is dropped) and create a GitHub release with the zip as its **first** asset. Drafts are never offered. Mark betas and release candidates (`v1.2.0-beta.1`) as pre-releases: only sites the product's **Betas** setting allows get them (by default, sites already running a beta), and those sites also get the final release when it comes.
4. Within an hour (the server's cache) licensed sites see 1.1.0 at their next update check. To see it sooner, use **Check for updates** on the Plugins page, **Check now** in the License box, or Dashboard > Updates > *Check again*. With SDK 1.2.3 these ask at once, and the store looks the release up again too (at most every 5 minutes per product); with older copies the store's saved lookup can be up to an hour old.

### Sign your releases (optional, recommended)

The pinned hash protects sites from a zip swapped after the store saw it. A **release signature** also protects them from a zip that was wrong from the start, for example uploaded by someone who got into your GitHub account: only whoever holds your release key can sign a release.

1. Make a release key once, on the computer or CI that builds your releases (never on a WordPress site), with `bin/release-sign.php` from the license server's repository: `php bin/release-sign.php keygen release-key.txt`. It prints `{"<key id>":"<public key>"}`. Keep `release-key.txt` secret, with an offline backup: it is the only copy.
2. Put the printed pair into your plugin's `cielo-license.json`, in the `client` block: `"release_keys": {"<key id>": "<public key>"}`, and release that version as usual.
3. For each release, sign the zip: `CLS_RELEASE_SECRET="$(cat release-key.txt)" php bin/release-sign.php sign acme-widgets.zip acme-widgets 1.2.0`. Upload `acme-widgets.zip` first, then `acme-widgets.zip.sig`, as GitHub release assets. With *Another host*, put the `.sig` file's JSON in latest.json as `"signature"`.
4. Once every site you care about runs a version with `release_keys`, set the product's **Release signatures** to **Required**.

A plugin with `release_keys` refuses a release whose signature does not check out even when signatures are not required; a release without a signature still installs until you require them. To replace the key, add the new pair to `release_keys` in one release and sign with the new key from the next one.

With *GitHub releases* or *Another host*, **the release assets must be public**. To keep zips private, choose *This server*: the download link a site gets is signed, works for one hour, and only for that license, site and plugin; the answer carries the zip's SHA-256 as `package_sha256` when known.

**A private GitHub repo** works with nothing more than this (from 1.4.13): *Updates from: This server*, and a *GitHub token* under Client plugins that can read the repo's contents. When a site uses its link, the server asks GitHub for the file's own address, which works for a few minutes, and sends the site there. The token never leaves the server. Betas and release candidates (GitHub pre-releases) go to the sites the product's *Betas* setting allows. Check the token's expiry date on GitHub: once it ends, no new version is found.

**A zip kept somewhere else:** serve it yourself with the `cls_download_url` filter:

```php
add_filter( 'cls_download_url', function ( $zip, $license, $product ) {
	// Return a URL to a private copy (for example a short-lived signed storage link),
	// or stream the file yourself and exit.
	return my_signed_storage_url( $product['repo'], 3600 );
}, 10, 3 );
```

## 8. Day to day

![Licenses: search by key, email or site, filter, and change many at once](assets/licenses-list.webp)

| Situation | What to do |
| --- | --- |
| Customer moves to a new domain | They click **Deactivate on this site** on the old site, then **Activate** on the new one. Old site gone: **Free this site** on My licenses, or you free it on the license screen (tick the site, Update). |
| Customer lost the key | **Email it to me** on My licenses, or tick *Email the key to the owner* on the license screen. |
| Find a license | Licenses: search for a key (also a replaced one), an email or a site, and narrow the list by plugin, status (Active, Ended, Revoked) and kind. |
| Check the server's health | Tools > Site Health lists the license server's checks: signing key kept outside the database, daily tasks on time, GitHub reachable (when a product updates from it), WooCommerce active for priced plans, the last email sent, and which products do not require signed releases yet. |
| Remove the plugin for good | Deleting the plugin keeps all license data unless Licenses > Settings > Advanced > *Remove all license data when the plugin is deleted* is ticked. Then Plugins > Delete removes every license, site, report, log, setting and the signing key kept in the database, without asking again: download the key backup and a licenses backup first. |
| Change the wording of an email | Licenses > Settings > **Emails**: subject and text for the license key email, the renewal reminder, the free-license confirmation and the end-of-updates notice, with placeholders such as `{key}`, `{offline_key}`, `{product}` and `{account_url}`. Empty fields send the built-in text. *Emails sent* below lists the last 50 (when, to whom, which email, sent or refused; never the text), kept for 90 days, and is part of the personal data export. |
| See everything about a customer | *Customer* under a license on the list (or *Everything for this email* on the license screen) shows all licenses for that email, also ones in the trash, with keys, sites and notes, plus their WooCommerce orders, their account and what administrators changed. *Internal notes* on the license screen are for administrators only: never shown to the customer or sent to sites, kept in the audit log and included in the customer's personal data export. |
| Change many licenses at once | Tick them on the license list (search or filter first), then pick a bulk action: *Revoke*, *Turn back on*, *Extend by a term* (from the end date, or from today when it has ended; lifetime licenses stay), *Change plan* (only licenses of that plan's plugin) or *Email the key to the owner*. A confirm screen lists the licenses first; each one changed goes into the audit log. |
| A key leaked or was shared | On the license screen tick *Issue a new key when I update* (and *Email the key to the owner*), then Update. The old key stops working at once; sites, plan and dates stay. For 30 days, sites still using the old key are told to enter the new one (they are never shown it), then the old key is simply unknown. The audit log keeps which key was replaced. |
| An app's computer has no internet | Make an [offline key](#offline-keys-for-apps) on the license screen. |
| Customer changed email | Change *Owner email* on the license screen; the site must then activate with the new email. |
| Extend or renew by hand | Change *Updates through* (or clear it for lifetime). An expired license with a future date becomes active again. |
| Abuse, chargeback | Set *Status* to Revoked. The site keeps the plugin but gets no updates; the client shows "turned off". |
| A second site | Raise *Sites at a time* on the license, or sell or give a second license. The customer then activates the new site with the same email and key. See [How sites are counted](#how-sites-are-counted). |
| What a customer's site runs | Licenses > Sites: open the site, *Copy setup*. |
| A site misuses your store | Licenses > Sites: open the site, *Block this site*. |
| How many sites use version X | Licenses > Installations: sites active in the last 7 and 30 days per plugin, with and without a license (the part without one on its own line), by version and by the server address they called. Sites without a license are counted from the plugin's keyless check every 12 hours, so they need the 1.4.0 drop-in client or newer. |

### Active installations

Licenses > Installations shows, per plugin, how many sites checked in during the last 7 and 30 days, with and without a license (the part without one on its own line), by plugin version and by the server address they called. Local and test sites are shown apart. The table at the top compares your products; click a number for the sites behind it.

- Sites with a license are counted from their license checks; sites without one from the plugin's keyless update check (about every 12 hours, drop-in client 1.4.0 or newer). Anyone can send such a check, so treat the count without a license as an estimate.
- Sites without a license are forgotten 90 days after their last check.
- **By server address:** when an old License API address has no sites left, it can be retired.

![Licenses > Installations: active sites per product, by version and server address](assets/installations.webp)

**Trends** (1.4.5): under each product, a chart of active sites over the last 90 days (hover a day for its numbers, or *Show as a table*), new and lost sites by week (new: first check-in, or back after 30 days; lost: no check-in for 30 days), and the WordPress and PHP versions of sites that send a system report. A snapshot is taken once a day, so the chart starts after two days.

![Trends: active sites over the last 90 days](assets/trends.webp)

### Sites

Licenses > **Sites** (1.4.7) lists every site that checked in with one of your products, with or without a license, the last one first: WordPress, PHP, theme, products with their versions, how many of them are licensed, and when it was last seen.

![Licenses > Sites: every site that checked in, with filters](assets/sites.webp)

- **Filter** by product and version, WordPress or PHP version (`8.3` also finds 8.3.4), theme, licensed or not, checked in during the last 7 or 30 days, and kind: live, local and test, staging copies, plugin turned off or removed, blocked. **Search** by site address or by a whole license key.
- **Download as CSV** gives the list with its filters, one row per site and product, without license keys.
- **Open a site** for each product's version, license, plan, status, end or trial date and last check, and its setup. **Copy setup** copies all of it as text, for a ticket or to build the same site for a test.
- **Block this site** (on its page): it can't activate a license, get a free one or get updates from your store, also when it is on the Full access list. The plugin on it keeps working as it does without a license, and the License box says to contact the store. *Unblock* undoes it; both are in the audit log. Use it for a site that shares a key or misuses the store. It blocks that exact address only, and other sites with the same license are not affected.
- **Turned off or removed:** plugins with SDK 1.2.5 tell the store when they are turned off or deleted. Such a site leaves the counts under Installations until its next check. Its license stays as it is when the plugin is turned off; deleting the plugin frees it, as before. Anyone can send such a note, so it never changes a license.

![One site: its products, licenses and setup](assets/site-page.webp)

A site not heard from for 400 days is forgotten.

### System report

The setup on a site's page (Licenses > **Sites**, open a site) is its last system report (plugins with SDK 1.1.2 or later send one with their update check): WordPress and PHP versions, web server, database, theme and parent theme, and the other active plugins, so you can reproduce a customer's problem.

A site whose admin chose **Send only the minimum** sends only the WordPress and PHP versions and the state of your plugins (domain, slug, version, licensed or not). Reports are deleted 90 days after a site's last check.

### Ending support

To stop supporting a plugin, open its card under Licenses > Settings > Products and set *Support ends* (in the Ending support group). It must be **at least 365 days away** (moving it later or clearing it is always allowed). Saving it:

- emails every license holder for that plugin once (in batches of 50 through WP-Cron),
- shows the notice on My licenses and in license emails,
- sends `updates_end` and `notice` to client plugins, which show it in the License box.

After that day licenses still verify, but no downloads are given. The plugin keeps working on every site.

### Paid-only updates, subscriptions and support

- **Updates only with a paid license:** give the `free` plan no `updates` (Plans: plugin slug, plan `free`, includes e.g. `templates`), and set *Sites without a license* to *See new versions* so free and unlicensed sites still see that an update exists.
- **Subscriptions for updates and support:** add a plan with a term (`+1 year` or `+1 month`) and includes `updates, support`, and sell its WooCommerce product as a WooCommerce Subscriptions product. Each renewal order renews the same key from its end date (even when paid early). When the subscription stops, the license runs to its end date; after it, no more updates, and `support` is no longer in the plugin's signed `includes`.

### Change the signing key

Change it if it may have leaked (or on a schedule). Licenses > Setup > Signing key > **Change the signing key** does it in two steps, so no plugin is cut off:

1. **Prepare the next signing key**, then **Download the next key backup** and keep it with the current one. Licenses > Integrate now puts both public keys in `cielo-license.json` (`public_keys`), and answers are still signed with the current key.
2. Release your plugins with both keys and wait until Licenses > Installations shows that most sites run those releases.
3. Switch. With the key in the database: tick the box and press **Switch to the next key**. With the key in `wp-config.php`: replace the `CLS_SIGNING_SECRET` line with the one in the next key backup; the next admin page finishes the change.

![Setup > Signing key: the public key, its backup and changing the key](assets/signing-key.webp)

The old key is kept: **Switch back to the previous key** undoes the change (key in the database; with wp-config.php, put the old line back). Sites whose plugin carries only the old key refuse the new answers like an unreachable store: they keep working on their last answer and show a notice after 30 days, until they update the plugin.

### Back up and restore licenses

Licenses > Setup > Backup and restore > **Download a backup of all licenses** saves every license (also those in the trash) with its sites, staging copies, dates, plan, owner's email and log, and the store's settings, as JSON with a checksum. It has no signing key, but it is personal data: store it safely.

![Setup > Backup and restore](assets/backup-restore.webp)

**Restore licenses** (same page) reads such a file. First it shows what would happen, and nothing changes yet: how many licenses are **new** (their key is not on this site), **already here and the same**, **already here but different** (named, so you can look at them), and **unreadable**. **Restore** then adds only the new ones, with their keys, sites and dates as they were, owners found again by email, and a "restored" entry in each log. A license that is already here is never changed, so restoring the same file twice is safe. A file that was edited or cut short (checksum mismatch) is refused. Tick **Also add the products that are not here** to add the backup's missing products with their plans and terms, and the day each site was first seen (so trials carry on); products already here are not changed, and WooCommerce products have to be linked again. Other settings are in the file but not restored. If the backup came from a server with another signing key, Setup says so: restore that key too (`CLS_SIGNING_SECRET`), or plugins will refuse this server's answers.

**CSV.** *Download licenses as CSV* (same page) gives one row per license with the columns `key, email, plugin, plan, kind, status, expires, max_sites, sites, created` (sites separated by spaces; cells that would start a spreadsheet formula get a leading `'`). *Restore licenses* also reads CSV files: this download, or an export from another license plugin such as Easy Digital Downloads Software Licensing or License Manager for WooCommerce. Columns are matched by name (`license_key`, `customer_email`, `expires_at`, `activation_limit`, `times_activated_max`, `user_id` and similar); commas, semicolons and tabs all work. Other plugins name products by number, so choose this store's plugin and plan for rows that name none of its plugins. The same dry run shows what would be added before anything changes, and keys already here are never changed.

### Close or move the store

Licenses > Setup > Close or move > **Close or move the store** is for the day you retire a product, stop running the server, or move it to another address. Sites are told in the signed answers, at least 30 days ahead, and then follow by themselves, even if the server no longer answers. Plugins need SDK 1.2.5.

**Close a product, or every product.** Choose the day and what happens on it:

- *Everything keeps working*: all features, with or without a license, without updates.
- *Premium features turn off*, also for sites with a license. A plugin made to stop completely (`client.closed_off`) stops.

The License box shows the day, the result and your message from the site's next check. Release a final version before that day: after it there are no updates and no new licenses through the plugin. Keep the server running until most sites have checked in at least once since you announced it; a site that never heard keeps its last answer. **Cancel this closing** works before and after the day: sites go back to the product's own terms at their next check, which a closed site makes once a week.

![Setup > Close or move](assets/close-or-move.webp)

**Move to another server.**

1. Install the plugin on the new server. Restore a licenses backup from the old one there, with **Also add the products that are not here** ticked, and put the same signing key in its `wp-config.php` if you can.
2. On the old server, enter the new License API address and the day under **Move to another server**. It asks the new server for its public key and tells every site the address (and the key, if it is another one), signed with the old key.
3. Put the new server's `cielo-license.json` (Licenses > Integrate) in the next release of every plugin.
4. From that day sites ask the new address first. Setup on the old server shows how many installs still check in there; turn it off once none do.

If you have a backup server (below), there is a shorter way: turn the old server off and make the backup the master.

Licenses made or changed on the old server after you took the backup are not on the new one: restore a fresh backup on the day (it only adds what is missing).

### Sell from several stores

One license server, the **master**, can have other WooCommerce sites sell its licenses. The master stays the only one that makes licenses, signs answers and is asked by your plugins, so the plugins need no change. Each **shop** has a key of its own that is good only for asking the master about the plans you allow; a stolen one can never forge an answer to a plugin.

**Add a shop.**

1. On the master, open Licenses > **Nodes**, choose *Shop*, give it a name, tick the plans it may sell and click **Add and make a code**. Copy the code: it is shown once, works once, and for 48 hours.
2. On the shop, install WooCommerce and this plugin, open Licenses > **Nodes**, enter the master's address and the code under **Work for another license server**, and click **Connect**.
3. The shop gets a WooCommerce product for every plan, as a draft, with the master's name and price. Write its description and publish the ones you want to sell. To use a product you already have, enter its ID in the table there. With WooCommerce Subscriptions, make it a simple subscription; price and period follow the plan.

![Licenses > Nodes on the master: shops and a backup, and their latest requests](assets/nodes.webp)

**Prices.** The plan's price on the master counts, and a price typed in the shop gives way to it. For another price at one shop, fill it in next to the plan under Nodes on the master. A shop in another currency gets no price until you fill one in there; until then the shop sets its own in WooCommerce. Changes reach the shop within an hour, or with **Get the plans again**.

**What happens on a sale.** When the order is paid, the shop asks the master for the license. The key is on the receipt, in the order email and on the order. It is a normal license on the master, with the shop's name and order number in its title and history. A buyer whose license from this shop has ended, or ends within 30 days on the same plan, keeps the key and gets a new term. Renewals and plan switches of WooCommerce Subscriptions go to the license they belong to. (Subscriptions were checked against that plugin's public code, not with a live subscription: try one before you rely on it.)

**Refunds.** Refund or cancel the order in the shop: new licenses are revoked and their sites freed, renewals go back to how they were. For a chargeback without a refund, choose **Turn off this order's licenses** under *Order actions*. My licenses on the master tells these customers to renew, change or refund at the shop that sold it, and renewal reminders link there. Credit for unused time works only for licenses the master sold itself.

**When the master is down**, the shop keeps selling. The order waits, the buyer reads that the key follows by email, and the shop asks again after 1, 2, 4 minutes and so on, up to every 6 hours. The key then goes out by email. Nodes on the shop lists what waits, why, and has **Try now**; after an hour administrators see a notice. An order is never given two licenses, however often it is asked for.

**Pass on what plugins ask** (off by default): the shop's own License API address then also works for the products it sells. It hands the master's signed answers over unchanged. Useful as one more address in `cielo-license.json` when some networks can't reach the master.

**End a shop.** *End access* on the master stops it at once; its products can't be bought any more after its next check, and the licenses it sold keep working. *New code* does the same until the new code is entered, for a shop that was rebuilt or whose key may have leaked. The shop's key is in its database, or in `wp-config.php` as `CLS_NODE_SECRET`. Nodes shows each shop's sales per currency and the latest requests.

### Keep a backup server

A second site can hold a copy of the license server. While the server is down it answers your plugins, and if the server is lost it takes over with every license and the same signing key.

**Set it up.**

1. Install this plugin on another site, at another host, with no licenses on it.
2. On the license server, download the signing key under Licenses > Setup and put its `CLS_SIGNING_SECRET` line in the other site's `wp-config.php`. The key is never sent between the sites. Protect this site as well as the first: it has the key and your customers' emails.
3. On the license server, open Licenses > **Nodes**, choose *Backup*, tick **Tell your plugins to try this backup** and make a code. Enter it on the other site under Licenses > Nodes.

**What it does.** It copies licenses, products, plans, terms, blocked sites and the list of shops every 15 minutes, and undoes changes made on it by hand once a day. It answers checks and updates, and activation on a site where the license is active already. New activations, deactivations, sign-ups and library downloads wait for the license server. Not copied: the library's files, the GitHub token, webhooks, email texts, proxy settings and WooCommerce products. Set those that matter there yourself, such as the token when a product's repo is private.

**How plugins find it.** The signed answers name the license server first and the backup second (SDK 1.2.5). A plugin always asks in that order, and its built-in addresses stay the last resort. The backup's address must start with `https://`. Older plugins find it only when you also put it in `cielo-license.json` as a second address.

**If the license server is lost.** Make sure it is off and stays off: two masters would give different answers. Then tick the box on the backup's Nodes page and click **Make this site the master**. Plugins and shops go on by themselves, waiting orders included. Changes since the last copy are gone. After that: set up WooCommerce there if you sold on the old server, add the GitHub token and library files, and add a new backup. If you own the old address (such as `licenses.example.com`), point it at the new server and set it as *License API address*, so plugins that never heard of the backup find it too.

**If the copy looks wrong.** A copy that would delete more than half of the licenses is not taken, because that is what a license server that lost its data looks like. Nodes on the backup says so, and lets you take it if you did delete them.

After you change the signing key (see above), put the new one on the backup as well.

### Audit log

Licenses > **Audit log** lists what administrators did and who did it, newest first, for a year: licenses made by hand, edits (each changed field, before and after, such as a status or freed sites), keys emailed, trash and delete, restores from a backup, and store actions such as downloading the key or licenses backup, changing the signing key and saving settings. Each license screen shows its own entries under **Changes by administrators**. Sign-ups, orders and plugin activations are not admin changes; they are in the license's history. No IP addresses are kept. The privacy tools include the entries about a person's licenses, and erasing removes what changed but keeps who did what and when.

![Licenses > Audit log: who changed what, and when](assets/audit-log.webp)

### Scripts and other systems

Three ways to work with licenses from outside the admin screens (1.4.4). Each change is in the audit log.

- **WP-CLI**, on the store's server: `wp cielo-license find --search=buyer@example.com`, `create --plugin=acme-widgets --email=buyer@example.com --expires="+1 year" --send`, `update`, `revoke`, `new-key`, `offline-key`, `send`, `stats`, `export --file=licenses.json`, `import licenses.json --dry-run`, `check-setup` (the Setup steps and Site Health tests), and `migrate` (copy licenses into the license tables now; `--status`, `--verify`). Add `--user=<your login>` so the audit log says who. `wp help cielo-license` lists the options.
- **Management API**, from other machines: the same actions over REST under `cielo-licenses/v1/admin/`, for an administrator signed in with an application password (Users > Profile > Application Passwords). See docs/API.md.
- **Webhooks**, to tell other systems: Licenses > Settings > Webhooks sends a signed message to an address when a license is made, changed, revoked or given a new key, or a site is activated or freed. Copy each address's secret into the receiving system to check the `X-Cielo-Signature` header. *Send a test* checks the address; Deliveries shows what was sent and retried.

![Settings > Webhooks: the addresses told about license changes, and deliveries](assets/webhooks.webp)

## 9. Test before you ship

- **Local, test and staging sites are free:** they activate, verify and update like any site but never use up a license's site. See [How sites are counted](#how-sites-are-counted) for which addresses that covers. To try out the site limit itself, use an address that counts.
- **Multisite:** if your plugin can be network-activated, try it on a multisite with the product's *Multisite networks* choice: activate the main site and one subsite, and look at the license's sites.
- Give yourself a license by hand (section 5) and activate it on a local site.
- Publish a normal (not pre-release) release on a test repo, point a test product at it, and run **Check now**: Dashboard > Updates should offer it with an "Update now" link.
- Remove the license and check the update still shows, with your "add your license" note and no download.
- The server's own tests: `tests/setup-site.sh`, then `python3 tests/api_test.py`, `python3 tests/woo_test.py` and `tests/client_test.sh` (see the README).

### Rehearse selling a free plugin

Before a plugin that has been free starts to cost money, play the change on copies. Do it a few weeks ahead, so there is time for a plugin release if one turns out to be needed.

**1. Make a quiet copy of the store.** Copy the store's site (files and database) to an address nobody uses, such as `store-copy.example.com`. A copy has your customers and your settings, so before anyone opens it, add to its `wp-config.php`:

```php
define( 'DISABLE_WP_CRON', true );          // No reminders, webhooks or renewals from the copy.
define( 'WP_ENVIRONMENT_TYPE', 'staging' );
```

Then stop its email (a plugin that turns `wp_mail` off or catches it), set WooCommerce's payment methods to test mode, turn off Licenses > Settings > Webhooks there, and set *License API address* to the copy's. Keep search engines and visitors out with a password on the web server, but let `/wp-json/cielo-licenses/` through for your test sites. Don't use a backup server (section 8) for this: its copies would undo your changes.

**2. Make three test sites** with the released version of the plugin, exactly as customers have it. They must not be on local addresses: those never count as customers' sites. On each, point the plugin at the copy with a small mu-plugin. The copy has the store's signing key, so its answers are accepted:

```php
add_filter( 'acme_widgets_license_servers', function () {   // The slug with _ for -, then _license_servers.
	return array( 'https://store-copy.example.com/wp-json/cielo-licenses/v1/' );
} );
```

| Site | Prepare it | It stands for |
| --- | --- | --- |
| A | **Check now** before the change, no license | someone who uses the free plugin today |
| B | a free license, activated before the change | someone who took a free license |
| C | nothing yet: first check after the change | someone who installs it once it costs money |

**3. Make the change on the copy.** On the product's card: *Features without a license: Need a license*, *A change to this group applies to: New installs only*, and leave the date empty, so it starts now. (For the real change, enter the day.) End the free licenses with *Free until*. Give the paid plan its price and publish its WooCommerce product.

**4. Look at the License box** on each site after **Check now**, and use the premium features:

- [ ] A: every feature still works, updates still come, and the box has no warning.
- [ ] B: the license is valid until the day it always had, and every feature works.
- [ ] C: the plugin itself works. Premium features are off, and each says so where it would be. The box shows the plans with the right prices, and Buy opens the copy's checkout.
- [ ] C: buy with a test payment. The key arrives, activates, and the features turn on.
- [ ] C: refund that order. The features turn off at the next check, and what was made with them can still be opened.
- [ ] B: let its license end (*Updates through* yesterday). It keeps every feature, because it was here before the change. If you want ended free licenses to need a paid one, use *Every site* instead, and rehearse that.
- [ ] A site with an older version of the plugin: Licenses > Installations shows which SDK each version ships. Older ones than 1.2.5 don't know trials, free features or *After a license or trial ends*, and follow *Features without a license*.
- [ ] My licenses shows the plans, a plan change and a renewal with the right amounts.
- [ ] The product's card lists who has which terms.

**5. Undo it once.** Tick the box that gives every site the same terms, with *Work fully*, and check that site C has everything again. Now you know the way back works.

**6. Delete the copy.** It has customer data and the signing key.

Then set the same on the real store with the day it starts: it reaches every site by itself, and nothing happens before that day. Take a licenses backup that morning.

## 10. Troubleshooting

What the License box shows, why, and what to do:

| Status | Cause | Fix |
| --- | --- | --- |
| `invalid` | Key not found (typo, extra spaces, wrong store). | Copy the key from the license email. Check the client's `server` address. |
| `email_mismatch` | The key belongs to another email. | Use the email the key was sent to, or change *Owner email*. |
| `wrong_plugin` | The key is for another product, or the client sends a different slug. | Check the `product` slug in the client against Licenses > Settings > Products. |
| `domain_limit` | The license is active on as many sites as it allows (named in `domain`). | Deactivate or free one of them, on My licenses or the license screen, or raise *Sites at a time*. On a multisite, see [Multisite networks](#multisite-networks). |
| `staging_limit`, `staging_used` | Three staging copies are already running, or this copy's 14 days have ended. | Deactivate a staging copy, or add the address to [Test and staging sites](#test-and-staging-sites). |
| `replaced` | You issued a new key for this license; the site still has the old one (shown for 30 days, then `invalid`). | Enter the new key from the license email or My licenses. |
| `site_inactive` | The site's domain changed since activation (moved, or a copy). | Activate again on this domain. |
| `expired` | *Updates through* has passed. | Renew (WooCommerce, same key) or extend by hand. |
| `site_blocked` | You blocked the site under Licenses > Sites. | *Unblock this site* on its page. |
| `revoked` | You turned it off, or a refund did. | Set *Status* back to Active if that was a mistake. |
| "The store is holding back version …" (SDK 1.2.6; older ones say the license server did not answer) | The release's zip was replaced after the store first saw that version, so its checksum changed. Your store's admin screens show a warning too. | If you replaced it yourself, publish the new zip as a new version, or put the first zip back. If not, check who can publish on that GitHub account or host. |
| "The new version could not be found where the store publishes it" (SDK 1.2.6) | GitHub or the other host did not answer the site, or the release is gone from there. | Check the release, and that the site can reach GitHub or the host. Try again later. |
| "The license server did not answer" | No address could be reached, or every answer failed its signature: wrong `public_keys` (copy the key and id again from Licenses > Setup > Signing key), the site's clock more than a day off, or something between the site and the store changing answers. | Check the addresses and the key; check the site's time. The plugin keeps working meanwhile. |
| The same message, but only now and then, on some sites or at some times | The store's web host puts a **bot check** in front of the API: some calls get a web page ("One moment, please…", "Checking your browser") with HTTP 200 instead of JSON. Such checks often come from the host's security software, even when you use no Cloudflare. | See [A host's bot check](#a-hosts-bot-check). |
| `rate_limited` (HTTP 429) | Too many calls: 60 per 10 minutes for one site or key; from one address, 600 per 10 minutes with known keys or no key (120 with unknown keys), or 30 unknown keys an hour. The filter `cls_rate_limits` changes the numbers. | Wait 10 minutes. Behind a proxy or Cloudflare, set *Visitor address from* (section 3), or every site shares the proxy's address. |
| Update shows, no "Update now" | No valid license on this site, its plan doesn't include updates, or support has ended. | Activate a license; check the plan's *Includes*; check the status above. |
| "Could not tell whether … is the newest version" (SDK 1.2.7, store 1.4.11; older ones say "up to date") | The sentence after it names the reason: your store has no product with that ID, the product has no *GitHub repo* (or address), no release is published there, or GitHub gave no answer. | Fix what it names on the product's card, wait 5 minutes and click **Check for updates** again. For a private repo, or when GitHub often gives no answer, add a *GitHub token* (Settings > Client plugins). *Only to sites with a license* follows the product's *Updates without a license*. |
| No update shows at all | No release, the release has no asset, the repo is wrong or private, or the cache. | Check *GitHub repo*, that the release is not a draft or pre-release and has the zip first, then wait up to an hour or click **Check for updates** on the Plugins page. |
| No **Check for updates** link | The plugin ships an SDK older than 1.2.3, or the user may not update plugins. | Ship the current SDK (section 6). |
| Each subsite of a network uses up a site | The product is set to *Count each subsite*, the plugin is not network-activated, or it ships an SDK older than 1.2.2. | See [Multisite networks](#multisite-networks). |
| Download fails after "Update now" | Link older than an hour, the license changed, or the asset is private. | Check again for updates. For a private repo: *Updates from: This server*, a *GitHub token* that can read that repo and has not expired, and a server from 1.4.13 on. |
| "Update failed" for a plugin on the same website as the license server | License server 1.4.7 or older: WordPress is in maintenance mode while it updates, so the site could not answer its own plugin. | Update the license server to 1.4.8 or later. Until then, and for that update itself, upload the zip (Plugins > Add Plugin > Upload Plugin > *Replace current with uploaded*). A `cls_download_url` filter that serves the file itself still can't do so for this one site: return an address instead. |
| Free sign-up says closed | Outside *Free from / Free until* (UTC). | Fix the dates. |
| Subdomain shows a 404 or the host's default page | DNS and Cloudflare work, but the web host doesn't know the name belongs to the store. | Add it to the store's site as a domain or alias with a shared document root (section 3, "Give the license API its own address"). |
| Subdomain: "This site can't be reached" | The DNS record is missing, misspelled or not spread yet. | Check the CNAME (name only, target the store's domain, no path); wait a few minutes. |
| Subdomain: certificate warning | The certificate doesn't cover the new name. | Issue one on the host (Let's Encrypt), or keep the record proxied on Cloudflare with SSL mode *Full*. |
| Setup says the address check failed | The address doesn't answer, or answers with another key (another site or an old copy). | Open `<address>public-key` in a browser and compare `kid` with Licenses > Setup > Signing key. |
| An order says the key follows by email | This shop sells for another license server, which did not answer or refused. | Licenses > Nodes on the shop says why. **Try now** once it is fixed. |
| Nodes says this site's clock is off | A request may be 10 minutes old at most. | Set the server's time (NTP). |
| A plugin says the store is away for a moment, or `read_only` (HTTP 503) | A backup server answered: it can't activate or free sites. | Wait for the license server, or make the backup the master if it is lost. |
| No emails arrive | The store's mail isn't delivered. | Set up SMTP on the store, then use **Send me a test email** on Licenses > Setup. Settings > Emails > *Emails sent* shows what was sent or refused. |
| Restore says the backup was changed or cut short | The file's checksum doesn't match its licenses: edited by hand, or not fully downloaded. | Download the backup again from the old site. Backups from before 1.4.3 have no checksum and are read as they are. |

### A host's bot check

Plugins are programs, so they can't pass a page that checks for a browser. One good answer proves little, because such a check often stops only some calls. Ask a dozen times:

```bash
for i in $(seq 12); do
	curl -s -A "WordPress/6.8; https://example.com" https://licenses.example.com/wp-json/cielo-licenses/v1/public-key | head -c 60; echo
done
```

Every line must start with `{"alg":`. Lines that start with `<` are the check.

- **Fix it on the host.** Ask support to leave `/wp-json/cielo-licenses/*` out of the bot check (on Imunify360: its *JS challenge* or anti-bot feature). On Cloudflare, add a rule that skips Bot Fight Mode, managed challenges and browser checks for that path. The server has its own rate limits and signs every answer, so this opens nothing.
- **Until then,** sites treat such a page as no answer. A saved license stays valid, and an update that was already allowed still installs (SDK 1.2.6; with older ones it fails and can be tried again). *Activate* and *Get license* fail until a call gets through, and *Deactivate* removes the key from the site without freeing it on the store: free it on the license screen.

## 11. Reference

- **Apps that are not WordPress plugins:** [APPS.md](APPS.md), with a working client in Python.
- **API:** [API.md](API.md), with every call, answer and the signed text. Base: the License API address, or `https://<store>/wp-json/cielo-licenses/v1/`. `GET public-key` shows `{alg, kid, public_key, keys}` (build every key in `keys` into your plugin; clients must not fetch it).
- **Shortcodes:** `[cielo_license_signup product="acme-widgets"]` (one product, by its Product ID), `[cielo_license_signup]` (the shared sign-up page, product from the address), `[cielo_my_licenses]`, `[cielo_product_page product="acme-widgets"]` ([product pages](#product-pages); `part="license"` for the license part only). Their colors follow **Settings > Store > Customer pages**: *Match this site* (logo, then theme colors; the default), a preset, or your own two colors. Styles are in `assets/frontend.css`, under `.cls-ui`, so a theme can still override any `--cls-*` variable.
- **Constants** for `wp-config.php`, all optional:

  | Constant | What it does | Default |
  | --- | --- | --- |
  | `CLS_SIGNING_SECRET` | The signing key, instead of the copy in the database | |
  | `CLS_SIGNING_SECRET_NEXT` | The next signing key, while you [change it](#change-the-signing-key) | |
  | `CLS_NODE_SECRET` | A shop's or backup's own key, instead of the copy in the database | |
  | `CLS_LIBRARY_DIR` | The folder for the [library's](#library-templates-content-and-add-ons) files | `uploads/cls-library` |
  | `CLS_AUDIT_DAYS` | Days the audit log is kept | 365 |
  | `CLS_TRENDS_DAYS` | Days the daily numbers behind *Trends* are kept | 730 |
  | `CLS_UNLICENSED_KEEP_DAYS` | Days a site without a license is remembered after its last check | 90 |
  | `CLS_WEBHOOK_LOG_DAYS` | Days webhook deliveries are kept | 30 |
  | `CLS_CLOSING_NOTICE_DAYS` | Fewest days between announcing a closing or move and its day | 30 |
  | `CLS_REPORT_PLUGINS_MAX` | Other plugins kept from a system report | 100 |
- **Actions:** `cls_license_created`, `cls_license_changed`, `cls_license_ended`, `cls_license_refunded`, `cls_key_replaced`, `cls_license_activated` and `cls_license_deactivated`: for example to notify yourself or a CRM (or use webhooks, which need no code).
- **Filters:** `cls_answer` (add to answers before they are signed), `cls_create_license_args`, `cls_expiry_date`, `cls_products` (add or change products in code), `cls_plans` (a product's plans), `cls_include_types` (more things a plan can include), `cls_download_url` (serve private zips), `cls_is_dev_domain` (more local or test domains), `cls_site_blocked` (block sites in code), `cls_network_mapped_max` (subsites with their own domain that share a network's site, 10 by default), `cls_rate_limits`, `cls_license_capability`, `cls_cloudflare_ranges`. Every hook is listed in API.md under Hooks.
- **Data:** licenses are read from the tables `{prefix}cls_licenses`, `{prefix}cls_activations` (one row per license and site) and `{prefix}cls_old_keys` since 1.4.5, and kept as `cielo_license` posts with `_license_*` meta as a backup (including `_license_plan` and, when set by hand, `_license_includes`). To change a license in code, use the functions, WP-CLI or the management API, never the tables; plans are the option `cls_plans`; settings are `cls_*` options (the signing secret is `cls_signing_secret` unless `CLS_SIGNING_SECRET` is set); news consent is user meta `cls_news_consent`; sites without a license that checked in are rows of the table `{prefix}cls_sites` (plugin, site address, version, server address, time; removed after 90 days). Requests from shops and backups are rows of `{prefix}cls_node_log`, a shop's waiting requests of `{prefix}cls_node_queue`. No IP addresses are kept. WordPress's Export and Erase Personal Data tools cover licenses, sites, history and consent.
- **Older clients** (1.0.x, key and domain only, no email or product): still answered. Their calls count as *Product for older clients*; the domain is added if the license has room. Licenses made before 1.1.0 have no site limit.
