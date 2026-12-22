<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use EugeneErg\Assert\Attributes as A;

#[A\Keys(A\KeyCase::Snake, extra: false)]
final readonly class Closed
{
    public function __construct(
        public string $orderId,
        public ?string $note = null,
    ) {}
}
