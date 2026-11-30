# API Reference

- [Enums](#enums)
  - [Format](#format)
  - [Fulltext](#fulltext)
  - [Join](#join)
  - [LogicalOperator](#logicaloperator)
  - [Operator](#operator)
  - [Sort](#sort)
  - [Type](#type)
- [Exceptions](#exceptions)
  - [SourceAwareException](#sourceawareexception)
- [Interfaces](#interfaces)
  - [Aggregable](#aggregable)
  - [JoinHashmap](#joinhashmap)
  - [Query](#query)
  - [Results](#results)
  - [Stream](#stream)
  - [Writer](#writer)
- [Query](#query-1)
  - [Provider](#provider)
  - [Query](#query-class)
  - [FileQuery](#filequery)
  - [Debugger](#debugger)
  - [TestProvider](#testprovider)
- [Results](#results-1)
  - [ResultsProvider](#resultsprovider)
  - [Stream](#stream-result)
  - [InMemory](#inmemory)
  - [DescribeResult](#describeresult)
  - [ExplainCollector](#explaincollector)
- [Stream Providers](#stream-providers)
  - [Provider](#stream-provider)
  - [AbstractStream](#abstractstream)
  - [Csv](#csv)
  - [Json](#json)
  - [JsonStream](#jsonstream)
  - [NDJson](#ndjson)
  - [Xml](#xml)
  - [Yaml](#yaml)
  - [Neon](#neon)
  - [Xls](#xls)
  - [Ods](#ods)
  - [AccessLog](#accesslog)
  - [Dir](#dir)
- [Writers](#writers)
  - [WriterFactory](#writerfactory)
  - [CsvWriter](#csvwriter)
  - [JsonWriter](#jsonwriter)
  - [NdJsonWriter](#ndjsonwriter)
  - [XmlWriter](#xmlwriter)
  - [XlsxWriter](#xlsxwriter)
  - [OdsWriter](#odswriter)
- [SQL](#sql)
  - [Provider](#sql-provider)
  - [Compiler](#compiler)
  - [Token](#token-namespace)
    - [TokenType](#tokentype)
    - [Token](#token-class)
    - [Position](#position)
    - [Span](#span)
    - [TokenStream](#tokenstream)
    - [Tokenizer](#tokenizer)
  - [Ast](#ast)
    - [Nodes](#ast-nodes)
    - [Expressions](#ast-expressions)
    - [Enums](#ast-enums)
    - [Spans and copies](#ast-spans-and-copies)
  - [Parser](#sql-parser)
    - [Parser](#parser-class)
    - [ParseException](#parseexception)
  - [Builder](#sql-builder)
    - [QueryBuilder](#querybuilder)
    - [QueryBuildingVisitor](#querybuildingvisitor)
    - [ExpressionCompiler](#expressioncompiler)
    - [FileQueryResolver](#filequeryresolver)
  - [Runtime](#sql-runtime)
    - [ExpressionEvaluator](#expressionevaluator)
    - [FunctionInvoker](#functioninvoker)
  - [Formatter](#sql-formatter)
  - [Printer](#sql-printer)
  - [Highlighter](#sql-highlighter)
  - [Lint](#sql-lint)
  - [Support](#sql-support)
- [Conditions](#conditions)
  - [Condition](#condition)
  - [SimpleCondition](#simplecondition)
  - [ExpressionCondition](#expressioncondition)
  - [GroupCondition](#groupcondition)
  - [WhereConditionGroup](#whereconditiongroup)
  - [HavingConditionGroup](#havingconditiongroup)
- [Functions](#functions)
  - [Core](#core)
  - [FunctionRegistry](#functionregistry)
  - [Aggregate](#aggregate)
  - [Math](#math)
  - [String](#string-functions)
  - [Utils](#utils)
  - [Hashing](#hashing)
- [Traits](#traits)
  - [Select](#select)
  - [Conditions](#conditions-trait)
  - [From](#from)
  - [Into](#into)
  - [Joinable](#joinable)
  - [Groupable](#groupable)
  - [Sortable](#sortable)
  - [Limit](#limit)
  - [Unionable](#unionable)
  - [Explain](#explain)
  - [Describable](#describable)
  - [Helpers](#helpers)
- [Utils](#utils-1)
  - [InMemoryHashmap](#inmemoryhashmaputil)
  - [FileQueryPathValidator](#filequerypath-validator)

---

## Enums

**namespace:** `FQL\Enum`

### Format

`FQL\Enum\Format` _(string backed)_

| Case | Value |
|------|-------|
| **CSV** | `csv` |
| **JSON** | `json` |
| **JSON_STREAM** | `jsonFile` |
| **ND_JSON** | `ndjson` |
| **NEON** | `neon` |
| **XML** | `xml` |
| **YAML** | `yaml` |
| **XLS** | `xlsx` |
| **ODS** | `ods` |
| **LOG** | `log` |
| **DIR** | `dir` |

_public_ **getFormatProviderClass():** `class-string`

_public_ **openFile(**_string_ `$path`**):** `Interface\Stream`

_public_ **fromString(**_string_ `$data`**):** `Interface\Stream`

_public static_ **fromExtension(**_string_ `$extension`**):** `self`

_public_ **getDefaultParams():** `array`

_public_ **validateParams(**_array_ `$params`**):** `void`

_public_ **normalizeParams(**_array_ `$positional`**,** _array_ `$named`**):** `array`

_public_ **getParamNames():** `string[]` — parameters the format understands, in writing order (CSV: `encoding`, `delimiter`, `useHeader`, `enclosure`, `bom`; XML: `encoding`; LOG: `format`, `pattern`).

_public_ **getPositionalParamNames():** `string[]` — the subset that can be written positionally (CSV: `encoding`, `delimiter`, `useHeader`; XML: `encoding`; LOG: `format`).

### Fulltext

`FQL\Enum\Fulltext` _(string backed)_

| Case | Value |
|------|-------|
| **NATURAL** | `NATURAL` |
| **BOOLEAN** | `BOOLEAN` |

_public_ **calculate(**_string_ `$fieldValue`**,** _array_ `$terms`**):** `float`

### Join

`FQL\Enum\Join` _(string backed)_

| Case | Value |
|------|-------|
| **INNER** | `INNER JOIN` |
| **LEFT** | `LEFT JOIN` |
| **RIGHT** | `RIGHT JOIN` |
| **FULL** | `FULL JOIN` |

### LogicalOperator

`FQL\Enum\LogicalOperator` _(string backed)_

| Case | Value |
|------|-------|
| **AND** | `AND` |
| **OR** | `OR` |
| **XOR** | `XOR` |

_public_ **evaluate(**_?bool_ `$left`**,** _bool_ `$right`**):** `bool`

_public_ **render(**_bool_ `$spaces = false`**):** `string`

_public static_ **casesValues():** `string[]`

### Operator

`FQL\Enum\Operator` _(string backed)_

| Case | Value |
|------|-------|
| **EQUAL** | `=` |
| **EQUAL_STRICT** | `==` |
| **NOT_EQUAL** | `!=` |
| **NOT_EQUAL_STRICT** | `!==` |
| **GREATER_THAN** | `>` |
| **GREATER_THAN_OR_EQUAL** | `>=` |
| **LESS_THAN** | `<` |
| **LESS_THAN_OR_EQUAL** | `<=` |
| **IN** | `IN` |
| **NOT_IN** | `NOT IN` |
| **LIKE** | `LIKE` |
| **NOT_LIKE** | `NOT LIKE` |
| **REGEXP** | `REGEXP` |
| **NOT_REGEXP** | `NOT REGEXP` |
| **IS** | `IS` |
| **NOT_IS** | `IS NOT` |
| **BETWEEN** | `BETWEEN` |
| **NOT_BETWEEN** | `NOT BETWEEN` |

_public_ **evaluate(**_mixed_ `$left`**,** _mixed_ `$right`**):** `bool`

_public_ **render(**_mixed_ `$value`**,** _mixed_ `$right`**):** `string`

_public static_ **fromOrFail(**_string_ `$operator`**):** `self`

### Sort

`FQL\Enum\Sort` _(string backed)_

| Case | Value |
|------|-------|
| **ASC** | `ASC` |
| **DESC** | `DESC` |

### Type

`FQL\Enum\Type` _(string backed)_

| Case | Value |
|------|-------|
| **BOOLEAN** | `boolean` |
| **TRUE** | `TRUE` |
| **FALSE** | `FALSE` |
| **NUMBER** | `number` |
| **INTEGER** | `integer` |
| **FLOAT** | `double` |
| **STRING** | `string` |
| **NULL** | `NULL` |
| **ARRAY** | `array` |
| **OBJECT** | `object` |
| **RESOURCE** | `resource` |
| **RESOURCE_CLOSED** | `resource (closed)` |
| **UNKNOWN** | `unknown type` |

_public_ **castValue(**_mixed_ `$value`**,** _?Type_ `$type = null`**):** `mixed`

_public static_ **match(**_mixed_ `$value`**):** `self`

_public static_ **matchByString(**_string_ `$value`**):** `mixed`

_public static_ **listValues():** `Type[]`

---

## Exceptions

**namespace:** `FQL\Exception`

| Exception | Extends |
|-----------|---------|
| `Exception` | `\Exception` |
| `InvalidArgumentException` | `\InvalidArgumentException` |
| `UnexpectedValueException` | `\UnexpectedValueException` |
| `QueryLogicException` | `\LogicException` |
| `FileAlreadyExistsException` | `\RuntimeException` |
| `FileNotFoundException` | `Exception` |
| `FileQueryException` | `InvalidArgumentException` |
| `InvalidFormatException` | `Exception` |
| `UnableOpenFileException` | `\Exception` |
| `NotImplementedException` | `Exception` |
| `AliasException` | `InvalidArgumentException` |
| `CaseException` | `InvalidArgumentException` |
| `JoinException` | `InvalidArgumentException` |
| `OrderByException` | `InvalidArgumentException` |
| `SelectException` | `InvalidArgumentException` |
| `SortException` | `InvalidArgumentException` |
| `UnknownFunctionException` | `UnexpectedValueException` |
| `FunctionRegistrationException` | `InvalidArgumentException` |
| `PathNotFoundException` | `InvalidFormatException` |
| `PathOutsideBaseException` | `InvalidFormatException` |

`UnknownFunctionException` is thrown by `FunctionInvoker` at runtime when a function name is not found in `FunctionRegistry`. `FunctionRegistrationException` is thrown by `FunctionRegistry` when registration fails — duplicate name, non-existent class, or class that does not implement `ScalarFunction` or `AggregateFunction`.

`PathNotFoundException` and `PathOutsideBaseException` are thrown by `Utils\FileQueryPathValidator` (a query compiled with a `basePath`) for a file that does not exist and for a file outside the base path. Both used to be a plain `InvalidFormatException`; the message is still `Invalid path of file`.

### SourceAwareException

`FQL\Exception\SourceAwareException` _(interface, extends `\Throwable`)_ — implemented by every FiQueLa exception (and `Sql\Parser\ParseException`), so tooling can catch one type and read structured data instead of parsing messages. `getMessage()` is unchanged.

_public_ **getRule():** `?string` — stable id of the error kind, the same ids lint uses; null for errors without one.

_public_ **getSpan():** `?Token\Span` — byte range `[start, end)` in the SQL string that was parsed (the string passed to `Compiler`; `Sql\Provider::compile()` and `Query\Provider::fql()` parse `trim($sql)`). Null when the error is not tied to the text.

_public_ **getParams():** `array<string, mixed>` — values for translating the error by rule.

_public_ **getReason():** `string` — English message without the ` at line X, column Y` suffix and without long lists; otherwise the message.

_public_ **attachSpan(**_Token\Span_ `$span`**):** `static` — sets the span unless one is set; used by the SQL builder.

| Rule | Thrown as | Params | Span |
|------|-----------|--------|------|
| `syntax-error` | `ParseException` | `kind`, `token`, `tokenType`, `expected`, `context`? | the offending token |
| `unknown-function` | `UnknownFunctionException` | `function` (list in `getRegisteredFunctions()`) | none (raised during execution) |
| `file-not-found` | `PathNotFoundException`, `FileNotFoundException` | `path` (+ `basePath`) | the file query |
| `file-outside-base` | `PathOutsideBaseException` | `path`, `basePath` | the file query |
| `file-exists` | `FileAlreadyExistsException` | `path` (resolved target) | none (raised when writing) |
| `file-unreadable` | `UnableOpenFileException` | – | the file query when raised while building |
| null | any other (`SelectException`, `QueryLogicException`, …) | – | the node being built |

Errors raised while `Compiler::toQuery()` / `applyTo()` builds the query carry the span of the innermost node being built: a FROM / JOIN / CTE / subquery file query, a SELECT field, a JOIN, a WHERE / HAVING condition, a GROUP BY field, an ORDER BY item, `LIMIT`, the INTO target, a UNION, and finally the whole statement. Errors raised while the query executes (row evaluation, reading, writing) have no span; run lint first to catch unknown functions with a position.

```php
$sql = 'SELECT * FROM json(../data.json)';
try {
    $results = (new Sql\Compiler($sql, basePath: $projectDir))->toQuery()->execute();
} catch (Exception\SourceAwareException $e) {
    $e->getRule();                // 'file-outside-base'
    $e->getSpan()?->slice($sql);  // 'json(../data.json)' – bytes [14, 32)
    $e->getParams()['path'];      // '../data.json'
    $e->getReason();              // 'File "../data.json" is outside the base path'
    $e->getMessage();             // 'Invalid path of file' (as before)
}
```

---

## Interfaces

**namespace:** `FQL\Interface`

### Aggregable

`FQL\Interface\Aggregable`

_public_ **sum(**_string_ `$key`**):** `float`

_public_ **avg(**_string_ `$key`**,** _int_ `$decimalPlaces = 2`**):** `?float`

_public_ **min(**_string_ `$key`**):** `?float`

_public_ **max(**_string_ `$key`**):** `?float`

`sum()` is `0` for an empty result; `avg()`, `min()` and `max()` return `null` for an empty result or when no value of `$key` is numeric. `min()` / `max()` skip values that are not numeric (`null`, a missing key, text).

### JoinHashmap

`FQL\Interface\JoinHashmap`

_public_ **set(**_string|int_ `$key`**,** _array_ `$row`**):** `void`

_public_ **get(**_string|int_ `$key`**):** `array`

_public_ **getAll():** `array`

_public_ **has(**_string|int_ `$key`**):** `bool`

_public_ **getStructure():** `array`

_public_ **clear():** `void`

### Query

`FQL\Interface\Query` _extends_ `\Stringable`

#### Constants

| Constant | Value |
|----------|-------|
| `SELECT_ALL` | `*` |
| `FROM_ALL` | `*` |
| `SELECT` | `SELECT` |
| `DESCRIBE` | `DESCRIBE` |
| `DISTINCT` | `DISTINCT` |
| `CASE` | `CASE` |
| `WHEN` | `WHEN` |
| `THEN` | `THEN` |
| `ELSE` | `ELSE` |
| `END` | `END` |
| `EXCLUDE` | `EXCLUDE` |
| `AS` | `AS` |
| `ON` | `ON` |
| `BY` | `BY` |
| `FROM` | `FROM` |
| `INTO` | `INTO` |
| `WHERE` | `WHERE` |
| `HAVING` | `HAVING` |
| `OFFSET` | `OFFSET` |
| `LIMIT` | `LIMIT` |
| `EXPLAIN` | `EXPLAIN` |
| `ANALYZE` | `ANALYZE` |
| `PER_PAGE_DEFAULT` | `10` |

#### Selection

_public_ **select(**_string_ `...$fields`**):** `Query`

_public_ **selectAll():** `Query`

_public_ **distinct(**_bool_ `$distinct = true`**):** `Query`

_public_ **exclude(**_string_ `...$fields`**):** `Query`

_public_ **as(**_string_ `$alias`**):** `Query`

#### String functions

_public_ **concat(**_string_ `...$fields`**):** `Query`

_public_ **concatWithSeparator(**_string_ `$separator`**,** _string_ `...$fields`**):** `Query`

_public_ **lower(**_string_ `$field`**):** `Query`

_public_ **upper(**_string_ `$field`**):** `Query`

_public_ **reverse(**_string_ `$field`**):** `Query`

_public_ **explode(**_string_ `$field`**,** _string_ `$separator = ','`**):** `Query`

_public_ **split(**_string_ `$field`**,** _string_ `$separator = ','`**):** `Query`

_public_ **implode(**_string_ `$field`**,** _string_ `$separator = ','`**):** `Query`

_public_ **glue(**_string_ `$field`**,** _string_ `$separator = ','`**):** `Query`

_public_ **substring(**_string_ `$field`**,** _int_ `$start`**,** _?int_ `$length = null`**):** `Query`

_public_ **locate(**_string_ `$substring`**,** _string_ `$field`**,** _?int_ `$position = null`**):** `Query`

_public_ **leftPad(**_string_ `$field`**,** _int_ `$length`**,** _string_ `$padString = ' '`**):** `Query`

_public_ **rightPad(**_string_ `$field`**,** _int_ `$length`**,** _string_ `$padString = ' '`**):** `Query`

_public_ **replace(**_string_ `$field`**,** _string_ `$search`**,** _string_ `$replace`**):** `Query`

_public_ **fromBase64(**_string_ `$field`**):** `Query`

_public_ **toBase64(**_string_ `$field`**):** `Query`

_public_ **randomString(**_int_ `$length = 10`**):** `Query`

_public_ **fulltext(**_array_ `$fields`**,** _string_ `$searchQuery`**):** `Query`

_public_ **matchAgainst(**_array_ `$fields`**,** _string_ `$searchQuery`**,** _?Fulltext_ `$mode = null`**):** `Query`

#### Math functions

_public_ **round(**_string_ `$field`**,** _int_ `$precision = 0`**):** `Query`

_public_ **ceil(**_string_ `$field`**):** `Query`

_public_ **floor(**_string_ `$field`**):** `Query`

_public_ **modulo(**_string_ `$field`**,** _int_ `$divisor`**):** `Query`

_public_ **add(**_string_ `...$fields`**):** `Query`

_public_ **subtract(**_string_ `...$fields`**):** `Query`

_public_ **multiply(**_string_ `...$fields`**):** `Query`

_public_ **divide(**_string_ `...$fields`**):** `Query`

#### Hashing functions

_public_ **sha1(**_string_ `$field`**):** `Query`

_public_ **md5(**_string_ `$field`**):** `Query`

#### Utility functions

_public_ **coalesce(**_string_ `...$fields`**):** `Query`

_public_ **coalesceNotEmpty(**_string_ `...$fields`**):** `Query`

_public_ **length(**_string_ `$field`**):** `Query`

_public_ **cast(**_string_ `$field`**,** _Type_ `$as`**):** `Query`

_public_ **randomBytes(**_int_ `$length = 10`**):** `Query`

_public_ **uuid():** `Query`

_public_ **arrayCombine(**_string_ `$keysArrayField`**,** _string_ `$valueArrayField`**):** `Query`

_public_ **arrayMerge(**_string_ `$keysArrayField`**,** _string_ `$valueArrayField`**):** `Query`

_public_ **arrayFilter(**_string_ `$field`**):** `Query`

_public_ **arraySearch(**_string_ `$field`**,** _string_ `$value`**):** `Query`

_public_ **colSplit(**_string_ `$field`**,** _?string_ `$format = null`**,** _?string_ `$keyField = null`**):** `Query`

#### Date functions

_public_ **strToDate(**_string_ `$valueField`**,** _string_ `$format`**):** `Query`

_public_ **formatDate(**_string_ `$dateField`**,** _string_ `$format = 'c'`**):** `Query`

_public_ **fromUnixTime(**_string_ `$dateField`**,** _string_ `$format = 'c'`**):** `Query`

_public_ **currentDate(**_bool_ `$numeric = false`**):** `Query`

_public_ **currentTime(**_bool_ `$numeric = false`**):** `Query`

_public_ **currentTimestamp():** `Query`

_public_ **now(**_bool_ `$numeric = false`**):** `Query`

_public_ **dateDiff(**_string_ `$date`**,** _string_ `$secondDate`**):** `Query`

_public_ **dateAdd(**_string_ `$date`**,** _string_ `$interval`**):** `Query`

_public_ **dateSub(**_string_ `$date`**,** _string_ `$interval`**):** `Query`

_public_ **year(**_string_ `$dateField`**):** `Query`

_public_ **month(**_string_ `$dateField`**):** `Query`

_public_ **day(**_string_ `$dateField`**):** `Query`

#### Conditional functions

_public_ **if(**_string_ `$conditionString`**,** _string_ `$trueStatement`**,** _string_ `$falseStatement`**):** `Query`

_public_ **ifNull(**_string_ `$field`**,** _string_ `$trueStatement`**):** `Query`

_public_ **isNull(**_string_ `$field`**):** `Query`

_public_ **case():** `Query`

_public_ **whenCase(**_string_ `$conditionString`**,** _string_ `$thenStatement`**):** `Query`

_public_ **elseCase(**_string_ `$defaultCaseStatement`**):** `Query`

_public_ **endCase():** `Query`

#### Data source

_public_ **from(**_string_ `$query`**):** `Query`

_public_ **into(**_FileQuery_ `$fileQuery`**):** `static`

_public_ **hasInto():** `bool`

_public_ **getInto():** `?FileQuery`

#### Joins

_public_ **join(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **innerJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **leftJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **rightJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **fullJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **on(**_string_ `$leftKey`**,** _Operator_ `$operator`**,** _string_ `$rightKey`**):** `Query`

#### Conditions

_public_ **where(**_string_ `$field`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Query`

_public_ **having(**_string_ `$field`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Query`

_public_ **and(**_string_ `$field`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Query`

_public_ **or(**_string_ `$field`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Query`

_public_ **xor(**_string_ `$field`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Query`

_public_ **whereGroup():** `Query`

_public_ **addWhereConditions(**_WhereConditionGroup_ `$whereConditionGroup`**):** `Query`

_public_ **havingGroup():** `Query`

_public_ **addHavingConditions(**_HavingConditionGroup_ `$havingConditionGroup`**):** `Query`

_public_ **andGroup():** `Query`

_public_ **orGroup():** `Query`

_public_ **endGroup():** `Query`

#### Aggregation

_public_ **groupBy(**_string_ `...$fields`**):** `Query`

Accepts plain field names or SQL expression strings (e.g. `groupBy('year(date)')` — parsed via `Sql\Provider::parseExpression()`).

_public_ **count(**_?string_ `$field = null`**,** _bool_ `$distinct = false`**):** `Query`

_public_ **sum(**_string_ `$field`**,** _bool_ `$distinct = false`**):** `Query`

_public_ **avg(**_string_ `$field`**):** `Query`

_public_ **min(**_string_ `$field`**,** _bool_ `$distinct = false`**):** `Query`

_public_ **max(**_string_ `$field`**,** _bool_ `$distinct = false`**):** `Query`

_public_ **groupConcat(**_string_ `$field`**,** _string_ `$separator = ','`**,** _bool_ `$distinct = false`**):** `Query`

#### Sorting

_public_ **orderBy(**_string_ `$field`**,** _Sort_ `$direction = Sort::ASC`**):** `Query`

Accepts plain field names or SQL expression strings (e.g. `orderBy('length(name)', Sort::DESC)` — parsed via `Sql\Provider::parseExpression()`).

_public_ **sortBy(**_string_ `$field`**,** _Sort_ `$direction = Sort::ASC`**):** `Query`

_public_ **asc():** `Query`

_public_ **desc():** `Query`

#### Pagination

_public_ **offset(**_int_ `$offset`**):** `Query`

_public_ **limit(**_int_ `$limit`**,** _?int_ `$offset = null`**):** `Query`

_public_ **page(**_int_ `$page`**,** _int_ `$perPage = PER_PAGE_DEFAULT`**):** `Query`

#### Execution

_public_ **execute(**_?string_ `$resultClass = null`**):** `ResultsProvider`

_public_ **describe():** `static`

_public_ **explain():** `Query`

_public_ **explainAnalyze():** `Query`

#### Union

_public_ **union(**_Query_ `$query`**):** `Query`

_public_ **unionAll(**_Query_ `$query`**):** `Query`

#### Metadata

_public_ **provideFileQuery(**_bool_ `$withQuery = false`**):** `FileQuery`

### Results

`FQL\Interface\Results` _extends_ `\Countable`

_public_ **fetchAll(**_?string_ `$dto = null`**):** `\Generator`

_public_ **fetch(**_?string_ `$dto = null`**):** `mixed`

_public_ **fetchSingle(**_string_ `$key`**):** `mixed`

_public_ **fetchNth(**_int|string_ `$n`**,** _?string_ `$dto = null`**):** `\Generator`

_public_ **exists():** `bool`

### Stream

`FQL\Interface\Stream`

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

_public_ **getStream(**_?string_ `$query`**):** `\ArrayIterator`

_public_ **getStreamGenerator(**_?string_ `$query`**):** `\Generator`

_public_ **provideSource():** `string`

_public_ **query():** `Query`

_public_ **fql(**_string_ `$sql`**):** `Results`

### Writer

`FQL\Interface\Writer`

_public_ **write(**_array_ `$row`**):** `void`

_public_ **close():** `void`

_public_ **getFileQuery():** `FileQuery`

---

## Query

**namespace:** `FQL\Query`

### Provider

`FQL\Query\Provider`

_public static_ **fromFile(**_string_ `$path`**,** _?Format_ `$format = null`**):** `Interface\Query`

Creates a query from a file path. Format is auto-detected from extension if not specified.

_public static_ **fromFileQuery(**_string_ `$fileQuery`**):** `Interface\Query`

Creates a query from a FileQuery string (e.g. `json(file.json).data.products`).

_public static_ **fql(**_string_ `$sql`**):** `Interface\Query`

Creates a query from an FQL SQL string.

### Query (class)

`FQL\Query\Query` _implements_ `Interface\Query`

Uses traits: `Select`, `Conditions`, `From`, `Into`, `Joinable`, `Groupable`, `Sortable`, `Limit`, `Unionable`, `Explain`, `Describable`

_public_ **__construct(**_Interface\Stream_ `$stream`**)**

All methods are inherited from `Interface\Query` via traits. See [Interface\Query](#query) for the full method list.

### FileQuery

`FQL\Query\FileQuery` _implements_ `\Stringable`

#### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$format` | `?string` | Format name (e.g. `csv`, `json`, `xml`) |
| `$extension` | `?Format` | Resolved `Format` enum |
| `$file` | `?string` | Absolute or relative file path |
| `$params` | `array` | Additional parameters |
| `$query` | `?string` | Dotted path to data (e.g. `data.products`) |

#### Methods

_public_ **__construct(**_string_ `$queryPath`**)**

Parses a FileQuery string like `json(./data/products.json, "utf-8").data.products`. The file path may be quoted:
`csv("./my data (1).csv", delimiter: ";")` or `csv('./my data (1).csv', delimiter: ";")`.

_public_ **getParam(**_string_ `$key`**,** _mixed_ `$default = null`**):** `mixed`

_public_ **withFile(**_?string_ `$file`**):** `self`

_public_ **withParam(**_string_ `$key`**,** _string_ `$value`**):** `self`

_public_ **withQuery(**_?string_ `$query`**):** `self`

_public_ **withFormat(**_?string_ `$format`**):** `self`

_public_ **withParams(**_array<string, string|int|bool>_ `$params`**):** `self` — replaces the parameter set; missing keys fall back to the format defaults.

_public static_ **fromParts(**_?string_ `$format`**,** _?string_ `$file`**,** _array_ `$params = []`**,** _?string_ `$query = null`**,** _bool_ `$namedParams = false`**):** `self`

_public_ **toFql(**_bool_ `$namedParams = false`**):** `string` — writes every non-default parameter; positional when each one has a position, otherwise (and always with `$namedParams`) named. The file path is quoted when it has characters outside `[\w\s./-]`.

_public static_ **pathToFql(**_string_ `$file`**):** `string` — the file path as written in a file query: as is when it holds only `[\w\s./-]`, otherwise in double quotes (`"./data (1).csv"`), or in single quotes when the path contains `"`.

The `with…()` methods, `fromParts()` and `toFql()` throw `Exception\FileQueryException` for parts FQL cannot express: a value containing `"`, a file path containing both `"` and `'`, a path in file outside `[\w*.-]`, a format without a file. See [Editing Queries](editing-queries.md#writing-file-queries).

_public_ **withEncoding(**_string_ `$encoding`**):** `self` _(deprecated, use `withParam`)_

_public_ **withDelimiter(**_string_ `$delimiter`**):** `self` _(deprecated, use `withParam`)_

_public static_ **fromStream(**_Interface\Stream_ `$stream`**):** `self`

_public static_ **getRegexp():** `string`

_public_ **__toString():** `string`

### Debugger

`FQL\Query\Debugger`

Provides terminal-based query debugging, inspection, and benchmarking utilities.

_public static_ **start():** `void`

_public static_ **end():** `void`

_public static_ **split(**_bool_ `$header = true`**):** `void`

_public static_ **dump(**_mixed_ `$var`**):** `void`

_public static_ **inspectQuery(**_Interface\Query_ `$query`**,** _bool_ `$listResults = false`**):** `void`

_public static_ **inspectSql(**_string_ `$sql`**):** `Interface\Query`

_public static_ **inspectStreamSql(**_Interface\Stream_ `$stream`**,** _string_ `$sql`**):** `Query`

_public static_ **benchmarkQuery(**_Interface\Query_ `$query`**,** _int_ `$iterations = 2500`**):** `void`

_public static_ **echoSection(**_string_ `$text`**,** _?string_ `$color = 'cyan'`**):** `void`

_public static_ **echoLineNameValue(**_string_ `$name`**,** _string|bool|float|int|null_ `$value`**,** _int_ `$beginCharRepeat = 1`**):** `void`

_public static_ **echoLine(**_string_ `$text`**,** _int_ `$beginCharRepeat = 1`**):** `void`

_public static_ **queryToOutput(**_string_ `$query`**):** `void`

_public static_ **highlightSQL(**_string_ `$sql`**):** `string`

_public static_ **echoException(**_\Exception_ `$e`**):** `void`

_public static_ **memoryUsage(**_bool_ `$realUsage = false`**):** `string`

_public static_ **memoryPeakUsage(**_bool_ `$realUsage = false`**):** `string`

_public static_ **memoryDebug(**_int_ `$beginCharRepeat = 1`**):** `void`

### TestProvider

`FQL\Query\TestProvider` _implements_ `Interface\Query`

A test-friendly query implementation exposing internal state for assertions.

_public_ **getSelectedFields():** `array`

_public_ **getExcludedFields():** `array`

_public_ **getLimitAndOffset():** `array`

_public_ **getFromSource():** `string`

_public_ **resetConditions():** `Query`

_public_ **test():** `string`

---

## Results

**namespace:** `FQL\Results`

### ResultsProvider

`FQL\Results\ResultsProvider` _implements_ `Interface\Results`, `\IteratorAggregate` _(abstract)_

Base class for all result providers. Provides fetch, count, exists, and `into()` export.

_public_ **fetchAll(**_?string_ `$dto = null`**):** `\Generator`

_public_ **fetch(**_?string_ `$dto = null`**):** `mixed`

_public_ **fetchSingle(**_string_ `$key`**):** `mixed`

_public_ **fetchNth(**_int|string_ `$n`**,** _?string_ `$dto = null`**):** `\Generator`

_public_ **exists():** `bool`

_public_ **into(**_FileQuery|string_ `$fileQuery`**):** `?FileQuery`

Exports results to a file. Returns the effective `FileQuery` with defaults applied, or `null`.

_abstract public_ **count():** `int`

_abstract public_ **getIterator():** `\Traversable`

### Stream (result)

`FQL\Results\Stream` _extends_ `ResultsProvider` _implements_ `Interface\Aggregable`

Generator-based streaming result set. Builds the full pipeline (stream, where, join, group, having, sort, limit) on each iteration.

_public_ **__construct(**_Interface\Stream_ `$stream`**,** _bool_ `$distinct`**,** _array_ `$selectedFields`**,** _array_ `$excludedFields`**,** _string_ `$from`**,** _BaseConditionGroup_ `$where`**,** _BaseConditionGroup_ `$havings`**,** _array_ `$joins`**,** _array_ `$groupByFields`**,** _array_ `$orderings`**,** _int|null_ `$limit`**,** _int|null_ `$offset`**,** _?FileQuery_ `$into = null`**,** _JoinHashMap_ `$joinHashMap = new InMemoryHashmap()`**,** _array_ `$unions = []`**,** _?ExplainCollector_ `$collector = null`**)**

_public_ **setCollector(**_ExplainCollector_ `$collector`**,** _string_ `$prefix = ''`**):** `void`

_public_ **setJoinHashMap(**_JoinHashMap_ `$joinHashMap`**):** `void`

_public_ **getIterator():** `\Traversable`

_public_ **count():** `int`

_public_ **sum(**_string_ `$key`**):** `float`

_public_ **avg(**_string_ `$key`**,** _int_ `$decimalPlaces = 2`**):** `?float`

_public_ **min(**_string_ `$key`**):** `?float`

_public_ **max(**_string_ `$key`**):** `?float`

### InMemory

`FQL\Results\InMemory` _extends_ `ResultsProvider` _implements_ `Interface\Aggregable`

Array-backed in-memory result set.

_public_ **__construct(**_array_ `$results`**)**

_public_ **getIterator():** `\Traversable`

### DescribeResult

`FQL\Results\DescribeResult` _extends_ `ResultsProvider`

Single-pass schema analysis of a data source. Returns one row per column with type statistics.

_public_ **__construct(**_Stream_ `$source`**)**

_public_ **getSourceRowCount():** `int`

_public_ **getIterator():** `\Generator`

Each row yields:

| Key | Type | Description |
|-----|------|-------------|
| `column` | `string` | Column name (dot notation for nested) |
| `path` | `string[]` | Array of path segments for correct backtick quoting |
| `types` | `array` | Map of type name to occurrence count |
| `totalRows` | `int` | Non-empty row count |
| `totalTypes` | `int` | Distinct type count |
| `dominant` | `string` | Most frequent type |
| `suspicious` | `bool` | Mixed non-empty types (except int+double) |
| `confidence` | `float` | Dominant type ratio (0.0-1.0) |
| `completeness` | `float` | Non-empty ratio (0.0-1.0) |
| `constant` | `bool` | All non-empty values identical |
| `isEnum` | `bool` | 2-5 unique values |
| `isUnique` | `bool` | All non-empty values unique |

### ExplainCollector

`FQL\Results\ExplainCollector`

Collects execution plan phases and timing data for `EXPLAIN` / `EXPLAIN ANALYZE`.

_public_ **addPhase(**_string_ `$phase`**,** _string_ `$note`**,** _bool_ `$hasInput`**):** `int`

_public_ **incrementIn(**_int_ `$index`**):** `void`

_public_ **incrementOut(**_int_ `$index`**):** `void`

_public_ **setIncrementIn(**_int_ `$index`**,** _int_ `$value`**):** `void`

_public_ **setIncrementOut(**_int_ `$index`**,** _int_ `$value`**):** `void`

_public_ **startTimer(**_int_ `$index`**):** `void`

_public_ **stopTimer(**_int_ `$index`**):** `void`

_public_ **addTime(**_int_ `$index`**,** _float_ `$ms`**):** `void`

_public_ **recordMemPeak(**_int_ `$index`**):** `void`

_public_ **startAccumulator(**_int_ `$index`**):** `void`

_public_ **stopAccumulator(**_int_ `$index`**):** `void`

_public_ **finalize():** `array`

_public_ **buildPlan(**_string_ `$streamNote`**,** _bool_ `$hasJoin`**,** _array_ `$joinNotes`**,** _bool_ `$hasWhere`**,** _string_ `$whereNote`**,** _bool_ `$isGroupable`**,** _string_ `$groupNote`**,** _bool_ `$hasHaving`**,** _string_ `$havingNote`**,** _bool_ `$isSortable`**,** _string_ `$sortNote`**,** _bool_ `$isLimitable`**,** _string_ `$limitNote`**,** _array_ `$unions`**,** _?FileQuery_ `$into = null`**):** `array`

---

## Stream Providers

**namespace:** `FQL\Stream`

### Stream Provider

`FQL\Stream\Provider`

_public static_ **fromFile(**_string_ `$path`**,** _?Format_ `$format = null`**):** `Interface\Stream`

_public static_ **fromString(**_string_ `$data`**,** _Format_ `$format`**):** `Interface\Stream`

### AbstractStream

`FQL\Stream\AbstractStream` _implements_ `Interface\Stream` _(abstract)_

Base class for all stream providers. Provides `query()` and `fql()` methods.

_public_ **query():** `Interface\Query`

_public_ **fql(**_string_ `$sql`**):** `Interface\Results`

_abstract public static_ **open(**_string_ `$path`**):** `self`

_abstract public static_ **string(**_string_ `$data`**):** `self`

_abstract public_ **getStream(**_?string_ `$query`**):** `\ArrayIterator`

_abstract public_ **getStreamGenerator(**_?string_ `$query`**):** `\Generator`

_abstract public_ **provideSource():** `string`

### Csv

`FQL\Stream\Csv` _extends_ `AbstractStream`

Reads CSV files with native PHP primitives (`fopen` + `fgetcsv`) — no library wrapper, no per-cell object allocations. Values are yielded as raw strings and typed lazily in `Enum\Operator::evaluate()` when compared. Features:

- Automatic BOM detection and skip for UTF-8, UTF-16 LE/BE, UTF-32 LE/BE before the encoding filter attaches.
- Non-UTF-8 input encoding via PHP stream filter `convert.iconv.<encoding>/UTF-8` — single-pass conversion at I/O layer, no user-land iconv-per-cell loop.
- Configurable single-character `delimiter`, `useHeader` toggle, tolerant handling of short/long rows (padded or truncated to header length).

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### Json

`FQL\Stream\Json`  _extends_ `AbstractStream`

Reads entire JSON file into memory, then navigates to query path.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### JsonStream

`FQL\Stream\JsonStream` _extends_ `AbstractStream`

Memory-efficient streaming JSON parser for large files. Uses `halaxa/json-machine`.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### NDJson

`FQL\Stream\NDJson` _extends_ `AbstractStream`

Reads newline-delimited JSON (one JSON object per line).

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### Xml

`FQL\Stream\Xml` _extends_ `AbstractStream`

Reads XML files. Query path maps to element hierarchy.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### Yaml

`FQL\Stream\Yaml` _extends_ `AbstractStream`

Reads YAML files using `symfony/yaml`.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### Neon

`FQL\Stream\Neon` _extends_ `AbstractStream`

Reads NEON files using `nette/neon`.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### Xls

`FQL\Stream\Xls` _extends_ `AbstractStream`

Reads XLSX spreadsheet files using `openspout/openspout`. Query: `SheetName.StartCell`.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### Ods

`FQL\Stream\Ods` _extends_ `AbstractStream`

Reads ODS spreadsheet files using `openspout/openspout`. Query: `SheetName.StartCell`.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

### AccessLog

`FQL\Stream\AccessLog` _extends_ `AbstractStream`

Reads HTTP server access log files. Parses each line according to a predefined profile or a custom Apache
`log_format` pattern. File query format name: `log`.

_public static_ **open(**_string_ `$path`**):** `self`

_public_ **setFormat(**_string_ `$format`**):** `void`

Sets the active log profile. Accepts one of the predefined profile names (`nginx_combined`, `nginx_main`,
`apache_combined`, `apache_common`) or `"custom"` (requires a subsequent `setPattern()` call).
Default: `"nginx_combined"`.

_public_ **setPattern(**_string_ `$pattern`**):** `void`

Sets a custom Apache `log_format` pattern string. Only effective when the format is `"custom"`.

**Predefined profiles:**

| Profile name      | Pattern                                                                 |
|-------------------|-------------------------------------------------------------------------|
| `nginx_combined`  | `%h - %u [%t] "%r" %>s %b "%{Referer}i" "%{User-Agent}i"` _(default)_ |
| `nginx_main`      | `%h - %u [%t] "%r" %>s %b`                                             |
| `apache_combined` | `%h %l %u [%t] "%r" %>s %b "%{Referer}i" "%{User-Agent}i"`             |
| `apache_common`   | `%h %l %u [%t] "%r" %>s %b`                                            |

**Special fields in every row:**

| Field    | Type          | Description                                      |
|----------|---------------|--------------------------------------------------|
| `_raw`   | string        | Original unparsed log line                       |
| `_error` | string\|null  | `null` on success, error message on parse failure |

### Dir

`FQL\Stream\Dir` _extends_ `AbstractStream`

Reads directory contents as a stream of file metadata rows.

_public static_ **open(**_string_ `$path`**):** `self`

_public static_ **string(**_string_ `$data`**):** `self`

---

## Writers

**namespace:** `FQL\Stream\Writers`

### WriterFactory

`FQL\Stream\Writers\WriterFactory`

_public static_ **create(**_FileQuery_ `$fileQuery`**):** `Interface\Writer`

Creates a writer instance based on the FileQuery format.

### CsvWriter

`FQL\Stream\Writers\CsvWriter` _implements_ `Interface\Writer`

Writes CSV with native `fopen` + `fputcsv` — no library wrapper. FileQuery parameters:

- `delimiter` (single char, default `,`)
- `enclosure` (single char, default `"`)
- `encoding` (default `utf-8`; non-UTF-8 values trigger a per-cell iconv pass on the way out — small write-side volume makes this cheaper than piping `php://filter`)
- `bom` (default `"0"` — set to `"1"` to prepend a UTF-8 BOM for Excel / legacy consumers)

_public_ **__construct(**_FileQuery_ `$fileQuery`**)**

_public_ **write(**_array_ `$row`**):** `void` — the first row's keys are the header. A nested value (object or list) is written as JSON text in its cell, not split into columns.

_public_ **close():** `void`

_public_ **getFileQuery():** `FileQuery` — returns `*` as default query.

### JsonWriter

`FQL\Stream\Writers\JsonWriter` _implements_ `Interface\Writer`

_public_ **__construct(**_FileQuery_ `$fileQuery`**)**

_public_ **write(**_array_ `$row`**):** `void`

_public_ **close():** `void` — nests data under query path segments. `*` or `null` writes flat array.

_public_ **getFileQuery():** `FileQuery` — returns `*` as default query.

### NdJsonWriter

`FQL\Stream\Writers\NdJsonWriter` _implements_ `Interface\Writer`

_public_ **__construct(**_FileQuery_ `$fileQuery`**)**

_public_ **write(**_array_ `$row`**):** `void`

_public_ **close():** `void`

_public_ **getFileQuery():** `FileQuery` — returns `*` as default query.

### XmlWriter

`FQL\Stream\Writers\XmlWriter` _implements_ `Interface\Writer`

_public_ **__construct(**_FileQuery_ `$fileQuery`**)**

_public_ **write(**_array_ `$row`**):** `void` — writes nested values as elements, the reverse of
`XmlProvider`: an associative array is an element with children, a list repeats its element once
per item (an empty list writes nothing), `@attributes` holds attributes, `value` next to
`@attributes` is text. Invalid XML names are rewritten (`:`, spaces → `_`; `field_` prefix when the
name does not start with a letter or `_`).

_public_ **close():** `void` — query defines `ROOT.ROW` element names. Defaults to `rows.row`.

_public_ **getFileQuery():** `FileQuery` — returns `rows.row` as default query.

### XlsxWriter

`FQL\Stream\Writers\XlsxWriter` _extends_ `AbstractSpreadsheetWriter`

_public_ **__construct(**_FileQuery_ `$fileQuery`**)**

_public_ **write(**_array_ `$row`**):** `void`

_public_ **close():** `void` — query defines `SheetName.StartCell`. `*` uses first sheet from A1.

_public_ **getFileQuery():** `FileQuery`

### OdsWriter

`FQL\Stream\Writers\OdsWriter` _extends_ `AbstractSpreadsheetWriter`

_public_ **__construct(**_FileQuery_ `$fileQuery`**)**

_public_ **write(**_array_ `$row`**):** `void`

_public_ **close():** `void` — query defines `SheetName.StartCell`. `*` uses first sheet from A1.

_public_ **getFileQuery():** `FileQuery`

---

## SQL

**namespace:** `FQL\Sql`

The SQL layer is a layered pipeline: source string → tokens → AST → `Interface\Query`.
Every layer has its own sub-namespace and is independently usable (tokens feed the
highlighter, AST feeds the formatter, the runtime evaluator walks the AST against
real rows).

### SQL Provider

`FQL\Sql\Provider`

Public entry point for the SQL pipeline.

_public static_ **compile(**_string_ `$sql`**,** _?string_ `$basePath = null`**):** `Compiler`

Full pipeline: source → tokens → AST → Query. `Query\Provider::fql()` delegates here.

_public static_ **tokenize(**_string_ `$sql`**,** _bool_ `$includeTrivia = true`**):** `Token\TokenStream`

Convenience wrapper around the tokenizer — returns a stream positioned at the beginning.

_public static_ **highlight(**_string_ `$sql`**,** _Highlighter\HighlighterKind_ `$kind = Highlighter\HighlighterKind::BASH`**):** `string`

Produces an ANSI- or HTML-coloured version of the source.

_public static_ **format(**_string_ `$sql`**,** _?Formatter\FormatterOptions_ `$options = null`**):** `string`

AST-driven pretty-print. One clause per line, multi-field SELECTs wrap onto separate lines (configurable).

_public static_ **lint(**_string_ `$sql`**,** _bool_ `$checkFilesystem = false`**,** _?string_ `$basePath = null`**):** `Lint\LintReport`

Static analysis of an FQL string — returns a [`LintReport`](#sql-lint) of issues that wouldn't surface until execution (typo'd function names, duplicate SELECT aliases, missing FROM, missing source files when `$checkFilesystem = true`, files outside `$basePath`). Parse failures collapse to a single `syntax-error` entry. Pass the `$basePath` the query will be compiled with, so relative paths resolve the same way.

```php
$report = Sql\Provider::lint('SELECT LOEWR(name) FROM json(products.json)');
if ($report->hasErrors()) {
    foreach ($report as $issue) {
        echo $issue, PHP_EOL;   // [ERROR] unknown-function at line 1, column 8 — …
    }
}
```

_public static_ **parseExpression(**_string_ `$fragment`**):** `Ast\Expression\ExpressionNode`

Parses a single SQL expression fragment into an AST node. Used internally by fluent helpers (`groupBy`, `orderBy`, `lower`, `round`, aggregate helpers, etc.) when the argument string contains function calls or arithmetic rather than a plain field name.

```php
$node = Sql\Provider::parseExpression('year(date)');
$node = Sql\Provider::parseExpression('price * 0.9');
```

_public static_ **parseCondition(**_string_ `$fragment`**):** `Ast\Expression\ConditionGroupNode`

Parses a condition fragment string into a `ConditionGroupNode`. Used by `if()`, `whenCase()`, and similar helpers that accept condition strings.

```php
$node = Sql\Provider::parseCondition('price > 100 AND status = "active"');
```

### Compiler

`FQL\Sql\Compiler`

Orchestrator returned by `Provider::compile()`. Caches intermediate artefacts for the same SQL input.

_public_ **__construct(**_string_ `$sql`**,** _?string_ `$basePath = null`**,** _Token\Tokenizer_ `$tokenizer = new Tokenizer()`**,** _?Builder\QueryBuilder_ `$builder = null`**)**

_public_ **toQuery():** `Interface\Query`

Runs the full pipeline and returns the built query.

_public_ **applyTo(**_Interface\Query_ `$query`**):** `Interface\Query`

Applies the parsed AST onto an existing `Interface\Query` without re-opening the source stream. Replaces the legacy `Sql::parseWithQuery()`.

_public_ **toAst():** `Ast\Node\SelectStatementNode`

Parses without building.

_public_ **toTokenStream(**_bool_ `$includeTrivia = false`**):** `Token\TokenStream`

_public_ **toTokens():** `Token\Token[]`

_public_ **getBasePath():** `?string`

### Token Namespace

**namespace:** `FQL\Sql\Token`

#### TokenType

`FQL\Sql\Token\TokenType` _(string backed enum)_

Classifies every lexical element. Key groups:

| Group | Cases |
|-------|-------|
| Structural | `PAREN_OPEN`, `PAREN_CLOSE`, `COMMA`, `STAR` |
| Keywords | `KEYWORD_SELECT`, `KEYWORD_FROM`, `KEYWORD_WHERE`, `KEYWORD_GROUP`, `KEYWORD_BY`, `KEYWORD_HAVING`, `KEYWORD_ORDER`, `KEYWORD_LIMIT`, `KEYWORD_OFFSET`, `KEYWORD_UNION`, `KEYWORD_ALL`, `KEYWORD_INTO`, `KEYWORD_DESCRIBE`, `KEYWORD_EXPLAIN`, `KEYWORD_ANALYZE`, `KEYWORD_DISTINCT`, `KEYWORD_EXCLUDE`, `KEYWORD_INNER`, `KEYWORD_LEFT`, `KEYWORD_RIGHT`, `KEYWORD_FULL`, `KEYWORD_OUTER`, `KEYWORD_JOIN`, `KEYWORD_ON`, `KEYWORD_AS`, `KEYWORD_ASC`, `KEYWORD_DESC`, `KEYWORD_CASE`, `KEYWORD_WHEN`, `KEYWORD_THEN`, `KEYWORD_ELSE`, `KEYWORD_END`, `KEYWORD_AND`, `KEYWORD_OR`, `KEYWORD_XOR`, `KEYWORD_NOT`, `KEYWORD_IS`, `KEYWORD_IN`, `KEYWORD_LIKE`, `KEYWORD_BETWEEN`, `KEYWORD_REGEXP`, `KEYWORD_AGAINST` |
| Identifiers / literals | `IDENTIFIER`, `IDENTIFIER_QUOTED`, `FUNCTION_NAME`, `STRING_LITERAL`, `NUMBER_LITERAL`, `BOOLEAN_LITERAL`, `NULL_LITERAL` |
| Operators | `OP_EQ`, `OP_EQ_STRICT`, `OP_NEQ`, `OP_NEQ_STRICT`, `OP_LT`, `OP_LTE`, `OP_GT`, `OP_GTE`, `OP_PLUS`, `OP_MINUS`, `OP_SLASH`, `OP_PERCENT` |
| Source | `FILE_QUERY` (captures `format(path).path` as a single token, metadata holds parsed `FileQuery`) |
| Trivia | `WHITESPACE`, `COMMENT_LINE`, `COMMENT_BLOCK`, `EOF` |

_public_ **isTrivia():** `bool`

_public_ **isKeyword():** `bool`

_public_ **isLiteral():** `bool`

_public_ **isOperator():** `bool`

#### Token (class)

`FQL\Sql\Token\Token` _(readonly)_

Immutable lexical token. `value` is the normalised form (keywords upper-cased, strings without quotes), `raw` is the verbatim lexeme (used by highlighters).

| Property | Type |
|----------|------|
| `$type` | `TokenType` |
| `$value` | `string` |
| `$raw` | `string` |
| `$position` | `Position` |
| `$length` | `int` |
| `$metadata` | `mixed` (e.g. parsed `FileQuery` for `FILE_QUERY`) |

_public_ **is(**_TokenType_ `$type`**):** `bool`

_public_ **isAnyOf(**_TokenType_ `...$types`**):** `bool`

_public_ **__toString():** `string`

#### Position

`FQL\Sql\Token\Position` _(readonly)_

Zero-based `offset`, one-based `line` / `column` for human-friendly diagnostics.

_public_ **__construct(**_int_ `$offset`**,** _int_ `$line`**,** _int_ `$column`**)**

_public_ **__toString():** `string`

#### Span

`FQL\Sql\Token\Span` _(readonly)_

Half-open byte range `[start, end)` of a node in the original SQL (first token to last token, no surrounding trivia).

_public_ **__construct(**_int_ `$start`**,** _int_ `$end`**)**

_public static_ **fromTokens(**_Token_ `$first`**,** _Token_ `$last`**):** `self`

_public_ **length():** `int`

_public_ **isEmpty():** `bool`

_public_ **contains(**_Span_ `$other`**):** `bool`

_public_ **slice(**_string_ `$sql`**):** `string`

_public_ **__toString():** `string` — `[start, end)`

#### TokenStream

`FQL\Sql\Token\TokenStream` _implements_ `\Iterator`, `\Countable`

Cursor over `Token[]`. In the default mode transparently skips trivia; opt-in `includeTrivia` mode retains whitespace/comments for highlighters and formatters.

_public_ **__construct(**_Token[]_ `$tokens`**,** _bool_ `$includeTrivia = false`**)**

_public_ **peek(**_int_ `$offset = 0`**):** `Token`

_public_ **peekType(**_int_ `$offset = 0`**):** `TokenType`

_public_ **consume():** `Token`

_public_ **consumeIf(**_TokenType_ `...$types`**):** `?Token`

_public_ **expect(**_TokenType_ `...$types`**):** `Token` — throws `Parser\ParseException`.

_public_ **previous():** `?Token` — the last consumed non-trivia token.

_public_ **spanFrom(**_Token|int_ `$first`**):** `Span` — from `$first` to the end of the last consumed token (used by the parser to fill node spans).

_public_ **mark():** `int`

_public_ **rewindTo(**_int_ `$marker`**):** `void`

_public_ **isAtEnd():** `bool`

_public_ **includesTrivia():** `bool`

_public_ **toArray():** `Token[]`

#### Tokenizer

`FQL\Sql\Token\Tokenizer`

Single-pass character-scanning lexer.

_public_ **tokenize(**_string_ `$sql`**):** `Token[]`

Handles: keyword detection, `FILE_QUERY` lookahead in `FROM`/`INTO`/`DESCRIBE`/`JOIN` contexts, dotted identifiers (including `@` XML-attribute and kebab-case names), signed numeric literals, unterminated string/comment errors with location info, and arithmetic operators (`+ - * / %`).

### Ast

**namespace:** `FQL\Sql\Ast`

AST nodes are immutable readonly value objects produced by the parser. All implement `AstNode` (interface exposing `position(): Position`) and `HasSpan` (`span(): ?Span`, see [Spans and copies](#ast-spans-and-copies)). Every constructor takes an optional last `?Span $span = null`.

#### Ast Nodes

`FQL\Sql\Ast\Node\*` — statement and clause nodes.

| Node | Fields |
|------|--------|
| `SelectStatementNode` | `from`, `fields`, `distinct`, `joins`, `where`, `groupBy`, `having`, `orderBy`, `limit`, `unions`, `into`, `describe`, `explain`, `commonTables` |
| `CommonTableExpressionNode` | `name: string`, `query: SelectStatementNode` |
| `FromClauseNode` | `source: ExpressionNode`, `alias: ?string` |
| `JoinClauseNode` | `type: JoinType`, `source: ExpressionNode`, `alias: string`, `on: ConditionExpressionNode` |
| `WhereClauseNode` | `conditions: ConditionGroupNode` |
| `HavingClauseNode` | `conditions: ConditionGroupNode` |
| `GroupByClauseNode` | `fields: ExpressionNode[]` |
| `OrderByClauseNode` | `items: OrderByItemNode[]` |
| `OrderByItemNode` | `expression: ExpressionNode`, `direction: Sort` |
| `LimitClauseNode` | `limit: int`, `offset: ?int` |
| `UnionClauseNode` | `query: SelectStatementNode`, `all: bool` |
| `IntoClauseNode` | `target: FileQueryNode` |
| `SelectFieldNode` | `expression: ExpressionNode`, `alias: ?string`, `excluded: bool` |

#### Ast Expressions

`FQL\Sql\Ast\Expression\*` — expression nodes (implement `ExpressionNode extends AstNode`).

| Node | Fields / purpose |
|------|------------------|
| `ColumnReferenceNode` | `name: string`, `quoted: bool` |
| `LiteralNode` | `value: mixed`, `type: Enum\Type`, `raw: string` |
| `StarNode` | SELECT `*` marker |
| `FunctionCallNode` | `name: string`, `arguments: ExpressionNode[]`, `distinct: bool` |
| `BinaryOpNode` | `left`, `operator: BinaryOperator`, `right` (arithmetic `+ - * / %`) |
| `CastExpressionNode` | `value: ExpressionNode`, `targetType: Enum\Type` |
| `CaseExpressionNode` | `branches: WhenBranchNode[]`, `else: ?ExpressionNode` |
| `WhenBranchNode` | `condition: ConditionGroupNode`, `then: ExpressionNode` |
| `ConditionExpressionNode` | `left`, `operator: Enum\Operator`, `right: ExpressionNode\|Enum\Type\|ExpressionNode[]` |
| `ConditionGroupNode` | `entries: [{logical: LogicalOperator, condition: ConditionExpressionNode\|ConditionGroupNode}]` |
| `MatchAgainstNode` | `fields: ColumnReferenceNode[]`, `searchQuery: string`, `mode: Enum\Fulltext` |
| `SubQueryNode` | `query: SelectStatementNode` |
| `FileQueryNode` | `fileQuery: FileQuery`, `raw: string` |

#### Ast Enums

| Enum | Cases |
|------|-------|
| `JoinType` | `INNER`, `LEFT`, `RIGHT`, `FULL` |
| `ExplainMode` | `NONE`, `EXPLAIN`, `EXPLAIN_ANALYZE` |
| `BinaryOperator` | `ADD` (`+`), `SUBTRACT` (`-`), `MULTIPLY` (`*`), `DIVIDE` (`/`), `MODULO` (`%`) |

`BinaryOperator` also exposes `precedence(): int` (standard SQL / C-family: `* / %` > `+ -`) and `functionName(): string` (maps to `ADD`/`SUB`/`MULTIPLY`/`DIVIDE`/`MOD`).

#### Ast Spans and Copies

`FQL\Sql\Ast\HasSpan` — _public_ **span():** `?Span`. Implemented by every node class of the library (kept apart from `AstNode` so custom `AstNode` / `ExpressionNode` implementations stay compatible). The parser fills the span of every node; nodes built in code and `with…()` copies have none. A `BinaryOpNode` / `ConditionExpressionNode` span starts at its left operand, a nested `ConditionGroupNode` span includes its parentheses. Details in [Editing Queries](editing-queries.md#source-spans).

`with…()` helpers return a copy with one property replaced (and no span):

| Node | Helpers |
|------|---------|
| `SelectStatementNode` | `withFrom()`, `withFields()`, `withDistinct()`, `withJoins()`, `withWhere()`, `withGroupBy()`, `withHaving()`, `withOrderBy()`, `withLimit()`, `withUnions()`, `withInto()`, `withExplain()`, `withCommonTables()` |
| `SelectFieldNode` | `withExpression()`, `withAlias()`, `withExcluded()` |
| `FromClauseNode` | `withSource()`, `withAlias()` |
| `JoinClauseNode` | `withType()`, `withSource()`, `withAlias()`, `withOn()` |
| `WhereClauseNode`, `HavingClauseNode` | `withConditions()` |
| `GroupByClauseNode` | `withFields()` |
| `OrderByClauseNode` | `withItems()` |
| `OrderByItemNode` | `withExpression()`, `withDirection()` |
| `LimitClauseNode` | `withLimit()`, `withOffset()` |
| `ConditionGroupNode` | `withEntries()`, `withAppended(LogicalOperator $logical, ConditionExpressionNode\|ConditionGroupNode $condition)`, `withoutEntry(int $index)` |
| `ConditionExpressionNode` | `withLeft()`, `withOperator()`, `withRight()` |
| `FunctionCallNode` | `withArguments()` |
| `FileQueryNode` | `withFileQuery(FileQuery $fileQuery, string $raw = '')` |

### SQL Parser

**namespace:** `FQL\Sql\Parser`

Recursive-descent parser split into per-clause classes. Consumers use the `Parser` façade or the `Compiler` wrapper.

#### Parser (class)

`FQL\Sql\Parser\Parser`

_public_ **__construct(**_StatementParser_ `$statementParser`**)**

_public static_ **create():** `self` — default configuration with every clause parser wired up.

_public_ **parse(**_Token\TokenStream_ `$stream`**):** `Ast\Node\SelectStatementNode`

Individual clause / expression parsers are also part of the namespace: `StatementParser`, `SelectClauseParser`, `FromClauseParser`, `JoinClauseParser`, `WhereClauseParser`, `HavingClauseParser`, `GroupByClauseParser`, `OrderByClauseParser`, `LimitOffsetParser`, `UnionParser`, `IntoParser`, `ExpressionParser` (Pratt-style infix arithmetic), `ConditionParser`, `ConditionGroupParser`, and a shared `ClauseBoundary` helper predicate.

#### ParseException

`FQL\Sql\Parser\ParseException` _extends_ `Exception\UnexpectedValueException`

Carries the offending token and the expected token types for rich positioned diagnostics (line + column). As a [`SourceAwareException`](#sourceawareexception): rule `syntax-error`, the span of the offending token (a whole UTF-8 character for an unexpected character), the reason without ` at line X, column Y`, and params `kind` (`unexpected-token`, `unexpected-character`, `unexpected-operator`, `unterminated-string`, `unterminated-identifier`, `unterminated-comment`, `unsupported-syntax`), `token`, `tokenType`, `expected` (token type names) and `context` (for `context()` and `unsupported()`).

_public static_ **unsupported(**_Token\Token_ `$actual`**,** _string_ `$reason`**,** _string_ `$context`**):** `ParseException` — syntax that parses but is not supported; kind `unsupported-syntax`, the reason says what to write instead. Thrown for a subquery in `FROM` (span: the `(`, context `FROM source`): `Subqueries in FROM are not supported; use WITH name AS (...) SELECT ... FROM name`.

_public_ **__construct(**_Token\Token_ `$token`**,** _TokenType[]_ `$expected`**,** _string_ `$message`**,** _?string_ `$reason = null`**,** _array_ `$params = []`**)** — `$reason` defaults to the message without its position suffix; `$params` are merged over the defaults.

_public static_ **unexpected(**_Token\Token_ `$actual`**,** _TokenType_ `...$expected`**):** `self`

_public static_ **context(**_Token\Token_ `$actual`**,** _string_ `$context`**):** `self`

### SQL Builder

**namespace:** `FQL\Sql\Builder`

Converts an AST into an `Interface\Query`. The visitor stringifies AST nodes back to SQL expression strings and calls the standard fluent methods (`select()`, `groupBy()`, `orderBy()`, etc.) — no privileged internal paths.

#### QueryBuilder

`FQL\Sql\Builder\QueryBuilder`

_public_ **__construct(**_?string_ `$basePath = null`**)**

_public_ **build(**_Ast\Node\SelectStatementNode_ `$ast`**):** `Interface\Query`

_public_ **applyTo(**_Ast\Node\SelectStatementNode_ `$ast`**,** _Interface\Query_ `$query`**):** `Interface\Query`

_public_ **visitor():** `QueryBuildingVisitor`

#### QueryBuildingVisitor

`FQL\Sql\Builder\QueryBuildingVisitor`

Walks an AST and constructs a Query. Expressions are stringified by `ExpressionCompiler` and fed into fluent helpers — `select()`, `groupBy()`, `orderBy()`, and the typed aggregate helpers — so every query path, fluent or SQL-driven, flows through the same `Sql\Provider::parseExpression()` round-trip. WHERE/HAVING produce `Conditions\ExpressionCondition` wired to the runtime evaluator.

_public_ **__construct(**_ExpressionCompiler_ `$compiler`**,** _FileQueryResolver_ `$fileQueryResolver`**,** _Runtime\ExpressionEvaluator_ `$evaluator = new ExpressionEvaluator()`**,** _Runtime\FunctionInvoker_ `$invoker = new FunctionInvoker()`**)**

_public_ **build(**_Ast\Node\SelectStatementNode_ `$ast`**):** `Interface\Query`

_public_ **applyTo(**_Ast\Node\SelectStatementNode_ `$ast`**,** _Interface\Query_ `$query`**):** `Interface\Query`

#### ExpressionCompiler

`FQL\Sql\Builder\ExpressionCompiler`

Serialises AST nodes back to FQL-string form for APIs that take strings (`whenCase`, `elseCase`, `IF` condition) and for SimpleCondition scalar values.

_public_ **renderExpression(**_Ast\Expression\ExpressionNode_ `$node`**):** `string`

_public_ **renderLiteral(**_Ast\Expression\LiteralNode_ `$node`**):** `string`

_public_ **renderCondition(**_Ast\Expression\ConditionExpressionNode_ `$condition`**):** `string`

_public_ **renderConditionGroup(**_Ast\Expression\ConditionGroupNode_ `$group`**):** `string`

_public_ **scalarRightValue(**_ExpressionNode\|Enum\Type\|ExpressionNode[]_ `$right`**,** _Enum\Operator_ `$operator`**):** `array|float|int|string|Enum\Type`

#### FileQueryResolver

`FQL\Sql\Builder\FileQueryResolver`

Thin wrapper around `Utils\FileQueryPathValidator` that applies a `basePath` to every FileQuery produced by the AST.

_public_ **__construct(**_?string_ `$basePath = null`**)**

_public_ **resolve(**_Query\FileQuery_ `$fileQuery`**,** _bool_ `$mustExist = true`**):** `Query\FileQuery`

_public_ **getBasePath():** `?string`

### SQL Runtime

**namespace:** `FQL\Sql\Runtime`

The runtime layer evaluates AST expressions against a concrete stream row — powers nested functions (`UPPER(LOWER(name))`), arithmetic (`price * 0.9`), function arguments (`ROUND(5 * price, 2)`), aggregate expressions (`SUM(price * qty)`), and expression-driven WHERE / HAVING / GROUP BY / ORDER BY.

#### ExpressionEvaluator

`FQL\Sql\Runtime\ExpressionEvaluator`

Walks the AST and evaluates every node against `$item` (source row) and `$resultItem` (already-projected columns, used as fallback for chained SELECT references and HAVING). Column references use `EnhancedNestedArrayAccessor` (dot / backtick / `[]` navigation). Binary arithmetic applies SQL-style null propagation and null on zero-division. Aggregate calls are detected and handled separately during the grouping phase via the `AggregateFunction` interface (`initial`/`accumulate`/`finalize`).

_public_ **__construct(**_FunctionInvoker_ `$functions = new FunctionInvoker()`**)**

_public_ **evaluate(**_Ast\Expression\ExpressionNode_ `$node`**,** _array_ `$item`**,** _array_ `$resultItem = []`**):** `mixed`

_public_ **evaluateCondition(**_Ast\Expression\ConditionExpressionNode_ `$condition`**,** _array_ `$item`**,** _array_ `$resultItem = []`**):** `bool`

_public_ **evaluateGroup(**_Ast\Expression\ConditionGroupNode_ `$group`**,** _array_ `$item`**,** _array_ `$resultItem = []`**):** `bool`

#### FunctionInvoker

`FQL\Sql\Runtime\FunctionInvoker`

Thin dispatcher over `Functions\FunctionRegistry`. Resolves the function class for a given name and calls `Class::execute(...$args)`. Scalar and aggregate names are distinguished via `FunctionRegistry::isAggregate()`. Throws `Exception\UnknownFunctionException` when the name is not registered.

_public_ **__construct()**

_public_ **has(**_string_ `$name`**):** `bool`

_public_ **isAggregate(**_string_ `$name`**):** `bool`

_public_ **invoke(**_string_ `$name`**,** _mixed[]_ `$args`**):** `mixed`

### SQL Formatter

**namespace:** `FQL\Sql\Formatter`

AST-driven pretty-printer. Comments and layout are not kept (use [`SourcePrinter`](#sql-printer) to edit a query in place); expressions, conditions and sources are written by `FqlPrinter`, so the output parses back to the same query.

`FQL\Sql\Formatter\SqlFormatter`

_public_ **__construct(**_FormatterOptions_ `$options = new FormatterOptions()`**)**

_public_ **format(**_string_ `$sql`**):** `string`

_public_ **formatStatement(**_Ast\Node\SelectStatementNode_ `$ast`**,** _int_ `$depth = 0`**):** `string`

`FQL\Sql\Formatter\FormatterOptions` _(readonly)_

| Field | Default |
|-------|---------|
| `$indent` | `'    '` |
| `$uppercaseKeywords` | `true` |
| `$fieldsPerLine` | `true` |
| `$newline` | `"\n"` |

### SQL Printer

**namespace:** `FQL\Sql\Printer`

Writes ASTs back as FQL. Guide: [Editing Queries](editing-queries.md).

`FQL\Sql\Printer\SourcePrinter` — prints an edited copy of a parsed query, keeping the original text (whitespace, comments, backticks, quotes, keyword case) of every unchanged part.

_public_ **__construct(**_string_ `$sql`**,** _?Ast\Node\SelectStatementNode_ `$original = null`**)** — parses `$sql` when `$original` is omitted; throws `Parser\ParseException`.

_public_ **original():** `Ast\Node\SelectStatementNode` — the AST to copy and edit.

_public_ **sql():** `string`

_public_ **keywordCase():** `KeywordCase` — the case new keywords are written in (majority of the original keywords).

_public_ **print(**_Ast\Node\SelectStatementNode_ `$edited`**):** `string` — `print(original())` returns the original SQL unchanged; throws `UnprintableNodeException`.

`FQL\Sql\Printer\FqlPrinter` — writes any node as single-line FQL that parses back to the same tree.

_public_ **__construct(**_KeywordCase_ `$keywordCase = KeywordCase::UPPER`**)**

_public_ **print(**_Ast\AstNode_ `$node`**):** `string`

_public_ **keywordCase():** `KeywordCase`

_public static_ **identifier(**_string_ `$name`**):** `string` — alias / CTE name, backticked when needed.

_public static_ **columnReference(**_string_ `$name`**,** _bool_ `$quoted = false`**):** `string` — column path, segments backticked when needed.

_public static_ **stringLiteral(**_string_ `$value`**):** `string` — `"value"`, or `'value'` when it contains `"`.

`FQL\Sql\Printer\KeywordCase` _(enum)_ — `UPPER`, `LOWER`; _public_ **apply(**_string_ `$keyword`**):** `string`.

`FQL\Sql\Printer\UnprintableNodeException` _extends_ `Exception\InvalidArgumentException` — a tree FQL cannot express (identifier with a backtick, string with both quotes, `(a + b) * c`, a selected field after an excluded one, …); `public readonly ?AstNode $node`.

### SQL Highlighter

**namespace:** `FQL\Sql\Highlighter`

Token-based syntax highlighter. `HighlighterKind` enum exposes `BASH` and `HTML`.

| Class | Purpose |
|-------|---------|
| `Highlighter` _(interface)_ | `highlight(string): string`, `highlightTokens(TokenStream): string` |
| `Theme` _(interface)_ | `styleStart(TokenType): string`, `styleEnd(TokenType): string`, `escape(string): string` |
| `ThemedHighlighter` | Generic implementation; `BashHighlighter` / `HtmlHighlighter` extend it with the default theme |
| `BashTheme` | ANSI escape codes (bold cyan keywords, magenta functions, green strings, ...) |
| `HtmlTheme` | `<span class="fql-…">` wrappers with `htmlspecialchars`-escaped content |

### SQL Lint

**namespace:** `FQL\Sql\Lint`

Static analyser for FQL strings — surfaces issues that only pop up at execution time (typo'd function names, duplicate SELECT aliases, missing FROM, missing source files). Built on the same parser pipeline as `compile()` / `highlight()` / `format()`; all rules walk the AST, so a failing parse short-circuits with a single `syntax-error` issue.

`FQL\Sql\Lint\Severity` _enum_ — `ERROR`, `WARNING`, `INFO` (`isAtLeast(Severity)`).

`FQL\Sql\Lint\LintIssue` _(readonly value object)_

_public_ **__construct(**_Severity_ `$severity`**,** _string_ `$rule`**,** _string_ `$message`**,** _?Position_ `$position = null`**,** _?Span_ `$span = null`**,** _array_ `$params = []`**)**

`$span` is the byte range `[start, end)` of the offending token or node in the linted SQL; `$params` the values the message is built from, so a UI can translate by `$rule` (`$message` stays the English fallback). `$position` keeps its meaning (for `duplicate-alias` the start of the field, while the span is the alias).

_public_ **__toString():** `string` — `[ERROR] unknown-function at line 1, column 8 — Unknown function "LOEWR".`

_public_ **toArray():** `array{severity, rule, message, line, column, offset, span: {start, end}|null, params}` — JSON-friendly projection.

`FQL\Sql\Lint\LintReport` _(implements `IteratorAggregate`, `Countable`)_

Immutable collection of `LintIssue` returned by `Linter::lint()`.

_public readonly_ `list<LintIssue>` **$issues**

_public_ **hasErrors():** `bool`, **hasWarnings():** `bool`, **count():** `int`

_public_ **filterBySeverity(**_Severity_ `$min`**):** `LintReport` — new report containing issues at `$min` or higher.

_public_ **with(**_LintIssue|list<LintIssue>_ `$additional`**):** `LintReport`

_public_ **toArray():** `list<array>`

`FQL\Sql\Lint\Linter`

_public_ **__construct(**_?list<Rule>_ `$rules = null`**)** — `null` uses `defaultRules()`.

_public static_ **defaultRules():** `list<Rule>` — `UnknownFunctionRule`, `DuplicateAliasRule`, `MissingFromRule`, `FileNotFoundRule`, `FileOutsideBaseRule`.

_public_ **lint(**_string_ `$sql`**,** _bool_ `$checkFilesystem = false`**,** _?string_ `$basePath = null`**):** `LintReport`

Typical usage goes through [`Sql\Provider::lint()`](#sql-provider). Construct your own `Linter` when you want a reduced rule set or need to inject a custom `FunctionInvoker` into `UnknownFunctionRule`.

**Built-in rules** (`FQL\Sql\Lint\Rule\*`):

| Class | ID | Severity | Checks | Span | Params |
|-------|----|----------|--------|------|--------|
| `UnknownFunctionRule` | `unknown-function` | ERROR | Every `FunctionCallNode::$name` is known to the runtime `FunctionInvoker` (scalar or aggregate). | function name | `function` |
| `DuplicateAliasRule` | `duplicate-alias` | ERROR | No two SELECT fields share the same explicit alias (`SELECT a AS x, b AS x`). | the repeated alias | `alias` |
| `MissingFromRule` | `missing-from` | WARNING | SELECT has a `FROM` clause. Not an error because `Compiler::applyTo()` legitimately omits it. | – | – |
| `FileNotFoundRule` | `file-not-found` | ERROR | Opt-in (`$checkFilesystem = true`): every file the query reads exists and is readable, resolved against `$basePath` (or the working directory). `INTO` targets are not checked. | file query | `path` |
| `FileOutsideBaseRule` | `file-outside-base` | ERROR | Opt-in (`$checkFilesystem = true` and a `$basePath`): no file the query reads or writes (`INTO`) lies outside the base path. | file query | `path`, `basePath` |

Parse failures emit a single `syntax-error` issue (severity `ERROR`) with the `ParseException` position, span and params plus `reason` (the message without its position suffix); semantic rules don't run without a valid AST.

`FQL\Sql\Lint\Rule` _(interface)_

_public_ **id():** `string` — stable identifier used in `LintIssue::$rule` and future CLI filters.

_public_ **severity():** `Severity`

_public_ **check(**_LintContext_ `$ctx`**):** `list<LintIssue>`

`FQL\Sql\Lint\LintContext` _(readonly)_ — carries `SelectStatementNode $ast`, `string $source`, `bool $checkFilesystem` and `?string $basePath`.

`FQL\Sql\Lint\AstWalker`

_public static_ **findAll(**_object_ `$node`**,** _class-string<T>_ `$type`**):** `Generator<T>` — recursive AST traversal used by rules to collect every descendant of a given node class.

### SQL Support

**namespace:** `FQL\Sql\Support`

Small helpers used by internal consumers (migrated from the legacy `SqlLexer`).

`FQL\Sql\Support\FieldListSplitter`

Char-level comma splitter that respects parentheses, brackets, and single/double/backtick quotes.

_public static_ **split(**_string_ `...$fields`**):** `string[]`

_public static_ **splitAlias(**_string_ `$spec`**):** `array{field: string, alias: ?string}` — outer backticks of the alias are stripped unless they keep a dot or `[]` literal.

`FQL\Sql\Support\AliasPath` _(final, readonly properties `list<string> $segments`, `bool $list`)_

A SELECT alias read as an output path (`AS VARIANTS.VARIANT[]` → segments `VARIANTS`, `VARIANT`, list).

_public static_ **parse(**_string_ `$alias`**):** `?AliasPath` — null for a plain key (one segment without `[]`, a backticked or quoted alias); throws `AliasException` for an invalid path (`a[].b`, `a..b`, `a.*`).

_public static_ **segmentsOf(**_string_ `$key`**,** _bool_ `$isAlias`**):** `list<string>` — the output place of a SELECT key.

_public static_ **collides(**_list<string>_ `$first`**,** _list<string>_ `$second`**):** `bool` — whether one place is the other or lies inside it.

_public static_ **unquote(**_string_ `$alias`**):** `string` — strips outer backticks unless they keep a dot or `[]` literal.

_public static_ **toList(**_mixed_ `$value`**):** `list<mixed>` — the value of a path ending in `[]`.

`FQL\Sql\Support\ConditionStringParser`

Parses an FQL condition fragment (e.g. `a > 1 AND b IS NULL`) into a populated `BaseConditionGroup`. Used by `Functions\Utils\SelectIf` and the `if()`/`whenCase()` fluent helpers internally.

_public static_ **populate(**_string_ `$conditionString`**,** _Conditions\BaseConditionGroup_ `$target`**):** `Conditions\BaseConditionGroup`

---

## Conditions

**namespace:** `FQL\Conditions`

### Condition

`FQL\Conditions\Condition` _(abstract)_

| Constant | Value |
|----------|-------|
| `WHERE` | `where` |
| `HAVING` | `having` |

_public_ **__construct(**_LogicalOperator_ `$logicalOperator`**)**

_abstract public_ **evaluate(**_array_ `$item`**,** _bool_ `$nestingValues`**):** `bool`

_abstract public_ **render():** `string`

### SimpleCondition

`FQL\Conditions\SimpleCondition` _extends_ `Condition`

A single condition: `field operator value`.

_public_ **__construct(**_LogicalOperator_ `$logicalOperator`**,** _string_ `$field`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**)**

_public_ **evaluate(**_array_ `$item`**,** _bool_ `$nestingValues`**):** `bool`

_public_ **render():** `string`

### ExpressionCondition

`FQL\Conditions\ExpressionCondition` _extends_ `Condition`

A condition backed by AST expressions on both sides, evaluated per row by `Sql\Runtime\ExpressionEvaluator`. Used by the FQL/SQL pipeline whenever WHERE/HAVING references a function call, arithmetic, CASE, or any non-trivial expression. Fluent API continues to emit `SimpleCondition`.

Right-hand side may be an `ExpressionNode`, an array of `ExpressionNode` (for `IN`, `BETWEEN`), or a `Type` enum (for `IS NULL`/`IS NOT NULL`). The `$nestingValues` parameter from `Condition::evaluate()` is ignored — the evaluator resolves nested paths internally via `accessNestedValue()`.

_public_ **__construct(**_LogicalOperator_ `$logicalOperator`**,** _ExpressionNode_ `$left`**,** _Operator_ `$operator`**,** _ExpressionNode|Type|array_ `$right`**,** _?ExpressionEvaluator_ `$evaluator = null`**)**

_public_ **evaluate(**_array_ `$item`**,** _bool_ `$nestingValues`**):** `bool`

_public_ **render():** `string`

### GroupCondition

`FQL\Conditions\GroupCondition` _extends_ `Condition` _implements_ `\Countable`

A group of conditions joined by logical operators. Supports nesting.

_public_ **__construct(**_LogicalOperator_ `$logicalOperator`**,** _?GroupCondition_ `$parent = null`**)**

_public_ **addCondition(**_LogicalOperator_ `$logicalOperator`**,** _Condition_ `$condition`**):** `void`

_public_ **getConditions():** `array`

_public_ **getParent():** `?GroupCondition`

_public_ **evaluate(**_array_ `$item`**,** _bool_ `$nestingValues`**):** `bool`

_public_ **render():** `string`

_public_ **count():** `int`

_public_ **getDepth():** `int`

### WhereConditionGroup

`FQL\Conditions\WhereConditionGroup` _extends_ `BaseConditionGroup`

Root condition group for `WHERE` clauses.

### HavingConditionGroup

`FQL\Conditions\HavingConditionGroup` _extends_ `BaseConditionGroup`

Root condition group for `HAVING` clauses.

---

## Functions

**namespace:** `FQL\Functions`

Every function class is a pure static implementation — no instance state, no `__invoke`, no constructor arguments. `Sql\Runtime\FunctionInvoker` calls `Class::execute(...$args)` with already-evaluated AST arguments. All function classes implement either `ScalarFunction` or `AggregateFunction` from `FQL\Functions\Core`.

### Core

Two interfaces define the function contract. There are no shared base classes.

#### ScalarFunction

`FQL\Functions\Core\ScalarFunction`

_public_ **name():** `string`

Returns the canonical SQL name of the function (case-insensitive, e.g. `LOWER`). This is the only method required by the interface; each class defines its own `execute(...)` signature with typed parameters appropriate to its arity.

```php
// Example scalar implementation
class Lower implements ScalarFunction {
    public function name(): string { return 'LOWER'; }
    public static function execute(string $value): string { return strtolower($value); }
}
```

#### AggregateFunction

`FQL\Functions\Core\AggregateFunction`

_public_ **name():** `string`

_public_ **initial(**_array_ `$options = []`**):** `mixed`

Returns the initial accumulator state. The `$options` array may contain `distinct` (bool) and `separator` (string, for `GROUP_CONCAT`).

_public_ **accumulate(**_mixed_ `$acc`**,** _mixed_ `$value`**):** `mixed`

Folds one evaluated value into the accumulator.

_public_ **finalize(**_mixed_ `$acc`**):** `mixed`

Produces the final scalar result from the accumulator.

```php
// Example aggregate usage (handled internally by Stream::applyGrouping)
$fn = new Sum();
$acc = $fn->initial();
foreach ($values as $v) {
    $acc = $fn->accumulate($acc, $v);
}
$result = $fn->finalize($acc); // float
```

### FunctionRegistry

`FQL\Functions\FunctionRegistry`

Global static registry for all scalar and aggregate function classes. Bootstrapped from `src/Functions/functions.neon` on first access. Results are compiled to `fiquela-functions.compiled.php` (not committed). Cache location priority: `setCacheDir()` > library directory > system temp > in-memory only. The compiled cache holds the built-in functions and `loadConfig()` sources only; `register()`, `override()` and `unregister()` apply to the current process and are not cached, so register custom functions in every bootstrap.

Function names are case-insensitive. Registering a duplicate name throws `Exception\FunctionRegistrationException`.

_public static_ **register(**_class-string_ `$class`**):** `void`

Registers a class implementing `ScalarFunction` or `AggregateFunction`. Throws if already registered or class does not implement a required interface.

_public static_ **override(**_class-string_ `$class`**):** `void`

Registers a class, replacing any existing registration for that function name.

_public static_ **unregister(**_string_ `$name`**):** `void`

Removes a registered function by name.

_public static_ **loadConfig(**_string_ `$neonPath`**):** `void`

Loads additional function registrations from a NEON file. Format mirrors `src/Functions/functions.neon`.

_public static_ **setCacheDir(**_?string_ `$dir`**):** `void`

Sets the directory for the compiled cache file. Pass `null` to disable file caching.

_public static_ **getScalar(**_string_ `$name`**):** `class-string<ScalarFunction>`

Returns the class name for a registered scalar function. Throws `Exception\UnknownFunctionException` if not found.

_public static_ **getAggregate(**_string_ `$name`**):** `class-string<AggregateFunction>`

Returns the class name for a registered aggregate function. Throws `Exception\UnknownFunctionException` if not found.

_public static_ **has(**_string_ `$name`**):** `bool`

Returns `true` if the name is registered (scalar or aggregate).

_public static_ **isAggregate(**_string_ `$name`**):** `bool`

Returns `true` if the name is registered as an aggregate function.

_public static_ **all():** `array`

Returns the full map of registered names to class strings.

_public static_ **reset():** `void`

Clears all registrations and resets to the bootstrapped state. Intended for test teardown.

```php
// Register a custom function
FunctionRegistry::register(MyCustomScalar::class);

// Override a built-in
FunctionRegistry::override(MyRound::class);

// Load project-level config
FunctionRegistry::loadConfig('/app/config/functions.neon');
```

### Aggregate

All aggregate classes implement `AggregateFunction` (`initial`/`accumulate`/`finalize`). They are static-only; `Stream::applyGrouping` drives the accumulation cycle directly. `GROUP_CONCAT` reads `separator` and `distinct` from the `$options` array passed to `initial()`.

| Class | SQL | Description |
|-------|-----|-------------|
| `Avg` | `AVG(field)` | Average value |
| `Count` | `COUNT(field)` | Row count |
| `GroupConcat` | `GROUP_CONCAT(field, sep)` | Concatenate values |
| `Max` | `MAX(field)` | Maximum value — number, or latest date |
| `Min` | `MIN(field)` | Minimum value — number, or earliest date |
| `Sum` | `SUM(field)` | Sum values |

### Math

| Class | SQL | Description |
|-------|-----|-------------|
| `Add` | `ADD(a, b, ...)` | Add numbers |
| `Ceil` | `CEIL(field)` | Round up |
| `Divide` | `DIVIDE(a, b, ...)` | Divide numbers |
| `Floor` | `FLOOR(field)` | Round down |
| `Mod` | `MOD(field, divisor)` | Modulo |
| `Multiply` | `MULTIPLY(a, b, ...)` | Multiply numbers |
| `Round` | `ROUND(field, precision)` | Round |
| `Sub` | `SUB(a, b, ...)` | Subtract numbers |

### String functions

| Class | SQL | Description |
|-------|-----|-------------|
| `Base64Decode` | `BASE64_DECODE(field)` | Decode base64 |
| `Base64Encode` | `BASE64_ENCODE(field)` | Encode to base64 |
| `Concat` | `CONCAT(a, b, ...)` | Concatenate without separator |
| `ConcatWS` | `CONCAT_WS(sep, a, b, ...)` | Concatenate with separator |
| `Explode` | `EXPLODE(field, sep)` | Split string to array |
| `Fulltext` | `MATCH(...) AGAINST(...)` | Fulltext search score |
| `Implode` | `IMPLODE(field, sep)` | Join array to string |
| `LeftPad` | `LPAD(field, len, char)` | Left pad |
| `Locate` | `LOCATE(substr, field)` | Find position |
| `Lower` | `LOWER(field)` | Lowercase |
| `RandomString` | `RANDOM_STRING(len)` | Random string |
| `Replace` | `REPLACE(field, search, rep)` | Replace substring |
| `Reverse` | `REVERSE(field)` | Reverse string |
| `RightPad` | `RPAD(field, len, char)` | Right pad |
| `Substr` | `SUBSTR(field, start, len)` | SQL alias for `SUBSTRING`; delegates to `Substring::execute` |
| `Substring` | `SUBSTRING(field, start, len)` | Extract substring |
| `Upper` | `UPPER(field)` | Uppercase |

### Utils

| Class | SQL | Description |
|-------|-----|-------------|
| `ArrayCombine` | `ARRAY_COMBINE(keys, values)` | Combine arrays |
| `ArrayFilter` | `ARRAY_FILTER(field)` | Filter empty values |
| `ArrayMerge` | `ARRAY_MERGE(a, b)` | Merge arrays |
| `ArraySearch` | `ARRAY_SEARCH(field, needle)` | Search in array |
| `Cast` | `CAST(field AS type)` | Type cast |
| `CaseBuilder` | _(internal)_ | Accumulator for `case()->whenCase()->elseCase()->endCase()` fluent chain; produces `CaseExpressionNode` |
| `Coalesce` | `COALESCE(a, b, ...)` | First non-null |
| `CoalesceNotEmpty` | `COALESCE_NE(a, b, ...)` | First non-empty |
| `ColSplit` | `COL_SPLIT(field, fmt, key)` | Split array to columns |
| `CurrentDate` | `CURDATE()` | Current date |
| `CurrentTime` | `CURTIME()` | Current time |
| `CurrentTimestamp` | `CURRENT_TIMESTAMP()` | Current unix timestamp |
| `DateAdd` | `DATE_ADD(date, interval)` | Add interval |
| `DateDiff` | `DATE_DIFF(date1, date2)` | Date difference |
| `DateFormat` | `DATE_FORMAT(date, fmt)` | Format date |
| `DateSub` | `DATE_SUB(date, interval)` | Subtract interval |
| `Day` | `DAY(date)` | Day of month |
| `FromUnixTime` | `FROM_UNIXTIME(ts, fmt)` | Unix timestamp to date |
| `Length` | `LENGTH(field)` | Length / count |
| `Month` | `MONTH(date)` | Month |
| `Now` | `NOW()` | Current datetime |
| `RandomBytes` | `RANDOM_BYTES(len)` | Random bytes |
| `SelectIf` | `IF(cond, true, false)` | Conditional |
| `SelectIfNull` | `IFNULL(field, default)` | Null fallback |
| `SelectIsNull` | `ISNULL(field)` | Null check |
| `StrToDate` | `STR_TO_DATE(str, fmt)` | Parse string to date |
| `Uuid` | `UUID()` | Random UUID v4 |
| `Year` | `YEAR(date)` | Year |

### Hashing

| Class | SQL | Description |
|-------|-----|-------------|
| `Md5` | `MD5(field)` | MD5 hash |
| `Sha1` | `SHA1(field)` | SHA1 hash |

---

## Traits

**namespace:** `FQL\Traits`

### Select

`FQL\Traits\Select`

Provides field selection, function calls, aliasing, DISTINCT, and EXCLUDE.

_public_ **blockSelect():** `void` — blocks SELECT in DESCRIBE mode.

_public_ **isSelectEmpty():** `bool`

_public_ **select(**_string_ `...$fields`**):** `Interface\Query`

_public_ **selectAll():** `Interface\Query`

_public_ **distinct(**_bool_ `$distinct = true`**):** `Interface\Query`

_public_ **exclude(**_string_ `...$fields`**):** `Interface\Query`

_public_ **as(**_string_ `$alias`**):** `Interface\Query` — context-aware alias: after `select()`/function → aliases last field, after `from()` → aliases FROM source, after `join()` → aliases last join.

Plain fluent `select('field')` internally wraps the name into a synthetic `Sql\Ast\Expression\ColumnReferenceNode` so runtime evaluation flows through `Sql\Runtime\ExpressionEvaluator` — a single path shared with SQL-driven queries. `*` and `foo.*` wildcards retain their specialised handling in `Results\Stream`.

Each scalar helper (`lower`, `upper`, `round`, `concat`, `substring`, etc.) and each aggregate helper (`sum`, `avg`, `count`, `min`, `max`, `groupConcat`) accepts an SQL expression string and parses it via `Sql\Provider::parseExpression()`. This means the argument may be a plain field name, a function call, or an arithmetic expression:

```php
$query->lower('upper(name)');
$query->round('price * qty', 2);
$query->sum('price + vat');
$query->groupBy('year(date)');
$query->where('lower(status)', Op::EQ, '"active"');
```

The CASE helper chain uses `FQL\Functions\Utils\CaseBuilder` internally. Each condition and expression argument is parsed on entry:

```php
$query
    ->case()
    ->whenCase('price > 100', '"expensive"')
    ->whenCase('price > 50',  '"medium"')
    ->elseCase('"cheap"')
    ->endCase()
    ->as('price_tier');
```

The `if()`, `ifNull()`, and `isNull()` helpers also parse their condition/expression arguments as SQL expression strings.

All function methods are defined here. See [Interface\Query](#query) for the complete list.

### Conditions (trait)

`FQL\Traits\Conditions`

Provides WHERE, HAVING, AND, OR, XOR conditions with grouping support.

The `$key` (left-side) argument of `where()`, `having()`, `and()`, `or()`, and `xor()` is parsed as an SQL expression via `Sql\Provider::parseExpression()`. This means any function call or arithmetic expression is valid on the left side:

```php
$query->where('lower(name)', Op::EQUAL, '"alice"');
$query->where('price * qty', Op::GREATER_THAN, 1000);
```

_public_ **blockConditions():** `void`

_public_ **isConditionsEmpty():** `bool`

_public_ **where(**_string_ `$key`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Interface\Query`

_public_ **having(**_string_ `$key`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Interface\Query`

_public_ **and(**_string_ `$key`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Interface\Query`

_public_ **or(**_string_ `$key`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Interface\Query`

_public_ **xor(**_string_ `$key`**,** _Operator_ `$operator`**,** _array|float|int|string|Type_ `$value`**):** `Interface\Query`

_public_ **whereGroup():** `Interface\Query`

_public_ **havingGroup():** `Interface\Query`

_public_ **andGroup():** `Interface\Query`

_public_ **orGroup():** `Interface\Query`

_public_ **endGroup():** `Interface\Query`

_public_ **addWhereConditions(**_WhereConditionGroup_ `$group`**):** `Interface\Query`

_public_ **addHavingConditions(**_HavingConditionGroup_ `$group`**):** `Interface\Query`

### From

`FQL\Traits\From`

_public_ **from(**_string_ `$query`**):** `Query` — sets the data path within the file (e.g. `data.products`). Use `->as('alias')` after `from()` to alias the source for field access (e.g. `alias.field`, `alias.*`).

### Into

`FQL\Traits\Into`

_public_ **into(**_FileQuery_ `$fileQuery`**):** `static`

_public_ **hasInto():** `bool`

_public_ **getInto():** `?FileQuery`

### Joinable

`FQL\Traits\Joinable`

_public_ **blockJoinable():** `void`

_public_ **isJoinableEmpty():** `bool`

_public_ **join(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **innerJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **leftJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **rightJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

_public_ **fullJoin(**_Query_ `$query`**,** _string_ `$alias = ''`**):** `Query`

> Alias can be passed as a parameter or set fluently via `->as('alias')` after the join call. Alias is required — omitting it throws `JoinException` at query build time.

_public_ **on(**_string_ `$leftKey`**,** _Operator_ `$operator`**,** _string_ `$rightKey`**):** `Query`

### Groupable

`FQL\Traits\Groupable`

_public_ **blockGroupable():** `void`

_public_ **isGroupableEmpty():** `bool`

_public_ **groupBy(**_string_ `...$fields`**):** `self`

Accepts plain field names or SQL expression strings — each argument is parsed via `Sql\Provider::parseExpression()` and stored as an `ExpressionNode`. Plain field names produce a `ColumnReferenceNode`; function calls or arithmetic produce the corresponding compound node.

```php
$query->groupBy('category', 'year(date)');
```

### Sortable

`FQL\Traits\Sortable`

_public_ **blockSortable():** `void`

_public_ **isSortableEmpty():** `bool`

_public_ **sortBy(**_string_ `$field`**,** _?Sort_ `$type = null`**):** `Query`

_public_ **orderBy(**_string_ `$field`**,** _?Sort_ `$type = null`**):** `Query`

Accepts plain field names or SQL expression strings — parsed via `Sql\Provider::parseExpression()`. Each entry in `$orderings` stores an `ExpressionNode` plus direction.

```php
$query->orderBy('length(name)', Sort::DESC);
$query->orderBy('price * qty');
```

_public_ **asc():** `Query`

_public_ **desc():** `Query`

_public_ **clearOrderings():** `Query`

### Limit

`FQL\Traits\Limit`

_public_ **blockLimitable():** `void`

_public_ **isLimitableEmpty():** `bool`

_public_ **limit(**_int_ `$limit`**,** _?int_ `$offset = null`**):** `Query`

_public_ **offset(**_int_ `$offset`**):** `Query`

_public_ **page(**_int_ `$page`**,** _int_ `$perPage = PER_PAGE_DEFAULT`**):** `Query`

### Unionable

`FQL\Traits\Unionable`

_public_ **blockUnionable():** `void`

_public_ **isUnionableEmpty():** `bool`

_public_ **union(**_Interface\Query_ `$query`**):** `Interface\Query`

_public_ **unionAll(**_Interface\Query_ `$query`**):** `Interface\Query`

### Explain

`FQL\Traits\Explain`

_public_ **blockExplain():** `void`

_public_ **isExplainEmpty():** `bool`

_public_ **explain():** `Interface\Query`

_public_ **explainAnalyze():** `Interface\Query`

### Describable

`FQL\Traits\Describable`

_public_ **isDescribeMode():** `bool`

_public_ **isDescribeEmpty():** `bool`

### Helpers

#### EnhancedNestedArrayAccessor

`FQL\Traits\Helpers\EnhancedNestedArrayAccessor`

_public_ **accessNestedValue(**_array_ `$data`**,** _string_ `$field`**,** _bool_ `$throwOnMissing = true`**):** `mixed`

_public_ **removeNestedValue(**_array_ `&$data`**,** _string_ `$field`**):** `void`

_public_ **isAssoc(**_array_ `$array`**):** `bool`

#### StringOperations

`FQL\Traits\Helpers\StringOperations`

_public_ **camelCaseToUpperSnakeCase(**_string_ `$input`**):** `string`

_public_ **isQuoted(**_string_ `$input`**):** `bool`

_public_ **isBacktick(**_string_ `$input`**):** `bool`

_public_ **translateToBacktickField(**_string_ `$field`**):** `string`

_public_ **removeQuotes(**_string_ `$input`**):** `string`

_public_ **extractPlainText(**_string_ `$input`**):** `string`

---

## Utils

**namespace:** `FQL\Utils`

### InMemoryHashmap (util)

`FQL\Utils\InMemoryHashmap` _implements_ `Interface\JoinHashmap`

Default in-memory hash map for JOIN operations.

_public_ **set(**_string|int_ `$key`**,** _array_ `$row`**):** `void`

_public_ **get(**_string|int_ `$key`**):** `array`

_public_ **getAll():** `array`

_public_ **has(**_string|int_ `$key`**):** `bool`

_public_ **getStructure():** `array`

_public_ **clear():** `void`

### FileQueryPath Validator

`FQL\Utils\FileQueryPathValidator`

_public static_ **validate(**_FileQuery_ `$fileQuery`**,** _string_ `$basePath`**,** _bool_ `$mustExist = true`**):** `FileQuery`

Validates file paths against base path. Prevents directory traversal. Throws `PathNotFoundException` for a missing file (with `$mustExist`), `PathOutsideBaseException` for a file outside the base (also for a missing file that would lie outside), and `InvalidFormatException` when the base path does not exist.

---

## Next steps

- [Opening files](opening-files.md)
- [Fluent API](fluent-api.md)
- [File Query Language](file-query-language.md)
- [Fetching data](fetching-data.md)
- [Query Life Cycle](query-life-cycle.md)
- [FiQueLa CLI](fiquela-cli.md)
- [Query Inspection and Benchmarking](query-inspection-and-benchmarking.md)
- API Reference

or go back to [README.md](../README.md).
