#!/bin/bash
# Usage: ./release.sh 1.0.57
#
# Everything that can be checked is checked before anything is changed, and a
# failed push is reported as a failure. The old version ended in
# `git push && git push --tags`, which `set -e` does not treat as a failure:
# a dropped connection printed "✓ Pushed" while the release sat on the laptop.
set -euo pipefail

MAIN_FILE="autoshippers-forms.php"
VERSION="${1:-}"

die() { printf '\n✗ %s\n\n' "$1" >&2; exit 1; }

# ── Checks that cost nothing and save a bad release ──────────────
[ -n "$VERSION" ] || die "Usage: ./release.sh <version>   e.g. ./release.sh 1.0.57"

if ! [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  die "Version must look like 1.0.57 — got '$VERSION'"
fi

[ -f "$MAIN_FILE" ] || die "Run this from the plugin folder: $MAIN_FILE is not here."

if git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null 2>&1; then
  die "Tag v$VERSION already exists locally. Use the next version number."
fi

if git ls-remote --exit-code --tags origin "refs/tags/v$VERSION" >/dev/null 2>&1; then
  die "Tag v$VERSION is already on GitHub. Use the next version number."
fi

# Anything uncommitted other than the version file would be left out of the
# zip, which is built from the pushed tag.
DIRTY="$( git status --porcelain --untracked-files=no | grep -v " $MAIN_FILE\$" || true )"
if [ -n "$DIRTY" ]; then
  printf '\n✗ Commit your work first — these changes would not be in the release:\n\n%s\n\n' "$DIRTY" >&2
  exit 1
fi

# Reach the remote now, so a dead connection stops us before the version is bumped.
if ! git ls-remote --exit-code origin >/dev/null 2>&1; then
  die "Cannot reach GitHub. Nothing was changed — check your connection and run this again."
fi

# ── Bump ─────────────────────────────────────────────────────────
sed -i '' "s/Version:      .*/Version:      $VERSION/" "$MAIN_FILE"
sed -i '' "s/define( 'AS_VERSION', *'[^']*' )/define( 'AS_VERSION',  '$VERSION' )/" "$MAIN_FILE"

grep -q "Version:      $VERSION" "$MAIN_FILE" || die "The version bump did not apply — check the header format in $MAIN_FILE."
grep -q "AS_VERSION',  '$VERSION'" "$MAIN_FILE" || die "The AS_VERSION constant did not update — check its format in $MAIN_FILE."

echo "✓ Bumped version to $VERSION"

git add "$MAIN_FILE"
git commit -q -m "Release v$VERSION"
git tag "v$VERSION"

# ── Push, and say so honestly if it fails ────────────────────────
FINISH="The commit and tag v$VERSION exist on this machine only.
  Fix the connection, then finish with:  git push && git push --tags"

if ! git push -q origin HEAD; then
  die "Push failed. $FINISH"
fi
if ! git push -q origin "refs/tags/v$VERSION"; then
  die "The commit pushed but the tag did not, so no zip will be built. $FINISH"
fi

# ── Confirm GitHub really has it ─────────────────────────────────
if ! git ls-remote --exit-code --tags origin "refs/tags/v$VERSION" >/dev/null 2>&1; then
  die "GitHub does not show tag v$VERSION after pushing. $FINISH"
fi

echo ""
echo "✓ Tag v$VERSION is on GitHub — Actions is building the zip now."
echo "  WordPress shows it under Updates (Dashboard → Updates → Check again to look sooner)."
