<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes as Http;

final readonly class Created
{
    /**
     * @param list<int> $versions
     */
    public function __construct(
        public int $id,
        /** Where the order is. */
        #[Http\Header('Location')]
        public string $location,
        #[Http\Header('Retry-After')]
        public ?int $retryAfter = null,
        #[Http\Header('X-Versions', explode: true)]
        #[A\Each(new A\Type('int'))]
        public array $versions = [],
        #[Http\Header('content-Type')]
        public string $type = 'application/json',
        #[Http\Header]
        public string $etag = '',
        #[Http\Cookie]
        public string $session = '',
        #[Http\Cookie('seen')]
        public ?string $visited = null,
        public string $note = '',
    ) {}
}
