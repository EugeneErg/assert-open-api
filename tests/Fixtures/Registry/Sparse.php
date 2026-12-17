<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

use EugeneErg\AssertHttp\Attributes\OmitNulls;

/**
 * Written without its nulls: a nullable field is absent rather than null.
 */
#[OmitNulls]
final readonly class Sparse
{
    public function __construct(
        public string $id,
        public ?string $note,
        public string $code,
        public ?Line $line = null,
    ) {}
}
