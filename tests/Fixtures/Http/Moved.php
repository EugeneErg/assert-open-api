<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes as Http;

final readonly class Moved
{
    public function __construct(
        /** Where it is now. */
        #[Http\Header('Location')]
        public string $location,
    ) {}
}
