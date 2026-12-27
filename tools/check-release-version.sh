#!/usr/bin/env bash
# Fails unless the release tag is the version the extension will report.
#
#   tools/check-release-version.sh vX.Y.Z
set -euo pipefail

tag="${1:?usage: check-release-version.sh <tag>}"
header="$(cd "$(dirname "$0")/.." && pwd)/ext/php_ladybug.h"
version="$(sed -n 's/#define PHP_LADYBUG_VERSION "\([^"]*\)".*/\1/p' "$header")"

if [ "${tag#v}" != "$version" ]; then
    echo "::error::tag ${tag} does not match PHP_LADYBUG_VERSION '${version}' in ext/php_ladybug.h"
    exit 1
fi
