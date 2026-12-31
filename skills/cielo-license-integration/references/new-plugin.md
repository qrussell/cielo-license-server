# Build a new WordPress plugin with licensing

From an idea to a first release. The starter in `assets/starter-plugin/` already meets the integration standard: it has a core that always works, one premium feature gated where it is shown and where it runs, uninstall, a readme, a probe for the test kit, a build script and a release workflow for GitHub.

## 1. Agree on what it does

Ask for: the name and slug (the slug is the folder name and the store's Product ID, and can never change), what the plugin does, what stays free and what is premium, and the store's address. If nothing is premium yet, that is fine: gate nothing, and add it later.

Split free and paid by **what it is worth**, not by crippling the core: the free part must be useful alone, and data made with a premium feature stays readable and exportable when the feature is off. Something big and separate is better as a paid add-on plugin of its own.

## 2. Make the folder

```bash
python3 scripts/new_plugin.py --slug recipe-box --name "Recipe Box" --author "Jordan" \
  --store https://shop.example.com --out ./recipe-box \
  --sdk ~/Downloads/cielo-license-sdk.zip --config ~/Downloads/cielo-license.json
```

`--sdk` and `--config` are the two downloads from the store's **Licenses > Integrate**. Without them the script says what is left. If the product isn't on the store yet: put it there first ([configure-store.md](configure-store.md)); the `cielo-license.json` the script writes, committed to the repo, is what *Set up a product from GitHub* reads. The plugin can't start without the SDK folder. **Never invent a store address or key** to fill the gap.

## 3. Build the plugin's own part

Replace the sample (the *Widgets* list and the CSV export) with the real thing.

- Keep the file layout: a small main file, classes in `includes/`, one prefix for every function, class, option, hook and post type.
- WordPress basics on every entry point: a capability check, a nonce for forms and links, sanitize what comes in, escape what goes out, `$wpdb->prepare()` for SQL.
- For each premium feature: a key such as `export-pdf`; the key in *Premium features* on the product's card (so it is in the next `cielo-license.json`); `cielo_license_allowed( 'recipe-box', 'export-pdf' )` written out in full at **every** place the feature is shown and runs; and a probe in `cielo-license-probes.php` that uses it the way a visitor would.
- When a premium feature is off, say so once, where it would have been, with a link to the License page: `options.php?page=recipe-box-license`. No notices elsewhere.
- Don't write a key form, a buy button, an updater or a call to the store. The SDK has them.
- Replace the marked line in `readme.txt` with the **External services** text from Licenses > Integrate, and list anything else the plugin contacts.

More: [wordpress-sdk.md](wordpress-sdk.md).

## 4. Try it

On a local WordPress (any will do; local addresses never use up a license):

1. Activate the plugin. It works, and the Plugins screen shows **Add license** and **Check for updates**.
2. Use each feature with no license. A new product lets everything work until the store says otherwise.
3. Ask the owner for a key made by hand (Licenses > Add license) and activate it. Don't keep the key in the code, the repo or your notes.
4. Run the test kit ([testing.md](testing.md)): the files, then every license state against a pretend store. Fix every FAIL before a release.

```bash
git clone --depth 1 https://github.com/qrussell/cielo-license-server.git /tmp/cielo
php /tmp/cielo/test-kit/check-files.php ./recipe-box
php /tmp/cielo/test-kit/play-store.php --wp=/path/to/test-site --plugin=recipe-box --test-site
```

The second one runs the plugin's `uninstall.php`, so use a test site.

## 5. Release

1. Set the version in the main file's header and constant, and *Stable tag* and the changelog in `readme.txt`. `./build.sh` checks that they agree and makes `dist/recipe-box.zip`.
2. With the workflow in `.github/workflows/release.yml`: push the tag `v1.0.0` and GitHub Actions builds the zip and publishes the release. Without it: make a GitHub release for the tag and attach the zip as its **first** asset. Pushing a tag publishes to everyone, so get the owner's go first.
3. The repo's releases must be public. For a private repo use *This server* with a GitHub token (server 1.4.13 or later), a public releases-only repo or *Another host* ([store-setup.md](store-setup.md)).
4. The first release is installed by hand. From the second one on, sites see it under Dashboard > Updates within about 12 hours, or at once with **Check for updates**. Try that second release (1.0.1) on a test site before telling anyone about the plugin.

Never replace a published zip: the store pins its checksum and holds the version back everywhere. Publish a new version.

## Checklist to hand over

- [ ] The product is on the store, and `cielo-license.json` and the SDK in the plugin came from there
- [ ] Core works without a license; premium features are gated where shown and where run
- [ ] `check-files.php` and `play-store.php` pass, with a probe per premium feature
- [ ] External services text in `readme.txt`
- [ ] The zip has the plugin's folder at its top; the version is the same everywhere
- [ ] An update from one version to the next was seen to work
- [ ] What the owner still has to do, such as publishing the WooCommerce products
