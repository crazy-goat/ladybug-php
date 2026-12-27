#!/usr/bin/env bash
# Attaches the prebuilt archives and SHA256SUMS to the GitHub Release of a tag.
#
#   tools/publish-release.sh <tag> <commit> <dist-dir> <notes-file>
#
# A release is created, or a leftover draft is completed. A published release only gets the
# files it does not have yet; nothing on it is ever replaced. SHA256SUMS always describes the
# archives that are attached. Needs `gh` with GH_TOKEN, and GITHUB_REPOSITORY.
set -euo pipefail

[ "$#" -eq 4 ] || { echo "usage: publish-release.sh <tag> <commit> <dist-dir> <notes-file>" >&2; exit 2; }
tag="$1"
commit="$2"
dist="$3"
notes="$4"

fail() {
    echo "::error::$*"
    exit 1
}

# Only a successful run counts: a cancelled or unfinished one for the same commit does not.
green="$(gh api "repos/${GITHUB_REPOSITORY}/actions/workflows/ci.yml/runs?head_sha=${commit}&branch=main&per_page=100" \
    --jq '[.workflow_runs[] | select(.head_branch == "main" and .conclusion == "success")] | length')"
[ "$green" -gt 0 ] || fail "no successful CI run on main for ${commit}; when it is green, re-run the failed jobs"

# The build matrix of release.yaml.
expected=()
for php in 8.2 8.3 8.4 8.5 8.6; do
    for platform in linux-x86_64 linux-aarch64 macos-arm64; do
        expected+=("ladybug-${tag#v}-php${php}-${platform}.tar.gz")
    done
done

for name in "${expected[@]}"; do
    [ -f "${dist}/${name}" ] || fail "missing ${name}; nothing was published"
done
count="$(find "$dist" -name '*.tar.gz' | wc -l | tr -d ' ')"
[ "$count" -eq "${#expected[@]}" ] || fail "expected ${#expected[@]} archives, got ${count}"

# Sorted, because the natural order here is whatever the runners finished in.
checksums() {
    (cd "$dist" && printf '%s\n' "${expected[@]}" | LC_ALL=C sort | xargs sha256sum > SHA256SUMS && cat SHA256SUMS)
}

# For both ways of publishing: a new release and a draft.
flags=()
case "$tag" in *-*) flags+=(--prerelease) ;; esac

errors="$(mktemp)"
published="$(mktemp -d)"
trap 'rm -rf "$errors" "$published"' EXIT

if ! release="$(gh release view "$tag" --json isDraft,assets --jq '.isDraft, .assets[].name' 2>"$errors")"; then
    grep -q 'release not found' "$errors" || fail "cannot read release ${tag}: $(cat "$errors")"

    checksums
    gh release create "$tag" "${expected[@]/#/${dist}/}" "${dist}/SHA256SUMS" \
        --title "$tag" \
        --notes-file "$notes" \
        --verify-tag \
        ${flags[@]+"${flags[@]}"}
    exit 0
fi

draft="$(head -n 1 <<<"$release")"
assets="$(tail -n +2 <<<"$release")"

attached() {
    grep -qxF -- "$1" <<<"$assets"
}

while IFS= read -r name; do
    case "$name" in
        *.tar.gz)
            # Not a pipe: grep -q stops reading early, and pipefail would report the SIGPIPE.
            grep -qxF -- "$name" <<<"$(printf '%s\n' "${expected[@]}")" \
                || fail "unexpected archive ${name} on release ${tag}"
            ;;
    esac
done <<<"$assets"

# Nobody can have downloaded from a draft, so whatever an interrupted run left there is replaced.
if [ "$draft" = "true" ]; then
    checksums
    gh release upload "$tag" "${expected[@]/#/${dist}/}" "${dist}/SHA256SUMS" --clobber
    gh release edit "$tag" --draft=false --verify-tag ${flags[@]+"${flags[@]}"}
    exit 0
fi

# Published: the attached archive wins over the one just built.
missing=()
for name in "${expected[@]}"; do
    if attached "$name"; then
        gh release download "$tag" --pattern "$name" --dir "$published"
        cp "${published}/${name}" "${dist}/${name}"
    else
        missing+=("${dist}/${name}")
    fi
done
checksums

if attached SHA256SUMS; then
    gh release download "$tag" --pattern SHA256SUMS --dir "$published"
    cmp -s "${published}/SHA256SUMS" "${dist}/SHA256SUMS" \
        || fail "SHA256SUMS on release ${tag} does not match the attached archives; it is not replaced"
fi

if [ "${#missing[@]}" -gt 0 ]; then
    gh release upload "$tag" "${missing[@]}"
else
    echo "::notice::release ${tag} already has all the archives; they are kept and the rebuilt ones are not uploaded"
fi
# Last, so that an interrupted upload leaves no checksum file behind.
if ! attached SHA256SUMS; then
    gh release upload "$tag" "${dist}/SHA256SUMS"
fi
