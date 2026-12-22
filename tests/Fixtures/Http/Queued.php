<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes as Http;

final readonly class Queued
{
    public function __construct(
        #[Http\Header('Location')]
        public string $location,
        /** A date, or seconds. */
        #[Http\Header('Retry-After')]
        public string $retryAfter,
    ) {}
}
