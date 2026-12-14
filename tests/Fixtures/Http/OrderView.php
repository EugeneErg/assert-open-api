<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

/**
 * A body of a response: no #[FromRequest], so it cannot stand for a request.
 */
final readonly class OrderView
{
    public function __construct(
        public int $id,
    ) {}
}
