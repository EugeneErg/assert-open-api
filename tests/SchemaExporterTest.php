<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\EcmaPattern;
use Closure;
use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Context;
use EugeneErg\Assert\Expressions\Literal;
use EugeneErg\Assert\Rule;
use EugeneErg\Assert\Rules\Makes;
use EugeneErg\Assert\Rules\Predicate;
use EugeneErg\Assert\Rules\Sequence;
use EugeneErg\AssertOpenApi\Collector;
use EugeneErg\AssertOpenApi\Export;
use EugeneErg\AssertOpenApi\SchemaBuilder;
use EugeneErg\AssertOpenApi\Note;
use EugeneErg\AssertOpenApi\SchemaExporter;
use EugeneErg\AssertOpenApi\Scope;
use EugeneErg\AssertOpenApi\Shape;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Components;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Version;
use EugeneErg\AssertOpenApi\FieldDoc;
use EugeneErg\AssertOpenApi\Http\Docblock;
use EugeneErg\AssertOpenApi\DefaultValue;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use DateTimeInterface;
use JsonException;
use Override;

/**
 * @internal
 */
#[CoversClass(SchemaExporter::class)]
#[CoversClass(Collector::class)]
#[CoversClass(Scope::class)]
#[CoversClass(Shape::class)]
#[UsesClass(FieldDoc::class)]
#[UsesClass(DefaultValue::class)]
#[UsesClass(Docblock::class)]
#[CoversClass(SchemaBuilder::class)]
#[CoversClass(Export::class)]
#[CoversClass(Unexpressed::class)]
#[CoversClass(EcmaPattern::class)]
#[CoversClass(Note::class)]
final class SchemaExporterTest extends TestCase
{
    /**
     * @param Closure(): Rule                     $rule
     * @param array<mixed>                        $schema
     * @param list<array{string, string, string}> $unexpressed
     *
     * @throws JsonException
     */
    #[DataProvider('provideExportsCases')]
    public function testExports(Closure $rule, array $schema, array $unexpressed = []): void
    {
        $export = (new SchemaExporter())->export($rule());

        self::assertSame($schema, self::render($export, Version::V311));
        self::assertSame($unexpressed, array_map(
            static fn(Unexpressed $item): array => [$item->path, str_contains($item->rule, '@anonymous') ? 'class@anonymous' : $item->rule, $item->reason],
            $export->unexpressed,
        ));
    }

    /**
     * @return iterable<string, array{Closure(): Rule, array<mixed>, 2?: list<array{string, string, string}>}>
     */
    public static function provideExportsCases(): iterable
    {
        // nothing said, nothing written

        yield 'a rule about a value given in the rule' => [static fn(): Rule => Assert::isString('abc'), []];

        yield 'a chain over a value given in the rule' => [static fn(): Rule => Assert::that(5)->isString(), []];

        // types

        yield 'string' => [static fn(): Rule => Assert::isString(Assert::value()), ['type' => 'string']];

        yield 'integer' => [static fn(): Rule => Assert::isInt(Assert::value()), ['type' => 'integer']];

        yield 'float' => [static fn(): Rule => Assert::isFloat(Assert::value()), ['type' => 'number']];

        yield 'numeric' => [static fn(): Rule => Assert::isNumeric(Assert::value()), ['type' => 'number']];

        yield 'bool' => [static fn(): Rule => Assert::isBool(Assert::value()), ['type' => 'boolean']];

        yield 'null' => [static fn(): Rule => Assert::isNull(Assert::value()), ['type' => 'null']];

        yield 'object' => [static fn(): Rule => Assert::isObject(Assert::value()), ['type' => 'object']];

        yield 'list' => [static fn(): Rule => Assert::isList(Assert::value()), ['type' => 'array']];

        yield 'array that is a list' => [static fn(): Rule => Assert::that(Assert::value())->isArray()->isList(), ['type' => 'array']];

        yield 'array: a list or a map' => [
            static fn(): Rule => Assert::isArray(Assert::value()),
            ['anyOf' => [['type' => 'array'], ['type' => 'object']]],
        ];

        yield 'scalar' => [
            static fn(): Rule => Assert::type(Assert::value(), 'scalar'),
            ['anyOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'boolean']]],
        ];

        yield 'mixed says nothing' => [
            static fn(): Rule => Assert::type(Assert::value(), 'mixed'),
            ['anyOf' => [['type' => ['string', 'null']], ['type' => ['number', 'null']], ['type' => ['boolean', 'null']], ['type' => ['array', 'null']], ['type' => ['object', 'null']]]],
        ];

        yield 'a union with null' => [static fn(): Rule => Assert::type(Assert::value(), 'string|null'), ['type' => ['string', 'null']]];

        yield 'a class' => [
            static fn(): Rule => Assert::instanceOf(Assert::value(), DateTimeInterface::class),
            [],
            [['', 'type', 'a class, which JSON has no type for']],
        ];

        yield 'a class as a type' => [
            static fn(): Rule => Assert::type(Assert::value(), DateTimeInterface::class),
            [],
            [['', 'type', 'a class, which JSON has no type for']],
        ];

        yield 'an integer is a number' => [
            static fn(): Rule => Assert::all(Assert::isInt(Assert::value()), Assert::greaterThan(Assert::value(), 0)),
            ['type' => 'integer', 'exclusiveMinimum' => 0],
        ];

        yield 'a number may be an integer' => [
            static fn(): Rule => Assert::all(Assert::greaterThan(Assert::value(), 0), Assert::isInt(Assert::value())),
            ['type' => 'integer', 'exclusiveMinimum' => 0],
        ];

        yield 'types no value has' => [
            static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::isInt(Assert::value())),
            ['not' => []],
        ];

        yield 'types narrowed twice' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'scalar'), Assert::type(Assert::value(), 'string|bool|int')),
            ['anyOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'boolean']]],
        ];

        // numbers

        yield 'less than' => [static fn(): Rule => Assert::lessThan(Assert::value(), 10), ['type' => 'number', 'exclusiveMaximum' => 10]];

        yield 'at most' => [static fn(): Rule => Assert::lessThanOrEqual(Assert::value(), 10), ['type' => 'number', 'maximum' => 10]];

        yield 'greater than' => [static fn(): Rule => Assert::greaterThan(Assert::value(), 1.5), ['type' => 'number', 'exclusiveMinimum' => 1.5]];

        yield 'at least' => [static fn(): Rule => Assert::greaterThanOrEqual(Assert::value(), 1), ['type' => 'number', 'minimum' => 1]];

        yield 'between' => [static fn(): Rule => Assert::between(Assert::value(), 1, 5), ['type' => 'number', 'minimum' => 1, 'maximum' => 5]];

        yield 'between, bounds excluded' => [
            static fn(): Rule => Assert::between(Assert::value(), 1, 5, false, false),
            ['type' => 'number', 'exclusiveMinimum' => 1, 'exclusiveMaximum' => 5],
        ];

        yield 'a bound that is no number' => [
            static fn(): Rule => Assert::lessThan(Assert::value(), 'b'),
            [],
            [['', 'lessThan', 'a comparison with something other than a number']],
        ];

        yield 'a bound from the data' => [
            static fn(): Rule => Assert::lessThan(Assert::ref('from'), Assert::ref('to')),
            [],
            [['from', 'lessThan', 'a comparison with another value of the data']],
        ];

        // lengths and counts

        yield 'length less than' => [static fn(): Rule => Assert::key('name')->length()->lessThan(5), self::object(['name' => ['type' => 'string', 'maxLength' => 4]], ['name'])];

        yield 'length at most' => [static fn(): Rule => Assert::lessThanOrEqual(Assert::length(Assert::value()), 2.5), ['type' => 'string', 'maxLength' => 2]];

        yield 'length greater than' => [static fn(): Rule => Assert::greaterThan(Assert::length(Assert::value()), 2.5), ['type' => 'string', 'minLength' => 3]];

        yield 'length greater than a whole number' => [static fn(): Rule => Assert::greaterThan(Assert::length(Assert::value()), 2), ['type' => 'string', 'minLength' => 3]];

        yield 'length at least' => [static fn(): Rule => Assert::greaterThanOrEqual(Assert::length(Assert::value()), 2.4), ['type' => 'string', 'minLength' => 3]];

        yield 'length less than a fraction' => [static fn(): Rule => Assert::lessThan(Assert::length(Assert::value()), 2.4), ['type' => 'string', 'maxLength' => 2]];

        yield 'length between' => [
            static fn(): Rule => Assert::between(Assert::length(Assert::value()), 1, 5, true, false),
            ['type' => 'string', 'minLength' => 1, 'maxLength' => 4],
        ];

        yield 'the tightest length' => [
            static fn(): Rule => Assert::all(
                Assert::greaterThan(Assert::length(Assert::value()), 3),
                Assert::greaterThan(Assert::length(Assert::value()), 1),
                Assert::lessThan(Assert::length(Assert::value()), 6),
                Assert::lessThan(Assert::length(Assert::value()), 9),
            ),
            ['type' => 'string', 'minLength' => 4, 'maxLength' => 5],
        ];

        yield 'length equal' => [static fn(): Rule => Assert::equal(Assert::length(Assert::value()), 3), ['type' => 'string', 'minLength' => 3, 'maxLength' => 3]];

        yield 'length equal to a fraction' => [
            static fn(): Rule => Assert::equal(Assert::length(Assert::value()), 2.5),
            [],
            [['', 'equal', 'a length equal to something other than a whole number']],
        ];

        yield 'a length no string has' => [static fn(): Rule => Assert::lessThan(Assert::length(Assert::value()), 0), ['not' => []]];

        yield 'a length below the least' => [
            static fn(): Rule => Assert::all(Assert::greaterThan(Assert::length(Assert::value()), 3), Assert::lessThan(Assert::length(Assert::value()), 3)),
            ['not' => []],
        ];

        yield 'count' => [
            static fn(): Rule => Assert::between(Assert::count(Assert::value()), 1, 3),
            ['type' => 'array', 'minItems' => 1, 'maxItems' => 3],
        ];

        yield 'the tightest count' => [
            static fn(): Rule => Assert::all(
                Assert::greaterThanOrEqual(Assert::count(Assert::value()), 2),
                Assert::greaterThanOrEqual(Assert::count(Assert::value()), 1),
                Assert::lessThanOrEqual(Assert::count(Assert::value()), 3),
                Assert::lessThanOrEqual(Assert::count(Assert::value()), 7),
            ),
            ['type' => 'array', 'minItems' => 2, 'maxItems' => 3],
        ];

        yield 'count of a map' => [
            static fn(): Rule => Assert::all(Assert::keys(Assert::value(), extra: true), Assert::lessThan(Assert::count(Assert::value()), 3)),
            ['type' => 'object', 'maxProperties' => 2],
        ];

        yield 'a count no array has' => [static fn(): Rule => Assert::lessThan(Assert::count(Assert::value()), 0), ['not' => []]];

        yield 'a count no map has' => [
            static fn(): Rule => Assert::all(Assert::isObject(Assert::value()), Assert::lessThan(Assert::count(Assert::value()), 0)),
            ['not' => []],
        ];

        yield 'a rule about the length that is no bound' => [
            static fn(): Rule => Assert::in(Assert::length(Assert::value()), [1, 2]),
            [],
            [['', 'in', 'a rule about the length']],
        ];

        yield 'a rule about the count that is no bound' => [
            static fn(): Rule => Assert::in(Assert::count(Assert::value()), [1, 2]),
            [],
            [['', 'in', 'a rule about the count']],
        ];

        yield 'length of a value outside' => [
            static fn(): Rule => Assert::lessThan(Assert::length(Assert::parent()), 3),
            [],
            [['', 'lessThan', 'a value outside the one checked']],
        ];

        yield 'count of a value outside' => [
            static fn(): Rule => Assert::lessThan(Assert::count(Assert::parent()), 3),
            [],
            [['', 'lessThan', 'a value outside the one checked']],
        ];

        // emptiness

        yield 'a string not empty' => [
            static fn(): Rule => Assert::key('name')->isString()->notEmpty(),
            self::object(['name' => ['type' => 'string', 'minLength' => 1]], ['name']),
        ];

        yield 'a list not empty' => [
            static fn(): Rule => Assert::all(Assert::not(Assert::empty(Assert::value())), Assert::each(Assert::value(), Assert::isInt(Assert::value()))),
            ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1],
        ];

        yield 'a map not empty' => [
            static fn(): Rule => Assert::all(Assert::not(Assert::empty(Assert::value())), Assert::keys(Assert::value(), extra: true)),
            ['type' => 'object', 'minProperties' => 1],
        ];

        yield 'not empty, longer still' => [
            static fn(): Rule => Assert::all(Assert::not(Assert::empty(Assert::value())), Assert::greaterThan(Assert::length(Assert::value()), 3)),
            ['type' => 'string', 'minLength' => 4],
        ];

        yield 'empty' => [static fn(): Rule => Assert::empty(Assert::value()), [], [['', 'empty', 'no JSON Schema keyword says it']]];

        yield 'not empty, outside' => [
            static fn(): Rule => Assert::not(Assert::empty(Assert::parent())),
            [],
            [['', 'empty', 'a value outside the one checked'], ['', 'not', 'the negation of a rule JSON Schema cannot say whole']],
        ];

        // values

        yield 'identical' => [static fn(): Rule => Assert::equal(Assert::value(), 'a'), ['type' => 'string', 'const' => 'a']];

        yield 'equal' => [static fn(): Rule => Assert::equal(Assert::value(), 'a', false), [], [['', 'equal', 'a loose comparison']]];

        yield 'identical to null' => [static fn(): Rule => Assert::equal(Assert::value(), null), ['type' => 'null']];

        yield 'one of strings' => [static fn(): Rule => Assert::in(Assert::value(), ['a', 'b', 'a']), ['type' => 'string', 'enum' => ['a', 'b']]];

        yield 'one of integers' => [static fn(): Rule => Assert::in(Assert::value(), [1, 2]), ['type' => 'integer', 'enum' => [1, 2]]];

        yield 'one of numbers' => [static fn(): Rule => Assert::in(Assert::value(), [1, 2.5]), ['type' => 'number', 'enum' => [1, 2.5]]];

        yield 'one of floats' => [static fn(): Rule => Assert::in(Assert::value(), [1.5, 2.5]), ['type' => 'number', 'enum' => [1.5, 2.5]]];

        yield 'true' => [static fn(): Rule => Assert::equal(Assert::value(), true), ['type' => 'boolean', 'const' => true]];

        yield 'false' => [static fn(): Rule => Assert::in(Assert::value(), [false, false]), ['type' => 'boolean', 'const' => false]];

        yield 'either boolean' => [static fn(): Rule => Assert::in(Assert::value(), [true, false]), ['type' => 'boolean']];

        yield 'one of values of several types' => [static fn(): Rule => Assert::in(Assert::value(), [1, 'auto']), ['enum' => [1, 'auto']]];

        yield 'one of values or null' => [static fn(): Rule => Assert::in(Assert::value(), ['a', null]), ['type' => ['string', 'null'], 'enum' => ['a', null]]];

        yield 'one of the common values' => [
            static fn(): Rule => Assert::all(Assert::in(Assert::value(), ['a', 'b', 'c']), Assert::in(Assert::value(), ['c', 'b', 'd'])),
            ['type' => 'string', 'enum' => ['b', 'c']],
        ];

        yield 'one of values of the type' => [
            static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::in(Assert::value(), [1, 'a', null, true, 1.5])),
            ['type' => 'string', 'const' => 'a'],
        ];

        yield 'one of numbers of the type' => [
            static fn(): Rule => Assert::all(Assert::isFloat(Assert::value()), Assert::in(Assert::value(), [1, 'a', 1.5])),
            ['type' => 'number', 'enum' => [1, 1.5]],
        ];

        yield 'one of booleans of the type' => [
            static fn(): Rule => Assert::all(Assert::isBool(Assert::value()), Assert::in(Assert::value(), [1, true])),
            ['type' => 'boolean', 'const' => true],
        ];

        yield 'one of values, null among the types' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'int|null'), Assert::in(Assert::value(), [1, null, 'a'])),
            ['type' => ['integer', 'null'], 'enum' => [1, null]],
        ];

        yield 'null not among the types' => [
            static fn(): Rule => Assert::all(Assert::isInt(Assert::value()), Assert::in(Assert::value(), [1, null])),
            ['type' => 'integer', 'const' => 1],
        ];

        yield 'one of nothing' => [static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::in(Assert::value(), [1])), ['not' => []]];

        yield 'one of null only' => [static fn(): Rule => Assert::in(Assert::value(), [null]), ['type' => 'null']];

        yield 'one of loosely' => [static fn(): Rule => Assert::in(Assert::value(), ['a'], false), [], [['', 'in', 'a loose comparison']]];

        yield 'one of choices from the data' => [
            static fn(): Rule => Assert::in(Assert::value(), Assert::parent(1, 'choices')),
            [],
            [['', 'in', 'a comparison with another value of the data']],
        ];

        yield 'one of something not an array' => [
            static fn(): Rule => Assert::in(Assert::value(), 'abc'),
            [],
            [['', 'in', 'choices that are not an array']],
        ];

        yield 'one of arrays' => [
            static fn(): Rule => Assert::in(Assert::value(), ['a', [1]]),
            [],
            [['', 'in', 'a value that is not a scalar']],
        ];

        yield 'a callback' => [
            static fn(): Rule => Assert::key('code')->callback(static fn(mixed $value): bool => true),
            self::object(['code' => []]),
            [['code', 'callback', 'no JSON Schema keyword says it']],
        ];

        // strings

        // a PCRE pattern goes into the schema as one of ECMA-262: the same strings match on both sides
        yield 'a pattern' => [static fn(): Rule => Assert::regex(Assert::value(), '/^a+$/D'), ['type' => 'string', 'pattern' => '^a+$']];

        // without D, PCRE's $ also matches before a final newline, and so does the schema
        yield 'a pattern whose $ lets a newline in' => [
            static fn(): Rule => Assert::regex(Assert::value(), '/^a+$/'),
            ['type' => 'string', 'pattern' => '^a+(?=\n?$)'],
        ];

        yield 'a pattern with other delimiters and flags' => [
            static fn(): Rule => Assert::regex(Assert::value(), "~^ a \\n  # a comment\n~xuD"),
            ['type' => 'string', 'pattern' => '^a\n'],
        ];

        // under u PCRE folds k with the sign of kelvin, and so must ECMA-262
        yield 'a pattern of any case' => [
            static fn(): Rule => Assert::regex(Assert::value(), '/^k$/iuD'),
            ['type' => 'string', 'pattern' => "^[Kk\u{212A}]$"],
        ];

        yield 'a pattern ECMA-262 has no equivalent for' => [
            static fn(): Rule => Assert::regex(Assert::value(), '/^(a|(?R))$/uD'),
            [],
            [['', 'regex', 'a pattern ECMA-262 has no equivalent for: (?R) at 4: ECMA-262 has no recursion or subroutine calls']],
        ];

        yield 'a pattern of bytes' => [
            static fn(): Rule => Assert::regex(Assert::value(), '/^.$/D'),
            [],
            [['', 'regex', 'a pattern ECMA-262 has no equivalent for: . at 1: without u it can take one byte of a character, and ECMA-262 takes whole characters: add u']],
        ];

        yield 'a pattern with a letter for a delimiter' => [
            // @phpstan-ignore regularExpression.framework.invalid (the very thing this case is about)
            static fn(): Rule => Assert::regex(Assert::value(), 'a^ba'),
            [],
            [['', 'regex', 'a pattern PCRE does not compile']],
        ];

        yield 'a pattern that is no string' => [
            static fn(): Rule => Assert::regex(Assert::value(), 5),
            [],
            [['', 'regex', 'a pattern that is not a string']],
        ];

        yield 'an email' => [static fn(): Rule => Assert::email(Assert::value()), ['type' => 'string', 'format' => 'email']];

        yield 'an international email' => [static fn(): Rule => Assert::email(Assert::value(), true), ['type' => 'string', 'format' => 'idn-email']];

        yield 'a uuid' => [static fn(): Rule => Assert::uuid(Assert::value()), ['type' => 'string', 'format' => 'uuid']];

        yield 'a url' => [static fn(): Rule => Assert::url(Assert::value()), ['type' => 'string', 'format' => 'uri']];

        yield 'a date' => [static fn(): Rule => Assert::dateFormat(Assert::value(), 'Y-m-d'), ['type' => 'string', 'format' => 'date']];

        yield 'a date and time' => [static fn(): Rule => Assert::dateFormat(Assert::value(), 'Y-m-d\TH:i:sP'), ['type' => 'string', 'format' => 'date-time']];

        yield 'a time' => [static fn(): Rule => Assert::dateFormat(Assert::value(), 'H:i:s'), ['type' => 'string', 'format' => 'time']];

        yield 'a date format without a name' => [
            static fn(): Rule => Assert::dateFormat(Assert::value(), 'd.m.Y'),
            [],
            [['', 'dateFormat', 'a date format JSON Schema has no name for']],
        ];

        yield 'formats of JSON Schema' => [
            static fn(): Rule => Assert::all(
                Assert::hostname(Assert::ref('a')),
                Assert::uri(Assert::ref('b')),
                Assert::uriReference(Assert::ref('c')),
                Assert::date(Assert::ref('d')),
                Assert::dateTime(Assert::ref('e')),
                Assert::time(Assert::ref('f')),
                Assert::duration(Assert::ref('g')),
                Assert::jsonPointer(Assert::ref('h')),
                Assert::base64(Assert::ref('i')),
                Assert::ip(Assert::ref('j'), 4),
                Assert::ip(Assert::ref('k'), 6),
            ),
            self::object([
                'a' => ['type' => 'string', 'format' => 'hostname'],
                'b' => ['type' => 'string', 'format' => 'uri'],
                'c' => ['type' => 'string', 'format' => 'uri-reference'],
                'd' => ['type' => 'string', 'format' => 'date'],
                'e' => ['type' => 'string', 'format' => 'date-time'],
                'f' => ['type' => 'string', 'format' => 'time'],
                'g' => ['type' => 'string', 'format' => 'duration'],
                'h' => ['type' => 'string', 'format' => 'json-pointer'],
                'i' => ['type' => 'string', 'format' => 'byte'],
                'j' => ['type' => 'string', 'format' => 'ipv4'],
                'k' => ['type' => 'string', 'format' => 'ipv6'],
            ], ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k']),
        ];

        yield 'what is written makes a key required' => [
            static fn(): Rule => Assert::all(Assert::ip(Assert::ref('a')), Assert::multipleOf(Assert::ref('b'), 2), Assert::unique(Assert::ref('c'))),
            self::object([
                'a' => ['type' => 'string', 'anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]],
                'b' => ['type' => 'number', 'multipleOf' => 2],
                'c' => ['type' => 'array', 'uniqueItems' => true],
            ], ['a', 'b', 'c']),
        ];

        yield 'an IP of either version' => [
            static fn(): Rule => Assert::ip(Assert::value()),
            ['type' => 'string', 'anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]],
        ];

        yield 'an IP and alternatives already' => [
            static fn(): Rule => Assert::all(Assert::any(Assert::isString(Assert::value()), Assert::isNull(Assert::value())), Assert::ip(Assert::value())),
            ['type' => 'string', 'anyOf' => [['type' => 'string'], ['type' => 'null']], 'allOf' => [['anyOf' => [['format' => 'ipv4'], ['format' => 'ipv6']]]]],
        ];

        yield 'two formats' => [
            static fn(): Rule => Assert::all(Assert::date(Assert::value()), Assert::dateFormat(Assert::value(), 'Y-m-d')),
            ['type' => 'string', 'format' => 'date', 'allOf' => [['format' => 'date']]],
        ];

        yield 'patterns' => [
            static fn(): Rule => Assert::all(
                Assert::digits(Assert::ref('a')),
                Assert::slug(Assert::ref('b')),
                Assert::hexColor(Assert::ref('c')),
                Assert::ulid(Assert::ref('d')),
                Assert::semver(Assert::ref('e')),
                Assert::alpha(Assert::ref('f')),
                Assert::alphanumeric(Assert::ref('g')),
            ),
            self::object([
                'a' => ['type' => 'string', 'pattern' => '^[0-9]+$'],
                'b' => ['type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'],
                'c' => ['type' => 'string', 'pattern' => '^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$'],
                'd' => ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}$'],
                'e' => ['type' => 'string', 'pattern' => '^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$'],
                'f' => ['type' => 'string', 'pattern' => '^[A-Za-z]+$'],
                'g' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]+$'],
            ], ['a', 'b', 'c', 'd', 'e', 'f', 'g']),
        ];

        yield 'letters of every alphabet' => [
            static fn(): Rule => Assert::all(Assert::alpha(Assert::value(), true), Assert::alphanumeric(Assert::value(), true)),
            [],
            [
                ['', 'alpha', 'letters of every alphabet, which a pattern of JSON Schema cannot rely on'],
                ['', 'alphanumeric', 'letters of every alphabet, which a pattern of JSON Schema cannot rely on'],
            ],
        ];

        yield 'affixes' => [
            static fn(): Rule => Assert::all(Assert::startsWith(Assert::ref('a'), 'a.b'), Assert::endsWith(Assert::ref('b'), '(x)'), Assert::contains(Assert::ref('c'), '\^$*+?[]{}|/')),
            self::object([
                'a' => ['type' => 'string', 'pattern' => '^a\.b'],
                'b' => ['type' => 'string', 'pattern' => '\(x\)$'],
                'c' => ['type' => 'string', 'pattern' => '\\\\\^\$\*\+\?\[\]\{\}\|\/'],
            ], ['a', 'b', 'c']),
        ];

        yield 'an affix from the data' => [
            static fn(): Rule => Assert::startsWith(Assert::value(), Assert::ref('a')),
            [],
            [['', 'startsWith', 'a comparison with another value of the data']],
        ];

        yield 'an affix that is not a string' => [
            static fn(): Rule => Assert::startsWith(Assert::value(), 5),
            [],
            [['', 'startsWith', 'an operand that is not a string']],
        ];

        yield 'not blank' => [
            static fn(): Rule => Assert::not(Assert::blank(Assert::ref('a'))),
            self::object(['a' => ['type' => 'string', 'pattern' => '\S']], ['a']),
        ];

        yield 'not blank, of something else' => [
            static fn(): Rule => Assert::not(Assert::blank(Assert::length(Assert::value()))),
            [],
            [['', 'blank', 'a rule about the length'], ['', 'not', 'the negation of a rule JSON Schema cannot say whole']],
        ];

        yield 'two patterns' => [
            static fn(): Rule => Assert::all(Assert::startsWith(Assert::value(), 'a'), Assert::endsWith(Assert::value(), 'b')),
            ['type' => 'string', 'allOf' => [['type' => 'string', 'pattern' => 'b$']], 'pattern' => '^a'],
        ];

        yield 'a multiple' => [static fn(): Rule => Assert::multipleOf(Assert::value(), 0.5), ['type' => 'number', 'multipleOf' => 0.5]];

        yield 'a multiple of an integer' => [
            static fn(): Rule => Assert::all(Assert::isInt(Assert::value()), Assert::multipleOf(Assert::value(), 2)),
            ['type' => 'integer', 'multipleOf' => 2],
        ];

        yield 'a multiple of the data' => [
            static fn(): Rule => Assert::multipleOf(Assert::value(), Assert::ref('a')),
            [],
            [['', 'multipleOf', 'a comparison with another value of the data']],
        ];

        yield 'a multiple of zero' => [
            static fn(): Rule => Assert::multipleOf(Assert::value(), 0),
            [],
            [['', 'multipleOf', 'a divisor that is not a number greater than 0']],
        ];

        yield 'a multiple of a string' => [
            static fn(): Rule => Assert::multipleOf(Assert::value(), '2'),
            [],
            [['', 'multipleOf', 'a divisor that is not a number greater than 0']],
        ];

        yield 'unique items' => [static fn(): Rule => Assert::unique(Assert::value()), ['type' => 'array', 'uniqueItems' => true]];

        yield 'positive' => [static fn(): Rule => Assert::positive(Assert::value()), ['type' => 'number', 'exclusiveMinimum' => 0]];

        yield 'a rule JSON Schema has no keyword for' => [
            static fn(): Rule => Assert::iban(Assert::value()),
            [],
            [['', 'iban', 'no JSON Schema keyword says it']],
        ];

        // types the constraints show

        yield 'a string by its constraints' => [static fn(): Rule => Assert::not(Assert::email(Assert::value())), ['not' => ['type' => 'string', 'format' => 'email']]];

        yield 'a number by its constraints' => [static fn(): Rule => Assert::not(Assert::lessThan(Assert::value(), 1)), ['not' => ['type' => 'number', 'exclusiveMaximum' => 1]]];

        yield 'an array by its elements' => [
            static fn(): Rule => Assert::not(Assert::each(Assert::value(), Assert::isString(Assert::value()))),
            ['not' => ['type' => 'array', 'items' => ['type' => 'string']]],
        ];

        yield 'an array by its count' => [
            static fn(): Rule => Assert::not(Assert::lessThan(Assert::count(Assert::value()), 2)),
            ['not' => ['type' => 'array', 'maxItems' => 1]],
        ];

        yield 'a map by its keys' => [
            static fn(): Rule => Assert::not(Assert::isString(Assert::ref('a'))),
            ['not' => self::object(['a' => ['type' => 'string']])],
        ];

        yield 'a map closed to other keys' => [
            static fn(): Rule => Assert::keys(Assert::value()),
            ['type' => 'object', 'additionalProperties' => false],
        ];

        yield 'a map, not a list' => [
            static fn(): Rule => Assert::all(Assert::isArray(Assert::value()), Assert::exists(Assert::ref('a'))),
            self::object(['a' => []], ['a']),
        ];

        yield 'a list, not a map' => [
            static fn(): Rule => Assert::all(Assert::isArray(Assert::value()), Assert::each(Assert::value(), Assert::isString(Assert::value()))),
            ['type' => 'array', 'items' => ['type' => 'string']],
        ];

        yield 'a list or a map by its count' => [
            static fn(): Rule => Assert::all(Assert::isArray(Assert::value()), Assert::lessThan(Assert::count(Assert::value()), 3)),
            ['anyOf' => [['type' => 'array', 'maxItems' => 2], ['type' => 'object', 'maxProperties' => 2]]],
        ];

        yield 'a list and a map at once' => [
            static fn(): Rule => Assert::all(
                Assert::isArray(Assert::value()),
                Assert::each(Assert::value(), Assert::isString(Assert::value())),
                Assert::exists(Assert::ref('a')),
            ),
            ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], self::object(['a' => []], ['a'])]],
        ];

        // keys

        yield 'keys' => [
            static fn(): Rule => Assert::keys(Assert::value(), ['id', 7], ['note']),
            [
                'type' => 'object',
                'properties' => ['id' => [], '7' => [], 'note' => []],
                'required' => ['id', '7'],
                'additionalProperties' => false,
            ],
        ];

        yield 'keys and others' => [
            static fn(): Rule => Assert::keys(Assert::value(), ['id'], extra: true),
            self::object(['id' => []], ['id']),
        ];

        yield 'keys of a key' => [
            static fn(): Rule => Assert::keys(Assert::ref('a'), ['b']),
            self::object(['a' => ['type' => 'object', 'properties' => ['b' => []], 'required' => ['b'], 'additionalProperties' => false]], ['a']),
        ];

        yield 'keys of a value outside' => [
            static fn(): Rule => Assert::keys(Assert::parent(), ['b']),
            [],
            [['', 'keys', 'a value outside the one checked']],
        ];

        yield 'a key that exists' => [static fn(): Rule => Assert::exists(Assert::ref('a', 'b')), self::object(['a' => self::object(['b' => []], ['b'])], ['a'])];

        yield 'a key named as an integer' => [
            static fn(): Rule => Assert::key(0)->isString(),
            self::object(['0' => ['type' => 'string']], ['0']),
        ];

        // chains

        yield 'an optional key' => [
            static fn(): Rule => Assert::key('age')->optional()->isInt(),
            self::object(['age' => ['type' => 'integer']]),
        ];

        yield 'a nullable key' => [
            static fn(): Rule => Assert::key('age')->nullable()->isInt(),
            self::object(['age' => ['type' => ['integer', 'null']]]),
        ];

        yield 'a nullable key with nothing else' => [
            static fn(): Rule => Assert::key('age')->nullable(),
            self::object(['age' => []]),
        ];

        yield 'a nullable key of no type' => [
            static fn(): Rule => Assert::key('age')->nullable()->isString()->isInt(),
            self::object(['age' => ['type' => 'null']]),
        ];

        yield 'a nullable key of several types' => [
            static fn(): Rule => Assert::key('age')->nullable()->type('int|string'),
            self::object(['age' => ['anyOf' => [['type' => ['integer', 'null']], ['type' => ['string', 'null']]]]]),
        ];

        yield 'a nullable key of values' => [
            static fn(): Rule => Assert::key('role')->nullable()->in(['a', 'b']),
            self::object(['role' => ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]]]),
        ];

        yield 'a key under an optional one' => [
            static fn(): Rule => Assert::optional(Assert::ref('a'), Assert::isString(Assert::ref('a', 'b'))),
            self::object(['a' => self::object(['b' => ['type' => 'string']], ['b'])]),
        ];

        yield 'an optional key inside a nested one' => [
            static fn(): Rule => Assert::key('a', 'b')->optional()->isString(),
            self::object(['a' => self::object(['b' => ['type' => 'string']])]),
        ];

        yield 'a rule that passes on null' => [
            static fn(): Rule => Assert::type(Assert::ref('a'), 'string|null'),
            self::object(['a' => ['type' => ['string', 'null']]]),
        ];

        yield 'a rule that passes on anything' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::ref('a'), 'mixed'), Assert::isString(Assert::ref('a'))),
            self::object(['a' => ['type' => 'string']], ['a']),
        ];

        yield 'a rule identical to null' => [
            static fn(): Rule => Assert::equal(Assert::ref('a'), null),
            self::object(['a' => ['type' => 'null']]),
        ];

        yield 'a rule identical to a value' => [
            static fn(): Rule => Assert::equal(Assert::ref('a'), 1),
            self::object(['a' => ['type' => 'integer', 'const' => 1]], ['a']),
        ];

        yield 'a rule with null among the choices' => [
            static fn(): Rule => Assert::in(Assert::ref('a'), [1, null]),
            self::object(['a' => ['type' => ['integer', 'null'], 'enum' => [1, null]]]),
        ];

        yield 'a rule without null among the choices' => [
            static fn(): Rule => Assert::in(Assert::ref('a'), [1, 2]),
            self::object(['a' => ['type' => 'integer', 'enum' => [1, 2]]], ['a']),
        ];

        yield 'a value a method may refuse' => [
            static fn(): Rule => new Makes(Assert::ref('a'), static fn(mixed $value): array => []),
            self::object(['a' => []]),
            [['a', 'callback', 'no JSON Schema keyword says it']],
        ];

        yield 'a rule the schema cannot say requires nothing' => [
            static fn(): Rule => Assert::callback(Assert::ref('a'), static fn(mixed $value): bool => true),
            self::object(['a' => []]),
            [['a', 'callback', 'no JSON Schema keyword says it']],
        ];

        // logic

        yield 'not of a rule the schema cannot say' => [
            static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::not(Assert::callback(Assert::value(), static fn(mixed $value): bool => true))),
            ['type' => 'string'],
            [['', 'callback', 'no JSON Schema keyword says it'], ['', 'not', 'the negation of a rule JSON Schema cannot say whole']],
        ];

        yield 'not, twice' => [
            static fn(): Rule => Assert::all(
                Assert::not(Assert::isString(Assert::value())),
                Assert::not(Assert::callback(Assert::value(), static fn(mixed $value): bool => true)),
            ),
            ['not' => ['type' => 'string']],
            [['', 'callback', 'no JSON Schema keyword says it'], ['', 'not', 'the negation of a rule JSON Schema cannot say whole']],
        ];

        yield 'not, twice, with a type' => [
            static fn(): Rule => Assert::all(
                Assert::isString(Assert::value()),
                Assert::not(Assert::email(Assert::value())),
                Assert::not(Assert::uuid(Assert::value())),
            ),
            ['type' => 'string', 'allOf' => [['not' => ['type' => 'string', 'format' => 'uuid']]], 'not' => ['type' => 'string', 'format' => 'email']],
        ];

        yield 'when, twice' => [
            static fn(): Rule => Assert::all(
                Assert::when(Assert::isString(Assert::ref('a')), Assert::exists(Assert::ref('b'))),
                Assert::when(Assert::isString(Assert::ref('c')), Assert::exists(Assert::ref('d'))),
            ),
            [
                'allOf' => [[
                    'if' => self::object(['c' => ['type' => 'string']]),
                    'then' => self::object(['d' => []], ['d']),
                ]],
                'if' => self::object(['a' => ['type' => 'string']]),
                'then' => self::object(['b' => []], ['b']),
            ],
        ];

        yield 'any of' => [
            static fn(): Rule => Assert::any(Assert::isString(Assert::value()), Assert::isInt(Assert::value())),
            ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
        ];

        yield 'any of, twice' => [
            static fn(): Rule => Assert::all(
                Assert::any(Assert::isString(Assert::value()), Assert::isInt(Assert::value())),
                Assert::any(Assert::isBool(Assert::value())),
            ),
            ['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'allOf' => [['anyOf' => [['type' => 'boolean']]]]],
        ];

        yield 'any of, with a type' => [
            static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::any(Assert::email(Assert::value()), Assert::uuid(Assert::value()))),
            ['type' => 'string', 'anyOf' => [['type' => 'string', 'format' => 'email'], ['type' => 'string', 'format' => 'uuid']]],
        ];

        yield 'any of, with several types' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'int|string'), Assert::any(Assert::equal(Assert::value(), 1), Assert::equal(Assert::value(), 'a'))),
            [
                'anyOf' => [['type' => 'integer'], ['type' => 'string']],
                'allOf' => [['anyOf' => [['type' => 'integer', 'const' => 1], ['type' => 'string', 'const' => 'a']]]],
            ],
        ];

        yield 'any of, with values' => [
            static fn(): Rule => Assert::all(Assert::in(Assert::value(), ['a', 'b']), Assert::any(Assert::lessThan(Assert::length(Assert::value()), 2))),
            ['anyOf' => [['type' => 'string', 'maxLength' => 1]], 'allOf' => [['type' => 'string', 'enum' => ['a', 'b']]]],
        ];

        yield 'not' => [
            static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::not(Assert::email(Assert::value()))),
            ['type' => 'string', 'not' => ['type' => 'string', 'format' => 'email']],
        ];

        yield 'not, requiring nothing' => [
            static fn(): Rule => Assert::not(Assert::isString(Assert::ref('a'))),
            ['not' => self::object(['a' => ['type' => 'string']])],
        ];

        yield 'not, with values' => [
            static fn(): Rule => Assert::all(Assert::in(Assert::value(), ['a', 'b']), Assert::not(Assert::equal(Assert::value(), 'b'))),
            ['allOf' => [['type' => 'string', 'enum' => ['a', 'b']]], 'not' => ['type' => 'string', 'const' => 'b']],
        ];

        yield 'when' => [
            static fn(): Rule => Assert::when(
                Assert::equal(Assert::ref('kind'), 'email'),
                Assert::email(Assert::ref('contact')),
                Assert::isString(Assert::ref('contact')),
            ),
            [
                'if' => self::object(['kind' => ['type' => 'string', 'const' => 'email']]),
                'then' => self::object(['contact' => ['type' => 'string', 'format' => 'email']], ['contact']),
                'else' => self::object(['contact' => ['type' => 'string']], ['contact']),
            ],
        ];

        yield 'when, without else' => [
            static fn(): Rule => Assert::all(Assert::isObject(Assert::value()), Assert::when(Assert::equal(Assert::ref('kind'), 1), Assert::exists(Assert::ref('a')))),
            [
                'type' => 'object',
                'if' => self::object(['kind' => ['type' => 'integer', 'const' => 1]]),
                'then' => self::object(['a' => []], ['a']),
            ],
        ];

        yield 'when, with values' => [
            static fn(): Rule => Assert::all(Assert::in(Assert::value(), [1, 2]), Assert::when(Assert::equal(Assert::value(), 1), Assert::isInt(Assert::value()))),
            [
                'allOf' => [['type' => 'integer', 'enum' => [1, 2]]],
                'if' => ['type' => 'integer', 'const' => 1],
                'then' => ['type' => 'integer'],
            ],
        ];

        yield 'when a key exists, with else' => [
            static fn(): Rule => Assert::when(Assert::exists(Assert::ref('a')), Assert::isString(Assert::ref('a')), Assert::exists(Assert::ref('b'))),
            [
                'if' => self::object(['a' => []]),
                'then' => self::object(['a' => ['type' => 'string']], ['a']),
                'else' => self::object(['b' => []], ['b']),
            ],
        ];

        yield 'when a value outside exists' => [
            static fn(): Rule => Assert::when(Assert::exists(Assert::parent(1, 'a')), Assert::isString(Assert::value())),
            [],
            [['', 'exists', 'a value outside the one checked'], ['', 'when', 'a condition JSON Schema cannot say whole']],
        ];

        yield 'when something else holds' => [
            static fn(): Rule => Assert::when(Assert::isString(Assert::ref('a')), Assert::isString(Assert::ref('b'))),
            [
                'if' => self::object(['a' => ['type' => 'string']]),
                'then' => self::object(['b' => ['type' => 'string']], ['b']),
            ],
        ];

        // elements

        yield 'each' => [
            static fn(): Rule => Assert::key('tags')->each(Assert::isString(Assert::value())),
            self::object(['tags' => ['type' => 'array', 'items' => ['type' => 'string']]], ['tags']),
        ];

        yield 'each, of a map' => [
            static fn(): Rule => Assert::each(Assert::value(), Assert::all(Assert::isString(Assert::ref('name')), Assert::callback(Assert::ref('name'), static fn(mixed $value): bool => true))),
            ['type' => 'array', 'items' => self::object(['name' => ['type' => 'string']], ['name'])],
            [['*.name', 'callback', 'no JSON Schema keyword says it']],
        ];

        yield 'each inside each' => [
            static fn(): Rule => Assert::key('rows')->each(Assert::each(Assert::ref('cells'), Assert::callback(Assert::value(), static fn(mixed $value): bool => true))),
            self::object(['rows' => ['type' => 'array', 'items' => self::object(['cells' => ['type' => 'array', 'items' => []]], ['cells'])]], ['rows']),
            [['rows.*.cells.*', 'callback', 'no JSON Schema keyword says it']],
        ];

        yield 'each under an optional key' => [
            static fn(): Rule => Assert::key('tags')->optional()->each(Assert::isString(Assert::value())),
            self::object(['tags' => ['type' => 'array', 'items' => ['type' => 'string']]]),
        ];

        yield 'each element, optional keys reset' => [
            static fn(): Rule => Assert::optional(Assert::ref('a'), Assert::each(Assert::ref('a'), Assert::exists(Assert::ref('a')))),
            self::object(['a' => ['type' => 'array', 'items' => self::object(['a' => []], ['a'])]]),
        ];

        yield 'some' => [
            static fn(): Rule => Assert::some(Assert::value(), Assert::equal(Assert::value(), 'admin')),
            ['type' => 'array', 'contains' => ['type' => 'string', 'const' => 'admin']],
        ];

        yield 'each of a value outside' => [
            static fn(): Rule => Assert::each(Assert::parent(), Assert::isString(Assert::value())),
            [],
            [['', 'each', 'an element of a value outside the one checked']],
        ];

        yield 'some of a value outside' => [
            static fn(): Rule => Assert::some(Assert::parent(), Assert::isString(Assert::value())),
            [],
            [['', 'some', 'an element of a value outside the one checked']],
        ];

        // keys

        yield 'keys of strings, values of a map' => [
            static fn(): Rule => Assert::key('roles')->rule(Assert::all(
                Assert::eachKey(Assert::ref('roles'), Assert::that(Assert::value())->isString()->length()->lessThanOrEqual(5)),
                Assert::each(Assert::ref('roles'), Assert::isInt(Assert::value())),
            )),
            self::object(['roles' => [
                'type' => 'object',
                'additionalProperties' => ['type' => 'integer'],
                'propertyNames' => ['type' => 'string', 'not' => ['type' => 'string', 'pattern' => '^(?:0|-?[1-9][0-9]*)$'], 'maxLength' => 5],
            ]], ['roles']),
        ];

        yield 'keys of strings, a not already said' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::all(Assert::isString(Assert::value()), Assert::not(Assert::equal(Assert::value(), 'x')))),
            ['type' => 'object', 'propertyNames' => [
                'type' => 'string',
                'allOf' => [['not' => ['type' => 'string', 'pattern' => '^(?:0|-?[1-9][0-9]*)$']]],
                'not' => ['type' => 'string', 'const' => 'x'],
            ]],
        ];

        yield 'keys of integers' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::isInt(Assert::value())),
            ['type' => 'object', 'propertyNames' => ['type' => 'string', 'pattern' => '^(?:0|-?[1-9][0-9]*)$']],
        ];

        yield 'keys of integers or strings' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::type(Assert::value(), 'int|string')),
            ['type' => 'object', 'propertyNames' => ['type' => 'string']],
        ];

        yield 'keys of a list' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::in(Assert::value(), ['a', 1])),
            ['type' => 'object', 'propertyNames' => ['type' => 'string', 'enum' => ['a', '1']]],
        ];

        yield 'keys of anything' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::callback(Assert::value(), static fn(mixed $value): bool => true)),
            ['type' => 'object', 'propertyNames' => ['type' => 'string']],
            [['*', 'callback', 'no JSON Schema keyword says it']],
        ];

        yield 'keys of integers in bounds' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::that(Assert::value())->isInt()->greaterThan(0)),
            [],
            [['*', 'eachKey', 'a key of JSON is a string, and only an integer key is a pattern of it']],
        ];

        yield 'keys of integers, a maximum' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::that(Assert::value())->isInt()->lessThan(9)),
            [],
            [['*', 'eachKey', 'a key of JSON is a string, and only an integer key is a pattern of it']],
        ];

        yield 'keys of integers, a multiple' => [
            static fn(): Rule => Assert::eachKey(Assert::value(), Assert::that(Assert::value())->isInt()->multipleOf(2)),
            [],
            [['*', 'eachKey', 'a key of JSON is a string, and only an integer key is a pattern of it']],
        ];

        yield 'keys of booleans' => [
            static fn(): Rule => Assert::key('a')->rule(Assert::eachKey(Assert::ref('a'), Assert::isBool(Assert::value()))),
            self::object(['a' => []], ['a']),
            [['a.*', 'eachKey', 'a key of JSON is a string, and only an integer key is a pattern of it']],
        ];

        yield 'eachKey of a value outside' => [
            static fn(): Rule => Assert::eachKey(Assert::parent(), Assert::isString(Assert::value())),
            [],
            [['', 'eachKey', 'a key of a value outside the one checked']],
        ];

        yield 'a value outside the element' => [
            static fn(): Rule => Assert::key('items')->each(Assert::lessThan(Assert::ref('qty'), Assert::parent(2, 'limit'))),
            self::object(['items' => ['type' => 'array', 'items' => []]], ['items']),
            [['items.*.qty', 'lessThan', 'a comparison with another value of the data']],
        ];


        // what the type of a rule adds to other types

        yield 'a length keeps a string' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'string|int'), Assert::greaterThan(Assert::length(Assert::value()), 2)),
            ['type' => 'string', 'minLength' => 3],
        ];

        yield 'a length above a negative number' => [
            static fn(): Rule => Assert::greaterThan(Assert::length(Assert::value()), -5),
            ['type' => 'string'],
        ];

        yield 'a count above a negative number' => [
            static fn(): Rule => Assert::greaterThan(Assert::count(Assert::value()), -5),
            ['type' => 'array'],
        ];

        yield 'a bound keeps a number' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'string|int'), Assert::greaterThan(Assert::value(), 2)),
            ['type' => 'integer', 'exclusiveMinimum' => 2],
        ];

        yield 'a bound of a string' => [
            static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::greaterThan(Assert::value(), 2)),
            ['not' => []],
        ];

        yield 'a pattern keeps a string' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'string|int'), Assert::regex(Assert::value(), '/a/')),
            ['type' => 'string', 'pattern' => 'a'],
        ];

        yield 'a format keeps a string' => [
            static fn(): Rule => Assert::all(Assert::type(Assert::value(), 'string|int'), Assert::uuid(Assert::value())),
            ['type' => 'string', 'format' => 'uuid'],
        ];

        yield 'types named twice' => [
            static fn(): Rule => Assert::type(Assert::value(), 'array|iterable|string|string'),
            ['anyOf' => [['type' => 'array'], ['type' => 'object'], ['type' => 'string']]],
        ];

        yield 'null first' => [static fn(): Rule => Assert::type(Assert::value(), 'null|string'), ['type' => ['string', 'null']]];

        yield 'an object with elements' => [
            static fn(): Rule => Assert::all(Assert::isObject(Assert::value()), Assert::each(Assert::value(), Assert::isString(Assert::value()))),
            ['type' => 'object'],
        ];

        yield 'when, with a type and else' => [
            static fn(): Rule => Assert::all(
                Assert::isObject(Assert::value()),
                Assert::when(Assert::isString(Assert::ref('a')), Assert::exists(Assert::ref('b')), Assert::exists(Assert::ref('c'))),
            ),
            [
                'type' => 'object',
                'if' => self::object(['a' => ['type' => 'string']]),
                'then' => self::object(['b' => []], ['b']),
                'else' => self::object(['c' => []], ['c']),
            ],
        ];

        yield 'one of null and values' => [static fn(): Rule => Assert::in(Assert::value(), [null, 'a', 'b']), ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]]];

        yield 'one of a map' => [static fn(): Rule => Assert::in(Assert::value(), ['x' => 'a', 'y' => 'b']), ['type' => 'string', 'enum' => ['a', 'b']]];

        yield 'one of the common values, kept in order' => [
            static fn(): Rule => Assert::all(Assert::in(Assert::value(), [3, 2, 1]), Assert::in(Assert::value(), [1, 3])),
            ['type' => 'integer', 'enum' => [3, 1]],
        ];

        yield 'one of numbers, an integer first' => [static fn(): Rule => Assert::in(Assert::value(), [2.5, 1, 3.5]), ['type' => 'number', 'enum' => [2.5, 1, 3.5]]];

        // required keys

        yield 'a key not empty' => [static fn(): Rule => Assert::not(Assert::empty(Assert::ref('a'))), self::object(['a' => []], ['a'])];

        yield 'a key between' => [static fn(): Rule => Assert::between(Assert::ref('a'), 1, 2), self::object(['a' => ['type' => 'number', 'minimum' => 1, 'maximum' => 2]], ['a'])];

        yield 'a key between a number and something else' => [
            static fn(): Rule => Assert::between(Assert::ref('a'), 1, 'z'),
            self::object(['a' => ['type' => 'number', 'minimum' => 1]]),
            [['a', 'between', 'a comparison with something other than a number']],
        ];

        yield 'a key between something else and a number' => [
            static fn(): Rule => Assert::between(Assert::ref('a'), 'a', 2),
            self::object(['a' => []]),
            [['a', 'between', 'a comparison with something other than a number']],
        ];

        yield 'a key of a length' => [static fn(): Rule => Assert::equal(Assert::length(Assert::ref('a')), 2), self::object(['a' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 2]], ['a'])];

        yield 'a key matching a pattern' => [static fn(): Rule => Assert::regex(Assert::ref('a'), '/a/'), self::object(['a' => ['type' => 'string', 'pattern' => 'a']], ['a'])];

        yield 'a key named as an integer, unexpressed' => [
            static fn(): Rule => Assert::key(0)->callback(static fn(mixed $value): bool => true),
            self::object(['0' => []]),
            [['0', 'callback', 'no JSON Schema keyword says it']],
        ];

        yield 'keys under two optional ones' => [
            static fn(): Rule => Assert::optional(Assert::ref('a'), Assert::optional(Assert::ref('b'), Assert::all(
                Assert::isString(Assert::ref('a')),
                Assert::isString(Assert::ref('b')),
            ))),
            self::object(['a' => ['type' => 'string'], 'b' => ['type' => 'string']]),
        ];

        yield 'a sequence' => [
            static fn(): Rule => new Sequence(Assert::isString(Assert::value()), Assert::email(Assert::value())),
            ['type' => 'string', 'format' => 'email'],
        ];

        // predicates of one's own, under known names, without the options of the facade

        yield 'a predicate between, without options' => [
            static fn(): Rule => self::predicate('between', ['from' => 1, 'to' => 2]),
            ['type' => 'number', 'minimum' => 1, 'maximum' => 2],
        ];

        yield 'a predicate equal, without options' => [
            static fn(): Rule => self::predicate('equal', ['expected' => 1]),
            [],
            [['', 'equal', 'a loose comparison']],
        ];

        yield 'a predicate in, without options' => [
            static fn(): Rule => self::predicate('in', ['choices' => [1]]),
            [],
            [['', 'in', 'a loose comparison']],
        ];

        yield 'a predicate email, without options' => [
            static fn(): Rule => self::predicate('email', []),
            ['type' => 'string', 'format' => 'email'],
        ];

        yield 'a predicate type, without options' => [
            static fn(): Rule => self::predicate('type', []),
            [],
            [['', 'type', 'a class, which JSON has no type for']],
        ];

        yield 'a predicate dateFormat, without options' => [
            static fn(): Rule => self::predicate('dateFormat', []),
            [],
            [['', 'dateFormat', 'a date format JSON Schema has no name for']],
        ];

        // rules of one's own

        yield 'a rule of its own' => [
            static fn(): Rule => new readonly class extends Rule {
                #[Override]
                public function check(Context $context, bool $negated = false): array
                {
                    return [];
                }
            },
            [],
            [['', 'class@anonymous', 'a rule of its own']],
        ];
    }

    /**
     * A pattern the schema says, worth a second look: its $ lets a final newline in, it may backtrack without end.
     * A pattern without either has no note; one left out has its reason in unexpressed, not a note.
     */
    public function testNotesWhatOfAPatternIsWorthASecondLook(): void
    {
        $export = (new SchemaExporter())->export(Assert::all(
            // @phpstan-ignore regularExpression.framework.redos (the very thing this case is about)
            Assert::key('code')->regex('/^(a+)+$/'),
            Assert::key('sku')->regex('/^[A-Z]+$/D'),
            Assert::key('name')->regex('/(?R)/'),
        ));

        self::assertSame(
            [
                ['code', 'regex', '`$`: $ at the end also matches before a final line break: "abc\n" passes a check of "abc"; \z or the D modifier does not let it through'],
                ['code', 'regex', '`(a+)+`: can backtrack without end (exponential ReDoS): it repeats a part that repeats itself: a run of text can be split between the two in very many ways; PCRE gives up on "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!"'],
            ],
            array_map(static fn(Note $note): array => [$note->path, $note->rule, $note->message], $export->notes),
        );
    }

    /**
     * Asked for, a string of one pattern gets the simplest string it matches as an example; one whose other words
     * could reject it gets none, and none are made unasked.
     *
     * @throws JsonException
     */
    public function testWritesAnExampleOfAPatternWhenAsked(): void
    {
        $rule = Assert::all(
            Assert::key('code')->regex('/^[A-Z]{3}-\d{4}$/D'),
            Assert::key('long')->regex('/^[A-Z]{3}$/D'),
            Assert::key('long')->length()->lessThanOrEqual(2),
            Assert::key('short')->regex('/^a+$/D'),
            Assert::key('short')->length()->greaterThanOrEqual(2),
            Assert::key('least')->regex('/^a{3}$/D'),
            Assert::key('least')->length()->greaterThanOrEqual(3),
            Assert::key('most')->regex('/^жж$/uD'),
            Assert::key('most')->length()->lessThanOrEqual(2),
            Assert::key('both')->regex('/^[A-Z]+$/D')->regex('/^.{2}$/uD'),
            Assert::key('mail')->email()->regex('/^a/'),
            // an enumeration is the examples itself: the pattern adds nothing to it
            Assert::key('currency')->in(['USD', 'EUR'])->regex('/^[A-Z]{3}$/D'),
            // not empty is a length of 1 at least: the simplest string of the pattern is empty
            Assert::key('word')->notEmpty()->regex('/^[a-z]*$/D'),
        );
        $properties = self::render((new SchemaExporter(examples: true))->export($rule), Version::V310)['properties'] ?? [];
        self::assertIsArray($properties);

        self::assertSame(
            ['code' => ['AAA-0000'], 'long' => null, 'short' => null, 'least' => ['aaa'], 'most' => ['жж'], 'both' => null, 'mail' => null, 'currency' => null, 'word' => null],
            array_map(static fn(mixed $property): mixed => \is_array($property) ? $property['examples'] ?? null : null, $properties),
        );
        self::assertSame([], array_filter(array_map(static fn(mixed $property): bool => \is_array($property) && isset($property['example']), $properties)));
        self::assertStringNotContainsString('example', (string) json_encode(self::render((new SchemaExporter())->export($rule), Version::V310)));
    }

    /**
     * @throws JsonException
     */
    public function testWritesNullAsAFlagForOpenApi30(): void
    {
        $export = (new SchemaExporter())->export(Assert::key('role')->nullable()->in(['a', 'b']));

        self::assertSame(
            self::object(['role' => ['type' => 'string', 'nullable' => true, 'enum' => ['a', 'b', null]]]),
            self::render($export, Version::V303),
        );
    }

    /**
     * A predicate over the value with literal operands and no options.
     *
     * @param array<string, mixed> $operands
     */
    private static function predicate(string $code, array $operands): Predicate
    {
        return new Predicate(
            $code,
            ['value' => Assert::value()] + array_map(static fn(mixed $operand): Literal => new Literal($operand), $operands),
            static fn(): bool => true,
            'pass',
        );
    }

    /**
     * @param array<array-key, mixed> $properties
     * @param list<string>            $required
     *
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }

    /**
     * @return array<mixed>
     *
     * @throws JsonException
     */
    private static function render(Export $export, Version $version): array
    {
        $openapi = new Openapi(
            info: new Info('test', '1'),
            components: new Components(schemas: new Schemas(Test: $export->schema)),
            version: $version,
        );
        $files = (new Builder(...['openapi.json' => $openapi]))->prepareToSave();
        $document = json_decode((string) json_encode($files['openapi.json'] ?? null), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $components = $document['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);
        $schema = $schemas['Test'] ?? null;
        self::assertIsArray($schema);

        return $schema;
    }
}
