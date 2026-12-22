<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\Http\Docblock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionFunction;

/**
 * @internal
 */
#[CoversClass(Docblock::class)]
final class DocblockTest extends TestCase
{
    #[DataProvider('provideParsedCases')]
    public function testParsed(false|string $comment, ?string $summary, ?string $description): void
    {
        $docblock = Docblock::parse($comment);

        self::assertSame([$summary, $description], [$docblock->summary, $docblock->description]);
    }

    /**
     * @return iterable<string, array{false|string, ?string, ?string}>
     */
    public static function provideParsedCases(): iterable
    {
        yield 'none' => [false, null, null];

        yield 'empty' => ['/** */', null, null];

        yield 'a line' => ['/** Shows an order. */', 'Shows an order.', null];

        yield 'a summary of lines, paragraphs, tags' => [
            "/**\n * Shows\n * an order.\n *\n * Only the orders\n * of the customer.\n *\n *\n * Second.\n *\n * @param int \$a\n * More.\n */",
            'Shows an order.',
            "Only the orders\nof the customer.\n\nSecond.",
        ];

        yield 'only tags' => ["/**\n * @return void\n */", null, null];

        yield 'a star in the text' => ["/**\n * 2 * 3 is 6.\n */", '2 * 3 is 6.', null];

        yield 'carriage returns' => ["/**\r\n * Shows.\r\n *\r\n * More.\r\n */", 'Shows.', 'More.'];

        yield 'blank lines first, and of spaces' => ["/**\n *\n *   \n * Shows  \n *   orders.\n *    \n * More.\n */", 'Shows orders.', 'More.'];

        yield 'an indented tag' => ["/**\n * Shows.\n *   @deprecated\n */", 'Shows.', null];
    }

    public function testTags(): void
    {
        self::assertSame([], Docblock::tags(false, 'var'));
        self::assertSame([], Docblock::tags('/** Text. */', 'var'));
        self::assertSame([], Docblock::tags("/**\n * Text\n * of lines.\n */", 'var'));
        self::assertSame(
            ['int one, its second line', 'string two'],
            Docblock::tags("/**\n * Text.\n *\n * @var   int one,\n *        its second line\n *\n * No tag.\n * @variable int no\n * more\n * @var string two\n */", 'var'),
        );
    }

    /**
     * @throws ReflectionException
     */
    public function testOfAnAction(): void
    {
        $docblock = Docblock::of(new ReflectionFunction(
            /**
             * Pings.
             *
             * Answers nothing.
             */
            static fn(): null => null,
        ));

        self::assertSame(['Pings.', 'Answers nothing.'], [$docblock->summary, $docblock->description]);
    }
}
