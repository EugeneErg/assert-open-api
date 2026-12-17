<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes\Cookie;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Header;
use EugeneErg\AssertHttp\Attributes\Query;
use EugeneErg\AssertHttp\Attributes\Style;

/**
 * A request of parameters only: the query, a header, a cookie; no body.
 */
#[FromRequest]
final readonly class SearchOrders
{
    /**
     * @param list<string> $status
     */
    public function __construct(
        #[Query(style: Style::PipeDelimited, explode: false), A\Each(new A\In(['new', 'paid']))]
        public array $status = [],
        #[Query]
        public int $page = 1,
        #[Header('X-Request-Id')]
        public ?string $requestId = null,
        #[Cookie('session')]
        public string $session = '',
        // described by the security of the operation, not as a parameter
        #[Header('Authorization')]
        public ?string $authorization = null,
        // a header named by digits stays its name
        #[Header, A\From('7')]
        public ?string $seven = null,
    ) {}
}
