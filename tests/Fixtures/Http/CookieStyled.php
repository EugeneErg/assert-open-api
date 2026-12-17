<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes\Cookie;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Style;

/**
 * A cookie of the style of 3.2.
 */
#[FromRequest]
final readonly class CookieStyled
{
    public function __construct(
        #[Cookie(style: Style::Cookie)]
        public string $theme = 'light',
    ) {}
}
