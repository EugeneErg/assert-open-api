<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Query;

/**
 * A request class of the query that a response also holds as a field.
 */
#[FromRequest]
final readonly class Filter
{
    public function __construct(
        #[Query]
        public string $status = 'new',
    ) {}
}
