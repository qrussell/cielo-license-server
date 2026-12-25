# Configure a store with its owner

How to turn "I want to sell this" into settings. The fields themselves are in [store-setup.md](store-setup.md); this is the conversation, the recipes and how to apply them.

## 1. Find out where they are

Ask, or look if you have a browser on their store or a shell on its server (`wp cielo-license check-setup` lists every go-live step and its state):

- Is Cielo License Server installed, and which version? (Plugins screen. Below 1.4.10 the settings are on one long page instead of tabs.)
- Is this the first product? Then do **First-time setup** below before anything else.
- WooCommerce is needed only to sell. Everything free works without it.

## 2. Ask only what the settings need

Skip what they already said, and offer the default in every question.

| Question | Sets | Default |
| --- | --- | --- |
| What is the plugin's folder name, and where are its releases? | `slug`, `repo`, `updates_from` | the GitHub repo's name; GitHub releases |
| Should everything work without a license? If not, which features need one? | `features`, `client.premium_features`, `client.premium_off` | everything works |
| Do sites without a license get updates? | `unlicensed` | yes |
| Free licenses too? From when until when, and how long do they last? | `free_from`, `free_until`, `free_expires` | none |
| What do you sell: which plans, at what price, for how long, on how many sites, with what? | `plans` | one yearly plan for 1 site, with updates and support |
| A free trial? | `trial_days` | none |
| What happens when a license or trial ends? | `ended`, `grace_days` | as without a license; no grace days |
| Can it run on a multisite network, and should a network count as one site? | `multisite` | counts once |
| Does anyone use the plugin already? Should the change reach them? | *A change to this group applies to* (on the card, not in the file) | everyone |

Recommend, don't list every option. Two things the owner must decide knowingly, because customers will notice: making something that was free need a license, and what a multisite network counts as.

## 3. Pick the recipe

Start from the nearest one and change it. `sites` 0 means no limit; an empty term means lifetime.

**Free, just count the installs.** The default: a card with the slug, name and repo.

**Free now, free licenses during a launch, paid later**

```json
{
  "slug": "acme-widgets",
  "name": "Acme Widgets",
  "free_from": "2030-01-01",
  "free_until": "2030-06-30",
  "buy_url": "https://shop.example.com/acme-widgets/"
}
```

**Free core, paid features, with a trial**

```json
{
  "slug": "acme-widgets",
  "name": "Acme Widgets",
  "features": "licensed",
  "trial_days": 14,
  "grace_days": 7,
  "usage_terms": "The free version is yours to keep. A license adds PDF export and support.",
  "plans": {
    "personal": { "name": "Personal", "term": "+1 year", "sites": 1, "includes": ["updates", "support"], "price": "29" },
    "agency": { "name": "Agency", "term": "+1 year", "sites": 0, "includes": ["updates", "support"], "price": "149" }
  },
  "client": {
    "premium_features": ["export-pdf"],
    "premium_off": "PDF export is hidden. Files already made stay available."
  }
}
```

**Everything works, updates need a license**

```json
{
  "slug": "acme-widgets",
  "name": "Acme Widgets",
  "unlicensed": "notify",
  "plans": {
    "yearly": { "name": "Yearly", "term": "+1 year", "sites": 1, "includes": ["updates", "support"], "price": "19" },
    "lifetime": { "name": "Lifetime", "term": "", "sites": 1, "includes": ["updates"], "price": "59" }
  }
}
```

**A paid add-on for a free plugin**

```json
{
  "slug": "acme-widgets-sync",
  "name": "Acme Widgets Sync",
  "addon_of": "acme-widgets",
  "features": "licensed",
  "unlicensed": "notify",
  "buy_url": "https://shop.example.com/acme-widgets-sync/",
  "plans": {
    "yearly": { "name": "Yearly", "term": "+1 year", "sites": 1, "includes": ["updates"], "price": "19" }
  },
  "client": {
    "premium_features": ["sync"],
    "premium_off": "Syncing is paused. Everything already synced stays."
  }
}
```

A plugin with no free use at all is the rare case: `features` `licensed`, `ended` `stop`, and `client.closed_off`. The plugin must be built for it (`cielo_license_stopped()`), so don't pick it for the owner.

## 4. Check it

```bash
python3 scripts/check_config.py cielo-license.json --store
```

The store replaces a value it doesn't know with the default and says nothing, so fix every `FIX` line first. Then say back in plain words what customers will get, such as "Anyone can use Acme Widgets and update it. PDF export works for 14 days, then needs a license from $29 a year for one site."

## 5. Put it on the store

**With a GitHub repo (best):** commit `cielo-license.json` at the repo's root, then the owner opens Licenses > Settings > Products > **Set up a product from GitHub**, pastes the repo's address, clicks **Fill in from GitHub**, looks over the highlighted card and its plans, and clicks **Save Changes**. A private repo needs the *GitHub token* on the Client plugins tab.

**By hand:** give the owner a short list, one line per field, in the order of the card: *Settings > Products > + Add a product*, then *Settings > Plans > + Add a plan*. Leave out fields that keep their default.

**In their browser,** if you can use it and they asked you to: fill in the form, stop, and let them press **Save Changes**, or press it only after they said yes to what you read back. It reaches every site with the plugin within about 12 hours.

There is no command or API call for product settings. WP-CLI and the management API are for licenses. Don't write to the store's database or options.

**After saving:**

1. A plan with a price gets a WooCommerce product as a **draft**. Nothing is on sale until the owner publishes it, with a description.
2. Download the SDK and the new `cielo-license.json` (buttons after saving, or Licenses > Integrate) and put both in the plugin. This file has the store's address and public key.
3. Check it: Licenses > Integrate for the product, the plugin's License box after **Check now**, and the plans and prices shown there.

4. Give it a public page: [product-page.md](product-page.md).

## A product from start to finish

For "set up my plugins" with one or many repos. Do the store's **First-time setup** once, then for each plugin:

1. **Look in its repo:** the folder name and main file (`slug`, `name`), where releases are published (`repo`; a private plugin needs a public releases repo or `updates_from` `server`), an existing `cielo-license.json`, code that asks `cielo_license_allowed()` (its premium features), a readme.
2. **Choose the kind of license** with the owner. With several plugins, show one table (plugin, recipe, free dates, plans and prices, what needs a license) and let them correct it, instead of asking the same questions for each.

   | They want | Recipe |
   | --- | --- |
   | Free, no keys | *Free, just count the installs* |
   | Free with a key by email | the same with `free_from` set (and `free_until`, if it ends) |
   | Free now, paid from a day | *Free now, … paid later*: prepare the plans with prices now; their WooCommerce products stay drafts until that day |
   | Paid | *Everything works, updates need a license*, or *Free core, paid features* |

3. **Write `cielo-license.json`** and check it with `check_config.py --store`.
4. **Write `product-page.md`** and check it with `check_page.py` ([product-page.md](product-page.md)).
5. **Commit both** the way the repo takes changes (a branch and a request, if that is its habit) and wait until they are on GitHub's default branch: the store reads that.
6. **Put it on the store** (part 5 above): the owner fills in the card from GitHub, checks it and saves.
7. **Paid only:** the owner publishes the draft WooCommerce products when selling starts. Nothing is on sale before that.
8. **Make the page** on the card, look at the preview, publish.
9. **Connect the plugin:** the SDK and the store's own `cielo-license.json`, downloaded after saving ([wordpress-sdk.md](wordpress-sdk.md)).

Keep a list of what is done per plugin and what waits for the owner, with the name of the screen. Finish one plugin before the next, so a mistake is found once and not eight times.

## First-time setup

In this order, on Licenses > Setup:

1. A page with `[cielo_my_licenses]`; its address in Settings > Store.
2. For free licenses, one page with `[cielo_license_signup]`, picked as *Sign-up page*.
3. The license terms in Settings > Store. The owner should have them checked; don't present your own text as legal advice.
4. **Send me a test email.** If it doesn't arrive, set up SMTP before anything else: keys go by email.
5. The API's own subdomain (recommended before the first release, since plugins build the address in), then **Check the address**. See the guide, "Give the license API its own address".
6. **The signing key backup.** The owner downloads it, puts its line in `wp-config.php`, keeps a copy in a password manager and removes the copy in the database. They do this themselves: never ask to see the key or have it pasted to you.
7. Behind Cloudflare or a proxy: *Visitor address from* on the Advanced tab.
8. Check that no bot check stands before the API: [troubleshooting.md](troubleshooting.md#a-web-page-instead-of-an-answer).

## Changing a product people use

- **Free to paid:** choose *New installs only* and a day, so sites that use it today keep what they have. Rehearse it on a copy first ([testing.md](testing.md)). Say it openly on the plugin's page.
- **Prices:** change them on the plan. The WooCommerce product follows; licenses already sold keep their end dates.
- **Sites on a plan:** affects new licenses only.
- **What a plan includes:** affects every license on it, at once.
- **Slug:** never.

## Many licenses at once

On the server: `wp cielo-license create --plugin=acme-widgets --email=pat@example.com --plan=yearly --expires="+1 year" --send --user=<login>`. From elsewhere: `POST https://shop.example.com/wp-json/cielo-licenses/v1/admin/licenses` with an administrator's application password, kept in an environment variable and never in a chat or a repo. From another license plugin: Setup > Backup and restore > *Restore licenses* reads its CSV and shows a dry run first. `--send` and `"send": true` email real people: show the owner the list and wait for a yes.
