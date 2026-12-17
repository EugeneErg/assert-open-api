<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Line;

/**
 * A request that is all body: the body is the class, and the class is a schema of its own.
 */
#[FromRequest]
final readonly class CreateOrder
{
    /**
     * @param list<Line> $lines
     */
    public function __construct(
        #[A\Each(Line::class)]
        public array $lines,
        public ?string $comment = null,
    ) {}
}
