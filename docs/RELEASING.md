# Releasing Cielo License Server

GitLab (`lab/cielo-license-server`, project 22) is the main repository. Its push mirror copies `main` and `v*` tags to GitHub (`qrussell/cielo-license-server`). A version tag makes each site build its own release from the same tag:

- **GitLab CI** (`.gitlab-ci.yml`): lint, tests, `build` (zip into the generic package registry), `release` (GitLab release, notes from CHANGELOG.md).
- **GitHub Actions** (`.github/workflows/release.yml`): PHP lint, `bin/build-zip.sh`, GitHub release with `cielo-license-server.zip` as its only asset. Tags with `beta` or `rc` become pre-releases.

## How sites get the update

The release zip carries the SDK (`cielo-license-server/sdk/`) and `cielo-license-server/cielo-license.json`, so the plugin registers itself with cielocloud.org's store (`cielo_license_register( __FILE__, array( 'license_page' => false ) )`, no license needed). The store's product row `cielo-license-server` (set it up from this repo's root `cielo-license.json` with **Set up a product from GitHub**) answers with `github:qrussell/cielo-license-server`, and the plugin downloads the newest GitHub release from there, checked against GitHub's SHA-256 digest. Updates appear in Dashboard > Updates like any plugin's.

Versions before 1.4.2 have no updater (`Update URI: false`): install the first release with it by hand.

## Steps (only on Quentin's go)

1. Branch `release/X.Y.Z`. Run `bin/make-pot.sh` (the translation template; the tag pipeline fails if it is stale). Set the version in `cielo-license-server/cielo_license_server.php` (` * Version:` and `CLS_VERSION`) and `docs/index.html` (`data-version`), and anywhere else the previous release did (`docs/GUIDE.md`).
2. `CHANGELOG.md`: `## X.Y.Z (YYYY-MM-DD)`, a one-line summary, then `### New`, `### Fixes`, `### Upgrading` as needed. Full URLs only: the section is the release text on both sites (`bin/release-notes.sh X.Y.Z` prints it).
3. Check: `RELEASE_TAG=vX.Y.Z bin/build-zip.sh && unzip -l dist/cielo-license-server.zip`.
4. MR, merge, then tag the merge commit: `git tag -a vX.Y.Z -m "Cielo License Server X.Y.Z" && git push origin vX.Y.Z`. The builds fail if the tag and the version differ.
5. Check both releases: GitLab `…/-/releases/vX.Y.Z`, GitHub `gh api repos/qrussell/cielo-license-server/releases/latest --jq '{tag_name, assets: [.assets[].name]}'` (one asset, `cielo-license-server.zip`).

Wrong notes: fix CHANGELOG.md via MR, then run **Sync release notes** on GitHub (Actions) and update the GitLab release's description.

## One-time setup

1. Create the empty GitHub repo `qrussell/cielo-license-server` (public, so sites can download release assets without a token). Actions on.
2. GitLab > Settings > Repository > Mirroring repositories: `https://github.com/qrussell/cielo-license-server.git`, Push, password = a fine-grained GitHub token with **Contents** and **Workflows** read and write on that repo, **Mirror only protected branches** on. Then **Update now**.
3. On cielocloud.org: Licenses > Settings > Set up a product from GitHub, `qrussell/cielo-license-server`, check the row (Sites without a license: *Can update*), Save.
