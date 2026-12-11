<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use EugeneErg\Assert\Attributes as A;

/**
 * A class that holds itself.
 */
final class Category
{
    /**
     * @param list<array<string, mixed>|self> $children
     */
    public function __construct(
        #[A\NotBlank]
        public string $name,
        #[A\Each(self::class)]
        public array $children = [],
    ) {}
}
