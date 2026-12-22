<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes as Http;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Line;

#[Http\FromRequest]
final readonly class DescribedRequest
{
    public function __construct(
        /** The order. */
        #[Http\Path]
        public int $id,
        /** The page. */
        #[Http\Query]
        public int $page,
        /** The shop. */
        #[Http\Header('X-Shop')]
        public string $shop,
        /** The visit. */
        #[Http\Cookie]
        public string $visit,
        /** The line to add. */
        #[Http\Body]
        public Line $line,
    ) {}
}
