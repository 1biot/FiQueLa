# FiQueLa — File Query Language

> _[fi-kju-ela]_ · Query files like a database. No database required.

![Packagist Version](https://img.shields.io/packagist/v/1biot/fiquela)
[![CI](https://github.com/1biot/fiquela/actions/workflows/ci.yml/badge.svg)](https://github.com/1biot/fiquela/actions/workflows/ci.yml)
![Packagist Dependency Version](https://img.shields.io/packagist/dependency-v/1biot/fiquela/php)
![Packagist License](https://img.shields.io/packagist/l/1biot/fiquela)

![Coverage](https://img.shields.io/badge/coverage-92.28%25-lightgreen)
![PHPUnit Tests](https://img.shields.io/badge/PHPUnit-tests%3A_2920-lightgreen)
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

Declare one or more Common Table Expressions before the main `SELECT`, then reference them by name in `FROM`, `JOIN`, or `UNION` branches. A CTE is read lazily: its body runs only when the outer query reads it, and its rows stream from the source file unless the body has a `JOIN` or `ORDER BY`. A CTE referenced more than once runs once: its rows are kept serialized (in memory up to 8 MB, in a temporary file past it) and every reference replays them — perfect for self-joins or eliminating repetition across `UNION` branches.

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
```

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
| stream | null    | 178 362  | 4 230.1  | 61%          | 15.2        |
| where  | 178 362 | 95 110   | 1 840.3  | 27%          | 0.4         |
| group  | 95 110  | 42       | 810.5    | 12%          | 38.6        |
| sort   | 42      | 42       | 2.1      | <1%          | 0.6         |
```

`time_ms` is each phase's own work: a phase is charged only while it is the one running, so phases never overlap and `duration_pct` is its share of all of them. `mem_peak_kb` is how much each phase raised the query's memory high-water mark, in KiB. A phase that hands each row on shows about 0; a phase that collects rows — ORDER BY, JOIN, GROUP BY, a CTE kept in memory, UNION — shows what it collected. It is a contribution to the peak, not the most the phase held: a phase that reuses memory an earlier phase already freed does not raise the peak again. It is measured from the memory in use when the query starts: EXPLAIN ANALYZE resets PHP's peak (`memory_reset_peak_usage()`), so neither an earlier peak of the process nor memory the caller holds counts. That reset is process-wide: after EXPLAIN ANALYZE, `memory_get_peak_usage()` starts from the query. Plain EXPLAIN measures nothing (`null`) and leaves the peak alone.

A query that reads a CTE shows the CTE's body first, each phase named `<cte>.<phase>`, and its `stream` (or `join`) says how it got the rows: `streamed`, `in memory: JOIN, ORDER BY`, or `collected once, replayed` for a CTE read more than once.

```sql
EXPLAIN ANALYZE
WITH spent AS (
    SELECT id, name, o.total_price AS price
    FROM json(users.json).data.users
    INNER JOIN xml(orders.xml).orders.order AS o ON id = o.user_id
    ORDER BY price DESC
)
SELECT name, price FROM spent WHERE price > 150
```

```
| phase        | rows_in | rows_out | note                                        |
|--------------|---------|----------|---------------------------------------------|
| spent.stream | null    | 4        | read source json(users.json).data.users     |
| spent.join   | 4       | 5        | INNER JOIN AS o ON id = o.user_id (…)       |
| spent.sort   | 5       | 5        | order by price desc                         |
| stream       | null    | 5        | read CTE spent (in memory: JOIN, ORDER BY)  |
| where        | 5       | 4        | filtered (where)                            |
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
