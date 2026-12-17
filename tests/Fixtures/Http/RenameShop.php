<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Path;

/**
 * A body of fields that may all be left out: the request needs no body.
 */
#[FromRequest]
final readonly class RenameShop
{
    public function __construct(
        #[Path]
        public string $shop,
        public ?string $name = null,
        public ?string $title = null,
    ) {}
}
