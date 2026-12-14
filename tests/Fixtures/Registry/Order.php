<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

use EugeneErg\Assert\Attributes as A;

/**
 * An order of lines; a line is a class of its own.
 */
final readonly class Order
{
    /**
     * @param list<Line> $lines
     */
    public function __construct(
        #[A\Each(Line::class)]
        public array $lines,
        public Line $first,
    ) {}
}
