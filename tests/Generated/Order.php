<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Generated;

use EugeneErg\Assert\Attributes as A;

/**
 * An order of a customer.
 *
 * Not checked:
 * - x-ray: a key that cannot be the name of a property
 */
final readonly class Order
{
    /**
     * @param array<Line>        $lines
     * @param null|array<string> $tags
     */
    public function __construct(
        #[A\Uuid]
        public string $id,
        #[A\Count(min: 1)]
        #[A\Each(Line::class)]
        public array $lines,
        public Status $status,
        /**
         * Where to send the receipt.
         */
        #[A\Email]
        public ?string $email = null,
        #[A\Unique]
        #[A\Each(new A\Type('string'), new A\Length(max: 20))]
        public ?array $tags = null,
        public ?Line $gift = null,
        public ?OrderAddress $address = null,
        #[A\GreaterThanOrEqual(1)]
        #[A\LessThanOrEqual(5)]
        public int $priority = 3,
        public ?OrderKind $kind = null,
        #[A\GreaterThan(0)]
        #[A\MultipleOf(0.5)]
        public ?float $score = null,
    ) {}
}
