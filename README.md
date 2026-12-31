# eugene-erg/assert-open-api

Rules of [eugene-erg/assert](https://github.com/EugeneErg/Assert) and OpenAPI schemas of [eugene-erg/open-api](https://github.com/EugeneErg/open-api), one from the other: write the validation and get the documentation, or take the documentation and get the validation.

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
    Assert::key('age')->optional()->isInt()->greaterThanOrEqual(18),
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
| `isString`, `isInt`, `isFloat`, `isBool`, `isNull`, `isArray`, `isList`, `type('int\|null')` | `type`; an array is an array or an object, decided by `each` or by its keys, and a list is an array |
| `lessThan`, `greaterThanOrEqual`, `between` | `minimum`, `exclusiveMaximum`... |
| the same on `length()` / `count()` | `minLength`, `maxItems`, `minProperties`... |
| `notEmpty` | `minLength: 1`, `minItems: 1`, `minProperties: 1` |
| `equal` (strict), `in` (strict) | `const`, `enum` |
| `regex('/.../uD')`, `startsWith('a')`, `endsWith`, `contains`, `digits`, `alpha`, `alphanumeric` (ASCII), `slug`, `hexColor`, `ulid`, `semver` | `pattern`; a second one goes into `allOf` |
| `email`, `uuid`, `url`, `uri`, `uriReference`, `hostname`, `ip(4)`, `ip(6)`, `date`, `dateTime`, `time`, `duration`, `jsonPointer`, `base64`, `dateFormat('Y-m-d')` | `format`: `email`, `uuid`, `uri`, `uri-reference`, `hostname`, `ipv4`, `ipv6`, `date`, `date-time`, `time`, `duration`, `json-pointer`, `byte` |
| `ip()` | `anyOf` of `ipv4` and `ipv6` |
| `multipleOf(2)` | `multipleOf` |
| `unique` | `uniqueItems` |
| `positive`, `negative` | `exclusiveMinimum: 0`, `exclusiveMaximum: 0` |
| `keys`, `key(...)`, `exists` | `properties`, `required`, `additionalProperties` |
| `optional()`, `nullable()`, `Assert::optional()` | not required; nullable |
| `each`, `some` | `items`, `contains` |
| `eachKey` | `propertyNames`; with it `each` is `additionalProperties`: a map |
| `any`, `not`, `when` | `anyOf`, `not`, `if` / `then` / `else` |

A key is required when its rule fails on a missing key: `isString` makes it required, `type('string|null')` does not.

A pattern of PCRE is written as one of ECMA-262, the language of `pattern` in JSON Schema, by
[eugene-erg/regular-expression](https://github.com/EugeneErg/RegularExpression): the same strings match on both sides.
Flags go into the pattern (`i` writes out both cases, `x` drops spaces and comments), `$` without `D` keeps
matching before a final newline as PHP does (`(?=\n?$)`: add `D` if you did not mean it), and under `u` `\d` and `\w`
are of every alphabet, as in PHP. What ECMA-262 cannot say — recursion, conditions, `\G`, a pattern without `u` that
reads bytes — leaves the rule out, with the constructs and where they are.

Asked for — `new SchemaExporter(examples: true)`, `new DocumentBuilder(..., examples: true)` — a string of a single
pattern gets an example: the simplest string the pattern matches (`[A-Z]{3}-\d{4}` → `AAA-0000`), the same in every
run. Not when anything else of the string could reject it: a format, a second pattern, a length the example breaks.
Off by default: an example in a published document is read as a promise of the API, and the author makes it.

A key of JSON is a string, and PHP makes a key of digits (`"7"`) an integer. So an integer key is `{"pattern": "^(?:0|-?[1-9][0-9]*)$"}`, and a string key leaves such keys out with `not`; a schema read back gives the same rule.

## What stays out

### Classes of attributes

A class checked by its attributes (`Assert::attributes(Order::class)`) becomes a component: the export lists the schemas of every class it meets in `$export->components`, by short name, and the schema refers to them by `$ref`. A class that holds itself (a tree) is a `$ref` to itself.

```php
$export = (new SchemaExporter())->export(Assert::attributes(Order::class));

new Openapi(
    info: new Info('Shop', '1'),
    components: new Components(schemas: new Schemas(...$export->components)), // Order, Line
);
```

- A property with a default is not `required`: a request may leave it out.
- An enum is the values of its cases; `?Line` is `nullable` around the `$ref`.
- `#[NotBlank]` is `pattern: \S`.

JSON Schema has no word for some rules: a callback, a class, a loose comparison, a comparison of two fields, a pattern ECMA-262 has no equivalent for, letters of every alphabet (`alpha(unicode: true)`), check digits (`iban`, `luhn`, `isbn`), lists of codes (`countryCode`...), `json`, `timezone`, `lowercase`, `blank`. Such a rule is left out of the schema and listed in `$export->unexpressed` with its path and the reason:

```php
foreach ($export->unexpressed as $item) {
    echo "$item->path: $item->rule, $item->reason\n";
    // items.*.qty: lessThan, a comparison with another value of the data
}
```

A rule the schema does say can still be worth a second look: a pattern whose `$` lets a final newline in, or that
may backtrack without end (ReDoS). It is in the schema, and listed in `$export->notes` (path, rule, message), found by
the linter of eugene-erg/regular-expression.

The schema is then looser than the rule. A rule left out of `not` or of the condition of `when` would turn that around, so the whole `not` or `when` is left out instead.

## From a schema to a rule

```php
use EugeneErg\AssertOpenApi\SchemaImporter;
use EugeneErg\OpenApi\Reader;

$openapi = Reader::readAll(['openapi.json' => file_get_contents('openapi.json')])['openapi.json'];
$import = (new SchemaImporter())->import($openapi->components->schemas->items['User']);

$import->rule->violations($data);  // the data checked against the schema
$import->unexpressed;              // what of the schema the rule could not say
```

Data are checked as `json_decode($json, true)` gives them, or as objects. A key that is not required is checked only when present; with `additionalProperties: false` other keys are reported. A keyword without a declared type checks only values of its type, as JSON Schema says: `{"minLength": 2}` lets `5` through.

`propertyNames` is `eachKey` and `additionalProperties` with a schema, of an object without `properties`, is `each`: a map. A key of digits is an integer in PHP: the rules of strings in `propertyNames` skip it, and that is listed too, unless the schema leaves such keys out.

A `pattern` of ECMA-262 becomes one of PCRE read under the flag `u`, as validators read JSON Schema (`\d` is `[0-9]`, as in JavaScript); one ECMA-262 refuses or PCRE has no equivalent for is listed in `$import->unexpressed`. Assert has no rule for some keywords: `prefixItems`, `patternProperties`, `additionalProperties` with a schema beside `properties`, `dependentRequired`, the formats `uri-template`, `iri`, `regex`, `int64` and the like... They are listed in `$import->unexpressed`, and the rule is then looser than the schema. `oneOf` is checked as `anyOf` and listed too. A schema that contains itself is checked down to the first repeat.

## The rule as code

`RulePrinter` writes a rule as the calls of Assert that build it, ready to put into your code and edit:

```php
use EugeneErg\AssertOpenApi\RulePrinter;

echo (new RulePrinter())->print($import->rule);
```

```php
Assert::that(Assert::value())
    ->type('array|object')
    ->rule(
        Assert::all(
            Assert::keys(Assert::value(), ['name'], ['tags']),
            Assert::key('name')->optional()->isString()->length()->between(1, 50),
            Assert::key('tags')
                ->optional()
                ->isArray()
                ->each(Assert::that(Assert::value())->isString()->email()),
        ),
    )
```

The code uses `Assert` by its short name: put `use EugeneErg\Assert\Assert;` above it. Any rule built with the facade prints, not only imported ones; a callback or a rule class of your own has no code, and printing it throws a `LogicException`.

## A class of rules for a whole document

`ClassPrinter` writes the rules of all schemas of a document as one class, a static method per schema; what a rule could not say is listed in the comment of its method. Call it from whatever runs your scripts, a Composer script or a console command:

```php
use EugeneErg\AssertOpenApi\ClassPrinter;
use EugeneErg\OpenApi\Reader;

$openapi = Reader::readAll(['openapi.json' => file_get_contents('openapi.json')])['openapi.json'];
file_put_contents(
    'src/Validation/Schemas.php',
    (new ClassPrinter())->print($openapi->components->schemas->items, 'App\Validation\Schemas'),
);
```

```php
final class Schemas
{
    /**
     * The schema User.
     *
     * Not checked:
     * - age, format: Assert has no rule for the format decimal
     */
    public static function user(): Rule
    {
        return Assert::that(Assert::value())
            ->type('array|object')
            ->rule(...);
    }
}

Schemas::user()->violations($request->toArray());
```

## Classes with attributes for a whole document

`DtoPrinter` writes each object schema as a class and each enum of strings as an enum, with the attributes of eugene-erg/assert that check them; an object inside a property becomes a class of its own (`Order` + `address` is `OrderAddress`). Keys become camelCase properties: when all keys share one case the class gets `#[A\Keys(A\KeyCase::Snake)]` (or `Kebab`, `Pascal`), otherwise a property whose key differs gets `#[A\From('key')]`; `additionalProperties: false` is `extra: false` of the same attribute; a key with no letter first gets the prefix `value` (`2fa` is `$value2fa`). What an attribute cannot say is listed in the comment of the class.

```php
use EugeneErg\AssertOpenApi\DtoPrinter;

foreach ((new DtoPrinter())->print($openapi->components->schemas->items, 'App\Dto') as $class => $code) {
    file_put_contents("src/Dto/{$class}.php", $code);
}
```

```php
final readonly class Order
{
    /**
     * @param array<Line> $lines
     */
    public function __construct(
        #[A\Uuid]
        public string $id,
        #[A\Count(min: 1)]
        #[A\Each(Line::class)]
        public array $lines,
        public Status $status,
        #[A\Email]
        public ?string $email = null,
        #[A\GreaterThanOrEqual(1)]
        #[A\LessThanOrEqual(5)]
        public int $priority = 3,
    ) {}
}

Assert::attributes(Order::class)->violations($request->toArray());
```

A key that may be missing is `null` when it is, unless the schema gives a default. `allOf` of one schema is that schema, and `anyOf` of a schema and `null` is that schema or `null`; other compositions are listed as not checked. A class written again overwrites the one before: keep what you add to it elsewhere.

## The classes of a whole document

An export builds the schemas of one rule; a document needs the classes of all its operations, each built once, so
that every use of a class is the same schema object and the document refers to it by `$ref`. `SchemaRegistry` builds
them together, with the classes they hold:

```php
use EugeneErg\AssertOpenApi\SchemaRegistry;

$registry = new SchemaRegistry([CreateOrder::class, OrderView::class]);

$registry->schemaOf(OrderView::class);  // the same object every time
new Components(schemas: new Schemas(...$registry->components));  // CreateOrder, OrderView, Line...
```

A schema is named by `#[SchemaName('LegacyOrder')]` on its class, else by the namer the registry is given, else by
the short name of the class. Two classes of one name are an error that names both: a suffix would change as classes
come and go, and break the clients generated from the document.

```php
$registry = new SchemaRegistry($classes, static fn (string $class): string => str_replace(
    '\\', '.', substr($class, strlen('App\\Http\\Dto\\')),
));  // App\Http\Dto\Shop\Order is Shop.Order
```

## Routes of a framework

An adapter of a framework (eugene-erg/assert-symfony, eugene-erg/assert-laravel) describes each of its routes as
a `Http\RouteDescription` — what the document needs of the route, and nothing of the router:

```php
use EugeneErg\AssertOpenApi\Http\{Access, ErrorFormat, Requirement, ResponseDescription, RouteDescription};

new RouteDescription(
    path: '/orders/{id}',            // a template of OpenAPI: no requirements, no optional segments
    methods: ['put'],                // in small letters; a route of any method has no description
    name: 'order_update',            // for the operationId; the routes made of one route share it
    request: UpdateOrder::class,     // the class with #[FromRequest] the controller takes
    consumes: ['application/json'],  // the media types the adapter reads a body in
    requirements: ['id' => '{^(?:\d+)$}sDu'],  // the pattern the router matches a variable with, whole
    responses: [new ResponseDescription(200, OrderView::class, 'application/json'), new ResponseDescription(204)],
    access: new Access([new Requirement('bearer', ['ROLE_ADMIN'])]),  // null for a route open to anyone
    errors: ErrorFormat::Problem,    // or ErrorFormat::Laravel, the native body of its validation errors
    tags: ['Orders'],
);
```

What the route has of its action rather than of the router, `Http\ActionDescription` reads for the adapter: the
request, the media types it comes in (`multipart/form-data` for a class with a file, and for no other), the
responses — the declared ones and a `Problem` for each failure in `@throws` — the tag and the PHPDoc.

```php
$action = ActionDescription::of(
    $method,                       // ReflectionFunctionAbstract: a method of a controller, or a closure
    [Response::class],             // the replies of the framework, which are not data
    $reader->consumes(),
    $writer->produces(),
);

if ($action !== null) {            // null: it declares no answer, and its route is not of this library
    $routes = $action->routes(
        ['/blog/{page}', '/blog'], // a RouteDescription for each path
        ['get', 'head'],           // HEAD beside GET is left out
        'blog',
        ['page' => '{^(?:\d+)$}sDu'],  // each path takes the patterns of its own variables
        $access,                   // read once the action is known to be ours
        ErrorFormat::Problem,
        remarks: [],               // paragraphs to add to the description
    );
}
```

`Http\Described` is what an adapter returns: the routes, and a warning for each it could not describe.

The bridge turns the descriptions into the operations of a document. A description checks what it is given and
refuses a template of the router, a method it does not know (`query` is of OpenAPI 3.2), a request class without
`#[FromRequest]`, a field of the path the template has no variable for, a body with no media type to come in, and
the same response twice. Responses of one status with bodies of different classes — a union of replies — are one
response whose body is any of them (`anyOf`).

### The document of the routes

`Http\DocumentBuilder` makes the document of the descriptions:

```php
use EugeneErg\AssertOpenApi\Http\DocumentBuilder;
use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Components\SecuritySchemes\BearerHttpSecurityScheme;

$document = (new DocumentBuilder(
    new Info('Shop', '1'),
    ['bearer' => new BearerHttpSecurityScheme()],  // the schemes the routes require, by name
    Version::V310,                                  // the default
    servers: new Servers(new Server('https://shop.example.com/api')),
    examples: false,                                // true: an example of each pattern of a string
))->build($routes);

(new Builder(...['openapi.json' => $document->openapi]))->save($directory);
$document->unexpressed;  // the rules of the classes the schemas could not say
$document->notes;        // the rules said that are worth a second look: ReDoS, a $ that lets a newline in
```

- **Parameters** are the fields of the request class with `#[Path]`, `#[Query]`, `#[Header]` or `#[Cookie]`, with
  their names, styles and `explode` as the attributes say; `Accept`, `Content-Type` and `Authorization` are left
  to the content and the security, as the specification asks. A variable of the path the request class does not
  describe — a route without one, a model bound by the framework — is a required string, of the pattern the route
  requires (`^(?:\d+)$`). A variable the class does describe keeps its schema, and the pattern the route requires
  stands beside it in `allOf`, as a part without a type: the router answers 404 to anything else. The **body** is the other fields, in each media type the
  route consumes; a field with `#[Body]` is the whole body. A request class all of whose fields are the body is a
  schema of its own and the body refers to it; any other request class is no schema at all — its body is the
  schema of its fields of the body alone, and `id` and `page` stay parameters.
- **Responses** are the declared ones, a status with bodies of several classes being `anyOf` them — not `oneOf`: two classes may share their fields, and a
  body of both would then be valid by neither. A route that
  declares none has a `default` response that says so. Besides them, from `components.responses`: `400`
  (`BadRequest`) for a route with a body, `422` (`ValidationFailed`, the `Problem` of assert-http with its
  `errors`, or `LaravelValidationFailed` for `ErrorFormat::Laravel`, whose 400 is `LaravelBadRequest`, `{message}`) for a route with a request, `401`
  (`Unauthorized`) for a route with access and `403` (`Forbidden`) where it can refuse. The bodies of 401 and 403
  are written by the framework, so they have none here.
- **Files** — `SplFileInfo` (the uploaded files of Symfony and Laravel) and PSR-7's `UploadedFileInterface` — are
  strings of bytes: `format: binary` before 3.1, `contentMediaType: application/octet-stream` from it. A class of
  `#[OmitNulls]` (the `Problem` of assert-http) has no null in its schema: such a field is left out, not null.
- **Security** is the alternatives of the access; an open route of a document that has schemes says
  `security: []`, or it would not differ from one whose security is not told. A role is written for a scheme of OAuth 2 or OpenID Connect as a
  scope, for another scheme from OpenAPI 3.1 on; before 3.1 the 403 alone says it.
- **A field is described by its PHPDoc**: the text over the property, else of its `@var`, else of its `@param` over
  the constructor. `/** Of whole kilograms. */ public int $weight` is `"description": "Of whole kilograms."` of the
  field, of the parameter for a field of the path, the query, the headers or the cookies, and of the body for a field
  of `#[Body]`. The PHPDoc of the class stays out: it speaks to those who work on the class. What a reader of the API
  should not see belongs in a comment `//`, not in the PHPDoc of a field.
- **The default of a field** of the class is its `default`: `public int $page = 1` is `"default": 1`, a case of an enum
  its value, a list or a map what is in it. `null` is not written, as `nullable` says it already, nor an object, nor a
  value the type or the `#[In]` of the field refuses.
- **A response is written as `Output` writes it**: a field of `#[Header]` of its class is a header of the response,
  required unless the field may be null, one of `#[Cookie]` is named in `Set-Cookie`, one of `#[Body]` is the whole
  body, and the rest are the body, which a class of headers alone has not:

  ```php
  final readonly class OrderCreated
  {
      public function __construct(
          public int $id,
          /** Where the order is. */
          #[Header('Location')] public string $location,
      ) {}
  }
  ```
- **summary** and **description** are the route's, which an adapter takes from the PHPDoc of the action: its first
  line and the rest.
- **The operationId** is the name of the route; when one name makes several operations, the method is added to
  it, and a number when that is not enough (`twice.get.1`, `twice.get.2`).

`Http\Docblock::of($action)` gives the summary and the description of an operation from the PHPDoc of its action: the first paragraph and the paragraphs after it, up to the first tag; the adapters put them in `RouteDescription`.

The commands of the adapters keep the document in a file of the repository: `Http\DocumentFile` writes it, JSON or YAML by its name, and tells whether it is current, for a CI that refuses a document left behind the code; `Http\SecuritySchemes::of()` makes the security schemes of a configuration (`['bearer' => ['type' => 'bearer', 'format' => 'JWT']]`, also `basic`, `apiKey` with `name` and `in`, `openIdConnect` with `url`; another kind as an object).

`$document->classes` tells the class of each schema of `components.schemas`, by its name.

### Into an older document

A project that moves to the routes bit by bit keeps the operations not yet moved in its old document:
`Http\DocumentMerger` lays the routes into it.

```php
use EugeneErg\AssertOpenApi\Http\DocumentMerger;
use EugeneErg\AssertOpenApi\Http\MergeException;
use EugeneErg\OpenApi\Serialization\JsonDecoder;

$merged = (new DocumentMerger())->merge($document, file_get_contents('legacy.json'), new JsonDecoder());

(new DocumentFile('openapi.json'))->write($merged);  // or ->encode(new JsonEncoder())
$merged->replaced;  // ['GET /orders/{order}', 'components.schemas.OrderView']: what of the base is gone
$merged->warnings;  // what the merge had to decide
```

For a command that has the path of the base, `Http\BaseDocument` is the same over a file: JSON or, by its name,
YAML, read by ext-yaml or else by symfony/yaml. It refuses the document that is being written as its own base.

```php
$merged = (new BaseDocument('legacy.yaml'))->merge($document, 'openapi.yaml');
```

- **An operation of the routes replaces the base's** of the same method and path, the names of the variables
  aside: `/orders/{id}` of the routes is `/orders/{order}` of the base, and stands there, its variable named as
  the base names it, while the other methods of the base stay (a warning says so). What the path of the base says
  of all its operations — its `parameters`, its `servers` — and the global `security` of the base go down into
  each operation the base keeps, as they belong to the base alone.
- **A component of the base stays as long as what the base keeps needs it**: by `$ref`, a security
  requirement, `discriminator.mapping` and `defaultMapping`, links, callbacks and webhooks, and what that needs in
  turn. One no operation named before stays too. One only the replaced operations needed goes.
- **A component of both** stays once when they are the same; otherwise the merge stops and names the operations
  of the base that hold it and the class of the routes, so that the class is named otherwise with
  `#[SchemaName]`, or those operations move too.
- `openapi` and `info` are the routes'; the servers are theirs and then the base's, the tags the base's and then
  the routes' it lacks. Everything else of the base stays as it was.
- **It refuses** a base of another version of OpenAPI, or of a dialect of JSON Schema of its own, an `operationId`
  of the routes the base keeps, and a result that is no document; `MergeException::$place` tells where.

## Development

```bash
composer check   # php-cs-fixer, PHPStan (level max + strict rules), PHPUnit, Infection (100% MSI)
```

## License

[MIT](LICENSE)
