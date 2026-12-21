#!/usr/bin/env bash
# Publishes (or updates) a GitHub release with the given files as its assets,
# replacing assets of the same name. Used by GitLab CI so that GitHub serves the
# exact zip GitLab built and signed.
#   GITHUB_RELEASE_TOKEN=… bin/github-release.sh owner/repo vX.Y.Z notes.md file…
# Missing files are skipped (an unsigned release has no .sig). Waits up to
# 10 minutes for the push mirror to bring the tag to GitHub. A tag that says beta
# or rc is published as a prerelease, like .github/workflows/release.yml does.
set -euo pipefail
REPO="${1:?owner/repo}"; TAG="${2:?tag}"; NOTES="${3:?notes file}"; shift 3
: "${GITHUB_RELEASE_TOKEN:?GITHUB_RELEASE_TOKEN is not set}"
API="https://api.github.com/repos/$REPO"
gh_api() { curl --fail-with-body --silent --show-error -H "Authorization: Bearer $GITHUB_RELEASE_TOKEN" -H "Accept: application/vnd.github+json" -H "X-GitHub-Api-Version: 2022-11-28" "$@"; }

for i in $(seq 1 60); do
	if gh_api -o /dev/null "$API/git/ref/tags/$TAG" 2>/dev/null; then break; fi
	[ "$i" = 60 ] && { echo "Tag $TAG did not reach GitHub in 10 minutes." >&2; exit 1; }
	sleep 10
done

PRERELEASE=false
case "$(printf '%s' "$TAG" | tr '[:upper:]' '[:lower:]')" in *beta*|*rc*) PRERELEASE=true ;; esac
if RELEASE="$(gh_api "$API/releases/tags/$TAG" 2>/dev/null)"; then
	echo "Release $TAG exists on GitHub; replacing its assets."
else
	RELEASE="$(jq -n --arg tag "$TAG" --rawfile body "$NOTES" --argjson pre "$PRERELEASE" \
		'{tag_name: $tag, name: $tag, body: $body, prerelease: $pre, draft: true}' |
		gh_api -X POST "$API/releases" --data @-)"
	echo "Created draft release $TAG on GitHub."
fi
ID="$(jq -r .id <<< "$RELEASE")"
UPLOAD="https://uploads.github.com/repos/$REPO/releases/$ID/assets"

# The zip first, then its .sig: a site never sees a .sig without its zip.
for FILE in "$@"; do
	[ -f "$FILE" ] || { echo "Skipping $FILE (not built)."; continue; }
	NAME="$(basename "$FILE")"
	OLD="$(jq -r --arg n "$NAME" '.assets[]? | select(.name == $n) | .id' <<< "$RELEASE")"
	[ -n "$OLD" ] && gh_api -X DELETE -o /dev/null "$API/releases/assets/$OLD"
	gh_api -X POST -H "Content-Type: application/octet-stream" --data-binary @"$FILE" "$UPLOAD?name=$NAME" -o /dev/null
	echo "Uploaded $NAME."
done

# Published only once every asset is there, so the updater never sees a release
# without its zip (a draft is invisible to it).
if [ "$(jq -r .draft <<< "$RELEASE")" = true ]; then
	gh_api -X PATCH "$API/releases/$ID" --data '{"draft": false}' -o /dev/null
	echo "Published $TAG on GitHub."
fi
