#!/usr/bin/env bash
# Assembles crazy-goat/ladybug-ext — the PIE package — out of this repository's ext/ directory.
#
#   bash tools/build-ext-mirror.sh              assemble into build/ext-mirror and stop
#   bash tools/build-ext-mirror.sh --push v0.4.0  ... and publish it as that tag
#
# Why a second repository at all: PIE requires an extension's Composer package name to differ
# from any regular package's, "even if they have different type fields", and Packagist reads a
# composer.json only at a repository root. So the extension cannot be a PIE package from inside
# ladybug-php no matter how its files are arranged.
#
# It is generated rather than maintained. ext/ here stays the only place the C sources are
# edited; each release overwrites the mirror with one commit and tags it, so the mirror carries
# no history worth preserving and never diverges. ext/composer.json is written for the mirror's
# root — that is why it names ladybug-ext and not ladybug-php.
set -euo pipefail

REPO="crazy-goat/ladybug-ext"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/build/ext-mirror"

push=0
tag=""
for arg in "$@"; do
    case "$arg" in
        --push) push=1 ;;
        v*) tag="$arg" ;;
        *) echo "usage: $0 [--push] [vX.Y.Z]" >&2; exit 2 ;;
    esac
done

# -- assemble ------------------------------------------------------------------------------

rm -rf "$OUT"
mkdir -p "$OUT"

# Listed rather than copied wholesale: ext/ also accumulates phpize output, .libs, modules and a
# build-mode marker, and shipping any of that in a release archive is how a package ends up
# carrying someone else's object files.
for file in config.m4 composer.json ladybug.c ladybug_value.c php_ladybug.h ladybug_arginfo.h ladybug.map; do
    cp "$ROOT/ext/$file" "$OUT/$file"
done
# Only the tests themselves: run-tests leaves ignored files next to them, which `git status`
# below does not report.
mkdir "$OUT/tests"
cp "$ROOT"/ext/tests/*.phpt "$OUT/tests/"
cp "$ROOT/LICENSE" "$OUT/LICENSE"
# For a person who clones the mirror and builds there.
cp "$ROOT/ext/.gitignore" "$OUT/.gitignore"

version="$(sed -n 's/#define PHP_LADYBUG_VERSION "\([^"]*\)".*/\1/p' "$ROOT/ext/php_ladybug.h")"
liblbug="$(sed -n 's/#define LADYBUG_LIBLBUG_VERIFIED *"\([^"]*\)".*/\1/p' "$ROOT/ext/php_ladybug.h")"
[ -n "$version" ] && [ -n "$liblbug" ] \
    || { echo "could not read the versions out of ext/php_ladybug.h" >&2; exit 1; }

cat > "$OUT/README.md" <<EOF
# ladybug-ext

The native PHP extension for [LadybugDB](https://github.com/LadybugDB/ladybug), installable
with [PIE](https://github.com/php/pie). Verified against liblbug ${liblbug}.

**This repository is generated.** The sources live in
[crazy-goat/ladybug-php](https://github.com/crazy-goat/ladybug-php) under \`ext/\`, and every
release overwrites this mirror with a single commit — issues and pull requests belong there.

## Installing

The extension links against liblbug, so the library has to be on the machine before the build.
For the static link, which is the one to use on Linux:

\`\`\`bash
# Download the script of this release, read it, then run it.
curl -fsSL --create-dirs -o tools/fetch-liblbug.sh \\
  https://raw.githubusercontent.com/crazy-goat/ladybug-php/v${version}/tools/fetch-liblbug.sh
less tools/fetch-liblbug.sh
bash tools/fetch-liblbug.sh ${liblbug} --static   # unpacks into ./lib
pie install ${REPO} --enable-ladybug-static --with-liblbug="\$PWD/lib"
\`\`\`

Or dynamically, if liblbug is already installed somewhere standard:

\`\`\`bash
pie install ${REPO}
\`\`\`

On Linux prefer the static link: a dynamically linked liblbug 0.24.x crashes the process on
\`INSTALL\` whenever another extension carrying libstdc++ (\`intl\` is enough) shares it. The
[main README](https://github.com/crazy-goat/ladybug-php#ladybugdb-extensions) has the mechanism.

Prebuilt NTS binaries for PHP 8.2–8.6 are attached to every
[ladybug-php release](https://github.com/crazy-goat/ladybug-php/releases) if you would rather
not compile at all.

## What it gives you

\`ladybug_*\` functions, which are an internal ABI rather than an API to write against. Install
[crazy-goat/ladybug-php](https://packagist.org/packages/crazy-goat/ladybug-php) for the API; it
detects this extension and uses it automatically.

MIT, same as LadybugDB.
EOF

echo "assembled $OUT (extension version $version, liblbug $liblbug)"
ls -1 "$OUT"

# A version script that never made it into the archive would leave the static build silently
# re-exporting liblbug's libstdc++ symbols — the check is cheap and the failure is quiet.
for required in config.m4 composer.json ladybug.map LICENSE README.md .gitignore; do
    test -s "$OUT/$required" || { echo "mirror is missing $required" >&2; exit 1; }
done

# shellcheck disable=SC2016 # $argv is PHP, not shell
php -r 'exit(json_decode(file_get_contents($argv[1])) === null ? 1 : 0);' "$OUT/composer.json" \
    || { echo "composer.json is not valid JSON" >&2; exit 1; }

if [ "$push" -eq 0 ]; then
    echo "not pushing (pass --push vX.Y.Z to publish)"
    exit 0
fi

# -- publish -------------------------------------------------------------------------------

[ -n "$tag" ] || { echo "--push needs a tag, e.g. --push v$version" >&2; exit 2; }

if [ "${tag#v}" != "$version" ]; then
    echo "tag $tag does not match PHP_LADYBUG_VERSION $version" >&2
    exit 1
fi

# The mirror is assembled from the checkout, so the checkout has to be the released commit:
# publishing from a branch that has moved on would put later changes under the old tag.
# `refs/tags/` keeps a branch of the same name from standing in for the tag.
if ! tagged="$(git -C "$ROOT" rev-parse -q --verify "refs/tags/$tag^{commit}")"; then
    echo "there is no tag $tag here; run git fetch --tags, then git switch --detach $tag" >&2
    exit 1
fi
head="$(git -C "$ROOT" rev-parse HEAD)"
if [ "$head" != "$tagged" ]; then
    echo "HEAD is not the commit of tag $tag; run git switch --detach $tag first" >&2
    exit 1
fi

# `status` rather than `diff`, which says nothing about untracked files. Assigned on its own line
# so that a failing git stops the script instead of reading as a clean tree.
dirty="$(git -C "$ROOT" status --porcelain --untracked-files=all)"
if [ -n "$dirty" ]; then
    echo "the working tree is dirty; the mirror must match a committed state" >&2
    echo "$dirty" >&2
    exit 1
fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

gh repo clone "$REPO" "$work/mirror" -- --quiet
cd "$work/mirror"

# Explicit, because the first run clones a repository with no commits at all: there the branch
# is unborn and its name comes from whatever init.defaultBranch the workstation happens to have.
git checkout -qB main

# Everything except .git: the mirror is a snapshot, so a file dropped from ext/ has to disappear
# here too rather than linger from the previous release.
find . -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
cp -R "$OUT/." .

git add -A
source_commit="$(git -C "$ROOT" rev-parse --short HEAD)"

# A published tag never moves. A second run either finds the same content and has nothing to do,
# or refuses.
if git rev-parse -q --verify "refs/tags/$tag" >/dev/null; then
    if [ "$(git write-tree)" = "$(git rev-parse "$tag^{tree}")" ]; then
        echo "$REPO $tag is already published; nothing to do"
        exit 0
    fi
    echo "tag $tag already exists in the mirror with different content" >&2
    echo "a published tag never moves; release a new patch version instead" >&2
    exit 1
fi

# An older release published after a newer one must not move main back: push its tag only.
# version_compare rather than `sort -V`, which puts 1.0.0-rc.1 after 1.0.0. PHP answers with its
# exit status (10: newer exists), because a startup warning can put any text on its stdout.
newer=0
# shellcheck disable=SC2016,SC2046 # $argv and $t are PHP; tag names cannot hold spaces
php -r 'foreach (array_slice($argv, 2) as $t) {
    if (version_compare(substr($t, 1), substr($argv[1], 1), ">")) { exit(10); }
}' -- "$tag" $(git tag -l 'v*') >&2 || newer=$?
if [ "$newer" -ne 0 ] && [ "$newer" -ne 10 ]; then
    echo "could not compare $tag with the mirror tags" >&2
    exit 1
fi

if git diff --cached --quiet; then
    echo "mirror is already up to date; tagging only"
else
    git commit -q -m "Mirror ladybug-php $tag ($source_commit)"
fi

git tag -a "$tag" -m "ladybug-ext $tag, generated from ladybug-php $source_commit"

refs=(main "refs/tags/$tag")
if [ "$newer" -eq 10 ]; then
    echo "the mirror has a newer release; main stays, pushing only the tag"
    refs=("refs/tags/$tag")
fi
# Atomic, so that a rejected tag cannot leave main updated without it.
git push -q --atomic origin "${refs[@]}"

echo "pushed $REPO $tag"
