<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\DefaultValue;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Status;
use EugeneErg\OpenApi\Components\Schemas\Array\OpenapiArray;
use EugeneErg\OpenApi\Components\Schemas\Object\OpenapiObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(DefaultValue::class)]
final class DefaultValueTest extends TestCase
{
    #[DataProvider('provideWritesCases')]
    public function testWrites(mixed $value, mixed $expected): void
    {
        self::assertEquals($expected, DefaultValue::of($value));
        self::assertSame(get_debug_type($expected), get_debug_type(DefaultValue::of($value)));
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function provideWritesCases(): iterable
    {
        yield 'a string' => ['', ''];

        yield 'an integer' => [0, 0];

        yield 'a boolean' => [false, false];

        yield 'a number' => [0.5, 0.5];

        yield 'an infinite number' => [INF, null];

        yield 'null' => [null, null];

        yield 'a case of an enum' => [Status::New, 'new'];

        yield 'an object' => [new stdClass(), null];

        yield 'an empty array' => [[], new OpenapiArray()];

        yield 'a list, a null and a case in it' => [['a', null, Status::New], new OpenapiArray('a', null, 'new')];

        yield 'a map, a list in it' => [['a' => 1, 'b' => [2]], OpenapiObject::fromArray(['a' => 1, 'b' => new OpenapiArray(2)])];

        yield 'an object in a list' => [[1, new stdClass()], null];

        yield 'an object in a map in a list' => [[['a' => new stdClass()]], null];
    }
}
