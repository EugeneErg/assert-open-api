<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes\From;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Path;
use EugeneErg\AssertHttp\Attributes\Query;

/**
 * Fields of the path named three ways — by the attribute, by the key of the data, by the property — a field of
 * the query and a field of the body.
 */
#[FromRequest]
final readonly class UpdateOrder
{
    public function __construct(
        #[Path('order')]
        public int $id,
        #[Path, From('user_id')]
        public int $user,
        #[Path]
        public string $shop,
        #[Query]
        public bool $notify,
        public string $comment,
    ) {}
}
