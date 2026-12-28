# Contributing

## Getting a working checkout

```bash
composer install
make liblbug            # downloads liblbug for this platform into lib/
composer test           # unit + integration on whichever backend is available
```

That is enough to work on the PHP side. For the native extension:

```bash
make ext                # -> ext/modules/ladybug.so
make test-ext           # the integration suite against it
make ext-test           # the extension's own .phpt suite
```

The development process (issues, worktrees, review, release) is described in
[`docs/workflow.md`](docs/workflow.md); project commands are in [`AGENTS.md`](AGENTS.md).
Everything — code, comments, docs, commits, issues — is written in English.

## The one rule

**Anything you change in one connector, change in the other.** The FFI connector converts
values in PHP, the extension converts them in C, and the integration suite is deliberately
backend-agnostic so both are held to identical assertions:

```bash
composer test:both      # the same suite twice, once per backend
```

A change that passes on one backend and not the other is not finished. This is where the
design pays for itself, and it is also the only thing keeping `DateTimeImmutable` timezone
names and `INT128` string formatting from quietly diverging.

## Guard rails, and why they exist

These are not ceremony — each one exists because something went wrong without it.

| Check | Catches |
|---|---|
| `tests/Unit/Ffi/CdefMatchesHeaderTest` | a hand-transcribed declaration disagreeing with `lbug.h`. One wrong return type (`lbug_value_create_null`) segfaulted the process during development. |
| `tests/Unit/LibraryVersionParityTest` | the seven places that name the supported liblbug version drifting apart. |
| `make ext-asan && make test-asan` | use-after-free and buffer overflows in the extension. A close-ordering bug once surfaced as an 8 TB mmap failure in an unrelated test. Not run in CI: run it on a Mac (the `Makefile` says why Linux cannot). |
| `tests/Integration/MemoryTest` | C resources that are never released. `memory_get_usage()` cannot see those. |
| `make bench` | performance claims. The extension is about 9x faster at fetching scalars and 1.3x at writing; do not assume either. |

On a macOS workstation, `make docker-test` runs the unit suite, the integration suite on
both connectors and the `.phpt` tests on Linux, in a container that COPYs the source rather than mounting it, so it cannot leave Linux object
files in your `ext/`. Worth it before touching anything platform-shaped: the first time
liblbug misbehaved on Linux only, diagnosing it took a throwaway CI branch.

Before opening a pull request:

```bash
composer ci             # bin/lint.sh (PHP style, PHPStan level 8, Rector, clang-format,
                        # clang-tidy, shellcheck, hadolint), then the tests
```

PHPStan runs at level 8 with no baseline. The only ignores are the `ignoreErrors` entries in
`phpstan.neon`, scoped to FFI's magic access in `src/Connector/Ffi/` (the call ignore also covers
`tests/Integration/ColumnTypeTest.php`), and a few inline
`@phpstan-ignore` comments for code that is odd on purpose (the write-only `$owner`
properties, a test that passes a wrong type). Please keep it that way: if PHPStan
complains, it is usually right.

## Upgrading liblbug

The version is stated in seven places on purpose — they cannot share a constant — and
`LibraryVersionParityTest` fails if they disagree:

1. `Ladybug\Connector\LibraryVersion::VERIFIED` and `SUPPORTED_SERIES`
2. `LADYBUG_LIBLBUG_VERIFIED` and `LADYBUG_LIBLBUG_SERIES` in `ext/php_ladybug.h`
3. the default in `tools/fetch-liblbug.sh`, together with the pinned SHA-256 of every archive
   in its `pinned_sha256` table (take them from `gh release view v<version> -R LadybugDB/ladybug
   --json assets`; the script refuses an archive it has no digest for)
4. `LIBLBUG_VERSION` in `.github/workflows/ci.yml`
5. `LIBLBUG_VERSION` in `.github/workflows/release.yaml`
6. both `tools/fetch-liblbug.sh` calls in the `Dockerfile`
7. every `fetch-liblbug.sh <version>` command in `README.md`

For a new patch release inside a supported series, update all seven places (in 1 only `VERIFIED`,
in 2 only `LADYBUG_LIBLBUG_VERIFIED`). For a **new minor**,
also:

- re-download `lib/` and run `CdefMatchesHeaderTest` — it compares every function declaration
  in `Cdef` with the header, and checks that `DataType` has a case for every `LBUG_*` enum
  value there. It does not compare structs or typedefs, so check those by hand
- check `lbug_system_config` field by field against `Cdef::source()`. This struct is passed
  **by value**; a field added in the middle means every following field is read from the
  wrong offset, and nothing fails loudly
- add the new series to `SUPPORTED_SERIES` and `LADYBUG_LIBLBUG_SERIES`
- run `tests/Integration/ColumnTypeTest` — both connectors read the column types once per
  result, so every value of a column must still have that type. They also read the element
  type once per list
- run `INSTALL` and `LOAD` for `json`, `fts` and `vector` with an empty `HOME`, and read the
  upstream release notes for changed defaults, Cypher behaviour and the storage version

## Scope

Out of scope, deliberately:

- **Windows.** The FFI connector looks for `lbug_shared.dll`, but nothing has ever been run
  there and there is no `config.w32`. Not "PRs welcome" — it needs someone who can own the
  platform, including CI.
- **`AsyncConnection` and user-defined functions.** The Python client has both, but the C API
  in `lbug.h`, which this package binds, has no entry point for either. PHP also has no
  threading model that gives them a sensible shape, and a bad shape in a 1.0 API is worse
  than an absent feature.

## Reporting a bug

Please include the backend (`ext` or `ffi`), your PHP version, and the liblbug version — a
type-conversion or lifetime bug in one backend usually does not exist in the other, and
knowing which one halves the search. `ConnectorFactory::diagnostics()` and
`php --ri ladybug` cover most of it.
