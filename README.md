# eugene-erg/assert-open-api

Rules of [eugene-erg/assert](https://github.com/EugeneErg/Assert) as OpenAPI schemas of [eugene-erg/open-api](https://github.com/EugeneErg/open-api): write the validation once, and the documentation follows from it.

```bash
composer require eugene-erg/assert-open-api
```

```php
use EugeneErg\Assert\Assert;
use EugeneErg\AssertOpenApi\SchemaExporter;

$rule = Assert::all(
    Assert::keys(Assert::value(), ['name', 'email'], ['age', 'tags', 'role']),
    Assert::key('name')->isString()->length()->between(1, 50),
    Assert::key('email')->email(),
    Assert::key('age')->optional()->isInteger()->greaterThanOrEqual(18),
    Assert::key('tags')->optional()->each(Assert::isString(Assert::value())),
    Assert::key('role')->nullable()->in(['admin', 'user']),
);

$export = (new SchemaExporter())->export($rule);

$export->schema;       // an EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema
$export->unexpressed;  // what of the rule the schema could not say
```

The schema, put into a document of eugene-erg/open-api, comes out as OpenAPI 3.0 or 3.1:

```json
{
  "type": "object",
  "properties": {
    "name": {"type": "string", "minLength": 1, "maxLength": 50},
    "email": {"type": "string", "format": "email"},
    "age": {"type": "integer", "minimum": 18},
    "tags": {"type": "array", "items": {"type": "string"}},
    "role": {"type": ["string", "null"], "enum": ["admin", "user", null]}
  },
  "required": ["name", "email"],
  "additionalProperties": false
}
```

## What becomes what

| Assert | Schema |
| --- | --- |
| `isString`, `isInteger`, `isFloat`, `isBool`, `isNull`, `isArray`, `type('int\|null')` | `type`; an array is an array or an object, decided by `each` or by its keys |
| `lessThan`, `greaterThanOrEqual`, `between` | `minimum`, `exclusiveMaximum`... |
| the same on `length()` / `count()` | `minLength`, `maxItems`, `minProperties`... |
| `notEmpty` | `minLength: 1`, `minItems: 1`, `minProperties: 1` |
| `equal` (strict), `in` (strict) | `const`, `enum` |
| `matchesRegularExpression('/.../u')` | `pattern` |
| `email`, `uuid`, `url`, `dateFormat('Y-m-d')` | `format`: `email`, `uuid`, `uri`, `date`, `date-time`, `time` |
| `keys`, `key(...)`, `exists` | `properties`, `required`, `additionalProperties` |
| `optional()`, `nullable()`, `Assert::optional()` | not required; nullable |
| `each`, `some` | `items`, `contains` |
| `any`, `not`, `when` | `anyOf`, `not`, `if` / `then` / `else` |

A key is required when its rule fails on a missing key: `isString` makes it required, `type('string|null')` does not.

## What stays out

JSON Schema has no word for some rules: a callback, a class, a loose comparison, a comparison of two fields, a pattern with flags other than `u` and `D`. Such a rule is left out of the schema and listed in `$export->unexpressed` with its path and the reason:

```php
foreach ($export->unexpressed as $item) {
    echo "$item->path: $item->rule, $item->reason\n";
    // items.*.qty: lessThan, a comparison with another value of the data
}
```

The schema is then looser than the rule. A rule left out of `not` or of the condition of `when` would turn that around, so the whole `not` or `when` is left out instead.

## Development

```bash
composer check   # php-cs-fixer, PHPStan (level max + strict rules), PHPUnit, Infection (100% MSI)
```
