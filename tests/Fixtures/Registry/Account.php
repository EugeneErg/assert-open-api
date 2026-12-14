<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

use EugeneErg\Assert\Attributes as A;

/**
 * A check digit JSON Schema has no word for.
 */
final readonly class Account
{
    public function __construct(
        #[A\Iban]
        public string $iban,
    ) {}
}
