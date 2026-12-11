<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Generated;

use EugeneErg\Assert\Attributes as A;

final readonly class Category
{
    /**
     * @param null|array<Category> $children
     */
    public function __construct(
        public string $name,
        #[A\Each(self::class)]
        public ?array $children = null,
    ) {}
}
