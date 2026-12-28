# ladybug-php

[![CI](https://github.com/crazy-goat/ladybug-php/actions/workflows/ci.yml/badge.svg)](https://github.com/crazy-goat/ladybug-php/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-8.2%20%7C%208.3%20%7C%208.4%20%7C%208.5%20%7C%208.6-777bb4)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

PHP client for [LadybugDB](https://github.com/LadybugDB/ladybug) — an embedded graph
database (formerly Kuzu) with Cypher, vector indices and columnar storage.

Two backends, one API. The library talks to `liblbug` either through a **native PHP
extension** or through **FFI**, and picks whichever is available at runtime.

```php
use Ladybug\Database;

$database = new Database('/var/data/graph.lbdb');
$connection = $database->connect();

$connection->run('CREATE NODE TABLE Person(name STRING, age INT64, PRIMARY KEY(name))');
$connection->run('CREATE (:Person {name: $name, age: $age})', ['name' => 'Ada', 'age' => 36]);

foreach ($connection->query('MATCH (p:Person) WHERE p.age > $min RETURN p.name, p.age', ['min' => 30]) as $row) {
    echo $row['p.name'], ' ', $row['p.age'], PHP_EOL;
}
```

Requires PHP 8.2+.

## Layers

The package is deliberately split into three, so the ergonomic API and the backends can
evolve independently:

```
Ladybug\Database, Connection, QueryResult      ergonomics — the API you write against
Ladybug\Connector\ConnectorFactory             selection — which backend, and why
Ladybug\Connector\Connector (interface)        1:1 with the liblbug C API, handle-based
   ├── Connector\Ext\ExtConnector              native extension (ext-ladybug)
   └── Connector\Ffi\FfiConnector              FFI over liblbug.so / .dylib / lbug_shared.dll
```

The low-level interface is one PHP method per meaningful C call, passing opaque `Handle`
objects. Two rules keep the backends honest:

- **Value conversion happens inside the connector.** The extension does it in C, the FFI
  connector in PHP. This is the hottest path in the library, and the only place the
  backends are allowed to differ in performance.
- **Errors are exceptions, never return codes.** Every `lbug_state != LbugSuccess` becomes
  a `Ladybug\Exception\*` throw, so the upper layers contain no error handling of their own.

Because `Connector` is a plain interface, an application can register its own backend — an
in-memory fake for tests, or a future remote connector — and the same selection rules apply:

```php
ConnectorFactory::register('fake', MyFakeConnector::class);
```

One caveat, stated up front rather than discovered on an upgrade: **calling `Connector` is
covered by this library's version guarantee, implementing it is not.** It carries one method per
liblbug C call, and liblbug is itself pre-1.0, so methods will be added as the C API grows — in
minor releases. Your own connector may stop satisfying the interface then; pin an exact version
if that matters. The alternative was freezing a pre-1.0 database's C surface at our 1.0. The
same applies to `Handle`, which is public only because those signatures need a type.

## Choosing a backend

| | ext-ladybug | FFI |
|---|---|---|
| Setup | `make ext` | drop in `liblbug` |
| Row fetching | conversion in C | conversion in PHP, about 8-10x slower |
| Requirements | matching PHP ABI | `ext-ffi`, `ffi.enable` |
| Priority | 100 | 10 |

In a git checkout, `make bench` runs both backends in one process, so the numbers are
comparable. Each cell is the median of three runs of
`make bench BENCH_ARGS="--repeat=7 --scale=4"` (20,000 rows, 8,000 inserts, 4,000 queries) on an
Apple M4 Pro (Mac16,8), macOS 27.3, PHP 8.4.28, liblbug 0.24.1:

| scenario | unit | ext | ffi | ratio |
|---|---|---|---|---|
| fetch scalars | rows/s | 3,511,878 | 371,299 | 9.5x |
| iterate scalars | rows/s | 3,250,425 | 370,426 | 8.8x |
| fetch nodes | nodes/s | 988,466 | 114,752 | 8.6x |
| fetch temporal | rows/s | 2,823,712 | 347,216 | 8.1x |
| insert prepared | inserts/s | 143,086 | 113,567 | 1.3x |
| tiny queries | queries/s | 50,152 | 41,002 | 1.2x |

The `fetch` rows build an array of all rows with `fetchAll()`. `iterate scalars` runs the query of
`fetch scalars`, but only counts the rows in a `foreach`.

Between the three runs, the highest and lowest value of a cell differed by at most 11 % of the
median, except for the extension's `fetch scalars` (19 %).

Which says something more useful than "the extension is faster": the large gap is in value
conversion, on every path that reads many rows. Writes and tiny queries are mostly liblbug's own work,
so a write-heavy workload gains little from compiling the extension.

Selection order:

1. `new Config(connector: 'ext')` — explicit, fails loudly if unusable
2. `LADYBUG_CONNECTOR=ffi` — deployment-time override, no code change
3. highest-priority available backend

A non-empty `Config::$libraryPath` changes step 3: it selects FFI, also when the extension is
loaded, and nothing else is tried if FFI fails. Together with `connector: 'ext'` or
`LADYBUG_CONNECTOR=ext` it is a `ConnectorException`. `''` is the same as no path.
`LADYBUG_LIBRARY` does not change the selection: it only tells FFI which file to load.

With the extension loaded, a `libraryPath` puts a second copy of liblbug in the process. Set it
only if you want that (see [Which one](#which-one)).

On Linux, two different liblbug files in one process segfault, for example on `INSTALL`. So the
FFI connector refuses the second file with a `ConnectorException`. The file can come from
`libraryPath`, from `LADYBUG_LIBRARY` or from the default search (`lib/`, the system directories).
This happens with a dynamically linked extension that links another file, and with two FFI paths.
Use the same file, or link the extension statically.

The check sees a loaded liblbug if its file name is `liblbug*.so*` (read from `/proc/self/maps`,
so not where `open_basedir` forbids that), or if this library opened it in the current request.
It does not see a liblbug with another file name that something else loaded, or that an earlier
request of the same PHP worker loaded.

When nothing works, the exception lists every backend and the reason it was skipped —
including every path searched for `liblbug`, which is the usual FFI complaint:

```
No LadybugDB connector is available.
  ext  [skip] — ext-ladybug is not loaded
  ffi  [skip] — liblbug not found; tried: …/lib/liblbug.dylib, /opt/homebrew/lib/liblbug.dylib, …
```

`ConnectorFactory::diagnostics()` returns the same information as an array, which is worth
wiring into a health check. Pass it the `Config` that your application uses:
`diagnostics($config)`. FFI is ready only if FFI is usable, the file is found and it is not refused
as a second liblbug. With a `libraryPath`, `ext` says `not used: libraryPath is set`. For a path, the array checks only that the
file exists. A file that is not a usable library shows as ready there; the exception from the
selection shows `[skip]` and the load error.

## Building the native extension

```bash
make liblbug        # fetch the shared library for this platform into lib/
make ext            # phpize && configure && make  ->  ext/modules/ladybug.so
make ext-test       # the extension's own .phpt suite
```

Then load it (`php.ini`, or `-d extension=...` as the Makefile targets do):

```ini
extension=/path/to/ladybug-php/ext/modules/ladybug.so
```

`liblbug` is linked **dynamically** by default, with the library directory baked in as an
rpath so the extension resolves it without `LD_LIBRARY_PATH` — the trap that makes symlinked
Homebrew paths fail elsewhere. The `.so` is ~90 KB.

For a self-contained extension, link the static archive instead:

```bash
bash tools/fetch-liblbug.sh 0.24.1 --static
make ext-static
```

On Linux this is also the linkage to **distribute**: a dynamically linked extension is subject
to the `INSTALL` crash described under [LadybugDB extensions](#ladybugdb-extensions), and the
static build is not.

That produces a ~20 MB `.so` with no liblbug dependency at all (`otool -L` / `ldd` shows
only the C++ runtime and libc), which is the right trade for containers and for hosts where
you would rather not ship a second shared object. liblbug is C++ behind a C API, so the
static link pulls in `libc++`/`libstdc++` explicitly.

`./configure` options: `--enable-ladybug` (required), `--with-liblbug=DIR` (the directory of
`lbug.h` and the library) and `--enable-ladybug-static`. The build searches these directories
for liblbug, in this order: `..`, `../lib` (both relative to the extension source),
`/usr/local`, `/usr` and `/opt/homebrew`. If you give `DIR`, the build searches `DIR` and
`DIR/lib` first.

## Installing liblbug (FFI)

[`tools/fetch-liblbug.sh`](tools/fetch-liblbug.sh) downloads the shared library for your
platform, checks it against a pinned SHA-256 and unpacks it into `lib/` next to this package.
The shared library and the static archive (`--static`) of one version can be there together. The
script records that version in `lib/.liblbug-version`.

The script removes every `lbug.h*` and `liblbug*` file in `lib/` first, in these two cases:

- the record names another version
- there is no record, for example after an older script or when you put files there by hand

This also applies to your own build of liblbug. It applies when `lib/` is a symlink, and to `./lib`
of the current directory when you pipe the script into bash. The script prints the names of the
files that it removes.

```bash
bash tools/fetch-liblbug.sh 0.24.1   # Composer install: vendor/crazy-goat/ladybug-php/tools/...
```

To do it by hand, download the archive from the
[releases page](https://github.com/LadybugDB/ladybug/releases) and compare its SHA-256 with the
`pinned_sha256` table in that script before you unpack it. Unpack it into `lib/`, or point
`LADYBUG_LIBRARY` at the library.

`Config::$libraryPath`, or else `LADYBUG_LIBRARY`, names the one library to load: if it
does not work, the connector fails and tries nothing else. Without either, the search order
is `lib/` in this package → platform library directories → bare soname (if the dynamic
loader can open it). On macOS the bare soname is not tried when the current directory has a
file of that name, because the loader can load it from there. It is also not tried when PHP
cannot look into the current directory, for example because of `open_basedir`.

**Trust model.** Loading a library runs its code. Whoever controls one of these controls the
PHP process:

- `Config::$libraryPath` and `LADYBUG_LIBRARY`
- `lib/` in this package
- the platform library directories in the search order, such as `/opt/homebrew/lib` (normally
  writable without root) and `/usr/local/lib`
- the loader search path, such as `LD_LIBRARY_PATH`, `DYLD_LIBRARY_PATH` and
  `DYLD_FALLBACK_LIBRARY_PATH`

Do not build them from untrusted input. In a hardened deployment, give an absolute path to a
file that only trusted users can write: a relative path, or a bare name that you set
yourself, can resolve differently from one current directory to another. An absolute path
does not protect against the loader environment variables. On macOS, `DYLD_LIBRARY_PATH` can
replace even a full path with a file of the same name, so control the environment of the
process too.

## API

`Database`, `Connection`, `PreparedStatement` and `QueryResult` cannot be cloned.

### Database

```php
$database = new Database('/path/graph.lbdb', new Config(
    bufferPoolSize: 512 * 1024 * 1024,
    maxThreads: 4,
    readOnly: false,
    enableMultiWrites: false,
));

$database = Database::inMemory();          // discarded when the process ends
$database = new Database($path, Config::readOnly());

$database->connectorId();                  // 'ext' | 'ffi'
$database->libraryVersion();               // '0.24.1'
$database->close();                        // optional; the destructor also releases
```

Every `Config` field defaults to `null`, meaning "leave liblbug's own default alone" —
only what you set is overwritten. A negative size or thread count throws an
`InvalidArgumentException`, and so does a `bufferPoolSize` above 8796093022208 (8 TiB) or a
`maxThreads` above 4096.

`enableMultiWrites: false` allows only one write transaction at a time in the database. A second
writer does not wait: its `BEGIN TRANSACTION` or write fails at once with a `QueryException`
(`Only one write transaction at a time is allowed in the system.`). Read-only transactions and
reads still work. liblbug 0.24.1 allows more writers by default, see
[Known issues](#known-issues-of-liblbug-0241). The ext connector needs ext-ladybug 0.14.0 or
later for this field. An older build refuses it with a `ConnectorException`; other fields work.

These limits do not cover all machines. At open, liblbug 0.24.1 takes about 1/512 of
`bufferPoolSize` as memory and starts `maxThreads` threads. When the system cannot give that,
the PHP process stops or hangs without an exception. Keep both values near the size of the
machine.

`new Database()` also throws an `InvalidArgumentException` for a path that is too long, because
liblbug stops the process for it:

| | macOS | Linux |
|---|---|---|
| File name | 240 UTF-16 units | 240 bytes |
| File name, read-only | 232 UTF-16 units | 232 bytes |
| Directory name | 255 UTF-16 units | 255 bytes |
| Full path | 1008 bytes | 4080 bytes |
| Full path, read-only | 1000 bytes | 4072 bytes |

The full path is the path after `~`, the working directory, `.` and `..` are applied. On macOS,
the path with the symbolic links of its directory resolved also counts. There, the library can
refuse a path that liblbug would open: a path near the limit with a relative symbolic link.
A relative path needs a working directory that PHP can read. A file name above 232 opens
read-write and writes, but `CHECKPOINT` fails with an error. A file system with shorter names
than these has no check.

The same exception comes for a path with a symbolic link loop, or with more symbolic links than
the system follows: 32 on macOS and 40 on Linux, counted over the whole path. A name in a link
target also has the limit of 255. A link whose target does not exist opens when the parent
directory of the target exists; otherwise the open throws a `DatabaseException`. Two cases have no
check, and they also stop the process: on macOS, a link with a very long target text, and a link
loop at a file that liblbug puts next to the database (`<database>.wal`, `.shadow` or `.tmp`).
With `open_basedir` set, PHP does not let the library read a link loop or a too long chain of
links, so these also stop the process.

The same exception comes for a path through a directory that the process cannot search (for
example mode 0666 or 0000), also behind a symbolic link. liblbug would stop the process. The
check is for the user that opens the file, so root is not refused. With `open_basedir` set, the
library cannot see a directory outside the allowed paths, and such a path still stops the process.

A relative path starts at the working directory that `getcwd()` returns, also after `chdir()` on a
thread safe (ZTS) PHP. There, the library puts that directory before the path that it gives to
liblbug; `Database::$path` stays as you passed it. A path inside a Cypher statement, for example
in `COPY ... FROM`, is different: on a ZTS PHP it starts at the directory of the process, which
`chdir()` does not move. Use an absolute path there.

Each open database reserves 8 TB of address space, so one process can hold only about 15 open
databases on Linux x86_64 and macOS; the next open fails with `Mmap for size 8796093022208 failed`.
To open more, set a smaller `maxDbSize` (a power of two, for example `1 << 34` for 16 GB), which
is also the largest size that the database can then grow to.

**A database file is trusted input.** liblbug reads the file, and the sizes stored in it drive
how much memory a query uses. A damaged or hostile file can use all the memory of the process.
Do not open a database file from a source that you do not trust.

**PHP's `open_basedir` does not limit liblbug.** liblbug opens the files itself. Thus the
database path and the paths in Cypher, for example in `COPY`, can point outside of
`open_basedir`, with either connector. Do not build them from untrusted input.
The library also looks at paths outside `open_basedir`, for example to find liblbug. It does not
pass the PHP warnings of these checks to your error handler.

**Open the database after `pcntl_fork()`, in the process that uses it.** liblbug starts threads,
and a forked child gets only the thread that called `fork`. If a database is open at the fork,
with either connector:

- the child crashes when it exits (`SIGABRT` or `SIGSEGV`), also if it did not use the database
  or opened another one;
- a query in the child can hang.

The parent continues to work. A database that you close with `close()` before the fork causes
no problem. This applies to each program that forks, for example Workerman workers, Swoole
worker processes and parallel test runners that fork. Open the database in each worker after it
starts. Only one process at a time can open a database file in read-write mode. More than one
process can open it with `Config::readOnly()`.

Do not use a writer and readers on one file for live data. liblbug does not stop this mix. A
read-only process does not see later writes, and gets no error, until it opens the database
again.

### Connection

```php
$connection->query($cypher, $parameters);  // → QueryResult
$connection->run($cypher, $parameters);    // → int rows, result freed immediately
$connection->queryMultiple('…; …; …');     // → list<QueryResult>
$connection->prepare($cypher);             // → PreparedStatement (cached, LRU of 64)
$connection->transaction(fn () => …);      // commit on return, rollback on throw or query error
$connection->setMaxThreads(4)->setQueryTimeout(30_000);
$connection->interrupt();
```

A negative value for `setMaxThreads()` or `setQueryTimeout()` throws an
`InvalidArgumentException`.

`query()` without parameters uses liblbug's direct path; with parameters it prepares and
caches the statement, so a loop over bound values re-plans nothing. Each execution sees only
the parameters passed to it: leaving out one that an earlier call bound fails with
`Parameter … not found.`, as on a fresh statement (the statement is then prepared again).

Two things worth knowing about parameters: bound values are never parsed as Cypher (that
is the point), and a parameter cannot be named after a Cypher keyword — `$when` fails in
the parser before binding happens.

Numeric names work too: a list such as `[5, 7]` binds `$0` and `$1`. A name that the query
does not declare is ignored.

The cache never hands out a dead statement. A statement you `close()` is prepared again on the
next `prepare()` or `query()` with the same text. When the 65th statement pushes the oldest out
of the cache, that one is not closed: whoever still holds it (or a result from it) can keep
using it, and it is freed when nothing refers to it any more, or when the connection closes.

### Transactions

`transaction()` sends `BEGIN TRANSACTION`, calls your function, and sends `COMMIT`. When the
function throws, it sends `ROLLBACK` and rethrows. When `COMMIT` fails, it tries `ROLLBACK` and
rethrows the `COMMIT` error. An error from `COMMIT` does not prove that nothing was stored: a
query timeout can interrupt `COMMIT` after liblbug has stored the data.

A connection has one transaction. A nested `transaction()` on the same connection, also while a
Fiber is suspended in one, throws a `QueryException` before anything reaches liblbug: `Nested
transaction() calls are not supported on one connection.` This refusal does not fail the outer
transaction. If no query has failed in it, catch the exception inside the outer function to go on
and commit all its work. Without a catch, the outer transaction rolls back. After a failed query
the outer transaction cannot commit, and a nested call throws the `This transaction failed.`
exception that is described below. Do not call `transaction()` after a manual `BEGIN TRANSACTION`:
liblbug refuses it and rolls the manual transaction back. A `transaction()` on another connection
commits or rolls back on its own, also when the outer one rolls back.

Do not pass a generator function: its body runs only when the returned `Generator` is iterated,
after `COMMIT` and without the protection of the transaction.

liblbug rolls a transaction back on a binder or runtime error. So one query error fails the
whole `transaction()`, also when your function catches it:

- Every later `query()`, `run()`, `queryMultiple()` and statement `execute()` on this
  connection throws a `QueryException`: `This transaction failed. Nothing else can run on this
  connection until transaction() ends.`
- `copyInto()` with rows to copy throws the same exception. With no rows it returns 0. It can
  refuse a bad row or name with `InvalidArgumentException` or `TypeException` first. In each case
  it writes nothing.
- When the function then returns normally, `transaction()` rolls back and throws that same
  `QueryException`.
- `getPrevious()` of the exception is the first query error.

This applies to every `QueryException` that `prepare()` or the execution of a query raises, also
to a parser error, after which liblbug itself does not roll back. It does not apply to an
`InvalidArgumentException` or `TypeException` for a value that was refused before liblbug ran
anything, or to an error on another connection.

The protection covers `transaction()` only. After a manual `BEGIN TRANSACTION`, a failed query
can roll the transaction back, and later writes are then committed one by one. For the same
reason, do not send `BEGIN`, `COMMIT` or `ROLLBACK` inside `transaction()`.

Write transactions on two connections of one database can commit the same primary key two times:
see [Known issues of liblbug 0.24.1](#known-issues-of-liblbug-0241).

### NUL bytes

liblbug takes text as a C string, which ends at the first NUL byte. So both connectors refuse a
NUL byte before liblbug sees it:

- in a bound string or `Stringable` value: `TypeException`;
- in query text, a parameter name or a database path: `InvalidArgumentException`.

The same limit applies to reading. liblbug can store a string with a NUL byte (for example one
that a query builds), but both connectors return it cut at the NUL, without an error.

### Bulk loading

`copyInto()` spools the rows to a temporary CSV and hands them to liblbug's own `COPY FROM`,
which loads the whole batch in one go instead of planning a query per row:

```php
$connection->copyInto('Person', [
    ['name' => 'Ada', 'age' => 36],
    ['name' => 'Alan', 'age' => 41],
]);                                        // → 2

$connection->copyInto('Person', $rows, columns: ['name', 'age']);   // positional rows
$connection->copyInto('Knows', [['Ada', 'Alan', 2001]]);            // REL: from, to, props
$connection->copyInto('Likes', [['Ada', 'PHP']], from: 'Person', to: 'Language');  // one pair
```

A relationship table with several `FROM`/`TO` pairs needs `from:` and `to:`. They name the node
tables of one pair, in any letter case. Pass both or neither. `copyInto()` throws an
`InvalidArgumentException` for a missing or unknown pair, and for a pair with a node table. A
table with one pair does not need them.

Rows may be associative (the first row's keys name the columns) or lists (the table's own
order; for a REL table, the FROM and TO primary keys first). An `iterable` is enough — a
generator never has to be materialised.

Give table and column names as they are, without quotes: `copyInto()` quotes them in `COPY`, so a
reserved word such as `Order`, a space, a dash or non-ASCII letters work. A name must be non-empty
UTF-8 without a backtick, a quote (`'` or `"`), a backslash or a control character. Table names
are not case-sensitive; write column names in the letter case of the table. PHP turns an array key
such as `'1'` into an integer, so a row cannot name a column by a whole number: use positional rows
with `columns:`. liblbug itself cannot `MATCH` a label that has a dot: it reads the part before the
dot as a database name.

Every row must have the shape of the first one: keyed rows the same columns, positional rows the
same number of values. A row that mixes names and positions is refused.

`copyInto()` also reads the table's columns, one extra query per call. For a REL table it reads
the pairs too, and for a `DateTimeInterface` key the columns of the two node tables. It refuses
before `COPY`:

- a column name that the table does not have, or has in another letter case;
- a row with another number of values than one per column. Without `columns:` this is every
  column that is not `SERIAL`. A REL row has the two keys first, so it cannot be keyed.

Strings are read back as you passed them, including whitespace, tabs, quotes and the empty
string; `null` stays `NULL`. Some limits remain:

- **An empty string needs a `STRING` column.** In any other type liblbug would store `NULL`, so
  `copyInto()` throws. Pass `null` if that is what you mean, or insert that row with `CREATE`.
- **A row that is only one `null` is refused.** liblbug skips the empty line.
- **List, struct and map columns take text.** An empty element in that text, such as `[a,,]`,
  is `NULL`. liblbug keeps quote characters in an element. Thus `[""]` in a `STRING[]` column is
  one string of two quote characters, not an empty string.
- **A string with a NUL byte is refused.** liblbug cuts a string at the NUL when it returns it.
- **Only scalars, `null`, `DateTimeInterface` and `Stringable`.** `copyInto()` copies a
  `Stringable` object as its string. PHP arrays have no CSV spelling and are refused; use `CREATE`
  with parameters for lists, structs and maps. It also refuses a `DateInterval`, also a
  `Stringable` subclass such as `CarbonInterval`, as a value and as a FROM or TO key. Use `CREATE`
  with a parameter for an `INTERVAL`. For a `STRING` column, pass `(string) $interval` only for a
  `Stringable` interval, such as `CarbonInterval`. For a plain `DateInterval`, pass
  `$interval->format(...)`.

### QueryResult

Results stream — iterating pulls one row at a time, so a million-row query costs one row
of memory. `fetchAll()` is the explicit opt-in to materialising everything.

```php
foreach ($result as $row) { … }            // array<string, mixed> per row
$result->fetchRow();                       // next row keyed by column name, or null
$result->fetchNumeric();                   // next row positionally
$result->fetchAllNumeric();                // every remaining row, positionally
$result->fetchOne();                       // first column of the next row
$result->fetchAll();                       // every remaining row
$result->fetchColumn('p.name');            // one column, flattened
$result->fetchAllKeyedBy('p.name');        // lookup table
$result->columnNames();                    // list<string>
$result->columnTypes();                    // list<DataType>
count($result);                            // rows produced
$result->summary();                        // ['compilingTimeMs' => …, 'executionTimeMs' => …]
$result->reset();                          // rewind and read again
$result->isConsumed();                     // true after a fetch found no more rows
$result->nextResultSet();                  // result of the next statement, or null
$result->cypher;                           // ?string, the text of the query
$result->parameters;                       // array, the bound parameters
(string) $result;                          // all rows as text; the cursor does not move
$result->close();                          // optional, the destructor also releases
```

If one call sends more than one statement, `nextResultSet()` gives the result of the next
statement. `queryMultiple()` uses it to collect all the results. One result gives its next
result only once. A second call on it throws a `QueryException`, so call it on the result that
it returned. After the last statement it returns `null`, also when you call it again.

When a statement fails, `query()`, `run()` and `queryMultiple()` throw a `QueryException`, also
for a later statement. `cypher` of the exception is the whole text. A syntax error stops the
whole text before any statement runs. After other errors, the statements before the failed one
stay applied outside a transaction. `run()` returns the row count of the first statement.

The cursor of a result only moves forward. A second `foreach` over the same result yields no
rows; call `reset()` first. A `reset()` inside a `foreach` over the same result starts the rows
again. A string cast shows all rows, also after a fetch, and does not move the cursor. It reads
the result two times, so do not cast a large result in every iteration.

Duplicate column names (`RETURN p.name, p.name`) would collide as array keys, so repeats
get a `#2`, `#3` suffix. The first occurrence keeps its name, and a suffix never takes the
name of a real column: `a, a, a#2` gives the keys `a`, `a#3`, `a#2`. `fetchColumn()` and
`fetchAllKeyedBy()` accept these keys. Use `fetchNumeric()` when positions matter. A column
named like an integer (`1`) gives an integer key, and `fetchColumn(1)` reads position 1, not
that column.

## Type mapping

| LadybugDB | PHP |
|---|---|
| `BOOL` | `bool` |
| `INT8/16/32/64`, `SERIAL`, `UINT8/16/32` | `int` |
| `UINT64` above `PHP_INT_MAX` | numeric `string` |
| `INT128` | numeric `string` |
| `FLOAT`, `DOUBLE` | `float` |
| `DECIMAL` | numeric `string` — never a float, so scale survives |
| `STRING`, `UUID` | `string` |
| `BLOB` | binary `string` |
| `DATE`, `TIMESTAMP`, `TIMESTAMP_SEC/MS/NS/TZ` | `DateTimeImmutable` in UTC |
| `INTERVAL` | `DateInterval` |
| `INTERNAL_ID` | `Ladybug\Type\InternalId` |
| `LIST` | `list<mixed>` |
| `STRUCT` | `array<string, mixed>` |
| `ARRAY`, `UNION` | `string` (see below) |
| `MAP` | associative array, or a list of `{key, value}` pairs when keys are not usable as PHP keys |
| `NODE` | `Ladybug\Type\Node` |
| `REL` | `Ladybug\Type\Rel` |
| `RECURSIVE_REL` | `Ladybug\Type\Path` |
| `JSON` (json extension) | `string` — the JSON text |
| `NULL` | `null` |
| `ANY`, `POINTER` and a type that this client does not know | `string`: the text that liblbug makes |

In an `ANY` graph (`CREATE GRAPH g ANY`), `Node::$label` is the first label, as Cypher `label(n)`
gives it. Return `labels(n)` to get all labels. A node without a label has the label `_nodes`. If
the label list is empty or `NULL`, or its first item is `NULL`, `Node::$label` is `''`. The user
properties are JSON text in `properties['data']`.

In a variable-length match such as `[*1..3]`, liblbug 0.24.1 gives each rel the label `_edges` and
puts the type in `properties['label']`. It gives each node in the middle of the path the label
`_nodes`, and puts the list of its labels in `properties['label']`. The first and the last node
have their label in `Node::$label`. All these nodes also have `id` and `label` entries in
`properties`, which the graph did not store. A pattern of fixed length, such as
`(a)-[r]->(b)-[s]->(c)`, gives the labels of all nodes and the types of all rels.

liblbug 0.24.1 does not keep the value of a node property named `id`, or of a node property named
`label` with a text value: `data` has `null` for it. Rel properties with these names keep their
values.

`CREATE GRAPH g ANY` also writes a file. A file database gets a second file beside it, with the graph
name before the extension: `graph.lbdb` gives `graph.g.lbdb`. An in-memory database writes a file
`:g` into the current directory.

`TIMESTAMP_NS` is truncated to microseconds, PHP's finest resolution — read it as
`CAST(col AS STRING)` when the extra digits matter.

`TIMESTAMP_NS` holds values from `1677-09-21 00:12:43.145225` to `2262-04-11 23:47:16.854775`
(UTC). liblbug 0.24.1 refuses a value outside this range with a `QueryException`. A text value
with nine fraction digits can also give `1677-09-21 00:12:43.145224`.

`TIMESTAMP_MS` and `TIMESTAMP_SEC` drop the digits that they cannot hold. A cast to these types
and a write to such a column round down, also before 1970: `1969-07-20 20:17:40.9` becomes
`20:17:40` in `TIMESTAMP_SEC`.

A `DateInterval` with a fraction can lose one microsecond in `serialize()`/`unserialize()` or
`var_export()`: 249 microseconds come back as 248. PHP does this when it restores the object.
`clone` and `format()` on the original object are exact.

You can pass a `DateInterval` as a query parameter. It binds an `INTERVAL`, so a value that you
read writes back unchanged. The months are `y * 12 + m`, the days are `d`, and the time is `h`,
`i`, `s` and `f`. `invert` makes all three negative. The total `days` of `diff()` is not used.
The parameter throws a `TypeException` for:

- an interval from `DateInterval::createFromDateString()`, which has no fields;
- an object that the `DateInterval` constructor did not initialise;
- months or days outside 32 bits, or microseconds outside 64 bits.

### Time zones

liblbug ignores an offset in a timestamp text. Thus this library converts each
`DateTimeInterface` to UTC before it writes the value. This applies to parameters and to
`copyInto()`. Your object does not change. The conversion does not call the methods of a
subclass, so an overridden `format()` has no effect. Values in UTC stay the same.

- A value that you write and read back is the same instant, in UTC. Compare with `==`, not
  with the text of `format()`. The column type can drop digits of the fraction.
- A `STRING` column also gets the time in UTC.
- liblbug does not accept a date parameter in `SET`. Write `SET n.at = CAST($at AS TIMESTAMP)`.
- A parameter with a `DateTimeInterface` cannot fill a `DATE`. Pass `$value->format('Y-m-d')`.
- In `copyInto()`, a `DATE` column and a `DATE` FROM or TO key keep the calendar day of the
  zone of the value. The time must be midnight in that zone. Other FROM and TO keys are
  converted to UTC.
- `Connector::execute()` does not convert. Use it only with values in UTC.

**Data from older versions.** Version 0.8.0 and older stored the local time of the value and
dropped its zone. Those rows do not change, and a new parameter does not match them. If your
values were in UTC, you have nothing to do. If all of them were in one zone, rewrite them once:

1. Make a copy of the database.
2. Upgrade to the new version. The script must run with it: an older version writes the old
   values back, and reports no error.
3. Run the script once, before your application writes a date with the new version.
4. Start your application.

The script shifts every row on each run, and nothing detects this. A second run, or a row that
the new version already wrote, gets a wrong time. Do not shift values that did not come from a
PHP date object, such as `current_timestamp()` or Cypher literals.

```php
$zone = new DateTimeZone('Europe/Warsaw'); // the zone that your application used

$connection->transaction(function (Ladybug\Connection $connection) use ($zone): void {
    $rows = $connection->query('MATCH (e:Event) WHERE e.at IS NOT NULL RETURN e.id AS id, e.at AS at')->fetchAll();
    foreach ($rows as $row) {
        $at = new DateTimeImmutable($row['at']->format('Y-m-d H:i:s.u'), $zone);
        $connection->run('MATCH (e:Event {id: $id}) SET e.at = CAST($at AS TIMESTAMP)', ['id' => $row['id'], 'at' => $at]);
    }
});
```

A time that occurs two times or never at a DST change has no exact answer. A primary key
cannot be changed with `SET`: create the node again with its relationships.

**`ARRAY` and `UNION` arrive as text.** liblbug 0.24.1's C accessors reject them —
`lbug_value_get_list_size()` fails outright on a fixed-size array — so both connectors fall
back to liblbug's own rendering rather than throwing. The value is intact, just not
decomposed:

```php
$connection->query('RETURN cast([1, 2, 3] AS INT64[3]) AS a')->fetchOne();   // '[1,2,3]'
$connection->query('RETURN cast(cast([1, 2, 3] AS INT64[3]) AS INT64[]) AS l')->fetchOne();
                                                                             // [1, 2, 3]
```

Cast to a `LIST` in Cypher when you want structure. This is a liblbug limitation, not a
design choice.

`Node` and `Rel` expose properties three ways, so the call site can read however suits:

```php
$node->properties['name'];   // the array
$node->name;                 // property access
$node['name'];               // array access
$node->get('name', 'default');
```

`isset()` and `??` use the PHP rule: a property with a `null` value counts as not set, and
`get()` returns the default for it. To test that a property exists, use
`array_key_exists('name', $node->properties)`.

A `Path` (from `MATCH p = (a)-[:Knows*1..3]->(b)`) carries the same fully converted `Node` and
`Rel` objects every other query returns:

```php
$path->nodes;        // list<Node>, in traversal order
$path->rels;         // list<Rel>
$path->length();     // hops — one fewer than the node count on a simple path
$path->start();      // ?Node
$path->end();        // ?Node
```

It is deliberately neither iterable nor countable: both would have to pick between nodes and
relationships, and a wrong guess in an API heading for 1.0 is worse than making the call site
say which one it means.

### LadybugDB extensions

`json`, `fts` and `vector` need no API of their own — `INSTALL` and `LOAD` are Cypher, and
their results go through the same conversion as everything else:

```php
$connection->run('INSTALL vector');
$connection->run('LOAD vector');
$connection->run("CALL CREATE_VECTOR_INDEX('Doc', 'emb_idx', 'emb')");

$hits = $connection->query(
    "CALL QUERY_VECTOR_INDEX('Doc', 'emb_idx', cast([1.0, 0.1, 0.0] AS FLOAT[3]), 5) "
    . 'RETURN node.id AS id, distance',
)->fetchAll();
```

Two things worth knowing:

- **Embedding columns are `ARRAY`**, so `RETURN d.emb` gives text
  (`'[1.000000,0.000000,0.000000]'`). Use `cast(d.emb AS FLOAT[])` for a PHP array of floats.
  Search itself is unaffected — the index reads the column, not your process.
- **`INSTALL` downloads to `~/.lbdb`**, so it needs network access on first use.
- **`INSTALL` segfaults when PHP loads liblbug with `RTLD_DEEPBIND`** and a system libstdc++
  is already in the process. A segfault, not an exception, so there is nothing to catch.

  liblbug 0.24.1's prebuilt Linux `.so` statically links libstdc++ and exports its symbols. Some
  have `STB_GNU_UNIQUE` binding, locale facet ids such as `std::moneypunct<char>::id` and their
  init guards: 132 on aarch64, 131 on x86_64 (liblbug 0.24.1).

  ```bash
  nm -D --defined-only lib/liblbug.so | grep -c '^[0-9a-f]* u '     # 132 aarch64, 131 x86_64
  ```

  glibc binds `STB_GNU_UNIQUE` symbols process-wide and **ignores `RTLD_DEEPBIND` for them**,
  while ordinary globals honour it. Zend's `DL_LOAD` uses
  `RTLD_LAZY|RTLD_GLOBAL|RTLD_DEEPBIND` for every extension and for `ext/ffi`'s `dlopen`, so
  liblbug's locale registry ends up split across two C++ runtimes — and the first statement
  that compiles a `std::regex`, which `INSTALL` does when building its HTTP client, dies inside
  `std::codecvt`. Any extension linking libstdc++ supplies the other half; `intl` alone does.

  Both ingredients are necessary and neither is sufficient.
  [`tools/repro-install-crash-dlopen.c`](tools/repro-install-crash-dlopen.c) shows it in ~60
  lines of C with no PHP at all:

  | `deepbind` | libstdc++ loaded first | exit |
  |---|---|---|
  | 1 | 1 | **139** |
  | 0 | 1 | 0 |
  | 1 | 0 | 0 |

  `make docker-repro-install` shows the same through PHP, in three rows: no `intl` exits 0,
  `intl` with the connector's fix disabled exits 139, and `intl` with the fix active exits 0
  again. Reproduced on arm64 and, under emulation, on x86_64 — the numbers are identical, so
  this is not an architecture quirk.

  **The FFI connector handles this itself.** It loads liblbug through `dlopen` before
  `ext/ffi` can, with plain `RTLD_LAZY`; an already-loaded object keeps its original binding, so
  DEEPBIND never applies. Only on Linux, only when a libstdc++ is already mapped, and
  `LADYBUG_NO_PRELOAD=1` opts out.

  **The native extension needs `--enable-ladybug-static`.** There liblbug is a link-time
  dependency, so PHP's flags apply at startup, before any of our code runs — nothing the
  library can do from inside. The static build sidesteps it because `liblbug.a` carries no
  libstdc++ of its own: our `.so` links the system one dynamically, leaving a single runtime.
  Verified in a container with `intl`: shared exits 139, static exits 0.

  Note the consequence: **loading a dynamically linked `ladybug.so` makes the FFI connector
  crash too**, because liblbug is then already bound before FFI's fix can run. Don't mix them.

  Failing both, `LD_PRELOAD=/path/to/liblbug.so php …` works for either connector.
  `maxThreads: 1` does *not* help; the dozen worker threads at the crash site are incidental.

  The real fix belongs upstream, and it is narrower than "export less". `-Wl,--exclude-libs,ALL`
  does stop the leak, and it also breaks `LOAD json`: LadybugDB's own extensions are downloaded
  shared objects that import C++ symbols from whoever loaded liblbug (`json`, `fts` and `vector`
  together import 300 distinct `lbug::` symbols), so hiding everything leaves them with undefined
  symbols. The line has to run between owners rather than languages — keep `lbug_*` and anything
  mangled with a `lbug` type visible, hide the rest, and compile with `-fno-gnu-unique`.
  [`ext/ladybug.map`](ext/ladybug.map) is that version script, applied to our own static build,
  with all three official extensions still loading. The macOS dylib exports none of these
  symbols, so this is a Linux packaging difference rather than a design choice.

  Measured on Linux aarch64 with liblbug 0.24.1, without and with the script: 111 → 98 `std::`
  exports, and 0 → 0 `STB_GNU_UNIQUE` (the 0.24.1 static archive has none). All 98 name an
  `lbug::` type. The commands, the last one after `INSTALL` of the three extensions:

  ```bash
  nm -DC --defined-only ext/modules/ladybug.so | grep -c '^[0-9a-f]* . std::'
  nm -D --defined-only ext/modules/ladybug.so | grep -c '^[0-9a-f]* u '
  find ~/.lbdb -name '*.lbug_extension' -exec nm -D --undefined-only {} + \
    | awk '{print $NF}' | sort -u | c++filt | grep -c 'lbug::'
  ```

  The tests detect the hazardous combination and skip; `LADYBUG_TEST_EXTENSIONS=1` overrides.

## Development

```bash
composer install
composer ci            # bin/lint.sh, then the tests
```

| | |
|---|---|
| `composer test` | full suite |
| `composer test:unit` | no database needed |
| `composer test:ffi` | integration suite against FFI |
| `composer test:ext` | the same suite against the native extension |
| `composer test:both` | both backends, back to back |
| `composer lint` | `bin/lint.sh`: every static check, including clang-format for `ext/` |
| `composer stan` | PHPStan level 8 |
| `composer rector` | Rector dry-run |
| `composer cs:fix` | PHP-CS-Fixer |
| `make ext-test` | the extension's own `.phpt` tests |
| `make ext-asan` + `make test-asan` | the integration suite under AddressSanitizer |
| `make bench` | FFI vs the extension, both in one process |

The integration suite is backend-agnostic: `LADYBUG_CONNECTOR` picks which one it exercises,
so both implementations are held to identical assertions. That is the design paying for
itself — `test:both` is what proves the C conversion code and the PHP conversion code agree,
down to `DateTimeImmutable` timezone names and `INT128` string formatting.

### Inside the extension

`ext/ladybug.c` holds the module, the four handle classes and the `ladybug_*` functions;
`ext/ladybug_value.c` holds `lbug_value` -> `zval` conversion, which must stay observably
identical to `ValueReader`. A few decisions worth knowing:

- **Handles are opaque final classes with no properties.** The C resource lives in the object
  struct, and each child handle holds a refcounted zval to its parent (connection -> database,
  result -> connection). liblbug's destructors touch the parent, and a lazily-read result
  must not outlive its connection, so the parent's open flag is checked on every call —
  a use-after-close raises instead of segfaulting.
- **Userland classes are looked up per request.** `Node`, `Rel` and `InternalId` come from
  the Composer autoloader, so their class entries are only valid within one request; they are
  resolved lazily and cached in module globals that `RINIT` clears.
- **Temporal values are clones of one `UTC` epoch object** with the date and time fields set
  from the epoch seconds, so no date string is parsed and years beyond 9999 work. The epoch
  object is built from a string with a `UTC` suffix: `@0`-style construction produces a
  `+00:00` zone whose `getName()` is `+00:00`, and the FFI connector reports `UTC`.
- **INT128 is assembled by repeated division**, on a `__int128` here and on 32-bit limbs in
  `ValueReader`, so neither connector needs bcmath.
- **The extension throws `Ladybug\Ext\{Exception,DatabaseError,QueryError}`** and knows
  nothing about `Ladybug\Exception\*`. `ExtConnector::guard()` does the rewrapping. That is
  what lets the C code version independently of this package, with `LADYBUG_ABI_VERSION` as
  the contract — `ExtConnector::isAvailable()` returns false on a mismatch rather than
  calling into changed signatures.

### The header guard rail

`FfiConnector` re-declares part of `lbug.h` by hand in `Cdef`. A declaration that disagrees
with the real library does not fail loudly — it corrupts memory. During development exactly
one wrong return type (`lbug_value_create_null`, which returns an owned pointer instead of
filling an out parameter) segfaulted the process.

So `tests/Unit/Ffi/CdefMatchesHeaderTest` parses the shipped `lib/lbug.h` and compares every function
declaration in `Cdef` against it, and checks that every `lbug_data_type_id` in the header has
a `DataType` case. Run it after any liblbug upgrade.

That test runs at development time. Its runtime counterpart is the version check below.

## liblbug version check

Both connectors depend on liblbug's exact struct layout — `lbug_system_config` in
particular, whose fields `Cdef` spells out one by one — and liblbug is pre-1.0, so a minor
release may rearrange them. Nothing about that failure is loud: `lbug_database_init()` would
read a config struct that means something else.

So the runtime version is verified before the first call that passes a struct:

| | check | on mismatch |
|---|---|---|
| FFI | `FfiConnector::__construct` | `IncompatibleLibraryException`, also from `new Database()` |
| extension | `MINIT` | module refuses to load |

Supported releases are declared in
[`LibraryVersion`](src/Connector/LibraryVersion.php) and in `ext/php_ladybug.h`;
`tests/Unit/LibraryVersionParityTest` checks that those two, `tools/fetch-liblbug.sh`, the
CI and release workflows, the `Dockerfile` and the commands in this file all name the same version. Patch releases within a supported series are
accepted, a new minor has to be verified by hand.

Set `LADYBUG_ALLOW_ANY_LIBRARY=1` to downgrade the failure to a warning. That is for trying
a newer liblbug during development — in production a layout mismatch is memory corruption,
not an error you can catch.

While the override is in effect (the variable is set *and* the library is unsupported), the
warning says `LADYBUG_ALLOW_ANY_LIBRARY is in effect`, so you can search your logs for it:

- FFI raises an `E_USER_WARNING` every time it constructs a connector. Your `error_reporting` and error handler apply to it.
- The extension raises one `E_CORE_WARNING` when the module starts. Under PHP-FPM, look in
  the log of the master process start, not in the request logs.

### Upgrading a database from liblbug 0.19

liblbug 0.24 opens a database that 0.19 wrote. Opening it in read-write mode upgrades the file,
also when you run no write query, and 0.19 cannot open it after that. A read-only open
(`Config::readOnly()`) does not change the file. Make a copy of the database before you upgrade.

### Which liblbug works with which release

| ladybug-php | liblbug | notes |
|---|---|---|
| 1.0.x | 0.24.x | verified against 0.24.1 |
| 0.14.x | 0.24.x | verified against 0.24.1 |
| 0.13.x | 0.24.x | verified against 0.24.1 |
| 0.12.x | 0.24.x | verified against 0.24.1 |
| 0.11.x | 0.24.x | verified against 0.24.1 |
| 0.10.x | 0.24.x | verified against 0.24.1 |
| 0.9.x | 0.24.x | verified against 0.24.1 |
| 0.8.x | 0.24.x | verified against 0.24.1 |
| 0.7.x | 0.24.x | verified against 0.24.1 |
| 0.6.x | 0.19.x | verified against 0.19.1 |
| 0.5.x | 0.19.x | verified against 0.19.1 |
| 0.4.x | 0.19.x | verified against 0.19.1 |
| ≤ 0.3.x | 0.19.x | on Linux, `INSTALL` can crash the process; upgrade to a newer release |

A liblbug **patch** release inside a supported series is accepted without a new ladybug-php
release. A **minor** release is not: it needs `lib/` regenerated, `CdefMatchesHeaderTest` re-run
and the constants bumped, which is a ladybug-php release of its own. So `0.25` will be refused
by the version check until we ship support for it — deliberately, because the alternative is a
struct read at the wrong offsets.

This table is the whole compatibility story: liblbug is pre-1.0, we track one series at a time,
and neither connector guesses.

### Known issues of liblbug 0.24.1

Both bugs give wrong data without an error. Both happen with both connectors.

**A filter with `OR` can return wrong rows**
([LadybugDB#2049](https://github.com/LadybugDB/ladybug/issues/2049)). One row comes two times and
another is missing, so the number of rows looks right. `DELETE` leaves rows that it must delete.
The upstream report says that liblbug 0.23.1 is correct. We saw the bug in these queries:

```cypher
MATCH (d:Doc) WHERE NOT d.draft AND (d.year = $year OR $year IS NULL) RETURN d.id   // $year = null
MATCH (u:User)-[:Sees]->(d:Doc) WHERE d.id > 1 AND (d.year > 2020 OR u.admin) RETURN u.id, d.id
```

The safe way is a query without `OR`. For the first query, leave the year condition out when
`$year` is `null`. For the second, join two queries with `UNION`, one for each side of the `OR`:

```cypher
MATCH (u:User)-[r:Sees]->(d:Doc) WHERE d.id > 1 AND d.year > 2020 RETURN u.id, d.id, id(r)
UNION
MATCH (u:User)-[r:Sees]->(d:Doc) WHERE d.id > 1 AND u.admin RETURN u.id, d.id, id(r)
```

`UNION` removes equal rows. So each side of a relationship match must also return `id(r)`: the two
node keys are not enough when two relationships join the same pair. `UNION` does not help a
`DELETE` with this filter. Run one `DELETE` for each side, in one transaction. For the first query,
`(CAST($year AS INT64) IS NULL OR d.year = CAST($year AS INT64))` and
`coalesce(d.year = $year, $year IS NULL)` also gave correct rows. With the two sides of the `CAST`
form in the other order, the rows were wrong. A change of the order did not fix the second query.
These results are for the tested queries only. Compare the rows of your own query.

**Two connections can both commit the same primary key**
([LadybugDB#2042](https://github.com/LadybugDB/ladybug/issues/2042)). This happens when the write
transactions of two connections of one database overlap, also when one of the two writes is a
single query without `BEGIN`. Both rows stay after the database is opened again. Until a fix, open
the database with `new Config(enableMultiWrites: false)`. The second writer then fails at once
and only one row stays, also with `copyInto()` and after the database is opened again. Do not
ignore a failed `BEGIN TRANSACTION`: a later write on that connection runs without a
transaction. Without the option, do all writes of one database through one `Connection`.

### Platforms

| | ext-ladybug | FFI |
|---|---|---|
| Linux x86_64 | CI, prebuilt binary | CI |
| Linux aarch64 | prebuilt binary | — |
| macOS arm64 | PIE or build from source, tested by hand before a release | tested by hand before a release |
| macOS x86_64 | should work, never run | should work, never run |
| Windows | **not supported** | **not supported** |

Windows is not a "not yet" — nothing has ever been run there. The FFI connector does look for
`lbug_shared.dll`, so it may well work, but no test has ever executed on Windows and the PIE
package excludes the platform outright (`os-families-exclude`). Reports are welcome; a passing
CI job would be more welcome.

## Status

Both connectors are complete and pass the same integration tests: the FFI connector, the
native extension, the factory, the ergonomic layer, the type mapping above, transactions,
prepared statements and multi-statement results.

CI covers **PHP 8.2, 8.3, 8.4, 8.5 and 8.6 on Linux x86_64 only**, running the integration suite
once per connector on each — plus a job that builds against the static archive and runs
`tools/verify-static-so.sh` on the result with `intl` loaded. Against liblbug 0.24.1. macOS arm64 is not part
of CI: the test suite and AddressSanitizer are run by hand on a Mac before a release.

Releases carry a built extension (NTS) for each of PHP 8.2–8.6 on `linux-x86_64` and `linux-aarch64`.
The prebuilt macOS archives end with release 0.11.0. Every binary is
verified before it is attached: the export set is checked against
[`ext/ladybug.map`](ext/ladybug.map), both suites run with `intl` loaded — the condition that
crashes a dynamically linked liblbug — and a clean-room step queries through the extension with
liblbug moved off the machine entirely.

Not done yet:

- Arrow and bulk-copy ingestion (`lbug_connection_create_arrow_table` and friends)

Out of scope, deliberately: user-defined functions (`create_function` in the Python client),
`AsyncConnection` and Windows. [CONTRIBUTING.md](CONTRIBUTING.md#scope) gives the reasons, and
[Platforms](#platforms) says what the Windows case means exactly.

## What counts as public API

This package follows SemVer, so it is worth being precise about what the promise
covers. The authority is not this list but
[`tests/Unit/ApiSurfaceTest`](tests/Unit/ApiSurfaceTest.php): every class under `src/` has to be
classified there as public or internal, and a new one fails the suite until someone decides
which it is. A class nobody classified is a class that became public by accident.

Public: `Database`, `Connection`, `PreparedStatement`, `QueryResult`, `Config`, everything in
`Ladybug\Type\` and `Ladybug\Exception\`, plus `ConnectorFactory`, `LibraryVersion`,
`LibraryLocator`, `ExtConnector`, `FfiConnector` and the `Connector` / `Handle` interfaces.

All other classes in `src/` are internal. They are marked `@internal` and can change in any
release. A method or a constructor marked `@internal` is also not public API, in a public
class too. Examples are the constructors of `Connection`, `PreparedStatement` and
`QueryResult`. Get these objects from `Database`, `Connection` and `PreparedStatement`.

Four details that are easy to get wrong:

- **Implementing `Connector` or `Handle` is not covered**, though calling them is. The reasoning
  is under [Layers](#layers).
- **Exception classes are not `final`**, except `IncompatibleLibraryException`, so an application
  can narrow one further. All other classes in `src/` are final.
- **`QueryException::$parameters` holds the values that were bound**, which in production is real
  data. `__toString()` prints the Cypher but never the parameters, so an uncaught exception or a
  log line does not leak them — but `var_dump()` and anything that serialises the object will.
- **`DataType`'s backing integers come from `lbug_data_type_id`.** They are an ABI, not ours to
  renumber; compare cases, not numbers.

The `ladybug_*` functions the extension registers are not API either. They are the ABI between
the extension and `ExtConnector`, versioned by `ExtConnector::ABI_VERSION`; write against the
PHP classes.

### What a minor release can change

These rules describe 1.x. Releases before 1.0.0 could change the API in a minor version.

- **liblbug series.** A minor release can move to a new series and drop the old one. The upgrade
  of the database file can be one-way. A patch release does not change the series. To stay on one
  series, require `~1.N.0`, not `^1.0`.
  Composer does not pin an extension that you install separately, so pin it too. With PIE, install
  `"crazy-goat/ladybug-ext:~1.N.0"`. With a prebuilt binary, download a `v1.N.x` release. If you
  build from source, build a `v1.N.x` release.
- **PHP versions.** A minor release can drop a PHP version after its end of life. PHP 8.2 reaches
  end of life on 2026-12-31, but 1.0.0 keeps it.
- **`ARRAY` and `UNION`** values stay `string` in 1.x. A different mapping needs an option or 2.0.
- **`DataType`** can get new cases. Give each `match` over it a `default` arm.
- **Types without a case.** For such a type, `columnTypes()` reports `DataType::Unknown`, and the
  value is a `string` with the text that liblbug makes. This string is a fallback, not a mapping.
  A minor release can add a case for the type. `columnTypes()` then reports the new case, and the
  value can have another PHP type. A patch release does not do this. The CHANGELOG names each such
  change. A type that has a case keeps its PHP type in 1.x.
- **`ANY` graphs** (`CREATE GRAPH g ANY`). liblbug decides the shape of their nodes and rels, such
  as the `data` property. This shape is not public API, and a minor release can change it.
- **The extension.** A release can need a new `ladybug.so`. A minor release can change
  `ExtConnector::ABI_VERSION`, and the CHANGELOG then says so. An extension with a different ABI
  version counts as not available.
- **Environment variables.** `LADYBUG_CONNECTOR`, `LADYBUG_LIBRARY`, `LADYBUG_ALLOW_ANY_LIBRARY`
  and `LADYBUG_NO_PRELOAD` are public API.
- **Exception messages** are not public API. Catch the class and do not compare the text.
- **`Node` and `Rel`.** `->id`, `->label` and `->properties`, and on a `Rel` also `->src` and
  `->dst`, are the graph values. To read a user property with one of these names, use `['id']`
  or `get('id')`.
- **JSON of `Node` and `Rel`.** `json_encode()` of a `Node` gives `_id`, `_label` and then the
  properties. A `Rel` gives `_id`, `_label`, `_src`, `_dst` and then the properties. These keys
  hold the graph values. A user property with the same lowercase name is not in the JSON.
  Read it from `->properties`.

## Installing

The PHP side is one command:

```bash
composer require crazy-goat/ladybug-php
```

That gives you the API and no way to talk to a database yet — both connectors need LadybugDB
itself. There are three ways to supply it, and the library uses whichever it finds.

### 1. FFI — nothing to compile

Fetch the shared library and point the package at it:

```bash
bash vendor/crazy-goat/ladybug-php/tools/fetch-liblbug.sh 0.24.1
```

That unpacks into the package's own `lib/`, which is where the connector looks first (see
[Installing liblbug (FFI)](#installing-liblbug-ffi) for the manual route);
`LADYBUG_LIBRARY=/path/to/liblbug.so` overrides it. Needs `ext-ffi` enabled, and `ffi.enable`
must allow it: `preload` (the default) is enough for CLI scripts, but not for ordinary scripts
under a web SAPI, which need `ffi.enable=1`, or this package's `src/` preloaded with
`opcache.preload`. Slower than the extension — see the
[benchmark](#choosing-a-backend) — because every value crosses the FFI boundary.

### 2. Prebuilt extension binary — no toolchain, full speed

Every [release](https://github.com/crazy-goat/ladybug-php/releases) carries `ladybug.so` for
PHP 8.2–8.6 on `linux-x86_64` and `linux-aarch64`. The binaries for PHP 8.6 start
with release 0.8.0.

The binaries are for non-thread-safe (NTS) PHP only. `php -v` prints `NTS` or `ZTS`. The official
Docker image `php:8.6-cli` is ZTS and cannot load them. On a ZTS PHP, do one of these:

- use an NTS image, for example `php:8.6-nts`
- use FFI (option 1)
- build from source (option 3)

```bash
V=1.0.0; PHP=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
curl -sLO "https://github.com/crazy-goat/ladybug-php/releases/download/v$V/ladybug-$V-php$PHP-linux-x86_64.tar.gz"
tar xzf "ladybug-$V-php$PHP-linux-x86_64.tar.gz"
cp "ladybug-$V-php$PHP-linux-x86_64/ladybug.so" "$(php-config --extension-dir)/"
echo 'extension=ladybug.so' > "$(php-config --ini-dir)/99-ladybug.ini"
```

The PHP version has to match exactly — module ABIs differ between minors and PHP refuses the
wrong one. `SHA256SUMS` is attached to the same release. liblbug is linked into these binaries,
so nothing else is needed on the machine; they are ~20 MB for that reason, and because [only the
static linkage avoids the `INSTALL` crash](#ladybugdb-extensions). Debug builds of PHP are not
covered.

The prebuilt macOS archives (`macos-arm64`) end with release 0.11.0. Releases 0.12.0 and
0.13.0 have no prebuilt archives at all. macOS stays supported. To
install the extension on macOS, use [PIE](#pie), or
[build it from source](#3-from-source):

```bash
git clone https://github.com/crazy-goat/ladybug-php && cd ladybug-php
bash tools/fetch-liblbug.sh 0.24.1 --static && make ext-static
cp ext/modules/ladybug.so "$(php-config --extension-dir)/"
echo 'extension=ladybug.so' > "$(php-config --ini-dir)/99-ladybug.ini"
```

The build needs `phpize` and a C toolchain.

### 3. From source

```bash
git clone https://github.com/crazy-goat/ladybug-php && cd ladybug-php
make liblbug && make ext                  # dynamic, ~90 KB
bash tools/fetch-liblbug.sh 0.24.1 --static && make ext-static   # or self-contained
```

See [Building the native extension](#building-the-native-extension) for the configure options.
On Linux prefer `ext-static`: a dynamically linked extension crashes on `INSTALL` whenever
another extension carrying libstdc++ is loaded.

### Which one

|  | needs | speed | `INSTALL` safe on Linux |
|---|---|---|---|
| FFI | `ext-ffi` + liblbug on disk | baseline | yes, handled by the connector |
| prebuilt binary | matching PHP version, NTS | fastest | yes, linked statically |
| PIE | toolchain + liblbug on disk | fastest | with `--enable-ladybug-static` |
| built from source | phpize, C toolchain, 80 MB archive | fastest | with `--enable-ladybug-static` |

Without a `libraryPath`, `ConnectorFactory` picks the extension when it is loaded and falls back
to FFI otherwise, so
adding the extension to an existing install changes nothing but the throughput. Do not force
`connector: 'ffi'`, or set a `libraryPath`, in a process that has the extension loaded — that puts two copies of liblbug
in one address space.

### PIE

The extension is also published as its own PIE package, because PIE requires an extension's
Composer name to differ from any regular package's and reads only a repository root — so
[crazy-goat/ladybug-ext](https://github.com/crazy-goat/ladybug-ext) is generated from `ext/` on
every release:

You do not need a checkout of this repository. Run these commands in an empty directory:

```bash
# Download the script of this release, read it, then run it.
curl -fsSL --create-dirs -o tools/fetch-liblbug.sh \
  https://raw.githubusercontent.com/crazy-goat/ladybug-php/v1.0.0/tools/fetch-liblbug.sh
less tools/fetch-liblbug.sh
bash tools/fetch-liblbug.sh 0.24.1 --static   # unpacks into ./lib
pie install crazy-goat/ladybug-ext --enable-ladybug-static --with-liblbug="$PWD/lib"
```

It still compiles, so it needs the toolchain and liblbug on disk like option 3 — what it saves is
knowing phpize, configure and where the INI goes. `make mirror-ext` builds that package here.

## License

MIT, matching LadybugDB.
