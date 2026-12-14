<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

final readonly class Line
{
    public function __construct(
        public int $quantity,
    ) {}
}
