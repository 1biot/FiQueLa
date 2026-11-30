# Fluent API

Fluent API is a way to build queries in a more readable and maintainable way. It is a chain of methods that can be called

**table of contents**:

* _1_ - [Select and Alias Fields](#va-joining-data-sources)
* _2_ - [Functions](#va-joining-data-sources)
* _3_ - [Joining Data Sources](#va-joining-data-sources)
* _4_ - [Conditions](#va-joining-data-sources)
* _5_ - [Grouping and Aggregations](#vb-aggregations-and-functions)
* _6_ - [Sorting and Filtering](#vc-sorting-and-filtering)
* _7_ - [Pagination and Limits](#vd-pagination-and-limits)
* _8_ - [Explain](#explain)
* _9_ - [Union](#9-union)
* _10_ - [Into](#10-into)
* _11_ - [Describe](#11-describe)

## 1. Select and Alias Fields

Use this method to customize the fields included in your query results. It supports dot notation for selecting nested fields. If you call the `select()`
 method multiple times, the fields will be merged into a single selection.

**Examples:**

```php
$query->select('id, name, address.city, address.state');
```

is the same as:

```php
$query->select('id', 'name', 'address.city', 'address.state');
```

and same as:

```php
$query->select('id', 'name')
    ->select('address.city', 'address.state');
```

The `as()` method is context-aware — it aliases the last operation depending on what was called before it:
- After `select()` or a function method: aliases the last selected field
- After `from()`: aliases the FROM source
- After `join()`/`innerJoin()`/`leftJoin()`/`rightJoin()`/`fullJoin()`: aliases the last join

```php
$query->select('id')->as('clientId');
```

An alias with an unquoted dot nests the value in the result row, and a trailing `[]` makes it a
list. Backticks keep a literal key. See
[Nested aliases](file-query-language.md#nested-aliases-output-paths) for the rules.

```php
$query->select('code')->as('product.code')      // ['product' => ['code' => …]]
    ->select('tag')->as('product.tags[]')        // ['product' => [… 'tags' => [tag]]]
    ->select('pairCode')->as('`pair.code`');      // ['pair.code' => …]
```

Using `DISTINCT` will remove duplicate values from the selected fields.

```php
$query->select('id', 'name')->distinct();
```

`selectAll()` can be combined with additional fields, matching MySQL behavior.

```php
$query->selectAll()
    ->select('totalPrice');
```

### FROM Alias

You can alias the `FROM` source to create a namespace for field access. This is useful when combining with JOINs to disambiguate fields.

```php
$query->from('data.products')->as('p')
    ->select('p.name', 'p.price');
```

Use `p.*` to select all fields from the aliased source:

```php
$query->from('data.products')->as('p')
    ->select('p.*');
```

Using `EXCLUDE` will remove the selected fields from the query results. It's useful when you're applying functions
in the SELECT clause and don't want those fields included in the output. Dot notation is supported for nested fields.

```php
$query->select('id', 'name')
    ->round('totalPrice', 2)->as('finalPrice')
    ->exclude('totalPrice');

// results
// [
//     'id' => 1,
//     'name' => 'John Doe',
//     'finalPrice' => 100.23 // for example, the original value of totalPrice was 100.234567, but it was excluded.
// ]
```

**Limitation:**

```php
$query->select('id', 'name')->as('o');
```

Creates an alias only for the last selected field, which is `name` like `id, name AS o`

## 2. Functions

Use this method to apply functions to the fields in your query results. You can use the `as()` method to alias the
result of the function.

### String functions

| Function       | Description                                                    |
|----------------|----------------------------------------------------------------|
| `concat`       | Concatenate values with no separator.                          |
| `concatWS`     | Concatenate values with separator.                             |
| `lower`        | Convert string to lower case.                                  |
| `upper`        | Convert string to upper case.                                  |
| `reverse`      | Reverse string.                                                |
| `explode`      | Split string to array.                                         |
| `implode`      | Join array to string.                                          |
| `fromBase64`   | Decode base64 string.                                          |
| `toBase64`     | Encode string to base64.                                       |
| `randomString` | Generates random string.                                       |
| `matchAgainst` | Create a score by matching against query                       |
| `lpad`         | Left pad string with another string.                           |
| `rpad`         | Right pad string with another string.                          |
| `substring`    | Get substring of string.                                       |
| `locate`       | Find position of substring in string.                          |
| `replace`      | Replace all occurrences of a substring with another substring. |

**Example:**

```php
$query->concat('ArticleNr', 'CatalogNr')->as('CONCAT')
    ->concatWS('/', 'ArticleNr', 'CatalogNr')->as('CONCAT_WS')
    ->lower('name')->as('LOWER')
    ->upper('name')->as('UPPER')
    ->reverse('name')->as('REVERSE')
    ->explode('Partner_Article', '|')->as('EXPLODE')
    ->implode('categories[].id', '|')->as('IMPLODE')
    ->fromBase64('base64String')->as('BASE64_ENCODE')
    ->toBase64('string')->as('BASE64_DECODE')
    ->randomString(16)->as('RANDOM_STRING')
    ->matchAgainst(['name'], 'search query')->as('MATCH_AGAINST')
    ->lpad('name', 10, '0')->as('LPAD')
    ->rpad('name', 10, '0')->as('RPAD')
    ->substring('name', 0, 5)->as('SUBSTRING')
    ->locate('05', 'name')->as('LOCATE');
    ->replace('SQL Tutorial', 'SQL', 'HTML')->as('REPLACE');
```

### Utils functions

| Function           | Description                                                            |
|--------------------|------------------------------------------------------------------------|
| `arrayCombine`     | Combine two array with keys and array with values into a single array  |
| `arrayFiler`       | Filter array from empty values                                         |
| `arraySearch`      | Search the key for needle in the array                                 |
| `arrayMerge`       | Merge two arrays into a single array                                   |
| `colSplit`         | Split array field into columns with optional format and key field      |
| `cast`             | Cast value to the requested type                                       |
| `coalesce`         | Coalesce values (first non-null value)                                 |
| `coalesceNotEmpty` | Coalesce values when not empty (first non-empty value)                 |
| `formatDate`       | Format date field to string                                            |
| `fromUnixTime`     | Convert unix timestamp to date or time                                 |
| `strToDate`        | Parse string to date or time                                           |
| `dateDiff`         | Calculate difference between two dates                                 |
| `dateAdd`          | Add interval to date                                                   |
| `dateSub`          | Subtract interval from date                                            |
| `year`             | Get year from date                                                     |
| `month`            | Get month from date                                                    |
| `day`              | Get day of month from date                                             |
| `now`              | Get current date and time                                              |
| `currentTimestamp` | Get current unix timestamp                                             |
| `currentDate`      | Get current date                                                       |
| `currentTime`      | Get current time                                                       |
| `length`           | Get length of value. Recognizes arrays as count, null as 0 and strings |
| `randomBytes`      | Generates cryptographically secure random bytes.                       |
| `uuid`             | Generates a random UUID v4.                                            |
| `if`               | If condition, if true return first value, else second value            |
| `ifNull`           | If value is null return second value, else first value                 |
| `isNull`           | Check if value is null                                                 |
| `case`             | Case statement for multiple conditions                                 |

**Example:**

```php
$query->arrayCombine('fieldWithArrayKeys', 'fieldWithArrayValues')->as('ARRAY_COMBINE')
    ->arrayFilter('fieldWithArray')->as('ARRAY_FILTER')
    ->arraySearch('fieldWithArray', 'needle')->as('ARRAY_SEARCH')
    ->arrayMerge('fieldWithArray1', 'fieldWithArray2')->as('ARRAY_MERGE')
    ->colSplit('items', 'item_%index', 'id')
    ->case()
        ->whenCase('stock > 100', 'more than 100')
        ->whenCase('stock > 50', 'more than 50')
        ->whenCase('stock > 10', 'more than 10')
        ->whenCase('stock > 0', 'last stock items')
        ->elseCase('out of stock')
    ->endCase()->as('CASE_WHEN')
    ->coalesce('whatever', 'ArticleNr')->as('COALESCE')
    ->coalesceNotEmpty('whatever', 'ArticleNr')->as('COALESCE_NE')
    ->cast('price', \FQL\Enum\Type::FLOAT)->as('CAST')
    ->strToDate('dateString', '%Y-%m-%d')->as('STR_TO_DATE')
    ->formatDate('dateField', 'Y-m-d')->as('DATE_FORMAT')
    ->fromUnixTime('dateField', 'Y-m-d')->as('FROM_UNIXTIME')
    ->length('fieldWithArrayKeys')->as('keysCount')
    ->length('Hello world')->as('stringLength')
    ->randomBytes(16)->as('RANDOM_BYTES')
    ->if('`some field` IN (1, 2, 3)', 'true', 'false')->as('IF')
    ->ifNull('field', 'yes')->as('IFNULL')
    ->isNull('`whatever field`')->as('ISNULL')
    ->dateDiff('dateField1', 'dateField2')->as('DATE_DIFF')
    ->dateAdd('dateField', '+1 day')->as('DATE_ADD')
    ->dateSub('dateField', '+1 day')->as('DATE_SUB')
    ->year('dateField')->as('YEAR')
    ->month('dateField')->as('MONTH')
    ->day('dateField')->as('DAY')
    ->now()->as('NOW')
    ->currentTimestamp()->as('CURRENT_TIMESTAMP')
    ->currentDate()->as('CURDATE')
    ->currentTime()->as('CURTIME')
    ->uuid()->as('UUID');
```

### Hashing functions

| Function | Description                 |
|----------|-----------------------------|
| `md5`    | MD5 algorithm for hashing   |
| `sha1`   | SHA1 algorithm for hashing  |

**Example:**

```php
$query->md5('id')->as('MD5')
    ->sha1('name')->as('SHA1');
```

### Math functions

| Function | Description                 |
|----------|-----------------------------|
| `ceil`   | Round number up             |
| `floor`  | Round number down           |
| `modulo` | Modulo operation            |
| `round`  | Round number mathematically |
| `add`    | Add numbers or fields (variadic) |
| `subtract` | Subtract numbers or fields (variadic) |
| `multiply` | Multiply numbers or fields (variadic) |
| `divide` | Divide numbers or fields (variadic) |

**Example:**

```php
$query->ceil('price')->as('CEIL')
    ->floor('price')->as('FLOOR')
    ->modulo('price', 2)->as('MOD')
    ->round('price', 1)->as('ROUND')
    ->add('price', 10, 'tax')->as('ADD')
    ->subtract('price', 5, 'discount')->as('SUBTRACT')
    ->multiply('price', 1.2, 'taxRate')->as('MULTIPLY')
    ->divide('price', 1.2, 'taxRate')->as('DIVIDE');
```

### Custom functions

Write a class implementing `\FQL\Functions\Core\ScalarFunction` (or
`AggregateFunction`) and register it once in your application bootstrap
through the global `FunctionRegistry`. From then on, the name is available
through every public fluent helper and through FQL/SQL strings — the parser,
evaluator and fluent API all consult the same registry.

```php
use FQL\Functions\Core\ScalarFunction;
use FQL\Functions\FunctionRegistry;

final class Slugify implements ScalarFunction
{
    public static function name(): string
    {
        return 'SLUGIFY';
    }

    public static function execute(mixed $value): string
    {
        return preg_replace('/[^a-z0-9]+/i', '-', strtolower((string) $value));
    }
}

// Register once — typically in your DI/bootstrap code.
FunctionRegistry::register(Slugify::class);

// Then use it like any built-in, either as an expression string or nested.
$query->select('slugify(title) AS slug');
$query->where('slugify(name)', Operator::EQUAL, 'product-a');
```

Aggregate functions implement `AggregateFunction` and expose
`initial(array $options = []) → accumulate(mixed $acc, mixed $value) → finalize(mixed $acc)`.
The grouping phase drives them; you never construct an instance.

To replace a built-in with your own variant, use
`FunctionRegistry::override($class)`; to drop one entirely,
`FunctionRegistry::unregister($name)`. Functions loaded via a separate
neon config are available through `FunctionRegistry::loadConfig($neonPath)`.

`register()`, `override()` and `unregister()` change the registry of the
current process only; they are not written to the compiled cache
(`fiquela-functions.compiled.php`), which holds just the built-in functions
and the `loadConfig()` files. That is why the registration belongs in the
bootstrap that runs in every request / process. Registering the same name twice
in one process still throws `FunctionRegistrationException`. Call
`setCacheDir()` and `loadConfig()` before `register()` — both reload the
registry from its sources.


## 3. Joining Data Sources

Use `JOIN` to join data sources in your query. You can join multiple data sources in a single query.

### Join types

| Join type | Description      |
|-----------|------------------|
| `INNER`   | Inner join       |
| `LEFT`    | Left outer join  |
| `RIGHT`   | Right outer join |
| `FULL`    | Full outer join  |

**Example (fluent alias with `as()`):**

```php
use FQL\Enum\Operator;
use FQL\Query;

$innerData = Query\Provider::fromFileQuery('xml(file.xml).SHOP.SHOPITEM');
$leftData = Query\Provider::fromFileQuery('json(file.tmp).data.customers');

$query = Query\Provider::fromFile('./path/to/file.csv')
    ->innerJoin($innerData)->as('p')
        ->on('rightId', Operator::EQUAL, 'p.leftId')
    ->leftJoin($leftData)->as('c')
        ->on('rightId', Operator::EQUAL, 'c.leftId');
```

Alias can also be passed as the second parameter (backward-compatible):

```php
$query = Query\Provider::fromFile('./path/to/file.csv')
    ->innerJoin($innerData, 'p')
        ->on('rightId', Operator::EQUAL, 'p.leftId')
    ->leftJoin($leftData, 'c')
        ->on('rightId', Operator::EQUAL, 'c.leftId');
```

The join source can be any `Query` object, including one with its own SELECT, WHERE, or other clauses (subquery join):

```php
$filteredOrders = Query\Provider::fromFileQuery('xml(orders.xml).orders.order')
    ->select('id', 'user_id', 'total_price')
    ->where('total_price', Operator::GREATER_THAN, 100);

$query = Query\Provider::fromFileQuery('json(users.json).data.users')
    ->select('name')
    ->select('o.total_price')->as('totalPrice')
    ->leftJoin($filteredOrders)->as('o')
        ->on('id', Operator::EQUAL, 'user_id');
```

## 4. Conditions

Use the `where()` method to filter the data in your query results before any aggregation. You can use the `and()` and `or()` methods to combine
multiple conditions. Conditions support dot notation for nested fields and brings the support for grouping conditions with
`whereGroup()`, `andGroup`, `orGroup` and `endGroup()`.

The first argument of `where()`, `having()`, `and()`, `or()` and `xor()` is a field path or an SQL expression:

```php
$query->where('price', Operator::GREATER_THAN, 100)            // field path
    ->and('LOWER(name)', Operator::EQUAL, 'alpha')             // function call
    ->and('price * 2', Operator::LESS_THAN, 1000)              // arithmetic
    ->and('CASE WHEN stock > 0 THEN "yes" ELSE "no" END', Operator::EQUAL, 'yes');
```

- A field path (`price`, `brand.code`, `my-field`, `` `Název zboží` ``, and anything the expression parser
  cannot read, such as `items.0.price` or a field named `group`) is compared as before; a string value naming a
  field of the row compares with that field.
- An expression is evaluated exactly like the same condition written in FQL. The value is a literal — a string
  in quotes (`'"active"'`) is the text between them — and a backticked value (`` '`cost`' ``) is a column. The
  query prints the condition as FQL (`LOWER(name) = "alpha"`, `price * 2 < 1000`).
- Aggregates cannot be evaluated row by row in `HAVING`, in FQL or fluent alike:
  `having('SUM(price * 2)', …)` throws `QueryLogicException` (`Aggregate function SUM cannot be evaluated
  row-by-row`); alias the aggregate in `select()` and use the alias. A `HAVING` key that is exactly the name of a
  selected column (`sum('price')` without an alias is a column named `SUM(price)`) still reads that column.

### Logical operators

| Operator | Description  |
|----------|--------------|
| `AND`    | Logical AND  |
| `OR`     | Logical OR   |
| `XOR`    | Logical XOR  |

**Example:**

```php
$query->where(...)
    ->and(...)
    ->or(...)
    ->xor(...);
```

`where()` and `whereGroup()` always add to `WHERE`, `having()` and `havingGroup()` to
`HAVING`. `and()`, `or()` and `xor()` continue in the clause of the last `where()` /
`having()` (or the open group), so the calls can be mixed in any order:

```php
$query->groupBy('category')
    ->where('price', Operator::GREATER_THAN, 100)      // WHERE price > 100
    ->having('total', Operator::GREATER_THAN, 1)       // HAVING total > 1
    ->and('total', Operator::LESS_THAN, 10)            //   AND total < 10
    ->where('stock', Operator::GREATER_THAN, 0)        // WHERE … AND stock > 0
    ->and('active', Operator::EQUAL, true);            //   AND active = true
```

### Operators

Operators are enums that represent the comparison operators used in the conditions. To use operators, you must import the `Operator` enum.

```php
use FQL\Enum\Operator;
```

| Enum constant           | Operator      | Description                                                                                                 |
|-------------------------|---------------|-------------------------------------------------------------------------------------------------------------|
| `EQUAL`                 | `=`           |                                                                                                             |
| `EQUAL_STRICT`          | `==`          |                                                                                                             |
| `NOT_EQUAL`             | `!=`          |                                                                                                             |
| `NOT_EQUAL_STRICT`      | `!==`         |                                                                                                             |
| `GREATER_THAN`          | `>`           |                                                                                                             |
| `GREATER_THAN_OR_EQUAL` | `>=`          |                                                                                                             |
| `LESS_THAN`             | `<`           |                                                                                                             |
| `LESS_THAN_OR_EQUAL`    | `<=`          |                                                                                                             |
| `IN`                    | `IN`          | Compare if field is in array list.                                                                          |
| `NOT_IN`                | `NOT IN`      | Same as `IN` operator but with opposite result.                                                             |
| `LIKE`                  | `LIKE`        | Fully compatible `LIKE` in MYSQL databases. Supports `_` and `%`.                                           |
| `NOT_LIKE`              | `NOT LIKE`    | Same as `LIKE` operator but with opposite result.                                                           |
| `REGEXP`                | `REGEXP`      | Compare value with regular expression pattern.                                                              |
| `NOT_REGEXP`            | `NOT REGEXP`  | Same as `REGEXP` operator but with opposite result.                                                         |
| `IS`                    | `IS`          | Supported types: `BOOLEAN`, `TRUE`, `FALSE`, `NUMBER`, `INT`, `DOUBLE`, `STRING`, `NULL`, `ARRAY`, `OBJECT` |
| `NOT_IS`                | `IS NOT`      | Same as `IS` operator but with opposite result.                                                             |
| `BETWEEN`               | `BETWEEN`     | Compare if field is between two values.                                                                     |
| `NOT_BETWEEN`           | `NOT BETWEEN` | Same as `BETWEEN` operator but with opposite result.                                                        |

**Example:**

```php
use FQL\Enum\Operator;

$query->where('price', Operator::GREATER_THAN, 100)
    ->and('description', Operator::LIKE, '%very usefully')
    ->or('price', Operator::BETWEEN, [300, 500]);
```

### Grouping conditions

You can group conditions using the `whereGroup()`, `andGroup()`, `orGroup()` and `endGroup()` methods. This is useful
when you want to use more complex conditions.

**Example:**

```php
$query->where('price', Operator::GREATER_THAN, 100)
    ->andGroup()
        ->where('description', Operator::LIKE, '%very usefully')
        ->or('price', Operator::LESS_THAN_OR_EQUAL, 300)
        ->orGroup()
            ->where('price', Operator::EQUAL, 200)
            ->and('description', Operator::LIKE, '%very usefully')
        ->endGroup()
    ->endGroup()
    ->orGroup()
        ->where('price', Operator::LESS_THAN_OR_EQUAL, 300);
    ->endGroup();
```

This produces the following conditions:

```sql
price > 100
AND (
    description LIKE '%very usefully'
    OR price <= 300
    OR (
        price = 200
        AND description LIKE '%very usefully'
    )
)
```

## 5. Grouping and Aggregations

Use the `groupBy()` method to group the data in your query results. You can use the `having()` method to filter the grouped data.
Also, you can use these aggregations functions `count()`, `sum()`, `avg()`, `min()`, `max()`, `groupConcat()` and `collectObject()` methods to aggregate the data.
`count()`, `sum()`, `min()`, `max()` and `groupConcat()` accept a `bool $distinct` parameter.

`groupBy()` is last method that using dot notation for nested fields.

**Example:**

```php
$query->groupBy('category.id');
```

### Aggregations

| Function        | Description                                    |
|-----------------|------------------------------------------------|
| `count`         | Count rows                                     |
| `sum`           | Sum values                                     |
| `avg`           | Average values                                 |
| `min`           | Minimum value                                  |
| `max`           | Maximum value                                  |
| `groupConcat`   | Concatenate values                             |
| `collectObject` | Collect rows as an array of structured objects |

**Example:**

```php
$query->count('category.id')->as('COUNT')
    ->sum('price')->as('SUM')
    ->avg('price')->as('AVG')
    ->min('price')->as('MIN')
    ->max('price')->as('MAX')
    ->groupConcat('name')->as('GROUP_CONCAT')
    ->groupBy('category.id')
    ->having('COUNT', Operator::GREATER_THAN, 10)
    ->or('SUM', Operator::GREATER_THAN, 1000);
```

```php
$query->count('category.id', true)->as('COUNT_DISTINCT')
    ->sum('price', true)->as('SUM_DISTINCT')
    ->min('price', true)->as('MIN_DISTINCT')
    ->max('price', true)->as('MAX_DISTINCT')
    ->groupConcat('name', ',', true)->as('GROUP_CONCAT_DISTINCT');
```

### COLLECT_OBJECT

`collectObject()` accumulates source rows within a `GROUP BY` group into an **array of objects**
(`array<array<string, mixed>>`). Build the inner projection using `CollectObject` — a small
fluent builder with three surfaces: `select(...)` for inner SELECT items, `as(...)` to alias the
last selected item (mirrors the main Query pattern), and the `orderBy/asc/desc` trio inherited
from `Sortable` for optional inner ordering.

**Minimal example** — plain field selection with aliases:

```php
use FQL\Query\Builder\CollectObject;

$query->collectObject(
    (new CollectObject())
        ->select('productId')->as('id')
        ->select('productName')->as('name')
        ->select('price')
)->as('products')
    ->groupBy('categoryId');
```

**Complex example** — scalar functions and multi-key ORDER BY:

```php
use FQL\Query\Builder\CollectObject;

$query->select('categoryId')
    ->collectObject(
        (new CollectObject())
            ->select('productId')->as('id')
            ->select('CONCAT(productName, " (", code, ")")')->as('label')
            ->select('ROUND(price, 2)')->as('price')
            ->orderBy('price')->desc()
            ->orderBy('productName')->asc()
    )->as('products')
    ->groupBy('categoryId');
```

**Combined with other aggregations:**

```php
use FQL\Query\Builder\CollectObject;

$query->select('categoryId', 'categoryName')
    ->count('productId')->as('total')
    ->sum('price')->as('totalPrice')
    ->collectObject(
        (new CollectObject())
            ->select('productId')->as('id')
            ->select('productName')->as('name')
            ->select('ROUND(price, 2)')->as('price')
            ->orderBy('price')->desc()
    )->as('products')
    ->groupBy('categoryId');
```

**Compact form** — `select()` also accepts inline aliases and comma-separated multi-field
strings via `FieldListSplitter`, so a whole projection can fit in a single call:

```php
(new CollectObject())
    ->select('productId AS id, productName AS name, ROUND(price, 2) AS price')
    ->orderBy('price')->desc()
```

#### CollectObject builder methods

| Method                        | Description                                                                                                         |
|-------------------------------|---------------------------------------------------------------------------------------------------------------------|
| `select(string ...$fields)`   | Add one or more inner SELECT items. Each argument can be a single expression, an `expr AS alias`, or a comma list.  |
| `as(string $alias)`           | Alias the most recently added select item. Throws `LogicException` if called before any `select()`.                 |
| `orderBy($field, ?Sort $dir)` | Add an ORDER BY key (default `ASC`). Inherited from `Sortable`.                                                     |
| `asc()`                       | Set the last ORDER BY key to ascending.                                                                             |
| `desc()`                      | Set the last ORDER BY key to descending.                                                                            |

Any scalar function known to the parser — `CONCAT`, `ROUND`, `IF`, `COALESCE`, `UPPER`, `LOWER`,
arithmetic, … — works inside the `select()` string:

```php
(new CollectObject())
    ->select('IF(stock > 0, "in stock", "sold out")')->as('availability')
```

#### Semantics

- **Empty group** — produces no output row (consistent with all other aggregate functions).
- **Single-row group** — produces an array of length 1, not a scalar or nullable value.
- **`null` propagation** — unlike `sum()`/`avg()`, which skip nulls, `collectObject()` stores
  whatever the expression evaluator returns, including `null`.
- **Stable sort** — rows with equal sort keys preserve their accumulation (source) order.
- **`orderBy()` recognises projected aliases** — internally the builder runs a full Query over
  the accumulated rows, so `orderBy()` can reference both source columns and aliases declared
  via `->as(...)` (or inline `AS` inside the `select()` string). Standard SQL semantics:

  ```php
  (new CollectObject())
      ->select('ROUND(price, 2)')->as('roundedPrice')
      ->orderBy('roundedPrice')->desc()
  ```

#### Limitations (outside MVP)

The following features are not supported. Attempting to use them raises an
`InvalidArgumentException` at build time:

- `DISTINCT` inside the `CollectObject` builder
- `LIMIT` inside the `CollectObject` builder
- `WHERE` inside the `CollectObject` builder
- Nested `collectObject()` calls inside another `CollectObject`

## 6. Sorting

Use the `orderBy()` method to sort the data in your query results. You can use the `limit()` and `offset()` methods to filter the data.

### Sorting by

| Sorting by | Description  |
|------------|--------------|
| `ASC`      | Ascending    |
| `DESC`     | Descending   |

**Example:**

```php
use FQL\Enum\Sort;

$query->randomString(16)->as('RANDOM_STRING')
    ->orderBy('price', Sort::ASC)
    ->orderBy('name', Sort::DESC);
```

`orderBy()` takes a column, an alias or an expression (`orderBy('price * 2')`). A SELECT alias or field takes
precedence, other columns come from the source row, so `select('id')->orderBy('price')` and
`select('id', 'price')->exclude('price')->orderBy('price')` both sort by price. With `groupBy()` only output
columns and aggregates sort, and with `distinct()` a column that is not in the output throws
`QueryLogicException`; see [Sorting](file-query-language.md#8-sorting-and-filtering).

## 7. Pagination

Use the `limit()` and `offset()` methods to paginate the data in your query results.

**Example:**

```php
$query->offset(40)
    ->limit(20);
```

or you can use the `page()` method to paginate the data in your query results.

```php
$query->page(2, perPage: 20);
```

## 8. Explain

Use `explain()` to get a plan-only result and `explainAnalyze()` to execute the query and collect real row counts and
timings. The output is always a flat table (Results\InMemory).

Columns:
- `phase` — pipeline stage name (`stream`, `join`, `where`, `group`, `having`, `sort`, `limit`, `union`)
- `rows_in` — number of rows entering the phase (`null` for plan-only)
- `rows_out` — number of rows leaving the phase (`null` for plan-only)
- `filtered` — rows removed (`rows_in - rows_out`, `null` for plan-only)
- `time_ms` — wall-clock time in milliseconds (`null` for plan-only)
- `duration_pct` — percentage of total query time (`null` for plan-only)
- `mem_peak_kb` — peak memory usage in KB at end of phase (`null` for plan-only)
- `note` — human-readable description of the phase configuration

### Plan only (explain)

```php
$results = $query
    ->from('data.products')
    ->where('price', Operator::GREATER_THAN, 100)
    ->orderBy('name')
    ->limit(10)
    ->explain()
    ->execute();
```

### With analysis (explainAnalyze)

```php
$results = $query
    ->from('data.products')
    ->where('price', Operator::GREATER_THAN, 100)
    ->orderBy('name')
    ->limit(10)
    ->explainAnalyze()
    ->execute();
```

### Union sub-phases

When a query includes `UNION` or `UNION ALL`, the explain output includes union phases:

- **Single union**: phases are prefixed with `union_` (e.g. `union_stream`, `union_where`) followed by a summary row `union`.
- **Multiple unions**: phases are indexed (e.g. `union_1_stream`, `union_1_where`, `union_2_stream`) with summary rows `union_1`, `union_2`.

```php
$query1 = $stream->query()
    ->select('id')
    ->from('data.products')
    ->where('price', Operator::GREATER_THAN, 100);

$query2 = $stream->query()
    ->select('id')
    ->from('data.products')
    ->where('price', Operator::GREATER_THAN, 200);

$results = $query1
    ->unionAll($query2)
    ->explainAnalyze()
    ->execute();

// Phases: stream, union_stream, union_where, union
```

## 9. With (Common Table Expressions)

Register a named sub-query on a Query via `with()`. Mirrors the FQL `WITH name AS (...)`
syntax, providing a place to attach a meaningful name to a reusable Query object.

```php
use FQL\Stream\Json;

$json = Json::open('./examples/data/products.json');

$expensive = $json->query()
    ->select('id', 'name')
    ->from('data.products')
    ->where('price', Operator::GREATER_THAN_OR_EQUAL, 300);

$query = $json->query()->with('expensive', $expensive);

// Retrieve by name when composing JOIN / UNION:
$cte = $query->getCte('expensive');
$result = $json->query()
    ->select('p.id', 'p.name')
    ->from('data.products')
    ->innerJoin($cte, 'p')
    ->on('id', Operator::EQUAL, 'p.id')
    ->execute();
```

API surface:

| Method                                            | Purpose                                                  |
|---------------------------------------------------|----------------------------------------------------------|
| `with(string $name, Interface\Query $query)`      | Register the sub-query under `$name`; returns `$this`.   |
| `hasCte(string $name): bool`                      | True if a CTE with that name is registered.              |
| `getCte(string $name): ?Interface\Query`          | Returns the registered sub-query or `null`.              |
| `getCtes(): array<string, Interface\Query>`       | Full registry map (in registration order).               |

Duplicate names and empty names throw `Exception\AliasException`.

> **Note.** Fluent users can equally well pass sub-queries directly to `join()` / `union()`
> without ever calling `with()` — the registry exists for naming clarity, not for new
> capability. The one pattern the fluent API cannot satisfy is **FROM-position CTE
> reference** (`SELECT * FROM cte_name`), because a Query's source stream is bound at
> construction time. Use the FQL string parser via `\FQL\Sql\Provider::fql()` with a
> `WITH ... SELECT ... FROM cte` statement for that case — the builder transparently
> materialises CTEs into reusable in-memory streams.

## 10. Union

Use `union()` to combine results from multiple queries, removing duplicate rows. Use `unionAll()` to combine results
keeping all rows including duplicates.

The number of selected columns must match across all combined queries, otherwise a `QueryLogicException` is thrown.
Queries using `SELECT *` skip this validation.

**Example:**

```php
$query1 = $stream->query()
    ->select('name', 'price')
    ->from('data.products')
    ->where('price', Operator::LESS_THAN_OR_EQUAL, 100);

$query2 = $stream->query()
    ->select('name', 'price')
    ->from('data.products')
    ->where('price', Operator::GREATER_THAN_OR_EQUAL, 400);

// UNION — removes duplicates
$results = $query1->union($query2)->execute();

// UNION ALL — keeps duplicates
$results = $query1->unionAll($query2)->execute();
```

Chaining multiple unions:

```php
$results = $query1
    ->union($query2)
    ->unionAll($query3)
    ->execute();
```

`orderBy()`, `offset()` and `limit()` act on the query they are called on: on `$query1` they
sort and limit the rows of `$query1` before the other branches are appended, on `$query2`
only the rows of `$query2`. The combined rows keep the branch order. To sort or limit the
whole union, wrap it in a CTE in FQL:
`WITH u AS (SELECT … UNION ALL SELECT …) SELECT … FROM u ORDER BY … LIMIT …`
(see [Union](file-query-language.md#12-union)).

## 11. Into

Use `into()` on executed results to export data into a file.

```php
use FQL\Query\FileQuery;
use FQL\Query\Provider;

Provider::fromFile('data.csv')
    ->select('NAME', 'PRICE')
    ->execute()
    ->into(new FileQuery('csv(exports/products.csv)'));
```

You can also pass a string file query directly:

```php
Provider::fromFile('data.csv')
    ->select('NAME', 'PRICE')
    ->execute()
    ->into('json(exports/products.json).root.items');
```

XML writes nested values (objects, lists, `@attributes`) as elements. See
[Nested values in XML](file-query-language.md#nested-values-in-xml).

## 12. Describe

Use `describe()` to inspect the schema of a data source instead of querying its data. The result is a `DescribeResult`
containing one row per column with type statistics, completeness, and uniqueness information.

`DESCRIBE` is mutually exclusive with `SELECT`, `WHERE`, `GROUP BY`, `ORDER BY`, and `LIMIT`. Calling any of these
after `describe()` will throw a `QueryLogicException`.

**Example:**

```php
use FQL\Query\Provider;
use FQL\Stream\Json;

$result = Json::open('products.json')->query()
    ->from('data.products')
    ->describe()
    ->execute();

foreach ($result->fetchAll() as $col) {
    echo $col['column'] . ' => ' . $col['dominant'] . PHP_EOL;
}

echo 'Source rows: ' . $result->getSourceRowCount();
```

### Output columns

| Column         | Type     | Description                                                    |
|----------------|----------|----------------------------------------------------------------|
| `column`       | string   | Column name (dot notation for nested objects)                  |
| `types`        | array    | Map of type name to occurrence count                           |
| `totalRows`    | int      | Number of non-empty rows for this column                       |
| `totalTypes`   | int      | Number of distinct types observed                              |
| `dominant`     | string   | Most frequent type                                             |
| `suspicious`   | bool     | `true` if column has mixed non-empty types (except int+double) |
| `confidence`   | float    | Ratio of dominant type occurrences to total (0.0–1.0)          |
| `completeness` | float    | Ratio of non-empty rows to total rows (0.0–1.0)               |
| `constant`     | bool     | `true` if all non-empty values are identical                   |
| `isEnum`       | bool     | `true` if column has 2–5 unique values                         |
| `isUnique`     | bool     | `true` if all non-empty values are unique                      |

### Detected types

| Type            | Description                                              |
|-----------------|----------------------------------------------------------|
| `int`           | Integer value                                            |
| `double`        | Float/double value                                       |
| `string`        | Non-empty string                                         |
| `bool`          | Boolean value                                            |
| `array`         | Indexed array                                            |
| `null`          | Null value                                               |
| `empty-string`  | Empty string `""`                                        |
| `whitespace`    | String containing only whitespace                        |
| `bool-string`   | String `"yes"` or `"no"`                                 |
| `date-string`   | ISO 8601 date/datetime string                            |

### Validation

```php
// DESCRIBE cannot be combined with SELECT
$query->select('id')->describe(); // throws QueryLogicException

// SELECT is not allowed after describe()
$query->from('data')->describe()->select('id'); // throws QueryLogicException

// Same for WHERE, GROUP BY, ORDER BY, LIMIT
$query->from('data')->describe()->where('id', Operator::EQUAL, 1); // throws QueryLogicException
```

## Next steps

- [Opening Files](opening-files.md)
- Fluent API
- [File Query Language](file-query-language.md)
- [Fetching Data](fetching-data.md)
- [Query Life Cycle](query-life-cycle.md)
- [FiQueLa CLI](fiquela-cli.md)
- [Query Inspection and Benchmarking](query-inspection-and-benchmarking.md)
- [API Reference](api-reference.md)

or go back to [README.md](../README.md).
