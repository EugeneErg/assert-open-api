<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use EugeneErg\Assert\Attributes as A;

final readonly class Order
{
    /**
     * @param list<array<string, mixed>|Line> $lines
     */
    public function __construct(
        #[A\Length(1, 36)]
        public string $id,
        #[A\Count(min: 1)]
        #[A\Each(Line::class)]
        public array $lines,
        public Status $status,
        public ?Line $gift = null,
        #[A\Email]
        public ?string $email = null,
    ) {}
}
