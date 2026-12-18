<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Generated;

use EugeneErg\Assert\Attributes as A;

final readonly class OrderAddress
{
    public function __construct(
        #[A\Length(min: 1)]
        public string $city,
        #[A\Regex('~^[0-9]{5}$~Du')]
        public ?string $zip = null,
    ) {}
}
