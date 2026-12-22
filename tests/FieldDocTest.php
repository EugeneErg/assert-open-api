<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertHttp\Fields;
use EugeneErg\AssertOpenApi\FieldDoc;
use EugeneErg\AssertOpenApi\Http\Docblock;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Described;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Line;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Tagged;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(FieldDoc::class)]
#[CoversClass(Docblock::class)]
final class FieldDocTest extends TestCase
{
    public function testDescribesTheFields(): void
    {
        self::assertSame([
            'name' => 'the name of the shop, as its sign has it',
            'status' => 'whether it is open',
            'line' => 'the line sold most',
            'first' => 'the line sold first',
            'code' => 'its code',
            'id' => 'its number',
            'plain' => null,
            'phone' => 'The phone, for the couriers.',
            'kind' => 'The kind.',
            'weight' => 'Of whole kilograms.',
            'rating' => 'Out of five.',
            'online' => 'Whether it sells online.',
            'nothing' => 'Of the old API.',
            'mixed' => 'Of an empty string too.',
            'undocumented' => null,
            'city' => "The city of the shop.\n\nAs the post\nwrites it.",
            'stock' => 'the stock, by the code of the goods',
        ], self::descriptions(Described::class));
    }

    public function testReadsTheTagsOfAVariable(): void
    {
        self::assertSame([
            'a' => null,
            'b' => 'without a type',
            'd' => null,
            'named' => 'the text',
            'bare' => null,
            'callable' => 'of a callable',
            'other' => null,
            'sum' => null,
        ], self::descriptions(Tagged::class));
    }

    public function testAClassWithoutPhpDoc(): void
    {
        self::assertSame(['sku' => null, 'qty' => null, 'limit' => null], self::descriptions(Line::class));
    }

    public function testAClassWithoutAConstructor(): void
    {
        $object = new class {
            public int $a = 1;
        };

        self::assertSame(['a' => null], self::descriptions($object::class));
    }

    /**
     * @param class-string $class
     *
     * @return array<string, ?string>
     */
    private static function descriptions(string $class): array
    {
        return array_map(static fn(array $field): ?string => FieldDoc::of($class, $field[1]), Fields::of($class));
    }
}
