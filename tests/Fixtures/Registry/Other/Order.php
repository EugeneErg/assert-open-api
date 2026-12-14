<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Other;

/**
 * Another Order: by its short name it is the schema the first one is.
 */
final readonly class Order
{
    public function __construct(
        public string $number,
    ) {}
}
