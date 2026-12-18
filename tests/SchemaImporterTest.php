<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\PcrePattern;
use EugeneErg\Assert\Violation;
use EugeneErg\Assert\Rule;
use EugeneErg\AssertOpenApi\Code;
use EugeneErg\AssertOpenApi\Import;
use EugeneErg\AssertOpenApi\Importer;
use EugeneErg\AssertOpenApi\RulePrinter;
use EugeneErg\AssertOpenApi\SchemaImporter;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(SchemaImporter::class)]
#[CoversClass(Importer::class)]
#[CoversClass(Import::class)]
#[CoversClass(Unexpressed::class)]
#[CoversClass(RulePrinter::class)]
#[CoversClass(Code::class)]
#[CoversClass(PcrePattern::class)]
final class SchemaImporterTest extends TestCase
{
    /**
     * @param array<mixed>|stdClass               $schema
     * @param list<array{mixed, list<string>}>    $cases
     * @param list<array{string, string, string}> $unexpressed
     */
    #[DataProvider('provideImportsCases')]
    public function testImports(array|stdClass $schema, array $cases, array $unexpressed = [], string $version = '3.1.1'): void
    {
        $import = (new SchemaImporter())->import(self::read($schema, $version));
        // the rule written as code and built again checks the same
        $printed = eval('use EugeneErg\Assert\Assert; return ' . (new RulePrinter())->print($import->rule) . ';');
        self::assertInstanceOf(Rule::class, $printed);

        foreach ($cases as [$data, $violations]) {
            foreach ([$import->rule, $printed] as $rule) {
                self::assertSame($violations, array_map(
                    static fn(Violation $violation): string => implode('.', $violation->path) . ': ' . $violation->message,
                    $rule->violations($data),
                ), (string) json_encode($data));
            }
        }

        self::assertSame($unexpressed, array_map(
            static fn(Unexpressed $item): array => [$item->path, $item->rule, $item->reason],
            $import->unexpressed,
        ));
    }

    /**
     * Each case: the schema, data with the violations they give ("path: message"), what stayed out.
     *
     * @return iterable<string, array{0: array<mixed>|stdClass, 1: list<array{mixed, list<string>}>, 2?: list<array{string, string, string}>, 3?: string}>
     */
    public static function provideImportsCases(): iterable
    {
        yield 'an empty schema' => [new stdClass(), [[null, []], [[1], []]]];

        // types

        yield 'a string' => [['type' => 'string'], [['a', []], [1, [': value must be of type string, int given']], [null, [': value must be of type string, null given']]]];

        yield 'an integer' => [['type' => 'integer'], [[1, []], [1.5, [': value must be of type int, float given']]]];

        yield 'a number' => [['type' => 'number'], [[1, []], [1.5, []], ['1', [': value must be of type int|float, string given']]]];

        yield 'a boolean' => [['type' => 'boolean'], [[false, []], [0, [': value must be of type bool, int given']]]];

        yield 'null' => [['type' => 'null'], [[null, []], [0, [': value must be of type null, int given']]]];

        yield 'an array' => [['type' => 'array'], [[[1], []], ['a', [': value must be of type array, string given']]]];

        yield 'an object' => [['type' => 'object'], [[['a' => 1], []], [new stdClass(), []], [1, [': value must be of type array|object, int given']]]];

        yield 'nullable in 3.1' => [['type' => ['string', 'null'], 'minLength' => 2], [[null, []], ['ab', []], ['a', [': length of value must be greater than or equal to 2']]]];

        yield 'nullable in 3.0' => [['type' => 'string', 'nullable' => true], [[null, []], [1, [': value must be of type string, int given']]], [], '3.0.3'];

        yield 'nullable null' => [['type' => 'null', 'nullable' => true], [[null, []], [1, [': value must be of type null, int given']]], [], '3.0.3'];

        yield 'several types' => [
            ['type' => ['string', 'integer']],
            [['a', []], [1, []], [1.5, [': value must be of type string, float given or value must be of type int, float given']]],
        ];

        // strings

        yield 'a least length' => [['type' => 'string', 'minLength' => 2], [['ab', []], ['a', [': length of value must be greater than or equal to 2']]]];

        yield 'a greatest length' => [['type' => 'string', 'maxLength' => 2], [['ab', []], ['abc', [': length of value must be less than or equal to 2']]]];

        yield 'lengths' => [
            ['type' => 'string', 'minLength' => 2, 'maxLength' => 3],
            [['ab', []], ['abc', []], ['a', [': length of value must be greater than or equal to 2 and less than or equal to 3']], ['abcd', [': length of value must be greater than or equal to 2 and less than or equal to 3']], [1, [': value must be of type string, int given']]],
        ];

        // translated into PCRE: the same strings match on both sides
        yield 'a pattern' => [
            ['type' => 'string', 'pattern' => '^[a-z/]+~\d$'],
            [['ab/~1', []], ['AB~1', [': value must match "/^[a-z\/]+~[0-9]$/Du"']], ['ab~٣', [': value must match "/^[a-z\/]+~[0-9]$/Du"']]],
        ];

        yield 'a pattern that is no ECMA-262' => [
            ['type' => 'string', 'pattern' => 'a\~'],
            [['b', []]],
            [['', 'pattern', 'a pattern that is not of ECMA-262']],
        ];

        yield 'a pattern searches' => [['type' => 'string', 'pattern' => 'b'], [['abc', []], ['ac', [': value must match "/b/Du"']]]];

        // in ECMA $ is the end; in PCRE without D it also matches before a final newline
        yield 'a pattern ends where the string does' => [
            ['type' => 'string', 'pattern' => '^\d+$'],
            [['123', []], ["123\n", [': value must match "/^[0-9]+$/Du"']]],
        ];

        yield 'an email' => [['type' => 'string', 'format' => 'email'], [['a@b.c', []], ['a', [': value must be an email address']]]];

        yield 'an international email' => [['type' => 'string', 'format' => 'idn-email'], [['jö@b.c', []], ['a', [': value must be an email address']]]];

        yield 'a uuid' => [['type' => 'string', 'format' => 'uuid'], [['123e4567-e89b-12d3-a456-426614174000', []], ['a', [': value must be a UUID']]]];

        yield 'a date' => [['type' => 'string', 'format' => 'date'], [['2026-12-04', []], ['2026-02-30', [': value must be a date (YYYY-MM-DD)']]]];

        yield 'a date and time' => [['type' => 'string', 'format' => 'date-time'], [['2026-12-04T10:20:30Z', []], ['2026-12-04', [': value must be a date and time (RFC 3339)']]]];

        yield 'a time' => [['type' => 'string', 'format' => 'time'], [['10:20:30Z', []], ['10:20', [': value must be a time (RFC 3339)']]]];

        yield 'a duration' => [['type' => 'string', 'format' => 'duration'], [['P1D', []], ['1D', [': value must be a duration (ISO 8601)']]]];

        yield 'an IPv4' => [['type' => 'string', 'format' => 'ipv4'], [['10.0.0.1', []], ['::1', [': value must be an IPv4 address']]]];

        yield 'an IPv6' => [['type' => 'string', 'format' => 'ipv6'], [['::1', []], ['10.0.0.1', [': value must be an IPv6 address']]]];

        yield 'a host name' => [['type' => 'string', 'format' => 'hostname'], [['example.com', []], ['-a', [': value must be a host name']]]];

        yield 'a URI' => [['type' => 'string', 'format' => 'uri'], [['urn:isbn:1', []], ['/a', [': value must be a URI']]]];

        yield 'a URI reference' => [['type' => 'string', 'format' => 'uri-reference'], [['/a', []], ['a b', [': value must be a URI reference']]]];

        yield 'a JSON pointer' => [['type' => 'string', 'format' => 'json-pointer'], [['/a', []], ['a', [': value must be a JSON pointer']]]];

        yield 'bytes' => [['type' => 'string', 'format' => 'byte'], [['aGk=', []], ['aGk', [': value must be base64']]]];

        yield 'a format that only describes' => [['type' => 'string', 'format' => 'password'], [['a', []]]];

        yield 'a format without a rule' => [
            ['type' => 'string', 'format' => 'uri-template'],
            [['a', []]],
            [['', 'format', 'Assert has no rule for the format uri-template']],
        ];

        yield 'string keywords without a type' => [
            ['minLength' => 2],
            [['ab', []], [1, []], ['a', [': length of value must be greater than or equal to 2']]],
        ];

        yield 'a format without a type' => [['format' => 'password'], [[1, []]]];

        // numbers

        yield 'bounds' => [
            ['type' => 'integer', 'minimum' => 1, 'maximum' => 3],
            [[1, []], [3, []], [0, [': value must be greater than or equal to 1']], [4, [': value must be less than or equal to 3']]],
        ];

        yield 'exclusive bounds in 3.1' => [
            ['type' => 'number', 'exclusiveMinimum' => 1, 'exclusiveMaximum' => 3],
            [[2, []], [1, [': value must be greater than 1']], [3, [': value must be less than 3']]],
        ];

        yield 'exclusive bounds in 3.0' => [
            ['type' => 'number', 'minimum' => 1, 'exclusiveMinimum' => true, 'maximum' => 3, 'exclusiveMaximum' => true],
            [[2, []], [1, [': value must be greater than 1']], [3, [': value must be less than 3']]],
            [],
            '3.0.3',
        ];

        yield 'int32' => [
            ['type' => 'integer', 'format' => 'int32'],
            [[-2_147_483_648, []], [2_147_483_647, []], [2_147_483_648, [': value must be greater than or equal to -2147483648 and less than or equal to 2147483647']]],
        ];

        yield 'int64' => [['type' => 'integer', 'format' => 'int64'], [[PHP_INT_MAX, []]]];

        yield 'a multiple' => [
            ['type' => 'integer', 'multipleOf' => 2],
            [[4, []], [3, [': value must be a multiple of 2']]],
        ];

        yield 'a number format without a rule' => [
            ['type' => 'number', 'format' => 'decimal'],
            [[1, []]],
            [['', 'format', 'Assert has no rule for the format decimal']],
        ];

        // arrays

        yield 'items' => [
            ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 2],
            [[['a'], []], [[], [': count of value must be greater than or equal to 1 and less than or equal to 2']], [['a', 'b', 'c'], [': count of value must be greater than or equal to 1 and less than or equal to 2']], [['a', 1], ['1: [1] must be of type string, int given']]],
        ];

        yield 'items that say nothing' => [['type' => 'array', 'items' => new stdClass()], [[[1, 'a'], []]]];

        yield 'contains' => [
            ['type' => 'array', 'contains' => ['type' => 'integer']],
            [[['a', 1], []], [['a'], [': [0] must be of type int, string given']]],
        ];

        yield 'contains anything' => [['type' => 'array', 'contains' => new stdClass()], [[[null], []], [[], [': value must contain at least one element']]]];

        yield 'array keywords without a rule' => [
            ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'contains' => new stdClass(), 'minContains' => 2, 'maxContains' => 3, 'unevaluatedItems' => false],
            [[[1, 1], []]],
            [
                ['', 'prefixItems', 'Assert has no rule for it'],
                ['', 'minContains', 'Assert has no rule for it'],
                ['', 'maxContains', 'Assert has no rule for it'],
                ['', 'unevaluatedItems', 'Assert has no rule for it'],
            ],
            '3.1.1',
        ];

        yield 'unique items' => [['type' => 'array', 'uniqueItems' => true], [[[1, 2], []], [[1, 1], [': value must contain no duplicates']]]];

        yield 'items of items' => [
            ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uri-template']]]]],
            [[[['tags' => ['a']]], []]],
            [['*.tags.*', 'format', 'Assert has no rule for the format uri-template']],
        ];

        // objects

        yield 'properties' => [
            ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'integer'], 'name' => new stdClass(), 'note' => ['type' => 'string'], 'any' => new stdClass()]],
            [
                [['id' => 1, 'name' => null], []],
                [['id' => 1, 'name' => 'a', 'note' => 'b', 'other' => 1], []],
                [[], ['id: id must exist', 'name: name must exist']],
                [['id' => 'a', 'name' => 1, 'note' => 1], ['id: id must be of type int, string given', 'note: note must be of type string, int given']],
            ],
        ];

        yield 'required keys not described' => [
            ['type' => 'object', 'required' => ['id'], 'additionalProperties' => true],
            [[['id' => null], []], [[], ['id: id must exist']]],
            [],
            '3.0.3',
        ];

        yield 'closed properties' => [
            ['type' => 'object', 'required' => ['id'], 'additionalProperties' => false, 'properties' => ['id' => ['type' => 'integer'], 'note' => ['type' => 'string']]],
            [
                [['id' => 1], []],
                [['id' => 1, 'note' => 'a'], []],
                [['note' => 1], ['id: id must exist', 'note: note must be of type string, int given']],
                [['id' => 'a', 'x' => 1], ['x: x must not exist', 'id: id must be of type int, string given']],
            ],
        ];

        yield 'closed, with patterns' => [
            ['type' => 'object', 'required' => ['x1'], 'additionalProperties' => false, 'patternProperties' => ['^x' => new stdClass()]],
            [[['x1' => 1, 'x2' => 2], []], [[], ['x1: x1 must exist']]],
            [['', 'patternProperties', 'Assert has no rule for it']],
        ];

        yield 'closed with nothing' => [['type' => 'object', 'additionalProperties' => false], [[[], []], [['a' => 1], ['a: a must not exist']]]];

        yield 'nested required keys not described' => [
            ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'required' => ['b']]]],
            [[['a' => ['b' => 1]], []], [['b' => 1, 'a' => []], ['a.b: a.b must exist']]],
        ];

        yield 'property counts' => [
            ['type' => 'object', 'minProperties' => 1, 'maxProperties' => 1],
            [[['a' => 1], []], [[], [': count of value must be greater than or equal to 1 and less than or equal to 1']], [['a' => 1, 'b' => 2], [': count of value must be greater than or equal to 1 and less than or equal to 1']]],
        ];

        yield 'nested properties' => [
            ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'required' => ['b'], 'properties' => ['b' => ['type' => 'string']]]]],
            [[[], []], [['a' => []], ['a.b: a.b must exist']], [['a' => ['b' => 1]], ['a.b: a.b must be of type string, int given']]],
        ];

        yield 'a property named as an integer' => [
            ['type' => 'object', 'required' => ['7'], 'properties' => ['7' => ['type' => 'string']]],
            [[[7 => 'a'], []], [[7 => 1], ['7: [7] must be of type string, int given']]],
        ];

        yield 'object keywords without a rule' => [
            [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
                'patternProperties' => ['^x' => ['type' => 'string']],
                'propertyNames' => ['maxLength' => 3],
                'dependentRequired' => ['a' => ['b']],
                'dependentSchemas' => ['a' => ['required' => ['c']]],
                'unevaluatedProperties' => false,
            ],
            [[['a' => 1], []]],
            [
                ['', 'propertyNames', 'a key of digits is an integer in PHP: the rules of strings skip it'],
                ['', 'additionalProperties', 'Assert has no rule for it'],
                ['', 'patternProperties', 'Assert has no rule for it'],
                ['', 'dependentRequired', 'Assert has no rule for it'],
                ['', 'dependentSchemas', 'Assert has no rule for it'],
                ['', 'unevaluatedProperties', 'Assert has no rule for it'],
            ],
        ];

        yield 'keys and values of a map' => [
            ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'propertyNames' => ['type' => 'string', 'maxLength' => 2]],
            [[['ab' => 1, 7 => 2], []], [['abc' => 'x'], ['abc: length of abc must be less than or equal to 2', 'abc: abc must be of type int, string given']]],
            [['', 'propertyNames', 'a key of digits is an integer in PHP: the rules of strings skip it']],
        ];

        yield 'keys of strings only' => [
            ['type' => 'object', 'propertyNames' => ['type' => 'string', 'not' => ['type' => 'string', 'pattern' => '^(?:0|-?[1-9][0-9]*)$'], 'maxLength' => 2]],
            [[['ab' => 1], []], [[7 => 1, 'abc' => 1], ['7: [7] must be of type string, int given', 'abc: length of abc must be less than or equal to 2']]],
        ];

        yield 'keys of strings only, nothing else' => [
            ['type' => 'object', 'propertyNames' => ['type' => 'string', 'not' => ['type' => 'string', 'pattern' => '^(?:0|-?[1-9][0-9]*)$']]],
            [[['ab' => 1], []], [[7 => 1], ['7: [7] must be of type string, int given']]],
        ];

        yield 'keys of integers' => [
            ['type' => 'object', 'propertyNames' => ['type' => 'string', 'pattern' => '^(?:0|-?[1-9][0-9]*)$']],
            [[[7 => 1], []], [['a' => 1], ['a: a must be of type int, string given']]],
        ];

        yield 'keys of any string' => [['type' => 'object', 'propertyNames' => ['type' => 'string']], [[['a' => 1, 7 => 1], []]]];

        yield 'keys of a list' => [
            ['type' => 'object', 'propertyNames' => ['enum' => ['a', '7', '07']]],
            [[['a' => 1, 7 => 1, '07' => 1], []], [['b' => 1], ['b: b must be one of ["a", 7, "07"]']]],
        ];

        yield 'keys of a composition' => [
            ['type' => 'object', 'propertyNames' => ['anyOf' => [['type' => 'string']]]],
            [[[1 => 1], []]],
            [['', 'propertyNames', 'Assert checks a key by a schema of strings only']],
        ];

        foreach (['allOf' => [['maxLength' => 1]], 'oneOf' => [['maxLength' => 1]], 'if' => ['maxLength' => 1], 'not' => ['maxLength' => 1]] as $keyword => $value) {
            yield "keys of a string with {$keyword}" => [
                ['type' => 'object', 'propertyNames' => ['type' => 'string', $keyword => $value]],
                [[['ab' => 1], []]],
                [['', 'propertyNames', 'Assert checks a key by a schema of strings only']],
            ];
        }

        yield 'keys of a not of something else' => [
            ['type' => 'object', 'propertyNames' => ['type' => 'string', 'not' => ['type' => 'string', 'pattern' => '^a']]],
            [[['a' => 1], []]],
            [['', 'propertyNames', 'Assert checks a key by a schema of strings only']],
        ];

        yield 'keys under a key' => [
            ['type' => 'object', 'properties' => ['m' => ['type' => 'object', 'propertyNames' => ['$ref' => '#/components/schemas/Name'], 'additionalProperties' => ['type' => 'string', 'format' => 'color']]]],
            [[['m' => ['a' => 'x']], []], [['m' => [5 => 'x', 'b' => 1]], ['m.b: m.b must be of type string, int given']]],
            [['m.*', 'format', 'Assert has no rule for the format color']],
        ];

        yield 'values beside properties' => [
            ['type' => 'object', 'properties' => ['a' => []], 'additionalProperties' => ['type' => 'string']],
            [[['b' => 1], []]],
            [['', 'additionalProperties', 'Assert has no rule for it']],
        ];

        yield 'values beside patterns' => [
            ['type' => 'object', 'patternProperties' => ['^a' => []], 'additionalProperties' => ['type' => 'string']],
            [[['b' => 1], []]],
            [['', 'additionalProperties', 'Assert has no rule for it'], ['', 'patternProperties', 'Assert has no rule for it']],
        ];

        yield 'values of anything' => [['type' => 'object', 'additionalProperties' => new stdClass()], [[['b' => 1], []]]];

        yield 'object keywords without a type' => [
            ['required' => ['a'], 'properties' => ['a' => new stdClass()]],
            [[1, []], [[], ['a: a must exist']]],
        ];

        // enums

        yield 'an enum' => [['enum' => ['a', 1]], [['a', []], [1, []], [null, [': value must be one of ["a", 1]']]]];

        yield 'a nullable enum' => [['type' => ['string', 'null'], 'enum' => ['a', null]], [[null, []], ['b', [': value must be one of ["a", null]']]]];

        yield 'a nullable enum in 3.0' => [['type' => 'string', 'nullable' => true, 'enum' => ['a', 'b']], [[null, []], ['b', []], ['c', [': value must be one of ["a", "b", null]']]], [], '3.0.3'];

        yield 'a const' => [['const' => true], [[true, []], [false, [': value must be identical to true']]]];

        yield 'an enum of arrays' => [['enum' => [[1, 2], ['a' => 1]]], [[[1, 2], []], [['a' => 1], []], [[2, 1], [': value must be one of [[1, 2], {"a": 1}]']]]];

        // compositions

        yield 'all of' => [
            ['allOf' => [['type' => 'string'], ['minLength' => 2]]],
            [['ab', []], [1, [': value must be of type string, int given']], ['a', [': length of value must be greater than or equal to 2']]],
        ];

        yield 'all of, several rules in a part' => [
            ['allOf' => [['minLength' => 2, 'not' => ['const' => 'ab']], ['maxLength' => 3]]],
            [['abc', []], ['ab', [': value must not be one of ["ab"]']], ['a', [': length of value must be greater than or equal to 2']], ['abcd', [': length of value must be less than or equal to 3']]],
        ];

        yield 'any of' => [
            ['anyOf' => [['type' => 'string'], ['type' => 'integer', 'minimum' => 5]]],
            [['a', []], [5, []], [1, [': value must be of type string, int given or value must be greater than or equal to 5']]],
        ];

        yield 'any of anything' => [['anyOf' => [['type' => 'string'], new stdClass()]], [[1, []]]];

        yield 'one of' => [
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            [['a', []], [1.5, [': value must be of type string, float given or value must be of type int, float given']]],
            [['', 'oneOf', 'checked as anyOf: that only one alternative holds is not']],
        ];

        yield 'not' => [['not' => ['type' => 'string']], [[1, []], ['a', [': value must not be of type string, string given']]]];

        yield 'not anything' => [['not' => new stdClass()], [[1, [': value must not be of type mixed, int given']]]];

        yield 'not of what has no rule' => [
            ['not' => ['type' => 'string', 'format' => 'uri-template']],
            [['a', []]],
            [['', 'format', 'Assert has no rule for the format uri-template'], ['', 'not', 'a part of it has no rule, and without that part it would check the opposite']],
        ];

        yield 'if then else' => [
            [
                'type' => 'object',
                'if' => ['properties' => ['kind' => ['const' => 'email']]],
                'then' => ['required' => ['email'], 'properties' => ['email' => ['type' => 'string', 'format' => 'email']]],
                'else' => ['required' => ['phone']],
            ],
            [
                [['kind' => 'email', 'email' => 'a@b.c'], []],
                [['kind' => 'email', 'email' => 'a'], ['email: email must be an email address']],
                [['kind' => 'sms', 'phone' => '1'], []],
                [['kind' => 'sms'], ['phone: phone must exist']],
            ],
        ];

        yield 'if then' => [
            ['if' => ['type' => 'string'], 'then' => ['minLength' => 2]],
            [['ab', []], [1, []], ['a', [': length of value must be greater than or equal to 2']]],
        ];

        yield 'if else' => [
            ['if' => ['type' => 'string'], 'else' => ['type' => 'integer']],
            [['a', []], [1, []], [1.5, [': value must be of type int, float given']]],
        ];

        yield 'if anything' => [['if' => new stdClass(), 'then' => ['type' => 'string']], [['a', []], [1, [': value must be of type string, int given']]]];

        yield 'if alone' => [['if' => ['type' => 'string']], [[1, []]]];

        yield 'if alone, with what has no rule' => [['if' => ['type' => 'string', 'format' => 'uri-template']], [[1, []]]];

        yield 'if with what has no rule' => [
            ['if' => ['type' => 'string', 'format' => 'uri-template'], 'then' => ['minLength' => 5]],
            [['a', []]],
            [['', 'format', 'Assert has no rule for the format uri-template'], ['', 'if', 'a part of it has no rule, and without that part it would check the opposite']],
        ];

        // references

        yield 'a schema twice, side by side' => [
            ['type' => 'object', 'properties' => ['a' => ['$ref' => '#/components/schemas/Name'], 'b' => ['$ref' => '#/components/schemas/Name']]],
            [[['a' => 'x', 'b' => 1], ['b: b must be of type string, int given']]],
        ];

        yield 'a schema that contains itself' => [
            ['$ref' => '#/components/schemas/Node'],
            [[['next' => 1], []], [1, [': value must be of type array|object, int given']]],
            [['next', '$ref', 'a schema that contains itself']],
        ];
    }

    /**
     * A pattern of ECMA-262 PCRE cannot repeat is left out with what and where; PCRE's own words follow.
     */
    public function testLeavesOutAPatternPcreHasNoEquivalentFor(): void
    {
        $unexpressed = (new SchemaImporter())->import(self::read(['type' => 'string', 'pattern' => 'a{99999999}'], '3.1.1'))->unexpressed;

        self::assertCount(1, $unexpressed);
        self::assertSame(['', 'pattern'], [$unexpressed[0]->path, $unexpressed[0]->rule]);
        self::assertStringStartsWith('a pattern PCRE has no equivalent for: a{99999999} at 0: ', $unexpressed[0]->reason);
    }

    public function testWritesTheRuleAsCode(): void
    {
        $import = (new SchemaImporter())->import(self::read([
            'type' => 'object',
            'required' => ['name'],
            'additionalProperties' => false,
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'email']],
                'address' => ['type' => 'object', 'properties' => ['zip' => ['type' => 'string', 'pattern' => '^\d{5}$']]],
            ],
        ], '3.1.1'));

        self::assertSame(
            <<<'PHP'
                Assert::that(Assert::value())
                    ->type('array|object')
                    ->rule(
                        Assert::all(
                            Assert::keys(Assert::value(), ['name'], ['tags', 'address']),
                            Assert::key('name')->optional()->isString()->length()->between(1, 50),
                            Assert::key('tags')
                                ->optional()
                                ->isArray()
                                ->each(Assert::that(Assert::value())->isString()->email()),
                            Assert::key('address')
                                ->optional()
                                ->type('array|object')
                                ->rule(
                                    Assert::key('address', 'zip')->optional()->isString()->regex('/^[0-9]{5}$/Du'),
                                ),
                        ),
                    )
                PHP,
            (new RulePrinter())->print($import->rule),
        );
    }

    /**
     * @param array<mixed>|stdClass $schema
     */
    private static function read(array|stdClass $schema, string $version): AbstractSchema
    {
        $document = [
            'openapi' => $version,
            'info' => ['title' => 'test', 'version' => '1'],
            'paths' => new stdClass(),
            'components' => ['schemas' => [
                'Test' => $schema,
                'Name' => ['type' => 'string'],
                'Node' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/components/schemas/Node']]],
            ]],
        ];
        $documents = Reader::readAll(['openapi.json' => (string) json_encode($document)]);
        self::assertArrayHasKey('openapi.json', $documents);
        $schemas = $documents['openapi.json']->components->schemas->items;
        self::assertArrayHasKey('Test', $schemas);

        return $schemas['Test'];
    }
}
