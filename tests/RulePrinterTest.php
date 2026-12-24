<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use ReflectionMethod;
use ReflectionClass;
use Closure;
use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Context;
use EugeneErg\Assert\Expressions\Expression;
use EugeneErg\Assert\Expressions\Operand;
use EugeneErg\Assert\Rule;
use EugeneErg\Assert\Rules\Predicate;
use EugeneErg\Assert\Rules\Sequence;
use EugeneErg\AssertOpenApi\Code;
use EugeneErg\AssertOpenApi\RulePrinter;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use EugeneErg\Assert\Rules\Nested;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Line;
use stdClass;
use Override;

/**
 * @internal
 */
#[CoversClass(RulePrinter::class)]
#[CoversClass(Code::class)]
final class RulePrinterTest extends TestCase
{
    /**
     * @param Closure(): Rule $rule
     */
    #[DataProvider('providePrintsCases')]
    public function testPrints(Closure $rule, string $code): void
    {
        $printer = new RulePrinter();
        $printed = $printer->print($rule());

        self::assertSame($code, $printed);
        self::assertSame($printed, $printer->print(self::evaluate($printed)), 'the code builds the same rule');
    }

    /**
     * @return iterable<string, array{Closure(): Rule, string}>
     */
    public static function providePrintsCases(): iterable
    {
        // types

        yield 'isString' => [static fn(): Rule => Assert::isString(Assert::value()), 'Assert::isString(Assert::value())'];

        yield 'isInt' => [static fn(): Rule => Assert::isInt(Assert::value()), 'Assert::isInt(Assert::value())'];

        yield 'isFloat' => [static fn(): Rule => Assert::isFloat(Assert::value()), 'Assert::isFloat(Assert::value())'];

        yield 'isBool' => [static fn(): Rule => Assert::isBool(Assert::value()), 'Assert::isBool(Assert::value())'];

        yield 'isNull' => [static fn(): Rule => Assert::isNull(Assert::value()), 'Assert::isNull(Assert::value())'];

        yield 'isArray' => [static fn(): Rule => Assert::isArray(Assert::value()), 'Assert::isArray(Assert::value())'];

        yield 'isObject' => [static fn(): Rule => Assert::isObject(Assert::value()), 'Assert::isObject(Assert::value())'];

        yield 'isIterable' => [static fn(): Rule => Assert::isIterable(Assert::value()), 'Assert::isIterable(Assert::value())'];

        yield 'isCallable' => [static fn(): Rule => Assert::isCallable(Assert::value()), 'Assert::isCallable(Assert::value())'];

        yield 'isNumeric' => [static fn(): Rule => Assert::isNumeric(Assert::value()), 'Assert::isNumeric(Assert::value())'];

        yield 'a union' => [static fn(): Rule => Assert::type(Assert::value(), 'int|string'), "Assert::type(Assert::value(), 'int|string')"];

        yield 'a class' => [static fn(): Rule => Assert::instanceOf(Assert::value(), stdClass::class), "Assert::type(Assert::value(), 'stdClass')"];

        yield 'is a' => [static fn(): Rule => Assert::isA(Assert::value(), 'X'), "Assert::isA(Assert::value(), 'X')"];

        yield 'is a, or a class name' => [static fn(): Rule => Assert::isA(Assert::value(), 'X', true), "Assert::isA(Assert::value(), 'X', true)"];

        yield 'a subclass' => [static fn(): Rule => Assert::isSubclassOf(Assert::value(), 'X'), "Assert::isSubclassOf(Assert::value(), 'X')"];

        // values

        yield 'identical' => [static fn(): Rule => Assert::equal(Assert::value(), 1), 'Assert::equal(Assert::value(), 1)'];

        yield 'equal' => [static fn(): Rule => Assert::equal(Assert::value(), 1, false), 'Assert::equal(Assert::value(), 1, false)'];

        yield 'one of' => [static fn(): Rule => Assert::in(Assert::value(), ['a', 'b']), "Assert::in(Assert::value(), ['a', 'b'])"];

        yield 'one of, loosely' => [static fn(): Rule => Assert::in(Assert::value(), [1], false), 'Assert::in(Assert::value(), [1], false)'];

        yield 'empty' => [static fn(): Rule => Assert::empty(Assert::value()), 'Assert::empty(Assert::value())'];

        yield 'exists' => [static fn(): Rule => Assert::exists(Assert::ref('a')), "Assert::exists(Assert::ref('a'))"];

        // comparisons

        yield 'lessThan' => [static fn(): Rule => Assert::lessThan(Assert::value(), 5), 'Assert::lessThan(Assert::value(), 5)'];

        yield 'lessThanOrEqual' => [static fn(): Rule => Assert::lessThanOrEqual(Assert::value(), 5), 'Assert::lessThanOrEqual(Assert::value(), 5)'];

        yield 'greaterThan' => [static fn(): Rule => Assert::greaterThan(Assert::value(), 5), 'Assert::greaterThan(Assert::value(), 5)'];

        yield 'greaterThanOrEqual' => [static fn(): Rule => Assert::greaterThanOrEqual(Assert::value(), 5), 'Assert::greaterThanOrEqual(Assert::value(), 5)'];

        yield 'between' => [static fn(): Rule => Assert::between(Assert::value(), 1, 2), 'Assert::between(Assert::value(), 1, 2)'];

        yield 'between, from excluded' => [static fn(): Rule => Assert::between(Assert::value(), 1, 2, false), 'Assert::between(Assert::value(), 1, 2, false)'];

        yield 'between, to excluded' => [static fn(): Rule => Assert::between(Assert::value(), 1, 2, true, false), 'Assert::between(Assert::value(), 1, 2, true, false)'];

        yield 'compared with another value' => [static fn(): Rule => Assert::lessThan(Assert::ref('from'), Assert::ref('to')), "Assert::lessThan(Assert::ref('from'), Assert::ref('to'))"];

        // strings

        yield 'a pattern' => [static fn(): Rule => Assert::regex(Assert::value(), '/^a\d$/'), "Assert::regex(Assert::value(), '/^a\\\\d\$/')"];

        yield 'a regular expression' => [static fn(): Rule => Assert::isRegex(Assert::value()), 'Assert::isRegex(Assert::value())'];

        yield 'hostname' => [static fn(): Rule => Assert::hostname(Assert::value()), 'Assert::hostname(Assert::value())'];

        yield 'uri' => [static fn(): Rule => Assert::uri(Assert::value()), 'Assert::uri(Assert::value())'];

        yield 'uriReference' => [static fn(): Rule => Assert::uriReference(Assert::value()), 'Assert::uriReference(Assert::value())'];

        yield 'date' => [static fn(): Rule => Assert::date(Assert::value()), 'Assert::date(Assert::value())'];

        yield 'dateTime' => [static fn(): Rule => Assert::dateTime(Assert::value()), 'Assert::dateTime(Assert::value())'];

        yield 'time' => [static fn(): Rule => Assert::time(Assert::value()), 'Assert::time(Assert::value())'];

        yield 'duration' => [static fn(): Rule => Assert::duration(Assert::value()), 'Assert::duration(Assert::value())'];

        yield 'jsonPointer' => [static fn(): Rule => Assert::jsonPointer(Assert::value()), 'Assert::jsonPointer(Assert::value())'];

        yield 'json' => [static fn(): Rule => Assert::json(Assert::value()), 'Assert::json(Assert::value())'];

        yield 'base64' => [static fn(): Rule => Assert::base64(Assert::value()), 'Assert::base64(Assert::value())'];

        yield 'ulid' => [static fn(): Rule => Assert::ulid(Assert::value()), 'Assert::ulid(Assert::value())'];

        yield 'macAddress' => [static fn(): Rule => Assert::macAddress(Assert::value()), 'Assert::macAddress(Assert::value())'];

        yield 'timezone' => [static fn(): Rule => Assert::timezone(Assert::value()), 'Assert::timezone(Assert::value())'];

        yield 'digits' => [static fn(): Rule => Assert::digits(Assert::value()), 'Assert::digits(Assert::value())'];

        yield 'lowercase' => [static fn(): Rule => Assert::lowercase(Assert::value()), 'Assert::lowercase(Assert::value())'];

        yield 'uppercase' => [static fn(): Rule => Assert::uppercase(Assert::value()), 'Assert::uppercase(Assert::value())'];

        yield 'blank' => [static fn(): Rule => Assert::blank(Assert::value()), 'Assert::blank(Assert::value())'];

        yield 'slug' => [static fn(): Rule => Assert::slug(Assert::value()), 'Assert::slug(Assert::value())'];

        yield 'hexColor' => [static fn(): Rule => Assert::hexColor(Assert::value()), 'Assert::hexColor(Assert::value())'];

        yield 'semver' => [static fn(): Rule => Assert::semver(Assert::value()), 'Assert::semver(Assert::value())'];

        yield 'unique' => [static fn(): Rule => Assert::unique(Assert::value()), 'Assert::unique(Assert::value())'];

        yield 'countryCode' => [static fn(): Rule => Assert::countryCode(Assert::value()), 'Assert::countryCode(Assert::value())'];

        yield 'currencyCode' => [static fn(): Rule => Assert::currencyCode(Assert::value()), 'Assert::currencyCode(Assert::value())'];

        yield 'languageCode' => [static fn(): Rule => Assert::languageCode(Assert::value()), 'Assert::languageCode(Assert::value())'];

        yield 'iban' => [static fn(): Rule => Assert::iban(Assert::value()), 'Assert::iban(Assert::value())'];

        yield 'luhn' => [static fn(): Rule => Assert::luhn(Assert::value()), 'Assert::luhn(Assert::value())'];

        yield 'isList' => [static fn(): Rule => Assert::isList(Assert::value()), 'Assert::isList(Assert::value())'];

        yield 'bic' => [static fn(): Rule => Assert::bic(Assert::value()), 'Assert::bic(Assert::value())'];

        yield 'cidr' => [static fn(): Rule => Assert::cidr(Assert::value()), 'Assert::cidr(Assert::value())'];

        yield 'cidr, version' => [static fn(): Rule => Assert::cidr(Assert::value(), 6), 'Assert::cidr(Assert::value(), 6)'];

        yield 'encoding' => [static fn(): Rule => Assert::encoding(Assert::value()), 'Assert::encoding(Assert::value())'];

        yield 'encoding, another' => [static fn(): Rule => Assert::encoding(Assert::value(), 'ASCII'), "Assert::encoding(Assert::value(), 'ASCII')"];

        yield 'mimeType' => [static fn(): Rule => Assert::mimeType(Assert::value(), ['image/*']), "Assert::mimeType(Assert::value(), ['image/*'])"];

        yield 'extension' => [static fn(): Rule => Assert::extension(Assert::value(), ['png']), "Assert::extension(Assert::value(), ['png'])"];

        yield 'byteLength' => [static fn(): Rule => Assert::lessThan(Assert::byteLength(Assert::value()), 5), 'Assert::lessThan(Assert::byteLength(Assert::value()), 5)'];

        yield 'fileSize' => [static fn(): Rule => Assert::lessThan(Assert::fileSize(Assert::value()), 5), 'Assert::lessThan(Assert::fileSize(Assert::value()), 5)'];

        yield 'imageWidth' => [static fn(): Rule => Assert::lessThan(Assert::imageWidth(Assert::value()), 5), 'Assert::lessThan(Assert::imageWidth(Assert::value()), 5)'];

        yield 'imageHeight' => [static fn(): Rule => Assert::lessThan(Assert::imageHeight(Assert::value()), 5), 'Assert::lessThan(Assert::imageHeight(Assert::value()), 5)'];

        yield 'byteLength in a chain' => [static fn(): Rule => Assert::key('a')->byteLength()->lessThan(5)->greaterThan(1), "Assert::key('a')->byteLength()->lessThan(5)->greaterThan(1)"];

        yield 'fileSize in a chain' => [static fn(): Rule => Assert::key('a')->fileSize()->lessThan(5)->greaterThan(1), "Assert::key('a')->fileSize()->lessThan(5)->greaterThan(1)"];

        yield 'imageWidth in a chain' => [static fn(): Rule => Assert::key('a')->imageWidth()->lessThan(5)->greaterThan(1), "Assert::key('a')->imageWidth()->lessThan(5)->greaterThan(1)"];

        yield 'imageHeight in a chain' => [static fn(): Rule => Assert::key('a')->imageHeight()->lessThan(5)->greaterThan(1), "Assert::key('a')->imageHeight()->lessThan(5)->greaterThan(1)"];

        yield 'ip' => [static fn(): Rule => Assert::ip(Assert::value()), 'Assert::ip(Assert::value())'];

        yield 'ip, version' => [static fn(): Rule => Assert::ip(Assert::value(), 6), 'Assert::ip(Assert::value(), 6)'];

        yield 'alpha' => [static fn(): Rule => Assert::alpha(Assert::value()), 'Assert::alpha(Assert::value())'];

        yield 'alpha, unicode' => [static fn(): Rule => Assert::alpha(Assert::value(), true), 'Assert::alpha(Assert::value(), true)'];

        yield 'alphanumeric, unicode' => [static fn(): Rule => Assert::alphanumeric(Assert::value(), true), 'Assert::alphanumeric(Assert::value(), true)'];

        yield 'isbn' => [static fn(): Rule => Assert::isbn(Assert::value()), 'Assert::isbn(Assert::value())'];

        yield 'isbn, type' => [static fn(): Rule => Assert::isbn(Assert::value(), 13), 'Assert::isbn(Assert::value(), 13)'];

        yield 'startsWith' => [static fn(): Rule => Assert::startsWith(Assert::value(), 'a'), "Assert::startsWith(Assert::value(), 'a')"];

        yield 'endsWith' => [static fn(): Rule => Assert::endsWith(Assert::value(), Assert::ref('a')), "Assert::endsWith(Assert::value(), Assert::ref('a'))"];

        yield 'contains' => [static fn(): Rule => Assert::contains(Assert::value(), 'a'), "Assert::contains(Assert::value(), 'a')"];

        yield 'multipleOf' => [static fn(): Rule => Assert::multipleOf(Assert::value(), 0.5), 'Assert::multipleOf(Assert::value(), 0.5)'];

        yield 'positive' => [static fn(): Rule => Assert::positive(Assert::value()), 'Assert::greaterThan(Assert::value(), 0)'];

        yield 'in a chain' => [static fn(): Rule => Assert::key('a')->ip(4)->startsWith('1'), "Assert::key('a')->ip(4)->startsWith('1')"];

        yield 'an email' => [static fn(): Rule => Assert::email(Assert::value()), 'Assert::email(Assert::value())'];

        yield 'attributes' => [static fn(): Rule => Assert::attributes(Line::class), 'Assert::attributes(\\' . Line::class . '::class)'];

        yield 'attributes at a key' => [static fn(): Rule => new Nested(Assert::ref('a'), stdClass::class), "new \\EugeneErg\\Assert\\Rules\\Nested(Assert::ref('a'), \\stdClass::class)"];

        yield 'an international email' => [static fn(): Rule => Assert::email(Assert::value(), true), 'Assert::email(Assert::value(), true)'];

        yield 'a uuid' => [static fn(): Rule => Assert::uuid(Assert::value()), 'Assert::uuid(Assert::value())'];

        yield 'a url' => [static fn(): Rule => Assert::url(Assert::value()), 'Assert::url(Assert::value())'];

        yield 'a url with schemes' => [static fn(): Rule => Assert::url(Assert::value(), ['ftp']), "Assert::url(Assert::value(), ['ftp'])"];

        yield 'a date' => [static fn(): Rule => Assert::dateFormat(Assert::value(), 'Y-m-d'), "Assert::dateFormat(Assert::value(), 'Y-m-d')"];

        // expressions and values

        yield 'a path' => [static fn(): Rule => Assert::isString(Assert::ref('a', 0)), "Assert::isString(Assert::ref('a', 0))"];

        yield 'the parent' => [static fn(): Rule => Assert::isString(Assert::parent()), 'Assert::isString(Assert::parent())'];

        yield 'a grandparent' => [static fn(): Rule => Assert::isString(Assert::parent(2)), 'Assert::isString(Assert::parent(2))'];

        yield 'a key of the parent' => [static fn(): Rule => Assert::isString(Assert::parent(1, 'x')), "Assert::isString(Assert::parent(1, 'x'))"];

        yield 'a length' => [static fn(): Rule => Assert::lessThan(Assert::length(Assert::ref('a')), 3), "Assert::lessThan(Assert::length(Assert::ref('a')), 3)"];

        yield 'a count' => [static fn(): Rule => Assert::lessThan(Assert::count(Assert::value()), 3), 'Assert::lessThan(Assert::count(Assert::value()), 3)'];

        yield 'values' => [
            static fn(): Rule => Assert::in(Assert::value(), [null, true, false, -1, 1.5, 2.0, "it's", "a\nb\$\"", [], ['a' => 1, 7 => [2]]]),
            "Assert::in(\n    Assert::value(),\n    [null, true, false, -1, 1.5, 2.0, 'it\\'s', \"a\\nb\\\$\\\"\", [], ['a' => 1, 7 => [2]]],\n)",
        ];

        yield 'a literal subject' => [static fn(): Rule => Assert::isString('a'), "Assert::isString('a')"];

        // logic

        yield 'all' => [static fn(): Rule => Assert::all(Assert::isString(Assert::value()), Assert::uuid(Assert::value())), 'Assert::all(Assert::isString(Assert::value()), Assert::uuid(Assert::value()))'];

        yield 'any' => [static fn(): Rule => Assert::any(Assert::isString(Assert::value()), Assert::isNull(Assert::value())), 'Assert::any(Assert::isString(Assert::value()), Assert::isNull(Assert::value()))'];

        yield 'not' => [static fn(): Rule => Assert::not(Assert::isNull(Assert::value())), 'Assert::not(Assert::isNull(Assert::value()))'];

        yield 'each' => [static fn(): Rule => Assert::each(Assert::ref('a'), Assert::isString(Assert::value())), "Assert::each(Assert::ref('a'), Assert::isString(Assert::value()))"];

        yield 'some' => [static fn(): Rule => Assert::some(Assert::value(), Assert::isNull(Assert::value())), 'Assert::some(Assert::value(), Assert::isNull(Assert::value()))'];

        yield 'keys' => [static fn(): Rule => Assert::keys(Assert::value()), 'Assert::keys(Assert::value())'];

        yield 'required keys' => [static fn(): Rule => Assert::keys(Assert::value(), ['a']), "Assert::keys(Assert::value(), ['a'])"];

        yield 'optional keys' => [static fn(): Rule => Assert::keys(Assert::value(), [], ['b']), "Assert::keys(Assert::value(), [], ['b'])"];

        yield 'other keys' => [static fn(): Rule => Assert::keys(Assert::value(), extra: true), 'Assert::keys(Assert::value(), [], [], true)'];

        yield 'when' => [
            static fn(): Rule => Assert::when(Assert::isString(Assert::value()), Assert::uuid(Assert::value())),
            'Assert::when(Assert::isString(Assert::value()), Assert::uuid(Assert::value()))',
        ];

        yield 'when, else' => [
            static fn(): Rule => Assert::when(Assert::isNull(Assert::value()), Assert::isNull(Assert::value()), Assert::uuid(Assert::value())),
            "Assert::when(\n    Assert::isNull(Assert::value()),\n    Assert::isNull(Assert::value()),\n    Assert::uuid(Assert::value()),\n)",
        ];

        yield 'when it exists, else' => [
            static fn(): Rule => Assert::when(Assert::exists(Assert::ref('a')), Assert::uuid(Assert::ref('a')), Assert::exists(Assert::ref('b'))),
            "Assert::when(\n    Assert::exists(Assert::ref('a')),\n    Assert::uuid(Assert::ref('a')),\n    Assert::exists(Assert::ref('b')),\n)",
        ];

        yield 'optional' => [static fn(): Rule => Assert::optional(Assert::ref('a'), Assert::uuid(Assert::ref('a'))), "Assert::optional(Assert::ref('a'), Assert::uuid(Assert::ref('a')))"];

        yield 'a sequence' => [
            static fn(): Rule => new Sequence(Assert::isString(Assert::value()), Assert::uuid(Assert::value())),
            "new \\EugeneErg\\Assert\\Rules\\Sequence(\n    Assert::isString(Assert::value()),\n    Assert::uuid(Assert::value()),\n)",
        ];

        // chains

        yield 'a chain' => [
            static fn(): Rule => Assert::key('a', 0)->optional()->nullable()->isString()->length()->between(1, 2),
            "Assert::key('a', 0)->optional()->nullable()->isString()->length()->between(1, 2)",
        ];

        yield 'a chain over a value given' => [static fn(): Rule => Assert::that(5)->isInt(), 'Assert::that(5)->isInt()'];

        yield 'a chain over the parent' => [static fn(): Rule => Assert::that(Assert::parent())->isString(), 'Assert::that(Assert::parent())->isString()'];

        yield 'a chain over the value, one rule' => [static fn(): Rule => Assert::that(Assert::value())->uuid(), 'Assert::uuid(Assert::value())'];

        yield 'a chain over the value, two rules' => [static fn(): Rule => Assert::that(Assert::value())->isString()->uuid(), 'Assert::that(Assert::value())->isString()->uuid()'];

        yield 'a chain over the value, optional' => [static fn(): Rule => Assert::that(Assert::value())->optional()->uuid(), 'Assert::that(Assert::value())->optional()->uuid()'];

        yield 'a chain over the value, nullable' => [static fn(): Rule => Assert::that(Assert::value())->nullable()->uuid(), 'Assert::that(Assert::value())->nullable()->uuid()'];

        yield 'a chain over the value, of something else' => [
            static fn(): Rule => Assert::that(Assert::value())->rule(Assert::uuid(Assert::ref('a'))),
            "Assert::that(Assert::value())->rule(Assert::uuid(Assert::ref('a')))",
        ];

        yield 'a chain over the value, not a predicate' => [
            static fn(): Rule => Assert::that(Assert::value())->rule(Assert::not(Assert::uuid(Assert::value()))),
            'Assert::that(Assert::value())->rule(Assert::not(Assert::uuid(Assert::value())))',
        ];

        yield 'a chain over a key, one rule' => [static fn(): Rule => Assert::key('a')->exists(), "Assert::key('a')->exists()"];

        yield 'a count in a chain' => [static fn(): Rule => Assert::key('a')->count()->lessThan(3), "Assert::key('a')->count()->lessThan(3)"];

        yield 'a rule of another value in a chain' => [
            static fn(): Rule => Assert::key('a')->isString()->rule(Assert::uuid(Assert::ref('b'))),
            "Assert::key('a')->isString()->rule(Assert::uuid(Assert::ref('b')))",
        ];

        yield 'the value after its length' => [
            static fn(): Rule => Assert::key('a')->length()->lessThan(3)->rule(Assert::uuid(Assert::ref('a'))),
            "Assert::key('a')->length()->lessThan(3)->rule(Assert::uuid(Assert::ref('a')))",
        ];

        yield 'the count after the length' => [
            static fn(): Rule => Assert::key('a')->length()->lessThan(3)->rule(Assert::lessThan(Assert::count(Assert::ref('a')), 3)),
            "Assert::key('a')->length()->lessThan(3)->rule(Assert::lessThan(Assert::count(Assert::ref('a')), 3))",
        ];

        yield 'not empty in a chain' => [static fn(): Rule => Assert::key('a')->notEmpty(), "Assert::key('a')->notEmpty()"];

        yield 'not empty after the length' => [static fn(): Rule => Assert::key('a')->length()->notEmpty(), "Assert::key('a')->length()->notEmpty()"];

        yield 'not empty of another value' => [
            static fn(): Rule => Assert::key('a')->rule(Assert::not(Assert::empty(Assert::ref('b')))),
            "Assert::key('a')->rule(Assert::not(Assert::empty(Assert::ref('b'))))",
        ];

        yield 'not of something else in a chain' => [
            static fn(): Rule => Assert::key('a')->rule(Assert::not(Assert::uuid(Assert::ref('a')))),
            "Assert::key('a')->rule(Assert::not(Assert::uuid(Assert::ref('a'))))",
        ];

        yield 'each in a chain' => [static fn(): Rule => Assert::key('a')->each(Assert::isString(Assert::value())), "Assert::key('a')->each(Assert::isString(Assert::value()))"];

        yield 'some in a chain' => [static fn(): Rule => Assert::key('a')->some(Assert::isString(Assert::value())), "Assert::key('a')->some(Assert::isString(Assert::value()))"];

        yield 'each of another value in a chain' => [
            static fn(): Rule => Assert::key('a')->rule(Assert::each(Assert::ref('b'), Assert::isString(Assert::value()))),
            "Assert::key('a')->rule(Assert::each(Assert::ref('b'), Assert::isString(Assert::value())))",
        ];

        yield 'keys in a chain' => [static fn(): Rule => Assert::key('a')->keys(['b']), "Assert::key('a')->keys(['b'])"];

        yield 'keys of another value in a chain' => [
            static fn(): Rule => Assert::key('a')->rule(Assert::keys(Assert::ref('b'))),
            "Assert::key('a')->rule(Assert::keys(Assert::ref('b')))",
        ];

        // layout

        yield 'a long call' => [
            static fn(): Rule => Assert::all(
                Assert::isString(Assert::ref('first')),
                Assert::isString(Assert::ref('second')),
                Assert::isString(Assert::ref('third')),
            ),
            <<<'PHP'
                Assert::all(
                    Assert::isString(Assert::ref('first')),
                    Assert::isString(Assert::ref('second')),
                    Assert::isString(Assert::ref('third')),
                )
                PHP,
        ];

        yield 'a long chain' => [
            static fn(): Rule => Assert::key('address', 'street_line_one')->optional()->isString()->length()->between(1, 100)->notEmpty(),
            <<<'PHP'
                Assert::key('address', 'street_line_one')
                    ->optional()
                    ->isString()
                    ->length()
                    ->between(1, 100)
                    ->notEmpty()
                PHP,
        ];

        yield 'a long head of a chain' => [
            static fn(): Rule => Assert::key('a_very_long_key_name_number_one', 'a_very_long_key_name_number_two', 'and_three')->isString(),
            <<<'PHP'
                Assert::key('a_very_long_key_name_number_one', 'a_very_long_key_name_number_two', 'and_three')
                    ->isString()
                PHP,
        ];

        yield 'a head of a chain too long for a line' => [
            static fn(): Rule => Assert::key('a_very_long_key_name_number_one', 'a_very_long_key_name_number_two', 'and_three_four_five')->isString(),
            <<<'PHP'
                Assert::key(
                    'a_very_long_key_name_number_one',
                    'a_very_long_key_name_number_two',
                    'and_three_four_five',
                )
                    ->isString()
                PHP,
        ];

        yield 'a long chain in a long call' => [
            static fn(): Rule => Assert::all(
                Assert::key('address', 'street')->optional()->isString()->length()->between(1, 100),
                Assert::key('address', 'city')->exists()->isString(),
            ),
            <<<'PHP'
                Assert::all(
                    Assert::key('address', 'street')->optional()->isString()->length()->between(1, 100),
                    Assert::key('address', 'city')->exists()->isString(),
                )
                PHP,
        ];

        yield 'a value with a line break' => [
            static fn(): Rule => Assert::all(Assert::equal(Assert::value(), "a\nb"), Assert::isString(Assert::value())),
            'Assert::all(Assert::equal(Assert::value(), "a\nb"), Assert::isString(Assert::value()))',
        ];

        yield 'a long call without arguments in a chain' => [
            static fn(): Rule => Assert::key('a_long_key_name_to_make_the_line_long_enough')->optional()->nullable()->isString()->isRegex(),
            <<<'PHP'
                Assert::key('a_long_key_name_to_make_the_line_long_enough')
                    ->optional()
                    ->nullable()
                    ->isString()
                    ->isRegex()
                PHP,
        ];

        yield 'a value wider than a line' => [
            static fn(): Rule => Assert::equal(Assert::value(), str_repeat('a', 120)),
            "Assert::equal(\n    Assert::value(),\n    '" . str_repeat('a', 120) . "',\n)",
        ];

        yield 'a head of a chain exactly as wide as a line' => [
            static fn(): Rule => Assert::key(str_repeat('k', 85))->isString(),
            "Assert::key('" . str_repeat('k', 85) . "')\n    ->isString()",
        ];

        yield 'nested' => [
            static fn(): Rule => Assert::any(
                Assert::all(
                    Assert::key('address', 'street_line_one_two')->optional()->isString()->length()->between(1, 100),
                    Assert::key('address', 'city')->exists()->isString(),
                ),
                Assert::isNull(Assert::value()),
            ),
            <<<'PHP'
                Assert::any(
                    Assert::all(
                        Assert::key('address', 'street_line_one_two')
                            ->optional()
                            ->isString()
                            ->length()
                            ->between(1, 100),
                        Assert::key('address', 'city')->exists()->isString(),
                    ),
                    Assert::isNull(Assert::value()),
                )
                PHP,
        ];

        yield 'a long method in a long chain' => [
            static fn(): Rule => Assert::key('address')->optional()->isArray()->rule(Assert::all(
                Assert::key('address', 'street_line_one')->isString(),
                Assert::key('address', 'zip')->isString()->regex('/^\d{5}$/'),
            )),
            <<<'PHP'
                Assert::key('address')
                    ->optional()
                    ->isArray()
                    ->rule(
                        Assert::all(
                            Assert::key('address', 'street_line_one')->isString(),
                            Assert::key('address', 'zip')->isString()->regex('/^\\d{5}$/'),
                        ),
                    )
                PHP,
        ];

        yield 'a method at the edge of a line' => [
            static fn(): Rule => Assert::key('address')->optional()->isArray()->rule(Assert::in(Assert::value(), [str_repeat('a', 55)])),
            "Assert::key('address')\n    ->optional()\n    ->isArray()\n    ->rule(Assert::in(Assert::value(), ['" . str_repeat('a', 55) . "']))",
        ];

        yield 'a method over the edge of a line' => [
            static fn(): Rule => Assert::key('address')->optional()->isArray()->rule(Assert::in(Assert::value(), [str_repeat('a', 56)])),
            "Assert::key('address')\n    ->optional()\n    ->isArray()\n    ->rule(\n        Assert::in(Assert::value(), ['" . str_repeat('a', 56) . "']),\n    )",
        ];

        yield 'nested at the edge of a line' => [
            static fn(): Rule => Assert::any(Assert::all(Assert::in(Assert::value(), [str_repeat('a', 59)]), Assert::isNull(Assert::value()))),
            <<<'PHP'
                Assert::any(
                    Assert::all(
                        Assert::in(Assert::value(), ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']),
                        Assert::isNull(Assert::value()),
                    ),
                )
                PHP,
        ];

        yield 'exactly as wide as a line' => [
            static fn(): Rule => Assert::in(Assert::value(), [str_repeat('a', 67)]),
            "Assert::in(Assert::value(), ['" . str_repeat('a', 67) . "'])",
        ];

        yield 'one wider than a line' => [
            static fn(): Rule => Assert::in(Assert::value(), [str_repeat('a', 68)]),
            "Assert::in(\n    Assert::value(),\n    ['" . str_repeat('a', 68) . "'],\n)",
        ];
    }

    /**
     * @param Closure(): Rule $rule
     */
    #[DataProvider('provideRefusesWhatHasNoCodeCases')]
    public function testRefusesWhatHasNoCode(Closure $rule, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        (new RulePrinter())->print($rule());
    }

    /**
     * @return iterable<string, array{Closure(): Rule, string}>
     */
    public static function provideRefusesWhatHasNoCodeCases(): iterable
    {
        yield 'a callback' => [static fn(): Rule => Assert::callback(Assert::value(), static fn(): bool => true), 'A predicate "callback" has no code to print.'];

        yield 'a predicate of its own' => [
            static fn(): Rule => new Predicate('mine', ['value' => Assert::value()], static fn(): bool => true, 'pass'),
            'A predicate "mine" has no code to print.',
        ];

        yield 'an object' => [static fn(): Rule => Assert::equal(Assert::value(), new stdClass()), 'A value of type stdClass has no code to print.'];

        yield 'an expression of its own' => [
            static fn(): Rule => Assert::isString(new class implements Expression {
                #[Override]
                public function evaluate(Context $context): Operand
                {
                    return new Operand(null, 'null');
                }
            }),
            'An expression of class ',
        ];

        yield 'a rule of its own' => [
            static fn(): Rule => new readonly class extends Rule {
                #[Override]
                public function check(Context $context, bool $negated = false): array
                {
                    return [];
                }
            },
            'A rule of class ',
        ];
    }

    private static function evaluate(string $code): Rule
    {
        $rule = eval('use EugeneErg\Assert\Assert; return ' . $code . ';');
        self::assertInstanceOf(Rule::class, $rule);

        return $rule;
    }

    /**
     * A rule that is new in Assert is noticed here.
     */
    public function testEveryRuleOfAssertHasCode(): void
    {
        $arguments = ['between' => [1, 2], 'callback' => [static fn(): bool => true], 'dateFormat' => ['Y'], 'extension' => [['a']], 'in' => [[1]], 'instanceOf' => ['stdClass'], 'isA' => ['stdClass'], 'isSubclassOf' => ['stdClass'], 'mimeType' => [['a/b']], 'type' => ['int'], 'exists' => []];
        $one = ['contains', 'endsWith', 'equal', 'greaterThan', 'greaterThanOrEqual', 'lessThan', 'lessThanOrEqual', 'multipleOf', 'regex', 'startsWith'];
        $without = [];

        foreach ((new ReflectionClass(Assert::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            if ((string) $method->getReturnType() !== Predicate::class) {
                continue;
            }

            $rule = $method->invoke(null, Assert::value(), ...($arguments[$name] ?? (\in_array($name, $one, true) ? [$name === 'multipleOf' ? 2 : '/1/'] : [])));
            self::assertInstanceOf(Predicate::class, $rule);

            try {
                (new RulePrinter())->print($rule);
            } catch (LogicException) {
                $without[] = $name;
            }
        }

        self::assertSame(['callback'], $without);
    }
}
