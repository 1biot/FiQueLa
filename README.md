# FiQueLa — File Query Language

> _[fi-kju-ela]_ · Query files like a database. No database required.

![Packagist Version](https://img.shields.io/packagist/v/1biot/fiquela)
[![CI](https://github.com/1biot/fiquela/actions/workflows/ci.yml/badge.svg)](https://github.com/1biot/fiquela/actions/workflows/ci.yml)
![Packagist Dependency Version](https://img.shields.io/packagist/dependency-v/1biot/fiquela/php)
![Packagist License](https://img.shields.io/packagist/l/1biot/fiquela)

![Coverage](https://img.shields.io/badge/coverage-92.33%25-lightgreen)
![PHPUnit Tests](https://img.shields.io/badge/PHPUnit-tests%3A_2803-lightgreen)
![PHPStan](https://img.shields.io/badge/phpstan-level_8-lightgreen)

**FiQueLa** brings SQL querying to structured files. Filter, join, group, aggregate, and export data from XML, CSV, JSON, NDJSON, YAML, NEON, XLSX, ODS, Parquet, and HTTP access logs — using familiar SQL syntax or a fluent PHP API.

```sql
SELECT brand, COUNT(id) AS products, AVG(price) AS avg_price
FROM csv(catalog.csv, delimiter: ";").*
WHERE in_stock = "yes" AND price > 100
GROUP BY brand
HAVING products > 5
ORDER BY avg_price DESC
LIMIT 10
```

---

## Why FiQueLa?

- **No database setup** — query files directly, just PHP and Composer
- **Familiar SQL** — `SELECT`, `WHERE`, `JOIN`, `GROUP BY`, `HAVING`, `ORDER BY`, `UNION`, `WITH` (CTE), `INTO` and more
- **Cross-format joins** — join a CSV against an XML feed against a JSON file in one query
- **Stream-first** — large files are processed row by row with low memory overhead
- **Expression evaluator** — arithmetic, functions, and nested expressions everywhere

---

## Supported Formats

| Format          | Key        | Read | Write (INTO) |
|-----------------|------------|------|--------------|
| CSV             | `csv`      | ✅    | ✅            |
| XML             | `xml`      | ✅    | ✅            |
| JSON (stream)   | `jsonFile` | ✅    | ✅            |
| JSON            | `json`     | ✅    | ✅            |
| NDJSON          | `ndJson`   | ✅    | ✅            |
| XLSX            | `xls`      | ✅    | ✅            |
| ODS             | `ods`      | ✅    | ✅            |
| YAML            | `yaml`     | ✅    | —            |
| NEON            | `neon`     | ✅    | —            |
| Parquet         | `parquet`  | ✅ ¹  | —            |
| HTTP access log | `log`      | ✅    | —            |
| Directory       | `dir`      | ✅    | —            |

¹ Needs the optional `flow-php/parquet` package and PHP 8.3+, see [Installation](#installation).

---

## Installation

```bash
composer require 1biot/fiquela
```

Requires PHP 8.2+ with `ext-fileinfo`, `ext-json`,  `ext-mbstring`, `ext-xmlreader`, `ext-libxml` and
`ext-iconv`.

The list of functions is cached in a JSON file, `fiquela-functions.cache.json`: in the folder set by
`FunctionRegistry::setCacheDir()`, else in the library folder if it is writable, else in a private folder of
the current user in the system temp directory (`fiquela-<uid>`, permissions `0700`). The cache needs `ext-posix` to
check who owns the file and is not used on Windows; without it the list is read from the neon files in every
process. The file is data, never run as code. It is ignored, and the list is read from the neon files again, when
it is a symlink, belongs to another user, may be written by others or holds anything but the list as the library
writes it, a class that is not the function it is listed as included. The PHP cache file of 3.10.0 and older
(`fiquela-functions.compiled.php`) is no longer read and can be deleted.

Reading Parquet files is optional and needs PHP 8.3+ with `ext-bcmath` and `ext-zlib`. The native
[`flow-php/arrow-ext`](https://flow-php.com/documentation/components/extensions/arrow-ext/) extension, when loaded,
makes it faster:

```bash
composer require flow-php/parquet
```

---

## Quick Start

**FQL string** — write queries just like SQL:

```php
use FQL\Query\Provider;

$results = Provider::fql("
    SELECT name, brand, ROUND(price, 2) AS price
    FROM xml(feed.xml).SHOP.SHOPITEM
    WHERE price > 100 AND in_stock = 'yes'
    ORDER BY price DESC
    LIMIT 20
")->execute()->fetchAll();
```

**Fluent API** — chain PHP methods:

```php
use FQL\Enum\Operator;
use FQL\Query\Provider;

$results = Provider::fromFileQuery('xml(feed.xml).SHOP.SHOPITEM')
    ->select('name', 'brand')
    ->round('price', 2)->as('price')
    ->where('price', Operator::GREATER_THAN, 100)
    ->and('in_stock', Operator::EQUAL, 'yes')
    ->orderBy('price')->desc()
    ->limit(20)
    ->execute()
    ->fetchAll();
```

---

## Core Features

### Joins — across files and formats

Join data from different files and formats in a single query. Left, right, inner, full outer, and subquery joins are all supported.

```sql
SELECT p.name, p.price, c.name AS category
FROM csv(products.csv).* AS p
LEFT JOIN json(categories.json).categories AS c
    ON p.category_id = c.id
WHERE p.price > 500
ORDER BY p.price DESC
```

```php
use \FQL\Enum\Operator;
use \FQL\Query\Provider;

$products   = Provider::fromFileQuery('csv(products.csv).*');
$categories = Provider::fromFileQuery('json(categories.json).categories');

$results = $products
    ->select('name', 'price')
    ->select('c.name')->as('category')
    ->leftJoin($categories, 'c')
        ->on('category_id', Operator::EQUAL, 'id')
    ->where('price', Operator::GREATER_THAN, 500)
    ->orderBy('price')->desc()
    ->execute();
```

The `ON` condition is written as in `WHERE`: the sides of `=` can come in either order
(`ON c.id = p.category_id`), and any operator, `AND`/`OR`, parentheses and expressions work
(`ON c.id = p.category_id AND c.active = true`). A column without a prefix pairs with the other
side of its comparison (`ON c.id = category_id`); compared with a literal it belongs to the
tables before the join, as in `WHERE`. Keys compare as `=` and `==` do in `WHERE`, except that
`NULL` and an empty string match nothing. In the fluent API, `on()` also takes the whole
condition as one string, and several `on()` calls are joined by `AND`. `SELECT *` returns the
columns of the `FROM` source followed by each joined row under its alias.

### UNION — merge results from multiple sources

Combine results from different files, formats, or filter conditions. `UNION` deduplicates, `UNION ALL` keeps every row.

```sql
SELECT id, name, price, "warehouse_a" AS source
FROM csv(warehouse_a.csv).*
WHERE price < 100
UNION ALL
SELECT id, name, price, "warehouse_b" AS source
FROM xml(warehouse_b.xml).ITEMS.ITEM
WHERE price < 100
```

### WITH — named, reusable sub-queries (CTE)

Declare one or more Common Table Expressions before the main `SELECT`, then reference them by name in `FROM`, `JOIN`, or `UNION` branches. Each CTE is materialised once and shared between references — perfect for self-joins or eliminating repetition across `UNION` branches.

```sql
WITH expensive AS (
    SELECT id, name FROM json(products.json).data.products
    WHERE price >= 300
),
     overlap AS (
    SELECT id FROM expensive
)
SELECT p.name
FROM json(products.json).data.products AS p
INNER JOIN overlap AS o ON id = o.id
```

Forward-chaining is allowed (later CTEs may reference earlier ones); `WITH RECURSIVE` is not yet supported.

### Expression Evaluator

FiQueLa 3.0 evaluates arithmetic, function calls, and nested expressions anywhere — in `SELECT`, `WHERE`, `HAVING`, `ORDER BY`, and `ON` conditions.

```sql
-- arithmetic in SELECT
SELECT name, price * 1.21 AS price_with_vat, price * qty AS total

-- function call on left-hand side of WHERE
SELECT * FROM csv(users.csv).* WHERE LOWER(email) LIKE "%@example.com"

-- arithmetic in WHERE
SELECT * FROM csv(orders.csv).* WHERE price * (1 + vat_rate) > 1000

-- parentheses and a unary minus
SELECT name, (price - cost) * 1.21 AS margin, -qty AS returned

-- aggregate expression in HAVING
SELECT brand, SUM(price * qty) AS revenue
FROM csv(items.csv).*
GROUP BY brand
HAVING SUM(price * qty) > 50000

-- aggregates inside expressions, in HAVING and ORDER BY without an alias
SELECT brand, ROUND(AVG(price), 2) AS avg_price
FROM csv(items.csv).*
GROUP BY brand
HAVING COUNT(*) > 1
ORDER BY MAX(price) DESC

-- a SELECT alias in HAVING, also without GROUP BY
SELECT id, LOWER(brand) AS b
FROM csv(items.csv).*
HAVING b != "unknown"
```

`WHERE` runs before `SELECT`, so it cannot read a SELECT alias, as in SQL: reading an alias in `WHERE` throws
`QueryLogicException`. Repeat the alias's expression in `WHERE` (`WHERE LOWER(brand) != "unknown"`), or filter by
the alias in `HAVING`. A source column with the same name as an alias is read as any column; in a source without a
fixed set of columns (JSON, XML, …) a row without that field throws when the name is read, so a `CASE` branch that
is not taken does not. Names follow the rules of field access: `` `b` `` is the alias `b`, `` `b.label` `` the alias
``AS `b.label` ``, and `WHERE info.price` reads the path of the source even when `AS info.price` is selected.

FQL joins the conditions of a group from left to right: `a OR b AND c` means `(a OR b) AND c`, not `a OR (b AND c)` as in SQL. Use parentheses when you mix `AND` and `OR`; the linter warns about it (`mixed-and-or`).

### Aggregation

Full `GROUP BY` with aggregate functions, `HAVING` filtering, and `DISTINCT` support.

```sql
SELECT
    category,
    COUNT(id) AS products,
    SUM(price) AS revenue,
    AVG(price) AS avg_price,
    MIN(price) AS cheapest,
    MAX(price) AS most_expensive,
    GROUP_CONCAT(DISTINCT name, " | ") AS product_list
FROM json(products.json).products
GROUP BY category
HAVING products > 10
ORDER BY revenue DESC
```

### Rich Filtering

```sql
-- type checking
WHERE price IS NUMBER AND tags IS ARRAY AND deleted_at IS NULL

-- pattern matching
WHERE name LIKE "%wireless%" AND sku REGEXP "^[A-Z]{2}-\d{4}$"

-- ranges and lists
WHERE price BETWEEN 100 AND 500
AND status IN ("active", "pending")

-- nested condition groups
WHERE price > 100
  AND (stock > 0 OR featured = true)
  AND (category = "electronics" OR discount > 0.2)
```

### Export with INTO

Write query results directly to a file. Directories are created automatically; existing files are never silently overwritten.
The rows are written to a hidden temporary file in the target's folder (`.fiquela-<random>.tmp`), and the target
appears only once all of them are written. It is created with `link()`, which never replaces a file another process
created meanwhile, so the folder must be on a file system with hard links and `link()` must not be disabled. When the
query fails, nothing of it is left: neither the temporary file nor the folders it created, so the corrected query can
write the same file. A write that fails, as on a full disk, fails the query in every format. The target's path is
resolved as the file system resolves it, each `..` after the part before it, and a `file://` URL is the path PHP opens
for it. With the PHP API, `into()` returns the file query of the file written, and a target that is a stream
(`into('csv("php://output")')`, a stream wrapper) is written directly, row by row: it is refused as existing only when
the stream can tell, and a failed query leaves in it what was written.

```sql
-- filter and export to a different format
SELECT name, price, brand
FROM xml(feed.xml).SHOP.SHOPITEM
WHERE price > 500
ORDER BY price DESC
INTO csv(exports/premium.csv)

-- convert between formats
SELECT * FROM csv(data.csv).* INTO json(data.json).root.items
SELECT * FROM json(data.json).root.items INTO xlsx(data.xlsx).Sheet1.A1
```

Supported output formats: **CSV**, **JSON**, **NDJSON**, **XML**, **XLSX**, **ODS**.

Columns with integer keys, as a CSV read with `useHeader: "0"` has them, are named by the key as text: JSON and
NDJSON write objects with the keys `"0"`, `"1"`, …, CSV, XLSX and ODS the header `0,1,…`. An XML name cannot start
with a digit, so the column `0` is the element `<field_0>`; the writer prepends `field_` to every name that does not
start with a letter or `_`, and writes other characters that may not be in a name as `_`. Two columns that would get
the same element name (`0` next to `field_0`, `a b` next to `a_b`) would read back as one field, so such a row
throws `InvalidArgumentException` before any of it is written: give one of them a different alias.

Text written to JSON, NDJSON and XML must be valid UTF-8: read a source in another encoding with its encoding
(`csv(data.csv, "windows-1250")`). XML also cannot hold control characters other than tab, line feed and carriage
return. A row with such text throws `UnexpectedValueException` and the export leaves no file.

### Functions

**String:** `CONCAT`, `CONCAT_WS`, `UPPER`, `LOWER`, `SUBSTRING`, `REPLACE`, `LPAD`, `RPAD`, `EXPLODE`, `IMPLODE`, `LOCATE`, `REVERSE`, `MATCH AGAINST`

**Math:** `ROUND`, `CEIL`, `FLOOR`, `MOD`

**Utility:** `IF`, `CASE WHEN`, `COALESCE`, `NULLIF`, `CAST`, `DATE_FORMAT`, `NOW`, `CURDATE`, `RANDOM_STRING`, `BASE64_ENCODE`, `BASE64_DECODE`

**Aggregate:** `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `GROUP_CONCAT` — all with optional `DISTINCT`

### EXPLAIN ANALYZE

Profile query execution without leaving PHP. Every pipeline phase reports row counts, wall time, and memory usage.

```sql
EXPLAIN ANALYZE
SELECT brand, COUNT(id) AS products, SUM(price) AS revenue
FROM csv(catalog.csv, delimiter: ";").*
GROUP BY brand
ORDER BY revenue DESC
```

```
| phase  | rows_in | rows_out | time_ms  | duration_pct | mem_peak_kb |
|--------|---------|----------|----------|--------------|-------------|
| stream | null    | 178 362  | 4 230.1  | 61%          | 14 231.5    |
| where  | 178 362 | 95 110   | 1 840.3  | 27%          | 14 231.5    |
| group  | 95 110  | 42       | 810.5    | 12%          | 18 540.2    |
| sort   | 42      | 42       | 2.1      | <1%          | 18 540.2    |
```

### HTTP Access Log Parsing

Query Nginx and Apache access logs with standard FQL — filter by status code, group by path, aggregate response times.

```sql
SELECT path, COUNT(*) AS hits, AVG(timeServeRequest) AS avg_ms
FROM log(access.log, "nginx_combined").*
WHERE status >= 400
GROUP BY path
ORDER BY hits DESC
LIMIT 20
```

Custom log formats via Apache `log_format` pattern:

```sql
FROM log(access.log, format: "custom", pattern: "%h %t %r %>s %D").*
```

---

## Two Query Styles

FiQueLa supports both styles interchangeably — pick whichever fits your workflow.

|                 | FQL string             | Fluent API              |
|-----------------|------------------------|-------------------------|
| Familiarity     | SQL developers         | PHP developers          |
| Dynamic queries | String interpolation   | Method chaining         |
| IDE support     | —                      | Autocomplete, types     |
| Readability     | High for complex joins | High for simple filters |

---

## Fetching Results

```php
$results = $query->execute();

// all rows as array
$rows = $results->fetchAll();

// first row only
$row = $results->fetch();

// single scalar value
$value = $results->fetchSingle('price');

// map to DTO
$dtos = $results->fetchAll(ProductDTO::class);

// stream row by row (low memory)
foreach ($results->getIterator() as $row) {
    // process $row
}
```

---

## Ecosystem

| Project                                                 | Description                                                              |
|---------------------------------------------------------|--------------------------------------------------------------------------|
| [**FiQueLa CLI**](https://github.com/1biot/fiquela-cli) | Interactive REPL and command-line querying with paginated table output   |
| [**FiQueLa API**](https://github.com/1biot/fiquela-api) | RESTful server with JWT auth, file management, query history, and export |
| [**FiQueLa Studio**](https://studio.fiquela.io)         | Web-based visual query explorer — connect to any FiQueLa API instance    |

```bash
# Install CLI
curl -fsSL https://raw.githubusercontent.com/1biot/fiquela-cli/main/install.sh | bash

# Interactive REPL
fiquela-cli --file=data.csv

# Single query
fiquela-cli "SELECT name, price FROM csv(data.csv).* WHERE price > 100;"
```

[![Deploy to DigitalOcean](https://www.deploytodo.com/do-btn-blue.svg)](https://cloud.digitalocean.com/apps/new?repo=https://github.com/1biot/fiquela-api/tree/main?refcode=92025543cb9f)

---

## Known Limitations

- `JOIN` keeps the joined (right) source in memory as PHP arrays
- A `JOIN` whose `ON` has no equality between the two sides (`ON p.price > c.limit`) compares every pair of rows
- A `JOIN` key compared by `=` that is `true`, a float beyond 2^53 or an array holding `NULL` or a boolean equals values of different kinds (`true = 2`), so its row is compared with every row of the other table
- Sorted and joined results keep their rows serialized in a temporary stream: 8 MB in memory, then a file in the system temp directory for as long as the result object lives — plan temp disk space for very large results (on tmpfs it is memory again)
- `INTO` throws `FileAlreadyExistsException` if the target file already exists

---

## Roadmap

- [ ] MessagePack format support
- [ ] Parquet writing (`INTO parquet(...)`)
- [ ] Redis / APCu hashmap cache for JOIN
- [ ] LSP server for `.fql` files (PhpStorm, VS Code)
- [x] ~~**Operator BETWEEN**: Add operator `BETWEEN` for filtering data and add support for dates and ranges.~~
- [x] ~~**XLS/XLSX**: Add Excel file support.~~
- [x] ~~**Custom cast type**: Add support for custom cast type for `SELECT` clause.~~
- [x] ~~**Add explain method**: Add method `explain()` for explaining query execution from actual query debugger and provide more complex information about query.~~
- [x] ~~**PHPStan 8**: Fix all PHPStan 8 errors.~~
- [x] ~~**Tests**: Increase test coverage (80%+).~~
- [x] ~~**Optimize GROUP BY**: Optimize `GROUP BY` for more memory efficient data processing.~~
- [x] ~~**DELETE, UPDATE, INSERT**: Support for manipulating data in files.~~ ~~- Instead of this, it will comes support
  for exporting data to files (CSV, NDJson, MessagePack, and more...) by `INTO` clause.~~
- [x] ~~**Documentation**: Create detailed guides and examples for advanced use cases.~~ - [docs.fiquela.io](https://docs.fiquela.io)
- [x] ~~**Tests**: Increase test coverage (90%+).~~
- [x] ~~**Parquet**: Read Parquet files (`parquet(...)`), natively with `flow-php/arrow-ext`.~~

---

## Documentation

Full documentation at **[docs.fiquela.io](https://docs.fiquela.io)**

---

## Contributing

Contributions are welcome! Fork the repo, create a branch, make your changes, and open a pull request. All tests must pass.

```bash
composer install
composer test       # PHP CodeSniffer, PHPStan level 8, PHPUnit
composer examples   # run example queries
```
