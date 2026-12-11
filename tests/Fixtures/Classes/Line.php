<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use EugeneErg\Assert\Attributes as A;

final readonly class Line
{
    public function __construct(
        #[A\Regex('/^[A-Z0-9-]+$/')]
        public string $sku,
        #[A\Positive]
        public int $qty,
        #[A\LessThanOrEqual(1000)]
        public int $limit = 100,
    ) {}
}
