# Changelog

All notable changes to this project are documented here, following
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). This package uses
[Semantic Versioning](https://semver.org/) from 1.0.0 onwards. Releases before 1.0.0 could
change the API in a minor version.

Each release also states the `liblbug` versions it supports, because that is a runtime
requirement the package refuses to run without — see
[`LibraryVersion`](src/Connector/LibraryVersion.php).

[What counts as public API](README.md#what-counts-as-public-api) says what the version numbers
promise.

## [Unreleased]

## [1.0.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

This release has the same code as 0.14.0. Only the version number and the documentation
changed.

From this release, the package follows Semantic Versioning. The public API is the classes
that [What counts as public API](README.md#what-counts-as-public-api) names, without their
members marked `@internal`. In 1.x, a change that breaks this API needs a new major version.

The promise does not cover these items:

- your own implementations of `Connector` or `Handle`
- classes and members marked `@internal`, and the `ladybug_*` functions of the extension
- exception messages
- the shape of values from an `ANY` graph

A minor release can also move to a new liblbug series, drop a PHP version after its end of
life, or need a new `ladybug.so`. To stay on one liblbug series, require `~1.N.0`. See
[What a minor release can change](README.md#what-a-minor-release-can-change).

liblbug 0.24.1 has two known bugs that give wrong data without an error. See
[Known issues of liblbug 0.24.1](README.md#known-issues-of-liblbug-0241).

## [0.14.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Added

- `Config::$enableMultiWrites`. With `false`, a second write transaction fails instead of running
  next to the first one. The default does not change. The extension ABI version stays 1. To use
  this field with the ext connector, update ext-ladybug: an older build refuses it with a
  `ConnectorException`. (#293)

### Known issues

- README lists two known issues of liblbug 0.24.1 that give wrong data without an error: a filter
  with `OR` can return wrong rows, and two connections can commit the same primary key. (#292)

## [0.13.1] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Removed

- Releases no longer have a prebuilt `macos-arm64` archive. A release has 10 archives, for
  `linux-x86_64` and `linux-aarch64`. The prebuilt macOS archives end with 0.11.0. The tags
  0.12.0 and 0.13.0 have no prebuilt archives, because no macOS runner was free. macOS stays
  supported: the FFI connector, PIE and a build from source work as before. If you used the
  prebuilt binary on macOS, build the extension with PIE or `make ext-static`. (#289)

## [0.13.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Changed

- **Breaking:** `ConnectorFactory::register()` now throws an `InvalidArgumentException` for a class
  that does not implement `Connector`. Before, it threw a `ConnectorException`. (#284)
- `copyInto()` writes a row of 64 KiB or more without one more copy of it in memory. (#285)

### Fixed

- **Breaking:** a node of an `ANY` graph now has its first label in `Node::$label`. Before, it had
  the text `Array` and PHP raised a warning. Update the extension too. (#283)

## [0.12.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Changed

- **Breaking:** `Connection::setMaxThreads()` and `Connection::setQueryTimeout()` now throw an
  `InvalidArgumentException` for a negative value. Before, they threw a `ConnectorException`, so
  code that catches it for this case must change. Direct `Connector` calls do not change. (#279)
- README now states what a 1.x minor release can change, such as the liblbug series and the PHP
  versions. It no longer says that `ARRAY` and `UNION` will get a new mapping. (#278)

### Fixed

- `copyInto()` could store wrong data without an error when the disk of the temporary directory
  was full, or a file size limit was reached. The write of the temporary file was cut, and
  `COPY FROM` read the cut last row. A number or a date could load as another value, or a field as
  `NULL`. All versions from 0.3.0 to 0.11.0 are affected. Check rows that you copied while the
  disk was full. Now `copyInto()` throws an `InvalidArgumentException` and copies no row. It
  writes the file in blocks, so it is also faster. (#272)

## [0.11.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Changed

- **Breaking:** `copyInto()` now throws a `TypeException` for a `Stringable` subclass of
  `DateInterval`, such as `CarbonInterval`, also as a FROM or TO key. Before, it copied the
  string of the object. For a `STRING` column, pass `(string) $interval`. (#267)

### Fixed

- A database path through a directory without search permission throws an
  `InvalidArgumentException`. Before, liblbug stopped the process. (#265)
- PHP warnings of the library no longer reach the handler of `set_error_handler()`. With
  `open_basedir` set and a handler that throws, `new Database()`, `LibraryLocator::find()` and
  `ConnectorFactory::diagnostics()` threw an `ErrorException`. (#266)
- A direct call of `ladybug_database_open()` now throws a `Ladybug\Ext\Exception` for a negative
  `bufferPoolSize`, `maxThreads`, `maxDbSize` or `checkpointThreshold`. Before, a negative
  `bufferPoolSize` or `maxThreads` stopped the PHP process. This also applies to a float of -1.0 or
  less, such as `-INF`, and to a value that PHP converts to a negative integer, such as `'-1'`.
  The library classes do not change. (#118)
- The `ladybug-ext` mirror has a `.gitignore`, so a build in a clone of it leaves
  `git status` clean. (#109)

## [0.10.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Added

- `copyInto()` takes `from:` and `to:`, so it can load a relationship table that has several
  `FROM`/`TO` pairs. (#221)
- A `DateInterval` can be a query parameter. It binds an `INTERVAL`, so a value that was read
  writes back unchanged. (#222)

### Changed

- **Breaking:** `Database`, `Connection`, `PreparedStatement` and `QueryResult` cannot be cloned.
  `clone` throws an `Error`. Before, the clone shared the native handle and closed it for the
  original. (#256)
- **Breaking:** `query()` and `run()` now throw a `QueryException` when a later statement of a
  multi-statement text fails, also outside `transaction()`. Before, they returned without an
  error outside `transaction()`, except for a syntax error. A syntax error stops the whole text
  before any statement runs. After other errors, the earlier statements stay applied outside a
  transaction. A second `nextResultSet()` call on one result now throws a `QueryException`.
  Before, it returned the set after the next one. (#257)
- **Breaking:** `Config::with()` now throws an `InvalidArgumentException` for a value of the wrong
  type, with the `TypeError` as the previous exception. Before, the `TypeError` came through, and
  `catch (LadybugException)` did not catch it. Code that catches `TypeError` from `with()` must
  change. The constructor still throws a `TypeError`. (#86)
- **Breaking:** the two connectors now throw the same exception classes. The FFI connector throws
  a `ConnectorException`, not a `TypeException`, when it cannot convert a timestamp or a path or
  cannot allocate memory. For direct `Connector` calls, a second `closeDatabase()` of one handle
  now does nothing on FFI, and `execute()` with parameters on a closed connection or database
  throws a `ConnectorException`, not a `ConnectionException`. On the extension, a result or a
  statement that is closed after its connection or its database now counts as closed: a later use
  throws a `ConnectorException`, not a `ConnectionException`. (#87)
- `copyInto()` keeps the calendar day of the zone of the value for a `DATE` FROM or TO key, as
  for a `DATE` column. Before, such a key was converted to UTC. (#221)
- The Composer package and the source archives no longer contain the Docker files, the
  benchmarks, the PHPStan stubs, `CONTRIBUTING.md`, `.clang-tidy`, `ext/.gitignore` and the
  development scripts in `tools/`. The `Makefile` and `tools/fetch-liblbug.sh` stay. (#89)

### Fixed

- `new Database()` now throws an `InvalidArgumentException` for a path with a symbolic link loop,
  with more than 32 symbolic links on macOS or 40 on Linux, or with a link target that has a name
  above 255. Before, such a path stopped the PHP process. (#259)
- `new Database()` now throws an `IncompatibleLibraryException` when the version of liblbug is
  why no connector works. Before, it threw a plain `ConnectorException`. (#258)
- The extension no longer has undefined behaviour in C when it reads the INT128 minimum. The
  returned string does not change. (#102)
- `make ext-clean` removes all generated files also when `distclean` fails. (#92)
- `make test-asan` says that the extension is not built when there is no `.so` file. Before, it
  said that the file is not instrumented. (#93)

## [0.9.0] - 2026-12-28

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Changed

- The `@throws` tags of the public API now list the exceptions that each method throws. Static
  analysis can therefore report other `catch` blocks as dead, or stop reporting them. (#67)
- **Breaking:** `Config` now throws an `InvalidArgumentException` for a `bufferPoolSize` above
  8796093022208 (8 TiB) and for `maxThreads` above 4096. Before, a huge `bufferPoolSize` stopped
  the PHP process, and a huge `maxThreads` stopped it on macOS or blocked it on Linux. (#205)
- **Breaking:** `new Database()` now throws an `InvalidArgumentException` for a path that is too
  long: a file name above 240, a directory name above 255 (UTF-16 units on macOS, bytes on
  Linux), or a full path above 1008 bytes on macOS and 4080 on Linux. A read-only open has lower
  limits: a file name of 232, and a full path of 1000 and 4072 bytes. The check uses the path
  after `~`, the working directory, `.` and `..` are applied. A relative path is also refused
  when the working directory cannot be read. Before, such a path could stop the PHP process; a
  too long name in a missing directory gave a `DatabaseException`. (#205)
- **Breaking:** a `DateTimeInterface` parameter and a `DateTimeInterface` value in `copyInto()`
  are converted to UTC before they are written. Before, the zone was dropped and the local time
  was stored as UTC. A `DATE` column in `copyInto()` keeps the calendar day of the zone of the
  value. The FROM and TO keys are converted also when the key is a `DATE`: a midnight date of
  another zone, which worked as such a key before, is now refused or selects another day. Pass
  midnight in UTC. A `format()` method of a date subclass is no longer called. Values in UTC are
  stored as before. Data that older versions stored from other zones does not change: rewrite it
  once, as "Time zones" in the README shows. (#69)
- **Breaking:** a query error inside `transaction()` now fails the whole transaction, also when
  the callback catches it. Later queries and statement executions on that connection throw a
  `QueryException`, and `transaction()` rolls back and throws, with the query error as the
  previous exception. Before, liblbug could already have rolled back, so later writes were
  committed one by one and a part of the work stayed in the database. This includes a parameter
  that the library refuses with a `QueryException`, such as an array: before, a caught one still
  committed. Inside `transaction()`, `query()` and `run()` now also throw the error of a later
  statement of a `;` chain. A manual `BEGIN TRANSACTION` is not covered. (#224)
- **Breaking:** on Linux and other systems except macOS, `--enable-ladybug-static` now stops
  `./configure` with an error when the linker refuses `ext/ladybug.map`. Before, it built an
  extension that re-exported the C++ runtime and could crash PHP. (#74)
- **Breaking:** `(string) $result` shows all rows, not only the remaining ones, and no longer
  consumes them: the cursor stays where it was. (#68)

### Fixed

- On a thread safe (ZTS) PHP, a relative database path now starts at the working directory that
  `chdir()` set. Before, it started at the directory of the process. A working directory that is
  gone is refused there, as on NTS. Paths inside Cypher, for example in `COPY ... FROM`, still
  start at the directory of the process. (#219)
- `copyInto()` works for a table or column name that is a reserved word, such as `Order`, and for
  a name with a space, a dash, non-ASCII letters or a leading digit. It refuses a name that is
  empty, is not UTF-8, or has a backtick, quote, backslash or control character. Before, it also
  accepted `"Person\n"`. A table that does not exist, under a name that was refused before, such
  as `Bulk table` or `1Bulk`, now gives `QueryException`, not `InvalidArgumentException`. (#201)
- `copyInto()` works when the path of the temporary directory has an apostrophe or a backslash.
  (#201)
- A liblbug error from `copyInto()` shows `<copyInto rows>` in place of the path of the temporary
  file. (#201)
- The `parameters` of the `QueryException` that `query()` and `run()` throw in a failed
  transaction do not change when the caller later writes to a referenced variable. (#201)
- A `Database` no longer keeps an entry for every connection it has ever made, so memory does not
  grow in a long-running process that calls `connect()` often. (#75)
- The FFI connector no longer stops PHP with a segmentation fault when the result of `BEGIN
  TRANSACTION`, or of a write statement without `RETURN`, is released after its database was
  closed. A connection or database that closes now frees its live results and statements first,
  as the extension does. A close from a signal handler or a destructor that runs during a query
  or a fetch now waits until that call ends. A later result of a multi-statement query stays
  readable after the first one closes. This removes the known issue of 0.8.0. (#207)
- A nested `transaction()` on one connection now throws `Nested transaction() calls are not
  supported on one connection.` before any `BEGIN`, and does not fail the outer transaction.
  After a failed query in the outer transaction, a nested call throws `This transaction failed.`
  instead. Before, the caller saw liblbug's `BEGIN` error and the outer work was lost. When
  `COMMIT` fails, `transaction()` now tries `ROLLBACK` and rethrows the `COMMIT` error. (#71)
- The extension binds a parameter value that is a PHP reference, for example after a
  `foreach` by reference. It refused such a value before. Its error for an unsupported value
  now names a resource the way the FFI connector does. (#198)
- A prepared statement does not change a referenced variable any more: a `Stringable` object
  in such a variable stays an object. This applied to both connectors. (#198)
- The `parameters` of a result and of a `QueryException` hold the values that were sent. A
  later write to a referenced variable does not change them any more. (#198)
- The extension frees the version string that liblbug allocates. It leaked a small block on
  each `ladybug_version()` and `phpinfo()` call, and once at load. (#223)
- `count()` on a result throws `QueryException` when the row count does not fit in a PHP `int`.
  It no longer reports such a result as empty. (#81)
- `fetchColumn()` and `fetchAllKeyedBy()` accept the `#2`, `#3` names that `fetchRow()` gives to
  duplicate columns. The "No column named" error lists these names. (#220)
- `tools/fetch-liblbug.sh` accepts `--static` in any position, so `--static` alone no longer
  downloads version "--static". It prints its usage for any other argument. When `lib/` holds
  another version, or does not record its version, the script removes the old `lbug.h*` and
  `liblbug*` files before it unpacks, and it prints their names. It stops without a change when
  one of these names is a directory. It stops with an error when it cannot move a file into
  `lib/`. (#82)

## [0.8.0] - 2026-12-27

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Known issues

- On the FFI connector, PHP can stop with a segmentation fault when the result of `BEGIN
  TRANSACTION`, or of a write statement without `RETURN`, is released after its database was
  closed. Close or unset such a result before `Database::close()`. The extension does not have
  this problem any more. (#207)

### Security

- On macOS, the FFI connector also skips the bare library name when PHP cannot look into the
  current directory, for example because `open_basedir` does not include it. (#189)
- Both connectors refuse a NUL byte that liblbug would have cut off without an error. A bound
  string or `Stringable` value throws `TypeException`; query text, a parameter name and a database
  path throw `InvalidArgumentException`. Strings that are read back are still cut at the first NUL;
  the README says so. (#62)
- The README says that a database file is trusted input. Do not open a file from an untrusted
  source. (#63)

### Added

- `ConnectorFactory::diagnostics()` accepts an optional `Config` and reports on its
  `libraryPath`. (#189)
- A release also carries prebuilt extension binaries for PHP 8.6 on `linux-x86_64`,
  `linux-aarch64` and `macos-arm64`, so it has 15 archives and `SHA256SUMS`. The binaries are for
  NTS PHP; the official `php:8.6-cli` image is ZTS and cannot load them. (#187)

### Changed

- The extension reads a `MAP` with integer or string keys faster. Measured on PHP 8.4 (macOS,
  arm64): about 25 to 30% less time for maps of 10 entries, 10 to 15% less for 1 or 2 entries, and
  33% (integer keys) to 60% (string keys) less for 100000 entries. A map with `DOUBLE` keys takes
  the same time as before, within about 4%. (#61)
- A non-empty `Config::$libraryPath` now selects the FFI connector, also when the extension is
  loaded or a registered custom connector has a higher priority. Before, they ignored the path.
  If the path does not work, nothing else is tried.
  A path together with `connector: 'ext'` or `LADYBUG_CONNECTOR=ext` is now a
  `ConnectorException`. Remove the path if you want the extension. (#189)
- In a selection failure message, a backend that was tried and failed now shows `[skip]` with its
  error. (#189)
- `copyInto()` stores an empty string (or an empty `Stringable`) in a `STRING` column. For a
  column of another type it still throws `TypeException`, now with the row and column, because
  liblbug would store `NULL`. (#170)
- The error messages for an unsupported value in `copyInto()` and in a bound parameter now name
  `Stringable`. (#50)
- The README, the `./configure --help` text and the `ladybug-ext` package description now give
  all default liblbug search directories. (#47)
- The FFI connector builds the error message of a failed value getter only when the getter fails.
  Reading rows is faster, most for lists and other composite values. (#59)
- The extension connector does not validate the result handle again for each row. Reading integer
  rows one at a time with `fetchRow()` took about 40 to 47 % less time in our measurement. (#60)
- `copyInto()` with `columns: []` now means the same as no `columns:`, so keyed rows are stored
  by name. Before, they were stored by position, whatever the keys said. (#54)

### Fixed

- On Linux, the FFI connector now refuses, with a `ConnectorException`, a second and different
  liblbug file next to one that it sees as loaded, for example the one of a dynamically linked
  extension. This holds for a path from `libraryPath`, `LADYBUG_LIBRARY` or the default search.
  Before, such a process could segfault, for example on a query or on `INSTALL`. (#189)
- `copyInto()` checks the shape of every row against the first one, also with `columns:`. A
  batch that mixed keyed and positional rows could store values in the wrong columns; it now
  throws `InvalidArgumentException` with the row number, as does a positional row with another
  number of values. (#54)
- `copyInto()` reads the table's columns once per call and refuses, before `COPY`, an unknown
  column, a name in another letter case (liblbug stored `NULL`), a row width that does not fit
  the table (liblbug ignored one extra empty value) and a row that is a single `null` or a row
  with no value (liblbug skipped it). Unknown names and wrong widths now throw `InvalidArgumentException`. (#54)
- Publishing the `ladybug-ext` mirror now pushes `main` and the tag atomically, can be run again,
  never moves a published tag, and leaves `main` alone for a release older than the newest. (#55)
- Both connectors no longer lose one microsecond on some `INTERVAL` fractions. Before, for example,
  249 microseconds gave a `DateInterval` with 248. (#188)
- Keyed rows keep all values when the `#N` suffix of a duplicate column name is also a real
  column name. `a, a, a#2` now gives the keys `a`, `a#3`, `a#2`. (#155)
- `fetchAllKeyedBy()` reports a NULL key value as a value that is not usable as an array key,
  not as an out-of-range column. (#51)
- `FfiConnector::ffiIsUsable()` and `isAvailable()` now return false in a web SAPI where
  `ffi.enable=preload` forbids FFI because `opcache.preload` does not contain this library. Before,
  any non-empty `opcache.preload` made them return true, and opening the database then failed. (#154)
- The extension no longer crashes when a raw `ladybug_*` handle is closed or freed before the
  handles made from it, or when a callback closes a handle during `ladybug_execute()` or
  `ladybug_result_fetch()`. Closing a database or a connection now destroys its results and
  statements first, so `ladybug_database_close()` also rolls back an open transaction and frees
  the memory of live results. A result from `ladybug_result_next_set()` stays readable after the
  earlier results are closed. (#179)
- A raw `ladybug_execute()` no longer runs the query when `__toString()` of a parameter throws or
  calls `exit()`. Before, it bound an empty string, so a write stored wrong data. The
  `PreparedStatement` class was not affected. (#179)
- The native extension now throws `ConnectorException` when liblbug cannot read the label of a node
  or a relationship, as the FFI connector does. Before, it returned an empty label. (#52)
- The message of a failed database open now ends with ` Reason: ` and the error from liblbug, on
  both connectors. (#53)
- The FFI connector now words the error for a handle whose connection or database was closed as the
  native extension does, and names the one that was closed, for example
  `... is unusable: its connection was closed.` (#44)

## [0.7.0] - 2026-12-27

Supports liblbug 0.24.x. liblbug 0.19.x is refused.

### Security

- On macOS, the FFI connector no longer loads liblbug by its bare name when the current
  directory has a file of that name. Before, if no liblbug was in `lib/` or a system directory, a
  `liblbug.dylib` in the current directory was loaded. An explicit `Config::$libraryPath` or
  `LADYBUG_LIBRARY` works as before; the README now describes what you must trust. (#43)

### Changed

- **Upgrade liblbug to 0.24.1.** Download it with `tools/fetch-liblbug.sh` and rebuild the
  extension. (#157)
- **The database file format changed.** Opening a 0.19 database in read-write mode upgrades the
  file, also when you run no write query. liblbug 0.19 cannot open it after that. A read-only
  open (`Config::readOnly()`) does not change the file. Make a copy before you upgrade. (#157)
- liblbug now allows more than one write transaction at a time by default
  (`enable_multi_writes`). (#157)
- Cypher results that differ from 0.19.1 (#157):
  - `1 IN [2, NULL]` and `any(x IN [NULL, 2] WHERE x = 1)` return `null`, not `false`.
  - `collect()` over no rows returns `[]`, not `null`.
  - `CASE` returns the common type of all its branches: `CASE WHEN true THEN 1 ELSE 2.5 END`
    returns the float `1.0`.
  - `CASE NULL WHEN NULL` does not match.
  - `COPY FROM` reads a quoted `""` as an empty string, not `NULL`. `copyInto()` still refuses
    an empty string.
- The extension reads the type of a column once per result, and the element type once per list,
  and not for each value, as the FFI connector does. Reading simple values such as integers,
  doubles, booleans and lists of integers is about 30 to 45 % faster. The returned values do not
  change. (#37)
- The extension builds the `DateInterval` of an `INTERVAL` value without parsing a string. Reading
  intervals is about twice as fast. The returned objects do not change. (#40)
- The extension no longer formats and parses a date string for each `DATE` and `TIMESTAMP*`
  value. Reading such values is about four times faster. (#38)
- The FFI connector reads `DATE` values and timestamps without a fraction of a second faster, and
  allocates fewer temporary objects for `DATE` and `TIMESTAMP*` values. The returned values do not
  change. (#39)

### Fixed

- The extension builds on PHP 8.6, which removed the `XtOffsetOf` macro. CI now tests PHP 8.6.
  The releases have no prebuilt binary for PHP 8.6 yet. (#153)
- `INSTALL` of the `json`, `fts` and `vector` extensions works again. liblbug 0.24.1 downloads
  the 0.24.0 extensions. (#157)
- The `ladybug-ext` README no longer pipes `fetch-liblbug.sh` from the `main` branch into `bash`.
  It downloads the script of the release tag, so that you can read it before you run it. The
  manual liblbug install in `README.md` now verifies the archive, and the prebuilt binary example
  names the current release. (#41)
- The release check of the static build runs `LOAD` again, and each result that it cannot
  verify creates a CI warning. (#157)
- With `session.auto_start=1`, reading a `NODE`, `REL` or path value while the session was
  unserialized could use a class of the previous request, and fail. The extension now forgets
  what it cached at the very end of each request. (#38)
- The extension now returns the same `DateTimeImmutable` as the FFI connector for dates after
  the year 9999. It threw from the year 10000, and it silently returned a date in the year 2000
  for years such as 290000 or 294000. Closes #105.
- The FFI connector no longer leaks native memory when a result or a prepared statement is
  closed after its connection or database: it now frees the liblbug object, as the extension
  does. (#27)
- The results of a `queryMultiple()` or `nextResultSet()` chain are now all released, in any
  close order and also when they are only dropped. Before, the FFI connector leaked the whole
  chain unless it was closed from the last result to the first. (#27)
- `Connection::copyInto()` no longer changes or drops string values without an error. A tab-only
  string, a byte order mark or two single quotes could be stored as something else, and a `|`, `;`
  or tab could be taken for the delimiter, which split the value or lost the row. Text is now
  always quoted in the copy file, and `COPY FROM` gets a fixed CSV dialect instead of guessing
  one. A string with a NUL byte cannot be carried and now raises a `TypeException`. The same
  applies to `Stringable` values. (#152)
- A release with a failed or cancelled build now has a failed publish job instead of a skipped
  one. Nothing is published until all twelve prebuilt binaries exist. (#30)
- The release fails when the tag is not the `PHP_LADYBUG_VERSION` of the extension. (#31)
- Release binaries are published only after a successful CI run on `main` for the tagged
  commit. (#32)
- A re-run of the release never replaces a file of a published release, and `SHA256SUMS` always
  describes the attached binaries. (#33)
- A `Config::$libraryPath` or `LADYBUG_LIBRARY` that does not exist is now an error on the FFI
  connector, instead of silently loading another liblbug. `FfiConnector::isAvailable()` and
  `ConnectorFactory::diagnostics()` no longer report FFI as ready when no liblbug file is
  found and the loader cannot open the bare library name. (#26)
- A negative value for `Connection::setMaxThreads()` or `setQueryTimeout()` now raises a
  `ConnectorException` on both connectors. The FFI connector passed it to liblbug as a huge
  unsigned number and accepted it. A negative `bufferPoolSize`, `maxThreads`, `maxDbSize` or
  `checkpointThreshold` in `Config` now raises an `InvalidArgumentException`; both connectors
  wrapped it the same way. `checkpointThreshold: -1` was accepted before; use
  `autoCheckpoint: false` instead. (#25)
- The FFI connector no longer needs `ext-bcmath` to read `INT128`. Without it, every negative
  value (even `-1`) and every value of 2^64 or more threw `TypeException`, while the extension
  returned the number. Both connectors now return the same numeric string with no bcmath, and
  the package no longer suggests the extension. (#29)
- `make mirror-ext PUSH=vX.Y.Z` now stops if `HEAD` is not the commit of tag `vX.Y.Z`. Before, it
  could publish later changes to `ladybug-ext` under the tag of an old release. (#34)
- `Connection::copyInto()` no longer silently stores `NULL` for a `Stringable` that returns an
  empty string. Such a value was written as a raw field of its own, so it missed the guard that
  refuses an empty string, and the row
  landed with `NULL` on both connectors. Text now reaches the copy file through a single encoder,
  whatever the caller passed, so the guard has no way around it. Non-empty `Stringable`s are
  written exactly as before. Closes #28.
- The README and CONTRIBUTING now agree that `AsyncConnection`, user-defined functions and
  Windows are out of scope, and CONTRIBUTING no longer says that liblbug exposes the first two.
  (#36)

## [0.6.0] - 2026-12-27

Supports liblbug 0.19.x. Fixes from the full code review after 0.5.0: handles, parameters and
the statement cache behave the same on both connectors, and the FFI connector reads rows faster.

### Known issues

- As of 2026-12-27 the upstream server has no `json`, `fts` or `vector` extensions for liblbug
  0.19.x, so `INSTALL` fails with HTTP 404. `LOAD` still works for extensions already downloaded
  to `~/.lbdb/extension/`. A later release will move to a newer liblbug. (#8)

### Added

- `PreparedStatement::isClosed()`, like `Connection::isClosed()` and `Database::isClosed()`. (#5)
- `bin/lint.sh`, the single entry point for every static check: php-cs-fixer, PHPStan, Rector,
  clang-format on `ext/*.c` and `ext/*.h`, shellcheck on all tracked shell scripts and hadolint
  on the Dockerfile. `--fix` applies the fixers first. `composer lint`, `composer lint:fix` and
  `make lint` call it, and `composer ci` now starts with it. Closes #124.
- `.clang-format` for the C extension. The extension sources were reformatted to match it; no
  code changed.
- The shared development process: `docs/workflow.md`, `docs/release-workflow.md`, `AGENTS.md`
  and the `bin/pick-issue.sh`, `bin/worktree*.sh` scripts, plus Dependabot, a pull request
  template and issue forms with the standard labels.

### Changed

- `QueryResult::fetchRow()` builds the list of unique column names once per result, not once
  per row. (#19)
- CI runs on Linux only. macOS arm64 still has prebuilt binaries, but it is tested by hand before
  a release, and so is the AddressSanitizer run. (#150)
- The FFI connector reads each column's type once per result, and a list's element type once per
  list, instead of asking liblbug again for every value. Returned values are unchanged. (#14)
- The FFI connector reuses its value handles and out parameters instead of allocating new ones
  for every value, which makes fetching faster. Returned values are unchanged. (#15)
- CI: the `lint` job installs pinned tools and runs only `bin/lint.sh`; heavy jobs run only for
  code changes; an aggregate `ci-ok` check is the one to require. CI no longer runs on tag
  pushes.
- The release workflow is `release.yaml`: it takes the notes from the `CHANGELOG.md` section of
  the tag, creates the GitHub Release with `gh release create --verify-tag` and attaches the
  extension binaries and checksums.

### Fixed

- When `LADYBUG_ALLOW_ANY_LIBRARY` lets an unsupported liblbug through, the warning on both
  connectors now says that the override is in effect, and no longer tells you to set it. (#21)
- `tools/verify-static-so.sh`, which gates the release binaries, now fails when `INSTALL`,
  `LOAD` or the JSON round-trip fails. It used to report "no verdict" for every failure that was
  not a signal. Only an unreachable extension server, or the upstream 404 for 0.19 extensions,
  is still no verdict, and the summary names what did not run. (#8)
- The README no longer says that `ffi.enable=preload` counts as off for CLI scripts. It is enough
  for the CLI; ordinary scripts under a web SAPI need `ffi.enable=1`. (#10)
- The extension accepts integer parameter keys like the FFI connector, so `$0` and `$1` can be
  bound. It used to throw a `QueryException`. (#4)
- `make mirror-ext PUSH=vX.Y.Z` refuses to publish when the working tree has untracked files,
  not only modified or staged ones, and lists what is in the way. Only the `.phpt` files of
  `ext/tests/` go into the mirror, so ignored test output is no longer published. (#6)
- Using a result or statement handle after its connection was closed throws `ConnectionException`
  on both connectors. The FFI connector threw `ConnectorException`. (#2)
- `bin/lint.sh` works with Rector 2.9 again, which removed `SetList::EARLY_RETURN`; the
  development requirement is now `rector/rector: ^2.9.5`. The early-return rules still in Rector
  run as part of `SetList::CODE_QUALITY`. (#143)
- A `QueryException` from a failed prepared-statement execution (and so from `Connection::query()`
  with parameters) or from a later statement of `queryMultiple()` now carries the Cypher text, on both connectors. It was `null`. (#134)
- `tools/fetch-liblbug.sh` verifies the archive against a pinned SHA-256 before unpacking it, and
  unpacks into a scratch directory, rejecting absolute or `..` paths and symlinks that leave the
  directory. A version without a pinned digest is refused unless `LIBLBUG_SHA256` is set. (#20)
- When read from stdin, `tools/fetch-liblbug.sh` now unpacks into the current directory's `lib/`,
  as expected by the generated mirror README's static-install command. (#9)
- Rector's `instanceof` rule failed on `QueryResult::close()`, which kept the `quality` CI step
  red.
- A reused prepared statement no longer keeps parameters bound by an earlier execution. Because
  `Connection::query()` caches statements by Cypher text, `query('RETURN $a + $b', ['a' => 10])`
  after an earlier call with `b` silently returned a result computed with the old `b`. Now every
  execution sees only the parameters it was given: an omitted parameter fails with liblbug's
  `Parameter b not found.`, exactly as on a freshly prepared statement. Closes #3.
- The statement cache no longer serves dead statements. A statement closed with
  `PreparedStatement::close()` was returned again by every later `prepare()` or `query()` with
  the same Cypher text, which failed with `This prepared statement is closed.`; now it is prepared
  again. And the 65th cached statement closed the oldest one on eviction, even when the caller
  still held it or was streaming its result; now an evicted statement stays open until nothing
  refers to it or the connection closes. Closes #5.

## [0.5.0] - 2026-08-17

Supports liblbug 0.19.x. The API freeze ahead of 1.0.0: what this package promises to keep is
now written down, and enforced by a test rather than by good intentions.

### Added

- [`tests/Unit/ApiSurfaceTest`](tests/Unit/ApiSurfaceTest.php). Every class under `src/` has to be
  listed there as public or internal, and a new one fails the suite until someone chooses. With
  SemVer in force from 1.0.0, a class nobody classified is a class that went public by accident
  and cannot be taken back. The same test asserts that everything except the exception classes is
  `final`, and that no internal class is missing its `@internal`.
- A **What counts as public API** section in the README, naming both lists and the details
  that are easy to get wrong: the `Connector` caveat below, the non-final exceptions, the data
  inside `QueryException`, and `DataType`'s backing integers being liblbug's ABI.
- A **compatibility matrix** — which liblbug series each release accepts, and why a liblbug minor
  release requires a release here — and a **platform table** stating that Windows is unsupported
  rather than merely untested.
- `tests/Unit/ConfigTest` for `Config`, which had no unit coverage of its own.

### Changed

- `Config::with()` validates argument names. A typo used to reach `new self(...)` and raise a bare
  `\Error` ("Unknown named parameter"), which no `catch (LadybugException)` would ever see; a
  positional argument raised a different, more confusing `\Error` about overwriting an argument.
  Both are now `InvalidArgumentException`, and the message lists the fields that do exist. The
  signature has to stay `mixed ...$overrides` for named arguments to work, so PHPStan cannot see
  these mistakes — the check is written by hand for that reason.
- **Implementing `Connector` or `Handle` is explicitly outside the version guarantee**, while
  calling them stays inside it. The interface is one method per liblbug C call and liblbug is
  pre-1.0, so methods will be added in minor releases as the C API grows. Freezing it at our 1.0
  would have meant a 2.0.0 for the first new C call worth exposing. Said in the interface
  docblock and the README, not only here.
- `Cdef`, `ValueReader`, `ExtHandle` and `FfiHandle` are marked `@internal`. `ExtHandle` and
  `FfiHandle` already carried the annotation on individual methods but not on the class.
- Documented why the exception classes are deliberately not `final`, and that
  `QueryException::$parameters` carries the bound values — `__toString()` never prints them, but
  anything that serialises the exception will.

### Fixed

- `build/` is ignored, and the 15 generated files that 0.4.0 committed there are untracked. The
  assembled PIE mirror and the `docker-repro-install` script had been swept into the repository,
  which deadlocked the next release: `tools/build-ext-mirror.sh` refuses to publish from a dirty
  working tree, and its own output was what made the tree dirty. Found by running the 0.5.0
  release, not by reading the script.

## [0.4.0] - 2026-08-17

Supports liblbug 0.19.x. Distribution: the package is on Packagist, the extension ships as a
prebuilt binary for every supported runtime, and `pie install` works.

### Added

- **Prebuilt extension binaries.** Every release now carries `ladybug.so` for PHP 8.2, 8.3, 8.4
  and 8.5 on `linux-x86_64`, `linux-aarch64` and `macos-arm64`, plus `SHA256SUMS`. Compiling the
  extension needs phpize, a C toolchain and an 80 MB liblbug archive; none of that belongs on a
  host that just wants a graph client.
- Each binary links liblbug statically, which is a correctness requirement rather than a
  packaging preference — it is the only linkage immune to the `INSTALL` crash fixed in 0.3.1 —
  and needs no liblbug on the target machine at all. A clean-room step in the release workflow
  moves `lib/` out of the way and queries through the extension to prove it.
- [`ext/ladybug.map`](ext/ladybug.map), a linker version script for the static build. Linking
  the archive re-exported 281 `std::` symbols and 23 `STB_GNU_UNIQUE` locale facet ids, which
  would have made this extension the first half of the very crash it avoids. Hiding everything
  was not the answer either: LadybugDB's downloaded extensions resolve 91 `lbug::` symbols from
  us, and `LOAD json` failed with an undefined symbol until the split was drawn by owner instead
  of by language.
- [`tools/verify-static-so.sh`](tools/verify-static-so.sh): the acceptance checks a distributed
  binary has to pass — no liblbug dependency, no stray libstdc++ exports, liblbug's own symbols
  still visible, and `INSTALL`/`LOAD` working with `intl` loaded. Run by the release workflow on
  every artefact, and by `make docker-static` locally.
- `make docker-static` and a `DOCKER_PLATFORM` variable on the Docker targets, so the same checks
  run on emulated x86_64 from an arm64 workstation.
- **A PIE package**, [`crazy-goat/ladybug-ext`](https://packagist.org/packages/crazy-goat/ladybug-ext),
  verified with `pie build` end to end. PIE requires an extension's Composer name to
  differ from any regular package's, "even if they have different `type` fields", and Packagist
  reads a `composer.json` only at a repository root — so the extension cannot be a PIE package
  from inside this repository however its files are arranged. It gets a generated mirror instead:
  [`tools/build-ext-mirror.sh`](tools/build-ext-mirror.sh) assembles `ext/` into a standalone
  package and overwrites the mirror with one commit per release, so `ext/` here stays the only
  place the C sources are edited.

### Changed

- **On Packagist**, so `composer require crazy-goat/ladybug-php` works without a `repositories`
  entry. The README's install section is rewritten around the four ways to get a working
  backend — FFI, a prebuilt binary, PIE, or a source build — with what each one costs.
- `PHP_ARG_ENABLE([ladybug])` now defaults to yes. PIE runs `./configure` with no arguments at
  all unless the installer names a declared option, and with the previous default of `no` that
  configured a build of nothing and succeeded — `pie install` would have reported success and
  installed no extension. Found by building the mirror the way PIE does rather than by reading
  the manifest and hoping.
- The extension reports its own version again: `PHP_LADYBUG_VERSION` had been `0.1.0` since the
  first commit, through three releases. It never mattered while the only way to get the
  extension was to build it yourself; it does now that binaries are handed out and a bug report
  starts with `phpversion('ladybug')`. A unit test keeps it from falling behind the changelog.
- `make docker-repro-install` prints three rows instead of two. With 0.3.1's fix in place the old
  two-row output was 0 and 0, which read as "there is no bug" — the crash only appears with
  `LADYBUG_NO_PRELOAD=1`. Both the crash and the fix are now visible in one run, on arm64 and on
  emulated x86_64.
- The upstream suggestion in the README is narrower and now correct: `-Wl,--exclude-libs,ALL`
  stops the symbol leak and breaks `LOAD json` with it.

## [0.3.1] - 2026-08-17

Supports liblbug 0.19.x. Recommended for anyone running on Linux: without this, `INSTALL`
crashes the process whenever a PHP extension linking libstdc++ (`intl` alone) is loaded.

### Fixed

- The FFI connector no longer crashes on `INSTALL` in a process that has libstdc++ loaded. It
  now `dlopen`s liblbug itself, with plain `RTLD_LAZY`, before `ext/ffi` can bind it with
  `RTLD_DEEPBIND`; an already-loaded object keeps its original binding. Linux only, only when a
  libstdc++ is already mapped, and `LADYBUG_NO_PRELOAD=1` opts out. In a container with `intl`:
  139 before, 0 after.

  The native extension cannot fix this from inside — liblbug is a link-time dependency, so PHP's
  flags apply before any of our code runs — but `--enable-ladybug-static` avoids it, because
  `liblbug.a` carries no libstdc++ of its own. That is now the documented linkage for
  distributing the extension on Linux. One consequence worth knowing: loading a dynamically
  linked `ladybug.so` re-exposes the FFI connector, since liblbug is bound before its fix can
  run.

### Changed

- The `INSTALL` crash is diagnosed. liblbug 0.19.1's prebuilt Linux `.so` exports its
  statically linked libstdc++, including 130 `STB_GNU_UNIQUE` locale facet symbols. glibc binds
  those process-wide regardless of `RTLD_DEEPBIND`, which Zend's `DL_LOAD` uses for every
  extension and for `ext/ffi`'s `dlopen` — so with a system libstdc++ also loaded (`intl` is
  enough) liblbug's locale registry is split across two runtimes, and `INSTALL` dies compiling a
  `std::regex` inside `std::codecvt`.

  `tools/repro-install-crash-dlopen.c` demonstrates it in C with no PHP: DEEPBIND on liblbug
  plus a libstdc++ loaded first gives 139, dropping either gives 0. `maxThreads: 1` does not
  help. The upstream fix is `-Wl,--exclude-libs,ALL` and `-fno-gnu-unique` on the Linux release
  — the macOS dylib already exports none of these symbols.

  Three earlier descriptions of this were wrong and are corrected: it is not Linux as such, not
  GitHub's runners as such, and the first `nm` measurement that suggested no exported `std::`
  symbols was searching demangled text against mangled output.
- The Linux test image installs PHPUnit as a phar and nothing else. Pulling the full dev set
  fetched some fifty packages from codeload, which answers HTTP 429 often enough to break the
  build for no reason.

## [0.3.0] - 2026-08-17

Supports liblbug 0.19.x. Types and data: every LadybugDB type this client can read now has a
PHP shape, and there is a bulk path that does not plan a query per row.

### Added

- `Connection::copyInto()`: bulk loading through liblbug's `COPY FROM`, spooling rows to a
  temporary CSV. Takes associative or positional rows, any `iterable` (a generator is never
  materialised), node and REL tables, and returns the count liblbug reports. Table and column
  names are validated rather than escaped, since a Cypher identifier has no quoting form that
  would make arbitrary input safe.

  Two limits come from liblbug's CSV reader: an empty string is refused, because liblbug reads
  an empty field as NULL with no sentinel to separate them and copying it would silently change
  the value; and only scalars, null and `DateTimeInterface` are accepted. A serial read is
  requested only when a value carries a newline, which liblbug's parallel reader rejects.
- A Linux test environment: `make docker-test` runs the whole suite, both connectors, in a
  container (`DOCKER_PHP=8.4` picks a version). It COPYs the source rather than mounting it —
  a mount would leave Linux object files and a Linux `ladybug.so` in `ext/`, which share their
  names with the host's and would break the next native build.
- `DataType::Json`, for the type id the `json` extension introduces. It is 60, which lbug.h
  does not declare — the core header stops at `UUID = 59` — so reading a `JSON` column used to
  throw "liblbug is newer than this client" and `columnTypes()` threw a raw `ValueError`.
- `DataType::Unknown`, reported for any type id this client has no case for. Loaded extensions
  can introduce types at any time, and one unmapped column should not fail the whole query —
  the value still arrives as liblbug's own rendering.
- Integration coverage for the `json`, `fts` and `vector` extensions: vector search returning
  neighbours in distance order, and embedding columns (`FLOAT[n]`, an `ARRAY`) arriving as text
  and casting to a list. `INSTALL` segfaults on GitHub Actions' Linux runners with liblbug
  0.19.1 — all three extensions, both connectors — so these tests skip on Linux CI rather than
  crashing the suite; `LADYBUG_TEST_EXTENSIONS=1` overrides. It is specific to that environment,
  not to Linux or to an architecture: a Debian container installs them cleanly on x86_64 and
  arm64, including when run on a crashing runner, and every network failure mode tried produces
  a normal exception. A core dump places the fault in liblbug's own statically linked C++
  runtime, and it does not reproduce under a debugger.
- `RECURSIVE_REL` values are returned as `Ladybug\Type\Path` instead of liblbug's text
  rendering. A path is a STRUCT of two lists and liblbug's struct accessors do read it — the
  members are the same `Node` and `Rel` objects every other query produces. `Path` exposes
  `$nodes`, `$rels`, `length()`, `start()` and `end()`, and is deliberately neither iterable
  nor countable: both would have to pick between nodes and relationships.

## [0.2.1] - 2026-08-17

Supports liblbug 0.19.x. Memory-safety fixes — recommended over 0.2.0, where reading an
`ARRAY` column corrupts the heap.

### Fixed

- **Heap corruption when a value failed to convert.** Three error paths in the extension freed
  `return_value` without resetting it, so the engine freed the array a second time. It
  surfaced as `zend_mm_heap corrupted`, with no indication of where it came from. Reading an
  `ARRAY` column triggered it.
- **`ValueReader` ignored every `lbug_state`.** liblbug leaves the out parameter untouched on
  failure, so an unchecked getter returned a plausible wrong value — a zeroed struct reads as
  an empty list — or, for getters that yield an `lbug_value`, a garbage handle that segfaulted
  when read. All 21 calls are now checked, with the same messages the extension uses. The
  extension had always checked them; this was a straight divergence between the two backends.

### Changed

- `ARRAY` and `UNION` values now arrive as liblbug's own rendering (`'[1,2,3]'`) instead of an
  empty array or a crash. liblbug 0.19.1's list and struct accessors reject both types; the
  values themselves are intact, so falling back to text keeps them reachable. Cast to a `LIST`
  in Cypher for structure.

## [0.2.0] - 2026-08-17

Supports liblbug 0.19.x. No API changes: this release is about knowing the existing code is
correct rather than adding to it.

### Added

- The runtime `liblbug` version is verified before the first call that passes a struct
  across the boundary. Both connectors depend on liblbug's exact struct layout and liblbug
  is pre-1.0, so a minor release may rearrange `lbug_system_config` — silently. The FFI
  connector throws `IncompatibleLibraryException`; the extension returns `FAILURE` from
  `MINIT` and does not load. `LADYBUG_ALLOW_ANY_LIBRARY=1` downgrades both to a warning for
  development.
- `phpinfo()` reports the supported liblbug series, the version the extension was built
  against, and liblbug's storage version.
- `make ext-asan` and `make test-asan` run the integration suite under AddressSanitizer.
- `MemoryTest` catches C resources that are never released by watching resident memory over
  a few hundred iterations of four workloads.
- `make bench` compares the two backends in one process. The gap is entirely in value
  conversion: 6.4x on scalar rows, 3.0x on temporal values, 1.0x on writes.
- Coverage is measured on both backends and merged, gated in CI by
  `tools/coverage-gate.php`.
- `CONTRIBUTING.md`, issue templates, and this changelog.

### Changed

- `FfiConnector::libraryVersion()` returns an empty string when the version cannot be read,
  instead of falling back to the version the package was built against — reporting a
  version that was never read would have defeated the check above.
- The install instructions no longer promise Packagist, which is not set up yet.

### Fixed

- `IntegrationTestCase::tearDown()` no longer touches `$this->database` when `setUp()` never
  created it, which turned a subclass's skip into an error.
- Switching between the plain, static and instrumented extension builds now forces a
  rebuild. Object files do not depend on `configure`'s flags, so `make ext` after
  `make ext-asan` kept the instrumented `.so`.

## [0.1.0] - 2026-08-17

Supports liblbug 0.19.x.

First release. Two backends behind one API, held to the same integration suite.

### Added

- `Ladybug\Connector\Connector`: a low-level, handle-based interface, one method per
  meaningful liblbug C call, with value conversion inside the connector and errors as
  exceptions.
- `Connector\Ffi\FfiConnector`: talks to `liblbug` through PHP's FFI, no compilation
  required. `Cdef` transcribes the header by hand; `CdefMatchesHeaderTest` compares all 94
  declarations against the shipped `lbug.h`, because a wrong declaration corrupts memory
  rather than failing.
- `ext/`: a native extension exposing the same ABI, converting values in C. Shared linkage
  by default, `--enable-ladybug-static` for a self-contained `.so`.
- `ConnectorFactory`: picks the highest-priority usable backend, honours
  `LADYBUG_CONNECTOR` and explicit configuration, and reports why each backend was skipped.
- Ergonomic layer: `Database`, `Connection`, `PreparedStatement`, `QueryResult`, with
  streaming results, prepared-statement caching and transactions.
- Type mapping for the full `lbug_data_type_id` set except `RECURSIVE_REL`, including
  `DateTimeImmutable` in UTC, `DateInterval`, and numeric strings for `DECIMAL`/`INT128`.
- PHP 8.2-8.5 on Linux and macOS in CI, integration suite once per backend, plus a
  static-linkage job.

[Unreleased]: https://github.com/crazy-goat/ladybug-php/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.14.0...v1.0.0
[0.14.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.13.1...v0.14.0
[0.13.1]: https://github.com/crazy-goat/ladybug-php/compare/v0.13.0...v0.13.1
[0.13.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.12.0...v0.13.0
[0.12.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.11.0...v0.12.0
[0.11.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.10.0...v0.11.0
[0.10.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/crazy-goat/ladybug-php/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/crazy-goat/ladybug-php/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/crazy-goat/ladybug-php/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/crazy-goat/ladybug-php/releases/tag/v0.1.0
