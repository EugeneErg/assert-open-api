<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\PcrePattern;
use EugeneErg\Assert\Assert;
use EugeneErg\AssertOpenApi\DtoPrinter;
use EugeneErg\AssertOpenApi\Tests\Generated\Category;
use EugeneErg\AssertOpenApi\Tests\Generated\Order;
use EugeneErg\OpenApi\Reader;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use EugeneErg\Assert\Violation;

/**
 * Schemas become classes with attributes, and the classes check what the schemas describe.
 *
 * @internal
 */
#[CoversClass(DtoPrinter::class)]
#[CoversClass(PcrePattern::class)]
final class DtoPrinterTest extends TestCase
{
    private const string NAMESPACE = 'EugeneErg\AssertOpenApi\Tests\Generated';

    /**
     * The classes in tests/Generated are what the printer writes for the shop.
     */
    public function testTheShop(): void
    {
        $classes = $this->print((string) file_get_contents(__DIR__ . '/Fixtures/dto/shop.json'), self::NAMESPACE);

        self::assertSame(['Order', 'Line', 'Status', 'Category', 'OrderAddress', 'OrderKind'], array_keys($classes));

        foreach ($classes as $name => $code) {
            self::assertStringEqualsFile(__DIR__ . "/Generated/{$name}.php", $code);
        }
    }

    public function testTheClassesCheckAnOrder(): void
    {
        $rule = Assert::attributes(Order::class);

        self::assertSame([], $this->messages($rule->violations([
            'id' => '6f1c2a8e-1b2c-4d5e-8f90-123456789abc',
            'lines' => [['sku' => 'A-1', 'qty' => 2]],
            'status' => 'in-progress',
            'tags' => ['a', 'b'],
            'address' => ['city' => 'Moscow'],
            'score' => 1.5,
        ])));
        self::assertSame([
            'id must be a UUID',
            'count of lines must be greater than or equal to 1',
            'status must be one of ["new", "in-progress", "paid"]',
            'email must be an email address',
            'tags must contain no duplicates',
            'gift.sku must match "/^[A-Z0-9\-]+$/Du"',
            'gift.qty must exist',
            'address.city must exist',
            'address.zip must match "/^[0-9]{5}$/Du"',
            'priority must be less than or equal to 5',
            'x-ray must be of type string, int given',
            'kind must be one of ["a", "b"]',
            'score must be a multiple of 0.5',
        ], $this->messages($rule->violations([
            'id' => 'x',
            'lines' => [],
            'status' => 'old',
            'email' => 'no',
            'tags' => ['a', 'a'],
            'gift' => ['sku' => 'a'],
            'address' => ['zip' => '1'],
            'priority' => 9,
            'kind' => 'c',
            'score' => 0.3,
            'x-ray' => 5,
        ])));
    }

    public function testACategoryInsideItself(): void
    {
        self::assertSame(['children[0].children[0].name must exist'], $this->messages(
            Assert::attributes(Category::class)->violations(['name' => 'a', 'children' => [['name' => 'b', 'children' => [[]]]]]),
        ));
    }

    #[DataProvider('provideAPropertyCases')]
    public function testAProperty(string $schema, bool $required, string $property): void
    {
        $code = $this->print(\sprintf(
            '{"T":{"type":"object","properties":{"v":%s}%s}}',
            $schema,
            $required ? ',"required":["v"]' : '',
        ))['T'] ?? '';

        self::assertSame(1, preg_match('/__construct\(\n        (.*?),\n    \) \{\}/s', $code, $match), $code);
        self::assertSame($property, $match[1]);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function provideAPropertyCases(): iterable
    {
        yield 'a string' => ['{"type":"string"}', true, 'public string $v'];

        yield 'a key that may be missing' => ['{"type":"string"}', false, 'public ?string $v = null'];

        yield 'a default' => ['{"type":"string","default":"a"}', false, "public string \$v = 'a'"];

        yield 'a default of a key required' => ['{"type":"integer","default":1}', true, 'public int $v = 1'];

        yield 'null' => ['{"type":["string","null"]}', true, 'public ?string $v'];

        yield 'only null' => ['{"type":"null"}', true, 'public mixed $v'];

        yield 'a boolean' => ['{"type":"boolean"}', true, 'public bool $v'];

        yield 'true only' => ['{"type":"boolean","enum":[true]}', true, "#[A\\Equal(true)]\n        public bool \$v"];

        yield 'numbers of a list' => ['{"type":"integer","enum":[1,2]}', true, "#[A\\In([1, 2])]\n        public int \$v"];

        yield 'strings no case can name' => ['{"type":"string","enum":["a","A"]}', true, "#[A\\In(['a', 'A'])]\n        public string \$v"];

        yield 'a class for a case' => ['{"type":"string","enum":["class"]}', true, "#[A\\In(['class'])]\n        public string \$v"];

        yield 'a value of no letters' => ['{"type":"string","enum":["-"]}', true, "#[A\\In(['-'])]\n        public string \$v"];

        yield 'numbers of a list, not whole' => ['{"type":"number","enum":[0.5]}', true, "#[A\\In([0.5])]\n        public float \$v"];

        yield 'anything of a list' => ['{"enum":[1,"a"]}', true, "#[A\\In([1, 'a'])]\n        public mixed \$v"];

        yield 'arrays of a list' => ['{"enum":[[1,2],{"a":{"b":null}}]}', true, "#[A\\In([[1, 2], ['a' => ['b' => null]]])]\n        public mixed \$v"];

        yield 'a default of keys' => ['{"default":{"a":1}}', true, "public mixed \$v = ['a' => 1]"];

        yield 'anything' => ['{}', true, 'public mixed $v'];

        yield 'anything, null' => ['{"nullable":true}', true, 'public mixed $v'];

        yield 'a length' => ['{"type":"string","minLength":1,"maxLength":5}', true, "#[A\\Length(1, 5)]\n        public string \$v"];

        yield 'a length at most' => ['{"type":"string","maxLength":5}', true, "#[A\\Length(max: 5)]\n        public string \$v"];

        yield 'a pattern of slashes' => ['{"type":"string","pattern":"a~b/c"}', true, "#[A\\Regex('/a~b\\/c/Du')]\n        public string \$v"];

        // a backslash doubled only where it has to be: before a quote, a backslash or the end
        yield 'a pattern of a quote' => ['{"type":"string","pattern":"it\'s"}', true, "#[A\\Regex('/it\\'s/Du')]\n        public string \$v"];

        yield 'a pattern of a backslash' => ['{"type":"string","pattern":"a\\\\\\\b"}', true, "#[A\\Regex('/a\\\\\\b/Du')]\n        public string \$v"];

        // \~ is no escape under the flag u, which validators read JSON Schema with
        yield 'a pattern that is no ECMA-262' => ['{"type":"string","pattern":"a\\\~"}', true, 'public string $v'];

        yield 'a format' => ['{"type":"string","format":"idn-email"}', true, "#[A\\Email(true)]\n        public string \$v"];

        yield 'int32' => ['{"type":"integer","format":"int32"}', true, "#[A\\Between(-2_147_483_648, 2_147_483_647)]\n        public int \$v"];

        yield 'a format only said' => ['{"type":"integer","format":"int64"}', true, 'public int $v'];

        yield 'numbers excluded' => ['{"type":"number","exclusiveMinimum":0,"exclusiveMaximum":1}', true, "#[A\\GreaterThan(0)]\n        #[A\\LessThan(1)]\n        public float \$v"];

        yield 'numbers included' => ['{"type":"number","minimum":0.5,"maximum":1}', true, "#[A\\GreaterThanOrEqual(0.5)]\n        #[A\\LessThanOrEqual(1)]\n        public float \$v"];

        yield 'an array' => ['{"type":"array"}', true, 'public array $v'];

        yield 'counts' => ['{"type":"array","minItems":2}', true, "#[A\\Count(min: 2)]\n        public array \$v"];

        yield 'anything inside' => ['{"type":"array","items":{}}', true, 'public array $v'];

        yield 'numbers or null inside' => ['{"type":"array","items":{"type":["number","null"],"minimum":0}}', true, "#[A\\Each(new A\\Type('int|float|null'), new A\\GreaterThanOrEqual(0))]\n        public array \$v"];

        yield 'arrays inside' => ['{"type":"array","items":{"type":"array","items":{"type":"string"},"uniqueItems":true}}', true, "#[A\\Each(new A\\Type('array'), new A\\Unique(), new A\\Each(new A\\Type('string')))]\n        public array \$v"];

        yield 'a description' => ['{"type":"string","title":"A title.","description":"One.\nTwo */"}', true, "/**\n         * One.\n         * Two * /\n         */\n        public string \$v"];

        yield 'allOf of one' => ['{"allOf":[{"type":"string"}]}', true, 'public string $v'];

        yield 'allOf of one or null' => ['{"allOf":[{"type":["string","null"]}]}', true, 'public ?string $v'];

        yield 'anyOf of null first' => ['{"anyOf":[{"type":"null"},{"type":"string"}]}', true, 'public ?string $v'];

        yield 'allOf of null' => ['{"allOf":[{"type":"string"},{"type":"null"}]}', true, 'public mixed $v'];

        yield 'anyOf of null' => ['{"anyOf":[{"type":"string"},{"type":"null"}]}', true, 'public ?string $v'];

        yield 'oneOf' => ['{"oneOf":[{"type":"string"},{"type":"integer"}]}', true, 'public mixed $v'];
    }

    /**
     * @param list<string> $notes
     */
    #[DataProvider('provideNotCheckedCases')]
    public function testNotChecked(string $keywords, array $notes): void
    {
        $code = $this->print(\sprintf('{"T":{"type":"object",%s}}', $keywords))['T'] ?? '';

        self::assertStringContainsString(
            "/**\n * Not checked:\n" . implode('', array_map(static fn(string $note): string => " * - {$note}\n", $notes)) . " */\nfinal readonly class T\n",
            $code,
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideNotCheckedCases(): iterable
    {
        yield 'keys' => ['"additionalProperties":{"type":"string"},"minProperties":1,"maxProperties":2', [
            'additionalProperties: no attribute says it',
            'minProperties: no attribute says it',
            'maxProperties: no attribute says it',
        ]];

        yield 'other keys beside a pattern' => ['"additionalProperties":false,"patternProperties":{"^a":{}}', [
            'additionalProperties: no attribute says it',
            'patternProperties: no attribute says it',
        ]];

        yield 'more of keys' => ['"patternProperties":{"^a":{}},"propertyNames":{"maxLength":2},"dependentRequired":{"a":["b"]},"dependentSchemas":{"a":{}},"unevaluatedProperties":false', [
            'patternProperties: no attribute says it',
            'propertyNames: no attribute says it',
            'dependentRequired: no attribute says it',
            'dependentSchemas: no attribute says it',
            'unevaluatedProperties: no attribute says it',
        ]];

        yield 'compositions' => ['"allOf":[{}],"anyOf":[{}],"oneOf":[{}],"not":{},"if":{},"then":{}', [
            'allOf: no attribute says it',
            'anyOf: no attribute says it',
            'oneOf: no attribute says it',
            'not: no attribute says it',
            'if: no attribute says it',
        ]];

        yield 'arrays' => ['"properties":{"v":{"type":"array","items":{"type":"string","format":"color"},"contains":{},"prefixItems":[{}],"minContains":1,"maxContains":2,"unevaluatedItems":false}}', [
            'v.*, format: no attribute for the format color',
            'v, contains: no attribute says it',
            'v, prefixItems: no attribute says it',
            'v, minContains: no attribute says it',
            'v, maxContains: no attribute says it',
            'v, unevaluatedItems: no attribute says it',
        ]];

        yield 'a composition of a property' => ['"properties":{"v":{"type":"string","not":{"const":"a"}}}', ['v, not: no attribute says it']];

        yield 'a default of a class' => ['"properties":{"v":{"type":"object","default":{}}}', ['v, default: no class can have it']];

        yield 'allOf of two' => ['"properties":{"v":{"allOf":[{"type":"string"},{"maxLength":2}]}}', ['v, allOf: no attribute says it']];
    }

    public function testAClassOfNothing(): void
    {
        self::assertSame(
            "<?php\n\ndeclare(strict_types=1);\n\n/**\n * A title.\n */\nfinal readonly class T\n{\n}\n",
            $this->print('{"T":{"type":"object","title":"A title."}}', '')['T'] ?? null,
        );
    }

    public function testADescriptionAndNotes(): void
    {
        self::assertStringStartsWith(
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\n/**\n * One.\n *\n * Two.\n *\n * Not checked:\n * - additionalProperties: no attribute says it\n */\n",
            $this->print('{"T":{"type":"object","title":"T.","description":"One.\n\nTwo.","additionalProperties":{"type":"string"},"properties":{"v":{}}}}', 'App')['T'] ?? '',
        );
    }

    /**
     * @throws JsonException
     */
    #[DataProvider('provideKeysCases')]
    public function testKeys(string $properties, string $class): void
    {
        // every key required: no default in the way
        $required = json_encode(array_map(strval(...), array_keys((array) json_decode('{' . $properties . '}', true))), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $code = $this->print(\sprintf('{"T":{"type":"object","required":%s,"properties":{%s}}}', $required, $properties))['T'] ?? '';

        self::assertStringEndsWith("\n" . $class, $code);
        self::assertSame(str_contains($class, '#[A'), str_contains($code, 'use EugeneErg\Assert\Attributes as A;'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideKeysCases(): iterable
    {
        yield 'names as they are' => ['"id":{},"name":{}', "final readonly class T\n{\n    public function __construct(\n        public mixed \$id,\n        public mixed \$name,\n    ) {}\n}\n"];

        yield 'all in snake case' => ['"id":{},"user_name":{},"line2_total":{}', "#[A\\Keys(A\\KeyCase::Snake)]\nfinal readonly class T\n{\n    public function __construct(\n        public mixed \$id,\n        public mixed \$userName,\n        public mixed \$line2Total,\n    ) {}\n}\n"];

        yield 'all in kebab case' => ['"first-name":{}', "#[A\\Keys(A\\KeyCase::Kebab)]\nfinal readonly class T\n{\n    public function __construct(\n        public mixed \$firstName,\n    ) {}\n}\n"];

        yield 'all in pascal case' => ['"UserName":{},"Id":{}', "#[A\\Keys(A\\KeyCase::Pascal)]\nfinal readonly class T\n{\n    public function __construct(\n        public mixed \$userName,\n        public mixed \$id,\n    ) {}\n}\n"];

        yield 'cases mixed' => ['"user_name":{},"createdAt":{},"x-ray":{}', "final readonly class T\n{\n    public function __construct(\n        #[A\\From('user_name')]\n        public mixed \$userName,\n        public mixed \$createdAt,\n        #[A\\From('x-ray')]\n        public mixed \$xRay,\n    ) {}\n}\n"];

        yield 'one name of two keys' => ['"user_name":{},"userName":{}', "final readonly class T\n{\n    public function __construct(\n        #[A\\From('user_name')]\n        public mixed \$userName,\n        #[A\\From('userName')]\n        public mixed \$userName2,\n    ) {}\n}\n"];

        yield 'no letter first' => ['"2fa":{},"1":{},"--":{},"é_x":{}', "final readonly class T\n{\n    public function __construct(\n        #[A\\From('2fa')]\n        public mixed \$value2fa,\n        #[A\\From('1')]\n        public mixed \$value1,\n        #[A\\From('--')]\n        public mixed \$value,\n        #[A\\From('é_x')]\n        public mixed \$éX,\n    ) {}\n}\n"];
    }

    /**
     * @throws JsonException
     */
    public function testNoOtherKeys(): void
    {
        $print = fn(string $keywords): string => $this->print(\sprintf('{"T":{"type":"object",%s}}', $keywords))['T'] ?? '';

        self::assertStringContainsString("\n\n#[A\\Keys(extra: false)]\nfinal readonly class T\n", $print('"additionalProperties":false,"properties":{"id":{}}'));
        self::assertStringContainsString("\n\n#[A\\Keys(A\\KeyCase::Snake, extra: false)]\nfinal readonly class T\n", $print('"additionalProperties":false,"properties":{"user_id":{}}'));
        self::assertStringContainsString('use EugeneErg\Assert\Attributes as A;', $print('"additionalProperties":false'));
        self::assertStringNotContainsString('extra', $print('"additionalProperties":true,"properties":{"id":{}}'));
    }

    public function testAClassInsideNamedByTheProperty(): void
    {
        self::assertSame(['T', 'TUserInfo'], array_keys($this->print('{"T":{"type":"object","properties":{"user_info":{"type":"object"}}}}')));
    }

    public function testNames(): void
    {
        self::assertSame(
            ['UserAddress', 'Schema2fa', 'UserAddress2', 'Status', 'Values', 'Group', 'UserAddress2V', 'GroupItemsItem', 'GroupItemsItemVItem'],
            array_keys($this->print('{
                "user_address":{"type":"object"},
                "2fa":{"type":"object"},
                "User-Address":{"type":"object","properties":{"v":{"type":"object"}}},
                "status":{"type":"string","enum":["in progress","2-done"],"description":"A status."},
                "values":{"type":"string","enum":["a"]},
                "number":{"type":"integer"},
                "names":{"type":"string","enum":["a","A"]},
                "group":{"type":"object","properties":{"items":{"type":"array","items":{"type":"object","properties":{"v":{"type":"array","items":{"type":"object"}}}}}}}
            }')),
        );
    }

    public function testAnEnum(): void
    {
        self::assertSame(
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\n/**\n * A status.\n */\nenum Status: string\n{\n    case InProgress = 'in progress';\n    case Value2Done = '2-done';\n    case PaidNow = 'PAID_NOW';\n}\n",
            $this->print('{"status":{"type":"string","enum":["in progress","2-done","PAID_NOW"],"title":"Status","description":"A status."}}', 'App')['Status'] ?? null,
        );
    }

    public function testAComponentRefersToAComponent(): void
    {
        $classes = $this->print('{
            "A":{"type":"object","required":["b","c"],"properties":{"b":{"$ref":"#/components/schemas/B"},"c":{"type":"array","items":{"$ref":"#/components/schemas/C"}}}},
            "B":{"type":"string","enum":["x"]},
            "C":{"type":"object"}
        }');

        self::assertStringContainsString(
            "    /**\n     * @param array<C> \$c\n     */\n    public function __construct(\n        public B \$b,\n        #[A\\Each(C::class)]\n        public array \$c,\n    ) {}",
            $classes['A'] ?? '',
        );
    }

    public function testDefaultsOfClasses(): void
    {
        self::assertStringEndsWith(
            "\n/**\n * Not checked:\n * - t, default: no class can have it\n * - u, default: no class can have it\n */\nfinal readonly class T\n{\n    public function __construct(\n        public TT \$t,\n        public S \$s = S::InProgress,\n        public ?S \$u = null,\n    ) {}\n}\n",
            $this->print('{
                "S":{"type":"string","enum":["in progress"]},
                "T":{"type":"object","required":["s","t"],"properties":{
                    "s":{"$ref":"#/components/schemas/S","default":"in progress"},
                    "t":{"type":"object","default":{}},
                    "u":{"$ref":"#/components/schemas/S","default":"done"}
                }}
            }')['T'] ?? '',
        );
    }

    public function testTheTypesOfElements(): void
    {
        self::assertStringContainsString(
            "    /**\n     * @param array<mixed>            \$a\n     * @param array<array<int|float>> \$b\n     * @param array<mixed>            \$d\n     * @param array<mixed>            \$e\n     * @param null|array<null|bool>   \$c\n     */\n",
            $this->print('{"T":{"type":"object","required":["a","b","d","e"],"properties":{
                "a":{"type":"array"},
                "b":{"type":"array","items":{"type":"array","items":{"type":"number"}}},
                "c":{"type":"array","items":{"type":["boolean","null"]}},
                "d":{"type":"array","items":{"oneOf":[{"type":"string"},{"type":"integer"}]}},
                "e":{"type":"array","items":{"anyOf":[{"oneOf":[{"type":"string"},{"type":"integer"}]},{"type":"null"}]}}
            }}}')['T'] ?? '',
        );
    }

    #[DataProvider('provideAWrongNamespaceCases')]
    public function testAWrongNamespace(string $namespace): void
    {
        $this->expectExceptionObject(new InvalidArgumentException(\sprintf('"%s" is not a namespace.', $namespace)));

        $this->print('{}', $namespace);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWrongNamespaceCases(): iterable
    {
        yield 'a space' => ['App Dto'];

        yield 'a slash at the end' => ['App\\'];

        yield 'a digit first' => ['1App'];

        yield 'a slash first' => ['\App'];
    }

    public function testAPrinterPrintsAgain(): void
    {
        $printer = new DtoPrinter();
        $schemas = Reader::readAll(['openapi.json' => '{"openapi":"3.1.0","info":{"title":"T","version":"1"},"paths":{},"components":{"schemas":{"T":{"type":"object"}}}}'])['openapi.json']->components->schemas->items ?? [];

        self::assertSame(['T'], array_keys($printer->print($schemas, 'A')));
        self::assertSame(['T'], array_keys($printer->print($schemas, 'B')));
        self::assertStringContainsString('namespace B;', $printer->print($schemas, 'B')['T'] ?? '');
    }

    /**
     * @return array<string, string>
     */
    private function print(string $schemas, string $namespace = 'App'): array
    {
        $json = str_starts_with($schemas, '{"openapi"')
            ? $schemas
            : \sprintf('{"openapi":"3.1.0","info":{"title":"T","version":"1"},"paths":{},"components":{"schemas":%s}}', $schemas);

        return (new DtoPrinter())->print(Reader::readAll(['openapi.json' => $json])['openapi.json']->components->schemas->items ?? [], $namespace);
    }

    /**
     * @param iterable<Violation> $violations
     *
     * @return list<string>
     */
    private function messages(iterable $violations): array
    {
        $messages = [];

        foreach ($violations as $violation) {
            $messages[] = $violation->message;
        }

        return $messages;
    }
}
