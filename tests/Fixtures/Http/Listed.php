<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes as Http;

final readonly class Listed
{
    /**
     * @param list<Moved> $items
     */
    public function __construct(
        #[Http\Header('X-Total')]
        public int $total,
        #[Http\Body]
        #[A\Each(Moved::class)]
        public array $items,
    ) {}
}
