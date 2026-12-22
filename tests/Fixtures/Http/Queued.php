<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes as Http;

final class Queued
{
    /**
     * @param mixed $trace
     */
    public function __construct(
        #[Http\Header('Location')]
        public string $location,
        /** A date, or seconds. */
        #[Http\Header('Retry-After')]
        public string $retryAfter,
        // without a type: it may be null
        #[Http\Header('X-Trace')]
        public $trace,
    ) {}
}
