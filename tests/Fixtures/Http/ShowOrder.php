<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Path;

#[FromRequest]
final readonly class ShowOrder
{
    public function __construct(
        #[Path]
        public int $id,
    ) {}
}
