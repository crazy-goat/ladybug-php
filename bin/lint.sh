#!/usr/bin/env bash
# Run all static analysis, linters and formatter checks. --fix applies fixes first.
# Needs composer dependencies, clang-format, shellcheck and hadolint (CI installs them).
# clang-tidy (checks: .clang-tidy) also needs php-config and lib/lbug.h; it is skipped with a
# message when clang-tidy is missing, except in CI.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

FIX=0
[ "${1:-}" = "--fix" ] && FIX=1
failed=()

step() {
    local name="$1"; shift
    echo "==> $name"
    "$@" || failed+=("$name")
}

if [ "$FIX" = 1 ]; then
    vendor/bin/rector process --no-progress-bar || true
    vendor/bin/php-cs-fixer fix || true  # exits non-zero when it changed files
    git ls-files -z 'ext/*.c' 'ext/*.h' | xargs -0 -r clang-format -i || true
fi

step "php-cs-fixer" vendor/bin/php-cs-fixer fix --dry-run --diff
step "phpstan" composer stan -- --no-progress  # memory limit: composer.json
step "rector" vendor/bin/rector process --dry-run --no-progress-bar
step "clang-format" bash -c "git ls-files -z 'ext/*.c' 'ext/*.h' | xargs -0 -r clang-format --dry-run --Werror"
# PHP headers are system headers here, so that only our code is reported.
tidy() {
    local includes
    includes="$(php-config --includes)" || return 1
    # shellcheck disable=SC2086  # one word per include flag
    git ls-files -z 'ext/*.c' | xargs -0 -r sh -c 'clang-tidy --quiet "$@" -- -DCOMPILE_DL_LADYBUG -Ilib '"${includes//-I/-isystem}" sh
}
if command -v clang-tidy >/dev/null || [ -n "${CI:-}" ]; then
    step "clang-tidy" tidy
else
    echo "==> clang-tidy: skipped, not installed (CI runs it)"
fi
# Every tracked shell script: by extension, plus extensionless files with a shell shebang
# (git hooks and the like).
shell_scripts() {
    local file
    while IFS= read -r -d '' file; do
        case "$file" in
            *.sh) printf '%s\0' "$file"; continue ;;
            *.*) continue ;;
        esac
        if [ -f "$file" ] && head -n 1 "$file" 2>/dev/null | grep -aqE '^#!.*[/ ](ba|da|k)?sh( |$)'; then
            printf '%s\0' "$file"
        fi
    done < <(git ls-files -z)
}
step "shellcheck" bash -c "$(declare -f shell_scripts); shell_scripts | xargs -0 -r shellcheck"
step "hadolint" bash -c "git ls-files -z '*Dockerfile*' | xargs -0 -r hadolint"

if [ "${#failed[@]}" -gt 0 ]; then
    echo "Failed: ${failed[*]}" >&2
    exit 1
fi
echo "All checks passed."
