<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Generated;

use EugeneErg\Assert\Attributes as A;

final readonly class Line
{
    public function __construct(
        #[A\Regex('/^[\-0-9A-Z]+$/Du')]
        public string $sku,
        #[A\GreaterThanOrEqual(1)]
        public int $qty,
        #[A\LessThanOrEqual(1000)]
        public int $limit = 100,
    ) {}
}
