# Changelog

## [3.14.1]

### Fixed

- **A header that repeats a name keeps every column.** CSV, XLSX and ODS rows are keyed by
  the header, so in `id,name,name` the second `name` overwrote the first and its values were
  lost without an error – common in spreadsheet exports. A later occurrence of a name now gets
  the lowest free suffix: `name_2`, `name_3`… (`a,a,a_2` reads as `a`, `a_3`, `a_2`; a name
  written in the file is never renamed). Headers without a repeated name are unchanged.

## [3.14.0]

### Added

- **EXPLAIN and EXPLAIN ANALYZE show the body of a CTE.** A query that read a CTE showed only
  `read source <cte>`: what the body did — its JOIN, ORDER BY, WHERE, the rows it read — was
  not in the result, and with EXPLAIN ANALYZE its time was hidden in the `stream` of the
  query. Every CTE a query reads — from FROM, a JOIN or a UNION branch, in that order, and
  the CTEs those read — now has a block of its own before the query, each phase named
  `<cte>.<phase>` (`spent.stream`, `spent.join`, `spent.sort`); a CTE several others read is
  listed once. The `stream` (or `join`) that reads the CTE says how it got the rows —
  `read CTE spent (in memory: JOIN, ORDER BY)`, `(streamed)` or `(collected once, replayed)`.
  EXPLAIN ANALYZE measures the body while the query reads it, so it runs once; every
  ANALYZE runs it again, also on a `Query` that ran before, and a plain EXPLAIN is always a
  plan. A CTE is known by what it is, not by its name, so a WITH nested in a UNION branch
  may reuse a name and gets a block of its own.

### Changed

- **`time_ms` in EXPLAIN ANALYZE is the phase's own work.** A phase was timed from its start
  to its end, which included the phases before it that it read from (a `sort` included its
  `stream`, a `union` its whole branch), so the times overlapped and added up to more than
  the query took. A phase is now charged only while it is the one running: phases never
  overlap, and together they take at most as long as the query. What runs outside the listed
  phases — the SELECT projection, the caller's loop — goes to the phase that pulled the row,
  or to none. `duration_pct` is each phase's share of the time of all listed phases.
  Durations are read from the monotonic `hrtime()` instead of `microtime()`, so adjusting
  the system clock during a run (NTP, a manual change) no longer distorts them.
- **`mem_peak_kb` in EXPLAIN ANALYZE is the memory of the phase, not of the process.** It was
  `memory_get_peak_usage()` of the whole PHP process when the phase ended, so it included
  everything the host already held (a long-running worker with 50 MB of other data reported
  ~56 000 KB for a query that added ~26 KB) and any peak from before the query (a 200 MB
  string freed long ago showed in every phase), and every streamed phase showed the same
  number. It is now how much the phase raised the query's memory high-water mark, in KiB,
  never negative, `null` for a phase that never ran: a streamed phase shows about 0, a phase
  that collects rows (ORDER BY, JOIN, GROUP BY, a CTE kept in memory, UNION) shows what it
  collected. It is a contribution to the peak, not the most the phase held on its own: a
  phase that reuses memory an earlier phase freed does not raise the peak again, so it
  shows less than it allocated. The values add up to the growth of the peak while phases
  ran; growth while none ran (the caller's loop) is not shown. EXPLAIN ANALYZE calls
  `memory_reset_peak_usage()` when it starts and measures from the memory in use then.
  **That reset is process-wide:** after EXPLAIN ANALYZE the host's own
  `memory_get_peak_usage()` starts from the query, and its earlier peak cannot be restored.
  Plain EXPLAIN is unchanged: memory stays `null` and the peak is not reset.
  `ExplainCollector::recordMemPeak()` is deprecated and does nothing.
- **A CTE read once by a JOIN goes through its provider, as in FROM.** It was put into the
  JOIN as the CTE's own query, so EXPLAIN could not find it. With one reference the provider
  streams it as before.

### Fixed

- **A CTE name reused by a WITH nested in a UNION branch no longer counts as a second read
  of the outer CTE.** References were counted by name across scopes, so the outer CTE was
  collected and replayed although it was read once. Results were right; memory was not.
- **EXPLAIN ANALYZE shows the phases of a UNION branch with ORDER BY or JOIN.** Such a
  branch was collected before it could be measured, so only its `union` row was shown.

## [3.13.0]

> A CTE read from `FROM` streams instead of being read into memory while the query is
> built, and a CTE referenced more than once runs once; a UNION after a UNION ALL removes
> the duplicates of every branch before it, and an FQL string chains UNIONs left to right.

### Changed

- **A CTE read from `FROM` streams.** `WITH c AS (SELECT ...) SELECT ... FROM c` read every
  row of `c` into an array while the query was built, even when nothing needed them all:
  50 000 CSV rows took about 23 MB before the first row came out. The body of a CTE runs
  now only when the outer query reads it (new internal `Stream\QueryResultStreamProvider`).
  A body without `JOIN` or `ORDER BY` streams its rows from the source file; a body with
  them returns the in-memory result it builds anyway, kept serialized and shared by every
  reference to the CTE, instead of a second copy as arrays. A CTE referenced more than
  once (`SELECT ... FROM c UNION ALL SELECT ... FROM c`, a self-join) runs once: its rows are
  collected by `InMemory::fromRows()` — serialized, in memory up to 8 MB and in a temporary
  file past it — and every reference replays them instead of parsing the file again (over
  100 000 CSV rows the two-reference UNION ALL took 9.6 MB instead of 49.8 MB and about 10 %
  longer). An error while a CTE body reads its rows (a row a function cannot take, say)
  comes when the outer query is read, not when it is built; a missing file or a bad query
  still fails the build.

### Fixed

- **A UNION after a UNION ALL kept the duplicates of the branches before it.**
  `A UNION ALL B UNION C` is `(A UNION ALL B) UNION C` in SQL, so the UNION removes every
  duplicate of A, B and C; FiQueLa removed only the rows of C that A had already given, and
  `SELECT name ... UNION ALL SELECT name ... UNION SELECT name ...` over the same two users
  returned 4 rows instead of 2. Every branch up to the last UNION is deduplicated now; the
  UNION ALL branches after it are appended as they are (`A UNION B UNION ALL C` keeps the
  rows of C). An FQL string chained them from the right as well — the statement after a
  UNION took the UNIONs that followed it, `A UNION ALL (B UNION C)` — so it could differ
  from the same chain built with `->unionAll()->union()`. It is read left to right now,
  the same as the fluent chain; a branch that opens its own `WITH` keeps the UNIONs after
  it, which may read its CTEs.

## [3.12.0]

> CSV, XLSX and ODS exports have every column of the rows, not only those of the first row;
> XLSX and ODS write text as text, never as a formula; CSV writes booleans as `true` and
> `false`; REGEXP reads a pattern as written and throws for one it cannot use.

### Changed

- **REGEXP takes only `/pattern/flags` as delimited.** Any pattern that started and ended with
  the same character was read as delimited by it. With a letter or digit at both ends PCRE
  refused the delimiter and the pattern matched nothing without an error: `REGEXP "sales"`
  did not match "sales report", and `NOT REGEXP "sales"` returned every row. With any other
  character it matched too much: `REGEXP ",r,"` matched "New York" (the pattern `r`) and
  `REGEXP "#price#"` matched "price". Only slashes delimit now (`/^h/i`, as before); any
  other pattern is put in slashes, and a slash in it that is not escaped yet is escaped
  (`a/b` matches "a/b").
- **REGEXP and NOT REGEXP throw for a pattern they cannot use.** A pattern that is not valid
  (`(abc`) or that PCRE cannot finish (the backtracking limit) was no match, so NOT REGEXP
  returned every row. They throw `InvalidArgumentException` naming the pattern and PCRE's
  error now.
- **CSV writes a boolean as `true` or `false`.** `fputcsv()` wrote `true` as `1` and `false` as
  an empty field, the same as null, so a `false` could not be told from a missing value.

### Fixed

- **CSV, XLSX and ODS exports took their columns from the first row.** A column that only a
  later row had was left out of the file without an error: JSON `{"a":1}` then
  `{"a":2,"later":"x"}` exported `INTO csv(out.csv)` had no `later`. The header has the
  columns of every row now, in the order they first appear; a row without a column has an
  empty cell in it. The writers keep the rows (serialized, in `php://temp`: in memory up to
  2 MB, then in a temporary file) and write the file when they close, so a CSV is written to
  its target on `close()` and not in parts while the rows come (new internal
  `Stream\Writers\RowSpool`).
- **XLSX and ODS exports wrote text starting with `=` as a formula.** OpenSpout's
  `Cell::fromValue()` makes a formula cell of such text, so `=HYPERLINK("…")` from a source
  file became a working link in Excel, and the ODS file was not valid XML. Text, column names
  included, is written as a text cell.

## [3.11.0]

> Fixes for queries that gave a wrong result without an error, or ran code they should not:
> the function registry cache is a JSON file that is never run, a SELECT alias in WHERE
> throws instead of matching nothing, `into()` writes columns with integer keys and refuses
> XML names that would merge, and a path next to a base path is resolved as the file system
> resolves it, an absolute one included, and a failed `into()` leaves no file behind. A query
> that gave the right result before gives the same result, except as described under Changed.

### Changed

- **A SELECT alias in WHERE throws `QueryLogicException`.** WHERE runs before SELECT, so it
  cannot read a SELECT alias, as in SQL; a bare name in WHERE that was an alias read null,
  so `SELECT id, LOWER(brand) AS b … WHERE b = "lelit"` silently returned no rows, and
  `COUNT(*) AS cnt … WHERE cnt > 1` too. Such a name still reads the field of the row with
  that name, as any column, and a row without the field throws now: `WHERE cannot use "b":
  it is a SELECT alias, and WHERE runs before SELECT; repeat its expression in WHERE, or
  filter by the alias in HAVING` (for the alias of an aggregate, or of an expression holding
  one: `… it is the alias of an aggregate function, which is computed after WHERE; filter by
  it in HAVING`). HAVING reads aliases, also without GROUP BY. A source column with the same
  name as an alias is read as before; a source without a fixed set of columns (JSON, XML, …)
  decides row by row, so the error comes from the first row without the field, when the
  query runs, and a field with the value `null` counts. The check is made when the name is
  read, so a CASE branch that is not taken does not throw
  (`WHERE CASE WHEN id = 1 THEN b ELSE "keep" END = "keep"` on a row without `b` takes
  ELSE); every argument of a function is read, `IF()`, `IFNULL()` and `COALESCE()`
  included. The same for the fluent `where('b', …)`, expressions, lists and condition groups;
  the value of a fluent condition (`where('brand', Operator::EQUAL, 'b')`) is not read as an
  alias. Names are matched by the key of the row they read, with the rules of field access
  and output paths: `` `b` `` is the alias `b`, in FQL and in the fluent ``where('`b`', …)``,
  and `` `b.label` `` is the alias ``AS `b.label` ``. An output path alias (`AS info.price`)
  is not affected: `WHERE info.price` stays the path of the source. The query keeps WHERE as
  written; new internal `Conditions\SelectAliasCondition` (a fluent field),
  `ExpressionCondition::withMissingFieldErrors()` and
  `ExpressionEvaluator::withMissingFieldErrors()` (an expression).
- **The function registry cache in the system temp directory moved to a private folder.**
  Without `FunctionRegistry::setCacheDir()` and with the library folder not writable, the
  cache went to `sys_get_temp_dir()` itself (`/tmp`, shared by all users on Linux).
  It goes to `fiquela-<euid>` there now, created with permissions `0700`; an existing one is
  used only when it is a directory (not a symlink) of the current user that neither group
  nor others may write, otherwise the registry is built from the neon files every time.
  A cache folder must be writable itself now: a writable cache file in a read-only folder
  is no longer used.
- **`INTO` needs hard links in the target's folder.** The target is created with `link()`
  from a temporary file in the same folder (see Fixed). Where `link()` is disabled
  (`disable_functions`) or the file system has no hard links (FAT, exFAT, some network and
  FUSE file systems), `INTO` throws `UnableOpenFileException` naming `link()` and writes
  nothing. A `file://` URL is the path PHP opens for it (`file://localhost/data/out.csv` is
  `/data/out.csv`; one with another host is not written); a target that is a stream
  (`into('csv("php://output")')`, a stream wrapper such as `s3://`) is written directly, as
  before: it is refused as existing only when the stream can tell, and a failed export
  leaves in it what was written.
- **The function registry cache needs `ext-posix` and is not used on Windows.** Without the
  owner of the cache file it cannot be trusted, so the registry is built from the neon files
  in every process there. `ext-posix` (`posix_geteuid()`) is now in `suggest`. Reading the
  cache loads every function class it lists, to check it.
- **`Interface\Writer::write()` takes `array<int|string, mixed>`** (it was documented as
  `array<string, mixed>`): every writer names a column with an integer key by the key as
  text.

### Fixed

- **The function registry cache ran any file of its name.** The cache was PHP code loaded
  with `include`, and a file `fiquela-functions.compiled.php` newer than the neon sources
  was included without a check, so whoever could write to the cache folder (the shared temp
  directory) ran code in the next process that bootstrapped the registry. The cache is data
  now: `fiquela-functions.cache.json`, read with `json_decode()` and used only when its
  version, its source list and its map of upper-cased names to class names, in the order
  the sources register them, are what the registry writes; anything else means a build from
  the neon files. The PHP file of 3.10.0
  and older is never read and can be deleted. A cache file is read only when it is a regular
  file (not a symlink) owned by the current user that neither group nor others may write,
  and the file read is the file checked; without `ext-posix` and on Windows, where the owner
  cannot be checked, there is no cache. Once the file is trusted, every class it lists must
  be what `register()` accepts under that name (a scalar or an aggregate function, not both,
  whose `name()` is the name), otherwise the registry is built from the neon files too. The
  classes are checked and added one by one in the order the sources registered them, so a
  `name()` that asks the registry (`FunctionRegistry::has('COUNT')`) sees the functions it
  saw when the neon files were read, and never starts another bootstrap. A class written
  with a leading backslash (`\App\Fn`) is registered and cached as `App\Fn`. The cache is
  written to a temporary file in the same folder and renamed over the old one, so no
  process reads a half-written file and a symlink in its place is replaced instead of
  written through (it overwrote the file it pointed to).
- **`into()` dropped columns with integer keys.** It passed only string keys to the writer,
  so a CSV read with `useHeader: "0"` (keys 0, 1, …) was written as empty rows (`[[], [],
  …]`). Every column is written now, named by its key as text: JSON and NDJSON write objects
  with the keys `"0"`, `"1"`, … (not arrays), CSV, XLSX and ODS the header `0,1,…` (text
  cells in a spreadsheet), and a row with string and integer keys is written whole. The XML
  writer names the row's columns as elements instead of `<item>` list entries; a name that
  does not start with a letter or `_` gets the prefix `field_`, so the column `0` is
  `<field_0>`. Two keys of one element that get the same XML name (`0` and `field_0`,
  `a b` and `a_b`, attributes too) would read back as one field, so such a row throws
  `InvalidArgumentException` naming both keys before any of it is written. WHERE, ORDER BY
  and SELECT read such columns (`` WHERE `2` != "x" ``,
  `` ORDER BY `3` ``, `` SELECT `1`, `3` ``), now covered by tests.
- **An absolute path was joined to the base path.** With a base path `/b`,
  `json(/b/products.json)` was looked up as `/b/b/products.json`: a source inside the base
  threw `PathNotFoundException`, one outside it was reported as missing instead of outside,
  lint reported `file-not-found` for both and `file-outside-base` never, and
  `INTO csv(/elsewhere/out.csv)` was written to `/b/elsewhere/out.csv` without an error,
  creating the folders on the way. An absolute path is taken as written now and must lie
  inside the base like a relative one (`PathOutsideBaseException` and `file-outside-base`
  otherwise); an absolute INTO target inside the base is written where it points. A path
  written through a symlink of the base, or the base given as one, resolves the same.
- **`..` after a symlink was removed as text.** With a base path, `..` was taken off the
  path before it was resolved, so with `shortcut` a link to `current/products`,
  `shortcut/../data.json` read `data.json` next to `shortcut` instead of
  `current/data.json`. The file system resolves the path now, each `..` after the symlink
  before it, for relative and absolute paths, and the result must lie inside the resolved
  base. A file that does not exist yet (an INTO target) is resolved part by part in the same
  order, a part that does not exist being a folder the write creates: with `linked` a link
  to `real/nested`, `missing/../linked/../out.csv` is `real/out.csv` whether or not
  `missing` exists. The path checked against the base is the path handed to the writer,
  without symlinks. Paths without a symlink before `..`, and queries without a base path,
  are unchanged.
- **INTO wrote through a symlink to a missing file outside the base path.** A target that
  did not exist was checked as its nearest existing folder, so with base path `/b` and
  `/b/out.csv` a symlink to `/elsewhere/new.csv`, `INTO csv(out.csv)` passed the check and
  created `/elsewhere/new.csv`. A symlink to something that does not exist (yet) is
  followed now, to where writing through it would create the file: outside the base it
  throws `PathOutsideBaseException`, inside the target is the file it points to. A source
  that is such a symlink is outside or not found the same way, and a symlink loop is
  refused as outside.
- **A failed `into()` left a complete-looking file that blocked the next export.** The writer
  was closed in a `finally` block, also after an error while reading or writing a row, so
  the target kept the rows written so far as valid JSON or closed XML, and the corrected
  query on the same path threw `FileAlreadyExistsException`. The rows go to a hidden
  temporary file in the target's folder now (`.fiquela-<random>.tmp`), and the target
  appears only after every row is written and the writer is closed. It is created with
  `link()`, which in one step refuses a target that exists, so a file another process
  created meanwhile is never replaced (`FileAlreadyExistsException`). On an error the
  original exception is passed on, and the temporary file and the folders this export
  created (when empty) are removed. Rows still stream to the file, and an existing target
  is still refused before anything is written. The target's path is resolved as the file
  system resolves it, each `..` after the part before it, and the temporary file, the
  folders and the target are made there (`missing/../existing/out.csv` is
  `existing/out.csv`); the folders are created one by one, and only those this export
  created are removed. The file query `into()` returns names the file written: the target
  as given, or the path of the file written when the target has a `..` or is a `file://`
  URL. A target that names a folder (`out.csv/`, `exports/..`) throws
  `UnableOpenFileException` before anything is written, and an error names the target, not
  the temporary file.
- **The JSON, NDJSON, CSV, XLSX and ODS writers left out what they could not write.** The
  NDJSON writer skipped a row `json_encode()` could not encode (invalid UTF-8) and ignored
  a failed or partial `fwrite()`, so an export with such a row in the middle succeeded
  without it; a target it could not open was written as nothing, without an error. The
  JSON writer wrote nothing when the rows could not be encoded. Both throw now:
  `UnexpectedValueException` with the JSON error for a row that is not valid JSON (NDJSON
  names the row), and
  `UnableOpenFileException` for a target that cannot be opened or data not written whole,
  so the export fails and leaves no file. A nested value whose JSON fails (`INF`, text that
  is not UTF-8) was an empty cell in CSV, `FALSE` in XLSX and `TRUE` in ODS, and text that
  is not UTF-8 an empty cell in XLSX and ODS; these writers throw
  `UnexpectedValueException` now, naming the row and the column.
- **The CSV, XML, XLSX and ODS writers wrote what fit on a full disk, without an error.**
  `\XMLWriter::openUri()` does not report a failed write, so the XML writer left a file cut
  short, and `into()` created the target from it. It writes the XML with `fwrite()` now, in
  parts of about 64 KB and the rest on `close()`, and a part not written whole throws
  `UnableOpenFileException` (so does every later write and the close: the file is
  incomplete). A target it cannot open throws `UnableOpenFileException` (it was a PHP
  `Error`), and `close()` closes the file (it stayed open until the writer was destroyed).
  OpenSpout copies the finished XLSX or ODS archive into the file without checking the
  copy, so a full disk left the file empty or cut short; `close()` checks that the file
  opens as a consistent ZIP archive now and throws `UnableOpenFileException` otherwise. The
  CSV writer took a last row written in part as written; it collects the rows in memory
  and writes them as the XML writer does now (the file is the same, written faster).
- **The XML writer wrote files that are not XML.** Text and attribute values went to the
  file as they were, so a value that was not valid UTF-8 (a windows-1250 CSV read without
  its encoding), or held a control character other than tab, line feed and carriage return,
  U+FFFE or U+FFFF, gave a file no XML parser reads; an object that could not be written as
  JSON was written as empty text. Such a row throws `UnexpectedValueException` now, naming
  the element or attribute (and the character), before any of it is written, and the
  export leaves no file. Each value is turned into text once, and the text that was
  checked is the text written (a `Stringable` is called once); the row itself is only read.
- **A drive letter followed by a backslash (`C:\data\a.json`) was a relative path** in
  `FileQueryPathValidator`; only `C:/data` was absolute. Both are absolute now, with the
  drive letter upper-cased.

## [3.10.0]

> JOIN ON takes a whole condition as WHERE does: the sides of `=` in either order, any
> operator, AND/OR, literals and expressions, with keys compared as `=` and `==` compare
> them. RIGHT and FULL JOIN return the rows they should, `SELECT *` returns the FROM
> source once, and clashing aliases throw instead of giving wrong columns.

### Added

- **JOIN ON takes a whole condition, as WHERE does.** `ON pr.productId = p.id AND
  pr.currency = 'CZK'`, `ON p.price > pr.limit`, `ON LOWER(c.code) = p.category`,
  `ON p.id IN (pr.a, pr.b)`, parentheses, OR and XOR. It took a single `column = column` and
  read every other condition wrongly without an error: another operator (`>`, `!=`) matched
  only rows with equal keys, so nothing; a literal (`pr.currency = 'CZK'`) or an expression
  (`pr.productId + 0`) was looked up as a column name, so nothing; `AND` was a parse error.
  `JoinClauseNode::$on` is a `ConditionGroupNode` now (`withOn()` takes one); the lint rule
  `mixed-and-or` covers ON as well. Every top-level `AND` part that compares an expression
  of the joined table with one of the tables before it by `=` or `==` is looked up in the
  hashmap (several such parts make one key); the rest is evaluated for each pair those
  return. Without such a part every left row is compared with every right row, which EXPLAIN
  notes (`…, every pair of rows compared`). New internal `Results\JoinCondition`.
- **Fluent `on()` takes a whole condition, and adds to it.** `on('p.id = pr.productId AND
  pr.currency = "CZK"')` parses the condition as in FQL; the three-argument form still
  compares two columns (`on('id', Operator::EQUAL, 'user_id')`), now also an expression
  (`on('LOWER(code)', …)`). A further `on()` joins the condition by AND instead of
  replacing it. `Interface\Query::on()` is `on(string|ConditionGroupNode $leftKey,
  ?Operator $operator = null, ?string $rightKey = null)`: the parameters keep their names,
  so `on(leftKey: …, operator: …, rightKey: …)` still works; a whole condition takes no
  other argument (`JoinException` otherwise).
- **Lint rule `duplicate-alias` reports a JOIN alias used twice** – by FROM and a JOIN, or by
  two JOINs; span: the second alias.

### Changed

- **`SELECT *` returns the FROM source once.** With a FROM alias the row held the source's
  columns twice, nested under the alias and flat (`{"p": {"id": 1, …}, "id": 1, …,
  "pr": {…}}`); now it is the flat columns followed by each joined row under its alias
  (`{"id": 1, …, "pr": {…}}`), as without the alias. `p.name` and `p.*` still read through
  the alias. The same holds for a query without SELECT.
- **A column without a prefix in ON belongs to the table the comparison leaves for it.**
  The tables are told apart by the alias a column starts with (the JOIN alias, or the FROM
  alias and earlier JOIN aliases), once for the whole condition: a comparison means the
  same in a key, under OR or in parentheses. An operand without a prefixed column belongs
  to the other table than the other operand (`ON u.id = user_id` and `ON user_id = u.id`
  both compare `users.id` with `orders.user_id`); with no prefix on either side, the first
  belongs to the tables before the join and the second to the joined table, as before
  (`ON id = user_id`). Any other column without a prefix (compared with a literal, or in an
  operand mixing both tables) belongs to the tables before the join, as in WHERE. A
  backticked path is one key, as in WHERE: `` `pr`.productId `` is the column `productId`
  of `pr`, `` `pr.productId` `` a key with a dot (ON read them the other way round).
- **NULL matches nothing in an `=` or `==` between the two tables**, wherever it stands in
  ON: a value NULL, missing or an empty string (for `=` also the strings `null` and `NULL`,
  which `=` reads as NULL), as in SQL. Every other comparison evaluates as in WHERE
  (`ON p.k IS NULL AND pr.k IS NULL` matches).
- **A join alias that clashes throws.** A JOIN alias used by FROM or by another JOIN
  (`AliasException`), a JOIN alias that is a field of the rows it joins to
  (`JoinException`, the right row overwrote the field) and a FROM alias that is a field of
  the source (`AliasException`, the alias hid the field) silently gave wrong columns.
- **A JOIN without ON throws `JoinException`** when the query runs (`JOIN AS pr has no ON
  condition`); it returned no rows (INNER) or NULL columns (LEFT). EXPLAIN still shows
  `[No Condition]`.
- **The joined row, `SELECT *` and `SELECT alias.*` keep integer keys** (`array_merge()`
  renumbered them: `{"5": "five"}` came out as `{"0": "five"}`).

### Fixed

- **The sides of ON had to be written in a fixed order.** `ON pr.productId = p.id` (the
  joined table first) looked up `p.id` in the joined rows and matched nothing: INNER JOIN
  returned no rows, LEFT JOIN NULL columns. The same for the fluent `on('pr.productId',
  Operator::EQUAL, 'p.id')`, a second JOIN referring to an earlier one, and a JOIN of a CTE.
- **RIGHT JOIN swapped the tables.** It put the right table's columns at the top of the row
  and the left table under the JOIN alias, so `p.name` and `pr.price` were NULL in every
  row. The left table now stays at the top and the right one under its alias; the right rows
  no left row matched come after the others, with NULL columns of the left tables. The
  joined table is the one kept in memory, as for the other joins.
- **RIGHT and FULL JOIN dropped right rows whose key is NULL or missing.** They are returned
  as unmatched rows now.
- **Keys did not match as `=` and `==` compare them.** `=` coerces as in WHERE: `"1"`, `1`,
  `1.0` and `"01"` match, and so do `true` and `2`, `false` and `"0"`, `"1."` and `1`, or
  arrays with the keys in another order, which the hashmap kept apart; `==` compares types,
  so the string `"NULL"` matches `"NULL"` (it was dropped as NULL) and `"1"` does not match
  `1`. A key value that equals values of different kinds is compared one by one with the
  rows it can match: `false` with those whose value is 0 or an empty array, and `true`, a
  float beyond 2^53 or an array holding NULL or a boolean with every row of the other table.
- **A row without a match got NULL only for the fields of the first row of the other
  table.** JSON, XML and YAML rows can have different fields; an unmatched LEFT or FULL JOIN
  row gets NULL for every field any right row has, an unmatched RIGHT or FULL JOIN row for
  every field any left row has.
- **`FROM json(a.json) AS p` threw** *Cannot use alias "p" without any selected field*: a
  file without a path inside it set no FROM, so the alias went to SELECT. Its FROM is the
  whole file now, as with `json(a.json).* AS p`.

## [3.9.0]

> Sorted and joined results take a fraction of the memory: their rows wait serialized in a
> temporary stream instead of PHP arrays, and ORDER BY … LIMIT drops the rows that cannot
> make it before they enter the heap. The rows OFFSET skips are never restored. Two JOIN
> bugs fixed.

### Changed

- **Collected results keep their rows serialized.** `Query::execute()` still collects a
  sorted or joined result into `Results\InMemory`, but the rows now wait serialized in a
  temporary stream (`php://temp`: 8 MB in memory, then a file in the system temp directory)
  and are restored one at a time on every iteration. Peak memory over 100 000 rows:
  JSON 280 → 13 MB, CSV with two sort keys 136 → 22 MB, a JOIN 86 → 26 MB; 30 000 XML
  rows 382 → 9 MB. It costs about 4–8 ms per MB of serialized rows (the 100 000-row queries
  measured got 20–360 ms slower). `count()` does not read the rows; every further pass
  restores them again (50–90 ms per 100 000 rows). New internal `Results\InMemory::fromRows()`.
  The iterator of such a result is a generator, not an `ArrayIterator`; a serialized
  `InMemory` carries its rows, not the stream.
- **ORDER BY without LIMIT buffers the rows serialized**, in a temporary stream with the same
  limits; only the sort keys (per ORDER BY column), byte offsets and the permutation stay in
  memory. Read with `execute(Results\Stream::class)` or as the right side of a JOIN, the sort
  holds the keys plus at most 8 MB.
- **ORDER BY … LIMIT drops rows before the heap.** A row is compared with the worst row kept
  and dropped unless it beats it; heap entries are packed `[key, sequence, row]`, and above
  1 000 kept rows the rows are kept serialized. 300 000 rows: LIMIT 10 874 → 692 ms,
  LIMIT 10 000 17 → 7 MB and 1.6 → 0.8 s. Ties still keep the earlier row. When `<=>` does
  not order the keys of one column consistently (NULL, 0, negative numbers, strings and
  arrays mixed), which rows make the LIMIT can change, as it already differed from a full
  sort.
- **ORDER BY with OFFSET does not restore the rows OFFSET skips.** The heap gives the row
  that sorts last first, so only the rows after OFFSET are extracted and unserialized
  (`BoundedSortHeap::drain($skip)`); the skipped ones are freed with the heap. Without
  LIMIT, the full sort does not read the skipped rows back from its temporary stream.
  OFFSET is still applied in one place, so EXPLAIN ANALYZE shows the same row counts.
  300 000 CSV rows, measured in one run: LIMIT 100 OFFSET 100 000 3.4 → 1.7 s and
  166 → 64 MB, LIMIT 10 000 OFFSET 100 000 3.5 → 1.8 s and 182 → 71 MB, OFFSET 100 000
  without LIMIT 2.1 → 2.4 s and 371 → 64 MB. Skipping the rows saves 0.3–1.0 s of that
  for 100 000–200 000 skipped rows; the heap still holds OFFSET + LIMIT rows while it is
  filled, so it does not lower the peak memory.

### Fixed

- **Several JOINs in one query** shared one hashmap, so each join matched against the right
  rows of all of them: `INNER JOIN b … INNER JOIN c …` returned rows with NULL columns of `b`
  and duplicates. Every join builds its own hashmap now.
- **A `Results\Stream` with a JOIN read twice** returned every joined row twice on the second
  pass, because the hashmap of the right side was never emptied.

## [3.8.0]

> Expressions as in SQL: parentheses, a unary minus, and aggregates inside expressions, in
> HAVING and ORDER BY. Queries that returned a plausible but wrong result without an error
> now fail or warn, and the formatter keeps comments.

### Added

- **Parentheses in expressions.** `(price - cost) * 1.21`, `a / (b * c)`,
  `ROUND((a + b) / 2, 1)` in every clause. In WHERE, HAVING, ON and CASE WHEN the token after
  the `)` tells an operand from a group of conditions: `(price - 100) > 0` compares an
  expression, `(a = 1 OR b = 2)` stays a group. New `Sql\Ast\Expression\ParenthesizedNode`,
  whose span covers the parentheses (`ParenthesizedNode::unwrap()` strips them). FqlPrinter
  and SourcePrinter keep the parentheses as written, and a tree built without them gets the
  ones precedence needs (`(a + b) * c`, `a - (b - c)`) instead of throwing
  `UnprintableNodeException`.
- **Unary minus.** `-price`, `-(a + b)`, `-SUM(price)`; NULL stays NULL. New
  `Sql\Ast\Expression\UnaryMinusNode`. A minus before a number is part of the number, now
  also after `*` (`price * -1` was a parse error) and with a space between (`- 5`).
- **Arithmetic in CAST, IN and BETWEEN.** `CAST(price * 1.21 AS INT)`, `id IN (a + 1, 3)`,
  `price BETWEEN 50 * 2 AND 300 - 1`; they took a single term before.
- **Aggregates inside expressions, in HAVING and ORDER BY.** `ROUND(AVG(price), 2)`,
  `SUM(price) / COUNT(*)` and `CASE WHEN COUNT(*) > 1 …` in SELECT, `HAVING COUNT(*) > 1`
  without an alias (also for an aggregate the SELECT does not have, `HAVING SUM(price) > 500`)
  and `ORDER BY MAX(price) DESC` failed with *Aggregate function … cannot be evaluated
  row-by-row*. The grouping phase now computes them together with the SELECT aggregates,
  under hidden keys of the group's row that never reach the result; an aggregate the SELECT
  already has (`COUNT(id) AS n` and `HAVING COUNT(id) > 0`) is computed once. Without
  GROUP BY such a query is one group, as with an aggregate SELECT field. An aggregate in
  WHERE is still an error. The fluent `having('SUM(price * 2)', …)` works the same way. New
  `Sql\Runtime\AggregateCall`.
- **Lint rule `mixed-and-or`** (warning). FQL joins the conditions of a group from left to
  right, so `a OR b AND c` means `(a OR b) AND c`, while SQL reads `a OR (b AND c)`. The rule
  reports AND after OR (and AND or XOR after a looser operator) in one group without
  parentheses; `a AND b OR c` reads the same in both and is not reported. Span: the
  conditions of the group; params `operator` and `after` (`AND`, `OR`). How conditions are
  evaluated does not change.
- **The formatter keeps comments.** `SqlFormatter::format()` writes every comment of the
  query next to the line it belonged to: a comment on its own line stays on its own line
  before the clause or SELECT field that follows it (after the query when nothing follows),
  a comment after code goes to the end of that clause's or field's line, after the field's
  comma. A comment inside a clause (`WHERE a = 1 /* x */ AND b = 2`) moves to the end of the
  clause's line. CTE bodies, subqueries and UNION parts keep their own comments.
  `formatStatement()` (an AST without the source) is unchanged.

### Changed

- **A repeated clause is a parse error.** `WHERE a = 1 WHERE b = 2` silently replaced the
  first WHERE, and so did a second FROM, GROUP BY, HAVING, ORDER BY, LIMIT, OFFSET (also an
  OFFSET next to `LIMIT n, m`) or INTO. `ParseException` with kind `duplicate-clause`, the
  clause in param `clause` and the span of the second keyword (`Duplicate WHERE clause: a
  query has only one (join the conditions with AND or OR)`).
- **Text after the end of the query is a parse error.** `SELECT … LIMIT 1 )` ignored the
  stray `)`; context `statement (after the end of the query)`.
- **DESCRIBE takes only a source.** `DESCRIBE json(a.json) WHERE id = 1` and
  `DESCRIBE … LIMIT 2` described the whole source and ignored the clause; now they fail with
  kind `unsupported-syntax`.
- **GROUP BY a SELECT alias groups by the alias's expression.** `SELECT LOWER(name) AS n …
  GROUP BY n` looked for a column `n`, which the source does not have, so every row fell into
  one group; it groups by `LOWER(name)` now. An alias wins over a source column of the same
  name, as in ORDER BY and HAVING. Grouping by the alias of an aggregate throws
  `QueryLogicException` (`GROUP BY cannot use "n": it is the alias of an aggregate
  function`).

## [3.7.0]

> Reads Apache Parquet files: `FROM parquet(orders.parquet).*`, in pure PHP or natively with the
> `flow-php/arrow-ext` extension. Needs the optional `flow-php/parquet` package and PHP 8.3+;
> FiQueLa itself still runs on PHP 8.2.

### Added

- **Parquet reader.** `parquet(file.parquet)` in FQL, `Provider::fromFile('data.parquet')`,
  `Provider::fromFileQuery('parquet(data.parquet).*')` and `Format::PARQUET` read a Parquet file
  through [`flow-php/parquet`](https://flow-php.com/documentation/components/libs/parquet/), row by
  row. Every row is one record keyed by the root column names; `LIST`, `MAP` and `STRUCT` columns
  are arrays, so `SELECT address.city` and the other dot paths work. The path after the file
  (`.*`) selects nothing: the rows are always the root. New `Stream\Parquet` (with
  `Stream\ParquetProvider`). Read only: `INTO parquet(...)` throws
  `Format "parquet" does not support writing`.
- **Native or pure PHP reading.** The package uses the native `arrow` extension
  (`pie install flow-php/arrow-ext`) when it is loaded and its pure PHP implementation otherwise;
  FiQueLa queries are the same either way and the engine cannot be chosen. On 1,000,000 rows
  (Apple M4 Pro, PHP 8.5, Snappy) the extension reads 11–17× faster than pure PHP and 3–10×
  faster end to end through FiQueLa (`SELECT COUNT(*)` 6.3 s → 1.2 s), with about 8 MB instead
  of 75 MB peak memory. Both engines return the same rows.
- **Temporal values as strings**, like XLSX and ODS dates, also inside nested columns: `DATE` as
  `2024-01-15`, `TIMESTAMP` (and legacy `INT96`) as ISO 8601 — `2024-01-15T10:20:30+00:00`, with
  microseconds (`2024-01-15T10:20:30.123456+00:00`) when there are any — and `TIME` as `10:20:30`
  (`23:59:59.500000` with a fraction). Other values come as the package returns them: `DECIMAL`
  as float, `UUID`, `JSON` and unsigned 64-bit integers as strings.
- **`MissingDependencyException`.** Opening a Parquet file without `flow-php/parquet`, or on PHP
  8.2, throws it with rule `missing-dependency` and params `format`, `package` and `php`
  (`Reading Parquet files requires PHP 8.3.0 or newer (running 8.2.31) and the
  "flow-php/parquet" package.`). `Parquet::isAvailable()` checks it in advance. A file that is
  not Parquet throws `UnableOpenFileException` (`Unable to open Parquet file "…": …`).

### Changed

- **Composer.** `flow-php/parquet` and `ext-arrow` are listed under `suggest`; `flow-php/parquet`
  is a dev dependency, so the development platform (`config.platform.php`) is PHP 8.3. The
  library still requires PHP 8.2+. Contributors on PHP 8.2 install with
  `composer install --ignore-platform-req=php` (as CI does); the Parquet tests are skipped there.

## [3.6.1]

> Removes the local documentation. The documentation lives only at
> [docs.fiquela.io](https://docs.fiquela.io).

### Removed

- **Local documentation in `docs/`.** The Markdown guides (opening files, fluent API, FQL,
  fetching data, query life cycle, inspection and benchmarking, editing queries) and the API
  reference are removed from the repository and from the Composer package. They duplicated
  the online documentation, which the README already links to. No code changes.

## [3.6.0]

> A SELECT alias with a dot nests the value in the result row (`AS VARIANTS.VARIANT[]`), and
> `INTO xml(...)` writes nested values as elements instead of JSON text, with valid element
> names.

### Added

- **Nested aliases.** An unquoted dot in a SELECT alias nests the value in the result row,
  and a trailing `[]` makes it a list: `COLLECT_OBJECT(code, size) AS VARIANTS.VARIANT[]`
  yields `['VARIANTS' => ['VARIANT' => [['code' => …, 'size' => …], …]]]`, in FQL, the
  fluent API (`->as('VARIANTS.VARIANT[]')`) and inner `COLLECT_OBJECT` aliases. The same path
  reads the value back (`SELECT VARIANTS.VARIANT[] FROM xml(…)`). A list stays as it is,
  `NULL` becomes `[]`, any other value a one-item list. `HAVING`, `ORDER BY`, `DISTINCT` and
  `EXCLUDE` still see the alias as written; the value is nested in the finished row, so
  `fetchAll()` and every `INTO` format get the nested row. Backticks keep a literal key
  (`` AS `a.b` `` is the key `a.b`, `` AS `a.b`.c `` nests `c` under `a.b`); FqlPrinter and
  the formatter keep those backticks. Overlapping places throw: `AS a` next to `AS a.b`
  (`AliasException` when the query is built), or a path that runs into a column of
  `SELECT *` (`SelectException` per row). An invalid path (`a[].b`, `a..b`, `a.*`) throws
  `AliasException` (`Invalid alias "a[].b": [] is allowed only at the end`). New
  `Sql\Support\AliasPath`.
- **XML attributes and text from aliases.** `@attributes` holds attributes and `value` the
  text next to them: `code AS @attributes.id` puts `id="…"` on the row element, and
  `price AS price.value, currency AS price.@attributes.currency` writes
  `<price currency="CZK">100</price>` — the shape `xml(...)` reads.

### Changed

- **`INTO xml(...)` writes nested values as elements.** An array was written as JSON text in
  one element (`<variants.variant__>[{&quot;code&quot;…}]</variants.variant__>`). Now an
  associative array is an element with child elements, a list repeats its element once per
  item (an empty list writes no element), `@attributes` and `value` become attributes and
  text — the reverse of how `xml(...)` reads a file, so an exported file reads back with the
  same paths. The JSON, NDJSON, CSV, XLSX and ODS writers are unchanged (CSV and spreadsheets
  keep a nested value as JSON text in the cell).
- **Unquoted aliases with a dot or `[]` are paths.** `AS a.b` gave the flat key `a.b`; it is
  nested now. Write `` AS `a.b` `` for the flat key. Selected columns without an alias keep
  their names (`SELECT info.code` still yields `info.code`), and so do source columns whose
  name contains a dot. In CSV, XLSX and ODS a nested alias is one column named after its first
  segment, with the nested value as JSON: `AS variants.variant[]` was the column
  `variants.variant[]` holding `[{…}]`, now it is the column `variants` holding
  `{"variant":[{…}]}`. Use `AS variants` for the list itself, or backticks for the old name.
- **Aggregate aliases lose their backticks in the result key**, as expression aliases already
  did: fluent `->sum('price')->as('`a b`')` yields `a b`, not `` `a b` ``.

### Fixed

- **Invalid XML element names.** `INTO xml(...)` turned each byte of a multi-byte character
  into `_` and kept `:`, so `` `stock:Horný sklad` `` became `<stock:Horn___sklad>` — a
  namespace prefix that is never declared, which namespace-aware parsers reject
  (`Namespace prefix stock on Horn___sklad is not defined`). Names now follow XML 1.0: letters
  with diacritics stay, every character that may not appear in a name (space, `:`, `/`, …)
  becomes `_`, and `field_` is prepended when the name does not start with a letter or `_`
  (`<stock_Horný_sklad>`). Attribute names follow the same rules.

## [3.5.1]

> Fixes functions, `CASE`, arithmetic, `GROUP BY` and `ORDER BY` over a backticked column
> such as `` `variant:Rozmer uteráku` ``, which returned `NULL`.

### Fixed

- **Functions over a backticked column returned `NULL`.** In FQL,
  ``SELECT CONCAT(name, ": ", `variant:Rozmer uteráku`) AS label`` gave `NULL` in every
  row, as did any function, `CASE` or arithmetic whose argument is a backticked column
  with a colon, space, diacritics or a keyword name (`` LOWER(`a b`) ``,
  `` UPPER(`group`) ``). `ORDER BY` and `GROUP BY` over such an expression did not sort or
  group. The SQL builder writes each `SELECT` / `GROUP BY` / `ORDER BY` expression back
  to FQL for the fluent API, which parses it again, and the column lost its backticks on
  the way. The parse failed and the whole call was read as one missing column. The same
  happened to a string literal containing `"` (`CONCAT(name, ' "x"')`) and to a
  `COLLECT_OBJECT` alias with a space. Columns, strings and aliases are now quoted so they
  parse back. Result keys of unaliased expressions are unchanged (`` UPPER(`a:b`) `` is
  still `UPPER(a:b)`). A `SELECT`, `GROUP BY` or `ORDER BY` expression that cannot be
  parsed back now throws `QueryLogicException` (`Cannot rebuild expression "…"`) instead
  of returning `NULL`. The top-level column alone (`` SELECT `variant:Rozmer uteráku` ``)
  worked before and is unchanged.

## [3.5.0]

> Fixes: `UNION` keeps all rows in memory, `CAST(… AS DECIMAL)` works again, custom
> functions register in every bootstrap with a cache, `where()` after `having()` targets
> `WHERE`, result `min()` / `max()` / `avg()` return `null` for an empty set, and fluent
> `where()` / `having()` accept SQL expressions. `ORDER BY` sorts by columns that are not
> selected or are excluded. A subquery in `FROM` is a clear parse error; use `WITH`.

### Added

- **`ORDER BY` a column that is not selected or is excluded.**
  `SELECT id FROM … ORDER BY price DESC` (fluent `select('id')->orderBy('price')`) and
  `SELECT id, price EXCLUDE price … ORDER BY price DESC` left the rows unsorted, because the
  sort read the finished row. The sort keys are computed in the projection now, from the
  output row before `EXCLUDE` (an alias or selected field takes precedence) and otherwise
  from the source row, and travel with the row to the full sort and the bounded
  `ORDER BY … LIMIT` heap, which only compare them — no extra pass over the data.
  Expressions work too (`ORDER BY price * 2`, `ORDER BY LOWER(name)`), with and without
  `JOIN`, in FQL and the fluent API. With `GROUP BY` the sort uses output columns and
  aggregates as before (an excluded aggregate alias works now). `SELECT DISTINCT` with an
  `ORDER BY` column that is not in the output throws `QueryLogicException`
  (`ORDER BY "price" is not in the SELECT DISTINCT output; select it or remove DISTINCT`).

### Changed

- **Subquery in `FROM` is a parse error.** Subqueries are supported in `JOIN` only; the
  parser accepted `FROM (SELECT …) AS s`, but the query was built wrong
  (`SELECT id FROM (SELECT id, price …) AS s` threw `Field "id" already defined`,
  `SELECT s.id …` returned the alias as a column). It now throws `ParseException`
  `Subqueries in FROM are not supported; use WITH name AS (...) SELECT ... FROM name`
  with the span of `(`, rule `syntax-error` and the new `kind` `unsupported-syntax`
  (context `FROM source`), in `FROM`, `DESCRIBE`, CTE bodies and `UNION` branches alike;
  lint reports it as a `syntax-error` issue. `SELECT * FROM (SELECT …)` worked before and
  needs rewriting as `WITH s AS (SELECT …) SELECT * FROM s`. New
  `ParseException::unsupported()`. Subqueries in `JOIN` work as before.
- **`Results` `avg()`, `min()`, `max()` return `?float`.** The return type of
  `Interface\Aggregable::avg()` / `min()` / `max()` and of `Results\InMemory` /
  `Results\Stream` is nullable now (`sum()` stays `float`); see Fixed.

### Fixed

- **`UNION` with `ORDER BY` or `JOIN` lost rows.** A query whose result is kept in memory
  (`ORDER BY` or `JOIN`, or `execute(Results\InMemory::class)`) returned only the rows of
  the last `UNION` branch: each branch numbers its rows from 0, and the in-memory result
  kept those keys, so later branches overwrote earlier ones. The in-memory result is now
  re-indexed and returns the same rows as `execute(Results\Stream::class)`.
- **Documented: `ORDER BY` / `LIMIT` after `UNION`.** In FQL, `ORDER BY`, `OFFSET` and
  `LIMIT` written after the last `UNION` belong to the last branch, not to the whole
  union (unchanged behavior). To sort or limit all rows, use
  `WITH u AS (SELECT … UNION ALL SELECT …) SELECT … FROM u ORDER BY … LIMIT …`.
- **`CAST(… AS DECIMAL)`, `NUMERIC`, `NUMBER` (regression from 3.0.0).** They threw
  `InvalidArgumentException: Unsupported type: number`. The evaluator calls
  `Functions\Utils\Cast::execute()` again, so the 2.x behavior is back for every type:
  `DECIMAL` / `NUMERIC` / `NUMBER` return a numeric value unchanged and `0` otherwise,
  `CAST(NULL AS …)` returns `NULL` (it returned `0` / `0.0` / `""` for `INT`, `DOUBLE`,
  `VARCHAR`, …), and strings are read with `Type::matchByString()` before the cast.
  Applies to FQL and to fluent `cast()`.
- **Registering custom functions in the bootstrap failed with a cache.**
  `FunctionRegistry::register()` wrote the user class into
  `fiquela-functions.compiled.php`, so the next process loaded it from the cache and
  `register()` threw `Function "X" is already registered`. The compiled cache now holds
  only the built-in functions and the `loadConfig()` sources; `register()`, `override()`
  and `unregister()` apply to the current process only (an `override()` or
  `unregister()` no longer leaks into other processes either). Registering the same
  name twice in one process still throws. Caches written by older versions are rebuilt
  on first use.
- **`where()` after `having()` added to `HAVING`.** `->having('c', …)->where('price', …)`
  produced `HAVING c > 0 AND price > 1`. `where()` and `whereGroup()` switch back to
  `WHERE` now (inside an open `WHERE` group `where()` still joins that group); `and()`,
  `or()` and `xor()` keep continuing in the clause of the last `where()` / `having()`.
- **Result aggregates over an empty set.** On a result with no rows `min()` returned
  `PHP_INT_MAX`, `max()` `PHP_INT_MIN` and `avg()` threw `DivisionByZeroError`; the same
  happened (or `0` came back) when no value of the field was numeric. `min()`, `max()` and
  `avg()` return `null` now, `sum()` still returns `0`. `min()` / `max()` skip `null` and
  missing values instead of reading them as `0` (`max()` of `-5, null, -2` was `0`, it is
  `-2` now). `Results\Stream` caches the `null` results too.
- **SQL expressions in fluent `where()` / `having()`.** The first argument of `where()`,
  `having()`, `and()`, `or()` and `xor()` was always read as a field path, so
  `where('LOWER(name)', Operator::EQUAL, 'alpha')` and `where('price * 2', …)` matched
  nothing and `having('SUM(price * 2)', …)` did not filter. An expression (function call,
  arithmetic, `CASE`, `CAST`, …) builds an `ExpressionCondition` now and evaluates like the
  same condition in FQL; the value is a literal (a quoted string is the text between the
  quotes, a backticked string is a column). A plain field path and a key the expression
  parser rejects (`my-field`, `items.0.price`, `group`) keep the `SimpleCondition` lookup
  as before, and so does a `HAVING` key that is exactly the name of a selected column.
  Aggregates in `HAVING` throw the same `QueryLogicException` as in FQL.
- **Printing expression conditions.** `ExpressionCondition::render()` (WHERE / HAVING of
  FQL queries and fluent expressions) wrote string literals in two pairs of quotes
  (`LIKE ""al%""`, `IN (""a"")`), a number on the right as a string (`> '1'`) and
  arithmetic as functions (`MULTIPLY(price, 2)`). It is written by `FqlPrinter` now
  (`LIKE 'al%'`, `price * 2 > 1`), so `(string) $query` parses back to the same query.

## [3.4.0]

> Quoted file paths in file queries: `FROM csv("./my data (2026)/products [v1].csv", delimiter: ";")`
> opens files whose path has parentheses, brackets, commas and other characters an
> unquoted path does not allow.

### Added

- **Quoted file path.** The first argument of a file query may be written in double or
  single quotes, in `FROM`, `JOIN`, `INTO` and `DESCRIBE`, in `Provider::fromFileQuery()`
  and in `new FileQuery()`. The path is taken verbatim between the quotes, including
  spaces, `\` (Windows paths), diacritics and the other quote (`'./my "best" a.csv'`);
  there are no escapes. Backticks are not path quotes. Positional and named
  parameters and the path in file work as before:
  `csv("./a (1).csv", "windows-1250", ";").items`,
  `csv("./a (1).csv", encoding: "windows-1250", delimiter: ";").items`. Unquoted paths
  keep working unchanged.
- **`FileQuery::pathToFql(string $file): string`** — the path as written in a file
  query: as is when it holds only letters, digits, whitespace, `_ . - /`, otherwise in
  double quotes, or in single quotes when the path contains `"`.

### Changed

- **Writing file queries quotes the path when needed.** `__toString()`, `toFql()`,
  `with…()` and `fromParts()` write a path with other characters in quotes instead of
  throwing `FileQueryException`; only a path containing both `"` and `'` still throws
  (`File path "…" cannot be written in a file query: it contains both a double and a
  single quote`).
  Absolute paths resolved against a base path (`compile($sql, $basePath)`) with such
  characters in a directory name work too.
- **Stream sources are quoted.** `provideSource()` of the CSV, XML, JSON, NDJSON,
  XLSX/ODS, LOG and directory streams quotes the file name when needed, so
  `(string) $query`, `EXPLAIN` and `provideFileQuery()` of a query over such a file no
  longer fail with `Invalid query path`.

## [3.3.1]

> `MIN` and `MAX` work on dates: the earliest and latest date or time in a column,
> returned in the format it was read in. Empty cells are skipped like `NULL`.

### Added

- **`MIN` / `MAX` over dates.** A value that is not numeric is read as a date when it
  is a `DateTimeInterface` or a string with an absolute date and/or time
  (`2026-08-16 10:15:51`, `2026-08-16T10:15:51+02:00`, `16.8.2026`, `10:15`,
  `Sun, 16 Aug 2026 10:15:51 GMT`, …). Dates compare chronologically, so time zones,
  microseconds and day-first formats order correctly, and the result is the original
  value, not a reformatted one. A time without a date compares with other times.
  Numbers keep comparing numerically and still return `int` / `float`.
- **`MIN` / `MAX` skip empty strings.** An empty or whitespace-only value (an empty
  CSV / XLSX cell) counts as `NULL` and is skipped, for numbers and dates alike; a
  group with only empty values returns `NULL`. It threw
  `MIN value is not numeric: ''` before.

### Changed

- **`MIN` / `MAX` error messages.** A value that is neither numeric nor a date throws
  `UnexpectedValueException` with `MIN value is neither numeric nor a date: …`
  (was `MIN value is not numeric: …`); words like `today` or `monday` and relative
  expressions like `+1 day` are not dates. A group mixing dates and numbers throws
  `MIN cannot compare a date with a number: …`. Same for `MAX`.

## [3.3.0]

> Lossless AST edits: a parsed query can be changed and printed back with the user's
> own text — whitespace, comments, backticks, quotes, keyword case — kept everywhere
> except the changed parts. See [Editing Queries](docs/editing-queries.md).
> Errors and lint issues point into the query text: a span, a rule id and params
> instead of a position buried in the message.

### Added

- **Source spans on every AST node.** Each node class implements the new
  `FQL\Sql\Ast\HasSpan` (`span(): ?Span`) and takes an optional last constructor
  argument `?Span $span = null`. `FQL\Sql\Token\Span` is the byte range `[start, end)`
  of the node in the parsed SQL (`slice($sql)`, `length()`, `contains()`); the parser
  fills it from the node's first to its last token. A `BinaryOpNode` /
  `ConditionExpressionNode` span starts at its left operand, a nested
  `ConditionGroupNode` includes its parentheses, `LIMIT n OFFSET m` written together is
  one span. Nodes built in code have none. `AstNode` itself is unchanged, so custom
  `AstNode` / `ExpressionNode` implementations keep working.
- **`FQL\Sql\Printer\SourcePrinter`** — `new SourcePrinter($sql)`, edit copies of
  `original()`, `print($edited)`. Nodes that are the same objects as in the original AST
  are written as their original text; a changed node is spliced into its original
  counterpart (its keywords, punctuation and gaps are kept); lists keep the separators
  of former neighbours, a removed item takes its separator and its trailing comment
  along, an inserted item or clause copies the surrounding layout (its own line in a
  multi-line query) and new keywords follow the query's keyword case.
  `print(original())` returns the input byte for byte and the output of an edit parses
  back to the edited tree; trees FQL cannot express throw
  `FQL\Sql\Printer\UnprintableNodeException`.
- **`FQL\Sql\Printer\FqlPrinter`** — writes any node as single-line FQL that parses back
  to the same tree: identifiers backticked when the tokenizer needs it (diacritics,
  spaces, keywords), literals from their `raw` text or with the right quotes,
  `TRUE` / `FALSE` / `NULL` as keywords, a column on the right side of a condition stays
  a column, arithmetic as operators, `ORDER BY` direction as given. Static helpers
  `identifier()`, `columnReference()`, `stringLiteral()`; `KeywordCase` enum.
- **`with…()` copy helpers** on `SelectStatementNode` (every clause), `SelectFieldNode`,
  `FromClauseNode`, `JoinClauseNode`, `WhereClauseNode`, `HavingClauseNode`,
  `GroupByClauseNode`, `OrderByClauseNode`, `OrderByItemNode`, `LimitClauseNode`,
  `ConditionExpressionNode`, `FunctionCallNode` and `FileQueryNode`, plus
  `ConditionGroupNode::withEntries()` / `withAppended()` / `withoutEntry()`.
- **`FileQuery::withParams()`, `FileQuery::fromParts()`, `FileQuery::toFql(bool $namedParams)`**
  and `Format::getParamNames()` / `Format::getPositionalParamNames()`.
- `TokenStream::previous()` and `TokenStream::spanFrom()`.
- **`FQL\Exception\SourceAwareException`** — implemented by every FiQueLa exception and
  `ParseException`: `getRule()` (`syntax-error`, `unknown-function`, `file-not-found`,
  `file-outside-base`, `file-exists`, `file-unreadable`, otherwise null), `getSpan()`
  (bytes of the parsed SQL), `getParams()` (e.g. `['function' => 'FOO']`,
  `['path' => …]`) and `getReason()` (the message without ` at line X, column Y` or the
  list of registered functions). `getMessage()` is unchanged. Errors raised while
  `Compiler::toQuery()` / `applyTo()` builds the query get the span of the innermost
  node being built (the FROM / JOIN / CTE / subquery file query, the SELECT field, the
  JOIN, the condition, the ORDER BY item, the INTO target, else the statement); errors
  raised during execution have none. See [Exceptions](docs/api-reference.md#sourceawareexception).
- **`ParseException` reason and params:** `kind` (`unexpected-token`,
  `unexpected-character`, `unexpected-operator`, `unterminated-string`,
  `unterminated-identifier`, `unterminated-comment`), `token`, `tokenType`, `expected`
  and `context`; optional `$reason` / `$params` constructor arguments.
- **`PathNotFoundException` and `PathOutsideBaseException`** (both extend
  `InvalidFormatException`, message still `Invalid path of file`) tell a missing file
  from a file outside the base path, with `path` (as written) and `basePath` params.
  `FileNotFoundException::forPath()`, `FileAlreadyExistsException::forPath()` and the
  streams / INTO writer pass the path; `UnknownFunctionException::getRegisteredFunctions()`.
- **Lint issues have a span and params.** `LintIssue` takes optional `?Span $span` and
  `array $params` (also in `toArray()` as `span: {start, end}` and `params`):
  `unknown-function` spans the function name (`function`), `duplicate-alias` the alias
  itself (`alias`), `file-not-found` the file query (`path`), `syntax-error` the token
  (the `ParseException` params plus `reason`). `position` keeps its old meaning.
- **Lint resolves files against a base path:** `Linter::lint()` / `Sql\Provider::lint()`
  take `?string $basePath` (also `LintContext::$basePath`), and the new default rule
  `FileOutsideBaseRule` (`file-outside-base`, `path`, `basePath`) reports files the query
  reads or writes outside it.

### Fixed

- **`FileQuery` no longer drops parameters when written back.** `__toString()` and the
  `with…()` methods wrote parameters positionally only, so `enclosure`, `bom` and the
  LOG `pattern` disappeared (`csv(a.csv, delimiter: ";")->withParam('enclosure', "'")`
  gave `csv(a.csv, "utf-8", ";")`). Parameters without a position are now written
  named (`csv(a.csv, delimiter: ";", enclosure: "'")`); when every non-default
  parameter has a position the output stays positional as before.
- **`FROM log(./access.log, pattern: "…")` applies the custom pattern.** The builder
  re-opens a FROM source through `(string) $fileQuery`, which dropped `pattern`, so the
  file was parsed with the default `nginx_combined` profile (every line
  `pattern mismatch`).
- **`SqlFormatter` output parses back to the same query.** Expressions, conditions and
  sources are written by `FqlPrinter`: backticked identifiers keep their backticks
  (`` SELECT `my col` `` used to become `SELECT my col`), string literals keep their
  quotes, `TRUE` stays a boolean, a column on the right of a condition stays a column
  (`` a = `b` `` used to become `a = 'b'`) and arithmetic is written as operators
  (`price * 2` instead of `MULTIPLY(price, 2)`). The layout is unchanged.
  `ExpressionCompiler::renderExpression()` (which names result columns of unaliased
  expressions) is unchanged.
- **Lint no longer reports an `INTO` target as a missing file** (`file-not-found`
  flagged `INTO json(./new.json)` because the file did not exist yet).
- **An unexpected multi-byte character is reported whole.** The tokenizer could report
  one byte of it (an invalid UTF-8 message, a position inside the character); the
  message, the token and the position now cover the whole character (`"–"`, `"ř"`).
  An unterminated block comment's token is `/*` (length 2) instead of empty.

### Changed

- **Clearer `FileQueryException` messages for file query parts FQL cannot express.**
  The `with…()` methods already threw `FileQueryException` for these, with the generic
  `Invalid query path "…"`. The message now names the part and what is allowed: a
  parameter value containing `"`, a file path such as `C:\data` or with `,` / `(`, a path
  in file such as `SHOP.@id`, a format without a file. The exception class is the same.
  The new `fromParts()` and `withParams()` check the same rules.

## [3.2.6]

> `FROM *` parses again: a bare `*` after `FROM` / `DESCRIBE` is the root-path
> FileQuery of an already-open stream.

### Fixed

- **`SELECT * FROM *` no longer fails with `Expected FILE_QUERY, got STAR`.** The
  tokenizer emitted `*` as `STAR` before checking the FILE_QUERY context, so the
  bare root path (`*` — CSV rows, XLSX/ODS sheet rows, JSON top-level array) was
  rejected while `SHOP.*` or `csv(a.csv).*` worked. After `FROM` and `DESCRIBE`
  the `*` is now a `FILE_QUERY` token carrying `FileQuery('*')` (`file = null`,
  `query = '*'`), so `FROM * AS t` and `FROM *` followed by `WHERE` / `ORDER BY` /
  `LIMIT` parse and lint cleanly, and the Bash / HTML highlighters colour it as a
  file query. `SELECT *`, `COUNT(*)`, `a * b`, `/* comments */` and `EXCLUDE` are
  unaffected.
- **`Sql\Provider::compile('SELECT * FROM *')->applyTo($query)`** navigates the
  existing query to the root path (`$query->from('*')`).

### Changed

- **`INTO *` and `JOIN * AS j` stay syntax errors** (`Expected FILE_QUERY, got STAR`):
  a bare `*` names no file to write to or join with.
- **A stand-alone `toQuery()` / `build()` of a source without a file**
  (`FROM *`, `FROM SHOP.SHOPITEM`, `DESCRIBE *`) throws `QueryLogicException`
  ("FROM source "…" does not name a file; use format(path)… or
  applyTo($existingQuery)…") instead of `InvalidFormatException`
  ("Unsupported file format """).

## [3.2.5]

> Faster XML reading: records are built directly from `XMLReader` nodes instead
> of being serialised with `readOuterXml()` and re-parsed by `SimpleXMLElement`.
> Output for XML without namespaces is unchanged; namespaced XML now mirrors the
> document (no duplicated children, document order).

### Changed

- **`XmlProvider` builds records straight from `XMLReader`.** Attributes
  (`@attributes`), repeated siblings, empty / self-closing elements, CDATA,
  whitespace trimming, text next to children (`value`) and raw string values such
  as `001` keep the previous shape, types and key order. The path segments are
  prepared once per stream, only the current record is held in memory and the
  reader is closed in a `finally` block, also when iteration stops early. The file
  is read exactly once; there is no SimpleXML path any more.
- On the `fiquela-benchmarks` `xml_scan` / `xml_where` scenarios (100 000 and
  1 000 000 rows, JIT off, no Xdebug) the median time drops by 66–69 % (1M rows:
  29.2 s → 9.0 s and 31.1 s → 9.7 s) with unchanged 4 MiB PHP peak memory, result
  counts and sampled fingerprints.

### Fixed (output change for namespaced XML)

- **Elements in the default namespace are no longer duplicated.** With
  `xmlns="…"` every child used to appear twice per nesting level
  (`<entry><title>T</title></entry>` gave `'title' => ['T', 'T']`); it is now
  `'title' => 'T'`.
- **Namespaced elements and attributes keep document order** and the prefix as
  written in the document (`g:id`, `title`, `g:price`), instead of being moved after
  the unprefixed ones. Prefixes sharing one namespace URI (`a:n`, `b:n`) no longer
  receive each other's values.
- **Namespace declarations (`xmlns`, `xmlns:*`) are not reported** as attributes;
  `xml:lang` / `xml:space` stay under `@attributes` with their qualified name.
- **Internal DTD entities are expanded** (`&co;` → `Company & Co`) instead of
  failing with "String could not be parsed as XML". External entities are never
  loaded: the stream throws `UnexpectedValueException` ("External XML entities are
  not supported"). The refusing resolver is active only while the stream reads and
  the caller's `libxml` entity loader is restored before every yielded record.
- A malformed record now throws `UnexpectedValueException` with the message
  "Unable to parse XML record: unexpected end of document.".

Covered by `tests/Stream/XmlProviderEdgesTest.php`.

## [3.2.4]

> Security update of dependencies flagged by `composer audit`. No code changes.

### Security

- **`symfony/yaml` raised to `^7.4.23`** (locked 7.4.6 → 7.4.23): fixes the parser
  DoS, unbounded recursion, billion laughs and ReDoS advisories.
- **`squizlabs/php_codesniffer` raised to `^3.13.6`** (dev, 3.13.5 → 3.13.6): fixes
  the OS command injection advisory.

### Changed

- **The lock file is resolved for PHP 8.2** (`config.platform.php` = `8.2.0`), so
  `composer install` works on the minimum supported PHP. `openspout/openspout`
  therefore resolves to 4.28.5 (PHP 8.2–8.4) instead of 4.32.0 (PHP 8.3+).

## [3.2.3]

> Faster column access: each column path is prepared once per query instead of
> being re-tokenized for every row. Output is unchanged.

### Changed

- **Column paths are prepared once per query, not per row.**
  `EnhancedNestedArrayAccessor::accessNestedValue()` now memoises each compiled
  path on the owning object (expression evaluator, result stream, condition), so
  `SELECT`, `WHERE`, `ORDER BY` and `JOIN` keys no longer re-tokenize the same
  path for every row. Simple keys such as `id` or `price` skip tokenization and
  resolve with a direct lookup; nested, indexed, `[]`, `*` and backticked paths keep
  the existing token rules. The cache is capped at 1 024 paths per object. On
  `csv_full_sort` (10 000 rows) `parsePath()` drops from 40 000 calls to 0 and median
  time from ~124 ms to ~96 ms; `csv_where` and `ndjson_nested` improve by 19–29 %
  with unchanged peak memory and identical results. Covered by
  `tests/SQL/Runtime/ColumnPathAccessTest.php`.

## [3.2.2]

> Faster `ORDER BY`: the sort keys are now evaluated once per row instead of on
> every comparison. With `LIMIT`, a bounded Top-N heap also caps peak memory at
> O(offset + limit) instead of O(N). Output is unchanged.

### Changed

- **`ORDER BY ... LIMIT` uses a bounded Top-N heap** (`FQL\Results\BoundedSortHeap`)
  instead of buffering and sorting the whole stream. Peak memory drops from O(N)
  to O(offset + limit) — a `LIMIT 10` over a huge source keeps ~10 rows, not all
  of them. A stable insertion-order tie-break keeps the output identical to the
  old `usort()` path (incl. multi-key and mixed `ASC`/`DESC`).
- **`ORDER BY` without `LIMIT` evaluates the keys once per row** (decorate-sort-
  undecorate) and sorts a permutation of indices, instead of re-evaluating the
  expressions inside the comparator. Same memory, much faster (~6× on 1M rows).
  Output identical — `usort` is stable on PHP 8+. Key extraction is shared with
  the bounded path via `compileOrderings()` / `evaluateOrderKeys()`.

### Added

- **`FQL\Results\BoundedSortHeap`** — fixed-capacity Top-N heap for the bounded
  sort path. Covered by `tests/Results/BoundedSortHeapTest.php` (targeted cases
  plus 60 randomized scenarios cross-checked against `usort` + `array_slice`).

## [3.2.1]

> Long-standing parser bug surfaced by the new `WITH` clause: `ORDER BY` /
> `GROUP BY` placed immediately before the closing `)` of a subquery or CTE
> body now parses cleanly. Pure bug fix, no API changes.

### Fixed

- **`ORDER BY` / `GROUP BY` immediately before a closing `)` in a subquery or
  CTE body** (e.g. `WITH cte AS (SELECT ... GROUP BY x ORDER BY y DESC) SELECT ...`)
  no longer throws a spurious `Unexpected PAREN_CLOSE ... expected comma or
  end of clause`. Root cause was that `ClauseBoundary::isControlKeyword()`
  treated only top-level clause keywords and `EOF` as terminators, while the
  *after-loop boundary check* in `OrderByClauseParser` and `GroupByClauseParser`
  also needs to accept `PAREN_CLOSE` when running inside a nested statement.
  The fix lists `PAREN_CLOSE` alongside `EOF` in the boundary predicate; the
  affected parsers are unchanged. Bug pre-dates the WITH work but is surfaced
  more easily by CTE bodies that naturally end in `ORDER BY x DESC)` /
  `GROUP BY x)`. Regression tests cover both subquery and CTE positions
  (`tests/SQL/SqlSubqueryJoinTest.php`, `tests/SQL/SqlWithTest.php`).

## [3.2.0]

> Top-level `WITH name AS (...)` Common Table Expressions — a single `WITH`
> keyword declares any number of comma-separated, forward-chaining CTEs that
> the main `SELECT` and its `JOIN`/`UNION` branches can reference by name.
> Each CTE is materialised once into an in-memory stream and shared across
> references. Fluent API gets a matching `with()` registry. No breaking
> changes.

### Added

- **`WITH name AS (SELECT ...) [, name2 AS (SELECT ...) ...]` clause.** Parser
  accepts a `WITH` block before any top-level `SELECT` (including
  `EXPLAIN [ANALYZE] WITH ...`). Later CTEs may reference earlier ones
  (forward-only chaining). Duplicate names and `WITH RECURSIVE` produce
  targeted `ParseException`s. References to undefined CTE names in `FROM`/
  `JOIN` raise a parser error that lists the declared names — typos surface
  before the builder ever opens a file.
- **`FQL\Sql\Ast\Node\CommonTableExpressionNode`** and
  **`FQL\Sql\Ast\Expression\CteReferenceNode`** AST shapes; `SelectStatementNode`
  gained a `$commonTables` array (default `[]`, fully back-compatible).
- **`FQL\Sql\Parser\WithClauseParser`.** Mirrors the circular-DI pattern used
  by `FromClauseParser`/`UnionParser`. Manages the in-WITH known-CTE-names
  scope on `FromClauseParser` incrementally so forward chaining works during
  body parsing.
- **`FQL\Sql\Builder\CteRegistry` + `CteReferenceCounter`.** Per-build registry
  with a memory-aware resolution strategy:
  * **FROM position** → always materialise the CTE body (the outer SELECT
    merges clauses into the same Query instance, so a fresh, clause-mergeable
    Query is mandatory).
  * **JOIN / UNION position with multi-reference** (refCount ≥ 2) →
    materialise on the first reference, share the cached stream with the rest.
  * **JOIN / UNION position with a single reference** → **inline** (build the
    body fresh, return it directly, no caching). JOIN/UNION consume the Query
    opaquely, so neither field-collision nor the in-memory buffer is needed.
  * **JOIN after FROM of the same CTE** → JOIN re-uses the FROM's already-
    materialised cache for free.

  A cycle guard rejects mutually recursive references at build time.
- **`FQL\Traits\Withable` trait + `Interface\Query::with()`/`hasCte()`/
  `getCte()`/`getCtes()`.** Fluent counterpart of the parser-level WITH:
  register named sub-queries on a Query for downstream JOIN/UNION composition.
  Note: FROM-position CTE reference is parser-only because the source stream
  of an already-constructed Query is immutable.
- **`SqlFormatter::renderWithClause()`** — round-trips WITH statements back
  to readable SQL. `CteReferenceNode` renders as the bare CTE name.
- **`KEYWORD_WITH` and `KEYWORD_RECURSIVE` tokens** in `TokenType`/`Tokenizer`
  (`RECURSIVE` exists solely so the parser can raise an early, clear error
  for unsupported recursive CTEs).
- New example `examples/with.php` and `composer example:with` script.
- New tests: `tests/SQL/SqlWithTest.php`, `tests/Query/WithTest.php`,
  `tests/Traits/WithableTest.php`.

### Changed

- **`QueryBuildingVisitor::buildSource()` and the former `resolveJoinSource()`
  were unified into a single `resolveSource(ExpressionNode): Interface\Query`
  helper.** Both `FROM` and `JOIN` source materialisation now flow through one
  method, which made the CTE branch a one-line addition rather than a
  cross-cutting change. Pure internal refactor; behaviour is identical for
  non-WITH statements (full test suite passes unchanged).
- `FromClauseParser` gained a `setKnownCteNames(array)`/`getKnownCteNames()`
  pair used by `WithClauseParser`/`StatementParser` to scope CTE name
  visibility. When the scope is empty, the parser behaves exactly as before.
- `Interface\Query` gained a `WITH` constant alongside the other clause
  keywords.

### Notes

- **Evaluation strategy is position-aware.** FROM-position references always
  materialise (the outer statement merges further clauses into the returned
  Query — an inline body would collide on field names). JOIN/UNION-position
  references inline by default (the Query is consumed opaquely, no clauses
  ever land on it) and only escalate to materialisation when the CTE is
  referenced more than once. JOINs reuse any cache already populated by a
  prior FROM reference for free. Net effect: a CTE used exactly once in a
  JOIN never pays the in-memory materialisation buffer.
- **Out of MVP scope:** `WITH RECURSIVE`, nested `WITH` inside subqueries,
  CTE references inside `IN (...)` / `EXISTS (...)` (the parser does not yet
  support subqueries in condition operands). `DESCRIBE` + `WITH` is rejected
  by the parser (DESCRIBE expects a source, not a SELECT).

## [3.1.0]

> New aggregate `COLLECT_OBJECT` for `GROUP BY` queries — collects rows in
> each group into an array of structured objects via an inner mini-SELECT
> with optional `ORDER BY`. Plugs into the existing aggregate pipeline
> alongside `COUNT` / `SUM` / `GROUP_CONCAT`; no breaking changes to other
> aggregates or to the public API.

### Added

- **`COLLECT_OBJECT(...)` aggregate function.** Per `GROUP BY` group, returns
  `array<array<string, mixed>>` — each row in the group projected through an
  inner SELECT (with field aliases) and optionally sorted by an inner
  `ORDER BY` (ASC/DESC, multi-key). Inner items accept scalar functions
  (`CONCAT`, `ROUND`, `IF`, `COALESCE`, `UPPER`, `LOWER`, …), arithmetic
  expressions (`price * 1.21 AS price_with_vat`), and aliases.
  FQL grammar:
  `COLLECT_OBJECT(expr [AS alias], … [ORDER BY expr [ASC|DESC], …])`.
- **`FQL\Query\Builder\CollectObject` fluent builder.** Tiny chainable DSL —
  `select(string ...$fields)` (full FQL expression syntax, accepts inline
  `"expr AS alias"` and comma-separated lists via `FieldListSplitter`),
  `as(string $alias)` for the idiomatic main-Query-style aliasing, plus the
  `orderBy/asc/desc` triple inherited from `Sortable`. Used as
  `$query->collectObject((new CollectObject())->select('id')->as('i')->orderBy('name'))->as('alias')`.
- **`FQL\Sql\Ast\Expression\WholeRowNode`.** New AST node that the
  `ExpressionEvaluator` resolves to the entire source `$item`. Used as the
  `spec.expression` of `COLLECT_OBJECT`, so the standard
  `Stream::applyGrouping` path — `$evaluator->evaluate(spec.expression, $item)`
  followed by `$class::accumulate($acc, $value)` — automatically delivers the
  whole row as the aggregate's value, with no special case in the Stream
  pipeline. `CollectObject` is a plain `AggregateFunction` and finalises by
  running a one-off `Query` over a `ResultStreamProvider` of the collected
  rows — full SELECT/ORDER BY pipeline reuse, no parallel evaluator state.

### Changed

- `ExpressionEvaluator` learned to evaluate `WholeRowNode` (returns the
  source `$item`). `Stream` aggregate grouping path is unchanged.
- **`Traits\Sortable` return types changed from `Query` to `static`.** Same
  for the corresponding `Interface\Query` signatures (`orderBy`, `sortBy`,
  `asc`, `desc`). Existing fluent chains on `Query` keep their behaviour
  (Query continues to return itself); the change unlocks `use Sortable;` in
  builders that aren't full `Query` objects — `Builder\CollectObject` now
  inherits the trio instead of duplicating it.
- `OrderByClauseParser::parseItem()` is now public, enabling `ORDER BY` item
  reuse inside expression contexts (used by `COLLECT_OBJECT(... ORDER BY …)`).
- `ExpressionParser` gained a lazy `setOrderByParser()` setter, wired in
  `Parser::create()` (full FQL statements) and
  `Sql\Provider::freshExpressionParser()` (fragment parsers used by the
  fluent API). `ExpressionCompiler` learned to render
  `CollectObjectExpressionNode` so SELECT round-trip (compile → string →
  re-parse) works for FQL-string inputs.

### Notes

- **Empty groups** produce no output row (consistent with the other
  aggregates).
- **`ORDER BY` inside `COLLECT_OBJECT` recognises projected aliases** —
  finalisation runs as a full `Query` over the accumulated rows, so the
  ordering clause sees both source columns and the aliases declared inside
  `COLLECT_OBJECT(...)`. Standard SQL semantics.
- **Null values propagate** into the produced objects (unlike `SUM` / `AVG`,
  which skip them).
- **Stable sort** preserves accumulation order on ties.
- **Aggregates inside `COLLECT_OBJECT`** are supported but rarely useful —
  inner aggregates collapse the accumulated rows to a single output object,
  so `COLLECT_OBJECT(SUM(x))` yields an array of length 1. Prefer scalar
  aggregates at the outer level alongside `COLLECT_OBJECT` for per-group
  summary numbers.
- **Out of MVP scope** (rejected with a clear exception): `DISTINCT`,
  `LIMIT`, `WHERE` inside `COLLECT_OBJECT`, and nested `COLLECT_OBJECT`.

## [3.0.2]

### Fixed

- **Scalar functions over array-iterator paths returned `null`.**
  `LENGTH(products.product[])`, `IMPLODE(products.product[].name)`, and
  any other scalar function wrapping a `[]` path produced `null` instead
  of operating on the flattened array. `Select::select()` had a bypass
  that skipped the SQL parser whenever the field contained `[]`,
  storing the entire string (e.g. `LENGTH(products.product[])`) as a
  raw column reference. The runtime then asked `accessNestedValue` to
  resolve a nonexistent path. The parser actually handles `[]` (both at
  top level and inside function arguments, with or without backticks),
  so the bypass is removed; the existing `ParseException` catch covers
  any genuinely unparseable field.

## [3.0.1]

> Bug-fix release. Three issues that surfaced together when the user wrote
> `IF(\`info\`.\`invoiceNumber\` IS ARRAY, '', info.invoiceNumber)` on XML data:
> the IF always returned `null`, the result-row key carried stray backticks,
> and an empty XML element looked like `[]` instead of an absent value.

### Fixed

- **`IF(...)` with a backtick-chained path in the condition returned `null`
  on every row.** `QueryBuildingVisitor` round-trips each SELECT expression
  through `ExpressionCompiler::renderExpression()` → `$query->select(string)`
  → `Sql\Provider::parseExpression()`, and the renderer's `Operator::render()`
  used to strip the outer backticks of the left operand via `removeQuotes()`.
  For a chained path like `` `info`.`invoiceNumber` `` that produced
  `` info`.`invoiceNumber `` (an unbalanced lexeme), the re-parse silently
  collapsed the IF to a stray `ColumnReferenceNode`, and the runtime
  evaluator never saw the IF function call at all — hence the universal
  `null`. `Operator::render()` now emits the field name verbatim;
  identifiers without backticks render the same either way.
- **Empty XML leaf elements now return `''` instead of `[]`.**
  `XmlProvider::itemToArray()` used to surface `<foo/>` and `<foo></foo>`
  as an empty array, forcing consumers to probe with `IS ARRAY` /
  `is_array()` to detect missing values. The empty leaf is now an empty
  string, so `IS NULL`, `= ''`, and `IF(field IS NULL, …)` work directly
  the way SQL users expect. Elements with attributes (`<foo id="1"/>`)
  still keep their `@attributes` structure, mixed content
  (`<foo id="1">text</foo>`) still surfaces text under the `value` key,
  and populated leaves (`<foo>text</foo>`) still return `"text"`.

## [3.0.0]

> Major rewrite of the SQL parser and the fluent API. The fluent helpers
> now accept SQL expression strings everywhere, function dispatch moves
> to a global registry, and CSV runs on native PHP primitives.

### Highlights

- **Expression-first fluent API**: `$query->sum('price + vat')`,
  `$query->groupBy('year(date)')`, `$query->where('lower(name)', Op::EQ, 'alice')`,
  `$query->select('round(price * 1.21, 2) AS gross')` all work end-to-end.
  The fluent API and the FQL parser share one code path.
- **`Sql\Provider` facade** — `compile`, `tokenize`, `format`, `highlight`,
  `lint`, `parseExpression`, `parseCondition`.
- **Global `FunctionRegistry`** — built-ins shipped via
  `src/Functions/functions.neon`, runtime cache, and a public
  `register / unregister / override / loadConfig` API for user code.
- **Native-PHP CSV** reader/writer with stream-filter encoding conversion
  and BOM detection.
- **Lazy value typing** in CSV/XML readers — strings stay strings until
  a comparison or arithmetic actually needs a typed value.
- **Static analyser** (`Sql\Provider::lint()`) and **AST formatter**
  (`Sql\Provider::format()`).
- **Backtick path chains and `[]` array iteration** in identifiers
  (`` `info`.`orderID` ``, `products.product[]`, `` `Název Zboží.cz` ``).

### Added

- `FQL\Sql\Provider` — facade with `compile`, `tokenize`, `format`,
  `highlight`, `lint`, `parseExpression`, `parseCondition`.
- `FQL\Sql\Lint` — static analyser. `Linter`, `LintReport`, `LintIssue`,
  `Severity`, `Rule` interface, plus built-in rules `UnknownFunctionRule`,
  `DuplicateAliasRule`, `MissingFromRule`, `FileNotFoundRule` (opt-in).
- `FQL\Functions\FunctionRegistry` — global static registry. Bootstraps
  from `src/Functions/functions.neon`, caches resolved class map,
  exposes `register(class-string)`, `override`, `unregister`,
  `loadConfig`, `getScalar`, `getAggregate`, `has`, `isAggregate`,
  `all`, `reset`, `setCacheDir`.
- `FQL\Functions\Core\ScalarFunction` and
  `FQL\Functions\Core\AggregateFunction` interfaces. Every built-in
  function implements one of these and exposes only `name()` plus a
  static `execute(...)` (or `initial / accumulate / finalize` for
  aggregates).
- `FQL\Conditions\ExpressionCondition` — WHERE/HAVING with AST operands,
  evaluated by the runtime expression evaluator.
- `FQL\Exception\UnknownFunctionException`,
  `FQL\Exception\FunctionRegistrationException`.
- New SQL pipeline: `FQL\Sql\Token` (Tokenizer + TokenStream),
  `FQL\Sql\Ast` (AST nodes), `FQL\Sql\Parser` (recursive-descent),
  `FQL\Sql\Builder` (AST → Query), `FQL\Sql\Runtime` (expression
  evaluator + function invoker), `FQL\Sql\Highlighter` (BASH + HTML
  themes), `FQL\Sql\Formatter`. Public surface is the `Sql\Provider`
  facade above.
- Infix arithmetic (`+ - * / %`) at any expression position; nested
  function calls in every clause.

### Changed

- **Fluent helpers parse SQL expression strings.** `select`, `groupBy`,
  `orderBy`, `where`, `having`, plus every scalar / aggregate helper
  (`lower`, `round`, `concat`, `sum`, `avg`, `count`, `min`, `max`,
  `groupConcat`, `dateAdd`, `cast`, `if`, `ifNull`, …) route their
  field arguments through `Sql\Provider::parseExpression()`.
- **`Query\Provider::fql()`** runs on the new pipeline. Parse errors are
  `Sql\Parser\ParseException` (subclass of `UnexpectedValueException`)
  carrying the offending token and line/column info.
- **`Query::__toString()`** routes through the AST formatter, so a fluent
  Query and a parsed FQL string of the same query render identically.
- **CSV reader / writer rewritten on native `fgetcsv` / `fputcsv`** —
  no library wrapper. New FileQuery params: `enclosure` (default `"`)
  and `bom` (`"0"`/`"1"`, opt-in BOM emission). Existing `encoding`,
  `delimiter`, `useHeader` work unchanged. Reader detects UTF-8 /
  UTF-16 LE/BE / UTF-32 LE/BE BOMs and skips them; non-UTF-8 input is
  transcoded via a PHP stream filter (`convert.iconv.<src>/UTF-8`).
- **CSV and XML providers yield raw strings.** Type coercion happens
  lazily in `Enum\Operator::evaluate()` (loose comparisons + `IS`
  predicates + `IN` + `BETWEEN`) and in `Sql\Runtime\ExpressionEvaluator`
  (arithmetic + CAST). Strict ops (`===` / `!==`) are intentionally
  not coerced. Empty CSV cells satisfy `IS NULL`.
- **`SELECT name AS alias` in `select()`** is now first-class:
  `$query->select('name AS n')` returns one aliased field. Legacy
  behaviour produced three fields (`name`, `AS`, `n`).
- **`Functions\*::applyValue()` / `applyValues()`** renamed to a unified
  **`execute(...)`**. Every built-in function class is a static-only
  utility container — no constructor, no `__invoke`.
- **Infix arithmetic and nested function calls work in every clause** —
  `SELECT price * 0.9`, `SUM(price * qty)`, `ORDER BY LENGTH(name)`,
  `GROUP BY YEAR(date)`, `WHERE LOWER(name) = 'alice'`.

### Removed (BREAKING) — migration

| Removed | Replacement |
|---|---|
| `FQL\Sql\Sql` | `Sql\Provider::compile($sql)` → `Compiler` |
| `FQL\Sql\SqlLexer` | `Sql\Token\Tokenizer` |
| `FQL\Interface\Parser` | `Sql\Compiler` directly |
| `FQL\Functions\Core\BaseFunction`, `BaseFunctionByReference`, `SingleFieldFunction`, `SingleFieldFunctionByReference`, `MultipleFieldsFunction`, `NoFieldFunction`, `SingleFieldAggregateFunction`, abstract `AggregateFunction` | `Functions\Core\ScalarFunction` + `Functions\Core\AggregateFunction` interfaces |
| `FQL\Interface\Invokable`, `InvokableAggregate`, `InvokableByReference`, `InvokableNoField`, `IncrementalAggregate` | new function contracts in `Functions\Core` |
| `Interface\Query::custom(Function $fn)` | `FunctionRegistry::register(MyFn::class)` at bootstrap |
| `Interface\Query::addExpression()`, `groupByExpression()`, `orderByExpression()`, `addAggregateExpression()` | fluent helpers accept SQL strings directly |
| `Functions\Utils\SelectCase` (instance builder) | `case() / whenCase() / elseCase() / endCase()` chain (still works, parses through the evaluator) |
| `Functions\*::applyValue()` / `applyValues()` | `Functions\*::execute()` |
| `league/csv` dependency | dropped — native `fgetcsv` / `fputcsv` |

### Performance

- Native CSV reader: **~12× faster** on a 10k-row benchmark
  (832 ms → 65 ms) by dropping per-cell object allocation.
- Lazy value typing on CSV / XML: **~6.7× speedup** on a 100 MB CSV
  (100 s → 15 s) by skipping `matchByString()` for cells no query touches.
- Test coverage raised to **90 %** (1276 tests).

## [2.12.0]

### Added
- **FROM aliasing**: `FROM source AS alias` in FQL and `->from('source')->as('alias')` in fluent API. Aliased fields accessible via `alias.field` dot notation.
- **Fluent JOIN aliasing**: `->join($query)->as('alias')->on(...)` as alternative to passing alias as parameter. Backward-compatible — `->join($query, 'alias')` still works.
- **Aliased wildcard `alias.*`**: select all fields from an aliased source (FROM or JOIN) using `alias.*` in SELECT. Throws `SelectException` on ambiguous field conflicts.
- **Wildcard `*` support in `EnhancedNestedArrayAccessor`**: path traversal now supports `*` token to expand all keys of an associative array.
- **Context-aware `as()` method**: `as()` in `Query` now detects context — aliases SELECT field, FROM source, or JOIN depending on what was called before it.
- `LastClause` enum (`FQL\Enum\LastClause`) for internal context tracking.
- **Subquery JOIN support** in FQL parser: `LEFT JOIN (SELECT ... FROM ... WHERE ...) AS alias ON ...`. Parser recursively handles nested SELECT statements in JOIN clauses.
- `Query::isSimpleQuery()` method to detect queries without any clauses (SELECT * FROM source only).
- `Query::provideFileQuery(bool $withQuery = false)` parameter to include FROM path in the returned FileQuery.

### Changed (BREAKING)
- **Commas are now mandatory** between expressions in SELECT, GROUP BY, and ORDER BY clauses in FQL strings. `SELECT id, name, price` is valid; `SELECT id name price` throws `UnexpectedValueException`. Fluent API (`->select('id, name')`) is unaffected.

### Changed
- `as()` moved from `Select` trait to `Query` class as a unified context-aware method. Internally delegates to `asSelect()`, `asFrom()`, or `asJoin()`.
- JOIN methods (`join`, `innerJoin`, `leftJoin`, `rightJoin`, `fullJoin`) now accept alias as optional parameter (`string $alias = ''`). Alias is still required but can be set via `->as()` fluently.
- JOIN `__toString()` renders simple joins as direct source references instead of subqueries.
- `EnhancedNestedArrayAccessor::parsePath()` token type extended with `wildcard` flag.
- JOIN `ON` conditions now resolve dot-notation keys via `accessNestedValue()`, supporting aliased field paths (e.g. `ON u.id = c.id`).
- `SqlLexer` tokenizer now respects parenthesis depth — control keywords inside `(...)` are not treated as block delimiters.
- `SqlLexer::defaultTokenize()` now emits commas as separate tokens instead of stripping them.

### Fixed
- FQL parser: `LIMIT` before `UNION` no longer consumes the `UNION` token as offset.
- FQL parser: `FROM ... AS alias` tokenization and parsing support in `SqlLexer`.

## [2.11.0]

### Added
- HTTP access log stream provider (`log` format) for querying Apache/Nginx access logs
- Predefined log format profiles: `nginx_combined` (default), `nginx_main`, `apache_combined`, `apache_common`
- Custom log format patterns via Apache log_format tokens (`%h`, `%r`, `%>s`, `%{Referer}i`, etc.)
- Automatic value normalization for access logs (status→int, time→Y-m-d H:i:s, %D μs→ms, %r→method/path/protocol split)
- Graceful error handling: malformed lines yield error rows (`_error` field) instead of throwing
- FQL syntax: `FROM log(file).*`, `FROM log(file, "profile").*`, `FROM log(file, format: "profile").*`

## [2.10.2]

### Added
- Complete [API Reference](docs/api-reference.md) documentation covering all enums, exceptions, interfaces, query classes, results, stream providers, writers, SQL parser, conditions, functions, traits, and utilities.

### Changed (BREAKING)
- `ResultsProvider::into()` now returns `?FileQuery` instead of `?string` — the returned FileQuery contains the effective query with defaults applied.
- `Writer` interface now requires `getFileQuery(): FileQuery` method.

### Changes
- Added bold style to ODS and XLSX headers

### Fixed
- Writers now apply default query fallback via `FileQuery::withQuery()` so the returned FileQuery is ready for reading back the written file:
  - CSV, NDJSON, JSON (without query): defaults to `*`
  - XML (without query): defaults to `rows.row` (matching the default root/row elements)
  - XLSX/ODS: preserves sheet name if set
- JSON writer no longer wraps data in `{"*": [...]}` when query is explicitly `*` — writes flat array instead.
- XLSX/ODS writer treats `*` query as default (first sheet from A1) instead of parsing `*` as sheet name.

## [2.10.1]

### Fixed
- Fixed issue with streaming `DESCRIBE` results when data source use `\Generator`

### Changed
- Changed interface `AggregableResult` to `Aggregable` only

### Added
- Added array path to `DESCRIBE` result for correctly evaluating nested fields (e.g. `Items`.`Item`.`Prod. cena`.`s dph` instead of `Items.Item.Prod. cena.s dph`)

## [2.10.0]

### Added
- `DESCRIBE` clause for inspecting data source schema — returns column names, types, statistics (confidence, completeness, uniqueness, enum detection).
- `DescribeResult` class extending `ResultsProvider` with single-pass column analysis.
- `Describable` trait with `isDescribeMode()`, `isDescribeEmpty()`, and `enableDescribe()`.
- `AggregableResult` interface extracted from `Results` interface for `sum()`, `avg()`, `min()`, `max()`.
- Blocking mechanism in traits (`Select`, `Conditions`, `Groupable`, `Sortable`, `Limit`, `Joinable`, `Unionable`, `Explain`) — `DESCRIBE` is mutually exclusive with `SELECT`, `WHERE`, `GROUP BY`, `ORDER BY`, `LIMIT`, `JOIN`, `UNION`, `EXPLAIN`.
- FQL SQL support: `DESCRIBE json(file.json).data.products`.
- Debugger highlighting for `DESCRIBE` keyword.

### Fixed
- `ORDER BY` now supports nested fields via dot notation (e.g. `orderBy('brand.code')`) — previously only flat keys were accessible.

### Changed (BREAKING)
- `sum()`, `avg()`, `min()`, `max()` removed from `Interface\Results` — moved to new `Interface\AggregableResult`.
- `Stream` and `InMemory` now implement `AggregableResult` interface explicitly.

## [2.9.0]

### Added
- Added `INTO` clause parsing and query metadata support (`into()`, `hasInto()`, `getInto()`) for FQL queries.
- Added export writers and factory for `csv`, `ndjson`, `json`, `xml`, `xlsx`, `ods`.
- Added `ResultsProvider::into(FileQuery|string $fileQuery)` for exporting query results.
- Added `FQL\Interface\Writer` and `FileAlreadyExistsException`.

### Changed
- Path validation for file queries with base path now supports non-existing target files while preserving directory traversal protection.
- SQL lexer now recognizes `INTO` as a control keyword.

### Notes
- Existing target files are never overwritten automatically (throws `FileAlreadyExistsException`).
- Output directories are created recursively by `ResultsProvider::into()`.

## [2.8.0]

### Changed (BREAKING)
- New FileQuery syntax `format(file, params).query` — square brackets removed
- Old syntax `[format](file, encoding, delimiter).query` is no longer supported
- Bare file references `(file.xml).query` without format prefix are no longer supported — format is now required
- `FileQuery::getRegexp()` no longer accepts `$defaultPosition` parameter
- `FileQuery` properties `encoding` and `delimiter` replaced by `params` array and `getParam()` method
- `FileQuery::withExtension()` replaced by `withFormat(?string $format)`

### Added
- General parameter system for FileQuery — positional `"value"` or named `key: "value"` syntax
- `Format::getDefaultParams()`, `Format::normalizeParams()`, `Format::validateParams()` methods
- `FileQuery::getParam()`, `FileQuery::withParam()`, `FileQuery::withFormat()` methods
- Parameter validation: encoding checked via `iconv`, CSV delimiter must be single character

### Deprecated
- `FileQuery::withEncoding()` — use `withParam('encoding', ...)` instead
- `FileQuery::withDelimiter()` — use `withParam('delimiter', ...)` instead

## [2.7.2]

### Added
- `mem_peak_kb` column to `EXPLAIN ANALYZE` output — records `memory_get_peak_usage()` at the end of each phase
- Union sub-phase instrumentation in `EXPLAIN ANALYZE` — each union branch now reports its own phases (`union_1_stream`, `union_1_where`, etc.) followed by a summary row (`union_1`)
- `setCollector()` method on `Stream` for passing `ExplainCollector` with prefix to union subqueries
- `recordMemPeak()` and `prefixPhase()` helper methods

### Changed
- Union phases renamed from `union` to `union_{index}` (e.g. `union_1`, `union_2`) in both `EXPLAIN` and `EXPLAIN ANALYZE`
- For non-ANALYZE `explain()`, `mem_peak_kb` is always `null`

## [2.7.1]

### Updated
- Refactored `EXPLAIN` and `EXPLAIN ANALYZE` methods

### Fixed
- added support for `UNION` and `UNION ALL`

## [2.7.0]

### Added
- support for `UNION` and `UNION ALL`
- Added `UUID` function

## [2.6.0]

### Changed

- Refactored `\FQL\Conditions\BaseConditionGroup` and make it abstract and implements concrete condition
groups `WhereConditionGroup` and `HavingConditionGroup` and `IfStatementConditionGroup` and `CaseStatementConditionGroup`

### Added
- `IF` and `CASE-WHEN` supporting multiple conditions as `WHERE` or `HAVING` do.
- New operator `REGEXP` and `NOT REGEXP`

## [2.5.3]

### Changed
- changed library for parsing `XLSX`

### Added
- Added support for `ODS` files

### Removed
- dropped support for old `XLS` files

## [2.5.2]

### Added
- information about method `ARRAY_SEARCH` and `ARRAY_FILTER` into the docs

### Fixed
- dependency of `symfony/yaml` for php 8.2 compatibility

## [2.5.1]

### Added
- new method `ARRAY_SEARCH`
- `JoinHashmapInterface` with `InMemoryHashmap`

### Fixed
- method `REPLACE` now could replace values for array accessor
- `IN` operator knows list of values by array accessor - not done yet
- removed premature `unset($hashmap[$leftKey])` causing LEFT JOIN to miss duplicate left-side keys
- release right-side iterator from memory after hashmap is built (`unset($rightData)`)

### Removed
- FiQueLa CLi has been moved to own repository at https://github.com/1biot/fiquela-cli

## [2.5.0]

### Added
- Added `EXPLAIN` and `EXPLAIN ANALYZE` for FQL and Fluent API, returning flat InMemory results with plan details and metrics.

## [2.4.2]
- Increased code coverage to 80%

## [2.4.1]

### Fixed
- Fixed issue with parsing values for `IN` and `NOT IN` operators when using FQL syntax
- Fixed processing parameters for `ADD`, `SUB`, `MULTIPLY`, `DIVIDE` functions

## [2.4.0]

### Added
- Added code coverage report
- [FiQueLa CLI](https://github.com/1biot/fiquela-cli) is part of the main repository now
- Added new function `FROM_UNIXTIME` for converting unix timestamp
- Added variadic math functions: `ADD`, `SUB`, `MULTIPLY`, `DIVIDE` supporting both field references and literal values (strings) in fluent API

### Changed
- Remove support for php 8.1 and added support for php 8.5

### Fixed
- Fixed issue with selecting all fields using `SELECT *` and preserving order of fields
- Fixed memory efficiency of **XLS** and **XLSX** file parsing by using stream reading

## [2.3.1]

### Added
- Added `DISTINCT` support for `COUNT`, `SUM`, `MIN`, `MAX`, and `GROUP_CONCAT` aggregate functions.

### Changed
- `selectAll()`/`SELECT *` can be combined with explicit field selections, matching MySQL behavior.

## [2.3.0]

### Improved
- Improved applying `GROUP BY` clause to incrementally grouped data sets which are more memory efficient
- Upgraded PHPStan level to 8

### Added

- Added new functions
  - `CAST` for type casting
  - `STR_TO_DATE` to parse a string into a date based on a specified format.
- Added more tests and asserts for existing functions and features

## [2.2.0]

### Added

- Added support for **XLS** and **XLSX** files.
- Added 7 new functions
  - `REPLACE` function for replacing occurrences of a substring within a string.
  - `COL_SPLIT` for splitting a column into multiple columns based on a delimiter.
  - `DATE_ADD` for adding a specified interval to a date.
  - `DATE_SUB` for subtracting a specified interval from a date.
  - `DAY` for extracting the day from a date.
  - `MONTH` for extracting the month from a date.
  - `YEAR` for extracting the year from a date.
- Added big amount of missing tests

## [2.1.4]

### Fixed

- Fixed loading of zero depth xml files.
- Fixed bad parsing delimiter for XML files.
- Updated using deprecated method `createFromPath` to method `from` at `\FQL\Stream\CsvProvider` class.

## [2.1.3]

### Fixed

- Fixed number parsing to handle formatted decimals and reject malformed values with trailing separators.
- Fixed parsing arguments of the functions. Knows separate arguments correctly instead of using simple `explode()` function.

### Added

- Added support for `BETWEEN` and `NOT BETWEEN` operator in `WHERE` and `HAVING` clauses.
  And also in `IF` and `CASE WHEN ...` statements.
- Added `SUBSTRING` function for extracting a substring from a string.
- Added `LOCATE` function for finding the position of a substring within a string.

## [2.1.2]

### Added

- Support for parentheses in `WHERE` and `HAVING` clauses. It is good sign for future because it will be possible to use
  complex conditions for next functions and statements, for example `JOIN ... ON`, `IF`, `CASE WHEN ...`,
  `ISNULL` and `IFNULL` and more functions in the future
- More tests for date formating
- 7 new functions
  - `CURDATE` for getting current date
  - `CURTIME` for getting current time
  - `CURRENT_TIMESTAMP` for getting current unix timestamp
  - `NOW` for getting current date and time
  - All these functions are parameter `bool $numeric` to say if you want to return numeric value or string
  - `DATE_DIFF` for getting difference between two dates in days
  - `LPAD` for left padding string with another string
  - `RPAD` for right padding string with another string

### Fixed

- Fixed the behaviour for selecting nested values from already created columns structures

## [2.1.1]

### Added

- Support for `FULL JOIN`
- Support for using `CASE` statement in `SELECT` clause
- Support for using `ISNULL` function in `SELECT` clause
- Support for own fields in `SELECT` clause. Previous solution was working only with `CONCAT`
function (`SELECT CONCAT("my own value") AS myOwnField`). Values in quotes are cast from string to according type:
  - `"1"` -> `1`
  - `"1.0"` -> `1.0`
  - `"true"` -> `true`
  - `"false"` -> `false`
  - `"null"` -> `null`
  - `"2025-05-14 12:00:00"` -> `\DateTimeImmutable`
  - `"whatever string"` -> `whatever string`

```sql
SELECT
    "my own value" AS myOwnField,
    "1" AS one,
    "1.0" AS floatNumber
```

### Fixed
 
- The value for the selected field is also retrieved from the result item, so this example now works too:
```sql
SELECT
    explode(column, "|") AS myNewColumn,
    myNewColumn[0] as myNewFirstValueOfColumn
```

### Changed

- Removed direct support converting datetime string to `\DateTimeImmutable`.
  Function `DATE_FORMAT` knows convert string to `\DateTimeImmutable` itself.
  Cast to `DateTimeImmutable` will be possible in future by `CAST` statement or other function, it is not done yet

## [2.1.0]

### Added

- supports for `RIGHT JOIN`
- 3 new functions
  - `IF`
  - `IFNULL`
  - `ARRAY_FILTER`
- new directory provider `FQL\Stream\Dir` for reading content from directory supporting all FiQueLa features
- FQL supports commented lines and multi-line comments. These comments are ignored during parsing.
  - Single-line comments start with `#` or `--`
  - Multi-line comments are enclosed in `/* ... */`

### Changed

- Improved `FQL\Sql\SqlLexer` for better tokenization
- Changed regex for FQL tokenizer for supports dot path access as one token
- Refactored `FQL\Traits\Helpers\NestedArrayAccessor` and created new `FQL\Traits\Helpers\EnhancedNestedArrayAccessor` trait

Supports:
 - Standard access: `a.b.c`
 - Indexed access: `a.b.0.c`
 - Iterated access: `a.b[].c.d`
 - Escaped keys: \`key.with.dot\`, \`key with space\`
 - Indexed access into scalar via [index] if scalar is wrapped (e.g., x[0])

## [2.0.16]

- Improve `LENGTH` function and extends support to non-string values
- Fixed FQL parsing utf-8 special chars

## [2.0.15]

- Improved FQL parser to parse parameters for `IN` and `NOT IN` operators

## [2.0.14]

- Finally fixed and tested issue with generating provide sources from FileQuery
- Conditions are now evaluated left-part non-existence fields like `null` values

## [2.0.13]

- Fixed generating providing source for CSV files

## [2.0.12]

- interface `FQL\Interface\Query` has been extended with new method `provideFileQuery(): FQL\Query\FileQuery`. It is useful for
  getting parsed information about stream.

## [2.0.11]
- Do not throw an exception when field in condition does not exist. It was last place where was throwing an exception,
and we need to compare values through `IS NULL` or `IS NOT NULL`.
- Fixed parsing `DATE_FORMAT` second parameter and setting the default value to `c` format (`Y-m-d\TH:i:sP`).

## [2.0.10]
- hotfix, removed dump function
- Use this version instead of v2.0.9.

## [2.0.9]

- Previous fix for loading csv data with more attributes is fixing parsing only but this fix is knows works with files properly at FQL parser too
- Parsing `ORDER BY` clause supports default sorting by `ASC` when not specified
 
## [2.0.8]

- Fixed support for loading csv data with more attributes

```sql
SELECT * FROM [csv](file.csv, utf-8, ";").*
```

## [2.0.7]

- Fixed support for comparing data types with `IS` or `IS_NOT` operator for fql syntax

## [2.0.6]

- Fiquela conditions support compare values between row fields

## [2.0.5]

- Fixed evaluating `LIKE` operator 

## [2.0.4]

- Fixed processing of fulltext function when value of selected field is `null` 

## [2.0.3]

- Fixed tokenization when using zero compare value
- try to fix matching types when using operator `IS`

## [2.0.2]

- Rename `COMBINE` to `ARRAY_COMBINE`
- Added new function `ARRAY_MERGE` for merging two arrays
- Automatically recognize date from selected string and cast it to `\DateTimeImmutable`
- When `\DateTimeImmutable` casting to the string, it will be formatted to `c` format (`Y-m-d\TH:i:sP`)
- Added new function `DATE_FORMAT` for formatting `\DateTimeImmutable` to string

## [2.0.1]

- Fixed issue with parsing `EXCLUDE` clause 
- Improved accessor `[]->key` now supports associative arrays by wrapping them into a single-item list, allowing uniform iteration behavior.
- Replace some string by constant at sql parser
- Added new function `COMBINE` for combining two arrays

## [2.0.0]

- Package was renamed from **U**ni**Q**ue**L** to **F**i**Q**ue**L**a to better reflect what the library does
- Namespace `UQL` moved to `FQL`
- Rewritten most of the code
- Rewritten documentation
- Increased number of test and asserts from 62/304 to 171/596

### Added

#### File formats
- Added new `FQL\Stream\JsonStream` class allows parsing JSON data as a stream
- Added new `FQL\Stream\NDJson` class allows parsing [NDJSON](https://github.com/ndjson/ndjson-spec) data as a stream

#### Functions
- Added support for `DISTINCT` clause
- Added support for `EXCLUDE` clause usable at `SELECT` statement
- Added support for creating own functions for [Fluent API](docs/fluent-api.md).
- Added support for grouping data by `GROUP BY` clause
- `DISTINCT` and `GROUP BY` are not compatible with each other
- Refactored `FQL\Functions` namespace folder structure
- Supports new aggregate functions: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX` and `GROUP_CONCAT`
- Added new functions: `FROM_BASE64`, `TO_BASE64`, `RANDOM_STRING`, `RANDOM_BYTES` and `MATCH() AGAINST()`
- `LIKE` operator supports the same wildcards as MySQL 
- Refactored using conditions in `WHERE` and `HAVING` clauses

#### Utils
- Refactored tests namespace to psr-4 standard
- Added benchmarking tests for queries
- Extends exception base for better exception handling
- Extended documentation

### Changed

#### Results
- Refactored fetching the results
- Interface `FQL\Query\Query` removed fetching methods and replaced by `execute()` method
instead.
- Method `execute()` returns `FQL\Result\ResultProvider` object that implements missing fetching methods.
- `execute()` decide which results are used (`FQL\Result\Stream` or `FQL\Result\InMemory`) or you can specify it manually.
- `FQL\Results\ResultProvider` knows use these functions `COUNT`, `SUM`, `AVG`, `MIN`, and `MAX`

#### Helpers and Traits
- Helpers are refactored as traits
  - `FQL\Helpers\ArrayHelper` moved to `FQL\Traits\Helpers\NestedArrayAccessor`
  - `FQL\Helpers\StringHelper` moved to `FQL\Traits\Helpers\StringOperations`

#### SQL like syntax
- Extends SQL parser to support new functionalities
- Support select functions like `COUNT`, `SUM`, `AVG`, `MIN`, `MAX` and `COALESCE` and others are usable in `SELECT` clause
- Support `EXCLUDE` clause
- Support `MATCH() AGAINST()` function for full-text search
- Support `DISTINCT` clause
- Support `GROUP BY` clause with more fields at once
- Support `HAVING` clause
- Support `OFFSET` clause
- Newly support `ORDER BY` more fields at once
- `FQL\Sql\Sql` parser knows set the base path for using FileQuery syntax

#### Debugger
- `FQL\Helpers\Debugger` moved to `FQL\Query\Debugger`
- Method `end()` renamed to `split()`
- Method `finish()` renamed to `end()`
- Added SQL syntax highlighting, just use `FQL\Query\Debugger::highlightSQL($sql)` method
- Edits single line output

### Issues
- Finally fixed issue with grouping `WHERE` or `HAVING` conditions
- Fixed issue when splitting time in `Query\Debugger`

---

_Note: The changelog begins with version 2.0.0. Older changes are not included in this document._
