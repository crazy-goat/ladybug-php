#!/usr/bin/env bash
# Downloads the liblbug shared library for this platform into lib/.
#
#   bash tools/fetch-liblbug.sh [version] [--static]
#
# Both variants of one version can live in lib/ together. lib/.liblbug-version records that
# version; when another one is fetched, or the record is missing, the old lbug.h* and
# liblbug* files are removed first.
#
# The archive is checked against a pinned SHA-256 before anything is unpacked, and it is
# unpacked into a scratch directory that is validated before the files reach lib/. A version
# without a pinned checksum is refused; to use one, pass the digest of the published archive
# in LIBLBUG_SHA256 (add it to the table below when the version becomes the default).
set -euo pipefail

usage() {
    echo "Usage: bash tools/fetch-liblbug.sh [version] [--static]" >&2
    exit 2
}

VERSION=""
VARIANT="liblbug"
for arg in "$@"; do
    case "$arg" in
        --static) VARIANT="liblbug-static" ;;
        "") ;;
        [0-9]*)
            [[ -z "$VERSION" ]] || usage
            VERSION="$arg"
            ;;
        *) usage ;;
    esac
done
VERSION="${VERSION:-0.24.1}"

case "$(uname -s)-$(uname -m)" in
    Darwin-arm64)  PLATFORM="osx-arm64" ;;
    Darwin-x86_64) PLATFORM="osx-x86_64" ;;
    Linux-aarch64) PLATFORM="linux-aarch64" ;;
    Linux-x86_64)  PLATFORM="linux-x86_64" ;;
    *) echo "Unsupported platform: $(uname -s)-$(uname -m)" >&2; exit 1 ;;
esac

# The static Linux builds carry a -compat/-perf suffix the shared ones do not.
if [[ "$VARIANT" == "liblbug-static" && "$PLATFORM" == linux-* ]]; then
    PLATFORM="${PLATFORM}-compat"
fi

ARCHIVE="${VARIANT}-${PLATFORM}.tar.gz"
URL="https://github.com/LadybugDB/ladybug/releases/download/v${VERSION}/${ARCHIVE}"
if [[ -f "${BASH_SOURCE[0]:-}" ]]; then
    TARGET="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/lib"
else
    TARGET="$PWD/lib"
fi

# SHA-256 of every archive this script is known to fetch, as published with the release
# (`gh release view v<version> -R LadybugDB/ladybug --json assets`). Keep it in this file:
# the script is also run on its own, with no other file of the repository next to it.
pinned_sha256() {
    case "$1" in
        "0.24.1/liblbug-linux-aarch64.tar.gz") echo "ba63e85ef3f90e167fc4de8e681350be335d1288514610e23cdf4f10c6638425" ;;
        "0.24.1/liblbug-linux-x86_64.tar.gz") echo "a9bf7cebb2f6e8f4c2429792dca31c425dba85e6dbe47bad4491e934b96794da" ;;
        "0.24.1/liblbug-osx-arm64.tar.gz") echo "a39d1fac1980fad480f3d562406b67ea721dd3d2db0958f24b9d7369c9827e39" ;;
        "0.24.1/liblbug-osx-x86_64.tar.gz") echo "d1fa5d829597a7dc94471cef9842beae90d641bfb74bc43eca04e0522d663993" ;;
        "0.24.1/liblbug-static-linux-aarch64-compat.tar.gz") echo "50b6cad06bad232f2e8b1ade351aa7dd8845eeacec48d322dd0807deab64b2a5" ;;
        "0.24.1/liblbug-static-linux-aarch64-perf.tar.gz") echo "3eef6a0cb11998dc2959826f582e5a8725097d6ffb2898e7ea4e07d5c4b3d6d5" ;;
        "0.24.1/liblbug-static-linux-x86_64-compat.tar.gz") echo "1fbe9f4b03b5abee5d1e7f23cd3686576beb90fb935c5d98e63702e67a3bc8fc" ;;
        "0.24.1/liblbug-static-linux-x86_64-perf.tar.gz") echo "f435475ce1a963e1db21a060603fc3029d45527600d74cf90730d314adb70839" ;;
        "0.24.1/liblbug-static-osx-arm64.tar.gz") echo "482750c84e391372bfbf39042c0dc4583476ff53b7dc1f59ea9e566aa8ef3b95" ;;
        "0.24.1/liblbug-static-osx-x86_64.tar.gz") echo "6c02cafe955c372beca5c9d97f59dbd3b3bdc4fd5d12658a15c4b36d34388ef9" ;;
        *) return 1 ;;
    esac
}

if [[ -n "${LIBLBUG_SHA256:-}" ]]; then
    EXPECTED="$LIBLBUG_SHA256"
elif ! EXPECTED="$(pinned_sha256 "${VERSION}/${ARCHIVE}")"; then
    echo "No pinned SHA-256 for ${VERSION}/${ARCHIVE}." >&2
    echo "Refusing to unpack an unverified archive; set LIBLBUG_SHA256 to the published digest." >&2
    exit 1
fi

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d' ' -f1
    else
        shasum -a 256 "$1" | cut -d' ' -f1
    fi
}

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT


echo "Fetching ${URL}"
curl -fsSL -o "${WORK}/${ARCHIVE}" "$URL"

ACTUAL="$(sha256_of "${WORK}/${ARCHIVE}")"
if [[ "$ACTUAL" != "$EXPECTED" ]]; then
    echo "SHA-256 mismatch for ${ARCHIVE}: expected ${EXPECTED}, got ${ACTUAL}." >&2
    exit 1
fi

# Reject absolute paths and `..` components before extracting anything.
while IFS= read -r entry; do
    case "$entry" in
        /* | .. | ../* | */.. | */../*)
            echo "Unsafe path in ${ARCHIVE}: ${entry}" >&2
            exit 1
            ;;
    esac
done < <(tar tzf "${WORK}/${ARCHIVE}")

mkdir "${WORK}/extract"
tar xzf "${WORK}/${ARCHIVE}" -C "${WORK}/extract"

# Symlinks may only point at a sibling file (liblbug.so -> liblbug.so.0); hard links and
# special files do not occur in these archives.
while IFS= read -r -d '' path; do
    link="$(readlink "$path")"
    case "$link" in
        /* | */* | ..)
            echo "Unsafe symlink in ${ARCHIVE}: ${path#"${WORK}/extract/"} -> ${link}" >&2
            exit 1
            ;;
    esac
done < <(find "${WORK}/extract" -type l -print0)

if [[ -n "$(find "${WORK}/extract" ! -type f ! -type l ! -type d -print -quit)" ]]; then
    echo "Unexpected special file in ${ARCHIVE}." >&2
    exit 1
fi

mkdir -p "$TARGET"
STAMP="${TARGET}/.liblbug-version"
# Look before the first removal: rm would stop half-way at a directory, and mv would move into it.
for path in "$STAMP" "$TARGET"/lbug.h* "$TARGET"/liblbug*; do
    if [[ -d "$path" ]]; then
        echo "${path} is a directory. Move it away and run again; nothing was changed." >&2
        exit 1
    fi
done

# Never leave the header of one version beside the library of another.
if [[ ! -f "$STAMP" || "$(cat "$STAMP")" != "$VERSION" ]]; then
    old=""
    for path in "$TARGET"/lbug.h* "$TARGET"/liblbug*; do
        if [[ -e "$path" || -L "$path" ]]; then
            old="${old} ${path##*/}"
        fi
    done
    if [[ -n "$old" ]]; then
        reason="it records no version"
        if [[ -f "$STAMP" ]]; then
            reason="it holds version $(cat "$STAMP")"
        fi
        echo "Removing from ${TARGET}, because ${reason}:${old}"
        rm -f -- "$TARGET"/lbug.h* "$TARGET"/liblbug*
    fi
fi

# The stamp comes back only after every file has arrived. A loop, because find -exec loses the
# exit status of mv.
rm -f -- "$STAMP"
while IFS= read -r -d '' path; do
    mv -f "$path" "$TARGET"/
done < <(find "${WORK}/extract" -mindepth 1 -maxdepth 1 -print0)
echo "$VERSION" > "$STAMP"

echo "Unpacked into ${TARGET}:"
ls -1 "$TARGET"
