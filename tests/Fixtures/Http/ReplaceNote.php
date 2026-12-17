<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes\Body;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Path;

/**
 * The whole body is one field.
 */
#[FromRequest]
final readonly class ReplaceNote
{
    public function __construct(
        #[Path]
        public int $id,
        #[Body]
        public string $note,
    ) {}
}
