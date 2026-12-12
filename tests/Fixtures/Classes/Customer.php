<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use EugeneErg\Assert\Attributes as A;

/**
 * Keys in snake case, one of its own.
 */
#[A\Keys(A\KeyCase::Snake)]
final readonly class Customer
{
    public function __construct(
        public string $firstName,
        #[A\From('mail')]
        #[A\Email]
        public string $emailAddress,
        public int $orderCount = 0,
    ) {}
}
