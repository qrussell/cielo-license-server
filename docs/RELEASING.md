# Releasing Cielo License Server

GitLab (`lab/cielo-license-server`, project 22) is the main repository. Its push mirror copies `main` and `v*` tags to GitHub (`qrussell/cielo-license-server`). A version tag makes each site build its own release from the same tag:

- **GitLab CI** (`.gitlab-ci.yml`): lint, tests, `build` (zip into the generic package registry), `release` (GitLab release, notes from CHANGELOG.md).
- **GitHub Actions** (`.github/workflows/release.yml`): PHP lint, `bin/build-zip.sh`, GitHub release with `cielo-license-server.zip` as its only asset. Tags with `beta` or `rc` become pre-releases. Once release signing is set up (One-time setup, steps 4-6), GitLab CI signs the zip and publishes the GitHub release itself (`github-release` job), and this workflow stands down (`RELEASES_FROM_GITLAB`).

## How sites get the update

The release zip carries the SDK (`cielo-license-server/sdk/`) and `cielo-license-server/cielo-license.json`, so the plugin registers itself with cielocloud.org's store (`cielo_license_register( __FILE__, array( 'license_page' => false ) )`, no license needed). The store's product row `cielo-license-server` (set it up from this repo's root `cielo-license.json` with **Set up a product from GitHub**) answers with `github:qrussell/cielo-license-server`, and the plugin downloads the newest GitHub release from there, checked against GitHub's SHA-256 digest. Updates appear in Dashboard > Updates like any plugin's.

Versions before 1.4.2 have no updater (`Update URI: false`): install the first release with it by hand.

## Steps (only on Quentin's go)

1. Branch `release/X.Y.Z`. Set the version in `cielo-license-server/cielo_license_server.php` (` * Version:` and `CLS_VERSION`) and `docs/index.html` (`data-version` and the script's fallback), and anywhere else the previous release did (`docs/GUIDE.md`). **Then** run `bin/make-pot.sh` (the translation template carries the version, and the tag pipeline fails if it is stale); `bin/make-pot.sh --check` should say it is current.
2. `.gitlab-ci.yml`: the `upgrade` job's `PREVIOUS` is the release before this one.
3. `CHANGELOG.md`: `## X.Y.Z (YYYY-MM-DD)`, a one-line summary, then `### New`, `### Fixes`, `### Upgrading` as needed. Full URLs only: the section is the release text on both sites (`bin/release-notes.sh X.Y.Z` prints it).
4. Pictures, when a screen changed: `WC_ZIP=/path/woocommerce.zip bin/screenshots/setup.sh`, then `node bin/screenshots/shoot.mjs` (all) or `node bin/screenshots/shoot.mjs products plans` (some). They are taken on a demo store with made-up data, into `docs/assets/`, where the guide and the website use them. Look at each one before committing.
5. Check: `RELEASE_TAG=vX.Y.Z bin/build-zip.sh && unzip -l dist/cielo-license-server.zip`. The build fails if the bundled client lost the Plugins page *Check for updates* link: every release must have it.
6. MR, merge, then tag the merge commit: `git tag -a vX.Y.Z -m "Cielo License Server X.Y.Z" && git push origin vX.Y.Z`. The builds fail if the tag and the version differ.
7. Check both releases: GitLab `…/-/releases/vX.Y.Z`, GitHub `gh api repos/qrussell/cielo-license-server/releases/latest --jq '{tag_name, assets: [.assets[].name]}'` (`cielo-license-server.zip`, and `cielo-license-server.zip.sig` once signing is set up). Check the signature: `php bin/release-sign.php verify cielo-license-server.zip cielo-license-server.zip.sig cielo-license-server X.Y.Z <public key>`.

Wrong notes: fix CHANGELOG.md via MR, then run **Sync release notes** on GitHub (Actions) and update the GitLab release's description.

## One-time setup

1. Create the empty GitHub repo `qrussell/cielo-license-server` (public, so sites can download release assets without a token). Actions on.
2. GitLab > Settings > Repository > Mirroring repositories: `https://github.com/qrussell/cielo-license-server.git`, Push, password = a fine-grained GitHub token with **Contents** and **Workflows** read and write on that repo, **Mirror only protected branches** on. Then **Update now**.
3. On cielocloud.org: Licenses > Settings > Products > Set up a product from GitHub, `qrussell/cielo-license-server`, check the row (Sites without a license: *Can update*), Save.

### Release signatures (from 1.4.3)

4. Release key: on a trusted computer, `php bin/release-sign.php keygen release-key.txt`. Keep `release-key.txt` offline (password manager or encrypted drive); it is never committed and never goes on a WordPress site. Put the printed `{"<key id>": "<public key>"}` into `cielo-license-server/cielo-license.json` as `client.release_keys`, via MR.
5. GitLab > Settings > CI/CD > Variables: `CLS_RELEASE_SECRET` = the contents of `release-key.txt`, **Protected** and **Masked**. Tag pipelines (`v*` tags are protected) then sign the zip; `dist/cielo-license-server.zip.sig` goes to the package registry next to the zip.
6. GitHub release from GitLab: a fine-grained GitHub token with **Contents** read and write on `qrussell/cielo-license-server` as GitLab variable `GITHUB_RELEASE_TOKEN` (Protected, Masked), and on GitHub > Settings > Secrets and variables > Actions > Variables, `RELEASES_FROM_GITLAB` = `true`. From then on the `github-release` job (`bin/github-release.sh`) publishes the release with GitLab's zip and `.sig`, and `release.yml` stands down. Set both before the same tag, or GitHub publishes a second, different zip first.
7. Once every installed copy runs a version with `release_keys`, set the `cielo-license-server` product's **Release signatures** to **Required** on cielocloud.org.
