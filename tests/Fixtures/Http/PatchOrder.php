<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Path;

#[FromRequest]
#[A\Keys(extra: false)]
final readonly class PatchOrder
{
    public function __construct(
        #[Path]
        public int $id,
        public string $comment,
    ) {}
}
