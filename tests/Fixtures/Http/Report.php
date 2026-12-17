<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

final readonly class Report
{
    public function __construct(
        public Filter $filter,
        public int $total,
    ) {}
}
